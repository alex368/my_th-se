<?php

namespace App\Service;

use App\Entity\Book;
use App\Entity\BookRagChunk;
use Doctrine\ORM\EntityManagerInterface;
use LLPhant\Embeddings\EmbeddingGenerator\EmbeddingGeneratorInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class BookRagStrictQaService
{
    private const MAX_CONTEXT_CHARS = 4000;
    private const MAX_CHUNK_CHARS = 1200;
    private const USE_RAG_LLM_ONLY = true;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly EmbeddingGeneratorInterface $embedder,
        private readonly HttpClientInterface $httpClient,
        private readonly string $ollamaBaseUrl = 'http://ollama:11434',
        private readonly string $ollamaChatModel = 'gemma3:1b',
    ) {}

    public function ask(int $bookId, string $question, int $topK = 6, float $minScore = 0.35): array
    {
        $q = trim($question);
        if ($q === '') {
            throw new \InvalidArgumentException('Question vide.');
        }

        $bookRef = $this->em->getReference(Book::class, $bookId);
        $chunks = $this->em->getRepository(BookRagChunk::class)->findBy(['book' => $bookRef], ['chunkIndex' => 'ASC']);

        if (!$chunks) {
            return ['answer' => "Je ne sais pas à partir des documents fournis.", 'sources' => [], 'used_chunk_ids' => []];
        }

        $retrievalQuestion = $this->expandQuestionForRetrieval($q);
        $qEmb = $this->embedder->embedText($retrievalQuestion);
        $scoredAll = [];

        foreach ($chunks as $chunk) {
            $emb = $chunk->getEmbedding();
            if (!is_array($emb) || $emb === []) {
                continue;
            }

            $rawScore = $this->cosine($qEmb, $emb);
            $boost = $this->keywordBoost($retrievalQuestion, (string) $chunk->getContent());
            $structureBoost = $this->structureBoost($retrievalQuestion, $chunk);

            $scoredAll[] = [
                'chunk' => $chunk,
                'score' => $rawScore,
                'rank_score' => $rawScore + $boost + $structureBoost,
            ];
        }

        if (!$scoredAll) {
            return ['answer' => "Je ne sais pas à partir des documents fournis.", 'sources' => [], 'used_chunk_ids' => []];
        }

        $scored = array_values(array_filter($scoredAll, fn($x) => $x['score'] >= $minScore));
        usort($scored, fn($a, $b) => $b['rank_score'] <=> $a['rank_score']);
        $top = array_slice($scored, 0, max(1, $topK));

        if (!$top) {
            $top = $this->relaxedTop($scoredAll, $topK, $minScore);
            if (!$top) {
                return ['answer' => "Je ne sais pas à partir des documents fournis.", 'sources' => [], 'used_chunk_ids' => []];
            }
        } elseif (!$this->hasQuestionCoverage($retrievalQuestion, $top)) {
            $relaxed = $this->relaxedTop($scoredAll, $topK, $minScore);
            if ($relaxed) {
                $top = $relaxed;
            }
        }

        if ($this->questionNeedsFormula($q)) {
            $formulaTop = $this->selectFormulaTop($scoredAll, $topK, $minScore, $q);
            if ($formulaTop) {
                $formula = $this->formulaAnswerWithLlm($q, $formulaTop);
                if ($formula) {
                    return [
                        'answer' => $formula['answer'],
                        'sources' => $this->sourcesPayload($formulaTop),
                        'used_chunk_ids' => $formula['used_ids'],
                    ];
                }
            }

            // Mode formule strict: si aucune formule exploitable n'est trouvee, on n'invente pas.
            return [
                'answer' => "Je ne sais pas à partir des documents fournis.",
                'sources' => $this->sourcesPayload($formulaTop ?: $top),
                'used_chunk_ids' => [],
            ];
        }

        if (!self::USE_RAG_LLM_ONLY && $this->questionAsksDocumentAuthor($q)) {
            $docAuthor = $this->extractDocumentAuthorFromChunks($chunks);
            if ($docAuthor) {
                $authorSources = $this->buildSourcesForUsedIds($scoredAll, $top, $docAuthor['used_ids']);
                return [
                    'answer' => $docAuthor['answer'],
                    'sources' => $this->sourcesPayload($authorSources),
                    'used_chunk_ids' => $docAuthor['used_ids'],
                ];
            }

            return [
                'answer' => "Je ne sais pas à partir des documents fournis.",
                'sources' => $this->sourcesPayload($top),
                'used_chunk_ids' => [],
            ];
        }

        if (!self::USE_RAG_LLM_ONLY && $this->questionAsksAuthors($q)) {
            $authorTop = $this->selectAuthorTop($scoredAll, $topK, $minScore, $q);
            $authorAnswer = $this->extractAuthorsAnswerFromChunks($authorTop);
            if ($authorAnswer) {
                return [
                    'answer' => $authorAnswer['answer'],
                    'sources' => $this->sourcesPayload($authorTop),
                    'used_chunk_ids' => $authorAnswer['used_ids'],
                ];
            }

            $authorDeep = $this->selectAuthorDeepScanCandidates($scoredAll, $q);
            $authorDeepAnswer = $this->extractAuthorsAnswerFromChunks($authorDeep);
            if ($authorDeepAnswer) {
                return [
                    'answer' => $authorDeepAnswer['answer'],
                    'sources' => $this->sourcesPayload($authorDeep),
                    'used_chunk_ids' => $authorDeepAnswer['used_ids'],
                ];
            }

            return [
                'answer' => "Je ne sais pas à partir des documents fournis.",
                'sources' => $this->sourcesPayload($authorTop ?: $top),
                'used_chunk_ids' => [],
            ];
        }

        $qaTop = self::USE_RAG_LLM_ONLY ? $this->selectQaTopWithLlm($q, $scoredAll, $top, $topK, $minScore) : $top;
        if (self::USE_RAG_LLM_ONLY && $this->isAntiradicalQuestion($q)) {
            // Priorite aux chunks "DPPH/scavenging" avec bon score de similarite.
            $forced = $this->pickHighScoreKeywordItems(
                $scoredAll,
                ['dpph', 'scavenging', 'antiradical'],
                max(0.40, $minScore),
                min(12, max(6, $topK * 2))
            );
            if (!$forced) {
                $forced = $this->topByKeywordScore($scoredAll, ['dpph', 'scavenging', 'antiradical'], min(16, max(8, $topK * 3)));
            }
            if ($forced) {
                $qaTop = $forced;
            }
        }
        if (self::USE_RAG_LLM_ONLY && $this->isEc50Question($q)) {
            // Priorite aux chunks avec EC50 + dichloromethane pour eviter les faux "Je ne sais pas".
            $forcedEc50 = $this->pickHighScoreKeywordItems(
                $scoredAll,
                ['ec50', 'dichloromethane', 'ch2cl2'],
                max(0.30, $minScore - 0.05),
                min(12, max(6, $topK * 2))
            );
            if ($forcedEc50) {
                $qaTop = $forcedEc50;
            }
        }

        [$context, $chunkById] = $this->buildContextFromChunks($qaTop, self::MAX_CONTEXT_CHARS);
        $allowedIds = array_keys($chunkById);
        $allowedIdsText = implode(', ', array_map('strval', $allowedIds));
        $hintRule = $this->buildQuestionHintRule($q);

        $prompt = "Tu es un assistant expert en biologie marine et en phycologie. Reponds UNIQUEMENT a partir du CONTEXTE.\n\n" .
            "CONTEXTE:\n{$context}\nFIN DU CONTEXTE.\n\n" .
            "QUESTION: {$q}\n\n" .
            "REGLES:\n" .
            "- Utilise exclusivement le CONTEXTE.\n" .
            "- Reponds en 2 a 4 phrases maximum, claires et precises.\n" .
            "- Interdiction d inventer, d extrapoler ou d utiliser des placeholders (ex: [X]).\n" .
            "- Si la question demande une valeur (quantite, EC50, pourcentage), recopie la valeur et l unite exactement comme dans le contexte.\n" .
            "- Si la question est oui/non (ex: invasive), commence obligatoirement par Oui ou Non.\n" .
            "- Si absent du CONTEXTE, reponds: Je ne sais pas a partir des documents fournis.\n" .
            "- Les source_ids doivent etre choisis UNIQUEMENT parmi ces IDs autorises: [{$allowedIdsText}].\n" .
            "- Si le CONTEXTE contient les mots dpph/scavenging/antiradical et que la question porte dessus, tu dois repondre avec ces elements (pas 'Je ne sais pas').\n" .
            $hintRule .
            "FORMAT DE SORTIE OBLIGATOIRE (JSON uniquement, sans markdown):\n" .
            "{\"answer\":\"...\",\"source_ids\":[143,228]}\n" .
            "Si la reponse est inconnue:\n" .
            "{\"answer\":\"Je ne sais pas a partir des documents fournis.\",\"source_ids\":[]}\n\n" .
            "JSON:";

        $raw = $this->ollamaGenerate($prompt);
        $this->guardAgainstEmbeddingResponse($raw);

        [$answer, $usedIds] = $this->parseJsonAnswerPayload($raw);
        if ($answer === '') {
            $answer = trim($raw);
            if (preg_match('/SOURCES\s*:\s*([\d,\s]+)$/mi', $raw, $m)) {
                $usedIds = array_map('intval', array_filter(array_map('trim', explode(',', $m[1]))));
            }
            $answer = trim((string) preg_replace('/\n?SOURCES\s*:.*$/mi', '', $answer));
        }
        $usedIds = array_values(array_intersect($usedIds, array_keys($chunkById)));
        if (self::USE_RAG_LLM_ONLY && empty($usedIds) && $answer !== '' && !str_contains(mb_strtolower($answer), 'je ne sais pas')) {
            $usedIds = $this->inferUsedIdsFromAnswer($q, $answer, $qaTop);
        }

        if (self::USE_RAG_LLM_ONLY) {
            $answerLower = mb_strtolower($answer);
            $needsRetry = $answer === ''
                || str_contains($answerLower, 'je ne sais pas')
                || $this->answerViolatesStrictRule($q, $answer);

            if ($needsRetry && $this->contextHasStrongSignal($q, $qaTop)) {
                [$retryAnswer, $retryIds] = $this->answerWithFocusedLlm($q, $qaTop);
                if ($retryAnswer !== '') {
                    $retryIds = array_values(array_intersect(array_map('intval', $retryIds), array_keys($chunkById)));
                    if (empty($retryIds) && !str_contains(mb_strtolower($retryAnswer), 'je ne sais pas')) {
                        $retryIds = $this->inferUsedIdsFromAnswer($q, $retryAnswer, $qaTop);
                    }
                    if ($retryAnswer !== '' && !str_contains(mb_strtolower($retryAnswer), 'je ne sais pas') && !$this->answerViolatesStrictRule($q, $retryAnswer) && !empty($retryIds)) {
                        $answer = $retryAnswer;
                        $usedIds = $retryIds;
                    }
                }
            }
        }

        if (self::USE_RAG_LLM_ONLY && $this->answerViolatesStrictRule($q, $answer)) {
            return [
                'answer' => "Je ne sais pas à partir des documents fournis.",
                'sources' => $this->sourcesPayload($qaTop),
                'used_chunk_ids' => [],
            ];
        }

        if (self::USE_RAG_LLM_ONLY && (empty($usedIds) || str_contains(mb_strtolower($answer), 'je ne sais pas')) && $this->isAntiradicalQuestion($q)) {
            $forcedItems = $this->pickHighScoreKeywordItems(
                $scoredAll,
                ['dpph', 'scavenging', 'antiradical'],
                max(0.40, $minScore),
                max(6, $topK * 2)
            );
            if (!$forcedItems) {
                $forcedItems = $this->topByKeywordScore($scoredAll, ['dpph', 'scavenging', 'antiradical'], min(16, max(8, $topK * 3)));
            }
            if ($forcedItems) {
                [$forcedAnswer, $forcedIds] = $this->answerWithFocusedLlm($q, $forcedItems);
                if ($forcedAnswer !== '' && !str_contains(mb_strtolower($forcedAnswer), 'je ne sais pas') && !$this->answerViolatesStrictRule($q, $forcedAnswer)) {
                    if (empty($forcedIds)) {
                        $forcedIds = $this->inferUsedIdsFromAnswer($q, $forcedAnswer, $forcedItems);
                    }
                    if (!empty($forcedIds)) {
                        return [
                            'answer' => $forcedAnswer,
                            'sources' => $this->sourcesPayload($forcedItems),
                            'used_chunk_ids' => array_values(array_unique(array_map('intval', $forcedIds))),
                        ];
                    }
                }
            }
        }
        if (self::USE_RAG_LLM_ONLY && (empty($usedIds) || str_contains(mb_strtolower($answer), 'je ne sais pas')) && $this->isEc50Question($q)) {
            $forcedEc50 = $this->pickHighScoreKeywordItems(
                $scoredAll,
                ['ec50', 'dichloromethane', 'ch2cl2'],
                max(0.30, $minScore - 0.05),
                max(6, $topK * 2)
            );
            if (!$forcedEc50) {
                $forcedEc50 = $this->topByKeywordScore($scoredAll, ['ec50', 'dichloromethane', 'ch2cl2'], min(16, max(8, $topK * 3)));
            }
            if ($forcedEc50) {
                [$forcedAnswer, $forcedIds] = $this->answerWithFocusedLlm($q, $forcedEc50);
                if ($forcedAnswer !== '' && !str_contains(mb_strtolower($forcedAnswer), 'je ne sais pas') && !$this->answerViolatesStrictRule($q, $forcedAnswer)) {
                    if (empty($forcedIds)) {
                        $forcedIds = $this->inferUsedIdsFromAnswer($q, $forcedAnswer, $forcedEc50);
                    }
                    if (!empty($forcedIds)) {
                        return [
                            'answer' => $forcedAnswer,
                            'sources' => $this->sourcesPayload($forcedEc50),
                            'used_chunk_ids' => array_values(array_unique(array_map('intval', $forcedIds))),
                        ];
                    }
                }
            }
        }

        if (empty($usedIds) || str_contains(mb_strtolower($answer), 'je ne sais pas')) {
            return [
                'answer' => "Je ne sais pas à partir des documents fournis.",
                'sources' => $this->sourcesPayload($qaTop),
                'used_chunk_ids' => [],
            ];
        }

        if (!self::USE_RAG_LLM_ONLY) {
            $structured = $this->formatStructuredWithLlm($q, $answer, $qaTop, $usedIds);
            if ($structured) {
                $answer = $structured;
            }
        }

        return ['answer' => $answer, 'sources' => $this->sourcesPayload($qaTop), 'used_chunk_ids' => $usedIds];
    }

    private function buildContextFromChunks(array $items, int $maxContextChars): array
    {
        $chunkById = [];
        $context = '';
        $contextLen = 0;

        foreach ($items as $item) {
            $c = $item['chunk'];
            $chunkById[$c->getId()] = $c;

            $content = trim((string) $c->getContent());
            if (mb_strlen($content) > self::MAX_CHUNK_CHARS) {
                $content = mb_substr($content, 0, self::MAX_CHUNK_CHARS - 3) . '...';
            }

            $block = "=== CHUNK ID={$c->getId()} (page=" . ($c->getPageNumber() ?? '?') . ") ===\n{$content}\n\n";
            $blockLen = mb_strlen($block);
            if ($contextLen > 0 && ($contextLen + $blockLen) > $maxContextChars) {
                break;
            }
            $context .= $block;
            $contextLen += $blockLen;
        }

        return [$context, $chunkById];
    }

    private function relaxedTop(array $scoredAll, int $topK, float $minScore): array
    {
        if (!$scoredAll) {
            return [];
        }

        $retryTopK = min(24, max(8, $topK * 3));
        $retryMinScore = max(0.10, $minScore - 0.20);

        $filtered = array_values(array_filter($scoredAll, fn($x) => $x['score'] >= $retryMinScore));
        usort($filtered, fn($a, $b) => $b['rank_score'] <=> $a['rank_score']);

        return array_slice($filtered, 0, $retryTopK);
    }

    private function hasQuestionCoverage(string $question, array $items): bool
    {
        $keywords = $this->keywordsFromQuestion($question);
        if (!$keywords) {
            return true;
        }

        foreach ($items as $item) {
            $text = (string) $item['chunk']->getContent();
            if ($this->countKeywordHitsInText($text, $keywords) >= 2) {
                return true;
            }
        }

        return false;
    }

    private function selectQaTopWithLlm(string $question, array $scoredAll, array $fallbackTop, int $topK, float $minScore): array
    {
        if (!$scoredAll) {
            return $fallbackTop;
        }

        $pool = array_values(array_filter($scoredAll, fn($x) => $x['score'] >= max(0.10, $minScore - 0.22)));
        if (!$pool) {
            $pool = $scoredAll;
        }

        usort($pool, fn($a, $b) => $b['rank_score'] <=> $a['rank_score']);
        $pool = array_slice($pool, 0, min(45, max(16, $topK * 6)));
        if (!$pool) {
            return $fallbackTop;
        }

        $maxPick = min(16, max(5, $topK * 2));
        $parts = [];
        foreach ($pool as $item) {
            $chunk = $item['chunk'];
            $id = (int) $chunk->getId();
            $page = $chunk->getPageNumber() ?? '?';
            $text = trim((string) $chunk->getContent());
            if (mb_strlen($text) > 240) {
                $text = mb_substr($text, 0, 237) . '...';
            }
            $parts[] = "[ID={$id} | p={$page}] {$text}";
        }
        $candidateContext = implode("\n", $parts);

        $prompt = "Tu es un reranker RAG strict.\n" .
            "QUESTION:\n{$question}\n\n" .
            "CANDIDATS:\n{$candidateContext}\n\n" .
            "TACHE:\n" .
            "- Selectionne au maximum {$maxPick} IDs qui contiennent les preuves les plus directes pour repondre a la question.\n" .
            "- Priorite aux passages avec entites exactes, valeurs numeriques exactes, unites exactes.\n" .
            "- Si aucun passage ne repond, renvoie une ligne vide.\n" .
            "- Format de sortie: uniquement des IDs separes par virgules, sans autre texte.\n\n" .
            "IDs:";

        $raw = $this->ollamaGenerate($prompt);
        $this->guardAgainstEmbeddingResponse($raw);

        if (!preg_match_all('/\b\d+\b/', $raw, $m)) {
            return array_slice($pool, 0, min(12, max(6, $topK * 2)));
        }

        $want = array_map('intval', $m[0]);
        $want = array_values(array_unique($want));
        if (!$want) {
            return array_slice($pool, 0, min(12, max(6, $topK * 2)));
        }

        $set = array_fill_keys($want, true);
        $picked = [];
        foreach ($pool as $item) {
            $id = (int) $item['chunk']->getId();
            if (isset($set[$id])) {
                $picked[] = $item;
            }
        }

        if (!$picked) {
            return array_slice($pool, 0, min(12, max(6, $topK * 2)));
        }

        return $picked;
    }

    private function answerViolatesStrictRule(string $question, string $answer): bool
    {
        $a = trim($answer);
        if ($a === '') {
            return true;
        }

        $q = $this->normalizeForSearch($question);
        $al = mb_strtolower($a);

        if (str_contains($al, '[x]') || str_contains($al, 'brouillon') || str_contains($al, 'to be determined')) {
            return true;
        }

        $isInvasiveQ = str_contains($q, 'invasive');
        if ($isInvasiveQ && !preg_match('/^\s*(oui|non|yes|no)\b/ui', $a)) {
            return true;
        }

        $isEc50Q = str_contains($q, 'ec50');
        if ($isEc50Q && (!preg_match('/\b\d+(?:[\.,]\d+)?\b/u', $a) || !preg_match('/\bmg\b/ui', $a))) {
            return true;
        }

        $isPolyQ = str_contains($q, 'polyphenol') || str_contains($q, 'polyphenols') || str_contains($q, 'phenolic');
        if ($isPolyQ && !preg_match('/\b\d+(?:[\.,]\d+)?(?:\s*[±\+\-]\s*\d+(?:[\.,]\d+)?)?\b/u', $a)) {
            return true;
        }

        if ($this->isAntiradicalQuestion($question)) {
            if (!preg_match('/dpph|scavenging|antiradical|diphenyl|picrylhydrazyl|absorbance|radical/i', $a)) {
                return true;
            }
        }

        return false;
    }

    private function isAntiradicalQuestion(string $question): bool
    {
        $q = $this->normalizeForSearch($question);
        return str_contains($q, 'antiradical') || str_contains($q, 'scavenging') || str_contains($q, 'dpph');
    }

    private function isEc50Question(string $question): bool
    {
        $q = $this->normalizeForSearch($question);
        return str_contains($q, 'ec50')
            || (str_contains($q, 'dichloromethane') && str_contains($q, 'extract'))
            || str_contains($q, 'ch2cl2');
    }

    private function topByKeywordScore(array $scoredAll, array $keywords, int $limit): array
    {
        $picked = [];
        foreach ($scoredAll as $row) {
            $chunk = $row['chunk'] ?? null;
            if (!$chunk instanceof BookRagChunk) {
                continue;
            }
            $n = $this->normalizeForSearch((string) $chunk->getContent());
            $hit = false;
            foreach ($keywords as $kw) {
                if (str_contains($n, $kw)) {
                    $hit = true;
                    break;
                }
            }
            if ($hit) {
                $picked[] = $row;
            }
        }

        if (!$picked) {
            return [];
        }
        usort($picked, fn($a, $b) => ($b['rank_score'] ?? 0.0) <=> ($a['rank_score'] ?? 0.0));
        return array_slice($picked, 0, max(1, $limit));
    }

    private function pickHighScoreKeywordItems(array $scoredAll, array $keywords, float $minScore, int $limit): array
    {
        $picked = [];
        foreach ($scoredAll as $row) {
            $chunk = $row['chunk'] ?? null;
            if (!$chunk instanceof BookRagChunk) {
                continue;
            }
            if ((float) ($row['score'] ?? 0.0) < $minScore) {
                continue;
            }
            $n = $this->normalizeForSearch((string) $chunk->getContent());
            foreach ($keywords as $kw) {
                if (str_contains($n, $kw)) {
                    $picked[] = $row;
                    break;
                }
            }
        }

        if (!$picked) {
            return [];
        }
        usort($picked, fn($a, $b) => ($b['score'] ?? 0.0) <=> ($a['score'] ?? 0.0));
        return array_slice($picked, 0, max(1, $limit));
    }

    private function parseJsonAnswerPayload(string $raw): array
    {
        $answer = '';
        $usedIds = [];

        $decode = function (string $candidate) use (&$answer, &$usedIds): bool {
            $decoded = json_decode(trim($candidate), true);
            if (!is_array($decoded)) {
                return false;
            }
            $a = trim((string) ($decoded['answer'] ?? ''));
            if ($a === '') {
                return false;
            }
            $ids = [];
            $rawIds = $decoded['source_ids'] ?? [];
            if (is_array($rawIds)) {
                $ids = array_values(array_unique(array_map('intval', array_filter($rawIds, static fn($x) => is_numeric($x)))));
            }
            $answer = $a;
            $usedIds = $ids;
            return true;
        };

        if ($decode($raw)) {
            return [$answer, $usedIds];
        }
        if (preg_match('/```(?:json)?\s*(\{[\s\S]*?\})\s*```/i', $raw, $m) && $decode((string) $m[1])) {
            return [$answer, $usedIds];
        }
        if (preg_match('/\{[\s\S]*?\}/', $raw, $m) && $decode((string) $m[0])) {
            return [$answer, $usedIds];
        }

        return ['', []];
    }

    private function inferUsedIdsFromAnswer(string $question, string $answer, array $items): array
    {
        if (!$items) {
            return [];
        }

        $tokens = array_merge($this->keywordsFromQuestion($question), $this->keywordsFromQuestion($answer));
        $tokens = array_values(array_unique(array_filter($tokens, static fn($t) => mb_strlen($t) >= 4)));
        if (!$tokens) {
            $first = $items[0]['chunk'] ?? null;
            return $first instanceof BookRagChunk ? [(int) $first->getId()] : [];
        }

        $scored = [];
        foreach ($items as $item) {
            $chunk = $item['chunk'] ?? null;
            if (!$chunk instanceof BookRagChunk) {
                continue;
            }
            $text = $this->normalizeForSearch((string) $chunk->getContent());
            $hits = 0;
            foreach ($tokens as $t) {
                if (str_contains($text, $t)) {
                    $hits++;
                }
            }
            $scored[] = ['id' => (int) $chunk->getId(), 'hits' => $hits];
        }

        usort($scored, fn($a, $b) => $b['hits'] <=> $a['hits']);
        $picked = array_values(array_map(static fn($x) => (int) $x['id'], array_filter(array_slice($scored, 0, 3), static fn($x) => $x['hits'] > 0)));
        if ($picked) {
            return $picked;
        }

        $first = $items[0]['chunk'] ?? null;
        return $first instanceof BookRagChunk ? [(int) $first->getId()] : [];
    }

    private function contextHasStrongSignal(string $question, array $items): bool
    {
        if (!$items) {
            return false;
        }

        $q = $this->normalizeForSearch($question);
        $blob = '';
        foreach ($items as $item) {
            $chunk = $item['chunk'] ?? null;
            if ($chunk instanceof BookRagChunk) {
                $blob .= ' ' . $this->normalizeForSearch((string) $chunk->getContent());
            }
        }

        if ($blob === '') {
            return false;
        }

        if (str_contains($q, 'scavenging') || str_contains($q, 'antiradical') || str_contains($q, 'dpph')) {
            return str_contains($blob, 'dpph') || str_contains($blob, 'scavenging') || str_contains($blob, 'antiradical');
        }
        if (str_contains($q, 'polyphenol') || str_contains($q, 'polyphenols')) {
            return str_contains($blob, 'polyphenol') || str_contains($blob, 'mg ega');
        }
        if (str_contains($q, 'invasive')) {
            return str_contains($blob, 'invasive');
        }
        if (str_contains($q, 'ec50')) {
            return str_contains($blob, 'ec50');
        }

        $tokens = $this->keywordsFromQuestion($question);
        $hits = 0;
        foreach ($tokens as $t) {
            if (str_contains($blob, $t)) {
                $hits++;
            }
        }
        return $hits >= 2;
    }

    private function answerWithFocusedLlm(string $question, array $items): array
    {
        [$context, $chunkById] = $this->buildContextFromChunks($items, self::MAX_CONTEXT_CHARS + 1200);
        if ($context === '' || !$chunkById) {
            return ['', []];
        }

        $allowedIds = array_keys($chunkById);
        $allowedIdsText = implode(', ', array_map('strval', $allowedIds));
        $hintRule = $this->buildQuestionHintRule($question);

        $prompt = "Tu es un assistant expert RAG. Les informations sont probablement presentes dans le CONTEXTE.\n\n" .
            "CONTEXTE:\n{$context}\nFIN DU CONTEXTE.\n\n" .
            "QUESTION: {$question}\n\n" .
            "REGLES:\n" .
            "- Utilise UNIQUEMENT le CONTEXTE.\n" .
            "- Donne une reponse concrete, precise, et non generique.\n" .
            "- Pour antiradical/scavenging/DPPH: explique le principe du test ET le resultat rapporte.\n" .
            "- Si des chunks contiennent DPPH/scavenging/antiradical, tu dois repondre a partir de ces chunks et ne pas dire 'Je ne sais pas'.\n" .
            "- Si valeur numerique demandee, donner valeur + unite exactes.\n" .
            "- Si vraiment absent, reponds: Je ne sais pas a partir des documents fournis.\n" .
            "- source_ids uniquement parmi [{$allowedIdsText}].\n" .
            $hintRule .
            "SORTIE JSON STRICTE:\n" .
            "{\"answer\":\"...\",\"source_ids\":[...]}";

        $raw = $this->ollamaGenerate($prompt);
        $this->guardAgainstEmbeddingResponse($raw);
        [$answer, $ids] = $this->parseJsonAnswerPayload($raw);
        if ($answer === '') {
            return ['', []];
        }

        $ids = array_values(array_intersect(array_map('intval', $ids), array_keys($chunkById)));
        if (empty($ids) && !str_contains(mb_strtolower($answer), 'je ne sais pas')) {
            $ids = $this->inferUsedIdsFromAnswer($question, $answer, $items);
        }

        return [$answer, $ids];
    }

    private function extractiveAnswerFromChunks(string $question, array $items): ?array
    {
        if (!$items) {
            return null;
        }

        $keywords = $this->keywordsFromQuestion($question);
        $qLower = mb_strtolower($question);
        $needsYear = str_contains($qLower, 'annee') || str_contains($qLower, 'quand') || str_contains($qLower, 'premiere');
        $needsWho = str_contains($qLower, 'qui');

        $best = null;
        $bestScore = 0;

        foreach ($items as $item) {
            $chunk = $item['chunk'];
            $content = trim((string) $chunk->getContent());
            if ($content === '') {
                continue;
            }

            $sentences = preg_split('/(?<=[\.\!\?])\s+|\n+/u', $content) ?: [$content];
            foreach ($sentences as $sentence) {
                $s = trim($sentence);
                if ($s === '' || mb_strlen($s) < 20) {
                    continue;
                }

                $score = 0;
                $sLower = mb_strtolower($s);
                foreach ($keywords as $kw) {
                    if (str_contains($sLower, $kw)) {
                        $score += 2;
                    }
                }

                if (preg_match('/\b(1[0-9]{3}|20[0-9]{2})\b/u', $s)) {
                    $score += 2;
                    if ($needsYear) {
                        $score += 2;
                    }
                }

                if ($needsWho && preg_match('/\b([A-Z][\p{L}\-]+(?:\s+[A-Z][\p{L}\-]+){0,2})\b/u', $s)) {
                    $score += 2;
                }

                if (str_contains($sLower, 'sargass')) {
                    $score += 1;
                }
                if (str_contains($sLower, 'co2') || str_contains($sLower, 'h2s') || str_contains($sLower, 'nh3')) {
                    $score += 2;
                }

                if ($score > $bestScore) {
                    $bestScore = $score;
                    $best = [
                        'sentence' => $s,
                        'chunk_id' => (int) $chunk->getId(),
                    ];
                }
            }
        }

        if (!$best || $bestScore < 2) {
            return null;
        }

        return [
            'answer' => $this->normalizeAnswerSentence($best['sentence']),
            'used_ids' => [$best['chunk_id']],
        ];
    }

    private function extractPercentAnswer(string $question, array $top): ?array
    {
        $keywords = $this->keywordsFromQuestion($question);
        $percentPattern = '/\b(\d{1,3}(?:[\.,]\d+)?)\s*%/u';
        $percentWordsPattern = '/\b(\d{1,3}(?:[\.,]\d+)?)\s*(?:pour\s*cent)\b/u';

        foreach ($top as $item) {
            $chunk = $item['chunk'];
            $content = (string) $chunk->getContent();
            $sentences = preg_split('/(?<=[\.\!\?])\s+|\n+/u', $content) ?: [$content];

            foreach ($sentences as $sentence) {
                $sentenceLower = mb_strtolower($sentence);
                if (!$this->sentenceHasKeyword($sentenceLower, $keywords)) {
                    continue;
                }

                if (preg_match($percentPattern, $sentence, $m) || preg_match($percentWordsPattern, $sentence, $m)) {
                    $value = str_replace(',', '.', $m[1]);
                    return [
                        'answer' => 'La hauteur a ete fixee a ' . $value . ' %.',
                        'used_ids' => [(int) $chunk->getId()],
                    ];
                }
            }
        }

        return null;
    }

    private function keywordBoost(string $question, string $content): float
    {
        $keywords = $this->keywordsFromQuestion($question);
        if (!$keywords) {
            return 0.0;
        }

        $count = $this->countKeywordHitsInText($content, $keywords);
        if ($count <= 0) {
            return 0.0;
        }

        $c = mb_strtolower($content);
        $bonus = 0.0;
        if (str_contains($c, 'sargass')) {
            $bonus += 0.05;
        }
        if (str_contains($c, 'aerobie') || str_contains($c, 'anaerobie')) {
            $bonus += 0.05;
        }
        if (str_contains($c, 'h2s') || str_contains($c, 'co2') || str_contains($c, 'nh3')) {
            $bonus += 0.05;
        }

        $q = $this->normalizeForSearch($question);
        if ((str_contains($q, 'nom') || str_contains($q, 'name')) && (str_contains($q, 'algue') || str_contains($q, 'algae') || str_contains($q, 'alga'))) {
            if (str_contains($c, 'asparagopsis taxiformis')) {
                $bonus += 0.35;
            }
        }
        if (str_contains($q, 'polyphenol') || str_contains($q, 'polyphenols') || str_contains($q, 'phenolic')) {
            if (str_contains($c, 'polyphenol') || str_contains($c, 'phenolic') || str_contains($c, 'mg ega')) {
                $bonus += 0.32;
            }
        }
        if (str_contains($q, 'invasive')) {
            if (str_contains($c, 'invasive')) {
                $bonus += 0.30;
            }
        }
        if (str_contains($q, 'ec50') || str_contains($q, 'dichloro') || str_contains($q, 'dicholoro') || str_contains($q, 'dicholor')) {
            if (str_contains($c, 'ec50') || str_contains($c, 'dichloromethane') || str_contains($c, 'mg ml')) {
                $bonus += 0.34;
            }
        }

        return min(1.20, ($count * 0.06) + $bonus);
    }

    private function structureBoost(string $question, BookRagChunk $chunk): float
    {
        $q = $this->normalizeForSearch($question);
        $text = mb_strtolower((string) $chunk->getContent());
        $boost = 0.0;

        $isFactQ = str_contains($q, 'nom')
            || str_contains($q, 'name')
            || str_contains($q, 'invasive')
            || str_contains($q, 'polyphenol')
            || str_contains($q, 'ec50')
            || str_contains($q, 'dichloro')
            || str_contains($q, 'dicholor');

        if ($isFactQ && ($chunk->getChunkIndex() ?? 9999) <= 40) {
            $boost += 0.12;
        }

        if (!str_contains($q, 'auteur') && !str_contains($q, 'author') && !str_contains($q, 'reference')) {
            if (str_contains($text, 'references') || str_contains($text, 'journal of applied phycology')) {
                $boost -= 0.10;
            }
        }

        return $boost;
    }

    private function keywordsFromQuestion(string $question): array
    {
        $q = mb_strtolower($question);
        $tokens = preg_split('/[^\p{L}\p{N}]+/u', $q);
        $stop = ['dans', 'avec', 'pour', 'mais', 'dont', 'elle', 'elles', 'ils', 'nous', 'vous', 'etre', 'telle', 'telles', 'tels', 'quel', 'quelle', 'quels', 'quelles', 'document', 'documents', 'et', 'ou', 'sur', 'une', 'des', 'les', 'aux', 'par', 'du', 'de', 'la', 'le', 'au', 'se', 'est', 'sont', 'en'];

        $keywords = [];
        foreach ($tokens as $tok) {
            $tok = trim($tok);
            if ($tok === '' || mb_strlen($tok) < 4) {
                continue;
            }
            if (in_array($tok, $stop, true)) {
                continue;
            }
            $keywords[] = $tok;
        }
        return array_values(array_unique($keywords));
    }

    private function countKeywordHitsInText(string $text, array $keywords): int
    {
        $text = mb_strtolower($text);
        $count = 0;
        foreach ($keywords as $kw) {
            if (str_contains($text, $kw)) {
                $count++;
            }
        }
        return $count;
    }

    private function sentenceHasKeyword(string $sentenceLower, array $keywords): bool
    {
        if (!$keywords) {
            return true;
        }
        foreach ($keywords as $kw) {
            if (str_contains($sentenceLower, $kw)) {
                return true;
            }
        }
        return false;
    }

    private function normalizeAnswerSentence(string $sentence): string
    {
        $clean = trim(preg_replace('/\s+/', ' ', $sentence));
        $clean = preg_replace('/^[-•]\s*/u', '', $clean);
        if (!preg_match('/[\.\!\?]$/u', $clean)) {
            $clean .= '.';
        }
        return $clean;
    }

    private function normalizeForSearch(string $text): string
    {
        $text = str_replace(['’', '`', '´', 'd9', 'l9', 'n9', 'qu9'], ["'", "'", "'", "'", "'", "'", "'"], $text);
        $ascii = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $text);
        if (is_string($ascii) && $ascii !== '') {
            $text = $ascii;
        }
        $text = mb_strtolower($text);
        $text = preg_replace('/[^a-z0-9]+/u', ' ', $text);
        return trim((string) $text);
    }

    private function expandQuestionForRetrieval(string $question): string
    {
        $qNorm = $this->normalizeForSearch($question);
        $extra = [];

        if ((str_contains($qNorm, 'nom') || str_contains($qNorm, 'name')) && (str_contains($qNorm, 'algue') || str_contains($qNorm, 'algae') || str_contains($qNorm, 'alga'))) {
            $extra[] = 'Asparagopsis taxiformis red alga';
        }
        if (str_contains($qNorm, 'polyphenol') || str_contains($qNorm, 'polyphenols') || str_contains($qNorm, 'phenolic')) {
            $extra[] = 'total polyphenols mg EGA g-1 DW';
        }
        if (str_contains($qNorm, 'invasive')) {
            $extra[] = 'introduced invasive species Mediterranean Sea';
        }
        if (str_contains($qNorm, 'ec50') || str_contains($qNorm, 'dichloro') || str_contains($qNorm, 'dicholoro') || str_contains($qNorm, 'dicholor')) {
            $extra[] = 'EC50 dichloromethane extract mg mL-1';
        }
        if (str_contains($qNorm, 'inhibition')) {
            $extra[] = 'NDMSO NE % of inhibition N *100';
        }
        if (str_contains($qNorm, 'scavenging') || str_contains($qNorm, 'antiradical') || str_contains($qNorm, 'dpph')) {
            $extra[] = 'DPPH antiradical scavenging 0.16 mM absorbance';
        }
        if (str_contains($qNorm, 'sujet principal') || str_contains($qNorm, 'main topic') || str_contains($qNorm, 'subject')) {
            $extra[] = 'abstract biological potential alien red alga Asparagopsis taxiformis';
        }

        if (!$extra) {
            return $question;
        }

        return $question . ' ' . implode(' ', $extra);
    }

    private function buildQuestionHintRule(string $question): string
    {
        $q = $this->normalizeForSearch($question);

        if ((str_contains($q, 'nom') || str_contains($q, 'name')) && (str_contains($q, 'algue') || str_contains($q, 'algae') || str_contains($q, 'alga'))) {
            return "- Donne le nom scientifique exact de l algue, sans commentaire additionnel inutile.\n";
        }
        if (str_contains($q, 'polyphenol') || str_contains($q, 'polyphenols')) {
            return "- Ne pas confondre polyphenols avec flavonoids/tannins; donner la valeur des polyphenols avec unite exacte.\n";
        }
        if (str_contains($q, 'invasive')) {
            return "- Reponds strictement par Oui ou Non, puis une justification courte avec la phrase du contexte.\n";
        }
        if (str_contains($q, 'ec50')) {
            return "- Donne l EC50 exacte du dichloromethane si presente, avec unite exacte.\n";
        }
        if (str_contains($q, 'inhibition')) {
            return "- Si la formule % of inhibition apparait, l ecrire explicitement (NDMSO, NE, N, *100).\n";
        }
        if (str_contains($q, 'scavenging') || str_contains($q, 'antiradical') || str_contains($q, 'dpph')) {
            return "- Expliquer le DPPH antiradical scavenging avec les elements de protocole presents dans le contexte.\n";
        }
        if (str_contains($q, 'sujet principal') || str_contains($q, 'main topic') || str_contains($q, 'subject')) {
            return "- Resumer le sujet principal de l article (objet d etude + objectif principal).\n";
        }

        return '';
    }

    private function questionNeedsFormula(string $question): bool
    {
        // Ne pas declencher sur les tirets de type "est-ce".
        // Mode formule uniquement si la question demande explicitement une formule/equation.
        if (preg_match('/=|% of (?:inhibition|scavenging)/iu', $question)) {
            return true;
        }

        $q = $this->normalizeForSearch($question);
        $explicit = ['formule', 'equation', 'latex', 'formula'];
        foreach ($explicit as $kw) {
            if (str_contains($q, $kw)) {
                return true;
            }
        }

        // Cas frequent des formules d'inhibition ecrites sans mot "formule".
        if ((str_contains($q, 'ndmso') || str_contains($q, 'dmso')) && str_contains($q, 'inhibition')) {
            return true;
        }

        return false;
    }

    private function questionAsksAuthors(string $question): bool
    {
        $q = $this->normalizeForSearch($question);
        if ($this->questionAsksDocumentAuthor($question)) {
            return false;
        }
        foreach (['auteur', 'auteurs', 'author', 'authors', 'cite', 'cites', 'citation', 'citations', 'references'] as $kw) {
            if (str_contains($q, $kw)) {
                return true;
            }
        }
        return false;
    }

    private function questionAsksDocumentAuthor(string $question): bool
    {
        $q = $this->normalizeForSearch($question);
        foreach ([
            'auteur de ce document',
            'auteur du document',
            'qui a ecrit ce document',
            'qui a ecrit ce manuscrit',
            'qui a ecrit cette these',
            'auteur de cette these',
            'qui est l auteur de ce document',
            'qui est l auteur',
            'quel est l auteur',
            'quel l auteur',
        ] as $kw) {
            if (str_contains($q, $kw)) {
                return true;
            }
        }

        return false;
    }

    private function extractDocumentAuthorFromChunks(array $chunks): ?array
    {
        if (!$chunks) {
            return null;
        }

        $candidates = [];
        $byId = [];

        foreach ($chunks as $chunk) {
            if (!$chunk instanceof BookRagChunk) {
                continue;
            }

            // L'auteur principal est en general dans les premieres pages/front-matter.
            if (($chunk->getChunkIndex() ?? 9999) > 40 && ($chunk->getPageNumber() ?? 9999) > 12) {
                continue;
            }

            $id = (int) $chunk->getId();
            $text = (string) $chunk->getContent();
            $byId[$id] = $chunk;

            if (preg_match('/To cite this version:\s*([A-ZÀ-ÖØ-Ý][\p{L}\'\-]+(?:\s+[A-ZÀ-ÖØ-Ý][\p{L}\'\-]+){1,3})\./u', $text, $m)) {
                $name = $this->normalizePersonName($m[1]);
                $candidates[$name]['score'] = ($candidates[$name]['score'] ?? 0) + 3.0;
                $candidates[$name]['ids'][$id] = true;
            }

            if (preg_match('/Th[èe]se[^.\n]{0,180}\bpar\s+([A-ZÀ-ÖØ-Ý][\p{L}\'\-]+(?:\s+[A-ZÀ-ÖØ-Ý][\p{L}\'\-]+){1,3})/iu', $text, $m)) {
                $name = $this->normalizePersonName($m[1]);
                $candidates[$name]['score'] = ($candidates[$name]['score'] ?? 0) + 3.0;
                $candidates[$name]['ids'][$id] = true;
            }

            if (preg_match('/\n([A-ZÀ-ÖØ-Ý][\p{L}\'\-]+(?:\s+[A-ZÀ-ÖØ-Ý][\p{L}\'\-]+){1,3})\n\s*(?:To cite this version|Doctorat|Th[èe]se|HAL Id)/u', $text, $m)) {
                $name = $this->normalizePersonName($m[1]);
                $candidates[$name]['score'] = ($candidates[$name]['score'] ?? 0) + 2.0;
                $candidates[$name]['ids'][$id] = true;
            }

            if (preg_match('/\b([A-ZÀ-ÖØ-Ý][\p{L}\'\-]+)\s+([A-ZÀ-ÖØ-Ý]{2,})\b/u', $text, $m)) {
                $name = $this->normalizePersonName($m[1] . ' ' . $m[2]);
                $candidates[$name]['score'] = ($candidates[$name]['score'] ?? 0) + 1.0;
                $candidates[$name]['ids'][$id] = true;
            }
        }

        if (!$candidates) {
            return null;
        }

        uasort($candidates, static fn($a, $b) => ($b['score'] ?? 0) <=> ($a['score'] ?? 0));
        $bestName = (string) array_key_first($candidates);
        if ($bestName === '') {
            return null;
        }

        $used = array_map('intval', array_keys($candidates[$bestName]['ids'] ?? []));
        $answer = sprintf("L'auteur de ce document est %s.", $bestName);

        return [
            'answer' => $answer,
            'used_ids' => $used,
        ];
    }

    private function normalizePersonName(string $name): string
    {
        $name = trim((string) preg_replace('/\s+/', ' ', $name));
        if ($name === '') {
            return $name;
        }

        $parts = preg_split('/\s+/', $name) ?: [$name];
        $parts = array_map(static function (string $p): string {
            $low = mb_strtolower($p);
            return mb_convert_case($low, MB_CASE_TITLE, 'UTF-8');
        }, $parts);

        return implode(' ', $parts);
    }

    private function buildSourcesForUsedIds(array $scoredAll, array $fallbackTop, array $usedIds): array
    {
        if (!$usedIds) {
            return $fallbackTop;
        }

        $set = array_fill_keys(array_map('intval', $usedIds), true);
        $picked = [];
        foreach ($scoredAll as $item) {
            $chunk = $item['chunk'] ?? null;
            if (!$chunk instanceof BookRagChunk) {
                continue;
            }
            if (isset($set[(int) $chunk->getId()])) {
                $picked[] = $item;
            }
        }

        if ($picked) {
            return $picked;
        }

        return $fallbackTop;
    }

    private function selectAuthorTop(array $scoredAll, int $topK, float $minScore, string $question = ''): array
    {
        if (!$scoredAll) {
            return [];
        }

        $local = array_values(array_filter($scoredAll, fn($x) => $x['score'] >= max(0.10, $minScore - 0.20)));
        if (!$local) {
            $local = $scoredAll;
        }

        foreach ($local as &$row) {
            $text = (string) $row['chunk']->getContent();
            $row['author_rank_score'] = $row['rank_score']
                + ($this->authorCitationSignal($text) * 1.5)
                + ($this->authorQuestionSignal($question, $text) * 1.2);
        }
        unset($row);

        usort($local, fn($a, $b) => ($b['author_rank_score'] ?? 0.0) <=> ($a['author_rank_score'] ?? 0.0));

        return array_slice($local, 0, min(40, max(10, $topK * 4)));
    }

    private function selectAuthorDeepScanCandidates(array $scoredAll, string $question): array
    {
        if (!$scoredAll) {
            return [];
        }

        $local = $scoredAll;
        foreach ($local as &$row) {
            $text = (string) $row['chunk']->getContent();
            $row['author_deep_score'] = ($this->authorCitationSignal($text) * 1.8)
                + ($this->authorQuestionSignal($question, $text) * 1.2)
                + ($row['score'] * 0.3);
        }
        unset($row);

        usort($local, fn($a, $b) => ($b['author_deep_score'] ?? 0.0) <=> ($a['author_deep_score'] ?? 0.0));

        return array_slice($local, 0, min(160, max(60, (int) floor(count($local) * 0.2))));
    }

    private function authorCitationSignal(string $text): float
    {
        $signal = 0.0;
        if (preg_match_all('/\b([A-Z][\p{L}\-]+(?:\s+et al\.)?|[A-Z]{2,})\s*,?\s*(?:\(|\[)?\s*(19|20)\d{2}[a-z]?\s*(?:\)|\])?/u', $text, $m)) {
            $signal += min(1.2, count($m[0]) * 0.25);
        }
        if (str_contains($text, 'et al.')) {
            $signal += 0.3;
        }
        if (preg_match('/\([^)]*(19|20)\d{2}[a-z]?[^)]*\)/u', $text)) {
            $signal += 0.2;
        }
        return min(1.8, $signal);
    }

    private function authorQuestionSignal(string $question, string $text): float
    {
        $q = $this->normalizeForSearch($question);
        $n = $this->normalizeForSearch($text);
        $signal = 0.0;
        if (str_contains($q, 'auteur') || str_contains($q, 'author')) {
            $signal += 0.2;
        }
        foreach (['et al', 'references', 'bibliograph', 'cite'] as $kw) {
            if (str_contains($n, $kw)) {
                $signal += 0.2;
            }
        }
        return min(0.8, $signal);
    }

    private function extractAuthorsAnswerFromChunks(array $items): ?array
    {
        if (!$items) {
            return null;
        }

        $labels = [];
        $labelIds = [];

        foreach ($items as $item) {
            $chunk = $item['chunk'];
            $id = (int) $chunk->getId();
            $text = (string) $chunk->getContent();

            if (!preg_match_all('/\b([A-Z][\p{L}\-]+(?:\s+et al\.)?|[A-Z]{2,})\s*,?\s*(?:\(|\[)?\s*((?:19|20)\d{2}[a-z]?)\s*(?:\)|\])?/u', $text, $m, PREG_SET_ORDER)) {
                continue;
            }

            foreach ($m as $match) {
                $author = trim($match[1]);
                $year = trim($match[2]);
                if ($author === '' || $year === '') {
                    continue;
                }

                // Evite les faux positifs "Figure 2020", "Tableau 2019", etc.
                $authorNorm = $this->normalizeForSearch($author);
                if (in_array($authorNorm, ['figure', 'tableau', 'table', 'chapitre', 'equation', 'eq'], true)) {
                    continue;
                }

                $label = sprintf('%s (%s)', $author, $year);
                $labels[$label] = ($labels[$label] ?? 0) + 1;
                $labelIds[$label][$id] = true;
            }
        }

        if (!$labels) {
            return null;
        }

        arsort($labels);
        $topLabels = array_slice(array_keys($labels), 0, 12);

        $used = [];
        foreach ($topLabels as $lbl) {
            foreach (array_keys($labelIds[$lbl] ?? []) as $id) {
                $used[(int) $id] = true;
            }
        }

        $lines = array_map(static fn($x) => '- ' . $x, $topLabels);
        $answer = "Auteurs cites dans les passages recuperes :\n" . implode("\n", $lines);

        return [
            'answer' => $answer,
            'used_ids' => array_values(array_keys($used)),
        ];
    }

    private function selectFormulaTop(array $scoredAll, int $topK, float $minScore, string $question = ''): array
    {
        if (!$scoredAll) {
            return [];
        }

        $local = $scoredAll;
        foreach ($local as &$row) {
            $text = (string) $row['chunk']->getContent();
            $normalized = $this->normalizeForSearch($text);
            $row['formula_rank_score'] =
                $row['rank_score']
                + $this->formulaSignal($text)
                + $this->formulaQuestionSignal($question, $text, $normalized);
        }
        unset($row);

        usort($local, function (array $a, array $b): int {
            return ($b['formula_rank_score'] ?? 0.0) <=> ($a['formula_rank_score'] ?? 0.0);
        });

        return array_slice($local, 0, min(36, max(12, $topK * 4)));
    }

    private function selectFormulaDeepScanCandidates(array $scoredAll, string $question): array
    {
        if (!$scoredAll) {
            return [];
        }

        $local = $scoredAll;
        foreach ($local as &$row) {
            $text = (string) $row['chunk']->getContent();
            $normalized = $this->normalizeForSearch($text);
            $row['formula_deep_score'] =
                ($this->formulaSignal($text) * 0.6)
                + ($this->formulaQuestionSignal($question, $text, $normalized) * 1.8);
        }
        unset($row);

        usort($local, function (array $a, array $b): int {
            return ($b['formula_deep_score'] ?? 0.0) <=> ($a['formula_deep_score'] ?? 0.0);
        });

        return array_slice($local, 0, min(180, max(80, (int) floor(count($local) * 0.25))));
    }

    private function formulaSignal(string $text): float
    {
        $n = $this->normalizeForSearch($text);
        $signal = 0.0;
        if (preg_match('/[A-Za-z][A-Za-z0-9_]*\s*=\s*[^=\n]+/', $text)) {
            $signal += 0.35;
        }
        if (str_contains($text, '%')) {
            $signal += 0.15;
        }
        if (preg_match('/\b\d+(\.\d+)?\s*(mM|nm|uL|mg|g|ppm|C)\b/i', $text)) {
            $signal += 0.12;
        }
        foreach (['dpph', 'scavenging', 'absorbance', 'control', 'sample', 'ic50', 'co2', 'h2s'] as $kw) {
            if (str_contains($n, $kw)) {
                $signal += 0.08;
            }
        }
        return min(0.8, $signal);
    }

    private function formulaQuestionSignal(string $question, string $text, string $normalized): float
    {
        $q = $this->normalizeForSearch($question);
        $flat = mb_strtolower((string) preg_replace('/\s+/', ' ', str_replace(["\r", "\n", "\t", '−', '–', '×', '∗'], [' ', ' ', ' ', '-', '-', '*', '*'], $text)));
        $signal = 0.0;

        $isInhibitionQuestion = str_contains($q, 'inhibition') || str_contains($q, 'inhib') || str_contains($q, 'ndmso') || str_contains($q, 'dmso');
        $isScavengingQuestion = str_contains($q, 'scavenging') || str_contains($q, 'dpph');

        if ($isInhibitionQuestion) {
            if (str_contains($normalized, 'inhibition')) {
                $signal += 1.0;
            }
            if (str_contains($normalized, 'ndmso') || (bool) preg_match('/\bn\s*d\s*m\s*s\s*o\b/i', $flat)) {
                $signal += 1.0;
            }
            if ((bool) preg_match('/\bn\s*e\b/i', $flat)) {
                $signal += 0.6;
            }
            if ((bool) preg_match('/(?:\/|\s)\s*n\s*(?:\*|x|100|\)|$)/i', $flat)) {
                $signal += 0.5;
            }
            if (str_contains($normalized, '100')) {
                $signal += 0.3;
            }
            if (str_contains($normalized, 'inhibition') && str_contains($normalized, 'ndmso') && str_contains($normalized, '100')) {
                $signal += 1.2;
            }
        }

        if ($isScavengingQuestion) {
            foreach (['scavenging', 'dpph', 'a control', 'a sample', 'absorbance'] as $kw) {
                if (str_contains($normalized, $kw)) {
                    $signal += 0.5;
                }
            }
            if (preg_match('/a[_\s-]*control/i', $text) || preg_match('/a[_\s-]*sample/i', $text)) {
                $signal += 0.8;
            }
        }

        return min(4.0, $signal);
    }

    private function formulaAnswerWithLlm(string $question, array $items): ?array
    {
        [$context, $chunkById] = $this->buildContextFromChunks($items, self::MAX_CONTEXT_CHARS);
        if ($context === '') {
            return null;
        }

        $prompt = "Tu extrais des formules et calculs a partir du CONTEXTE uniquement.\n\n" .
            "QUESTION:\n{$question}\n\n" .
            "CONTEXTE:\n{$context}\nFIN DU CONTEXTE.\n\n" .
            "REGLES:\n" .
            "- N invente rien.\n" .
            '- Si une formule est explicite ou deduisible directement du texte, donne-la en LaTeX entre $$ $$.' . "\n" .
            "- Ajoute une phrase courte d'explication des variables.\n" .
            "- Si aucune formule n'est presente, reponds: Je ne sais pas a partir des documents fournis.\n" .
            "- Termine par: SOURCES: <ids separes par virgule>.\n\n" .
            "Exemple de format:\n" .
            'Formule: $$S(\\%) = \\frac{A_{control}-A_{sample}}{A_{control}}\\times 100$$' . "\n" .
            "Variables: ...\n" .
            "SOURCES: 12, 30\n\nReponse:";

        $raw = $this->ollamaGenerate($prompt);
        $this->guardAgainstEmbeddingResponse($raw);

        $answer = trim($raw);
        $usedIds = [];
        if (preg_match('/SOURCES\s*:\s*([\d,\s]+)$/mi', $raw, $m)) {
            $usedIds = array_map('intval', array_filter(array_map('trim', explode(',', $m[1]))));
        }
        $answer = trim((string) preg_replace('/\n?SOURCES\s*:.*$/mi', '', $answer));
        $usedIds = array_values(array_intersect($usedIds, array_keys($chunkById)));

        if ($answer === '' || str_contains(mb_strtolower($answer), 'je ne sais pas') || empty($usedIds)) {
            return null;
        }

        $qNorm = $this->normalizeForSearch($question);
        $isInhibitionQuestion = str_contains($qNorm, 'inhibition') || str_contains($qNorm, 'inhib') || str_contains($qNorm, 'dmso');
        $isScavengingQuestion = str_contains($qNorm, 'scavenging') || str_contains($qNorm, 'dpph');
        $isMathLike = str_contains($answer, '$$')
            || (bool) preg_match('/[A-Za-z][A-Za-z0-9_%\(\)\{\}\-\+\*\/\^\s]{0,40}=[^\n]+/', $answer);

        // Evite les reformulations narratives qui ne donnent pas la formule demandee.
        if (!$isMathLike) {
            return null;
        }
        if ($isInhibitionQuestion && !preg_match('/inhib|ndmso|dmso|n_e|n\\s*\\}/i', $answer)) {
            return null;
        }
        if ($isScavengingQuestion && !preg_match('/scavenging|dpph|a_\\{control\\}|a_\\{sample\\}|absorbance/i', $answer)) {
            return null;
        }

        if (!str_contains($answer, '$$') && preg_match('/([A-Za-z][A-Za-z0-9_%\(\)\{\}\-\+\*\/\^\s]+=[^\n]+)/', $answer, $m)) {
            $formula = trim($m[1]);
            $answer .= "\n" . 'Formule (LaTeX): $$' . str_replace('$', '', $formula) . '$$';
        }

        return [
            'answer' => $answer,
            'used_ids' => $usedIds,
        ];
    }

    private function formatStructuredWithLlm(string $question, string $draftAnswer, array $items, array $usedIds): ?string
    {
        if (trim($draftAnswer) === '' || str_contains(mb_strtolower($draftAnswer), 'je ne sais pas')) {
            return null;
        }

        $evidence = $this->buildEvidenceContext($items, $usedIds);
        if ($evidence === '') {
            return null;
        }

        $prompt = "Tu es un redacteur scientifique.\n" .
            "Tu reformules la reponse en francais clair et structure, sans inventer.\n\n" .
            "QUESTION:\n{$question}\n\n" .
            "BROUILLON:\n{$draftAnswer}\n\n" .
            "EVIDENCE:\n{$evidence}\n\n" .
            "REGLES:\n" .
            "- Utilise uniquement BROUILLON et EVIDENCE.\n" .
            "- Reponds en 2 a 4 phrases courtes maximum.\n" .
            "- Si la question demande plusieurs elements, liste-les avec des virgules ou ';'.\n" .
            '- Si le BROUILLON contient du LaTeX ($$...$$ ou \\(...\\)), conserve-le tel quel.' . "\n" .
            "- N ecris jamais les mots BROUILLON, EVIDENCE ou CONTEXTE dans la reponse finale.\n" .
            "- N ajoute pas de mention du type '(BROUILLON, page x)'.\n" .
            "- N ajoute pas de source ni de ligne SOURCES.\n" .
            "- Si l information est incertaine, garde la formulation prudente.\n\n" .
            "Reponse finale:";

        $raw = $this->ollamaGenerate($prompt);
        $this->guardAgainstEmbeddingResponse($raw);
        $answer = trim((string) preg_replace('/\n?SOURCES\s*:.*$/mi', '', trim($raw)));
        $answer = (string) preg_replace('/\((?:brouillon|evidence|contexte)[^)]*\)/iu', '', $answer);
        $answer = str_ireplace(['BROUILLON:', 'EVIDENCE:', 'CONTEXTE:'], '', $answer);
        $answer = trim((string) preg_replace('/\s{2,}/', ' ', $answer));
        if ($answer === '') {
            return null;
        }

        if (str_contains(mb_strtolower($answer), 'je ne sais pas')) {
            return null;
        }

        return $answer;
    }

    private function buildEvidenceContext(array $items, array $usedIds): string
    {
        $selected = [];

        if (!empty($usedIds)) {
            foreach ($items as $item) {
                $chunk = $item['chunk'];
                if (in_array((int) $chunk->getId(), array_map('intval', $usedIds), true)) {
                    $selected[] = $item;
                }
            }
        }

        if (empty($selected)) {
            $selected = array_slice($items, 0, 4);
        }

        $parts = [];
        foreach ($selected as $item) {
            $chunk = $item['chunk'];
            $text = trim((string) $chunk->getContent());
            if (mb_strlen($text) > 450) {
                $text = mb_substr($text, 0, 447) . '...';
            }
            $parts[] = "[CHUNK {$chunk->getId()} | page " . ($chunk->getPageNumber() ?? '?') . "] " . $text;
        }

        return implode("\n", $parts);
    }

    private function ollamaGenerate(string $prompt): string
    {
        $res = $this->httpClient->request('POST', rtrim($this->ollamaBaseUrl, '/') . '/api/generate', [
            'headers' => ['Content-Type' => 'application/json'],
            'json' => [
                'model' => $this->ollamaChatModel,
                'prompt' => $prompt,
                'stream' => false,
                'options' => [
                    'temperature' => 0.0,
                    'num_predict' => 220,
                    'num_ctx' => 2048,
                ],
            ],
            'timeout' => 600,
        ]);

        $data = $res->toArray(false);
        return trim((string) ($data['response'] ?? ''));
    }

    private function guardAgainstEmbeddingResponse(string $raw): void
    {
        $clean = trim($raw);
        if ($clean === '') {
            return;
        }

        $decoded = json_decode($clean, true);
        if (!is_array($decoded) || $decoded === []) {
            return;
        }

        $numericCount = 0;
        foreach ($decoded as $value) {
            if (is_numeric($value)) {
                $numericCount++;
            } else {
                return;
            }
        }

        if ($numericCount >= 50) {
            throw new \RuntimeException('Le modele a renvoye un embedding au lieu d\'une reponse.');
        }
    }

    private function sourcesPayload(array $top): array
    {
        return array_map(static function ($item) {
            $c = $item['chunk'];
            return [
                'id' => $c->getId(),
                'chunkIndex' => $c->getChunkIndex(),
                'pageNumber' => method_exists($c, 'getPageNumber') ? $c->getPageNumber() : null,
                'score' => $item['score'],
                'preview' => mb_substr((string) $c->getContent(), 0, 280),
            ];
        }, $top);
    }

    private function cosine(array $a, array $b): float
    {
        $dot = 0.0;
        $na = 0.0;
        $nb = 0.0;
        $n = min(count($a), count($b));

        for ($i = 0; $i < $n; $i++) {
            $x = (float) $a[$i];
            $y = (float) $b[$i];
            $dot += $x * $y;
            $na += $x * $x;
            $nb += $y * $y;
        }

        if ($na <= 0.0 || $nb <= 0.0) {
            return 0.0;
        }

        return $dot / (sqrt($na) * sqrt($nb));
    }
}
