<?php

declare(strict_types=1);

namespace Minspec\Symantics\Analysis\Extraction;

use Minspec\Symantics\Analysis\Domain\FactRole;

final readonly class CarrierSlot
{
    public function __construct(
        public string $parameterName,
        public int $position,
        public FactRole $role,
        public string $domain,
        public string $rule,
    ) {
    }

    /**
     * @return array{parameter: string, position: int, role: string, domain: string, rule: string}
     */
    public function toArray(): array
    {
        return [
            'parameter' => $this->parameterName,
            'position' => $this->position,
            'role' => $this->role->value,
            'domain' => $this->domain,
            'rule' => $this->rule,
        ];
    }
}
