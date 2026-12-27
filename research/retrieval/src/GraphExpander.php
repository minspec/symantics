<?php

declare(strict_types=1);

namespace Minspec\Symantics\Research\Retrieval;

/**
 * Bounded traversal over declared supported_edges from the indexed corpus.
 *
 * Predeclared invariant: similarity NEVER authorizes an edge. Every edge
 * returned in resolved_edges originates exclusively from declared graph edges
 * matching the current corpus revision (snapshot).
 */
final class GraphExpander
{
    /** @var array<string, list<array<string, mixed>>> */
    private array $adjacency = [];

    /**
     * @param list<array<string, mixed>> $supportedEdges
     */
    public function __construct(
        array $supportedEdges,
        private readonly string $corpusRevision,
        public readonly int $expansionBudget = 6,
        public readonly int $maxHops = 2,
        public readonly int $seedCount = 3,
    ) {
        foreach ($supportedEdges as $edge) {
            $from = is_string($edge['from_id'] ?? null) ? $edge['from_id'] : '';
            $to = is_string($edge['to_id'] ?? null) ? $edge['to_id'] : '';
            $snapshot = is_string($edge['snapshot'] ?? null) ? $edge['snapshot'] : '';

            // Refuse to traverse malformed edges or edges from an unrelated build/snapshot.
            if ($from === '' || $to === '') {
                continue;
            }
            if ($snapshot !== '' && $this->corpusRevision !== '' && $snapshot !== $this->corpusRevision) {
                continue;
            }

            $origin = is_string($edge['origin'] ?? null) ? strtolower(trim($edge['origin'])) : '';
            if ($origin === '' || in_array($origin, ['similarity', 'vector', 'embedding'], true)) {
                continue;
            }

            $normalized = [
                'from_id' => $from,
                'to_id' => $to,
                'relation_kind' => (string) ($edge['relation_kind'] ?? 'supported_edge'),
                'origin' => (string) $edge['origin'],
                'direction' => (string) ($edge['direction'] ?? 'outgoing'),
                'domain' => (string) ($edge['domain'] ?? ''),
                'rule' => (string) ($edge['rule'] ?? ''),
                'application' => (string) ($edge['application'] ?? ''),
                'environment' => (string) ($edge['environment'] ?? ''),
                'snapshot' => $snapshot !== '' ? $snapshot : $this->corpusRevision,
            ];

            $this->adjacency[$from][] = ['neighbor' => $to, 'edge' => $normalized];
            $this->adjacency[$to][] = ['neighbor' => $from, 'edge' => $normalized];
        }

        // Sort adjacency lists deterministically by neighbor ID then relation kind.
        foreach ($this->adjacency as $nodeId => $entries) {
            usort(
                $entries,
                static fn (array $a, array $b): int => [$a['neighbor'], $a['edge']['relation_kind'], $a['edge']['from_id'], $a['edge']['to_id']]
                    <=> [$b['neighbor'], $b['edge']['relation_kind'], $b['edge']['from_id'], $b['edge']['to_id']],
            );
            $this->adjacency[$nodeId] = $entries;
        }
    }

