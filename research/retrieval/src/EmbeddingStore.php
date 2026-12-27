<?php

declare(strict_types=1);

namespace Minspec\Symantics\Research\Retrieval;

use JsonException;
use RuntimeException;

/**
 * Loads and verifies frozen real Ollama embeddings with strict digest and
 * dimension provenance checks. Never synthesizes random or mock vectors.
 */
final class EmbeddingStore
{
    /**
     * @param array<string, mixed> $provenance
     * @param array<string, list<float>> $documentVectors
     * @param array<string, list<float>> $queryVectors
     */
    private function __construct(
        public readonly array $provenance,
        public readonly array $documentVectors,
        public readonly array $queryVectors,
        public readonly int $dimensions,
    ) {
    }

    /**
     * @param list<array<string, mixed>> $documents
     * @param list<array<string, mixed>> $queries
     */
    public static function loadFrozen(
        string $frozenPath,
        string $corpusPath,
        string $queriesPath,
        array $documents,
        array $queries,
    ): self {
        if (!is_file($frozenPath)) {
            throw new RuntimeException('Frozen embeddings snapshot not found: ' . $frozenPath);
        }

        $raw = file_get_contents($frozenPath);
        if (!is_string($raw)) {
            throw new RuntimeException('Unable to read frozen embeddings snapshot: ' . $frozenPath);
        }

        try {
            $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new RuntimeException('Invalid JSON in frozen embeddings snapshot: ' . $e->getMessage(), 0, $e);
        }

        if (!is_array($data)) {
            throw new RuntimeException('Frozen embeddings snapshot must decode to a JSON object.');
        }

        if (($data['random_vectors'] ?? false) === true) {
            throw new RuntimeException('Frozen embeddings snapshot is marked as random_vectors=true; refusing.');
        }

        $provider = is_string($data['provider'] ?? null) ? trim($data['provider']) : '';
        $model = is_string($data['model'] ?? null) ? trim($data['model']) : '';
        $modelDigest = is_string($data['model_digest'] ?? null)
            ? trim($data['model_digest'])
            : (is_string($data['model_revision'] ?? null) ? trim($data['model_revision']) : '');
        $dimensions = $data['dimensions'] ?? null;

        if ($provider === '' || $model === '' || $modelDigest === '' || !is_int($dimensions) || $dimensions < 1) {
            throw new RuntimeException('Frozen embeddings snapshot is missing required provenance (provider, model, model_digest, dimensions).');
        }

        $actualCorpusSha = hash_file('sha256', $corpusPath);
        $actualQueriesSha = hash_file('sha256', $queriesPath);
        if (!is_string($actualCorpusSha) || !is_string($actualQueriesSha)) {
            throw new RuntimeException('Unable to hash corpus or queries files.');
        }

        $recordedCorpusSha = is_string($data['corpus_sha256'] ?? null)
            ? trim($data['corpus_sha256'])
            : (is_string($data['corpus_digest'] ?? null) ? trim($data['corpus_digest']) : '');
        $recordedQueriesSha = is_string($data['queries_sha256'] ?? null) ? trim($data['queries_sha256']) : '';

        if ($recordedCorpusSha !== $actualCorpusSha) {
            throw new RuntimeException(sprintf(
                'Frozen embeddings corpus_sha256 mismatch: expected %s, got %s.',
                $actualCorpusSha,
                $recordedCorpusSha,
            ));
        }
        if ($recordedQueriesSha !== '' && $recordedQueriesSha !== $actualQueriesSha) {
            throw new RuntimeException(sprintf(
                'Frozen embeddings queries_sha256 mismatch: expected %s, got %s.',
                $actualQueriesSha,
                $recordedQueriesSha,
            ));
        }

        $rawDocs = is_array($data['documents'] ?? null) ? $data['documents'] : [];
        $rawQueries = is_array($data['queries'] ?? null) ? $data['queries'] : [];

        $docVectors = [];
        foreach ($documents as $doc) {
            $id = (string) $doc['id'];
            $entry = $rawDocs[$id] ?? null;
            $vec = is_array($entry) && is_array($entry['vector'] ?? null) ? $entry['vector'] : $entry;
            $docVectors[$id] = self::validateVector($vec, $dimensions, 'document:' . $id);
        }

        $queryVectors = [];
        foreach ($queries as $q) {
            $qid = (string) $q['id'];
            $entry = $rawQueries[$qid] ?? null;
            $vec = is_array($entry) && is_array($entry['vector'] ?? null) ? $entry['vector'] : $entry;
            $queryVectors[$qid] = self::validateVector($vec, $dimensions, 'query:' . $qid);
        }

        $provenance = [
            'available' => true,
            'mode' => 'frozen_snapshot',
            'provider' => $provider,
            'ollama_version' => is_string($data['ollama_version'] ?? null) ? $data['ollama_version'] : null,
            'model' => $model,
            'model_digest' => $modelDigest,
            'model_revision' => $modelDigest,
            'model_family' => is_string($data['model_family'] ?? null) ? $data['model_family'] : null,
            'parameter_size' => is_string($data['parameter_size'] ?? null) ? $data['parameter_size'] : null,
            'quantization_level' => is_string($data['quantization_level'] ?? null) ? $data['quantization_level'] : null,
            'dimensions' => $dimensions,
            'serialization' => is_string($data['serialization'] ?? null)
                ? $data['serialization']
                : DocumentSerializer::SERIALIZATION_FORMAT,
            'serialization_version' => is_string($data['serialization_version'] ?? null)
                ? $data['serialization_version']
                : DocumentSerializer::SERIALIZATION_VERSION,
            'corpus_digest' => $actualCorpusSha,
            'corpus_sha256' => $actualCorpusSha,
            'queries_sha256' => $actualQueriesSha,
            'generated_at' => is_string($data['generated_at'] ?? null) ? $data['generated_at'] : null,
            'frozen_snapshot_sha256' => hash_file('sha256', $frozenPath) ?: null,
            'random_vectors' => false,
        ];

        return new self($provenance, $docVectors, $queryVectors, $dimensions);
    }

