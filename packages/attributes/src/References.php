<?php

declare(strict_types=1);

namespace Minspec\Symantics\Attribute;

use Attribute;

#[Attribute(Attribute::TARGET_PARAMETER)]
final readonly class References
{
    public function __construct(
        public string $domain,
    ) {
    }
}
