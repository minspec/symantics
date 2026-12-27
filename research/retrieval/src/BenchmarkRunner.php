<?php

declare(strict_types=1);

namespace Minspec\Symantics\Research\Retrieval;

use PDO;
use RuntimeException;
use Symfony\AI\Platform\Vector\Vector;
use Symfony\AI\Store\Bridge\Sqlite\Store;
use Symfony\AI\Store\Distance\DistanceCalculator;
use Symfony\AI\Store\Distance\DistanceStrategy;
use Symfony\AI\Store\Document\Metadata;
use Symfony\AI\Store\Document\VectorDocument;
use Symfony\AI\Store\Query\HybridQuery;
use Symfony\AI\Store\Query\TextQuery;
use Symfony\AI\Store\Query\VectorQuery;

/**
 * Runs the 4-arm SYM-15 retrieval benchmark strictly over Symfony AI Store's
 * SQLite bridge (FTS5 TextQuery, Cosine VectorQuery, RRF HybridQuery, and
 * Hybrid + Bounded Declared Graph Traversal).
 *
 * Predeclared invariant: similarity_authorizes_edges === false.
 * Ranked candidates never become resolved edges; only declared supported_edges
 * traversed within a fixed expansion budget appear in resolved_edges.
 */
final class BenchmarkRunner
{
    public const float DEFAULT_SEMANTIC_RATIO = 0.5;
    public const int RRF_K = 60;
    public const float DEFAULT_MIN_VECTOR_SIMILARITY = 0.35;
    public const int DEFAULT_EXPANSION_BUDGET = 6;
    public const int DEFAULT_MAX_HOPS = 2;
    public const int DEFAULT_SEED_COUNT = 3;

