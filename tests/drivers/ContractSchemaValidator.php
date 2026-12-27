<?php

declare(strict_types=1);

namespace Minspec\Symantics\Drivers;

use RuntimeException;

/**
 * Validates CLI JSON responses against docs/contracts/v1/source-result.schema.json
 * and docs/contracts/v1/envelopes.schema.json.
 */
final class ContractSchemaValidator
{
    private const array SOURCE_RESULT_KEYS = [
        'version',
        'scope',
        'snapshot',
        'key',
        'state',
        'gaps',
        'definitions',
        'references',
    ];

    private const array SITE_KEYS = [
        'owner',
        'file',
        'rule',
        'line',
        'bytes',
        'ordinal',
    ];

    private const array VALID_STATES = ['resolved', 'missing', 'ambiguous', 'unknown'];

    public function __construct(string $repoRoot)
    {
        $schemaPath = rtrim($repoRoot, '/') . '/docs/contracts/v1/source-result.schema.json';
        if (!is_file($schemaPath)) {
            throw new RuntimeException('Missing contract schema file: ' . $schemaPath);
        }
        $decoded = json_decode((string) file_get_contents($schemaPath), true);
        if (!is_array($decoded)) {
            throw new RuntimeException('Invalid JSON in contract schema: ' . $schemaPath);
        }
    }

    /**
     * @param array<string, mixed> $envelope
     */
    public function assertDiscoverEnvelope(array $envelope, string $assertionId): void
    {
        $required = [
            'version',
            'ok',
            'operation',
            'scope',
            'snapshot',
            'config',
            'domains',
            'carriers',
            'providers',
            'diagnostics',
            'unavailable_inputs',
        ];
        $this->assertExactKeys($envelope, $required, 'discoverResponse', $assertionId);
        $this->assertEquals(1, $envelope['version'], 'discover.version must be 1', $assertionId);
        $this->assertEquals(true, $envelope['ok'], 'discover.ok must be true', $assertionId);
        $this->assertEquals('discover', $envelope['operation'], 'discover.operation must be discover', $assertionId);
        $this->assertScope($envelope['scope'], null, $assertionId);
        $this->assertSha256($envelope['snapshot'], 'discover.snapshot', $assertionId);
        if (!is_array($envelope['config']) || !is_array($envelope['domains']) || !is_array($envelope['carriers'])
            || !is_array($envelope['providers']) || !is_array($envelope['diagnostics']) || !is_array($envelope['unavailable_inputs'])
        ) {
            throw new AssertionFailure($assertionId, 'valid discover arrays/objects', $envelope, 'Discover envelope has invalid field types');
        }
    }

    /**
     * @param array<string, mixed> $envelope
     */
    public function assertResolveEnvelope(array $envelope, string $assertionId): void
    {
        $required = ['version', 'ok', 'operation', 'result', 'binding', 'rule_path'];
        $this->assertExactKeys($envelope, $required, 'resolveResponse', $assertionId);
        $this->assertEquals(1, $envelope['version'], 'resolve.version must be 1', $assertionId);
        $this->assertEquals(true, $envelope['ok'], 'resolve.ok must be true', $assertionId);
        $this->assertEquals('resolve', $envelope['operation'], 'resolve.operation must be resolve', $assertionId);
        if (!is_array($envelope['result'])) {
            throw new AssertionFailure($assertionId, 'object result', $envelope['result'], 'resolve.result must be an object');
        }
        if ($envelope['binding'] !== null && !is_array($envelope['binding'])) {
            throw new AssertionFailure($assertionId, 'object|null binding', $envelope['binding'], 'resolve.binding must be object or null');
        }
        if (!is_array($envelope['rule_path']) || !array_is_list($envelope['rule_path'])) {
            throw new AssertionFailure($assertionId, 'list<string> rule_path', $envelope['rule_path'], 'resolve.rule_path must be a list');
        }
        foreach ($envelope['rule_path'] as $idx => $entry) {
            if (!is_string($entry)) {
                throw new AssertionFailure($assertionId, 'string rule_path entry', $entry, "resolve.rule_path[{$idx}] must be string");
            }
        }

        /** @var array<string, mixed> $result */
        $result = $envelope['result'];
        $this->assertSourceResult($result, $assertionId);
    }

