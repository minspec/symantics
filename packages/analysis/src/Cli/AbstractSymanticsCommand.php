<?php

declare(strict_types=1);

namespace Minspec\Symantics\Analysis\Cli;

use JsonException;
use Minspec\Symantics\Analysis\Application\Analyzer;
use Minspec\Symantics\Analysis\Application\InvalidRequestException;
use Minspec\Symantics\Analysis\Application\StaleSnapshotException;
use Minspec\Symantics\Analysis\Application\TrustRefusedException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

abstract class AbstractSymanticsCommand extends Command
{
    public function __construct(
        protected readonly Analyzer $analyzer,
    ) {
        parent::__construct();
    }

    protected function addCommonOptions(): void
    {
        $this
            ->addOption('project-root', null, InputOption::VALUE_REQUIRED, 'Workspace root directory', getcwd() ?: '.')
            ->addOption('app', null, InputOption::VALUE_REQUIRED, 'Application name override')
            ->addOption('env', null, InputOption::VALUE_REQUIRED, 'Environment name override')
            ->addOption('format', null, InputOption::VALUE_REQUIRED, 'Output format (json or text)', 'json')
            ->addOption('stdin-json', null, InputOption::VALUE_NONE, 'Read structured JSON request payload from STDIN');
    }

    /**
     * @return array<string, mixed>
     */
    protected function readStdinPayload(InputInterface $input): array
    {
        if (!$input->getOption('stdin-json')) {
            return [];
        }

        $raw = stream_get_contents(STDIN);
        if (!is_string($raw) || trim($raw) === '') {
            return [];
        }

        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new InvalidRequestException('Invalid JSON on STDIN: ' . $e->getMessage(), [], $e);
        }

