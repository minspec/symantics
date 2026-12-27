<?php

declare(strict_types=1);

namespace Minspec\Symantics\Drivers;

use JsonException;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * Manages a fresh loopback-only PHP built-in web server for a disposable
 * Symfony Demo workspace and drives real headless Chromium via Playwright
 * (`tests/browser/demo-search.mjs`).
 *
 * Every invocation starts a brand-new PHP server process (with opcache disabled
 * and cache cleared) and terminates it unconditionally in `finally`.
 */
final class DemoBrowserDriver
{
    private ?Process $activeServer = null;

    public function __construct(
        private readonly string $repoRoot,
        private readonly WorkspaceManager $workspaces,
        private readonly DemoWorkspaceManager $demoWorkspaces,
    ) {
    }

    /**
     * @param list<string> $queries
     * @return array{
     *   ok: bool,
     *   server_pid: int,
     *   base_url: string,
     *   initial_status: int,
     *   chromium_executable: string,
     *   document_token: string,
     *   console_errors: list<string>,
     *   page_errors: list<string>,
     *   failed_requests: list<array{url: string, status: int}>,
     *   observations: list<array{
     *     query: string,
     *     live_request_status: int,
     *     live_request_url: string,
     *     live_props_query: ?string,
     *     same_document: bool,
     *     titles: list<string>,
     *     has_known_lorem_post: bool,
     *     has_no_results_state: bool,
     *     no_results_text: ?string,
     *     console_errors: list<string>,
     *     page_errors: list<string>
     *   }>,
     *   by_query: array<string, array{
     *     query: string,
     *     live_request_status: int,
     *     live_request_url: string,
     *     live_props_query: ?string,
     *     same_document: bool,
     *     titles: list<string>,
     *     has_known_lorem_post: bool,
     *     has_no_results_state: bool,
     *     no_results_text: ?string,
     *     console_errors: list<string>,
     *     page_errors: list<string>
     *   }>
     * }
     */
    public function runSearchSequence(
        string $demoDir,
        array $queries,
        bool $clearCacheBeforeStart = true,
    ): array {
        if ($queries === []) {
            throw new RuntimeException('DemoBrowserDriver::runSearchSequence requires at least one query.');
        }

        if ($clearCacheBeforeStart) {
            $this->demoWorkspaces->clearCache($demoDir);
        }

        $scriptPath = rtrim($this->repoRoot, '/') . '/tests/browser/demo-search.mjs';
        if (!is_file($scriptPath)) {
            throw new RuntimeException('Missing Playwright runner script: ' . $scriptPath);
        }

        $routerScript = $this->createRouterScript();
        $artifactDir = sys_get_temp_dir() . '/symantics-pw-failure-' . bin2hex(random_bytes(5));

        $port = $this->allocateLoopbackPort();
        $baseUrl = sprintf('http://127.0.0.1:%d', $port);

        $serverEnv = array_merge($_ENV, [
            'APP_ENV' => 'dev',
            'APP_DEBUG' => '1',
            'MAILER_DSN' => 'null://null',
        ]);

        $server = new Process(
            [
                PHP_BINARY,
                '-d',
                'opcache.enable=0',
                '-d',
                'opcache.enable_cli=0',
                '-S',
                sprintf('127.0.0.1:%d', $port),
                '-t',
                'public',
                $routerScript,
            ],
            $demoDir,
            $serverEnv,
        );
        $server->setTimeout(null);
        $server->start();
        $this->activeServer = $server;

        try {
            $serverPid = $server->getPid();
            if ($serverPid === null || $serverPid <= 0) {
                throw new RuntimeException('Failed to capture PHP built-in server PID.');
            }

            $this->waitForSearchPageReady($server, $baseUrl);

            $nodeProcess = new Process(
                [
                    'node',
                    $scriptPath,
                    '--base-url=' . $baseUrl,
                    '--queries=' . json_encode(array_values($queries), JSON_THROW_ON_ERROR),
                    '--artifact-dir=' . $artifactDir,
                ],
                rtrim($this->repoRoot, '/') . '/tests/browser',
                $_ENV,
            );
            $nodeProcess->setTimeout(90);
            $nodeProcess->run();

            $stdout = trim($nodeProcess->getOutput());
            $stderr = trim($nodeProcess->getErrorOutput());

            if ($stdout === '') {
                throw new RuntimeException(sprintf(
                    "Playwright runner produced empty stdout (exit %d).\n--- node stderr ---\n%s\n--- php server stderr ---\n%s",
                    $nodeProcess->getExitCode() ?? -1,
                    $stderr,
                    $server->getErrorOutput(),
                ));
            }

            try {
                /** @var array<string, mixed> $decoded */
                $decoded = json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException $e) {
                throw new RuntimeException(sprintf(
                    "Playwright runner emitted invalid JSON (exit %d): %s\n--- stdout ---\n%s\n--- stderr ---\n%s",
                    $nodeProcess->getExitCode() ?? -1,
                    $e->getMessage(),
                    $stdout,
                    $stderr,
                ), 0, $e);
            }

            if (!$nodeProcess->isSuccessful() || ($decoded['ok'] ?? false) !== true) {
                throw new RuntimeException(sprintf(
                    "Playwright browser observation failed (exit %d): %s\n--- payload ---\n%s\n--- stderr ---\n%s\n--- php server stderr ---\n%s",
                    $nodeProcess->getExitCode() ?? -1,
                    (string) ($decoded['error'] ?? 'unknown error'),
                    json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR),
                    $stderr,
                    $server->getErrorOutput(),
                ));
            }

            $byQuery = [];
            $observations = is_array($decoded['observations'] ?? null) ? $decoded['observations'] : [];
            foreach ($observations as $obs) {
                if (is_array($obs) && is_string($obs['query'] ?? null)) {
                    $byQuery[$obs['query']] = $obs;
                }
            }

            $decoded['server_pid'] = $serverPid;
            $decoded['by_query'] = $byQuery;

            /** @phpstan-ignore-next-line */
            return $decoded;
        } finally {
            $this->stopProcess($server);
            if ($this->activeServer === $server) {
                $this->activeServer = null;
            }
        }
    }

    public function close(): void
    {
        if ($this->activeServer !== null) {
            $this->stopProcess($this->activeServer);
            $this->activeServer = null;
        }
    }

    private function createRouterScript(): string
    {
        $dir = $this->workspaces->createTempDir('symantics-php-router-');
        $routerPath = $dir . '/router.php';
        $code = <<<'PHP'
<?php
$uri = urldecode(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/');
$docRoot = $_SERVER['DOCUMENT_ROOT'] ?? getcwd();
if ($uri !== '/' && is_file($docRoot . $uri)) {
    return false;
}
$_SERVER['SCRIPT_FILENAME'] = $docRoot . '/index.php';
$_SERVER['SCRIPT_NAME'] = '/index.php';
$_SERVER['PHP_SELF'] = '/index.php';
require $docRoot . '/index.php';
PHP;
        file_put_contents($routerPath, $code . "\n");

        return $routerPath;
    }

    private function allocateLoopbackPort(): int
    {
        $socket = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if ($socket === false) {
            throw new RuntimeException(sprintf('Unable to allocate loopback TCP port: %s (%d)', $errstr, $errno));
        }

        $name = stream_socket_get_name($socket, false);
        fclose($socket);

        if (!is_string($name) || !str_contains($name, ':')) {
            throw new RuntimeException('Unable to determine allocated loopback port.');
        }

        $parts = explode(':', $name);
        $port = (int) end($parts);
        if ($port <= 0) {
            throw new RuntimeException('Allocated invalid loopback port: ' . $name);
        }

        return $port;
    }

    private function waitForSearchPageReady(Process $server, string $baseUrl): void
    {
        $url = $baseUrl . '/en/blog/search';
        $deadline = microtime(true) + 25.0;
        $lastError = 'no response yet';

        while (microtime(true) < $deadline) {
            if (!$server->isRunning()) {
                throw new RuntimeException(sprintf(
                    "PHP built-in server terminated prematurely (exit %d).\n--- stdout ---\n%s\n--- stderr ---\n%s",
                    $server->getExitCode() ?? -1,
                    $server->getOutput(),
                    $server->getErrorOutput(),
                ));
            }

            $context = stream_context_create([
                'http' => [
                    'method' => 'GET',
                    'timeout' => 3.0,
                    'ignore_errors' => true,
                ],
            ]);
            $body = @file_get_contents($url, false, $context);
            $status = $this->extractHttpStatus($http_response_header ?? []);

            if (is_string($body) && $status === 200) {
                if (str_contains($body, 'data-model="query"') && str_contains($body, 'data-controller="live"')) {
                    return;
                }
                $lastError = 'HTTP 200 served without expected LiveComponent BlogSearch markup';
            } else {
                $lastError = sprintf('status=%d', $status);
            }

            usleep(150_000);
        }

        throw new RuntimeException(sprintf(
            "Timed out waiting for Symfony Demo search page readiness at %s (%s).\n--- server stdout ---\n%s\n--- server stderr ---\n%s",
            $url,
            $lastError,
            $server->getOutput(),
            $server->getErrorOutput(),
        ));
    }

    /**
     * @param list<string> $headers
     */
    private function extractHttpStatus(array $headers): int
    {
        foreach ($headers as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m) === 1) {
                return (int) $m[1];
            }
        }

        return 0;
    }

    private function stopProcess(Process $process): void
    {
        if (!$process->isRunning()) {
            return;
        }
        try {
            $process->stop(3, defined('SIGTERM') ? SIGTERM : 15);
        } catch (\Throwable) {
            // Fall through to hard kill if needed.
        }
        if ($process->isRunning() && defined('SIGKILL')) {
            try {
                $process->signal(SIGKILL);
            } catch (\Throwable) {
            }
        }
    }
}
