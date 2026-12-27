<?php

declare(strict_types=1);

namespace Minspec\Symantics\Drivers;

use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * Manages the pinned immutable symfony/demo baseline and fresh per-scenario
 * disposable Demo copies with isolated SQLite DBs, caches, and packaged
 * minspec/symantics-bundle installation.
 */
final class DemoWorkspaceManager
{
    public const string PINNED_COMMIT = '2057831c670e25acfd093d3bf07ed4646f0f37fd';
    public const string DEFAULT_BASELINE_DIR = '/tmp/symantics-baselines/symfony-demo-ready';
    private const string UPSTREAM_REPO_URL = 'https://github.com/symfony/demo.git';

    /** @var array<string, array{bytes: string, sha256: string}> */
    private array $originalFileBackups = [];

    public function __construct(
        private readonly WorkspaceManager $workspaces,
        private readonly ArtifactRepositoryBuilder $artifacts,
    ) {
    }

    /**
     * Locates a verified pinned symfony/demo baseline (checking SYMANTICS_DEMO_BASELINE
     * then /tmp/symantics-baselines/symfony-demo-ready) or prepares one from upstream.
     */
    public function ensureBaseline(): string
    {
        $candidates = [];
        $envDir = getenv('SYMANTICS_DEMO_BASELINE');
        if (is_string($envDir) && trim($envDir) !== '') {
            $candidates[] = rtrim(trim($envDir), '/');
        }
        $candidates[] = self::DEFAULT_BASELINE_DIR;

        foreach (array_values(array_unique($candidates)) as $candidate) {
            if ($this->isValidBaseline($candidate)) {
                $real = realpath($candidate);
                if ($real !== false) {
                    return $real;
                }
            }
        }

        $targetDir = $candidates[0];
        $parentDir = dirname($targetDir);
        if (!is_dir($parentDir) && !mkdir($parentDir, 0775, true) && !is_dir($parentDir)) {
            throw new RuntimeException('Unable to create Demo baseline parent directory: ' . $parentDir);
        }

        $lockFile = $targetDir . '.lock';
        $handle = fopen($lockFile, 'c+');
        if ($handle === false) {
            throw new RuntimeException('Unable to open Demo baseline lock file: ' . $lockFile);
        }

        try {
            flock($handle, LOCK_EX);

            if ($this->isValidBaseline($targetDir)) {
                $real = realpath($targetDir);
                if ($real !== false) {
                    return $real;
                }
            }

            if (is_dir($targetDir)) {
                $this->workspaces->removeTree($targetDir);
            }

            $staging = $targetDir . '.staging-' . bin2hex(random_bytes(4));
            $this->runProcess(['git', 'clone', '--no-checkout', self::UPSTREAM_REPO_URL, $staging], $parentDir, 300);
            $this->runProcess(['git', 'checkout', '--detach', self::PINNED_COMMIT], $staging, 120);

            $head = $this->readGitHead($staging);
            if ($head !== self::PINNED_COMMIT) {
                $this->workspaces->removeTree($staging);
                throw new RuntimeException(sprintf(
                    'Cloned symfony/demo HEAD mismatch: expected %s, got %s',
                    self::PINNED_COMMIT,
                    $head ?? 'null',
                ));
            }

            $this->workspaces->runComposer($staging, ['install', '--no-interaction', '--no-progress'], 300);

            if (!$this->isValidBaseline($staging)) {
                $this->workspaces->removeTree($staging);
                throw new RuntimeException('Prepared symfony/demo baseline failed integrity check in ' . $staging);
            }

            if (!rename($staging, $targetDir)) {
                $this->workspaces->removeTree($staging);
                throw new RuntimeException('Failed to move prepared symfony/demo baseline into ' . $targetDir);
            }

            $real = realpath($targetDir);
            if ($real === false) {
                throw new RuntimeException('Unable to resolve prepared symfony/demo baseline: ' . $targetDir);
            }

            return $real;
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /**
     * Copies the pinned immutable baseline into a fresh disposable directory
     * with its own writable SQLite databases and cache, then installs
     * minspec/symantics-bundle:^0.1 as a dev dependency from zip artifacts
     * without upgrading unrelated locked packages.
     *
     * @return array{
     *   dir: string,
     *   baselineDir: string,
     *   pinnedCommit: string,
     *   lockedBefore: array<string, string>,
     *   lockedAfter: array<string, string>,
     *   addedPackages: list<string>
     * }
     */
    public function createDisposableDemoWithBundle(string $symanticsRepoDir): array
    {
        $baselineDir = $this->ensureBaseline();
        $target = $this->workspaces->createTempDir('symantics-demo-');

        $this->copyBaselineToDisposable($baselineDir, $target);

        foreach (['var/cache', 'var/log', 'var/share'] as $relVar) {
            $path = $target . '/' . $relVar;
            if (!is_dir($path) && !mkdir($path, 0775, true) && !is_dir($path)) {
                throw new RuntimeException('Unable to create Demo runtime dir: ' . $path);
            }
        }

        // Guarantee isolated writable SQLite files with distinct paths from baseline.
        foreach (['data/database.sqlite', 'data/database_test.sqlite'] as $dbRel) {
            $srcDb = $baselineDir . '/' . $dbRel;
            $dstDb = $target . '/' . $dbRel;
            if (!is_file($srcDb)) {
                throw new RuntimeException('Missing baseline SQLite database: ' . $srcDb);
            }
            if (is_link($dstDb)) {
                unlink($dstDb);
            }
            if (!copy($srcDb, $dstDb)) {
                throw new RuntimeException('Failed to copy isolated SQLite database: ' . $dstDb);
            }
            @chmod($dstDb, 0664);
        }

        $lockedBefore = $this->readLockedPackageVersions($target);

        $this->workspaces->runComposer($target, [
            'config',
            'repositories.symantics',
            'composer',
            'file://' . $symanticsRepoDir,
        ]);

        $this->workspaces->runComposer($target, [
            'require',
            '--dev',
            'minspec/symantics-bundle:^0.1',
            '--no-interaction',
            '--no-progress',
            '--prefer-dist',
        ], 240);

        $this->artifacts->assertNoSymlinks($target . '/vendor/minspec', 'DEMO.no_symlinks_in_installed_bundle');

        $lockedAfter = $this->readLockedPackageVersions($target);
        $upgraded = [];
        foreach ($lockedBefore as $pkgName => $beforeVersion) {
            if (!isset($lockedAfter[$pkgName]) || $lockedAfter[$pkgName] !== $beforeVersion) {
                $upgraded[$pkgName] = [
                    'before' => $beforeVersion,
                    'after' => $lockedAfter[$pkgName] ?? null,
                ];
            }
        }
        if ($upgraded !== []) {
            throw new AssertionFailure(
                'DEMO.no_unrelated_locked_upgrades',
                'zero unrelated package version changes in composer.lock',
                $upgraded,
                'Installing minspec/symantics-bundle modified or upgraded previously locked symfony/demo packages',
            );
        }

        $addedPackages = array_values(array_diff(array_keys($lockedAfter), array_keys($lockedBefore)));
        sort($addedPackages, SORT_STRING);

        $this->clearCache($target);

        return [
            'dir' => $target,
            'baselineDir' => $baselineDir,
            'pinnedCommit' => self::PINNED_COMMIT,
            'lockedBefore' => $lockedBefore,
            'lockedAfter' => $lockedAfter,
            'addedPackages' => $addedPackages,
        ];
    }

    /**
     * Runs upstream tests/Controller/BlogControllerTest.php inside the disposable Demo copy.
     *
     * @return array{passed: bool, exitCode: int, stdout: string, stderr: string}
     */
    public function runUpstreamBlogControllerTest(string $demoDir): array
    {
        $phpunit = rtrim($demoDir, '/') . '/vendor/bin/phpunit';
        if (!is_file($phpunit)) {
            throw new RuntimeException('Missing vendor/bin/phpunit in Demo workspace: ' . $demoDir);
        }

        $env = array_merge($_ENV, [
            'APP_ENV' => 'test',
            'APP_DEBUG' => '1',
            'MAILER_DSN' => 'null://null',
        ]);

        $process = new Process(
            [PHP_BINARY, $phpunit, 'tests/Controller/BlogControllerTest.php'],
            $demoDir,
            $env,
        );
        $process->setTimeout(120);
        $process->run();

        return [
            'passed' => $process->isSuccessful(),
            'exitCode' => $process->getExitCode() ?? -1,
            'stdout' => $process->getOutput(),
            'stderr' => $process->getErrorOutput(),
        ];
    }

    /**
     * Clears Symfony & compiled Twig cache directories inside the disposable Demo workspace.
     */
    public function clearCache(string $demoDir, ?string $env = null): void
    {
        $root = rtrim($demoDir, '/');
        if ($env !== null && $env !== '') {
            $this->workspaces->removeTree($root . '/var/cache/' . $env);
            $this->workspaces->removeTree($root . '/var/share/' . $env);
            if (!is_dir($root . '/var/cache')) {
                mkdir($root . '/var/cache', 0775, true);
            }

            return;
        }

        $this->workspaces->removeTree($root . '/var/cache');
        $this->workspaces->removeTree($root . '/var/share');
        mkdir($root . '/var/cache', 0775, true);
        mkdir($root . '/var/share', 0775, true);
    }

    /**
     * Mutates a file inside the disposable Demo workspace, records original bytes
     * for clean restoration, and verifies on-disk bytes actually changed.
     *
     * @return array{
     *   file: string,
     *   originalSha256: string,
     *   mutatedSha256: string,
     *   replacements: int
     * }
     */
    public function mutateFile(
        string $demoDir,
        string $relativePath,
        string $search,
        string $replace,
    ): array {
        $rel = ltrim(str_replace('\\', '/', $relativePath), '/');
        $fullPath = rtrim($demoDir, '/') . '/' . $rel;
        if (!is_file($fullPath)) {
            throw new RuntimeException('Cannot mutate missing Demo file: ' . $fullPath);
        }

        $original = file_get_contents($fullPath);
        if (!is_string($original)) {
            throw new RuntimeException('Unable to read Demo file for mutation: ' . $fullPath);
        }

        $originalSha = hash('sha256', $original);
        if (!isset($this->originalFileBackups[$fullPath])) {
            $this->originalFileBackups[$fullPath] = [
                'bytes' => $original,
                'sha256' => $originalSha,
            ];
        }

        $count = 0;
        $mutated = str_replace($search, $replace, $original, $count);
        if ($count < 1 || $mutated === $original) {
            throw new RuntimeException(sprintf(
                'Mutation had no effect on %s: pattern %s not found or unchanged.',
                $rel,
                $search,
            ));
        }

        if (file_put_contents($fullPath, $mutated) === false) {
            throw new RuntimeException('Failed to write mutated file: ' . $fullPath);
        }
        clearstatcache(true, $fullPath);

        $reread = file_get_contents($fullPath);
        if (!is_string($reread) || $reread !== $mutated) {
            throw new RuntimeException('Disk byte verification failed after mutating: ' . $fullPath);
        }

        $mutatedSha = hash('sha256', $reread);
        if ($mutatedSha === $originalSha) {
            throw new RuntimeException('SHA-256 did not change after mutating: ' . $fullPath);
        }

        return [
            'file' => $rel,
            'originalSha256' => $originalSha,
            'mutatedSha256' => $mutatedSha,
            'replacements' => $count,
        ];
    }

    /**
     * Restores exact original bytes of a previously mutated file and verifies SHA-256.
     *
     * @return array{file: string, restoredSha256: string, matchesOriginal: bool}
     */
    public function restoreFile(string $demoDir, string $relativePath): array
    {
        $rel = ltrim(str_replace('\\', '/', $relativePath), '/');
        $fullPath = rtrim($demoDir, '/') . '/' . $rel;
        if (!isset($this->originalFileBackups[$fullPath])) {
            throw new RuntimeException('No recorded original bytes for file: ' . $fullPath);
        }

        $backup = $this->originalFileBackups[$fullPath];
        if (file_put_contents($fullPath, $backup['bytes']) === false) {
            throw new RuntimeException('Failed to restore original file bytes: ' . $fullPath);
        }
        clearstatcache(true, $fullPath);

        $reread = file_get_contents($fullPath);
        if (!is_string($reread)) {
            throw new RuntimeException('Unable to verify restored file: ' . $fullPath);
        }
        $restoredSha = hash('sha256', $reread);
        if ($restoredSha !== $backup['sha256']) {
            throw new RuntimeException(sprintf(
                'Restored SHA-256 mismatch for %s: expected %s, got %s',
                $rel,
                $backup['sha256'],
                $restoredSha,
            ));
        }

        return [
            'file' => $rel,
            'restoredSha256' => $restoredSha,
            'matchesOriginal' => true,
        ];
    }

    public function resetBackups(): void
    {
        $this->originalFileBackups = [];
    }

    /**
     * @return array<string, string>
     */
    public function readLockedPackageVersions(string $demoDir): array
    {
        $lockPath = rtrim($demoDir, '/') . '/composer.lock';
        if (!is_file($lockPath)) {
            throw new RuntimeException('Missing composer.lock in Demo workspace: ' . $demoDir);
        }

        /** @var array<string, mixed> $decoded */
        $decoded = json_decode((string) file_get_contents($lockPath), true, 512, JSON_THROW_ON_ERROR);
        $versions = [];
        foreach (['packages', 'packages-dev'] as $section) {
            $entries = is_array($decoded[$section] ?? null) ? $decoded[$section] : [];
            foreach ($entries as $entry) {
                if (is_array($entry) && is_string($entry['name'] ?? null) && is_string($entry['version'] ?? null)) {
                    $versions[$entry['name']] = $entry['version'];
                }
            }
        }
        ksort($versions, SORT_STRING);

        return $versions;
    }

    private function isValidBaseline(string $dir): bool
    {
        if (!is_dir($dir)) {
            return false;
        }
        if (!is_file($dir . '/vendor/autoload.php')
            || !is_file($dir . '/composer.lock')
            || !is_file($dir . '/data/database.sqlite')
            || !is_file($dir . '/data/database_test.sqlite')
            || !is_file($dir . '/src/Controller/BlogController.php')
        ) {
            return false;
        }

        return $this->readGitHead($dir) === self::PINNED_COMMIT;
    }

    private function readGitHead(string $dir): ?string
    {
        $process = new Process(['git', '-C', $dir, 'rev-parse', 'HEAD']);
        $process->setTimeout(15);
        $process->run();
        if (!$process->isSuccessful()) {
            return null;
        }

        $sha = trim($process->getOutput());

        return $sha !== '' ? $sha : null;
    }

    private function copyBaselineToDisposable(string $baselineDir, string $targetDir): void
    {
        // Fast native recursive copy on POSIX preserving permissions/structure, then strip runtime caches & .git.
        $cp = new Process(['cp', '-a', rtrim($baselineDir, '/') . '/.', rtrim($targetDir, '/') . '/']);
        $cp->setTimeout(120);
        $cp->run();

        if (!$cp->isSuccessful()) {
            $this->workspaces->copyTree($baselineDir, $targetDir, ['.git', '.phpunit.cache']);
        }

        foreach (['.git', '.phpunit.cache', 'var/cache', 'var/log', 'var/share'] as $stripRel) {
            $this->workspaces->removeTree(rtrim($targetDir, '/') . '/' . $stripRel);
        }
    }

    /**
     * @param list<string> $cmd
     */
    private function runProcess(array $cmd, string $cwd, int $timeout): Process
    {
        $process = new Process($cmd, $cwd);
        $process->setTimeout($timeout);
        $process->run();
        if (!$process->isSuccessful()) {
            throw new RuntimeException(sprintf(
                "Command failed in %s: %s (exit %d)\n--- stdout ---\n%s\n--- stderr ---\n%s",
                $cwd,
                implode(' ', $cmd),
                $process->getExitCode() ?? -1,
                $process->getOutput(),
                $process->getErrorOutput(),
            ));
        }

        return $process;
    }
}
