<?php

declare(strict_types=1);

namespace Minspec\Symantics\Drivers;

use JsonException;
use RuntimeException;
use stdClass;

/**
 * Real stdio Language Server Protocol driver speaking framed Content-Length
 * JSON-RPC 2.0 against a persistent running `vendor/bin/symantics lsp` process.
 */
final class LspDriver
{
    /** @var resource|null */
    private $process = null;
    /** @var resource|null */
    private $stdin = null;
    /** @var resource|null */
    private $stdout = null;
    /** @var resource|null */
    private $stderr = null;

    private ?int $pid = null;
    private int $nextId = 1;
    private string $readBuffer = '';
    private string $stderrBuffer = '';

    /** @var array<int|string, array<string, mixed>> */
    private array $responsesById = [];

    private int $notificationSeq = 0;

    /** @var array<string, list<array{seq: int, version: ?int, diagnostics: list<array<string, mixed>>}>> */
    private array $diagnosticsHistory = [];

    public function __construct(
        private readonly string $repoRoot,
    ) {
    }

    public function __destruct()
    {
        $this->close();
    }

    public function start(string $workspaceDir, ?string $binaryOverride = null): void
    {
        $this->close();

        $realWs = realpath($workspaceDir);
        if ($realWs === false || !is_dir($realWs)) {
            throw new RuntimeException('LSP workspace directory does not exist: ' . $workspaceDir);
        }

        if ($binaryOverride !== null) {
            $bin = $binaryOverride;
            if (!is_file($bin)) {
                throw new RuntimeException('LSP binary override does not exist: ' . $bin);
            }
        } else {
            $bin = (new CliDriver($this->repoRoot))->assertInstalledBinary($realWs);
        }

        $cmd = [PHP_BINARY, $bin, 'lsp', '--project-root=' . $realWs];
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $pipes = [];
        $proc = proc_open($cmd, $descriptors, $pipes, $realWs);
        if (!is_resource($proc)) {
            throw new RuntimeException('Failed to spawn LSP server process: ' . implode(' ', $cmd));
        }

        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $status = proc_get_status($proc);
        $this->process = $proc;
        $this->stdin = $pipes[0];
        $this->stdout = $pipes[1];
        $this->stderr = $pipes[2];
        $this->pid = is_int($status['pid'] ?? null) ? $status['pid'] : null;
        $this->nextId = 1;
        $this->readBuffer = '';
        $this->stderrBuffer = '';
        $this->responsesById = [];
        $this->notificationSeq = 0;
        $this->diagnosticsHistory = [];
    }

    public function isRunning(): bool
    {
        if (!is_resource($this->process)) {
            return false;
        }
        $status = proc_get_status($this->process);

        return (bool) ($status['running'] ?? false);
    }

    public function getPid(): ?int
    {
        return $this->pid;
    }

    public function getStderr(): string
    {
        $this->drainStderr();

        return $this->stderrBuffer;
    }

    public function getNotificationSeq(): int
    {
        return $this->notificationSeq;
    }

    /**
     * @param list<string> $positionEncodings
     * @return array<string, mixed>
     */
    public function initialize(string $workspaceDir, array $positionEncodings = ['utf-16']): array
    {
        $rootUri = self::pathToUri($workspaceDir);
        $resp = $this->request('initialize', [
            'processId' => getmypid() ?: null,
            'rootUri' => $rootUri,
            'capabilities' => [
                'general' => [
                    'positionEncodings' => $positionEncodings,
                ],
                'textDocument' => [
                    'synchronization' => [
                        'didSave' => true,
                    ],
                    'definition' => ['linkSupport' => false],
                    'references' => new stdClass(),
                    'hover' => ['contentFormat' => ['markdown', 'plaintext']],
                    'completion' => [
                        'completionItem' => ['snippetSupport' => false],
                    ],
                    'publishDiagnostics' => [
                        'versionSupport' => true,
                    ],
                ],
            ],
        ]);

        if (isset($resp['error'])) {
            throw new RuntimeException('LSP initialize failed: ' . json_encode($resp['error']));
        }

        $result = $resp['result'] ?? null;
        if (!is_array($result)) {
            throw new RuntimeException('LSP initialize returned non-object result: ' . json_encode($resp));
        }

        /** @var array<string, mixed> $result */
        return $result;
    }

