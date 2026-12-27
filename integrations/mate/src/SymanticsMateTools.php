<?php

declare(strict_types=1);

namespace Minspec\Symantics\Mate;

use JsonException;
use stdClass;
use Symfony\AI\Mate\Attribute\MateTool;

/**
 * Thin Symfony AI Mate tool bridge delegating structured Symantics operations
 * to a host-installed Symantics CLI binary without executing target project code.
 */
final class SymanticsMateTools
{
    /**
     * Discover Symantics domains and snapshot for a project workspace.
     *
     * @param string $projectRoot Workspace root directory path
     *
     * @return array<string, mixed>
     */
    #[MateTool(name: 'symantics-discover', description: 'Discover Symantics domains and snapshot')]
    public function discover(string $projectRoot): array
    {
        $root = trim($projectRoot);
        if ($root === '') {
            return $this->errorEnvelope('invalid_request', 'symantics-discover requires a non-empty projectRoot.');
        }

        return $this->invokeHostCli('discover', $root, []);
    }

    /**
     * Resolve a Symantics key or source site in a workspace.
     *
     * @param string $projectRoot      Workspace root directory path
     * @param string $expectedSnapshot Expected snapshot hash (optional)
     * @param string $domain           Semantic domain (for key lookup)
     * @param string $value            Semantic value (for key lookup)
     * @param string $file             Workspace-relative file path (for site lookup)
     * @param int    $line             1-based line number (for site lookup)
     * @param int    $byte             0-based byte offset (for site lookup, -1 if unused)
     *
     * @return array<string, mixed>
     */
    #[MateTool(name: 'symantics-resolve', description: 'Resolve a Symantics key or source site')]
    public function resolve(
        string $projectRoot,
        string $expectedSnapshot = '',
        string $domain = '',
        string $value = '',
        string $file = '',
        int $line = 0,
        int $byte = -1,
    ): array {
        $root = trim($projectRoot);
        if ($root === '') {
            return $this->errorEnvelope('invalid_request', 'symantics-resolve requires a non-empty projectRoot.');
        }

        $payload = [];
        if ($expectedSnapshot !== '') {
            $payload['expected_snapshot'] = $expectedSnapshot;
        }

        $hasKey = $domain !== '' || $value !== '';
        $hasSite = $file !== '' || $line > 0 || $byte >= 0;

        if ($hasKey && $hasSite) {
            return $this->errorEnvelope(
                'invalid_request',
                'Specify either (domain, value) or (file, line[, byte]), not both.',
            );
        }

        if ($hasKey) {
            $payload['key'] = [
                'domain' => $domain,
                'value' => $value,
            ];
        } elseif ($hasSite) {
            $site = [
                'file' => $file,
                'line' => $line,
            ];
            if ($byte >= 0) {
                $site['byte'] = $byte;
            }
            $payload['site'] = $site;
        } else {
            return $this->errorEnvelope(
                'invalid_request',
                'symantics-resolve requires either (domain, value) or (file, line).',
            );
        }

        return $this->invokeHostCli('resolve', $root, $payload);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function invokeHostCli(string $operation, string $projectRoot, array $payload): array
    {
        $binary = $this->resolveHostBinary();
        if ($binary === null) {
            return $this->errorEnvelope(
                'tool_failure',
                'Host Symantics binary (SYMANTICS_HOST_BINARY or SYMANTICS_BIN) is not configured or missing.',
            );
        }

        $cmd = [
            PHP_BINARY,
            $binary,
            $operation,
            '--project-root=' . $projectRoot,
            '--format=json',
            '--stdin-json',
        ];

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $pipes = [];
        $proc = proc_open($cmd, $descriptors, $pipes, dirname($binary));
        if (!is_resource($proc)) {
            return $this->errorEnvelope('tool_failure', 'Failed to launch host Symantics CLI binary.');
        }

        try {
            $stdinBody = json_encode(
                $payload === [] ? new stdClass() : $payload,
                JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
            );
        } catch (JsonException $e) {
            fclose($pipes[0]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($proc);

            return $this->errorEnvelope('invalid_request', 'Failed encoding request payload: ' . $e->getMessage());
        }

        fwrite($pipes[0], $stdinBody);
        fclose($pipes[0]);

        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        $exitCode = proc_close($proc);
        $trimmedStdout = is_string($stdout) ? trim($stdout) : '';
        $trimmedStderr = is_string($stderr) ? trim($stderr) : '';

        if ($trimmedStdout !== '') {
            $decoded = json_decode($trimmedStdout, true);
            if (is_array($decoded) && array_key_exists('version', $decoded) && array_key_exists('ok', $decoded)) {
                /** @var array<string, mixed> $decoded */
                return $decoded;
            }
        }

        $detail = $trimmedStderr !== '' ? $trimmedStderr : ($trimmedStdout !== '' ? $trimmedStdout : "exit code {$exitCode}");

        return $this->errorEnvelope(
            'tool_failure',
            sprintf('Host Symantics CLI %s failed (exit %d): %s', $operation, $exitCode, $detail),
        );
    }

    private function resolveHostBinary(): ?string
    {
        foreach (['SYMANTICS_HOST_BINARY', 'SYMANTICS_BIN'] as $envVar) {
            $val = getenv($envVar);
            if (is_string($val)) {
                $trimmed = trim($val);
                if ($trimmed !== '' && is_file($trimmed)) {
                    return $trimmed;
                }
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function errorEnvelope(string $code, string $message): array
    {
        return [
            'version' => 1,
            'ok' => false,
            'error' => [
                'code' => $code,
                'message' => $message,
            ],
        ];
    }
}
