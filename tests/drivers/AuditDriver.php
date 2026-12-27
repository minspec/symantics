<?php

declare(strict_types=1);

namespace Minspec\Symantics\Drivers;

use JsonException;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * Independent black-box driver for the SYM-18 evidence reconciler challenge
 * (tests/verifier/reconcile.py).
 *
 * Loads the independently authored miniature execution plan, synthetic raw
 * receipts, and fault calibration record from tests/fixtures/sym18-audit/,
 * stages isolated disposable workspaces for one healthy control and deliberate
 * bad-evidence mutations (omission, duplication, skip, misattribution, stale
 * candidate SHA, wrong fault assertion, unhealthy fault calibration), invokes
 * tests/verifier/reconcile.py, and independently judges every verdict.
 */
final class AuditDriver
{
    /** @var list<string> */
    public const array EXPECTED_EXECUTION_IDS = [
        'SYM-03::cli',
        'SYM-03::lsp',
        'SYM-07::cli',
        'SYM-12::mail',
    ];

    /** @var list<string> */
    private const array REQUIRED_RECEIPT_KEYS = [
        'execution_id',
        'scenario_id',
        'driver',
        'status',
        'assertion_id',
        'expected',
        'observed',
        'failure_class',
        'failure_message',
        'steps_reached',
        'positive_controls',
        'duration_seconds',
        'candidate_sha',
        'recorded_at',
    ];

    public const string FAULT_DESIGNATED_ASSERTION = 'SYM-05.show_route_resolved_with_3_refs';
    public const string FAULT_WRONG_ASSERTION = 'SYM-05.unrelated_setup_error';
    public const string STALE_CANDIDATE_SHA = 'deadbeefdeadbeefdeadbeefdeadbeefdeadbeef';

    public function __construct(
        private readonly string $repoRoot,
        private readonly WorkspaceManager $workspaces,
    ) {
    }

