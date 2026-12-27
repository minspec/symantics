<?php

declare(strict_types=1);

namespace Minspec\Symantics\Drivers;

use JsonException;
use RuntimeException;
use stdClass;

/**
 * Real MCP stdio driver spawning unmodified Serena (`python -m symantics_serena.server`)
 * in one persistent JSON-RPC 2.0 session over stdin/stdout pipes.
 */
final class SerenaDriver
{
    private const array SYSTEM_CANDIDATE_PYTHONS = [
        '/opt/serena-env/bin/python',
    ];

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

    public function __construct(
        private readonly string $repoRoot,
    ) {
    }

    public function __destruct()
    {
        $this->close();
    }

    public static function detectSerenaPython(): string
    {
        $override = getenv('SYMANTICS_SERENA_PYTHON');
        if (is_string($override) && trim($override) !== '' && is_executable(trim($override))) {
            return trim($override);
        }

        $candidates = [];
        $home = getenv('HOME');
        if (is_string($home) && trim($home) !== '') {
            $candidates[] = rtrim(trim($home), '/') . '/.local/share/uv/tools/serena-agent/bin/python';
        }
        foreach (self::SYSTEM_CANDIDATE_PYTHONS as $candidate) {
            $candidates[] = $candidate;
        }

        foreach ($candidates as $candidate) {
            if (is_file($candidate) && is_executable($candidate)) {
                return $candidate;
            }
        }

        throw new RuntimeException(sprintf(
            'Unable to locate Serena Python interpreter. Checked SYMANTICS_SERENA_PYTHON and [%s].',
            implode(', ', $candidates),
        ));
    }