    /**
     * @param array<string, mixed> $corpusPayload
     * @param array<string, mixed> $queriesPayload
     * @return array<string, mixed>
     */
    public function run(
        string $corpusPath,
        string $queriesPath,
        array $corpusPayload,
        array $queriesPayload,
        bool $disableEmbeddings,
        ?EmbeddingStore $embeddingStore,
        ?string $symanticsBin = null,
        ?string $workspaceDir = null,
        float $semanticRatio = self::DEFAULT_SEMANTIC_RATIO,
        float $minVectorSimilarity = self::DEFAULT_MIN_VECTOR_SIMILARITY,
        int $expansionBudget = self::DEFAULT_EXPANSION_BUDGET,
        int $maxHops = self::DEFAULT_MAX_HOPS,
        int $seedCount = self::DEFAULT_SEED_COUNT,
    ): array {
        $corpusDigest = hash_file('sha256', $corpusPath);
        $queriesDigest = hash_file('sha256', $queriesPath);
        if (!is_string($corpusDigest) || !is_string($queriesDigest)) {
            throw new RuntimeException('Unable to compute SHA-256 digests for corpus or queries.');
        }

        $revision = (string) ($corpusPayload['revision'] ?? '');
        $topK = (int) ($queriesPayload['top_k'] ?? 5);
        $tieBreaker = (string) ($queriesPayload['tie_breaker'] ?? 'doc_id ASC');

        /** @var list<array<string, mixed>> $documents */
        $documents = is_array($corpusPayload['documents'] ?? null) ? array_values($corpusPayload['documents']) : [];
        // Sort documents deterministically by doc_id ASC prior to indexing so SQLite
        // rowid ordering and stable PHP usort preserve the declared doc_id ASC tie-breaker.
        usort($documents, static fn (array $a, array $b): int => strcmp((string) $a['id'], (string) $b['id']));

        /** @var list<array<string, mixed>> $supportedEdges */
        $supportedEdges = is_array($corpusPayload['supported_edges'] ?? null)
            ? array_values($corpusPayload['supported_edges'])
            : [];

        /** @var list<array<string, mixed>> $queries */
        $queries = is_array($queriesPayload['queries'] ?? null) ? array_values($queriesPayload['queries']) : [];

        $exactProbe = ExactResolverProbe::verify($symanticsBin, $workspaceDir);

        // Arm 1: Lexical SQLite FTS5 (TextQuery) — always available even when embeddings are disabled.
        $textArm = $this->runTextArm($documents, $queries, $topK);

        if ($disableEmbeddings || $embeddingStore === null) {
            $reason = $disableEmbeddings
                ? 'Embeddings disabled via --disable-embeddings; semantic retrieval arms are unavailable while lexical FTS5 and exact Symantics resolution remain active.'
                : 'No verified embedding snapshot or local Ollama provider configured; semantic vectors are never fabricated.';

            $disabledArmStub = static fn (string $arm): array => [
                'available' => false,
                'reason' => sprintf('Arm "%s" skipped because embeddings are unavailable (%s).', $arm, $disableEmbeddings ? '--disable-embeddings' : 'no embedding provider'),
            ];

            return [
                'version' => 1,
                'ok' => true,
                'status' => 'completed_without_embeddings',
                'revision' => $revision,
                'corpus_version' => (string) ($corpusPayload['version'] ?? ''),
                'corpus_digest' => $corpusDigest,
                'queries_version' => (string) ($queriesPayload['version'] ?? ''),
                'queries_digest' => $queriesDigest,
                'top_k' => $topK,
                'tie_breaker' => $tieBreaker,
                'indexed_document_count' => count($documents),
                'similarity_authorizes_edges' => false,
                'exact_resolver_preserved' => $exactProbe['preserved'],
                'exact_resolver' => $exactProbe,
                'embeddings' => [
                    'available' => false,
                    'reason' => $reason,
                    'random_vectors' => false,
                ],
                'capabilities' => [
                    'embeddings' => ['available' => false, 'reason' => $reason],
                    'lexical_fts5' => ['available' => true, 'store' => Store::class],
                    'exact_resolver' => ['available' => $exactProbe['preserved']],
                ],
                'arms' => [
                    'text' => $textArm,
                    'vector' => $disabledArmStub('vector'),
                    'hybrid' => $disabledArmStub('hybrid'),
                    'hybrid_graph' => $disabledArmStub('hybrid_graph'),
                ],
            ];
        }

        // Arm 2: Explicit VectorQuery over real/frozen Ollama embeddings (cosine distance).
        $vectorArm = $this->runVectorArm($documents, $queries, $embeddingStore, $topK, $minVectorSimilarity);

        // Arm 3: Explicit HybridQuery (RRF over VectorQuery + TextQuery).
        $hybridArm = $this->runHybridArm(
            $documents,
            $queries,
            $embeddingStore,
            $topK,
            $semanticRatio,
            $minVectorSimilarity,
        );

        // Arm 4: Hybrid ranked seeds + bounded traversal over declared supported_edges ONLY.
        $hybridGraphArm = $this->runHybridGraphArm(
            $documents,
            $supportedEdges,
            $revision,
            $queries,
            $embeddingStore,
            $topK,
            $semanticRatio,
            $minVectorSimilarity,
            $expansionBudget,
            $maxHops,
            $seedCount,
        );

        return [
            'version' => 1,
            'ok' => true,
            'status' => 'completed',
            'revision' => $revision,
            'corpus_version' => (string) ($corpusPayload['version'] ?? ''),
            'corpus_digest' => $corpusDigest,
            'queries_version' => (string) ($queriesPayload['version'] ?? ''),
            'queries_digest' => $queriesDigest,
            'top_k' => $topK,
            'tie_breaker' => $tieBreaker,
            'indexed_document_count' => count($documents),
            'similarity_authorizes_edges' => false,
            'exact_resolver_preserved' => $exactProbe['preserved'],
            'exact_resolver' => $exactProbe,
            'embeddings' => $embeddingStore->provenance,
            'capabilities' => [
                'embeddings' => ['available' => true, 'provider' => $embeddingStore->provenance['provider']],
                'lexical_fts5' => ['available' => true, 'store' => Store::class],
                'exact_resolver' => ['available' => $exactProbe['preserved']],
            ],
            'arms' => [
                'text' => $textArm,
                'vector' => $vectorArm,
                'hybrid' => $hybridArm,
                'hybrid_graph' => $hybridGraphArm,
            ],
        ];
    }

