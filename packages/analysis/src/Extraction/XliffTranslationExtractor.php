<?php

declare(strict_types=1);

namespace Minspec\Symantics\Analysis\Extraction;

use DOMDocument;
use DOMElement;
use DOMXPath;
use Minspec\Symantics\Analysis\Snapshot\SnapshotFile;
use Minspec\Symantics\Analysis\Snapshot\SnapshotInput;

/**
 * Pure XML-DOM extractor for XLIFF 1.2 and 2.0 translation catalogues (.xlf / .xliff).
 *
 * Uses PHP's DOMDocument and DOMXPath with LIBXML_NONET (never regex XML parsing),
 * preserves exact 1-based line numbers via DOMNode::getLineNo(), infers locale and
 * domain from Symfony filename conventions, and scans ICU/percent placeholders cleanly.
 */
final class XliffTranslationExtractor
{
    /**
     * @return array{available: bool, version: ?string, reason: ?string}
     */
    public static function providerStatus(): array
    {
        if (!self::isDomAvailable()) {
            return [
                'available' => false,
                'version' => null,
                'reason' => 'PHP ext-dom is not available',
            ];
        }

        return [
            'available' => true,
            'version' => '1',
            'reason' => null,
        ];
    }

    public static function isDomAvailable(): bool
    {
        return class_exists(DOMDocument::class) && class_exists(DOMXPath::class);
    }

    /**
     * @return array{
     *     units: list<XliffTranslationUnit>,
     *     diagnostics: list<array<string, mixed>>
     * }
     */
    public function extract(SnapshotInput $snapshot): array
    {
        if (!self::isDomAvailable()) {
            return [
                'units' => [],
                'diagnostics' => [],
            ];
        }

        /** @var list<XliffTranslationUnit> $units */
        $units = [];
        /** @var list<array<string, mixed>> $diagnostics */
        $diagnostics = [];

        foreach ($snapshot->files as $relPath => $file) {
            if ($file->isPackageDeclaration) {
                continue;
            }
            $lower = strtolower($relPath);
            if (!str_ends_with($lower, '.xlf') && !str_ends_with($lower, '.xliff')) {
                continue;
            }

            $this->extractFile($file, $units, $diagnostics);
        }

        return [
            'units' => $units,
            'diagnostics' => $diagnostics,
        ];
    }

    /**
     * @param list<XliffTranslationUnit> $units
     * @param list<array<string, mixed>> $diagnostics
     */
    private function extractFile(SnapshotFile $file, array &$units, array &$diagnostics): void
    {
        if (trim($file->content) === '') {
            return;
        }

        $prevInternalErrors = libxml_use_internal_errors(true);
        libxml_clear_errors();

        $dom = new DOMDocument();
        $loaded = false;
        $xmlErrors = [];
        try {
            $loaded = $dom->loadXML($file->content, LIBXML_NONET);
            $xmlErrors = libxml_get_errors();
            libxml_clear_errors();
        } finally {
            libxml_use_internal_errors($prevInternalErrors);
        }

        if (!$loaded) {
            $firstErr = $xmlErrors[0] ?? null;
            $diagnostics[] = [
                'code' => 'xliff.invalid',
                'file' => $file->relativePath,
                'line' => $firstErr !== null ? max(1, (int) $firstErr->line) : 1,
                'message' => $firstErr !== null
                    ? 'Malformed XLIFF XML: ' . trim($firstErr->message)
                    : 'Malformed XLIFF XML document.',
            ];

            return;
        }

        $meta = $this->parseFilenameMetadata($file->relativePath);
        $lineSpans = $this->computeTrimmedLineSpans($file->content);
        $xpath = new DOMXPath($dom);

        $fallbackLocale = $meta['locale'];
        if ($fallbackLocale === null) {
            $fileNodes = $xpath->query("//*[local-name()='file']");
            if ($fileNodes !== false && $fileNodes->length > 0) {
                $firstFile = $fileNodes->item(0);
                if ($firstFile instanceof DOMElement) {
                    $targetLang = trim($firstFile->getAttribute('target-language'));
                    $sourceLang = trim($firstFile->getAttribute('source-language'));
                    $fallbackLocale = $targetLang !== '' ? $targetLang : ($sourceLang !== '' ? $sourceLang : null);
                }
            }
        }

        // XLIFF 1.2: <trans-unit id="...">
        $v12Nodes = $xpath->query("//*[local-name()='trans-unit']");
        $foundV12 = false;
        if ($v12Nodes !== false) {
            foreach ($v12Nodes as $node) {
                if (!$node instanceof DOMElement) {
                    continue;
                }
                $foundV12 = true;
                $unit = $this->buildV12Unit($node, $file->relativePath, $meta['domain'], $meta['isIcu'], $fallbackLocale, $lineSpans);
                if ($unit !== null) {
                    $units[] = $unit;
                }
            }
        }

        // XLIFF 2.0: <unit id="..."><segment><source/><target/></segment></unit>
        if (!$foundV12) {
            $v20Nodes = $xpath->query("//*[local-name()='unit']");
            if ($v20Nodes !== false) {
                foreach ($v20Nodes as $node) {
                    if (!$node instanceof DOMElement) {
                        continue;
                    }
                    $unit = $this->buildV20Unit($node, $file->relativePath, $meta['domain'], $meta['isIcu'], $fallbackLocale, $lineSpans);
                    if ($unit !== null) {
                        $units[] = $unit;
                    }
                }
            }
        }
    }

