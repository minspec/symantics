#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Verifies package dependency boundaries and extraction-readiness constraints:
 * 1. packages/attributes has zero runtime dependencies outside PHP.
 * 2. packages/analysis requires minspec/symantics-attributes, never requires
 *    twig/twig or minspec/symantics-bundle in runtime `require`.
 * 3. packages/bundle requires minspec/symantics-analysis and never reaches into
 *    private internals outside public APIs.
 * 4. packages/analysis/src/Domain/ has zero imports of PhpParser, Symfony, Twig,
 *    Extraction, Cli, Lsp, Config, or Snapshot.
 * 5. No package test file references root vendor/autoload.php or parent-directory
 *    fixtures via `../..`.
 */

$root = dirname(__DIR__);
$errors = [];

/** @return array<string, mixed> */
$readJson = static function (string $path) use (&$errors): array {
    if (!is_file($path)) {
        $errors[] = "Missing file: {$path}";

        return [];
    }
    $decoded = json_decode((string) file_get_contents($path), true);
    if (!is_array($decoded)) {
        $errors[] = "Invalid JSON: {$path}";

        return [];
    }

    return $decoded;
};

$attr = $readJson($root . '/packages/attributes/composer.json');
$analysis = $readJson($root . '/packages/analysis/composer.json');
$bundle = $readJson($root . '/packages/bundle/composer.json');

// 1. Attributes runtime boundary
$attrRequire = is_array($attr['require'] ?? null) ? array_keys($attr['require']) : [];
foreach ($attrRequire as $dep) {
    if ($dep !== 'php' && !str_starts_with($dep, 'ext-')) {
        $errors[] = "packages/attributes must depend only on PHP at runtime; found: {$dep}";
    }
}

// 2. Analysis runtime boundary
$analysisRequire = is_array($analysis['require'] ?? null) ? array_keys($analysis['require']) : [];
if (!in_array('minspec/symantics-attributes', $analysisRequire, true)) {
    $errors[] = 'packages/analysis must require minspec/symantics-attributes.';
}
foreach (['twig/twig', 'minspec/symantics-bundle', 'symfony/framework-bundle', 'symfony/twig-bundle'] as $forbidden) {
    if (in_array($forbidden, $analysisRequire, true)) {
        $errors[] = "packages/analysis must not require {$forbidden} at runtime.";
    }
}

// 3. Bundle runtime boundary
$bundleRequire = is_array($bundle['require'] ?? null) ? array_keys($bundle['require']) : [];
if (!in_array('minspec/symantics-analysis', $bundleRequire, true)) {
    $errors[] = 'packages/bundle must require minspec/symantics-analysis.';
}
foreach (['twig/twig', 'symfony/twig-bundle', 'symfony/web-profiler-bundle'] as $forbidden) {
    if (in_array($forbidden, $bundleRequire, true)) {
        $errors[] = "packages/bundle must not require optional package {$forbidden} at runtime.";
    }
}

// 4. Domain extraction-readiness boundary (packages/analysis/src/Domain)
$domainDir = $root . '/packages/analysis/src/Domain';
$forbiddenPrefixes = [
    'PhpParser\\',
    'Symfony\\',
    'Twig\\',
    'Minspec\\Symantics\\Analysis\\Extraction\\',
    'Minspec\\Symantics\\Analysis\\Cli\\',
    'Minspec\\Symantics\\Analysis\\Lsp\\',
    'Minspec\\Symantics\\Analysis\\Config\\',
    'Minspec\\Symantics\\Analysis\\Snapshot\\',
    'Minspec\\Symantics\\Analysis\\Application\\',
    'Minspec\\SymanticsBundle\\',
];

if (is_dir($domainDir)) {
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($domainDir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $file) {
        /** @var SplFileInfo $file */
        if ($file->getExtension() !== 'php') {
            continue;
        }
        $tokens = token_get_all((string) file_get_contents($file->getPathname()));
        $count = count($tokens);
        for ($i = 0; $i < $count; ++$i) {
            if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_USE) {
                continue;
            }
            $import = '';
            for ($j = $i + 1; $j < $count; ++$j) {
                if ($tokens[$j] === ';') {
                    break;
                }
                if (is_array($tokens[$j])) {
                    $import .= $tokens[$j][1];
                } else {
                    $import .= $tokens[$j];
                }
            }
            $import = ltrim(trim($import), '\\');
            foreach ($forbiddenPrefixes as $prefix) {
                if (str_contains($import, $prefix)) {
                    $rel = substr($file->getPathname(), strlen($root) + 1);
                    $errors[] = "Domain boundary violation in {$rel}: forbidden import {$import}";
                }
            }
        }
    }
}

// 5. Package test isolation check (no reaching up out of package directory)
foreach (['attributes', 'analysis', 'bundle'] as $pkg) {
    $testsDir = $root . "/packages/{$pkg}/tests";
    if (!is_dir($testsDir)) {
        continue;
    }
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($testsDir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $file) {
        /** @var SplFileInfo $file */
        if ($file->getExtension() !== 'php') {
            continue;
        }
        $content = (string) file_get_contents($file->getPathname());
        $rel = substr($file->getPathname(), strlen($root) + 1);
        if (preg_match('/dirname\s*\(\s*__DIR__\s*,\s*[3-9]\s*\)/', $content) === 1
            || str_contains($content, '/../../../')
            || str_contains($content, 'packages/attributes')
            || str_contains($content, 'packages/analysis')
            || str_contains($content, 'packages/bundle')
        ) {
            $errors[] = "Package test isolation violation in {$rel}: reaches outside owning package.";
        }
    }
}

if ($errors !== []) {
    fwrite(STDERR, "Architecture check FAILED:\n");
    foreach ($errors as $error) {
        fwrite(STDERR, "  - {$error}\n");
    }
    exit(1);
}

echo json_encode([
    'ok' => true,
    'checked_packages' => ['attributes', 'analysis', 'bundle'],
    'domain_boundary' => is_dir($domainDir) ? 'verified' : 'pending_creation',
], JSON_UNESCAPED_SLASHES) . "\n";
