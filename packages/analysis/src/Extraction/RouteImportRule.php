<?php

declare(strict_types=1);

namespace Minspec\Symantics\Analysis\Extraction;

final readonly class RouteImportRule
{
    public function __construct(
        public ?string $pathPrefix,
        public ?string $namespacePrefix,
        public string $namePrefix,
    ) {
    }

    public function matches(string $relativeFilePath, string $classFqcn): bool
    {
        if ($this->pathPrefix !== null) {
            if ($relativeFilePath !== $this->pathPrefix && !str_starts_with($relativeFilePath, $this->pathPrefix . '/')) {
                return false;
            }
        }
        if ($this->namespacePrefix !== null) {
            if ($classFqcn !== $this->namespacePrefix && !str_starts_with($classFqcn, $this->namespacePrefix . '\\')) {
                return false;
            }
        }

        return true;
    }
}
