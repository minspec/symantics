<?php

declare(strict_types=1);

namespace WorkspaceB\Vocabulary;

use Attribute;
use Minspec\Symantics\Attribute\References;

#[Attribute(Attribute::TARGET_METHOD)]
final class Opens
{
    public function __construct(
        #[References('demo.panel')]
        public readonly string $panel,
    ) {
    }
}
