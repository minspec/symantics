<?php

declare(strict_types=1);

namespace Minspec\Symantics\Drivers;

use RuntimeException;

final class AssertionFailure extends RuntimeException
{
    public function __construct(
        public readonly string $assertionId,
        public readonly mixed $expected,
        public readonly mixed $observed,
        string $message,
    ) {
        $encodedExpected = self::formatValue($expected);
        $encodedObserved = self::formatValue($observed);
        parent::__construct(sprintf(
            '[%s] %s (expected: %s; observed: %s)',
            $assertionId,
            $message,
            $encodedExpected,
            $encodedObserved,
        ));
    }

    private static function formatValue(mixed $value): string
    {
        if (is_string($value)) {
            return $value;
        }

        $json = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);

        return is_string($json) ? $json : var_export($value, true);
    }
}
