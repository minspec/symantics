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
     * @return array{file: string, line: int, bytes: array{0: int, 1: int}, cursorByte: int, slice: string}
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
        $line = substr_count(substr($content, 0, $startByte), "\n") + 1;
        $slice = substr($content, $startByte, $endByte - $startByte);

        if ($slice !== $literalWithQuotes) {
            throw new RuntimeException(sprintf(
                'Slice verification mismatch in %s: expected %s, got %s',
                $relativePath,
                $literalWithQuotes,
                $slice,
            ));
        }

        return [
            'file' => ltrim(str_replace('\\', '/', $relativePath), '/'),
            'line' => $line,
            'bytes' => [$startByte, $endByte],
            'cursorByte' => $startByte + 1,
            'slice' => $slice,
        ];
    }
}