    public function initialized(): void
    {
        $this->notify('initialized', new stdClass());
    }

    public function didOpen(string $uri, string $text, int $version = 1, string $languageId = 'php'): void
    {
        $this->notify('textDocument/didOpen', [
            'textDocument' => [
                'uri' => $uri,
                'languageId' => $languageId,
                'version' => $version,
                'text' => $text,
            ],
        ]);
    }

    public function didChange(string $uri, string $fullText, int $version): void
    {
        $this->notify('textDocument/didChange', [
            'textDocument' => [
                'uri' => $uri,
                'version' => $version,
            ],
            'contentChanges' => [
                ['text' => $fullText],
            ],
        ]);
    }

    public function didClose(string $uri): void
    {
        $this->notify('textDocument/didClose', [
            'textDocument' => [
                'uri' => $uri,
            ],
        ]);
    }

    public function definition(string $uri, int $line, int $character): mixed
    {
        $resp = $this->request('textDocument/definition', [
            'textDocument' => ['uri' => $uri],
            'position' => ['line' => $line, 'character' => $character],
        ]);

        if (isset($resp['error'])) {
            throw new RuntimeException('LSP textDocument/definition error: ' . json_encode($resp['error']));
        }

        return $resp['result'] ?? null;
    }

    public function references(string $uri, int $line, int $character, bool $includeDeclaration = false): mixed
    {
        $resp = $this->request('textDocument/references', [
            'textDocument' => ['uri' => $uri],
            'position' => ['line' => $line, 'character' => $character],
            'context' => ['includeDeclaration' => $includeDeclaration],
        ]);

        if (isset($resp['error'])) {
            throw new RuntimeException('LSP textDocument/references error: ' . json_encode($resp['error']));
        }

        return $resp['result'] ?? null;
    }

    public function hover(string $uri, int $line, int $character): mixed
    {
        $resp = $this->request('textDocument/hover', [
            'textDocument' => ['uri' => $uri],
            'position' => ['line' => $line, 'character' => $character],
        ]);

        if (isset($resp['error'])) {
            throw new RuntimeException('LSP textDocument/hover error: ' . json_encode($resp['error']));
        }

        return $resp['result'] ?? null;
    }

    public function completion(string $uri, int $line, int $character): mixed
    {
        $resp = $this->request('textDocument/completion', [
            'textDocument' => ['uri' => $uri],
            'position' => ['line' => $line, 'character' => $character],
        ]);

        if (isset($resp['error'])) {
            throw new RuntimeException('LSP textDocument/completion error: ' . json_encode($resp['error']));
        }

        return $resp['result'] ?? null;
    }

    /**
     * Pumps incoming LSP notifications until a publishDiagnostics notification
     * arrives for $uri after $afterSeq (or returns null on timeout).
     *
     * @return array{seq: int, version: ?int, diagnostics: list<array<string, mixed>>}|null
     */
    public function waitForDiagnostics(string $uri, ?int $afterSeq = null, float $timeoutSeconds = 1.5): ?array
    {
        $normUri = self::normalizeUri($uri);
        $deadline = microtime(true) + $timeoutSeconds;

        while (true) {
            $found = $this->findDiagnosticsAfter($normUri, $afterSeq);
            if ($found !== null) {
                return $found;
            }
            $remaining = $deadline - microtime(true);
            if ($remaining <= 0.0 || !$this->isRunning()) {
                return $this->findDiagnosticsAfter($normUri, $afterSeq);
            }
            $this->pumpOnce(min(0.05, $remaining));
        }
    }

