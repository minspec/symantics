<?php

declare(strict_types=1);

namespace Minspec\Symantics\Analysis\Domain;

final readonly class LookupResult
{
    /**
     * @param list<Site> $definitions
     * @param list<Site> $references
     * @param list<string> $definitionGaps
     * @param list<string> $referenceGaps
     */
    public function __construct(
        public Scope $scope,
        public string $snapshot,
        public SemanticKey $key,
        public LookupState $state,
        public array $definitions,
        public array $references,
        public array $definitionGaps,
        public array $referenceGaps,
    ) {
    }

    /**
     * Serializes strictly to docs/contracts/v1/source-result.schema.json.
     *
     * @return array{
     *     version: int,
     *     scope: array{application: string, environment: string, view: string},
     *     snapshot: string,
     *     key: array{domain: string, value: string},
     *     state: string,
     *     gaps: array{definitions: list<string>, references: list<string>},
     *     definitions: list<array{
     *         owner: string,
     *         file: string,
     *         rule: string,
     *         line: int,
     *         bytes: array{0: int, 1: int}|null,
     *         ordinal: int
     *     }>,
     *     references: list<array{
     *         owner: string,
     *         file: string,
     *         rule: string,
     *         line: int,
     *         bytes: array{0: int, 1: int}|null,
     *         ordinal: int
     *     }>
     * }
     */
    public function toArray(): array
    {
        return [
            'version' => 1,
            'scope' => $this->scope->toArray(),
            'snapshot' => $this->snapshot,
            'key' => $this->key->toArray(),
            'state' => $this->state->value,
            'gaps' => [
                'definitions' => $this->definitionGaps,
                'references' => $this->referenceGaps,
            ],
            'definitions' => array_map(static fn (Site $site): array => $site->toArray(), $this->definitions),
            'references' => array_map(static fn (Site $site): array => $site->toArray(), $this->references),
        ];
    }
}
