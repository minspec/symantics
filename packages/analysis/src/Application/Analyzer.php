<?php

declare(strict_types=1);

namespace Minspec\Symantics\Analysis\Application;

use InvalidArgumentException;
use Minspec\Symantics\Analysis\Config\ConfigException;
use Minspec\Symantics\Analysis\Config\WorkspaceConfigLoader;
use Minspec\Symantics\Analysis\Domain\FactRole;
use Minspec\Symantics\Analysis\Domain\Gap;
use Minspec\Symantics\Analysis\Domain\LookupResult;
use Minspec\Symantics\Analysis\Domain\LookupState;
use Minspec\Symantics\Analysis\Domain\Resolver;
use Minspec\Symantics\Analysis\Domain\SemanticKey;
use Minspec\Symantics\Analysis\Domain\Site;
use Minspec\Symantics\Analysis\Domain\SnapshotFacts;
use Minspec\Symantics\Analysis\Extraction\CarrierDefinition;
use Minspec\Symantics\Analysis\Extraction\CrossLanguageFlowExtractor;
use Minspec\Symantics\Analysis\Extraction\PhpAstParser;
use Minspec\Symantics\Analysis\Extraction\PhpAttributeExtractor;
use Minspec\Symantics\Analysis\Extraction\SymfonyRouteExtractor;
use Minspec\Symantics\Analysis\Extraction\TwigTemplateExtractor;
use Minspec\Symantics\Analysis\Extraction\XliffTranslationExtractor;
use Minspec\Symantics\Analysis\Snapshot\SnapshotBuilder;

/**
 * Public entry point for static semantic indexing, discovery, resolution,
 * and cross-file explanation. Consumed by the standalone CLI, LSP, and
 * Symfony bundle without booting or autoloading target project code.
 */
final class Analyzer
{
    public function __construct(
        private readonly Resolver $resolver = new Resolver(),
        private readonly WorkspaceConfigLoader $configLoader = new WorkspaceConfigLoader(),
        private readonly SnapshotBuilder $snapshotBuilder = new SnapshotBuilder(),
        private readonly PhpAstParser $phpParser = new PhpAstParser(),
        private readonly PhpAttributeExtractor $attributeExtractor = new PhpAttributeExtractor(),
        private readonly SymfonyRouteExtractor $routeExtractor = new SymfonyRouteExtractor(),
        private readonly TwigTemplateExtractor $twigExtractor = new TwigTemplateExtractor(),
        private readonly XliffTranslationExtractor $xliffExtractor = new XliffTranslationExtractor(),
        private readonly CrossLanguageFlowExtractor $flowExtractor = new CrossLanguageFlowExtractor(),
    ) {
    }

