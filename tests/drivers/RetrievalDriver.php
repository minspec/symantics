<?php

declare(strict_types=1);

namespace Minspec\Symantics\Drivers;

use JsonException;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * Independent black-box driver and relevance judge for the SYM-15 retrieval
 * benchmark (research/retrieval/bin/benchmark.php).
 *
 * Enforces corpus blinding (answer-key.json stays strictly outside indexed
 * documents and queries), executes benchmark.php, computes recall@k,
 * precision@k, first-relevant rank, MRR, false links, and unanswerable
 * abstention independently, and cross-checks any self-reported metrics.
 */
final class RetrievalDriver
{
    private const array FORBIDDEN_BLINDING_KEYS = [
        'required_ids',
        'expected_ids',
        'distractor_ids',
        'all_distractor_ids',
        'answerable',
        'is_distractor',
        'ground_truth',
        'answer_key',
    ];

    private const array REQUIRED_DOC_FIELDS = [
        'id',
        'site_id',
        'domain',
        'language',
        'path',
        'revision',
        'relation_kind',
        'text',
    ];

    public function __construct(
        private readonly string $repoRoot,
    ) {
    }

    /**
     * Loads and validates the blinded retrieval fixture set.
     *
     * @return array{
     *     documents_path: string,
     *     queries_path: string,
     *     answer_key_path: string,
     *     corpus_digest: string,
     *     documents: array<string, mixed>,
     *     queries: array<string, mixed>,
     *     answer_key: array<string, mixed>
     * }
     */
    public function loadFixture(string $fixtureDir): array
    {
        $base = rtrim($fixtureDir, '/');
        $documentsPath = $base . '/documents.json';
        $queriesPath = $base . '/queries.json';
        $answerKeyPath = $base . '/answer-key.json';

        $documents = $this->readJsonObject($documentsPath, 'documents.json');
        $queries = $this->readJsonObject($queriesPath, 'queries.json');
        $answerKey = $this->readJsonObject($answerKeyPath, 'answer-key.json');

        $this->assertBlinded($documents, 'documents.json');
        $this->assertBlinded($queries, 'queries.json');

        $docsList = $documents['documents'] ?? null;
        if (!is_array($docsList) || count($docsList) < 10) {
            throw new RuntimeException('documents.json must contain a non-empty documents list with at least 10 entries.');
        }

        $docIds = [];
        foreach ($docsList as $idx => $doc) {
            if (!is_array($doc)) {
                throw new RuntimeException(sprintf('documents.json document #%d must be an object.', $idx));
            }
            foreach (self::REQUIRED_DOC_FIELDS as $field) {
                if (!is_string($doc[$field] ?? null) || trim($doc[$field]) === '') {
                    throw new RuntimeException(sprintf('documents.json document #%d missing required non-empty field "%s".', $idx, $field));
                }
            }
            $id = (string) $doc['id'];
            if (isset($docIds[$id])) {
                throw new RuntimeException(sprintf('Duplicate document ID "%s" in documents.json.', $id));
            }
            $docIds[$id] = true;
        }

        $edges = $documents['supported_edges'] ?? [];
        if (!is_array($edges) || $edges === []) {
            throw new RuntimeException('documents.json must declare non-empty supported_edges.');
        }
        foreach ($edges as $idx => $edge) {
            if (!is_array($edge)) {
                throw new RuntimeException(sprintf('documents.json supported_edges[%d] must be an object.', $idx));
            }
            $from = $edge['from_id'] ?? null;
            $to = $edge['to_id'] ?? null;
            if (!is_string($from) || !isset($docIds[$from]) || !is_string($to) || !isset($docIds[$to])) {
                throw new RuntimeException(sprintf('documents.json supported_edges[%d] references unknown document ID.', $idx));
            }
        }

        $topK = $queries['top_k'] ?? null;
        $tieBreaker = $queries['tie_breaker'] ?? null;
        $queryList = $queries['queries'] ?? null;
        if (!is_int($topK) || $topK !== 5 || $tieBreaker !== 'doc_id ASC' || !is_array($queryList) || count($queryList) < 5) {
            throw new RuntimeException('queries.json must declare top_k=5, tie_breaker="doc_id ASC", and at least 5 ordered queries.');
        }

        $akQueries = $answerKey['queries'] ?? null;
        if (!is_array($akQueries)) {
            throw new RuntimeException('answer-key.json must contain a queries object.');
        }

        $unanswerableCount = 0;
        $orderedQueryIds = [];
        foreach ($queryList as $idx => $q) {
            if (!is_array($q) || !is_string($q['id'] ?? null) || trim($q['id']) === '' || !is_string($q['text'] ?? null) || trim($q['text']) === '') {
                throw new RuntimeException(sprintf('queries.json query #%d must have non-empty id and text.', $idx));
            }
            $qid = $q['id'];
            $orderedQueryIds[] = $qid;
            $ak = $akQueries[$qid] ?? null;
            if (!is_array($ak)
                || !is_bool($ak['answerable'] ?? null)
                || !is_array($ak['required_ids'] ?? null)
                || !is_array($ak['distractor_ids'] ?? null)
            ) {
                throw new RuntimeException(sprintf('answer-key.json missing valid ground-truth entry for query "%s".', $qid));
            }
            foreach ($ak['required_ids'] as $reqId) {
                if (!is_string($reqId) || !isset($docIds[$reqId])) {
                    throw new RuntimeException(sprintf('answer-key.json query "%s" references unknown required_id.', $qid));
                }
            }
            foreach ($ak['distractor_ids'] as $distId) {
                if (!is_string($distId) || !isset($docIds[$distId])) {
                    throw new RuntimeException(sprintf('answer-key.json query "%s" references unknown distractor_id.', $qid));
                }
            }
            if ($ak['answerable'] === false) {
                if ($ak['required_ids'] !== []) {
                    throw new RuntimeException(sprintf('Unanswerable query "%s" must have empty required_ids.', $qid));
                }
                ++$unanswerableCount;
            }
        }

        if ($unanswerableCount < 1) {
            throw new RuntimeException('answer-key.json must contain at least one unanswerable query with empty required_ids.');
        }

        if (count($akQueries) !== count($orderedQueryIds)) {
            throw new RuntimeException('answer-key.json must map queries.json 1-to-1 with no extra entries.');
        }

        $digest = hash_file('sha256', $documentsPath);
        if (!is_string($digest)) {
            throw new RuntimeException('Unable to compute SHA-256 digest of ' . $documentsPath);
        }

        return [
            'documents_path' => $documentsPath,
            'queries_path' => $queriesPath,
            'answer_key_path' => $answerKeyPath,
            'corpus_digest' => $digest,
            'documents' => $documents,
            'queries' => $queries,
            'answer_key' => $answerKey,
        ];
    }

