<?php

declare(strict_types=1);

namespace Minspec\SymanticsBundle\Metadata;

final readonly class BuildMetadata
{
    /**
     * @param list<string> $contributorServiceIds
     * @param array<string, list<string>> $taggedServices
     */
    public function __construct(
        public string $environment = 'dev',
        public bool $trustRuntimeObservation = false,
        public array $contributorServiceIds = [],
        public array $taggedServices = [],
        public string $buildId = '',
    ) {
    }

    /**
     * @return array{
     *     environment: string,
     *     trust_runtime_observation: bool,
     *     contributor_service_ids: list<string>,
     *     tagged_services: array<string, list<string>>,
     *     build_id: string
     * }
     */
    public function toArray(): array
    {
        return [
            'environment' => $this->environment,
            'trust_runtime_observation' => $this->trustRuntimeObservation,
            'contributor_service_ids' => $this->contributorServiceIds,
            'tagged_services' => $this->taggedServices,
            'build_id' => $this->buildId,
        ];
    }
}
