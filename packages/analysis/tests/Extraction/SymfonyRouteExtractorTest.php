<?php

declare(strict_types=1);

namespace Minspec\Symantics\Analysis\Tests\Extraction;

use Minspec\Symantics\Analysis\Config\WorkspaceConfig;
use Minspec\Symantics\Analysis\Domain\FactRole;
use Minspec\Symantics\Analysis\Domain\Scope;
use Minspec\Symantics\Analysis\Extraction\PhpAstParser;
use Minspec\Symantics\Analysis\Extraction\SymfonyRouteExtractor;
use Minspec\Symantics\Analysis\Snapshot\SnapshotFile;
use Minspec\Symantics\Analysis\Snapshot\SnapshotInput;
use PHPUnit\Framework\TestCase;

final class SymfonyRouteExtractorTest extends TestCase
{
    public function testConcatenatesYamlAndPhpImportPrefixesClassPrefixAndMethodRouteLiterally(): void
    {
        $routesYaml = <<<'YAML'
portal_controllers:
    resource:
        path: ../src/Portal/
        namespace: App\Portal
    type: attribute
    name_prefix: ext_
YAML;

        $routesPhp = <<<'PHP'
<?php
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

return static function (RoutingConfigurator $routes): void {
    $routes->import('../src/Admin/', 'attribute')->namePrefix('adm_');
};
PHP;

        $portalCtrl = <<<'PHP'
<?php
declare(strict_types=1);
namespace App\Portal;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/orders', name: 'ord_')]
final class OrderController extends AbstractController
{
    #[Route('/view', name: 'view_detail')]
    #[Route('/print', 'print_copy')]
    public function display(): void
    {
        $this->redirectToRoute('ext_ord_view_detail');
        $this->generateUrl('adm_dash_home');
    }
}
PHP;

        $adminCtrl = <<<'PHP'
<?php
declare(strict_types=1);
namespace App\Admin;

use Symfony\Component\Routing\Attribute\Route;

#[Route('/dash', name: 'dash_')]
final class DashController
{
    #[Route('/', name: 'home')]
    public function home(object $helper): void
    {
        $helper->redirectToRoute('ext_ord_view_detail');
    }
}
PHP;

        $files = [
            'config/routes.yaml' => $routesYaml,
            'config/routes.php' => $routesPhp,
            'src/Portal/OrderController.php' => $portalCtrl,
            'src/Admin/DashController.php' => $adminCtrl,
        ];

        $snapshotFiles = [];
        foreach ($files as $path => $content) {
            $snapshotFiles[$path] = new SnapshotFile($path, $content, hash('sha256', $content), true, false);
        }

        $config = new WorkspaceConfig(
            projectRoot: '/virtual',
            application: 'app',
            environment: 'dev',
            sources: ['src', 'config'],
            sourcesExplicit: false,
            exclude: [],
            providers: ['php_attributes' => true, 'symfony_routes' => true, 'twig' => false],
            routeNamePrefix: '',
            hasWorkspaceFile: false,
        );
        $snapshot = new SnapshotInput(
            config: $config,
            scope: new Scope('app', 'dev'),
            snapshot: str_repeat('a', 64),
            files: $snapshotFiles,
            missingSources: [],
            packageRoots: [],
            providers: [],
            diagnostics: [],
            unavailableInputs: [],
        );

        $parsed = (new PhpAstParser())->parseAll($snapshotFiles);
        $result = (new SymfonyRouteExtractor())->extract($snapshot, $parsed);

        $defs = [];
        $refs = [];
        foreach ($result->facts as $fact) {
            if ($fact->role === FactRole::Definition) {
                $defs[$fact->key->value] = $fact->site;
            } else {
                $refs[] = $fact->key->value;
            }
        }

        self::assertArrayHasKey('ext_ord_view_detail', $defs);
        self::assertArrayHasKey('ext_ord_print_copy', $defs);
        self::assertArrayHasKey('adm_dash_home', $defs);
        self::assertNotSame($defs['ext_ord_view_detail']->bytes, $defs['ext_ord_print_copy']->bytes);
        self::assertSame(0, $defs['ext_ord_view_detail']->ordinal);
        self::assertSame(1, $defs['ext_ord_print_copy']->ordinal);

        // Verify literal slices against source file bytes
        [$s1, $e1] = $defs['ext_ord_view_detail']->bytes ?? [0, 0];
        self::assertSame("'view_detail'", substr($portalCtrl, $s1, $e1 - $s1));
        [$s2, $e2] = $defs['ext_ord_print_copy']->bytes ?? [0, 0];
        self::assertSame("'print_copy'", substr($portalCtrl, $s2, $e2 - $s2));

        sort($refs);
        self::assertSame(['adm_dash_home', 'ext_ord_view_detail'], $refs);

        // Unverified receiver ($helper->redirectToRoute) produces php.receiver reference gap.
        $gapEntries = array_map(static fn ($g): string => $g->role->value . ':' . $g->code, $result->gaps);
        self::assertContains('reference:php.receiver', $gapEntries);
    }
}
