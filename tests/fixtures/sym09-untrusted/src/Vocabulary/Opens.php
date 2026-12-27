<?php

declare(strict_types=1);

namespace Untrusted\App\Vocabulary;

use Attribute;
use Minspec\Symantics\Attribute\References;

#[Attribute(Attribute::TARGET_METHOD | Attribute::IS_REPEATABLE)]
final class Opens
{
    public function __construct(
        #[References('demo.panel')]
        public readonly string $panel,
        #[References('symfony.route')]
        public readonly string $route,
    ) {
    }
}
