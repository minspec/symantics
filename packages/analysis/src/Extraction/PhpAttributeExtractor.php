<?php

declare(strict_types=1);

namespace Minspec\Symantics\Analysis\Extraction;

use Attribute;
use Minspec\Symantics\Analysis\Domain\Fact;
use Minspec\Symantics\Analysis\Domain\FactRole;
use Minspec\Symantics\Analysis\Domain\Gap;
use Minspec\Symantics\Analysis\Domain\SemanticKey;
use Minspec\Symantics\Analysis\Domain\Site;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Scalar;
use PhpParser\Node\Stmt;

/**
 * Pure static AST extractor for PHP attribute vocabularies marked with
 * Minspec\Symantics\Attribute\Defines and Minspec\Symantics\Attribute\References.
 *
 * Pass 1 collects concrete carrier attribute signatures across workspace files
 * and declared installed package roots without reflection or code execution.
 * Pass 2 binds carrier attribute uses with strict target, repeatability,
 * positional/named argument, literal string, and value-profile checks.
 */
final class PhpAttributeExtractor
{
    private const string DEFINES_FQCN = 'Minspec\\Symantics\\Attribute\\Defines';
    private const string REFERENCES_FQCN = 'Minspec\\Symantics\\Attribute\\References';

    /**
     * @param array<string, ParsedPhpFile> $parsedFiles
     */
    public function extract(array $parsedFiles): ExtractionResult
    {
        /** @var array<string, CarrierDefinition> $carriers */
        $carriers = [];
        /** @var list<Fact> $facts */
        $facts = [];
        /** @var list<Gap> $gaps */
        $gaps = [];
        /** @var list<SiteBinding> $bindings */
        $bindings = [];
        /** @var array<string, true> $domains */
        $domains = [];
        /** @var list<array<string, mixed>> $diagnostics */
        $diagnostics = [];

        // Emit parse gaps for any syntax errors before scanning.
        foreach ($parsedFiles as $parsed) {
            foreach ($parsed->errors as $err) {
                $diagnostics[] = [
                    'code' => 'php.parse',
                    'file' => $parsed->file->relativePath,
                    'line' => $err['line'],
                    'message' => $err['message'],
                ];
                $gaps[] = new Gap('*', FactRole::Definition, 'php.parse', null, $err['message']);
                $gaps[] = new Gap('*', FactRole::Reference, 'php.parse', null, $err['message']);
            }
        }

        // Pass 1: Discover carrier attribute definitions.
        foreach ($parsedFiles as $parsed) {
            if ($parsed->stmts === null) {
                continue;
            }
            $this->discoverCarriersInStmts(
                stmts: $parsed->stmts,
                filePath: $parsed->file->relativePath,
                carriers: $carriers,
                gaps: $gaps,
                domains: $domains,
                diagnostics: $diagnostics,
            );
        }

        ksort($carriers, SORT_STRING);

        // Pass 2: Extract facts and bindings for all discovered carriers.
        /** @var array<string, int> $ordinalCounters */
        $ordinalCounters = [];

        foreach ($parsedFiles as $parsed) {
            if ($parsed->stmts === null) {
                continue;
            }
            $this->extractUsesInStmts(
                stmts: $parsed->stmts,
                filePath: $parsed->file->relativePath,
                carriers: $carriers,
                facts: $facts,
                gaps: $gaps,
                bindings: $bindings,
                diagnostics: $diagnostics,
                ordinalCounters: $ordinalCounters,
            );
        }

        $domainList = array_keys($domains);
        sort($domainList, SORT_STRING);

        return new ExtractionResult(
            facts: $facts,
            gaps: $gaps,
            carriers: array_values($carriers),
            bindings: $bindings,
            domains: $domainList,
            diagnostics: $diagnostics,
        );
    }

