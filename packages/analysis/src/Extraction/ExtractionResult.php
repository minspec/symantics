<?php

declare(strict_types=1);

namespace Minspec\Symantics\Analysis\Extraction;

use Minspec\Symantics\Analysis\Domain\Fact;
use Minspec\Symantics\Analysis\Domain\Gap;

final readonly class ExtractionResult
{
    /**
     * @param list<Fact> $facts
     * @param list<Gap> $gaps
     * @param list<CarrierDefinition> $carriers
     * @param list<SiteBinding> $bindings
     * @param list<string> $domains
     * @param list<array<string, mixed>> $diagnostics
     * @param list<array<string, mixed>> $unavailableInputs
     */
    public function __construct(
        public array $facts = [],
        public array $gaps = [],
        public array $carriers = [],
        public array $bindings = [],
        public array $domains = [],
        public array $diagnostics = [],
        public array $unavailableInputs = [],
    ) {
    }
}
