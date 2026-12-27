<?php

declare(strict_types=1);

namespace Minspec\Symantics\Analysis\Domain;

final readonly class SnapshotFacts
{
    /**
     * @param list<Fact> $facts
     * @param list<Gap> $gaps
     * @param list<string> $declaredDomains
     * @param list<array<string, mixed>> $carriers
     */
    public function __construct(
        public Scope $scope,
        public string $snapshot,
        public array $facts,
        public array $gaps,
        public array $declaredDomains = [],
        public array $carriers = [],
    ) {
    }
}