    /**
     * @param list<Node\Stmt> $stmts
     * @param array<string, CarrierDefinition> $carriers
     * @param list<Gap> $gaps
     * @param array<string, true> $domains
     * @param list<array<string, mixed>> $diagnostics
     */
    private function discoverCarriersInStmts(
        array $stmts,
        string $filePath,
        array &$carriers,
        array &$gaps,
        array &$domains,
        array &$diagnostics,
    ): void {
        foreach ($stmts as $stmt) {
            if ($stmt instanceof Stmt\Namespace_) {
                $this->discoverCarriersInStmts($stmt->stmts, $filePath, $carriers, $gaps, $domains, $diagnostics);
                continue;
            }

            if (!$stmt instanceof Stmt\Class_ || $stmt->name === null) {
                continue;
            }

            $fqcn = $stmt->namespacedName !== null
                ? ltrim($stmt->namespacedName->toString(), '\\')
                : $stmt->name->toString();

            $phpAttributeNode = $this->findPhpAttributeMeta($stmt->attrGroups);
            $ctor = $stmt->getMethod('__construct');

            if ($ctor === null) {
                continue;
            }

            $hasAnyMarker = $this->constructorHasAnyMarker($ctor);
            if (!$hasAnyMarker) {
                continue;
            }

            if ($phpAttributeNode === null || $stmt->isAbstract()) {
                $diagnostics[] = [
                    'code' => 'carrier.invalid',
                    'file' => $filePath,
                    'line' => $stmt->getStartLine(),
                    'carrier' => $fqcn,
                    'message' => sprintf('Class %s declares marker parameters but is not a concrete #[Attribute] class.', $fqcn),
                ];
                $this->emitCarrierInvalidGapsForConstructor($ctor, $gaps);
                continue;
            }

            if (!$ctor->isPublic()) {
                $diagnostics[] = [
                    'code' => 'carrier.invalid',
                    'file' => $filePath,
                    'line' => $ctor->getStartLine(),
                    'carrier' => $fqcn,
                    'message' => sprintf('Carrier %s constructor must be public.', $fqcn),
                ];
                $this->emitCarrierInvalidGapsForConstructor($ctor, $gaps);
                continue;
            }

            $targetFlags = $this->resolveAttributeTargetFlags($phpAttributeNode, $filePath, $fqcn, $diagnostics);
            $repeatable = ($targetFlags & Attribute::IS_REPEATABLE) !== 0;

            /** @var array<string, CarrierSlot> $slotsByName */
            $slotsByName = [];
            /** @var array<int, CarrierSlot> $slotsByPosition */
            $slotsByPosition = [];
            /** @var list<array{name: string, position: int, required: bool}> $allParameters */
            $allParameters = [];

            foreach ($ctor->params as $position => $param) {
                if (!$param->var instanceof Expr\Variable || !is_string($param->var->name)) {
                    continue;
                }
                $paramName = $param->var->name;
                $allParameters[] = [
                    'name' => $paramName,
                    'position' => $position,
                    'required' => $param->default === null && !$param->variadic,
                ];

                $markers = $this->collectParamMarkers($param->attrGroups);
                if ($markers === []) {
                    continue;
                }

                if (count($markers) > 1) {
                    $diagnostics[] = [
                        'code' => 'marker.invalid',
                        'file' => $filePath,
                        'line' => $param->getStartLine(),
                        'carrier' => $fqcn,
                        'parameter' => '$' . $paramName,
                        'message' => sprintf('Parameter %s::$%s has multiple/conflicting Symantics markers.', $fqcn, $paramName),
                    ];
                    foreach ($markers as $m) {
                        $dom = $this->extractMarkerDomainLiteral($m['attr']);
                        $gaps[] = new Gap($dom !== null && SemanticKey::isValidDomain($dom) ? $dom : '*', $m['role'], 'marker.invalid');
                    }
                    continue;
                }

                $marker = $markers[0];
                $role = $marker['role'];
                $domain = $this->extractMarkerDomainLiteral($marker['attr']);

                if ($domain === null || !SemanticKey::isValidDomain($domain)) {
                    $diagnostics[] = [
                        'code' => 'marker.invalid',
                        'file' => $filePath,
                        'line' => $marker['attr']->getStartLine(),
                        'carrier' => $fqcn,
                        'parameter' => '$' . $paramName,
                        'message' => sprintf('Marker on %s::$%s has missing or invalid domain syntax.', $fqcn, $paramName),
                    ];
                    $gaps[] = new Gap('*', $role, 'marker.invalid');
                    continue;
                }

                if ($role === FactRole::Definition && SemanticKey::isReservedFrameworkDomain($domain)) {
                    $diagnostics[] = [
                        'code' => 'marker.invalid',
                        'file' => $filePath,
                        'line' => $marker['attr']->getStartLine(),
                        'carrier' => $fqcn,
                        'parameter' => '$' . $paramName,
                        'domain' => $domain,
                        'message' => sprintf('User carrier %s::$%s cannot define reserved framework domain "%s".', $fqcn, $paramName, $domain),
                    ];
                    $gaps[] = new Gap($domain, FactRole::Definition, 'marker.invalid');
                    continue;
                }

                $isSimpleStringType = $param->type instanceof Node\Identifier
                    && strtolower($param->type->toString()) === 'string';

                if (!$isSimpleStringType || $param->default !== null || $param->byRef || $param->variadic) {
                    $diagnostics[] = [
                        'code' => 'marker.invalid',
                        'file' => $filePath,
                        'line' => $param->getStartLine(),
                        'carrier' => $fqcn,
                        'parameter' => '$' . $paramName,
                        'domain' => $domain,
                        'message' => sprintf(
                            'Marked parameter %s::$%s must be a required, by-value, non-variadic string.',
                            $fqcn,
                            $paramName,
                        ),
                    ];
                    $gaps[] = new Gap($domain, $role, 'marker.invalid');
                    continue;
                }

                $slot = new CarrierSlot(
                    parameterName: $paramName,
                    position: $position,
                    role: $role,
                    domain: $domain,
                    rule: 'attribute:' . $fqcn . '::$' . $paramName,
                );
                $slotsByName[$paramName] = $slot;
                $slotsByPosition[$position] = $slot;
                $domains[$domain] = true;
            }

            if ($slotsByPosition === []) {
                continue;
            }

            $carriers[$fqcn] = new CarrierDefinition(
                fqcn: $fqcn,
                file: $filePath,
                line: $stmt->getStartLine(),
                targetFlags: $targetFlags,
                repeatable: $repeatable,
                slotsByName: $slotsByName,
                slotsByPosition: $slotsByPosition,
                allParameters: $allParameters,
            );
        }
    }