    /**
     * @param array<string, string> $buffers
     */
    public function index(
        string $projectRoot,
        ?string $app = null,
        ?string $env = null,
        array $buffers = [],
    ): SourceIndex {
        try {
            $config = $this->configLoader->load($projectRoot, $app, $env);
        } catch (ConfigException $e) {
            throw new InvalidRequestException($e->getMessage(), [], $e);
        }

        $providers = [
            'php_attributes' => [
                'available' => $config->providers['php_attributes'],
                'version' => $config->providers['php_attributes'] ? '1' : null,
                'reason' => $config->providers['php_attributes'] ? null : 'Disabled in configuration',
            ],
            'symfony_routes' => [
                'available' => $config->providers['symfony_routes'],
                'version' => $config->providers['symfony_routes'] ? '1' : null,
                'reason' => $config->providers['symfony_routes'] ? null : 'Disabled in configuration',
            ],
            'twig' => TwigTemplateExtractor::providerStatus($config->providers['twig']),
            'xliff' => XliffTranslationExtractor::providerStatus(),
            'runtime' => [
                'available' => false,
                'version' => null,
                'reason' => 'Static analysis runs without booting project runtime',
            ],
        ];

        try {
            $snapshotInput = $this->snapshotBuilder->build($config, $buffers, $providers);
        } catch (ConfigException $e) {
            throw new InvalidRequestException($e->getMessage(), [], $e);
        }

        $parsedPhpFiles = ($config->providers['php_attributes'] || $config->providers['symfony_routes'])
            ? $this->phpParser->parseAll($snapshotInput->files)
            : [];

        $facts = [];
        $gaps = [];
        $carriers = [];
        $bindings = [];
        $domains = [];
        $diagnostics = $snapshotInput->diagnostics;
        $unavailableInputs = $snapshotInput->unavailableInputs;

        // Emit explicit source.missing gaps whenever manifest-listed required sources are absent.
        foreach ($snapshotInput->missingSources as $missingSource) {
            $msg = sprintf('Required configured source "%s" is missing.', $missingSource);
            $gaps[] = new Gap('*', FactRole::Definition, 'source.missing', null, $msg);
            $gaps[] = new Gap('*', FactRole::Reference, 'source.missing', null, $msg);
            $diagnostics[] = [
                'code' => 'source.missing',
                'path' => $missingSource,
                'message' => $msg,
            ];
        }

        if ($config->providers['php_attributes']) {
            $attrRes = $this->attributeExtractor->extract($parsedPhpFiles);
            array_push($facts, ...$attrRes->facts);
            array_push($gaps, ...$attrRes->gaps);
            array_push($carriers, ...$attrRes->carriers);
            array_push($bindings, ...$attrRes->bindings);
            array_push($domains, ...$attrRes->domains);
            array_push($diagnostics, ...$attrRes->diagnostics);
        }

        if ($config->providers['symfony_routes']) {
            $routeRes = $this->routeExtractor->extract($snapshotInput, $parsedPhpFiles);
            array_push($facts, ...$routeRes->facts);
            array_push($gaps, ...$routeRes->gaps);
            array_push($bindings, ...$routeRes->bindings);
            array_push($domains, ...$routeRes->domains);
            array_push($diagnostics, ...$routeRes->diagnostics);
        }

        $twigRes = $this->twigExtractor->extract($snapshotInput, $config->providers['twig']);
        array_push($facts, ...$twigRes->facts);
        array_push($gaps, ...$twigRes->gaps);
        array_push($bindings, ...$twigRes->bindings);
        array_push($domains, ...$twigRes->domains);
        array_push($diagnostics, ...$twigRes->diagnostics);
        array_push($unavailableInputs, ...$twigRes->unavailableInputs);

        $xliffRes = $this->xliffExtractor->extract($snapshotInput);
        array_push($diagnostics, ...$xliffRes['diagnostics']);

        $declaredDomains = array_values(array_unique($domains));
        sort($declaredDomains, SORT_STRING);

        $snapshotFacts = new SnapshotFacts(
            scope: $snapshotInput->scope,
            snapshot: $snapshotInput->snapshot,
            facts: $facts,
            gaps: $gaps,
            declaredDomains: $declaredDomains,
            carriers: array_map(static fn (CarrierDefinition $c): array => $c->toArray(), $carriers),
        );

        return new SourceIndex(
            snapshotInput: $snapshotInput,
            snapshotFacts: $snapshotFacts,
            bindings: $bindings,
            carriers: $carriers,
            diagnostics: $diagnostics,
            unavailableInputs: $unavailableInputs,
            parsedPhpFiles: $parsedPhpFiles,
            translationUnits: $xliffRes['units'],
        );
    }

    public function resolveIndexKey(SourceIndex $index, SemanticKey $key): LookupResult
    {
        return $this->resolver->resolve($index->snapshotFacts, $key);
    }

    /**
     * @param array<string, string> $buffers
     * @return array<string, mixed>
     */
    public function discover(
        string $projectRoot,
        ?string $app = null,
        ?string $env = null,
        array $buffers = [],
    ): array {
        $index = $this->index($projectRoot, $app, $env, $buffers);

        return [
            'version' => 1,
            'ok' => true,
            'operation' => 'discover',
            'scope' => $index->snapshotInput->scope->toArray(),
            'snapshot' => $index->snapshotInput->snapshot,
            'config' => $index->snapshotInput->config->toDiscoverConfigArray(),
            'domains' => $index->snapshotFacts->declaredDomains,
            'carriers' => array_map(static fn (CarrierDefinition $c): array => $c->toArray(), $index->carriers),
            'providers' => $index->snapshotInput->providers,
            'diagnostics' => $index->diagnostics,
            'unavailable_inputs' => $index->unavailableInputs,
        ];
    }

    /**
     * @param array<string, string> $buffers
     * @return array<string, mixed>
     */
    public function resolveByKey(
        string $projectRoot,
        string $domain,
        string $value,
        ?string $expectedSnapshot = null,
        ?string $app = null,
        ?string $env = null,
        array $buffers = [],
    ): array {
        $key = $this->buildSemanticKey($domain, $value);
        $index = $this->index($projectRoot, $app, $env, $buffers);
        $this->assertSnapshotFresh($expectedSnapshot, $index->snapshotInput->snapshot);

        $result = $this->resolver->resolve($index->snapshotFacts, $key);
        $rulePath = $this->collectRulePath($result->definitions, $result->references);

        return [
            'version' => 1,
            'ok' => true,
            'operation' => 'resolve',
            'result' => $result->toArray(),
            'binding' => null,
            'rule_path' => $rulePath,
        ];
    }

