<?php

declare(strict_types=1);

namespace Minspec\Symantics\Analysis\Cli;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

final class LspCommand extends Command
{
    protected function configure(): void
    {
        $this->setName('lsp')
            ->setDescription('Run the Symantics Language Server over stdio (JSON-RPC 2.0)')
            ->addOption('project-root', null, InputOption::VALUE_REQUIRED, 'Workspace root', getcwd() ?: '.')
            ->addOption('app', null, InputOption::VALUE_REQUIRED, 'Application name', 'app')
            ->addOption('env', null, InputOption::VALUE_REQUIRED, 'Environment name', 'dev');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $in = STDIN;
        $out = STDOUT;

        while (!feof($in)) {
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

            /** @var array<string, mixed>|null $msg */
            $msg = json_decode($body, true);
            if (!is_array($msg)) {
                continue;
            }

            $method = isset($msg['method']) && is_string($msg['method']) ? $msg['method'] : null;
            $hasId = array_key_exists('id', $msg);
            $id = $msg['id'] ?? null;

            if ($method === 'exit') {
                return Command::SUCCESS;
            }

            if (!$hasId) {
                continue;
            }

            $result = match ($method) {
                'initialize' => [
                    'capabilities' => [
                        'positionEncoding' => 'utf-16',
                        'textDocumentSync' => ['openClose' => true, 'change' => 1],
                        'definitionProvider' => true,
                        'referencesProvider' => true,
                        'hoverProvider' => true,
                        'completionProvider' => ['triggerCharacters' => ["'", '"']],
                    ],
                    'serverInfo' => ['name' => 'symantics-lsp', 'version' => SymanticsApplication::VERSION],
                ],
                'shutdown' => null,
                default => null,
            };

            $payload = json_encode(['jsonrpc' => '2.0', 'id' => $id, 'result' => $result], JSON_THROW_ON_ERROR);
            fwrite($out, 'Content-Length: ' . strlen($payload) . "\r\n\r\n" . $payload);
            fflush($out);
        }

        return Command::SUCCESS;
    }
}
