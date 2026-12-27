<?php

declare(strict_types=1);

namespace Minspec\Symantics\Drivers;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use Symfony\Component\Process\Process;

/**
 * Manages disposable isolated workspaces and the cached baseline Symfony 8.2
 * Flex skeleton (without Twig) used across install and CLI scenarios.
 */
final class WorkspaceManager
{
    private const string SKELETON_CACHE_DIR = '/tmp/symantics-skeleton-cache/sf82-notwig-v1';

    /** @var list<string> */
    private array $managedTempDirs = [];

    public function createTempDir(string $prefix = 'symantics-ws-'): string
    {
        $path = sys_get_temp_dir() . '/' . $prefix . bin2hex(random_bytes(8));
        if (!mkdir($path, 0775, true) && !is_dir($path)) {
            throw new RuntimeException('Unable to create temp directory: ' . $path);
        }
        $this->managedTempDirs[] = $path;

        return $path;
    }

    public function createSkeletonCopy(): string
    {
        $cacheDir = $this->ensureCachedSymfonySkeleton();
        $target = $this->createTempDir('symantics-sf82-');
        $this->copyTree($cacheDir, $target, ['.ready', 'var']);
        mkdir($target . '/var/cache', 0775, true);
        mkdir($target . '/var/log', 0775, true);

        return $target;
    }

