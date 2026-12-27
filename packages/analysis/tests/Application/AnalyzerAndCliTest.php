<?php

declare(strict_types=1);

namespace Minspec\Symantics\Analysis\Tests\Application;

use FilesystemIterator;
use Minspec\Symantics\Analysis\Application\Analyzer;
use Minspec\Symantics\Analysis\Application\StaleSnapshotException;
use Minspec\Symantics\Analysis\Cli\CliExitCodes;
use Minspec\Symantics\Analysis\Cli\SymanticsApplication;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Symfony\Component\Console\Tester\ApplicationTester;

final class AnalyzerAndCliTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/symantics-app-test-' . bin2hex(random_bytes(6));
        mkdir($this->tempDir . '/src', 0775, true);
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

    public function testBufferOverlayUpdatesSnapshotAndRejectsStaleExpectedSnapshotWithExit3(): void
    {
        file_put_contents($this->tempDir . '/src/Vocab.php', <<<'PHP'
<?php
namespace Acme\Demo;
use Attribute;
use Minspec\Symantics\Attribute\{Defines, References};

#[Attribute(Attribute::TARGET_CLASS)]
final class AsTopic {
    public function __construct(#[Defines('acme.topic')] public readonly string $name) {}
}

#[Attribute(Attribute::TARGET_METHOD)]
final class ReadsTopic {
    public function __construct(#[References('acme.topic')] public readonly string $topic) {}
}
PHP);

        $diskImpl = <<<'PHP'
<?php
namespace Acme\Demo;

#[AsTopic('orders')]
final class OrdersTopic {}

final class Consumer {
    #[ReadsTopic('orders')]
    public function handle(): void {}
}
PHP;
        file_put_contents($this->tempDir . '/src/Impl.php', $diskImpl);

        $analyzer = new Analyzer();
        $disc1 = $analyzer->discover($this->tempDir);
        $snap1 = (string) $disc1['snapshot'];
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $snap1);
        self::assertContains('acme.topic', $disc1['domains']);

        // Buffer overlay modifies src/Impl.php in memory without touching disk.
        $editedImpl = str_replace("#[AsTopic('orders')]", "#[AsTopic('shipments')]", $diskImpl);
        $disc2 = $analyzer->discover($this->tempDir, buffers: ['src/Impl.php' => $editedImpl]);
        $snap2 = (string) $disc2['snapshot'];
        self::assertNotSame($snap1, $snap2);

        // Stale snapshot rejected via Analyzer API.
        try {
            $analyzer->resolveByKey($this->tempDir, 'acme.topic', 'orders', expectedSnapshot: $snap1, buffers: ['src/Impl.php' => $editedImpl]);
            self::fail('Expected StaleSnapshotException');
        } catch (StaleSnapshotException $e) {
            self::assertSame($snap1, $e->expectedSnapshot);
            self::assertSame($snap2, $e->currentSnapshot);
        }

        // Fresh snapshot with buffer overlay sees missing 'orders' and resolved 'shipments'.
        $missing = $analyzer->resolveByKey($this->tempDir, 'acme.topic', 'orders', expectedSnapshot: $snap2, buffers: ['src/Impl.php' => $editedImpl]);
        self::assertSame('missing', $missing['result']['state']);
        self::assertCount(1, $missing['result']['references']);

        // CLI returns exit code 3 with stale_snapshot errorResponse and NO target/result!
        $app = new SymanticsApplication($analyzer);
        $tester = new ApplicationTester($app);
        $exit = $tester->run([
            'command' => 'resolve',
            '--project-root' => $this->tempDir,
            '--domain' => 'acme.topic',
            '--value' => 'orders',
            '--expected-snapshot' => str_repeat('1', 64),
            '--format' => 'json',
        ]);

        self::assertSame(CliExitCodes::STALE_SNAPSHOT, $exit);
        /** @var array<string, mixed> $errorJson */
        $errorJson = json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR);
        self::assertFalse($errorJson['ok']);
        self::assertSame('stale_snapshot', $errorJson['error']['code']);
        self::assertSame(str_repeat('1', 64), $errorJson['error']['expected_snapshot']);
        self::assertSame($snap1, $errorJson['error']['current_snapshot']);
        self::assertArrayNotHasKey('result', $errorJson);
        self::assertArrayNotHasKey('target', $errorJson);
    }

    public function testPackageDeclarationReaderRejectsPathTraversal(): void
    {
        mkdir($this->tempDir . '/vendor/composer', 0775, true);
        mkdir($this->tempDir . '/vendor/evil/pkg/src', 0775, true);
        file_put_contents($this->tempDir . '/vendor/composer/installed.json', json_encode([
            'packages' => [
                [
                    'name' => 'evil/pkg',
                    'version' => '1.0.0',
                    'install-path' => '../evil/pkg',
                    'extra' => [
                        'symantics' => [
                            'declaration-roots' => ['../../outside', 'src'],
                        ],
                    ],
                ],
            ],
        ], JSON_THROW_ON_ERROR));

        $disc = (new Analyzer())->discover($this->tempDir);
        $diagCodes = array_map(static fn (array $d): string => (string) ($d['code'] ?? ''), $disc['diagnostics']);
        self::assertContains('carrier.invalid', $diagCodes);
    }
}
