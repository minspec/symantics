<?php

declare(strict_types=1);

namespace Minspec\SymanticsBundle\Runtime;

/**
 * Compares a static obligation declaration against an observed HTTP redirect
 * response and expected Location destination while keeping static declaration
 * state, observed HTTP outcome, and verification verdict strictly distinct.
 */
final class RedirectComparison
{
    /**
     * @param array<string, mixed> $declaration
     * @return array{
     *     declaration: array{
     *         domain: string,
     *         value: string,
     *         state: string,
     *         definitions: list<mixed>,
     *         references: list<mixed>
     *     },
     *     observed_result: array{
     *         path: string,
     *         status: int,
     *         location: ?string
     *     },
     *     expected_location: ?string,
     *     verification_status: string,
     *     mismatch_reason: ?string
     * }
     */
    public function compare(
        array $declaration,
        int $observedStatus,
        ?string $observedLocation,
        ?string $expectedLocation,
        string $requestPath,
    ): array {
        $declState = is_string($declaration['state'] ?? null) ? $declaration['state'] : 'unknown';
        $normalizedDeclaration = [
            'domain' => is_string($declaration['domain'] ?? null) ? $declaration['domain'] : '',
            'value' => is_string($declaration['value'] ?? null) ? $declaration['value'] : '',
            'state' => $declState,
            'definitions' => is_array($declaration['definitions'] ?? null) ? array_values($declaration['definitions']) : [],
            'references' => is_array($declaration['references'] ?? null) ? array_values($declaration['references']) : [],
        ];

        $observedResult = [
            'path' => $requestPath,
            'status' => $observedStatus,
            'location' => $observedLocation,
        ];

        $isRedirect = $observedStatus >= 300 && $observedStatus < 400;
        $verificationStatus = 'passed';
        $mismatchReason = null;

        if ($expectedLocation === null) {
            $verificationStatus = 'observed';
        } else {
            $reasons = [];

            if (!$isRedirect) {
                $reasons[] = sprintf(
                    'Expected HTTP 3xx redirect to "%s", observed HTTP %d%s.',
                    $expectedLocation,
                    $observedStatus,
                    $observedLocation !== null ? sprintf(' (Location: "%s")', $observedLocation) : ' with no Location header',
                );
            } elseif ($observedLocation !== $expectedLocation) {
                $reasons[] = sprintf(
                    'Observed HTTP %d redirect Location "%s" does not match expected Location "%s".',
                    $observedStatus,
                    $observedLocation ?? '(none)',
                    $expectedLocation,
                );
            }

            if ($declState !== 'resolved') {
                $reasons[] = sprintf(
                    'Static declaration state is "%s" (expected "resolved").',
                    $declState,
                );
            }

            if ($reasons !== []) {
                $verificationStatus = ($isRedirect && $declState === 'resolved') ? 'mismatch' : 'failed';
                $mismatchReason = implode(' ', $reasons);
            }
        }

        return [
            'declaration' => $normalizedDeclaration,
            'observed_result' => $observedResult,
            'expected_location' => $expectedLocation,
            'verification_status' => $verificationStatus,
            'mismatch_reason' => $mismatchReason,
        ];
    }
}