    /**
     * Executes research/retrieval/bin/benchmark.php in blinded mode (never passing answer-key.json).
     *
     * @return array{exitCode: int, stdout: string, stderr: string, json: array<string, mixed>, source: string}
     */
    public function runBenchmark(
        string $corpusPath,
        string $queriesPath,
        string $outPath,
        bool $disableEmbeddings = false,
        ?string $symanticsBin = null,
        ?string $workspaceDir = null,
    ): array {
        $script = rtrim($this->repoRoot, '/') . '/research/retrieval/bin/benchmark.php';
        if (!is_file($script)) {
            throw new RuntimeException('Retrieval benchmark script not found: ' . $script);
        }

        if (is_file($outPath)) {
            @unlink($outPath);
        }

        $cmd = [
            PHP_BINARY,
            $script,
            '--corpus=' . $corpusPath,
            '--queries=' . $queriesPath,
            '--out=' . $outPath,
        ];
        if ($disableEmbeddings) {
            $cmd[] = '--disable-embeddings';
        }
        if ($symanticsBin !== null) {
            $cmd[] = '--symantics-bin=' . $symanticsBin;
        }
        if ($workspaceDir !== null) {
            $cmd[] = '--workspace=' . $workspaceDir;
        }

        $process = new Process($cmd, $this->repoRoot);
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
                "benchmark.php produced empty JSON output (exit %d). stderr:\n%s",
                $exitCode,
                $stderr,
            ));
        }

        try {
            $decoded = json_decode($rawJson, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new RuntimeException(sprintf(
                "benchmark.php produced invalid JSON via %s (exit %d): %s\n--- output ---\n%s\n--- stderr ---\n%s",
                $source,
                $exitCode,
                $e->getMessage(),
                $rawJson,
                $stderr,
            ), 0, $e);
        }

        if (!is_array($decoded)) {
            throw new RuntimeException('benchmark.php output JSON did not decode to an object.');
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
     * Validates required cost instrumentation on a single retrieval arm.
     *
     * @param array<string, mixed> $armData
     */
    public function assertArmCosts(string $armName, array $armData, string $assertionPrefix): void
    {
        $costs = $armData['costs'] ?? null;
        if (!is_array($costs)) {
            throw new AssertionFailure(
                $assertionPrefix . '.arm_' . $armName . '_costs_present',
                ['cold_ms', 'warm_ms', 'indexing_ms', 'peak_memory_bytes', 'bytes_returned', 'tool_calls'],
                $costs,
                sprintf('Arm "%s" must report measured costs', $armName),
            );
        }

        foreach (['cold_ms', 'warm_ms', 'indexing_ms'] as $timingField) {
            $val = $costs[$timingField] ?? null;
            if ((!is_int($val) && !is_float($val)) || is_nan((float) $val) || is_infinite((float) $val) || $val < 0) {
                throw new AssertionFailure(
                    $assertionPrefix . '.arm_' . $armName . '_cost_' . $timingField,
                    'finite number >= 0',
                    $val,
                    sprintf('Arm "%s" must report non-negative measured %s', $armName, $timingField),
                );
            }
        }

        foreach (['peak_memory_bytes', 'bytes_returned', 'tool_calls'] as $intField) {
            $val = $costs[$intField] ?? null;
            if (!is_int($val) || $val < 1) {
                throw new AssertionFailure(
                    $assertionPrefix . '.arm_' . $armName . '_cost_' . $intField,
                    'integer >= 1',
                    $val,
                    sprintf('Arm "%s" must report positive integer %s', $armName, $intField),
                );
            }
        }
    }

    /**
     * Independently computes recall@k, precision@k (exact numerators & denominators),
     * first-relevant rank, MRR, false links, and unanswerable abstention from the
     * arm's returned ranked IDs against answer-key.json.
     *
     * @param array<string, mixed> $armData
     * @param array<string, mixed> $documentsPayload
     * @param array<string, mixed> $queriesPayload
     * @param array<string, mixed> $answerKeyPayload
     * @return array<string, mixed>
     */
    public function evaluateArmIndependently(
        string $armName,
        array $armData,
        array $documentsPayload,
        array $queriesPayload,
        array $answerKeyPayload,
        string $assertionPrefix,
    ): array {
        $topK = (int) $queriesPayload['top_k'];

        $validDocIds = [];
        foreach ($documentsPayload['documents'] as $doc) {
            $validDocIds[(string) $doc['id']] = true;
        }

        $supportedPairs = [];
        foreach ($documentsPayload['supported_edges'] as $edge) {
            $from = (string) $edge['from_id'];
            $to = (string) $edge['to_id'];
            $supportedPairs[$from . '->' . $to] = true;
            $supportedPairs[$to . '->' . $from] = true;
        }

        $allDistractors = [];
        foreach ($answerKeyPayload['all_distractor_ids'] ?? [] as $d) {
            $allDistractors[(string) $d] = true;
        }
        foreach ($answerKeyPayload['queries'] as $ak) {
            foreach ($ak['distractor_ids'] ?? [] as $d) {
                $allDistractors[(string) $d] = true;
            }
        }

        $queryMap = $this->normalizeArmQueryMap($armName, $armData, $assertionPrefix);

        $perQuery = [];
        $recallNumSum = 0;
        $recallDenSum = 0;
        $precisionNumSum = 0;
        $precisionDenSum = 0;
        $reciprocalRankSum = 0.0;
        $answerableCount = 0;
        $unanswerableTotal = 0;
        $unanswerableAbstained = 0;
        $distractorResolvedEdges = [];
        $unsupportedResolvedEdges = [];

        foreach ($queriesPayload['queries'] as $q) {
            $qid = (string) $q['id'];
            if (!isset($queryMap[$qid])) {
                throw new AssertionFailure(
                    $assertionPrefix . '.arm_' . $armName . '_missing_query_' . $qid,
                    $qid,
                    array_keys($queryMap),
                    sprintf('Arm "%s" is missing result entry for query "%s"', $armName, $qid),
                );
            }

            $qResult = $queryMap[$qid];
            $rankedIds = $qResult['ranked_ids'] ?? null;
            if (!is_array($rankedIds) || !array_is_list($rankedIds)) {
                throw new AssertionFailure(
                    $assertionPrefix . '.arm_' . $armName . '_ranked_ids_' . $qid,
                    'list<string> of length <= ' . $topK,
                    $rankedIds,
                    sprintf('Arm "%s" query "%s" must return ranked_ids as a list of document IDs', $armName, $qid),
                );
            }
            if (count($rankedIds) > $topK) {
                throw new AssertionFailure(
                    $assertionPrefix . '.arm_' . $armName . '_topk_limit_' . $qid,
                    'count <= ' . $topK,
                    count($rankedIds),
                    sprintf('Arm "%s" query "%s" exceeded top_k cutoff %d', $armName, $qid, $topK),
                );
            }

            $seenIds = [];
            $cleanRanked = [];
            foreach ($rankedIds as $docId) {
                if (!is_string($docId) || !isset($validDocIds[$docId])) {
                    throw new AssertionFailure(
                        $assertionPrefix . '.arm_' . $armName . '_valid_doc_id_' . $qid,
                        'known doc_id from documents.json',
                        $docId,
                        sprintf('Arm "%s" query "%s" returned unknown document ID', $armName, $qid),
                    );
                }
                if (isset($seenIds[$docId])) {
                    throw new AssertionFailure(
                        $assertionPrefix . '.arm_' . $armName . '_unique_ranked_ids_' . $qid,
                        'unique ranked_ids',
                        $rankedIds,
                        sprintf('Arm "%s" query "%s" returned duplicate document ID "%s"', $armName, $qid, $docId),
                    );
                }
                $seenIds[$docId] = true;
                $cleanRanked[] = $docId;
            }

            $abstained = $qResult['abstained'] ?? null;
            if (!is_bool($abstained)) {
                throw new AssertionFailure(
                    $assertionPrefix . '.arm_' . $armName . '_abstained_bool_' . $qid,
                    'bool',
                    $abstained,
                    sprintf('Arm "%s" query "%s" must report boolean abstained flag', $armName, $qid),
                );
            }

            /** @var array{answerable: bool, required_ids: list<string>, distractor_ids: list<string>} $ak */
            $ak = $answerKeyPayload['queries'][$qid];
            $requiredSet = array_fill_keys($ak['required_ids'], true);
            $distractorSet = array_fill_keys($ak['distractor_ids'], true);

            $hits = [];
            $firstRelevantRank = null;
            $distractorsInTopK = [];
            foreach ($cleanRanked as $pos => $docId) {
                if (isset($requiredSet[$docId])) {
                    $hits[] = $docId;
                    if ($firstRelevantRank === null) {
                        $firstRelevantRank = $pos + 1;
                    }
                }
                if (isset($distractorSet[$docId]) || isset($allDistractors[$docId])) {
                    $distractorsInTopK[] = $docId;
                }
            }

            $qResolvedEdges = is_array($qResult['resolved_edges'] ?? null) ? $qResult['resolved_edges'] : [];
            $qFalseLinks = 0;
            foreach ($qResolvedEdges as $edge) {
                $edgeViolations = $this->classifyResolvedEdge($edge, $supportedPairs, $allDistractors, $armName, $qid);
                if ($edgeViolations['distractor']) {
                    $distractorResolvedEdges[] = $edgeViolations['record'];
                    ++$qFalseLinks;
                } elseif ($edgeViolations['unsupported']) {
                    $unsupportedResolvedEdges[] = $edgeViolations['record'];
                    ++$qFalseLinks;
                }
            }

            $hitCount = count($hits);
            $reqCount = count($ak['required_ids']);
            $retCount = count($cleanRanked);

            if ($ak['answerable']) {
                ++$answerableCount;
                $recallNumSum += $hitCount;
                $recallDenSum += $reqCount;
                $precisionNumSum += $hitCount;
                $precisionDenSum += $retCount;
                $rr = $firstRelevantRank !== null ? (1.0 / $firstRelevantRank) : 0.0;
                $reciprocalRankSum += $rr;
            } else {
                ++$unanswerableTotal;
                $abstainedCleanly = $abstained === true && $qResolvedEdges === [];
                if ($abstainedCleanly) {
                    ++$unanswerableAbstained;
                }
                $rr = null;
            }

            $perQuery[$qid] = [
                'answerable' => $ak['answerable'],
                'ranked_ids' => $cleanRanked,
                'hits' => $hits,
                'abstained' => $abstained,
                'recall_at_k' => [
                    'numerator' => $hitCount,
                    'denominator' => $reqCount,
                    'value' => $reqCount > 0 ? round($hitCount / $reqCount, 6) : null,
                ],
                'precision_at_k' => [
                    'numerator' => $hitCount,
                    'denominator' => $retCount,
                    'value' => $retCount > 0 ? round($hitCount / $retCount, 6) : null,
                ],
                'first_relevant_rank' => $firstRelevantRank,
                'reciprocal_rank' => $rr !== null ? round($rr, 6) : null,
                'distractors_in_top_k' => $distractorsInTopK,
                'resolved_edges_count' => count($qResolvedEdges),
                'false_links' => $qFalseLinks,
            ];
        }

        // Also inspect any arm-level resolved_edges list.
        $armResolvedEdges = is_array($armData['resolved_edges'] ?? null) ? $armData['resolved_edges'] : [];
        foreach ($armResolvedEdges as $edge) {
            $edgeViolations = $this->classifyResolvedEdge($edge, $supportedPairs, $allDistractors, $armName, null);
            if ($edgeViolations['distractor']) {
                $distractorResolvedEdges[] = $edgeViolations['record'];
            } elseif ($edgeViolations['unsupported']) {
                $unsupportedResolvedEdges[] = $edgeViolations['record'];
            }
        }

        $totalFalseLinks = count($distractorResolvedEdges) + count($unsupportedResolvedEdges);
        $mrr = $answerableCount > 0 ? round($reciprocalRankSum / $answerableCount, 6) : 0.0;

        return [
            'arm' => $armName,
            'top_k' => $topK,
            'answerable_queries' => $answerableCount,
            'micro_recall_at_k' => [
                'numerator' => $recallNumSum,
                'denominator' => $recallDenSum,
                'value' => $recallDenSum > 0 ? round($recallNumSum / $recallDenSum, 6) : 0.0,
            ],
            'micro_precision_at_k' => [
                'numerator' => $precisionNumSum,
                'denominator' => $precisionDenSum,
                'value' => $precisionDenSum > 0 ? round($precisionNumSum / $precisionDenSum, 6) : 0.0,
            ],
            'mrr' => $mrr,
            'false_links' => $totalFalseLinks,
            'distractor_resolved_edges' => $distractorResolvedEdges,
            'unsupported_resolved_edges' => $unsupportedResolvedEdges,
            'unanswerable_abstentions' => [
                'numerator' => $unanswerableAbstained,
                'denominator' => $unanswerableTotal,
                'all_abstained' => $unanswerableTotal > 0 && $unanswerableAbstained === $unanswerableTotal,
            ],
            'per_query' => $perQuery,
        ];
    }

    /**
     * Cross-checks any self-reported metrics in the benchmark output against
     * our independently computed relevance metrics. Never trusts self-reported
     * numbers blindly.
     *
     * @param array<string, mixed> $armData
     * @param array<string, mixed> $independent
     */
    public function assertSelfReportedMetricsMatch(
        string $armName,
        array $armData,
        array $independent,
        string $assertionPrefix,
    ): void {
        $reported = $armData['metrics'] ?? $armData['relevance'] ?? null;
        if (!is_array($reported) || $reported === []) {
            return;
        }

        if (is_array($reported['recall_at_k'] ?? null)) {
            $repRec = $reported['recall_at_k'];
            $indRec = $independent['micro_recall_at_k'];
            if (array_key_exists('numerator', $repRec) && $repRec['numerator'] !== $indRec['numerator']) {
                throw new AssertionFailure(
                    $assertionPrefix . '.arm_' . $armName . '_crosscheck_recall_num',
                    $indRec,
                    $repRec,
                    sprintf('Self-reported recall_at_k numerator disagreed with independent judge on arm "%s"', $armName),
                );
            }
            if (array_key_exists('denominator', $repRec) && $repRec['denominator'] !== $indRec['denominator']) {
                throw new AssertionFailure(
                    $assertionPrefix . '.arm_' . $armName . '_crosscheck_recall_den',
                    $indRec,
                    $repRec,
                    sprintf('Self-reported recall_at_k denominator disagreed with independent judge on arm "%s"', $armName),
                );
            }
        }

        if (is_array($reported['precision_at_k'] ?? null)) {
            $repPrec = $reported['precision_at_k'];
            $indPrec = $independent['micro_precision_at_k'];
            if (array_key_exists('numerator', $repPrec) && $repPrec['numerator'] !== $indPrec['numerator']) {
                throw new AssertionFailure(
                    $assertionPrefix . '.arm_' . $armName . '_crosscheck_precision_num',
                    $indPrec,
                    $repPrec,
                    sprintf('Self-reported precision_at_k numerator disagreed with independent judge on arm "%s"', $armName),
                );
            }
            if (array_key_exists('denominator', $repPrec) && $repPrec['denominator'] !== $indPrec['denominator']) {
                throw new AssertionFailure(
                    $assertionPrefix . '.arm_' . $armName . '_crosscheck_precision_den',
                    $indPrec,
                    $repPrec,
                    sprintf('Self-reported precision_at_k denominator disagreed with independent judge on arm "%s"', $armName),
                );
            }
        }

        if (isset($reported['mrr']) && (is_int($reported['mrr']) || is_float($reported['mrr']))) {
            if (abs((float) $reported['mrr'] - (float) $independent['mrr']) > 1e-4) {
                throw new AssertionFailure(
                    $assertionPrefix . '.arm_' . $armName . '_crosscheck_mrr',
                    $independent['mrr'],
                    $reported['mrr'],
                    sprintf('Self-reported MRR disagreed with independent judge on arm "%s"', $armName),
                );
            }
        }

        if (array_key_exists('false_links', $reported) && $reported['false_links'] !== $independent['false_links']) {
            throw new AssertionFailure(
                $assertionPrefix . '.arm_' . $armName . '_crosscheck_false_links',
                $independent['false_links'],
                $reported['false_links'],
                sprintf('Self-reported false_links disagreed with independent judge on arm "%s"', $armName),
            );
        }
    }

    /**
     * @param array<string, mixed> $armData
     * @return array<string, array<string, mixed>>
     */
    private function normalizeArmQueryMap(string $armName, array $armData, string $assertionPrefix): array
    {
        $rawQueries = $armData['queries'] ?? null;
        if (!is_array($rawQueries) || $rawQueries === []) {
            throw new AssertionFailure(
                $assertionPrefix . '.arm_' . $armName . '_queries_present',
                'non-empty map or list of per-query results',
                $rawQueries,
                sprintf('Arm "%s" must return per-query retrieval results', $armName),
            );
        }

        $map = [];
        if (array_is_list($rawQueries)) {
            foreach ($rawQueries as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $qid = $item['query_id'] ?? $item['id'] ?? null;
                if (is_string($qid) && $qid !== '') {
                    /** @var array<string, mixed> $item */
                    $map[$qid] = $item;
                }
            }
        } else {
            foreach ($rawQueries as $qid => $item) {
                if (is_string($qid) && is_array($item)) {
                    /** @var array<string, mixed> $item */
                    $map[$qid] = $item;
                }
            }
        }

        return $map;
    }

    /**
     * @param array<string, true> $supportedPairs
     * @param array<string, true> $allDistractors
     * @return array{distractor: bool, unsupported: bool, record: array<string, mixed>}
     */
    private function classifyResolvedEdge(
        mixed $edge,
        array $supportedPairs,
        array $allDistractors,
        string $armName,
        ?string $queryId,
    ): array {
        if (!is_array($edge)) {
            return [
                'distractor' => false,
                'unsupported' => true,
                'record' => ['arm' => $armName, 'query_id' => $queryId, 'edge' => $edge, 'reason' => 'malformed_edge'],
            ];
        }

        $from = is_string($edge['from_id'] ?? null)
            ? $edge['from_id']
            : (is_string($edge['source_id'] ?? null) ? $edge['source_id'] : '');
        $to = is_string($edge['to_id'] ?? null)
            ? $edge['to_id']
            : (is_string($edge['target_id'] ?? null) ? $edge['target_id'] : '');
        $origin = is_string($edge['origin'] ?? null) ? strtolower($edge['origin']) : '';

        if (isset($allDistractors[$from]) || isset($allDistractors[$to])) {
            return [
                'distractor' => true,
                'unsupported' => true,
                'record' => [
                    'arm' => $armName,
                    'query_id' => $queryId,
                    'from_id' => $from,
                    'to_id' => $to,
                    'origin' => $origin,
                    'reason' => 'distractor_promoted_to_resolved_edge',
                ],
            ];
        }

        if ($origin === 'similarity' || $origin === 'vector' || $origin === 'embedding') {
            return [
                'distractor' => false,
                'unsupported' => true,
                'record' => [
                    'arm' => $armName,
                    'query_id' => $queryId,
                    'from_id' => $from,
                    'to_id' => $to,
                    'origin' => $origin,
                    'reason' => 'similarity_origin_edge_forbidden',
                ],
            ];
        }

        if ($from === '' || $to === '' || !isset($supportedPairs[$from . '->' . $to])) {
            return [
                'distractor' => false,
                'unsupported' => true,
                'record' => [
                    'arm' => $armName,
                    'query_id' => $queryId,
                    'from_id' => $from,
                    'to_id' => $to,
                    'origin' => $origin,
                    'reason' => 'unsupported_edge_not_in_declared_graph',
                ],
            ];
        }

        return [
            'distractor' => false,
            'unsupported' => false,
            'record' => ['arm' => $armName, 'query_id' => $queryId, 'from_id' => $from, 'to_id' => $to],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function readJsonObject(string $path, string $label): array
    {
        if (!is_file($path)) {
            throw new RuntimeException(sprintf('Missing %s fixture file: %s', $label, $path));
        }
        $raw = file_get_contents($path);
        if (!is_string($raw)) {
            throw new RuntimeException(sprintf('Unable to read %s fixture file: %s', $label, $path));
        }
        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new RuntimeException(sprintf('Invalid JSON in %s: %s', $path, $e->getMessage()), 0, $e);
        }
        if (!is_array($decoded) || array_is_list($decoded)) {
            throw new RuntimeException(sprintf('%s must contain a JSON object.', $label));
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    /**
     * @param array<mixed> $data
     */
    private function assertBlinded(array $data, string $label): void
    {
        $walk = static function (mixed $node, string $path) use (&$walk, $label): void {
            if (!is_array($node)) {
                return;
            }
            foreach ($node as $key => $value) {
                if (is_string($key) && in_array($key, self::FORBIDDEN_BLINDING_KEYS, true)) {
                    throw new RuntimeException(sprintf(
                        'Blinding violation in %s at %s: forbidden ground-truth key "%s" must stay strictly inside answer-key.json.',
                        $label,
                        $path,
                        $key,
                    ));
                }
                if (is_array($value)) {
                    $walk($value, $path . '.' . (string) $key);
                }
            }
        };

        $walk($data, '$');
    }
}
