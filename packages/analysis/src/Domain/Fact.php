<?php

declare(strict_types=1);

namespace Minspec\Symantics\Analysis\Domain;

final readonly class Fact
{
    public function __construct(
        public SemanticKey $key,
        public FactRole $role,
        public Site $site,
    ) {
    }
}
