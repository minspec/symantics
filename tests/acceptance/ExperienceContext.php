<?php

declare(strict_types=1);

namespace Minspec\Symantics\Acceptance;

use Behat\Behat\Context\Context;
use Behat\Behat\Hook\Scope\AfterScenarioScope;
use Behat\Behat\Hook\Scope\AfterStepScope;
use Behat\Behat\Hook\Scope\BeforeScenarioScope;
use Behat\Hook\AfterScenario;
use Behat\Hook\AfterStep;
use Behat\Hook\BeforeScenario;
use Behat\Step\Given;
use Behat\Step\Then;
use Behat\Step\When;
use Behat\Testwork\Tester\Result\ExceptionResult;
use Minspec\Symantics\Drivers\ArtifactRepositoryBuilder;
use Minspec\Symantics\Drivers\AssertionFailure;
use Minspec\Symantics\Drivers\CliDriver;
use Minspec\Symantics\Drivers\ContractSchemaValidator;
use Minspec\Symantics\Drivers\ReceiptRecorder;
use Minspec\Symantics\Drivers\SourceSiteLocator;
use Minspec\Symantics\Drivers\SymfonyAppProbe;
use Minspec\Symantics\Drivers\WorkspaceManager;
use RuntimeException;

final class ExperienceContext implements Context
{
    private const string BUNDLE_FQCN = 'Minspec\\SymanticsBundle\\MinspecSymanticsBundle';

    private string $repoRoot;
    private WorkspaceManager $workspaces;
    private ArtifactRepositoryBuilder $artifacts;
    private SymfonyAppProbe $appProbe;
    private CliDriver $cli;
    private SourceSiteLocator $siteLocator;
    private ContractSchemaValidator $schemaValidator;
    private ReceiptRecorder $receipt;

    private string $scenarioId = 'UNKNOWN';
    private string $driver = 'unknown';

    // Shared per-scenario state
    private ?string $workspaceDir = null;
    private ?string $prodCheckoutDir = null;
    private ?string $symanticsRepoDir = null;
    private ?string $fixturePkgRepoDir = null;

    /** @var array<string, mixed> */
    private array $baseline = [];
    /** @var array<string, mixed>|null */
    private ?array $lastDiscover = null;
    /** @var array<string, mixed>|null */
    private ?array $lastResolve = null;
    /** @var array<string, array<string, mixed>> */
    private array $namedResolves = [];
    /** @var array<string, array{file: string, line: int, bytes: array{0: int, 1: int}, cursorByte: int, slice: string}> */
    private array $recordedSites = [];
    /** @var list<string> */
    private array $observedSnapshots = [];

    public function __construct()
    {
        $envRoot = getenv('SYMANTICS_REPO_ROOT');
        $this->repoRoot = is_string($envRoot) && trim($envRoot) !== ''
            ? rtrim(trim($envRoot), '/')
            : dirname(__DIR__, 2);

        $this->workspaces = new WorkspaceManager();
        $this->artifacts = new ArtifactRepositoryBuilder($this->repoRoot);
        $this->appProbe = new SymfonyAppProbe($this->workspaces);
        $this->cli = new CliDriver($this->repoRoot);
        $this->siteLocator = new SourceSiteLocator();
        $this->schemaValidator = new ContractSchemaValidator($this->repoRoot);
        $this->receipt = new ReceiptRecorder($this->repoRoot);
    }

    #[BeforeScenario]
    public function beforeScenario(BeforeScenarioScope $scope): void
    {
        $tags = array_merge($scope->getFeature()->getTags(), $scope->getScenario()->getTags());

        $envScenario = getenv('SYMANTICS_SCENARIO');
        $scenarioId = is_string($envScenario) && trim($envScenario) !== '' ? trim($envScenario) : '';
        if ($scenarioId === '') {
            foreach ($tags as $tag) {
                if (preg_match('/^SYM-\d{2}$/', $tag) === 1) {
                    $scenarioId = $tag;
                    break;
                }
            }
        }
        $this->scenarioId = $scenarioId !== '' ? $scenarioId : 'UNKNOWN';

        $envDriver = getenv('SYMANTICS_DRIVER');
        $driver = is_string($envDriver) && trim($envDriver) !== '' ? trim($envDriver) : '';
        if ($driver === '') {
            foreach ($tags as $tag) {
                if (preg_match('/^SYM-\d{2}$/', $tag) !== 1) {
                    $driver = $tag;
                    break;
                }
            }
        }
        $this->driver = $driver !== '' ? $driver : 'unknown';

        $this->workspaceDir = null;
        $this->prodCheckoutDir = null;
        $this->symanticsRepoDir = null;
        $this->fixturePkgRepoDir = null;
        $this->baseline = [];
        $this->lastDiscover = null;
        $this->lastResolve = null;
        $this->namedResolves = [];
        $this->recordedSites = [];
        $this->observedSnapshots = [];

        $this->receipt->start($this->scenarioId, $this->driver);
    }

    #[AfterStep]
    public function afterStep(AfterStepScope $scope): void
    {
        $step = $scope->getStep();
        $this->receipt->recordStep(trim($step->getKeyword()) . ' ' . trim($step->getText()));

        $result = $scope->getTestResult();
        if ($result instanceof ExceptionResult && $result->hasException()) {
            $exception = $result->getException();
            if ($exception !== null) {
                $this->receipt->recordFailure($exception);
            }
        }
    }

    #[AfterScenario]
    public function afterScenario(AfterScenarioScope $scope): void
    {
        try {
            $this->receipt->flush($scope->getTestResult()->isPassed());
        } finally {
            $this->workspaces->cleanup();
        }
    }

    // -------------------------------------------------------------------------
    // SYM-01: Flex registers a usable development bundle and removal is clean
    // -------------------------------------------------------------------------

    #[Given('a working locked Symfony 8.2 skeleton with Flex and no Twig')]
    public function givenWorkingLockedSymfonySkeletonWithoutTwig(): void
    {
        $ws = $this->workspaces->createSkeletonCopy();
        $this->workspaceDir = $ws;

        if (!is_file($ws . '/composer.lock') || !is_file($ws . '/symfony.lock')) {
            throw new RuntimeException('Symfony skeleton is missing composer.lock or symfony.lock');
        }
        if (is_dir($ws . '/vendor/twig') || is_dir($ws . '/vendor/symfony/twig-bundle')) {
            throw new RuntimeException('Symfony skeleton must not have Twig installed');
        }

        // Positive control: verify baseline HTTP 200 BEFORE installing Symantics.
        $devHome = $this->appProbe->requestHome($ws, 'dev', true);
        if ($devHome['status'] !== 200 || $devHome['content'] !== 'skeleton-ok') {
            $this->receipt->recordPositiveControl('baseline_skeleton_http_200', false, $devHome);
            throw new AssertionFailure(
                'SYM-01.positive_control_baseline_http',
                ['status' => 200, 'content' => 'skeleton-ok'],
                $devHome,
                'Baseline Symfony 8.2 skeleton failed to serve HTTP 200 "skeleton-ok" before installing Symantics',
            );
        }

        $prodHome = $this->appProbe->requestHome($ws, 'prod', false);
        if ($prodHome['status'] !== 200 || $prodHome['content'] !== 'skeleton-ok') {
            $this->receipt->recordPositiveControl('baseline_skeleton_http_200', false, $prodHome);
            throw new AssertionFailure(
                'SYM-01.positive_control_baseline_prod_http',
                ['status' => 200, 'content' => 'skeleton-ok'],
                $prodHome,
                'Baseline Symfony 8.2 skeleton failed in prod environment before installing Symantics',
            );
        }

        $this->receipt->recordPositiveControl('baseline_skeleton_http_200', true, [
            'dev_status' => $devHome['status'],
            'prod_status' => $prodHome['status'],
            'content' => $devHome['content'],
        ]);
    }

    #[Given('I have recorded its bundles, project settings, agent instructions and working response')]
    public function givenRecordedSkeletonBaseline(): void
    {
        $ws = $this->requireWorkspace();
        $bundlesFile = $ws . '/config/bundles.php';
        /** @var array<string, array<string, bool>> $bundles */
        $bundles = require $bundlesFile;

        $this->baseline = [
            'bundles' => $bundles,
            'bundles_sha256' => $this->workspaces->sha256File($bundlesFile),
            'agents_sha256' => $this->workspaces->sha256File($ws . '/AGENTS.md'),
            'editorconfig_sha256' => $this->workspaces->sha256File($ws . '/.editorconfig'),
            'has_symantics_config' => is_file($ws . '/.symantics.json'),
            'home_status' => 200,
            'home_content' => 'skeleton-ok',
        ];
    }

