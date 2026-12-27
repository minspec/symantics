<?php

declare(strict_types=1);

namespace Minspec\Symantics\Analysis\Lsp;

use Minspec\Symantics\Analysis\Application\Analyzer;
use Minspec\Symantics\Analysis\Application\SourceIndex;
use Minspec\Symantics\Analysis\Cli\SymanticsApplication;
use Minspec\Symantics\Analysis\Domain\FactRole;
use Minspec\Symantics\Analysis\Domain\LookupResult;
use Minspec\Symantics\Analysis\Domain\LookupState;
use Minspec\Symantics\Analysis\Domain\Site;
use Minspec\Symantics\Analysis\Extraction\SiteBinding;
use Throwable;

/**
 * Stateful in-process LSP JSON-RPC 2.0 protocol server backed by Analyzer
 * and DocumentStore overlays. Never mutates disk or executes project code.
 */
final class LanguageServer
{
    private string $workspaceRoot;
    private string $positionEncoding = PositionConverter::ENCODING_UTF16;
    private bool $shutdownRequested = false;
    private bool $exitRequested = false;
    private ?SourceIndex $currentIndex = null;

    /** @var array<string, list<array<string, mixed>>> Normalized URI => last published diagnostics */
    private array $publishedDiagnostics = [];

    public function __construct(
        string $workspaceRoot,
        private readonly Analyzer $analyzer = new Analyzer(),
        private readonly DocumentStore $documents = new DocumentStore(),
        private readonly PositionConverter $positions = new PositionConverter(),
        private readonly ?string $app = null,
        private readonly ?string $env = null,
    ) {
        $resolved = realpath($workspaceRoot);
        $this->workspaceRoot = $resolved !== false ? $resolved : $workspaceRoot;
    }

    public function shouldExit(): bool
    {
        return $this->exitRequested;
    }

    public function isShutdown(): bool
    {
        return $this->shutdownRequested;
    }

    public function getPositionEncoding(): string
    {
        return $this->positionEncoding;
    }

    public function getDocumentStore(): DocumentStore
    {
        return $this->documents;
    }