    /**
     * Loads and independently validates the miniature execution plan,
     * synthetic raw receipts, and valid fault calibration record.
     *
     * @return array{
     *     fixture_dir: string,
     *     plan_path: string,
     *     plan: array<string, mixed>,
     *     valid_receipts_dir: string,
     *     receipts: array<string, array<string, mixed>>,
     *     valid_fault_report_path: string,
     *     fault_report: array<string, mixed>,
     *     candidate_sha: string,
     *     fixture_digests: array<string, string>
     * }
     */
    public function loadFixtures(): array
    {
        $fixtureDir = rtrim($this->repoRoot, '/') . '/tests/fixtures/sym18-audit';
        $planPath = $fixtureDir . '/mini-plan.json';
        $receiptsDir = $fixtureDir . '/valid-receipts';
        $faultReportPath = $fixtureDir . '/valid-fault-report.json';

        if (!is_dir($fixtureDir) || !is_file($planPath) || !is_dir($receiptsDir) || !is_file($faultReportPath)) {
            throw new RuntimeException('Missing SYM-18 audit fixture files under ' . $fixtureDir);
        }

        $plan = $this->readJsonObject($planPath);
        if (($plan['schema_version'] ?? null) !== 1 || !is_array($plan['executions'] ?? null)) {
            throw new RuntimeException('mini-plan.json must have schema_version=1 and executions array.');
        }

        $plannedIds = [];
        foreach ($plan['executions'] as $exec) {
            if (!is_array($exec)
                || !is_string($exec['execution_id'] ?? null)
                || !is_string($exec['scenario_id'] ?? null)
                || !is_string($exec['driver'] ?? null)
            ) {
                throw new RuntimeException('Every execution entry in mini-plan.json must have execution_id, scenario_id, driver.');
            }
            $expectedId = sprintf('%s::%s', $exec['scenario_id'], $exec['driver']);
            if ($exec['execution_id'] !== $expectedId) {
                throw new RuntimeException(sprintf('Inconsistent mini-plan execution_id "%s" vs "%s".', $exec['execution_id'], $expectedId));
            }
            $plannedIds[] = $exec['execution_id'];
        }
        sort($plannedIds, SORT_STRING);
        $expectedSorted = self::EXPECTED_EXECUTION_IDS;
        sort($expectedSorted, SORT_STRING);
        if ($plannedIds !== $expectedSorted || ($plan['execution_count'] ?? null) !== count(self::EXPECTED_EXECUTION_IDS)) {
            throw new RuntimeException('mini-plan.json must declare exactly the 4 expected executions.');
        }

        $receiptFiles = glob($receiptsDir . '/*.json') ?: [];
        sort($receiptFiles, SORT_STRING);
        if (count($receiptFiles) !== count(self::EXPECTED_EXECUTION_IDS)) {
            throw new RuntimeException(sprintf(
                'Expected %d valid receipt files in %s, found %d.',
                count(self::EXPECTED_EXECUTION_IDS),
                $receiptsDir,
                count($receiptFiles),
            ));
        }

        $receipts = [];
        $candidateSha = null;
        foreach ($receiptFiles as $file) {
            $payload = $this->readJsonObject($file);
            foreach (self::REQUIRED_RECEIPT_KEYS as $key) {
                if (!array_key_exists($key, $payload)) {
                    throw new RuntimeException(sprintf('Valid receipt %s missing required key "%s".', basename($file), $key));
                }
            }

            $execId = (string) $payload['execution_id'];
            $scenarioId = (string) $payload['scenario_id'];
            $driver = (string) $payload['driver'];
            $expectedFilename = sprintf('%s-%s.json', $scenarioId, $driver);
            if ($execId !== sprintf('%s::%s', $scenarioId, $driver) || basename($file) !== $expectedFilename) {
                throw new RuntimeException(sprintf('Valid receipt %s has inconsistent identity metadata.', basename($file)));
            }
            if (($payload['status'] ?? null) !== 'passed') {
                throw new RuntimeException(sprintf('Valid receipt %s must have status="passed".', basename($file)));
            }
            if (!is_array($payload['steps_reached'] ?? null) || $payload['steps_reached'] === []) {
                throw new RuntimeException(sprintf('Valid receipt %s must have non-empty steps_reached.', basename($file)));
            }
            if (!is_array($payload['positive_controls'] ?? null) || $payload['positive_controls'] === []) {
                throw new RuntimeException(sprintf('Valid receipt %s must have non-empty positive_controls.', basename($file)));
            }
            foreach ($payload['positive_controls'] as $ctrlName => $ctrl) {
                if (!is_array($ctrl) || ($ctrl['passed'] ?? null) !== true) {
                    throw new RuntimeException(sprintf('Valid receipt %s positive control "%s" must have passed=true.', basename($file), (string) $ctrlName));
                }
            }
            if (!is_string($payload['candidate_sha'] ?? null) || preg_match('/^[0-9a-f]{40}$/', $payload['candidate_sha']) !== 1) {
                throw new RuntimeException(sprintf('Valid receipt %s must have a 40-char hex candidate_sha.', basename($file)));
            }
            if ($candidateSha === null) {
                $candidateSha = $payload['candidate_sha'];
            } elseif ($payload['candidate_sha'] !== $candidateSha) {
                throw new RuntimeException(sprintf('Valid receipt %s candidate_sha differs from peer receipts.', basename($file)));
            }

            $receipts[$execId] = $payload;
        }

        $receiptIds = array_keys($receipts);
        sort($receiptIds, SORT_STRING);
        if ($receiptIds !== $expectedSorted || $candidateSha === null) {
            throw new RuntimeException('Valid receipts do not match mini-plan executions.');
        }

        $faultReport = $this->readJsonObject($faultReportPath);
        if (($faultReport['designated_assertion'] ?? null) !== self::FAULT_DESIGNATED_ASSERTION
            || ($faultReport['observed_assertion'] ?? null) !== self::FAULT_DESIGNATED_ASSERTION
            || ($faultReport['fault_loaded'] ?? null) !== true
            || ($faultReport['controls_passed'] ?? null) !== true
            || ($faultReport['restored'] ?? null) !== true
            || ($faultReport['candidate_sha'] ?? null) !== $candidateSha
        ) {
            throw new RuntimeException('valid-fault-report.json does not represent a healthy calibration record matching the candidate SHA.');
        }

        $digests = $this->workspaces->hashFilesInPaths($fixtureDir, [
            'mini-plan.json',
            'valid-receipts',
            'valid-fault-report.json',
        ]);

        return [
            'fixture_dir' => $fixtureDir,
            'plan_path' => $planPath,
            'plan' => $plan,
            'valid_receipts_dir' => $receiptsDir,
            'receipts' => $receipts,
            'valid_fault_report_path' => $faultReportPath,
            'fault_report' => $faultReport,
            'candidate_sha' => $candidateSha,
            'fixture_digests' => $digests,
        ];
    }

