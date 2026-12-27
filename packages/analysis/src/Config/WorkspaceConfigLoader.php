<?php

declare(strict_types=1);

namespace Minspec\Symantics\Analysis\Config;

use JsonException;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;

final class WorkspaceConfigLoader
{
    public const string WORKSPACE_CONFIG_FILENAME = '.symantics.json';

    /**
     * @param list<string>|null $invocationSources
     */
    public function load(
        string $projectRoot,
        ?string $invocationApp = null,
        ?string $invocationEnv = null,
        ?array $invocationSources = null,
    ): WorkspaceConfig {
        $resolvedRoot = realpath($projectRoot);
        if ($resolvedRoot === false || !is_dir($resolvedRoot)) {
            throw new ConfigException(sprintf('Project root directory does not exist: %s', $projectRoot));
        }

        $configFile = $resolvedRoot . '/' . self::WORKSPACE_CONFIG_FILENAME;
        $hasWorkspaceFile = is_file($configFile);
        $rawWorkspace = [];

        if ($hasWorkspaceFile) {
            $contents = file_get_contents($configFile);
            if (!is_string($contents)) {
                throw new ConfigException(sprintf('Unable to read workspace configuration: %s', $configFile));
            }
            try {
                $decoded = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException $e) {
                throw new ConfigException(sprintf('Invalid JSON in %s: %s', self::WORKSPACE_CONFIG_FILENAME, $e->getMessage()), 0, $e);
            }
            if (!is_array($decoded) || (array_is_list($decoded) && $decoded !== [])) {
                throw new ConfigException(sprintf('%s must contain a JSON object.', self::WORKSPACE_CONFIG_FILENAME));
            }
            $rawWorkspace = $decoded;
        }

        $workspaceSourcesExplicit = array_key_exists('sources', $rawWorkspace);

        $processor = new Processor();
        try {
            /** @var array{
             *     application: ?string,
             *     environment: ?string,
             *     sources: list<string>,
             *     exclude: list<string>,
             *     providers: array{php_attributes: bool, symfony_routes: bool, twig: bool},
             *     route_name_prefix: string
             * } $processed */
            $processed = $processor->processConfiguration(new WorkspaceConfiguration(), [$rawWorkspace]);
        } catch (InvalidConfigurationException $e) {
            throw new ConfigException(sprintf('Invalid %s configuration: %s', self::WORKSPACE_CONFIG_FILENAME, $e->getMessage()), 0, $e);
        }

        $application = $this->resolveOverride('app', $processed['application'], $invocationApp, 'application');
        $environment = $this->resolveOverride('dev', $processed['environment'], $invocationEnv, 'environment');

        if ($invocationSources !== null) {
            $sources = $this->normalizeRelativePaths($invocationSources, 'sources');
            $sourcesExplicit = true;
        } elseif ($workspaceSourcesExplicit) {
            $sources = $this->normalizeRelativePaths($processed['sources'], 'sources');
            $sourcesExplicit = true;
        } else {
            $sources = WorkspaceConfiguration::DEFAULT_SOURCES;
            $sourcesExplicit = false;
        }

        $exclude = $this->normalizeRelativePaths($processed['exclude'], 'exclude');

        return new WorkspaceConfig(
            projectRoot: $resolvedRoot,
            application: $application,
            environment: $environment,
            sources: $sources,
            sourcesExplicit: $sourcesExplicit,
            exclude: $exclude,
            providers: [
                'php_attributes' => (bool) $processed['providers']['php_attributes'],
                'symfony_routes' => (bool) $processed['providers']['symfony_routes'],
                'twig' => (bool) $processed['providers']['twig'],
            ],
            routeNamePrefix: (string) $processed['route_name_prefix'],
            hasWorkspaceFile: $hasWorkspaceFile,
        );
    }

    private function resolveOverride(string $default, ?string $workspace, ?string $invocation, string $name): string
    {
        if ($invocation !== null) {
            if (trim($invocation) === '') {
                throw new ConfigException(sprintf('Invocation option "%s" must be non-empty.', $name));
            }

            return $invocation;
        }
        if ($workspace !== null) {
            return $workspace;
        }

        return $default;
    }

    /**
     * @param list<string> $paths
     * @return list<string>
     */
    private function normalizeRelativePaths(array $paths, string $label): array
    {
        $normalized = [];
        $seen = [];
        foreach ($paths as $rawPath) {
            if (!is_string($rawPath)) {
                throw new ConfigException(sprintf('Option "%s" entries must be strings.', $label));
            }
            $clean = str_replace('\\', '/', trim($rawPath));
            if ($clean === '' || str_starts_with($clean, '/') || preg_match('#^[A-Za-z]:/#', $clean) === 1) {
                throw new ConfigException(sprintf('Option "%s" must use workspace-relative paths; invalid: "%s".', $label, $rawPath));
            }
            $segments = array_values(array_filter(explode('/', $clean), static fn (string $s): bool => $s !== '' && $s !== '.'));
            if ($segments === [] || in_array('..', $segments, true)) {
                throw new ConfigException(sprintf('Option "%s" rejects path traversal or empty path: "%s".', $label, $rawPath));
            }
            $rel = implode('/', $segments);
            if (!isset($seen[$rel])) {
                $seen[$rel] = true;
                $normalized[] = $rel;
            }
        }

        return $normalized;
    }
}
