<?php

declare(strict_types=1);

namespace Minspec\Symantics\Drivers;

use JsonException;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * Executes the consumer-installed vendor/bin/symantics CLI binary as a black-box
 * public driver and parses machine JSON output on stdout.
 */
final class CliDriver
{
    public function __construct(
        private readonly string $repoRoot,
    ) {
    }

    public function assertInstalledBinary(string $workspaceDir): string
    {
        $bin = rtrim($workspaceDir, '/') . '/vendor/bin/symantics';
        if (!is_file($bin)) {
            throw new RuntimeException('Installed vendor/bin/symantics binary not found in ' . $workspaceDir);
        }

        $realBin = realpath($bin);
        $realWs = realpath($workspaceDir);
        $realRepoPackages = realpath(rtrim($this->repoRoot, '/') . '/packages');

        if ($realBin === false || $realWs === false) {
            throw new RuntimeException('Unable to resolve vendor/bin/symantics realpath in ' . $workspaceDir);
        }
        if (!str_starts_with($realBin, $realWs . '/vendor/')) {
            throw new RuntimeException(sprintf(
                'vendor/bin/symantics resolved outside consumer vendor/: %s (workspace=%s)',
                $realBin,
                $realWs,
            ));
        }
        if ($realRepoPackages !== false && str_starts_with($realBin, $realRepoPackages . '/')) {
            throw new RuntimeException('vendor/bin/symantics points directly to monorepo packages/: ' . $realBin);
        }

        return $bin;
    }

    /**
     * @param array<string, string>|null $buffers
     * @param array<string, mixed> $extraPayload
     * @return array{exitCode: int, stdout: string, stderr: string, json: array<string, mixed>}
     */
    public function discover(
        string $workspaceDir,
        ?string $app = null,
        ?string $env = null,
        ?array $buffers = null,
        ?string $binaryOverride = null,
        array $extraPayload = [],
    ): array {
        $projectRootArg = $binaryOverride !== null ? $workspaceDir : '.';
        $args = ['discover', '--project-root=' . $projectRootArg, '--format=json'];
        if ($app !== null) {
            $args[] = '--app=' . $app;
        }
        if ($env !== null) {
            $args[] = '--env=' . $env;
        }

        $stdin = null;
        if ($buffers !== null || $extraPayload !== []) {
            $payload = $extraPayload;
            if ($buffers !== null) {
                $payload['buffers'] = $buffers === [] ? new \stdClass() : $buffers;
            }
            $args[] = '--stdin-json';
            $stdin = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        }

        return $this->runJson($workspaceDir, $args, $stdin, $binaryOverride);
    }

    /**
     * @param array<string, string>|null $buffers
     * @param array<string, mixed> $extraPayload
     * @return array{exitCode: int, stdout: string, stderr: string, json: array<string, mixed>}
     */
    public function resolveBySite(
        string $workspaceDir,
        string $file,
        int $line,
        int $byte,
        ?string $expectedSnapshot = null,
        ?array $buffers = null,
        ?string $binaryOverride = null,
        array $extraPayload = [],
    ): array {
        $projectRootArg = $binaryOverride !== null ? $workspaceDir : '.';

        if ($buffers !== null || $extraPayload !== []) {
            $payload = array_merge([
                'site' => [
                    'file' => $file,
                    'line' => $line,
                    'byte' => $byte,
                ],
            ], $extraPayload);
            if ($expectedSnapshot !== null) {
                $payload['expected_snapshot'] = $expectedSnapshot;
            }
            if ($buffers !== null) {
                $payload['buffers'] = $buffers === [] ? new \stdClass() : $buffers;
            }

            return $this->runJson(
                $workspaceDir,
                ['resolve', '--project-root=' . $projectRootArg, '--format=json', '--stdin-json'],
                json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                $binaryOverride,
            );
        }

        $args = [
            'resolve',
            '--project-root=' . $projectRootArg,
            '--file=' . $file,
            '--line=' . $line,
            '--byte=' . $byte,
            '--format=json',
        ];
        if ($expectedSnapshot !== null) {
            $args[] = '--expected-snapshot=' . $expectedSnapshot;
        }

        return $this->runJson($workspaceDir, $args, null, $binaryOverride);
    }

    /**
     * @param array<string, string>|null $buffers
     * @param array<string, mixed> $extraPayload
     * @return array{exitCode: int, stdout: string, stderr: string, json: array<string, mixed>}
     */
    public function resolveByKey(
        string $workspaceDir,
        string $domain,
        string $value,
        ?string $expectedSnapshot = null,
        ?array $buffers = null,
        ?string $binaryOverride = null,
        array $extraPayload = [],
    ): array {
        $projectRootArg = $binaryOverride !== null ? $workspaceDir : '.';
        $payload = array_merge([
            'key' => [
                'domain' => $domain,
                'value' => $value,
            ],
        ], $extraPayload);
        if ($expectedSnapshot !== null) {
            $payload['expected_snapshot'] = $expectedSnapshot;
        }
        if ($buffers !== null) {
            $payload['buffers'] = $buffers === [] ? new \stdClass() : $buffers;
        }

        return $this->runJson(
            $workspaceDir,
            ['resolve', '--project-root=' . $projectRootArg, '--format=json', '--stdin-json'],
            json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            $binaryOverride,
        );
    }

