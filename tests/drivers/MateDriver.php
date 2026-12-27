<?php

declare(strict_types=1);

namespace Minspec\Symantics\Drivers;

use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * Real Symfony AI Mate transport driver exercising an isolated disposable
 * Mate client requiring symfony/ai-mate, symfony/ai-mate-composer-plugin, and
 * minspec/symantics-mate-extension from packaged zip artifacts.
 */
final class MateDriver
{
    private ?string $clientDir = null;
    private ?string $hostBinaryPath = null;

    public function __construct(
        private readonly WorkspaceManager $workspaces,
        private readonly ArtifactRepositoryBuilder $artifacts,
    ) {
    }

    public function createClient(string $symanticsWithMateRepoDir, string $hostSymanticsBinary): string
    {
        $clientDir = $this->workspaces->createTempDir('symantics-mate-client-');

        $composer = [
            'name' => 'disposable/symantics-mate-client',
            'type' => 'project',
            'license' => 'MIT',
            'minimum-stability' => 'beta',
            'prefer-stable' => true,
            'repositories' => [
                ['type' => 'composer', 'url' => 'file://' . $symanticsWithMateRepoDir],
            ],
            'require' => [
                'php' => '>=8.4',
                'symfony/ai-mate' => '^1.0@beta',
                'symfony/ai-mate-composer-plugin' => '^1.0@beta',
                'minspec/symantics-mate-extension' => '^0.1',
            ],
            'config' => [
                'allow-plugins' => [
                    'symfony/ai-mate-composer-plugin' => true,
                ],
                'sort-packages' => true,
            ],
        ];

        file_put_contents(
            $clientDir . '/composer.json',
            json_encode($composer, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n",
        );

        $this->workspaces->runComposer($clientDir, [
            'update',
            '--no-interaction',
            '--no-progress',
            '--prefer-dist',
        ]);

        $this->artifacts->assertNoSymlinks(
            $clientDir . '/vendor/minspec',
            'SYM-03.mate_extension_no_symlinks',
        );

        if (!is_file($clientDir . '/vendor/bin/mate')) {
            throw new RuntimeException('Disposable Mate client missing vendor/bin/mate in ' . $clientDir);
        }

        $this->clientDir = $clientDir;
        $this->hostBinaryPath = $hostSymanticsBinary;

        return $clientDir;
    }

    public function getClientDir(): string
    {
        if ($this->clientDir === null) {
            throw new RuntimeException('Mate client has not been created yet.');
        }

        return $this->clientDir;
    }

    /**
     * @return array{exitCode: int, stdout: string, stderr: string}
     */
    public function init(): array
    {
        return $this->runMate(['init', '--no-interaction', '--no-ansi']);
    }

    /**
     * @return array{exitCode: int, stdout: string, stderr: string}
     */
    public function discoverExtensions(): array
    {
        return $this->runMate(['discover', '--no-interaction', '--no-ansi']);
    }

    /**
     * @return array{exitCode: int, stdout: string, stderr: string}
     */
    public function debugExtensions(): array
    {
        return $this->runMate(['debug:extensions', '--no-ansi']);
    }

    /**
     * @return array{exitCode: int, stdout: string, stderr: string}
     */
    public function listTools(): array
    {
        return $this->runMate(['tools:list', '--no-ansi']);
    }

    /**
     * @param array<string, mixed> $params
     * @return array{exitCode: int, stdout: string, stderr: string, json: ?array<string, mixed>}
     */
    public function callTool(string $toolName, array $params): array
    {
        $encodedParams = json_encode($params, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $res = $this->runMate([
            'tools:call',
            $toolName,
            '--json=' . $encodedParams,
            '--format=json',
            '--no-interaction',
            '--no-ansi',
        ]);

        $decoded = null;
        $trimmed = trim($res['stdout']);
        if ($trimmed !== '') {
            $parsed = json_decode($trimmed, true);
            if (is_array($parsed)) {
                /** @var array<string, mixed> $parsed */
                $decoded = $parsed;
            }
        }

        return [
            'exitCode' => $res['exitCode'],
            'stdout' => $res['stdout'],
            'stderr' => $res['stderr'],
            'json' => $decoded,
        ];
    }

    /**
     * @return array{exitCode: int, stdout: string, stderr: string, json: ?array<string, mixed>}
     */
    public function symanticsDiscover(string $projectRoot): array
    {
        return $this->callTool('symantics-discover', [
            'projectRoot' => $projectRoot,
        ]);
    }

    /**
     * @return array{exitCode: int, stdout: string, stderr: string, json: ?array<string, mixed>}
     */
    public function symanticsResolveBySite(
        string $projectRoot,
        string $file,
        int $line,
        int $byte = -1,
        string $expectedSnapshot = '',
    ): array {
        return $this->callTool('symantics-resolve', [
            'projectRoot' => $projectRoot,
            'expectedSnapshot' => $expectedSnapshot,
            'file' => $file,
            'line' => $line,
            'byte' => $byte,
        ]);
    }

    /**
     * @return array{exitCode: int, stdout: string, stderr: string, json: ?array<string, mixed>}
     */
    public function symanticsResolveByKey(
        string $projectRoot,
        string $domain,
        string $value,
        string $expectedSnapshot = '',
    ): array {
        return $this->callTool('symantics-resolve', [
            'projectRoot' => $projectRoot,
            'expectedSnapshot' => $expectedSnapshot,
            'domain' => $domain,
            'value' => $value,
        ]);
    }

    /**
     * @param list<string> $args
     * @return array{exitCode: int, stdout: string, stderr: string}
     */
    private function runMate(array $args): array
    {
        $clientDir = $this->getClientDir();
        $env = getenv();
        if (!is_array($env)) {
            $env = [];
        }
        if ($this->hostBinaryPath !== null) {
            $env['SYMANTICS_HOST_BINARY'] = $this->hostBinaryPath;
            $env['SYMANTICS_BIN'] = $this->hostBinaryPath;
        }

        $process = new Process(
            array_merge([PHP_BINARY, $clientDir . '/vendor/bin/mate'], $args),
            $clientDir,
            $env,
        );
        $process->setTimeout(60);
        $process->run();

        return [
            'exitCode' => $process->getExitCode() ?? -1,
            'stdout' => $process->getOutput(),
            'stderr' => $process->getErrorOutput(),
        ];
    }
}
