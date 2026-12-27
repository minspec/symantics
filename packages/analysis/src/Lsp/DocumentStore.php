<?php

declare(strict_types=1);

namespace Minspec\Symantics\Analysis\Lsp;

/**
 * In-memory store of open LSP documents with monotonic version enforcement
 * and safe file:// URI <-> workspace-relative path conversion.
 */
final class DocumentStore
{
    /** @var array<string, array{uri: string, text: string, version: int}> */
    private array $documents = [];

    public function open(string $uri, string $text, int $version = 1): void
    {
        $key = self::normalizeUri($uri);
        $this->documents[$key] = [
            'uri' => $uri,
            'text' => $text,
            'version' => $version,
        ];
    }

    /**
     * Updates an open document if the supplied version is not stale.
     * Returns true when applied, false when rejected as an out-of-order stale version.
     */
    public function change(string $uri, string $text, ?int $version = null): bool
    {
        $key = self::normalizeUri($uri);
        if (isset($this->documents[$key])) {
            $currentVersion = $this->documents[$key]['version'];
            if ($version !== null && $version < $currentVersion) {
                return false;
            }
            $this->documents[$key] = [
                'uri' => $this->documents[$key]['uri'],
                'text' => $text,
                'version' => $version ?? ($currentVersion + 1),
            ];

            return true;
        }

        $this->documents[$key] = [
            'uri' => $uri,
            'text' => $text,
            'version' => $version ?? 1,
        ];

        return true;
    }

    public function close(string $uri): void
    {
        unset($this->documents[self::normalizeUri($uri)]);
    }

    public function isOpen(string $uri): bool
    {
        return isset($this->documents[self::normalizeUri($uri)]);
    }

    public function getText(string $uri): ?string
    {
        $key = self::normalizeUri($uri);

        return $this->documents[$key]['text'] ?? null;
    }

    public function getVersion(string $uri): ?int
    {
        $key = self::normalizeUri($uri);

        return $this->documents[$key]['version'] ?? null;
    }

    public function getOriginalUri(string $uri): string
    {
        $key = self::normalizeUri($uri);

        return $this->documents[$key]['uri'] ?? $uri;
    }

    /**
     * @return list<string>
     */
    public function openUris(): array
    {
        $uris = [];
        foreach ($this->documents as $entry) {
            $uris[] = $entry['uri'];
        }

        return $uris;
    }

    /**
     * Exports open in-memory document overlays keyed by workspace-relative path.
     *
     * @return array<string, string>
     */
    public function toBuffers(string $workspaceRoot): array
    {
        $buffers = [];
        foreach ($this->documents as $entry) {
            $rel = self::uriToRelativePath($entry['uri'], $workspaceRoot);
            if ($rel !== null) {
                $buffers[$rel] = $entry['text'];
            }
        }
        ksort($buffers, SORT_STRING);

        return $buffers;
    }

    public static function pathToUri(string $path): string
    {
        $resolved = self::canonicalizePath($path);
        $segments = explode('/', $resolved);
        $encoded = implode('/', array_map('rawurlencode', $segments));

        return 'file://' . (str_starts_with($encoded, '/') ? '' : '/') . $encoded;
    }

    public static function uriToPath(string $uri): ?string
    {
        if (!str_starts_with($uri, 'file://')) {
            return null;
        }
        $raw = substr($uri, 7);
        // Strip localhost authority if present (file://localhost/...)
        if (str_starts_with(strtolower($raw), 'localhost/')) {
            $raw = substr($raw, 9);
        }
        $decoded = rawurldecode($raw);
        if ($decoded === '' || str_contains($decoded, "\0")) {
            return null;
        }

        return self::canonicalizePath($decoded);
    }

    public static function uriToRelativePath(string $uri, string $workspaceRoot): ?string
    {
        $path = self::uriToPath($uri);
        if ($path === null) {
            return null;
        }

        $root = rtrim(self::canonicalizePath($workspaceRoot), '/');
        if ($root === '') {
            return null;
        }

        $prefix = $root . '/';
        if (!str_starts_with($path, $prefix)) {
            return null;
        }

        $rel = substr($path, strlen($prefix));
        if ($rel === '') {
            return null;
        }

        $segments = array_values(array_filter(explode('/', $rel), static fn (string $s): bool => $s !== '' && $s !== '.'));
        if ($segments === [] || in_array('..', $segments, true)) {
            return null;
        }

        return implode('/', $segments);
    }

    public static function normalizeUri(string $uri): string
    {
        $path = self::uriToPath($uri);
        if ($path === null) {
            return $uri;
        }

        return self::pathToUri($path);
    }

    private static function canonicalizePath(string $path): string
    {
        $normalized = str_replace('\\', '/', $path);
        $real = realpath($normalized);
        if ($real !== false) {
            return str_replace('\\', '/', $real);
        }

        // Resolve the nearest existing ancestor directory so symlinks like /var -> /private/var match
        // even for unsaved or not-yet-created files.
        $pending = [];
        $cursor = rtrim($normalized, '/');
        while ($cursor !== '' && $cursor !== '/' && $cursor !== '.') {
            $ancestorReal = realpath($cursor);
            if ($ancestorReal !== false) {
                $base = rtrim(str_replace('\\', '/', $ancestorReal), '/');
                if ($pending === []) {
                    return $base;
                }

                return $base . '/' . implode('/', array_reverse($pending));
            }
            $baseName = basename($cursor);
            $parent = dirname($cursor);
            if ($parent === $cursor) {
                break;
            }
            $pending[] = $baseName;
            $cursor = $parent;
        }

        return $normalized;
    }
}
