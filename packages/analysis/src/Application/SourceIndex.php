<?php

declare(strict_types=1);

namespace Minspec\Symantics\Analysis\Application;

use Minspec\Symantics\Analysis\Domain\SnapshotFacts;
use Minspec\Symantics\Analysis\Extraction\CarrierDefinition;
use Minspec\Symantics\Analysis\Extraction\ParsedPhpFile;
use Minspec\Symantics\Analysis\Extraction\SiteBinding;
use Minspec\Symantics\Analysis\Extraction\XliffTranslationUnit;
use Minspec\Symantics\Analysis\Snapshot\SnapshotInput;

final readonly class SourceIndex
{
    /**
     * @param list<SiteBinding> $bindings
     * @param list<CarrierDefinition> $carriers
     * @param list<array<string, mixed>> $diagnostics
     * @param list<array<string, mixed>> $unavailableInputs
     * @param array<string, ParsedPhpFile> $parsedPhpFiles
     * @param list<XliffTranslationUnit> $translationUnits
     */
    public function __construct(
        public SnapshotInput $snapshotInput,
        public SnapshotFacts $snapshotFacts,
        public array $bindings,
        public array $carriers,
        public array $diagnostics,
        public array $unavailableInputs,
        public array $parsedPhpFiles = [],
        public array $translationUnits = [],
    ) {
    }

    public function findBindingAtSite(string $file, int $line, ?int $byte = null): ?SiteBinding
    {
        $normalizedFile = ltrim(str_replace('\\', '/', trim($file)), './');
        if ($normalizedFile === '') {
            return null;
        }

        /** @var list<SiteBinding> $fileBindings */
        $fileBindings = [];
        foreach ($this->bindings as $binding) {
            if ($binding->site->file === $normalizedFile) {
                $fileBindings[] = $binding;
            }
        }

        if ($fileBindings === []) {
            return null;
        }

        if ($byte !== null) {
            // 1. Strict half-open byte range containment [start, end).
            $strictMatches = [];
            foreach ($fileBindings as $binding) {
                $span = $binding->site->bytes;
                if ($span !== null && $byte >= $span[0] && $byte < $span[1]) {
                    $strictMatches[] = $binding;
                }
            }
            if ($strictMatches !== []) {
                return $this->pickBestSiteMatch($strictMatches, $line);
            }

            // 2. Inclusive end boundary fallback [start, end].
            $inclusiveMatches = [];
            foreach ($fileBindings as $binding) {
                $span = $binding->site->bytes;
                if ($span !== null && $byte >= $span[0] && $byte <= $span[1]) {
                    $inclusiveMatches[] = $binding;
                }
            }
            if ($inclusiveMatches !== []) {
                return $this->pickBestSiteMatch($inclusiveMatches, $line);
            }
        }

        // 3. Exact line match fallback.
        $lineMatches = [];
        foreach ($fileBindings as $binding) {
            if ($binding->site->line === $line) {
                $lineMatches[] = $binding;
            }
        }
        if ($lineMatches === []) {
            return null;
        }

        if ($byte !== null) {
            usort($lineMatches, static function (SiteBinding $a, SiteBinding $b) use ($byte): int {
                $distA = $a->site->bytes !== null
                    ? min(abs($byte - $a->site->bytes[0]), abs($byte - $a->site->bytes[1]))
                    : PHP_INT_MAX;
                $distB = $b->site->bytes !== null
                    ? min(abs($byte - $b->site->bytes[0]), abs($byte - $b->site->bytes[1]))
                    : PHP_INT_MAX;
                $cmp = $distA <=> $distB;

                return $cmp !== 0 ? $cmp : ($a->site->ordinal <=> $b->site->ordinal);
            });

            return $lineMatches[0];
        }

        return $this->pickBestSiteMatch($lineMatches, $line);
    }

    /**
     * @param list<SiteBinding> $candidates
     */
    private function pickBestSiteMatch(array $candidates, int $preferredLine): SiteBinding
    {
        usort($candidates, static function (SiteBinding $a, SiteBinding $b) use ($preferredLine): int {
            $aLineExact = $a->site->line === $preferredLine ? 0 : 1;
            $bLineExact = $b->site->line === $preferredLine ? 0 : 1;
            if ($aLineExact !== $bLineExact) {
                return $aLineExact <=> $bLineExact;
            }
            $aWidth = $a->site->bytes !== null ? ($a->site->bytes[1] - $a->site->bytes[0]) : PHP_INT_MAX;
            $bWidth = $b->site->bytes !== null ? ($b->site->bytes[1] - $b->site->bytes[0]) : PHP_INT_MAX;
            if ($aWidth !== $bWidth) {
                return $aWidth <=> $bWidth;
            }

            return $a->site->ordinal <=> $b->site->ordinal;
        });

        return $candidates[0];
    }
}
