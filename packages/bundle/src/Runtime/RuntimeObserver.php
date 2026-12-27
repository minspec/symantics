<?php

declare(strict_types=1);

namespace Minspec\SymanticsBundle\Runtime;

use Closure;
use Minspec\Symantics\Analysis\Application\Analyzer;
use Minspec\SymanticsBundle\Metadata\BuildMetadata;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Routing\RouterInterface;

/**
 * Exports trusted Symfony runtime build observations (effective RouteCollection,
 * compile-time service tags, registered event listeners, build identity, and
 * disk-only static source snapshot) strictly behind explicit runtime trust.
 */
final class RuntimeObserver
{
    /**
     * @param array<string, list<string>> $taggedServices
     * @param array<string, list<string>> $eventListeners
     */
    public function __construct(
        private readonly string $projectRoot = '',
        private readonly string $environment = 'dev',
        private readonly ?RouteCollection $routes = null,
        private readonly ?RouterInterface $router = null,
        private readonly array $taggedServices = [],
        private readonly array $eventListeners = [],
        private readonly ?EventDispatcherInterface $eventDispatcher = null,
        private readonly ?BuildMetadata $buildMetadata = null,
        private readonly Analyzer $analyzer = new Analyzer(),
        private readonly string $application = 'app',
    ) {
    }

    /**
     * @param array<string, mixed>|null $requestObservation
     * @return array<string, mixed>
     */
    public function observe(
        bool $trustRuntime = false,
        ?array $requestObservation = null,
    ): array {
        if (!$trustRuntime) {
            return [
                'version' => 1,
                'ok' => false,
                'error' => [
                    'code' => 'trust_refused',
                    'message' => 'Explicit runtime trust authorization is required for runtime observation.',
                ],
            ];
        }

        // Always compute disk-only snapshot (never accepting unsaved buffer overlays)
        // so unsaved edits cannot relabel the compiled runtime build observation.
        $sourceSnapshot = null;
        $application = $this->application;
        if ($this->projectRoot !== '' && is_dir($this->projectRoot)) {
            $discover = $this->analyzer->discover(
                projectRoot: $this->projectRoot,
                env: $this->environment,
                buffers: [],
            );
            if (is_string($discover['snapshot'] ?? null) && $discover['snapshot'] !== '') {
                $sourceSnapshot = $discover['snapshot'];
            }
            if (is_string($discover['scope']['application'] ?? null) && $discover['scope']['application'] !== '') {
                $application = $discover['scope']['application'];
            }
        }

        $routes = $this->collectRoutes();
        $tags = $this->collectTags();
        $listeners = $this->collectListeners();

        $buildMaterial = [
            'environment' => $this->environment,
            'metadata_build_id' => $this->buildMetadata?->buildId ?? '',
            'source_snapshot' => $sourceSnapshot,
            'routes' => $routes,
            'tags' => $tags,
            'listeners' => $listeners,
        ];
        $buildId = 'symantics-build-' . substr(hash('sha256', json_encode($buildMaterial, JSON_THROW_ON_ERROR)), 0, 16);

        return [
            'version' => 1,
            'ok' => true,
            'operation' => 'observe',
            'scope' => [
                'application' => $application,
                'environment' => $this->environment,
                'view' => 'runtime',
            ],
            'build_id' => $buildId,
            'source_snapshot' => $sourceSnapshot,
            'collection_phase' => 'runtime_router',
            'observed_at' => gmdate('c'),
            'trust_grant' => 'explicit',
            'available' => true,
            'unavailable_reason' => null,
            'routes' => $routes,
            'tags' => $tags,
            'listeners' => $listeners,
            'request_observation' => $requestObservation,
        ];
    }

    /**
     * @return list<array{
     *     name: string,
     *     path: string,
     *     controller: ?string,
     *     methods: list<string>,
     *     defaults: array<string, mixed>,
     *     requirements: array<string, string>
     * }>
     */
    private function collectRoutes(): array
    {
        $collection = $this->routes ?? $this->router?->getRouteCollection() ?? new RouteCollection();
        $exported = [];

        foreach ($collection->all() as $name => $route) {
            $rawController = $route->getDefault('_controller');
            if (is_string($rawController)) {
                $controller = $rawController;
            } elseif (is_array($rawController)) {
                $controller = implode('::', array_map(
                    static fn (mixed $part): string => is_object($part) ? $part::class : (string) $part,
                    $rawController,
                ));
            } else {
                $controller = null;
            }

            $defaults = $route->getDefaults();
            ksort($defaults, SORT_STRING);
            $requirements = $route->getRequirements();
            ksort($requirements, SORT_STRING);

            $exported[] = [
                'name' => (string) $name,
                'path' => $route->getPath(),
                'controller' => $controller,
                'methods' => array_values($route->getMethods()),
                'defaults' => $defaults,
                'requirements' => $requirements,
            ];
        }

        usort($exported, static fn (array $a, array $b): int => $a['name'] <=> $b['name']);

        return $exported;
    }

    /**
     * @return array<string, list<string>>
     */
    private function collectTags(): array
    {
        /** @var array<string, list<string>> $merged */
        $merged = [];

        foreach ($this->buildMetadata?->taggedServices ?? [] as $tag => $serviceIds) {
            $merged[$tag] = array_values(array_unique(array_map('strval', $serviceIds)));
        }

        foreach ($this->taggedServices as $tag => $serviceIds) {
            $existing = $merged[$tag] ?? [];
            $combined = array_values(array_unique(array_merge($existing, array_map('strval', $serviceIds))));
            $merged[$tag] = $combined;
        }

        foreach ($merged as $tag => $ids) {
            sort($ids, SORT_STRING);
            $merged[$tag] = $ids;
        }
        ksort($merged, SORT_STRING);

        return $merged;
    }

    /**
     * @return array<string, list<string>>
     */
    private function collectListeners(): array
    {
        /** @var array<string, list<string>> $merged */
        $merged = [];

        if ($this->eventDispatcher !== null) {
            foreach ($this->eventDispatcher->getListeners() as $eventName => $callables) {
                if (!is_string($eventName) || !is_array($callables)) {
                    continue;
                }
                $formatted = [];
                foreach ($callables as $callable) {
                    $formatted[] = $this->formatCallable($callable);
                }
                $merged[$eventName] = $formatted;
            }
        }

        foreach ($this->eventListeners as $eventName => $listeners) {
            $existing = $merged[$eventName] ?? [];
            $merged[$eventName] = array_values(array_unique(array_merge($existing, array_map('strval', $listeners))));
        }

        ksort($merged, SORT_STRING);

        return $merged;
    }

    private function formatCallable(mixed $callable): string
    {
        if (is_array($callable) && count($callable) === 2) {
            $target = is_object($callable[0]) ? $callable[0]::class : (string) $callable[0];

            return $target . '::' . (string) $callable[1];
        }
        if (is_string($callable)) {
            return $callable;
        }
        if ($callable instanceof Closure) {
            return 'Closure';
        }
        if (is_object($callable)) {
            return $callable::class . '::__invoke';
        }

        return 'callable';
    }
}