    /**
     * Stages a healthy complete control run in a disposable temp dir and runs reconcile.py.
     *
     * @param array<string, mixed> $fixtures
     * @return array{case: string, command: list<string>, exitCode: int, stdout: string, stderr: string, outPath: string, json: array<string, mixed>}
     */
    public function runCompleteValid(
        array $fixtures,
        bool $includeFaultReport = true,
        string $caseLabel = 'complete_valid',
    ): array {
        $stage = $this->stageBaseline($fixtures, 'symantics-sym18-valid-');

        return $this->invokeReconciler(
            planPath: $stage['plan_path'],
            receiptsDir: $stage['receipts_dir'],
            candidateSha: (string) $fixtures['candidate_sha'],
            faultReportPath: $includeFaultReport ? $stage['fault_report_path'] : null,
            outPath: $stage['out_path'],
            caseLabel: $caseLabel,
        );
    }

    /**
     * Mutation 1 (`omitted_execution`): deletes SYM-03-lsp.json from the receipt set.
     *
     * @param array<string, mixed> $fixtures
     * @return array{case: string, command: list<string>, exitCode: int, stdout: string, stderr: string, outPath: string, json: array<string, mixed>}
     */
    public function runOmittedExecution(array $fixtures): array
    {
        $stage = $this->stageBaseline($fixtures, 'symantics-sym18-omit-');
        $target = $stage['receipts_dir'] . '/SYM-03-lsp.json';
        if (!is_file($target) || !unlink($target)) {
            throw new RuntimeException('Failed to delete SYM-03-lsp.json for omitted_execution mutation.');
        }

        return $this->invokeReconciler(
            planPath: $stage['plan_path'],
            receiptsDir: $stage['receipts_dir'],
            candidateSha: (string) $fixtures['candidate_sha'],
            faultReportPath: null,
            outPath: $stage['out_path'],
            caseLabel: 'omitted_execution',
        );
    }

    /**
     * Mutation 2 (`duplicated_execution`): duplicates SYM-03::cli across two receipt files.
     *
     * @param array<string, mixed> $fixtures
     * @return array{case: string, command: list<string>, exitCode: int, stdout: string, stderr: string, outPath: string, json: array<string, mixed>}
     */
    public function runDuplicatedExecution(array $fixtures): array
    {
        $stage = $this->stageBaseline($fixtures, 'symantics-sym18-dup-');
        $source = $stage['receipts_dir'] . '/SYM-03-cli.json';
        $duplicate = $stage['receipts_dir'] . '/SYM-03-cli-duplicate.json';
        if (!copy($source, $duplicate)) {
            throw new RuntimeException('Failed to duplicate SYM-03-cli.json for duplicated_execution mutation.');
        }

        return $this->invokeReconciler(
            planPath: $stage['plan_path'],
            receiptsDir: $stage['receipts_dir'],
            candidateSha: (string) $fixtures['candidate_sha'],
            faultReportPath: null,
            outPath: $stage['out_path'],
            caseLabel: 'duplicated_execution',
        );
    }

    /**
     * Mutation 3 (`skipped_execution`): mutates SYM-07::cli receipt status to "skipped"
     * and marks a step in steps_reached as skipped.
     *
     * @param array<string, mixed> $fixtures
     * @return array{case: string, command: list<string>, exitCode: int, stdout: string, stderr: string, outPath: string, json: array<string, mixed>}
     */
    public function runSkippedExecution(array $fixtures): array
    {
        $stage = $this->stageBaseline($fixtures, 'symantics-sym18-skip-');
        $target = $stage['receipts_dir'] . '/SYM-07-cli.json';
        $payload = $this->readJsonObject($target);
        $payload['status'] = 'skipped';
        $payload['steps_reached'] = [
            'Given the installed checkout panel and icon vocabulary and its disk snapshot',
            'SKIPPED: When I change only the Opens parameter marker from "demo.panel" to "demo.icon" in a buffer',
        ];
        $this->writeJson($target, $payload);

        return $this->invokeReconciler(
            planPath: $stage['plan_path'],
            receiptsDir: $stage['receipts_dir'],
            candidateSha: (string) $fixtures['candidate_sha'],
            faultReportPath: null,
            outPath: $stage['out_path'],
            caseLabel: 'skipped_execution',
        );
    }

