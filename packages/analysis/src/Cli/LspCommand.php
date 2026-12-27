<?php

declare(strict_types=1);

namespace Minspec\Symantics\Analysis\Cli;

use Minspec\Symantics\Analysis\Application\Analyzer;
use Minspec\Symantics\Analysis\Lsp\LanguageServer;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

final class LspCommand extends Command
{
    private readonly Analyzer $analyzer;

    public function __construct(?Analyzer $analyzer = null)
    {
        parent::__construct();
        $this->analyzer = $analyzer ?? new Analyzer();
    }

    protected function configure(): void
    {
        $this->setName('lsp')
            ->setDescription('Run the Symantics Language Server over stdio (JSON-RPC 2.0)')
            ->addOption('project-root', null, InputOption::VALUE_REQUIRED, 'Workspace root', getcwd() ?: '.')
            ->addOption('app', null, InputOption::VALUE_REQUIRED, 'Application name override')
            ->addOption('env', null, InputOption::VALUE_REQUIRED, 'Environment name override');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $projectRoot = (string) $input->getOption('project-root');
        $appOpt = $input->getOption('app');
        $envOpt = $input->getOption('env');

        $server = new LanguageServer(
            workspaceRoot: $projectRoot,
            analyzer: $this->analyzer,
            app: is_string($appOpt) && $appOpt !== '' ? $appOpt : null,
            env: is_string($envOpt) && $envOpt !== '' ? $envOpt : null,
        );

        $in = STDIN;
        $out = STDOUT;

        while (!feof($in) && !$server->shouldExit()) {
            $headers = [];
            while (true) {
                $line = fgets($in);
                if ($line === false) {
                    return Command::SUCCESS;
                }
                $trimmed = rtrim($line, "\r\n");
                if ($trimmed === '') {
                    break;
                }
                $parts = explode(':', $trimmed, 2);
                if (count($parts) === 2) {
                    $headers[strtolower(trim($parts[0]))] = trim($parts[1]);
                }
            }

            $length = isset($headers['content-length']) ? (int) $headers['content-length'] : 0;
            if ($length <= 0) {
                continue;
            }

            $body = '';
            while (strlen($body) < $length) {
                $chunk = fread($in, $length - strlen($body));
                if ($chunk === false || $chunk === '') {
                    return Command::SUCCESS;
                }
                $body .= $chunk;
            }

            $msg = json_decode($body, true);
            if (!is_array($msg)) {
                continue;
            }

            /** @var array<string, mixed> $msg */
            $outgoing = $server->handleMessage($msg);
            foreach ($outgoing as $frameMsg) {
                $payload = json_encode($frameMsg, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
                fwrite($out, 'Content-Length: ' . strlen($payload) . "\r\n\r\n" . $payload);
            }
            if ($outgoing !== []) {
                fflush($out);
            }
        }

        return ($server->shouldExit() && !$server->isShutdown())
            ? Command::FAILURE
            : Command::SUCCESS;
    }
}
