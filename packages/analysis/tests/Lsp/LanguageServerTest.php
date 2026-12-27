<?php

declare(strict_types=1);

namespace Minspec\Symantics\Analysis\Tests\Lsp;

use FilesystemIterator;
use Minspec\Symantics\Analysis\Application\Analyzer;
use Minspec\Symantics\Analysis\Cli\LspCommand;
use Minspec\Symantics\Analysis\Cli\SymanticsApplication;
use Minspec\Symantics\Analysis\Lsp\DocumentStore;
use Minspec\Symantics\Analysis\Lsp\LanguageServer;
use Minspec\Symantics\Analysis\Lsp\PositionConverter;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Focused in-process unit tests for LSP UTF-16/CRLF position conversion,
 * versioned DocumentStore overlays, and LanguageServer JSON-RPC message handling.
 */
final class LanguageServerTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/symantics-lsp-unit-' . bin2hex(random_bytes(6));
        mkdir($this->tempDir . '/src/Vocabulary', 0775, true);
        mkdir($this->tempDir . '/src/Panel', 0775, true);
        mkdir($this->tempDir . '/src/Icon', 0775, true);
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
     * Positive control: SymanticsApplication exposes the `lsp` command.
     */
    public function testSymanticsApplicationRegistersLspCommand(): void
    {
        $app = new SymanticsApplication(new Analyzer());
        self::assertTrue($app->has('lsp'));
        self::assertInstanceOf(LspCommand::class, $app->find('lsp'));
    }

    public function testPositionConverterHandlesCrlfAndNonBmpUtf16SurrogatePairs(): void
    {
        self::assertTrue(
            class_exists(PositionConverter::class),
            'Expected Minspec\Symantics\Analysis\Lsp\PositionConverter to be implemented.',
        );

        $content = implode("\r\n", [
            '<?php',
            '/*🔷*/ #[Screen(panel: \'checkout\', route: \'web_shop_show\'), Screen(panel: \'billing\', route: \'web_shop_show\')]',
            'final class Demo {}',
        ]) . "\r\n";

        $checkoutOffset = strpos($content, "'checkout'");
        $billingOffset = strpos($content, "'billing'");
        self::assertIsInt($checkoutOffset);
        self::assertIsInt($billingOffset);

        $converter = new PositionConverter();

        // Line 1 prefix before 'checkout': "/*🔷*/ #[Screen(panel: "
        // UTF-8 bytes = 2 + 4 + 19 = 25; UTF-16 code units = 2 + 2 + 19 = 23.
        $checkoutPosUtf16 = $converter->byteOffsetToPosition($content, $checkoutOffset, 'utf-16');
        self::assertSame(['line' => 1, 'character' => 23], $checkoutPosUtf16);

        $checkoutPosUtf8 = $converter->byteOffsetToPosition($content, $checkoutOffset, 'utf-8');
        self::assertSame(['line' => 1, 'character' => 25], $checkoutPosUtf8);

        $billingPosUtf16 = $converter->byteOffsetToPosition($content, $billingOffset, 'utf-16');
        self::assertSame(1, $billingPosUtf16['line']);
        self::assertGreaterThan($checkoutPosUtf16['character'], $billingPosUtf16['character']);

        // Exact round-trip back to raw byte offsets for both same-line occurrences.
        self::assertSame(
            $checkoutOffset,
            $converter->positionToByteOffset($content, $checkoutPosUtf16['line'], $checkoutPosUtf16['character'], 'utf-16'),
        );
        self::assertSame(
            $billingOffset,
            $converter->positionToByteOffset($content, $billingPosUtf16['line'], $billingPosUtf16['character'], 'utf-16'),
        );

        $range = $converter->byteRangeToRange($content, $checkoutOffset, $checkoutOffset + strlen("'checkout'"), 'utf-16');
        self::assertSame(
            [
                'start' => ['line' => 1, 'character' => 23],
                'end' => ['line' => 1, 'character' => 33],
            ],
            $range,
        );
    }

    public function testDocumentStoreTracksOrderedVersionsAndRestoresDiskOnClose(): void
    {
        self::assertTrue(
            class_exists(DocumentStore::class),
            'Expected Minspec\Symantics\Analysis\Lsp\DocumentStore to be implemented.',
        );

        $store = new DocumentStore();
        $uri = 'file://' . $this->tempDir . '/src/Controller/ShopController.php';

        $store->open($uri, "<?php\n// v1\n", 1);
        self::assertSame("<?php\n// v1\n", $store->getText($uri));
        self::assertSame(1, $store->getVersion($uri));
        self::assertSame(['src/Controller/ShopController.php' => "<?php\n// v1\n"], $store->toBuffers($this->tempDir));

        $store->change($uri, "<?php\n// v2\n", 2);
        self::assertSame("<?php\n// v2\n", $store->getText($uri));
        self::assertSame(2, $store->getVersion($uri));

        // Stale out-of-order version must not overwrite newer version.
        $store->change($uri, "<?php\n// stale v1\n", 1);
        self::assertSame("<?php\n// v2\n", $store->getText($uri));
        self::assertSame(2, $store->getVersion($uri));

        $store->close($uri);
        self::assertNull($store->getText($uri));
        self::assertNull($store->getVersion($uri));
        self::assertSame([], $store->toBuffers($this->tempDir));
    }

    public function testLanguageServerHandlesNavigationCompletionDiagnosticsAndRecovery(): void
    {
        self::assertTrue(
            class_exists(LanguageServer::class),
            'Expected Minspec\Symantics\Analysis\Lsp\LanguageServer to be implemented.',
        );

        file_put_contents($this->tempDir . '/src/Vocabulary/AsPanel.php', <<<'PHP'
<?php
declare(strict_types=1);
namespace Demo\Vocabulary;
use Attribute;
use Minspec\Symantics\Attribute\Defines;
#[Attribute(Attribute::TARGET_CLASS)]
final class AsPanel { public function __construct(#[Defines('demo.panel')] public readonly string $name) {} }
PHP . "\n");

        file_put_contents($this->tempDir . '/src/Vocabulary/AsIcon.php', <<<'PHP'
<?php
declare(strict_types=1);
namespace Demo\Vocabulary;
use Attribute;
use Minspec\Symantics\Attribute\Defines;
#[Attribute(Attribute::TARGET_CLASS)]
final class AsIcon { public function __construct(#[Defines('demo.icon')] public readonly string $name) {} }
PHP . "\n");

        file_put_contents($this->tempDir . '/src/Vocabulary/Opens.php', <<<'PHP'
<?php
declare(strict_types=1);
namespace Demo\Vocabulary;
use Attribute;
use Minspec\Symantics\Attribute\References;
#[Attribute(Attribute::TARGET_METHOD | Attribute::IS_REPEATABLE)]
final class Opens {
    public function __construct(
        #[References('demo.panel')] public readonly string $panel,
        #[References('symfony.route')] public readonly string $route,
    ) {}
}
PHP . "\n");

        file_put_contents($this->tempDir . '/src/Panel/CheckoutPanel.php', "<?php\nnamespace Demo\\Panel;\nuse Demo\\Vocabulary\\AsPanel;\n#[AsPanel('checkout')]\nfinal class CheckoutPanel {}\n");
        file_put_contents($this->tempDir . '/src/Panel/BillingPanel.php', "<?php\nnamespace Demo\\Panel;\nuse Demo\\Vocabulary\\AsPanel;\n#[AsPanel('billing')]\nfinal class BillingPanel {}\n");
        file_put_contents($this->tempDir . '/src/Icon/StarIcon.php', "<?php\nnamespace Demo\\Icon;\nuse Demo\\Vocabulary\\AsIcon;\n#[AsIcon('star_badge')]\nfinal class StarIcon {}\n");

        $controllerContent = implode("\r\n", [
            '<?php',
            'namespace Demo\\Controller;',
            'use Demo\\Vocabulary\\Opens as Screen;',
            'final class ShopController {',
            "    /*🔷*/ #[Screen(panel: 'checkout', route: 'web_shop_show'), Screen(panel: 'billing', route: 'web_shop_show')]",
            '    public function show(): void {}',
            '}',
        ]) . "\r\n";
        $controllerPath = $this->tempDir . '/src/Controller/ShopController.php';
        file_put_contents($controllerPath, $controllerContent);

        $controllerUri = 'file://' . $controllerPath;
        $server = new LanguageServer($this->tempDir, new Analyzer());

        $initMsgs = $server->handleMessage([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'initialize',
            'params' => [
                'rootUri' => 'file://' . $this->tempDir,
                'capabilities' => ['general' => ['positionEncodings' => ['utf-16']]],
            ],
        ]);
        self::assertNotEmpty($initMsgs);
        self::assertSame('utf-16', $initMsgs[0]['result']['capabilities']['positionEncoding'] ?? 'utf-16');

        $server->handleMessage([
            'jsonrpc' => '2.0',
            'method' => 'textDocument/didOpen',
            'params' => [
                'textDocument' => [
                    'uri' => $controllerUri,
                    'languageId' => 'php',
                    'version' => 1,
                    'text' => $controllerContent,
                ],
            ],
        ]);

        // Line 4: "    /*🔷*/ #[Screen(panel: 'checkout', ...)" -> UTF-16 start of 'checkout' is 27, cursor inside is 28.
        $defMsgs = $server->handleMessage([
            'jsonrpc' => '2.0',
            'id' => 2,
            'method' => 'textDocument/definition',
            'params' => [
                'textDocument' => ['uri' => $controllerUri],
                'position' => ['line' => 4, 'character' => 28],
            ],
        ]);
        $defResult = $defMsgs[0]['result'] ?? null;
        self::assertIsArray($defResult);
        $firstTarget = isset($defResult['uri']) ? $defResult : ($defResult[0] ?? null);
        self::assertIsArray($firstTarget);
        self::assertStringEndsWith('src/Panel/CheckoutPanel.php', (string) ($firstTarget['uri'] ?? ''));

        // Completion at demo.panel slot returns demo.panel values and excludes star_badge.
        $compMsgs = $server->handleMessage([
            'jsonrpc' => '2.0',
            'id' => 3,
            'method' => 'textDocument/completion',
            'params' => [
                'textDocument' => ['uri' => $controllerUri],
                'position' => ['line' => 4, 'character' => 28],
            ],
        ]);
        $compResult = $compMsgs[0]['result'] ?? [];
        $items = isset($compResult['items']) && is_array($compResult['items']) ? $compResult['items'] : $compResult;
        $labels = array_map(static fn (array $item): string => (string) ($item['label'] ?? ''), $items);
        self::assertContains('checkout', $labels);
        self::assertContains('billing', $labels);
        self::assertNotContains('star_badge', $labels);

        // Broken syntax edit publishes diagnostics and withholds stale navigation.
        $broken = str_replace("Screen(panel: 'billing', route: 'web_shop_show')]", "Screen(panel: 'billing'", $controllerContent);
        $brokenNotifications = $server->handleMessage([
            'jsonrpc' => '2.0',
            'method' => 'textDocument/didChange',
            'params' => [
                'textDocument' => ['uri' => $controllerUri, 'version' => 2],
                'contentChanges' => [['text' => $broken]],
            ],
        ]);
        $diagMsg = null;
        foreach ($brokenNotifications as $msg) {
            if (($msg['method'] ?? null) === 'textDocument/publishDiagnostics') {
                $diagMsg = $msg;
            }
        }
        self::assertNotNull($diagMsg, 'Syntactically incomplete didChange must emit textDocument/publishDiagnostics.');
        self::assertNotEmpty($diagMsg['params']['diagnostics'] ?? []);

        $staleDefMsgs = $server->handleMessage([
            'jsonrpc' => '2.0',
            'id' => 4,
            'method' => 'textDocument/definition',
            'params' => [
                'textDocument' => ['uri' => $controllerUri],
                'position' => ['line' => 4, 'character' => 28],
            ],
        ]);
        $staleRes = $staleDefMsgs[0]['result'] ?? null;
        self::assertTrue($staleRes === null || $staleRes === [], 'Stale navigation must be withheld on parse error.');

        // Repairing + closing clears diagnostics and restores disk definition.
        $repairedNotifications = $server->handleMessage([
            'jsonrpc' => '2.0',
            'method' => 'textDocument/didChange',
            'params' => [
                'textDocument' => ['uri' => $controllerUri, 'version' => 3],
                'contentChanges' => [['text' => $controllerContent]],
            ],
        ]);
        $clearedDiag = null;
        foreach ($repairedNotifications as $msg) {
            if (($msg['method'] ?? null) === 'textDocument/publishDiagnostics') {
                $clearedDiag = $msg;
            }
        }
        self::assertNotNull($clearedDiag, 'Repaired didChange must publish cleared diagnostics.');
        self::assertSame([], $clearedDiag['params']['diagnostics'] ?? null);

        $server->handleMessage([
            'jsonrpc' => '2.0',
            'method' => 'textDocument/didClose',
            'params' => ['textDocument' => ['uri' => $controllerUri]],
        ]);
        $restoredMsgs = $server->handleMessage([
            'jsonrpc' => '2.0',
            'id' => 5,
            'method' => 'textDocument/definition',
            'params' => [
                'textDocument' => ['uri' => $controllerUri],
                'position' => ['line' => 4, 'character' => 28],
            ],
        ]);
        $restoredRes = $restoredMsgs[0]['result'] ?? null;
        self::assertIsArray($restoredRes);
    }
}
