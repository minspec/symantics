<?php

declare(strict_types=1);

namespace Minspec\Symantics\Analysis\Application;

use RuntimeException;

final class InvalidRequestException extends RuntimeException
{
    /**
     * @param array<string, mixed> $details
     */
    public function __construct(
        string $message,
        public readonly array $details = [],
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