    /**
     * @param list<Node\Stmt> $stmts
     * @param array<string, CarrierDefinition> $carriers
     * @param list<Fact> $facts
     * @param list<Gap> $gaps
     * @param list<SiteBinding> $bindings
     * @param list<array<string, mixed>> $diagnostics
     * @param array<string, int> $ordinalCounters
     */
    private function extractUsesInStmts(
        array $stmts,
        string $filePath,
        array $carriers,
        array &$facts,
        array &$gaps,
        array &$bindings,
        array &$diagnostics,
        array &$ordinalCounters,
    ): void {
        foreach ($stmts as $stmt) {
            if ($stmt instanceof Stmt\Namespace_) {
                $this->extractUsesInStmts(
                    $stmt->stmts,
                    $filePath,
                    $carriers,
                    $facts,
                    $gaps,
                    $bindings,
                    $diagnostics,
                    $ordinalCounters,
                );
                continue;
            }

            if ($stmt instanceof Stmt\ClassLike && $stmt->name !== null) {
                $classFqcn = $stmt->namespacedName !== null
                    ? ltrim($stmt->namespacedName->toString(), '\\')
                    : $stmt->name->toString();

                $this->processTargetAttributes(
                    attrGroups: $stmt->attrGroups,
                    targetFlag: Attribute::TARGET_CLASS,
                    owner: $classFqcn,
                    filePath: $filePath,
                    carriers: $carriers,
                    facts: $facts,
                    gaps: $gaps,
                    bindings: $bindings,
                    diagnostics: $diagnostics,
                    ordinalCounters: $ordinalCounters,
                );

                foreach ($stmt->stmts as $member) {
                    if ($member instanceof Stmt\ClassMethod) {
                        $methodOwner = $classFqcn . '::' . $member->name->toString();
                        $this->processTargetAttributes(
                            attrGroups: $member->attrGroups,
                            targetFlag: Attribute::TARGET_METHOD,
                            owner: $methodOwner,
                            filePath: $filePath,
                            carriers: $carriers,
                            facts: $facts,
                            gaps: $gaps,
                            bindings: $bindings,
                            diagnostics: $diagnostics,
                            ordinalCounters: $ordinalCounters,
                        );
                        foreach ($member->params as $param) {
                            $pName = $param->var instanceof Expr\Variable && is_string($param->var->name)
                                ? $param->var->name
                                : 'param';
                            $this->processTargetAttributes(
                                attrGroups: $param->attrGroups,
                                targetFlag: Attribute::TARGET_PARAMETER,
                                owner: $methodOwner . '($' . $pName . ')',
                                filePath: $filePath,
                                carriers: $carriers,
                                facts: $facts,
                                gaps: $gaps,
                                bindings: $bindings,
                                diagnostics: $diagnostics,
                                ordinalCounters: $ordinalCounters,
                            );
                        }
                    } elseif ($member instanceof Stmt\Property) {
                        foreach ($member->props as $propItem) {
                            $this->processTargetAttributes(
                                attrGroups: $member->attrGroups,
                                targetFlag: Attribute::TARGET_PROPERTY,
                                owner: $classFqcn . '::$' . $propItem->name->toString(),
                                filePath: $filePath,
                                carriers: $carriers,
                                facts: $facts,
                                gaps: $gaps,
                                bindings: $bindings,
                                diagnostics: $diagnostics,
                                ordinalCounters: $ordinalCounters,
                            );
                        }
                    } elseif ($member instanceof Stmt\ClassConst) {
                        foreach ($member->consts as $constItem) {
                            $this->processTargetAttributes(
                                attrGroups: $member->attrGroups,
                                targetFlag: Attribute::TARGET_CLASS_CONSTANT,
                                owner: $classFqcn . '::' . $constItem->name->toString(),
                                filePath: $filePath,
                                carriers: $carriers,
                                facts: $facts,
                                gaps: $gaps,
                                bindings: $bindings,
                                diagnostics: $diagnostics,
                                ordinalCounters: $ordinalCounters,
                            );
                        }
                    }
                }
                continue;
            }

            if ($stmt instanceof Stmt\Function_) {
                $funcFqcn = $stmt->namespacedName !== null
                    ? ltrim($stmt->namespacedName->toString(), '\\')
                    : $stmt->name->toString();
                $this->processTargetAttributes(
                    attrGroups: $stmt->attrGroups,
                    targetFlag: Attribute::TARGET_FUNCTION,
                    owner: $funcFqcn,
                    filePath: $filePath,
                    carriers: $carriers,
                    facts: $facts,
                    gaps: $gaps,
                    bindings: $bindings,
                    diagnostics: $diagnostics,
                    ordinalCounters: $ordinalCounters,
                );
                foreach ($stmt->params as $param) {
                    $pName = $param->var instanceof Expr\Variable && is_string($param->var->name)
                        ? $param->var->name
                        : 'param';
                    $this->processTargetAttributes(
                        attrGroups: $param->attrGroups,
                        targetFlag: Attribute::TARGET_PARAMETER,
                        owner: $funcFqcn . '($' . $pName . ')',
                        filePath: $filePath,
                        carriers: $carriers,
                        facts: $facts,
                        gaps: $gaps,
                        bindings: $bindings,
                        diagnostics: $diagnostics,
                        ordinalCounters: $ordinalCounters,
                    );
                }
            }
        }
    }

