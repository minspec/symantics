<?php

declare(strict_types=1);

namespace Minspec\Symantics\Drivers;

use JsonException;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * Independent black-box driver for the SYM-16 CUE + AnTT bounded uniqueness
 * proof pipeline (research/proof/verify_proof.py).
 *
 * Probes external proof binaries (cue, antt, antt-core), verifies consumer-installed
 * vendor/bin/symantics positive controls against tests/fixtures/sym16-proof/workspace,
 * executes verify_proof.py, and independently audits CUE validation, bidirectional
 * reconciliation, AnTT checking, antt-core replay, owner-collapsed counterexample
 * rejection, missing/corrupted receipt rejection, and distinct evidence categories.
 */
final class ProofDriver
{
    private const array REQUIRED_CASE_IDS = [
        'complete_unique_panel',
        'duplicate_same_owner_route',
        'incomplete_domain_gap',
        'unique_def_with_incomplete_refs',
        'missing_no_gaps',
    ];

    private const array REQUIRED_EVIDENCE_CATEGORIES = [
        'declared',
        'observed',
        'checked_under_assumptions',
        'rejected',
        'stale',
        'unavailable',
    ];

    public function __construct(
        private readonly string $repoRoot,
    ) {
    }

    /**
     * Loads and validates the independently authored proof inventory.
     *
     * @return array<string, mixed>
     */
    public function loadCases(string $casesPath): array
    {
        if (!is_file($casesPath)) {
            throw new RuntimeException('Proof cases fixture not found: ' . $casesPath);
        }
        $raw = file_get_contents($casesPath);
        if (!is_string($raw)) {
            throw new RuntimeException('Unable to read proof cases fixture: ' . $casesPath);
        }
        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new RuntimeException('Invalid JSON in cases.json: ' . $e->getMessage(), 0, $e);
        }
        if (!is_array($decoded) || !is_array($decoded['cases'] ?? null)) {
            throw new RuntimeException('cases.json must contain a "cases" array.');
        }

