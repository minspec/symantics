<?php

declare(strict_types=1);

namespace Minspec\Symantics\Drivers;

use Throwable;

final class ReceiptRecorder
{
    private string $scenarioId = 'UNKNOWN';
    private string $driver = 'unknown';
    private float $startedAt = 0.0;
    /** @var list<string> */
    private array $stepsReached = [];
    /** @var array<string, array{passed: bool, detail: mixed}> */
    private array $positiveControls = [];
    private ?string $failedAssertionId = null;
    private mixed $expected = null;
    private mixed $observed = null;
    private ?string $failureClass = null;
    private ?string $failureMessage = null;
    private string $repoRoot;

    public function __construct(string $repoRoot)
    {
        $this->repoRoot = rtrim($repoRoot, '/');
    }

    public function start(string $scenarioId, string $driver): void
    {
        $this->scenarioId = $scenarioId;
        $this->driver = $driver;
        $this->startedAt = microtime(true);
        $this->stepsReached = [];
        $this->positiveControls = [];
        $this->failedAssertionId = null;
        $this->expected = null;
        $this->observed = null;
        $this->failureClass = null;
        $this->failureMessage = null;
    }

    public function recordStep(string $stepText): void
    {
        $this->stepsReached[] = $stepText;
    }

    public function recordPositiveControl(string $name, bool $passed, mixed $detail = null): void
    {
        $this->positiveControls[$name] = [
            'passed' => $passed,
            'detail' => $detail,
        ];
    }

    public function recordFailure(Throwable $throwable): void
    {
        if ($this->failureMessage !== null) {
            return;
        }

        $this->failureClass = $throwable::class;
        $this->failureMessage = $throwable->getMessage();

        if ($throwable instanceof AssertionFailure) {
            $this->failedAssertionId = $throwable->assertionId;
            $this->expected = $throwable->expected;
            $this->observed = $throwable->observed;
        }
    }

    public function flush(bool $passed): void
    {
        $receiptDir = getenv('SYMANTICS_RECEIPT_DIR');
        if (!is_string($receiptDir) || trim($receiptDir) === '') {
            return;
        }

        $receiptDir = rtrim($receiptDir, '/');
        if (!is_dir($receiptDir) && !mkdir($receiptDir, 0775, true) && !is_dir($receiptDir)) {
            return;
        }

        $duration = $this->startedAt > 0.0 ? round(microtime(true) - $this->startedAt, 3) : 0.0;

        $payload = [
            'execution_id' => sprintf('%s::%s', $this->scenarioId, $this->driver),
            'scenario_id' => $this->scenarioId,
            'driver' => $this->driver,
            'status' => $passed ? 'passed' : 'failed',
            'assertion_id' => $passed ? null : $this->failedAssertionId,
            'expected' => $passed ? null : $this->expected,
            'observed' => $passed ? null : $this->observed,
            'failure_class' => $passed ? null : $this->failureClass,
            'failure_message' => $passed ? null : $this->failureMessage,
            'steps_reached' => $this->stepsReached,
            'positive_controls' => $this->positiveControls,
            'duration_seconds' => $duration,
            'candidate_sha' => $this->resolveCandidateSha(),
            'recorded_at' => gmdate('c'),
        ];

        $fileName = sprintf('%s/%s-%s.json', $receiptDir, $this->scenarioId, $this->driver);
        file_put_contents(
            $fileName,
            json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n",
        );
    }

    private function resolveCandidateSha(): string
    {
        $output = @shell_exec('git -C ' . escapeshellarg($this->repoRoot) . ' rev-parse HEAD 2>/dev/null');

        return is_string($output) && trim($output) !== '' ? trim($output) : 'unknown';
    }
}