    #[When('I require only the Symantics bundle as a development dependency from packaged artifacts')]
    public function whenRequireOnlySymanticsBundleAsDev(): void
    {
        $ws = $this->requireWorkspace();
        $repoDir = $this->ensureSymanticsArtifactsRepo();

        $this->workspaces->runComposer($ws, [
            'config',
            'repositories.symantics',
            'composer',
            'file://' . $repoDir,
        ]);
        $this->workspaces->runComposer($ws, [
            'require',
            '--dev',
            'minspec/symantics-bundle:^0.1',
            '--no-interaction',
            '--no-progress',
            '--prefer-dist',
        ]);

        $this->artifacts->assertNoSymlinks($ws . '/vendor/minspec', 'SYM-01.no_symlinks_in_artifacts');
    }

    #[Then('discovery works with defaults and the bundle is active in dev and test only')]
    public function thenDiscoveryWorksAndBundleActiveInDevAndTestOnly(): void
    {
        $ws = $this->requireWorkspace();

        // 1. Check config/bundles.php registers MinspecSymanticsBundle for dev and test ONLY.
        /** @var array<string, array<string, bool>> $bundles */
        $bundles = require $ws . '/config/bundles.php';
        $registration = $bundles[self::BUNDLE_FQCN] ?? null;
        $expectedRegistration = ['dev' => true, 'test' => true];

        if (!is_array($registration)
            || ($registration['dev'] ?? false) !== true
            || ($registration['test'] ?? false) !== true
            || ($registration['all'] ?? false) === true
            || ($registration['prod'] ?? false) === true
            || count($registration) !== 2
        ) {
            throw new AssertionFailure(
                'SYM-01.bundles_dev_test_only',
                $expectedRegistration,
                $registration,
                'MinspecSymanticsBundle must be registered in config/bundles.php for dev and test ONLY',
            );
        }

        // 2. Verify kernel boots in dev and test WITH bundle, and in prod WITHOUT bundle.
        $devProbe = $this->appProbe->requestHome($ws, 'dev', true);
        if ($devProbe['status'] !== 200 || $devProbe['content'] !== 'skeleton-ok' || !in_array(self::BUNDLE_FQCN, $devProbe['bundles'], true)) {
            throw new AssertionFailure(
                'SYM-01.kernel_boot_dev',
                ['status' => 200, 'content' => 'skeleton-ok', 'bundle_active' => true],
                $devProbe,
                'Kernel in dev environment must serve baseline response with MinspecSymanticsBundle active',
            );
        }

        $testProbe = $this->appProbe->requestHome($ws, 'test', true);
        if ($testProbe['status'] !== 200 || $testProbe['content'] !== 'skeleton-ok' || !in_array(self::BUNDLE_FQCN, $testProbe['bundles'], true)) {
            throw new AssertionFailure(
                'SYM-01.kernel_boot_test',
                ['status' => 200, 'content' => 'skeleton-ok', 'bundle_active' => true],
                $testProbe,
                'Kernel in test environment must serve baseline response with MinspecSymanticsBundle active',
            );
        }

        $prodProbe = $this->appProbe->requestHome($ws, 'prod', false);
        if ($prodProbe['status'] !== 200 || $prodProbe['content'] !== 'skeleton-ok' || in_array(self::BUNDLE_FQCN, $prodProbe['bundles'], true)) {
            throw new AssertionFailure(
                'SYM-01.kernel_boot_prod_isolated',
                ['status' => 200, 'content' => 'skeleton-ok', 'bundle_active' => false],
                $prodProbe,
                'Kernel in prod environment must serve baseline response WITHOUT MinspecSymanticsBundle',
            );
        }

        // 3. Execute installed vendor/bin/symantics discover --project-root=. --format=json.
        $discoverCall = $this->cli->discover($ws);
        if ($discoverCall['exitCode'] !== 0) {
            $this->receipt->recordPositiveControl('cli_discover_transport', false, $discoverCall);
            throw new AssertionFailure(
                'SYM-01.discover_exit_code',
                0,
                $discoverCall['exitCode'],
                'vendor/bin/symantics discover must exit 0',
            );
        }

        $this->schemaValidator->assertDiscoverEnvelope($discoverCall['json'], 'SYM-01.discover_envelope_schema');
        $this->receipt->recordPositiveControl('cli_discover_transport', true, [
            'exitCode' => $discoverCall['exitCode'],
            'operation' => $discoverCall['json']['operation'],
            'snapshot' => $discoverCall['json']['snapshot'],
        ]);
        $this->lastDiscover = $discoverCall['json'];

        /** @var array<string, mixed> $config */
        $config = $discoverCall['json']['config'];
        $sources = is_array($config['sources'] ?? null) ? $config['sources'] : [];
        if (!in_array('src', $sources, true)) {
            throw new AssertionFailure(
                'SYM-01.discover_default_sources',
                ['sources_contains' => 'src'],
                ['sources' => $sources],
                'Default discovery must include "src" in effective config.sources',
            );
        }

        /** @var array<string, mixed> $providers */
        $providers = $discoverCall['json']['providers'];
        $phpAttrAvail = is_array($providers['php_attributes'] ?? null) ? ($providers['php_attributes']['available'] ?? null) : null;
        $routesAvail = is_array($providers['symfony_routes'] ?? null) ? ($providers['symfony_routes']['available'] ?? null) : null;

        if ($phpAttrAvail !== true || $routesAvail !== true) {
            throw new AssertionFailure(
                'SYM-01.discover_php_providers_available',
                ['php_attributes.available' => true, 'symfony_routes.available' => true],
                $providers,
                'Discovery must report php_attributes and symfony_routes providers available with defaults',
            );
        }
    }

    #[Then('source analysis reports Twig unavailable without preventing PHP queries')]
    public function thenSourceAnalysisReportsTwigUnavailableWithoutPreventingPhpQueries(): void
    {
        $ws = $this->requireWorkspace();
        if ($this->lastDiscover === null) {
            throw new RuntimeException('Missing discover result before checking Twig provider status');
        }

        /** @var array<string, mixed> $providers */
        $providers = $this->lastDiscover['providers'];
        $twigProvider = is_array($providers['twig'] ?? null) ? $providers['twig'] : null;

        if ($twigProvider === null
            || ($twigProvider['available'] ?? null) !== false
            || !is_string($twigProvider['reason'] ?? null)
            || trim($twigProvider['reason']) === ''
        ) {
            throw new AssertionFailure(
                'SYM-01.twig_provider_unavailable_reported',
                ['twig' => ['available' => false, 'reason' => 'non-empty string']],
                $twigProvider,
                'Discovery must explicitly report providers.twig.available === false with a reason when Twig is absent',
            );
        }

        $snapshot = (string) $this->lastDiscover['snapshot'];
        $resolveCall = $this->cli->resolveByKey($ws, 'symfony.route', 'app_home', $snapshot);
        if ($resolveCall['exitCode'] !== 0) {
            throw new AssertionFailure(
                'SYM-01.php_query_exit_code',
                0,
                $resolveCall['exitCode'],
                'PHP route query must succeed even when Twig is unavailable',
            );
        }
        $this->schemaValidator->assertResolveEnvelope($resolveCall['json'], 'SYM-01.php_query_schema');

        /** @var array<string, mixed> $result */
        $result = $resolveCall['json']['result'];
        if (($result['state'] ?? null) !== 'resolved' || count($result['definitions'] ?? []) !== 1) {
            throw new AssertionFailure(
                'SYM-01.php_query_without_twig',
                ['state' => 'resolved', 'definitions_count' => 1, 'file' => 'src/Controller/HomeController.php'],
                ['state' => $result['state'] ?? null, 'definitions' => $result['definitions'] ?? [], 'gaps' => $result['gaps'] ?? []],
                'Resolving PHP route app_home must succeed without Twig installed',
            );
        }
        if (($result['definitions'][0]['file'] ?? null) !== 'src/Controller/HomeController.php') {
            throw new AssertionFailure(
                'SYM-01.php_query_home_controller_site',
                'src/Controller/HomeController.php',
                $result['definitions'][0]['file'] ?? null,
                'app_home definition must point to src/Controller/HomeController.php',
            );
        }
    }