    /**
     * @param array<string, mixed> $envelope
     */
    public function assertExplainEnvelope(array $envelope, string $assertionId): void
    {
        $required = [
            'version',
            'ok',
            'operation',
            'scope',
            'snapshot',
            'compared_snapshot',
            'start',
            'paths',
            'changed_bindings',
            'affected_sites',
            'findings',
            'uncertainty',
            'missing_edges',
            'truncated',
        ];
        $this->assertExactKeys($envelope, $required, 'explainResponse', $assertionId);
        $this->assertEquals(1, $envelope['version'], 'explain.version must be 1', $assertionId);
        $this->assertEquals(true, $envelope['ok'], 'explain.ok must be true', $assertionId);
        $this->assertEquals('explain', $envelope['operation'], 'explain.operation must be explain', $assertionId);
        $this->assertScope($envelope['scope'], null, $assertionId);
        $this->assertSha256($envelope['snapshot'], 'explain.snapshot', $assertionId);
        if (!is_bool($envelope['truncated'])) {
            throw new AssertionFailure($assertionId, 'bool truncated', $envelope['truncated'], 'explain.truncated must be bool');
        }
    }

    /**
     * @param array<string, mixed> $envelope
     */
    public function assertObserveEnvelope(array $envelope, string $assertionId): void
    {
        $required = [
            'version',
            'ok',
            'operation',
            'scope',
            'build_id',
            'source_snapshot',
            'collection_phase',
            'observed_at',
            'trust_grant',
            'available',
            'unavailable_reason',
            'routes',
            'tags',
            'listeners',
            'request_observation',
        ];
        $this->assertExactKeys($envelope, $required, 'observeResponse', $assertionId);
        $this->assertEquals(1, $envelope['version'], 'observe.version must be 1', $assertionId);
        $this->assertEquals(true, $envelope['ok'], 'observe.ok must be true', $assertionId);
        $this->assertEquals('observe', $envelope['operation'], 'observe.operation must be observe', $assertionId);
        $this->assertScope($envelope['scope'], 'runtime', $assertionId);
        $this->assertEquals('explicit', $envelope['trust_grant'], 'observe.trust_grant must be explicit', $assertionId);

        if (!is_string($envelope['build_id']) || $envelope['build_id'] === '') {
            throw new AssertionFailure($assertionId, 'non-empty string build_id', $envelope['build_id'], 'observe.build_id must be a non-empty string');
        }
        if ($envelope['source_snapshot'] !== null) {
            $this->assertSha256($envelope['source_snapshot'], 'observe.source_snapshot', $assertionId);
        }
        if (!is_string($envelope['collection_phase']) || $envelope['collection_phase'] === '') {
            throw new AssertionFailure($assertionId, 'non-empty string collection_phase', $envelope['collection_phase'], 'observe.collection_phase must be a non-empty string');
        }
        if (!is_string($envelope['observed_at']) || $envelope['observed_at'] === '') {
            throw new AssertionFailure($assertionId, 'non-empty string observed_at', $envelope['observed_at'], 'observe.observed_at must be a non-empty string');
        }
        if (!is_bool($envelope['available'])) {
            throw new AssertionFailure($assertionId, 'bool available', $envelope['available'], 'observe.available must be bool');
        }
        if ($envelope['unavailable_reason'] !== null && !is_string($envelope['unavailable_reason'])) {
            throw new AssertionFailure($assertionId, 'string|null unavailable_reason', $envelope['unavailable_reason'], 'observe.unavailable_reason must be string or null');
        }
        if (!is_array($envelope['routes']) || !array_is_list($envelope['routes'])) {
            throw new AssertionFailure($assertionId, 'list routes', $envelope['routes'], 'observe.routes must be a list');
        }
        if (!is_array($envelope['tags']) || !is_array($envelope['listeners'])) {
            throw new AssertionFailure($assertionId, 'object tags and listeners', ['tags' => $envelope['tags'], 'listeners' => $envelope['listeners']], 'observe.tags and observe.listeners must be objects');
        }
        if ($envelope['request_observation'] !== null && !is_array($envelope['request_observation'])) {
            throw new AssertionFailure($assertionId, 'object|null request_observation', $envelope['request_observation'], 'observe.request_observation must be object or null');
        }
    }

    /**
     * @param array<string, mixed> $envelope
     * @param string|list<string>|null $expectedCode
     */
    public function assertErrorEnvelope(array $envelope, string|array|null $expectedCode, string $assertionId): void
    {
        $this->assertExactKeys($envelope, ['version', 'ok', 'error'], 'errorResponse', $assertionId);
        $this->assertEquals(1, $envelope['version'], 'errorResponse.version must be 1', $assertionId);
        $this->assertEquals(false, $envelope['ok'], 'errorResponse.ok must be false', $assertionId);

        if (!is_array($envelope['error'])) {
            throw new AssertionFailure($assertionId, 'error object', $envelope['error'], 'errorResponse.error must be an object');
        }

        $error = $envelope['error'];
        $allowedErrorKeys = ['code', 'message', 'expected_snapshot', 'current_snapshot', 'details'];
        $extraKeys = array_values(array_diff(array_keys($error), $allowedErrorKeys));
        if ($extraKeys !== []) {
            throw new AssertionFailure($assertionId, $allowedErrorKeys, $extraKeys, 'errorResponse.error contains prohibited keys');
        }

        $code = $error['code'] ?? null;
        $validCodes = ['invalid_request', 'stale_snapshot', 'trust_refused', 'tool_failure'];
        if (!is_string($code) || !in_array($code, $validCodes, true)) {
            throw new AssertionFailure($assertionId, $validCodes, $code, 'errorResponse.error.code is invalid');
        }

        if (is_string($expectedCode) && $code !== $expectedCode) {
            throw new AssertionFailure($assertionId, $expectedCode, $code, sprintf('Expected error code "%s", got "%s"', $expectedCode, $code));
        }
        if (is_array($expectedCode) && !in_array($code, $expectedCode, true)) {
            throw new AssertionFailure($assertionId, $expectedCode, $code, sprintf('Unexpected error code "%s"', $code));
        }

        $message = $error['message'] ?? null;
        if (!is_string($message) || trim($message) === '') {
            throw new AssertionFailure($assertionId, 'non-empty error message', $message, 'errorResponse.error.message must be a non-empty string');
        }
    }

