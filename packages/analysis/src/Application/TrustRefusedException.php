<?php

declare(strict_types=1);

namespace Minspec\Symantics\Analysis\Application;

use RuntimeException;
use Throwable;

final class TrustRefusedException extends RuntimeException
{
    /**
     * @param array<string, mixed> $details
     */
    public function __construct(
        string $message = 'Execution of untrusted project code or project-local binary is refused.',
        public readonly array $details = [],
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
