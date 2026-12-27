<?php

declare(strict_types=1);

namespace Fixture\Proof\Vocabulary;

use Attribute;
use Minspec\Symantics\Attribute\Defines;

#[Attribute(Attribute::TARGET_CLASS)]
final class AsComponent
{
    public function __construct(
        #[Defines('ui.component')]
        public readonly string $name,
    ) {
    }
}
