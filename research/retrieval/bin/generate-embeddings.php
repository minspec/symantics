#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Generates a deterministic frozen snapshot of real local Ollama embeddings
 * for the blinded SYM-15 corpus and query files, capturing full provenance
 * (model digest/revision from /api/show + /api/tags, dimensions, serialization
 * format, corpus & query SHA-256 digests, and timestamp).
 *
 * Usage:
 *   php research/retrieval/bin/generate-embeddings.php \
 *     --corpus=tests/fixtures/sym15-retrieval/documents.json \
 *     --queries=tests/fixtures/sym15-retrieval/queries.json \
 *     --out=research/retrieval/data/frozen-embeddings.json \
 *     --ollama-host=http://127.0.0.1:11439 \
 *     --model=all-minilm
 */

$autoload = dirname(__DIR__) . '/vendor/autoload.php';
if (!is_file($autoload)) {
    fwrite(STDERR, "Missing research/retrieval/vendor/autoload.php. Run composer install in research/retrieval/.\n");
    exit(2);
}
require $autoload;

use Minspec\Symantics\Research\Retrieval\DocumentSerializer;
use Minspec\Symantics\Research\Retrieval\OllamaClient;

$options = getopt('', [
    'corpus:',
    'queries:',
    'out:',
    'ollama-host::',
    'model::',
]);

$corpusPath = is_string($options['corpus'] ?? null) ? $options['corpus'] : '';
$queriesPath = is_string($options['queries'] ?? null) ? $options['queries'] : '';
$outPath = is_string($options['out'] ?? null) ? $options['out'] : '';
$ollamaHost = is_string($options['ollama-host'] ?? null)
    ? $options['ollama-host']
    : (getenv('OLLAMA_HOST') ?: 'http://127.0.0.1:11434');
$model = is_string($options['model'] ?? null) && trim($options['model']) !== ''
    ? trim($options['model'])
    : 'all-minilm';

if ($corpusPath === '' || $queriesPath === '' || $outPath === '') {
    fwrite(STDERR, "Required flags: --corpus=PATH --queries=PATH --out=PATH [--ollama-host=URL] [--model=all-minilm]\n");
    exit(2);
}

if (!is_file($corpusPath) || !is_file($queriesPath)) {
    fwrite(STDERR, "Corpus or queries file not found.\n");
    exit(2);
}

/** @var array<string, mixed> $corpus */
$corpus = json_decode((string) file_get_contents($corpusPath), true, 512, JSON_THROW_ON_ERROR);
/** @var array<string, mixed> $queries */
$queries = json_decode((string) file_get_contents($queriesPath), true, 512, JSON_THROW_ON_ERROR);

$docs = is_array($corpus['documents'] ?? null) ? $corpus['documents'] : [];
$queryList = is_array($queries['queries'] ?? null) ? $queries['queries'] : [];
if ($docs === [] || $queryList === []) {
    fwrite(STDERR, "Corpus documents or queries list is empty.\n");
    exit(2);
}

$corpusSha256 = hash_file('sha256', $corpusPath);
$queriesSha256 = hash_file('sha256', $queriesPath);
if (!is_string($corpusSha256) || !is_string($queriesSha256)) {
    fwrite(STDERR, "Unable to hash corpus or queries file.\n");
    exit(2);
}

$client = new OllamaClient($ollamaHost);
$ollamaVersion = $client->getVersion();
$showInfo = $client->showModel($model);
$tagInfo = $client->findModelTag($model);

$modelDigest = '';
if (is_array($tagInfo) && is_string($tagInfo['digest'] ?? null) && trim($tagInfo['digest']) !== '') {
    $modelDigest = trim($tagInfo['digest']);
} elseif (is_string($showInfo['digest'] ?? null) && trim($showInfo['digest']) !== '') {
    $modelDigest = trim($showInfo['digest']);
}
if ($modelDigest === '') {
    $modelDigest = 'sha256:' . hash('sha256', json_encode($showInfo['model_info'] ?? $showInfo, JSON_THROW_ON_ERROR));
}

