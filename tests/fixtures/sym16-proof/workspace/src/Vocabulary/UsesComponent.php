<?php

declare(strict_types=1);

namespace Fixture\Proof\Vocabulary;

use Attribute;
use Minspec\Symantics\Attribute\References;

#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD)]
final class UsesComponent
{
    public function __construct(
        #[References('ui.component')]
        public readonly string $component,
    ) {
    }
}
