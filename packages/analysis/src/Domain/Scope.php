<?php

declare(strict_types=1);

namespace Minspec\Symantics\Analysis\Domain;

use InvalidArgumentException;

final readonly class Scope
{
    public function __construct(
        public string $application,
        public string $environment,
        public string $view = 'source',
    ) {
        if ($this->application === '') {
            throw new InvalidArgumentException('Scope application must be a non-empty string.');
        }
        if ($this->environment === '') {
            throw new InvalidArgumentException('Scope environment must be a non-empty string.');
        }
        if ($this->view !== 'source' && $this->view !== 'runtime') {
            throw new InvalidArgumentException(sprintf('Scope view must be "source" or "runtime", got "%s".', $this->view));
        }
    }

    /**
     * @return array{application: string, environment: string, view: string}
     */
    public function toArray(): array
    {
        return [
            'application' => $this->application,
            'environment' => $this->environment,
            'view' => $this->view,
        ];
    }
}
