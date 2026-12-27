<?php

declare(strict_types=1);

namespace Minspec\Symantics\Drivers;

use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * Executes isolated PHP subprocess probes inside a consumer workspace using
 * strictly that consumer's own vendor/autoload.php.
 */
final class SymfonyAppProbe
{
    public function __construct(
        private readonly WorkspaceManager $workspaces,
    ) {
    }

    /**
     * Boots App\Kernel in the requested environment, serves GET /, and returns
     * HTTP status, response body, and loaded bundle FQCNs.
     *
     * @return array{status: int, content: string, bundles: list<string>}
     */
    public function requestHome(string $appDir, string $env, bool $debug, bool $clearCache = true): array
    {
        $resp = $this->requestPath($appDir, '/', $env, $debug, $clearCache);

        return [
            'status' => $resp['status'],
            'content' => $resp['content'],
            'bundles' => $resp['bundles'],
        ];
    }

    /**
     * Boots App\Kernel in the requested environment, serves GET $path, and
     * returns HTTP status, Location header, response body, and loaded bundles.
     *
     * @return array{status: int, content: string, location: ?string, bundles: list<string>}
     */
    public function requestPath(
        string $appDir,
        string $path,
        string $env = 'dev',
        bool $debug = true,
        bool $clearCache = true,
    ): array {
        if ($clearCache) {
            $this->workspaces->removeTree(rtrim($appDir, '/') . '/var/cache/' . $env);
        }

        $script = <<<'PHP'
$appDir = $argv[1];
$env = $argv[2];
$debug = $argv[3] === '1';
$path = $argv[4];

require $appDir . '/vendor/autoload.php';

if (class_exists(\Symfony\Component\Dotenv\Dotenv::class) && is_file($appDir . '/.env')) {
    (new \Symfony\Component\Dotenv\Dotenv())->bootEnv($appDir . '/.env');
}

$_SERVER['APP_ENV'] = $_ENV['APP_ENV'] = $env;
$_SERVER['APP_DEBUG'] = $_ENV['APP_DEBUG'] = $debug ? '1' : '0';

$kernel = new \App\Kernel($env, $debug);
$kernel->boot();
$request = \Symfony\Component\HttpFoundation\Request::create($path, 'GET');
$response = $kernel->handle($request);
$bundles = [];
foreach ($kernel->getBundles() as $bundle) {
    $bundles[] = $bundle::class;
}
$kernel->terminate($request, $response);

echo json_encode([
    'status' => $response->getStatusCode(),
    'content' => (string) $response->getContent(),
    'location' => $response->headers->get('Location'),
    'bundles' => $bundles,
], JSON_THROW_ON_ERROR);
PHP;

        $process = new Process(
            [PHP_BINARY, '-r', $script, $appDir, $env, $debug ? '1' : '0', $path],
            $appDir,
            array_merge($_ENV, [
                'APP_ENV' => $env,
                'APP_DEBUG' => $debug ? '1' : '0',
            ]),
        );
        $process->setTimeout(60);
        $process->run();

        if (!$process->isSuccessful()) {
            throw new RuntimeException(sprintf(
                "Symfony app probe failed in %s (path=%s, env=%s, exit=%d):\n--- stdout ---\n%s\n--- stderr ---\n%s",
                $appDir,
                $path,
                $env,
                $process->getExitCode() ?? -1,
                $process->getOutput(),
                $process->getErrorOutput(),
            ));
        }

        /** @var array{status: int, content: string, location: ?string, bundles: list<string>} $decoded */
        $decoded = json_decode(trim($process->getOutput()), true, 512, JSON_THROW_ON_ERROR);

        return $decoded;
    }

    /**
     * Independently inspects Symfony's effective RouterInterface::getRouteCollection()
     * for a specific route name (used as positive control without Symantics code).
     *
     * @return array{found: bool, path: ?string, controller: ?string, total_routes: int}
     */
    public function inspectRegisteredRoute(
        string $appDir,
        string $routeName,
        string $env = 'dev',
        bool $debug = true,
        bool $clearCache = false,
    ): array {
        if ($clearCache) {
            $this->workspaces->removeTree(rtrim($appDir, '/') . '/var/cache/' . $env);
        }

        $script = <<<'PHP'
$appDir = $argv[1];
$env = $argv[2];
$debug = $argv[3] === '1';
$routeName = $argv[4];

require $appDir . '/vendor/autoload.php';

if (class_exists(\Symfony\Component\Dotenv\Dotenv::class) && is_file($appDir . '/.env')) {
    (new \Symfony\Component\Dotenv\Dotenv())->bootEnv($appDir . '/.env');
}

$_SERVER['APP_ENV'] = $_ENV['APP_ENV'] = $env;
$_SERVER['APP_DEBUG'] = $_ENV['APP_DEBUG'] = $debug ? '1' : '0';

$kernel = new \App\Kernel($env, $debug);
$kernel->boot();
$router = $kernel->getContainer()->get('router');
$collection = $router->getRouteCollection();
$route = $collection->get($routeName);
$controller = $route !== null ? $route->getDefault('_controller') : null;

echo json_encode([
    'found' => $route !== null,
    'path' => $route !== null ? $route->getPath() : null,
    'controller' => is_string($controller) ? $controller : null,
    'total_routes' => $collection->count(),
], JSON_THROW_ON_ERROR);
PHP;

        $process = new Process(
            [PHP_BINARY, '-r', $script, $appDir, $env, $debug ? '1' : '0', $routeName],
            $appDir,
            array_merge($_ENV, [
                'APP_ENV' => $env,
                'APP_DEBUG' => $debug ? '1' : '0',
            ]),
        );
        $process->setTimeout(60);
        $process->run();

        if (!$process->isSuccessful()) {
            throw new RuntimeException(sprintf(
                "Symfony router probe failed in %s (route=%s, exit=%d):\n--- stdout ---\n%s\n--- stderr ---\n%s",
                $appDir,
                $routeName,
                $process->getExitCode() ?? -1,
                $process->getOutput(),
                $process->getErrorOutput(),
            ));
        }

        /** @var array{found: bool, path: ?string, controller: ?string, total_routes: int} $decoded */
        $decoded = json_decode(trim($process->getOutput()), true, 512, JSON_THROW_ON_ERROR);

        return $decoded;
    }

