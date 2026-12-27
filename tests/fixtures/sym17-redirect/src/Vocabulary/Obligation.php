<?php

declare(strict_types=1);

namespace App\Vocabulary;

use Attribute;
use Minspec\Symantics\Attribute\Defines;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD)]
final class Obligation
{
    public function __construct(
        #[Defines('app.obligation')]
        public readonly string $name,
    ) {
    }
}
