<?php

declare(strict_types=1);

namespace Minspec\SymanticsBundle\Tests;

use Minspec\SymanticsBundle\Metadata\BuildMetadata;
use Minspec\SymanticsBundle\Runtime\RedirectComparison;
use PHPUnit\Framework\TestCase;

/**
 * Focused unit tests for RedirectComparison keeping static declaration state,
 * observed HTTP status/Location, and verification verdict explicitly distinct.
 */
final class RedirectComparisonTest extends TestCase
{
    /**
     * Positive control: BuildMetadata preserves explicit default trust posture.
     */
    public function testBuildMetadataDefaultsToUntrustedRuntimeObservation(): void
    {
        $metadata = new BuildMetadata();
        self::assertFalse($metadata->trustRuntimeObservation);
        self::assertSame('dev', $metadata->environment);
    }

    public function testMatchingRedirectPassesWithDistinctDeclarationObservedAndVerdict(): void
    {
        self::assertTrue(
            class_exists(RedirectComparison::class),
            'Expected Minspec\SymanticsBundle\Runtime\RedirectComparison to be implemented.',
        );

        $comparison = new RedirectComparison();
        $report = $comparison->compare(
            declaration: [
                'domain' => 'app.obligation',
                'value' => 'checkout.redirect',
                'state' => 'resolved',
                'definitions' => [['file' => 'src/Controller/CheckoutRedirectController.php', 'line' => 27]],
                'references' => [['file' => 'tests/CheckoutRedirectTest.php', 'line' => 9]],
            ],
            observedStatus: 302,
            observedLocation: '/shop/checkout',
            expectedLocation: '/shop/checkout',
            requestPath: '/checkout/start',
        );

        self::assertSame('resolved', $report['declaration']['state']);
        self::assertSame('/checkout/start', $report['observed_result']['path']);
        self::assertSame(302, $report['observed_result']['status']);
        self::assertSame('/shop/checkout', $report['observed_result']['location']);
        self::assertSame('/shop/checkout', $report['expected_location']);
        self::assertSame('passed', $report['verification_status']);
        self::assertNull($report['mismatch_reason'] ?? null);
    }

    public function testWrongRedirectDestinationFailsVerificationWhileKeepingDeclarationResolvedAndStatus302(): void
    {
        self::assertTrue(
            class_exists(RedirectComparison::class),
            'Expected Minspec\SymanticsBundle\Runtime\RedirectComparison to be implemented.',
        );

        $comparison = new RedirectComparison();
        $report = $comparison->compare(
            declaration: [
                'domain' => 'app.obligation',
                'value' => 'checkout.redirect',
                'state' => 'resolved',
                'definitions' => [['file' => 'src/Controller/CheckoutRedirectController.php', 'line' => 27]],
                'references' => [['file' => 'tests/CheckoutRedirectTest.php', 'line' => 9]],
            ],
            observedStatus: 302,
            observedLocation: '/shop/review',
            expectedLocation: '/shop/checkout',
            requestPath: '/checkout/start',
        );

        // Static obligation link survives the wrong redirect unchanged.
        self::assertSame('resolved', $report['declaration']['state']);
        // Observed HTTP status remains 302 with the changed destination.
        self::assertSame(302, $report['observed_result']['status']);
        self::assertSame('/shop/review', $report['observed_result']['location']);
        self::assertSame('/shop/checkout', $report['expected_location']);
        // Verification status explicitly fails without collapsing declaration or HTTP status.
        self::assertContains($report['verification_status'], ['failed', 'mismatch']);
        self::assertIsString($report['mismatch_reason'] ?? null);
        self::assertNotSame('', trim((string) ($report['mismatch_reason'] ?? '')));
    }

    public function testNonRedirectStatusAndMissingDeclarationRemainExplicitlyDistinct(): void
    {
        self::assertTrue(
            class_exists(RedirectComparison::class),
            'Expected Minspec\SymanticsBundle\Runtime\RedirectComparison to be implemented.',
        );

        $comparison = new RedirectComparison();
        $report = $comparison->compare(
            declaration: [
                'domain' => 'app.obligation',
                'value' => 'checkout.redirect',
                'state' => 'missing',
                'definitions' => [],
                'references' => [['file' => 'tests/CheckoutRedirectTest.php', 'line' => 9]],
            ],
            observedStatus: 200,
            observedLocation: null,
            expectedLocation: '/shop/checkout',
            requestPath: '/checkout/start',
        );

        self::assertSame('missing', $report['declaration']['state']);
        self::assertSame(200, $report['observed_result']['status']);
        self::assertNull($report['observed_result']['location']);
        self::assertContains($report['verification_status'], ['failed', 'mismatch']);
    }
}