    /**
     * Checks whether bin/console symantics:observe advertises request-comparison options.
     */
    public function observeSupportsRequestOptions(string $appDir, string $env = 'dev'): bool
    {
        $process = new Process(
            [PHP_BINARY, 'bin/console', 'symantics:observe', '--help', '--no-ansi', '--env=' . $env],
            $appDir,
            array_merge($_ENV, ['APP_ENV' => $env, 'APP_DEBUG' => '1']),
        );
        $process->setTimeout(30);
        $process->run();

        return $process->isSuccessful() && str_contains($process->getOutput(), '--request-path');
    }

    /**
     * Executes bin/console symantics:observe inside a trusted Symfony app and
     * parses its JSON output.
     *
     * @param list<string> $extraArgs
     * @return array{exitCode: int, stdout: string, stderr: string, json: ?array<string, mixed>}
     */
    public function runConsoleObserve(
        string $appDir,
        bool $trustRuntime = true,
        string $env = 'dev',
        array $extraArgs = [],
    ): array {
        $cmd = [
            PHP_BINARY,
            'bin/console',
            'symantics:observe',
            '--format=json',
            '--no-ansi',
            '--env=' . $env,
        ];
        if ($trustRuntime) {
            $cmd[] = '--trust-runtime';
        }
        array_push($cmd, ...$extraArgs);

        $process = new Process(
            $cmd,
            $appDir,
            array_merge($_ENV, ['APP_ENV' => $env, 'APP_DEBUG' => '1']),
        );
        $process->setTimeout(60);
        $process->run();

        $stdout = trim($process->getOutput());
        $stderr = trim($process->getErrorOutput());
        $exitCode = $process->getExitCode() ?? -1;

        $decoded = null;
        if ($stdout !== '') {
            $parsed = json_decode($stdout, true);
            if (is_array($parsed)) {
                /** @var array<string, mixed> $parsed */
                $decoded = $parsed;
            }
        }

        return [
            'exitCode' => $exitCode,
            'stdout' => $stdout,
            'stderr' => $stderr,
            'json' => $decoded,
        ];
    }

    /**
     * Reflects constructor parameters of a consumer vocabulary attribute inside
     * the isolated consumer autoloader and attempts to instantiate both markers.
     *
     * @return array{
     *   defines: array{found: bool, instantiated: bool, domain: ?string, error: ?string},
     *   references: array{found: bool, instantiated: bool, domain: ?string, error: ?string}
     * }
     */
    public function inspectVocabularyMarkers(string $appDir, string $className): array
    {
        $script = <<<'PHP'
$appDir = $argv[1];
$className = $argv[2];

require $appDir . '/vendor/autoload.php';

$definesFqcn = 'Minspec\\Symantics\\Attribute\\Defines';
$referencesFqcn = 'Minspec\\Symantics\\Attribute\\References';

$report = [
    'defines' => ['found' => false, 'instantiated' => false, 'domain' => null, 'error' => null],
    'references' => ['found' => false, 'instantiated' => false, 'domain' => null, 'error' => null],
];

$constructor = (new \ReflectionClass($className))->getConstructor();
if ($constructor === null) {
    $report['defines']['error'] = 'Missing constructor on ' . $className;
    $report['references']['error'] = 'Missing constructor on ' . $className;
    echo json_encode($report, JSON_THROW_ON_ERROR);
    exit(0);
}

foreach ($constructor->getParameters() as $param) {
    foreach ($param->getAttributes() as $attr) {
        $name = $attr->getName();
        $slot = null;
        if ($name === $definesFqcn) {
            $slot = 'defines';
        } elseif ($name === $referencesFqcn) {
            $slot = 'references';
        }
        if ($slot === null) {
            continue;
        }
        $report[$slot]['found'] = true;
        try {
            $instance = $attr->newInstance();
            $report[$slot]['instantiated'] = true;
            $report[$slot]['domain'] = isset($instance->domain) && is_string($instance->domain) ? $instance->domain : null;
        } catch (\Throwable $e) {
            $report[$slot]['instantiated'] = false;
            $report[$slot]['error'] = $e::class . ': ' . $e->getMessage();
        }
    }
}

echo json_encode($report, JSON_THROW_ON_ERROR);
PHP;

        $process = new Process([PHP_BINARY, '-r', $script, $appDir, $className], $appDir);
        $process->setTimeout(30);
        $process->run();

        if (!$process->isSuccessful()) {
            throw new RuntimeException(sprintf(
                "Vocabulary reflection probe failed in %s (exit=%d):\n--- stdout ---\n%s\n--- stderr ---\n%s",
                $appDir,
                $process->getExitCode() ?? -1,
                $process->getOutput(),
                $process->getErrorOutput(),
            ));
        }

        /**
         * @var array{
         *   defines: array{found: bool, instantiated: bool, domain: ?string, error: ?string},
         *   references: array{found: bool, instantiated: bool, domain: ?string, error: ?string}
         * } $decoded
         */
        $decoded = json_decode(trim($process->getOutput()), true, 512, JSON_THROW_ON_ERROR);

        return $decoded;
    }
}
