<?php

declare(strict_types=1);

namespace Minspec\Symantics\Analysis\Cli;

use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

final class SymanticsApplication extends Application
{
    public const string VERSION = '0.1.0';

    public function __construct()
    {
        parent::__construct('symantics', self::VERSION);
        $this->setAutoExit(false);
        $this->addCommand(new BootstrapDiscoverCommand());
        $this->addCommand(new BootstrapResolveCommand());
        $this->addCommand(new BootstrapExplainCommand());
    }
}

final class BootstrapDiscoverCommand extends Command
{
    protected function configure(): void
    {
        $this->setName('discover')
            ->setDescription('Discover declared semantic domains and carriers')
            ->addOption('project-root', null, InputOption::VALUE_REQUIRED, 'Workspace root', getcwd() ?: '.')
            ->addOption('app', null, InputOption::VALUE_REQUIRED, 'Application name', 'app')
            ->addOption('env', null, InputOption::VALUE_REQUIRED, 'Environment name', 'dev')
            ->addOption('format', null, InputOption::VALUE_REQUIRED, 'Output format', 'json')
            ->addOption('stdin-json', null, InputOption::VALUE_NONE, 'Read request payload from stdin');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $payload = [
            'version' => 1,
            'ok' => true,
            'operation' => 'discover',
            'scope' => [
                'application' => (string) $input->getOption('app'),
                'environment' => (string) $input->getOption('env'),
                'view' => 'source',
            ],
            'snapshot' => hash('sha256', 'bootstrap:' . (string) $input->getOption('project-root')),
            'config' => [
                'sources' => [],
                'precedence' => ['defaults', 'workspace', 'invocation'],
                'trust' => ['project_code_execution' => 'denied'],
            ],
            'domains' => [],
            'carriers' => [],
            'providers' => [],
            'diagnostics' => [],
            'unavailable_inputs' => [],
        ];
        $output->writeln(json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

        return Command::SUCCESS;
    }
}

final class BootstrapResolveCommand extends Command
{
    protected function configure(): void
    {
        $this->setName('resolve')
            ->setDescription('Resolve a semantic key or source site')
            ->addOption('project-root', null, InputOption::VALUE_REQUIRED, 'Workspace root', getcwd() ?: '.')
            ->addOption('app', null, InputOption::VALUE_REQUIRED, 'Application name', 'app')
            ->addOption('env', null, InputOption::VALUE_REQUIRED, 'Environment name', 'dev')
            ->addOption('expected-snapshot', null, InputOption::VALUE_REQUIRED, 'Expected snapshot hash')
            ->addOption('domain', null, InputOption::VALUE_REQUIRED, 'Semantic domain')
            ->addOption('value', null, InputOption::VALUE_REQUIRED, 'Semantic value')
            ->addOption('file', null, InputOption::VALUE_REQUIRED, 'Workspace-relative file path')
            ->addOption('line', null, InputOption::VALUE_REQUIRED, '1-based line number')
            ->addOption('byte', null, InputOption::VALUE_REQUIRED, '0-based byte offset')
            ->addOption('format', null, InputOption::VALUE_REQUIRED, 'Output format', 'json')
            ->addOption('stdin-json', null, InputOption::VALUE_NONE, 'Read request payload from stdin');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $domain = (string) ($input->getOption('domain') ?? 'unknown.domain');
        $value = (string) ($input->getOption('value') ?? 'unknown');
        if ($input->getOption('stdin-json')) {
            $raw = stream_get_contents(STDIN);
            if (is_string($raw) && trim($raw) !== '') {
                $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
                if (is_array($decoded) && isset($decoded['key']['domain'], $decoded['key']['value'])) {
                    $domain = (string) $decoded['key']['domain'];
                    $value = (string) $decoded['key']['value'];
                }
            }
        }
        $payload = [
            'version' => 1,
            'ok' => true,
            'operation' => 'resolve',
            'result' => [
                'version' => 1,
                'scope' => [
                    'application' => (string) $input->getOption('app'),
                    'environment' => (string) $input->getOption('env'),
                    'view' => 'source',
                ],
                'snapshot' => hash('sha256', 'bootstrap:' . (string) $input->getOption('project-root')),
                'key' => ['domain' => $domain, 'value' => $value],
                'state' => 'unknown',
                'gaps' => [
                    'definitions' => ['domain.unavailable'],
                    'references' => ['domain.unavailable'],
                ],
                'definitions' => [],
                'references' => [],
            ],
            'binding' => null,
            'rule_path' => [],
        ];
        $output->writeln(json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

        return Command::SUCCESS;
    }
}

final class BootstrapExplainCommand extends Command
{
    protected function configure(): void
    {
        $this->setName('explain')
            ->setDescription('Explain cross-file semantic impact')
            ->addOption('project-root', null, InputOption::VALUE_REQUIRED, 'Workspace root', getcwd() ?: '.')
            ->addOption('app', null, InputOption::VALUE_REQUIRED, 'Application name', 'app')
            ->addOption('env', null, InputOption::VALUE_REQUIRED, 'Environment name', 'dev')
            ->addOption('format', null, InputOption::VALUE_REQUIRED, 'Output format', 'json')
            ->addOption('stdin-json', null, InputOption::VALUE_NONE, 'Read request payload from stdin');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $payload = [
            'version' => 1,
            'ok' => true,
            'operation' => 'explain',
            'scope' => [
                'application' => (string) $input->getOption('app'),
                'environment' => (string) $input->getOption('env'),
                'view' => 'source',
            ],
            'snapshot' => hash('sha256', 'bootstrap:' . (string) $input->getOption('project-root')),
            'compared_snapshot' => null,
            'start' => [],
            'paths' => [],
            'changed_bindings' => [],
            'affected_sites' => [],
            'findings' => [],
            'uncertainty' => ['bootstrap.unimplemented'],
            'missing_edges' => [],
            'truncated' => false,
        ];
        $output->writeln(json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

        return Command::SUCCESS;
    }
}