    /**
     * @param array<int, array{0: int, 1: int}> $lineSpans
     */
    private function buildV12Unit(
        DOMElement $unitEl,
        string $relPath,
        string $domain,
        bool $isIcu,
        ?string $locale,
        array $lineSpans,
    ): ?XliffTranslationUnit {
        $id = trim($unitEl->getAttribute('id'));
        $unitLine = max(1, $unitEl->getLineNo());

        $sourceEl = null;
        $targetEl = null;
        foreach ($unitEl->childNodes as $child) {
            if (!$child instanceof DOMElement) {
                continue;
            }
            $local = strtolower($child->localName);
            if ($local === 'source' && $sourceEl === null) {
                $sourceEl = $child;
            } elseif ($local === 'target' && $targetEl === null) {
                $targetEl = $child;
            }
        }

        $sourceText = $sourceEl !== null ? $sourceEl->textContent : '';
        $targetText = $targetEl !== null ? $targetEl->textContent : null;
        $targetLine = $targetEl !== null ? max(1, $targetEl->getLineNo()) : null;

        $key = trim($sourceText) !== '' ? trim($sourceText) : $id;
        if ($key === '') {
            return null;
        }

        $placeholderSource = $targetText ?? $sourceText;
        $placeholders = self::extractPlaceholders($placeholderSource, $isIcu);

        return new XliffTranslationUnit(
            key: $key,
            id: $id !== '' ? $id : $key,
            source: $sourceText,
            target: $targetText,
            domain: $domain,
            isIcu: $isIcu,
            locale: $locale,
            file: $relPath,
            unitLine: $unitLine,
            targetLine: $targetLine,
            placeholders: $placeholders,
            unitBytes: $lineSpans[$unitLine] ?? null,
            targetBytes: $targetLine !== null ? ($lineSpans[$targetLine] ?? null) : null,
        );
    }

    /**
     * @param array<int, array{0: int, 1: int}> $lineSpans
     */
    private function buildV20Unit(
        DOMElement $unitEl,
        string $relPath,
        string $domain,
        bool $isIcu,
        ?string $locale,
        array $lineSpans,
    ): ?XliffTranslationUnit {
        $id = trim($unitEl->getAttribute('id'));
        $unitLine = max(1, $unitEl->getLineNo());

        $sourceEl = null;
        $targetEl = null;
        foreach ($unitEl->childNodes as $child) {
            if (!$child instanceof DOMElement) {
                continue;
            }
            if (strtolower($child->localName) === 'segment') {
                foreach ($child->childNodes as $segChild) {
                    if (!$segChild instanceof DOMElement) {
                        continue;
                    }
                    $local = strtolower($segChild->localName);
                    if ($local === 'source' && $sourceEl === null) {
                        $sourceEl = $segChild;
                    } elseif ($local === 'target' && $targetEl === null) {
                        $targetEl = $segChild;
                    }
                }
            }
        }

        $sourceText = $sourceEl !== null ? $sourceEl->textContent : '';
        $targetText = $targetEl !== null ? $targetEl->textContent : null;
        $targetLine = $targetEl !== null ? max(1, $targetEl->getLineNo()) : null;

        $key = trim($sourceText) !== '' ? trim($sourceText) : $id;
        if ($key === '') {
            return null;
        }

        $placeholderSource = $targetText ?? $sourceText;
        $placeholders = self::extractPlaceholders($placeholderSource, $isIcu);

        return new XliffTranslationUnit(
            key: $key,
            id: $id !== '' ? $id : $key,
            source: $sourceText,
            target: $targetText,
            domain: $domain,
            isIcu: $isIcu,
            locale: $locale,
            file: $relPath,
            unitLine: $unitLine,
            targetLine: $targetLine,
            placeholders: $placeholders,
            unitBytes: $lineSpans[$unitLine] ?? null,
            targetBytes: $targetLine !== null ? ($lineSpans[$targetLine] ?? null) : null,
        );
    }

