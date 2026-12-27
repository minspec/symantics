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
     * @return array{exitCode: int, stdout: string, stderr: string, json: array<string, mixed>}
     */
    public function discover(string $workspaceDir, ?string $app = null, ?string $env = null): array
    {
        $args = ['discover', '--project-root=.', '--format=json'];
        if ($app !== null) {
            $args[] = '--app=' . $app;
        }
        if ($env !== null) {
            $args[] = '--env=' . $env;
        }

        return $this->runJson($workspaceDir, $args);
    }

    /**
     * @return array{exitCode: int, stdout: string, stderr: string, json: array<string, mixed>}
     */
    public function resolveBySite(
        string $workspaceDir,
        string $file,
        int $line,
        int $byte,
        ?string $expectedSnapshot = null,
    ): array {
        $args = [
            'resolve',
            '--project-root=.',
            '--file=' . $file,
            '--line=' . $line,
            '--byte=' . $byte,
            '--format=json',
        ];
        if ($expectedSnapshot !== null) {
            $args[] = '--expected-snapshot=' . $expectedSnapshot;
        }

        return $this->runJson($workspaceDir, $args);
    }

    /**
     * @return array{exitCode: int, stdout: string, stderr: string, json: array<string, mixed>}
     */
    public function resolveByKey(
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
            ['resolve', '--project-root=.', '--format=json', '--stdin-json'],
            json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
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
     * @param list<string> $args
     * @return array{exitCode: int, stdout: string, stderr: string, json: array<string, mixed>}
     */
    private function runJson(string $workspaceDir, array $args, ?string $stdin = null): array
    {
        $bin = $this->assertInstalledBinary($workspaceDir);
        $process = new Process(array_merge([PHP_BINARY, $bin], $args), $workspaceDir);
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
}