    /**
     * @param list<Node\AttributeGroup> $attrGroups
     * @param array<string, CarrierDefinition> $carriers
     * @param list<Fact> $facts
     * @param list<Gap> $gaps
     * @param list<SiteBinding> $bindings
     * @param list<array<string, mixed>> $diagnostics
     * @param array<string, int> $ordinalCounters
     */
    private function processTargetAttributes(
        array $attrGroups,
        int $targetFlag,
        string $owner,
        string $filePath,
        array $carriers,
        array &$facts,
        array &$gaps,
        array &$bindings,
        array &$diagnostics,
        array &$ordinalCounters,
    ): void {
        /** @var array<string, int> $seenCounts */
        $seenCounts = [];

        foreach ($attrGroups as $group) {
            foreach ($group->attrs as $attr) {
                $attrName = ltrim($attr->name->toString(), '\\');
                if (!isset($carriers[$attrName])) {
                    continue;
                }

                $carrier = $carriers[$attrName];
                $seenCounts[$attrName] = ($seenCounts[$attrName] ?? 0) + 1;

                if (($carrier->targetFlags & $targetFlag) === 0) {
                    $diagnostics[] = [
                        'code' => 'carrier.target_or_repeat',
                        'file' => $filePath,
                        'line' => $attr->getStartLine(),
                        'owner' => $owner,
                        'carrier' => $carrier->fqcn,
                        'message' => sprintf('Carrier %s is not allowed on this target (%s).', $carrier->fqcn, $owner),
                    ];
                    $this->emitGapForAllCarrierSlots($carrier, 'carrier.target_or_repeat', $gaps);
                    continue;
                }

                if ($seenCounts[$attrName] > 1 && !$carrier->repeatable) {
                    $diagnostics[] = [
                        'code' => 'carrier.target_or_repeat',
                        'file' => $filePath,
                        'line' => $attr->getStartLine(),
                        'owner' => $owner,
                        'carrier' => $carrier->fqcn,
                        'message' => sprintf('Non-repeatable carrier %s used multiple times on %s.', $carrier->fqcn, $owner),
                    ];
                    $this->emitGapForAllCarrierSlots($carrier, 'carrier.target_or_repeat', $gaps);
                    continue;
                }

                $bound = $this->bindArguments($carrier, $attr, $filePath, $owner, $gaps, $diagnostics);
                if ($bound === null) {
                    continue;
                }

                foreach ($carrier->slotsByPosition as $slot) {
                    if (!isset($bound[$slot->parameterName])) {
                        $gaps[] = new Gap($slot->domain, $slot->role, 'argument.invalid');
                        continue;
                    }

                    $entry = $bound[$slot->parameterName];
                    $valueExpr = $entry['arg']->value;
                    $site = $this->makeSite(
                        owner: $owner,
                        filePath: $filePath,
                        rule: $slot->rule,
                        node: $valueExpr,
                        ordinalCounters: $ordinalCounters,
                    );

                    if (!$valueExpr instanceof Scalar\String_) {
                        $diagnostics[] = [
                            'code' => 'value.nonliteral',
                            'file' => $filePath,
                            'line' => $site->line,
                            'owner' => $owner,
                            'carrier' => $carrier->fqcn,
                            'slot' => '$' . $slot->parameterName,
                            'message' => sprintf(
                                'Non-literal argument passed to %s::$%s on %s.',
                                $carrier->fqcn,
                                $slot->parameterName,
                                $owner,
                            ),
                        ];
                        $gaps[] = new Gap($slot->domain, $slot->role, 'value.nonliteral', $site);
                        continue;
                    }

                    $literalValue = $valueExpr->value;
                    if (!SemanticKey::isValidValue($literalValue)) {
                        $diagnostics[] = [
                            'code' => 'value.outside_profile',
                            'file' => $filePath,
                            'line' => $site->line,
                            'owner' => $owner,
                            'carrier' => $carrier->fqcn,
                            'slot' => '$' . $slot->parameterName,
                            'message' => sprintf(
                                'String literal violates v1 semantic value profile on %s::$%s.',
                                $carrier->fqcn,
                                $slot->parameterName,
                            ),
                        ];
                        $gaps[] = new Gap($slot->domain, $slot->role, 'value.outside_profile', $site);
                        continue;
                    }

                    $key = new SemanticKey($slot->domain, $literalValue);
                    $facts[] = new Fact(key: $key, role: $slot->role, site: $site);
                    $bindings[] = new SiteBinding(
                        key: $key,
                        role: $slot->role,
                        site: $site,
                        carrier: $carrier->fqcn,
                        slot: '$' . $slot->parameterName,
                        argumentKind: $entry['kind'],
                        rulePath: [$slot->rule],
                    );
                }
            }
        }
    }

