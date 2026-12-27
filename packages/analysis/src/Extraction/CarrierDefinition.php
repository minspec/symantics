<?php

declare(strict_types=1);

namespace Minspec\Symantics\Analysis\Extraction;

final readonly class CarrierDefinition
{
    /**
     * @param array<string, CarrierSlot> $slotsByName
     * @param array<int, CarrierSlot> $slotsByPosition
     * @param list<array{name: string, position: int, required: bool}> $allParameters
     */
    public function __construct(
        public string $fqcn,
        public string $file,
        public int $line,
        public int $targetFlags,
        public bool $repeatable,
        public array $slotsByName,
        public array $slotsByPosition,
        public array $allParameters,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'fqcn' => $this->fqcn,
            'file' => $this->file,
            'line' => $this->line,
            'target_flags' => $this->targetFlags,
            'repeatable' => $this->repeatable,
            'slots' => array_values(array_map(
                static fn (CarrierSlot $slot): array => $slot->toArray(),
                $this->slotsByPosition,
            )),
        ];
    }
}
