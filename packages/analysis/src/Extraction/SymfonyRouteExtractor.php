<?php

declare(strict_types=1);

namespace Minspec\Symantics\Analysis\Extraction;

use Minspec\Symantics\Analysis\Domain\Fact;
use Minspec\Symantics\Analysis\Domain\FactRole;
use Minspec\Symantics\Analysis\Domain\Gap;
use Minspec\Symantics\Analysis\Domain\SemanticKey;
use Minspec\Symantics\Analysis\Domain\Site;
use Minspec\Symantics\Analysis\Snapshot\SnapshotInput;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Scalar;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * Pure static extractor for Symfony routes (domain: symfony.route):
 * - YAML routing config (config/routes.yaml, config/routes.yml, config/routes/*.yaml)
 * - PHP routing config (config/routes.php, config/routes/*.php) parsed as AST only
 * - Controller #[Route] definitions (import prefix . class prefix . method name)
 * - Controller $this->redirectToRoute / $this->generateUrl and typed UrlGeneratorInterface::generate references
 */
final class SymfonyRouteExtractor
{
    public const string DOMAIN = 'symfony.route';

    private const array ROUTE_ATTRIBUTE_FQCNS = [
        'Symfony\\Component\\Routing\\Attribute\\Route',
        'Symfony\\Component\\Routing\\Annotation\\Route',
    ];

    private const string ABSTRACT_CONTROLLER_FQCN = 'Symfony\\Bundle\\FrameworkBundle\\Controller\\AbstractController';

    private const array URL_GENERATOR_FQCNS = [
        'Symfony\\Component\\Routing\\Generator\\UrlGeneratorInterface',
        'Symfony\\Component\\Routing\\RouterInterface',
    ];

    /**
     * @param array<string, ParsedPhpFile> $parsedPhpFiles
     */
    public function extract(SnapshotInput $snapshot, array $parsedPhpFiles): ExtractionResult
    {
        /** @var list<Fact> $facts */
        $facts = [];
        /** @var list<Gap> $gaps */
        $gaps = [];
        /** @var list<SiteBinding> $bindings */
        $bindings = [];
        /** @var list<array<string, mixed>> $diagnostics */
        $diagnostics = [];
        /** @var list<RouteImportRule> $importRules */
        $importRules = [];
        /** @var array<string, int> $ordinalCounters */
        $ordinalCounters = [];

        // 1. Parse routing config files (YAML and PHP AST) for import name_prefix rules.
        $this->collectRoutingConfigs(
            snapshot: $snapshot,
            parsedPhpFiles: $parsedPhpFiles,
            importRules: $importRules,
            facts: $facts,
            gaps: $gaps,
            bindings: $bindings,
            diagnostics: $diagnostics,
            ordinalCounters: $ordinalCounters,
        );

        // 2. Build class inheritance map to identify controllers extending AbstractController transitively.
        /** @var array<string, ?string> $parentMap */
        $parentMap = [];
        foreach ($parsedPhpFiles as $parsed) {
            if ($parsed->stmts === null) {
                continue;
            }
            $this->collectClassParents($parsed->stmts, $parentMap);
        }

        // 3. Extract #[Route] definitions and PHP route references from parsed workspace PHP files.
        $nodeFinder = new NodeFinder();
        foreach ($parsedPhpFiles as $parsed) {
            if ($parsed->stmts === null || $parsed->file->isPackageDeclaration) {
                continue;
            }
            $this->extractFromStmts(
                stmts: $parsed->stmts,
                filePath: $parsed->file->relativePath,
                snapshot: $snapshot,
                importRules: $importRules,
                parentMap: $parentMap,
                nodeFinder: $nodeFinder,
                facts: $facts,
                gaps: $gaps,
                bindings: $bindings,
                diagnostics: $diagnostics,
                ordinalCounters: $ordinalCounters,
            );
        }

        return new ExtractionResult(
            facts: $facts,
            gaps: $gaps,
            carriers: [],
            bindings: $bindings,
            domains: [self::DOMAIN],
            diagnostics: $diagnostics,
        );
    }

    /**
     * @param array<string, ParsedPhpFile> $parsedPhpFiles
     * @param list<RouteImportRule> $importRules
     * @param list<Fact> $facts
     * @param list<Gap> $gaps
     * @param list<SiteBinding> $bindings
     * @param list<array<string, mixed>> $diagnostics
     * @param array<string, int> $ordinalCounters
     */
    private function collectRoutingConfigs(
        SnapshotInput $snapshot,
        array $parsedPhpFiles,
        array &$importRules,
        array &$facts,
        array &$gaps,
        array &$bindings,
        array &$diagnostics,
        array &$ordinalCounters,
    ): void {
        /** @var array<string, true> $visited */
        $visited = [];

        foreach ($snapshot->files as $relPath => $file) {
            if ($file->isPackageDeclaration) {
                continue;
            }
            if (!$this->isTopLevelRoutingFile($relPath)) {
                continue;
            }
            if (str_ends_with($relPath, '.yaml') || str_ends_with($relPath, '.yml')) {
                $this->parseYamlRoutingFile(
                    relPath: $relPath,
                    accumulatedPrefix: '',
                    snapshot: $snapshot,
                    parsedPhpFiles: $parsedPhpFiles,
                    visited: $visited,
                    importRules: $importRules,
                    facts: $facts,
                    gaps: $gaps,
                    bindings: $bindings,
                    diagnostics: $diagnostics,
                    ordinalCounters: $ordinalCounters,
                );
            } elseif (str_ends_with($relPath, '.php') && isset($parsedPhpFiles[$relPath])) {
                $this->parsePhpRoutingFile(
                    parsed: $parsedPhpFiles[$relPath],
                    accumulatedPrefix: '',
                    visited: $visited,
                    importRules: $importRules,
                    gaps: $gaps,
                    diagnostics: $diagnostics,
                );
            }
        }
    }

    private function isTopLevelRoutingFile(string $relPath): bool
    {
        return $relPath === 'config/routes.yaml'
            || $relPath === 'config/routes.yml'
            || $relPath === 'config/routes.php'
            || (str_starts_with($relPath, 'config/routes/')
                && (str_ends_with($relPath, '.yaml') || str_ends_with($relPath, '.yml') || str_ends_with($relPath, '.php')));
    }

    /**
     * @param array<string, ParsedPhpFile> $parsedPhpFiles
     * @param array<string, true> $visited
     * @param list<RouteImportRule> $importRules
     * @param list<Fact> $facts
     * @param list<Gap> $gaps
     * @param list<SiteBinding> $bindings
     * @param list<array<string, mixed>> $diagnostics
     * @param array<string, int> $ordinalCounters
     */
    private function parseYamlRoutingFile(
        string $relPath,
        string $accumulatedPrefix,
        SnapshotInput $snapshot,
        array $parsedPhpFiles,
        array &$visited,
        array &$importRules,
        array &$facts,
        array &$gaps,
        array &$bindings,
        array &$diagnostics,
        array &$ordinalCounters,
    ): void {
        $visitKey = $relPath . "\0" . $accumulatedPrefix;
        if (isset($visited[$visitKey])) {
            return;
        }
        $visited[$visitKey] = true;

        $file = $snapshot->files[$relPath] ?? null;
        if ($file === null) {
            return;
        }

        try {
            $parsed = Yaml::parse($file->content);
        } catch (ParseException $e) {
            $diagnostics[] = [
                'code' => 'route.prefix_unknown',
                'file' => $relPath,
                'line' => max(1, $e->getParsedLine()),
                'message' => 'Failed to parse YAML routing config: ' . $e->getMessage(),
            ];
            $gaps[] = new Gap(self::DOMAIN, FactRole::Definition, 'route.prefix_unknown', null, $e->getMessage());

            return;
        }

        if (!is_array($parsed)) {
            return;
        }

        $this->processYamlRouteEntries(
            entries: $parsed,
            relPath: $relPath,
            rawContent: $file->content,
            accumulatedPrefix: $accumulatedPrefix,
            snapshot: $snapshot,
            parsedPhpFiles: $parsedPhpFiles,
            visited: $visited,
            importRules: $importRules,
            facts: $facts,
            gaps: $gaps,
            bindings: $bindings,
            diagnostics: $diagnostics,
            ordinalCounters: $ordinalCounters,
        );
    }

    /**
     * @param array<mixed> $entries
     * @param array<string, ParsedPhpFile> $parsedPhpFiles
     * @param array<string, true> $visited
     * @param list<RouteImportRule> $importRules
     * @param list<Fact> $facts
     * @param list<Gap> $gaps
     * @param list<SiteBinding> $bindings
     * @param list<array<string, mixed>> $diagnostics
     * @param array<string, int> $ordinalCounters
     */
    private function processYamlRouteEntries(
        array $entries,
        string $relPath,
        string $rawContent,
        string $accumulatedPrefix,
        SnapshotInput $snapshot,
        array $parsedPhpFiles,
        array &$visited,
        array &$importRules,
        array &$facts,
        array &$gaps,
        array &$bindings,
        array &$diagnostics,
        array &$ordinalCounters,
    ): void {
        $baseDir = dirname($relPath);

        foreach ($entries as $key => $config) {
            if (!is_string($key) || !is_array($config)) {
                continue;
            }

            if (str_starts_with($key, 'when@')) {
                $targetEnv = substr($key, 5);
                if ($targetEnv === $snapshot->config->environment) {
                    $this->processYamlRouteEntries(
                        entries: $config,
                        relPath: $relPath,
                        rawContent: $rawContent,
                        accumulatedPrefix: $accumulatedPrefix,
                        snapshot: $snapshot,
                        parsedPhpFiles: $parsedPhpFiles,
                        visited: $visited,
                        importRules: $importRules,
                        facts: $facts,
                        gaps: $gaps,
                        bindings: $bindings,
                        diagnostics: $diagnostics,
                        ordinalCounters: $ordinalCounters,
                    );
                }
                continue;
            }

            if (array_key_exists('resource', $config)) {
                $entryPrefix = '';
                if (array_key_exists('name_prefix', $config) && $config['name_prefix'] !== null) {
                    if (!is_string($config['name_prefix'])) {
                        $diagnostics[] = [
                            'code' => 'route.prefix_unknown',
                            'file' => $relPath,
                            'message' => sprintf('Non-string name_prefix on routing import "%s".', $key),
                        ];
                        $gaps[] = new Gap(self::DOMAIN, FactRole::Definition, 'route.prefix_unknown');
                        continue;
                    }
                    $entryPrefix = $config['name_prefix'];
                }

                $combinedPrefix = $accumulatedPrefix . $entryPrefix;
                $resource = $config['resource'];

                if (is_array($resource)) {
                    $pathPrefix = is_string($resource['path'] ?? null)
                        ? $this->normalizeRelativeImportPath($baseDir, $resource['path'])
                        : null;
                    $nsPrefix = is_string($resource['namespace'] ?? null)
                        ? trim($resource['namespace'], '\\')
                        : null;

                    if ($pathPrefix !== null || $nsPrefix !== null) {
                        $importRules[] = new RouteImportRule(
                            pathPrefix: $pathPrefix,
                            namespacePrefix: $nsPrefix,
                            namePrefix: $combinedPrefix,
                        );
                    }
                    continue;
                }

                if (is_string($resource)) {
                    if ($resource === 'routing.controllers') {
                        if ($combinedPrefix !== '') {
                            $importRules[] = new RouteImportRule(
                                pathPrefix: null,
                                namespacePrefix: null,
                                namePrefix: $combinedPrefix,
                            );
                        }
                        continue;
                    }
                    if (str_starts_with($resource, '@')) {
                        // External bundle routing resource; skip cleanly.
                        continue;
                    }
                    if (str_ends_with($resource, '.yaml') || str_ends_with($resource, '.yml')) {
                        $nestedPath = $this->normalizeRelativeImportPath($baseDir, $resource);
                        if ($nestedPath !== null && isset($snapshot->files[$nestedPath])) {
                            $this->parseYamlRoutingFile(
                                relPath: $nestedPath,
                                accumulatedPrefix: $combinedPrefix,
                                snapshot: $snapshot,
                                parsedPhpFiles: $parsedPhpFiles,
                                visited: $visited,
                                importRules: $importRules,
                                facts: $facts,
                                gaps: $gaps,
                                bindings: $bindings,
                                diagnostics: $diagnostics,
                                ordinalCounters: $ordinalCounters,
                            );
                        }
                        continue;
                    }
                    if (str_ends_with($resource, '.php')) {
                        $nestedPath = $this->normalizeRelativeImportPath($baseDir, $resource);
                        if ($nestedPath !== null && isset($parsedPhpFiles[$nestedPath])) {
                            $this->parsePhpRoutingFile(
                                parsed: $parsedPhpFiles[$nestedPath],
                                accumulatedPrefix: $combinedPrefix,
                                visited: $visited,
                                importRules: $importRules,
                                gaps: $gaps,
                                diagnostics: $diagnostics,
                            );
                        }
                        continue;
                    }
                    if (str_contains($resource, '\\')) {
                        $importRules[] = new RouteImportRule(
                            pathPrefix: null,
                            namespacePrefix: trim($resource, '\\'),
                            namePrefix: $combinedPrefix,
                        );
                        continue;
                    }
                    if (str_contains($resource, '/') || str_starts_with($resource, '.')) {
                        $pathPrefix = $this->normalizeRelativeImportPath($baseDir, $resource);
                        if ($pathPrefix !== null) {
                            $importRules[] = new RouteImportRule(
                                pathPrefix: $pathPrefix,
                                namespacePrefix: null,
                                namePrefix: $combinedPrefix,
                            );
                        }
                    }
                }
                continue;
            }

            // Direct YAML route definition (has `path` key and no `resource`).
            if (array_key_exists('path', $config)) {
                $fullRouteName = $snapshot->config->routeNamePrefix . $accumulatedPrefix . $key;
                if (SemanticKey::isValidValue($fullRouteName)) {
                    $site = $this->locateYamlKeySite($relPath, $rawContent, $key, $ordinalCounters);
                    $semKey = new SemanticKey(self::DOMAIN, $fullRouteName);
                    $facts[] = new Fact(key: $semKey, role: FactRole::Definition, site: $site);
                    $bindings[] = new SiteBinding(
                        key: $semKey,
                        role: FactRole::Definition,
                        site: $site,
                        carrier: 'yaml:route',
                        slot: 'name',
                        argumentKind: 'yaml_key',
                        rulePath: ['symfony:route_yaml'],
                    );
                }
            }
        }
    }

    /**
     * Parses Symfony PHP routing configurator files ($routes->import(...)->namePrefix(...))
     * purely via AST without executing PHP.
     *
     * @param array<string, true> $visited
     * @param list<RouteImportRule> $importRules
     * @param list<Gap> $gaps
     * @param list<array<string, mixed>> $diagnostics
     */
    private function parsePhpRoutingFile(
        ParsedPhpFile $parsed,
        string $accumulatedPrefix,
        array &$visited,
        array &$importRules,
        array &$gaps,
        array &$diagnostics,
    ): void {
        $visitKey = $parsed->file->relativePath . "\0" . $accumulatedPrefix;
        if (isset($visited[$visitKey]) || $parsed->stmts === null) {
            return;
        }
        $visited[$visitKey] = true;

        $baseDir = dirname($parsed->file->relativePath);
        $finder = new NodeFinder();
        /** @var list<Expr\MethodCall> $calls */
        $calls = $finder->findInstanceOf($parsed->stmts, Expr\MethodCall::class);

        // Find outermost fluent chains (calls whose result is NOT the receiver of another MethodCall).
        $innerCalls = [];
        foreach ($calls as $call) {
            if ($call->var instanceof Expr\MethodCall) {
                $innerCalls[spl_object_id($call->var)] = true;
            }
        }

        foreach ($calls as $call) {
            if (isset($innerCalls[spl_object_id($call)])) {
                continue;
            }

            // Collect chain in call order (root -> leaf).
            $chain = [];
            $cur = $call;
            while ($cur instanceof Expr\MethodCall) {
                $chain[] = $cur;
                $cur = $cur->var;
            }
            $chain = array_reverse($chain);

            $importCall = null;
            $namePrefixCall = null;
            foreach ($chain as $step) {
                if (!$step->name instanceof Node\Identifier) {
                    continue;
                }
                $mName = $step->name->toString();
                if ($mName === 'import') {
                    $importCall = $step;
                } elseif ($mName === 'namePrefix') {
                    $namePrefixCall = $step;
                }
            }

            if ($importCall === null) {
                continue;
            }

            $entryPrefix = '';
            if ($namePrefixCall !== null) {
                $prefixArg = $this->findCallArg($namePrefixCall->args, 0, 'prefix');
                if ($prefixArg === null || !$prefixArg->value instanceof Scalar\String_) {
                    $diagnostics[] = [
                        'code' => 'route.prefix_unknown',
                        'file' => $parsed->file->relativePath,
                        'line' => $namePrefixCall->getStartLine(),
                        'message' => 'Non-literal argument passed to RoutingConfigurator::namePrefix().',
                    ];
                    $gaps[] = new Gap(self::DOMAIN, FactRole::Definition, 'route.prefix_unknown');
                    continue;
                }
                $entryPrefix = $prefixArg->value->value;
            }

            $resourceArg = $this->findCallArg($importCall->args, 0, 'resource');
            if ($resourceArg === null) {
                continue;
            }

            $combinedPrefix = $accumulatedPrefix . $entryPrefix;
            if ($resourceArg->value instanceof Scalar\String_) {
                $res = $resourceArg->value->value;
                if (str_contains($res, '\\')) {
                    $importRules[] = new RouteImportRule(
                        pathPrefix: null,
                        namespacePrefix: trim($res, '\\'),
                        namePrefix: $combinedPrefix,
                    );
                } else {
                    $pathPrefix = $this->normalizeRelativeImportPath($baseDir, $res);
                    if ($pathPrefix !== null) {
                        $importRules[] = new RouteImportRule(
                            pathPrefix: $pathPrefix,
                            namespacePrefix: null,
                            namePrefix: $combinedPrefix,
                        );
                    }
                }
            } elseif ($resourceArg->value instanceof Expr\Array_) {
                $pathVal = null;
                $nsVal = null;
                foreach ($resourceArg->value->items as $item) {
                    if ($item->key instanceof Scalar\String_ && $item->value instanceof Scalar\String_) {
                        if ($item->key->value === 'path') {
                            $pathVal = $this->normalizeRelativeImportPath($baseDir, $item->value->value);
                        } elseif ($item->key->value === 'namespace') {
                            $nsVal = trim($item->value->value, '\\');
                        }
                    }
                }
                if ($pathVal !== null || $nsVal !== null) {
                    $importRules[] = new RouteImportRule(
                        pathPrefix: $pathVal,
                        namespacePrefix: $nsVal,
                        namePrefix: $combinedPrefix,
                    );
                }
            } elseif ($combinedPrefix !== '') {
                $diagnostics[] = [
                    'code' => 'route.prefix_unknown',
                    'file' => $parsed->file->relativePath,
                    'line' => $importCall->getStartLine(),
                    'message' => 'Non-literal resource passed to RoutingConfigurator::import().',
                ];
                $gaps[] = new Gap(self::DOMAIN, FactRole::Definition, 'route.prefix_unknown');
            }
        }
    }

    /**
     * @param list<Node\Stmt> $stmts
     * @param array<string, ?string> $parentMap
     */
    private function collectClassParents(array $stmts, array &$parentMap): void
    {
        foreach ($stmts as $stmt) {
            if ($stmt instanceof Stmt\Namespace_) {
                $this->collectClassParents($stmt->stmts, $parentMap);
                continue;
            }
            if ($stmt instanceof Stmt\Class_ && $stmt->name !== null) {
                $fqcn = $stmt->namespacedName !== null
                    ? ltrim($stmt->namespacedName->toString(), '\\')
                    : $stmt->name->toString();
                $parent = $stmt->extends !== null ? ltrim($stmt->extends->toString(), '\\') : null;
                $parentMap[$fqcn] = $parent;
            }
        }
    }

    /**
     * @param array<string, ?string> $parentMap
     */
    private function extendsAbstractController(string $classFqcn, array $parentMap): bool
    {
        $seen = [];
        $current = $classFqcn;
        while ($current !== null && !isset($seen[$current])) {
            $seen[$current] = true;
            if ($current === self::ABSTRACT_CONTROLLER_FQCN) {
                return true;
            }
            $current = $parentMap[$current] ?? null;
        }

        return false;
    }

    /**
     * @param list<Node\Stmt> $stmts
     * @param list<RouteImportRule> $importRules
     * @param array<string, ?string> $parentMap
     * @param list<Fact> $facts
     * @param list<Gap> $gaps
     * @param list<SiteBinding> $bindings
     * @param list<array<string, mixed>> $diagnostics
     * @param array<string, int> $ordinalCounters
     */
    private function extractFromStmts(
        array $stmts,
        string $filePath,
        SnapshotInput $snapshot,
        array $importRules,
        array $parentMap,
        NodeFinder $nodeFinder,
        array &$facts,
        array &$gaps,
        array &$bindings,
        array &$diagnostics,
        array &$ordinalCounters,
    ): void {
        foreach ($stmts as $stmt) {
            if ($stmt instanceof Stmt\Namespace_) {
                $this->extractFromStmts(
                    $stmt->stmts,
                    $filePath,
                    $snapshot,
                    $importRules,
                    $parentMap,
                    $nodeFinder,
                    $facts,
                    $gaps,
                    $bindings,
                    $diagnostics,
                    $ordinalCounters,
                );
                continue;
            }

            if ($stmt instanceof Stmt\Class_ && $stmt->name !== null) {
                $classFqcn = $stmt->namespacedName !== null
                    ? ltrim($stmt->namespacedName->toString(), '\\')
                    : $stmt->name->toString();

                $this->extractClassRoutes(
                    classNode: $stmt,
                    classFqcn: $classFqcn,
                    filePath: $filePath,
                    snapshot: $snapshot,
                    importRules: $importRules,
                    facts: $facts,
                    gaps: $gaps,
                    bindings: $bindings,
                    diagnostics: $diagnostics,
                    ordinalCounters: $ordinalCounters,
                );

                $this->extractClassRouteReferences(
                    classNode: $stmt,
                    classFqcn: $classFqcn,
                    filePath: $filePath,
                    isController: $this->extendsAbstractController($classFqcn, $parentMap),
                    nodeFinder: $nodeFinder,
                    facts: $facts,
                    gaps: $gaps,
                    bindings: $bindings,
                    diagnostics: $diagnostics,
                    ordinalCounters: $ordinalCounters,
                );
                continue;
            }

            if ($stmt instanceof Stmt\Function_) {
                $funcFqcn = $stmt->namespacedName !== null
                    ? ltrim($stmt->namespacedName->toString(), '\\')
                    : $stmt->name->toString();
                $this->extractCallsInCallable(
                    stmts: $stmt->stmts ?? [],
                    owner: $funcFqcn,
                    filePath: $filePath,
                    isController: false,
                    urlGeneratorProps: [],
                    urlGeneratorVars: $this->collectTypedUrlGeneratorParams($stmt->params),
                    nodeFinder: $nodeFinder,
                    facts: $facts,
                    gaps: $gaps,
                    bindings: $bindings,
                    diagnostics: $diagnostics,
                    ordinalCounters: $ordinalCounters,
                );
            }
        }
    }

    /**
     * @param list<RouteImportRule> $importRules
     * @param list<Fact> $facts
     * @param list<Gap> $gaps
     * @param list<SiteBinding> $bindings
     * @param list<array<string, mixed>> $diagnostics
     * @param array<string, int> $ordinalCounters
     */
    private function extractClassRoutes(
        Stmt\Class_ $classNode,
        string $classFqcn,
        string $filePath,
        SnapshotInput $snapshot,
        array $importRules,
        array &$facts,
        array &$gaps,
        array &$bindings,
        array &$diagnostics,
        array &$ordinalCounters,
    ): void {
        if ($classNode->isAbstract()) {
            return;
        }

        $importPrefixes = $this->resolveImportPrefixes($filePath, $classFqcn, $snapshot->config->routeNamePrefix, $importRules);

        /** @var list<array{prefix: string, attr: Node\Attribute, arg: ?Node\Arg}> $classRoutePrefixes */
        $classRoutePrefixes = [];
        $classRouteAttrs = $this->findRouteAttributes($classNode->attrGroups);

        foreach ($classRouteAttrs as $attr) {
            $nameArg = $this->findRouteNameArg($attr);
            if ($nameArg === null) {
                $classRoutePrefixes[] = ['prefix' => '', 'attr' => $attr, 'arg' => null];
                continue;
            }
            if ($nameArg->value instanceof Scalar\String_) {
                $classRoutePrefixes[] = ['prefix' => $nameArg->value->value, 'attr' => $attr, 'arg' => $nameArg];
            } else {
                $site = $this->makeSite($classFqcn, $filePath, 'symfony:route', $nameArg->value, $ordinalCounters);
                $diagnostics[] = [
                    'code' => 'route.name_unknown',
                    'file' => $filePath,
                    'line' => $site->line,
                    'owner' => $classFqcn,
                    'message' => sprintf('Non-literal class-level #[Route] name prefix on %s.', $classFqcn),
                ];
                $gaps[] = new Gap(self::DOMAIN, FactRole::Definition, 'route.name_unknown', $site);
            }
        }

        $effectiveClassPrefixes = $classRoutePrefixes !== []
            ? array_values(array_unique(array_map(static fn (array $e): string => $e['prefix'], $classRoutePrefixes)))
            : [''];

        $invokeMethod = null;
        $invokeHasRoute = false;

        foreach ($classNode->getMethods() as $method) {
            $methodName = $method->name->toString();
            $methodRouteAttrs = $this->findRouteAttributes($method->attrGroups);
            if ($methodName === '__invoke') {
                $invokeMethod = $method;
                $invokeHasRoute = $methodRouteAttrs !== [];
            }

            if ($methodRouteAttrs === []) {
                continue;
            }

            $owner = $classFqcn . '::' . $methodName;

            foreach ($methodRouteAttrs as $attr) {
                $nameArg = $this->findRouteNameArg($attr);
                if ($nameArg === null) {
                    continue;
                }

                $site = $this->makeSite($owner, $filePath, 'symfony:route', $nameArg->value, $ordinalCounters);
                $argKind = $nameArg->name !== null ? 'named' : 'positional';

                if (!$nameArg->value instanceof Scalar\String_) {
                    $diagnostics[] = [
                        'code' => 'route.name_unknown',
                        'file' => $filePath,
                        'line' => $site->line,
                        'owner' => $owner,
                        'message' => sprintf('Non-literal #[Route] name on %s.', $owner),
                    ];
                    $gaps[] = new Gap(self::DOMAIN, FactRole::Definition, 'route.name_unknown', $site);
                    continue;
                }

                $methodRouteName = $nameArg->value->value;
                foreach ($importPrefixes as $importPrefix) {
                    foreach ($effectiveClassPrefixes as $classPrefix) {
                        $fullRouteName = $importPrefix . $classPrefix . $methodRouteName;
                        if (!SemanticKey::isValidValue($fullRouteName)) {
                            $diagnostics[] = [
                                'code' => 'value.outside_profile',
                                'file' => $filePath,
                                'line' => $site->line,
                                'owner' => $owner,
                                'message' => sprintf('Route name "%s" on %s violates semantic value profile.', $fullRouteName, $owner),
                            ];
                            $gaps[] = new Gap(self::DOMAIN, FactRole::Definition, 'value.outside_profile', $site);
                            continue;
                        }
                        $semKey = new SemanticKey(self::DOMAIN, $fullRouteName);
                        $facts[] = new Fact(key: $semKey, role: FactRole::Definition, site: $site);
                        $bindings[] = new SiteBinding(
                            key: $semKey,
                            role: FactRole::Definition,
                            site: $site,
                            carrier: 'Symfony\\Component\\Routing\\Attribute\\Route',
                            slot: '$name',
                            argumentKind: $argKind,
                            rulePath: ['symfony:route'],
                        );
                    }
                }
            }
        }

        // Invokable controller with class-level #[Route(..., name: '...')] and no method-level #[Route] on __invoke.
        if ($invokeMethod !== null && !$invokeHasRoute) {
            $owner = $classFqcn . '::__invoke';
            foreach ($classRoutePrefixes as $entry) {
                if ($entry['arg'] === null) {
                    continue;
                }
                $site = $this->makeSite($owner, $filePath, 'symfony:route', $entry['arg']->value, $ordinalCounters);
                $argKind = $entry['arg']->name !== null ? 'named' : 'positional';
                foreach ($importPrefixes as $importPrefix) {
                    $fullRouteName = $importPrefix . $entry['prefix'];
                    if (!SemanticKey::isValidValue($fullRouteName)) {
                        $gaps[] = new Gap(self::DOMAIN, FactRole::Definition, 'value.outside_profile', $site);
                        continue;
                    }
                    $semKey = new SemanticKey(self::DOMAIN, $fullRouteName);
                    $facts[] = new Fact(key: $semKey, role: FactRole::Definition, site: $site);
                    $bindings[] = new SiteBinding(
                        key: $semKey,
                        role: FactRole::Definition,
                        site: $site,
                        carrier: 'Symfony\\Component\\Routing\\Attribute\\Route',
                        slot: '$name',
                        argumentKind: $argKind,
                        rulePath: ['symfony:route'],
                    );
                }
            }
        }
    }

    /**
     * @param list<Fact> $facts
     * @param list<Gap> $gaps
     * @param list<SiteBinding> $bindings
     * @param list<array<string, mixed>> $diagnostics
     * @param array<string, int> $ordinalCounters
     */
    private function extractClassRouteReferences(
        Stmt\Class_ $classNode,
        string $classFqcn,
        string $filePath,
        bool $isController,
        NodeFinder $nodeFinder,
        array &$facts,
        array &$gaps,
        array &$bindings,
        array &$diagnostics,
        array &$ordinalCounters,
    ): void {
        $urlGeneratorProps = $this->collectTypedUrlGeneratorProperties($classNode);

        foreach ($classNode->getMethods() as $method) {
            if ($method->stmts === null) {
                continue;
            }
            $owner = $classFqcn . '::' . $method->name->toString();
            $urlGeneratorVars = $this->collectTypedUrlGeneratorParams($method->params);

            $this->extractCallsInCallable(
                stmts: $method->stmts,
                owner: $owner,
                filePath: $filePath,
                isController: $isController,
                urlGeneratorProps: $urlGeneratorProps,
                urlGeneratorVars: $urlGeneratorVars,
                nodeFinder: $nodeFinder,
                facts: $facts,
                gaps: $gaps,
                bindings: $bindings,
                diagnostics: $diagnostics,
                ordinalCounters: $ordinalCounters,
            );
        }
    }

    /**
     * @param list<Node\Stmt> $stmts
     * @param array<string, true> $urlGeneratorProps
     * @param array<string, true> $urlGeneratorVars
     * @param list<Fact> $facts
     * @param list<Gap> $gaps
     * @param list<SiteBinding> $bindings
     * @param list<array<string, mixed>> $diagnostics
     * @param array<string, int> $ordinalCounters
     */
    private function extractCallsInCallable(
        array $stmts,
        string $owner,
        string $filePath,
        bool $isController,
        array $urlGeneratorProps,
        array $urlGeneratorVars,
        NodeFinder $nodeFinder,
        array &$facts,
        array &$gaps,
        array &$bindings,
        array &$diagnostics,
        array &$ordinalCounters,
    ): void {
        /** @var list<Expr\MethodCall> $calls */
        $calls = $nodeFinder->findInstanceOf($stmts, Expr\MethodCall::class);

        foreach ($calls as $call) {
            if (!$call->name instanceof Node\Identifier) {
                continue;
            }
            $methodName = $call->name->toString();

            if ($methodName === 'redirectToRoute' || $methodName === 'generateUrl') {
                $isThisReceiver = $call->var instanceof Expr\Variable && $call->var->name === 'this';
                $routeArg = $this->findCallArg($call->args, 0, 'route');

                if (!$isThisReceiver || !$isController) {
                    $site = $this->makeSite($owner, $filePath, 'symfony:' . $methodName, $routeArg?->value ?? $call, $ordinalCounters);
                    $diagnostics[] = [
                        'code' => 'php.receiver',
                        'file' => $filePath,
                        'line' => $site->line,
                        'owner' => $owner,
                        'message' => sprintf('Unverified receiver for %s() in %s.', $methodName, $owner),
                    ];
                    $gaps[] = new Gap(self::DOMAIN, FactRole::Reference, 'php.receiver', $site);
                    continue;
                }

                if ($routeArg === null) {
                    continue;
                }

                $rule = 'symfony:' . $methodName;
                $site = $this->makeSite($owner, $filePath, $rule, $routeArg->value, $ordinalCounters);
                $argKind = $routeArg->name !== null ? 'named' : 'positional';

                if (!$routeArg->value instanceof Scalar\String_) {
                    $diagnostics[] = [
                        'code' => 'value.nonliteral',
                        'file' => $filePath,
                        'line' => $site->line,
                        'owner' => $owner,
                        'message' => sprintf('Non-literal route passed to $this->%s() in %s.', $methodName, $owner),
                    ];
                    $gaps[] = new Gap(self::DOMAIN, FactRole::Reference, 'value.nonliteral', $site);
                    continue;
                }

                $val = $routeArg->value->value;
                if (!SemanticKey::isValidValue($val)) {
                    $gaps[] = new Gap(self::DOMAIN, FactRole::Reference, 'value.outside_profile', $site);
                    continue;
                }

                $semKey = new SemanticKey(self::DOMAIN, $val);
                $facts[] = new Fact(key: $semKey, role: FactRole::Reference, site: $site);
                $bindings[] = new SiteBinding(
                    key: $semKey,
                    role: FactRole::Reference,
                    site: $site,
                    carrier: self::ABSTRACT_CONTROLLER_FQCN . '::' . $methodName,
                    slot: '$route',
                    argumentKind: $argKind,
                    rulePath: [$rule],
                );
                continue;
            }

            if ($methodName === 'generate') {
                $isTypedUrlGenerator = false;
                if ($call->var instanceof Expr\Variable && is_string($call->var->name) && isset($urlGeneratorVars[$call->var->name])) {
                    $isTypedUrlGenerator = true;
                } elseif ($call->var instanceof Expr\PropertyFetch
                    && $call->var->var instanceof Expr\Variable
                    && $call->var->var->name === 'this'
                    && $call->var->name instanceof Node\Identifier
                    && isset($urlGeneratorProps[$call->var->name->toString()])
                ) {
                    $isTypedUrlGenerator = true;
                }

                if (!$isTypedUrlGenerator) {
                    continue;
                }

                $nameArg = $this->findCallArg($call->args, 0, 'name');
                if ($nameArg === null) {
                    continue;
                }

                $rule = 'symfony:url_generator';
                $site = $this->makeSite($owner, $filePath, $rule, $nameArg->value, $ordinalCounters);
                $argKind = $nameArg->name !== null ? 'named' : 'positional';

                if (!$nameArg->value instanceof Scalar\String_) {
                    $gaps[] = new Gap(self::DOMAIN, FactRole::Reference, 'value.nonliteral', $site);
                    continue;
                }

                $val = $nameArg->value->value;
                if (!SemanticKey::isValidValue($val)) {
                    $gaps[] = new Gap(self::DOMAIN, FactRole::Reference, 'value.outside_profile', $site);
                    continue;
                }

                $semKey = new SemanticKey(self::DOMAIN, $val);
                $facts[] = new Fact(key: $semKey, role: FactRole::Reference, site: $site);
                $bindings[] = new SiteBinding(
                    key: $semKey,
                    role: FactRole::Reference,
                    site: $site,
                    carrier: 'Symfony\\Component\\Routing\\Generator\\UrlGeneratorInterface::generate',
                    slot: '$name',
                    argumentKind: $argKind,
                    rulePath: [$rule],
                );
            }
        }
    }

    /**
     * @return array<string, true>
     */
    private function collectTypedUrlGeneratorProperties(Stmt\Class_ $classNode): array
    {
        $props = [];
        foreach ($classNode->getProperties() as $prop) {
            if ($this->isUrlGeneratorType($prop->type)) {
                foreach ($prop->props as $p) {
                    $props[$p->name->toString()] = true;
                }
            }
        }
        $ctor = $classNode->getMethod('__construct');
        if ($ctor !== null) {
            foreach ($ctor->params as $param) {
                if ($param->flags !== 0 && $this->isUrlGeneratorType($param->type) && $param->var instanceof Expr\Variable && is_string($param->var->name)) {
                    $props[$param->var->name] = true;
                }
            }
        }

        return $props;
    }

    /**
     * @param list<Node\Param> $params
     * @return array<string, true>
     */
    private function collectTypedUrlGeneratorParams(array $params): array
    {
        $vars = [];
        foreach ($params as $param) {
            if ($this->isUrlGeneratorType($param->type) && $param->var instanceof Expr\Variable && is_string($param->var->name)) {
                $vars[$param->var->name] = true;
            }
        }

        return $vars;
    }

    private function isUrlGeneratorType(?Node $type): bool
    {
        if ($type instanceof Node\Name) {
            return in_array(ltrim($type->toString(), '\\'), self::URL_GENERATOR_FQCNS, true);
        }
        if ($type instanceof Node\NullableType) {
            return $this->isUrlGeneratorType($type->type);
        }

        return false;
    }

    /**
     * @param list<RouteImportRule> $importRules
     * @return list<string>
     */
    private function resolveImportPrefixes(string $filePath, string $classFqcn, string $configPrefix, array $importRules): array
    {
        $matched = [];
        foreach ($importRules as $rule) {
            if ($rule->matches($filePath, $classFqcn)) {
                $matched[] = $configPrefix . $rule->namePrefix;
            }
        }

        if ($matched === []) {
            return [$configPrefix];
        }

        return array_values(array_unique($matched));
    }

    /**
     * @param list<Node\AttributeGroup> $attrGroups
     * @return list<Node\Attribute>
     */
    private function findRouteAttributes(array $attrGroups): array
    {
        $routes = [];
        foreach ($attrGroups as $group) {
            foreach ($group->attrs as $attr) {
                $name = ltrim($attr->name->toString(), '\\');
                if (in_array($name, self::ROUTE_ATTRIBUTE_FQCNS, true)) {
                    $routes[] = $attr;
                }
            }
        }

        return $routes;
    }

    private function findRouteNameArg(Node\Attribute $attr): ?Node\Arg
    {
        // Route::__construct(string|array|null $path = null, ?string $name = null, ...)
        return $this->findCallArg($attr->args, 1, 'name');
    }

    /**
     * @param list<Node\Arg|Node\VariadicPlaceholder> $args
     */
    private function findCallArg(array $args, int $position, string $name): ?Node\Arg
    {
        $pos = 0;
        foreach ($args as $arg) {
            if (!$arg instanceof Node\Arg) {
                continue;
            }
            if ($arg->name !== null) {
                if ($arg->name->toString() === $name) {
                    return $arg;
                }
            } else {
                if ($pos === $position) {
                    return $arg;
                }
                ++$pos;
            }
        }

        return null;
    }

    /**
     * @param array<string, int> $ordinalCounters
     */
    private function makeSite(
        string $owner,
        string $filePath,
        string $rule,
        Node $node,
        array &$ordinalCounters,
    ): Site {
        $line = max(1, $node->getStartLine());
        $startPos = $node->getStartFilePos();
        $endPos = $node->getEndFilePos();
        $bytes = ($startPos >= 0 && $endPos >= $startPos) ? [$startPos, $endPos + 1] : null;

        $counterKey = $filePath . "\0" . $owner . "\0" . $rule;
        $ordinal = $ordinalCounters[$counterKey] ?? 0;
        $ordinalCounters[$counterKey] = $ordinal + 1;

        return new Site(
            owner: $owner,
            file: $filePath,
            rule: $rule,
            line: $line,
            bytes: $bytes,
            ordinal: $ordinal,
        );
    }

    /**
     * @param array<string, int> $ordinalCounters
     */
    private function locateYamlKeySite(string $relPath, string $rawContent, string $routeKey, array &$ordinalCounters): Site
    {
        $line = 1;
        $bytes = null;
        $lines = explode("\n", $rawContent);
        $offset = 0;
        foreach ($lines as $idx => $lineText) {
            $trimmed = ltrim($lineText);
            if (str_starts_with($trimmed, $routeKey . ':')) {
                $col = strpos($lineText, $routeKey);
                $line = $idx + 1;
                if ($col !== false) {
                    $start = $offset + $col;
                    $bytes = [$start, $start + strlen($routeKey)];
                }
                break;
            }
            $offset += strlen($lineText) + 1;
        }

        $owner = $relPath . '#' . $routeKey;
        $rule = 'symfony:route_yaml';
        $counterKey = $relPath . "\0" . $owner . "\0" . $rule;
        $ordinal = $ordinalCounters[$counterKey] ?? 0;
        $ordinalCounters[$counterKey] = $ordinal + 1;

        return new Site(
            owner: $owner,
            file: $relPath,
            rule: $rule,
            line: $line,
            bytes: $bytes,
            ordinal: $ordinal,
        );
    }

    private function normalizeRelativeImportPath(string $baseDir, string $target): ?string
    {
        $clean = str_replace('\\', '/', trim($target));
        if ($clean === '' || str_starts_with($clean, '/')) {
            return null;
        }
        $combined = ($baseDir === '' || $baseDir === '.') ? $clean : ($baseDir . '/' . $clean);
        $parts = [];
        foreach (explode('/', $combined) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                if ($parts === []) {
                    return null;
                }
                array_pop($parts);
                continue;
            }
            $parts[] = $segment;
        }

        return $parts === [] ? null : implode('/', $parts);
    }
}