$modelDetails = is_array($showInfo['details'] ?? null) ? $showInfo['details'] : [];
$modelInfo = is_array($showInfo['model_info'] ?? null) ? $showInfo['model_info'] : [];

$docIds = [];
$docInputs = [];
foreach ($docs as $doc) {
    $docIds[] = (string) $doc['id'];
    $docInputs[] = DocumentSerializer::serializeDocument($doc);
}

$queryIds = [];
$queryInputs = [];
foreach ($queryList as $q) {
    $queryIds[] = (string) $q['id'];
    $queryInputs[] = DocumentSerializer::serializeQuery($q);
}

$t0 = hrtime(true);
$docVectors = $client->embed($model, $docInputs);
$queryVectors = $client->embed($model, $queryInputs);
$elapsedMs = round((hrtime(true) - $t0) / 1_000_000, 3);

$dimensions = count($docVectors[0]);
$docMap = [];
foreach ($docIds as $idx => $id) {
    if (count($docVectors[$idx]) !== $dimensions) {
        throw new RuntimeException(sprintf('Dimension mismatch for document "%s".', $id));
    }
    $docMap[$id] = [
        'text_sha256' => hash('sha256', $docInputs[$idx]),
        'vector' => $docVectors[$idx],
    ];
}

$queryMap = [];
foreach ($queryIds as $idx => $id) {
    if (count($queryVectors[$idx]) !== $dimensions) {
        throw new RuntimeException(sprintf('Dimension mismatch for query "%s".', $id));
    }
    $queryMap[$id] = [
        'text_sha256' => hash('sha256', $queryInputs[$idx]),
        'vector' => $queryVectors[$idx],
    ];
}

$snapshot = [
    'version' => 1,
    'provider' => 'ollama',
    'ollama_version' => $ollamaVersion,
    'model' => $model,
    'model_digest' => $modelDigest,
    'model_revision' => $modelDigest,
    'model_family' => is_string($modelDetails['family'] ?? null) ? $modelDetails['family'] : null,
    'parameter_size' => is_string($modelDetails['parameter_size'] ?? null) ? $modelDetails['parameter_size'] : null,
    'quantization_level' => is_string($modelDetails['quantization_level'] ?? null) ? $modelDetails['quantization_level'] : null,
    'architecture' => is_string($modelInfo['general.architecture'] ?? null) ? $modelInfo['general.architecture'] : null,
    'dimensions' => $dimensions,
    'random_vectors' => false,
    'serialization_version' => DocumentSerializer::SERIALIZATION_VERSION,
    'serialization' => DocumentSerializer::SERIALIZATION_FORMAT,
    'corpus_version' => (string) ($corpus['version'] ?? ''),
    'corpus_revision' => (string) ($corpus['revision'] ?? ''),
    'corpus_sha256' => $corpusSha256,
    'corpus_digest' => $corpusSha256,
    'queries_version' => (string) ($queries['version'] ?? ''),
    'queries_sha256' => $queriesSha256,
    'generated_at' => gmdate('c'),
    'generation_ms' => $elapsedMs,
    'document_count' => count($docMap),
    'query_count' => count($queryMap),
    'documents' => $docMap,
    'queries' => $queryMap,
];

$outDir = dirname($outPath);
if (!is_dir($outDir)) {
    mkdir($outDir, 0775, true);
}

$encoded = json_encode($snapshot, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
file_put_contents($outPath, $encoded);

echo json_encode([
    'ok' => true,
    'out' => $outPath,
    'provider' => 'ollama',
    'ollama_version' => $ollamaVersion,
    'model' => $model,
    'model_digest' => $modelDigest,
    'dimensions' => $dimensions,
    'corpus_sha256' => $corpusSha256,
    'queries_sha256' => $queriesSha256,
    'document_count' => count($docMap),
    'query_count' => count($queryMap),
    'generation_ms' => $elapsedMs,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
