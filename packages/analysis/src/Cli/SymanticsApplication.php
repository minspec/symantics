<?php

declare(strict_types=1);

namespace Minspec\Symantics\Analysis\Cli;

use Minspec\Symantics\Analysis\Application\Analyzer;
use Symfony\Component\Console\Application;

final class SymanticsApplication extends Application
{
    public const string VERSION = '0.1.0';

    public function __construct(?Analyzer $analyzer = null)
    {
        parent::__construct('symantics', self::VERSION);
        $this->setAutoExit(false);

        $instance = $analyzer ?? new Analyzer();
        $this->addCommand(new DiscoverCommand($instance));
        $this->addCommand(new ResolveCommand($instance));
        $this->addCommand(new ExplainCommand($instance));
        $this->addCommand(new LspCommand($instance));
    }
}
