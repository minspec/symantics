<?php

declare(strict_types=1);

namespace Minspec\Symantics\Analysis\Snapshot;

use FilesystemIterator;
use Minspec\Symantics\Analysis\Config\ConfigException;
use Minspec\Symantics\Analysis\Config\WorkspaceConfig;
use Minspec\Symantics\Analysis\Domain\Scope;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

final class SnapshotBuilder
{
    private const array ANALYZABLE_EXTENSIONS = ['php', 'twig', 'yaml', 'yml', 'xlf', 'xliff', 'xml'];

    public function __construct(
        private readonly PackageDeclarationReader $packageReader = new PackageDeclarationReader(),
        private readonly SnapshotHasher $hasher = new SnapshotHasher(),
    ) {
    }

    /**
     * @param array<string, string> $buffers Workspace-relative path => raw content overlays
     * @param array<string, array{available: bool, version: ?string, reason: ?string}> $providers
     */
    public function build(
        WorkspaceConfig $config,
        array $buffers,
        array $providers,
    ): SnapshotInput {
        $scope = new Scope(
            application: $config->application,
            environment: $config->environment,
            view: 'source',
        );

        $normalizedBuffers = $this->normalizeBuffers($buffers);

        /** @var array<string, SnapshotFile> $files */
        $files = [];
        /** @var list<string> $missingSources */
        $missingSources = [];
        /** @var list<array<string, mixed>> $unavailableInputs */
        $unavailableInputs = [];

        foreach ($config->sources as $source) {
            $abs = $config->projectRoot . '/' . $source;
            $coveredByBuffer = $this->isPathCoveredByBuffers($source, $normalizedBuffers);

            if (is_file($abs)) {
                if (!$this->isExcluded($source, $config->exclude)) {
                    $this->addWorkspaceFile($files, $source, $abs, $normalizedBuffers);
                }
            } elseif (is_dir($abs)) {
                $this->collectDirectoryFiles($files, $config->projectRoot, $abs, $config->exclude, $normalizedBuffers, false);
            } elseif (!$coveredByBuffer && $config->sourcesExplicit) {
                $missingSources[] = $source;
                $unavailableInputs[] = [
                    'path' => $source,
                    'code' => 'source.missing',
                    'reason' => sprintf('Configured source "%s" is missing.', $source),
                ];
            }
        }

        // Collect standard Symfony routing files if present and not excluded.
        $this->collectStandardRoutingFiles($files, $config, $normalizedBuffers);

        // Apply any remaining in-memory buffer overlays without touching disk.
        foreach ($normalizedBuffers as $bufPath => $bufContent) {
            if ($this->isExcluded($bufPath, $config->exclude)) {
                continue;
            }
            $files[$bufPath] = new SnapshotFile(
                relativePath: $bufPath,
                content: $bufContent,
                sha256: hash('sha256', $bufContent),
                fromBuffer: true,
                isPackageDeclaration: false,
            );
        }

        // Collect explicitly declared package roots from vendor/composer/installed.json as data only.
        $pkgResult = $this->packageReader->read($config->projectRoot);
        $packageRoots = $pkgResult['roots'];
        $diagnostics = $pkgResult['diagnostics'];

        foreach ($packageRoots as $pkgRoot) {
            if (is_file($pkgRoot->absoluteRoot)) {
                if (str_ends_with($pkgRoot->relativeRoot, '.php') && !isset($files[$pkgRoot->relativeRoot])) {
                    $content = file_get_contents($pkgRoot->absoluteRoot);
                    if (is_string($content)) {
                        $files[$pkgRoot->relativeRoot] = new SnapshotFile(
                            relativePath: $pkgRoot->relativeRoot,
                            content: $content,
                            sha256: hash('sha256', $content),
                            fromBuffer: false,
                            isPackageDeclaration: true,
                        );
                    }
                }
            } elseif (is_dir($pkgRoot->absoluteRoot)) {
                $this->collectPackagePhpFiles($files, $pkgRoot);
            }
        }

        ksort($files, SORT_STRING);
        $missingSources = array_values(array_unique($missingSources));
        sort($missingSources, SORT_STRING);

        $digest = $this->hasher->hash(
            config: $config,
            scope: $scope,
            files: $files,
            missingSources: $missingSources,
            packageRoots: $packageRoots,
            providers: $providers,
        );

        return new SnapshotInput(
            config: $config,
            scope: $scope,
            snapshot: $digest,
            files: $files,
            missingSources: $missingSources,
            packageRoots: $packageRoots,
            providers: $providers,
            diagnostics: $diagnostics,
            unavailableInputs: $unavailableInputs,
        );
    }

    /**
     * @param array<string, string> $buffers
     * @return array<string, string>
     */
    private function normalizeBuffers(array $buffers): array
    {
        $normalized = [];
        foreach ($buffers as $path => $content) {
            if (!is_string($path) || !is_string($content)) {
                throw new ConfigException('Buffer overlays must map string paths to string file contents.');
            }
            $clean = str_replace('\\', '/', trim($path));
            if ($clean === '' || str_starts_with($clean, '/') || preg_match('#^[A-Za-z]:/#', $clean) === 1) {
                throw new ConfigException(sprintf('Buffer path must be workspace-relative: "%s".', $path));
            }
            $segments = array_values(array_filter(explode('/', $clean), static fn (string $s): bool => $s !== '' && $s !== '.'));
            if ($segments === [] || in_array('..', $segments, true)) {
                throw new ConfigException(sprintf('Buffer path rejects traversal: "%s".', $path));
            }
            $normalized[implode('/', $segments)] = $content;
        }

        return $normalized;
    }

