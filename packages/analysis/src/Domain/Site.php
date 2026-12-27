<?php

declare(strict_types=1);

namespace Minspec\Symantics\Analysis\Domain;

use InvalidArgumentException;

final readonly class Site
{
    /**
     * @param array{0: int, 1: int}|null $bytes
     */
    public function __construct(
        public string $owner,
        public string $file,
        public string $rule,
        public int $line,
        public ?array $bytes = null,
        public int $ordinal = 0,
    ) {
        if ($this->owner === '') {
            throw new InvalidArgumentException('Site owner must be non-empty.');
        }
        if ($this->file === '') {
            throw new InvalidArgumentException('Site file must be non-empty.');
        }
        if ($this->rule === '') {
            throw new InvalidArgumentException('Site rule must be non-empty.');
        }
        if ($this->line < 1) {
            throw new InvalidArgumentException(sprintf('Site line must be >= 1, got %d.', $this->line));
        }
        if ($this->ordinal < 0) {
            throw new InvalidArgumentException(sprintf('Site ordinal must be >= 0, got %d.', $this->ordinal));
        }
        if ($this->bytes !== null) {
            if (count($this->bytes) !== 2
                || !array_is_list($this->bytes)
                || $this->bytes[0] < 0
                || $this->bytes[1] < 1
                || $this->bytes[0] >= $this->bytes[1]
            ) {
                throw new InvalidArgumentException('Site bytes must be null or [start >= 0, end >= 1] with start < end.');
            }
        }
    }

    public function dedupKey(): string
    {
        $bytesKey = $this->bytes === null ? 'null' : ($this->bytes[0] . ':' . $this->bytes[1]);

        return $this->file . "\0"
            . $this->owner . "\0"
            . $this->rule . "\0"
            . $this->line . "\0"
            . $bytesKey . "\0"
            . $this->ordinal;
    }

    public static function compare(self $a, self $b): int
    {
        $cmp = strcmp($a->file, $b->file);
        if ($cmp !== 0) {
            return $cmp;
        }
        $cmp = $a->line <=> $b->line;
        if ($cmp !== 0) {
            return $cmp;
        }
        $cmp = $a->ordinal <=> $b->ordinal;
        if ($cmp !== 0) {
            return $cmp;
        }
        $aStart = $a->bytes[0] ?? -1;
        $bStart = $b->bytes[0] ?? -1;
        $cmp = $aStart <=> $bStart;
        if ($cmp !== 0) {
            return $cmp;
        }
        $aEnd = $a->bytes[1] ?? -1;
        $bEnd = $b->bytes[1] ?? -1;
        $cmp = $aEnd <=> $bEnd;
        if ($cmp !== 0) {
            return $cmp;
        }
        $cmp = strcmp($a->owner, $b->owner);
        if ($cmp !== 0) {
            return $cmp;
        }

        return strcmp($a->rule, $b->rule);
    }

    /**
     * @return array{
     *     owner: string,
     *     file: string,
     *     rule: string,
     *     line: int,
     *     bytes: array{0: int, 1: int}|null,
     *     ordinal: int
     * }
     */
    public function toArray(): array
    {
        return [
            'owner' => $this->owner,
            'file' => $this->file,
            'rule' => $this->rule,
            'line' => $this->line,
            'bytes' => $this->bytes,
            'ordinal' => $this->ordinal,
        ];
    }
}