    public function createFixtureConsumer(
        string $fixtureDir,
        string $symanticsRepoDir,
        ?string $fixturePackagesRepoDir = null,
    ): string {
        $workspace = $this->createTempDir('symantics-consumer-');
        $this->copyTree($fixtureDir, $workspace, ['vendor', 'composer.lock', 'var']);

        $composerPath = $workspace . '/composer.json';
        /** @var array<string, mixed> $meta */
        $meta = json_decode((string) file_get_contents($composerPath), true, 512, JSON_THROW_ON_ERROR);

        $repos = [];
        $repos[] = ['type' => 'composer', 'url' => 'file://' . $symanticsRepoDir];
        if ($fixturePackagesRepoDir !== null) {
            $repos[] = ['type' => 'composer', 'url' => 'file://' . $fixturePackagesRepoDir];
        }
        $meta['repositories'] = $repos;

        file_put_contents(
            $composerPath,
            json_encode($meta, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n",
        );

        $this->runComposer($workspace, ['update', '--no-interaction', '--no-progress', '--prefer-dist']);

        return $workspace;
    }

    /**
     * Installs minspec/symantics-analysis into an isolated host tool directory
     * completely outside any analyzed workspace and returns the host binary path.
     */
    public function createHostIsolatedAnalyzer(string $symanticsRepoDir): string
    {
        $hostDir = $this->createTempDir('symantics-host-bin-');
        $composer = [
            'name' => 'host/symantics-isolated-tool',
            'type' => 'project',
            'license' => 'MIT',
            'minimum-stability' => 'stable',
            'prefer-stable' => true,
            'repositories' => [
                ['type' => 'composer', 'url' => 'file://' . $symanticsRepoDir],
            ],
            'require' => [
                'php' => '>=8.4',
                'minspec/symantics-analysis' => '^0.1',
            ],
        ];

        file_put_contents(
            $hostDir . '/composer.json',
            json_encode($composer, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n",
        );

        $this->runComposer($hostDir, ['update', '--no-interaction', '--no-progress', '--prefer-dist']);

        $bin = $hostDir . '/vendor/bin/symantics';
        if (!is_file($bin)) {
            throw new RuntimeException('Host isolated analyzer install did not create vendor/bin/symantics in ' . $hostDir);
        }

        return $bin;
    }

    /**
     * Computes sorted SHA-256 digests for every regular file under the selected
     * workspace-relative files/directories.
     *
     * @param list<string> $relativePaths
     * @return array<string, string>
     */
    public function hashFilesInPaths(string $workspaceDir, array $relativePaths): array
    {
        $realRoot = realpath($workspaceDir);
        if ($realRoot === false) {
            throw new RuntimeException('Invalid workspace dir for hashing: ' . $workspaceDir);
        }

        $hashes = [];
        foreach ($relativePaths as $relPath) {
            $clean = ltrim(str_replace('\\', '/', $relPath), '/');
            $target = $realRoot . '/' . $clean;
            if (is_file($target)) {
                $hashes[$clean] = $this->sha256File($target);
                continue;
            }
            if (!is_dir($target)) {
                continue;
            }

            $it = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($target, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::LEAVES_ONLY,
            );
            foreach ($it as $item) {
                /** @var SplFileInfo $item */
                if (!$item->isFile()) {
                    continue;
                }
                $rel = ltrim(str_replace('\\', '/', substr($item->getPathname(), strlen($realRoot))), '/');
                $hashes[$rel] = $this->sha256File($item->getPathname());
            }
        }

        ksort($hashes, SORT_STRING);

        return $hashes;
    }

    /**
     * @param list<string> $args
     */
    public function runComposer(string $cwd, array $args, int $timeout = 180): Process
    {
        $env = array_merge($_ENV, [
            'COMPOSER_NO_INTERACTION' => '1',
            'COMPOSER_DISABLE_NETWORK' => '0',
        ]);
        $process = new Process(array_merge(['composer'], $args), $cwd, $env);
        $process->setTimeout($timeout);
        $process->run();

        if (!$process->isSuccessful()) {
            throw new RuntimeException(sprintf(
                "Composer command failed in %s: composer %s (exit %d)\n--- stdout ---\n%s\n--- stderr ---\n%s",
                $cwd,
                implode(' ', $args),
                $process->getExitCode() ?? -1,
                $process->getOutput(),
                $process->getErrorOutput(),
            ));
        }

        return $process;
    }

    /**
     * @param list<string> $excludeTopLevel
     */
    public function copyTree(string $src, string $dst, array $excludeTopLevel = []): void
    {
        $realSrc = realpath($src);
        if ($realSrc === false || !is_dir($realSrc)) {
            throw new RuntimeException('Source directory does not exist: ' . $src);
        }

        if (!is_dir($dst) && !mkdir($dst, 0775, true) && !is_dir($dst)) {
            throw new RuntimeException('Unable to create destination directory: ' . $dst);
        }

        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($realSrc, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST,
        );
        foreach ($it as $item) {
            /** @var SplFileInfo $item */
            $rel = ltrim(str_replace('\\', '/', substr($item->getPathname(), strlen($realSrc))), '/');
            $top = explode('/', $rel)[0];
            if (in_array($top, $excludeTopLevel, true)) {
                continue;
            }
            $target = $dst . '/' . $rel;
            if ($item->isLink()) {
                $linkTarget = readlink($item->getPathname());
                if ($linkTarget === false) {
                    throw new RuntimeException('Unable to read symlink: ' . $item->getPathname());
                }
                symlink($linkTarget, $target);
            } elseif ($item->isDir()) {
                if (!is_dir($target) && !mkdir($target, 0775, true) && !is_dir($target)) {
                    throw new RuntimeException('Unable to create directory: ' . $target);
                }
            } else {
                $parent = dirname($target);
                if (!is_dir($parent) && !mkdir($parent, 0775, true) && !is_dir($parent)) {
                    throw new RuntimeException('Unable to create parent directory: ' . $parent);
                }
                copy($item->getPathname(), $target);
                $perms = fileperms($item->getPathname());
                if ($perms !== false) {
                    @chmod($target, $perms & 0777);
                }
            }
        }
    }

    public function removeTree(string $dir): void
    {
        if (!file_exists($dir) && !is_link($dir)) {
            return;
        }
        if (is_link($dir) || is_file($dir)) {
            @unlink($dir);

            return;
        }

        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($it as $item) {
            /** @var SplFileInfo $item */
            if ($item->isLink() || !$item->isDir()) {
                @unlink($item->getPathname());
            } else {
                @rmdir($item->getPathname());
            }
        }
        @rmdir($dir);
    }

    public function sha256File(string $path): string
    {
        if (!is_file($path)) {
            throw new RuntimeException('File not found for hashing: ' . $path);
        }
        $hash = hash_file('sha256', $path);
        if (!is_string($hash)) {
            throw new RuntimeException('Failed to hash file: ' . $path);
        }

        return $hash;
    }

    public function cleanup(): void
    {
        foreach (array_reverse($this->managedTempDirs) as $dir) {
            $this->removeTree($dir);
        }
        $this->managedTempDirs = [];
    }

    private function ensureCachedSymfonySkeleton(): string
    {
        $cacheParent = dirname(self::SKELETON_CACHE_DIR);
        if (!is_dir($cacheParent) && !mkdir($cacheParent, 0775, true) && !is_dir($cacheParent)) {
            throw new RuntimeException('Unable to create skeleton cache parent: ' . $cacheParent);
        }

        $lockFile = self::SKELETON_CACHE_DIR . '.lock';
        $handle = fopen($lockFile, 'c+');
        if ($handle === false) {
            throw new RuntimeException('Unable to open skeleton cache lock: ' . $lockFile);
        }

        try {
            flock($handle, LOCK_EX);

            if (is_file(self::SKELETON_CACHE_DIR . '/.ready')
                && is_file(self::SKELETON_CACHE_DIR . '/composer.lock')
                && is_file(self::SKELETON_CACHE_DIR . '/src/Controller/HomeController.php')
                && is_file(self::SKELETON_CACHE_DIR . '/AGENTS.md')
                && is_file(self::SKELETON_CACHE_DIR . '/.editorconfig')
            ) {
                return self::SKELETON_CACHE_DIR;
            }

            if (is_dir(self::SKELETON_CACHE_DIR)) {
                $this->removeTree(self::SKELETON_CACHE_DIR);
            }

            $staging = self::SKELETON_CACHE_DIR . '.staging-' . bin2hex(random_bytes(4));
            mkdir($staging, 0775, true);

            $composerJson = [
                'name' => 'fixture/symfony82-skeleton',
                'type' => 'project',
                'license' => 'proprietary',
                'minimum-stability' => 'stable',
                'prefer-stable' => true,
                'require' => [
                    'php' => '>=8.4',
                    'symfony/console' => '^8.2',
                    'symfony/dotenv' => '^8.2',
                    'symfony/flex' => '^2',
                    'symfony/framework-bundle' => '^8.2',
                    'symfony/runtime' => '^8.2',
                    'symfony/yaml' => '^8.2',
                ],
                'autoload' => [
                    'psr-4' => [
                        'App\\' => 'src/',
                    ],
                ],
                'config' => [
                    'allow-plugins' => [
                        'symfony/flex' => true,
                        'symfony/runtime' => true,
                    ],
                    'sort-packages' => true,
                ],
                'extra' => [
                    'symfony' => [
                        'allow-contrib' => false,
                        'require' => '8.2.*',
                    ],
                ],
            ];
            file_put_contents(
                $staging . '/composer.json',
                json_encode($composerJson, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n",
            );

            $this->runComposer($staging, ['update', '--no-interaction', '--no-progress', '--prefer-dist'], 240);

            if (!is_dir($staging . '/src/Controller')) {
                mkdir($staging . '/src/Controller', 0775, true);
            }
            file_put_contents($staging . '/src/Controller/HomeController.php', <<<'PHP'
<?php

declare(strict_types=1);

namespace App\Controller;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class HomeController
{
    #[Route('/', name: 'app_home')]
    public function index(): Response
    {
        return new Response('skeleton-ok', 200, ['Content-Type' => 'text/plain']);
    }
}
PHP . "\n");

            if (!is_file($staging . '/AGENTS.md')) {
                file_put_contents($staging . '/AGENTS.md', "# Consumer Agent Instructions\n\nKeep production untouched.\n");
            }
            if (!is_file($staging . '/.editorconfig')) {
                file_put_contents($staging . '/.editorconfig', "root = true\n\n[*]\nend_of_line = lf\ninsert_final_newline = true\n");
            }

            if (is_dir($staging . '/vendor/twig') || is_dir($staging . '/vendor/symfony/twig-bundle')) {
                throw new RuntimeException('Baseline Symfony 8.2 skeleton unexpectedly contains Twig.');
            }

            $this->removeTree($staging . '/var');
            file_put_contents($staging . '/.ready', gmdate('c') . "\n");

            if (!rename($staging, self::SKELETON_CACHE_DIR)) {
                $this->removeTree($staging);
                throw new RuntimeException('Failed to publish cached Symfony 8.2 skeleton.');
            }

            return self::SKELETON_CACHE_DIR;
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }
}
