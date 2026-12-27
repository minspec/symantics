<?php

declare(strict_types=1);

namespace Minspec\Symantics\Analysis\Cli;

use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

final class DiscoverCommand extends AbstractSymanticsCommand
{
    protected function configure(): void
    {
        $this->setName('discover')
            ->setDescription('Discover declared semantic domains, carriers, and workspace snapshot');
        $this->addCommonOptions();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        return $this->runOperation($input, $output, function () use ($input): array {
            $stdin = $this->readStdinPayload($input);
            $this->assertExecutionTrust($stdin);
            $projectRoot = (string) $input->getOption('project-root');
            $app = $this->resolveStringOption($input, 'app', $stdin, 'application', 'app');
            $env = $this->resolveStringOption($input, 'env', $stdin, 'environment', 'env');
            $buffers = $this->extractBuffers($stdin);

            return $this->analyzer->discover(
                projectRoot: $projectRoot,
                app: $app,
                env: $env,
                buffers: $buffers,
            );
        });
    }
}
