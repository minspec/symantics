<?php

declare(strict_types=1);

namespace Minspec\Symantics\Analysis\Tests\Config;

use FilesystemIterator;
use Minspec\Symantics\Analysis\Config\ConfigException;
use Minspec\Symantics\Analysis\Config\WorkspaceConfigLoader;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

final class WorkspaceConfigLoaderTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/symantics-cfg-test-' . bin2hex(random_bytes(6));
        mkdir($this->tempDir, 0775, true);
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

    public function testDefaultsApplyWhenNoWorkspaceConfigFileExists(): void
    {
        $loader = new WorkspaceConfigLoader();
        $cfg = $loader->load($this->tempDir);

        self::assertSame('app', $cfg->application);
        self::assertSame('dev', $cfg->environment);
        self::assertSame(['src', 'templates', 'translations', 'config'], $cfg->sources);
        self::assertFalse($cfg->sourcesExplicit);
        self::assertFalse($cfg->hasWorkspaceFile);
        self::assertSame(['defaults', 'workspace', 'invocation'], $cfg->precedence);
        self::assertSame(['project_code_execution' => 'denied'], $cfg->trust);
    }

    public function testPrecedenceAppliesDefaultsThenWorkspaceThenInvocation(): void
    {
        file_put_contents($this->tempDir . '/.symantics.json', json_encode([
            'application' => 'billing-portal',
            'environment' => 'staging',
            'sources' => ['lib/Domain', 'lib/Entry.php'],
            'exclude' => ['lib/Domain/Generated'],
            'route_name_prefix' => 'portal_',
        ], JSON_THROW_ON_ERROR));

        $loader = new WorkspaceConfigLoader();

        $fromWorkspace = $loader->load($this->tempDir);
        self::assertSame('billing-portal', $fromWorkspace->application);
        self::assertSame('staging', $fromWorkspace->environment);
        self::assertSame(['lib/Domain', 'lib/Entry.php'], $fromWorkspace->sources);
        self::assertTrue($fromWorkspace->sourcesExplicit);
        self::assertSame(['lib/Domain/Generated'], $fromWorkspace->exclude);
        self::assertSame('portal_', $fromWorkspace->routeNamePrefix);

        $fromInvocation = $loader->load($this->tempDir, invocationApp: 'cli-override', invocationEnv: 'prod');
        self::assertSame('cli-override', $fromInvocation->application);
        self::assertSame('prod', $fromInvocation->environment);
    }

    public function testRejectsUnknownKeysInWorkspaceConfig(): void
    {
        file_put_contents($this->tempDir . '/.symantics.json', json_encode([
            'sources' => ['src'],
            'unrecognized_option' => true,
        ], JSON_THROW_ON_ERROR));

        $this->expectException(ConfigException::class);
        (new WorkspaceConfigLoader())->load($this->tempDir);
    }

    public function testRejectsPathTraversalInSources(): void
    {
        file_put_contents($this->tempDir . '/.symantics.json', json_encode([
            'sources' => ['../escape'],
        ], JSON_THROW_ON_ERROR));

        $this->expectException(ConfigException::class);
        (new WorkspaceConfigLoader())->load($this->tempDir);
    }
}
