<?php

declare(strict_types=1);

namespace Minspec\Symantics\Analysis\Extraction;

use Minspec\Symantics\Analysis\Domain\Fact;
use Minspec\Symantics\Analysis\Domain\FactRole;
use Minspec\Symantics\Analysis\Domain\Gap;
use Minspec\Symantics\Analysis\Domain\SemanticKey;
use Minspec\Symantics\Analysis\Domain\Site;
use Minspec\Symantics\Analysis\Snapshot\SnapshotFile;
use Minspec\Symantics\Analysis\Snapshot\SnapshotInput;

/**
 * Optional Twig template route reference extractor (domain: symfony.route).
 *
 * Checks availability of twig/twig at runtime via class_exists() so
 * minspec/symantics-analysis never requires twig/twig as a hard dependency.
 * When available, uses real Twig tokenization (\Twig\Environment::tokenize)
 * and raw-byte literal span tracking (zero regex code matching).
 */
final class TwigTemplateExtractor
{
    /**
     * @return array{available: bool, version: ?string, reason: ?string}
     */
    public static function providerStatus(bool $enabled): array
    {
        if (!$enabled) {
            return [
                'available' => false,
                'version' => null,
                'reason' => 'Disabled in configuration',
            ];
        }

        if (!self::isTwigInstalled()) {
            return [
                'available' => false,
                'version' => null,
                'reason' => 'twig/twig is not installed',
            ];
        }

        $version = defined(\Twig\Environment::class . '::VERSION')
            ? (string) constant(\Twig\Environment::class . '::VERSION')
            : 'installed';

        return [
            'available' => true,
            'version' => $version,
            'reason' => null,
        ];
    }

    public static function isTwigInstalled(): bool
    {
        return class_exists(\Twig\Environment::class)
            && class_exists(\Twig\Loader\ArrayLoader::class)
            && class_exists(\Twig\Source::class)
            && class_exists(\Twig\Token::class);
    }

