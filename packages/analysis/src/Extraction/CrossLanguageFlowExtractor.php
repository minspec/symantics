<?php

declare(strict_types=1);

namespace Minspec\Symantics\Analysis\Extraction;

use DOMDocument;
use DOMElement;
use DOMXPath;
use Minspec\Symantics\Analysis\Application\SourceIndex;
use Minspec\Symantics\Analysis\Domain\FactRole;
use Minspec\Symantics\Analysis\Domain\Site;
use Minspec\Symantics\Analysis\Snapshot\SnapshotFile;
use Minspec\Symantics\Analysis\Snapshot\SnapshotInput;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Scalar;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * General cross-language semantic flow extractor connecting PHP ASTs,
 * Twig templates (via Twig's lexer + HTML DOMDocument), and XLIFF catalogues
 * (via DOMDocument/DOMXPath).
 *
 * Supports:
 * 1. Parameterized fragment / event notification chains:
 *    event dispatch -> event subscriber/listener -> URL + _fragment ->
 *    translation call + XLIFF unit -> controller route -> Twig anchor,
 *    with strict provenance separation between static source registration
 *    and request-specific runtime observation, plus prefix mismatch detection.
 * 2. Live Component search / repository term-length chains:
 *    Twig data-model input -> writable #[LiveProp] -> component getter ->
 *    repository array_filter length threshold predicate (Yoda and non-Yoda).
 *
 * Never uses regex to parse PHP, Twig, HTML, or XML, and contains zero
 * fixture- or application-specific names.
 */
final class CrossLanguageFlowExtractor
{
    private const string EVENT_SUBSCRIBER_INTERFACE = 'Symfony\\Component\\EventDispatcher\\EventSubscriberInterface';
    private const string AS_EVENT_LISTENER_ATTR = 'Symfony\\Component\\EventDispatcher\\Attribute\\AsEventListener';
    private const string TEMPLATE_ATTR = 'Symfony\\Bridge\\Twig\\Attribute\\Template';
    private const string AS_LIVE_COMPONENT_ATTR = 'Symfony\\UX\\LiveComponent\\Attribute\\AsLiveComponent';
    private const string LIVE_PROP_ATTR = 'Symfony\\UX\\LiveComponent\\Attribute\\LiveProp';

    private const array URL_GENERATOR_FQCNS = [
        'Symfony\\Component\\Routing\\Generator\\UrlGeneratorInterface',
        'Symfony\\Component\\Routing\\RouterInterface',
    ];

    private const array TRANSLATOR_FQCNS = [
        'Symfony\\Contracts\\Translation\\TranslatorInterface',
        'Symfony\\Component\\Translation\\TranslatorInterface',
    ];

    private const array TEMPLATE_RENDER_METHODS = [
        'render',
        'renderView',
        'renderBlock',
        'renderBlockView',
        'stream',
    ];

    private const array LENGTH_FUNCTIONS = [
        'strlen',
        'mb_strlen',
        'iconv_strlen',
        'grapheme_strlen',
    ];

    private const string EXPR_PLACEHOLDER_PREFIX = '__SYM_TWIG_EXPR_';
    private const string EXPR_PLACEHOLDER_SUFFIX = '__';

    /**
     * Attempts to explain a cross-language flow anchored at (file, line, byte).
     * Returns null when the site does not correspond to any cross-language flow site.
     *
     * @param array<string, mixed>|null $observation
     * @return array{
     *     start: array<string, mixed>,
     *     paths: list<array<string, mixed>>,
     *     changed_bindings: list<array<string, mixed>>,
     *     affected_sites: list<array<string, mixed>>,
     *     findings: list<array<string, mixed>>,
     *     uncertainty: list<string>,
     *     missing_edges: list<string>,
     *     truncated: bool
     * }|null
     */
    public function explainSite(
        SourceIndex $index,
        string $file,
        int $line,
        ?int $byte = null,
        ?array $observation = null,
    ): ?array {
        $normalizedFile = ltrim(str_replace('\\', '/', trim($file)), './');
        if ($normalizedFile === '') {
            return null;
        }

        $snapshotFile = $index->snapshotInput->files[$normalizedFile] ?? null;
        if ($snapshotFile === null) {
            return null;
        }

        if (str_ends_with(strtolower($normalizedFile), '.twig')) {
            if (!TwigTemplateExtractor::isTwigInstalled() || !$index->snapshotInput->config->providers['twig']) {
                return [
                    'start' => [
                        'type' => 'site',
                        'file' => $normalizedFile,
                        'line' => $line,
                        'byte' => $byte,
                    ],
                    'paths' => [],
                    'changed_bindings' => [],
                    'affected_sites' => [],
                    'findings' => [],
                    'uncertainty' => ['twig.unavailable'],
                    'missing_edges' => ['twig:twig.unavailable'],
                    'truncated' => false,
                ];
            }

            $twigEnv = new \Twig\Environment(new \Twig\Loader\ArrayLoader([]));
            $templateInfo = $this->analyzeTwigTemplate($twigEnv, $snapshotFile);

            // 1. Check Live Component data-model attribute at (line, byte).
            $dataModel = $this->selectTwigDataModelAt($templateInfo['data_models'], $line, $byte);
            if ($dataModel !== null) {
                return $this->explainLiveComponentSearchFlow(
                    index: $index,
                    templatePath: $normalizedFile,
                    templateInfo: $templateInfo,
                    dataModel: $dataModel,
                );
            }

            // 2. Check parameterized Twig anchor (<a name="..."> / <* id="...">) at (line, byte).
            $anchor = $this->selectTwigAnchorAt($templateInfo['anchors'], $line, $byte);
            if ($anchor !== null) {
                return $this->explainNotificationFragmentFlow(
                    index: $index,
                    twigEnv: $twigEnv,
                    templatePath: $normalizedFile,
                    anchor: $anchor,
                    observation: $observation,
                );
            }
        }

        return null;
    }

    // =========================================================================
    // Flow A: Parameterized Fragment / Event Notification Chain
    // =========================================================================

    /**
     * @param array<string, mixed> $anchor
     * @param array<string, mixed>|null $observation
     * @return array{
     *     start: array<string, mixed>,
     *     paths: list<array<string, mixed>>,
     *     changed_bindings: list<array<string, mixed>>,
     *     affected_sites: list<array<string, mixed>>,
     *     findings: list<array<string, mixed>>,
     *     uncertainty: list<string>,
     *     missing_edges: list<string>,
     *     truncated: bool
     * }
     */
    private function explainNotificationFragmentFlow(
        SourceIndex $index,
        \Twig\Environment $twigEnv,
        string $templatePath,
        array $anchor,
        ?array $observation,
    ): array {
        $anchorSite = new Site(
            owner: $templatePath,
            file: $templatePath,
            rule: 'twig:fragment_anchor',
            line: (int) $anchor['line'],
            bytes: $anchor['bytes'],
            ordinal: 0,
        );

        $start = [
            'type' => 'site',
            'kind' => 'twig_fragment_anchor',
            'site' => $anchorSite->toArray(),
            'fragment' => [
                'prefix' => $anchor['prefix'],
                'id_expression' => $anchor['id_expression'],
                'attribute' => $anchor['attribute'],
                'supported' => $anchor['supported'],
            ],
        ];

        // Unsupported dynamic anchor construction -> report scoped uncertainty/gap cleanly.
        if (($anchor['supported'] ?? false) !== true) {
            $reason = is_string($anchor['unsupported_reason'] ?? null)
                ? $anchor['unsupported_reason']
                : 'fragment.dynamic';

            return [
                'start' => $start,
                'paths' => [],
                'changed_bindings' => [],
                'affected_sites' => [$anchorSite->toArray()],
                'findings' => [[
                    'code' => $reason,
                    'kind' => $reason,
                    'severity' => 'warning',
                    'provenance' => 'static_source',
                    'file' => $anchorSite->file,
                    'line' => $anchorSite->line,
                    'site' => $anchorSite->toArray(),
                    'message' => sprintf(
                        'Anchor attribute %s at %s:%d uses unsupported dynamic fragment construction.',
                        (string) ($anchor['attribute'] ?? 'name'),
                        $anchorSite->file,
                        $anchorSite->line,
                    ),
                ]],
                'uncertainty' => [$reason],
                'missing_edges' => ['fragment:' . $reason],
                'truncated' => false,
            ];
        }

        // Collect all cross-file notification facts from PHP ASTs, Twig includes, and XLIFF units.
        $routeTemplates = $this->extractRouteTemplateBindings($index, $twigEnv);
        $renderingRoutes = $routeTemplates[$templatePath] ?? [];

        $dispatches = $this->extractEventDispatches($index->parsedPhpFiles);
        $subscribers = $this->extractSubscriberRegistrations($index->parsedPhpFiles);
        $urlAndTrans = $this->extractUrlFragmentsAndTranslations($index->parsedPhpFiles);
        $producers = $urlAndTrans['producers'];
        $transCalls = $urlAndTrans['translations'];
        $defaultLocale = $this->detectDefaultLocale($index->snapshotInput);

        /** @var array<string, array{route: string, site: Site, owner: string}> $routesByName */
        $routesByName = [];
        foreach ($renderingRoutes as $routeInfo) {
            $routesByName[$routeInfo['route']] = $routeInfo;
        }

        /** @var list<array<string, mixed>> $paths */
        $paths = [];
        /** @var list<array<string, mixed>> $findings */
        $findings = [];
        /** @var list<string> $uncertainty */
        $uncertainty = [];
        /** @var list<string> $missingEdges */
        $missingEdges = [];
        /** @var array<string, array<string, mixed>> $affectedMap */
        $affectedMap = [];

        $recordSite = static function (Site $site) use (&$affectedMap): array {
            $arr = $site->toArray();
            $affectedMap[$site->dedupKey()] = $arr;

            return $arr;
        };

        $anchorSiteArr = $recordSite($anchorSite);

        // Match URL fragment producers targeting any route rendering this template.
        $matchedProducers = [];
        foreach ($producers as $producer) {
            $targetRoute = (string) $producer['route'];
            if (!isset($routesByName[$targetRoute])) {
                continue;
            }
            if ($this->producerMatchesAnchor($producer, $anchor)) {
                $matchedProducers[] = $producer;
            }
        }

        if ($matchedProducers === []) {
            // Check if any producer for the same route had unsupported dynamic fragment construction.
            foreach ($producers as $producer) {
                if (isset($routesByName[(string) $producer['route']]) && ($producer['supported'] ?? true) !== true) {
                    $uncertainty[] = 'fragment.dynamic';
                    $missingEdges[] = 'fragment:fragment.dynamic';
                }
            }

            if ($uncertainty === []) {
                $uncertainty[] = 'fragment.unmatched_producer';
                $missingEdges[] = 'fragment:unmatched_producer';
            }

            return [
                'start' => $start,
                'paths' => [],
                'changed_bindings' => [],
                'affected_sites' => array_values($affectedMap),
                'findings' => $findings,
                'uncertainty' => array_values(array_unique($uncertainty)),
                'missing_edges' => array_values(array_unique($missingEdges)),
                'truncated' => false,
            ];
        }

        // Index subscribers by handler owner ("ClassFqcn::methodName").
        /** @var array<string, list<array<string, mixed>>> $subscribersByOwner */
        $subscribersByOwner = [];
        foreach ($subscribers as $sub) {
            $ownerKey = $sub['class'] . '::' . $sub['handler_method'];
            $subscribersByOwner[$ownerKey][] = $sub;
        }

        // Index dispatches by event name / FQCN.
        /** @var array<string, list<array<string, mixed>>> $dispatchesByEvent */
        $dispatchesByEvent = [];
        foreach ($dispatches as $dispatch) {
            foreach (array_unique(array_filter([$dispatch['event_fqcn'], $dispatch['event_name']])) as $evKey) {
                $dispatchesByEvent[$evKey][] = $dispatch;
            }
        }

        // Index translation calls by producer ID.
        /** @var array<int, list<array<string, mixed>>> $transByProducer */
        $transByProducer = [];
        foreach ($transCalls as $tCall) {
            $transByProducer[(int) $tCall['producer_id']][] = $tCall;
        }

        foreach ($matchedProducers as $producer) {
            $routeName = (string) $producer['route'];
            $routeInfo = $routesByName[$routeName];
            /** @var Site $routeSite */
            $routeSite = $routeInfo['site'];
            $routeSiteArr = $recordSite($routeSite);

            /** @var Site $prodSite */
            $prodSite = $producer['site'];
            $prodSiteArr = $recordSite($prodSite);

            $producerOwner = (string) $producer['owner'];
            $matchingSubs = $subscribersByOwner[$producerOwner] ?? [];

            foreach ($matchingSubs as $sub) {
                $eventName = (string) $sub['event'];
                $listenerFqcn = $sub['class'] . '::' . $sub['handler_method'];
                /** @var Site $regSite */
                $regSite = $sub['registration_site'];
                /** @var Site $handlerSite */
                $handlerSite = $sub['handler_site'];
                $regSiteArr = $recordSite($regSite);
                $handlerSiteArr = $recordSite($handlerSite);

                $observedMatch = $this->matchRuntimeObservation($observation, $eventName, $listenerFqcn);
                $isObserved = $observedMatch !== null;

                $matchingDispatches = $dispatchesByEvent[$eventName] ?? [];
                foreach ($matchingDispatches as $dispatch) {
                    /** @var Site $dispatchSite */
                    $dispatchSite = $dispatch['site'];
                    $dispatchSiteArr = $recordSite($dispatchSite);

                    // Static source registration edge: ALWAYS provenance='static_source', registration='source'.
                    $paths[] = [
                        'origin' => 'symfony:event_subscriber',
                        'edge' => 'dispatches_to_subscriber',
                        'provenance' => 'static_source',
                        'registration' => 'source',
                        'observed_execution' => $isObserved,
                        'event' => $eventName,
                        'listener' => $listenerFqcn,
                        'from' => $dispatchSiteArr,
                        'to' => $regSiteArr,
                        'handler' => $handlerSiteArr,
                    ];

                    // Runtime observation edge: emitted ONLY when request observation confirms execution.
                    if ($isObserved) {
                        $paths[] = [
                            'origin' => 'runtime:event_observation',
                            'edge' => 'observed_execution',
                            'provenance' => 'runtime_observation',
                            'observed_execution' => true,
                            'event' => $eventName,
                            'listener' => $listenerFqcn,
                            'request' => $observedMatch['request'],
                            'emails' => $observedMatch['emails'],
                            'from' => $dispatchSiteArr,
                            'to' => $handlerSiteArr,
                        ];

                        $findings[] = [
                            'code' => 'event.observed_execution',
                            'kind' => 'event.observed_execution',
                            'severity' => 'info',
                            'provenance' => 'runtime_observation',
                            'observed_execution' => true,
                            'event' => $eventName,
                            'listener' => $listenerFqcn,
                            'request' => $observedMatch['request'],
                            'emails' => $observedMatch['emails'],
                            'message' => sprintf(
                                'Request observation confirmed listener %s executed for %s.',
                                $listenerFqcn,
                                $eventName,
                            ),
                        ];
                    }
                }

                // Subscriber handler -> URL + fragment construction.
                $paths[] = [
                    'origin' => 'symfony:url_fragment',
                    'edge' => 'constructs_url_fragment',
                    'provenance' => 'static_source',
                    'registration' => 'source',
                    'route' => $routeName,
                    'fragment' => [
                        'prefix' => $producer['prefix'],
                        'id_expression' => $producer['id_expression'],
                        'raw_expression' => $producer['raw_expression'],
                    ],
                    'from' => $handlerSiteArr,
                    'to' => $prodSiteArr,
                ];
            }

            // URL + fragment -> Translation call -> XLIFF translation unit.
            $linkedTrans = $transByProducer[(int) $producer['id']] ?? [];
            foreach ($linkedTrans as $tCall) {
                /** @var Site $transCallSite */
                $transCallSite = $tCall['site'];
                $transCallSiteArr = $recordSite($transCallSite);

                $transKey = (string) $tCall['key'];
                $transDomain = (string) $tCall['domain'];
                $placeholder = (string) $tCall['placeholder'];
                $preferredLocale = is_string($tCall['locale']) ? $tCall['locale'] : $defaultLocale;

                $matchingUnits = $this->findMatchingTranslationUnits(
                    $index->translationUnits,
                    $transKey,
                    $transDomain,
                );

                if ($matchingUnits === []) {
                    $uncertainty[] = 'translation.key_missing';
                    $missingEdges[] = 'translation:key_missing:' . $transKey;
                    $findings[] = [
                        'code' => 'translation.key_missing',
                        'kind' => 'translation.key_missing',
                        'severity' => 'warning',
                        'provenance' => 'static_source',
                        'file' => $transCallSite->file,
                        'line' => $transCallSite->line,
                        'site' => $transCallSiteArr,
                        'details' => [
                            'key' => $transKey,
                            'domain' => $transDomain,
                            'placeholder' => $placeholder,
                        ],
                        'message' => sprintf(
                            'Translation key "%s" (domain "%s") was not found in indexed XLIFF catalogues.',
                            $transKey,
                            $transDomain,
                        ),
                    ];
                    continue;
                }

                $primaryUnit = $this->selectPrimaryTranslationUnit($matchingUnits, $preferredLocale);
                $xliffLine = $primaryUnit->targetLine ?? $primaryUnit->unitLine;
                $xliffBytes = $primaryUnit->targetBytes ?? $primaryUnit->unitBytes;
                $xliffSite = new Site(
                    owner: $primaryUnit->file . '#' . $primaryUnit->key,
                    file: $primaryUnit->file,
                    rule: 'xliff:trans_unit',
                    line: $xliffLine,
                    bytes: $xliffBytes,
                    ordinal: 0,
                );
                $xliffSiteArr = $recordSite($xliffSite);

                $paths[] = [
                    'origin' => 'xliff:translation_link',
                    'edge' => 'interpolates_translation_link',
                    'provenance' => 'static_source',
                    'translation_key' => $transKey,
                    'domain' => $transDomain,
                    'locale' => $primaryUnit->locale,
                    'placeholder' => $placeholder,
                    'placeholder_present' => $primaryUnit->hasPlaceholder($placeholder),
                    'from' => $transCallSiteArr,
                    'to' => $xliffSiteArr,
                ];

                // Check all locale catalogues for missing placeholder in target text.
                foreach ($matchingUnits as $unit) {
                    if ($unit->target !== null && !$unit->hasPlaceholder($placeholder)) {
                        $unitLine = $unit->targetLine ?? $unit->unitLine;
                        $unitBytes = $unit->targetBytes ?? $unit->unitBytes;
                        $missingUnitSite = new Site(
                            owner: $unit->file . '#' . $unit->key,
                            file: $unit->file,
                            rule: 'xliff:trans_unit',
                            line: $unitLine,
                            bytes: $unitBytes,
                            ordinal: 0,
                        );
                        $findings[] = [
                            'code' => 'translation.placeholder_missing',
                            'kind' => 'translation.placeholder_missing',
                            'severity' => 'error',
                            'provenance' => 'static_source',
                            'file' => $missingUnitSite->file,
                            'line' => $missingUnitSite->line,
                            'site' => $missingUnitSite->toArray(),
                            'details' => [
                                'key' => $transKey,
                                'domain' => $transDomain,
                                'locale' => $unit->locale,
                                'placeholder' => $placeholder,
                                'file' => $missingUnitSite->file,
                                'line' => $missingUnitSite->line,
                            ],
                            'message' => sprintf(
                                'Translation "%s" in %s (locale "%s") is missing expected link placeholder "{%s}".',
                                $transKey,
                                $unit->file,
                                (string) ($unit->locale ?? 'unknown'),
                                $placeholder,
                            ),
                        ];
                    }
                }
            }

            // URL + fragment -> Controller Route -> Twig Anchor.
            $paths[] = [
                'origin' => 'symfony:route',
                'edge' => 'targets_route',
                'provenance' => 'static_source',
                'route' => $routeName,
                'from' => $prodSiteArr,
                'to' => $routeSiteArr,
            ];

            $paths[] = [
                'origin' => 'twig:fragment_anchor',
                'edge' => 'renders_fragment_anchor',
                'provenance' => 'static_source',
                'route' => $routeName,
                'template' => $templatePath,
                'fragment' => [
                    'prefix' => $anchor['prefix'],
                    'id_expression' => $anchor['id_expression'],
                    'attribute' => $anchor['attribute'],
                ],
                'from' => $routeSiteArr,
                'to' => $anchorSiteArr,
            ];

            // Compare producer prefix vs Twig anchor destination prefix.
            $prodPrefix = (string) $producer['prefix'];
            $destPrefix = (string) $anchor['prefix'];

            $producerEndpoint = [
                'file' => $prodSite->file,
                'line' => $prodSite->line,
                'bytes' => $prodSite->bytes,
                'owner' => $prodSite->owner,
                'rule' => $prodSite->rule,
                'prefix' => $prodPrefix,
                'id_expression' => $producer['id_expression'],
                'route' => $routeName,
            ];
            $destinationEndpoint = [
                'file' => $anchorSite->file,
                'line' => $anchorSite->line,
                'bytes' => $anchorSite->bytes,
                'owner' => $anchorSite->owner,
                'rule' => $anchorSite->rule,
                'prefix' => $destPrefix,
                'id_expression' => $anchor['id_expression'],
                'attribute' => $anchor['attribute'],
            ];

            if ($prodPrefix !== $destPrefix) {
                $findings[] = [
                    'code' => 'fragment.mismatch',
                    'kind' => 'fragment.mismatch',
                    'severity' => 'error',
                    'provenance' => 'static_source',
                    'message' => sprintf(
                        'Incompatible URL fragment prefix on route "%s": producer constructs "%s" + %s at %s:%d while destination anchor defines "%s" + %s at %s:%d.',
                        $routeName,
                        $prodPrefix,
                        (string) $producer['id_expression'],
                        $prodSite->file,
                        $prodSite->line,
                        $destPrefix,
                        (string) $anchor['id_expression'],
                        $anchorSite->file,
                        $anchorSite->line,
                    ),
                    'producer' => $producerEndpoint,
                    'destination' => $destinationEndpoint,
                    'details' => [
                        'route' => $routeName,
                        'producer' => $producerEndpoint,
                        'destination' => $destinationEndpoint,
                    ],
                ];
            } else {
                $findings[] = [
                    'code' => 'fragment.matched',
                    'kind' => 'fragment.matched',
                    'severity' => 'info',
                    'provenance' => 'static_source',
                    'message' => sprintf(
                        'Fragment prefix "%s" with %s matches across route "%s" producer and template anchor.',
                        $prodPrefix,
                        (string) $anchor['id_expression'],
                        $routeName,
                    ),
                    'producer' => $producerEndpoint,
                    'destination' => $destinationEndpoint,
                    'details' => [
                        'route' => $routeName,
                        'producer' => $producerEndpoint,
                        'destination' => $destinationEndpoint,
                    ],
                ];
            }
        }

        $uncertainty = array_values(array_unique($uncertainty));
        sort($uncertainty, SORT_STRING);
        $missingEdges = array_values(array_unique($missingEdges));
        sort($missingEdges, SORT_STRING);

        return [
            'start' => $start,
            'paths' => $paths,
            'changed_bindings' => [],
            'affected_sites' => array_values($affectedMap),
            'findings' => $findings,
            'uncertainty' => $uncertainty,
            'missing_edges' => $missingEdges,
            'truncated' => false,
        ];
    }

    // =========================================================================
    // Flow B: Live Component Search / Repository Term-Length Chain
    // =========================================================================

    /**
     * @param array<string, mixed> $templateInfo
     * @param array<string, mixed> $dataModel
     * @return array{
     *     start: array<string, mixed>,
     *     paths: list<array<string, mixed>>,
     *     changed_bindings: list<array<string, mixed>>,
     *     affected_sites: list<array<string, mixed>>,
     *     findings: list<array<string, mixed>>,
     *     uncertainty: list<string>,
     *     missing_edges: list<string>,
     *     truncated: bool
     * }
     */
    private function explainLiveComponentSearchFlow(
        SourceIndex $index,
        string $templatePath,
        array $templateInfo,
        array $dataModel,
    ): array {
        $twigSite = new Site(
            owner: $templatePath,
            file: $templatePath,
            rule: 'twig:live_model',
            line: (int) $dataModel['line'],
            bytes: $dataModel['bytes'],
            ordinal: 0,
        );
        $propName = (string) $dataModel['property'];

        $start = [
            'type' => 'site',
            'kind' => 'live_component_model',
            'site' => $twigSite->toArray(),
            'property' => $propName,
            'modifiers' => $dataModel['modifiers'],
        ];

        $components = $this->extractLiveComponents($index->snapshotInput, $index->parsedPhpFiles);
        $component = null;
        foreach ($components as $candidate) {
            if ($candidate['template_path'] === $templatePath) {
                $component = $candidate;
                break;
            }
        }

        /** @var array<string, array<string, mixed>> $affectedMap */
        $affectedMap = [];
        $recordSite = static function (Site $site) use (&$affectedMap): array {
            $arr = $site->toArray();
            $affectedMap[$site->dedupKey()] = $arr;

            return $arr;
        };
        $twigSiteArr = $recordSite($twigSite);

        if ($component === null) {
            return [
                'start' => $start,
                'paths' => [],
                'changed_bindings' => [],
                'affected_sites' => array_values($affectedMap),
                'findings' => [],
                'uncertainty' => ['live_component.unmatched'],
                'missing_edges' => ['live_component:unmatched:' . $templatePath],
                'truncated' => false,
            ];
        }

        $start['component'] = $component['class'];
        $start['component_short'] = $component['short_name'];

        $liveProp = $component['live_props'][$propName] ?? null;
        if ($liveProp === null) {
            return [
                'start' => $start,
                'paths' => [],
                'changed_bindings' => [],
                'affected_sites' => array_values($affectedMap),
                'findings' => [],
                'uncertainty' => ['live_prop.missing'],
                'missing_edges' => ['live_prop:missing:' . $propName],
                'truncated' => false,
            ];
        }

        /** @var Site $livePropSite */
        $livePropSite = $liveProp['site'];
        $livePropSiteArr = $recordSite($livePropSite);

        /** @var list<array<string, mixed>> $paths */
        $paths = [];
        /** @var list<array<string, mixed>> $findings */
        $findings = [];
        /** @var list<string> $uncertainty */
        $uncertainty = [];
        /** @var list<string> $missingEdges */
        $missingEdges = [];

        $paths[] = [
            'origin' => 'symfony:live_prop',
            'edge' => 'binds_live_prop',
            'provenance' => 'static_source',
            'component' => $component['class'],
            'component_short' => $component['short_name'],
            'property' => $liveProp['name'],
            'writable' => $liveProp['writable'],
            'type' => $liveProp['type'],
            'from' => $twigSiteArr,
            'to' => $livePropSiteArr,
        ];

        // Select getters on this LiveComponent that pass $this-><propName> to an injected dependency.
        /** @var list<string> $twigThisMembers */
        $twigThisMembers = array_map(
            static fn (array $m): string => strtolower((string) $m['member']),
            $templateInfo['this_members'],
        );

        $matchingGetters = [];
        foreach ($component['getters'] as $getter) {
            if ($getter['live_prop'] !== $propName) {
                continue;
            }
            $matchingGetters[] = $getter;
        }

        // Prioritize getters referenced via Twig this.<member> / computed.<member>.
        usort($matchingGetters, function (array $a, array $b) use ($twigThisMembers): int {
            $aRef = $this->getterMatchesTwigMembers((string) $a['method'], $twigThisMembers) ? 0 : 1;
            $bRef = $this->getterMatchesTwigMembers((string) $b['method'], $twigThisMembers) ? 0 : 1;
            if ($aRef !== $bRef) {
                return $aRef <=> $bRef;
            }

            return strcmp((string) $a['method'], (string) $b['method']);
        });

        $classesByFqcn = $this->indexClassesByFqcn($index->parsedPhpFiles);

        foreach ($matchingGetters as $getter) {
            /** @var Site $getterSite */
            $getterSite = $getter['site'];
            $getterSiteArr = $recordSite($getterSite);

            $paths[] = [
                'origin' => 'symfony:live_component_getter',
                'edge' => 'reads_live_prop',
                'provenance' => 'static_source',
                'component' => $component['class'],
                'component_short' => $component['short_name'],
                'property' => $liveProp['name'],
                'getter' => $getter['method'],
                'dependency' => $getter['dependency_class'],
                'dependency_method' => $getter['dependency_method'],
                'from' => $livePropSiteArr,
                'to' => $getterSiteArr,
            ];

            $filters = $this->findRepositoryTermLengthFilters(
                classesByFqcn: $classesByFqcn,
                repoFqcn: (string) $getter['dependency_class'],
                entryMethodName: (string) $getter['dependency_method'],
            );

            foreach ($filters as $filter) {
                /** @var Site $filterSite */
                $filterSite = $filter['site'];
                $filterSiteArr = $recordSite($filterSite);

                $paths[] = [
                    'origin' => 'php:term_length_filter',
                    'edge' => 'filters_search_terms',
                    'provenance' => 'static_source',
                    'component' => $component['class'],
                    'component_short' => $component['short_name'],
                    'property' => $liveProp['name'],
                    'getter' => $getter['method'],
                    'repository' => $filter['class'],
                    'entry_method' => $filter['entry_method'],
                    'method' => $filter['method'],
                    'inclusive_min' => $filter['inclusive_min'],
                    'operator' => $filter['operator'],
                    'literal_bound' => $filter['literal_bound'],
                    'predicate' => $filter['predicate'],
                    'from' => $getterSiteArr,
                    'to' => $filterSiteArr,
                ];

                $findings[] = [
                    'code' => 'search.min_term_length',
                    'kind' => 'search.min_term_length',
                    'severity' => 'info',
                    'provenance' => 'static_source',
                    'file' => $filterSite->file,
                    'line' => $filterSite->line,
                    'site' => $filterSiteArr,
                    'message' => sprintf(
                        'LiveComponent %s ($%s via %s()) filters search terms in %s::%s() with inclusive minimum length %d (%s).',
                        $component['short_name'],
                        $liveProp['name'],
                        $getter['method'],
                        $filter['class'],
                        $filter['method'],
                        $filter['inclusive_min'],
                        $filter['predicate'],
                    ),
                    'details' => [
                        'inclusive_min' => $filter['inclusive_min'],
                        'literal_bound' => $filter['literal_bound'],
                        'operator' => $filter['operator'],
                        'predicate' => $filter['predicate'],
                        'component' => $component['short_name'],
                        'component_fqcn' => $component['class'],
                        'property' => $liveProp['name'],
                        'writable' => $liveProp['writable'],
                        'getter' => $getter['method'],
                        'repository' => $filter['class'],
                        'entry_method' => $filter['entry_method'],
                        'method' => $filter['method'],
                        'file' => $filterSite->file,
                        'line' => $filterSite->line,
                        'bytes' => $filterSite->bytes,
                        'site' => $filterSiteArr,
                    ],
                ];
            }
        }

        return [
            'start' => $start,
            'paths' => $paths,
            'changed_bindings' => [],
            'affected_sites' => array_values($affectedMap),
            'findings' => $findings,
            'uncertainty' => $uncertainty,
            'missing_edges' => $missingEdges,
            'truncated' => false,
        ];
    }

    // =========================================================================
    // Twig Template Extraction (Twig Lexer + DOMDocument — ZERO regex!)
    // =========================================================================

    /**
     * @return array{
     *     anchors: list<array<string, mixed>>,
     *     data_models: list<array<string, mixed>>,
     *     this_members: list<array{member: string, line: int}>,
     *     includes: list<string>
     * }
     */
    private function analyzeTwigTemplate(\Twig\Environment $env, SnapshotFile $file): array
    {
        $rawContent = $file->content;
        $normMap = $this->normalizeNewlinesWithMap($rawContent);
        $norm = $normMap['norm'];
        $normToRaw = $normMap['map'];

        try {
            $stream = $env->tokenize(new \Twig\Source($norm, $file->relativePath));
        } catch (\Twig\Error\SyntaxError) {
            return [
                'anchors' => [],
                'data_models' => [],
                'this_members' => [],
                'includes' => [],
            ];
        }

        /** @var list<\Twig\Token> $tokens */
        $tokens = [];
        while (!$stream->isEOF()) {
            $tokens[] = $stream->next();
        }

        $lineStarts = $this->computeLineStarts($norm);
        $normLen = strlen($norm);
        $cursor = 0;

        /** @var list<array<string, mixed>> $segments */
        $segments = [];
        /** @var array<int, array<string, mixed>> $exprMap */
        $exprMap = [];
        /** @var list<array{var: string, iterable: string}> $loopStack */
        $loopStack = [];
        /** @var list<array{member: string, line: int}> $thisMembers */
        $thisMembers = [];
        /** @var list<string> $includes */
        $includes = [];

        $htmlBuffer = '';
        $exprCounter = 0;
        $tokCount = count($tokens);

        for ($i = 0; $i < $tokCount; ++$i) {
            $tok = $tokens[$i];

            if ($tok->test(\Twig\Token::TEXT_TYPE)) {
                $textVal = (string) $tok->getValue();
                $tokLine = max(1, $tok->getLine());
                $searchFrom = max($cursor, $lineStarts[$tokLine] ?? 0);
                if ($textVal === '') {
                    $start = $cursor;
                    $end = $cursor;
                } else {
                    $pos = strpos($norm, $textVal, $searchFrom);
                    if ($pos === false) {
                        $pos = strpos($norm, $textVal, $cursor);
                    }
                    if ($pos === false) {
                        $start = $searchFrom;
                        $end = min($normLen, $start + strlen($textVal));
                    } else {
                        $start = $pos;
                        $end = $pos + strlen($textVal);
                        $cursor = $end;
                    }
                }

                $segments[] = [
                    'kind' => 'text',
                    'text' => $textVal,
                    'normStart' => $start,
                    'normEnd' => $end,
                    'line' => $tokLine,
                ];
                $htmlBuffer .= $textVal;
                continue;
            }

            if ($tok->test(\Twig\Token::VAR_START_TYPE)) {
                $varLine = max(1, $tok->getLine());
                $openSearch = max($cursor, $lineStarts[$varLine] ?? 0);
                $openPos = $this->findTwigDelimiter($norm, $openSearch, '{{');
                if ($openPos === null) {
                    $openPos = $openSearch;
                }

                /** @var list<\Twig\Token> $inner */
                $inner = [];
                $endTok = $tok;
                ++$i;
                while ($i < $tokCount) {
                    $nt = $tokens[$i];
                    if ($nt->test(\Twig\Token::VAR_END_TYPE)) {
                        $endTok = $nt;
                        break;
                    }
                    $inner[] = $nt;
                    ++$i;
                }

                $endLine = max($varLine, $endTok->getLine());
                $closeSearch = max($openPos + 2, $lineStarts[$endLine] ?? ($openPos + 2));
                $closePos = $this->findTwigDelimiter($norm, $closeSearch, '}}');
                $varEnd = $closePos !== null ? ($closePos + 2) : min($normLen, $openPos + 2);
                $cursor = max($cursor, $varEnd);

                $this->collectThisMembersFromTokens($inner, $thisMembers);
                $this->collectIncludesFromTokens($inner, false, $includes);

                $exprIdx = $exprCounter++;
                $exprMap[$exprIdx] = [
                    'tokens' => $inner,
                    'normStart' => $openPos,
                    'normEnd' => $varEnd,
                    'line' => $varLine,
                    'loops' => $loopStack,
                ];
                $segments[] = [
                    'kind' => 'var',
                    'exprIdx' => $exprIdx,
                    'normStart' => $openPos,
                    'normEnd' => $varEnd,
                    'line' => $varLine,
                ];
                $htmlBuffer .= self::EXPR_PLACEHOLDER_PREFIX . $exprIdx . self::EXPR_PLACEHOLDER_SUFFIX;
                continue;
            }

            if ($tok->test(\Twig\Token::BLOCK_START_TYPE)) {
                $blockLine = max(1, $tok->getLine());
                $openSearch = max($cursor, $lineStarts[$blockLine] ?? 0);
                $openPos = $this->findTwigDelimiter($norm, $openSearch, '{%');
                if ($openPos === null) {
                    $openPos = $openSearch;
                }

                /** @var list<\Twig\Token> $inner */
                $inner = [];
                $endTok = $tok;
                ++$i;
                while ($i < $tokCount) {
                    $nt = $tokens[$i];
                    if ($nt->test(\Twig\Token::BLOCK_END_TYPE)) {
                        $endTok = $nt;
                        break;
                    }
                    $inner[] = $nt;
                    ++$i;
                }

                $endLine = max($blockLine, $endTok->getLine());
                $closeSearch = max($openPos + 2, $lineStarts[$endLine] ?? ($openPos + 2));
                $closePos = $this->findTwigDelimiter($norm, $closeSearch, '%}');
                $blockEnd = $closePos !== null ? ($closePos + 2) : min($normLen, $openPos + 2);
                $cursor = max($cursor, $blockEnd);

                $this->updateLoopStackFromBlock($inner, $loopStack);
                $this->collectThisMembersFromTokens($inner, $thisMembers);
                $this->collectIncludesFromTokens($inner, true, $includes);

                $segments[] = [
                    'kind' => 'block',
                    'line' => $blockLine,
                ];
                $htmlBuffer .= ' ';
            }
        }

        // Parse HTML attributes using both our exact-offset Twig segment state machine
        // and PHP's DOMDocument + DOMXPath (zero regex!).
        $scannedAttrs = $this->scanHtmlAttributesFromSegments($segments, $norm, $normToRaw);
        $domAttrs = $this->extractDomAttributes($htmlBuffer);

        /** @var list<array<string, mixed>> $anchors */
        $anchors = [];
        /** @var list<array<string, mixed>> $dataModels */
        $dataModels = [];

        /** @var array<int, true> $usedScanned */
        $usedScanned = [];

        foreach ($domAttrs as $domAttr) {
            $tag = $domAttr['tag'];
            $attrName = $domAttr['attr'];
            $attrVal = $domAttr['value'];

            $matchedSpan = $this->matchDomAttrToScannedSpan($domAttr, $scannedAttrs, $usedScanned);
            if ($matchedSpan === null) {
                continue;
            }

            if ($attrName === 'data-model') {
                $parsedModel = $this->parseDataModelValue($attrVal);
                if ($parsedModel !== null) {
                    $dataModels[] = [
                        'tag' => $tag,
                        'raw' => $attrVal,
                        'property' => $parsedModel['property'],
                        'modifiers' => $parsedModel['modifiers'],
                        'line' => $matchedSpan['line'],
                        'bytes' => $matchedSpan['bytes'],
                    ];
                }
                continue;
            }

            if (($attrName === 'name' && $tag === 'a') || $attrName === 'id') {
                if (!str_contains($attrVal, self::EXPR_PLACEHOLDER_PREFIX)) {
                    continue;
                }
                $parsedAnchor = $this->parseAnchorValue($tag, $attrName, $attrVal, $exprMap, $matchedSpan);
                if ($parsedAnchor !== null) {
                    $anchors[] = $parsedAnchor;
                }
            }
        }

        return [
            'anchors' => $anchors,
            'data_models' => $dataModels,
            'this_members' => $thisMembers,
            'includes' => array_values(array_unique($includes)),
        ];
    }

    /**
     * Parses HTML DOM with DOMDocument + DOMXPath (LIBXML_NONET) to extract
     * <a name>, <* id>, and <* data-model> elements in document order.
     *
     * @return list<array{tag: string, attr: string, value: string}>
     */
    private function extractDomAttributes(string $htmlBuffer): array
    {
        if (trim($htmlBuffer) === '' || !class_exists(DOMDocument::class) || !class_exists(DOMXPath::class)) {
            return [];
        }

        $prevErrors = libxml_use_internal_errors(true);
        libxml_clear_errors();
        $dom = new DOMDocument();
        $loaded = false;
        try {
            $loaded = $dom->loadHTML(
                '<?xml encoding="utf-8" ?>' . $htmlBuffer,
                LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING,
            );
            libxml_clear_errors();
        } finally {
            libxml_use_internal_errors($prevErrors);
        }

        if (!$loaded) {
            return [];
        }

        $xpath = new DOMXPath($dom);
        $nodes = $xpath->query('//a[@name] | //*[@id] | //*[@data-model]');
        if ($nodes === false) {
            return [];
        }

        /** @var list<array{tag: string, attr: string, value: string}> $results */
        $results = [];
        foreach ($nodes as $node) {
            if (!$node instanceof DOMElement) {
                continue;
            }
            $tag = strtolower($node->tagName);
            if ($tag === 'a' && $node->hasAttribute('name')) {
                $results[] = [
                    'tag' => $tag,
                    'attr' => 'name',
                    'value' => $node->getAttribute('name'),
                ];
            }
            if ($node->hasAttribute('id')) {
                $results[] = [
                    'tag' => $tag,
                    'attr' => 'id',
                    'value' => $node->getAttribute('id'),
                ];
            }
            if ($node->hasAttribute('data-model')) {
                $results[] = [
                    'tag' => $tag,
                    'attr' => 'data-model',
                    'value' => $node->getAttribute('data-model'),
                ];
            }
        }

        return $results;
    }

    /**
     * Exact character-level HTML tag/attribute scanner over the Twig token segments
     * to obtain exact 1-based line numbers and raw byte spans for every attribute.
     *
     * @param list<array<string, mixed>> $segments
     * @param array<int, int>|null $normToRaw
     * @return list<array{tag: string, attr: string, value: string, line: int, bytes: array{0: int, 1: int}}>
     */
    private function scanHtmlAttributesFromSegments(array $segments, string $norm, ?array $normToRaw): array
    {
        /** @var list<array{tag: string, attr: string, value: string, line: int, bytes: array{0: int, 1: int}}> $attrs */
        $attrs = [];

        // State machine over HTML tags in Text/Var segments.
        $state = 'outside';
        $currentTag = '';
        $attrName = '';
        $attrStart = 0;
        $attrValue = '';
        $attrEnd = 0;
        $quoteChar = '';

        $flushAttr = static function () use (&$attrs, &$currentTag, &$attrName, &$attrStart, &$attrValue, &$attrEnd, $norm, $normToRaw): void {
            $nameLower = strtolower($attrName);
            if ($nameLower === 'name' || $nameLower === 'id' || $nameLower === 'data-model') {
                $line = substr_count(substr($norm, 0, $attrStart), "\n") + 1;
                $rawStart = $normToRaw !== null ? ($normToRaw[$attrStart] ?? $attrStart) : $attrStart;
                $rawEnd = $normToRaw !== null ? ($normToRaw[$attrEnd] ?? $attrEnd) : $attrEnd;
                if ($rawEnd > $rawStart) {
                    $attrs[] = [
                        'tag' => strtolower($currentTag),
                        'attr' => $nameLower,
                        'value' => $attrValue,
                        'line' => $line,
                        'bytes' => [$rawStart, $rawEnd],
                    ];
                }
            }
            $attrName = '';
            $attrValue = '';
            $attrStart = 0;
            $attrEnd = 0;
        };

        foreach ($segments as $seg) {
            $kind = (string) $seg['kind'];

            if ($kind === 'block') {
                // Treat Twig block tags inside HTML tags as attribute whitespace separators.
                if ($state === 'in_attr_name') {
                    $state = 'after_attr_name';
                } elseif ($state === 'in_unquoted_value') {
                    $flushAttr();
                    $state = 'in_tag_attrs';
                }
                continue;
            }

            if ($kind === 'var') {
                $placeholder = self::EXPR_PLACEHOLDER_PREFIX . (int) $seg['exprIdx'] . self::EXPR_PLACEHOLDER_SUFFIX;
                if ($state === 'in_quoted_value' || $state === 'in_unquoted_value') {
                    $attrValue .= $placeholder;
                    $attrEnd = (int) $seg['normEnd'];
                } elseif ($state === 'before_attr_value') {
                    $attrValue = $placeholder;
                    $attrEnd = (int) $seg['normEnd'];
                    $state = 'in_unquoted_value';
                }
                continue;
            }

            // Text segment
            $text = (string) $seg['text'];
            $baseOffset = (int) $seg['normStart'];
            $len = strlen($text);

            for ($i = 0; $i < $len; ++$i) {
                $ch = $text[$i];
                $pos = $baseOffset + $i;

                if ($state === 'outside') {
                    if ($ch === '<') {
                        if (substr($text, $i, 4) === '<!--') {
                            $state = 'in_comment';
                            $i += 3;
                            continue;
                        }
                        if ($i + 1 < $len && (ctype_alpha($text[$i + 1]))) {
                            $currentTag = '';
                            $state = 'in_tag_name';
                        }
                    }
                    continue;
                }

                if ($state === 'in_comment') {
                    if ($ch === '-' && substr($text, $i, 3) === '-->') {
                        $state = 'outside';
                        $i += 2;
                    }
                    continue;
                }

                if ($state === 'in_tag_name') {
                    if (ctype_alnum($ch) || $ch === '-' || $ch === ':' || $ch === '_') {
                        $currentTag .= $ch;
                    } elseif ($ch === '>') {
                        $state = 'outside';
                    } elseif ($ch === ' ' || $ch === "\t" || $ch === "\n" || $ch === "\r" || $ch === '/') {
                        $state = 'in_tag_attrs';
                    } else {
                        $state = 'outside';
                    }
                    continue;
                }

                if ($state === 'in_tag_attrs') {
                    if ($ch === '>') {
                        $state = 'outside';
                    } elseif ($ch === ' ' || $ch === "\t" || $ch === "\n" || $ch === "\r" || $ch === '/') {
                        continue;
                    } elseif (ctype_alpha($ch) || $ch === '_' || $ch === ':' || $ch === '@' || $ch === '-') {
                        $attrName = $ch;
                        $attrStart = $pos;
                        $attrEnd = $pos + 1;
                        $attrValue = '';
                        $state = 'in_attr_name';
                    }
                    continue;
                }

                if ($state === 'in_attr_name') {
                    if (ctype_alnum($ch) || $ch === '-' || $ch === '_' || $ch === ':' || $ch === '.') {
                        $attrName .= $ch;
                        $attrEnd = $pos + 1;
                    } elseif ($ch === '=') {
                        $state = 'before_attr_value';
                    } elseif ($ch === '>') {
                        $flushAttr();
                        $state = 'outside';
                    } elseif ($ch === ' ' || $ch === "\t" || $ch === "\n" || $ch === "\r") {
                        $state = 'after_attr_name';
                    } else {
                        $flushAttr();
                        $state = 'in_tag_attrs';
                    }
                    continue;
                }

                if ($state === 'after_attr_name') {
                    if ($ch === '=') {
                        $state = 'before_attr_value';
                    } elseif ($ch === ' ' || $ch === "\t" || $ch === "\n" || $ch === "\r") {
                        continue;
                    } elseif ($ch === '>') {
                        $flushAttr();
                        $state = 'outside';
                    } else {
                        $flushAttr();
                        if (ctype_alpha($ch) || $ch === '_' || $ch === ':' || $ch === '@' || $ch === '-') {
                            $attrName = $ch;
                            $attrStart = $pos;
                            $attrEnd = $pos + 1;
                            $attrValue = '';
                            $state = 'in_attr_name';
                        } else {
                            $state = 'in_tag_attrs';
                        }
                    }
                    continue;
                }

                if ($state === 'before_attr_value') {
                    if ($ch === ' ' || $ch === "\t" || $ch === "\n" || $ch === "\r") {
                        continue;
                    }
                    if ($ch === '"' || $ch === '\'') {
                        $quoteChar = $ch;
                        $attrValue = '';
                        $state = 'in_quoted_value';
                    } elseif ($ch === '>') {
                        $flushAttr();
                        $state = 'outside';
                    } else {
                        $attrValue = $ch;
                        $attrEnd = $pos + 1;
                        $state = 'in_unquoted_value';
                    }
                    continue;
                }

                if ($state === 'in_quoted_value') {
                    if ($ch === $quoteChar) {
                        $attrEnd = $pos + 1;
                        $flushAttr();
                        $state = 'in_tag_attrs';
                    } else {
                        $attrValue .= $ch;
                    }
                    continue;
                }

                if ($state === 'in_unquoted_value') {
                    if ($ch === ' ' || $ch === "\t" || $ch === "\n" || $ch === "\r") {
                        $flushAttr();
                        $state = 'in_tag_attrs';
                    } elseif ($ch === '>') {
                        $flushAttr();
                        $state = 'outside';
                    } else {
                        $attrValue .= $ch;
                        $attrEnd = $pos + 1;
                    }
                }
            }
        }

        return $attrs;
    }

    /**
     * @param array{tag: string, attr: string, value: string} $domAttr
     * @param list<array{tag: string, attr: string, value: string, line: int, bytes: array{0: int, 1: int}}> $scannedAttrs
     * @param array<int, true> $usedScanned
     * @return array{tag: string, attr: string, value: string, line: int, bytes: array{0: int, 1: int}}|null
     */
    private function matchDomAttrToScannedSpan(array $domAttr, array $scannedAttrs, array &$usedScanned): ?array
    {
        foreach ($scannedAttrs as $idx => $cand) {
            if (isset($usedScanned[$idx])) {
                continue;
            }
            if ($cand['tag'] === $domAttr['tag']
                && $cand['attr'] === $domAttr['attr']
                && $cand['value'] === $domAttr['value']
            ) {
                $usedScanned[$idx] = true;

                return $cand;
            }
        }

        // Fallback ignoring HTML entity differences if exact value didn't match.
        foreach ($scannedAttrs as $idx => $cand) {
            if (isset($usedScanned[$idx])) {
                continue;
            }
            if ($cand['tag'] === $domAttr['tag']
                && $cand['attr'] === $domAttr['attr']
                && html_entity_decode($cand['value'], ENT_QUOTES | ENT_HTML5, 'UTF-8') === $domAttr['value']
            ) {
                $usedScanned[$idx] = true;

                return $cand;
            }
        }

        return null;
    }

    /**
     * Parses a parameterized Twig anchor attribute value such as:
     * - `prefix___SYM_TWIG_EXPR_0__` where expr 0 is `entity.id`
     * - `__SYM_TWIG_EXPR_0__` where expr 0 is `'prefix_' ~ entity.id`
     *
     * @param array<int, array<string, mixed>> $exprMap
     * @param array{tag: string, attr: string, value: string, line: int, bytes: array{0: int, 1: int}} $span
     * @return array<string, mixed>|null
     */
    private function parseAnchorValue(
        string $tag,
        string $attrName,
        string $attrValue,
        array $exprMap,
        array $span,
    ): ?array {
        $parts = $this->splitPlaceholderValue($attrValue);
        $exprParts = array_values(array_filter($parts, static fn (array $p): bool => $p['kind'] === 'expr'));

        if ($exprParts === []) {
            return null;
        }

        // Unsupported if multiple Twig interpolations or non-empty trailing static suffix.
        if (count($exprParts) !== 1) {
            return [
                'tag' => $tag,
                'attribute' => $attrName,
                'prefix' => null,
                'var' => null,
                'prop' => null,
                'id_expression' => null,
                'loop_iterable' => null,
                'supported' => false,
                'unsupported_reason' => 'fragment.dynamic',
                'line' => $span['line'],
                'bytes' => $span['bytes'],
            ];
        }

        $staticBefore = '';
        $staticAfter = '';
        $seenExpr = false;
        $exprIdx = (int) $exprParts[0]['exprIdx'];

        foreach ($parts as $part) {
            if ($part['kind'] === 'expr') {
                $seenExpr = true;
                continue;
            }
            if (!$seenExpr) {
                $staticBefore .= (string) $part['text'];
            } else {
                $staticAfter .= (string) $part['text'];
            }
        }

        $exprInfo = $exprMap[$exprIdx] ?? null;
        if ($exprInfo === null || $staticAfter !== '') {
            return [
                'tag' => $tag,
                'attribute' => $attrName,
                'prefix' => $staticBefore !== '' ? $staticBefore : null,
                'var' => null,
                'prop' => null,
                'id_expression' => null,
                'loop_iterable' => null,
                'supported' => false,
                'unsupported_reason' => 'fragment.dynamic',
                'line' => $span['line'],
                'bytes' => $span['bytes'],
            ];
        }

        /** @var list<\Twig\Token> $innerTokens */
        $innerTokens = $exprInfo['tokens'];
        $parsedExpr = $this->parseTwigFragmentExpression($innerTokens);

        if ($parsedExpr === null) {
            return [
                'tag' => $tag,
                'attribute' => $attrName,
                'prefix' => $staticBefore !== '' ? $staticBefore : null,
                'var' => null,
                'prop' => null,
                'id_expression' => null,
                'loop_iterable' => null,
                'supported' => false,
                'unsupported_reason' => 'fragment.dynamic',
                'line' => $span['line'],
                'bytes' => $span['bytes'],
            ];
        }

        $fullPrefix = $staticBefore . $parsedExpr['inline_prefix'];
        if ($fullPrefix === '') {
            return [
                'tag' => $tag,
                'attribute' => $attrName,
                'prefix' => null,
                'var' => $parsedExpr['var'],
                'prop' => $parsedExpr['prop'],
                'id_expression' => $parsedExpr['id_expression'],
                'loop_iterable' => null,
                'supported' => false,
                'unsupported_reason' => 'fragment.dynamic',
                'line' => $span['line'],
                'bytes' => $span['bytes'],
            ];
        }

        $loopIterable = null;
        /** @var list<array{var: string, iterable: string}> $loops */
        $loops = $exprInfo['loops'] ?? [];
        for ($k = count($loops) - 1; $k >= 0; --$k) {
            if ($loops[$k]['var'] === $parsedExpr['var']) {
                $loopIterable = $loops[$k]['iterable'];
                break;
            }
        }

        return [
            'tag' => $tag,
            'attribute' => $attrName,
            'prefix' => $fullPrefix,
            'var' => $parsedExpr['var'],
            'prop' => $parsedExpr['prop'],
            'id_expression' => $parsedExpr['id_expression'],
            'loop_iterable' => $loopIterable,
            'supported' => true,
            'unsupported_reason' => null,
            'line' => $span['line'],
            'bytes' => $span['bytes'],
        ];
    }

    /**
     * Parses Twig tokens inside {{ ... }} for either:
     * - `var.prop` / `var.getId()`
     * - `'prefix_' ~ var.prop` / `'prefix_' ~ var.getId()`
     *
     * @param list<\Twig\Token> $tokens
     * @return array{inline_prefix: string, var: string, prop: string, id_expression: string}|null
     */
    private function parseTwigFragmentExpression(array $tokens): ?array
    {
        $inlinePrefix = '';
        $slice = $tokens;

        if (count($slice) >= 3
            && $slice[0]->test(\Twig\Token::STRING_TYPE)
            && $slice[1]->test(\Twig\Token::OPERATOR_TYPE, '~')
        ) {
            $inlinePrefix = (string) $slice[0]->getValue();
            $slice = array_slice($slice, 2);
        }

        $count = count($slice);
        // `var.prop`
        if ($count === 3
            && $slice[0]->test(\Twig\Token::NAME_TYPE)
            && $this->isTwigPunctOrOp($slice[1], '.')
            && $slice[2]->test(\Twig\Token::NAME_TYPE)
        ) {
            $var = (string) $slice[0]->getValue();
            $prop = $this->normalizeGetterToProperty((string) $slice[2]->getValue());

            return [
                'inline_prefix' => $inlinePrefix,
                'var' => $var,
                'prop' => $prop,
                'id_expression' => $var . '.' . $prop,
            ];
        }

        // `var.getId()`
        if ($count === 5
            && $slice[0]->test(\Twig\Token::NAME_TYPE)
            && $this->isTwigPunctOrOp($slice[1], '.')
            && $slice[2]->test(\Twig\Token::NAME_TYPE)
            && $this->isTwigPunctOrOp($slice[3], '(')
            && $this->isTwigPunctOrOp($slice[4], ')')
        ) {
            $var = (string) $slice[0]->getValue();
            $prop = $this->normalizeGetterToProperty((string) $slice[2]->getValue());

            return [
                'inline_prefix' => $inlinePrefix,
                'var' => $var,
                'prop' => $prop,
                'id_expression' => $var . '.' . $prop,
            ];
        }

        return null;
    }

    /**
     * Parses Symfony UX LiveComponent `data-model` values such as:
     * - `query`
     * - `norender|query`
     * - `on(input)|debounce(200)|term`
     *
     * @return array{property: string, modifiers: list<string>}|null
     */
    private function parseDataModelValue(string $raw): ?array
    {
        if (str_contains($raw, self::EXPR_PLACEHOLDER_PREFIX)) {
            return null;
        }
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return null;
        }

        $segments = array_values(array_filter(
            array_map('trim', explode('|', $trimmed)),
            static fn (string $s): bool => $s !== '',
        ));
        if ($segments === []) {
            return null;
        }

        $property = (string) array_pop($segments);
        if ($property === '') {
            return null;
        }

        return [
            'property' => $property,
            'modifiers' => $segments,
        ];
    }

    /**
     * Splits a DOM attribute value around `__SYM_TWIG_EXPR_N__` markers without regex.
     *
     * @return list<array{kind: 'text', text: string}|array{kind: 'expr', exprIdx: int}>
     */
    private function splitPlaceholderValue(string $value): array
    {
        $parts = [];
        $cursor = 0;
        $len = strlen($value);
        $prefixLen = strlen(self::EXPR_PLACEHOLDER_PREFIX);
        $suffixLen = strlen(self::EXPR_PLACEHOLDER_SUFFIX);

        while ($cursor < $len) {
            $start = strpos($value, self::EXPR_PLACEHOLDER_PREFIX, $cursor);
            if ($start === false) {
                $parts[] = ['kind' => 'text', 'text' => substr($value, $cursor)];
                break;
            }
            if ($start > $cursor) {
                $parts[] = ['kind' => 'text', 'text' => substr($value, $cursor, $start - $cursor)];
            }
            $numStart = $start + $prefixLen;
            $end = strpos($value, self::EXPR_PLACEHOLDER_SUFFIX, $numStart);
            if ($end === false) {
                $parts[] = ['kind' => 'text', 'text' => substr($value, $start)];
                break;
            }
            $numStr = substr($value, $numStart, $end - $numStart);
            if ($numStr !== '' && ctype_digit($numStr)) {
                $parts[] = ['kind' => 'expr', 'exprIdx' => (int) $numStr];
                $cursor = $end + $suffixLen;
            } else {
                $parts[] = ['kind' => 'text', 'text' => substr($value, $start, $prefixLen)];
                $cursor = $numStart;
            }
        }

        return $parts;
    }

    /**
     * @param list<\Twig\Token> $inner
     * @param list<array{var: string, iterable: string}> $loopStack
     */
    private function updateLoopStackFromBlock(array $inner, array &$loopStack): void
    {
        if ($inner === []) {
            return;
        }
        if ($inner[0]->test(\Twig\Token::NAME_TYPE, 'endfor')) {
            array_pop($loopStack);

            return;
        }
        if (!$inner[0]->test(\Twig\Token::NAME_TYPE, 'for')) {
            return;
        }

        // Parse `for item in collection` or `for key, item in collection`.
        $inIdx = null;
        $count = count($inner);
        for ($i = 1; $i < $count; ++$i) {
            if ($inner[$i]->test(\Twig\Token::OPERATOR_TYPE, 'in') || $inner[$i]->test(\Twig\Token::NAME_TYPE, 'in')) {
                $inIdx = $i;
                break;
            }
        }
        if ($inIdx === null || $inIdx < 2 || $inIdx + 1 >= $count) {
            return;
        }

        $loopVar = null;
        for ($i = $inIdx - 1; $i >= 1; --$i) {
            if ($inner[$i]->test(\Twig\Token::NAME_TYPE)) {
                $loopVar = (string) $inner[$i]->getValue();
                break;
            }
        }
        if ($loopVar === null) {
            return;
        }

        $iterableParts = [];
        for ($i = $inIdx + 1; $i < $count; ++$i) {
            if ($inner[$i]->test(\Twig\Token::NAME_TYPE)) {
                $iterableParts[] = (string) $inner[$i]->getValue();
            } elseif ($this->isTwigPunctOrOp($inner[$i], '.')) {
                continue;
            } else {
                break;
            }
        }

        $loopStack[] = [
            'var' => $loopVar,
            'iterable' => implode('.', $iterableParts),
        ];
    }

    /**
     * @param list<\Twig\Token> $tokens
     * @param list<array{member: string, line: int}> $thisMembers
     */
    private function collectThisMembersFromTokens(array $tokens, array &$thisMembers): void
    {
        $count = count($tokens);
        for ($i = 0; $i + 2 < $count; ++$i) {
            if (($tokens[$i]->test(\Twig\Token::NAME_TYPE, 'this')
                    || $tokens[$i]->test(\Twig\Token::NAME_TYPE, 'computed'))
                && $this->isTwigPunctOrOp($tokens[$i + 1], '.')
                && $tokens[$i + 2]->test(\Twig\Token::NAME_TYPE)
            ) {
                $thisMembers[] = [
                    'member' => (string) $tokens[$i + 2]->getValue(),
                    'line' => max(1, $tokens[$i]->getLine()),
                ];
            }
        }
    }

    /**
     * @param list<\Twig\Token> $tokens
     * @param list<string> $includes
     */
    private function collectIncludesFromTokens(array $tokens, bool $isBlock, array &$includes): void
    {
        $count = count($tokens);
        if ($isBlock && $count >= 2 && $tokens[0]->test(\Twig\Token::NAME_TYPE, 'include') && $tokens[1]->test(\Twig\Token::STRING_TYPE)) {
            $includes[] = (string) $tokens[1]->getValue();

            return;
        }

        for ($i = 0; $i + 2 < $count; ++$i) {
            if ($tokens[$i]->test(\Twig\Token::NAME_TYPE, 'include')
                && $this->isTwigPunctOrOp($tokens[$i + 1], '(')
                && $tokens[$i + 2]->test(\Twig\Token::STRING_TYPE)
            ) {
                $includes[] = (string) $tokens[$i + 2]->getValue();
            }
        }
    }

    /**
     * @param list<array<string, mixed>> $models
     * @return array<string, mixed>|null
     */
    private function selectTwigDataModelAt(array $models, int $line, ?int $byte): ?array
    {
        return $this->selectItemAtLineOrByte($models, $line, $byte);
    }

    /**
     * @param list<array<string, mixed>> $anchors
     * @return array<string, mixed>|null
     */
    private function selectTwigAnchorAt(array $anchors, int $line, ?int $byte): ?array
    {
        return $this->selectItemAtLineOrByte($anchors, $line, $byte);
    }

    /**
     * @param list<array<string, mixed>> $items
     * @return array<string, mixed>|null
     */
    private function selectItemAtLineOrByte(array $items, int $line, ?int $byte): ?array
    {
        if ($byte !== null) {
            foreach ($items as $item) {
                $span = $item['bytes'] ?? null;
                if (is_array($span) && $byte >= $span[0] && $byte <= $span[1]) {
                    return $item;
                }
            }
        }

        foreach ($items as $item) {
            if ((int) ($item['line'] ?? 0) === $line) {
                return $item;
            }
        }

        return null;
    }

    // =========================================================================
    // PHP AST Extraction Helpers (Flow A: Routes, Events, Subscribers, URLs)
    // =========================================================================

    /**
     * Maps normalized workspace-relative template paths to the controller routes
     * that render them (including transitive Twig include() edges).
     *
     * @return array<string, list<array{route: string, site: Site, owner: string}>>
     */
    private function extractRouteTemplateBindings(SourceIndex $index, \Twig\Environment $twigEnv): array
    {
        /** @var array<string, list<array{route: string, site: Site, owner: string}>> $routesByOwner */
        $routesByOwner = [];
        foreach ($index->snapshotFacts->facts as $fact) {
            if ($fact->key->domain === SymfonyRouteExtractor::DOMAIN && $fact->role === FactRole::Definition) {
                $routesByOwner[$fact->site->owner][] = [
                    'route' => $fact->key->value,
                    'site' => $fact->site,
                    'owner' => $fact->site->owner,
                ];
            }
        }

        /** @var array<string, list<array{route: string, site: Site, owner: string}>> $byTemplate */
        $byTemplate = [];
        $finder = new NodeFinder();

        foreach ($index->parsedPhpFiles as $parsed) {
            if ($parsed->stmts === null || $parsed->file->isPackageDeclaration) {
                continue;
            }
            foreach ($this->findAllClasses($parsed->stmts) as $classNode) {
                $classFqcn = $this->classFqcn($classNode);
                if ($classFqcn === null) {
                    continue;
                }
                foreach ($classNode->getMethods() as $method) {
                    $owner = $classFqcn . '::' . $method->name->toString();
                    $ownerRoutes = $routesByOwner[$owner] ?? [];
                    if ($ownerRoutes === []) {
                        continue;
                    }

                    $rawTemplates = $this->extractRenderedTemplatesInMethod($method, $finder);
                    foreach ($rawTemplates as $rawTpl) {
                        $resolved = $this->resolveTemplatePath($index->snapshotInput, $rawTpl);
                        if ($resolved === null) {
                            continue;
                        }
                        foreach ($ownerRoutes as $routeInfo) {
                            $byTemplate[$resolved][] = $routeInfo;
                        }
                    }
                }
            }
        }

        // Propagate routes through static Twig include() graphs (bounded BFS).
        $queue = array_keys($byTemplate);
        $visited = [];
        while ($queue !== []) {
            $tplPath = array_shift($queue);
            if ($tplPath === null || isset($visited[$tplPath])) {
                continue;
            }
            $visited[$tplPath] = true;
            $tplFile = $index->snapshotInput->files[$tplPath] ?? null;
            if ($tplFile === null) {
                continue;
            }
            $info = $this->analyzeTwigTemplate($twigEnv, $tplFile);
            foreach ($info['includes'] as $incRaw) {
                $incPath = $this->resolveTemplatePath($index->snapshotInput, $incRaw);
                if ($incPath === null) {
                    continue;
                }
                foreach ($byTemplate[$tplPath] as $routeInfo) {
                    $byTemplate[$incPath][] = $routeInfo;
                }
                if (!isset($visited[$incPath])) {
                    $queue[] = $incPath;
                }
            }
        }

        return $byTemplate;
    }

    /**
     * Extracts literal Twig template paths rendered by a controller method via:
     * - $this->render() / renderView() / renderBlock() / stream() / $twig->render()
     * - #[Template('...')]
     * - Direct literal `return '...twig';`
     *
     * @return list<string>
     */
    private function extractRenderedTemplatesInMethod(Stmt\ClassMethod $method, NodeFinder $finder): array
    {
        /** @var list<string> $templates */
        $templates = [];

        foreach ($method->attrGroups as $group) {
            foreach ($group->attrs as $attr) {
                if (ltrim($attr->name->toString(), '\\') === self::TEMPLATE_ATTR) {
                    $tplArg = $this->findCallArg($attr->args, 0, 'template');
                    if ($tplArg !== null && $tplArg->value instanceof Scalar\String_) {
                        $templates[] = $tplArg->value->value;
                    }
                }
            }
        }

        if ($method->stmts === null) {
            return array_values(array_unique($templates));
        }

        /** @var list<Expr\MethodCall> $calls */
        $calls = $finder->findInstanceOf($method->stmts, Expr\MethodCall::class);
        foreach ($calls as $call) {
            if (!$call->name instanceof Node\Identifier) {
                continue;
            }
            if (!in_array($call->name->toString(), self::TEMPLATE_RENDER_METHODS, true)) {
                continue;
            }
            $viewArg = $this->findCallArg($call->args, 0, 'view')
                ?? $this->findCallArg($call->args, 0, 'name');
            if ($viewArg !== null && $viewArg->value instanceof Scalar\String_) {
                $val = $viewArg->value->value;
                if (str_ends_with(strtolower($val), '.twig')) {
                    $templates[] = $val;
                }
            }
        }

        /** @var list<Stmt\Return_> $returns */
        $returns = $finder->findInstanceOf($method->stmts, Stmt\Return_::class);
        foreach ($returns as $ret) {
            if ($ret->expr instanceof Scalar\String_ && str_ends_with(strtolower($ret->expr->value), '.twig')) {
                $templates[] = $ret->expr->value;
            }
        }

        return array_values(array_unique($templates));
    }

    /**
     * @param array<string, ParsedPhpFile> $parsedPhpFiles
     * @return list<array{
     *     event_fqcn: ?string,
     *     event_name: ?string,
     *     owner: string,
     *     site: Site,
     *     redirected_routes: list<string>
     * }>
     */
    private function extractEventDispatches(array $parsedPhpFiles): array
    {
        $dispatches = [];
        $finder = new NodeFinder();
        /** @var array<string, int> $ordinals */
        $ordinals = [];

        foreach ($parsedPhpFiles as $parsed) {
            if ($parsed->stmts === null || $parsed->file->isPackageDeclaration) {
                continue;
            }
            $filePath = $parsed->file->relativePath;

            foreach ($this->findAllClasses($parsed->stmts) as $classNode) {
                $classFqcn = $this->classFqcn($classNode);
                if ($classFqcn === null) {
                    continue;
                }

                foreach ($classNode->getMethods() as $method) {
                    if ($method->stmts === null) {
                        continue;
                    }
                    $owner = $classFqcn . '::' . $method->name->toString();
                    $localTypes = $this->collectMethodLocalTypes($method, $finder);
                    $redirectedRoutes = $this->collectRedirectRoutes($method->stmts, $finder);

                    /** @var list<Expr\MethodCall> $calls */
                    $calls = $finder->findInstanceOf($method->stmts, Expr\MethodCall::class);
                    foreach ($calls as $call) {
                        if (!$call->name instanceof Node\Identifier || $call->name->toString() !== 'dispatch') {
                            continue;
                        }
                        $eventArg = $this->findCallArg($call->args, 0, 'event');
                        if ($eventArg === null) {
                            continue;
                        }

                        $eventFqcn = null;
                        if ($eventArg->value instanceof Expr\New_ && $eventArg->value->class instanceof Node\Name) {
                            $eventFqcn = ltrim($eventArg->value->class->toString(), '\\');
                        } elseif ($eventArg->value instanceof Expr\Variable && is_string($eventArg->value->name)) {
                            $eventFqcn = $localTypes[$eventArg->value->name] ?? null;
                        }

                        $nameArg = $this->findCallArg($call->args, 1, 'eventName');
                        $explicitName = ($nameArg !== null && $nameArg->value instanceof Scalar\String_)
                            ? $nameArg->value->value
                            : null;

                        if ($eventFqcn === null && $explicitName === null) {
                            continue;
                        }

                        $dispatches[] = [
                            'event_fqcn' => $eventFqcn,
                            'event_name' => $explicitName ?? $eventFqcn,
                            'owner' => $owner,
                            'site' => $this->makeSite($owner, $filePath, 'symfony:event_dispatch', $call, $ordinals),
                            'redirected_routes' => $redirectedRoutes,
                        ];
                    }
                }
            }
        }

        return $dispatches;
    }

    /**
     * @param array<string, ParsedPhpFile> $parsedPhpFiles
     * @return list<array{
     *     event: string,
     *     class: string,
     *     handler_method: string,
     *     registration_site: Site,
     *     handler_site: Site,
     *     registration: string,
     *     provenance: string
     * }>
     */
    private function extractSubscriberRegistrations(array $parsedPhpFiles): array
    {
        $registrations = [];
        $finder = new NodeFinder();
        /** @var array<string, int> $ordinals */
        $ordinals = [];

        foreach ($parsedPhpFiles as $parsed) {
            if ($parsed->stmts === null || $parsed->file->isPackageDeclaration) {
                continue;
            }
            $filePath = $parsed->file->relativePath;

            foreach ($this->findAllClasses($parsed->stmts) as $classNode) {
                $classFqcn = $this->classFqcn($classNode);
                if ($classFqcn === null || $classNode->isAbstract()) {
                    continue;
                }

                // 1. EventSubscriberInterface::getSubscribedEvents()
                if ($this->implementsInterface($classNode, self::EVENT_SUBSCRIBER_INTERFACE)) {
                    $subMethod = $classNode->getMethod('getSubscribedEvents');
                    if ($subMethod !== null && $subMethod->stmts !== null) {
                        /** @var list<Stmt\Return_> $returns */
                        $returns = $finder->findInstanceOf($subMethod->stmts, Stmt\Return_::class);
                        foreach ($returns as $ret) {
                            if (!$ret->expr instanceof Expr\Array_) {
                                continue;
                            }
                            foreach ($ret->expr->items as $item) {
                                $eventName = $this->resolveEventKeyNode($item->key);
                                if ($eventName === null) {
                                    continue;
                                }
                                $handlerNames = $this->extractSubscribedHandlerMethods($item->value);
                                foreach ($handlerNames as $handlerName) {
                                    $handlerMethod = $classNode->getMethod($handlerName);
                                    $regOwner = $classFqcn . '::getSubscribedEvents';
                                    $handlerOwner = $classFqcn . '::' . $handlerName;
                                    $regSite = $this->makeSite($regOwner, $filePath, 'symfony:event_subscriber', $item, $ordinals);
                                    $handlerSite = $handlerMethod !== null
                                        ? $this->makeSite($handlerOwner, $filePath, 'symfony:event_handler', $handlerMethod->name, $ordinals)
                                        : $regSite;

                                    $registrations[] = [
                                        'event' => $eventName,
                                        'class' => $classFqcn,
                                        'handler_method' => $handlerName,
                                        'registration_site' => $regSite,
                                        'handler_site' => $handlerSite,
                                        'registration' => 'source',
                                        'provenance' => 'static_source',
                                    ];
                                }
                            }
                        }
                    }
                }

                // 2. Class-level #[AsEventListener]
                foreach ($this->findAttributesByFqcn($classNode->attrGroups, self::AS_EVENT_LISTENER_ATTR) as $attr) {
                    $methodArg = $this->findCallArg($attr->args, 1, 'method');
                    $handlerName = ($methodArg !== null && $methodArg->value instanceof Scalar\String_)
                        ? $methodArg->value->value
                        : '__invoke';
                    $handlerMethod = $classNode->getMethod($handlerName);
                    $eventArg = $this->findCallArg($attr->args, 0, 'event');
                    $eventName = $eventArg !== null
                        ? $this->resolveEventKeyNode($eventArg->value)
                        : ($handlerMethod !== null ? $this->firstParamClassType($handlerMethod) : null);

                    if ($eventName === null) {
                        continue;
                    }

                    $handlerOwner = $classFqcn . '::' . $handlerName;
                    $regSite = $this->makeSite($classFqcn, $filePath, 'symfony:event_listener', $attr, $ordinals);
                    $handlerSite = $handlerMethod !== null
                        ? $this->makeSite($handlerOwner, $filePath, 'symfony:event_handler', $handlerMethod->name, $ordinals)
                        : $regSite;

                    $registrations[] = [
                        'event' => $eventName,
                        'class' => $classFqcn,
                        'handler_method' => $handlerName,
                        'registration_site' => $regSite,
                        'handler_site' => $handlerSite,
                        'registration' => 'source',
                        'provenance' => 'static_source',
                    ];
                }

                // 3. Method-level #[AsEventListener]
                foreach ($classNode->getMethods() as $method) {
                    foreach ($this->findAttributesByFqcn($method->attrGroups, self::AS_EVENT_LISTENER_ATTR) as $attr) {
                        $eventArg = $this->findCallArg($attr->args, 0, 'event');
                        $eventName = $eventArg !== null
                            ? $this->resolveEventKeyNode($eventArg->value)
                            : $this->firstParamClassType($method);
                        if ($eventName === null) {
                            continue;
                        }
                        $handlerName = $method->name->toString();
                        $handlerOwner = $classFqcn . '::' . $handlerName;
                        $regSite = $this->makeSite($handlerOwner, $filePath, 'symfony:event_listener', $attr, $ordinals);
                        $handlerSite = $this->makeSite($handlerOwner, $filePath, 'symfony:event_handler', $method->name, $ordinals);

                        $registrations[] = [
                            'event' => $eventName,
                            'class' => $classFqcn,
                            'handler_method' => $handlerName,
                            'registration_site' => $regSite,
                            'handler_site' => $handlerSite,
                            'registration' => 'source',
                            'provenance' => 'static_source',
                        ];
                    }
                }
            }
        }

        return $registrations;
    }

    /**
     * Extracts URL + `_fragment` producers and linked TranslatorInterface::trans() calls.
     *
     * @param array<string, ParsedPhpFile> $parsedPhpFiles
     * @return array{
     *     producers: list<array<string, mixed>>,
     *     translations: list<array<string, mixed>>
     * }
     */
    private function extractUrlFragmentsAndTranslations(array $parsedPhpFiles): array
    {
        $producers = [];
        $translations = [];
        $finder = new NodeFinder();
        /** @var array<string, int> $ordinals */
        $ordinals = [];
        $nextProducerId = 1;

        foreach ($parsedPhpFiles as $parsed) {
            if ($parsed->stmts === null || $parsed->file->isPackageDeclaration) {
                continue;
            }
            $filePath = $parsed->file->relativePath;
            $rawContent = $parsed->file->content;

            foreach ($this->findAllClasses($parsed->stmts) as $classNode) {
                $classFqcn = $this->classFqcn($classNode);
                if ($classFqcn === null) {
                    continue;
                }
                $urlGenProps = $this->collectTypedPropertiesByFqcn($classNode, self::URL_GENERATOR_FQCNS);
                $translatorProps = $this->collectTypedPropertiesByFqcn($classNode, self::TRANSLATOR_FQCNS);

                foreach ($classNode->getMethods() as $method) {
                    if ($method->stmts === null) {
                        continue;
                    }
                    $owner = $classFqcn . '::' . $method->name->toString();
                    $urlGenVars = $this->collectTypedParamsByFqcn($method->params, self::URL_GENERATOR_FQCNS);
                    $translatorVars = $this->collectTypedParamsByFqcn($method->params, self::TRANSLATOR_FQCNS);

                    /** @var array<string, Node\Expr> $exprVars */
                    $exprVars = [];
                    /** @var array<string, int> $urlVarToProducerId */
                    $urlVarToProducerId = [];
                    /** @var array<int, int> $callObjIdToProducerId */
                    $callObjIdToProducerId = [];

                    // Pass 1: collect local variable assignments in statement order.
                    /** @var list<Expr\Assign> $assigns */
                    $assigns = $finder->findInstanceOf($method->stmts, Expr\Assign::class);
                    foreach ($assigns as $assign) {
                        if ($assign->var instanceof Expr\Variable && is_string($assign->var->name)) {
                            $exprVars[$assign->var->name] = $assign->expr;
                        }
                    }

                    // Pass 2: find URL + _fragment calls.
                    /** @var list<Expr\MethodCall> $calls */
                    $calls = $finder->findInstanceOf($method->stmts, Expr\MethodCall::class);
                    foreach ($calls as $call) {
                        if (!$call->name instanceof Node\Identifier) {
                            continue;
                        }
                        $mName = $call->name->toString();

                        $isUrlGen = false;
                        $routeArgName = 'name';
                        if ($mName === 'generate' && $this->isReceiverInSet($call->var, $urlGenProps, $urlGenVars)) {
                            $isUrlGen = true;
                        } elseif ($mName === 'generateUrl' && $call->var instanceof Expr\Variable && $call->var->name === 'this') {
                            $isUrlGen = true;
                            $routeArgName = 'route';
                        }

                        if (!$isUrlGen) {
                            continue;
                        }

                        $routeArg = $this->findCallArg($call->args, 0, $routeArgName);
                        $paramsArg = $this->findCallArg($call->args, 1, 'parameters');
                        if ($routeArg === null || !$routeArg->value instanceof Scalar\String_ || $paramsArg === null) {
                            continue;
                        }

                        $paramsExpr = $this->resolveLocalVarExpr($paramsArg->value, $exprVars);
                        if (!$paramsExpr instanceof Expr\Array_) {
                            continue;
                        }

                        $fragmentItem = null;
                        foreach ($paramsExpr->items as $item) {
                            if ($item->key instanceof Scalar\String_ && $item->key->value === '_fragment') {
                                $fragmentItem = $item;
                                break;
                            }
                        }
                        if ($fragmentItem === null) {
                            continue;
                        }

                        $fragAnalysis = $this->analyzePhpFragmentExpr($fragmentItem->value, $exprVars, $rawContent);
                        $producerId = $nextProducerId++;
                        $site = $this->makeSite($owner, $filePath, 'symfony:url_fragment', $fragmentItem, $ordinals);

                        $producers[] = [
                            'id' => $producerId,
                            'owner' => $owner,
                            'route' => $routeArg->value->value,
                            'generate_line' => max(1, $call->getStartLine()),
                            'site' => $site,
                            'prefix' => $fragAnalysis['prefix'],
                            'var' => $fragAnalysis['var'],
                            'prop' => $fragAnalysis['prop'],
                            'id_expression' => $fragAnalysis['id_expression'],
                            'raw_expression' => $fragAnalysis['raw_expression'],
                            'supported' => $fragAnalysis['supported'],
                        ];
                        $callObjIdToProducerId[spl_object_id($call)] = $producerId;
                    }

                    // Map variables assigned from URL-generating calls (e.g. $linkToPost = $this->urlGenerator->generate(...)).
                    foreach ($assigns as $assign) {
                        if ($assign->var instanceof Expr\Variable
                            && is_string($assign->var->name)
                            && $assign->expr instanceof Expr\MethodCall
                            && isset($callObjIdToProducerId[spl_object_id($assign->expr)])
                        ) {
                            $urlVarToProducerId[$assign->var->name] = $callObjIdToProducerId[spl_object_id($assign->expr)];
                        }
                    }

                    // Pass 3: find TranslatorInterface::trans() calls referencing a generated URL variable/call.
                    foreach ($calls as $call) {
                        if (!$call->name instanceof Node\Identifier || $call->name->toString() !== 'trans') {
                            continue;
                        }
                        if ($translatorProps !== [] || $translatorVars !== []) {
                            if (!$this->isReceiverInSet($call->var, $translatorProps, $translatorVars)) {
                                continue;
                            }
                        }

                        $keyArg = $this->findCallArg($call->args, 0, 'id');
                        $paramsArg = $this->findCallArg($call->args, 1, 'parameters');
                        if ($keyArg === null || !$keyArg->value instanceof Scalar\String_ || $paramsArg === null) {
                            continue;
                        }

                        $paramsExpr = $this->resolveLocalVarExpr($paramsArg->value, $exprVars);
                        if (!$paramsExpr instanceof Expr\Array_) {
                            continue;
                        }

                        $domainArg = $this->findCallArg($call->args, 2, 'domain');
                        $localeArg = $this->findCallArg($call->args, 3, 'locale');
                        $domain = ($domainArg !== null && $domainArg->value instanceof Scalar\String_ && $domainArg->value->value !== '')
                            ? $domainArg->value->value
                            : 'messages';
                        $locale = ($localeArg !== null && $localeArg->value instanceof Scalar\String_ && $localeArg->value->value !== '')
                            ? $localeArg->value->value
                            : null;

                        foreach ($paramsExpr->items as $item) {
                            if (!$item->key instanceof Scalar\String_) {
                                continue;
                            }
                            $matchedProdId = null;
                            if ($item->value instanceof Expr\Variable && is_string($item->value->name)) {
                                $matchedProdId = $urlVarToProducerId[$item->value->name] ?? null;
                            } elseif ($item->value instanceof Expr\MethodCall) {
                                $matchedProdId = $callObjIdToProducerId[spl_object_id($item->value)] ?? null;
                            }

                            if ($matchedProdId === null) {
                                continue;
                            }

                            $placeholder = trim($item->key->value, " \t\r\n{}%");
                            if ($placeholder === '') {
                                continue;
                            }

                            $translations[] = [
                                'producer_id' => $matchedProdId,
                                'owner' => $owner,
                                'key' => $keyArg->value->value,
                                'domain' => $domain,
                                'locale' => $locale,
                                'placeholder' => $placeholder,
                                'site' => $this->makeSite($owner, $filePath, 'symfony:translator_trans', $call, $ordinals),
                            ];
                        }
                    }
                }
            }
        }

        return [
            'producers' => $producers,
            'translations' => $translations,
        ];
    }

    /**
     * Analyzes PHP AST expression for `_fragment` values:
     * - `'prefix_' . $entity->getId()` / `'prefix_' . $entity->id`
     * - `"prefix_{$entity->getId()}"`
     * - `sprintf('prefix_%d', $entity->getId())`
     *
     * @param array<string, Node\Expr> $exprVars
     * @return array{
     *     prefix: ?string,
     *     var: ?string,
     *     prop: ?string,
     *     id_expression: ?string,
     *     raw_expression: ?string,
     *     supported: bool
     * }
     */
    private function analyzePhpFragmentExpr(Node\Expr $expr, array $exprVars, string $rawContent): array
    {
        $resolved = $this->resolveLocalVarExpr($expr, $exprVars);

        // Case 1: 'prefix_' . <idExpr>
        if ($resolved instanceof Expr\BinaryOp\Concat && $resolved->left instanceof Scalar\String_) {
            $prefix = $resolved->left->value;
            $idInfo = $this->extractPhpIdExpression($resolved->right, $exprVars, $rawContent);
            if ($prefix !== '' && $idInfo !== null) {
                return [
                    'prefix' => $prefix,
                    'var' => $idInfo['var'],
                    'prop' => $idInfo['prop'],
                    'id_expression' => $idInfo['id_expression'],
                    'raw_expression' => $idInfo['raw_expression'],
                    'supported' => true,
                ];
            }
        }

        // Case 2: "prefix_{$entity->getId()}"
        if ($resolved instanceof Scalar\InterpolatedString && count($resolved->parts) === 2) {
            $first = $resolved->parts[0];
            $second = $resolved->parts[1];
            if ($first instanceof Node\InterpolatedStringPart && $second instanceof Node\Expr) {
                $prefix = $first->value;
                $idInfo = $this->extractPhpIdExpression($second, $exprVars, $rawContent);
                if ($prefix !== '' && $idInfo !== null) {
                    return [
                        'prefix' => $prefix,
                        'var' => $idInfo['var'],
                        'prop' => $idInfo['prop'],
                        'id_expression' => $idInfo['id_expression'],
                        'raw_expression' => $idInfo['raw_expression'],
                        'supported' => true,
                    ];
                }
            }
        }

        // Case 3: sprintf('prefix_%d', $entity->getId())
        if ($resolved instanceof Expr\FuncCall
            && $resolved->name instanceof Node\Name
            && strtolower(ltrim($resolved->name->toString(), '\\')) === 'sprintf'
            && count($resolved->args) === 2
            && $resolved->args[0] instanceof Node\Arg
            && $resolved->args[1] instanceof Node\Arg
            && $resolved->args[0]->value instanceof Scalar\String_
        ) {
            $fmt = $resolved->args[0]->value->value;
            foreach (['%d', '%s', '%u'] as $spec) {
                if (str_ends_with($fmt, $spec) && substr_count($fmt, '%') === 1) {
                    $prefix = substr($fmt, 0, -strlen($spec));
                    $idInfo = $this->extractPhpIdExpression($resolved->args[1]->value, $exprVars, $rawContent);
                    if ($prefix !== '' && $idInfo !== null) {
                        return [
                            'prefix' => $prefix,
                            'var' => $idInfo['var'],
                            'prop' => $idInfo['prop'],
                            'id_expression' => $idInfo['id_expression'],
                            'raw_expression' => $idInfo['raw_expression'],
                            'supported' => true,
                        ];
                    }
                }
            }
        }

        return [
            'prefix' => null,
            'var' => null,
            'prop' => null,
            'id_expression' => null,
            'raw_expression' => $this->sliceNodeSource($resolved, $rawContent),
            'supported' => false,
        ];
    }

    /**
     * Extracts entity variable & property from `$entity->getId()`, `$entity->id`,
     * `$event->getComment()->getId()`, `(string) $entity->getId()`, or a local var holding one.
     *
     * @param array<string, Node\Expr> $exprVars
     * @return array{var: string, prop: string, id_expression: string, raw_expression: ?string}|null
     */
    private function extractPhpIdExpression(Node\Expr $expr, array $exprVars, string $rawContent, int $depth = 0): ?array
    {
        if ($depth > 4) {
            return null;
        }
        if ($expr instanceof Expr\Cast\String_ || $expr instanceof Expr\Cast\Int_) {
            return $this->extractPhpIdExpression($expr->expr, $exprVars, $rawContent, $depth + 1);
        }
        if ($expr instanceof Expr\Variable && is_string($expr->name) && isset($exprVars[$expr->name])) {
            return $this->extractPhpIdExpression($exprVars[$expr->name], $exprVars, $rawContent, $depth + 1);
        }

        if ($expr instanceof Expr\MethodCall && $expr->name instanceof Node\Identifier) {
            $prop = $this->normalizeGetterToProperty($expr->name->toString());
            $var = $this->extractPhpEntityReceiverName($expr->var);
            if ($var !== null && $prop !== '') {
                return [
                    'var' => $var,
                    'prop' => $prop,
                    'id_expression' => $var . '.' . $prop,
                    'raw_expression' => $this->sliceNodeSource($expr, $rawContent),
                ];
            }
        }

        if ($expr instanceof Expr\PropertyFetch && $expr->name instanceof Node\Identifier) {
            $prop = $expr->name->toString();
            $var = $this->extractPhpEntityReceiverName($expr->var);
            if ($var !== null && $prop !== '') {
                return [
                    'var' => $var,
                    'prop' => $prop,
                    'id_expression' => $var . '.' . $prop,
                    'raw_expression' => $this->sliceNodeSource($expr, $rawContent),
                ];
            }
        }

        return null;
    }

    private function extractPhpEntityReceiverName(Node\Expr $receiver): ?string
    {
        if ($receiver instanceof Expr\Variable && is_string($receiver->name) && $receiver->name !== 'this') {
            return $receiver->name;
        }
        if ($receiver instanceof Expr\MethodCall && $receiver->name instanceof Node\Identifier) {
            return $this->normalizeGetterToProperty($receiver->name->toString());
        }
        if ($receiver instanceof Expr\PropertyFetch && $receiver->name instanceof Node\Identifier) {
            return $receiver->name->toString();
        }

        return null;
    }

    /**
     * @param array<string, mixed> $producer
     * @param array<string, mixed> $anchor
     */
    private function producerMatchesAnchor(array $producer, array $anchor): bool
    {
        if (($producer['supported'] ?? false) !== true || ($anchor['supported'] ?? false) !== true) {
            return false;
        }

        $prodIdExpr = (string) ($producer['id_expression'] ?? '');
        $anchorIdExpr = (string) ($anchor['id_expression'] ?? '');
        if ($prodIdExpr !== '' && $prodIdExpr === $anchorIdExpr) {
            return true;
        }

        $prodPrefix = (string) ($producer['prefix'] ?? '');
        $anchorPrefix = (string) ($anchor['prefix'] ?? '');
        $prodProp = (string) ($producer['prop'] ?? '');
        $anchorProp = (string) ($anchor['prop'] ?? '');

        if ($prodPrefix !== '' && $prodPrefix === $anchorPrefix && $prodProp === $anchorProp) {
            return true;
        }

        // Also match if Twig loop iterable singular name matches PHP entity variable name + property.
        $loopIterable = is_string($anchor['loop_iterable'] ?? null) ? $anchor['loop_iterable'] : null;
        if ($loopIterable !== null && $prodProp === $anchorProp) {
            $parts = explode('.', $loopIterable);
            $lastSegment = strtolower((string) end($parts));
            $prodVar = strtolower((string) ($producer['var'] ?? ''));
            if ($prodVar !== '' && ($lastSegment === $prodVar . 's' || $lastSegment === $prodVar . 'es')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed>|null $observation
     * @return array{request: array<string, mixed>, emails: list<array<string, mixed>>}|null
     */
    private function matchRuntimeObservation(?array $observation, string $eventName, string $listenerFqcn): ?array
    {
        if ($observation === null) {
            return null;
        }

        $targetListener = $this->normalizeListenerName($listenerFqcn);
        $targetEvent = ltrim($eventName, '\\');
        $confirmed = false;

        if (is_array($observation['events'] ?? null)) {
            foreach ($observation['events'] as $ev) {
                if (!is_array($ev) || ($ev['executed'] ?? false) !== true) {
                    continue;
                }
                $evListener = is_string($ev['listener'] ?? null) ? $this->normalizeListenerName($ev['listener']) : '';
                $evName = is_string($ev['event'] ?? null) ? ltrim($ev['event'], '\\') : '';
                if ($evListener === $targetListener && ($evName === '' || $evName === $targetEvent)) {
                    $confirmed = true;
                    break;
                }
            }
        }

        if (!$confirmed && is_array($observation['executed_listeners'] ?? null)) {
            foreach ($observation['executed_listeners'] as $entry) {
                if (is_string($entry) && $this->normalizeListenerName($entry) === $targetListener) {
                    $confirmed = true;
                    break;
                }
            }
        }

        if (!$confirmed) {
            return null;
        }

        $emails = [];
        if (is_array($observation['emails'] ?? null)) {
            foreach ($observation['emails'] as $email) {
                if (is_array($email)) {
                    $emails[] = $email;
                }
            }
        }

        return [
            'request' => [
                'kind' => $observation['kind'] ?? 'request',
                'method' => $observation['method'] ?? null,
                'path' => $observation['path'] ?? null,
                'status_code' => $observation['status_code'] ?? null,
                'redirect_location' => $observation['redirect_location'] ?? null,
                'profiler_token' => $observation['profiler_token'] ?? null,
            ],
            'emails' => $emails,
        ];
    }

    private function normalizeListenerName(string $name): string
    {
        $clean = ltrim(trim($name), '\\');
        if (str_ends_with($clean, '()')) {
            $clean = substr($clean, 0, -2);
        }

        return $clean;
    }

    /**
     * @param list<XliffTranslationUnit> $units
     * @return list<XliffTranslationUnit>
     */
    private function findMatchingTranslationUnits(array $units, string $key, string $domain): array
    {
        $matched = [];
        foreach ($units as $unit) {
            if (($unit->key === $key || $unit->id === $key) && $unit->domain === $domain) {
                $matched[] = $unit;
            }
        }

        if ($matched === []) {
            foreach ($units as $unit) {
                if ($unit->key === $key || $unit->id === $key) {
                    $matched[] = $unit;
                }
            }
        }

        usort($matched, static function (XliffTranslationUnit $a, XliffTranslationUnit $b): int {
            $cmp = strcmp((string) ($a->locale ?? ''), (string) ($b->locale ?? ''));

            return $cmp !== 0 ? $cmp : strcmp($a->file, $b->file);
        });

        return $matched;
    }

    /**
     * @param list<XliffTranslationUnit> $units
     */
    private function selectPrimaryTranslationUnit(array $units, string $preferredLocale): XliffTranslationUnit
    {
        foreach ($units as $unit) {
            if ($unit->locale === $preferredLocale) {
                return $unit;
            }
        }
        foreach ($units as $unit) {
            if ($unit->locale === 'en') {
                return $unit;
            }
        }

        return $units[0];
    }

    private function detectDefaultLocale(SnapshotInput $snapshot): string
    {
        $candidates = [
            'config/packages/translation.yaml',
            'config/packages/framework.yaml',
            'config/services.yaml',
        ];
        foreach ($candidates as $relPath) {
            $file = $snapshot->files[$relPath] ?? null;
            if ($file === null) {
                continue;
            }
            try {
                $parsed = Yaml::parse($file->content);
            } catch (ParseException) {
                continue;
            }
            if (!is_array($parsed)) {
                continue;
            }
            $loc = $parsed['translation']['default_locale']
                ?? $parsed['framework']['default_locale']
                ?? $parsed['parameters']['app.locale']
                ?? $parsed['parameters']['locale']
                ?? null;
            if (is_string($loc) && trim($loc) !== '' && !str_contains($loc, '%')) {
                return trim($loc);
            }
        }

        return 'en';
    }

    // =========================================================================
    // PHP AST Extraction Helpers (Flow B: Live Components & Repository Filters)
    // =========================================================================

    /**
     * @param array<string, ParsedPhpFile> $parsedPhpFiles
     * @return list<array{
     *     class: string,
     *     short_name: string,
     *     file: string,
     *     template_path: ?string,
     *     live_props: array<string, array{name: string, writable: bool, type: ?string, site: Site}>,
     *     getters: list<array{method: string, live_prop: string, dependency_class: string, dependency_method: string, site: Site}>
     * }>
     */
    private function extractLiveComponents(SnapshotInput $snapshot, array $parsedPhpFiles): array
    {
        $components = [];
        $finder = new NodeFinder();
        /** @var array<string, int> $ordinals */
        $ordinals = [];

        foreach ($parsedPhpFiles as $parsed) {
            if ($parsed->stmts === null || $parsed->file->isPackageDeclaration) {
                continue;
            }
            $filePath = $parsed->file->relativePath;

            foreach ($this->findAllClasses($parsed->stmts) as $classNode) {
                $classFqcn = $this->classFqcn($classNode);
                if ($classFqcn === null || $classNode->isAbstract()) {
                    continue;
                }

                $liveAttrs = $this->findAttributesByFqcn($classNode->attrGroups, self::AS_LIVE_COMPONENT_ATTR);
                if ($liveAttrs === []) {
                    continue;
                }

                $shortName = $classNode->name !== null ? $classNode->name->toString() : $classFqcn;
                $templatePath = $this->resolveLiveComponentTemplatePath($snapshot, $liveAttrs[0], $classFqcn, $shortName);
                $depProps = $this->collectAllDependencyProperties($classNode, $finder);

                // Extract #[LiveProp] on class properties and promoted constructor params.
                /** @var array<string, array{name: string, writable: bool, type: ?string, site: Site}> $liveProps */
                $liveProps = [];

                foreach ($classNode->getProperties() as $propStmt) {
                    $propAttrs = $this->findAttributesByFqcn($propStmt->attrGroups, self::LIVE_PROP_ATTR);
                    if ($propAttrs === []) {
                        continue;
                    }
                    $writable = $this->isLivePropWritable($propAttrs[0]);
                    $typeStr = $this->typeNodeToString($propStmt->type);
                    foreach ($propStmt->props as $p) {
                        $pName = $p->name->toString();
                        $liveProps[$pName] = [
                            'name' => $pName,
                            'writable' => $writable,
                            'type' => $typeStr,
                            'site' => $this->makeSite($classFqcn . '::$' . $pName, $filePath, 'symfony:live_prop', $p, $ordinals),
                        ];
                    }
                }

                $ctor = $classNode->getMethod('__construct');
                if ($ctor !== null) {
                    foreach ($ctor->params as $param) {
                        if ($param->flags === 0 || !$param->var instanceof Expr\Variable || !is_string($param->var->name)) {
                            continue;
                        }
                        $propAttrs = $this->findAttributesByFqcn($param->attrGroups, self::LIVE_PROP_ATTR);
                        if ($propAttrs === []) {
                            continue;
                        }
                        $pName = $param->var->name;
                        $liveProps[$pName] = [
                            'name' => $pName,
                            'writable' => $this->isLivePropWritable($propAttrs[0]),
                            'type' => $this->typeNodeToString($param->type),
                            'site' => $this->makeSite($classFqcn . '::$' . $pName, $filePath, 'symfony:live_prop', $param->var, $ordinals),
                        ];
                    }
                }

                // Extract getter methods passing $this-><liveProp> into an injected dependency method.
                /** @var list<array{method: string, live_prop: string, dependency_class: string, dependency_method: string, site: Site}> $getters */
                $getters = [];

                foreach ($classNode->getMethods() as $method) {
                    $methodName = $method->name->toString();
                    if ($methodName === '__construct' || !$method->isPublic() || $method->stmts === null) {
                        continue;
                    }

                    // Track local variables derived from $this-><liveProp>.
                    /** @var array<string, string> $varToLiveProp */
                    $varToLiveProp = [];
                    /** @var list<Expr\Assign> $assigns */
                    $assigns = $finder->findInstanceOf($method->stmts, Expr\Assign::class);
                    foreach ($assigns as $assign) {
                        if ($assign->var instanceof Expr\Variable && is_string($assign->var->name)) {
                            $refProp = $this->findReferencedLivePropInExpr($assign->expr, $liveProps, $varToLiveProp, $finder);
                            if ($refProp !== null) {
                                $varToLiveProp[$assign->var->name] = $refProp;
                            }
                        }
                    }

                    /** @var list<Expr\MethodCall> $calls */
                    $calls = $finder->findInstanceOf($method->stmts, Expr\MethodCall::class);
                    foreach ($calls as $call) {
                        if (!$call->name instanceof Node\Identifier) {
                            continue;
                        }
                        if (!$call->var instanceof Expr\PropertyFetch
                            || !$call->var->var instanceof Expr\Variable
                            || $call->var->var->name !== 'this'
                            || !$call->var->name instanceof Node\Identifier
                        ) {
                            continue;
                        }
                        $depPropName = $call->var->name->toString();
                        $depClassFqcn = $depProps[$depPropName] ?? null;
                        if ($depClassFqcn === null) {
                            continue;
                        }

                        foreach ($call->args as $arg) {
                            if (!$arg instanceof Node\Arg) {
                                continue;
                            }
                            $refProp = $this->findReferencedLivePropInExpr($arg->value, $liveProps, $varToLiveProp, $finder);
                            if ($refProp !== null) {
                                $getters[] = [
                                    'method' => $methodName,
                                    'live_prop' => $refProp,
                                    'dependency_class' => $depClassFqcn,
                                    'dependency_method' => $call->name->toString(),
                                    'site' => $this->makeSite(
                                        $classFqcn . '::' . $methodName,
                                        $filePath,
                                        'symfony:live_component_getter',
                                        $call,
                                        $ordinals,
                                    ),
                                ];
                                break;
                            }
                        }
                    }
                }

                $components[] = [
                    'class' => $classFqcn,
                    'short_name' => $shortName,
                    'file' => $filePath,
                    'template_path' => $templatePath,
                    'live_props' => $liveProps,
                    'getters' => $getters,
                ];
            }
        }

        return $components;
    }

    /**
     * Walks a repository class call graph starting at ($repoFqcn, $entryMethodName)
     * through internal helper calls to find `array_filter` term-length predicates.
     *
     * @param array<string, array{file: string, content: string, class: Stmt\Class_}> $classesByFqcn
     * @return list<array{
     *     class: string,
     *     entry_method: string,
     *     method: string,
     *     inclusive_min: int,
     *     literal_bound: int,
     *     operator: string,
     *     predicate: string,
     *     site: Site
     * }>
     */
    private function findRepositoryTermLengthFilters(
        array $classesByFqcn,
        string $repoFqcn,
        string $entryMethodName,
    ): array {
        /** @var list<array{class: string, entry_method: string, method: string, inclusive_min: int, literal_bound: int, operator: string, predicate: string, site: Site}> $results */
        $results = [];
        $finder = new NodeFinder();
        /** @var array<string, int> $ordinals */
        $ordinals = [];

        /** @var list<array{class: string, method: string, depth: int}> $queue */
        $queue = [['class' => $repoFqcn, 'method' => $entryMethodName, 'depth' => 0]];
        /** @var array<string, true> $visited */
        $visited = [];

        while ($queue !== []) {
            $step = array_shift($queue);
            if ($step === null || $step['depth'] > 6) {
                continue;
            }

            $visitKey = $step['class'] . '::' . $step['method'];
            if (isset($visited[$visitKey])) {
                continue;
            }
            $visited[$visitKey] = true;

            $resolved = $this->resolveClassMethodInHierarchy($classesByFqcn, $step['class'], $step['method']);
            if ($resolved === null) {
                continue;
            }

            $classFqcn = $resolved['class_fqcn'];
            $classNode = $resolved['class'];
            $methodNode = $resolved['method'];
            $filePath = $resolved['file'];
            $rawContent = $resolved['content'];

            if ($methodNode->stmts === null) {
                continue;
            }

            $intConsts = $this->collectClassIntConstants($classNode);

            // 1. Inspect array_filter(...) calls for length threshold callbacks.
            /** @var list<Expr\FuncCall> $funcCalls */
            $funcCalls = $finder->findInstanceOf($methodNode->stmts, Expr\FuncCall::class);
            foreach ($funcCalls as $funcCall) {
                if (!$funcCall->name instanceof Node\Name) {
                    continue;
                }
                if (strtolower(ltrim($funcCall->name->toString(), '\\')) !== 'array_filter') {
                    continue;
                }
                $cbArg = $this->findCallArg($funcCall->args, 1, 'callback');
                if ($cbArg === null) {
                    continue;
                }

                $predicates = $this->extractTermLengthPredicatesFromCallback($cbArg->value, $intConsts, $finder);
                foreach ($predicates as $pred) {
                    /** @var Node $predNode */
                    $predNode = $pred['node'];
                    $results[] = [
                        'class' => $classFqcn,
                        'entry_method' => $entryMethodName,
                        'method' => $methodNode->name->toString(),
                        'inclusive_min' => $pred['inclusive_min'],
                        'literal_bound' => $pred['literal_bound'],
                        'operator' => $pred['operator'],
                        'predicate' => $this->sliceNodeSource($predNode, $rawContent) ?? '',
                        'site' => $this->makeSite(
                            $classFqcn . '::' . $methodNode->name->toString(),
                            $filePath,
                            'php:term_length_filter',
                            $predNode,
                            $ordinals,
                        ),
                    ];
                }
            }

            // 2. Follow internal helper calls ($this->helper(...), self::helper(...), static::helper(...)).
            $depProps = $this->collectAllDependencyProperties($classNode, $finder);

            /** @var list<Expr\MethodCall> $methodCalls */
            $methodCalls = $finder->findInstanceOf($methodNode->stmts, Expr\MethodCall::class);
            foreach ($methodCalls as $mCall) {
                if (!$mCall->name instanceof Node\Identifier) {
                    continue;
                }
                if ($mCall->var instanceof Expr\Variable && $mCall->var->name === 'this') {
                    $queue[] = [
                        'class' => $classFqcn,
                        'method' => $mCall->name->toString(),
                        'depth' => $step['depth'] + 1,
                    ];
                } elseif ($mCall->var instanceof Expr\PropertyFetch
                    && $mCall->var->var instanceof Expr\Variable
                    && $mCall->var->var->name === 'this'
                    && $mCall->var->name instanceof Node\Identifier
                    && isset($depProps[$mCall->var->name->toString()])
                ) {
                    $queue[] = [
                        'class' => $depProps[$mCall->var->name->toString()],
                        'method' => $mCall->name->toString(),
                        'depth' => $step['depth'] + 1,
                    ];
                }
            }

            /** @var list<Expr\StaticCall> $staticCalls */
            $staticCalls = $finder->findInstanceOf($methodNode->stmts, Expr\StaticCall::class);
            foreach ($staticCalls as $sCall) {
                if (!$sCall->name instanceof Node\Identifier || !$sCall->class instanceof Node\Name) {
                    continue;
                }
                $targetClass = ltrim($sCall->class->toString(), '\\');
                if ($targetClass === 'self' || $targetClass === 'static') {
                    $targetClass = $classFqcn;
                }
                $queue[] = [
                    'class' => $targetClass,
                    'method' => $sCall->name->toString(),
                    'depth' => $step['depth'] + 1,
                ];
            }
        }

        return $results;
    }

    /**
     * @param array<string, int> $intConsts
     * @return list<array{inclusive_min: int, literal_bound: int, operator: string, node: Node}>
     */
    private function extractTermLengthPredicatesFromCallback(Node\Expr $callback, array $intConsts, NodeFinder $finder): array
    {
        $paramName = null;
        /** @var list<Node\Expr> $returnExprs */
        $returnExprs = [];

        if ($callback instanceof Expr\ArrowFunction) {
            if (isset($callback->params[0]) && $callback->params[0]->var instanceof Expr\Variable && is_string($callback->params[0]->var->name)) {
                $paramName = $callback->params[0]->var->name;
            }
            $returnExprs[] = $callback->expr;
        } elseif ($callback instanceof Expr\Closure) {
            if (isset($callback->params[0]) && $callback->params[0]->var instanceof Expr\Variable && is_string($callback->params[0]->var->name)) {
                $paramName = $callback->params[0]->var->name;
            }
            /** @var list<Stmt\Return_> $returns */
            $returns = $finder->findInstanceOf($callback->stmts, Stmt\Return_::class);
            foreach ($returns as $ret) {
                if ($ret->expr !== null) {
                    $returnExprs[] = $ret->expr;
                }
            }
        }

        if ($paramName === null || $returnExprs === []) {
            return [];
        }

        $predicates = [];
        foreach ($returnExprs as $expr) {
            $this->collectLengthPredicatesFromExpr($expr, $paramName, $intConsts, false, $predicates);
        }

        return $predicates;
    }

    /**
     * @param array<string, int> $intConsts
     * @param list<array{inclusive_min: int, literal_bound: int, operator: string, node: Node}> $out
     */
    private function collectLengthPredicatesFromExpr(
        Node\Expr $expr,
        string $paramName,
        array $intConsts,
        bool $negated,
        array &$out,
    ): void {
        if ($expr instanceof Expr\BinaryOp\BooleanAnd && !$negated) {
            $this->collectLengthPredicatesFromExpr($expr->left, $paramName, $intConsts, false, $out);
            $this->collectLengthPredicatesFromExpr($expr->right, $paramName, $intConsts, false, $out);

            return;
        }
        if ($expr instanceof Expr\BooleanNot) {
            $this->collectLengthPredicatesFromExpr($expr->expr, $paramName, $intConsts, !$negated, $out);

            return;
        }

        if (!$expr instanceof Expr\BinaryOp) {
            return;
        }

        $leftInt = $this->resolveIntValue($expr->left, $intConsts);
        $rightInt = $this->resolveIntValue($expr->right, $intConsts);
        $leftIsLen = $this->isTermLengthExpr($expr->left, $paramName);
        $rightIsLen = $this->isTermLengthExpr($expr->right, $paramName);

        // Yoda: N <= len  /  N < len  (and negated variants)
        if ($leftInt !== null && $rightIsLen) {
            if (!$negated) {
                if ($expr instanceof Expr\BinaryOp\SmallerOrEqual) {
                    $out[] = ['inclusive_min' => $leftInt, 'literal_bound' => $leftInt, 'operator' => '<=', 'node' => $expr];
                } elseif ($expr instanceof Expr\BinaryOp\Smaller) {
                    $out[] = ['inclusive_min' => $leftInt + 1, 'literal_bound' => $leftInt, 'operator' => '<', 'node' => $expr];
                }
            } else {
                if ($expr instanceof Expr\BinaryOp\Greater) {
                    $out[] = ['inclusive_min' => $leftInt, 'literal_bound' => $leftInt, 'operator' => '<=', 'node' => $expr];
                } elseif ($expr instanceof Expr\BinaryOp\GreaterOrEqual) {
                    $out[] = ['inclusive_min' => $leftInt + 1, 'literal_bound' => $leftInt, 'operator' => '<', 'node' => $expr];
                }
            }

            return;
        }

        // Non-Yoda: len >= N  /  len > N  (and negated variants)
        if ($leftIsLen && $rightInt !== null) {
            if (!$negated) {
                if ($expr instanceof Expr\BinaryOp\GreaterOrEqual) {
                    $out[] = ['inclusive_min' => $rightInt, 'literal_bound' => $rightInt, 'operator' => '>=', 'node' => $expr];
                } elseif ($expr instanceof Expr\BinaryOp\Greater) {
                    $out[] = ['inclusive_min' => $rightInt + 1, 'literal_bound' => $rightInt, 'operator' => '>', 'node' => $expr];
                }
            } else {
                if ($expr instanceof Expr\BinaryOp\Smaller) {
                    $out[] = ['inclusive_min' => $rightInt, 'literal_bound' => $rightInt, 'operator' => '>=', 'node' => $expr];
                } elseif ($expr instanceof Expr\BinaryOp\SmallerOrEqual) {
                    $out[] = ['inclusive_min' => $rightInt + 1, 'literal_bound' => $rightInt, 'operator' => '>', 'node' => $expr];
                }
            }
        }
    }

    private function isTermLengthExpr(Node\Expr $expr, string $paramName): bool
    {
        // $term->length() or $term->trim()->length()
        if ($expr instanceof Expr\MethodCall
            && $expr->name instanceof Node\Identifier
            && $expr->name->toString() === 'length'
        ) {
            return $this->exprRootedAtVar($expr->var, $paramName);
        }

        // strlen($term), mb_strlen($term), iconv_strlen($term), grapheme_strlen($term)
        if ($expr instanceof Expr\FuncCall && $expr->name instanceof Node\Name) {
            $fn = strtolower(ltrim($expr->name->toString(), '\\'));
            if (in_array($fn, self::LENGTH_FUNCTIONS, true)
                && isset($expr->args[0])
                && $expr->args[0] instanceof Node\Arg
            ) {
                return $this->exprRootedAtVar($expr->args[0]->value, $paramName);
            }
        }

        return false;
    }

    private function exprRootedAtVar(Node\Expr $expr, string $paramName): bool
    {
        if ($expr instanceof Expr\Variable && $expr->name === $paramName) {
            return true;
        }
        if ($expr instanceof Expr\Cast\String_) {
            return $this->exprRootedAtVar($expr->expr, $paramName);
        }
        if ($expr instanceof Expr\MethodCall) {
            return $this->exprRootedAtVar($expr->var, $paramName);
        }
        if ($expr instanceof Expr\FuncCall
            && $expr->name instanceof Node\Name
            && in_array(strtolower(ltrim($expr->name->toString(), '\\')), ['trim', 'ltrim', 'rtrim', 'u'], true)
            && isset($expr->args[0])
            && $expr->args[0] instanceof Node\Arg
        ) {
            return $this->exprRootedAtVar($expr->args[0]->value, $paramName);
        }

        return false;
    }

    /**
     * @param array<string, int> $intConsts
     */
    private function resolveIntValue(Node\Expr $expr, array $intConsts): ?int
    {
        if ($expr instanceof Scalar\Int_) {
            return $expr->value;
        }
        if ($expr instanceof Expr\ClassConstFetch
            && $expr->class instanceof Node\Name
            && $expr->name instanceof Node\Identifier
        ) {
            $cls = strtolower(ltrim($expr->class->toString(), '\\'));
            if ($cls === 'self' || $cls === 'static') {
                return $intConsts[$expr->name->toString()] ?? null;
            }
        }

        return null;
    }

    /**
     * @return array<string, int>
     */
    private function collectClassIntConstants(Stmt\Class_ $classNode): array
    {
        $consts = [];
        foreach ($classNode->getConstants() as $constStmt) {
            foreach ($constStmt->consts as $c) {
                if ($c->value instanceof Scalar\Int_) {
                    $consts[$c->name->toString()] = $c->value->value;
                }
            }
        }

        return $consts;
    }

    // =========================================================================
    // Generic AST, Path, and Text Utilities
    // =========================================================================

    /**
     * @param list<Node\Stmt> $stmts
     * @return list<Stmt\Class_>
     */
    private function findAllClasses(array $stmts): array
    {
        $classes = [];
        foreach ($stmts as $stmt) {
            if ($stmt instanceof Stmt\Namespace_) {
                array_push($classes, ...$this->findAllClasses($stmt->stmts));
            } elseif ($stmt instanceof Stmt\Class_ && $stmt->name !== null) {
                $classes[] = $stmt;
            }
        }

        return $classes;
    }

    /**
     * @param array<string, ParsedPhpFile> $parsedPhpFiles
     * @return array<string, array{file: string, content: string, class: Stmt\Class_}>
     */
    private function indexClassesByFqcn(array $parsedPhpFiles): array
    {
        $map = [];
        foreach ($parsedPhpFiles as $parsed) {
            if ($parsed->stmts === null || $parsed->file->isPackageDeclaration) {
                continue;
            }
            foreach ($this->findAllClasses($parsed->stmts) as $classNode) {
                $fqcn = $this->classFqcn($classNode);
                if ($fqcn !== null) {
                    $map[$fqcn] = [
                        'file' => $parsed->file->relativePath,
                        'content' => $parsed->file->content,
                        'class' => $classNode,
                    ];
                }
            }
        }

        return $map;
    }

    /**
     * @param array<string, array{file: string, content: string, class: Stmt\Class_}> $classesByFqcn
     * @return array{class_fqcn: string, class: Stmt\Class_, method: Stmt\ClassMethod, file: string, content: string}|null
     */
    private function resolveClassMethodInHierarchy(array $classesByFqcn, string $classFqcn, string $methodName): ?array
    {
        $seen = [];
        $cur = ltrim($classFqcn, '\\');
        while ($cur !== '' && !isset($seen[$cur]) && isset($classesByFqcn[$cur])) {
            $seen[$cur] = true;
            $entry = $classesByFqcn[$cur];
            $method = $entry['class']->getMethod($methodName);
            if ($method !== null) {
                return [
                    'class_fqcn' => $cur,
                    'class' => $entry['class'],
                    'method' => $method,
                    'file' => $entry['file'],
                    'content' => $entry['content'],
                ];
            }
            $cur = $entry['class']->extends !== null ? ltrim($entry['class']->extends->toString(), '\\') : '';
        }

        return null;
    }

    private function classFqcn(Stmt\Class_ $classNode): ?string
    {
        if ($classNode->namespacedName !== null) {
            return ltrim($classNode->namespacedName->toString(), '\\');
        }

        return $classNode->name?->toString();
    }

    private function implementsInterface(Stmt\Class_ $classNode, string $interfaceFqcn): bool
    {
        foreach ($classNode->implements as $iface) {
            if (ltrim($iface->toString(), '\\') === $interfaceFqcn) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<Node\AttributeGroup> $attrGroups
     * @return list<Node\Attribute>
     */
    private function findAttributesByFqcn(array $attrGroups, string $fqcn): array
    {
        $matched = [];
        foreach ($attrGroups as $group) {
            foreach ($group->attrs as $attr) {
                if (ltrim($attr->name->toString(), '\\') === $fqcn) {
                    $matched[] = $attr;
                }
            }
        }

        return $matched;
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

    private function resolveEventKeyNode(?Node $node): ?string
    {
        if ($node instanceof Scalar\String_ && $node->value !== '') {
            return $node->value;
        }
        if ($node instanceof Expr\ClassConstFetch
            && $node->class instanceof Node\Name
            && $node->name instanceof Node\Identifier
            && strtolower($node->name->toString()) === 'class'
        ) {
            return ltrim($node->class->toString(), '\\');
        }

        return null;
    }

    /**
     * Parses Symfony's EventSubscriberInterface::getSubscribedEvents() value shapes:
     * - `'onEvent'`
     * - `['onEvent', 10]`
     * - `[['onEvent1', 10], ['onEvent2', -10]]`
     *
     * @return list<string>
     */
    private function extractSubscribedHandlerMethods(Node\Expr $value): array
    {
        if ($value instanceof Scalar\String_ && $value->value !== '') {
            return [$value->value];
        }
        if (!$value instanceof Expr\Array_ || $value->items === []) {
            return [];
        }

        $first = $value->items[0]->value;
        if ($first instanceof Scalar\String_ && $first->value !== '') {
            return [$first->value];
        }

        $handlers = [];
        foreach ($value->items as $item) {
            if ($item->value instanceof Expr\Array_ && isset($item->value->items[0]) && $item->value->items[0]->value instanceof Scalar\String_) {
                $name = $item->value->items[0]->value->value;
                if ($name !== '') {
                    $handlers[] = $name;
                }
            }
        }

        return array_values(array_unique($handlers));
    }

    private function firstParamClassType(Stmt\ClassMethod $method): ?string
    {
        if (!isset($method->params[0])) {
            return null;
        }

        return $this->extractClassTypeFromNode($method->params[0]->type);
    }

    private function extractClassTypeFromNode(?Node $type): ?string
    {
        if ($type instanceof Node\Name) {
            return ltrim($type->toString(), '\\');
        }
        if ($type instanceof Node\NullableType) {
            return $this->extractClassTypeFromNode($type->type);
        }
        if ($type instanceof Node\UnionType) {
            foreach ($type->types as $part) {
                $cls = $this->extractClassTypeFromNode($part);
                if ($cls !== null) {
                    return $cls;
                }
            }
        }

        return null;
    }

    private function typeNodeToString(?Node $type): ?string
    {
        if ($type === null) {
            return null;
        }
        if ($type instanceof Node\Identifier) {
            return $type->toString();
        }
        if ($type instanceof Node\Name) {
            return ltrim($type->toString(), '\\');
        }
        if ($type instanceof Node\NullableType) {
            $inner = $this->typeNodeToString($type->type);

            return $inner !== null ? ('?' . $inner) : null;
        }

        return null;
    }

    /**
     * @return array<string, string>
     */
    private function collectMethodLocalTypes(Stmt\ClassMethod $method, NodeFinder $finder): array
    {
        $types = [];
        foreach ($method->params as $param) {
            if ($param->var instanceof Expr\Variable && is_string($param->var->name)) {
                $cls = $this->extractClassTypeFromNode($param->type);
                if ($cls !== null) {
                    $types[$param->var->name] = $cls;
                }
            }
        }
        if ($method->stmts !== null) {
            /** @var list<Expr\Assign> $assigns */
            $assigns = $finder->findInstanceOf($method->stmts, Expr\Assign::class);
            foreach ($assigns as $assign) {
                if ($assign->var instanceof Expr\Variable
                    && is_string($assign->var->name)
                    && $assign->expr instanceof Expr\New_
                    && $assign->expr->class instanceof Node\Name
                ) {
                    $types[$assign->var->name] = ltrim($assign->expr->class->toString(), '\\');
                }
            }
        }

        return $types;
    }

    /**
     * @param list<Node\Stmt> $stmts
     * @return list<string>
     */
    private function collectRedirectRoutes(array $stmts, NodeFinder $finder): array
    {
        $routes = [];
        /** @var list<Expr\MethodCall> $calls */
        $calls = $finder->findInstanceOf($stmts, Expr\MethodCall::class);
        foreach ($calls as $call) {
            if ($call->var instanceof Expr\Variable
                && $call->var->name === 'this'
                && $call->name instanceof Node\Identifier
                && $call->name->toString() === 'redirectToRoute'
            ) {
                $arg = $this->findCallArg($call->args, 0, 'route');
                if ($arg !== null && $arg->value instanceof Scalar\String_) {
                    $routes[] = $arg->value->value;
                }
            }
        }

        return array_values(array_unique($routes));
    }

    /**
     * @param list<string> $allowedFqcns
     * @return array<string, true>
     */
    private function collectTypedPropertiesByFqcn(Stmt\Class_ $classNode, array $allowedFqcns): array
    {
        $props = [];
        foreach ($classNode->getProperties() as $prop) {
            $cls = $this->extractClassTypeFromNode($prop->type);
            if ($cls !== null && in_array($cls, $allowedFqcns, true)) {
                foreach ($prop->props as $p) {
                    $props[$p->name->toString()] = true;
                }
            }
        }
        $ctor = $classNode->getMethod('__construct');
        if ($ctor !== null) {
            foreach ($ctor->params as $param) {
                if ($param->flags !== 0 && $param->var instanceof Expr\Variable && is_string($param->var->name)) {
                    $cls = $this->extractClassTypeFromNode($param->type);
                    if ($cls !== null && in_array($cls, $allowedFqcns, true)) {
                        $props[$param->var->name] = true;
                    }
                }
            }
        }

        return $props;
    }

    /**
     * @param list<Node\Param> $params
     * @param list<string> $allowedFqcns
     * @return array<string, true>
     */
    private function collectTypedParamsByFqcn(array $params, array $allowedFqcns): array
    {
        $vars = [];
        foreach ($params as $param) {
            if ($param->var instanceof Expr\Variable && is_string($param->var->name)) {
                $cls = $this->extractClassTypeFromNode($param->type);
                if ($cls !== null && in_array($cls, $allowedFqcns, true)) {
                    $vars[$param->var->name] = true;
                }
            }
        }

        return $vars;
    }

    /**
     * @return array<string, string> propertyName => classFqcn
     */
    private function collectAllDependencyProperties(Stmt\Class_ $classNode, NodeFinder $finder): array
    {
        $props = [];
        foreach ($classNode->getProperties() as $prop) {
            $cls = $this->extractClassTypeFromNode($prop->type);
            if ($cls !== null) {
                foreach ($prop->props as $p) {
                    $props[$p->name->toString()] = $cls;
                }
            }
        }
        $ctor = $classNode->getMethod('__construct');
        if ($ctor !== null) {
            $ctorParamTypes = [];
            foreach ($ctor->params as $param) {
                if (!$param->var instanceof Expr\Variable || !is_string($param->var->name)) {
                    continue;
                }
                $cls = $this->extractClassTypeFromNode($param->type);
                if ($cls === null) {
                    continue;
                }
                $ctorParamTypes[$param->var->name] = $cls;
                if ($param->flags !== 0) {
                    $props[$param->var->name] = $cls;
                }
            }
            if ($ctor->stmts !== null) {
                /** @var list<Expr\Assign> $assigns */
                $assigns = $finder->findInstanceOf($ctor->stmts, Expr\Assign::class);
                foreach ($assigns as $assign) {
                    if ($assign->var instanceof Expr\PropertyFetch
                        && $assign->var->var instanceof Expr\Variable
                        && $assign->var->var->name === 'this'
                        && $assign->var->name instanceof Node\Identifier
                        && $assign->expr instanceof Expr\Variable
                        && is_string($assign->expr->name)
                        && isset($ctorParamTypes[$assign->expr->name])
                    ) {
                        $props[$assign->var->name->toString()] = $ctorParamTypes[$assign->expr->name];
                    }
                }
            }
        }

        return $props;
    }

    /**
     * @param array<string, true> $props
     * @param array<string, true> $vars
     */
    private function isReceiverInSet(Node\Expr $receiver, array $props, array $vars): bool
    {
        if ($receiver instanceof Expr\Variable && is_string($receiver->name) && isset($vars[$receiver->name])) {
            return true;
        }
        if ($receiver instanceof Expr\PropertyFetch
            && $receiver->var instanceof Expr\Variable
            && $receiver->var->name === 'this'
            && $receiver->name instanceof Node\Identifier
            && isset($props[$receiver->name->toString()])
        ) {
            return true;
        }

        return false;
    }

    /**
     * @param array<string, Node\Expr> $exprVars
     */
    private function resolveLocalVarExpr(Node\Expr $expr, array $exprVars, int $depth = 0): Node\Expr
    {
        if ($depth < 4 && $expr instanceof Expr\Variable && is_string($expr->name) && isset($exprVars[$expr->name])) {
            return $this->resolveLocalVarExpr($exprVars[$expr->name], $exprVars, $depth + 1);
        }

        return $expr;
    }

    private function isLivePropWritable(Node\Attribute $attr): bool
    {
        $arg = $this->findCallArg($attr->args, 0, 'writable');
        if ($arg === null) {
            return false;
        }
        if ($arg->value instanceof Expr\ConstFetch) {
            return strtolower($arg->value->name->toString()) === 'true';
        }
        if ($arg->value instanceof Expr\Array_) {
            return $arg->value->items !== [];
        }

        return false;
    }

    /**
     * @param array<string, array{name: string, writable: bool, type: ?string, site: Site}> $liveProps
     * @param array<string, string> $varToLiveProp
     */
    private function findReferencedLivePropInExpr(
        Node\Expr $expr,
        array $liveProps,
        array $varToLiveProp,
        NodeFinder $finder,
    ): ?string {
        /** @var list<Expr\PropertyFetch> $fetches */
        $fetches = $finder->findInstanceOf($expr, Expr\PropertyFetch::class);
        foreach ($fetches as $fetch) {
            if ($fetch->var instanceof Expr\Variable
                && $fetch->var->name === 'this'
                && $fetch->name instanceof Node\Identifier
                && isset($liveProps[$fetch->name->toString()])
            ) {
                return $fetch->name->toString();
            }
        }

        /** @var list<Expr\Variable> $vars */
        $vars = $finder->findInstanceOf($expr, Expr\Variable::class);
        foreach ($vars as $var) {
            if (is_string($var->name) && isset($varToLiveProp[$var->name])) {
                return $varToLiveProp[$var->name];
            }
        }

        return null;
    }

    private function resolveLiveComponentTemplatePath(
        SnapshotInput $snapshot,
        Node\Attribute $attr,
        string $classFqcn,
        string $shortName,
    ): ?string {
        $templateArg = $this->findCallArg($attr->args, 1, 'template');
        if ($templateArg !== null && $templateArg->value instanceof Scalar\String_) {
            return $this->resolveTemplatePath($snapshot, $templateArg->value->value);
        }

        $nameArg = $this->findCallArg($attr->args, 0, 'name');
        $componentName = ($nameArg !== null && $nameArg->value instanceof Scalar\String_ && $nameArg->value->value !== '')
            ? $nameArg->value->value
            : $shortName;

        $candidates = [
            'templates/components/' . str_replace(':', '/', $componentName) . '.html.twig',
            'templates/components/' . $shortName . '.html.twig',
        ];

        // Support sub-namespaces under Twig\Components\ (e.g. App\Twig\Components\Admin\Search).
        $marker = '\\Twig\\Components\\';
        $pos = strpos($classFqcn, $marker);
        if ($pos !== false) {
            $subPath = str_replace('\\', '/', substr($classFqcn, $pos + strlen($marker)));
            $candidates[] = 'templates/components/' . $subPath . '.html.twig';
        }

        foreach (array_values(array_unique($candidates)) as $cand) {
            if (isset($snapshot->files[$cand])) {
                return $cand;
            }
        }

        return null;
    }

    private function resolveTemplatePath(SnapshotInput $snapshot, string $rawName): ?string
    {
        $clean = ltrim(str_replace('\\', '/', trim($rawName)), '/');
        if ($clean === '') {
            return null;
        }
        if (isset($snapshot->files[$clean])) {
            return $clean;
        }
        if (isset($snapshot->files['templates/' . $clean])) {
            return 'templates/' . $clean;
        }

        $suffix = '/' . $clean;
        foreach (array_keys($snapshot->files) as $relPath) {
            if (str_ends_with($relPath, $suffix)) {
                return $relPath;
            }
        }

        return null;
    }

    /**
     * @param list<string> $twigThisMembers
     */
    private function getterMatchesTwigMembers(string $methodName, array $twigThisMembers): bool
    {
        $lowerMethod = strtolower($methodName);
        $stripped = strtolower($this->normalizeGetterToProperty($methodName));

        return in_array($lowerMethod, $twigThisMembers, true)
            || in_array($stripped, $twigThisMembers, true);
    }

    private function normalizeGetterToProperty(string $name): string
    {
        foreach (['get', 'is', 'has'] as $prefix) {
            $pLen = strlen($prefix);
            if (strlen($name) > $pLen && str_starts_with($name, $prefix) && ctype_upper($name[$pLen])) {
                return lcfirst(substr($name, $pLen));
            }
        }

        return $name;
    }

    /**
     * @param array<string, int> $ordinals
     */
    private function makeSite(string $owner, string $filePath, string $rule, Node $node, array &$ordinals): Site
    {
        $line = max(1, $node->getStartLine());
        $startPos = $node->getStartFilePos();
        $endPos = $node->getEndFilePos();
        $bytes = ($startPos >= 0 && $endPos >= $startPos) ? [$startPos, $endPos + 1] : null;

        $key = $filePath . "\0" . $owner . "\0" . $rule;
        $ordinal = $ordinals[$key] ?? 0;
        $ordinals[$key] = $ordinal + 1;

        return new Site(
            owner: $owner,
            file: $filePath,
            rule: $rule,
            line: $line,
            bytes: $bytes,
            ordinal: $ordinal,
        );
    }

    private function sliceNodeSource(Node $node, string $rawContent): ?string
    {
        $start = $node->getStartFilePos();
        $end = $node->getEndFilePos();
        if ($start < 0 || $end < $start || $end >= strlen($rawContent)) {
            return null;
        }

        return substr($rawContent, $start, $end - $start + 1);
    }

    /**
     * @return array{norm: string, map: array<int, int>|null}
     */
    private function normalizeNewlinesWithMap(string $raw): array
    {
        if (!str_contains($raw, "\r")) {
            return ['norm' => $raw, 'map' => null];
        }

        $len = strlen($raw);
        $norm = '';
        $map = [];
        $normIdx = 0;

        for ($i = 0; $i < $len; ++$i) {
            $map[$normIdx] = $i;
            if ($raw[$i] === "\r") {
                $norm .= "\n";
                ++$normIdx;
                if ($i + 1 < $len && $raw[$i + 1] === "\n") {
                    ++$i;
                }
            } else {
                $norm .= $raw[$i];
                ++$normIdx;
            }
        }
        $map[$normIdx] = $len;

        return ['norm' => $norm, 'map' => $map];
    }

    /**
     * @return array<int, int>
     */
    private function computeLineStarts(string $content): array
    {
        $starts = [1 => 0];
        $line = 1;
        $len = strlen($content);
        for ($i = 0; $i < $len; ++$i) {
            if ($content[$i] === "\n") {
                ++$line;
                $starts[$line] = $i + 1;
            }
        }

        return $starts;
    }

    private function findTwigDelimiter(string $content, int $cursor, string $delimiter): ?int
    {
        $len = strlen($content);
        $pos = $cursor;
        $dLen = strlen($delimiter);

        while ($pos <= $len - $dLen) {
            if ($pos + 1 < $len && $content[$pos] === '{' && $content[$pos + 1] === '#') {
                $endComment = strpos($content, '#}', $pos + 2);
                if ($endComment === false) {
                    return null;
                }
                $pos = $endComment + 2;
                continue;
            }
            if (substr($content, $pos, $dLen) === $delimiter) {
                return $pos;
            }
            ++$pos;
        }

        return null;
    }

    /**
     * @param string|list<string> $values
     */
    private function isTwigPunctOrOp(\Twig\Token $tok, string|array $values): bool
    {
        return $tok->test(\Twig\Token::PUNCTUATION_TYPE, $values)
            || $tok->test(\Twig\Token::OPERATOR_TYPE, $values);
    }
}
