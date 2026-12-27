<?php

declare(strict_types=1);

namespace Minspec\Symantics\Analysis\Extraction;

/**
 * Immutable representation of a single translation unit extracted from an
 * XLIFF 1.2 (<trans-unit>) or XLIFF 2.0 (<unit>) file via XML DOM parsing.
 */
final readonly class XliffTranslationUnit
{
    /**
     * @param list<string> $placeholders
     * @param array{0: int, 1: int}|null $unitBytes
     * @param array{0: int, 1: int}|null $targetBytes
     */
    public function __construct(
        public string $key,
        public string $id,
        public string $source,
        public ?string $target,
        public string $domain,
        public bool $isIcu,
        public ?string $locale,
        public string $file,
        public int $unitLine,
        public ?int $targetLine,
        public array $placeholders,
        public ?array $unitBytes = null,
        public ?array $targetBytes = null,
    ) {
    }

    public function hasPlaceholder(string $name): bool
    {
        $normalized = trim($name, " \t\r\n{}%");
        if ($normalized === '') {
            return false;
        }

        return in_array($normalized, $this->placeholders, true);
    }
}
