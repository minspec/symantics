<?php

declare(strict_types=1);

namespace Minspec\Symantics\Analysis\Tests\Extraction;

use FilesystemIterator;
use Minspec\Symantics\Analysis\Application\Analyzer;
use Minspec\Symantics\Analysis\Application\StaleSnapshotException;
use Minspec\Symantics\Analysis\Extraction\TwigTemplateExtractor;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Self-contained extraction tests for cross-language event->fragment->Twig
 * notification flows and LiveComponent->LiveProp->getter->repository search
 * threshold flows using synthetic PHP, Twig, and XLIFF workspaces.
 */
final class DemoFlowExtractorTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/symantics-demo-flow-' . bin2hex(random_bytes(6));
        mkdir($this->tempDir . '/src/Controller', 0775, true);
        mkdir($this->tempDir . '/src/Event', 0775, true);
        mkdir($this->tempDir . '/src/EventSubscriber', 0775, true);
        mkdir($this->tempDir . '/src/Repository', 0775, true);
        mkdir($this->tempDir . '/src/Twig/Components', 0775, true);
        mkdir($this->tempDir . '/templates/item', 0775, true);
        mkdir($this->tempDir . '/templates/components', 0775, true);
        mkdir($this->tempDir . '/translations', 0775, true);
    }

    protected function tearDown(): void
    {
        if (!is_dir($this->tempDir)) {
            return;
        }
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->tempDir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($it as $item) {
            /** @var SplFileInfo $item */
            if ($item->isDir() && !$item->isLink()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }
        @rmdir($this->tempDir);
    }

    public function testPositiveControlDiscoverIndexesSyntheticPhpTwigAndXliffWorkspace(): void
    {
        $this->seedNotificationFixture('note_');
        $disc = (new Analyzer())->discover($this->tempDir);

        self::assertTrue($disc['ok']);
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', (string) $disc['snapshot']);
        self::assertContains('symfony.route', $disc['domains']);
        self::assertTrue((bool) ($disc['providers']['twig']['available'] ?? false));
    }

    public function testNotificationFragmentFlowConnectsAllSixChainNodesAndDistinguishesSourceFromObserved(): void
    {
        if (!TwigTemplateExtractor::isTwigInstalled()) {
            self::markTestSkipped('twig/twig not installed in this environment');
        }

        $lines = $this->seedNotificationFixture('note_');
        $analyzer = new Analyzer();

        $observation = [
            'kind' => 'request',
            'method' => 'POST',
            'path' => '/items/alpha/notes/new',
            'status_code' => 303,
            'redirect_location' => '/items/alpha',
            'events' => [
                [
                    'event' => 'App\\Event\\NotePublishedEvent',
                    'listener' => 'App\\EventSubscriber\\NoteAlertSubscriber::onNotePublished',
                    'executed' => true,
                ],
            ],
            'executed_listeners' => [
                'App\\EventSubscriber\\NoteAlertSubscriber::onNotePublished',
            ],
            'emails' => [
                [
                    'to' => ['owner@example.test'],
                    'href' => 'http://localhost/items/alpha#note_42',
                    'fragment' => 'note_42',
                ],
            ],
        ];

        $explain = $analyzer->explain(
            projectRoot: $this->tempDir,
            siteInput: ['file' => 'templates/item/show.html.twig', 'line' => $lines['twig_anchor']],
            observation: $observation,
        );

        self::assertTrue($explain['ok']);
        self::assertNotContains('site.unexplained', $explain['uncertainty']);
        self::assertNotEmpty($explain['paths'], 'Expected cross-language notification chain paths');

        $sites = $this->collectAllSites($explain);
        self::assertTrue(
            $this->hasSiteInRange($sites, 'src/Controller/ItemController.php', $lines['dispatch'], $lines['dispatch']),
            'Missing event dispatch source site in explain output',
        );
        self::assertTrue(
            $this->hasSiteInRange($sites, 'src/EventSubscriber/NoteAlertSubscriber.php', $lines['subscriber_map'], $lines['subscriber_handler']),
            'Missing subscriber source site in explain output',
        );
        self::assertTrue(
            $this->hasSiteInRange($sites, 'src/EventSubscriber/NoteAlertSubscriber.php', $lines['url_generate'], $lines['url_fragment']),
            'Missing URL + fragment construction source site in explain output',
        );
        self::assertTrue(
            $this->hasSiteInRange($sites, 'translations/messages+intl-icu.en.xlf', $lines['xliff_unit'], $lines['xliff_target']),
            'Missing ICU XLIFF translation source site in explain output',
        );
        self::assertTrue(
            $this->hasSiteInRange($sites, 'src/Controller/ItemController.php', $lines['route_def'], $lines['route_def']),
            'Missing target route definition source site in explain output',
        );
        self::assertTrue(
            $this->hasSiteInRange($sites, 'templates/item/show.html.twig', $lines['twig_anchor'], $lines['twig_anchor']),
            'Missing Twig anchor target source site in explain output',
        );

        // Unrelated lookalike tag_{{ tag.id }} must NOT be misclassified as matching note_.
        self::assertFalse(
            $this->hasSiteInRange($sites, 'templates/item/show.html.twig', $lines['lookalike_anchor'], $lines['lookalike_anchor']),
            'Unrelated lookalike anchor tag_{{ tag.id }} must not be linked into note_ notification flow',
        );

        // Clean matching prefixes produce zero fragment.mismatch findings.
        self::assertNull(
            $this->findFindingByCode($explain['findings'], 'fragment.mismatch'),
            'Matching note_ prefixes must not emit fragment.mismatch',
        );

        // Explicit distinction between static source registration and runtime observed execution.
        self::assertTrue(
            $this->containsSourceRegistrationMarker($explain),
            'Explain output must explicitly mark static source registration (registration="source" or provenance="static_source")',
        );
        self::assertTrue(
            $this->containsObservedExecutionMarker($explain),
            'Explain output with request observation must explicitly mark observed execution (observed_execution=true or provenance="runtime_observation")',
        );

        // Without runtime observation, static registration still holds while observed execution MUST NOT be claimed.
        $staticOnly = $analyzer->explain(
            projectRoot: $this->tempDir,
            siteInput: ['file' => 'templates/item/show.html.twig', 'line' => $lines['twig_anchor']],
        );
        self::assertTrue(
            $this->containsSourceRegistrationMarker($staticOnly),
            'Static-only explain must still mark source registration',
        );
        self::assertFalse(
            $this->containsObservedExecutionMarker($staticOnly),
            'Static-only explain without runtime observation must NOT claim observed execution',
        );
    }

    public function testNotificationFragmentFlowDetectsIncompatiblePrefixMismatch(): void
    {
        if (!TwigTemplateExtractor::isTwigInstalled()) {
            self::markTestSkipped('twig/twig not installed in this environment');
        }

        $lines = $this->seedNotificationFixture('reply_');
        $explain = (new Analyzer())->explain(
            projectRoot: $this->tempDir,
            siteInput: ['file' => 'templates/item/show.html.twig', 'line' => $lines['twig_anchor']],
        );

        self::assertTrue($explain['ok']);
        self::assertNotContains('site.unexplained', $explain['uncertainty']);

        $mismatch = $this->findFindingByCode($explain['findings'], 'fragment.mismatch');
        self::assertIsArray($mismatch, 'Expected structured finding with code="fragment.mismatch"');

        $producer = $this->extractFindingEndpoint($mismatch, 'producer');
        $destination = $this->extractFindingEndpoint($mismatch, 'destination');

        self::assertIsArray($producer, 'fragment.mismatch must include producer endpoint');
        self::assertSame('src/EventSubscriber/NoteAlertSubscriber.php', $producer['file'] ?? null);
        self::assertSame('note_', $producer['prefix'] ?? null);
        self::assertGreaterThanOrEqual($lines['url_generate'], (int) ($producer['line'] ?? 0));
        self::assertLessThanOrEqual($lines['url_fragment'], (int) ($producer['line'] ?? 0));

        self::assertIsArray($destination, 'fragment.mismatch must include destination endpoint');
        self::assertSame('templates/item/show.html.twig', $destination['file'] ?? null);
        self::assertSame('reply_', $destination['prefix'] ?? null);
        self::assertSame($lines['twig_anchor'], (int) ($destination['line'] ?? 0));
    }

    public function testLiveComponentSearchFlowExtractsInclusiveMinForYodaComparison(): void
    {
        if (!TwigTemplateExtractor::isTwigInstalled()) {
            self::markTestSkipped('twig/twig not installed in this environment');
        }

        $lines = $this->seedLiveSearchFixture(
            componentName: 'CatalogSearch',
            propName: 'term',
            getterName: 'getItems',
            twigIterExpr: 'this.items',
            repoClass: 'ItemRepository',
            repoMethod: 'searchItems',
            predicateExpr: '3 <= $t->length()',
        );

        $explain = (new Analyzer())->explain(
            projectRoot: $this->tempDir,
            siteInput: ['file' => 'templates/components/CatalogSearch.html.twig', 'line' => $lines['twig_model']],
        );

        self::assertTrue($explain['ok']);
        self::assertNotContains('site.unexplained', $explain['uncertainty']);
        self::assertNotEmpty($explain['paths']);

        $sites = $this->collectAllSites($explain);
        self::assertTrue($this->hasSiteInRange($sites, 'templates/components/CatalogSearch.html.twig', $lines['twig_model'], $lines['twig_model']));
        self::assertTrue($this->hasSiteInRange($sites, 'src/Twig/Components/CatalogSearch.php', $lines['live_prop_attr'], $lines['live_prop_decl']));
        self::assertTrue($this->hasSiteInRange($sites, 'src/Twig/Components/CatalogSearch.php', $lines['getter_def'], $lines['getter_call']));
        self::assertTrue($this->hasSiteInRange($sites, 'src/Repository/ItemRepository.php', $lines['filter_line'], $lines['filter_line']));

        $finding = $this->findFindingByCode($explain['findings'], 'search.min_term_length');
        self::assertIsArray($finding, 'Expected finding with code="search.min_term_length"');
        self::assertSame(3, $finding['details']['inclusive_min'] ?? null);
        self::assertSame('src/Repository/ItemRepository.php', $this->extractFindingFile($finding));
        self::assertSame($lines['filter_line'], $this->extractFindingLine($finding));
    }

    public function testLiveComponentSearchFlowExtractsInclusiveMinForNonYodaComparisonAndRejectsStaleSnapshot(): void
    {
        if (!TwigTemplateExtractor::isTwigInstalled()) {
            self::markTestSkipped('twig/twig not installed in this environment');
        }

        $lines = $this->seedLiveSearchFixture(
            componentName: 'ArchiveFilter',
            propName: 'keyword',
            getterName: 'getDocuments',
            twigIterExpr: 'this.documents',
            repoClass: 'DocumentRepository',
            repoMethod: 'findByKeyword',
            predicateExpr: '$t->length() >= 4',
        );

        $analyzer = new Analyzer();
        $first = $analyzer->explain(
            projectRoot: $this->tempDir,
            siteInput: ['file' => 'templates/components/ArchiveFilter.html.twig', 'line' => $lines['twig_model']],
        );

        self::assertTrue($first['ok']);
        self::assertNotContains('site.unexplained', $first['uncertainty']);

        $finding = $this->findFindingByCode($first['findings'], 'search.min_term_length');
        self::assertIsArray($finding, 'Expected search.min_term_length for non-Yoda "$t->length() >= 4"');
        self::assertSame(4, $finding['details']['inclusive_min'] ?? null);
        self::assertSame('src/Repository/DocumentRepository.php', $this->extractFindingFile($finding));
        self::assertSame($lines['filter_line'], $this->extractFindingLine($finding));

        // Mutate threshold 4 -> 5 via buffer overlay and confirm old snapshot is rejected as stale.
        $oldSnapshot = (string) $first['snapshot'];
        $repoPath = 'src/Repository/DocumentRepository.php';
        $mutatedRepo = str_replace('$t->length() >= 4', '$t->length() >= 5', (string) file_get_contents($this->tempDir . '/' . $repoPath));

        try {
            $analyzer->explain(
                projectRoot: $this->tempDir,
                siteInput: ['file' => 'templates/components/ArchiveFilter.html.twig', 'line' => $lines['twig_model']],
                expectedSnapshot: $oldSnapshot,
                buffers: [$repoPath => $mutatedRepo],
            );
            self::fail('Expected StaleSnapshotException when reusing old threshold snapshot');
        } catch (StaleSnapshotException $e) {
            self::assertSame($oldSnapshot, $e->expectedSnapshot);
            self::assertNotSame($oldSnapshot, $e->currentSnapshot);
        }

        $fresh = $analyzer->explain(
            projectRoot: $this->tempDir,
            siteInput: ['file' => 'templates/components/ArchiveFilter.html.twig', 'line' => $lines['twig_model']],
            buffers: [$repoPath => $mutatedRepo],
        );
        $freshFinding = $this->findFindingByCode($fresh['findings'], 'search.min_term_length');
        self::assertIsArray($freshFinding);
        self::assertSame(5, $freshFinding['details']['inclusive_min'] ?? null);
    }

    /**
     * @return array<string, int>
     */
    private function seedNotificationFixture(string $twigAnchorPrefix): array
    {
        file_put_contents($this->tempDir . '/src/Event/NotePublishedEvent.php', <<<'PHP'
<?php
declare(strict_types=1);
namespace App\Event;

final readonly class NotePublishedEvent
{
    public function __construct(private object $note) {}
    public function getNote(): object { return $this->note; }
}
PHP . "\n");

        $controller = <<<'PHP'
<?php
declare(strict_types=1);
namespace App\Controller;

use App\Event\NotePublishedEvent;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

#[Route('/items')]
final class ItemController
{
    #[Route('/{slug}', name: 'item_view', methods: ['GET'])]
    public function show(object $item): string
    {
        return 'item/show.html.twig';
    }

    #[Route('/{slug}/notes/new', name: 'item_note_new', methods: ['POST'])]
    public function addNote(object $note, EventDispatcherInterface $dispatcher): void
    {
        $dispatcher->dispatch(new NotePublishedEvent($note));
    }
}
PHP . "\n";
        file_put_contents($this->tempDir . '/src/Controller/ItemController.php', $controller);

        $subscriber = <<<'PHP'
<?php
declare(strict_types=1);
namespace App\EventSubscriber;

use App\Event\NotePublishedEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class NoteAlertSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private UrlGeneratorInterface $urlGenerator,
        private TranslatorInterface $translator,
    ) {}

    public static function getSubscribedEvents(): array
    {
        return [
            NotePublishedEvent::class => 'onNotePublished',
        ];
    }

    public function onNotePublished(NotePublishedEvent $event): string
    {
        $note = $event->getNote();
        $item = $note->getItem();

        $link = $this->urlGenerator->generate('item_view', [
            'slug' => $item->getSlug(),
            '_fragment' => 'note_' . $note->getId(),
        ], UrlGeneratorInterface::ABSOLUTE_URL);

        return $this->translator->trans('mail.note_created.body', [
            'title' => $item->getTitle(),
            'link' => $link,
        ]);
    }
}
PHP . "\n";
        file_put_contents($this->tempDir . '/src/EventSubscriber/NoteAlertSubscriber.php', $subscriber);

        $xliff = <<<'XML'