    /**
     * @param list<array<string, mixed>> $documents
     * @param list<array<string, mixed>> $queries
     */
    public static function loadFromLiveOllama(
        string $ollamaHost,
        string $model,
        string $corpusPath,
        string $queriesPath,
        array $documents,
        array $queries,
    ): self {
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

        $docInputs = array_map(static fn (array $d): string => DocumentSerializer::serializeDocument($d), $documents);
        $queryInputs = array_map(static fn (array $q): string => DocumentSerializer::serializeQuery($q), $queries);

        $docVecList = $client->embed($model, $docInputs);
        $queryVecList = $client->embed($model, $queryInputs);

        $dimensions = count($docVecList[0] ?? []);
        if ($dimensions < 1) {
            throw new RuntimeException('Live Ollama returned empty vectors.');
        }

        $docVectors = [];
        foreach ($documents as $idx => $doc) {
            $id = (string) $doc['id'];
            $docVectors[$id] = self::validateVector($docVecList[$idx] ?? null, $dimensions, 'document:' . $id);
        }

        $queryVectors = [];
        foreach ($queries as $idx => $q) {
            $qid = (string) $q['id'];
            $queryVectors[$qid] = self::validateVector($queryVecList[$idx] ?? null, $dimensions, 'query:' . $qid);
        }

        $corpusSha = hash_file('sha256', $corpusPath) ?: '';
        $queriesSha = hash_file('sha256', $queriesPath) ?: '';
        $details = is_array($showInfo['details'] ?? null) ? $showInfo['details'] : [];

        $provenance = [
            'available' => true,
            'mode' => 'live_ollama',
            'provider' => 'ollama',
            'ollama_version' => $ollamaVersion,
            'model' => $model,
            'model_digest' => $modelDigest,
            'model_revision' => $modelDigest,
            'model_family' => is_string($details['family'] ?? null) ? $details['family'] : null,
            'parameter_size' => is_string($details['parameter_size'] ?? null) ? $details['parameter_size'] : null,
            'quantization_level' => is_string($details['quantization_level'] ?? null) ? $details['quantization_level'] : null,
            'dimensions' => $dimensions,
            'serialization' => DocumentSerializer::SERIALIZATION_FORMAT,
            'serialization_version' => DocumentSerializer::SERIALIZATION_VERSION,
            'corpus_digest' => $corpusSha,
            'corpus_sha256' => $corpusSha,
            'queries_sha256' => $queriesSha,
            'generated_at' => gmdate('c'),
            'random_vectors' => false,
        ];

        return new self($provenance, $docVectors, $queryVectors, $dimensions);
    }

    /**
     * @return list<float>
     */
    private static function validateVector(mixed $raw, int $expectedDimensions, string $label): array
    {
        if (!is_array($raw) || count($raw) !== $expectedDimensions) {
            throw new RuntimeException(sprintf(
                'Vector for "%s" is missing or does not match expected dimension %d.',
                $label,
                $expectedDimensions,
            ));
        }

        $floats = [];
        $normSq = 0.0;
        foreach ($raw as $component) {
            if (!is_int($component) && !is_float($component)) {
                throw new RuntimeException(sprintf('Non-numeric vector component in "%s".', $label));
            }
            $val = (float) $component;
            if (is_nan($val) || is_infinite($val)) {
                throw new RuntimeException(sprintf('Non-finite vector component in "%s".', $label));
            }
            $floats[] = $val;
            $normSq += $val * $val;
        }

        if ($normSq <= 0.0) {
            throw new RuntimeException(sprintf('Zero-norm vector encountered for "%s".', $label));
        }

        return $floats;
    }
}
