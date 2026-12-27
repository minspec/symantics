<?php

declare(strict_types=1);

namespace Untrusted\App;

use RuntimeException;

final class Kernel
{
    public function __construct(string $environment = 'dev', bool $debug = true)
    {
        throw new RuntimeException('Broken kernel: refusing to boot untrusted application');
    }

    public function boot(): void
    {
        throw new RuntimeException('Broken kernel: boot() failed intentionally');
    }
}