<?xml version="1.0"?>
<xliff version="1.2" xmlns="urn:oasis:names:tc:xliff:document:1.2">
    <file source-language="en" target-language="en" datatype="plaintext" original="file.ext">
        <body>
            <trans-unit id="mail.note_created.body">
                <source>mail.note_created.body</source>
                <target><![CDATA[Item "{title}" received a note. Read it via <a href="{link}">this link</a>.]]></target>
            </trans-unit>
        </body>
    </file>
</xliff>
XML . "\n";
        file_put_contents($this->tempDir . '/translations/messages+intl-icu.en.xlf', $xliff);

        $twig = <<<TWIG
<article>
    <div class="tags">
        {% for tag in item.tags %}
            <a name="tag_{{ tag.id }}"></a>
        {% endfor %}
    </div>
    <div class="notes">
        {% for note in item.notes %}
            <div class="note-row">
                <a name="{$twigAnchorPrefix}{{ note.id }}"></a>
                <p>{{ note.content }}</p>
            </div>
        {% endfor %}
    </div>
</article>
TWIG . "\n";
        file_put_contents($this->tempDir . '/templates/item/show.html.twig', $twig);

        return [
            'route_def' => $this->lineOf($controller, "name: 'item_view'"),
            'dispatch' => $this->lineOf($controller, '$dispatcher->dispatch(new NotePublishedEvent($note));'),
            'subscriber_map' => $this->lineOf($subscriber, "NotePublishedEvent::class => 'onNotePublished'"),
            'subscriber_handler' => $this->lineOf($subscriber, 'public function onNotePublished'),
            'url_generate' => $this->lineOf($subscriber, "\$this->urlGenerator->generate('item_view'"),
            'url_fragment' => $this->lineOf($subscriber, "'_fragment' => 'note_' . \$note->getId()"),
            'xliff_unit' => $this->lineOf($xliff, '<trans-unit id="mail.note_created.body">'),
            'xliff_target' => $this->lineOf($xliff, '{link}'),
            'lookalike_anchor' => $this->lineOf($twig, '<a name="tag_{{ tag.id }}"></a>'),
            'twig_anchor' => $this->lineOf($twig, '<a name="' . $twigAnchorPrefix . '{{ note.id }}"></a>'),
        ];
    }

    /**
     * @return array<string, int>
     */
    private function seedLiveSearchFixture(
        string $componentName,
        string $propName,
        string $getterName,
        string $twigIterExpr,
        string $repoClass,
        string $repoMethod,
        string $predicateExpr,
    ): array {
        $repoCode = <<<PHP
<?php
declare(strict_types=1);
namespace App\Repository;

use function Symfony\Component\String\u;

final class {$repoClass}
{
    public function {$repoMethod}(string \$query): array
    {
        \$terms = \$this->extractTerms(\$query);
        if (0 === \count(\$terms)) {
            return [];
        }

        return \$terms;
    }

    private function extractTerms(string \$raw): array
    {
        \$terms = array_unique(u(\$raw)->replaceMatches('/[[:space:]]+/', ' ')->trim()->split(' '));

        return array_filter(\$terms, static fn (\$t) => {$predicateExpr});
    }
}
PHP . "\n";
        file_put_contents($this->tempDir . "/src/Repository/{$repoClass}.php", $repoCode);

        $componentCode = <<<PHP
<?php
declare(strict_types=1);
namespace App\Twig\Components;

use App\Repository\\{$repoClass};
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveProp;

#[AsLiveComponent]
final class {$componentName}
{
    #[LiveProp(writable: true)]
    public string \${$propName} = '';

    public function __construct(
        private readonly {$repoClass} \$repository,
    ) {}

    public function {$getterName}(): array
    {
        return \$this->repository->{$repoMethod}(\$this->{$propName});
    }
}
PHP . "\n";
        file_put_contents($this->tempDir . "/src/Twig/Components/{$componentName}.php", $componentCode);

        $twigCode = <<<TWIG
<div {{ attributes }}>
    <input type="search"
           data-model="{$propName}"
    >
    {% for entry in {$twigIterExpr} %}
        <div>{{ entry.title }}</div>
    {% endfor %}
</div>
TWIG . "\n";
        file_put_contents($this->tempDir . "/templates/components/{$componentName}.html.twig", $twigCode);

        return [
            'twig_model' => $this->lineOf($twigCode, 'data-model="' . $propName . '"'),
            'live_prop_attr' => $this->lineOf($componentCode, '#[LiveProp(writable: true)]'),
            'live_prop_decl' => $this->lineOf($componentCode, 'public string $' . $propName),
            'getter_def' => $this->lineOf($componentCode, 'public function ' . $getterName),
            'getter_call' => $this->lineOf($componentCode, '$this->repository->' . $repoMethod),
            'filter_line' => $this->lineOf($repoCode, $predicateExpr),
        ];
    }

    private function lineOf(string $content, string $needle): int
    {
        $pos = strpos($content, $needle);
        self::assertNotFalse($pos, sprintf('Test setup failed to locate %s', $needle));

        return substr_count(substr($content, 0, $pos), "\n") + 1;
    }

    /**
     * @param array<string, mixed> $explain
     * @return list<array{file: string, line: int}>
     */
    private function collectAllSites(array $explain): array
    {
        $sites = [];
        $walk = static function (mixed $node) use (&$walk, &$sites): void {
            if (!is_array($node)) {
                return;
            }
            if (is_string($node['file'] ?? null) && is_int($node['line'] ?? null)) {
                $sites[] = [
                    'file' => ltrim(str_replace('\\', '/', $node['file']), './'),
                    'line' => $node['line'],
                ];
            }
            foreach ($node as $child) {
                if (is_array($child)) {
                    $walk($child);
                }
            }
        };

        $walk($explain['paths'] ?? []);
        $walk($explain['affected_sites'] ?? []);
        $walk($explain['findings'] ?? []);

        return $sites;
    }

    /**
     * @param list<array{file: string, line: int}> $sites
     */
    private function hasSiteInRange(array $sites, string $file, int $minLine, int $maxLine): bool
    {
        foreach ($sites as $site) {
            if ($site['file'] === $file && $site['line'] >= $minLine && $site['line'] <= $maxLine) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<int, mixed> $findings
     * @return array<string, mixed>|null
     */
    private function findFindingByCode(array $findings, string $code): ?array
    {
        foreach ($findings as $finding) {
            if (is_array($finding) && (($finding['code'] ?? null) === $code || ($finding['kind'] ?? null) === $code)) {
                /** @var array<string, mixed> $finding */
                return $finding;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $finding
     * @return array<string, mixed>|null
     */
    private function extractFindingEndpoint(array $finding, string $key): ?array
    {
        $raw = $finding[$key] ?? ($finding['details'][$key] ?? null);
        if (!is_array($raw)) {
            return null;
        }

        /** @var array<string, mixed> $raw */
        return $raw;
    }

    /**
     * @param array<string, mixed> $finding
     */
    private function extractFindingFile(array $finding): ?string
    {
        foreach ([$finding['file'] ?? null, $finding['site']['file'] ?? null, $finding['details']['file'] ?? null, $finding['details']['site']['file'] ?? null] as $candidate) {
            if (is_string($candidate) && $candidate !== '') {
                return ltrim(str_replace('\\', '/', $candidate), './');
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $finding
     */
    private function extractFindingLine(array $finding): ?int
    {
        foreach ([$finding['line'] ?? null, $finding['site']['line'] ?? null, $finding['details']['line'] ?? null, $finding['details']['site']['line'] ?? null] as $candidate) {
            if (is_int($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $explain
     */
    private function containsSourceRegistrationMarker(array $explain): bool
    {
        $found = false;
        $walk = static function (mixed $node) use (&$walk, &$found): void {
            if ($found || !is_array($node)) {
                return;
            }
            if (($node['registration'] ?? null) === 'source'
                || ($node['provenance'] ?? null) === 'static_source'
            ) {
                $found = true;

                return;
            }
            foreach ($node as $child) {
                if (is_array($child)) {
                    $walk($child);
                }
            }
        };
        $walk($explain['paths'] ?? []);
        $walk($explain['findings'] ?? []);

        return $found;
    }

    /**
     * @param array<string, mixed> $explain
     */
    private function containsObservedExecutionMarker(array $explain): bool
    {
        $found = false;
        $walk = static function (mixed $node) use (&$walk, &$found): void {
            if ($found || !is_array($node)) {
                return;
            }
            if (($node['observed_execution'] ?? null) === true
                || ($node['provenance'] ?? null) === 'runtime_observation'
            ) {
                $found = true;

                return;
            }
            foreach ($node as $child) {
                if (is_array($child)) {
                    $walk($child);
                }
            }
        };
        $walk($explain['paths'] ?? []);
        $walk($explain['findings'] ?? []);

        return $found;
    }
}
