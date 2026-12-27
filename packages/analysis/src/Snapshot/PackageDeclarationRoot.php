<?php

declare(strict_types=1);

namespace Minspec\Symantics\Analysis\Snapshot;

final readonly class PackageDeclarationRoot
{
    public function __construct(
        public string $packageName,
        public string $version,
        public string $relativeRoot,
        public string $absoluteRoot,
    ) {
    }
}