    /**
     * @param array<string, string> $buffers
     * @return array<string, mixed>
     */
    public function resolveBySite(
        string $projectRoot,
        string $file,
        int $line,
        ?int $byte = null,
        ?string $expectedSnapshot = null,
        ?string $app = null,
        ?string $env = null,
        array $buffers = [],
    ): array {
        if (trim($file) === '' || $line < 1 || ($byte !== null && $byte < 0)) {
            throw new InvalidRequestException('Site query requires non-empty file, line >= 1, and optional byte >= 0.');
        }

        $index = $this->index($projectRoot, $app, $env, $buffers);
        $this->assertSnapshotFresh($expectedSnapshot, $index->snapshotInput->snapshot);

        $binding = $index->findBindingAtSite($file, $line, $byte);
        if ($binding === null) {
            throw new InvalidRequestException(sprintf(
                'No semantic binding found at %s:%d%s.',
                $file,
                $line,
                $byte !== null ? ':' . $byte : '',
            ));
        }

        $result = $this->resolver->resolve($index->snapshotFacts, $binding->key);

        return [
            'version' => 1,
            'ok' => true,
            'operation' => 'resolve',
            'result' => $result->toArray(),
            'binding' => $binding->toArray(),
            'rule_path' => $binding->rulePath,
        ];
    }

    /**
     * @param array{domain: string, value: string}|null $keyInput
     * @param array{file: string, line: int, byte?: ?int}|null $siteInput
     * @param array<string, string> $buffers
     * @param array<string, mixed>|null $observation
     * @return array<string, mixed>
     */
    public function explain(
        string $projectRoot,
        ?array $keyInput = null,
        ?array $siteInput = null,
        ?string $expectedSnapshot = null,
        ?string $comparedSnapshot = null,
        ?string $app = null,
        ?string $env = null,
        array $buffers = [],
        ?array $observation = null,
    ): array {
        if ($keyInput === null && $siteInput === null) {
            throw new InvalidRequestException('Explain requires either a "key" or a "site" target.');
        }

        $index = $this->index($projectRoot, $app, $env, $buffers);
        $this->assertSnapshotFresh($expectedSnapshot, $index->snapshotInput->snapshot);

        if ($keyInput !== null) {
            $key = $this->buildSemanticKey($keyInput['domain'], $keyInput['value']);
            $start = [
                'type' => 'key',
                'key' => $key->toArray(),
            ];
        } else {
            $file = $siteInput['file'];
            $line = $siteInput['line'];
            $byte = $siteInput['byte'] ?? null;
            if (trim($file) === '' || $line < 1 || ($byte !== null && $byte < 0)) {
                throw new InvalidRequestException('Explain site target requires non-empty file, line >= 1, and optional byte >= 0.');
            }
            $binding = $index->findBindingAtSite($file, $line, $byte);
            if ($binding === null) {
                $flow = $this->flowExtractor->explainSite($index, $file, $line, $byte, $observation);
                if ($flow !== null) {
                    return [
                        'version' => 1,
                        'ok' => true,
                        'operation' => 'explain',
                        'scope' => $index->snapshotInput->scope->toArray(),
                        'snapshot' => $index->snapshotInput->snapshot,
                        'compared_snapshot' => $comparedSnapshot,
                        'start' => $flow['start'],
                        'paths' => $flow['paths'],
                        'changed_bindings' => $flow['changed_bindings'],
                        'affected_sites' => $flow['affected_sites'],
                        'findings' => $flow['findings'],
                        'uncertainty' => $flow['uncertainty'],
                        'missing_edges' => $flow['missing_edges'],
                        'truncated' => $flow['truncated'],
                    ];
                }

                return [
                    'version' => 1,
                    'ok' => true,
                    'operation' => 'explain',
                    'scope' => $index->snapshotInput->scope->toArray(),
                    'snapshot' => $index->snapshotInput->snapshot,
                    'compared_snapshot' => $comparedSnapshot,
                    'start' => [
                        'type' => 'site',
                        'file' => $file,
                        'line' => $line,
                        'byte' => $byte,
                    ],
                    'paths' => [],
                    'changed_bindings' => [],
                    'affected_sites' => [],
                    'findings' => [],
                    'uncertainty' => ['site.unexplained'],
                    'missing_edges' => [],
                    'truncated' => false,
                ];
            }
            $key = $binding->key;
            $start = [
                'type' => 'site',
                'key' => $key->toArray(),
                'site' => $binding->site->toArray(),
                'binding' => $binding->toArray(),
            ];
        }

        $result = $this->resolver->resolve($index->snapshotFacts, $key);

        $paths = [];
        foreach ($result->definitions as $def) {
            if ($result->references === []) {
                $paths[] = [
                    'origin' => $def->rule,
                    'edge' => 'defined_at',
                    'key' => $key->toArray(),
                    'from' => $def->toArray(),
                    'to' => null,
                ];
                continue;
            }
            foreach ($result->references as $ref) {
                $paths[] = [
                    'origin' => $def->rule,
                    'edge' => 'referenced_by',
                    'key' => $key->toArray(),
                    'from' => $def->toArray(),
                    'to' => $ref->toArray(),
                ];
            }
        }
        if ($result->definitions === []) {
            foreach ($result->references as $ref) {
                $paths[] = [
                    'origin' => $ref->rule,
                    'edge' => 'unresolved_reference',
                    'key' => $key->toArray(),
                    'from' => $ref->toArray(),
                    'to' => null,
                ];
            }
        }

        $affectedSites = array_merge(
            array_map(static fn (Site $s): array => $s->toArray(), $result->definitions),
            array_map(static fn (Site $s): array => $s->toArray(), $result->references),
        );

        $uncertainty = array_values(array_unique(array_merge($result->definitionGaps, $result->referenceGaps)));
        sort($uncertainty, SORT_STRING);

        $missingEdges = [];
        foreach ($result->definitionGaps as $gap) {
            $missingEdges[] = 'definition:' . $gap;
        }
        foreach ($result->referenceGaps as $gap) {
            $missingEdges[] = 'reference:' . $gap;
        }

        $findings = [];
        if ($result->definitionGaps !== []) {
            $findings[] = [
                'kind' => 'incomplete_definitions',
                'state' => $result->state->value,
                'gaps' => $result->definitionGaps,
                'message' => 'Definition coverage is incomplete due to definition gaps; target identity cannot be certified.',
            ];
        }
        if ($result->referenceGaps !== []) {
            $findings[] = [
                'kind' => 'incomplete_references',
                'state' => $result->state->value,
                'gaps' => $result->referenceGaps,
                'message' => 'Reference coverage is incomplete due to reference gaps; refactoring impact cannot be certified.',
            ];
        }
        if ($result->definitionGaps === [] && $result->referenceGaps === []) {
            $findings[] = match ($result->state) {
                LookupState::Resolved => [
                    'kind' => 'complete_coverage',
                    'state' => 'resolved',
                    'definition_count' => 1,
                    'reference_count' => count($result->references),
                ],
                LookupState::Ambiguous => [
                    'kind' => 'ambiguous_definitions',
                    'state' => 'ambiguous',
                    'definition_count' => count($result->definitions),
                    'reference_count' => count($result->references),
                ],
                LookupState::Missing => [
                    'kind' => 'missing_definition',
                    'state' => 'missing',
                    'definition_count' => 0,
                    'reference_count' => count($result->references),
                ],
                LookupState::Unknown => [
                    'kind' => 'incomplete_definitions',
                    'state' => 'unknown',
                ],
            };
        }

        return [
            'version' => 1,
            'ok' => true,
            'operation' => 'explain',
            'scope' => $index->snapshotInput->scope->toArray(),
            'snapshot' => $index->snapshotInput->snapshot,
            'compared_snapshot' => $comparedSnapshot,
            'start' => $start,
            'paths' => $paths,
            'changed_bindings' => [],
            'affected_sites' => $affectedSites,
            'findings' => $findings,
            'uncertainty' => $uncertainty,
            'missing_edges' => $missingEdges,
            'truncated' => false,
        ];
    }

