<?php

declare(strict_types=1);

namespace Minspec\Symantics\Analysis\Cli;

use Minspec\Symantics\Analysis\Application\InvalidRequestException;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

final class ExplainCommand extends AbstractSymanticsCommand
{
    protected function configure(): void
    {
        $this->setName('explain')
            ->setDescription('Explain cross-file semantic impact and coverage uncertainty');
        $this->addCommonOptions();
        $this
            ->addOption('expected-snapshot', null, InputOption::VALUE_REQUIRED, 'Expected 64-hex snapshot digest')
            ->addOption('compared-snapshot', null, InputOption::VALUE_REQUIRED, 'Optional second snapshot digest to compare against')
            ->addOption('domain', null, InputOption::VALUE_REQUIRED, 'Semantic domain')
            ->addOption('value', null, InputOption::VALUE_REQUIRED, 'Semantic value')
            ->addOption('file', null, InputOption::VALUE_REQUIRED, 'Workspace-relative file path')
            ->addOption('line', null, InputOption::VALUE_REQUIRED, '1-based line number')
            ->addOption('byte', null, InputOption::VALUE_REQUIRED, '0-based byte offset');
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
            $comparedSnapshot = $this->resolveStringOption($input, 'compared-snapshot', $stdin, 'compared_snapshot');
            $buffers = $this->extractBuffers($stdin);

            $domain = $input->getOption('domain');
            $value = $input->getOption('value');
            $file = $input->getOption('file');
            $lineRaw = $input->getOption('line');
            $byteRaw = $input->getOption('byte');

            if ($domain === null && $value === null && is_array($stdin['key'] ?? null)) {
                $domain = $stdin['key']['domain'] ?? null;
                $value = $stdin['key']['value'] ?? null;
            }
            if ($file === null && is_array($stdin['site'] ?? null)) {
                $file = $stdin['site']['file'] ?? null;
                $lineRaw = $lineRaw ?? ($stdin['site']['line'] ?? null);
                $byteRaw = $byteRaw ?? ($stdin['site']['byte'] ?? null);
            }

            $keyInput = null;
            $siteInput = null;

            if ($domain !== null || $value !== null) {
                if (!is_string($domain) || !is_string($value)) {
                    throw new InvalidRequestException('Explain key requires both string "domain" and string "value".');
                }
                $keyInput = ['domain' => $domain, 'value' => $value];
            } elseif ($file !== null || $lineRaw !== null) {
                if (!is_string($file) || $file === '' || $lineRaw === null || !is_numeric($lineRaw)) {
                    throw new InvalidRequestException('Explain site requires string "file" and integer "line".');
                }
                $siteInput = [
                    'file' => $file,
                    'line' => (int) $lineRaw,
                    'byte' => $byteRaw !== null && is_numeric($byteRaw) ? (int) $byteRaw : null,
                ];
            } else {
                throw new InvalidRequestException('Explain requires either a semantic key or a source site.');
            }

            $observation = is_array($stdin['observation'] ?? null) ? $stdin['observation'] : null;

            return $this->analyzer->explain(
                projectRoot: $projectRoot,
                keyInput: $keyInput,
                siteInput: $siteInput,
                expectedSnapshot: $expectedSnapshot,
                comparedSnapshot: $comparedSnapshot,
                app: $app,
                env: $env,
                buffers: $buffers,
                observation: $observation,
            );
        });
    }
}
