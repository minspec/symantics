<?php

declare(strict_types=1);

namespace Minspec\Symantics\Analysis\Config;

final readonly class WorkspaceConfig
{
    /**
     * @param list<string> $sources
     * @param list<string> $exclude
     * @param array{php_attributes: bool, symfony_routes: bool, twig: bool} $providers
     * @param list<string> $precedence
     * @param array{project_code_execution: string} $trust
     */
    public function __construct(
        public string $projectRoot,
        public string $application,
        public string $environment,
        public array $sources,
        public bool $sourcesExplicit,
        public array $exclude,
        public array $providers,
        public string $routeNamePrefix,
        public bool $hasWorkspaceFile,
        public array $precedence = ['defaults', 'workspace', 'invocation'],
        public array $trust = ['project_code_execution' => 'denied'],
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toDiscoverConfigArray(): array
    {
        return [
            'application' => $this->application,
            'environment' => $this->environment,
            'sources' => $this->sources,
            'exclude' => $this->exclude,
            'providers' => $this->providers,
            'route_name_prefix' => $this->routeNamePrefix,
            'precedence' => $this->precedence,
            'trust' => $this->trust,
        ];
    }
}