    /**
     * Infers translation domain, ICU flag, and locale from Symfony filename conventions
     * such as `messages+intl-icu.en.xlf`, `validators+intl-icu.pt_BR.xlf`, or `alerts.fr.xliff`.
     *
     * @return array{domain: string, isIcu: bool, locale: ?string}
     */
    private function parseFilenameMetadata(string $relPath): array
    {
        $base = basename($relPath);
        $lower = strtolower($base);
        if (str_ends_with($lower, '.xliff')) {
            $stem = substr($base, 0, -6);
        } elseif (str_ends_with($lower, '.xlf')) {
            $stem = substr($base, 0, -4);
        } else {
            $stem = $base;
        }

        $lastDot = strrpos($stem, '.');
        if ($lastDot !== false && $lastDot > 0 && $lastDot < strlen($stem) - 1) {
            $domainPart = substr($stem, 0, $lastDot);
            $locale = substr($stem, $lastDot + 1);
        } else {
            $domainPart = $stem;
            $locale = null;
        }

        $icuSuffix = '+intl-icu';
        if (str_ends_with($domainPart, $icuSuffix)) {
            $isIcu = true;
            $domain = substr($domainPart, 0, -strlen($icuSuffix));
        } else {
            $isIcu = false;
            $domain = $domainPart;
        }

        return [
            'domain' => $domain !== '' ? $domain : 'messages',
            'isIcu' => $isIcu,
            'locale' => $locale !== '' ? $locale : null,
        ];
    }

    /**
     * Character-level scanner for ICU placeholders (`{name}` / `{name, plural, ...}`)
     * and legacy Symfony percent placeholders (`%name%`).
     *
     * @return list<string>
     */
    public static function extractPlaceholders(string $text, bool $isIcu): array
    {
        /** @var array<string, true> $found */
        $found = [];
        $len = strlen($text);
        $i = 0;

        // 1. Scan ICU brace placeholders `{name}` or `{name, ...}`.
        while ($i < $len) {
            $ch = $text[$i];
            if ($ch === '{') {
                $j = $i + 1;
                while ($j < $len && ($text[$j] === ' ' || $text[$j] === "\t")) {
                    ++$j;
                }
                $nameStart = $j;
                while ($j < $len && self::isPlaceholderChar($text[$j])) {
                    ++$j;
                }
                $name = substr($text, $nameStart, $j - $nameStart);
                while ($j < $len && ($text[$j] === ' ' || $text[$j] === "\t")) {
                    ++$j;
                }
                if ($name !== '' && $j < $len && ($text[$j] === '}' || $text[$j] === ',')) {
                    $found[$name] = true;
                }
            }
            ++$i;
        }

        // 2. For non-ICU files, also scan `%name%` placeholders.
        if (!$isIcu) {
            $i = 0;
            while ($i < $len) {
                if ($text[$i] === '%') {
                    $j = $i + 1;
                    $nameStart = $j;
                    while ($j < $len && self::isPlaceholderChar($text[$j])) {
                        ++$j;
                    }
                    $name = substr($text, $nameStart, $j - $nameStart);
                    if ($name !== '' && $j < $len && $text[$j] === '%') {
                        $found[$name] = true;
                        $i = $j + 1;
                        continue;
                    }
                }
                ++$i;
            }
        }

        $result = array_keys($found);
        sort($result, SORT_STRING);

        return $result;
    }

    private static function isPlaceholderChar(string $ch): bool
    {
        return ctype_alnum($ch) || $ch === '_' || $ch === '-' || $ch === '.';
    }

    /**
     * @return array<int, array{0: int, 1: int}>
     */
    private function computeTrimmedLineSpans(string $content): array
    {
        $spans = [];
        $lines = explode("\n", $content);
        $offset = 0;
        foreach ($lines as $idx => $rawLine) {
            $lineNo = $idx + 1;
            $lineLen = strlen($rawLine);
            $trimmedRight = rtrim($rawLine, " \t\r");
            $trimmedLeftLen = strlen($trimmedRight) - strlen(ltrim($trimmedRight, " \t"));
            $start = $offset + $trimmedLeftLen;
            $end = $offset + strlen($trimmedRight);
            if ($end > $start) {
                $spans[$lineNo] = [$start, $end];
            }
            $offset += $lineLen + 1;
        }

        return $spans;
    }
}