    #[Then('agent instructions, editor settings and trust grants are unchanged')]
    public function thenAgentInstructionsEditorSettingsAndTrustUnchanged(): void
    {
        $ws = $this->requireWorkspace();

        $currentAgentsHash = $this->workspaces->sha256File($ws . '/AGENTS.md');
        if ($currentAgentsHash !== $this->baseline['agents_sha256']) {
            throw new AssertionFailure(
                'SYM-01.agents_md_unchanged',
                $this->baseline['agents_sha256'],
                $currentAgentsHash,
                'Installing Symantics must not modify AGENTS.md',
            );
        }

        $currentEditorHash = $this->workspaces->sha256File($ws . '/.editorconfig');
        if ($currentEditorHash !== $this->baseline['editorconfig_sha256']) {
            throw new AssertionFailure(
                'SYM-01.editorconfig_unchanged',
                $this->baseline['editorconfig_sha256'],
                $currentEditorHash,
                'Installing Symantics must not modify .editorconfig',
            );
        }

        $hasWorkspaceConfigNow = is_file($ws . '/.symantics.json');
        if ($hasWorkspaceConfigNow !== $this->baseline['has_symantics_config']) {
            throw new AssertionFailure(
                'SYM-01.workspace_config_not_created',
                $this->baseline['has_symantics_config'],
                $hasWorkspaceConfigNow,
                'Installing Symantics must not silently create .symantics.json',
            );
        }

        $trustGrant = $this->lastDiscover['config']['trust']['project_code_execution'] ?? null;
        if ($trustGrant !== 'denied') {
            throw new AssertionFailure(
                'SYM-01.trust_grant_denied_by_default',
                'denied',
                $trustGrant,
                'Project code execution trust grant must remain denied by default',
            );
        }
    }

    #[When('I remove the development bundle')]
    public function whenRemoveDevelopmentBundle(): void
    {
        $ws = $this->requireWorkspace();
        $this->workspaces->runComposer($ws, [
            'remove',
            '--dev',
            'minspec/symantics-bundle',
            '--no-interaction',
            '--no-progress',
        ]);
    }

    #[Then('the original request works without orphaned registration or configuration')]
    public function thenOriginalRequestWorksWithoutOrphanedRegistrationOrConfig(): void
    {
        $ws = $this->requireWorkspace();

        /** @var array<string, array<string, bool>> $bundles */
        $bundles = require $ws . '/config/bundles.php';
        if (array_key_exists(self::BUNDLE_FQCN, $bundles)) {
            throw new AssertionFailure(
                'SYM-01.bundle_registration_removed',
                'MinspecSymanticsBundle absent from config/bundles.php',
                $bundles,
                'MinspecSymanticsBundle registration remained orphaned in config/bundles.php after removal',
            );
        }

        $orphanedConfigs = array_merge(
            glob($ws . '/config/packages/*symantics*') ?: [],
            glob($ws . '/config/packages/*/*symantics*') ?: [],
            glob($ws . '/config/routes/*symantics*') ?: [],
        );
        if ($orphanedConfigs !== []) {
            throw new AssertionFailure(
                'SYM-01.no_orphaned_config_files',
                [],
                $orphanedConfigs,
                'Orphaned Symantics config files remained after removal',
            );
        }

        foreach (['vendor/minspec/symantics-bundle', 'vendor/minspec/symantics-analysis', 'vendor/bin/symantics'] as $rel) {
            if (file_exists($ws . '/' . $rel)) {
                throw new AssertionFailure(
                    'SYM-01.vendor_artifacts_removed',
                    'absent: ' . $rel,
                    'present: ' . $rel,
                    'Symantics dev artifacts remained in vendor/ after removal',
                );
            }
        }

        foreach ([['dev', true], ['test', true], ['prod', false]] as [$env, $debug]) {
            $probe = $this->appProbe->requestHome($ws, $env, $debug);
            if ($probe['status'] !== 200 || $probe['content'] !== 'skeleton-ok') {
                throw new AssertionFailure(
                    'SYM-01.post_removal_baseline_http_' . $env,
                    ['status' => 200, 'content' => 'skeleton-ok'],
                    $probe,
                    sprintf('Baseline HTTP request failed in %s after removing Symantics bundle', $env),
                );
            }
        }
    }

    // -------------------------------------------------------------------------
    // SYM-02: A production consumer can still instantiate the two markers
    // -------------------------------------------------------------------------

    #[Given('an application that directly requires the attributes package for a public vocabulary')]
    public function givenAppDirectlyRequiresAttributesForPublicVocabulary(): void
    {
        $ws = $this->workspaces->createSkeletonCopy();
        $this->workspaceDir = $ws;
        $repoDir = $this->ensureSymanticsArtifactsRepo();

        $this->workspaces->runComposer($ws, [
            'config',
            'repositories.symantics',
            'composer',
            'file://' . $repoDir,
        ]);
        $this->workspaces->runComposer($ws, [
            'require',
            'minspec/symantics-attributes:^0.1',
            '--no-interaction',
            '--no-progress',
            '--prefer-dist',
        ]);

        mkdir($ws . '/src/Vocabulary', 0775, true);
        file_put_contents($ws . '/src/Vocabulary/WidgetReference.php', <<<'PHP'
<?php

declare(strict_types=1);

namespace App\Vocabulary;

use Attribute;
use Minspec\Symantics\Attribute\Defines;
use Minspec\Symantics\Attribute\References;

#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD)]
final class WidgetReference
{
    public function __construct(
        #[Defines('acme.widget')]
        public readonly string $definedWidget,
        #[References('acme.widget')]
        public readonly string $referencedWidget,
    ) {
    }
}
PHP . "\n");

        $devHome = $this->appProbe->requestHome($ws, 'dev', true);
        if ($devHome['status'] !== 200 || $devHome['content'] !== 'skeleton-ok') {
            $this->receipt->recordPositiveControl('dev_baseline_http_200', false, $devHome);
            throw new AssertionFailure(
                'SYM-02.positive_control_dev_http',
                ['status' => 200, 'content' => 'skeleton-ok'],
                $devHome,
                'Consumer app failed baseline HTTP 200 before dev bundle install',
            );
        }
        $this->receipt->recordPositiveControl('dev_baseline_http_200', true, ['status' => $devHome['status']]);
    }

    #[Given('the application has installed the Symantics development bundle')]
    public function givenAppHasInstalledSymanticsDevBundle(): void
    {
        $ws = $this->requireWorkspace();
        $this->workspaces->runComposer($ws, [
            'require',
            '--dev',
            'minspec/symantics-bundle:^0.1',
            '--no-interaction',
            '--no-progress',
            '--prefer-dist',
        ]);

        $this->artifacts->assertNoSymlinks($ws . '/vendor/minspec', 'SYM-02.dev_no_symlinks');
        $this->cli->assertInstalledBinary($ws);
    }

    #[When('I install its resulting lockfiles and project configuration in a clean production checkout without dev dependencies')]
    public function whenInstallLockfilesInCleanProductionCheckout(): void
    {
        $srcWs = $this->requireWorkspace();
        $prodDir = $this->workspaces->createTempDir('symantics-prod-');
        $this->prodCheckoutDir = $prodDir;

        foreach (['composer.json', 'composer.lock', 'symfony.lock', '.env'] as $file) {
            if (is_file($srcWs . '/' . $file)) {
                copy($srcWs . '/' . $file, $prodDir . '/' . $file);
            }
        }
        foreach (['bin', 'config', 'src', 'public'] as $dir) {
            if (is_dir($srcWs . '/' . $dir)) {
                $this->workspaces->copyTree($srcWs . '/' . $dir, $prodDir . '/' . $dir);
            }
        }

        $this->workspaces->runComposer($prodDir, [
            'install',
            '--no-dev',
            '--no-interaction',
            '--no-progress',
            '--prefer-dist',
        ]);
    }

