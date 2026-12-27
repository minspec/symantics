<?php

declare(strict_types=1);

namespace Fixture\Vocab;

use Attribute;
use Minspec\Symantics\Attribute\Defines;

#[Attribute(Attribute::TARGET_CLASS)]
final class AsIcon
{
    public function __construct(
        #[Defines('demo.icon')]
        public readonly string $name,
    ) {
    }
}
