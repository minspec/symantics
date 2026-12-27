<?php

declare(strict_types=1);

namespace Minspec\Symantics\Analysis\Snapshot;

use JsonException;

/**
 * Reads Composer installed package metadata purely as JSON data without
 * ever requiring or executing target project PHP files.
 */
final class PackageDeclarationReader
{
    /**
     * @return array{
     *     roots: list<PackageDeclarationRoot>,
     *     diagnostics: list<array<string, mixed>>
     * }
     */
    public function read(string $projectRoot): array
    {
        $realProjectRoot = realpath($projectRoot);
        if ($realProjectRoot === false || !is_dir($realProjectRoot)) {
            return ['roots' => [], 'diagnostics' => []];
        }

        $installedJsonPath = $realProjectRoot . '/vendor/composer/installed.json';
        if (!is_file($installedJsonPath)) {
            return ['roots' => [], 'diagnostics' => []];
        }

        $raw = file_get_contents($installedJsonPath);
        if (!is_string($raw)) {
            return ['roots' => [], 'diagnostics' => []];
        }

        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            return [
                'roots' => [],
                'diagnostics' => [[
                    'code' => 'source.missing',
                    'file' => 'vendor/composer/installed.json',
                    'message' => 'Failed to parse vendor/composer/installed.json: ' . $e->getMessage(),
                ]],
            ];
        }

        if (!is_array($decoded)) {
            return ['roots' => [], 'diagnostics' => []];
        }

        $packages = isset($decoded['packages']) && is_array($decoded['packages'])
            ? $decoded['packages']
            : $decoded;

        $composerDir = $realProjectRoot . '/vendor/composer';
        $roots = [];
        $diagnostics = [];
        $seen = [];

        foreach ($packages as $pkg) {
            if (!is_array($pkg)) {
                continue;
            }
            $name = is_string($pkg['name'] ?? null) ? $pkg['name'] : '';
            if ($name === '') {
                continue;
            }
            $version = is_string($pkg['version'] ?? null) ? $pkg['version'] : 'unknown';

            $extra = is_array($pkg['extra'] ?? null) ? $pkg['extra'] : [];
            $symanticsExtra = is_array($extra['symantics'] ?? null) ? $extra['symantics'] : null;
            if ($symanticsExtra === null) {
                continue;
            }

            $declaredPaths = [];
            foreach (['sources', 'declaration-roots'] as $key) {
                if (!array_key_exists($key, $symanticsExtra)) {
                    continue;
                }
                $val = $symanticsExtra[$key];
                if (is_string($val)) {
                    $declaredPaths[] = $val;
                } elseif (is_array($val)) {
                    foreach ($val as $item) {
                        if (is_string($item)) {
                            $declaredPaths[] = $item;
                        }
                    }
                }
            }

            if ($declaredPaths === []) {
                continue;
            }

            $installPath = is_string($pkg['install-path'] ?? null) ? $pkg['install-path'] : null;
            $candidatePkgDir = $installPath !== null
                ? $composerDir . '/' . $installPath
                : $realProjectRoot . '/vendor/' . $name;

            $realPkgDir = realpath($candidatePkgDir);
            if ($realPkgDir === false || !is_dir($realPkgDir)) {
                continue;
            }

            foreach ($declaredPaths as $declaredPath) {
                $clean = str_replace('\\', '/', trim($declaredPath));
                if ($clean === '' || str_starts_with($clean, '/') || preg_match('#^[A-Za-z]:/#', $clean) === 1) {
                    $diagnostics[] = [
                        'code' => 'carrier.invalid',
                        'package' => $name,
                        'path' => $declaredPath,
                        'message' => sprintf('Rejected absolute declaration root "%s" in package "%s".', $declaredPath, $name),
                    ];
                    continue;
                }

                $segments = explode('/', $clean);
                if (in_array('..', $segments, true)) {
                    $diagnostics[] = [
                        'code' => 'carrier.invalid',
                        'package' => $name,
                        'path' => $declaredPath,
                        'message' => sprintf('Rejected path traversal declaration root "%s" in package "%s".', $declaredPath, $name),
                    ];
                    continue;
                }

                $candidateTarget = $realPkgDir . '/' . ltrim($clean, './');
                $realTarget = realpath($candidateTarget);
                if ($realTarget === false) {
                    continue;
                }

                if ($realTarget !== $realPkgDir && !str_starts_with($realTarget, $realPkgDir . '/')) {
                    $diagnostics[] = [
                        'code' => 'carrier.invalid',
                        'package' => $name,
                        'path' => $declaredPath,
                        'message' => sprintf('Rejected declaration root escaping package directory "%s" in package "%s".', $declaredPath, $name),
                    ];
                    continue;
                }

                if (str_starts_with($realTarget, $realProjectRoot . '/')) {
                    $relativeRoot = substr($realTarget, strlen($realProjectRoot) + 1);
                } else {
                    $relativeRoot = 'vendor/' . $name . '/' . ltrim($clean, './');
                }
                $relativeRoot = rtrim(str_replace('\\', '/', $relativeRoot), '/');

                $dedupKey = $name . "\0" . $realTarget;
                if (isset($seen[$dedupKey])) {
                    continue;
                }
                $seen[$dedupKey] = true;

                $roots[] = new PackageDeclarationRoot(
                    packageName: $name,
                    version: $version,
                    relativeRoot: $relativeRoot,
                    absoluteRoot: $realTarget,
                );
            }
        }

        usort($roots, static function (PackageDeclarationRoot $a, PackageDeclarationRoot $b): int {
            $cmp = strcmp($a->packageName, $b->packageName);

            return $cmp !== 0 ? $cmp : strcmp($a->relativeRoot, $b->relativeRoot);
        });

        return [
            'roots' => $roots,
            'diagnostics' => $diagnostics,
        ];
    }
}
