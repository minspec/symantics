<?php

declare(strict_types=1);

namespace Minspec\Symantics\Analysis\Cli;

final class CliExitCodes
{
    public const int OK = 0;
    public const int INVALID_REQUEST = 2;
    public const int STALE_SNAPSHOT = 3;
    public const int TRUST_REFUSED = 4;
    public const int TOOL_FAILURE = 5;
}