    private function buildSemanticKey(string $domain, string $value): SemanticKey
    {
        try {
            return new SemanticKey($domain, $value);
        } catch (InvalidArgumentException $e) {
            throw new InvalidRequestException($e->getMessage(), ['domain' => $domain, 'value' => $value], $e);
        }
    }

    private function assertSnapshotFresh(?string $expectedSnapshot, string $currentSnapshot): void
    {
        if ($expectedSnapshot === null || $expectedSnapshot === '') {
            return;
        }
        if (preg_match('/^[a-f0-9]{64}$/', $expectedSnapshot) !== 1) {
            throw new InvalidRequestException(sprintf(
                'Invalid expected_snapshot format "%s"; expected 64-character lowercase hex SHA-256.',
                $expectedSnapshot,
            ));
        }
        if ($expectedSnapshot !== $currentSnapshot) {
            throw new StaleSnapshotException($expectedSnapshot, $currentSnapshot);
        }
    }

    /**
     * @param list<Site> $definitions
     * @param list<Site> $references
     * @return list<string>
     */
    private function collectRulePath(array $definitions, array $references): array
    {
        $source = $definitions !== [] ? $definitions : $references;
        $rules = [];
        foreach ($source as $site) {
            $rules[$site->rule] = true;
        }
        $list = array_keys($rules);
        sort($list, SORT_STRING);

        return $list;
    }
}