    /**
     * Validates a source lookup result strictly against docs/contracts/v1/source-result.schema.json.
     *
     * @param array<string, mixed> $result
     */
    public function assertSourceResult(array $result, string $assertionId): void
    {
        $this->assertExactKeys($result, self::SOURCE_RESULT_KEYS, 'sourceResult', $assertionId);
        $this->assertEquals(1, $result['version'], 'result.version must equal 1', $assertionId);
        $this->assertScope($result['scope'], 'source', $assertionId);
        $this->assertSha256($result['snapshot'], 'result.snapshot', $assertionId);

        if (!is_array($result['key'])) {
            throw new AssertionFailure($assertionId, 'key object', $result['key'], 'result.key must be object');
        }
        $this->assertExactKeys($result['key'], ['domain', 'value'], 'result.key', $assertionId);
        $domain = $result['key']['domain'];
        $value = $result['key']['value'];
        if (!is_string($domain) || preg_match('/^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)*$/', $domain) !== 1) {
            throw new AssertionFailure($assertionId, 'valid domain pattern', $domain, 'result.key.domain violates schema pattern');
        }
        if (!is_string($value) || $value === '' || preg_match('/(^ | $|[\x00-\x1f\x7f-\x9f])/u', $value) === 1) {
            throw new AssertionFailure($assertionId, 'valid non-empty key value', $value, 'result.key.value violates schema constraints');
        }

        $state = $result['state'];
        if (!is_string($state) || !in_array($state, self::VALID_STATES, true)) {
            throw new AssertionFailure($assertionId, self::VALID_STATES, $state, 'result.state is not a valid enum value');
        }

        if (!is_array($result['gaps'])) {
            throw new AssertionFailure($assertionId, 'gaps object', $result['gaps'], 'result.gaps must be object');
        }
        $this->assertExactKeys($result['gaps'], ['definitions', 'references'], 'result.gaps', $assertionId);
        $defGaps = $this->assertGapList($result['gaps']['definitions'], 'result.gaps.definitions', $assertionId);
        $refGaps = $this->assertGapList($result['gaps']['references'], 'result.gaps.references', $assertionId);

        $defs = $this->assertSiteList($result['definitions'], 'result.definitions', $assertionId);
        $refs = $this->assertSiteList($result['references'], 'result.references', $assertionId);

        // Enforce oneOf schema invariants between state, gaps.definitions, and count(definitions).
        $defGapCount = count($defGaps);
        $defCount = count($defs);

        $validCombo = match ($state) {
            'unknown' => $defGapCount >= 1,
            'resolved' => $defGapCount === 0 && $defCount === 1,
            'missing' => $defGapCount === 0 && $defCount === 0,
            'ambiguous' => $defGapCount === 0 && $defCount >= 2,
            default => false,
        };

        if (!$validCombo) {
            throw new AssertionFailure(
                $assertionId,
                'state consistent with gaps.definitions and definitions count per source-result.schema.json oneOf',
                ['state' => $state, 'definition_gap_count' => $defGapCount, 'definition_count' => $defCount, 'reference_gap_count' => count($refGaps), 'reference_count' => count($refs)],
                'Source result violates oneOf state invariant in source-result.schema.json',
            );
        }
    }

    /**
     * @param array<string, mixed> $obj
     * @param list<string> $requiredKeys
     */
    private function assertExactKeys(array $obj, array $requiredKeys, string $label, string $assertionId): void
    {
        $actualKeys = array_keys($obj);
        $missing = array_values(array_diff($requiredKeys, $actualKeys));
        $extra = array_values(array_diff($actualKeys, $requiredKeys));

        if ($missing !== [] || $extra !== []) {
            throw new AssertionFailure(
                $assertionId,
                ['required' => $requiredKeys, 'additionalProperties' => false],
                ['missing' => $missing, 'extra' => $extra],
                sprintf('%s keys do not match closed schema', $label),
            );
        }
    }

