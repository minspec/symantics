<?php

declare(strict_types=1);

namespace Minspec\Symantics\Analysis\Cli;

use Minspec\Symantics\Analysis\Application\InvalidRequestException;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

final class ResolveCommand extends AbstractSymanticsCommand
{
    protected function configure(): void
    {
        $this->setName('resolve')
            ->setDescription('Resolve a semantic key or exact source site');
        $this->addCommonOptions();
        $this
            ->addOption('expected-snapshot', null, InputOption::VALUE_REQUIRED, 'Expected 64-hex snapshot digest')
            ->addOption('domain', null, InputOption::VALUE_REQUIRED, 'Semantic domain')
            ->addOption('value', null, InputOption::VALUE_REQUIRED, 'Semantic value')
            ->addOption('file', null, InputOption::VALUE_REQUIRED, 'Workspace-relative file path')
            ->addOption('line', null, InputOption::VALUE_REQUIRED, '1-based line number')
            ->addOption('byte', null, InputOption::VALUE_REQUIRED, '0-based byte offset')
            ->addOption('col', null, InputOption::VALUE_REQUIRED, '0-based column offset on line');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        return $this->runOperation($input, $output, function () use ($input): array {
            $stdin = $this->readStdinPayload($input);
            $this->assertExecutionTrust($stdin);
            $projectRoot = (string) $input->getOption('project-root');
            $app = $this->resolveStringOption($input, 'app', $stdin, 'application', 'app');
            $env = $this->resolveStringOption($input, 'env', $stdin, 'environment', 'env');
            $expectedSnapshot = $this->resolveStringOption($input, 'expected-snapshot', $stdin, 'expected_snapshot');
            $buffers = $this->extractBuffers($stdin);

            $domain = $input->getOption('domain');
            $value = $input->getOption('value');
            $file = $input->getOption('file');
            $lineRaw = $input->getOption('line');
            $byteRaw = $input->getOption('byte');
            $colRaw = $input->getOption('col');

            if ($domain === null && $value === null && is_array($stdin['key'] ?? null)) {
                $domain = $stdin['key']['domain'] ?? null;
                $value = $stdin['key']['value'] ?? null;
            }
            if ($file === null && is_array($stdin['site'] ?? null)) {
                $file = $stdin['site']['file'] ?? null;
                $lineRaw = $lineRaw ?? ($stdin['site']['line'] ?? null);
                $byteRaw = $byteRaw ?? ($stdin['site']['byte'] ?? null);
                $colRaw = $colRaw ?? ($stdin['site']['col'] ?? null);
            }

            $hasKey = $domain !== null || $value !== null;
            $hasSite = $file !== null || $lineRaw !== null || $byteRaw !== null || $colRaw !== null;

            if ($hasKey && $hasSite) {
                throw new InvalidRequestException('Specify either a semantic key (domain+value) or a site (file+line), not both.');
            }

            if ($hasKey) {
                if (!is_string($domain) || !is_string($value)) {
                    throw new InvalidRequestException('Key resolution requires both string "domain" and string "value".');
                }

                return $this->analyzer->resolveByKey(
                    projectRoot: $projectRoot,
                    domain: $domain,
                    value: $value,
                    expectedSnapshot: $expectedSnapshot,
                    app: $app,
                    env: $env,
                    buffers: $buffers,
                );
            }

            if ($hasSite) {
                if (!is_string($file) || $file === '' || $lineRaw === null || !is_numeric($lineRaw)) {
                    throw new InvalidRequestException('Site resolution requires "file" and integer "line" (>= 1).');
                }
                $line = (int) $lineRaw;
                $byte = null;
                if ($byteRaw !== null) {
                    if (!is_numeric($byteRaw)) {
                        throw new InvalidRequestException('Option "byte" must be an integer >= 0.');
                    }
                    $byte = (int) $byteRaw;
                } elseif ($colRaw !== null) {
                    if (!is_numeric($colRaw) || (int) $colRaw < 0) {
                        throw new InvalidRequestException('Option "col" must be an integer >= 0.');
                    }
                    $byte = $this->resolveColToByte($projectRoot, $file, $line, (int) $colRaw, $buffers);
                }

                return $this->analyzer->resolveBySite(
                    projectRoot: $projectRoot,
                    file: $file,
                    line: $line,
                    byte: $byte,
                    expectedSnapshot: $expectedSnapshot,
                    app: $app,
                    env: $env,
                    buffers: $buffers,
                );
            }

            throw new InvalidRequestException('Resolve requires either a key (--domain & --value / stdin key) or a site (--file & --line / stdin site).');
        });
    }

    /**
     * @param array<string, string> $buffers
     */
    private function resolveColToByte(string $projectRoot, string $file, int $line, int $col, array $buffers): ?int
    {
        $norm = ltrim(str_replace('\\', '/', trim($file)), './');
        $content = $buffers[$norm] ?? null;
        if ($content === null) {
            $root = realpath($projectRoot);
            if ($root === false) {
                return null;
            }
            $full = $root . '/' . $norm;
            if (!is_file($full)) {
                return null;
            }
            $raw = file_get_contents($full);
            if (!is_string($raw)) {
                return null;
            }
            $content = $raw;
        }

        $currentLine = 1;
        $offset = 0;
        $len = strlen($content);
        while ($currentLine < $line && $offset < $len) {
            $nl = strpos($content, "\n", $offset);
            if ($nl === false) {
                return null;
            }
            $offset = $nl + 1;
            ++$currentLine;
        }

        return $currentLine === $line ? ($offset + $col) : null;
    }
}
