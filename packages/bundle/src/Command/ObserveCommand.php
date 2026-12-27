<?php

declare(strict_types=1);

namespace Minspec\SymanticsBundle\Command;

use Minspec\Symantics\Analysis\Application\Analyzer;
use Minspec\SymanticsBundle\Runtime\RedirectComparison;
use Minspec\SymanticsBundle\Runtime\RuntimeObserver;
use stdClass;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\TerminableInterface;

final class ObserveCommand extends Command
{
    public function __construct(
        private readonly ?RuntimeObserver $observer = null,
        private readonly ?HttpKernelInterface $httpKernel = null,
        private readonly ?Analyzer $analyzer = null,
        private readonly RedirectComparison $redirectComparison = new RedirectComparison(),
        private readonly string $projectRoot = '',
        private readonly string $environment = 'dev',
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('symantics:observe')
            ->setDescription('Export trusted Symfony runtime observations as JSON')
            ->addOption('trust-runtime', null, InputOption::VALUE_NONE, 'Explicitly authorize runtime observation')
            ->addOption('format', null, InputOption::VALUE_REQUIRED, 'Output format', 'json')
            ->addOption('request-path', null, InputOption::VALUE_REQUIRED, 'Optional request path to observe via HttpKernel')
            ->addOption('expected-location', null, InputOption::VALUE_REQUIRED, 'Optional expected redirect Location header')
            ->addOption('obligation-domain', null, InputOption::VALUE_REQUIRED, 'Optional static obligation domain to compare')
            ->addOption('obligation-value', null, InputOption::VALUE_REQUIRED, 'Optional static obligation value to compare');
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

        $requestObservation = $this->buildRequestObservation($input);
        $observer = $this->observer ?? new RuntimeObserver(
            projectRoot: $this->projectRoot,
            environment: $this->environment,
            analyzer: $this->analyzer ?? new Analyzer(),
        );

        $observation = $observer->observe(
            trustRuntime: true,
            requestObservation: $requestObservation,
        );

        // Preserve JSON object encoding for tags and listeners when empty.
        if (isset($observation['tags']) && $observation['tags'] === []) {
            $observation['tags'] = new stdClass();
        }
        if (isset($observation['listeners']) && $observation['listeners'] === []) {
            $observation['listeners'] = new stdClass();
        }

        $output->writeln(json_encode($observation, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

        return Command::SUCCESS;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function buildRequestObservation(InputInterface $input): ?array
    {
        $requestPath = $input->getOption('request-path');
        if (!is_string($requestPath) || trim($requestPath) === '') {
            return null;
        }

        $expectedLocationOpt = $input->getOption('expected-location');
        $expectedLocation = is_string($expectedLocationOpt) && $expectedLocationOpt !== '' ? $expectedLocationOpt : null;

        $obligationDomainOpt = $input->getOption('obligation-domain');
        $obligationValueOpt = $input->getOption('obligation-value');
        $obligationDomain = is_string($obligationDomainOpt) && $obligationDomainOpt !== '' ? $obligationDomainOpt : null;
        $obligationValue = is_string($obligationValueOpt) && $obligationValueOpt !== '' ? $obligationValueOpt : null;

        $declaration = [
            'domain' => $obligationDomain ?? '',
            'value' => $obligationValue ?? '',
            'state' => 'unknown',
            'definitions' => [],
            'references' => [],
        ];

        if ($obligationDomain !== null && $obligationValue !== null && $this->projectRoot !== '' && is_dir($this->projectRoot)) {
            $analyzer = $this->analyzer ?? new Analyzer();
            $resolved = $analyzer->resolveByKey(
                projectRoot: $this->projectRoot,
                domain: $obligationDomain,
                value: $obligationValue,
                env: $this->environment,
                buffers: [],
            );
            $res = is_array($resolved['result'] ?? null) ? $resolved['result'] : [];
            $declaration = [
                'domain' => (string) ($res['key']['domain'] ?? $obligationDomain),
                'value' => (string) ($res['key']['value'] ?? $obligationValue),
                'state' => (string) ($res['state'] ?? 'unknown'),
                'definitions' => is_array($res['definitions'] ?? null) ? array_values($res['definitions']) : [],
                'references' => is_array($res['references'] ?? null) ? array_values($res['references']) : [],
            ];
        }

        $observedStatus = 0;
        $observedLocation = null;

        if ($this->httpKernel !== null) {
            $request = Request::create($requestPath, 'GET');
            $response = $this->httpKernel->handle($request, HttpKernelInterface::MAIN_REQUEST, true);
            $observedStatus = $response->getStatusCode();
            $observedLocation = $response->headers->get('Location');
            if ($this->httpKernel instanceof TerminableInterface) {
                $this->httpKernel->terminate($request, $response);
            }
        }

        return $this->redirectComparison->compare(
            declaration: $declaration,
            observedStatus: $observedStatus,
            observedLocation: $observedLocation,
            expectedLocation: $expectedLocation,
            requestPath: $requestPath,
        );
    }
}
