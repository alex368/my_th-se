#!/usr/bin/env php
<?php
// debug_ask.php — place à la racine, exécuter dans le conteneur
// Usage: docker compose exec php php debug_ask.php

// Bootstrap Symfony
require_once __DIR__ . '/vendor/autoload.php';

use Symfony\Component\Dotenv\Dotenv;
(new Dotenv())->bootEnv(__DIR__ . '/.env');

$kernel = new \App\Kernel($_SERVER['APP_ENV'] ?? 'dev', (bool)($_SERVER['APP_DEBUG'] ?? true));
$kernel->boot();
$container = $kernel->getContainer();

$em      = $container->get('doctrine')->getManager();
$service = $container->get(\App\Service\BookRagStrictQaService::class);

// ── Patch: on intercepte ollamaGenerate via réflexion ──────────────────────
$ref      = new ReflectionClass($service);
$urlProp  = $ref->getProperty('ollamaBaseUrl');
$urlProp->setAccessible(true);
$modelProp = $ref->getProperty('ollamaChatModel');
$modelProp->setAccessible(true);

echo "ollamaBaseUrl  : " . $urlProp->getValue($service) . "\n";
echo "ollamaChatModel: " . $modelProp->getValue($service) . "\n\n";

// ── Appel direct ollamaGenerate ────────────────────────────────────────────
$genMethod = $ref->getMethod('ollamaGenerate');
$genMethod->setAccessible(true);

// Reconstruit un mini-contexte
$bookRagChunkRepo = $em->getRepository(\App\Entity\BookRagChunk::class);
$bookRef = $em->getReference(\App\Entity\Book::class, 1);
$chunks  = $bookRagChunkRepo->findBy(['book' => $bookRef], ['chunkIndex' => 'ASC'], 3);

$context = '';
foreach ($chunks as $c) {
    $page    = $c->getPageNumber();
    $pageTxt = $page ? "page={$page}" : "page=?";
    $context .= "=== CHUNK [chunk:{$c->getId()}] (index={$c->getChunkIndex()}, {$pageTxt}) ===\n";
    $context .= $c->getContent() . "\n\n";
}

$q      = "qu'est ce que le sargasse";
$prompt = <<<PROMPT
Tu es un assistant expert. Réponds UNIQUEMENT à partir du CONTEXTE fourni.

CONTEXTE:
{$context}

QUESTION:
{$q}

RÈGLES ABSOLUES :
- Utilise exclusivement les informations du CONTEXTE.
- N'invente rien, n'extrapose pas, n'utilise pas de connaissances externes.
- Si la réponse ne se trouve pas dans le CONTEXTE, mets exactement "Je ne sais pas à partir des documents fournis." dans le champ "answer".
- Dans "used_chunk_ids", liste UNIQUEMENT les IDs des chunks que tu as réellement utilisés pour répondre (entiers, pas de crochets).

Réponds UNIQUEMENT avec ce JSON valide sur UNE SEULE LIGNE, sans markdown, sans texte avant ou après :
{"answer":"ta réponse complète ici","used_chunk_ids":[143,228]}

IMPORTANT: "answer" et "used_chunk_ids" doivent être dans le MÊME objet JSON, sur une seule ligne.
PROMPT;

echo "=== PROMPT (début) ===\n";
echo mb_substr($prompt, 0, 500) . "\n...\n\n";

$raw = $genMethod->invoke($service, $prompt);

echo "=== RAW LLM OUTPUT ===\n";
var_dump($raw);
echo "\n";

// Parser
$cleaned = preg_replace('/^```json\s*|^```\s*|```$/m', '', trim($raw));
$cleaned = trim($cleaned);
$decoded = json_decode($cleaned, true);

if (json_last_error() !== JSON_ERROR_NONE) {
    echo "❌ JSON direct invalide: " . json_last_error_msg() . "\n";
    echo "Tentative merge multi-lignes...\n";
    $lines  = array_filter(array_map('trim', explode("\n", $cleaned)));
    $merged = [];
    foreach ($lines as $line) {
        $part = json_decode($line, true);
        if (json_last_error() === JSON_ERROR_NONE && is_array($part)) {
            $merged = array_merge($merged, $part);
        }
    }
    $decoded = $merged ?: null;
}

echo "=== DECODED ===\n";
var_dump($decoded);

echo "\n=== RÉSULTAT FINAL ===\n";
if (!empty($decoded['answer'])) {
    echo "answer     : " . $decoded['answer'] . "\n";
    echo "chunk_ids  : " . json_encode($decoded['used_chunk_ids'] ?? []) . "\n";
} else {
    echo "❌ Pas de réponse parseable\n";
}