    #[Then('the application boots and serves the baseline request')]
    public function thenProdAppBootsAndServesBaselineRequest(): void
    {
        $prodDir = $this->requireProdCheckout();
        $prodHome = $this->appProbe->requestHome($prodDir, 'prod', false);

        if ($prodHome['status'] !== 200 || $prodHome['content'] !== 'skeleton-ok') {
            $this->receipt->recordPositiveControl('prod_baseline_http_200', false, $prodHome);
            throw new AssertionFailure(
                'SYM-02.prod_baseline_http_200',
                ['status' => 200, 'content' => 'skeleton-ok'],
                $prodHome,
                'Clean production checkout failed to boot and serve HTTP 200 "skeleton-ok"',
            );
        }
        if (in_array(self::BUNDLE_FQCN, $prodHome['bundles'], true)) {
            throw new AssertionFailure(
                'SYM-02.prod_bundle_inactive',
                'MinspecSymanticsBundle not loaded in prod',
                $prodHome['bundles'],
                'MinspecSymanticsBundle must not be loaded in production checkout',
            );
        }

        $this->receipt->recordPositiveControl('prod_baseline_http_200', true, [
            'status' => $prodHome['status'],
            'content' => $prodHome['content'],
        ]);
    }

    #[Then('reflection can instantiate both markers on the vocabulary parameters')]
    public function thenReflectionCanInstantiateBothMarkers(): void
    {
        $prodDir = $this->requireProdCheckout();
        $report = $this->appProbe->inspectVocabularyMarkers($prodDir, 'App\\Vocabulary\\WidgetReference');

        $definesOk = $report['defines']['found'] === true
            && $report['defines']['instantiated'] === true
            && $report['defines']['domain'] === 'acme.widget';
        $referencesOk = $report['references']['found'] === true
            && $report['references']['instantiated'] === true
            && $report['references']['domain'] === 'acme.widget';

        if (!$definesOk || !$referencesOk) {
            throw new AssertionFailure(
                'SYM-02.markers_reflection_instantiation',
                [
                    'defines' => ['found' => true, 'instantiated' => true, 'domain' => 'acme.widget'],
                    'references' => ['found' => true, 'instantiated' => true, 'domain' => 'acme.widget'],
                ],
                $report,
                'Production PHP reflection must instantiate both Defines and References markers and read $domain',
            );
        }
    }

    #[Then('the analyzer, development bundle and their executable are absent')]
    public function thenAnalyzerBundleAndExecutableAreAbsent(): void
    {
        $prodDir = $this->requireProdCheckout();

        $prohibited = [
            'vendor/minspec/symantics-analysis',
            'vendor/minspec/symantics-bundle',
            'vendor/bin/symantics',
        ];
        $present = [];
        foreach ($prohibited as $rel) {
            if (file_exists($prodDir . '/' . $rel) || is_link($prodDir . '/' . $rel)) {
                $present[] = $rel;
            }
        }
        if ($present !== []) {
            throw new AssertionFailure(
                'SYM-02.dev_packages_absent_in_prod',
                [],
                $present,
                'Production checkout must not contain analyzer, development bundle, or symantics executable',
            );
        }

        if (!is_dir($prodDir . '/vendor/minspec/symantics-attributes')) {
            throw new AssertionFailure(
                'SYM-02.attributes_package_present_in_prod',
                'vendor/minspec/symantics-attributes present',
                'absent',
                'Production checkout must retain minspec/symantics-attributes',
            );
        }

        $this->artifacts->assertNoSymlinks($prodDir . '/vendor/minspec', 'SYM-02.prod_no_symlinks');
    }

    // -------------------------------------------------------------------------
    // SYM-03: A new vocabulary binds a named argument in an unknown domain
    // -------------------------------------------------------------------------

    #[Given('an installed fixture package declares "demo.panel" and "demo.icon" with a shared value "checkout"')]
    public function givenInstalledFixturePackageDeclaresPanelAndIcon(): void
    {
        $symanticsRepo = $this->ensureSymanticsArtifactsRepo();
        $fixturePkgRepo = $this->ensureDemoVocabPackageRepo();

        $fixtureDir = $this->repoRoot . '/tests/fixtures/sym03-vocabulary';
        $ws = $this->workspaces->createFixtureConsumer($fixtureDir, $symanticsRepo, $fixturePkgRepo);
        $this->workspaceDir = $ws;

        $this->artifacts->assertNoSymlinks($ws . '/vendor/minspec', 'SYM-03.no_symlinks_minspec');
        $this->artifacts->assertNoSymlinks($ws . '/vendor/fixture', 'SYM-03.no_symlinks_fixture');
        $this->cli->assertInstalledBinary($ws);

        // Independently record exact expected sites from raw fixture file bytes.
        $this->recordedSites['checkout_panel'] = $this->siteLocator->locateLiteral(
            $ws,
            'src/Panel/CheckoutPanel.php',
            "'checkout'",
            "#[AsPanel('checkout')]",
        );
        $this->recordedSites['checkout_icon'] = $this->siteLocator->locateLiteral(
            $ws,
            'src/Icon/CheckoutIcon.php',
            "'checkout'",
            "#[AsIcon('checkout')]",
        );

        // Positive control: installed CLI discover transport works and returns valid envelope.
        $discoverCall = $this->cli->discover($ws);
        if ($discoverCall['exitCode'] !== 0) {
            $this->receipt->recordPositiveControl('cli_discover_transport', false, $discoverCall);
            throw new AssertionFailure('SYM-03.positive_control_discover', 0, $discoverCall['exitCode'], 'CLI discover transport failed');
        }
        $this->schemaValidator->assertDiscoverEnvelope($discoverCall['json'], 'SYM-03.discover_envelope_schema');
        $this->lastDiscover = $discoverCall['json'];
        $this->receipt->recordPositiveControl('cli_discover_transport', true, [
            'exitCode' => $discoverCall['exitCode'],
            'snapshot' => $discoverCall['json']['snapshot'],
        ]);
    }

    #[Given('Opens references a panel and a route through two marked constructor parameters')]
    public function givenOpensReferencesPanelAndRoute(): void
    {
        $ws = $this->requireWorkspace();
        $opensFile = $ws . '/vendor/fixture/demo-vocab/src/Opens.php';
        $content = is_file($opensFile) ? (string) file_get_contents($opensFile) : '';

        if (!str_contains($content, "#[References('demo.panel')]") || !str_contains($content, "#[References('symfony.route')]")) {
            throw new RuntimeException('Installed fixture/demo-vocab Opens.php does not declare both marked constructor parameters');
        }
    }

    #[Given('the application uses an import alias for Opens and reverses the named arguments')]
    public function givenAppUsesImportAliasAndReversedNamedArgs(): void
    {
        $ws = $this->requireWorkspace();
        $controllerFile = $ws . '/src/Controller/ShopController.php';
        $content = (string) file_get_contents($controllerFile);

        if (!str_contains($content, 'use Fixture\\Vocab\\Opens as Screen;')
            || !str_contains($content, "#[Screen(route: 'web_shop_show', panel: 'checkout')]")
        ) {
            throw new RuntimeException('ShopController fixture does not use import alias and reversed named arguments');
        }

        $this->recordedSites['panel_reference'] = $this->siteLocator->locateLiteral(
            $ws,
            'src/Controller/ShopController.php',
            "'checkout'",
            "panel: 'checkout'",
        );
    }

    #[When('I ask for the declaration at the panel argument through the selected public driver')]
    public function whenAskForDeclarationAtPanelArgumentThroughSelectedDriver(): void
    {
        if ($this->driver !== 'cli') {
            throw new RuntimeException(sprintf('Driver "%s" is not wired in this slice (expected "cli").', $this->driver));
        }

        $ws = $this->requireWorkspace();
        $site = $this->recordedSites['panel_reference'];
        $snapshot = is_array($this->lastDiscover) ? (string) $this->lastDiscover['snapshot'] : null;

        $call = $this->cli->resolveBySite($ws, $site['file'], $site['line'], $site['cursorByte'], $snapshot);
        if ($call['exitCode'] !== 0) {
            throw new AssertionFailure(
                'SYM-03.resolve_exit_code',
                0,
                ['exitCode' => $call['exitCode'], 'json' => $call['json'], 'stderr' => $call['stderr']],
                'CLI resolve at panel argument site returned non-zero exit code',
            );
        }

        $this->schemaValidator->assertResolveEnvelope($call['json'], 'SYM-03.resolve_contract_schema');
        $this->lastResolve = $call['json'];
    }