    /**
     * @param list<Gap> $gaps
     * @param list<array<string, mixed>> $diagnostics
     * @return array<string, array{arg: Node\Arg, kind: string}>|null
     */
    private function bindArguments(
        CarrierDefinition $carrier,
        Node\Attribute $attr,
        string $filePath,
        string $owner,
        array &$gaps,
        array &$diagnostics,
    ): ?array {
        /** @var array<int, array{name: string, position: int, required: bool}> $paramByPos */
        $paramByPos = [];
        /** @var array<string, array{name: string, position: int, required: bool}> $paramByName */
        $paramByName = [];
        foreach ($carrier->allParameters as $param) {
            $paramByPos[$param['position']] = $param;
            $paramByName[$param['name']] = $param;
        }

        /** @var array<string, array{arg: Node\Arg, kind: string}> $bound */
        $bound = [];
        $seenNamed = false;
        $positionalIndex = 0;

        foreach ($attr->args as $arg) {
            if ($arg->unpack) {
                $diagnostics[] = [
                    'code' => 'argument.invalid',
                    'file' => $filePath,
                    'line' => $arg->getStartLine(),
                    'owner' => $owner,
                    'carrier' => $carrier->fqcn,
                    'message' => sprintf('Argument unpacking is unsupported on carrier %s.', $carrier->fqcn),
                ];
                $this->emitGapForAllCarrierSlots($carrier, 'argument.invalid', $gaps);

                return null;
            }

            if ($arg->name === null) {
                if ($seenNamed) {
                    $diagnostics[] = [
                        'code' => 'argument.invalid',
                        'file' => $filePath,
                        'line' => $arg->getStartLine(),
                        'owner' => $owner,
                        'carrier' => $carrier->fqcn,
                        'message' => sprintf('Positional argument cannot follow named argument on carrier %s.', $carrier->fqcn),
                    ];
                    $this->emitGapForAllCarrierSlots($carrier, 'argument.invalid', $gaps);

                    return null;
                }
                if (!isset($paramByPos[$positionalIndex])) {
                    $diagnostics[] = [
                        'code' => 'argument.invalid',
                        'file' => $filePath,
                        'line' => $arg->getStartLine(),
                        'owner' => $owner,
                        'carrier' => $carrier->fqcn,
                        'message' => sprintf('Too many positional arguments for carrier %s.', $carrier->fqcn),
                    ];
                    $this->emitGapForAllCarrierSlots($carrier, 'argument.invalid', $gaps);

                    return null;
                }
                $paramName = $paramByPos[$positionalIndex]['name'];
                $bound[$paramName] = ['arg' => $arg, 'kind' => 'positional'];
                ++$positionalIndex;
            } else {
                $seenNamed = true;
                $paramName = $arg->name->toString();
                if (!isset($paramByName[$paramName])) {
                    $diagnostics[] = [
                        'code' => 'argument.invalid',
                        'file' => $filePath,
                        'line' => $arg->getStartLine(),
                        'owner' => $owner,
                        'carrier' => $carrier->fqcn,
                        'message' => sprintf('Unknown named argument "%s" on carrier %s.', $paramName, $carrier->fqcn),
                    ];
                    $this->emitGapForAllCarrierSlots($carrier, 'argument.invalid', $gaps);

                    return null;
                }
                if (isset($bound[$paramName])) {
                    $diagnostics[] = [
                        'code' => 'argument.invalid',
                        'file' => $filePath,
                        'line' => $arg->getStartLine(),
                        'owner' => $owner,
                        'carrier' => $carrier->fqcn,
                        'message' => sprintf('Duplicate binding for parameter "$%s" on carrier %s.', $paramName, $carrier->fqcn),
                    ];
                    $this->emitGapForAllCarrierSlots($carrier, 'argument.invalid', $gaps);

                    return null;
                }
                $bound[$paramName] = ['arg' => $arg, 'kind' => 'named'];
            }
        }

        foreach ($carrier->allParameters as $param) {
            if ($param['required'] && !isset($bound[$param['name']])) {
                $diagnostics[] = [
                    'code' => 'argument.invalid',
                    'file' => $filePath,
                    'line' => $attr->getStartLine(),
                    'owner' => $owner,
                    'carrier' => $carrier->fqcn,
                    'message' => sprintf('Missing required argument "$%s" on carrier %s.', $param['name'], $carrier->fqcn),
                ];
                $this->emitGapForAllCarrierSlots($carrier, 'argument.invalid', $gaps);

                return null;
            }
        }

        return $bound;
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
     * @param list<Node\AttributeGroup> $attrGroups
     */
    private function findPhpAttributeMeta(array $attrGroups): ?Node\Attribute
    {
        foreach ($attrGroups as $group) {
            foreach ($group->attrs as $attr) {
                $name = ltrim($attr->name->toString(), '\\');
                if (strtolower($name) === 'attribute') {
                    return $attr;
                }
            }
        }

        return null;
    }

    private function constructorHasAnyMarker(Stmt\ClassMethod $ctor): bool
    {
        foreach ($ctor->params as $param) {
            if ($this->collectParamMarkers($param->attrGroups) !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<Node\AttributeGroup> $attrGroups
     * @return list<array{role: FactRole, attr: Node\Attribute}>
     */
    private function collectParamMarkers(array $attrGroups): array
    {
        $markers = [];
        foreach ($attrGroups as $group) {
            foreach ($group->attrs as $attr) {
                $name = ltrim($attr->name->toString(), '\\');
                if ($name === self::DEFINES_FQCN) {
                    $markers[] = ['role' => FactRole::Definition, 'attr' => $attr];
                } elseif ($name === self::REFERENCES_FQCN) {
                    $markers[] = ['role' => FactRole::Reference, 'attr' => $attr];
                }
            }
        }

        return $markers;
    }

    private function extractMarkerDomainLiteral(Node\Attribute $attr): ?string
    {
        if (count($attr->args) !== 1) {
            return null;
        }
        $arg = $attr->args[0];
        if ($arg->unpack) {
            return null;
        }
        if ($arg->name !== null && $arg->name->toString() !== 'domain') {
            return null;
        }
        if (!$arg->value instanceof Scalar\String_) {
            return null;
        }

        return $arg->value->value;
    }

    /**
     * @param list<array<string, mixed>> $diagnostics
     */
    private function resolveAttributeTargetFlags(
        Node\Attribute $attr,
        string $filePath,
        string $carrierFqcn,
        array &$diagnostics,
    ): int {
        if ($attr->args === []) {
            return Attribute::TARGET_ALL;
        }
        $arg = $attr->args[0];
        if ($arg->name !== null && $arg->name->toString() !== 'flags') {
            return Attribute::TARGET_ALL;
        }
        $flags = $this->evaluateAttributeFlagsExpr($arg->value);
        if ($flags === null) {
            $diagnostics[] = [
                'code' => 'carrier.invalid',
                'file' => $filePath,
                'line' => $attr->getStartLine(),
                'carrier' => $carrierFqcn,
                'message' => sprintf('Unable to statically evaluate #[Attribute] flags on %s.', $carrierFqcn),
            ];

            return Attribute::TARGET_ALL;
        }

        return $flags;
    }

    private function evaluateAttributeFlagsExpr(Expr $expr): ?int
    {
        if ($expr instanceof Scalar\Int_) {
            return $expr->value;
        }
        if ($expr instanceof Expr\ClassConstFetch
            && $expr->class instanceof Node\Name
            && strtolower(ltrim($expr->class->toString(), '\\')) === 'attribute'
            && $expr->name instanceof Node\Identifier
        ) {
            return match ($expr->name->toString()) {
                'TARGET_CLASS' => Attribute::TARGET_CLASS,
                'TARGET_FUNCTION' => Attribute::TARGET_FUNCTION,
                'TARGET_METHOD' => Attribute::TARGET_METHOD,
                'TARGET_PROPERTY' => Attribute::TARGET_PROPERTY,
                'TARGET_CLASS_CONSTANT' => Attribute::TARGET_CLASS_CONSTANT,
                'TARGET_PARAMETER' => Attribute::TARGET_PARAMETER,
                'TARGET_ALL' => Attribute::TARGET_ALL,
                'IS_REPEATABLE' => Attribute::IS_REPEATABLE,
                default => null,
            };
        }
        if ($expr instanceof Expr\BinaryOp\BitwiseOr) {
            $left = $this->evaluateAttributeFlagsExpr($expr->left);
            $right = $this->evaluateAttributeFlagsExpr($expr->right);

            return ($left !== null && $right !== null) ? ($left | $right) : null;
        }
        if ($expr instanceof Expr\BinaryOp\BitwiseAnd) {
            $left = $this->evaluateAttributeFlagsExpr($expr->left);
            $right = $this->evaluateAttributeFlagsExpr($expr->right);

            return ($left !== null && $right !== null) ? ($left & $right) : null;
        }
        if ($expr instanceof Expr\BinaryOp\BitwiseXor) {
            $left = $this->evaluateAttributeFlagsExpr($expr->left);
            $right = $this->evaluateAttributeFlagsExpr($expr->right);

            return ($left !== null && $right !== null) ? ($left ^ $right) : null;
        }
        if ($expr instanceof Expr\BitwiseNot) {
            $inner = $this->evaluateAttributeFlagsExpr($expr->expr);

            return $inner !== null ? ~$inner : null;
        }

        return null;
    }

    /**
     * @param list<Gap> $gaps
     */
    private function emitCarrierInvalidGapsForConstructor(Stmt\ClassMethod $ctor, array &$gaps): void
    {
        foreach ($ctor->params as $param) {
            foreach ($this->collectParamMarkers($param->attrGroups) as $marker) {
                $dom = $this->extractMarkerDomainLiteral($marker['attr']);
                $gaps[] = new Gap(
                    domain: ($dom !== null && SemanticKey::isValidDomain($dom)) ? $dom : '*',
                    role: $marker['role'],
                    code: 'carrier.invalid',
                );
            }
        }
    }

    /**
     * @param list<Gap> $gaps
     */
    private function emitGapForAllCarrierSlots(CarrierDefinition $carrier, string $code, array &$gaps): void
    {
        foreach ($carrier->slotsByPosition as $slot) {
            $gaps[] = new Gap($slot->domain, $slot->role, $code);
        }
    }
}
