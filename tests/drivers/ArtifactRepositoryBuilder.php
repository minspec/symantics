<?php

declare(strict_types=1);

namespace Minspec\Symantics\Drivers;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use Symfony\Component\Process\Process;
use ZipArchive;

/**
 * Builds versioned local Composer zip repositories for Symantics packages and
 * independent fixture vocabulary packages without symlinks.
 */
final class ArtifactRepositoryBuilder
{
    public function __construct(
        private readonly string $repoRoot,
    ) {
    }

    public function resolveOrBuildSymanticsRepo(
        string $outDir,
        string $version = '0.1.0',
        bool $includeMate = false,
    ): string {
        $override = getenv('SYMANTICS_ARTIFACTS_REPO');
        if (is_string($override) && trim($override) !== '') {
            $real = realpath(trim($override));
            if ($real !== false && is_file($real . '/packages.json')) {
                if (!$includeMate) {
                    return $real;
                }
                /** @var array<string, mixed>|null $decoded */
                $decoded = json_decode((string) file_get_contents($real . '/packages.json'), true);
                if (is_array($decoded)
                    && is_array($decoded['packages'] ?? null)
                    && isset($decoded['packages']['minspec/symantics-mate-extension'])
                ) {
                    return $real;
                }
            } else {
                throw new RuntimeException('SYMANTICS_ARTIFACTS_REPO does not contain packages.json: ' . $override);
            }
        }

        $script = rtrim($this->repoRoot, '/') . '/tools/build-artifacts.php';
        if (!is_file($script)) {
            throw new RuntimeException('Missing artifact builder script: ' . $script);
        }

        $cmd = [
            PHP_BINARY,
            $script,
            '--out=' . $outDir,
            '--version=' . $version,
            '--repo-root=' . $this->repoRoot,
        ];
        if ($includeMate) {
            $cmd[] = '--include-mate';
        }

        $process = new Process($cmd);
        $process->setTimeout(60);
        $process->run();

        if (!$process->isSuccessful()) {
            throw new RuntimeException(sprintf(
                "tools/build-artifacts.php failed (exit %d):\n%s\n%s",
                $process->getExitCode() ?? -1,
                $process->getOutput(),
                $process->getErrorOutput(),
            ));
        }

        $realOut = realpath($outDir);
        if ($realOut === false || !is_file($realOut . '/packages.json')) {
            throw new RuntimeException('Artifact build did not emit packages.json in ' . $outDir);
        }

        return $realOut;
    }

    public function buildFixturePackageRepo(string $packageDir, string $outDir, string $version = '0.1.0'): string
    {
        $composerPath = rtrim($packageDir, '/') . '/composer.json';
        if (!is_file($composerPath)) {
            throw new RuntimeException('Missing fixture package composer.json: ' . $composerPath);
        }

        /** @var array<string, mixed> $meta */
        $meta = json_decode((string) file_get_contents($composerPath), true, 512, JSON_THROW_ON_ERROR);
        $name = (string) ($meta['name'] ?? '');
        if ($name === '') {
            throw new RuntimeException('Missing name in fixture package composer.json: ' . $composerPath);
        }

        $distDir = rtrim($outDir, '/') . '/dist';
        if (!is_dir($distDir) && !mkdir($distDir, 0775, true) && !is_dir($distDir)) {
            throw new RuntimeException('Unable to create fixture artifact dist dir: ' . $distDir);
        }

        $slug = str_replace('/', '-', $name);
        $zipPath = sprintf('%s/%s-%s.zip', $distDir, $slug, $version);
        if (is_file($zipPath)) {
            unlink($zipPath);
        }

        $zip = new ZipArchive();
        if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Unable to create fixture zip archive: ' . $zipPath);
        }

        $realPkgDir = realpath($packageDir);
        if ($realPkgDir === false) {
            throw new RuntimeException('Invalid fixture package directory: ' . $packageDir);
        }

        $files = [];
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($realPkgDir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST,
        );
        foreach ($it as $item) {
            /** @var SplFileInfo $item */
            if ($item->isDir()) {
                continue;
            }
            if ($item->isLink()) {
                throw new RuntimeException('Refusing symlink in fixture package: ' . $item->getPathname());
            }
            $rel = ltrim(str_replace('\\', '/', substr($item->getPathname(), strlen($realPkgDir))), '/');
            $files[] = $rel;
        }
        sort($files);

        foreach ($files as $rel) {
            $zip->addFile($realPkgDir . '/' . $rel, $rel);
        }
        $zip->close();

        $realZip = realpath($zipPath);
        if ($realZip === false) {
            throw new RuntimeException('Missing generated fixture zip: ' . $zipPath);
        }

        $entry = $meta;
        $entry['version'] = $version;
        $entry['dist'] = [
            'type' => 'zip',
            'url' => 'file://' . $realZip,
            'shasum' => hash_file('sha1', $realZip),
        ];

        $packagesJson = [
            'packages' => [
                $name => [
                    $version => $entry,
                ],
            ],
        ];
        file_put_contents(
            rtrim($outDir, '/') . '/packages.json',
            json_encode($packagesJson, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n",
        );

        $realOut = realpath($outDir);
        if ($realOut === false) {
            throw new RuntimeException('Unable to resolve fixture repo dir: ' . $outDir);
        }

        return $realOut;
    }

    public function assertNoSymlinks(string $path, string $assertionId): void
    {
        if (!file_exists($path) && !is_link($path)) {
            return;
        }
        if (is_link($path)) {
            throw new AssertionFailure($assertionId, 'installed zip archive without symlinks', $path, 'Installed package path is a symlink');
        }
        if (!is_dir($path)) {
            return;
        }

        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST,
        );
        foreach ($it as $item) {
            /** @var SplFileInfo $item */
            if ($item->isLink()) {
                throw new AssertionFailure(
                    $assertionId,
                    'no symlinks inside installed artifacts',
                    $item->getPathname(),
                    'Found prohibited symlink inside installed package directory',
                );
            }
        }
    }
}