    /**
     * @param array<string, string> $buffers
     */
    private function isPathCoveredByBuffers(string $source, array $buffers): bool
    {
        if (array_key_exists($source, $buffers)) {
            return true;
        }
        $prefix = $source . '/';
        foreach (array_keys($buffers) as $bufPath) {
            if (str_starts_with($bufPath, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<string> $exclude
     */
    private function isExcluded(string $relativePath, array $exclude): bool
    {
        foreach ($exclude as $pattern) {
            if ($relativePath === $pattern || str_starts_with($relativePath, $pattern . '/')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, SnapshotFile> $files
     * @param array<string, string> $buffers
     */
    private function addWorkspaceFile(array &$files, string $relativePath, string $absPath, array $buffers): void
    {
        if (array_key_exists($relativePath, $buffers)) {
            $content = $buffers[$relativePath];
            $files[$relativePath] = new SnapshotFile(
                relativePath: $relativePath,
                content: $content,
                sha256: hash('sha256', $content),
                fromBuffer: true,
                isPackageDeclaration: false,
            );

            return;
        }

        $content = file_get_contents($absPath);
        if (!is_string($content)) {
            return;
        }

        $files[$relativePath] = new SnapshotFile(
            relativePath: $relativePath,
            content: $content,
            sha256: hash('sha256', $content),
            fromBuffer: false,
            isPackageDeclaration: false,
        );
    }

    /**
     * @param array<string, SnapshotFile> $files
     * @param list<string> $exclude
     * @param array<string, string> $buffers
     */
    private function collectDirectoryFiles(
        array &$files,
        string $projectRoot,
        string $dir,
        array $exclude,
        array $buffers,
        bool $isPackageDeclaration,
    ): void {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::LEAVES_ONLY,
        );

        foreach ($iterator as $item) {
            /** @var SplFileInfo $item */
            if (!$item->isFile()) {
                continue;
            }
            $realPath = $item->getRealPath();
            if ($realPath === false) {
                continue;
            }
            if (!$isPackageDeclaration && !str_starts_with($realPath, $projectRoot . '/')) {
                continue;
            }
            $ext = strtolower($item->getExtension());
            if (!in_array($ext, self::ANALYZABLE_EXTENSIONS, true)) {
                continue;
            }
            $rel = ltrim(str_replace('\\', '/', substr($realPath, strlen($projectRoot))), '/');
            if ($this->isExcluded($rel, $exclude)) {
                continue;
            }
            $this->addWorkspaceFile($files, $rel, $realPath, $buffers);
        }
    }

    /**
     * @param array<string, SnapshotFile> $files
     * @param array<string, string> $buffers
     */
    private function collectStandardRoutingFiles(array &$files, WorkspaceConfig $config, array $buffers): void
    {
        foreach (['config/routes.yaml', 'config/routes.yml', 'config/routes.php'] as $candidate) {
            if (isset($files[$candidate]) || $this->isExcluded($candidate, $config->exclude)) {
                continue;
            }
            $abs = $config->projectRoot . '/' . $candidate;
            if (is_file($abs)) {
                $this->addWorkspaceFile($files, $candidate, $abs, $buffers);
            }
        }

        $routesDir = $config->projectRoot . '/config/routes';
        if (is_dir($routesDir) && !$this->isExcluded('config/routes', $config->exclude)) {
            $this->collectDirectoryFiles($files, $config->projectRoot, $routesDir, $config->exclude, $buffers, false);
        }
    }

    /**
     * @param array<string, SnapshotFile> $files
     */
    private function collectPackagePhpFiles(array &$files, PackageDeclarationRoot $pkgRoot): void
    {
        $baseAbs = rtrim($pkgRoot->absoluteRoot, '/');
        $baseRel = rtrim($pkgRoot->relativeRoot, '/');

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($baseAbs, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::LEAVES_ONLY,
        );

        foreach ($iterator as $item) {
            /** @var SplFileInfo $item */
            if (!$item->isFile() || strtolower($item->getExtension()) !== 'php') {
                continue;
            }
            $realPath = $item->getRealPath();
            if ($realPath === false || !str_starts_with($realPath, $baseAbs . '/')) {
                continue;
            }
            $subRel = ltrim(str_replace('\\', '/', substr($realPath, strlen($baseAbs))), '/');
            $rel = $baseRel . '/' . $subRel;
            if (isset($files[$rel])) {
                continue;
            }
            $content = file_get_contents($realPath);
            if (!is_string($content)) {
                continue;
            }
            $files[$rel] = new SnapshotFile(
                relativePath: $rel,
                content: $content,
                sha256: hash('sha256', $content),
                fromBuffer: false,
                isPackageDeclaration: true,
            );
        }
    }
}