    /**
     * @return array{exitCode: int, stdout: string, stderr: string, json: array<string, mixed>}
     */
    public function explainByKey(
        string $workspaceDir,
        string $domain,
        string $value,
        ?string $expectedSnapshot = null,
    ): array {
        $payload = [
            'key' => [
                'domain' => $domain,
                'value' => $value,
            ],
        ];
        if ($expectedSnapshot !== null) {
            $payload['expected_snapshot'] = $expectedSnapshot;
        }

        return $this->runJson(
            $workspaceDir,
            ['explain', '--project-root=.', '--format=json', '--stdin-json'],
            json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        );
    }

    /**
     * @param array<string, mixed>|null $observation
     * @param array<string, string>|null $buffers
     * @param array<string, mixed> $extraPayload
     * @return array{exitCode: int, stdout: string, stderr: string, json: array<string, mixed>}
     */
    public function explainBySite(
        string $workspaceDir,
        string $file,
        int $line,
        ?int $byte = null,
        ?string $expectedSnapshot = null,
        ?array $observation = null,
        ?array $buffers = null,
        ?string $binaryOverride = null,
        array $extraPayload = [],
    ): array {
        $projectRootArg = $binaryOverride !== null ? $workspaceDir : '.';
        $args = [
            'explain',
            '--project-root=' . $projectRootArg,
            '--file=' . $file,
            '--line=' . $line,
            '--format=json',
        ];
        if ($byte !== null) {
            $args[] = '--byte=' . $byte;
        }
        if ($expectedSnapshot !== null) {
            $args[] = '--expected-snapshot=' . $expectedSnapshot;
        }

        $stdin = null;
        if ($observation !== null || $buffers !== null || $extraPayload !== []) {
            $payload = $extraPayload;
            if ($observation !== null) {
                $payload['observation'] = $observation;
            }
            if ($buffers !== null) {
                $payload['buffers'] = $buffers === [] ? new \stdClass() : $buffers;
            }
            $args[] = '--stdin-json';
            $stdin = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        }

        return $this->runJson($workspaceDir, $args, $stdin, $binaryOverride);
    }

    /**
     * @param list<string> $args
     * @return array{exitCode: int, stdout: string, stderr: string, json: array<string, mixed>}
     */
    private function runJson(
        string $workspaceDir,
        array $args,
        ?string $stdin = null,
        ?string $binaryOverride = null,
    ): array {
        if ($binaryOverride !== null) {
            $bin = $this->assertHostBinaryIsolated($binaryOverride, $workspaceDir);
            $cwd = dirname($bin);
        } else {
            $bin = $this->assertInstalledBinary($workspaceDir);
            $cwd = $workspaceDir;
        }

        $process = new Process(array_merge([PHP_BINARY, $bin], $args), $cwd);
        if ($stdin !== null) {
            $process->setInput($stdin);
        }
        $process->setTimeout(60);
        $process->run();

        $stdout = trim($process->getOutput());
        $stderr = trim($process->getErrorOutput());
        $exitCode = $process->getExitCode() ?? -1;

        if ($stdout === '') {
            throw new RuntimeException(sprintf(
                "vendor/bin/symantics %s produced empty stdout (exit %d). stderr:\n%s",
                implode(' ', $args),
                $exitCode,
                $stderr,
            ));
        }

        try {
            $decoded = json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new RuntimeException(sprintf(
                "vendor/bin/symantics %s produced invalid JSON on stdout (exit %d): %s\n--- stdout ---\n%s\n--- stderr ---\n%s",
                implode(' ', $args),
                $exitCode,
                $e->getMessage(),
                $stdout,
                $stderr,
            ), 0, $e);
        }

        if (!is_array($decoded)) {
            throw new RuntimeException('CLI stdout JSON did not decode to an object: ' . $stdout);
        }

        /** @var array<string, mixed> $decoded */
        return [
            'exitCode' => $exitCode,
            'stdout' => $stdout,
            'stderr' => $stderr,
            'json' => $decoded,
        ];
    }

    private function assertHostBinaryIsolated(string $binaryPath, string $workspaceDir): string
    {
        if (!is_file($binaryPath)) {
            throw new RuntimeException('Host isolated symantics binary not found: ' . $binaryPath);
        }
        $realBin = realpath($binaryPath);
        $realWs = realpath($workspaceDir);
        $realRepoPackages = realpath(rtrim($this->repoRoot, '/') . '/packages');

        if ($realBin === false || $realWs === false) {
            throw new RuntimeException('Unable to resolve host binary or workspace path.');
        }
        if (str_starts_with($realBin, $realWs . '/')) {
            throw new RuntimeException('Host binary must live completely outside target workspace: ' . $realBin);
        }
        if ($realRepoPackages !== false && str_starts_with($realBin, $realRepoPackages . '/')) {
            throw new RuntimeException('Host binary points directly to monorepo packages/: ' . $realBin);
        }

        return $binaryPath;
    }
}