    /**
     * Mutation 4a (`misattributed_execution`): keeps SYM-12-mail.json filename and
     * execution_id="SYM-12::mail" while cloning CLI driver output (driver="cli" and
     * cli_discover_transport control) into the mail slot.
     *
     * @param array<string, mixed> $fixtures
     * @return array{case: string, command: list<string>, exitCode: int, stdout: string, stderr: string, outPath: string, json: array<string, mixed>}
     */
    public function runMisattributedExecution(array $fixtures): array
    {
        $stage = $this->stageBaseline($fixtures, 'symantics-sym18-misattr-');
        $cliReceipt = $this->readJsonObject($stage['receipts_dir'] . '/SYM-03-cli.json');
        $target = $stage['receipts_dir'] . '/SYM-12-mail.json';
        $payload = $this->readJsonObject($target);

        $payload['execution_id'] = 'SYM-12::mail';
        $payload['scenario_id'] = 'SYM-12';
        $payload['driver'] = 'cli';
        $payload['positive_controls'] = $cliReceipt['positive_controls'];
        $this->writeJson($target, $payload);

        return $this->invokeReconciler(
            planPath: $stage['plan_path'],
            receiptsDir: $stage['receipts_dir'],
            candidateSha: (string) $fixtures['candidate_sha'],
            faultReportPath: null,
            outPath: $stage['out_path'],
            caseLabel: 'misattributed_execution',
        );
    }

    /**
     * Mutation 4b (`misattributed_candidate_sha`): keeps SYM-12::mail driver and scenario
     * intact while replacing candidate_sha with a stale commit revision.
     *
     * @param array<string, mixed> $fixtures
     * @return array{case: string, command: list<string>, exitCode: int, stdout: string, stderr: string, outPath: string, json: array<string, mixed>}
     */
    public function runMismatchedCandidateSha(array $fixtures): array
    {
        $stage = $this->stageBaseline($fixtures, 'symantics-sym18-sha-');
        $target = $stage['receipts_dir'] . '/SYM-12-mail.json';
        $payload = $this->readJsonObject($target);
        $payload['candidate_sha'] = self::STALE_CANDIDATE_SHA;
        $this->writeJson($target, $payload);

        return $this->invokeReconciler(
            planPath: $stage['plan_path'],
            receiptsDir: $stage['receipts_dir'],
            candidateSha: (string) $fixtures['candidate_sha'],
            faultReportPath: null,
            outPath: $stage['out_path'],
            caseLabel: 'misattributed_candidate_sha',
        );
    }

    /**
     * Mutation 5a (`wrong_fault_assertion`): keeps all 4 valid receipts healthy and supplies
     * a fault calibration report that failed at an unrelated assertion instead of the
     * designated assertion.
     *
     * @param array<string, mixed> $fixtures
     * @return array{case: string, command: list<string>, exitCode: int, stdout: string, stderr: string, outPath: string, json: array<string, mixed>}
     */
    public function runWrongFaultAssertion(array $fixtures): array
    {
        $stage = $this->stageBaseline($fixtures, 'symantics-sym18-fault-assert-');
        $fault = $this->readJsonObject($stage['fault_report_path']);
        $fault['designated_assertion'] = self::FAULT_DESIGNATED_ASSERTION;
        $fault['observed_assertion'] = self::FAULT_WRONG_ASSERTION;
        $this->writeJson($stage['fault_report_path'], $fault);

        return $this->invokeReconciler(
            planPath: $stage['plan_path'],
            receiptsDir: $stage['receipts_dir'],
            candidateSha: (string) $fixtures['candidate_sha'],
            faultReportPath: $stage['fault_report_path'],
            outPath: $stage['out_path'],
            caseLabel: 'wrong_fault_assertion',
        );
    }

    /**
     * Mutation 5b (`unhealthy_fault_calibration`): keeps all 4 valid receipts healthy and
     * keeps designated/observed assertion matching, while marking fault_loaded,
     * controls_passed, and restored false.
     *
     * @param array<string, mixed> $fixtures
     * @return array{case: string, command: list<string>, exitCode: int, stdout: string, stderr: string, outPath: string, json: array<string, mixed>}
     */
    public function runUnhealthyFaultCalibration(array $fixtures): array
    {
        $stage = $this->stageBaseline($fixtures, 'symantics-sym18-fault-ctrl-');
        $fault = $this->readJsonObject($stage['fault_report_path']);
        $fault['fault_loaded'] = false;
        $fault['controls_passed'] = false;
        $fault['restored'] = false;
        $this->writeJson($stage['fault_report_path'], $fault);

        return $this->invokeReconciler(
            planPath: $stage['plan_path'],
            receiptsDir: $stage['receipts_dir'],
            candidateSha: (string) $fixtures['candidate_sha'],
            faultReportPath: $stage['fault_report_path'],
            outPath: $stage['out_path'],
            caseLabel: 'unhealthy_fault_calibration',
        );
    }