    /**
     * @return array{seq: int, version: ?int, diagnostics: list<array<string, mixed>>}|null
     */
    public function getLatestDiagnostics(string $uri): ?array
    {
        $normUri = self::normalizeUri($uri);
        $history = $this->diagnosticsHistory[$normUri] ?? [];
        if ($history === []) {
            return null;
        }

        return $history[count($history) - 1];
    }

    public function shutdownAndExit(): void
    {
        if (!is_resource($this->process)) {
            return;
        }

        try {
            if ($this->isRunning()) {
                $this->request('shutdown', null, 5.0);
                $this->notify('exit', null);
            }
        } finally {
            $this->close();
        }
    }

    public function close(): void
    {
        if (is_resource($this->stdin)) {
            @fclose($this->stdin);
        }
        if (is_resource($this->stdout)) {
            @fclose($this->stdout);
        }
        if (is_resource($this->stderr)) {
            @fclose($this->stderr);
        }
        $this->stdin = null;
        $this->stdout = null;
        $this->stderr = null;

        if (is_resource($this->process)) {
            $deadline = microtime(true) + 1.5;
            while (microtime(true) < $deadline) {
                $status = proc_get_status($this->process);
                if (!($status['running'] ?? false)) {
                    break;
                }
                usleep(20_000);
            }
            $status = proc_get_status($this->process);
            if ($status['running'] ?? false) {
                @proc_terminate($this->process);
            }
            @proc_close($this->process);
        }
        $this->process = null;
        $this->pid = null;
    }

    public static function pathToUri(string $path): string
    {
        $real = realpath($path);
        $resolved = $real !== false ? $real : $path;
        $normalized = str_replace('\\', '/', $resolved);
        $segments = explode('/', $normalized);
        $encoded = implode('/', array_map('rawurlencode', $segments));

        return 'file://' . (str_starts_with($encoded, '/') ? '' : '/') . $encoded;
    }

    public static function uriToRelativePath(string $uri, string $workspaceDir): string
    {
        $realWs = realpath($workspaceDir);
        $wsPrefix = rtrim(str_replace('\\', '/', $realWs !== false ? $realWs : $workspaceDir), '/') . '/';

        $path = $uri;
        if (str_starts_with($path, 'file://')) {
            $path = rawurldecode(substr($path, 7));
        }
        $path = str_replace('\\', '/', $path);
        $realPath = realpath($path);
        if ($realPath !== false) {
            $path = str_replace('\\', '/', $realPath);
        }

        if (str_starts_with($path, $wsPrefix)) {
            return substr($path, strlen($wsPrefix));
        }

        return ltrim($path, '/');
    }

    /**
     * Normalizes LSP Location | Location[] | LocationLink[] | null to a uniform list.
     *
     * @return list<array{uri: string, range: array{start: array{line: int, character: int}, end: array{line: int, character: int}}}>
     */
    public static function normalizeLocations(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }

        if (isset($raw['uri'], $raw['range']) && is_string($raw['uri']) && is_array($raw['range'])) {
            $items = [$raw];
        } elseif (isset($raw['targetUri']) && is_string($raw['targetUri'])) {
            $items = [$raw];
        } else {
            $items = array_values($raw);
        }

        $locations = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            if (isset($item['uri'], $item['range']) && is_string($item['uri']) && is_array($item['range'])) {
                $range = $item['range'];
                $uri = $item['uri'];
            } elseif (isset($item['targetUri']) && is_string($item['targetUri'])) {
                $uri = $item['targetUri'];
                $range = is_array($item['targetSelectionRange'] ?? null)
                    ? $item['targetSelectionRange']
                    : (is_array($item['targetRange'] ?? null) ? $item['targetRange'] : null);
                if ($range === null) {
                    continue;
                }
            } else {
                continue;
            }