    /**
     * Expands from hybrid's ranked seeds strictly along declared supported_edges
     * within the fixed expansion budget and hop limit.
     *
     * @param list<array{doc_id: string, score: float}> $hybridCandidates
     * @return array{
     *     ranked_ids: list<string>,
     *     candidates: list<array{doc_id: string, score: float, via_graph: bool, hop: ?int}>,
     *     resolved_edges: list<array<string, mixed>>,
     *     edges_traversed: int
     * }
     */
    public function expand(array $hybridCandidates, int $topK): array
    {
        if ($hybridCandidates === []) {
            return [
                'ranked_ids' => [],
                'candidates' => [],
                'resolved_edges' => [],
                'edges_traversed' => 0,
            ];
        }

        /** @var array<string, float> $scores */
        $scores = [];
        /** @var array<string, bool> $viaGraph */
        $viaGraph = [];
        /** @var array<string, ?int> $minHop */
        $minHop = [];

        foreach ($hybridCandidates as $cand) {
            $id = $cand['doc_id'];
            $scores[$id] = $cand['score'];
            $viaGraph[$id] = false;
            $minHop[$id] = null;
        }

        $seeds = array_slice($hybridCandidates, 0, $this->seedCount);
        $topSeedScore = $seeds[0]['score'] > 0.0 ? $seeds[0]['score'] : 0.01;

        /** @var list<array{node: string, hop: int, seed_score: float}> $queue */
        $queue = [];
        /** @var array<string, int> $visitedHop */
        $visitedHop = [];

        foreach ($seeds as $seed) {
            $nodeId = $seed['doc_id'];
            $queue[] = ['node' => $nodeId, 'hop' => 0, 'seed_score' => $seed['score']];
            $visitedHop[$nodeId] = 0;
        }

        /** @var array<string, array<string, mixed>> $traversedEdges */
        $traversedEdges = [];
        $edgesUsed = 0;
        $cursor = 0;

        while ($cursor < count($queue) && $edgesUsed < $this->expansionBudget) {
            $current = $queue[$cursor++];
            $nodeId = $current['node'];
            $hop = $current['hop'];
            if ($hop >= $this->maxHops) {
                continue;
            }

            foreach ($this->adjacency[$nodeId] ?? [] as $adj) {
                if ($edgesUsed >= $this->expansionBudget) {
                    break;
                }

                $neighbor = (string) $adj['neighbor'];
                /** @var array<string, mixed> $edge */
                $edge = $adj['edge'];
                $edgeKey = $edge['from_id'] . '|' . $edge['to_id'] . '|' . $edge['relation_kind'];

                if (!isset($traversedEdges[$edgeKey])) {
                    $traversedEdges[$edgeKey] = $edge;
                    ++$edgesUsed;
                }

                $nextHop = $hop + 1;
                // Bounded graph-support boost strictly from declared edges; keeps disconnected
                // candidates below structurally connected evidence in the same chain.
                $boost = ($current['seed_score'] + 0.5 * $topSeedScore) / (1.0 + $nextHop);
                $scores[$neighbor] = ($scores[$neighbor] ?? 0.0) + $boost;
                $viaGraph[$neighbor] = true;
                if (!isset($minHop[$neighbor]) || $minHop[$neighbor] === null || $nextHop < $minHop[$neighbor]) {
                    $minHop[$neighbor] = $nextHop;
                }

                // Also give a small structural confirmation boost to the seed that owns a declared edge.
                $scores[$nodeId] = ($scores[$nodeId] ?? 0.0) + (0.25 * $topSeedScore / (1.0 + $nextHop));

                if (!isset($visitedHop[$neighbor]) || $nextHop < $visitedHop[$neighbor]) {
                    $visitedHop[$neighbor] = $nextHop;
                    $queue[] = ['node' => $neighbor, 'hop' => $nextHop, 'seed_score' => $current['seed_score']];
                }
            }
        }

        $ranked = [];
        foreach ($scores as $docId => $score) {
            $ranked[] = [
                'doc_id' => $docId,
                'score' => round($score, 8),
                'via_graph' => $viaGraph[$docId] ?? false,
                'hop' => $minHop[$docId] ?? null,
            ];
        }

        // Primary: score DESC; fixed tie-breaker: doc_id ASC.
        usort(
            $ranked,
            static function (array $a, array $b): int {
                $cmp = $b['score'] <=> $a['score'];
                if ($cmp !== 0) {
                    return $cmp;
                }

                return strcmp($a['doc_id'], $b['doc_id']);
            },
        );

        $topCandidates = array_slice($ranked, 0, $topK);
        $rankedIds = array_map(static fn (array $c): string => $c['doc_id'], $topCandidates);

        $resolvedEdges = array_values($traversedEdges);
        usort(
            $resolvedEdges,
            static fn (array $a, array $b): int => [$a['from_id'], $a['to_id'], $a['relation_kind']]
                <=> [$b['from_id'], $b['to_id'], $b['relation_kind']],
        );

        return [
            'ranked_ids' => $rankedIds,
            'candidates' => $topCandidates,
            'resolved_edges' => $resolvedEdges,
            'edges_traversed' => count($resolvedEdges),
        ];
    }
}
