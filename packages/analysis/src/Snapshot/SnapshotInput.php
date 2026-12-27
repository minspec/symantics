<?php

declare(strict_types=1);

namespace Minspec\Symantics\Analysis\Snapshot;

use Minspec\Symantics\Analysis\Config\WorkspaceConfig;
use Minspec\Symantics\Analysis\Domain\Scope;

final readonly class SnapshotInput
{
    /**
     * @param array<string, SnapshotFile> $files
     * @param list<string> $missingSources
     * @param list<PackageDeclarationRoot> $packageRoots
     * @param array<string, array{available: bool, version: ?string, reason: ?string}> $providers
     * @param list<array<string, mixed>> $diagnostics
     * @param list<array<string, mixed>> $unavailableInputs
     */
    public function __construct(
        public WorkspaceConfig $config,
        public Scope $scope,
        public string $snapshot,
        public array $files,
        public array $missingSources,
        public array $packageRoots,
        public array $providers,
        public array $diagnostics,
        public array $unavailableInputs,
    ) {
    }
}