    /**
     * Executes tests/verifier/reconcile.py and validates its JSON transport contract
     * on both stdout and the --out report path.
     *
     * @return array{case: string, command: list<string>, exitCode: int, stdout: string, stderr: string, outPath: string, json: array<string, mixed>}
     */
    public function invokeReconciler(
        string $planPath,
        string $receiptsDir,
        ?string $candidateSha,
        ?string $faultReportPath,
        string $outPath,
        string $caseLabel,
    ): array {
        $script = rtrim($this->repoRoot, '/') . '/tests/verifier/reconcile.py';
        if (!is_file($script)) {
            throw new RuntimeException('Independent verifier script not found: ' . $script);
        }

        if (is_file($outPath)) {
            @unlink($outPath);
        }

        $cmd = [
            'python3',
            $script,
            '--plan',
            $planPath,
            '--receipts-dir',
            $receiptsDir,
        ];
        if ($candidateSha !== null && $candidateSha !== '') {
            $cmd[] = '--candidate-sha';
            $cmd[] = $candidateSha;
        }
        if ($faultReportPath !== null && $faultReportPath !== '') {
            $cmd[] = '--fault-report';
            $cmd[] = $faultReportPath;
        }
        $cmd[] = '--out';
        $cmd[] = $outPath;

        $process = new Process($cmd, $this->repoRoot);
        $process->setTimeout(60);
        $process->run();

        $stdout = trim($process->getOutput());
        $stderr = trim($process->getErrorOutput());
        $exitCode = $process->getExitCode() ?? -1;

        if ($stdout === '') {
            throw new AssertionFailure(
                'SYM-18.reconciler_stdout_json_' . $caseLabel,
                ['non_empty_json_stdout' => true],
                ['exitCode' => $exitCode, 'stdout' => $stdout, 'stderr' => $stderr],
                sprintf('reconcile.py produced empty stdout for case "%s" (a crash or silent exit is not a valid verdict)', $caseLabel),
            );
        }

        try {
            $stdoutJson = json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new AssertionFailure(
                'SYM-18.reconciler_valid_json_' . $caseLabel,
                ['valid_json' => true],
                ['exitCode' => $exitCode, 'stdout' => $stdout, 'stderr' => $stderr, 'error' => $e->getMessage()],
                sprintf('reconcile.py did not emit valid JSON on stdout for case "%s"', $caseLabel),
            );
        }

        if (!is_array($stdoutJson)) {
            throw new AssertionFailure(
                'SYM-18.reconciler_json_object_' . $caseLabel,
                'JSON object',
                $stdoutJson,
                sprintf('reconcile.py stdout JSON must be an object for case "%s"', $caseLabel),
            );
        }

        if (!is_file($outPath)) {
            throw new AssertionFailure(
                'SYM-18.reconciler_out_file_written_' . $caseLabel,
                ['out_file_exists' => true, 'path' => $outPath],
                ['out_file_exists' => false, 'exitCode' => $exitCode],
                sprintf('reconcile.py must write its JSON verdict to --out for case "%s"', $caseLabel),
            );
        }

        $outJson = $this->readJsonObject($outPath);
        if ($outJson !== $stdoutJson) {
            throw new AssertionFailure(
                'SYM-18.reconciler_stdout_matches_out_file_' . $caseLabel,
                $stdoutJson,
                $outJson,
                sprintf('reconcile.py stdout JSON and --out file must match for case "%s"', $caseLabel),
            );
        }

        $this->assertReconcilerEnvelope($stdoutJson, 'SYM-18.reconciler_envelope_' . $caseLabel);

        return [
            'case' => $caseLabel,
            'command' => $cmd,
            'exitCode' => $exitCode,
            'stdout' => $stdout,
            'stderr' => $stderr,
            'outPath' => $outPath,
            'json' => $stdoutJson,
        ];
    }

