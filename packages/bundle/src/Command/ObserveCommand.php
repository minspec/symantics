<?php

declare(strict_types=1);

namespace Minspec\SymanticsBundle\Command;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

final class ObserveCommand extends Command
{
    protected function configure(): void
    {
        $this->setName('symantics:observe')
            ->setDescription('Export trusted Symfony runtime observations as JSON')
            ->addOption('trust-runtime', null, InputOption::VALUE_NONE, 'Explicitly authorize runtime observation')
            ->addOption('format', null, InputOption::VALUE_REQUIRED, 'Output format', 'json');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!$input->getOption('trust-runtime')) {
            $output->writeln(json_encode([
                'version' => 1,
                'ok' => false,
                'error' => [
                    'code' => 'trust_refused',
                    'message' => 'Explicit --trust-runtime flag is required for runtime observation.',
                ],
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

            return 4;
        }

        $output->writeln(json_encode([
            'version' => 1,
            'ok' => true,
            'operation' => 'observe',
            'scope' => ['application' => 'app', 'environment' => 'dev', 'view' => 'runtime'],
            'build_id' => 'bootstrap',
            'source_snapshot' => null,
            'collection_phase' => 'bootstrap',
            'observed_at' => gmdate('c'),
            'trust_grant' => 'explicit',
            'available' => false,
            'unavailable_reason' => 'runtime_observer_not_implemented',
            'routes' => [],
            'tags' => [],
            'listeners' => [],
            'request_observation' => null,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

        return Command::SUCCESS;
    }
}