    /**
     * Processes one JSON-RPC 2.0 request or notification and returns all outgoing
     * JSON-RPC 2.0 responses and notifications to send to the client.
     *
     * @param array<string, mixed> $message
     * @return list<array<string, mixed>>
     */
    public function handleMessage(array $message): array
    {
        $method = isset($message['method']) && is_string($message['method']) ? $message['method'] : null;
        $hasId = array_key_exists('id', $message);
        $id = $message['id'] ?? null;
        $params = is_array($message['params'] ?? null) ? $message['params'] : [];

        if ($method === null) {
            return [];
        }

        if ($method === 'exit') {
            $this->exitRequested = true;

            return [];
        }

        if ($method === 'shutdown') {
            $this->shutdownRequested = true;

            return $hasId ? [$this->response($id, null)] : [];
        }

        try {
            return match ($method) {
                'initialize' => [$this->handleInitialize($id, $params)],
                'initialized' => [],
                'textDocument/didOpen' => $this->handleDidOpen($params),
                'textDocument/didChange' => $this->handleDidChange($params),
                'textDocument/didClose' => $this->handleDidClose($params),
                'textDocument/didSave' => $this->handleDidSave($params),
                'textDocument/definition' => $hasId ? [$this->response($id, $this->handleDefinition($params))] : [],
                'textDocument/references' => $hasId ? [$this->response($id, $this->handleReferences($params))] : [],
                'textDocument/hover' => $hasId ? [$this->response($id, $this->handleHover($params))] : [],
                'textDocument/completion' => $hasId ? [$this->response($id, $this->handleCompletion($params))] : [],
                default => $hasId ? [$this->response($id, null)] : [],
            };
        } catch (Throwable $e) {
            if ($hasId) {
                return [[
                    'jsonrpc' => '2.0',
                    'id' => $id,
                    'error' => [
                        'code' => -32603,
                        'message' => $e->getMessage(),
                    ],
                ]];
            }

            return [];
        }
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function handleInitialize(mixed $id, array $params): array
    {
        $rootUri = is_string($params['rootUri'] ?? null) ? $params['rootUri'] : null;
        if ($rootUri !== null) {
            $rootPath = DocumentStore::uriToPath($rootUri);
            if ($rootPath !== null && is_dir($rootPath)) {
                $real = realpath($rootPath);
                $this->workspaceRoot = $real !== false ? $real : $rootPath;
            }
        } elseif (is_string($params['rootPath'] ?? null) && is_dir($params['rootPath'])) {
            $real = realpath($params['rootPath']);
            $this->workspaceRoot = $real !== false ? $real : $params['rootPath'];
        }

        $clientEncodings = [];
        $rawEncodings = $params['capabilities']['general']['positionEncodings'] ?? null;
        if (is_array($rawEncodings)) {
            foreach ($rawEncodings as $enc) {
                if (is_string($enc)) {
                    $clientEncodings[] = $enc;
                }
            }
        }
        $this->positionEncoding = $this->positions->negotiateEncoding($clientEncodings);
        $this->currentIndex = null;

        return $this->response($id, [
            'capabilities' => [
                'positionEncoding' => $this->positionEncoding,
                'textDocumentSync' => [
                    'openClose' => true,
                    'change' => 1,
                    'save' => ['includeText' => false],
                ],
                'definitionProvider' => true,
                'referencesProvider' => true,
                'hoverProvider' => true,
                'completionProvider' => [
                    'triggerCharacters' => ["'", '"'],
                ],
            ],
            'serverInfo' => [
                'name' => 'symantics-lsp',
                'version' => SymanticsApplication::VERSION,
            ],
        ]);
    }

    /**
     * @param array<string, mixed> $params
     * @return list<array<string, mixed>>
     */
    private function handleDidOpen(array $params): array
    {
        $doc = is_array($params['textDocument'] ?? null) ? $params['textDocument'] : [];
        $uri = is_string($doc['uri'] ?? null) ? $doc['uri'] : '';
        $text = is_string($doc['text'] ?? null) ? $doc['text'] : '';
        $version = is_int($doc['version'] ?? null) ? $doc['version'] : 1;

        if ($uri === '') {
            return [];
        }

        $this->documents->open($uri, $text, $version);
        $index = $this->rebuildIndex();

        return $this->collectDiagnosticNotifications($index, [$uri]);
    }

    /**
     * @param array<string, mixed> $params
     * @return list<array<string, mixed>>
     */
    private function handleDidChange(array $params): array
    {
        $doc = is_array($params['textDocument'] ?? null) ? $params['textDocument'] : [];
        $uri = is_string($doc['uri'] ?? null) ? $doc['uri'] : '';
        $version = is_int($doc['version'] ?? null) ? $doc['version'] : null;
        $changes = is_array($params['contentChanges'] ?? null) ? $params['contentChanges'] : [];

        if ($uri === '' || $changes === []) {
            return [];
        }

        $existingVersion = $this->documents->getVersion($uri);
        if ($version !== null && $existingVersion !== null && $version < $existingVersion) {
            // Reject stale out-of-order document change without mutating state.
            return [];
        }

        $text = $this->documents->getText($uri) ?? '';
        foreach ($changes as $change) {
            if (!is_array($change) || !is_string($change['text'] ?? null)) {
                continue;
            }
            if (is_array($change['range'] ?? null)
                && is_array($change['range']['start'] ?? null)
                && is_array($change['range']['end'] ?? null)
            ) {
                $startLine = (int) ($change['range']['start']['line'] ?? 0);
                $startChar = (int) ($change['range']['start']['character'] ?? 0);
                $endLine = (int) ($change['range']['end']['line'] ?? 0);
                $endChar = (int) ($change['range']['end']['character'] ?? 0);

                $startByte = $this->positions->positionToByteOffset($text, $startLine, $startChar, $this->positionEncoding);
                $endByte = $this->positions->positionToByteOffset($text, $endLine, $endChar, $this->positionEncoding);
                $text = substr($text, 0, $startByte) . $change['text'] . substr($text, $endByte);
            } else {
                $text = $change['text'];
            }
        }

        if (!$this->documents->change($uri, $text, $version)) {
            return [];
        }

        $index = $this->rebuildIndex();

        return $this->collectDiagnosticNotifications($index, [$uri]);
    }

    /**
     * @param array<string, mixed> $params
     * @return list<array<string, mixed>>
     */
    private function handleDidClose(array $params): array
    {
        $doc = is_array($params['textDocument'] ?? null) ? $params['textDocument'] : [];
        $uri = is_string($doc['uri'] ?? null) ? $doc['uri'] : '';
        if ($uri === '') {
            return [];
        }

        $this->documents->close($uri);
        $index = $this->rebuildIndex();

        return $this->collectDiagnosticNotifications($index, [$uri]);
    }

    /**
     * @param array<string, mixed> $params
     * @return list<array<string, mixed>>
     */
    private function handleDidSave(array $params): array
    {
        $doc = is_array($params['textDocument'] ?? null) ? $params['textDocument'] : [];
        $uri = is_string($doc['uri'] ?? null) ? $doc['uri'] : '';
        if ($uri !== '' && is_string($params['text'] ?? null) && $this->documents->isOpen($uri)) {
            $this->documents->change($uri, $params['text'], null);
        }

        $index = $this->rebuildIndex();

        return $this->collectDiagnosticNotifications($index, $uri !== '' ? [$uri] : []);
    }

    /**
     * @param array<string, mixed> $params
     * @return list<array<string, mixed>>|null
     */
    private function handleDefinition(array $params): ?array
    {
        $ctx = $this->resolveCursorContext($params);
        if ($ctx === null) {
            return null;
        }

        $index = $ctx['index'];
        if ($this->fileHasParseError($index, $ctx['relPath'])) {
            return null;
        }

        $binding = $this->findBindingAtByte($index, $ctx['relPath'], $ctx['line'] + 1, $ctx['byteOffset']);
        if ($binding === null) {
            return null;
        }

        $lookup = $this->analyzer->resolveIndexKey($index, $binding->key);
        if ($lookup->state === LookupState::Unknown || $lookup->definitions === []) {
            return null;
        }

        $locations = [];
        foreach ($lookup->definitions as $site) {
            $loc = $this->siteToLocation($index, $site);
            if ($loc !== null) {
                $locations[] = $loc;
            }
        }

        return $locations !== [] ? $locations : null;
    }

    /**
     * @param array<string, mixed> $params
     * @return list<array<string, mixed>>|null
     */
    private function handleReferences(array $params): ?array
    {
        $ctx = $this->resolveCursorContext($params);
        if ($ctx === null) {
            return [];
        }

        $index = $ctx['index'];
        if ($this->fileHasParseError($index, $ctx['relPath'])) {
            return null;
        }

        $binding = $this->findBindingAtByte($index, $ctx['relPath'], $ctx['line'] + 1, $ctx['byteOffset']);
        if ($binding === null) {
            return [];
        }

        $lookup = $this->analyzer->resolveIndexKey($index, $binding->key);
        if (in_array('php.parse', $lookup->definitionGaps, true)
            || in_array('php.parse', $lookup->referenceGaps, true)
        ) {
            return null;
        }

        $includeDeclaration = (bool) ($params['context']['includeDeclaration'] ?? false);
        $sites = $includeDeclaration
            ? array_merge($lookup->definitions, $lookup->references)
            : $lookup->references;

        $locations = [];
        $seen = [];
        foreach ($sites as $site) {
            $loc = $this->siteToLocation($index, $site);
            if ($loc === null) {
                continue;
            }
            $fingerprint = json_encode($loc, JSON_THROW_ON_ERROR);
            if (!isset($seen[$fingerprint])) {
                $seen[$fingerprint] = true;
                $locations[] = $loc;
            }
        }

        return $locations;
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>|null
     */
    private function handleHover(array $params): ?array
    {
        $ctx = $this->resolveCursorContext($params);
        if ($ctx === null) {
            return null;
        }

        $index = $ctx['index'];
        if ($this->fileHasParseError($index, $ctx['relPath'])) {
            return null;
        }

        $binding = $this->findBindingAtByte($index, $ctx['relPath'], $ctx['line'] + 1, $ctx['byteOffset']);
        if ($binding === null) {
            return null;
        }

        $lookup = $this->analyzer->resolveIndexKey($index, $binding->key);
        $markdown = $this->formatHoverMarkdown($binding, $lookup);

        $hover = [
            'contents' => [
                'kind' => 'markdown',
                'value' => $markdown,
            ],
        ];

        if ($binding->site->bytes !== null) {
            $hover['range'] = $this->positions->byteRangeToRange(
                $ctx['content'],
                $binding->site->bytes[0],
                $binding->site->bytes[1],
                $this->positionEncoding,
            );
        }

        return $hover;
    }

    /**
     * @param array<string, mixed> $params
     * @return list<array<string, mixed>>
     */
    private function handleCompletion(array $params): array
    {
        $ctx = $this->resolveCursorContext($params);
        if ($ctx === null) {
            return [];
        }

        $index = $ctx['index'];
        $domain = null;

        $binding = $this->findBindingAtByte($index, $ctx['relPath'], $ctx['line'] + 1, $ctx['byteOffset']);
        if ($binding !== null) {
            $domain = $binding->key->domain;
        } else {
            $domain = $this->inferSlotDomainNearCursor($index, $ctx['content'], $ctx['byteOffset']);
        }

        if ($domain === null) {
            return [];
        }

        /** @var array<string, Site> $values */
        $values = [];
        foreach ($index->snapshotFacts->facts as $fact) {
            if ($fact->role !== FactRole::Definition || $fact->key->domain !== $domain) {
                continue;
            }
            if (!isset($values[$fact->key->value])) {
                $values[$fact->key->value] = $fact->site;
            }
        }

        ksort($values, SORT_STRING);

        $items = [];
        foreach ($values as $value => $site) {
            $items[] = [
                'label' => $value,
                'kind' => 12,
                'detail' => $domain,
                'documentation' => [
                    'kind' => 'markdown',
                    'value' => sprintf('Defined by `%s` in `%s:%d`.', $site->owner, $site->file, $site->line),
                ],
            ];
        }

        return $items;
    }

    private function getIndex(): SourceIndex
    {
        if ($this->currentIndex === null) {
            $this->currentIndex = $this->rebuildIndex();
        }

        return $this->currentIndex;
    }

    private function rebuildIndex(): SourceIndex
    {
        $buffers = $this->documents->toBuffers($this->workspaceRoot);
        $this->currentIndex = $this->analyzer->index(
            projectRoot: $this->workspaceRoot,
            app: $this->app,
            env: $this->env,
            buffers: $buffers,
        );

        return $this->currentIndex;
    }

    /**
     * @param array<string, mixed> $params
     * @return array{index: SourceIndex, uri: string, relPath: string, content: string, line: int, character: int, byteOffset: int}|null
     */
    private function resolveCursorContext(array $params): ?array
    {
        $doc = is_array($params['textDocument'] ?? null) ? $params['textDocument'] : [];
        $pos = is_array($params['position'] ?? null) ? $params['position'] : [];
        $uri = is_string($doc['uri'] ?? null) ? $doc['uri'] : '';
        if ($uri === '' || !is_int($pos['line'] ?? null) || !is_int($pos['character'] ?? null)) {
            return null;
        }

        $relPath = DocumentStore::uriToRelativePath($uri, $this->workspaceRoot);
        if ($relPath === null) {
            return null;
        }

        $index = $this->getIndex();
        $content = $this->readDocumentContent($index, $uri, $relPath);
        if ($content === null) {
            return null;
        }

        $line = $pos['line'];
        $character = $pos['character'];
        $byteOffset = $this->positions->positionToByteOffset($content, $line, $character, $this->positionEncoding);

        return [
            'index' => $index,
            'uri' => $uri,
            'relPath' => $relPath,
            'content' => $content,
            'line' => $line,
            'character' => $character,
            'byteOffset' => $byteOffset,
        ];
    }

    private function readDocumentContent(SourceIndex $index, string $uri, string $relPath): ?string
    {
        $open = $this->documents->getText($uri);
        if ($open !== null) {
            return $open;
        }

        if (isset($index->snapshotInput->files[$relPath])) {
            return $index->snapshotInput->files[$relPath]->content;
        }

        $fullPath = $this->workspaceRoot . '/' . $relPath;
        if (is_file($fullPath)) {
            $raw = file_get_contents($fullPath);

            return is_string($raw) ? $raw : null;
        }

        return null;
    }

    private function findBindingAtByte(SourceIndex $index, string $relPath, int $oneBasedLine, int $byteOffset): ?SiteBinding
    {
        $strict = [];
        $inclusive = [];
        $lineOnly = [];

        foreach ($index->bindings as $binding) {
            if ($binding->site->file !== $relPath) {
                continue;
            }
            $span = $binding->site->bytes;
            if ($span !== null) {
                if ($byteOffset >= $span[0] && $byteOffset < $span[1]) {
                    $strict[] = $binding;
                } elseif ($byteOffset >= $span[0] && $byteOffset <= $span[1]) {
                    $inclusive[] = $binding;
                }
            } elseif ($binding->site->line === $oneBasedLine) {
                $lineOnly[] = $binding;
            }
        }

        $candidates = $strict !== [] ? $strict : ($inclusive !== [] ? $inclusive : $lineOnly);
        if ($candidates === []) {
            return null;
        }

        usort($candidates, static function (SiteBinding $a, SiteBinding $b): int {
            $aWidth = $a->site->bytes !== null ? ($a->site->bytes[1] - $a->site->bytes[0]) : PHP_INT_MAX;
            $bWidth = $b->site->bytes !== null ? ($b->site->bytes[1] - $b->site->bytes[0]) : PHP_INT_MAX;
            if ($aWidth !== $bWidth) {
                return $aWidth <=> $bWidth;
            }

            return $a->site->ordinal <=> $b->site->ordinal;
        });

        return $candidates[0];
    }

    /**
     * Best-effort fallback for completion inside an empty or partially typed carrier argument.
     */
    private function inferSlotDomainNearCursor(SourceIndex $index, string $content, int $byteOffset): ?string
    {
        $prefix = substr($content, 0, max(0, min($byteOffset, strlen($content))));
        $attrStart = strrpos($prefix, '#[');
        if ($attrStart === false) {
            return null;
        }
        $segment = substr($prefix, $attrStart + 2);
        if (str_contains($segment, ']')) {
            return null;
        }

        // Collect namespace + use imports for short attribute names.
        $namespace = '';
        if (preg_match('/^\s*namespace\s+([^;{]+)\s*[;{]/m', $prefix, $nsMatch) === 1) {
            $namespace = trim($nsMatch[1]);
        }
        $aliases = [];
        if (preg_match_all('/^\s*use\s+([A-Za-z0-9_\\\\]+)(?:\s+as\s+([A-Za-z0-9_]+))?\s*;/m', $prefix, $useMatches, PREG_SET_ORDER) > 0) {
            foreach ($useMatches as $m) {
                $fqcn = ltrim($m[1], '\\');
                $short = isset($m[2]) && $m[2] !== '' ? $m[2] : basename(str_replace('\\', '/', $fqcn));
                $aliases[$short] = $fqcn;
            }
        }

        if (preg_match('/([A-Za-z_\\\\][A-Za-z0-9_\\\\]*)\s*\(([^()]*)$/', $segment, $callMatch) !== 1) {
            return null;
        }

        $rawName = $callMatch[1];
        $argsPart = $callMatch[2];
        $resolvedName = str_starts_with($rawName, '\\')
            ? ltrim($rawName, '\\')
            : ($aliases[$rawName] ?? ($namespace !== '' ? $namespace . '\\' . $rawName : $rawName));

        $matchedCarrier = null;
        foreach ($index->carriers as $carrier) {
            if ($carrier->fqcn === $resolvedName) {
                $matchedCarrier = $carrier;
                break;
            }
        }
        if ($matchedCarrier === null) {
            return null;
        }

        if (preg_match('/([A-Za-z_][A-Za-z0-9_]*)\s*:\s*[^,]*$/', $argsPart, $namedMatch) === 1) {
            $paramName = $namedMatch[1];

            return isset($matchedCarrier->slotsByName[$paramName])
                ? $matchedCarrier->slotsByName[$paramName]->domain
                : null;
        }

        $pos = substr_count($argsPart, ',');

        return isset($matchedCarrier->slotsByPosition[$pos])
            ? $matchedCarrier->slotsByPosition[$pos]->domain
            : null;
    }

    private function fileHasParseError(SourceIndex $index, string $relPath): bool
    {
        foreach ($index->diagnostics as $diag) {
            if (($diag['code'] ?? null) === 'php.parse' && ($diag['file'] ?? null) === $relPath) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{uri: string, range: array{start: array{line: int, character: int}, end: array{line: int, character: int}}}|null
     */
    private function siteToLocation(SourceIndex $index, Site $site): ?array
    {
        $absPath = $this->workspaceRoot . '/' . $site->file;
        $uri = DocumentStore::pathToUri($absPath);
        $content = $this->readDocumentContent($index, $uri, $site->file);

        if ($content !== null && $site->bytes !== null) {
            $range = $this->positions->byteRangeToRange(
                $content,
                $site->bytes[0],
                $site->bytes[1],
                $this->positionEncoding,
            );
        } else {
            $line = max(0, $site->line - 1);
            $range = [
                'start' => ['line' => $line, 'character' => 0],
                'end' => ['line' => $line, 'character' => 0],
            ];
        }

        return [
            'uri' => $uri,
            'range' => $range,
        ];
    }

    /**
     * @param list<string> $touchedUris
     * @return list<array<string, mixed>>
     */
    private function collectDiagnosticNotifications(
        SourceIndex $index,
        array $touchedUris = [],
    ): array {
        /** @var array<string, list<array<string, mixed>>> $byNormUri */
        $byNormUri = [];

        foreach ($index->diagnostics as $diag) {
            $rel = is_string($diag['file'] ?? null) ? $diag['file'] : null;
            if ($rel === null || $rel === '') {
                continue;
            }
            $absPath = $this->workspaceRoot . '/' . $rel;
            $normUri = DocumentStore::normalizeUri(DocumentStore::pathToUri($absPath));
            $content = $this->readDocumentContent($index, $normUri, $rel) ?? '';
            $line = is_int($diag['line'] ?? null) ? $diag['line'] : 1;
            $code = is_string($diag['code'] ?? null) ? $diag['code'] : 'symantics.diagnostic';
            $message = is_string($diag['message'] ?? null) ? $diag['message'] : $code;

            $byNormUri[$normUri][] = [
                'range' => $this->positions->lineToRange($content, $line, $this->positionEncoding),
                'severity' => $code === 'php.parse' ? 1 : 2,
                'code' => $code,
                'source' => 'symantics',
                'message' => $message,
            ];
        }

        /** @var array<string, string> $targets Norm URI => preferred client URI */
        $targets = [];
        foreach ($touchedUris as $u) {
            $norm = DocumentStore::normalizeUri($u);
            $targets[$norm] = $this->documents->isOpen($u) ? $this->documents->getOriginalUri($u) : $u;
        }
        foreach ($this->documents->openUris() as $u) {
            $norm = DocumentStore::normalizeUri($u);
            if (!isset($targets[$norm])) {
                $targets[$norm] = $u;
            }
        }
        foreach (array_keys($this->publishedDiagnostics) as $norm) {
            if (!isset($targets[$norm])) {
                $targets[$norm] = $norm;
            }
        }
        foreach (array_keys($byNormUri) as $norm) {
            if (!isset($targets[$norm])) {
                $targets[$norm] = $norm;
            }
        }

        $touchedNormSet = [];
        foreach ($touchedUris as $u) {
            $touchedNormSet[DocumentStore::normalizeUri($u)] = true;
        }

        $notifications = [];
        foreach ($targets as $normUri => $clientUri) {
            $diags = $byNormUri[$normUri] ?? [];

            $previous = $this->publishedDiagnostics[$normUri] ?? null;
            $changed = $previous !== $diags;
            $isTouched = isset($touchedNormSet[$normUri]);

            if (!$changed && !$isTouched) {
                continue;
            }

            if ($diags === []) {
                unset($this->publishedDiagnostics[$normUri]);
            } else {
                $this->publishedDiagnostics[$normUri] = $diags;
            }

            $params = [
                'uri' => $clientUri,
                'diagnostics' => $diags,
            ];
            $version = $this->documents->getVersion($clientUri);
            if ($version !== null) {
                $params['version'] = $version;
            }

            $notifications[] = [
                'jsonrpc' => '2.0',
                'method' => 'textDocument/publishDiagnostics',
                'params' => $params,
            ];
        }

        return $notifications;
    }

    private function formatHoverMarkdown(SiteBinding $binding, LookupResult $lookup): string
    {
        $lines = [
            sprintf('**Symantics** `%s` / `%s`', $binding->key->domain, $binding->key->value),
            '',
            sprintf('- **Role:** `%s`', $binding->role->value),
            sprintf('- **Carrier:** `%s` (`%s`)', $binding->carrier, $binding->slot),
            sprintf('- **State:** `%s`', $lookup->state->value),
        ];

        if ($lookup->definitions !== []) {
            $defList = array_map(
                static fn (Site $s): string => sprintf('`%s` (%s:%d)', $s->owner, $s->file, $s->line),
                $lookup->definitions,
            );
            $lines[] = '- **Definitions:** ' . implode(', ', $defList);
        } else {
            $lines[] = '- **Definitions:** none';
        }

        $lines[] = sprintf('- **References:** %d', count($lookup->references));

        if ($lookup->definitionGaps !== []) {
            $lines[] = '- **Definition gaps:** ' . implode(', ', array_map(static fn (string $g): string => '`' . $g . '`', $lookup->definitionGaps));
        }
        if ($lookup->referenceGaps !== []) {
            $lines[] = '- **Reference gaps:** ' . implode(', ', array_map(static fn (string $g): string => '`' . $g . '`', $lookup->referenceGaps));
        }

        return implode("\n", $lines);
    }

    /**
     * @return array<string, mixed>
     */
    private function response(mixed $id, mixed $result): array
    {
        return [
            'jsonrpc' => '2.0',
            'id' => $id,
            'result' => $result,
        ];
    }
}