    /**
     * Arm 1: Lexical FTS5 retrieval via Symfony\AI\Store\Query\TextQuery.
     *
     * @param list<array<string, mixed>> $documents
     * @param list<array<string, mixed>> $queries
     * @return array<string, mixed>
     */
    private function runTextArm(array $documents, array $queries, int $topK): array
    {
        $tIndex = hrtime(true);
        $store = $this->createStore('sym15_text');
        $vectorDocs = [];
        foreach ($documents as $doc) {
            // Lexical arm never queries vectors; a 1-D zero placeholder satisfies
            // Symfony AI Store's non-empty Vector constructor while FTS5 indexes full text.
            $vectorDocs[] = $this->buildVectorDocument($doc, [0.0]);
        }
        $store->add($vectorDocs);
        $indexingMs = $this->elapsedMs($tIndex);

        $executePass = static function () use ($store, $queries, $topK): array {
            $results = [];
            $toolCalls = 0;

            foreach ($queries as $q) {
                $qid = (string) $q['id'];
                $terms = DocumentSerializer::tokenizeForFts(DocumentSerializer::serializeQuery($q));

                if ($terms === []) {
                    $results[$qid] = [
                        'query_id' => $qid,
                        'ranked_ids' => [],
                        'candidates' => [],
                        'abstained' => true,
                        'abstention_reason' => 'no_indexable_query_terms',
                        'resolved_edges' => [],
                    ];
                    continue;
                }

                ++$toolCalls;
                $hits = iterator_to_array($store->query(new TextQuery($terms), ['maxItems' => $topK]));

                $rankedIds = [];
                $candidates = [];
                foreach ($hits as $rank => $hit) {
                    $docId = (string) $hit->getId();
                    $rankedIds[] = $docId;
                    $candidates[] = [
                        'doc_id' => $docId,
                        'rank' => $rank + 1,
                    ];
                }

                $abstained = $rankedIds === [];
                $results[$qid] = [
                    'query_id' => $qid,
                    'query_terms' => $terms,
                    'ranked_ids' => $rankedIds,
                    'candidates' => $candidates,
                    'abstained' => $abstained,
                    'abstention_reason' => $abstained ? 'zero_lexical_fts5_matches' : null,
                    'resolved_edges' => [],
                ];
            }

            return ['results' => $results, 'tool_calls' => $toolCalls];
        };

        $tCold = hrtime(true);
        $cold = $executePass();
        $coldMs = $this->elapsedMs($tCold);

        $tWarm = hrtime(true);
        $warm = $executePass();
        $warmMs = $this->elapsedMs($tWarm);

        $bytesReturned = strlen(json_encode($warm['results'], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        return [
            'available' => true,
            'store' => Store::class,
            'query_class' => TextQuery::class,
            'costs' => [
                'cold_ms' => $coldMs,
                'warm_ms' => $warmMs,
                'indexing_ms' => $indexingMs,
                'peak_memory_bytes' => memory_get_peak_usage(true),
                'bytes_returned' => max(1, $bytesReturned),
                'tool_calls' => max(1, $cold['tool_calls']),
            ],
            'queries' => $warm['results'],
            'resolved_edges' => [],
        ];
    }

    /**
     * Arm 2: Pure vector similarity retrieval via Symfony\AI\Store\Query\VectorQuery.
     *
     * @param list<array<string, mixed>> $documents
     * @param list<array<string, mixed>> $queries
     * @return array<string, mixed>
     */
    private function runVectorArm(
        array $documents,
        array $queries,
        EmbeddingStore $embeddingStore,
        int $topK,
        float $minVectorSimilarity,
    ): array {
        $tIndex = hrtime(true);
        $store = $this->createStore('sym15_vector');
        $vectorDocs = [];
        foreach ($documents as $doc) {
            $id = (string) $doc['id'];
            $vectorDocs[] = $this->buildVectorDocument($doc, $embeddingStore->documentVectors[$id]);
        }
        $store->add($vectorDocs);
        $indexingMs = $this->elapsedMs($tIndex);

        $executePass = static function () use ($store, $queries, $embeddingStore, $topK, $minVectorSimilarity): array {
            $results = [];
            $toolCalls = 0;

            foreach ($queries as $q) {
                $qid = (string) $q['id'];
                $qVec = new Vector($embeddingStore->queryVectors[$qid]);

                ++$toolCalls;
                $hits = iterator_to_array($store->query(new VectorQuery($qVec), ['maxItems' => $topK]));

                $scored = [];
                foreach ($hits as $hit) {
                    $docId = (string) $hit->getId();
                    $distance = (float) ($hit->getScore() ?? 1.0);
                    $similarity = 1.0 - $distance;
                    $scored[] = [
                        'doc_id' => $docId,
                        'cosine_distance' => round($distance, 6),
                        'cosine_similarity' => round($similarity, 6),
                    ];
                }

                // Deterministic tie-breaker: cosine_distance ASC, then doc_id ASC.
                usort(
                    $scored,
                    static function (array $a, array $b): int {
                        $cmp = $a['cosine_distance'] <=> $b['cosine_distance'];
                        if ($cmp !== 0) {
                            return $cmp;
                        }

                        return strcmp($a['doc_id'], $b['doc_id']);
                    },
                );

                $topSimilarity = $scored[0]['cosine_similarity'] ?? 0.0;
                $abstained = $scored === [] || $topSimilarity < $minVectorSimilarity;

                if ($abstained) {
                    $results[$qid] = [
                        'query_id' => $qid,
                        'ranked_ids' => [],
                        'candidates' => [],
                        'top_cosine_similarity' => $topSimilarity,
                        'abstained' => true,
                        'abstention_reason' => sprintf(
                            'top_cosine_similarity_below_threshold (%.4f < %.4f)',
                            $topSimilarity,
                            $minVectorSimilarity,
                        ),
                        'resolved_edges' => [],
                    ];
                    continue;
                }

                $rankedIds = array_map(static fn (array $c): string => $c['doc_id'], $scored);
                $results[$qid] = [
                    'query_id' => $qid,
                    'ranked_ids' => $rankedIds,
                    'candidates' => $scored,
                    'top_cosine_similarity' => $topSimilarity,
                    'abstained' => false,
                    'abstention_reason' => null,
                    'resolved_edges' => [],
                ];
            }

            return ['results' => $results, 'tool_calls' => $toolCalls];
        };

        $tCold = hrtime(true);
        $cold = $executePass();
        $coldMs = $this->elapsedMs($tCold);

        $tWarm = hrtime(true);
        $warm = $executePass();
        $warmMs = $this->elapsedMs($tWarm);

        $bytesReturned = strlen(json_encode($warm['results'], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        return [
            'available' => true,
            'store' => Store::class,
            'query_class' => VectorQuery::class,
            'distance_strategy' => DistanceStrategy::COSINE_DISTANCE->value,
            'min_vector_similarity' => $minVectorSimilarity,
            'costs' => [
                'cold_ms' => $coldMs,
                'warm_ms' => $warmMs,
                'indexing_ms' => $indexingMs,
                'peak_memory_bytes' => memory_get_peak_usage(true),
                'bytes_returned' => max(1, $bytesReturned),
                'tool_calls' => max(1, $cold['tool_calls']),
            ],
            'queries' => $warm['results'],
            'resolved_edges' => [],
        ];
    }

    /**
     * Arm 3: Hybrid retrieval via Symfony\AI\Store\Query\HybridQuery (RRF).
     *
     * @param list<array<string, mixed>> $documents
     * @param list<array<string, mixed>> $queries
     * @return array<string, mixed>
     */
    private function runHybridArm(
        array $documents,
        array $queries,
        EmbeddingStore $embeddingStore,
        int $topK,
        float $semanticRatio,
        float $minVectorSimilarity,
    ): array {
        $tIndex = hrtime(true);
        $store = $this->createStore('sym15_hybrid');
        $vectorDocs = [];
        foreach ($documents as $doc) {
            $id = (string) $doc['id'];
            $vectorDocs[] = $this->buildVectorDocument($doc, $embeddingStore->documentVectors[$id]);
        }
        $store->add($vectorDocs);
        $indexingMs = $this->elapsedMs($tIndex);

        $executePass = function () use ($store, $queries, $embeddingStore, $topK, $semanticRatio, $minVectorSimilarity): array {
            return $this->executeHybridQueries($store, $queries, $embeddingStore, $topK, $semanticRatio, $minVectorSimilarity);
        };

        $tCold = hrtime(true);
        $cold = $executePass();
        $coldMs = $this->elapsedMs($tCold);

        $tWarm = hrtime(true);
        $warm = $executePass();
        $warmMs = $this->elapsedMs($tWarm);

        $bytesReturned = strlen(json_encode($warm['results'], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        return [
            'available' => true,
            'store' => Store::class,
            'query_class' => HybridQuery::class,
            'weights' => [
                'semantic_ratio' => $semanticRatio,
                'keyword_ratio' => round(1.0 - $semanticRatio, 6),
                'rrf_k' => self::RRF_K,
            ],
            'min_vector_similarity' => $minVectorSimilarity,
            'costs' => [
                'cold_ms' => $coldMs,
                'warm_ms' => $warmMs,
                'indexing_ms' => $indexingMs,
                'peak_memory_bytes' => memory_get_peak_usage(true),
                'bytes_returned' => max(1, $bytesReturned),
                'tool_calls' => max(1, $cold['tool_calls']),
            ],
            'queries' => $warm['results'],
            'resolved_edges' => [],
        ];
    }

    /**
     * Arm 4: Hybrid ranked seeds followed by bounded traversal strictly along
     * declared supported_edges (never inventing edges from similarity).
     *
     * @param list<array<string, mixed>> $documents
     * @param list<array<string, mixed>> $supportedEdges
     * @param list<array<string, mixed>> $queries
     * @return array<string, mixed>
     */
    private function runHybridGraphArm(
        array $documents,
        array $supportedEdges,
        string $corpusRevision,
        array $queries,
        EmbeddingStore $embeddingStore,
        int $topK,
        float $semanticRatio,
        float $minVectorSimilarity,
        int $expansionBudget,
        int $maxHops,
        int $seedCount,
    ): array {
        $tIndex = hrtime(true);
        $store = $this->createStore('sym15_hybrid_graph');
        $vectorDocs = [];
        foreach ($documents as $doc) {
            $id = (string) $doc['id'];
            $vectorDocs[] = $this->buildVectorDocument($doc, $embeddingStore->documentVectors[$id]);
        }
        $store->add($vectorDocs);
        $expander = new GraphExpander($supportedEdges, $corpusRevision, $expansionBudget, $maxHops, $seedCount);
        $indexingMs = $this->elapsedMs($tIndex);

        $executePass = function () use (
            $store,
            $expander,
            $queries,
            $embeddingStore,
            $topK,
            $semanticRatio,
            $minVectorSimilarity,
        ): array {
            $hybridPass = $this->executeHybridQueries(
                $store,
                $queries,
                $embeddingStore,
                $topK,
                $semanticRatio,
                $minVectorSimilarity,
            );

            $results = [];
            $toolCalls = $hybridPass['tool_calls'];
            /** @var array<string, array<string, mixed>> $allResolvedEdges */
            $allResolvedEdges = [];

            foreach ($queries as $q) {
                $qid = (string) $q['id'];
                $hRes = $hybridPass['results'][$qid];

                if ($hRes['abstained'] === true) {
                    $results[$qid] = [
                        'query_id' => $qid,
                        'ranked_ids' => [],
                        'candidates' => [],
                        'seed_ids' => [],
                        'abstained' => true,
                        'abstention_reason' => $hRes['abstention_reason'],
                        'resolved_edges' => [],
                    ];
                    continue;
                }

                ++$toolCalls;
                $seedInputs = array_map(
                    static fn (array $c): array => [
                        'doc_id' => (string) $c['doc_id'],
                        'score' => (float) $c['rrf_score'],
                    ],
                    $hRes['candidates'],
                );

                $expanded = $expander->expand($seedInputs, $topK);
                foreach ($expanded['resolved_edges'] as $edge) {
                    $edgeKey = $edge['from_id'] . '|' . $edge['to_id'] . '|' . $edge['relation_kind'];
                    $allResolvedEdges[$edgeKey] = $edge;
                }

                $results[$qid] = [
                    'query_id' => $qid,
                    'ranked_ids' => $expanded['ranked_ids'],
                    'candidates' => $expanded['candidates'],
                    'seed_ids' => array_slice($hRes['ranked_ids'], 0, $expander->seedCount),
                    'abstained' => false,
                    'abstention_reason' => null,
                    'edges_traversed' => $expanded['edges_traversed'],
                    'resolved_edges' => $expanded['resolved_edges'],
                ];
            }

            $armEdges = array_values($allResolvedEdges);
            usort(
                $armEdges,
                static fn (array $a, array $b): int => [$a['from_id'], $a['to_id'], $a['relation_kind']]
                    <=> [$b['from_id'], $b['to_id'], $b['relation_kind']],
            );

            return ['results' => $results, 'resolved_edges' => $armEdges, 'tool_calls' => $toolCalls];
        };

        $tCold = hrtime(true);
        $cold = $executePass();
        $coldMs = $this->elapsedMs($tCold);

        $tWarm = hrtime(true);
        $warm = $executePass();
        $warmMs = $this->elapsedMs($tWarm);

        $bytesReturned = strlen(json_encode($warm['results'], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        return [
            'available' => true,
            'store' => Store::class,
            'query_class' => HybridQuery::class,
            'graph_traversal' => 'bounded_declared_supported_edges',
            'expansion_budget' => $expansionBudget,
            'max_hops' => $maxHops,
            'seed_count' => $seedCount,
            'weights' => [
                'semantic_ratio' => $semanticRatio,
                'keyword_ratio' => round(1.0 - $semanticRatio, 6),
                'rrf_k' => self::RRF_K,
            ],
            'min_vector_similarity' => $minVectorSimilarity,
            'costs' => [
                'cold_ms' => $coldMs,
                'warm_ms' => $warmMs,
                'indexing_ms' => $indexingMs,
                'peak_memory_bytes' => memory_get_peak_usage(true),
                'bytes_returned' => max(1, $bytesReturned),
                'tool_calls' => max(1, $cold['tool_calls']),
            ],
            'queries' => $warm['results'],
            'resolved_edges' => $warm['resolved_edges'],
        ];
    }

    /**
     * Executes explicit HybridQuery per query with honest abstention whenever
     * BOTH lexical search finds zero matches AND top semantic similarity falls
     * below min_vector_similarity.
     *
     * @param list<array<string, mixed>> $queries
     * @return array{results: array<string, array<string, mixed>>, tool_calls: int}
     */
    private function executeHybridQueries(
        Store $store,
        array $queries,
        EmbeddingStore $embeddingStore,
        int $topK,
        float $semanticRatio,
        float $minVectorSimilarity,
    ): array {
        $results = [];
        $toolCalls = 0;

        foreach ($queries as $q) {
            $qid = (string) $q['id'];
            $terms = DocumentSerializer::tokenizeForFts(DocumentSerializer::serializeQuery($q));
            $qVec = new Vector($embeddingStore->queryVectors[$qid]);

            // Check lexical hits & top vector similarity for honest abstention gating.
            $lexicalHits = $terms !== []
                ? iterator_to_array($store->query(new TextQuery($terms), ['maxItems' => 1]))
                : [];
            $topVecHits = iterator_to_array($store->query(new VectorQuery($qVec), ['maxItems' => 1]));
            $topSimilarity = isset($topVecHits[0]) ? round(1.0 - (float) ($topVecHits[0]->getScore() ?? 1.0), 6) : 0.0;

            if ($lexicalHits === [] && $topSimilarity < $minVectorSimilarity) {
                ++$toolCalls;
                $results[$qid] = [
                    'query_id' => $qid,
                    'ranked_ids' => [],
                    'candidates' => [],
                    'top_cosine_similarity' => $topSimilarity,
                    'lexical_hits' => 0,
                    'abstained' => true,
                    'abstention_reason' => sprintf(
                        'zero_lexical_hits_and_low_vector_similarity (%.4f < %.4f)',
                        $topSimilarity,
                        $minVectorSimilarity,
                    ),
                    'resolved_edges' => [],
                ];
                continue;
            }

            ++$toolCalls;
            // Symfony AI Store's HybridQuery requires at least one search term;
            // fall back to VectorQuery only if tokenization removed every token.
            $hits = $terms !== []
                ? iterator_to_array($store->query(new HybridQuery($qVec, $terms, $semanticRatio), ['maxItems' => $topK]))
                : iterator_to_array($store->query(new VectorQuery($qVec), ['maxItems' => $topK]));

            $scored = [];
            foreach ($hits as $hit) {
                $docId = (string) $hit->getId();
                $score = (float) ($hit->getScore() ?? 0.0);
                // When falling back to VectorQuery (distance), invert into similarity score.
                $rrfScore = $terms !== [] ? $score : max(0.0, 1.0 - $score);
                $scored[] = [
                    'doc_id' => $docId,
                    'rrf_score' => round($rrfScore, 8),
                ];
            }

            // Primary: rrf_score DESC; tie-breaker: doc_id ASC.
            usort(
                $scored,
                static function (array $a, array $b): int {
                    $cmp = $b['rrf_score'] <=> $a['rrf_score'];
                    if ($cmp !== 0) {
                        return $cmp;
                    }

                    return strcmp($a['doc_id'], $b['doc_id']);
                },
            );

            $rankedIds = array_map(static fn (array $c): string => $c['doc_id'], $scored);
            $results[$qid] = [
                'query_id' => $qid,
                'ranked_ids' => $rankedIds,
                'candidates' => $scored,
                'top_cosine_similarity' => $topSimilarity,
                'lexical_hits' => count($lexicalHits),
                'abstained' => false,
                'abstention_reason' => null,
                'resolved_edges' => [],
            ];
        }

        return ['results' => $results, 'tool_calls' => $toolCalls];
    }

    private function createStore(string $tableName): Store
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $store = Store::fromPdo($pdo, $tableName, new DistanceCalculator(DistanceStrategy::COSINE_DISTANCE));
        $store->setup();

        return $store;
    }

    /**
     * @param array<string, mixed> $doc
     * @param list<float> $vectorData
     */
    private function buildVectorDocument(array $doc, array $vectorData): VectorDocument
    {
        $metadata = new Metadata([
            'site_id' => (string) ($doc['site_id'] ?? ''),
            'domain' => (string) ($doc['domain'] ?? ''),
            'language' => (string) ($doc['language'] ?? ''),
            'path' => (string) ($doc['path'] ?? ''),
            'revision' => (string) ($doc['revision'] ?? ''),
            'relation_kind' => (string) ($doc['relation_kind'] ?? ''),
        ]);
        $metadata->setText(DocumentSerializer::serializeDocument($doc));
        $metadata->setSource((string) ($doc['path'] ?? ''));

        return new VectorDocument(
            id: (string) $doc['id'],
            vector: new Vector($vectorData),
            metadata: $metadata,
        );
    }

    private function elapsedMs(int $startNs): float
    {
        return round(max(0.0, (hrtime(true) - $startNs) / 1_000_000), 4);
    }
}
