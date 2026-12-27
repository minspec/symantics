<?php

declare(strict_types=1);

namespace Minspec\Symantics\Analysis\Domain;

final class Resolver
{
    public function resolve(SnapshotFacts $snapshot, SemanticKey $key): LookupResult
    {
        /** @var array<string, Site> $defSitesByKey */
        $defSitesByKey = [];
        /** @var array<string, Site> $refSitesByKey */
        $refSitesByKey = [];
        $hasDomainFacts = false;

        foreach ($snapshot->facts as $fact) {
            if ($fact->key->domain === $key->domain) {
                $hasDomainFacts = true;
            }
            if (!$fact->key->equals($key)) {
                continue;
            }
            $dedup = $fact->site->dedupKey();
            if ($fact->role === FactRole::Definition) {
                $defSitesByKey[$dedup] = $fact->site;
            } else {
                $refSitesByKey[$dedup] = $fact->site;
            }
        }

        $definitions = array_values($defSitesByKey);
        $references = array_values($refSitesByKey);
        usort($definitions, Site::compare(...));
        usort($references, Site::compare(...));

        /** @var array<string, true> $defGapSet */
        $defGapSet = [];
        /** @var array<string, true> $refGapSet */
        $refGapSet = [];

        foreach ($snapshot->gaps as $gap) {
            if ($gap->appliesTo($key->domain, FactRole::Definition)) {
                $defGapSet[$gap->code] = true;
            }
            if ($gap->appliesTo($key->domain, FactRole::Reference)) {
                $refGapSet[$gap->code] = true;
            }
        }

        if ($snapshot->declaredDomains !== []
            && !$hasDomainFacts
            && !in_array($key->domain, $snapshot->declaredDomains, true)
        ) {
            $defGapSet['domain.unavailable'] = true;
            $refGapSet['domain.unavailable'] = true;
        }

        $definitionGaps = array_keys($defGapSet);
        sort($definitionGaps, SORT_STRING);

        $referenceGaps = array_keys($refGapSet);
        sort($referenceGaps, SORT_STRING);

        if ($definitionGaps !== []) {
            $state = LookupState::Unknown;
        } elseif ($definitions === []) {
            $state = LookupState::Missing;
        } elseif (count($definitions) === 1) {
            $state = LookupState::Resolved;
        } else {
            $state = LookupState::Ambiguous;
        }

        return new LookupResult(
            scope: $snapshot->scope,
            snapshot: $snapshot->snapshot,
            key: $key,
            state: $state,
            definitions: $definitions,
            references: $references,
            definitionGaps: $definitionGaps,
            referenceGaps: $referenceGaps,
        );
    }
}
