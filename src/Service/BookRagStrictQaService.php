<?php

namespace App\Service;

use App\Entity\Book;
use App\Entity\BookRagChunk;
use Doctrine\ORM\EntityManagerInterface;
use LLPhant\Embeddings\EmbeddingGenerator\EmbeddingGeneratorInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class BookRagStrictQaService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly EmbeddingGeneratorInterface $embedder,
        private readonly HttpClientInterface $httpClient,
        private readonly string $ollamaBaseUrl   = 'http://ollama:11434',
        private readonly string $ollamaChatModel = 'gemma3:1b',
    ) {}

    public function ask(int $bookId, string $question, int $topK = 8, float $minScore = 0.20): array
    {
        $q = trim($question);
        if ($q === '') throw new \InvalidArgumentException('Question vide.');

        $qEmb    = $this->embedder->embedText($q);
        $bookRef = $this->em->getReference(Book::class, $bookId);
        $chunks  = $this->em->getRepository(BookRagChunk::class)->findBy(['book' => $bookRef], ['chunkIndex' => 'ASC']);

        if (!$chunks) return ['answer' => "Je ne sais pas à partir des documents fournis.", 'sources' => [], 'used_chunk_ids' => []];

        $scored = [];
        foreach ($chunks as $c) {
            $emb = $c->getEmbedding();
            if (!is_array($emb) || $emb === []) continue;
            $scored[] = ['chunk' => $c, 'score' => $this->cosine($qEmb, $emb)];
        }

        usort($scored, fn($a, $b) => $b['score'] <=> $a['score']);
        $top = array_values(array_filter(array_slice($scored, 0, max(1, $topK)), fn($x) => $x['score'] >= $minScore));

        if (!$top) return ['answer' => "Je ne sais pas à partir des documents fournis.", 'sources' => [], 'used_chunk_ids' => []];

        $chunkById = [];
        $context   = '';
        foreach ($top as $item) {
            $c = $item['chunk'];
            $chunkById[$c->getId()] = $c;
            $context .= "=== CHUNK ID={$c->getId()} (page=" . ($c->getPageNumber() ?? '?') . ") ===\n" . $c->getContent() . "\n\n";
        }

        $prompt = "Tu es un assistant expert. Réponds UNIQUEMENT à partir du CONTEXTE.\n\nCONTEXTE:\n{$context}\nFIN DU CONTEXTE.\n\nQUESTION: {$q}\n\nRÈGLES:\n- Utilise exclusivement le CONTEXTE.\n- Si absent du CONTEXTE, réponds: Je ne sais pas à partir des documents fournis.\n- Termine ta réponse par une ligne: SOURCES: <ids séparés par virgule>\nExemple: SOURCES: 143, 228\n\nRéponds:";

        $raw     = $this->ollamaGenerate($prompt);
        $answer  = $raw;
        $usedIds = [];

        if (preg_match('/SOURCES\s*:\s*([\d,\s]+)$/mi', $raw, $m)) {
            $usedIds = array_map('intval', array_filter(array_map('trim', explode(',', $m[1]))));
            $answer  = trim(preg_replace('/\n?SOURCES\s*:.*$/mi', '', $raw));
        }

        if (empty($usedIds) && $raw !== '' && !str_contains(strtolower($raw), 'je ne sais pas')) {
            $usedIds = array_map(fn($x) => $x['chunk']->getId(), array_slice($top, 0, 3));
        }

        $usedIds = array_values(array_intersect($usedIds, array_keys($chunkById)));

        if (empty($usedIds) || str_contains(strtolower($answer), 'je ne sais pas')) {
            return ['answer' => trim($answer) ?: "Je ne sais pas à partir des documents fournis.", 'sources' => $this->sourcesPayload($top), 'used_chunk_ids' => []];
        }

        return ['answer' => $answer, 'sources' => $this->sourcesPayload($top), 'used_chunk_ids' => $usedIds];
    }

    private function ollamaGenerate(string $prompt): string
    {
        $res  = $this->httpClient->request('POST', rtrim($this->ollamaBaseUrl, '/') . '/api/generate', [
            'headers' => ['Content-Type' => 'application/json'],
            'json'    => ['model' => $this->ollamaChatModel, 'prompt' => $prompt, 'stream' => false, 'options' => ['temperature' => 0.0, 'num_predict' => 1024]],
            'timeout' => 180,
        ]);
        $data = $res->toArray(false);
        return trim((string)($data['response'] ?? ''));
    }

    private function sourcesPayload(array $top): array
    {
        return array_map(static function ($item) {
            $c = $item['chunk'];
            return ['id' => $c->getId(), 'chunkIndex' => $c->getChunkIndex(), 'pageNumber' => method_exists($c, 'getPageNumber') ? $c->getPageNumber() : null, 'score' => $item['score'], 'preview' => mb_substr($c->getContent(), 0, 280)];
        }, $top);
    }

    private function cosine(array $a, array $b): float
    {
        $dot = 0.0; $na = 0.0; $nb = 0.0;
        $n   = min(count($a), count($b));
        for ($i = 0; $i < $n; $i++) { $x = (float)$a[$i]; $y = (float)$b[$i]; $dot += $x*$y; $na += $x*$x; $nb += $y*$y; }
        if ($na <= 0.0 || $nb <= 0.0) return 0.0;
        return $dot / (sqrt($na) * sqrt($nb));
    }
}
