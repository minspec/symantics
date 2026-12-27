<?php

declare(strict_types=1);

namespace Minspec\SymanticsBundle\Contract;

/**
 * Contract for explicitly registered, trusted Symfony contributors that supply
 * runtime or build-stage metadata to Symantics inside a composition root.
 */
interface SymanticsContributorInterface
{
    public function name(): string;
}
