<?php

declare(strict_types=1);

namespace Minspec\SymanticsBundle\Tests;

use FilesystemIterator;
use Minspec\Symantics\Analysis\Application\Analyzer;
use Minspec\SymanticsBundle\Command\ObserveCommand;
use Minspec\SymanticsBundle\Runtime\RuntimeObserver;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

/**
 * Focused unit tests for RuntimeObserver exporting real Symfony RouteCollection
 * (including last-registration-wins collisions), tagged services, and event
 * listeners with explicit build_id, source_snapshot, and collection_phase.
 */
final class RuntimeObserverTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/symantics-runtime-observer-' . bin2hex(random_bytes(6));
        mkdir($this->tempDir . '/src/Controller', 0775, true);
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

    /**
     * Positive control: ObserveCommand enforces explicit --trust-runtime gate.
     */
    public function testObserveCommandRefusesWithoutExplicitTrustFlag(): void
    {
        $tester = new CommandTester(new ObserveCommand());
        $exitCode = $tester->execute(['--format' => 'json']);

        self::assertSame(4, $exitCode);
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR);
        self::assertFalse($decoded['ok']);
        self::assertSame('trust_refused', $decoded['error']['code']);
    }

    public function testExportsEffectiveRouteCollectionLastRegistrationWinsWithTagsAndListeners(): void
    {
        self::assertTrue(
            class_exists(RuntimeObserver::class),
            'Expected Minspec\SymanticsBundle\Runtime\RuntimeObserver to be implemented.',
        );

        file_put_contents($this->tempDir . '/src/Controller/CollisionController.php', <<<'PHP'
<?php
declare(strict_types=1);
namespace App\Controller;
use Symfony\Component\Routing\Attribute\Route;
final class CollisionController {
    #[Route('/first', name: 'shared_route')]
    public function first(): void {}
    #[Route('/second', name: 'shared_route')]
    public function second(): void {}
}
PHP . "\n");

        $analyzer = new Analyzer();
        $diskDiscover = $analyzer->discover($this->tempDir, env: 'dev');
        $diskSnapshot = (string) $diskDiscover['snapshot'];

        // Real Symfony RouteCollection overwrites prior route on duplicate name (last wins).
        $routes = new RouteCollection();
        $routes->add('shared_route', new Route('/first', ['_controller' => 'App\\Controller\\CollisionController::first']));
        $routes->add('shared_route', new Route('/second', ['_controller' => 'App\\Controller\\CollisionController::second']));
        $routes->add('app_home', new Route('/', ['_controller' => 'App\\Controller\\HomeController::index']));

        $observer = new RuntimeObserver(
            projectRoot: $this->tempDir,
            environment: 'dev',
            routes: $routes,
            taggedServices: ['minspec_symantics.contributor' => ['app.custom_contributor']],
            eventListeners: ['kernel.request' => ['App\\EventListener\\AuditListener::onRequest']],
            analyzer: $analyzer,
        );

        $observation = $observer->observe(trustRuntime: true);

        self::assertSame(1, $observation['version']);
        self::assertTrue($observation['ok']);
        self::assertSame('observe', $observation['operation']);
        self::assertSame('runtime', $observation['scope']['view']);
        self::assertSame('explicit', $observation['trust_grant']);
        self::assertTrue($observation['available']);
        self::assertNull($observation['unavailable_reason']);
        self::assertIsString($observation['build_id']);
        self::assertNotSame('', $observation['build_id']);
        self::assertNotSame('bootstrap', $observation['build_id']);
        self::assertSame($diskSnapshot, $observation['source_snapshot']);
        self::assertIsString($observation['collection_phase']);
        self::assertNotSame('bootstrap', $observation['collection_phase']);

        $sharedRoutes = array_values(array_filter(
            $observation['routes'],
            static fn (array $r): bool => ($r['name'] ?? null) === 'shared_route',
        ));
        self::assertCount(1, $sharedRoutes);
        self::assertSame('/second', $sharedRoutes[0]['path']);

        self::assertSame(['app.custom_contributor'], $observation['tags']['minspec_symantics.contributor'] ?? null);
        self::assertSame(['App\\EventListener\\AuditListener::onRequest'], $observation['listeners']['kernel.request'] ?? null);

        // An unsaved buffer edit changes static snapshot without relabeling the compiled build observation.
        $edited = str_replace("'/second'", "'/second-edited'", (string) file_get_contents($this->tempDir . '/src/Controller/CollisionController.php'));
        $editedSnap = (string) $analyzer->discover($this->tempDir, env: 'dev', buffers: ['src/Controller/CollisionController.php' => $edited])['snapshot'];
        self::assertNotSame($diskSnapshot, $editedSnap);
        self::assertSame($diskSnapshot, $observation['source_snapshot']);
        self::assertNotSame($editedSnap, $observation['source_snapshot']);
    }

    public function testRefusesRuntimeObservationWhenTrustFlagIsFalse(): void
    {
        self::assertTrue(
            class_exists(RuntimeObserver::class),
            'Expected Minspec\SymanticsBundle\Runtime\RuntimeObserver to be implemented.',
        );

        $observer = new RuntimeObserver(
            projectRoot: $this->tempDir,
            environment: 'dev',
            routes: new RouteCollection(),
            analyzer: new Analyzer(),
        );

        $res = $observer->observe(trustRuntime: false);
        self::assertFalse($res['ok']);
        self::assertSame('trust_refused', $res['error']['code'] ?? null);
    }
}
