<?php

declare(strict_types=1);

namespace Minspec\Symantics\Analysis\Tests\Extraction;

use Minspec\Symantics\Analysis\Config\WorkspaceConfig;
use Minspec\Symantics\Analysis\Domain\FactRole;
use Minspec\Symantics\Analysis\Domain\Scope;
use Minspec\Symantics\Analysis\Extraction\TwigTemplateExtractor;
use Minspec\Symantics\Analysis\Snapshot\SnapshotFile;
use Minspec\Symantics\Analysis\Snapshot\SnapshotInput;
use PHPUnit\Framework\TestCase;

final class TwigTemplateExtractorTest extends TestCase
{
    public function testExtractsLiteralPathAndUrlWithExactByteSpansIgnoresCommentsAndFlagsDynamic(): void
    {
        if (!TwigTemplateExtractor::isTwigInstalled()) {
            self::markTestSkipped('twig/twig not installed in this environment');
        }

        $twig = "{# path('ignored_comment') #}\n"
            . "<a href=\"{{ path('portal_home') }}\">{{ url(\"portal_about\") }}</a>\n"
            . "{{ item.path('not_a_route') }}\n"
            . "{{ path(dynamic_route) }}\n"
            . "{{ path('prefix_' ~ slug) }}\n"
            . "{{ path(parameters={'id': 1}, name='portal_named') }}\n";

        $file = new SnapshotFile('templates/nav.html.twig', $twig, hash('sha256', $twig), true, false);
        $snapshot = new SnapshotInput(
            config: new WorkspaceConfig('/virtual', 'app', 'dev', ['templates'], false, [], ['php_attributes' => true, 'symfony_routes' => true, 'twig' => true], '', false),
            scope: new Scope('app', 'dev'),
            snapshot: str_repeat('b', 64),
            files: ['templates/nav.html.twig' => $file],
            missingSources: [],
            packageRoots: [],
            providers: [],
            diagnostics: [],
            unavailableInputs: [],
        );

        $result = (new TwigTemplateExtractor())->extract($snapshot, true);

        $values = array_map(static fn ($f): string => $f->key->value, $result->facts);
        self::assertSame(['portal_home', 'portal_about', 'portal_named'], $values);

        // Verify byte slices match raw template bytes exactly!
        $expectedSlices = ["'portal_home'", '"portal_about"', "'portal_named'"];
        foreach ($result->facts as $idx => $fact) {
            self::assertSame(FactRole::Reference, $fact->role);
            self::assertNotNull($fact->site->bytes);
            [$s, $e] = $fact->site->bytes;
            self::assertSame($expectedSlices[$idx], substr($twig, $s, $e - $s));
        }

        // Two dynamic calls (dynamic_route and 'prefix_' ~ slug) yield twig.dynamic gaps.
        $dynamicGaps = array_values(array_filter(
            $result->gaps,
            static fn ($g): bool => $g->code === 'twig.dynamic' && $g->role === FactRole::Reference,
        ));
        self::assertCount(2, $dynamicGaps);
    }

    public function testReportsUnavailableInputWhenTwigProviderDisabled(): void
    {
        $twig = "{{ path('portal_home') }}\n";
        $file = new SnapshotFile('templates/nav.html.twig', $twig, hash('sha256', $twig), true, false);
        $snapshot = new SnapshotInput(
            config: new WorkspaceConfig('/virtual', 'app', 'dev', ['templates'], false, [], ['php_attributes' => true, 'symfony_routes' => true, 'twig' => false], '', false),
            scope: new Scope('app', 'dev'),
            snapshot: str_repeat('c', 64),
            files: ['templates/nav.html.twig' => $file],
            missingSources: [],
            packageRoots: [],
            providers: [],
            diagnostics: [],
            unavailableInputs: [],
        );

        $result = (new TwigTemplateExtractor())->extract($snapshot, false);
        self::assertSame([], $result->facts);
        self::assertCount(1, $result->unavailableInputs);
        self::assertSame('twig.unavailable', $result->gaps[0]->code);
    }
}