    #[Then('the unique target is CheckoutPanel at the independently recorded source site')]
    public function thenUniqueTargetIsCheckoutPanelAtRecordedSite(): void
    {
        if ($this->lastResolve === null) {
            throw new RuntimeException('Missing resolve response for SYM-03');
        }

        /** @var array<string, mixed> $result */
        $result = $this->lastResolve['result'];
        $expectedPanel = $this->recordedSites['checkout_panel'];

        if (($result['state'] ?? null) !== 'resolved'
            || ($result['key']['domain'] ?? null) !== 'demo.panel'
            || ($result['key']['value'] ?? null) !== 'checkout'
            || count($result['definitions'] ?? []) !== 1
        ) {
            throw new AssertionFailure(
                'SYM-03.panel_target_resolved',
                [
                    'key' => ['domain' => 'demo.panel', 'value' => 'checkout'],
                    'state' => 'resolved',
                    'definitions_count' => 1,
                    'site' => ['file' => $expectedPanel['file'], 'line' => $expectedPanel['line'], 'bytes' => $expectedPanel['bytes']],
                ],
                [
                    'key' => $result['key'] ?? null,
                    'state' => $result['state'] ?? null,
                    'gaps' => $result['gaps'] ?? null,
                    'definitions' => $result['definitions'] ?? null,
                ],
                'Resolving panel argument must yield unique resolved target CheckoutPanel in domain demo.panel',
            );
        }

        /** @var array<string, mixed> $def */
        $def = $result['definitions'][0];
        if ($def['file'] !== $expectedPanel['file']
            || $def['line'] !== $expectedPanel['line']
            || $def['bytes'] !== $expectedPanel['bytes']
            || !str_contains((string) $def['owner'], 'CheckoutPanel')
        ) {
            throw new AssertionFailure(
                'SYM-03.panel_target_exact_site',
                [
                    'owner_contains' => 'CheckoutPanel',
                    'file' => $expectedPanel['file'],
                    'line' => $expectedPanel['line'],
                    'bytes' => $expectedPanel['bytes'],
                ],
                $def,
                'Resolved definition site did not match independently recorded CheckoutPanel file/line/bytes',
            );
        }
    }

    #[Then('the icon declaration has no use at that site')]
    public function thenIconDeclarationHasNoUseAtThatSite(): void
    {
        $ws = $this->requireWorkspace();
        $snapshot = is_array($this->lastDiscover) ? (string) $this->lastDiscover['snapshot'] : null;

        $iconCall = $this->cli->resolveByKey($ws, 'demo.icon', 'checkout', $snapshot);
        if ($iconCall['exitCode'] !== 0) {
            throw new AssertionFailure('SYM-03.icon_resolve_exit_code', 0, $iconCall['exitCode'], 'Resolving demo.icon/checkout failed');
        }
        $this->schemaValidator->assertResolveEnvelope($iconCall['json'], 'SYM-03.icon_contract_schema');

        /** @var array<string, mixed> $result */
        $result = $iconCall['json']['result'];
        $expectedIcon = $this->recordedSites['checkout_icon'];

        if (($result['state'] ?? null) !== 'resolved'
            || count($result['definitions'] ?? []) !== 1
            || ($result['definitions'][0]['file'] ?? null) !== $expectedIcon['file']
            || ($result['definitions'][0]['line'] ?? null) !== $expectedIcon['line']
            || ($result['definitions'][0]['bytes'] ?? null) !== $expectedIcon['bytes']
        ) {
            throw new AssertionFailure(
                'SYM-03.icon_definition_resolved',
                ['state' => 'resolved', 'file' => $expectedIcon['file'], 'line' => $expectedIcon['line'], 'bytes' => $expectedIcon['bytes']],
                $result,
                'demo.icon/checkout must resolve to CheckoutIcon at its independently recorded site',
            );
        }

        if (($result['references'] ?? null) !== []) {
            throw new AssertionFailure(
                'SYM-03.icon_has_zero_references',
                [],
                $result['references'] ?? null,
                'CheckoutIcon must have zero references at the panel argument site',
            );
        }
    }

    #[Then('introducing an unrelated vocabulary needs no modification to the analyzer')]
    public function thenUnrelatedVocabularyNeedsNoAnalyzerModification(): void
    {
        $ws = $this->requireWorkspace();
        $copyDir = $this->workspaces->createTempDir('symantics-sym03-billing-');
        $this->workspaces->copyTree($ws, $copyDir);

        mkdir($copyDir . '/src/Billing', 0775, true);
        file_put_contents($copyDir . '/src/Billing/AsZone.php', <<<'PHP'
<?php

declare(strict_types=1);

namespace Fixture\App\Billing;

use Attribute;
use Minspec\Symantics\Attribute\Defines;

#[Attribute(Attribute::TARGET_CLASS)]
final class AsZone
{
    public function __construct(
        #[Defines('billing.zone')]
        public readonly string $zone,
    ) {
    }
}
PHP . "\n");

        file_put_contents($copyDir . '/src/Billing/TargetsZone.php', <<<'PHP'
<?php

declare(strict_types=1);

namespace Fixture\App\Billing;

use Attribute;
use Minspec\Symantics\Attribute\References;

#[Attribute(Attribute::TARGET_METHOD)]
final class TargetsZone
{
    public function __construct(
        #[References('billing.zone')]
        public readonly string $zone,
    ) {
    }
}
PHP . "\n");

        file_put_contents($copyDir . '/src/Billing/InvoiceZone.php', <<<'PHP'
<?php

declare(strict_types=1);

namespace Fixture\App\Billing;

#[AsZone('invoice')]
final class InvoiceZone
{
}
PHP . "\n");

        file_put_contents($copyDir . '/src/Billing/InvoiceHandler.php', <<<'PHP'
<?php

declare(strict_types=1);

namespace Fixture\App\Billing;

final class InvoiceHandler
{
    #[TargetsZone(zone: 'invoice')]
    public function dispatch(): void
    {
    }
}
PHP . "\n");

        $expectedDefSite = $this->siteLocator->locateLiteral(
            $copyDir,
            'src/Billing/InvoiceZone.php',
            "'invoice'",
            "#[AsZone('invoice')]",
        );
        $refSite = $this->siteLocator->locateLiteral(
            $copyDir,
            'src/Billing/InvoiceHandler.php',
            "'invoice'",
            "zone: 'invoice'",
        );

        $discoverCall = $this->cli->discover($copyDir);
        $this->schemaValidator->assertDiscoverEnvelope($discoverCall['json'], 'SYM-03.billing_discover_schema');
        $snapshot = (string) $discoverCall['json']['snapshot'];

        $resolveCall = $this->cli->resolveBySite($copyDir, $refSite['file'], $refSite['line'], $refSite['cursorByte'], $snapshot);
        if ($resolveCall['exitCode'] !== 0) {
            throw new AssertionFailure('SYM-03.billing_resolve_exit_code', 0, $resolveCall['exitCode'], 'Resolve failed for newly added billing.zone vocabulary');
        }
        $this->schemaValidator->assertResolveEnvelope($resolveCall['json'], 'SYM-03.billing_resolve_schema');

        /** @var array<string, mixed> $result */
        $result = $resolveCall['json']['result'];
        if (($result['state'] ?? null) !== 'resolved'
            || ($result['key']['domain'] ?? null) !== 'billing.zone'
            || ($result['key']['value'] ?? null) !== 'invoice'
            || count($result['definitions'] ?? []) !== 1
            || ($result['definitions'][0]['file'] ?? null) !== $expectedDefSite['file']
            || ($result['definitions'][0]['line'] ?? null) !== $expectedDefSite['line']
            || ($result['definitions'][0]['bytes'] ?? null) !== $expectedDefSite['bytes']
        ) {
            throw new AssertionFailure(
                'SYM-03.unrelated_vocabulary_resolved',
                [
                    'key' => ['domain' => 'billing.zone', 'value' => 'invoice'],
                    'state' => 'resolved',
                    'site' => ['file' => $expectedDefSite['file'], 'line' => $expectedDefSite['line'], 'bytes' => $expectedDefSite['bytes']],
                ],
                $result,
                'Unrelated vocabulary billing.zone/invoice must resolve without modifying the analyzer',
            );
        }
    }

    // -------------------------------------------------------------------------
    // SYM-04: An incomplete scan cannot establish absence
    // -------------------------------------------------------------------------