            if (!is_array($range['start'] ?? null) || !is_array($range['end'] ?? null)) {
                continue;
            }
            if (!is_int($range['start']['line'] ?? null)
                || !is_int($range['start']['character'] ?? null)
                || !is_int($range['end']['line'] ?? null)
                || !is_int($range['end']['character'] ?? null)
            ) {
                continue;
            }

            $locations[] = [
                'uri' => $uri,
                'range' => [
                    'start' => [
                        'line' => $range['start']['line'],
                        'character' => $range['start']['character'],
                    ],
                    'end' => [
                        'line' => $range['end']['line'],
                        'character' => $range['end']['character'],
                    ],
                ],
            ];
        }

        return $locations;
    }

    /**
     * @return array<string, mixed>
     */
    private function request(string $method, mixed $params, float $timeoutSeconds = 15.0): array
    {
        $id = $this->nextId++;
        $payload = [
            'jsonrpc' => '2.0',
            'id' => $id,
            'method' => $method,
        ];
        if ($params !== null) {
            $payload['params'] = $params;
        }
        $this->sendFrame($payload);

        $deadline = microtime(true) + $timeoutSeconds;
        while (!array_key_exists($id, $this->responsesById)) {
            $remaining = $deadline - microtime(true);
            if ($remaining <= 0.0) {
                throw new RuntimeException(sprintf(
                    'Timed out waiting for LSP response to %s (id=%d). stderr: %s',
                    $method,
                    $id,
                    $this->getStderr(),
                ));
            }
            if (!$this->isRunning() && $this->stdout !== null && feof($this->stdout)) {
                throw new RuntimeException(sprintf(
                    'LSP server exited before replying to %s (id=%d). stderr: %s',
                    $method,
                    $id,
                    $this->getStderr(),
                ));
            }
            $this->pumpOnce(min(0.1, $remaining));
        }

        $response = $this->responsesById[$id];
        unset($this->responsesById[$id]);

        return $response;
    }

    private function notify(string $method, mixed $params): void
    {
        $payload = [
            'jsonrpc' => '2.0',
            'method' => $method,
        ];
        if ($params !== null) {
            $payload['params'] = $params;
        }
        $this->sendFrame($payload);
    }

    /**
     * @param array<string, mixed> $message
     */
    private function sendFrame(array $message): void
    {
        if (!is_resource($this->stdin)) {
            throw new RuntimeException('LSP server stdin is not open.');
        }

        $body = json_encode($message, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $frame = sprintf("Content-Length: %d\r\n\r\n%s", strlen($body), $body);
        $written = 0;
        $total = strlen($frame);
        while ($written < $total) {
            $n = fwrite($this->stdin, substr($frame, $written));
            if ($n === false || $n === 0) {
                throw new RuntimeException('Failed writing frame to LSP server stdin.');
            }
            $written += $n;
        }
        fflush($this->stdin);
    }

    private function pumpOnce(float $waitSeconds): void
    {
        if (!is_resource($this->stdout)) {
            return;
        }

        $read = [$this->stdout];
        if (is_resource($this->stderr)) {
            $read[] = $this->stderr;
        }
        $write = null;
        $except = null;

        $sec = (int) floor($waitSeconds);
        $usec = (int) (($waitSeconds - $sec) * 1_000_000);
        $ready = @stream_select($read, $write, $except, $sec, $usec);

        if ($ready !== false && $ready > 0) {
            foreach ($read as $stream) {
                $chunk = fread($stream, 65536);
                if (!is_string($chunk) || $chunk === '') {
                    continue;
                }
                if ($stream === $this->stdout) {
                    $this->readBuffer .= $chunk;
                } elseif ($stream === $this->stderr) {
                    $this->appendStderr($chunk);
                }
            }
        }

        $this->consumeFrames();
    }

    private function consumeFrames(): void
    {
        while (true) {
            $headerEnd = strpos($this->readBuffer, "\r\n\r\n");
            if ($headerEnd === false) {
                return;
            }

            $headerBlock = substr($this->readBuffer, 0, $headerEnd);
            $contentLength = null;
            foreach (explode("\r\n", $headerBlock) as $line) {
                $parts = explode(':', $line, 2);
                if (count($parts) === 2 && strtolower(trim($parts[0])) === 'content-length') {
                    $contentLength = (int) trim($parts[1]);
                }
            }

            if ($contentLength === null || $contentLength < 0) {
                throw new RuntimeException('Malformed LSP frame header (missing Content-Length): ' . $headerBlock);
            }

            $frameEnd = $headerEnd + 4 + $contentLength;
            if (strlen($this->readBuffer) < $frameEnd) {
                return;
            }

            $body = substr($this->readBuffer, $headerEnd + 4, $contentLength);
            $this->readBuffer = substr($this->readBuffer, $frameEnd);

            try {
                /** @var array<string, mixed> $msg */
                $msg = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException $e) {
                throw new RuntimeException('Invalid JSON in LSP frame: ' . $e->getMessage() . ' | body: ' . $body, 0, $e);
            }

            $this->dispatchIncomingMessage($msg);
        }
    }

    /**
     * @param array<string, mixed> $msg
     */
    private function dispatchIncomingMessage(array $msg): void
    {
        $hasId = array_key_exists('id', $msg);
        $method = is_string($msg['method'] ?? null) ? $msg['method'] : null;

        if ($hasId && $method === null) {
            $id = $msg['id'];
            if (is_int($id) || is_string($id)) {
                $this->responsesById[$id] = $msg;
            }

            return;
        }

        if ($hasId && $method !== null) {
            $this->sendFrame([
                'jsonrpc' => '2.0',
                'id' => $msg['id'],
                'result' => null,
            ]);

            return;
        }

        if ($method === 'textDocument/publishDiagnostics' && is_array($msg['params'] ?? null)) {
            $params = $msg['params'];
            $uri = is_string($params['uri'] ?? null) ? self::normalizeUri($params['uri']) : '';
            $version = is_int($params['version'] ?? null) ? $params['version'] : null;
            $rawDiagnostics = is_array($params['diagnostics'] ?? null) ? array_values($params['diagnostics']) : [];
            /** @var list<array<string, mixed>> $diagnostics */
            $diagnostics = array_values(array_filter($rawDiagnostics, 'is_array'));

            ++$this->notificationSeq;
            if ($uri !== '') {
                $this->diagnosticsHistory[$uri][] = [
                    'seq' => $this->notificationSeq,
                    'version' => $version,
                    'diagnostics' => $diagnostics,
                ];
            }
        }
    }

    /**
     * @return array{seq: int, version: ?int, diagnostics: list<array<string, mixed>>}|null
     */
    private function findDiagnosticsAfter(string $normUri, ?int $afterSeq): ?array
    {
        $history = $this->diagnosticsHistory[$normUri] ?? [];
        for ($i = count($history) - 1; $i >= 0; --$i) {
            $entry = $history[$i];
            if ($afterSeq === null || $entry['seq'] > $afterSeq) {
                return $entry;
            }
        }

        return null;
    }

    private static function normalizeUri(string $uri): string
    {
        if (!str_starts_with($uri, 'file://')) {
            return $uri;
        }
        $path = rawurldecode(substr($uri, 7));
        $real = realpath($path);

        return self::pathToUri($real !== false ? $real : $path);
    }

    private function drainStderr(): void
    {
        if (!is_resource($this->stderr)) {
            return;
        }
        while (true) {
            $chunk = fread($this->stderr, 65536);
            if (!is_string($chunk) || $chunk === '') {
                break;
            }
            $this->appendStderr($chunk);
        }
    }

    private function appendStderr(string $chunk): void
    {
        $this->stderrBuffer .= $chunk;
        if (strlen($this->stderrBuffer) > 16384) {
            $this->stderrBuffer = substr($this->stderrBuffer, -16384);
        }
    }
}
