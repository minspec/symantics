<?php

declare(strict_types=1);

namespace Minspec\Symantics\Analysis\Lsp;

/**
 * Exact bidirectional conversion between 0-based raw byte offsets in UTF-8
 * documents (supporting both LF and CRLF line endings) and LSP 0-based
 * (line, character) positions in utf-16, utf-8, or utf-32 position encodings.
 */
final class PositionConverter
{
    public const string ENCODING_UTF16 = 'utf-16';
    public const string ENCODING_UTF8 = 'utf-8';
    public const string ENCODING_UTF32 = 'utf-32';

    private const array SUPPORTED_ENCODINGS = [
        self::ENCODING_UTF16,
        self::ENCODING_UTF8,
        self::ENCODING_UTF32,
    ];

    /**
     * Negotiates the LSP position encoding from client capabilities.
     *
     * @param list<string> $clientEncodings
     */
    public function negotiateEncoding(array $clientEncodings): string
    {
        foreach ($clientEncodings as $candidate) {
            $normalized = strtolower(trim($candidate));
            if (in_array($normalized, self::SUPPORTED_ENCODINGS, true)) {
                return $normalized;
            }
        }

        return self::ENCODING_UTF16;
    }

    /**
     * Converts a 0-based raw byte offset into a 0-based LSP Position.
     *
     * @return array{line: int, character: int}
     */
    public function byteOffsetToPosition(
        string $content,
        int $byteOffset,
        string $encoding = self::ENCODING_UTF16,
    ): array {
        $len = strlen($content);
        $clamped = max(0, min($byteOffset, $len));

        $prefix = substr($content, 0, $clamped);
        $line = substr_count($prefix, "\n");
        $lastNewline = strrpos($prefix, "\n");
        $lineStart = $lastNewline === false ? 0 : $lastNewline + 1;

        $linePrefix = substr($content, $lineStart, $clamped - $lineStart);
        if ($clamped < $len && $content[$clamped] === "\n" && str_ends_with($linePrefix, "\r")) {
            $linePrefix = substr($linePrefix, 0, -1);
        }

        return [
            'line' => $line,
            'character' => $this->measureUnits($linePrefix, $encoding),
        ];
    }

    /**
     * Converts a 0-based LSP Position (line, character) back to a 0-based raw byte offset.
     */
    public function positionToByteOffset(
        string $content,
        int $line,
        int $character,
        string $encoding = self::ENCODING_UTF16,
    ): int {
        $len = strlen($content);
        $targetLine = max(0, $line);
        $targetChar = max(0, $character);

        $lineStart = 0;
        $currentLine = 0;
        while ($currentLine < $targetLine && $lineStart < $len) {
            $nl = strpos($content, "\n", $lineStart);
            if ($nl === false) {
                return $len;
            }
            $lineStart = $nl + 1;
            ++$currentLine;
        }

        if ($currentLine < $targetLine) {
            return $len;
        }

        $nl = strpos($content, "\n", $lineStart);
        $lineEnd = $nl === false ? $len : $nl;
        if ($lineEnd > $lineStart && $content[$lineEnd - 1] === "\r") {
            --$lineEnd;
        }

        $enc = strtolower(trim($encoding));
        if ($enc === self::ENCODING_UTF8) {
            return min($lineStart + $targetChar, $lineEnd);
        }

        $pos = $lineStart;
        $units = 0;
        while ($pos < $lineEnd && $units < $targetChar) {
            $byte = ord($content[$pos]);
            $charBytes = $this->utf8SequenceLength($byte, $lineEnd - $pos);
            $charUnits = ($enc === self::ENCODING_UTF32)
                ? 1
                : ($charBytes === 4 ? 2 : 1);

            if ($units + $charUnits > $targetChar) {
                break;
            }

            $units += $charUnits;
            $pos += $charBytes;
        }

        return $pos;
    }

    /**
     * Converts a 0-based half-open byte range [startByte, endByte) to an LSP Range.
     *
     * @return array{start: array{line: int, character: int}, end: array{line: int, character: int}}
     */
    public function byteRangeToRange(
        string $content,
        int $startByte,
        int $endByte,
        string $encoding = self::ENCODING_UTF16,
    ): array {
        $normalizedEnd = max($startByte, $endByte);

        return [
            'start' => $this->byteOffsetToPosition($content, $startByte, $encoding),
            'end' => $this->byteOffsetToPosition($content, $normalizedEnd, $encoding),
        ];
    }

    /**
     * Returns an LSP Range spanning the entire 1-based line (excluding CRLF/LF terminator).
     *
     * @return array{start: array{line: int, character: int}, end: array{line: int, character: int}}
     */
    public function lineToRange(
        string $content,
        int $oneBasedLine,
        string $encoding = self::ENCODING_UTF16,
    ): array {
        $lspLine = max(0, $oneBasedLine - 1);
        $len = strlen($content);
        $lineStart = 0;
        $currentLine = 0;
        while ($currentLine < $lspLine && $lineStart < $len) {
            $nl = strpos($content, "\n", $lineStart);
            if ($nl === false) {
                return [
                    'start' => ['line' => $currentLine, 'character' => 0],
                    'end' => ['line' => $currentLine, 'character' => 0],
                ];
            }
            $lineStart = $nl + 1;
            ++$currentLine;
        }

        $nl = strpos($content, "\n", $lineStart);
        $lineEnd = $nl === false ? $len : $nl;
        if ($lineEnd > $lineStart && $content[$lineEnd - 1] === "\r") {
            --$lineEnd;
        }

        $lineText = substr($content, $lineStart, max(0, $lineEnd - $lineStart));

        return [
            'start' => ['line' => $lspLine, 'character' => 0],
            'end' => ['line' => $lspLine, 'character' => $this->measureUnits($lineText, $encoding)],
        ];
    }

    private function measureUnits(string $utf8, string $encoding): int
    {
        $enc = strtolower(trim($encoding));
        if ($enc === self::ENCODING_UTF8) {
            return strlen($utf8);
        }

        $units = 0;
        $len = strlen($utf8);
        $i = 0;
        while ($i < $len) {
            $byte = ord($utf8[$i]);
            $charBytes = $this->utf8SequenceLength($byte, $len - $i);
            if ($enc === self::ENCODING_UTF32) {
                $units += 1;
            } else {
                // UTF-16: non-BMP 4-byte UTF-8 characters occupy a 2-unit surrogate pair.
                $units += ($charBytes === 4) ? 2 : 1;
            }
            $i += $charBytes;
        }

        return $units;
    }

    private function utf8SequenceLength(int $leadByte, int $remaining): int
    {
        if ($leadByte < 0x80) {
            return 1;
        }
        if (($leadByte & 0xE0) === 0xC0) {
            return min(2, $remaining);
        }
        if (($leadByte & 0xF0) === 0xE0) {
            return min(3, $remaining);
        }
        if (($leadByte & 0xF8) === 0xF0) {
            return min(4, $remaining);
        }

        return 1;
    }
}