    #[Given('/^a complete declared domain with a use of "Accordion:Item" and no definition$/')]
    public function givenCompleteDeclaredDomainWithUseAndNoDefinition(): void
    {
        $symanticsRepo = $this->ensureSymanticsArtifactsRepo();
        $fixtureDir = $this->repoRoot . '/tests/fixtures/sym04-completeness';
        $ws = $this->workspaces->createFixtureConsumer($fixtureDir, $symanticsRepo);
        $this->workspaceDir = $ws;

        $this->artifacts->assertNoSymlinks($ws . '/vendor/minspec', 'SYM-04.no_symlinks');
        $this->cli->assertInstalledBinary($ws);

        $this->recordedSites['accordion_ref'] = $this->siteLocator->locateLiteral(
            $ws,
            'src/Page/FaqPage.php',
            "'Accordion:Item'",
            "#[UsesComponent('Accordion:Item')]",
        );

        $discoverCall = $this->cli->discover($ws);
        if ($discoverCall['exitCode'] !== 0) {
            $this->receipt->recordPositiveControl('cli_discover_transport', false, $discoverCall);
            throw new AssertionFailure('SYM-04.positive_control_discover', 0, $discoverCall['exitCode'], 'CLI discover transport failed');
        }
        $this->schemaValidator->assertDiscoverEnvelope($discoverCall['json'], 'SYM-04.discover_envelope_schema');
        $this->lastDiscover = $discoverCall['json'];
        $this->observedSnapshots[] = (string) $discoverCall['json']['snapshot'];
        $this->receipt->recordPositiveControl('cli_discover_transport', true, [
            'exitCode' => $discoverCall['exitCode'],
            'snapshot' => $discoverCall['json']['snapshot'],
        ]);
    }

    #[When('I resolve the exact key')]
    public function whenResolveExactKey(): void
    {
        $ws = $this->requireWorkspace();
        $snapshot = is_array($this->lastDiscover) ? (string) $this->lastDiscover['snapshot'] : null;

        $call = $this->cli->resolveByKey($ws, 'ui.component', 'Accordion:Item', $snapshot);
        if ($call['exitCode'] !== 0) {
            throw new AssertionFailure('SYM-04.resolve_phase1_exit', 0, $call['exitCode'], 'Resolve failed on complete scan');
        }
        $this->schemaValidator->assertResolveEnvelope($call['json'], 'SYM-04.phase1_contract_schema');
        $this->lastResolve = $call['json'];
    }

    #[Then('I see "missing" with the use preserved')]
    public function thenSeeMissingWithUsePreserved(): void
    {
        if ($this->lastResolve === null) {
            throw new RuntimeException('Missing resolve response for SYM-04 phase 1');
        }

        /** @var array<string, mixed> $result */
        $result = $this->lastResolve['result'];
        $expectedRef = $this->recordedSites['accordion_ref'];

        if (($result['state'] ?? null) !== 'missing'
            || ($result['gaps']['definitions'] ?? null) !== []
            || ($result['definitions'] ?? null) !== []
        ) {
            throw new AssertionFailure(
                'SYM-04.complete_missing_state',
                ['state' => 'missing', 'gaps.definitions' => [], 'definitions' => []],
                [
                    'state' => $result['state'] ?? null,
                    'gaps' => $result['gaps'] ?? null,
                    'definitions' => $result['definitions'] ?? null,
                    'references' => $result['references'] ?? null,
                ],
                'Complete scan with no definition for ui.component/Accordion:Item must report state "missing"',
            );
        }

        $refs = $result['references'] ?? [];
        if (count($refs) !== 1
            || ($refs[0]['file'] ?? null) !== $expectedRef['file']
            || ($refs[0]['line'] ?? null) !== $expectedRef['line']
            || ($refs[0]['bytes'] ?? null) !== $expectedRef['bytes']
        ) {
            throw new AssertionFailure(
                'SYM-04.missing_preserves_reference',
                ['count' => 1, 'file' => $expectedRef['file'], 'line' => $expectedRef['line'], 'bytes' => $expectedRef['bytes']],
                $refs,
                'State "missing" must preserve the observed reference site in src/Page/FaqPage.php',
            );
        }
    }

    #[When('a required source explicitly listed in the root manifest disappears and I refresh the analysis')]
    public function whenRequiredSourceDisappearsAndRefresh(): void
    {
        $ws = $this->requireWorkspace();
        $requiredFile = $ws . '/src/Components/AccordionItem.php';
        if (!is_file($requiredFile) || !unlink($requiredFile)) {
            throw new RuntimeException('Failed to delete required source file: ' . $requiredFile);
        }

        $discoverCall = $this->cli->discover($ws);
        if ($discoverCall['exitCode'] !== 0) {
            throw new AssertionFailure('SYM-04.discover_phase2_exit', 0, $discoverCall['exitCode'], 'Rediscover failed after deleting required source');
        }
        $this->schemaValidator->assertDiscoverEnvelope($discoverCall['json'], 'SYM-04.phase2_discover_schema');
        $this->lastDiscover = $discoverCall['json'];

        $snapshot2 = (string) $discoverCall['json']['snapshot'];
        if ($snapshot2 === ($this->observedSnapshots[0] ?? null)) {
            throw new AssertionFailure(
                'SYM-04.snapshot_changes_on_source_deletion',
                'distinct snapshot hash after required source deletion',
                $snapshot2,
                'Deleting a required source must change the workspace snapshot digest',
            );
        }
        $this->observedSnapshots[] = $snapshot2;

        $resolveCall = $this->cli->resolveByKey($ws, 'ui.component', 'Accordion:Item', $snapshot2);
        if ($resolveCall['exitCode'] !== 0) {
            throw new AssertionFailure('SYM-04.resolve_phase2_exit', 0, $resolveCall['exitCode'], 'Resolve failed after deleting required source');
        }
        $this->schemaValidator->assertResolveEnvelope($resolveCall['json'], 'SYM-04.phase2_contract_schema');
        $this->lastResolve = $resolveCall['json'];
    }

    #[Then('I see "unknown" with a definition gap')]
    public function thenSeeUnknownWithDefinitionGap(): void
    {
        if ($this->lastResolve === null) {
            throw new RuntimeException('Missing resolve response for SYM-04 phase 2');
        }

        /** @var array<string, mixed> $result */
        $result = $this->lastResolve['result'];
        $defGaps = is_array($result['gaps']['definitions'] ?? null) ? $result['gaps']['definitions'] : [];

        if (($result['state'] ?? null) !== 'unknown'
            || count($defGaps) < 1
            || !in_array('source.missing', $defGaps, true)
        ) {
            throw new AssertionFailure(
                'SYM-04.missing_source_unknown_gap',
                ['state' => 'unknown', 'gaps.definitions_contains' => 'source.missing'],
                ['state' => $result['state'] ?? null, 'gaps' => $result['gaps'] ?? null],
                'Deleting a manifest-listed required source must demote absence to "unknown" with a source.missing definition gap',
            );
        }

        if (count($result['references'] ?? []) !== 1) {
            throw new AssertionFailure(
                'SYM-04.unknown_preserves_reference',
                1,
                count($result['references'] ?? []),
                'Unknown state must retain observed reference site',
            );
        }
    }