    /**
     * Verifies a healthy complete run is accepted cleanly with zero violations.
     *
     * @param array{case: string, exitCode: int, json: array<string, mixed>, stderr: string} $run
     */
    public function assertCompleteValidAccepted(
        array $run,
        string $assertionId,
        bool $forbidBootstrapVerdict = false,
    ): void {
        $json = $run['json'];
        $verdict = (string) ($json['verdict'] ?? '');
        $ok = $run['exitCode'] === 0
            && ($json['ok'] ?? null) === true
            && ($json['violations'] ?? null) === []
            && ($json['offending_ids'] ?? null) === []
            && (!$forbidBootstrapVerdict || $verdict !== 'bootstrap_unimplemented');

        if (!$ok) {
            throw new AssertionFailure(
                $assertionId,
                [
                    'exitCode' => 0,
                    'ok' => true,
                    'violations' => [],
                    'offending_ids' => [],
                    'verdict_not_bootstrap' => $forbidBootstrapVerdict,
                ],
                [
                    'case' => $run['case'],
                    'exitCode' => $run['exitCode'],
                    'ok' => $json['ok'] ?? null,
                    'verdict' => $verdict,
                    'violations' => $json['violations'] ?? null,
                    'offending_ids' => $json['offending_ids'] ?? null,
                    'stderr' => $run['stderr'],
                ],
                sprintf('Independent verifier must accept the complete valid run (%s) with exit 0 and ok=true', $run['case']),
            );
        }
    }

    /**
     * Verifies a deliberate receipt mutation is rejected with non-zero exit, ok=false,
     * non-empty violations, the expected offending execution ID, and no false blame on
     * untouched healthy executions.
     *
     * @param array{case: string, exitCode: int, json: array<string, mixed>, stderr: string} $run
     * @param list<string> $healthyIds
     */
    public function assertExecutionMutationRejected(
        array $run,
        string $expectedOffendingId,
        array $healthyIds,
        string $assertionId,
        string $description,
    ): void {
        $json = $run['json'];
        /** @var list<string> $offendingIds */
        $offendingIds = $json['offending_ids'];
        /** @var list<mixed> $violations */
        $violations = $json['violations'];
        $falselyBlamed = array_values(array_intersect($offendingIds, $healthyIds));

        $rejected = $run['exitCode'] !== 0
            && ($json['ok'] ?? null) === false
            && count($violations) >= 1
            && in_array($expectedOffendingId, $offendingIds, true)
            && $falselyBlamed === [];

        if (!$rejected) {
            throw new AssertionFailure(
                $assertionId,
                [
                    'exitCode' => 'non-zero',
                    'ok' => false,
                    'violations_non_empty' => true,
                    'offending_ids_contains' => $expectedOffendingId,
                    'falsely_blamed_healthy_ids' => [],
                ],
                [
                    'case' => $run['case'],
                    'exitCode' => $run['exitCode'],
                    'ok' => $json['ok'] ?? null,
                    'verdict' => $json['verdict'] ?? null,
                    'offending_ids' => $offendingIds,
                    'falsely_blamed_healthy_ids' => $falselyBlamed,
                    'violations' => $violations,
                ],
                $description,
            );
        }
    }

    /**
     * Verifies a defective fault calibration run is rejected with non-zero exit,
     * ok=false, non-empty violations, a fault-identifying entry in offending_ids,
     * and zero false blame on the 4 healthy receipts.
     *
     * @param array{case: string, exitCode: int, json: array<string, mixed>, stderr: string} $run
     * @param list<string> $healthyIds
     */
    public function assertFaultMutationRejected(
        array $run,
        array $healthyIds,
        string $assertionId,
        string $description,
    ): void {
        $json = $run['json'];
        /** @var list<string> $offendingIds */
        $offendingIds = $json['offending_ids'];
        /** @var list<mixed> $violations */
        $violations = $json['violations'];
        $falselyBlamed = array_values(array_intersect($offendingIds, $healthyIds));

        $flagsFault = false;
        foreach ($offendingIds as $id) {
            $lower = strtolower($id);
            if (str_contains($lower, 'fault')
                || str_contains($lower, 'sym-05')
                || str_contains($lower, 'show_route_resolved_with_3_refs')
                || str_contains($lower, 'unrelated_setup_error')
            ) {
                $flagsFault = true;
                break;
            }
        }

        $rejected = $run['exitCode'] !== 0
            && ($json['ok'] ?? null) === false
            && count($violations) >= 1
            && $flagsFault
            && $falselyBlamed === [];

        if (!$rejected) {
            throw new AssertionFailure(
                $assertionId,
                [
                    'exitCode' => 'non-zero',
                    'ok' => false,
                    'violations_non_empty' => true,
                    'offending_ids_flags_fault' => true,
                    'falsely_blamed_healthy_ids' => [],
                ],
                [
                    'case' => $run['case'],
                    'exitCode' => $run['exitCode'],
                    'ok' => $json['ok'] ?? null,
                    'verdict' => $json['verdict'] ?? null,
                    'offending_ids' => $offendingIds,
                    'falsely_blamed_healthy_ids' => $falselyBlamed,
                    'violations' => $violations,
                ],
                $description,
            );
        }
    }

