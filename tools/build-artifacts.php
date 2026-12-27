#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Builds versioned Composer zip artifacts for Symantics packages and emits
 * a self-contained local Composer repository (packages.json + dist/*.zip).
 *
 * Usage:
 *   php tools/build-artifacts.php --out=/tmp/symantics-repo --version=0.1.0 [--include-mate]
 */

$options = getopt('', ['out:', 'version:', 'repo-root::', 'include-mate']);
$outDir = isset($options['out']) && is_string($options['out']) ? rtrim($options['out'], '/') : '';
$version = isset($options['version']) && is_string($options['version']) ? $options['version'] : '0.1.0';
$repoRoot = isset($options['repo-root']) && is_string($options['repo-root'])
    ? rtrim($options['repo-root'], '/')
    : dirname(__DIR__);
$includeMate = array_key_exists('include-mate', $options);

if ($outDir === '') {
    fwrite(STDERR, "Missing required --out=DIR option.\n");
    exit(2);
}

if (!extension_loaded('zip')) {
    fwrite(STDERR, "PHP zip extension is required to build distribution archives.\n");
    exit(5);
}

$packageDirs = [
    $repoRoot . '/packages/attributes',
    $repoRoot . '/packages/analysis',
    $repoRoot . '/packages/bundle',
];

if ($includeMate && is_file($repoRoot . '/integrations/mate/composer.json')) {
    $packageDirs[] = $repoRoot . '/integrations/mate';
}

$distDir = $outDir . '/dist';
if (!is_dir($distDir) && !mkdir($distDir, 0775, true) && !is_dir($distDir)) {
    fwrite(STDERR, "Failed to create output directory: {$distDir}\n");
    exit(5);
}

$excludedTopLevel = ['tests', 'vendor', '.phpunit.cache', '.phpunit.result.cache', 'composer.lock', 'phpunit.xml.dist'];

$packagesIndex = [];
$manifestReport = [
    'version' => $version,
    'built_at' => gmdate('c'),
    'git_head' => trim((string) @shell_exec('git -C ' . escapeshellarg($repoRoot) . ' rev-parse HEAD 2>/dev/null')),
    'packages' => [],
];

foreach ($packageDirs as $pkgDir) {
    $composerFile = $pkgDir . '/composer.json';
    if (!is_file($composerFile)) {
        fwrite(STDERR, "Missing composer.json in {$pkgDir}\n");
        exit(2);
    }

    /** @var array<string, mixed> $meta */
    $meta = json_decode((string) file_get_contents($composerFile), true, 512, JSON_THROW_ON_ERROR);
    $name = (string) ($meta['name'] ?? '');
    if ($name === '') {
        fwrite(STDERR, "Package name missing in {$composerFile}\n");
        exit(2);
    }

    $slug = str_replace('/', '-', $name);
    $zipFile = "{$distDir}/{$slug}-{$version}.zip";
    if (is_file($zipFile)) {
        unlink($zipFile);
    }

    $zip = new ZipArchive();
    if ($zip->open($zipFile, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        fwrite(STDERR, "Unable to open zip archive {$zipFile}\n");
        exit(5);
    }

    $files = [];
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($pkgDir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST,
    );

    foreach ($iterator as $item) {
        /** @var SplFileInfo $item */
        $rel = ltrim(str_replace('\\', '/', substr($item->getPathname(), strlen($pkgDir))), '/');
        $top = explode('/', $rel)[0];
        if (in_array($top, $excludedTopLevel, true) || str_starts_with($top, '.')) {
            continue;
        }
        if ($item->isDir()) {
            continue;
        }
        if ($item->isLink()) {
            fwrite(STDERR, "Refusing to archive symlink in package {$name}: {$rel}\n");
            exit(2);
        }
        $files[] = $rel;
    }

    sort($files);

    // Always include repository LICENSE at archive root for distribution hygiene.
    $licensePath = $repoRoot . '/LICENSE';
    $entries = [];
    foreach ($files as $rel) {
        $fullPath = $pkgDir . '/' . $rel;
        $zip->addFile($fullPath, $rel);
        $perms = fileperms($fullPath);
        if ($perms !== false) {
            $zip->setExternalAttributesName($rel, ZipArchive::OPSYS_UNIX, ($perms & 0777) << 16);
        }
        $entries[] = $rel;
    }
    if (is_file($licensePath) && !in_array('LICENSE', $files, true)) {
        $zip->addFile($licensePath, 'LICENSE');
        $entries[] = 'LICENSE';
    }

    $zip->close();

    // Verify archive hygiene: no tests/, no vendor/, composer.json present.
    $check = new ZipArchive();
    if ($check->open($zipFile) !== true) {
        fwrite(STDERR, "Archive verification failed to reopen {$zipFile}\n");
        exit(5);
    }
    $hasComposer = false;
    for ($i = 0; $i < $check->numFiles; ++$i) {
        $entryName = (string) $check->getNameIndex($i);
        if ($entryName === 'composer.json') {
            $hasComposer = true;
        }
        if (str_starts_with($entryName, 'tests/') || str_starts_with($entryName, 'vendor/')) {
            fwrite(STDERR, "Archive {$zipFile} leaked prohibited entry: {$entryName}\n");
            exit(2);
        }
    }
    $check->close();

    if (!$hasComposer) {
        fwrite(STDERR, "Archive {$zipFile} missing composer.json\n");
        exit(2);
    }

    $sha256 = hash_file('sha256', $zipFile);
    $sha1 = hash_file('sha1', $zipFile);
    $size = filesize($zipFile);

    $entry = $meta;
    $entry['version'] = $version;
    $entry['dist'] = [
        'type' => 'zip',
        'url' => 'file://' . realpath($zipFile),
        'shasum' => $sha1,
    ];
    unset($entry['autoload-dev'], $entry['scripts']);

    $packagesIndex[$name][$version] = $entry;
    $manifestReport['packages'][$name] = [
        'version' => $version,
        'archive' => realpath($zipFile),
        'sha256' => $sha256,
        'sha1' => $sha1,
        'size_bytes' => $size,
        'files' => $entries,
    ];
}

$packagesJson = json_encode(['packages' => $packagesIndex], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
file_put_contents($outDir . '/packages.json', $packagesJson . "\n");

$reportJson = json_encode($manifestReport, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
file_put_contents($outDir . '/manifest.json', $reportJson . "\n");

echo $reportJson . "\n";