    private function assertScope(mixed $scope, ?string $requiredView, string $assertionId): void
    {
        if (!is_array($scope)) {
            throw new AssertionFailure($assertionId, 'scope object', $scope, 'scope must be an object');
        }
        $this->assertExactKeys($scope, ['application', 'environment', 'view'], 'scope', $assertionId);
        if (!is_string($scope['application']) || $scope['application'] === '') {
            throw new AssertionFailure($assertionId, 'non-empty application', $scope['application'], 'scope.application must be non-empty string');
        }
        if (!is_string($scope['environment']) || $scope['environment'] === '') {
            throw new AssertionFailure($assertionId, 'non-empty environment', $scope['environment'], 'scope.environment must be non-empty string');
        }
        if ($requiredView !== null) {
            $this->assertEquals($requiredView, $scope['view'], "scope.view must equal {$requiredView}", $assertionId);
        } elseif (!in_array($scope['view'], ['source', 'runtime'], true)) {
            throw new AssertionFailure($assertionId, ['source', 'runtime'], $scope['view'], 'scope.view must be source or runtime');
        }
    }

    private function assertSha256(mixed $value, string $label, string $assertionId): void
    {
        if (!is_string($value) || preg_match('/^[a-f0-9]{64}$/', $value) !== 1) {
            throw new AssertionFailure($assertionId, '64 lowercase hex sha256', $value, "{$label} must be a 64-character lowercase hex digest");
        }
    }

    /**
     * @return list<string>
     */
    private function assertGapList(mixed $list, string $label, string $assertionId): array
    {
        if (!is_array($list) || !array_is_list($list)) {
            throw new AssertionFailure($assertionId, 'list<string>', $list, "{$label} must be a list");
        }
        $seen = [];
        foreach ($list as $idx => $item) {
            if (!is_string($item) || $item === '') {
                throw new AssertionFailure($assertionId, 'non-empty string', $item, "{$label}[{$idx}] must be non-empty string");
            }
            if (isset($seen[$item])) {
                throw new AssertionFailure($assertionId, 'unique items', $list, "{$label} contains duplicate gap {$item}");
            }
            $seen[$item] = true;
        }

        return $list;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function assertSiteList(mixed $list, string $label, string $assertionId): array
    {
        if (!is_array($list) || !array_is_list($list)) {
            throw new AssertionFailure($assertionId, 'list<site>', $list, "{$label} must be a list");
        }
        $seen = [];
        foreach ($list as $idx => $site) {
            if (!is_array($site)) {
                throw new AssertionFailure($assertionId, 'site object', $site, "{$label}[{$idx}] must be an object");
            }
            $this->assertExactKeys($site, self::SITE_KEYS, "{$label}[{$idx}]", $assertionId);
            foreach (['owner', 'file', 'rule'] as $strField) {
                if (!is_string($site[$strField]) || $site[$strField] === '') {
                    throw new AssertionFailure($assertionId, 'non-empty string', $site[$strField], "{$label}[{$idx}].{$strField} must be non-empty string");
                }
            }
            if (!is_int($site['line']) || $site['line'] < 1) {
                throw new AssertionFailure($assertionId, 'integer >= 1', $site['line'], "{$label}[{$idx}].line must be integer >= 1");
            }
            if (!is_int($site['ordinal']) || $site['ordinal'] < 0) {
                throw new AssertionFailure($assertionId, 'integer >= 0', $site['ordinal'], "{$label}[{$idx}].ordinal must be integer >= 0");
            }
            $bytes = $site['bytes'];
            if ($bytes !== null) {
                if (!is_array($bytes) || !array_is_list($bytes) || count($bytes) !== 2
                    || !is_int($bytes[0]) || !is_int($bytes[1]) || $bytes[0] < 0 || $bytes[1] < 1 || $bytes[0] >= $bytes[1]
                ) {
                    throw new AssertionFailure($assertionId, 'null or [start>=0, end>=1] with start<end', $bytes, "{$label}[{$idx}].bytes is invalid");
                }
            }
            $fingerprint = json_encode($site, JSON_THROW_ON_ERROR);
            if (isset($seen[$fingerprint])) {
                throw new AssertionFailure($assertionId, 'unique sites', $list, "{$label} contains duplicate site at index {$idx}");
            }
            $seen[$fingerprint] = true;
        }

        /** @var list<array<string, mixed>> $list */
        return $list;
    }

    private function assertEquals(mixed $expected, mixed $actual, string $message, string $assertionId): void
    {
        if ($expected !== $actual) {
            throw new AssertionFailure($assertionId, $expected, $actual, $message);
        }
    }
}
