#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * SYM-15 Retrieval Comparison Benchmark (FTS5, Vector, Hybrid, Hybrid+Graph)
 * using Symfony AI Store SQLite bridge and verified local Ollama embeddings.
 *
 * Strictly blinded: never reads answer-key.json.
 *
 * Usage:
 *   php research/retrieval/bin/benchmark.php \
 *     --corpus=tests/fixtures/sym15-retrieval/documents.json \
 *     --queries=tests/fixtures/sym15-retrieval/queries.json \
 *     [--embeddings=research/retrieval/data/frozen-embeddings.json] \
 *     [--ollama-host=http://127.0.0.1:11434] \
 *     [--model=all-minilm] \
 *     [--disable-embeddings] \
 *     [--symantics-bin=/path/to/vendor/bin/symantics] \
 *     [--workspace=/path/to/workspace] \
 *     [--out=/path/to/report.json]
 */

$autoload = dirname(__DIR__) . '/vendor/autoload.php';
if (!is_file($autoload)) {
    fwrite(STDERR, "Missing research/retrieval/vendor/autoload.php. Run composer install in research/retrieval/.\n");
    exit(2);
}
require $autoload;

use Minspec\Symantics\Research\Retrieval\BenchmarkRunner;
use Minspec\Symantics\Research\Retrieval\EmbeddingStore;

$options = getopt('', [
    'corpus:',
    'queries:',
    'embeddings::',
    'ollama-host::',
    'model::',
    'disable-embeddings',
    'symantics-bin::',
    'workspace::',
    'out::',
]);

$corpusPath = is_string($options['corpus'] ?? null) ? $options['corpus'] : '';
$queriesPath = is_string($options['queries'] ?? null) ? $options['queries'] : '';
$outPath = is_string($options['out'] ?? null) ? $options['out'] : null;
$disableEmbeddings = array_key_exists('disable-embeddings', $options);
$symanticsBin = is_string($options['symantics-bin'] ?? null) ? $options['symantics-bin'] : null;
$workspaceDir = is_string($options['workspace'] ?? null) ? $options['workspace'] : null;
$ollamaHost = is_string($options['ollama-host'] ?? null) ? trim($options['ollama-host']) : '';
$model = is_string($options['model'] ?? null) && trim($options['model']) !== '' ? trim($options['model']) : 'all-minilm';
$embeddingsPath = is_string($options['embeddings'] ?? null) && trim($options['embeddings']) !== ''
    ? trim($options['embeddings'])
    : dirname(__DIR__) . '/data/frozen-embeddings.json';

if ($corpusPath === '' || $queriesPath === '') {
    fwrite(STDERR, "Required flags: --corpus=PATH --queries=PATH\n");
    exit(2);
}

if (!is_file($corpusPath) || !is_file($queriesPath)) {
    fwrite(STDERR, "Corpus or queries file does not exist.\n");
    exit(2);
}

try {
    /** @var array<string, mixed> $corpus */
    $corpus = json_decode((string) file_get_contents($corpusPath), true, 512, JSON_THROW_ON_ERROR);
    /** @var array<string, mixed> $queries */
    $queries = json_decode((string) file_get_contents($queriesPath), true, 512, JSON_THROW_ON_ERROR);

    $docsList = is_array($corpus['documents'] ?? null) ? array_values($corpus['documents']) : [];
    $queryList = is_array($queries['queries'] ?? null) ? array_values($queries['queries']) : [];

    $embeddingStore = null;
    if (!$disableEmbeddings) {
        if ($ollamaHost !== '') {
            $embeddingStore = EmbeddingStore::loadFromLiveOllama(
                ollamaHost: $ollamaHost,
                model: $model,
                corpusPath: $corpusPath,
                queriesPath: $queriesPath,
                documents: $docsList,
                queries: $queryList,
            );
        } elseif (is_file($embeddingsPath)) {
            $embeddingStore = EmbeddingStore::loadFrozen(
                frozenPath: $embeddingsPath,
                corpusPath: $corpusPath,
                queriesPath: $queriesPath,
                documents: $docsList,
                queries: $queryList,
            );
        } else {
            throw new RuntimeException('Missing frozen embeddings snapshot at ' . $embeddingsPath . ' and no --ollama-host specified.');
        }
    }

    $runner = new BenchmarkRunner();
    $report = $runner->run(
        corpusPath: $corpusPath,
        queriesPath: $queriesPath,
        corpusPayload: $corpus,
        queriesPayload: $queries,
        disableEmbeddings: $disableEmbeddings,
        embeddingStore: $embeddingStore,
        symanticsBin: $symanticsBin,
        workspaceDir: $workspaceDir,
    );

    $encoded = json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";

    if ($outPath !== null && trim($outPath) !== '') {
        $outDir = dirname($outPath);
        if (!is_dir($outDir)) {
            mkdir($outDir, 0775, true);
        }
        file_put_contents($outPath, $encoded);
    }

    echo $encoded;
} catch (Throwable $e) {
    fwrite(STDERR, 'Benchmark error: ' . $e->getMessage() . "\n");
    exit(1);
}