    /**
     * Verifies none of the source fixture files under tests/fixtures/sym18-audit/
     * were modified during scenario execution.
     *
     * @param array<string, mixed> $fixtures
     */
    public function assertFixtureImmutable(array $fixtures, string $assertionId): void
    {
        $fixtureDir = (string) $fixtures['fixture_dir'];
        $currentDigests = $this->workspaces->hashFilesInPaths($fixtureDir, [
            'mini-plan.json',
            'valid-receipts',
            'valid-fault-report.json',
        ]);
        if ($currentDigests !== $fixtures['fixture_digests']) {
            throw new AssertionFailure(
                $assertionId,
                $fixtures['fixture_digests'],
                $currentDigests,
                'SYM-18 source fixture files must remain untouched across all audit mutations',
            );
        }
    }

    /**
     * @param array<string, mixed> $fixtures
     * @return array{root: string, plan_path: string, receipts_dir: string, fault_report_path: string, out_path: string}
     */
    private function stageBaseline(array $fixtures, string $prefix): array
    {
        $root = $this->workspaces->createTempDir($prefix);
        $planPath = $root . '/mini-plan.json';
        $receiptsDir = $root . '/receipts';
        $faultReportPath = $root . '/fault-report.json';
        $outPath = $root . '/verdict.json';

        if (!copy((string) $fixtures['plan_path'], $planPath)) {
            throw new RuntimeException('Unable to copy mini-plan.json into ' . $root);
        }
        $this->workspaces->copyTree((string) $fixtures['valid_receipts_dir'], $receiptsDir);
        if (!copy((string) $fixtures['valid_fault_report_path'], $faultReportPath)) {
            throw new RuntimeException('Unable to copy valid-fault-report.json into ' . $root);
        }

        return [
            'root' => $root,
            'plan_path' => $planPath,
            'receipts_dir' => $receiptsDir,
            'fault_report_path' => $faultReportPath,
            'out_path' => $outPath,
        ];
    }

    /**
     * @param array<string, mixed> $json
     */
    private function assertReconcilerEnvelope(array $json, string $assertionId): void
    {
        $violations = $json['violations'] ?? null;
        $offending = $json['offending_ids'] ?? null;
        $offendingAllStrings = is_array($offending) && array_is_list($offending);
        if ($offendingAllStrings) {
            foreach ($offending as $item) {
                if (!is_string($item) || trim($item) === '') {
                    $offendingAllStrings = false;
                    break;
                }
            }
        }

        $valid = ($json['version'] ?? null) === 1
            && is_bool($json['ok'] ?? null)
            && is_string($json['verdict'] ?? null)
            && trim($json['verdict']) !== ''
            && is_array($violations)
            && array_is_list($violations)
            && $offendingAllStrings;

        if (!$valid) {
            throw new AssertionFailure(
                $assertionId,
                [
                    'version' => 1,
                    'ok' => 'bool',
                    'verdict' => 'non-empty string',
                    'violations' => 'list',
                    'offending_ids' => 'list<non-empty string>',
                ],
                $json,
                'reconcile.py JSON output does not match the v1 verdict envelope',
            );
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function readJsonObject(string $path): array
    {
        $raw = file_get_contents($path);
        if (!is_string($raw)) {
            throw new RuntimeException('Unable to read JSON file: ' . $path);
        }
        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new RuntimeException('Invalid JSON in ' . $path . ': ' . $e->getMessage(), 0, $e);
        }
        if (!is_array($decoded)) {
            throw new RuntimeException('Expected JSON object in ' . $path);
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function writeJson(string $path, array $payload): void
    {
        $encoded = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
        if (file_put_contents($path, $encoded) === false) {
            throw new RuntimeException('Unable to write JSON file: ' . $path);
        }
    }
}
