<?php

declare(strict_types=1);

namespace Minspec\Symantics\Analysis\Domain;

enum FactRole: string
{
    case Definition = 'definition';
    case Reference = 'reference';
}
