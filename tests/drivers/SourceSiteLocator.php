<?php

declare(strict_types=1);

namespace Minspec\Symantics\Drivers;

use RuntimeException;

/**
 * Independently locates 1-based line numbers and 0-based half-open byte ranges
 * directly from fixture file contents without invoking production parser code.
 */
final class SourceSiteLocator
{
    /**
     * @return array{
     *     file: string,
     *     line: int,
     *     bytes: array{0: int, 1: int},
     *     cursorByte: int,
     *     slice: string,
     *     lspLine: int,
     *     utf16Start: int,
     *     utf16End: int,
     *     utf16Cursor: int,
     *     utf8ColStart: int,
     *     utf8ColEnd: int
     * }
     */
    public function locateLiteral(
        string $workspaceDir,
        string $relativePath,
        string $literalWithQuotes,
        ?string $contextSnippet = null,
    ): array {
        $fullPath = rtrim($workspaceDir, '/') . '/' . ltrim($relativePath, '/');
        if (!is_file($fullPath)) {
            throw new RuntimeException(sprintf('Fixture file does not exist: %s', $fullPath));
        }

        $content = file_get_contents($fullPath);
        if (!is_string($content)) {
            throw new RuntimeException(sprintf('Unable to read fixture file: %s', $fullPath));
        }

        $searchStart = 0;
        $searchEnd = strlen($content);

        if ($contextSnippet !== null) {
            $ctxPos = strpos($content, $contextSnippet);
            if ($ctxPos === false) {
                throw new RuntimeException(sprintf(
                    'Context snippet %s not found in %s',
                    $contextSnippet,
                    $relativePath,
                ));
            }
            $secondCtxPos = strpos($content, $contextSnippet, $ctxPos + 1);
            if ($secondCtxPos !== false) {
                throw new RuntimeException(sprintf(
                    'Context snippet %s is ambiguous in %s',
                    $contextSnippet,
                    $relativePath,
                ));
            }
            $searchStart = $ctxPos;
            $searchEnd = $ctxPos + strlen($contextSnippet);
        }

        $window = substr($content, $searchStart, $searchEnd - $searchStart);
        $relPos = strpos($window, $literalWithQuotes);
        if ($relPos === false) {
            throw new RuntimeException(sprintf(
                'Literal %s not found in %s',
                $literalWithQuotes,
                $relativePath,
            ));
        }
        if (strpos($window, $literalWithQuotes, $relPos + 1) !== false) {
            throw new RuntimeException(sprintf(
                'Literal %s appears multiple times in selected window of %s',
                $literalWithQuotes,
                $relativePath,
            ));
        }

        $startByte = $searchStart + $relPos;
        $endByte = $startByte + strlen($literalWithQuotes);
        $prefixToStart = substr($content, 0, $startByte);
        $line = substr_count($prefixToStart, "\n") + 1;
        $slice = substr($content, $startByte, $endByte - $startByte);

        if ($slice !== $literalWithQuotes) {
            throw new RuntimeException(sprintf(
                'Slice verification mismatch in %s: expected %s, got %s',
                $relativePath,
                $literalWithQuotes,
                $slice,
            ));
        }

        $lastNewline = strrpos($prefixToStart, "\n");
        $lineStartByte = $lastNewline === false ? 0 : $lastNewline + 1;
        $linePrefixToStart = substr($content, $lineStartByte, $startByte - $lineStartByte);
        $linePrefixToEnd = substr($content, $lineStartByte, $endByte - $lineStartByte);

        $utf16Start = self::utf16CodeUnitLength($linePrefixToStart);
        $utf16End = self::utf16CodeUnitLength($linePrefixToEnd);

        return [
            'file' => ltrim(str_replace('\\', '/', $relativePath), '/'),
            'line' => $line,
            'bytes' => [$startByte, $endByte],
            'cursorByte' => $startByte + 1,
            'slice' => $slice,
            'lspLine' => $line - 1,
            'utf16Start' => $utf16Start,
            'utf16End' => $utf16End,
            'utf16Cursor' => $utf16Start + 1,
            'utf8ColStart' => strlen($linePrefixToStart),
            'utf8ColEnd' => strlen($linePrefixToEnd),
        ];
    }

    /**
     * Independently counts UTF-16 code units in a UTF-8 string without relying on
     * any production PositionConverter implementation.
     * Non-BMP characters (4-byte UTF-8 sequences) occupy 2 UTF-16 code units (surrogate pair).
     */
    public static function utf16CodeUnitLength(string $utf8): int
    {
        $units = 0;
        $len = strlen($utf8);
        $i = 0;

        while ($i < $len) {
            $byte = ord($utf8[$i]);
            if ($byte < 0x80) {
                $units += 1;
                $i += 1;
            } elseif (($byte & 0xE0) === 0xC0) {
                $units += 1;
                $i += 2;
            } elseif (($byte & 0xF0) === 0xE0) {
                $units += 1;
                $i += 3;
            } elseif (($byte & 0xF8) === 0xF0) {
                $units += 2;
                $i += 4;
            } else {
                $units += 1;
                $i += 1;
            }
        }

        return $units;
    }
}
