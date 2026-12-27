<?php

declare(strict_types=1);

namespace Minspec\Symantics\Analysis\Domain;

use InvalidArgumentException;

final readonly class Gap
{
    public function __construct(
        public string $domain,
        public FactRole $role,
        public string $code,
        public ?Site $site = null,
        public ?string $message = null,
    ) {
        if ($this->domain === '') {
            throw new InvalidArgumentException('Gap domain must be non-empty (or "*").');
        }
        if ($this->code === '') {
            throw new InvalidArgumentException('Gap code must be non-empty.');
        }
    }

    public function appliesTo(string $domain, FactRole $role): bool
    {
        return $this->role === $role && ($this->domain === '*' || $this->domain === $domain);
    }
}