        if (!is_array($decoded) || (array_is_list($decoded) && $decoded !== [])) {
            throw new InvalidRequestException('STDIN JSON payload must be a JSON object.');
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    /**
     * @param array<string, mixed> $stdin
     * @return array<string, string>
     */
    protected function extractBuffers(array $stdin): array
    {
        if (!array_key_exists('buffers', $stdin) || $stdin['buffers'] === null) {
            return [];
        }
        $rawBuffers = $stdin['buffers'];
        if (!is_array($rawBuffers)) {
            throw new InvalidRequestException('Field "buffers" must be an object mapping paths to contents or a list of {path, content} entries.');
        }

        $buffers = [];
        if (array_is_list($rawBuffers)) {
            foreach ($rawBuffers as $idx => $entry) {
                if (!is_array($entry) || !is_string($entry['path'] ?? null) || !is_string($entry['content'] ?? null)) {
                    throw new InvalidRequestException(sprintf('buffers[%d] must contain string "path" and "content" fields.', $idx));
                }
                $buffers[$entry['path']] = $entry['content'];
            }

            return $buffers;
        }

        foreach ($rawBuffers as $path => $content) {
            if (!is_string($path) || !is_string($content)) {
                throw new InvalidRequestException('Field "buffers" must map string paths to string contents.');
            }
            $buffers[$path] = $content;
        }

        return $buffers;
    }

    /**
     * @param array<string, mixed> $stdin
     */
    protected function assertExecutionTrust(array $stdin): void
    {
        $useProjectBinary = ($stdin['use_project_binary'] ?? false) === true;
        $allowProjectExecution = ($stdin['allow_project_execution'] ?? false) === true;

        if ($useProjectBinary && !$allowProjectExecution) {
            throw new TrustRefusedException(
                'Refusing to launch project-local binary because allow_project_execution is not explicitly granted.',
            );
        }
    }

    /**
     * @param array<string, mixed> $stdin
     */
    protected function resolveStringOption(InputInterface $input, string $option, array $stdin, string ...$stdinKeys): ?string
    {
        $cliVal = $input->getOption($option);
        if (is_string($cliVal)) {
            return $cliVal;
        }
        foreach ($stdinKeys as $key) {
            if (array_key_exists($key, $stdin) && $stdin[$key] !== null) {
                if (!is_string($stdin[$key])) {
                    throw new InvalidRequestException(sprintf('STDIN field "%s" must be a string.', $key));
                }

                return $stdin[$key];
            }
        }

        return null;
    }

    /**
     * @param callable(): array<string, mixed> $operation
     */
    protected function runOperation(InputInterface $input, OutputInterface $output, callable $operation): int
    {
        $format = strtolower((string) $input->getOption('format'));
        if ($format !== 'json' && $format !== 'text') {
            $this->writeError(
                output: $output,
                format: 'json',
                code: 'invalid_request',
                message: sprintf('Unsupported format "%s"; expected "json" or "text".', $format),
            );

            return CliExitCodes::INVALID_REQUEST;
        }

        try {
            $payload = $operation();
            $this->writeSuccess($output, $format, $payload);

            return CliExitCodes::OK;
        } catch (TrustRefusedException $e) {
            $this->writeError(
                output: $output,
                format: $format,
                code: 'trust_refused',
                message: $e->getMessage(),
                details: $e->details !== [] ? $e->details : null,
            );

            return CliExitCodes::TRUST_REFUSED;
        } catch (StaleSnapshotException $e) {
            $this->writeError(
                output: $output,
                format: $format,
                code: 'stale_snapshot',
                message: $e->getMessage(),
                expectedSnapshot: $e->expectedSnapshot,
                currentSnapshot: $e->currentSnapshot,
            );

            return CliExitCodes::STALE_SNAPSHOT;
        } catch (InvalidRequestException $e) {
            $this->writeError(
                output: $output,
                format: $format,
                code: 'invalid_request',
                message: $e->getMessage(),
                details: $e->details !== [] ? $e->details : null,
            );

            return CliExitCodes::INVALID_REQUEST;
        } catch (Throwable $e) {
            $this->writeError(
                output: $output,
                format: $format,
                code: 'tool_failure',
                message: $e->getMessage(),
            );

            return CliExitCodes::TOOL_FAILURE;
        }
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function writeSuccess(OutputInterface $output, string $format, array $payload): void
    {
        if ($format === 'json') {
            $output->writeln(json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

            return;
        }

        $operation = (string) ($payload['operation'] ?? 'unknown');
        if ($operation === 'discover') {
            $output->writeln(sprintf(
                'discover ok | snapshot=%s | domains=%s',
                (string) ($payload['snapshot'] ?? ''),
                implode(', ', is_array($payload['domains'] ?? null) ? $payload['domains'] : []),
            ));

            return;
        }
        if ($operation === 'resolve') {
            $res = is_array($payload['result'] ?? null) ? $payload['result'] : [];
            $key = is_array($res['key'] ?? null) ? $res['key'] : [];
            $output->writeln(sprintf(
                'resolve %s | %s/%s | defs=%d refs=%d',
                (string) ($res['state'] ?? 'unknown'),
                (string) ($key['domain'] ?? ''),
                (string) ($key['value'] ?? ''),
                is_array($res['definitions'] ?? null) ? count($res['definitions']) : 0,
                is_array($res['references'] ?? null) ? count($res['references']) : 0,
            ));

            return;
        }

        $output->writeln(json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    /**
     * @param array<string, mixed>|null $details
     */
    private function writeError(
        OutputInterface $output,
        string $format,
        string $code,
        string $message,
        ?string $expectedSnapshot = null,
        ?string $currentSnapshot = null,
        ?array $details = null,
    ): void {
        $error = [
            'code' => $code,
            'message' => $message !== '' ? $message : $code,
        ];
        if ($expectedSnapshot !== null) {
            $error['expected_snapshot'] = $expectedSnapshot;
        }
        if ($currentSnapshot !== null) {
            $error['current_snapshot'] = $currentSnapshot;
        }
        if ($details !== null && $details !== [] && !array_is_list($details)) {
            $error['details'] = $details;
        }

        $envelope = [
            'version' => 1,
            'ok' => false,
            'error' => $error,
        ];

        if ($format === 'text') {
            $output->writeln(sprintf('error [%s]: %s', $code, $error['message']));

            return;
        }

        $output->writeln(json_encode($envelope, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }
}