    public function extract(SnapshotInput $snapshot, bool $enabled): ExtractionResult
    {
        /** @var list<SnapshotFile> $twigFiles */
        $twigFiles = [];
        foreach ($snapshot->files as $relPath => $file) {
            if ($file->isPackageDeclaration) {
                continue;
            }
            if (str_ends_with(strtolower($relPath), '.twig')) {
                $twigFiles[] = $file;
            }
        }

        if ($twigFiles === []) {
            return new ExtractionResult();
        }

        if (!$enabled || !self::isTwigInstalled()) {
            $reason = !$enabled ? 'Disabled in configuration' : 'twig/twig is not installed';
            $unavailable = [];
            foreach ($twigFiles as $file) {
                $unavailable[] = [
                    'path' => $file->relativePath,
                    'provider' => 'twig',
                    'code' => 'twig.unavailable',
                    'reason' => $reason,
                ];
            }

            return new ExtractionResult(
                facts: [],
                gaps: [new Gap(SymfonyRouteExtractor::DOMAIN, FactRole::Reference, 'twig.unavailable', null, $reason)],
                carriers: [],
                bindings: [],
                domains: [],
                diagnostics: [],
                unavailableInputs: $unavailable,
            );
        }

        $twigEnv = new \Twig\Environment(new \Twig\Loader\ArrayLoader([]));

        /** @var list<Fact> $facts */
        $facts = [];
        /** @var list<Gap> $gaps */
        $gaps = [];
        /** @var list<SiteBinding> $bindings */
        $bindings = [];
        /** @var list<array<string, mixed>> $diagnostics */
        $diagnostics = [];
        /** @var array<string, int> $ordinalCounters */
        $ordinalCounters = [];

        foreach ($twigFiles as $file) {
            $this->extractTemplate(
                env: $twigEnv,
                file: $file,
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
            domains: [],
            diagnostics: $diagnostics,
            unavailableInputs: [],
        );
    }

    /**
     * @param list<Fact> $facts
     * @param list<Gap> $gaps
     * @param list<SiteBinding> $bindings
     * @param list<array<string, mixed>> $diagnostics
     * @param array<string, int> $ordinalCounters
     */
    private function extractTemplate(
        \Twig\Environment $env,
        SnapshotFile $file,
        array &$facts,
        array &$gaps,
        array &$bindings,
        array &$diagnostics,
        array &$ordinalCounters,
    ): void {
        try {
            $stream = $env->tokenize(new \Twig\Source($file->content, $file->relativePath));
        } catch (\Twig\Error\SyntaxError $e) {
            $line = max(1, $e->getTemplateLine());
            $site = new Site(
                owner: $file->relativePath,
                file: $file->relativePath,
                rule: 'twig:parse',
                line: $line,
                bytes: null,
                ordinal: 0,
            );
            $diagnostics[] = [
                'code' => 'twig.dynamic',
                'file' => $file->relativePath,
                'line' => $line,
                'message' => 'Twig tokenization error: ' . $e->getRawMessage(),
            ];
            $gaps[] = new Gap(SymfonyRouteExtractor::DOMAIN, FactRole::Reference, 'twig.dynamic', $site, $e->getRawMessage());

            return;
        }

        /** @var list<\Twig\Token> $tokens */
        $tokens = [];
        while (!$stream->isEOF()) {
            $tokens[] = $stream->next();
        }

        $content = $file->content;
        $lineStarts = $this->computeLineStarts($content);
        $byteCursor = 0;
        $tokenCount = count($tokens);

        for ($i = 0; $i < $tokenCount; ++$i) {
            $tok = $tokens[$i];

            if ($tok->test(\Twig\Token::VAR_START_TYPE)) {
                $byteCursor = $this->advancePastTwigOpener($content, max($byteCursor, $lineStarts[$tok->getLine()] ?? 0), '{{');
                continue;
            }
            if ($tok->test(\Twig\Token::BLOCK_START_TYPE)) {
                $byteCursor = $this->advancePastTwigOpener($content, max($byteCursor, $lineStarts[$tok->getLine()] ?? 0), '{%');
                continue;
            }

            if (!$tok->test(\Twig\Token::NAME_TYPE)) {
                continue;
            }

            $fnName = (string) $tok->getValue();
            if ($fnName !== 'path' && $fnName !== 'url') {
                continue;
            }

            // Must be followed by '(' token (OPERATOR_TYPE in Twig 3.21+/4, PUNCTUATION_TYPE in older Twig).
            if (!isset($tokens[$i + 1]) || !$this->isPunctOrOp($tokens[$i + 1], '(')) {
                continue;
            }

            // Reject method calls (obj.path), filters (x|path), and macro definitions (macro path).
            if ($i > 0) {
                $prev = $tokens[$i - 1];
                if ($this->isPunctOrOp($prev, ['.', '|'])) {
                    continue;
                }
                if ($prev->test(\Twig\Token::NAME_TYPE, ['macro', 'import', 'from'])) {
                    continue;
                }
            }

            $rule = 'twig:' . $fnName;
            $callLine = max(1, $tok->getLine());
            $byteCursor = $this->advancePastFunctionCallOpen(
                $content,
                max($byteCursor, $lineStarts[$callLine] ?? 0),
                $fnName,
            );

            // Slice tokens inside (...) respecting nested (), [], {}.
            $argGroups = $this->extractCallArgumentTokenGroups($tokens, $i + 2);
            $routeArgTokens = $this->selectRouteArgumentTokens($argGroups);

            if ($routeArgTokens === null || $routeArgTokens === []) {
                $site = $this->makeGapSite($file->relativePath, $rule, $callLine, $ordinalCounters);
                $diagnostics[] = [
                    'code' => 'twig.dynamic',
                    'file' => $file->relativePath,
                    'line' => $callLine,
                    'message' => sprintf('Missing route argument in Twig %s() call.', $fnName),
                ];
                $gaps[] = new Gap(SymfonyRouteExtractor::DOMAIN, FactRole::Reference, 'twig.dynamic', $site);
                continue;
            }

            // Check if the selected route argument is a pure single STRING_TYPE literal.
            $argKind = 'call_arg';
            $valueTokens = $routeArgTokens;
            if (count($valueTokens) >= 3
                && $valueTokens[0]->test(\Twig\Token::NAME_TYPE, 'name')
                && (
                    $valueTokens[1]->test(\Twig\Token::OPERATOR_TYPE, '=')
                    || $valueTokens[1]->test(\Twig\Token::PUNCTUATION_TYPE, ':')
                )
            ) {
                $argKind = 'named';
                $valueTokens = array_slice($valueTokens, 2);
            }

            if (count($valueTokens) === 1 && $valueTokens[0]->test(\Twig\Token::STRING_TYPE)) {
                $strTok = $valueTokens[0];
                $literalVal = (string) $strTok->getValue();
                $strLine = max(1, $strTok->getLine());
                $searchFrom = max($byteCursor, $lineStarts[$strLine] ?? 0);
                $span = $this->locateStringLiteralBytes($content, $searchFrom, $literalVal);

                if ($span !== null) {
                    $byteCursor = $span[1];
                    $actualLine = substr_count(substr($content, 0, $span[0]), "\n") + 1;
                } else {
                    $actualLine = $strLine;
                }

                $ordinal = $this->nextOrdinal($ordinalCounters, $file->relativePath, $file->relativePath, $rule);
                $site = new Site(
                    owner: $file->relativePath,
                    file: $file->relativePath,
                    rule: $rule,
                    line: $actualLine,
                    bytes: $span,
                    ordinal: $ordinal,
                );

                if (!SemanticKey::isValidValue($literalVal)) {
                    $diagnostics[] = [
                        'code' => 'value.outside_profile',
                        'file' => $file->relativePath,
                        'line' => $actualLine,
                        'message' => sprintf('Twig %s() route literal violates v1 value profile.', $fnName),
                    ];
                    $gaps[] = new Gap(SymfonyRouteExtractor::DOMAIN, FactRole::Reference, 'value.outside_profile', $site);
                    continue;
                }

                $key = new SemanticKey(SymfonyRouteExtractor::DOMAIN, $literalVal);
                $facts[] = new Fact(key: $key, role: FactRole::Reference, site: $site);
                $bindings[] = new SiteBinding(
                    key: $key,
                    role: FactRole::Reference,
                    site: $site,
                    carrier: 'twig:' . $fnName,
                    slot: 'arg0',
                    argumentKind: $argKind,
                    rulePath: [$rule],
                );
            } else {
                $exprLine = max(1, $valueTokens[0]->getLine());
                $site = $this->makeGapSite($file->relativePath, $rule, $exprLine, $ordinalCounters);
                $diagnostics[] = [
                    'code' => 'twig.dynamic',
                    'file' => $file->relativePath,
                    'line' => $exprLine,
                    'message' => sprintf('Dynamic route expression in Twig %s() call.', $fnName),
                ];
                $gaps[] = new Gap(SymfonyRouteExtractor::DOMAIN, FactRole::Reference, 'twig.dynamic', $site);
            }
        }
    }

    /**
     * @param list<\Twig\Token> $tokens
     * @return list<list<\Twig\Token>>
     */
    private function extractCallArgumentTokenGroups(array $tokens, int $startIdx): array
    {
        $groups = [];
        $current = [];
        $depth = 0;
        $count = count($tokens);

        for ($i = $startIdx; $i < $count; ++$i) {
            $tok = $tokens[$i];

            if ($this->isPunctOrOp($tok, ['(', '[', '{'])) {
                ++$depth;
                $current[] = $tok;
                continue;
            }
            if ($this->isPunctOrOp($tok, [')', ']', '}'])) {
                $val = $tok->getValue();
                if ($depth === 0 && $val === ')') {
                    if ($current !== []) {
                        $groups[] = $current;
                    }
                    break;
                }
                --$depth;
                $current[] = $tok;
                continue;
            }
            if ($this->isPunctOrOp($tok, ',') && $depth === 0) {
                $groups[] = $current;
                $current = [];
                continue;
            }

            if ($tok->test(\Twig\Token::VAR_END_TYPE)
                || $tok->test(\Twig\Token::BLOCK_END_TYPE)
                || $tok->test(\Twig\Token::EOF_TYPE)
            ) {
                break;
            }

            $current[] = $tok;
        }

        return $groups;
    }

    /**
     * @param string|list<string> $values
     */
    private function isPunctOrOp(\Twig\Token $tok, string|array $values): bool
    {
        return $tok->test(\Twig\Token::PUNCTUATION_TYPE, $values)
            || $tok->test(\Twig\Token::OPERATOR_TYPE, $values);
    }

    /**
     * @param list<list<\Twig\Token>> $argGroups
     * @return list<\Twig\Token>|null
     */
    private function selectRouteArgumentTokens(array $argGroups): ?array
    {
        if ($argGroups === []) {
            return null;
        }

        // Prefer explicit named `name=` or `name:` argument if present.
        foreach ($argGroups as $group) {
            if (count($group) >= 3
                && $group[0]->test(\Twig\Token::NAME_TYPE, 'name')
                && (
                    $group[1]->test(\Twig\Token::OPERATOR_TYPE, '=')
                    || $group[1]->test(\Twig\Token::PUNCTUATION_TYPE, ':')
                )
            ) {
                return $group;
            }
        }

        // Otherwise check positional arg 0 (only if not named for another parameter).
        $first = $argGroups[0];
        if (count($first) >= 2
            && $first[0]->test(\Twig\Token::NAME_TYPE)
            && (
                $first[1]->test(\Twig\Token::OPERATOR_TYPE, '=')
                || $first[1]->test(\Twig\Token::PUNCTUATION_TYPE, ':')
            )
        ) {
            return null;
        }

        return $first;
    }

    /**
     * @return array<int, int> 1-based line number => 0-based start byte offset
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

    private function advancePastTwigOpener(string $content, int $cursor, string $opener): int
    {
        $len = strlen($content);
        $pos = $cursor;
        while ($pos < $len - 1) {
            // Skip Twig comment blocks {# ... #}
            if ($content[$pos] === '{' && $content[$pos + 1] === '#') {
                $endComment = strpos($content, '#}', $pos + 2);
                if ($endComment === false) {
                    return $cursor;
                }
                $pos = $endComment + 2;
                continue;
            }
            if (substr($content, $pos, 2) === $opener) {
                return $pos + 2;
            }
            ++$pos;
        }

        return $cursor;
    }

    private function advancePastFunctionCallOpen(string $content, int $cursor, string $fnName): int
    {
        $len = strlen($content);
        $fnLen = strlen($fnName);
        $pos = $cursor;

        while ($pos < $len) {
            if ($pos + 1 < $len && $content[$pos] === '{' && $content[$pos + 1] === '#') {
                $endComment = strpos($content, '#}', $pos + 2);
                if ($endComment === false) {
                    return $cursor;
                }
                $pos = $endComment + 2;
                continue;
            }
            if (substr($content, $pos, $fnLen) === $fnName) {
                $beforeOk = $pos === 0 || !ctype_alnum($content[$pos - 1]) && $content[$pos - 1] !== '_' && $content[$pos - 1] !== '.';
                if ($beforeOk) {
                    $after = $pos + $fnLen;
                    while ($after < $len && ($content[$after] === ' ' || $content[$after] === "\t" || $content[$after] === "\r" || $content[$after] === "\n")) {
                        ++$after;
                    }
                    if ($after < $len && $content[$after] === '(') {
                        return $after + 1;
                    }
                }
            }
            ++$pos;
        }

        return $cursor;
    }

    /**
     * Scans forward from $cursor (inside a Twig call argument) for the opening
     * single or double quote whose decoded content matches $expectedValue and
     * returns the half-open byte range [start, end] including both quotes.
     *
     * @return array{0: int, 1: int}|null
     */
    private function locateStringLiteralBytes(string $content, int $cursor, string $expectedValue): ?array
    {
        $len = strlen($content);
        $pos = $cursor;
        $firstSpan = null;

        while ($pos < $len) {
            if ($pos + 1 < $len && $content[$pos] === '{' && $content[$pos + 1] === '#') {
                $endComment = strpos($content, '#}', $pos + 2);
                if ($endComment === false) {
                    return $firstSpan;
                }
                $pos = $endComment + 2;
                continue;
            }
            $ch = $content[$pos];
            if ($ch === '\'' || $ch === '"') {
                $quote = $ch;
                $start = $pos;
                ++$pos;
                $decoded = '';
                $closed = false;
                while ($pos < $len) {
                    if ($content[$pos] === '\\' && $pos + 1 < $len) {
                        $next = $content[$pos + 1];
                        $decoded .= match ($next) {
                            'n' => "\n",
                            'r' => "\r",
                            't' => "\t",
                            '\\', '\'', '"' => $next,
                            default => '\\' . $next,
                        };
                        $pos += 2;
                        continue;
                    }
                    if ($content[$pos] === $quote) {
                        $span = [$start, $pos + 1];
                        ++$pos;
                        $closed = true;
                        if ($firstSpan === null) {
                            $firstSpan = $span;
                        }
                        if ($decoded === $expectedValue) {
                            return $span;
                        }
                        break;
                    }
                    $decoded .= $content[$pos];
                    ++$pos;
                }
                if (!$closed) {
                    return $firstSpan;
                }
                continue;
            }
            ++$pos;
        }

        return $firstSpan;
    }

    /**
     * @param array<string, int> $ordinalCounters
     */
    private function makeGapSite(string $filePath, string $rule, int $line, array &$ordinalCounters): Site
    {
        $ordinal = $this->nextOrdinal($ordinalCounters, $filePath, $filePath, $rule);

        return new Site(
            owner: $filePath,
            file: $filePath,
            rule: $rule,
            line: $line,
            bytes: null,
            ordinal: $ordinal,
        );
    }

    /**
     * @param array<string, int> $ordinalCounters
     */
    private function nextOrdinal(array &$ordinalCounters, string $filePath, string $owner, string $rule): int
    {
        $key = $filePath . "\0" . $owner . "\0" . $rule;
        $ordinal = $ordinalCounters[$key] ?? 0;
        $ordinalCounters[$key] = $ordinal + 1;

        return $ordinal;
    }
}