        $seenIds = [];
        foreach ($decoded['cases'] as $case) {
            if (!is_array($case) || !is_string($case['id'] ?? null)) {
                throw new RuntimeException('Every case in cases.json must be an object with string id.');
            }
            $seenIds[$case['id']] = true;
        }
        foreach (self::REQUIRED_CASE_IDS as $reqId) {
            if (!isset($seenIds[$reqId])) {
                throw new RuntimeException(sprintf('cases.json missing required case "%s".', $reqId));
            }
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    /**
     * Probes local CUE, AnTT, and antt-core binaries as a positive control.
     *
     * @return array{
     *     all_available: bool,
     *     cue: array{available: bool, path: ?string, version: ?string},
     *     antt: array{available: bool, path: ?string, version: ?string},
     *     antt_core: array{available: bool, path: ?string}
     * }
     */
    public function probeToolchain(): array
    {
        $homeRaw = getenv('HOME');
        $home = is_string($homeRaw) && trim($homeRaw) !== '' ? rtrim(trim($homeRaw), '/') : null;

        $cueCandidates = ['/usr/local/bin/cue', '/usr/bin/cue'];
        $anttCandidates = ['/tmp/symantics-baselines/rattle/antt/target/release/antt', '/usr/local/bin/antt'];
        $anttCoreCandidates = ['/tmp/symantics-baselines/rattle/antt/target/release/antt-core', '/usr/local/bin/antt-core'];
        if ($home !== null) {
            array_unshift($cueCandidates, $home . '/.local/bin/cue');
            $anttCandidates[] = $home . '/.local/bin/antt';
            $anttCandidates[] = $home . '/.cargo/bin/antt';
            $anttCoreCandidates[] = $home . '/.local/bin/antt-core';
            $anttCoreCandidates[] = $home . '/.cargo/bin/antt-core';
        }

        $cuePath = $this->findExecutable('CUE_BIN', 'cue', $cueCandidates);
        $anttPath = $this->findExecutable('ANTT_BIN', 'antt', $anttCandidates);
        $anttCorePath = $this->findExecutable('ANTT_CORE_BIN', 'antt-core', $anttCoreCandidates);

        $cueVersion = $cuePath !== null ? $this->readFirstLine([$cuePath, 'version']) : null;
        $anttVersion = $anttPath !== null ? $this->readFirstLine([$anttPath, '--version']) : null;

        $cueOk = $cuePath !== null && $cueVersion !== null;
        $anttOk = $anttPath !== null && $anttVersion !== null;
        $anttCoreOk = $anttCorePath !== null && is_executable($anttCorePath);

        return [
            'all_available' => $cueOk && $anttOk && $anttCoreOk,
            'cue' => ['available' => $cueOk, 'path' => $cuePath, 'version' => $cueVersion],
            'antt' => ['available' => $anttOk, 'path' => $anttPath, 'version' => $anttVersion],
            'antt_core' => ['available' => $anttCoreOk, 'path' => $anttCorePath],
        ];
    }

    /**
     * Positive control: executes consumer-installed vendor/bin/symantics resolve
     * for every case in cases.json against the isolated workspace and verifies
     * real CLI observations match the independently labelled expectations.
     *
     * @param array<string, mixed> $casesPayload
     * @return array<string, array<string, mixed>>
     */
    public function verifyWorkspacePositiveControl(
        CliDriver $cli,
        string $workspaceDir,
        array $casesPayload,
    ): array {
        $symanticsBin = $cli->assertInstalledBinary($workspaceDir);
        $observations = [];

        foreach ($casesPayload['cases'] as $case) {
            /** @var array<string, mixed> $case */
            $caseId = (string) $case['id'];
            $subpath = is_string($case['workspace_subpath'] ?? null) ? trim($case['workspace_subpath']) : '.';
            $projectRoot = ($subpath === '' || $subpath === '.')
                ? $workspaceDir
                : rtrim($workspaceDir, '/') . '/' . ltrim($subpath, '/');

            $payload = [
                'key' => [
                    'domain' => (string) $case['key']['domain'],
                    'value' => (string) $case['key']['value'],
                ],
            ];
            $process = new Process(
                [PHP_BINARY, $symanticsBin, 'resolve', '--project-root=' . $projectRoot, '--format=json', '--stdin-json'],
                $workspaceDir,
            );
            $process->setInput(json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            $process->setTimeout(60);
            $process->run();

            $stdout = trim($process->getOutput());
            $exitCode = $process->getExitCode() ?? -1;
            if ($exitCode !== 0 || $stdout === '') {
                throw new AssertionFailure(
                    'SYM-16.positive_control_cli_resolve_' . $caseId,
                    ['exitCode' => 0, 'non_empty_json' => true],
                    ['exitCode' => $exitCode, 'stdout' => $stdout, 'stderr' => trim($process->getErrorOutput())],
                    sprintf('Installed vendor/bin/symantics resolve failed for positive-control case "%s"', $caseId),
                );
            }

            /** @var array<string, mixed> $decoded */
            $decoded = json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);
            $result = is_array($decoded['result'] ?? null) ? $decoded['result'] : [];

            $expectedState = (string) $case['expected_state'];
            $actualState = $result['state'] ?? null;
            if ($actualState !== $expectedState) {
                throw new AssertionFailure(
                    'SYM-16.positive_control_state_' . $caseId,
                    $expectedState,
                    $result,
                    sprintf('Installed CLI resolver state mismatch on positive-control case "%s"', $caseId),
                );
            }

            $expectedDefs = is_array($case['expected_definitions'] ?? null) ? $case['expected_definitions'] : [];
            $actualDefs = is_array($result['definitions'] ?? null) ? $result['definitions'] : [];
            if (count($actualDefs) !== count($expectedDefs)) {
                throw new AssertionFailure(
                    'SYM-16.positive_control_def_count_' . $caseId,
                    count($expectedDefs),
                    $actualDefs,
                    sprintf('Installed CLI resolver definition count mismatch on positive-control case "%s"', $caseId),
                );
            }

            foreach ($expectedDefs as $idx => $expDef) {
                $actDef = is_array($actualDefs[$idx] ?? null) ? $actualDefs[$idx] : [];
                if (($actDef['owner'] ?? null) !== $expDef['owner']
                    || ($actDef['file'] ?? null) !== $expDef['file']
                    || ($actDef['line'] ?? null) !== $expDef['line']
                    || ($actDef['ordinal'] ?? null) !== $expDef['ordinal']
                ) {
                    throw new AssertionFailure(
                        'SYM-16.positive_control_def_site_' . $caseId . '_' . $idx,
                        [
                            'owner' => $expDef['owner'],
                            'file' => $expDef['file'],
                            'line' => $expDef['line'],
                            'ordinal' => $expDef['ordinal'],
                        ],
                        $actDef,
                        sprintf('Installed CLI resolver site #%d mismatch on positive-control case "%s"', $idx, $caseId),
                    );
                }
            }

            $expectedDefGaps = is_array($case['expected_definition_gaps'] ?? null) ? $case['expected_definition_gaps'] : [];
            $actualDefGaps = is_array($result['gaps']['definitions'] ?? null) ? $result['gaps']['definitions'] : [];
            sort($expectedDefGaps, SORT_STRING);
            sort($actualDefGaps, SORT_STRING);
            if ($actualDefGaps !== $expectedDefGaps) {
                throw new AssertionFailure(
                    'SYM-16.positive_control_def_gaps_' . $caseId,
                    $expectedDefGaps,
                    $actualDefGaps,
                    sprintf('Installed CLI resolver definition gaps mismatch on positive-control case "%s"', $caseId),
                );
            }

            $expectedRefGaps = is_array($case['expected_reference_gaps'] ?? null) ? $case['expected_reference_gaps'] : [];
            $actualRefGaps = is_array($result['gaps']['references'] ?? null) ? $result['gaps']['references'] : [];
            sort($expectedRefGaps, SORT_STRING);
            sort($actualRefGaps, SORT_STRING);
            if ($actualRefGaps !== $expectedRefGaps) {
                throw new AssertionFailure(
                    'SYM-16.positive_control_ref_gaps_' . $caseId,
                    $expectedRefGaps,
                    $actualRefGaps,
                    sprintf('Installed CLI resolver reference gaps mismatch on positive-control case "%s"', $caseId),
                );
            }

            $observations[$caseId] = [
                'state' => $actualState,
                'definitions_count' => count($actualDefs),
                'definition_gaps' => $actualDefGaps,
                'reference_gaps' => $actualRefGaps,
                'snapshot' => $result['snapshot'] ?? null,
            ];
        }

        return $observations;
    }

    /**
     * Executes research/proof/verify_proof.py using the consumer-installed
     * vendor/bin/symantics binary and parses its structured JSON report.
     *
     * @param array<string, mixed> $toolchain
     * @return array{exitCode: int, stdout: string, stderr: string, json: array<string, mixed>, source: string}
     */
    public function runProof(
        string $casesPath,
        string $workspaceDir,
        string $symanticsBin,
        string $outPath,
        array $toolchain = [],
    ): array {
        $script = rtrim($this->repoRoot, '/') . '/research/proof/verify_proof.py';
        if (!is_file($script)) {
            throw new RuntimeException('Proof verification script not found: ' . $script);
        }

        if (is_file($outPath)) {
            @unlink($outPath);
        }

        $cmd = [
            'python3',
            $script,
            '--cases=' . $casesPath,
            '--workspace=' . $workspaceDir,
            '--symantics-bin=' . $symanticsBin,
            '--out=' . $outPath,
        ];

        $env = $_ENV;
        $extraPaths = [];
        if (is_string($toolchain['cue']['path'] ?? null)) {
            $env['CUE_BIN'] = $toolchain['cue']['path'];
            $extraPaths[] = dirname($toolchain['cue']['path']);
        }
        if (is_string($toolchain['antt']['path'] ?? null)) {
            $env['ANTT_BIN'] = $toolchain['antt']['path'];
            $extraPaths[] = dirname($toolchain['antt']['path']);
        }
        if (is_string($toolchain['antt_core']['path'] ?? null)) {
            $env['ANTT_CORE_BIN'] = $toolchain['antt_core']['path'];
            $extraPaths[] = dirname($toolchain['antt_core']['path']);
        }
        if ($extraPaths !== []) {
            $basePath = getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin';
            $env['PATH'] = implode(':', array_unique($extraPaths)) . ':' . $basePath;
        }

        $process = new Process($cmd, $this->repoRoot, $env);
        $process->setTimeout(180);
        $process->run();

        $stdout = trim($process->getOutput());
        $stderr = trim($process->getErrorOutput());
        $exitCode = $process->getExitCode() ?? -1;

        $source = 'stdout';
        $rawJson = $stdout;
        if (is_file($outPath)) {
            $fileContent = trim((string) file_get_contents($outPath));
            if ($fileContent !== '') {
                $rawJson = $fileContent;
                $source = 'out_file';
            }
        }

        if ($rawJson === '') {
            throw new RuntimeException(sprintf(
                "verify_proof.py produced empty JSON output (exit %d). stderr:\n%s",
                $exitCode,
                $stderr,
            ));
        }

        try {
            $decoded = json_decode($rawJson, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new RuntimeException(sprintf(
                "verify_proof.py produced invalid JSON via %s (exit %d): %s\n--- output ---\n%s\n--- stderr ---\n%s",
                $source,
                $exitCode,
                $e->getMessage(),
                $rawJson,
                $stderr,
            ), 0, $e);
        }

        if (!is_array($decoded)) {
            throw new RuntimeException('verify_proof.py output JSON did not decode to an object.');
        }

        /** @var array<string, mixed> $decoded */
        return [
            'exitCode' => $exitCode,
            'stdout' => $stdout,
            'stderr' => $stderr,
            'json' => $decoded,
            'source' => $source,
        ];
    }

    /**
     * Asserts CUE inventory validation (cue vet) passed and expected case IDs
     * reconciled with observed CLI resolver results in BOTH directions.
     *
     * @param array<string, mixed> $report
     * @param array<string, mixed> $casesPayload
     */
    public function assertCueValidatedAndReconciled(
        array $report,
        array $casesPayload,
        string $assertionPrefix,
    ): void {
        if (($report['cue_valid'] ?? null) !== true) {
            throw new AssertionFailure(
                $assertionPrefix . '.cue_inventory_valid',
                true,
                $report['cue_valid'] ?? null,
                'CUE inventory validation (cue vet) must pass (cue_valid === true)',
            );
        }

        $cue = is_array($report['cue'] ?? null) ? $report['cue'] : [];
        if (($cue['exit_code'] ?? null) !== 0) {
            throw new AssertionFailure(
                $assertionPrefix . '.cue_vet_exit_zero',
                0,
                $cue['exit_code'] ?? null,
                'cue vet execution must record exit_code === 0',
            );
        }

        $reconciliation = is_array($report['reconciliation'] ?? null) ? $report['reconciliation'] : [];
        $expectedIds = array_map(
            static fn (array $c): string => (string) $c['id'],
            $casesPayload['cases'],
        );
        sort($expectedIds, SORT_STRING);

        $reconciledIds = is_array($reconciliation['matched_ids'] ?? null)
            ? array_values(array_map('strval', $reconciliation['matched_ids']))
            : [];
        sort($reconciledIds, SORT_STRING);

        $missingExpected = is_array($reconciliation['missing_in_observed'] ?? null) ? $reconciliation['missing_in_observed'] : null;
        $unexpectedObserved = is_array($reconciliation['unexpected_in_observed'] ?? null) ? $reconciliation['unexpected_in_observed'] : null;

        if (($reconciliation['bidirectional_ok'] ?? null) !== true
            || $reconciledIds !== $expectedIds
            || $missingExpected !== []
            || $unexpectedObserved !== []
        ) {
            throw new AssertionFailure(
                $assertionPrefix . '.cue_bidirectional_reconciliation',
                [
                    'bidirectional_ok' => true,
                    'matched_ids' => $expectedIds,
                    'missing_in_observed' => [],
                    'unexpected_in_observed' => [],
                ],
                $reconciliation,
                'Expected case IDs and observed resolver results must reconcile in both directions with zero missing or extra IDs',
            );
        }
    }

    /**
     * Asserts AnTT checked the finite projected model cleanly (zero holes, zero
     * axioms), antt-core --show replayed it with last_line === 'passed', and
     * every modeled case matches independent uniqueness invariants.
     *
     * @param array<string, mixed> $report
     * @param array<string, mixed> $casesPayload
     */
    public function assertAnTTCheckedAndReplayed(
        array $report,
        array $casesPayload,
        string $assertionPrefix,
    ): void {
        if (($report['antt_checked'] ?? null) !== true) {
            throw new AssertionFailure(
                $assertionPrefix . '.antt_checked',
                true,
                $report['antt_checked'] ?? null,
                'AnTT must check the projected finite uniqueness model (antt_checked === true)',
            );
        }

        $antt = is_array($report['antt'] ?? null) ? $report['antt'] : [];
        $holes = $antt['holes'] ?? $report['holes'] ?? null;
        $axioms = $antt['axioms'] ?? $report['axioms'] ?? null;
        if ($holes !== 0 || !is_array($axioms) || $axioms !== []) {
            throw new AssertionFailure(
                $assertionPrefix . '.antt_zero_holes_and_axioms',
                ['holes' => 0, 'axioms' => []],
                ['holes' => $holes, 'axioms' => $axioms, 'antt' => $antt],
                'Checked AnTT model must have zero unresolved holes and zero unreviewed axioms',
            );
        }

        if (($report['replay_passed'] ?? null) !== true) {
            throw new AssertionFailure(
                $assertionPrefix . '.antt_core_replay_passed',
                true,
                $report['replay_passed'] ?? null,
                'antt-core --show replay must pass (replay_passed === true)',
            );
        }

        $replay = is_array($report['replay'] ?? null) ? $report['replay'] : [];
        if (($replay['exit_code'] ?? null) !== 0
            || ($replay['last_line'] ?? null) !== 'passed'
            || !is_string($replay['theorem'] ?? null)
            || trim($replay['theorem']) === ''
        ) {
            throw new AssertionFailure(
                $assertionPrefix . '.antt_core_replay_receipt',
                ['exit_code' => 0, 'last_line' => 'passed', 'theorem' => 'non-empty theorem name'],
                $replay,
                'antt-core --show replay must exit 0, name the shown theorem, and end with last_line === "passed"',
            );
        }

        // Verify per-case projected model counts preserve declaration multiplicity and gap rules.
        $projectedCases = is_array($report['cases'] ?? null) ? $report['cases'] : [];
        $byId = [];
        if (array_is_list($projectedCases)) {
            foreach ($projectedCases as $entry) {
                if (is_array($entry) && is_string($entry['id'] ?? null)) {
                    $byId[$entry['id']] = $entry;
                }
            }
        } else {
            foreach ($projectedCases as $k => $entry) {
                if (is_string($k) && is_array($entry)) {
                    $byId[$k] = $entry;
                }
            }
        }

        foreach ($casesPayload['cases'] as $case) {
            /** @var array<string, mixed> $case */
            $id = (string) $case['id'];
            $entry = $byId[$id] ?? null;
            if (!is_array($entry)) {
                throw new AssertionFailure(
                    $assertionPrefix . '.projected_case_present_' . $id,
                    $id,
                    array_keys($byId),
                    sprintf('Proof report must include projected finite model summary for case "%s"', $id),
                );
            }

            $expState = (string) $case['expected_state'];
            $expDefCount = (int) $case['distinct_original_definition_count'];
            $expOwnerCount = (int) $case['distinct_owner_count'];
            $expDefGaps = (array) $case['expected_definition_gaps'];
            $expRefGaps = (array) $case['expected_reference_gaps'];

            $actState = $entry['state'] ?? null;
            $actDefCount = $entry['distinct_original_definitions'] ?? null;
            $actOwnerCount = $entry['distinct_owners'] ?? null;
            $actDefGaps = is_array($entry['definition_gaps'] ?? null) ? $entry['definition_gaps'] : null;
            $actRefGaps = is_array($entry['reference_gaps'] ?? null) ? $entry['reference_gaps'] : null;

            if ($actState !== $expState
                || $actDefCount !== $expDefCount
                || $actOwnerCount !== $expOwnerCount
                || $actDefGaps !== $expDefGaps
                || $actRefGaps !== $expRefGaps
            ) {
                throw new AssertionFailure(
                    $assertionPrefix . '.projected_case_invariants_' . $id,
                    [
                        'state' => $expState,
                        'distinct_original_definitions' => $expDefCount,
                        'distinct_owners' => $expOwnerCount,
                        'definition_gaps' => $expDefGaps,
                        'reference_gaps' => $expRefGaps,
                    ],
                    $entry,
                    sprintf('Projected model entry for case "%s" violated independent multiplicity/gap invariants', $id),
                );
            }

            if ($expState === 'resolved' && ($actDefCount !== 1 || $actDefGaps !== [])) {
                throw new AssertionFailure(
                    $assertionPrefix . '.resolved_uniqueness_invariant_' . $id,
                    ['distinct_original_definitions' => 1, 'definition_gaps' => []],
                    $entry,
                    sprintf('Resolved case "%s" must have exactly 1 distinct original definition and 0 definition gaps', $id),
                );
            }
        }
    }

    /**
     * Asserts that deliberately collapsing the two same-owner declarations
     * (CollisionController::index lines 14 & 15) into 1 target produces an
     * AnTT theorem rejection (NOT a parse error, crash, or timeout).
     *
     * @param array<string, mixed> $report
     */
    public function assertCounterexampleRejected(array $report, string $assertionPrefix): void
    {
        if (($report['counterexample_rejected'] ?? null) !== true) {
            throw new AssertionFailure(
                $assertionPrefix . '.counterexample_rejected',
                true,
                $report['counterexample_rejected'] ?? null,
                'Owner-collapsed same-owner duplicate projection must be rejected by AnTT (counterexample_rejected === true)',
            );
        }

        $ce = is_array($report['counterexample'] ?? null) ? $report['counterexample'] : [];
        $exitCode = $ce['exit_code'] ?? null;
        $isParseError = $ce['is_parse_error'] ?? null;
        $isToolError = $ce['is_tool_error'] ?? null;
        $targetCase = $ce['target_case'] ?? null;
        $output = $ce['output'] ?? $ce['stderr'] ?? $ce['stdout'] ?? null;

        if (!is_int($exitCode)
            || $exitCode === 0
            || $isParseError !== false
            || $isToolError !== false
            || $targetCase !== 'duplicate_same_owner_route'
            || !is_string($output)
            || trim($output) === ''
        ) {
            throw new AssertionFailure(
                $assertionPrefix . '.counterexample_genuine_type_rejection',
                [
                    'target_case' => 'duplicate_same_owner_route',
                    'exit_code' => 'non-zero int',
                    'is_parse_error' => false,
                    'is_tool_error' => false,
                    'output' => 'non-empty AnTT checker rejection output',
                ],
                $ce,
                'Owner-collapsed counterexample must fail AnTT type/uniqueness checking (not a parse error, tool error, or timeout)',
            );
        }
    }

    /**
     * Asserts that withholding or corrupting the antt-core replay receipt
     * cannot confer a checked claim.
     *
     * @param array<string, mixed> $report
     */
    public function assertMissingReceiptRejected(array $report, string $assertionPrefix): void
    {
        if (($report['missing_receipt_rejected'] ?? null) !== true) {
            throw new AssertionFailure(
                $assertionPrefix . '.missing_receipt_rejected',
                true,
                $report['missing_receipt_rejected'] ?? null,
                'Withholding or corrupting checker replay receipt must fail to confer checked status',
            );
        }

        $tamper = is_array($report['receipt_tamper'] ?? null) ? $report['receipt_tamper'] : [];
        $missingRejected = $tamper['missing_receipt_can_claim_checked'] ?? null;
        $corruptedRejected = $tamper['corrupted_receipt_can_claim_checked'] ?? null;

        if ($missingRejected !== false || $corruptedRejected !== false) {
            throw new AssertionFailure(
                $assertionPrefix . '.receipt_tamper_cannot_claim_checked',
                [
                    'missing_receipt_can_claim_checked' => false,
                    'corrupted_receipt_can_claim_checked' => false,
                ],
                $tamper,
                'Both missing and corrupted antt-core replay receipts must explicitly refuse checked status',
            );
        }
    }

    /**
     * Asserts all 6 evidence categories are reported distinctly in report.evidence.
     *
     * @param array<string, mixed> $report
     */
    public function assertDistinctEvidenceCategories(array $report, string $assertionPrefix): void
    {
        $evidence = $report['evidence'] ?? null;
        if (!is_array($evidence)) {
            throw new AssertionFailure(
                $assertionPrefix . '.evidence_object_present',
                self::REQUIRED_EVIDENCE_CATEGORIES,
                $evidence,
                'Proof report must expose distinct evidence categories object',
            );
        }

        $missing = [];
        foreach (self::REQUIRED_EVIDENCE_CATEGORIES as $category) {
            if (!array_key_exists($category, $evidence) || !is_array($evidence[$category])) {
                $missing[] = $category;
            }
        }
        if ($missing !== []) {
            throw new AssertionFailure(
                $assertionPrefix . '.distinct_evidence_categories',
                self::REQUIRED_EVIDENCE_CATEGORIES,
                ['present' => array_keys($evidence), 'missing' => $missing],
                'Proof report must report declared, observed, checked_under_assumptions, rejected, stale, and unavailable evidence distinctly',
            );
        }

        // Verify checked_under_assumptions records explicit finite-scope assumptions and checker build provenance.
        $checked = $evidence['checked_under_assumptions'];
        $assumptions = $checked['assumptions'] ?? null;
        if (!is_array($assumptions) || $assumptions === []) {
            throw new AssertionFailure(
                $assertionPrefix . '.checked_assumptions_recorded',
                'non-empty assumptions list',
                $checked,
                'checked_under_assumptions evidence must preserve explicit finite-scope and toolchain assumptions',
            );
        }
    }

    /**
     * @param list<string> $fallbacks
     */
    private function findExecutable(string $envVar, string $name, array $fallbacks): ?string
    {
        $fromEnv = getenv($envVar);
        if (is_string($fromEnv) && trim($fromEnv) !== '' && is_executable(trim($fromEnv))) {
            return trim($fromEnv);
        }

        $pathEnv = getenv('PATH') ?: '';
        foreach (explode(':', $pathEnv) as $dir) {
            if ($dir === '') {
                continue;
            }
            $candidate = rtrim($dir, '/') . '/' . $name;
            if (is_file($candidate) && is_executable($candidate)) {
                return $candidate;
            }
        }

        foreach ($fallbacks as $candidate) {
            if (is_file($candidate) && is_executable($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * @param list<string> $cmd
     */
    private function readFirstLine(array $cmd): ?string
    {
        $process = new Process($cmd);
        $process->setTimeout(15);
        $process->run();
        if (!$process->isSuccessful()) {
            return null;
        }
        $lines = preg_split('/\R/', trim($process->getOutput())) ?: [];
        $first = trim((string) ($lines[0] ?? ''));

        return $first !== '' ? $first : null;
    }
}
