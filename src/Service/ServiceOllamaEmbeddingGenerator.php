<?php

namespace App\Service;

use LLPhant\Embeddings\EmbeddingGenerator\EmbeddingGeneratorInterface;
use LLPhant\Embeddings\Document;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class ServiceOllamaEmbeddingGenerator implements EmbeddingGeneratorInterface
{
    /**
     * Ollama embedding vector size depends on the model.
     * Example: nomic-embed-text -> 768
     * If you use another model, set $embeddingLength accordingly.
     */
public function __construct(
    private HttpClientInterface $httpClient,
    private string $baseUrl = 'http://ollama:11434',  // ← ou via %env(OLLAMA_BASE_URL)%
    private string $model = 'nomic-embed-text',
    private int $embeddingLength = 768
) {}

    /* =====================
       REQUIRED BY INTERFACE
       ===================== */

    public function embedText(string $text): array
    {
        return $this->callOllamaEmbedding($text);
    }

    public function embedDocument(Document $document): Document
    {
        $document->embedding = $this->callOllamaEmbedding($document->content);
        return $document;
    }

    public function getEmbeddingLength(): int
    {
        return $this->embeddingLength;
    }

    /* =====================
       OPTIONAL CONVENIENCE
       ===================== */

    public function embedDocuments(array $documents): array
    {
        foreach ($documents as $document) {
            $this->embedDocument($document);
        }

        return $documents;
    }

    public function embedQuery(string $query): array
    {
        return $this->embedText($query);
    }

    /* =====================
       INTERNAL
       ===================== */

   private function callOllamaEmbedding(string $input): array
{
    $input = trim($input);
    if ($input === '') {
        return array_fill(0, $this->embeddingLength, 0.0);
    }

    // Nouvel endpoint Ollama (v0.1.26+)
    // POST /api/embed  { "model": "...", "input": "..." }
    $response = $this->httpClient->request('POST', rtrim($this->baseUrl, '/') . '/api/embed', [
        'headers' => [
            'Content-Type' => 'application/json',
        ],
        'json' => [
            'model' => $this->model,
            'input' => $input,
        ],
        'timeout' => 60,
    ]);

    $data = $response->toArray(false);

    // Le nouveau endpoint retourne "embeddings" (pluriel, tableau de tableaux)
    if (!isset($data['embeddings'][0]) || !is_array($data['embeddings'][0])) {
        throw new \RuntimeException('Réponse Ollama invalide (embedding manquant). Réponse : ' . json_encode($data));
    }

    if ($this->embeddingLength <= 0) {
        $this->embeddingLength = count($data['embeddings'][0]);
    }

    return $data['embeddings'][0];
}
}