    #[When('the source returns with the missing declaration')]
    public function whenSourceReturnsWithMissingDeclaration(): void
    {
        $ws = $this->requireWorkspace();
        $requiredFile = $ws . '/src/Components/AccordionItem.php';
        file_put_contents($requiredFile, <<<'PHP'
<?php

declare(strict_types=1);

namespace Fixture\Ui\Components;

use Fixture\Ui\Vocabulary\AsComponent;

#[AsComponent('Accordion:Item')]
final class AccordionItem
{
}
PHP . "\n");

        $this->recordedSites['accordion_def'] = $this->siteLocator->locateLiteral(
            $ws,
            'src/Components/AccordionItem.php',
            "'Accordion:Item'",
            "#[AsComponent('Accordion:Item')]",
        );

        $discoverCall = $this->cli->discover($ws);
        if ($discoverCall['exitCode'] !== 0) {
            throw new AssertionFailure('SYM-04.discover_phase3_exit', 0, $discoverCall['exitCode'], 'Rediscover failed after restoring required source');
        }
        $this->schemaValidator->assertDiscoverEnvelope($discoverCall['json'], 'SYM-04.phase3_discover_schema');
        $this->lastDiscover = $discoverCall['json'];

        $snapshot3 = (string) $discoverCall['json']['snapshot'];
        if (in_array($snapshot3, $this->observedSnapshots, true)) {
            throw new AssertionFailure(
                'SYM-04.snapshot_changes_on_source_restore',
                'fresh snapshot hash distinct from prior miss and gap snapshots',
                ['snapshot3' => $snapshot3, 'previous' => $this->observedSnapshots],
                'Restoring the required source with a new declaration must produce a fresh snapshot',
            );
        }
        $this->observedSnapshots[] = $snapshot3;

        $resolveCall = $this->cli->resolveByKey($ws, 'ui.component', 'Accordion:Item', $snapshot3);
        if ($resolveCall['exitCode'] !== 0) {
            throw new AssertionFailure('SYM-04.resolve_phase3_exit', 0, $resolveCall['exitCode'], 'Resolve failed after restoring required source');
        }
        $this->schemaValidator->assertResolveEnvelope($resolveCall['json'], 'SYM-04.phase3_contract_schema');
        $this->lastResolve = $resolveCall['json'];
    }

    #[Then('I see one resolved target on a fresh query without reusing the cached miss')]
    public function thenSeeOneResolvedTargetWithoutReusingCachedMiss(): void
    {
        if ($this->lastResolve === null) {
            throw new RuntimeException('Missing resolve response for SYM-04 phase 3');
        }

        /** @var array<string, mixed> $result */
        $result = $this->lastResolve['result'];
        $expectedDef = $this->recordedSites['accordion_def'];

        if (($result['state'] ?? null) !== 'resolved'
            || ($result['gaps']['definitions'] ?? null) !== []
            || count($result['definitions'] ?? []) !== 1
        ) {
            throw new AssertionFailure(
                'SYM-04.restored_source_resolved',
                ['state' => 'resolved', 'gaps.definitions' => [], 'definitions_count' => 1],
                $result,
                'Restoring the required source with #[AsComponent(\'Accordion:Item\')] must yield one resolved definition without reusing the cached miss',
            );
        }

        $def = $result['definitions'][0];
        if ($def['file'] !== $expectedDef['file']
            || $def['line'] !== $expectedDef['line']
            || $def['bytes'] !== $expectedDef['bytes']
        ) {
            throw new AssertionFailure(
                'SYM-04.restored_source_exact_site',
                ['file' => $expectedDef['file'], 'line' => $expectedDef['line'], 'bytes' => $expectedDef['bytes']],
                $def,
                'Resolved AccordionItem definition site did not match independently recorded location',
            );
        }
    }

    // -------------------------------------------------------------------------
    // SYM-05: Named routes have distinct sites and reference coverage
    // -------------------------------------------------------------------------

    #[Given('two names on one controller method under import prefix "web_" and class prefix "shop_"')]
    public function givenTwoNamesOnOneControllerMethodUnderPrefixes(): void
    {
        $symanticsRepo = $this->ensureSymanticsArtifactsRepo();
        $fixtureDir = $this->repoRoot . '/tests/fixtures/sym05-routes';
        $ws = $this->workspaces->createFixtureConsumer($fixtureDir, $symanticsRepo);
        $this->workspaceDir = $ws;

        $this->artifacts->assertNoSymlinks($ws . '/vendor/minspec', 'SYM-05.no_symlinks');
        $this->cli->assertInstalledBinary($ws);

        if (!is_dir($ws . '/vendor/twig/twig')) {
            throw new RuntimeException('SYM-05 fixture must have twig/twig installed');
        }

        $this->recordedSites['route_show_def'] = $this->siteLocator->locateLiteral(
            $ws,
            'src/Controller/ShopController.php',
            "'show'",
            "#[Route('/show', name: 'show')]",
        );
        $this->recordedSites['route_review_def'] = $this->siteLocator->locateLiteral(
            $ws,
            'src/Controller/ShopController.php',
            "'review'",
            "#[Route('/review', 'review')]",
        );

        $discoverCall = $this->cli->discover($ws);
        if ($discoverCall['exitCode'] !== 0) {
            $this->receipt->recordPositiveControl('cli_discover_transport', false, $discoverCall);
            throw new AssertionFailure('SYM-05.positive_control_discover', 0, $discoverCall['exitCode'], 'CLI discover transport failed');
        }
        $this->schemaValidator->assertDiscoverEnvelope($discoverCall['json'], 'SYM-05.discover_envelope_schema');
        $this->lastDiscover = $discoverCall['json'];
        $this->receipt->recordPositiveControl('cli_discover_transport', true, [
            'exitCode' => $discoverCall['exitCode'],
            'snapshot' => $discoverCall['json']['snapshot'],
        ]);
    }

    #[Given('the vocabulary, a redirect and Twig use "web_shop_show" literally')]
    public function givenVocabularyRedirectAndTwigUseWebShopShowLiterally(): void
    {
        $ws = $this->requireWorkspace();
        $this->recordedSites['route_show_ref_vocab'] = $this->siteLocator->locateLiteral(
            $ws,
            'src/Controller/ShopController.php',
            "'web_shop_show'",
            "#[Opens(route: 'web_shop_show')]",
        );
        $this->recordedSites['route_show_ref_redirect'] = $this->siteLocator->locateLiteral(
            $ws,
            'src/Controller/ShopController.php',
            "'web_shop_show'",
            "redirectToRoute('web_shop_show')",
        );
        $this->recordedSites['route_show_ref_twig'] = $this->siteLocator->locateLiteral(
            $ws,
            'templates/shop/show.html.twig',
            "'web_shop_show'",
            "path('web_shop_show')",
        );
    }

    #[Given('an additional Twig path uses a variable')]
    public function givenAdditionalTwigPathUsesVariable(): void
    {
        $ws = $this->requireWorkspace();
        $twig = (string) file_get_contents($ws . '/templates/shop/show.html.twig');
        if (!str_contains($twig, '{{ path(next) }}')) {
            throw new RuntimeException('SYM-05 Twig template must contain dynamic {{ path(next) }} call');
        }
    }

    #[When('I resolve "web_shop_show" and "web_shop_review"')]
    public function whenResolveWebShopShowAndReview(): void
    {
        $ws = $this->requireWorkspace();
        $snapshot = is_array($this->lastDiscover) ? (string) $this->lastDiscover['snapshot'] : null;

        foreach (['web_shop_show', 'web_shop_review'] as $routeName) {
            $call = $this->cli->resolveByKey($ws, 'symfony.route', $routeName, $snapshot);
            if ($call['exitCode'] !== 0) {
                throw new AssertionFailure(
                    'SYM-05.resolve_exit_' . $routeName,
                    0,
                    $call['exitCode'],
                    "CLI resolve failed for symfony.route/{$routeName}",
                );
            }
            $this->schemaValidator->assertResolveEnvelope($call['json'], 'SYM-05.contract_schema_' . $routeName);
            $this->namedResolves[$routeName] = $call['json'];
        }
    }

