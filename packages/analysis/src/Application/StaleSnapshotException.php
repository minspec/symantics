<?php

declare(strict_types=1);

namespace Minspec\Symantics\Analysis\Application;

use RuntimeException;

final class StaleSnapshotException extends RuntimeException
{
    public function __construct(
        public readonly string $expectedSnapshot,
        public readonly string $currentSnapshot,
        string $message = 'Expected snapshot does not match current workspace snapshot; rediscover before resolving.',
    ) {
        parent::__construct($message);
    }
}
