<?php

declare(strict_types=1);

namespace Minspec\Symantics\Analysis\Snapshot;

final readonly class SnapshotFile
{
    public function __construct(
        public string $relativePath,
        public string $content,
        public string $sha256,
        public bool $fromBuffer = false,
        public bool $isPackageDeclaration = false,
    ) {
    }
}
