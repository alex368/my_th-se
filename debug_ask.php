<?php
$baseUrl = 'http://ollama:11434';
$model   = 'gemma3:1b';

// Simule le vrai prompt avec un chunk fictif
$context = "=== CHUNK [chunk:143] (index=142, page=61) ===\nLes sargasses sont des algues brunes flottantes du genre Sargassum.\n\n";
$q = "qu'est ce que le sargasse";

$prompt = "Tu es un assistant expert. Réponds UNIQUEMENT à partir du CONTEXTE fourni.\n\nCONTEXTE:\n{$context}\nQUESTION:\n{$q}\n\nRéponds UNIQUEMENT avec ce JSON valide sur UNE SEULE LIGNE, sans markdown :\n{\"answer\":\"ta réponse\",\"used_chunk_ids\":[143]}";

$ch = curl_init($baseUrl . '/api/generate');
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_POST           => true,
    CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
    CURLOPT_POSTFIELDS     => json_encode(['model' => $model, 'prompt' => $prompt, 'stream' => false, 'options' => ['temperature' => 0.0, 'num_predict' => 1024]]),
    CURLOPT_TIMEOUT        => 180,
]);
$response = curl_exec($ch);
curl_close($ch);

$data = json_decode($response, true);
$raw  = trim($data['response'] ?? '');

echo "=== RAW ===\n$raw\n\n";

$cleaned = preg_replace('/^```json\s*|^```\s*|```$/m', '', trim($raw));
$decoded = json_decode($cleaned, true);

if (json_last_error() !== JSON_ERROR_NONE) {
    echo "Split multi-lignes...\n";
    $merged = [];
    foreach (array_filter(array_map('trim', explode("\n", $cleaned))) as $line) {
        $part = json_decode($line, true);
        if (json_last_error() === JSON_ERROR_NONE) $merged = array_merge($merged, $part);
    }
    $decoded = $merged ?: null;
}

echo "=== PARSED ===\n";
var_dump($decoded);