    #[Then('each has one distinct definition and their literal reference counts are 3 and 0')]
    public function thenEachHasOneDistinctDefinitionAndRefCounts3And0(): void
    {
        $showResult = $this->namedResolves['web_shop_show']['result'] ?? null;
        $reviewResult = $this->namedResolves['web_shop_review']['result'] ?? null;
        if (!is_array($showResult) || !is_array($reviewResult)) {
            throw new RuntimeException('Missing route resolve results for SYM-05');
        }

        $expectedShowDef = $this->recordedSites['route_show_def'];
        $expectedReviewDef = $this->recordedSites['route_review_def'];

        if (($showResult['state'] ?? null) !== 'resolved'
            || count($showResult['definitions'] ?? []) !== 1
            || count($showResult['references'] ?? []) !== 3
        ) {
            throw new AssertionFailure(
                'SYM-05.show_route_resolved_with_3_refs',
                [
                    'state' => 'resolved',
                    'definitions_count' => 1,
                    'references_count' => 3,
                    'def_site' => ['file' => $expectedShowDef['file'], 'line' => $expectedShowDef['line'], 'bytes' => $expectedShowDef['bytes']],
                ],
                [
                    'state' => $showResult['state'] ?? null,
                    'definitions' => $showResult['definitions'] ?? [],
                    'references_count' => count($showResult['references'] ?? []),
                    'gaps' => $showResult['gaps'] ?? [],
                ],
                'web_shop_show must resolve to 1 definition and 3 literal references',
            );
        }

        if (($reviewResult['state'] ?? null) !== 'resolved'
            || count($reviewResult['definitions'] ?? []) !== 1
            || count($reviewResult['references'] ?? []) !== 0
        ) {
            throw new AssertionFailure(
                'SYM-05.review_route_resolved_with_0_refs',
                [
                    'state' => 'resolved',
                    'definitions_count' => 1,
                    'references_count' => 0,
                    'def_site' => ['file' => $expectedReviewDef['file'], 'line' => $expectedReviewDef['line'], 'bytes' => $expectedReviewDef['bytes']],
                ],
                [
                    'state' => $reviewResult['state'] ?? null,
                    'definitions' => $reviewResult['definitions'] ?? [],
                    'references_count' => count($reviewResult['references'] ?? []),
                    'gaps' => $reviewResult['gaps'] ?? [],
                ],
                'web_shop_review must resolve to 1 definition and 0 literal references',
            );
        }

        $showDef = $showResult['definitions'][0];
        $reviewDef = $reviewResult['definitions'][0];

        if ($showDef['file'] !== $expectedShowDef['file']
            || $showDef['line'] !== $expectedShowDef['line']
            || $showDef['bytes'] !== $expectedShowDef['bytes']
        ) {
            throw new AssertionFailure(
                'SYM-05.show_route_exact_site',
                ['file' => $expectedShowDef['file'], 'line' => $expectedShowDef['line'], 'bytes' => $expectedShowDef['bytes']],
                $showDef,
                'web_shop_show definition did not match independently recorded site',
            );
        }

        if ($reviewDef['file'] !== $expectedReviewDef['file']
            || $reviewDef['line'] !== $expectedReviewDef['line']
            || $reviewDef['bytes'] !== $expectedReviewDef['bytes']
        ) {
            throw new AssertionFailure(
                'SYM-05.review_route_exact_site',
                ['file' => $expectedReviewDef['file'], 'line' => $expectedReviewDef['line'], 'bytes' => $expectedReviewDef['bytes']],
                $reviewDef,
                'web_shop_review definition did not match independently recorded site',
            );
        }

        if ($showDef['line'] === $reviewDef['line'] && $showDef['bytes'] === $reviewDef['bytes']) {
            throw new AssertionFailure(
                'SYM-05.distinct_sites_on_same_method',
                'distinct line/bytes for show and review definitions',
                ['show' => $showDef, 'review' => $reviewDef],
                'Two routes on the same controller method must preserve distinct definition sites',
            );
        }

        $refFiles = array_map(static fn (array $ref): string => (string) $ref['file'], $showResult['references']);
        if (!in_array('src/Controller/ShopController.php', $refFiles, true)
            || !in_array('templates/shop/show.html.twig', $refFiles, true)
        ) {
            throw new AssertionFailure(
                'SYM-05.show_refs_cover_php_and_twig',
                ['includes' => ['src/Controller/ShopController.php', 'templates/shop/show.html.twig']],
                $refFiles,
                'web_shop_show literal references must include both PHP controller sites and Twig template site',
            );
        }
    }

    #[Then('both results retain a dynamic Twig reference gap')]
    public function thenBothResultsRetainDynamicTwigReferenceGap(): void
    {
        $twigProvider = is_array($this->lastDiscover['providers']['twig'] ?? null)
            ? $this->lastDiscover['providers']['twig']
            : null;
        if (($twigProvider['available'] ?? null) !== true) {
            throw new AssertionFailure(
                'SYM-05.twig_provider_available',
                ['available' => true],
                $twigProvider,
                'Discover must report providers.twig.available === true when twig/twig is installed',
            );
        }

        foreach (['web_shop_show', 'web_shop_review'] as $routeName) {
            $refGaps = $this->namedResolves[$routeName]['result']['gaps']['references'] ?? [];
            if (!is_array($refGaps) || !in_array('twig.dynamic', $refGaps, true)) {
                throw new AssertionFailure(
                    'SYM-05.dynamic_twig_gap_' . $routeName,
                    ['gaps.references_contains' => 'twig.dynamic'],
                    $refGaps,
                    sprintf('Route %s must retain twig.dynamic in gaps.references', $routeName),
                );
            }
        }
    }

    #[Then('the analyzer cannot certify a safe rename or an unused route')]
    public function thenAnalyzerCannotCertifySafeRenameOrUnusedRoute(): void
    {
        $ws = $this->requireWorkspace();
        $snapshot = is_array($this->lastDiscover) ? (string) $this->lastDiscover['snapshot'] : null;

        foreach (['web_shop_show', 'web_shop_review'] as $routeName) {
            $refGaps = $this->namedResolves[$routeName]['result']['gaps']['references'] ?? [];
            if (!is_array($refGaps) || $refGaps === []) {
                throw new AssertionFailure(
                    'SYM-05.nonempty_ref_gaps_' . $routeName,
                    'non-empty gaps.references preventing safe-rename/unused certification',
                    $refGaps,
                    sprintf('Route %s must expose reference uncertainty so safe rename / unused cannot be certified', $routeName),
                );
            }

            $explainCall = $this->cli->explainByKey($ws, 'symfony.route', $routeName, $snapshot);
            if ($explainCall['exitCode'] !== 0) {
                throw new AssertionFailure(
                    'SYM-05.explain_exit_' . $routeName,
                    0,
                    $explainCall['exitCode'],
                    "CLI explain failed for symfony.route/{$routeName}",
                );
            }
            $this->schemaValidator->assertExplainEnvelope($explainCall['json'], 'SYM-05.explain_schema_' . $routeName);

            $uncertainty = is_array($explainCall['json']['uncertainty'] ?? null) ? $explainCall['json']['uncertainty'] : [];
            if (!in_array('twig.dynamic', $uncertainty, true)) {
                throw new AssertionFailure(
                    'SYM-05.explain_exposes_twig_dynamic_' . $routeName,
                    ['uncertainty_contains' => 'twig.dynamic'],
                    $uncertainty,
                    sprintf('Explain for %s must propagate twig.dynamic uncertainty', $routeName),
                );
            }

            $findings = is_array($explainCall['json']['findings'] ?? null) ? $explainCall['json']['findings'] : [];
            foreach ($findings as $finding) {
                $encoded = strtolower((string) json_encode($finding));
                if (str_contains($encoded, 'safe_rename') || str_contains($encoded, 'unused')) {
                    throw new AssertionFailure(
                        'SYM-05.no_false_certification_' . $routeName,
                        'no safe_rename or unused certification when twig.dynamic gap is present',
                        $finding,
                        sprintf('Explain for %s falsely certified safe rename or unused route despite twig.dynamic gap', $routeName),
                    );
                }
            }
        }
    }

    // -------------------------------------------------------------------------
    // Internal helpers
    // -------------------------------------------------------------------------

    private function ensureSymanticsArtifactsRepo(): string
    {
        if ($this->symanticsRepoDir !== null) {
            return $this->symanticsRepoDir;
        }
        $outDir = $this->workspaces->createTempDir('symantics-artifacts-');
        $this->symanticsRepoDir = $this->artifacts->resolveOrBuildSymanticsRepo($outDir, '0.1.0');

        return $this->symanticsRepoDir;
    }

    private function ensureDemoVocabPackageRepo(): string
    {
        if ($this->fixturePkgRepoDir !== null) {
            return $this->fixturePkgRepoDir;
        }
        $outDir = $this->workspaces->createTempDir('symantics-fixture-pkg-');
        $pkgDir = $this->repoRoot . '/tests/fixtures/packages/demo-vocab';
        $this->fixturePkgRepoDir = $this->artifacts->buildFixturePackageRepo($pkgDir, $outDir, '0.1.0');

        return $this->fixturePkgRepoDir;
    }

    private function requireWorkspace(): string
    {
        if ($this->workspaceDir === null) {
            throw new RuntimeException('Scenario workspace has not been initialized.');
        }

        return $this->workspaceDir;
    }

    private function requireProdCheckout(): string
    {
        if ($this->prodCheckoutDir === null) {
            throw new RuntimeException('Production checkout directory has not been initialized.');
        }

        return $this->prodCheckoutDir;
    }
}