    public function start(?string $hostBinaryPath = null, ?string $projectPath = null): void
    {
        $this->close();

        $pythonBin = self::detectSerenaPython();
        $serenaSrc = rtrim($this->repoRoot, '/') . '/integrations/serena/src';
        if (!is_dir($serenaSrc)) {
            throw new RuntimeException('Missing Serena adapter source dir: ' . $serenaSrc);
        }

        $env = getenv();
        if (!is_array($env)) {
            $env = [];
        }
        $existingPythonPath = is_string($env['PYTHONPATH'] ?? null) ? $env['PYTHONPATH'] : '';
        $env['PYTHONPATH'] = $existingPythonPath !== ''
            ? $serenaSrc . PATH_SEPARATOR . $existingPythonPath
            : $serenaSrc;

        if ($hostBinaryPath !== null) {
            $env['SYMANTICS_HOST_BINARY'] = $hostBinaryPath;
        } else {
            unset($env['SYMANTICS_HOST_BINARY']);
        }

        if ($projectPath !== null) {
            $env['SYMANTICS_SERENA_PROJECT'] = $projectPath;
        } else {
            unset($env['SYMANTICS_SERENA_PROJECT']);
        }

        $cmd = [$pythonBin, '-m', 'symantics_serena.server'];
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $pipes = [];
        $proc = proc_open($cmd, $descriptors, $pipes, $this->repoRoot, $env);
        if (!is_resource($proc)) {
            throw new RuntimeException('Failed to spawn Serena MCP server: ' . implode(' ', $cmd));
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

    /**
     * @return array<string, mixed>
     */
    public function initialize(): array
    {
        $resp = $this->request('initialize', [
            'protocolVersion' => '2024-11-05',
            'capabilities' => new stdClass(),
            'clientInfo' => [
                'name' => 'symantics-acceptance-driver',
                'version' => '0.1.0',
            ],
        ], 30.0);

        if (isset($resp['error'])) {
            throw new RuntimeException('Serena MCP initialize failed: ' . json_encode($resp['error']));
        }

        $this->notify('notifications/initialized', new stdClass());

        $result = $resp['result'] ?? null;
        if (!is_array($result)) {
            throw new RuntimeException('Serena MCP initialize returned invalid result: ' . json_encode($resp));
        }

        /** @var array<string, mixed> $result */
        return $result;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listTools(): array
    {
        $resp = $this->request('tools/list', new stdClass(), 20.0);
        if (isset($resp['error'])) {
            throw new RuntimeException('Serena MCP tools/list failed: ' . json_encode($resp['error']));
        }
        $tools = $resp['result']['tools'] ?? null;
        if (!is_array($tools)) {
            throw new RuntimeException('Serena MCP tools/list missing result.tools: ' . json_encode($resp));
        }

        /** @var list<array<string, mixed>> $list */
        $list = array_values(array_filter($tools, 'is_array'));

        return $list;
    }

    /**
     * @return list<string>
     */
    public function listToolNames(): array
    {
        $names = [];
        foreach ($this->listTools() as $tool) {
            if (is_string($tool['name'] ?? null)) {
                $names[] = $tool['name'];
            }
        }

        return $names;
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array{
     *     isError: bool,
     *     rawText: string,
     *     json: ?array<string, mixed>,
     *     rpcError: ?array<string, mixed>,
     *     raw: array<string, mixed>
     * }
     */
    public function callTool(string $name, array $arguments = [], float $timeoutSeconds = 30.0): array
    {
        $resp = $this->request('tools/call', [
            'name' => $name,
            'arguments' => $arguments === [] ? new stdClass() : $arguments,
        ], $timeoutSeconds);

        if (isset($resp['error']) && is_array($resp['error'])) {
            /** @var array<string, mixed> $rpcError */
            $rpcError = $resp['error'];

            return [
                'isError' => true,
                'rawText' => (string) ($rpcError['message'] ?? json_encode($rpcError)),
                'json' => null,
                'rpcError' => $rpcError,
                'raw' => $resp,
            ];
        }

        $result = is_array($resp['result'] ?? null) ? $resp['result'] : [];
        $isError = (bool) ($result['isError'] ?? false);

        $rawText = '';
        $content = $result['content'] ?? [];
        if (is_array($content)) {
            $parts = [];
            foreach ($content as $block) {
                if (is_array($block) && is_string($block['text'] ?? null)) {
                    $parts[] = $block['text'];
                }
            }
            $rawText = implode("\n", $parts);
        }

        $decoded = null;
        $trimmed = trim($rawText);
        if ($trimmed !== '') {
            $parsed = json_decode($trimmed, true);
            if (is_array($parsed)) {
                /** @var array<string, mixed> $parsed */
                $decoded = $parsed;
            }
        }

        if ($decoded === null && is_array($result['structuredContent'] ?? null)) {
            $sc = $result['structuredContent'];
            if (is_string($sc['result'] ?? null)) {
                $parsed = json_decode($sc['result'], true);
                if (is_array($parsed)) {
                    /** @var array<string, mixed> $parsed */
                    $decoded = $parsed;
                }
            } elseif (isset($sc['version'], $sc['ok'])) {
                /** @var array<string, mixed> $sc */
                $decoded = $sc;
            }
        }

        return [
            'isError' => $isError,
            'rawText' => $rawText,
            'json' => $decoded,
            'rpcError' => null,
            'raw' => $resp,
        ];
    }

    /**
     * @param array<string, string> $buffers
     * @return array{isError: bool, rawText: string, json: ?array<string, mixed>, rpcError: ?array<string, mixed>, raw: array<string, mixed>}
     */
    public function discover(
        string $projectRoot,
        array $buffers = [],
        bool $allowProjectExecution = false,
    ): array {
        return $this->callTool('symantics_discover', [
            'project_root' => $projectRoot,
            'buffers_json' => json_encode($buffers === [] ? new stdClass() : $buffers, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            'allow_project_execution' => $allowProjectExecution,
        ]);
    }

    /**
     * @param array<string, string> $buffers
     * @return array{isError: bool, rawText: string, json: ?array<string, mixed>, rpcError: ?array<string, mixed>, raw: array<string, mixed>}
     */
    public function resolveBySite(
        string $projectRoot,
        string $file,
        int $line,
        int $byte = -1,
        string $expectedSnapshot = '',
        array $buffers = [],
        bool $allowProjectExecution = false,
        bool $useProjectBinary = false,
    ): array {
        return $this->callTool('symantics_resolve', [
            'project_root' => $projectRoot,
            'expected_snapshot' => $expectedSnapshot,
            'file' => $file,
            'line' => $line,
            'byte' => $byte,
            'buffers_json' => json_encode($buffers === [] ? new stdClass() : $buffers, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            'allow_project_execution' => $allowProjectExecution,
            'use_project_binary' => $useProjectBinary,
        ]);
    }

    /**
     * @param array<string, string> $buffers
     * @return array{isError: bool, rawText: string, json: ?array<string, mixed>, rpcError: ?array<string, mixed>, raw: array<string, mixed>}
     */
    public function resolveByKey(
        string $projectRoot,
        string $domain,
        string $value,
        string $expectedSnapshot = '',
        array $buffers = [],
        bool $allowProjectExecution = false,
        bool $useProjectBinary = false,
    ): array {
        return $this->callTool('symantics_resolve', [
            'project_root' => $projectRoot,
            'expected_snapshot' => $expectedSnapshot,
            'domain' => $domain,
            'value' => $value,
            'buffers_json' => json_encode($buffers === [] ? new stdClass() : $buffers, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            'allow_project_execution' => $allowProjectExecution,
            'use_project_binary' => $useProjectBinary,
        ]);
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
            $deadline = microtime(true) + 2.0;
            while (microtime(true) < $deadline) {
                $status = proc_get_status($this->process);
                if (!($status['running'] ?? false)) {
                    break;
                }
                usleep(25_000);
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

    /**
     * @return array<string, mixed>
     */
    private function request(string $method, mixed $params, float $timeoutSeconds): array
    {
        $id = $this->nextId++;
        $this->sendLine([
            'jsonrpc' => '2.0',
            'id' => $id,
            'method' => $method,
            'params' => $params,
        ]);

        $deadline = microtime(true) + $timeoutSeconds;
        while (!array_key_exists($id, $this->responsesById)) {
            $remaining = $deadline - microtime(true);
            if ($remaining <= 0.0) {
                throw new RuntimeException(sprintf(
                    'Timed out waiting for Serena MCP reply to %s (id=%d). stderr: %s',
                    $method,
                    $id,
                    $this->getStderr(),
                ));
            }
            if (!$this->isRunning() && $this->stdout !== null && feof($this->stdout)) {
                throw new RuntimeException(sprintf(
                    'Serena MCP server exited before replying to %s (id=%d). stderr: %s',
                    $method,
                    $id,
                    $this->getStderr(),
                ));
            }
            $this->pumpOnce(min(0.1, $remaining));
        }

        $resp = $this->responsesById[$id];
        unset($this->responsesById[$id]);

        return $resp;
    }

    private function notify(string $method, mixed $params): void
    {
        $this->sendLine([
            'jsonrpc' => '2.0',
            'method' => $method,
            'params' => $params,
        ]);
    }

    /**
     * @param array<string, mixed> $message
     */
    private function sendLine(array $message): void
    {
        if (!is_resource($this->stdin)) {
            throw new RuntimeException('Serena MCP stdin is not open.');
        }

        $line = json_encode($message, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
        $written = 0;
        $total = strlen($line);
        while ($written < $total) {
            $n = fwrite($this->stdin, substr($line, $written));
            if ($n === false || $n === 0) {
                throw new RuntimeException('Failed writing JSON-RPC line to Serena MCP stdin.');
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

        $this->consumeLines();
    }

    private function consumeLines(): void
    {
        while (($nlPos = strpos($this->readBuffer, "\n")) !== false) {
            $line = trim(substr($this->readBuffer, 0, $nlPos));
            $this->readBuffer = substr($this->readBuffer, $nlPos + 1);
            if ($line === '') {
                continue;
            }

            try {
                /** @var array<string, mixed> $msg */
                $msg = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                continue;
            }

            if (array_key_exists('id', $msg) && !isset($msg['method'])) {
                $id = $msg['id'];
                if (is_int($id) || is_string($id)) {
                    $this->responsesById[$id] = $msg;
                }
            }
        }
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
