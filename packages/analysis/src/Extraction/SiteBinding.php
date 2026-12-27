<?php

declare(strict_types=1);

namespace Minspec\Symantics\Analysis\Extraction;

use Minspec\Symantics\Analysis\Domain\FactRole;
use Minspec\Symantics\Analysis\Domain\SemanticKey;
use Minspec\Symantics\Analysis\Domain\Site;

final readonly class SiteBinding
{
    /**
     * @param list<string> $rulePath
     */
    public function __construct(
        public SemanticKey $key,
        public FactRole $role,
        public Site $site,
        public string $carrier,
        public string $slot,
        public string $argumentKind,
        public array $rulePath,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'carrier' => $this->carrier,
            'slot' => $this->slot,
            'role' => $this->role->value,
            'domain' => $this->key->domain,
            'value' => $this->key->value,
            'argument_kind' => $this->argumentKind,
            'site' => $this->site->toArray(),
        ];
    }
}
