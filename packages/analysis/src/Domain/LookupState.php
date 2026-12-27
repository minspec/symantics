<?php

declare(strict_types=1);

namespace Minspec\Symantics\Analysis\Domain;

enum LookupState: string
{
    case Resolved = 'resolved';
    case Missing = 'missing';
    case Ambiguous = 'ambiguous';
    case Unknown = 'unknown';
}
