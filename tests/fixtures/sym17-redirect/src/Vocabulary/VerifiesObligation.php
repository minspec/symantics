<?php

declare(strict_types=1);

namespace App\Vocabulary;

use Attribute;
use Minspec\Symantics\Attribute\References;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD)]
final class VerifiesObligation
{
    public function __construct(
        #[References('app.obligation')]
        public readonly string $name,
    ) {
    }
}
