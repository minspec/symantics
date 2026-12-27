<?php

declare(strict_types=1);

namespace Minspec\Symantics\Analysis\Snapshot;

use Minspec\Symantics\Analysis\Config\WorkspaceConfig;
use Minspec\Symantics\Analysis\Domain\Scope;

/**
 * Computes a deterministic 64-character lowercase hex SHA-256 snapshot digest
 * over effective workspace configuration, scope, file byte digests (after
 * buffer overlays), missing configured sources, package declaration roots,
 * and provider availability/versions. Never includes credentials or env vars.
 */
final class SnapshotHasher
{
    public const int CONTRACT_VERSION = 1;

    /**
     * @param array<string, SnapshotFile> $files
     * @param list<string> $missingSources
     * @param list<PackageDeclarationRoot> $packageRoots
     * @param array<string, array{available: bool, version: ?string, reason: ?string}> $providers
     */
    public function hash(
        WorkspaceConfig $config,
        Scope $scope,
        array $files,
        array $missingSources,
        array $packageRoots,
        array $providers,
    ): string {
        $fileDigests = [];
        foreach ($files as $path => $file) {
            $fileDigests[] = [
                'path' => $path,
                'sha256' => $file->sha256,
                'pkg' => $file->isPackageDeclaration,
            ];
        }
        usort($fileDigests, static fn (array $a, array $b): int => strcmp($a['path'], $b['path']));

        $sortedMissing = $missingSources;
        sort($sortedMissing, SORT_STRING);

        $pkgEntries = [];
        foreach ($packageRoots as $root) {
            $pkgEntries[] = [
                'package' => $root->packageName,
                'version' => $root->version,
                'root' => $root->relativeRoot,
            ];
        }
        usort($pkgEntries, static function (array $a, array $b): int {
            $cmp = strcmp($a['package'], $b['package']);

            return $cmp !== 0 ? $cmp : strcmp($a['root'], $b['root']);
        });

        ksort($providers, SORT_STRING);

        $material = [
            'contract_version' => self::CONTRACT_VERSION,
            'root' => $config->projectRoot,
            'scope' => $scope->toArray(),
            'config' => $config->toDiscoverConfigArray(),
            'files' => $fileDigests,
            'missing_sources' => $sortedMissing,
            'package_roots' => $pkgEntries,
            'providers' => $providers,
        ];

        return hash('sha256', json_encode($material, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }
}
