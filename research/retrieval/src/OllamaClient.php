<?php

declare(strict_types=1);

namespace Minspec\Symantics\Research\Retrieval;

use JsonException;
use RuntimeException;

/**
 * Minimal local HTTP client for Ollama's /api/embed, /api/show, /api/tags,
 * and /api/version endpoints with strict provenance capture.
 */
final class OllamaClient
{
    private readonly string $baseUrl;

    public function __construct(string $host = 'http://127.0.0.1:11434')
    {
        $trimmed = rtrim(trim($host), '/');
        if ($trimmed === '') {
            $trimmed = 'http://127.0.0.1:11434';
        }
        if (!str_starts_with($trimmed, 'http://') && !str_starts_with($trimmed, 'https://')) {
            $trimmed = 'http://' . $trimmed;
        }
        $this->baseUrl = $trimmed;
    }

    public function getBaseUrl(): string
    {
        return $this->baseUrl;
    }

    public function getVersion(): ?string
    {
        try {
            $resp = $this->requestJson('GET', '/api/version');

            return is_string($resp['version'] ?? null) ? $resp['version'] : null;
        } catch (RuntimeException) {
            return null;
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function showModel(string $model): array
    {
        return $this->requestJson('POST', '/api/show', ['model' => $model]);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findModelTag(string $model): ?array
    {
        $tags = $this->requestJson('GET', '/api/tags');
        $models = $tags['models'] ?? [];
        if (!is_array($models)) {
            return null;
        }

        $targetWithLatest = str_contains($model, ':') ? $model : ($model . ':latest');
        foreach ($models as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $name = (string) ($entry['name'] ?? '');
            $modelField = (string) ($entry['model'] ?? '');
            if ($name === $model || $name === $targetWithLatest || $modelField === $model || $modelField === $targetWithLatest) {
                /** @var array<string, mixed> $entry */
                return $entry;
            }
        }

        return null;
    }

    /**
     * Computes real embeddings via Ollama POST /api/embed.
     *
     * @param list<string> $inputs
     * @return list<list<float>>
     */
    public function embed(string $model, array $inputs): array
    {
        if ($inputs === []) {
            return [];
        }

        $resp = $this->requestJson('POST', '/api/embed', [
            'model' => $model,
            'input' => $inputs,
        ]);

        $embeddings = $resp['embeddings'] ?? null;
        if (!is_array($embeddings) || count($embeddings) !== count($inputs)) {
            throw new RuntimeException(sprintf(
                'Ollama /api/embed returned unexpected embedding count (expected %d).',
                count($inputs),
            ));
        }

        $result = [];
        foreach ($embeddings as $idx => $vec) {
            if (!is_array($vec) || $vec === []) {
                throw new RuntimeException(sprintf('Ollama /api/embed returned empty vector at index %d.', $idx));
            }
            $floats = [];
            foreach ($vec as $component) {
                if (!is_int($component) && !is_float($component)) {
                    throw new RuntimeException(sprintf('Non-numeric vector component at embedding %d.', $idx));
                }
                $floats[] = (float) $component;
            }
            $result[] = $floats;
        }

        return $result;
    }

    /**
     * @param array<string, mixed>|null $payload
     * @return array<string, mixed>
     */
    private function requestJson(string $method, string $path, ?array $payload = null): array
    {
        $url = $this->baseUrl . $path;
        $ch = curl_init($url);
        if ($ch === false) {
            throw new RuntimeException('Failed to initialize cURL handle for ' . $url);
        }

        $headers = ['Accept: application/json'];
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
        curl_setopt($ch, CURLOPT_TIMEOUT, 120);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);

        if ($payload !== null) {
            try {
                $encoded = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            } catch (JsonException $e) {
                curl_close($ch);
                throw new RuntimeException('Failed to encode Ollama request JSON: ' . $e->getMessage(), 0, $e);
            }
            $headers[] = 'Content-Type: application/json';
            curl_setopt($ch, CURLOPT_POSTFIELDS, $encoded);
        }

        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        $raw = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        if (!is_string($raw)) {
            throw new RuntimeException(sprintf('Ollama request %s %s failed: %s', $method, $url, $curlError));
        }
        if ($httpCode < 200 || $httpCode >= 300) {
            throw new RuntimeException(sprintf(
                'Ollama %s %s returned HTTP %d: %s',
                $method,
                $url,
                $httpCode,
                trim($raw),
            ));
        }

        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new RuntimeException(sprintf('Invalid JSON from Ollama %s %s: %s', $method, $url, $e->getMessage()), 0, $e);
        }
        if (!is_array($decoded)) {
            throw new RuntimeException(sprintf('Unexpected non-object JSON from Ollama %s %s.', $method, $url));
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }
}
