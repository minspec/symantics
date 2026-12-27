<?php

declare(strict_types=1);

namespace App\Repository;

use function Symfony\Component\String\u;

final class ItemRepository
{
    /**
     * @return list<object>
     */
    public function findMatching(string $rawQuery): array
    {
        $words = $this->splitWords($rawQuery);
        if (0 === \count($words)) {
            return [];
        }

        return [];
    }

    /**
     * @return list<string>
     */
    private function splitWords(string $rawQuery): array
    {
        $words = array_unique(u($rawQuery)->replaceMatches('/[[:space:]]+/', ' ')->trim()->split(' '));

        return array_filter($words, static fn ($word) => 4 <= $word->length());
    }
}
