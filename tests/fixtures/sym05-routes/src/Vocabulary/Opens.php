<?php

declare(strict_types=1);

namespace Fixture\Routes\Vocabulary;

use Attribute;
use Minspec\Symantics\Attribute\References;

#[Attribute(Attribute::TARGET_METHOD)]
final class Opens
{
    public function __construct(
        #[References('symfony.route')]
        public readonly string $route,
    ) {
    }
}
