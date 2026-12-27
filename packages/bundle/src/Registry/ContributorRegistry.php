<?php

declare(strict_types=1);

namespace Minspec\SymanticsBundle\Registry;

final class ContributorRegistry
{
    /** @var list<object> */
    private array $contributors;

    /**
     * @param iterable<object> $contributors
     */
    public function __construct(iterable $contributors = [])
    {
        $list = [];
        foreach ($contributors as $contributor) {
            $list[] = $contributor;
        }
        $this->contributors = $list;
    }

    /**
     * @return list<object>
     */
    public function all(): array
    {
        return $this->contributors;
    }

    public function count(): int
    {
        return count($this->contributors);
    }
}
