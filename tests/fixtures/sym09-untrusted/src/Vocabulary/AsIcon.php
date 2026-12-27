<?php

declare(strict_types=1);

namespace Untrusted\App\Vocabulary;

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
