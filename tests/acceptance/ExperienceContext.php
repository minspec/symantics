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
use Minspec\Symantics\Drivers\AuditDriver;
use Minspec\Symantics\Drivers\CliDriver;
use Minspec\Symantics\Drivers\ContractSchemaValidator;
use Minspec\Symantics\Drivers\DemoBrowserDriver;
use Minspec\Symantics\Drivers\DemoMailObserver;
use Minspec\Symantics\Drivers\DemoWorkspaceManager;
use Minspec\Symantics\Drivers\LspDriver;
use Minspec\Symantics\Drivers\MateDriver;
use Minspec\Symantics\Drivers\ProofDriver;
use Minspec\Symantics\Drivers\ReceiptRecorder;
use Minspec\Symantics\Drivers\RetrievalDriver;
use Minspec\Symantics\Drivers\SerenaDriver;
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
    private DemoWorkspaceManager $demoWorkspaces;
    private DemoMailObserver $demoMail;
    private DemoBrowserDriver $demoBrowser;
    private SymfonyAppProbe $appProbe;
    private CliDriver $cli;
    private LspDriver $lsp;
    private SerenaDriver $serena;
    private MateDriver $mate;
    private RetrievalDriver $retrieval;
    private ProofDriver $proof;
    private AuditDriver $audit;
    private SourceSiteLocator $siteLocator;
    private ContractSchemaValidator $schemaValidator;
    private ReceiptRecorder $receipt;

    private string $scenarioId = 'UNKNOWN';
    private string $driver = 'unknown';

    // Shared per-scenario state
    private ?string $workspaceDir = null;
    private ?string $secondWorkspaceDir = null;
    private ?string $prodCheckoutDir = null;
    private ?string $symanticsRepoDir = null;
    private ?string $symanticsMateRepoDir = null;
    private ?string $fixturePkgRepoDir = null;
    private ?string $hostAnalyzerBinary = null;

    /** @var array<string, mixed> */
    private array $baseline = [];
    /** @var array<string, mixed>|null */
    private ?array $lastDiscover = null;
    /** @var array<string, mixed>|null */
    private ?array $lastResolve = null;
    /** @var array<string, array<string, mixed>> */
    private array $namedResolves = [];
    /** @var array<string, array<string, mixed>> */
    private array $recordedSites = [];
    /** @var list<string> */
    private array $observedSnapshots = [];
    /** @var array<string, mixed> */
    private array $driverState = [];

    public function __construct()
    {
        $envRoot = getenv('SYMANTICS_REPO_ROOT');
        $this->repoRoot = is_string($envRoot) && trim($envRoot) !== ''
            ? rtrim(trim($envRoot), '/')
            : dirname(__DIR__, 2);

        $this->workspaces = new WorkspaceManager();
        $this->artifacts = new ArtifactRepositoryBuilder($this->repoRoot);
        $this->demoWorkspaces = new DemoWorkspaceManager($this->workspaces, $this->artifacts);
        $this->demoMail = new DemoMailObserver();
        $this->demoBrowser = new DemoBrowserDriver($this->repoRoot, $this->workspaces, $this->demoWorkspaces);
        $this->appProbe = new SymfonyAppProbe($this->workspaces);
        $this->cli = new CliDriver($this->repoRoot);
        $this->lsp = new LspDriver($this->repoRoot);
        $this->serena = new SerenaDriver($this->repoRoot);
        $this->mate = new MateDriver($this->workspaces, $this->artifacts);
        $this->retrieval = new RetrievalDriver($this->repoRoot);
        $this->proof = new ProofDriver($this->repoRoot);
        $this->audit = new AuditDriver($this->repoRoot, $this->workspaces);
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
        $this->secondWorkspaceDir = null;
        $this->prodCheckoutDir = null;
        $this->symanticsRepoDir = null;
        $this->symanticsMateRepoDir = null;
        $this->fixturePkgRepoDir = null;
        $this->hostAnalyzerBinary = null;
        $this->baseline = [];
        $this->lastDiscover = null;
        $this->lastResolve = null;
        $this->namedResolves = [];
        $this->recordedSites = [];
        $this->observedSnapshots = [];
        $this->driverState = [];
        $this->demoWorkspaces->resetBackups();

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
            try {
                $this->lsp->shutdownAndExit();
            } catch (\Throwable) {
                $this->lsp->close();
            }
            $this->serena->close();
            $this->demoBrowser->close();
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

        if ($this->driver === 'cli') {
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

            return;
        }

        if ($this->driver === 'lsp') {
            $this->lsp->start($ws);
            $init = $this->lsp->initialize($ws, ['utf-16']);
            $this->lsp->initialized();

            $caps = is_array($init['capabilities'] ?? null) ? $init['capabilities'] : [];
            $hasNav = !empty($caps['definitionProvider']) && !empty($caps['referencesProvider']);
            $this->receipt->recordPositiveControl('lsp_initialize_handshake', $hasNav, [
                'serverInfo' => $init['serverInfo'] ?? null,
                'positionEncoding' => $caps['positionEncoding'] ?? null,
                'pid' => $this->lsp->getPid(),
            ]);
            if (!$hasNav) {
                throw new AssertionFailure(
                    'SYM-03.lsp_initialize_capabilities',
                    ['definitionProvider' => true, 'referencesProvider' => true],
                    $caps,
                    'LSP server must advertise definitionProvider and referencesProvider on initialize',
                );
            }

            foreach (['src/Panel/CheckoutPanel.php', 'src/Icon/CheckoutIcon.php'] as $rel) {
                $abs = $ws . '/' . $rel;
                $this->lsp->didOpen(LspDriver::pathToUri($abs), (string) file_get_contents($abs), 1);
            }

            return;
        }

        if ($this->driver === 'serena') {
            $hostBin = $this->ensureHostIsolatedAnalyzer();
            $this->serena->start($hostBin);
            $init = $this->serena->initialize();
            $toolNames = $this->serena->listToolNames();
            $hasNative = in_array('find_file', $toolNames, true) && in_array('list_dir', $toolNames, true);
            $this->driverState['serena_tools'] = $toolNames;
            $this->driverState['serena_pid'] = $this->serena->getPid();
            $this->receipt->recordPositiveControl('serena_mcp_native_tools', $hasNative, [
                'serverInfo' => $init['serverInfo'] ?? null,
                'native_present' => array_values(array_intersect($toolNames, ['find_file', 'list_dir', 'read_file'])),
                'tool_count' => count($toolNames),
            ]);
            if (!$hasNative) {
                throw new AssertionFailure(
                    'SYM-03.serena_native_tools_preserved',
                    ['includes' => ['find_file', 'list_dir']],
                    $toolNames,
                    'Unmodified Serena MCP server must keep native tools (find_file, list_dir) exposed',
                );
            }

            return;
        }

        if ($this->driver === 'mate') {
            $wsComposerSha = $this->workspaces->sha256File($ws . '/composer.json');
            $hadAgentsBefore = file_exists($ws . '/AGENTS.md');
            $hadClaudeBefore = file_exists($ws . '/CLAUDE.md');
            $hadMateDirBefore = file_exists($ws . '/mate');

            $mateRepo = $this->ensureSymanticsMateArtifactsRepo();
            $hostBin = $this->ensureHostIsolatedAnalyzer();
            $clientDir = $this->mate->createClient($mateRepo, $hostBin);

            $initRes = $this->mate->init();
            $discoverRes = $this->mate->discoverExtensions();
            $debugRes = $this->mate->debugExtensions();
            $toolsRes = $this->mate->listTools();

            $extLoaded = $initRes['exitCode'] === 0
                && $discoverRes['exitCode'] === 0
                && $debugRes['exitCode'] === 0
                && $toolsRes['exitCode'] === 0
                && str_contains($debugRes['stdout'], 'minspec/symantics-mate-extension')
                && str_contains($toolsRes['stdout'], 'symantics-discover')
                && str_contains($toolsRes['stdout'], 'symantics-resolve');

            $isolatedOk = is_file($clientDir . '/mate/extensions.php')
                && str_contains((string) file_get_contents($clientDir . '/mate/extensions.php'), 'minspec/symantics-mate-extension')
                && $this->workspaces->sha256File($ws . '/composer.json') === $wsComposerSha
                && file_exists($ws . '/AGENTS.md') === $hadAgentsBefore
                && file_exists($ws . '/CLAUDE.md') === $hadClaudeBefore
                && file_exists($ws . '/mate') === $hadMateDirBefore;

            $this->receipt->recordPositiveControl('mate_extension_discovery_isolated', $extLoaded && $isolatedOk, [
                'client_dir' => $clientDir,
                'init_exit' => $initRes['exitCode'],
                'discover_exit' => $discoverRes['exitCode'],
                'debug_exit' => $debugRes['exitCode'],
                'tools_list_exit' => $toolsRes['exitCode'],
                'extension_loaded' => $extLoaded,
                'client_isolated' => $isolatedOk,
            ]);

            if (!$extLoaded) {
                throw new AssertionFailure(
                    'SYM-03.mate_extension_discovered',
                    ['init/discover/debug/tools:list' => 0, 'tools' => ['symantics-discover', 'symantics-resolve']],
                    [
                        'init' => $initRes,
                        'discover' => $discoverRes,
                        'debug' => $debugRes['stdout'],
                        'tools' => $toolsRes['stdout'],
                    ],
                    'Real Mate init/discover/debug:extensions/tools:list must discover and expose minspec/symantics-mate-extension tools',
                );
            }
            if (!$isolatedOk) {
                throw new AssertionFailure(
                    'SYM-03.mate_client_isolated',
                    'mate/ and AGENTS.md edits confined strictly to disposable Mate client',
                    ['client_dir' => $clientDir, 'workspace_dir' => $ws],
                    'Mate init/discover must stay isolated inside the disposable Mate client without modifying the target application',
                );
            }

            return;
        }

        throw new RuntimeException(sprintf('Unsupported driver "%s" for SYM-03.', $this->driver));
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

        if ($this->driver === 'lsp') {
            $this->lsp->didOpen(LspDriver::pathToUri($controllerFile), $content, 1);
        }
    }

    #[When('I ask for the declaration at the panel argument through the selected public driver')]
    public function whenAskForDeclarationAtPanelArgumentThroughSelectedDriver(): void
    {
        $ws = $this->requireWorkspace();
        $site = $this->recordedSites['panel_reference'];

        if ($this->driver === 'cli') {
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

            return;
        }

        if ($this->driver === 'lsp') {
            $controllerUri = LspDriver::pathToUri($ws . '/' . $site['file']);
            $this->driverState['lsp_definition'] = $this->lsp->definition(
                $controllerUri,
                (int) $site['lspLine'],
                (int) $site['utf16Cursor'],
            );

            return;
        }

        if ($this->driver === 'serena') {
            $discCall = $this->serena->discover($ws);
            $this->driverState['serena_discover_call'] = $discCall;
            $snapshot = '';
            if (!$discCall['isError'] && is_array($discCall['json']) && ($discCall['json']['ok'] ?? false) === true) {
                $this->lastDiscover = $discCall['json'];
                $snapshot = (string) ($discCall['json']['snapshot'] ?? '');
            }
            $resolveCall = $this->serena->resolveBySite(
                $ws,
                (string) $site['file'],
                (int) $site['line'],
                (int) $site['cursorByte'],
                $snapshot,
            );
            $this->driverState['serena_resolve_call'] = $resolveCall;
            if (!$resolveCall['isError'] && is_array($resolveCall['json']) && ($resolveCall['json']['ok'] ?? false) === true) {
                $this->lastResolve = $resolveCall['json'];
            }

            return;
        }

        if ($this->driver === 'mate') {
            $discCall = $this->mate->symanticsDiscover($ws);
            $this->driverState['mate_discover_call'] = $discCall;
            $snapshot = '';
            if ($discCall['exitCode'] === 0 && is_array($discCall['json']) && ($discCall['json']['ok'] ?? false) === true) {
                $this->lastDiscover = $discCall['json'];
                $snapshot = (string) ($discCall['json']['snapshot'] ?? '');
            }
            $resolveCall = $this->mate->symanticsResolveBySite(
                $ws,
                (string) $site['file'],
                (int) $site['line'],
                (int) $site['cursorByte'],
                $snapshot,
            );
            $this->driverState['mate_resolve_call'] = $resolveCall;
            if ($resolveCall['exitCode'] === 0 && is_array($resolveCall['json']) && ($resolveCall['json']['ok'] ?? false) === true) {
                $this->lastResolve = $resolveCall['json'];
            }

            return;
        }

        throw new RuntimeException(sprintf('Unsupported driver "%s" for SYM-03.', $this->driver));
    }

    #[Then('the unique target is CheckoutPanel at the independently recorded source site')]
    public function thenUniqueTargetIsCheckoutPanelAtRecordedSite(): void
    {
        $ws = $this->requireWorkspace();
        $expectedPanel = $this->recordedSites['checkout_panel'];

        if ($this->driver === 'lsp') {
            $raw = $this->driverState['lsp_definition'] ?? null;
            $this->assertLspUniqueLocation(
                $raw,
                $ws,
                $expectedPanel,
                'SYM-03.lsp_panel_target_resolved',
                'LSP textDocument/definition at panel argument must return unique CheckoutPanel location at independently recorded UTF-16 site',
            );

            return;
        }

        if ($this->driver === 'serena') {
            $tools = is_array($this->driverState['serena_tools'] ?? null) ? $this->driverState['serena_tools'] : [];
            $discCall = $this->driverState['serena_discover_call'] ?? null;
            $resolveCall = $this->driverState['serena_resolve_call'] ?? null;

            if (!in_array('symantics_discover', $tools, true)
                || !in_array('symantics_resolve', $tools, true)
                || !is_array($this->lastDiscover)
                || !is_array($this->lastResolve)
            ) {
                throw new AssertionFailure(
                    'SYM-03.serena_panel_target_resolved',
                    [
                        'serena_tools_include' => ['symantics_discover', 'symantics_resolve'],
                        'discover_ok' => true,
                        'resolve_ok' => true,
                        'target' => ['file' => $expectedPanel['file'], 'line' => $expectedPanel['line'], 'bytes' => $expectedPanel['bytes']],
                    ],
                    [
                        'symantics_tools_present' => array_values(array_intersect($tools, ['symantics_discover', 'symantics_resolve'])),
                        'discover' => is_array($discCall) ? ($discCall['json'] ?? $discCall['rawText']) : null,
                        'resolve' => is_array($resolveCall) ? ($resolveCall['json'] ?? $resolveCall['rawText']) : null,
                    ],
                    'Serena MCP session must expose symantics_discover & symantics_resolve and resolve panel site to CheckoutPanel',
                );
            }

            $this->schemaValidator->assertDiscoverEnvelope($this->lastDiscover, 'SYM-03.serena_discover_schema');
            $this->schemaValidator->assertResolveEnvelope($this->lastResolve, 'SYM-03.serena_resolve_schema');
            $this->assertResolvedSingleTarget($this->lastResolve, 'demo.panel', 'checkout', $expectedPanel, 'CheckoutPanel', 'SYM-03.serena');

            return;
        }

        if ($this->driver === 'mate') {
            $discCall = $this->driverState['mate_discover_call'] ?? null;
            $resolveCall = $this->driverState['mate_resolve_call'] ?? null;

            if (!is_array($this->lastDiscover) || !is_array($this->lastResolve)) {
                throw new AssertionFailure(
                    'SYM-03.mate_panel_target_resolved',
                    [
                        'discover_ok' => true,
                        'resolve_ok' => true,
                        'target' => ['file' => $expectedPanel['file'], 'line' => $expectedPanel['line'], 'bytes' => $expectedPanel['bytes']],
                    ],
                    [
                        'discover' => is_array($discCall) ? ($discCall['json'] ?? $discCall['stdout']) : null,
                        'resolve' => is_array($resolveCall) ? ($resolveCall['json'] ?? $resolveCall['stdout']) : null,
                    ],
                    'Mate symantics-discover and symantics-resolve tools must resolve panel site to CheckoutPanel',
                );
            }

            $this->schemaValidator->assertDiscoverEnvelope($this->lastDiscover, 'SYM-03.mate_discover_schema');
            $this->schemaValidator->assertResolveEnvelope($this->lastResolve, 'SYM-03.mate_resolve_schema');
            $this->assertResolvedSingleTarget($this->lastResolve, 'demo.panel', 'checkout', $expectedPanel, 'CheckoutPanel', 'SYM-03.mate');

            return;
        }

        if ($this->lastResolve === null) {
            throw new RuntimeException('Missing resolve response for SYM-03');
        }

        /** @var array<string, mixed> $result */
        $result = $this->lastResolve['result'];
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
        $expectedIcon = $this->recordedSites['checkout_icon'];
        $snapshot = is_array($this->lastDiscover) ? (string) $this->lastDiscover['snapshot'] : '';

        if ($this->driver === 'lsp') {
            $iconUri = LspDriver::pathToUri($ws . '/' . $expectedIcon['file']);
            $rawRefs = $this->lsp->references(
                $iconUri,
                (int) $expectedIcon['lspLine'],
                (int) $expectedIcon['utf16Cursor'],
                false,
            );
            if (!is_array($rawRefs)) {
                throw new AssertionFailure(
                    'SYM-03.lsp_icon_references_array',
                    [],
                    $rawRefs,
                    'LSP textDocument/references on CheckoutIcon must return an empty array (not null)',
                );
            }
            $locations = LspDriver::normalizeLocations($rawRefs);
            foreach ($locations as $loc) {
                $rel = LspDriver::uriToRelativePath($loc['uri'], $ws);
                if ($rel === 'src/Controller/ShopController.php') {
                    throw new AssertionFailure(
                        'SYM-03.lsp_icon_no_ref_in_shop_controller',
                        'no reference in src/Controller/ShopController.php',
                        $locations,
                        'CheckoutIcon must have no reference at ShopController panel site',
                    );
                }
            }
            if ($locations !== []) {
                throw new AssertionFailure(
                    'SYM-03.lsp_icon_zero_references',
                    [],
                    $locations,
                    'CheckoutIcon must have zero references across the fixture workspace',
                );
            }

            return;
        }

        if ($this->driver === 'serena') {
            $iconCall = $this->serena->resolveByKey($ws, 'demo.icon', 'checkout', $snapshot);
            if ($iconCall['isError'] || !is_array($iconCall['json']) || ($iconCall['json']['ok'] ?? false) !== true) {
                throw new AssertionFailure(
                    'SYM-03.serena_icon_resolve_ok',
                    ['ok' => true, 'domain' => 'demo.icon', 'value' => 'checkout'],
                    $iconCall['json'] ?? $iconCall['rawText'],
                    'Serena resolve for demo.icon/checkout failed',
                );
            }
            $this->schemaValidator->assertResolveEnvelope($iconCall['json'], 'SYM-03.serena_icon_schema');
            $this->assertResolvedSingleTarget($iconCall['json'], 'demo.icon', 'checkout', $expectedIcon, 'CheckoutIcon', 'SYM-03.serena_icon');
            if (($iconCall['json']['result']['references'] ?? null) !== []) {
                throw new AssertionFailure(
                    'SYM-03.serena_icon_zero_refs',
                    [],
                    $iconCall['json']['result']['references'] ?? null,
                    'CheckoutIcon must have zero references via Serena',
                );
            }

            return;
        }

        if ($this->driver === 'mate') {
            $iconCall = $this->mate->symanticsResolveByKey($ws, 'demo.icon', 'checkout', $snapshot);
            if ($iconCall['exitCode'] !== 0 || !is_array($iconCall['json']) || ($iconCall['json']['ok'] ?? false) !== true) {
                throw new AssertionFailure(
                    'SYM-03.mate_icon_resolve_ok',
                    ['ok' => true, 'domain' => 'demo.icon', 'value' => 'checkout'],
                    $iconCall['json'] ?? $iconCall['stdout'],
                    'Mate resolve for demo.icon/checkout failed',
                );
            }
            $this->schemaValidator->assertResolveEnvelope($iconCall['json'], 'SYM-03.mate_icon_schema');
            $this->assertResolvedSingleTarget($iconCall['json'], 'demo.icon', 'checkout', $expectedIcon, 'CheckoutIcon', 'SYM-03.mate_icon');
            if (($iconCall['json']['result']['references'] ?? null) !== []) {
                throw new AssertionFailure(
                    'SYM-03.mate_icon_zero_refs',
                    [],
                    $iconCall['json']['result']['references'] ?? null,
                    'CheckoutIcon must have zero references via Mate',
                );
            }

            return;
        }

        $iconCall = $this->cli->resolveByKey($ws, 'demo.icon', 'checkout', $snapshot !== '' ? $snapshot : null);
        if ($iconCall['exitCode'] !== 0) {
            throw new AssertionFailure('SYM-03.icon_resolve_exit_code', 0, $iconCall['exitCode'], 'Resolving demo.icon/checkout failed');
        }
        $this->schemaValidator->assertResolveEnvelope($iconCall['json'], 'SYM-03.icon_contract_schema');

        /** @var array<string, mixed> $result */
        $result = $iconCall['json']['result'];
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

        if ($this->driver === 'lsp') {
            $lsp2 = new LspDriver($this->repoRoot);
            try {
                $lsp2->start($copyDir);
                $lsp2->initialize($copyDir, ['utf-16']);
                $lsp2->initialized();
                foreach (['src/Billing/InvoiceZone.php', 'src/Billing/InvoiceHandler.php'] as $rel) {
                    $abs = $copyDir . '/' . $rel;
                    $lsp2->didOpen(LspDriver::pathToUri($abs), (string) file_get_contents($abs), 1);
                }
                $rawDef = $lsp2->definition(
                    LspDriver::pathToUri($copyDir . '/' . $refSite['file']),
                    (int) $refSite['lspLine'],
                    (int) $refSite['utf16Cursor'],
                );
                $this->assertLspUniqueLocation(
                    $rawDef,
                    $copyDir,
                    $expectedDefSite,
                    'SYM-03.lsp_unrelated_vocabulary_resolved',
                    'Unrelated vocabulary billing.zone/invoice must resolve via LSP without modifying the analyzer',
                );
            } finally {
                $lsp2->shutdownAndExit();
            }

            return;
        }

        if ($this->driver === 'serena') {
            $discCall = $this->serena->discover($copyDir);
            if ($discCall['isError'] || !is_array($discCall['json']) || ($discCall['json']['ok'] ?? false) !== true) {
                throw new AssertionFailure('SYM-03.serena_billing_discover', ['ok' => true], $discCall['json'] ?? $discCall['rawText'], 'Serena discover failed on billing.zone vocabulary');
            }
            $this->schemaValidator->assertDiscoverEnvelope($discCall['json'], 'SYM-03.serena_billing_discover_schema');
            $snapshot = (string) $discCall['json']['snapshot'];
            $resCall = $this->serena->resolveBySite($copyDir, (string) $refSite['file'], (int) $refSite['line'], (int) $refSite['cursorByte'], $snapshot);
            if ($resCall['isError'] || !is_array($resCall['json']) || ($resCall['json']['ok'] ?? false) !== true) {
                throw new AssertionFailure('SYM-03.serena_billing_resolve', ['ok' => true], $resCall['json'] ?? $resCall['rawText'], 'Serena resolve failed on billing.zone vocabulary');
            }
            $this->schemaValidator->assertResolveEnvelope($resCall['json'], 'SYM-03.serena_billing_resolve_schema');
            $this->assertResolvedSingleTarget($resCall['json'], 'billing.zone', 'invoice', $expectedDefSite, 'InvoiceZone', 'SYM-03.serena_unrelated');

            return;
        }

        if ($this->driver === 'mate') {
            $discCall = $this->mate->symanticsDiscover($copyDir);
            if ($discCall['exitCode'] !== 0 || !is_array($discCall['json']) || ($discCall['json']['ok'] ?? false) !== true) {
                throw new AssertionFailure('SYM-03.mate_billing_discover', ['ok' => true], $discCall['json'] ?? $discCall['stdout'], 'Mate discover failed on billing.zone vocabulary');
            }
            $this->schemaValidator->assertDiscoverEnvelope($discCall['json'], 'SYM-03.mate_billing_discover_schema');
            $snapshot = (string) $discCall['json']['snapshot'];
            $resCall = $this->mate->symanticsResolveBySite($copyDir, (string) $refSite['file'], (int) $refSite['line'], (int) $refSite['cursorByte'], $snapshot);
            if ($resCall['exitCode'] !== 0 || !is_array($resCall['json']) || ($resCall['json']['ok'] ?? false) !== true) {
                throw new AssertionFailure('SYM-03.mate_billing_resolve', ['ok' => true], $resCall['json'] ?? $resCall['stdout'], 'Mate resolve failed on billing.zone vocabulary');
            }
            $this->schemaValidator->assertResolveEnvelope($resCall['json'], 'SYM-03.mate_billing_resolve_schema');
            $this->assertResolvedSingleTarget($resCall['json'], 'billing.zone', 'invoice', $expectedDefSite, 'InvoiceZone', 'SYM-03.mate_unrelated');

            return;
        }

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
    // SYM-06: Source collisions survive Symfony's effective registration
    // -------------------------------------------------------------------------

    #[Given('two same-name declarations at distinct sites in a controlled controller')]
    public function givenTwoSameNameDeclarationsInControlledController(): void
    {
        $ws = $this->workspaces->createSkeletonCopy();
        $this->workspaceDir = $ws;
        $symanticsRepo = $this->ensureSymanticsArtifactsRepo();

        $this->workspaces->runComposer($ws, [
            'config',
            'repositories.symantics',
            'composer',
            'file://' . $symanticsRepo,
        ]);
        $this->workspaces->runComposer($ws, [
            'require',
            '--dev',
            'minspec/symantics-bundle:^0.1',
            '--no-interaction',
            '--no-progress',
            '--prefer-dist',
        ]);

        $this->artifacts->assertNoSymlinks($ws . '/vendor/minspec', 'SYM-06.no_symlinks');
        $this->cli->assertInstalledBinary($ws);

        $fixtureController = $this->repoRoot . '/tests/fixtures/sym06-collision/src/Controller/CollisionController.php';
        copy($fixtureController, $ws . '/src/Controller/CollisionController.php');

        $this->recordedSites['shared_route_first'] = $this->siteLocator->locateLiteral(
            $ws,
            'src/Controller/CollisionController.php',
            "'shared_route'",
            "#[Route('/first', name: 'shared_route')]",
        );
        $this->recordedSites['shared_route_second'] = $this->siteLocator->locateLiteral(
            $ws,
            'src/Controller/CollisionController.php',
            "'shared_route'",
            "#[Route('/second', name: 'shared_route')]",
        );

        if ($this->recordedSites['shared_route_first']['line'] === $this->recordedSites['shared_route_second']['line']) {
            throw new RuntimeException('SYM-06 fixture routes must sit at distinct lines');
        }
    }

    #[Given('a trusted Symfony application has registered the two routes in a known order')]
    public function givenTrustedSymfonyAppRegisteredTwoRoutesInKnownOrder(): void
    {
        $ws = $this->requireWorkspace();

        // Positive control 1: real Symfony RouterInterface registers shared_route -> /second (last wins).
        $routerProbe = $this->appProbe->inspectRegisteredRoute($ws, 'shared_route', 'dev', true, true);
        $httpSecond = $this->appProbe->requestPath($ws, '/second', 'dev', true, false);
        $routerOk = $routerProbe['found'] === true
            && $routerProbe['path'] === '/second'
            && $httpSecond['status'] === 200
            && $httpSecond['content'] === 'second-route';

        $this->receipt->recordPositiveControl('symfony_router_last_registration_wins', $routerOk, [
            'router_probe' => $routerProbe,
            'http_second' => ['status' => $httpSecond['status'], 'content' => $httpSecond['content']],
        ]);
        if (!$routerOk) {
            throw new AssertionFailure(
                'SYM-06.positive_control_symfony_router',
                ['found' => true, 'path' => '/second', 'http_status' => 200, 'content' => 'second-route'],
                ['router_probe' => $routerProbe, 'http_second' => $httpSecond],
                'Controlled Symfony 8.2 app must register shared_route at /second via last-registration-wins',
            );
        }

        // Positive control 2: symantics:observe without --trust-runtime MUST refuse with exit 4.
        $untrustedObserve = $this->appProbe->runConsoleObserve($ws, trustRuntime: false, env: 'dev');
        $refusalOk = $untrustedObserve['exitCode'] === 4
            && is_array($untrustedObserve['json'])
            && ($untrustedObserve['json']['ok'] ?? null) === false
            && ($untrustedObserve['json']['error']['code'] ?? null) === 'trust_refused';
        $this->receipt->recordPositiveControl('observe_refuses_without_trust_flag', $refusalOk, [
            'exitCode' => $untrustedObserve['exitCode'],
            'json' => $untrustedObserve['json'],
        ]);
        if (!$refusalOk) {
            throw new AssertionFailure(
                'SYM-06.positive_control_observe_trust_gate',
                ['exitCode' => 4, 'error.code' => 'trust_refused'],
                $untrustedObserve,
                'bin/console symantics:observe without --trust-runtime must exit 4 with trust_refused',
            );
        }
    }

    #[When('I compare source sites with the route collection of that build')]
    public function whenCompareSourceSitesWithRouteCollectionOfBuild(): void
    {
        $ws = $this->requireWorkspace();

        $discoverCall = $this->cli->discover($ws, env: 'dev');
        if ($discoverCall['exitCode'] !== 0) {
            throw new AssertionFailure('SYM-06.static_discover_exit', 0, $discoverCall['exitCode'], 'Static discover failed for SYM-06');
        }
        $this->schemaValidator->assertDiscoverEnvelope($discoverCall['json'], 'SYM-06.static_discover_schema');
        $this->lastDiscover = $discoverCall['json'];
        $diskSnapshot = (string) $discoverCall['json']['snapshot'];
        $this->driverState['disk_snapshot'] = $diskSnapshot;

        $staticResolve = $this->cli->resolveByKey($ws, 'symfony.route', 'shared_route', $diskSnapshot);
        if ($staticResolve['exitCode'] !== 0) {
            throw new AssertionFailure('SYM-06.static_resolve_exit', 0, $staticResolve['exitCode'], 'Static resolve failed for shared_route');
        }
        $this->schemaValidator->assertResolveEnvelope($staticResolve['json'], 'SYM-06.static_resolve_schema');
        $this->lastResolve = $staticResolve['json'];

        $observeCall = $this->appProbe->runConsoleObserve($ws, trustRuntime: true, env: 'dev');
        $this->driverState['observe_call'] = $observeCall;
    }

    #[Then('source resolution is ambiguous and returns both declaration sites')]
    public function thenSourceResolutionIsAmbiguousAndReturnsBothDeclarationSites(): void
    {
        if (!is_array($this->lastResolve)) {
            throw new RuntimeException('Missing static resolve result for SYM-06');
        }

        /** @var array<string, mixed> $result */
        $result = $this->lastResolve['result'];
        $defs = is_array($result['definitions'] ?? null) ? $result['definitions'] : [];
        $first = $this->recordedSites['shared_route_first'];
        $second = $this->recordedSites['shared_route_second'];

        if (($result['state'] ?? null) !== 'ambiguous'
            || ($result['gaps']['definitions'] ?? null) !== []
            || count($defs) !== 2
        ) {
            throw new AssertionFailure(
                'SYM-06.static_collision_ambiguous',
                ['state' => 'ambiguous', 'gaps.definitions' => [], 'definitions_count' => 2],
                ['state' => $result['state'] ?? null, 'gaps' => $result['gaps'] ?? null, 'definitions' => $defs],
                'Static resolution of two same-name #[Route] declarations must be ambiguous with both sites',
            );
        }

        $actualPairs = array_map(
            static fn (array $d): array => ['file' => $d['file'], 'line' => $d['line'], 'bytes' => $d['bytes']],
            $defs,
        );
        $expectedFirst = ['file' => $first['file'], 'line' => $first['line'], 'bytes' => $first['bytes']];
        $expectedSecond = ['file' => $second['file'], 'line' => $second['line'], 'bytes' => $second['bytes']];

        if (!in_array($expectedFirst, $actualPairs, true) || !in_array($expectedSecond, $actualPairs, true)) {
            throw new AssertionFailure(
                'SYM-06.static_collision_exact_sites',
                [$expectedFirst, $expectedSecond],
                $actualPairs,
                'Static ambiguous definitions must match both independently recorded CollisionController declaration sites',
            );
        }
    }

    #[Then("the effective observation has one route matching Symfony's last registration")]
    public function thenEffectiveObservationHasOneRouteMatchingLastRegistration(): void
    {
        /** @var array{exitCode: int, stdout: string, stderr: string, json: ?array<string, mixed>}|null $observeCall */
        $observeCall = $this->driverState['observe_call'] ?? null;
        if ($observeCall === null || $observeCall['exitCode'] !== 0 || !is_array($observeCall['json'])) {
            throw new AssertionFailure(
                'SYM-06.runtime_observe_exit',
                ['exitCode' => 0, 'valid_json' => true],
                $observeCall,
                'Trusted bin/console symantics:observe --trust-runtime must exit 0 with valid JSON',
            );
        }

        $observe = $observeCall['json'];
        $this->schemaValidator->assertObserveEnvelope($observe, 'SYM-06.observe_envelope_schema');

        $diskSnapshot = (string) ($this->driverState['disk_snapshot'] ?? '');
        if (($observe['available'] ?? false) !== true
            || ($observe['unavailable_reason'] ?? null) !== null
            || ($observe['build_id'] ?? '') === ''
            || ($observe['build_id'] ?? '') === 'bootstrap'
            || ($observe['source_snapshot'] ?? null) !== $diskSnapshot
        ) {
            throw new AssertionFailure(
                'SYM-06.runtime_observation_available',
                [
                    'available' => true,
                    'unavailable_reason' => null,
                    'build_id' => 'non-bootstrap build identifier',
                    'source_snapshot' => $diskSnapshot,
                ],
                [
                    'available' => $observe['available'] ?? null,
                    'unavailable_reason' => $observe['unavailable_reason'] ?? null,
                    'build_id' => $observe['build_id'] ?? null,
                    'source_snapshot' => $observe['source_snapshot'] ?? null,
                ],
                'Trusted runtime observation must be available with real build_id and disk source_snapshot',
            );
        }

        $routes = is_array($observe['routes'] ?? null) ? $observe['routes'] : [];
        $sharedRoutes = array_values(array_filter(
            $routes,
            static fn (mixed $r): bool => is_array($r) && ($r['name'] ?? null) === 'shared_route',
        ));

        if (count($sharedRoutes) !== 1 || ($sharedRoutes[0]['path'] ?? null) !== '/second') {
            throw new AssertionFailure(
                'SYM-06.runtime_effective_last_route',
                [['name' => 'shared_route', 'path' => '/second']],
                $sharedRoutes,
                'Effective runtime observation must contain exactly one shared_route matching Symfony last registration (/second)',
            );
        }

        $this->driverState['observed_build'] = $observe;
    }

    #[Then('an unsaved edit cannot relabel that observation as the edited build')]
    public function thenUnsavedEditCannotRelabelObservationAsEditedBuild(): void
    {
        $ws = $this->requireWorkspace();
        $diskSnapshot = (string) ($this->driverState['disk_snapshot'] ?? '');
        /** @var array<string, mixed> $observedBuild */
        $observedBuild = $this->driverState['observed_build'] ?? [];

        $controllerPath = 'src/Controller/CollisionController.php';
        $original = (string) file_get_contents($ws . '/' . $controllerPath);
        $edited = str_replace("'/second'", "'/second-unsaved-edit'", $original);
        if ($edited === $original) {
            throw new RuntimeException('Failed to construct unsaved edit buffer for CollisionController.php');
        }

        $editedDiscover = $this->cli->discover($ws, env: 'dev', buffers: [$controllerPath => $edited]);
        if ($editedDiscover['exitCode'] !== 0) {
            throw new AssertionFailure('SYM-06.edited_buffer_discover_exit', 0, $editedDiscover['exitCode'], 'Discover with unsaved buffer failed');
        }
        $this->schemaValidator->assertDiscoverEnvelope($editedDiscover['json'], 'SYM-06.edited_buffer_discover_schema');
        $editedSnapshot = (string) $editedDiscover['json']['snapshot'];

        if ($editedSnapshot === $diskSnapshot) {
            throw new AssertionFailure(
                'SYM-06.unsaved_edit_changes_static_snapshot',
                'edited static snapshot !== disk snapshot',
                ['disk' => $diskSnapshot, 'edited' => $editedSnapshot],
                'Unsaved buffer edit must produce a new static snapshot digest',
            );
        }

        $observeAfterEdit = $this->appProbe->runConsoleObserve($ws, trustRuntime: true, env: 'dev');
        if ($observeAfterEdit['exitCode'] !== 0 || !is_array($observeAfterEdit['json'])) {
            throw new AssertionFailure('SYM-06.reobserve_after_buffer_exit', 0, $observeAfterEdit, 'Re-observing compiled build failed');
        }
        $reobserved = $observeAfterEdit['json'];

        if (($reobserved['source_snapshot'] ?? null) !== $diskSnapshot
            || ($reobserved['source_snapshot'] ?? null) === $editedSnapshot
            || ($observedBuild['source_snapshot'] ?? null) !== $diskSnapshot
        ) {
            throw new AssertionFailure(
                'SYM-06.runtime_observation_not_relabeled_as_edited_build',
                ['source_snapshot' => $diskSnapshot, 'not_equal_edited_snapshot' => $editedSnapshot],
                ['before' => $observedBuild['source_snapshot'] ?? null, 'after' => $reobserved['source_snapshot'] ?? null],
                'Runtime observation source_snapshot must stay bound to the disk build snapshot, never relabeled as the edited buffer snapshot',
            );
        }

        $routes = is_array($reobserved['routes'] ?? null) ? $reobserved['routes'] : [];
        $sharedRoutes = array_values(array_filter(
            $routes,
            static fn (mixed $r): bool => is_array($r) && ($r['name'] ?? null) === 'shared_route',
        ));
        if (count($sharedRoutes) !== 1 || ($sharedRoutes[0]['path'] ?? null) !== '/second') {
            throw new AssertionFailure(
                'SYM-06.runtime_observation_keeps_disk_route_path',
                [['name' => 'shared_route', 'path' => '/second']],
                $sharedRoutes,
                'Unsaved buffer edit must not alter compiled runtime route observation (/second)',
            );
        }
    }

    // -------------------------------------------------------------------------
    // SYM-07: A grammar edit moves a reference while the call site is untouched
    // -------------------------------------------------------------------------

    #[Given('the installed checkout panel and icon vocabulary and its disk snapshot')]
    public function givenInstalledCheckoutPanelAndIconVocabularyAndDiskSnapshot(): void
    {
        $symanticsRepo = $this->ensureSymanticsArtifactsRepo();
        $fixturePkgRepo = $this->ensureDemoVocabPackageRepo();

        $fixtureDir = $this->repoRoot . '/tests/fixtures/sym03-vocabulary';
        $ws = $this->workspaces->createFixtureConsumer($fixtureDir, $symanticsRepo, $fixturePkgRepo);
        $this->workspaceDir = $ws;

        $this->artifacts->assertNoSymlinks($ws . '/vendor/minspec', 'SYM-07.no_symlinks_minspec');
        $this->artifacts->assertNoSymlinks($ws . '/vendor/fixture', 'SYM-07.no_symlinks_fixture');
        $this->cli->assertInstalledBinary($ws);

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
        $this->recordedSites['panel_reference'] = $this->siteLocator->locateLiteral(
            $ws,
            'src/Controller/ShopController.php',
            "'checkout'",
            "panel: 'checkout'",
        );

        $this->baseline['source_hashes'] = $this->workspaces->hashFilesInPaths($ws, [
            'src',
            'vendor/fixture/demo-vocab/src',
        ]);
        $this->baseline['opens_rel'] = 'vendor/fixture/demo-vocab/src/Opens.php';
        $this->baseline['opens_original'] = (string) file_get_contents($ws . '/vendor/fixture/demo-vocab/src/Opens.php');

        if ($this->driver === 'cli') {
            $disc = $this->cli->discover($ws);
            if ($disc['exitCode'] !== 0) {
                $this->receipt->recordPositiveControl('cli_baseline_checkout_panel', false, $disc);
                throw new AssertionFailure('SYM-07.cli_baseline_discover', 0, $disc['exitCode'], 'Baseline CLI discover failed');
            }
            $this->schemaValidator->assertDiscoverEnvelope($disc['json'], 'SYM-07.cli_baseline_discover_schema');
            $diskSnap = (string) $disc['json']['snapshot'];
            $this->driverState['disk_snapshot'] = $diskSnap;

            $site = $this->recordedSites['panel_reference'];
            $baseRes = $this->cli->resolveBySite($ws, (string) $site['file'], (int) $site['line'], (int) $site['cursorByte'], $diskSnap);
            $baseOk = $baseRes['exitCode'] === 0
                && ($baseRes['json']['result']['state'] ?? null) === 'resolved'
                && ($baseRes['json']['result']['key']['domain'] ?? null) === 'demo.panel'
                && ($baseRes['json']['result']['definitions'][0]['file'] ?? null) === 'src/Panel/CheckoutPanel.php';
            $this->receipt->recordPositiveControl('cli_baseline_checkout_panel', $baseOk, [
                'snapshot' => $diskSnap,
                'target' => $baseRes['json']['result']['definitions'][0]['file'] ?? null,
            ]);
            if (!$baseOk) {
                throw new AssertionFailure('SYM-07.cli_baseline_checkout_panel', 'CheckoutPanel', $baseRes['json'], 'Baseline panel site must resolve to CheckoutPanel');
            }

            return;
        }

        if ($this->driver === 'lsp') {
            $this->lsp->start($ws);
            $init = $this->lsp->initialize($ws, ['utf-16']);
            $this->lsp->initialized();

            $caps = is_array($init['capabilities'] ?? null) ? $init['capabilities'] : [];
            $initOk = !empty($caps['definitionProvider']) && !empty($caps['referencesProvider']);
            $this->driverState['lsp_pid'] = $this->lsp->getPid();
            $this->receipt->recordPositiveControl('lsp_initialize_handshake', $initOk, [
                'serverInfo' => $init['serverInfo'] ?? null,
                'pid' => $this->lsp->getPid(),
            ]);
            if (!$initOk) {
                throw new AssertionFailure('SYM-07.lsp_init_capabilities', ['definitionProvider' => true, 'referencesProvider' => true], $caps, 'LSP must advertise definition/references providers');
            }

            foreach ([
                'src/Controller/ShopController.php',
                'src/Panel/CheckoutPanel.php',
                'src/Icon/CheckoutIcon.php',
                'vendor/fixture/demo-vocab/src/Opens.php',
            ] as $rel) {
                $abs = $ws . '/' . $rel;
                $this->lsp->didOpen(LspDriver::pathToUri($abs), (string) file_get_contents($abs), 1);
            }

            $ref = $this->recordedSites['panel_reference'];
            $this->driverState['lsp_initial_def'] = $this->lsp->definition(
                LspDriver::pathToUri($ws . '/' . $ref['file']),
                (int) $ref['lspLine'],
                (int) $ref['utf16Cursor'],
            );

            return;
        }

        if ($this->driver === 'serena') {
            $hostBin = $this->ensureHostIsolatedAnalyzer();
            $this->serena->start($hostBin);
            $init = $this->serena->initialize();
            $toolNames = $this->serena->listToolNames();
            $hasNative = in_array('find_file', $toolNames, true) && in_array('list_dir', $toolNames, true);
            $this->driverState['serena_tools'] = $toolNames;
            $this->driverState['serena_pid'] = $this->serena->getPid();
            $this->receipt->recordPositiveControl('serena_mcp_native_tools', $hasNative, [
                'serverInfo' => $init['serverInfo'] ?? null,
                'tool_count' => count($toolNames),
            ]);
            if (!$hasNative) {
                throw new AssertionFailure('SYM-07.serena_native_tools', ['find_file', 'list_dir'], $toolNames, 'Native Serena tools must remain exposed');
            }

            $disc = $this->serena->discover($ws);
            $this->driverState['serena_baseline_discover'] = $disc;
            if (!$disc['isError'] && is_array($disc['json']) && ($disc['json']['ok'] ?? false) === true) {
                $this->driverState['disk_snapshot'] = (string) $disc['json']['snapshot'];
            } else {
                $this->driverState['disk_snapshot'] = str_repeat('a', 64);
            }

            return;
        }

        throw new RuntimeException(sprintf('Unsupported driver "%s" for SYM-07.', $this->driver));
    }

    #[When('I change only the Opens parameter marker from "demo.panel" to "demo.icon" in a buffer')]
    public function whenChangeOnlyOpensMarkerFromPanelToIconInBuffer(): void
    {
        $ws = $this->requireWorkspace();
        $opensRel = (string) $this->baseline['opens_rel'];
        $originalOpens = (string) $this->baseline['opens_original'];
        $editedOpens = str_replace("#[References('demo.panel')]", "#[References('demo.icon')]", $originalOpens);
        if ($editedOpens === $originalOpens) {
            throw new RuntimeException('Failed to replace demo.panel with demo.icon in Opens.php buffer');
        }
        $this->driverState['edited_opens'] = $editedOpens;

        $ref = $this->recordedSites['panel_reference'];
        $panelDef = $this->recordedSites['checkout_panel'];

        if ($this->driver === 'cli') {
            $diskSnap = (string) $this->driverState['disk_snapshot'];
            $buffers = [$opensRel => $editedOpens];

            // Submit edited buffer with obsolete disk snapshot -> must fail stale_snapshot (exit 3).
            $this->driverState['stale_call'] = $this->cli->resolveBySite(
                $ws,
                (string) $ref['file'],
                (int) $ref['line'],
                (int) $ref['cursorByte'],
                $diskSnap,
                $buffers,
            );

            // Rediscover with edited buffer -> fresh snapshot.
            $editedDisc = $this->cli->discover($ws, buffers: $buffers);
            if ($editedDisc['exitCode'] !== 0) {
                throw new AssertionFailure('SYM-07.cli_edited_discover', 0, $editedDisc['exitCode'], 'CLI discover with edited Opens buffer failed');
            }
            $this->schemaValidator->assertDiscoverEnvelope($editedDisc['json'], 'SYM-07.cli_edited_discover_schema');
            $editedSnap = (string) $editedDisc['json']['snapshot'];
            $this->driverState['edited_snapshot'] = $editedSnap;

            $editedRes = $this->cli->resolveBySite(
                $ws,
                (string) $ref['file'],
                (int) $ref['line'],
                (int) $ref['cursorByte'],
                $editedSnap,
                $buffers,
            );
            $this->driverState['edited_resolve'] = $editedRes;

            $panelAfter = $this->cli->resolveByKey($ws, 'demo.panel', 'checkout', $editedSnap, $buffers);
            $this->driverState['panel_after_edit'] = $panelAfter;

            return;
        }

        if ($this->driver === 'lsp') {
            $opensUri = LspDriver::pathToUri($ws . '/' . $opensRel);
            $this->lsp->didChange($opensUri, $editedOpens, 2);

            $this->driverState['lsp_edited_def'] = $this->lsp->definition(
                LspDriver::pathToUri($ws . '/' . $ref['file']),
                (int) $ref['lspLine'],
                (int) $ref['utf16Cursor'],
            );
            $this->driverState['lsp_panel_refs_after_edit'] = $this->lsp->references(
                LspDriver::pathToUri($ws . '/' . $panelDef['file']),
                (int) $panelDef['lspLine'],
                (int) $panelDef['utf16Cursor'],
                false,
            );

            return;
        }

        if ($this->driver === 'serena') {
            $diskSnap = (string) $this->driverState['disk_snapshot'];
            $buffers = [$opensRel => $editedOpens];

            // Submit edited buffer with obsolete disk snapshot inside persistent Serena session.
            $this->driverState['stale_call'] = $this->serena->resolveBySite(
                $ws,
                (string) $ref['file'],
                (int) $ref['line'],
                (int) $ref['cursorByte'],
                $diskSnap,
                $buffers,
            );

            $editedDisc = $this->serena->discover($ws, $buffers);
            $this->driverState['edited_discover'] = $editedDisc;
            $editedSnap = (!$editedDisc['isError'] && is_array($editedDisc['json']) && ($editedDisc['json']['ok'] ?? false) === true)
                ? (string) $editedDisc['json']['snapshot']
                : '';
            $this->driverState['edited_snapshot'] = $editedSnap;

            $this->driverState['edited_resolve'] = $this->serena->resolveBySite(
                $ws,
                (string) $ref['file'],
                (int) $ref['line'],
                (int) $ref['cursorByte'],
                $editedSnap,
                $buffers,
            );
            $this->driverState['panel_after_edit'] = $this->serena->resolveByKey(
                $ws,
                'demo.panel',
                'checkout',
                $editedSnap,
                $buffers,
            );

            return;
        }

        throw new RuntimeException(sprintf('Unsupported driver "%s" for SYM-07.', $this->driver));
    }

    #[Then('the same checkout use navigates to CheckoutIcon and disappears from CheckoutPanel references')]
    public function thenSameCheckoutUseNavigatesToIconAndDisappearsFromPanelRefs(): void
    {
        $ws = $this->requireWorkspace();
        $expectedIcon = $this->recordedSites['checkout_icon'];
        $expectedPanel = $this->recordedSites['checkout_panel'];

        if ($this->driver === 'cli') {
            $editedRes = $this->driverState['edited_resolve'];
            if ($editedRes['exitCode'] !== 0) {
                throw new AssertionFailure('SYM-07.cli_edited_resolve_exit', 0, $editedRes, 'CLI resolve with edited buffer failed');
            }
            $this->schemaValidator->assertResolveEnvelope($editedRes['json'], 'SYM-07.cli_edited_resolve_schema');
            $this->assertResolvedSingleTarget($editedRes['json'], 'demo.icon', 'checkout', $expectedIcon, 'CheckoutIcon', 'SYM-07.cli_edited');

            $panelAfter = $this->driverState['panel_after_edit'];
            if ($panelAfter['exitCode'] !== 0) {
                throw new AssertionFailure('SYM-07.cli_panel_after_exit', 0, $panelAfter, 'CLI resolve for CheckoutPanel after edit failed');
            }
            $this->schemaValidator->assertResolveEnvelope($panelAfter['json'], 'SYM-07.cli_panel_after_schema');
            if (($panelAfter['json']['result']['references'] ?? null) !== []) {
                throw new AssertionFailure(
                    'SYM-07.cli_panel_references_empty',
                    [],
                    $panelAfter['json']['result']['references'] ?? null,
                    'CheckoutPanel must have zero references after Opens::$panel switches to demo.icon',
                );
            }

            return;
        }

        if ($this->driver === 'lsp') {
            $this->assertLspUniqueLocation(
                $this->driverState['lsp_edited_def'] ?? null,
                $ws,
                $expectedIcon,
                'SYM-07.lsp_edited_definition_checkout_icon',
                'After didChange switching Opens::$panel to demo.icon, LSP definition must resolve uniquely to CheckoutIcon',
            );

            $this->assertLspUniqueLocation(
                $this->driverState['lsp_initial_def'] ?? null,
                $ws,
                $expectedPanel,
                'SYM-07.lsp_initial_definition_checkout_panel',
                'Initial LSP definition before didChange must have resolved to CheckoutPanel',
            );

            $panelRefs = $this->driverState['lsp_panel_refs_after_edit'] ?? null;
            if (!is_array($panelRefs) || LspDriver::normalizeLocations($panelRefs) !== []) {
                throw new AssertionFailure(
                    'SYM-07.lsp_panel_references_empty',
                    [],
                    $panelRefs,
                    'After didChange, CheckoutPanel must have empty LSP references (no superseded ShopController ref)',
                );
            }

            return;
        }

        if ($this->driver === 'serena') {
            $editedRes = $this->driverState['edited_resolve'];
            if ($editedRes['isError'] || !is_array($editedRes['json']) || ($editedRes['json']['ok'] ?? false) !== true) {
                throw new AssertionFailure(
                    'SYM-07.serena_edited_target_checkout_icon',
                    ['ok' => true, 'domain' => 'demo.icon', 'target' => $expectedIcon['file']],
                    $editedRes['json'] ?? $editedRes['rawText'],
                    'Serena persistent session must resolve edited Opens buffer to CheckoutIcon',
                );
            }
            $this->schemaValidator->assertResolveEnvelope($editedRes['json'], 'SYM-07.serena_edited_resolve_schema');
            $this->assertResolvedSingleTarget($editedRes['json'], 'demo.icon', 'checkout', $expectedIcon, 'CheckoutIcon', 'SYM-07.serena_edited');

            $panelAfter = $this->driverState['panel_after_edit'];
            if ($panelAfter['isError'] || !is_array($panelAfter['json']) || ($panelAfter['json']['ok'] ?? false) !== true) {
                throw new AssertionFailure('SYM-07.serena_panel_after_ok', ['ok' => true], $panelAfter['json'] ?? $panelAfter['rawText'], 'Serena resolve for CheckoutPanel failed');
            }
            $this->schemaValidator->assertResolveEnvelope($panelAfter['json'], 'SYM-07.serena_panel_after_schema');
            if (($panelAfter['json']['result']['references'] ?? null) !== []) {
                throw new AssertionFailure(
                    'SYM-07.serena_panel_references_empty',
                    [],
                    $panelAfter['json']['result']['references'] ?? null,
                    'CheckoutPanel must have zero references in Serena after Opens::$panel edit',
                );
            }

            return;
        }

        throw new RuntimeException(sprintf('Unsupported driver "%s" for SYM-07.', $this->driver));
    }

    #[Then('the freshness check required by that driver rejects the obsolete answer')]
    public function thenFreshnessCheckRejectsObsoleteAnswer(): void
    {
        $ws = $this->requireWorkspace();

        if ($this->driver === 'cli') {
            $stale = $this->driverState['stale_call'];
            $diskSnap = (string) $this->driverState['disk_snapshot'];
            $editedSnap = (string) $this->driverState['edited_snapshot'];

            if ($stale['exitCode'] !== 3) {
                throw new AssertionFailure('SYM-07.cli_stale_exit_code', 3, $stale['exitCode'], 'CLI must exit 3 on stale expected_snapshot');
            }
            $this->schemaValidator->assertErrorEnvelope($stale['json'], 'stale_snapshot', 'SYM-07.cli_stale_error_schema');
            if (array_key_exists('result', $stale['json']) || array_key_exists('target', $stale['json'])) {
                throw new AssertionFailure('SYM-07.cli_stale_no_target', 'no result/target field', $stale['json'], 'Stale snapshot error must never return a result or target');
            }
            if (($stale['json']['error']['expected_snapshot'] ?? null) !== $diskSnap
                || ($stale['json']['error']['current_snapshot'] ?? null) !== $editedSnap
                || $diskSnap === $editedSnap
            ) {
                throw new AssertionFailure(
                    'SYM-07.cli_stale_snapshot_digests',
                    ['expected_snapshot' => $diskSnap, 'current_snapshot' => $editedSnap],
                    $stale['json']['error'],
                    'Stale snapshot error must report both expected (disk) and current (edited) snapshot digests',
                );
            }

            return;
        }

        if ($this->driver === 'lsp') {
            $pid = $this->driverState['lsp_pid'] ?? null;
            if (!$this->lsp->isRunning() || $this->lsp->getPid() !== $pid) {
                throw new AssertionFailure('SYM-07.lsp_persistent_process', $pid, $this->lsp->getPid(), 'LSP must stay in the exact same persistent process');
            }

            // Issue ordered version 3 change and confirm no superseded CheckoutPanel result is emitted.
            $opensRel = (string) $this->baseline['opens_rel'];
            $editedOpensV3 = (string) $this->driverState['edited_opens'] . "// v3 ordered check\n";
            $this->lsp->didChange(LspDriver::pathToUri($ws . '/' . $opensRel), $editedOpensV3, 3);

            $ref = $this->recordedSites['panel_reference'];
            $defV3 = $this->lsp->definition(LspDriver::pathToUri($ws . '/' . $ref['file']), (int) $ref['lspLine'], (int) $ref['utf16Cursor']);
            $this->assertLspUniqueLocation(
                $defV3,
                $ws,
                $this->recordedSites['checkout_icon'],
                'SYM-07.lsp_ordered_v3_no_superseded_result',
                'Ordered didChange v3 must continue resolving to CheckoutIcon with zero superseded CheckoutPanel result',
            );

            return;
        }

        if ($this->driver === 'serena') {
            $pid = $this->driverState['serena_pid'] ?? null;
            if (!$this->serena->isRunning() || $this->serena->getPid() !== $pid) {
                throw new AssertionFailure('SYM-07.serena_persistent_process', $pid, $this->serena->getPid(), 'Serena must remain in one persistent MCP session');
            }
            $stale = $this->driverState['stale_call'];
            $diskSnap = (string) $this->driverState['disk_snapshot'];
            $editedSnap = (string) $this->driverState['edited_snapshot'];

            if (!is_array($stale['json'])) {
                throw new AssertionFailure('SYM-07.serena_stale_json', 'JSON errorResponse with stale_snapshot', $stale['rawText'], 'Serena stale snapshot call must return structured errorResponse JSON');
            }
            $this->schemaValidator->assertErrorEnvelope($stale['json'], 'stale_snapshot', 'SYM-07.serena_stale_error_schema');
            if (array_key_exists('result', $stale['json']) || array_key_exists('target', $stale['json'])) {
                throw new AssertionFailure('SYM-07.serena_stale_no_target', 'no result/target field', $stale['json'], 'Serena stale snapshot error must never return a usable target');
            }
            if (($stale['json']['error']['expected_snapshot'] ?? null) !== $diskSnap
                || ($stale['json']['error']['current_snapshot'] ?? null) !== $editedSnap
            ) {
                throw new AssertionFailure(
                    'SYM-07.serena_stale_snapshot_digests',
                    ['expected_snapshot' => $diskSnap, 'current_snapshot' => $editedSnap],
                    $stale['json']['error'],
                    'Serena stale snapshot error must report expected and current snapshot digests',
                );
            }

            return;
        }

        throw new RuntimeException(sprintf('Unsupported driver "%s" for SYM-07.', $this->driver));
    }

    #[When('I discard the buffer')]
    public function whenDiscardTheBuffer(): void
    {
        $ws = $this->requireWorkspace();
        $ref = $this->recordedSites['panel_reference'];
        $opensRel = (string) $this->baseline['opens_rel'];

        if ($this->driver === 'cli') {
            $disc = $this->cli->discover($ws);
            if ($disc['exitCode'] !== 0) {
                throw new AssertionFailure('SYM-07.cli_discard_discover', 0, $disc['exitCode'], 'CLI discover after discarding buffer failed');
            }
            $this->driverState['restored_snapshot'] = (string) $disc['json']['snapshot'];
            $this->driverState['restored_resolve'] = $this->cli->resolveBySite(
                $ws,
                (string) $ref['file'],
                (int) $ref['line'],
                (int) $ref['cursorByte'],
                (string) $disc['json']['snapshot'],
            );

            return;
        }

        if ($this->driver === 'lsp') {
            $this->lsp->didClose(LspDriver::pathToUri($ws . '/' . $opensRel));
            $this->driverState['lsp_restored_def'] = $this->lsp->definition(
                LspDriver::pathToUri($ws . '/' . $ref['file']),
                (int) $ref['lspLine'],
                (int) $ref['utf16Cursor'],
            );

            return;
        }

        if ($this->driver === 'serena') {
            $disc = $this->serena->discover($ws, []);
            $restoredSnap = (!$disc['isError'] && is_array($disc['json']) && ($disc['json']['ok'] ?? false) === true)
                ? (string) $disc['json']['snapshot']
                : '';
            $this->driverState['restored_snapshot'] = $restoredSnap;
            $this->driverState['restored_resolve'] = $this->serena->resolveBySite(
                $ws,
                (string) $ref['file'],
                (int) $ref['line'],
                (int) $ref['cursorByte'],
                $restoredSnap,
                [],
            );

            return;
        }

        throw new RuntimeException(sprintf('Unsupported driver "%s" for SYM-07.', $this->driver));
    }

    #[Then('navigation returns to CheckoutPanel and all fixture source files retain their original bytes')]
    public function thenNavigationReturnsToCheckoutPanelAndFixtureBytesIdentical(): void
    {
        $ws = $this->requireWorkspace();
        $expectedPanel = $this->recordedSites['checkout_panel'];

        if ($this->driver === 'cli') {
            $restoredSnap = (string) ($this->driverState['restored_snapshot'] ?? '');
            if ($restoredSnap !== ($this->driverState['disk_snapshot'] ?? '')) {
                throw new AssertionFailure('SYM-07.cli_restored_snapshot', $this->driverState['disk_snapshot'] ?? null, $restoredSnap, 'Discarding buffer must restore original disk snapshot digest');
            }
            $res = $this->driverState['restored_resolve'];
            if ($res['exitCode'] !== 0) {
                throw new AssertionFailure('SYM-07.cli_restored_resolve_exit', 0, $res, 'CLI resolve after discarding buffer failed');
            }
            $this->schemaValidator->assertResolveEnvelope($res['json'], 'SYM-07.cli_restored_schema');
            $this->assertResolvedSingleTarget($res['json'], 'demo.panel', 'checkout', $expectedPanel, 'CheckoutPanel', 'SYM-07.cli_restored');
        } elseif ($this->driver === 'lsp') {
            if (!$this->lsp->isRunning() || $this->lsp->getPid() !== ($this->driverState['lsp_pid'] ?? null)) {
                throw new AssertionFailure('SYM-07.lsp_same_pid_after_close', $this->driverState['lsp_pid'] ?? null, $this->lsp->getPid(), 'LSP session must remain the same running process through didClose');
            }
            $this->assertLspUniqueLocation(
                $this->driverState['lsp_restored_def'] ?? null,
                $ws,
                $expectedPanel,
                'SYM-07.lsp_restored_definition_checkout_panel',
                'After didClose on Opens.php, LSP definition must return to CheckoutPanel',
            );
        } elseif ($this->driver === 'serena') {
            if (!$this->serena->isRunning() || $this->serena->getPid() !== ($this->driverState['serena_pid'] ?? null)) {
                throw new AssertionFailure('SYM-07.serena_same_pid_after_discard', $this->driverState['serena_pid'] ?? null, $this->serena->getPid(), 'Serena session must remain the same persistent process through buffer discard');
            }
            $restoredSnap = (string) ($this->driverState['restored_snapshot'] ?? '');
            if ($restoredSnap !== ($this->driverState['disk_snapshot'] ?? '')) {
                throw new AssertionFailure('SYM-07.serena_restored_snapshot', $this->driverState['disk_snapshot'] ?? null, $restoredSnap, 'Discarding buffer in Serena must restore original disk snapshot');
            }
            $res = $this->driverState['restored_resolve'];
            if ($res['isError'] || !is_array($res['json']) || ($res['json']['ok'] ?? false) !== true) {
                throw new AssertionFailure('SYM-07.serena_restored_ok', ['ok' => true], $res['json'] ?? $res['rawText'], 'Serena resolve after buffer discard failed');
            }
            $this->schemaValidator->assertResolveEnvelope($res['json'], 'SYM-07.serena_restored_schema');
            $this->assertResolvedSingleTarget($res['json'], 'demo.panel', 'checkout', $expectedPanel, 'CheckoutPanel', 'SYM-07.serena_restored');
        }

        $currentHashes = $this->workspaces->hashFilesInPaths($ws, [
            'src',
            'vendor/fixture/demo-vocab/src',
        ]);
        if ($currentHashes !== $this->baseline['source_hashes']) {
            throw new AssertionFailure(
                'SYM-07.disk_bytes_unchanged',
                $this->baseline['source_hashes'],
                $currentHashes,
                'In-memory buffer edits must NEVER modify any fixture source file bytes on disk',
            );
        }
    }

    // -------------------------------------------------------------------------
    // SYM-08: Recover from an incomplete edit in one running language server
    // -------------------------------------------------------------------------

    #[Given('a CRLF document with a non-BMP character before two same-line uses')]
    public function givenCrlfDocumentWithNonBmpCharacterBeforeTwoSameLineUses(): void
    {
        $symanticsRepo = $this->ensureSymanticsArtifactsRepo();
        $fixturePkgRepo = $this->ensureDemoVocabPackageRepo();

        $fixtureDir = $this->repoRoot . '/tests/fixtures/sym08-lsp-crlf';
        $ws = $this->workspaces->createFixtureConsumer($fixtureDir, $symanticsRepo, $fixturePkgRepo);
        $this->workspaceDir = $ws;

        $this->artifacts->assertNoSymlinks($ws . '/vendor/minspec', 'SYM-08.no_symlinks_minspec');
        $this->cli->assertInstalledBinary($ws);

        $controllerRel = 'src/Controller/UnicodeShopController.php';
        $controllerRaw = (string) file_get_contents($ws . '/' . $controllerRel);
        if (!str_contains($controllerRaw, "\r\n") || !str_contains($controllerRaw, "\xF0\x9F\x94\xB7")) {
            throw new RuntimeException('SYM-08 fixture UnicodeShopController.php must have CRLF line endings and non-BMP emoji 🔷');
        }
        $this->baseline['controller_rel'] = $controllerRel;
        $this->baseline['controller_original'] = $controllerRaw;

        $this->recordedSites['occ_checkout'] = $this->siteLocator->locateLiteral($ws, $controllerRel, "'checkout'", "panel: 'checkout'");
        $this->recordedSites['occ_billing'] = $this->siteLocator->locateLiteral($ws, $controllerRel, "'billing'", "panel: 'billing'");
        $this->recordedSites['def_checkout'] = $this->siteLocator->locateLiteral($ws, 'src/Panel/CheckoutPanel.php', "'checkout'", "#[AsPanel('checkout')]");
        $this->recordedSites['def_billing'] = $this->siteLocator->locateLiteral($ws, 'src/Panel/BillingPanel.php', "'billing'", "#[AsPanel('billing')]");

        if ($this->recordedSites['occ_checkout']['lspLine'] !== $this->recordedSites['occ_billing']['lspLine']) {
            throw new RuntimeException('SYM-08 fixture must place both uses on the exact same line');
        }
        if ($this->recordedSites['occ_checkout']['utf16Start'] === $this->recordedSites['occ_checkout']['utf8ColStart']) {
            throw new RuntimeException('SYM-08 fixture must place a non-BMP character before both uses so UTF-16 != UTF-8 column');
        }

        $this->lsp->start($ws);
        $init = $this->lsp->initialize($ws, ['utf-16']);
        $this->lsp->initialized();

        $caps = is_array($init['capabilities'] ?? null) ? $init['capabilities'] : [];
        $encoding = $caps['positionEncoding'] ?? 'utf-16';
        $initOk = $encoding === 'utf-16'
            && !empty($caps['definitionProvider'])
            && !empty($caps['referencesProvider'])
            && !empty($caps['hoverProvider'])
            && !empty($caps['completionProvider']);
        $this->driverState['lsp_pid'] = $this->lsp->getPid();
        $this->receipt->recordPositiveControl('lsp_initialize_utf16_capabilities', $initOk, [
            'positionEncoding' => $encoding,
            'serverInfo' => $init['serverInfo'] ?? null,
            'pid' => $this->lsp->getPid(),
        ]);
        if (!$initOk) {
            throw new AssertionFailure(
                'SYM-08.lsp_initialize_utf16',
                ['positionEncoding' => 'utf-16', 'definition/references/hover/completion' => true],
                $caps,
                'LSP server must negotiate UTF-16 and advertise hover, definition, references and completion providers',
            );
        }

        foreach ([
            $controllerRel,
            'src/Panel/CheckoutPanel.php',
            'src/Panel/BillingPanel.php',
            'src/Icon/CheckoutIcon.php',
            'src/Icon/StarIcon.php',
        ] as $rel) {
            $abs = $ws . '/' . $rel;
            $this->lsp->didOpen(LspDriver::pathToUri($abs), (string) file_get_contents($abs), 1);
        }
    }

    #[When('I request hover, definition, references and completion in the negotiated encoding')]
    public function whenRequestHoverDefinitionReferencesAndCompletion(): void
    {
        $ws = $this->requireWorkspace();
        $controllerUri = LspDriver::pathToUri($ws . '/' . $this->baseline['controller_rel']);
        $occCheckout = $this->recordedSites['occ_checkout'];
        $occBilling = $this->recordedSites['occ_billing'];
        $defCheckout = $this->recordedSites['def_checkout'];
        $defBilling = $this->recordedSites['def_billing'];

        $this->driverState['hover_checkout'] = $this->lsp->hover($controllerUri, (int) $occCheckout['lspLine'], (int) $occCheckout['utf16Cursor']);
        $this->driverState['hover_billing'] = $this->lsp->hover($controllerUri, (int) $occBilling['lspLine'], (int) $occBilling['utf16Cursor']);

        $this->driverState['def_res_checkout'] = $this->lsp->definition($controllerUri, (int) $occCheckout['lspLine'], (int) $occCheckout['utf16Cursor']);
        $this->driverState['def_res_billing'] = $this->lsp->definition($controllerUri, (int) $occBilling['lspLine'], (int) $occBilling['utf16Cursor']);

        $this->driverState['refs_checkout'] = $this->lsp->references(
            LspDriver::pathToUri($ws . '/' . $defCheckout['file']),
            (int) $defCheckout['lspLine'],
            (int) $defCheckout['utf16Cursor'],
            false,
        );
        $this->driverState['refs_billing'] = $this->lsp->references(
            LspDriver::pathToUri($ws . '/' . $defBilling['file']),
            (int) $defBilling['lspLine'],
            (int) $defBilling['utf16Cursor'],
            false,
        );

        $this->driverState['completion_checkout'] = $this->lsp->completion($controllerUri, (int) $occCheckout['lspLine'], (int) $occCheckout['utf16Cursor']);
        $this->driverState['completion_billing'] = $this->lsp->completion($controllerUri, (int) $occBilling['lspLine'], (int) $occBilling['utf16Cursor']);
    }

    #[Then('positions distinguish both occurrences and completions respect the bound domain')]
    public function thenPositionsDistinguishBothOccurrencesAndCompletionsRespectDomain(): void
    {
        $ws = $this->requireWorkspace();
        $occCheckout = $this->recordedSites['occ_checkout'];
        $occBilling = $this->recordedSites['occ_billing'];
        $defCheckout = $this->recordedSites['def_checkout'];
        $defBilling = $this->recordedSites['def_billing'];

        $this->assertLspUniqueLocation(
            $this->driverState['def_res_checkout'] ?? null,
            $ws,
            $defCheckout,
            'SYM-08.lsp_definition_checkout',
            'First same-line UTF-16 occurrence after non-BMP emoji must resolve to CheckoutPanel',
        );
        $this->assertLspUniqueLocation(
            $this->driverState['def_res_billing'] ?? null,
            $ws,
            $defBilling,
            'SYM-08.lsp_definition_billing',
            'Second same-line UTF-16 occurrence after non-BMP emoji must resolve to BillingPanel',
        );

        $hoverCheckoutText = self::extractLspHoverText($this->driverState['hover_checkout'] ?? null);
        $hoverBillingText = self::extractLspHoverText($this->driverState['hover_billing'] ?? null);
        if (!str_contains($hoverCheckoutText, 'demo.panel') || !str_contains($hoverCheckoutText, 'checkout')) {
            throw new AssertionFailure('SYM-08.lsp_hover_checkout', ['contains' => ['demo.panel', 'checkout']], $this->driverState['hover_checkout'] ?? null, 'Hover at first occurrence must describe demo.panel/checkout');
        }
        if (!str_contains($hoverBillingText, 'demo.panel') || !str_contains($hoverBillingText, 'billing')) {
            throw new AssertionFailure('SYM-08.lsp_hover_billing', ['contains' => ['demo.panel', 'billing']], $this->driverState['hover_billing'] ?? null, 'Hover at second occurrence must describe demo.panel/billing');
        }

        // Verify references return exact UTF-16 start/end ranges on the CRLF + non-BMP line!
        $this->assertLspUniqueLocation(
            $this->driverState['refs_checkout'] ?? null,
            $ws,
            $occCheckout,
            'SYM-08.lsp_references_checkout_utf16',
            'References for CheckoutPanel must return exact UTF-16 range of the first same-line occurrence (surrogate pair accounted)',
        );
        $this->assertLspUniqueLocation(
            $this->driverState['refs_billing'] ?? null,
            $ws,
            $occBilling,
            'SYM-08.lsp_references_billing_utf16',
            'References for BillingPanel must return exact UTF-16 range of the second same-line occurrence (surrogate pair accounted)',
        );

        $labels = self::extractLspCompletionLabels($this->driverState['completion_checkout'] ?? null);
        if (!in_array('checkout', $labels, true)
            || !in_array('billing', $labels, true)
            || in_array('star_badge', $labels, true)
        ) {
            throw new AssertionFailure(
                'SYM-08.lsp_completion_respects_bound_domain',
                ['includes' => ['checkout', 'billing'], 'excludes' => ['star_badge']],
                $labels,
                'Completion at demo.panel slot must offer demo.panel values (checkout, billing) and exclude demo.icon values (star_badge)',
            );
        }
    }

    #[When('I leave the declaration syntactically incomplete')]
    public function whenLeaveDeclarationSyntacticallyIncomplete(): void
    {
        $ws = $this->requireWorkspace();
        $controllerRel = (string) $this->baseline['controller_rel'];
        $controllerUri = LspDriver::pathToUri($ws . '/' . $controllerRel);
        $original = (string) $this->baseline['controller_original'];

        $broken = str_replace(
            "/*🔷*/ #[Screen(panel: 'checkout', route: 'web_shop_show'), Screen(panel: 'billing', route: 'web_shop_show')]",
            "/*🔷*/ #[Screen(panel: 'checkout', route: 'web_shop_show'",
            $original,
        );
        if ($broken === $original) {
            throw new RuntimeException('Failed to construct incomplete syntax buffer for SYM-08');
        }

        $seqBefore = $this->lsp->getNotificationSeq();
        $this->lsp->didChange($controllerUri, $broken, 2);

        $occCheckout = $this->recordedSites['occ_checkout'];
        $this->driverState['broken_definition'] = $this->lsp->definition(
            $controllerUri,
            (int) $occCheckout['lspLine'],
            (int) $occCheckout['utf16Cursor'],
        );
        $this->driverState['broken_diagnostics'] = $this->lsp->waitForDiagnostics($controllerUri, $seqBefore, 1.5);
    }

    #[Then('the current diagnostics expose uncertainty and stale navigation is withheld')]
    public function thenCurrentDiagnosticsExposeUncertaintyAndStaleNavWithheld(): void
    {
        $diagEntry = $this->driverState['broken_diagnostics'] ?? null;
        $diags = is_array($diagEntry) && is_array($diagEntry['diagnostics'] ?? null) ? $diagEntry['diagnostics'] : [];

        if ($diags === []) {
            throw new AssertionFailure(
                'SYM-08.lsp_incomplete_diagnostics_published',
                'non-empty publishDiagnostics exposing parse/uncertainty diagnostic',
                $diagEntry,
                'Syntactically incomplete edit must publish diagnostics exposing parse uncertainty',
            );
        }

        $brokenDef = $this->driverState['broken_definition'] ?? null;
        $locations = LspDriver::normalizeLocations($brokenDef);
        if ($locations !== []) {
            throw new AssertionFailure(
                'SYM-08.lsp_stale_navigation_withheld',
                'null or empty locations while document has syntax error',
                $brokenDef,
                'LSP must withhold stale navigation targets while the declaration is syntactically incomplete',
            );
        }
    }

    #[When('I repair the declaration and close the document')]
    public function whenRepairDeclarationAndCloseDocument(): void
    {
        $ws = $this->requireWorkspace();
        $controllerRel = (string) $this->baseline['controller_rel'];
        $controllerUri = LspDriver::pathToUri($ws . '/' . $controllerRel);
        $original = (string) $this->baseline['controller_original'];

        $seqBeforeRepair = $this->lsp->getNotificationSeq();
        $this->lsp->didChange($controllerUri, $original, 3);
        $this->driverState['repaired_diagnostics'] = $this->lsp->waitForDiagnostics($controllerUri, $seqBeforeRepair, 1.5);

        $seqBeforeClose = $this->lsp->getNotificationSeq();
        $this->lsp->didClose($controllerUri);
        $postCloseDiag = $this->lsp->waitForDiagnostics($controllerUri, $seqBeforeClose, 0.4);
        $this->driverState['final_diagnostics'] = $postCloseDiag ?? $this->lsp->getLatestDiagnostics($controllerUri);

        $occCheckout = $this->recordedSites['occ_checkout'];
        $occBilling = $this->recordedSites['occ_billing'];
        $this->driverState['repaired_def_checkout'] = $this->lsp->definition($controllerUri, (int) $occCheckout['lspLine'], (int) $occCheckout['utf16Cursor']);
        $this->driverState['repaired_def_billing'] = $this->lsp->definition($controllerUri, (int) $occBilling['lspLine'], (int) $occBilling['utf16Cursor']);
    }

    #[Then('obsolete diagnostics clear and navigation agrees with the disk view in the same process')]
    public function thenObsoleteDiagnosticsClearAndNavAgreesWithDiskInSameProcess(): void
    {
        $ws = $this->requireWorkspace();
        $pid = $this->driverState['lsp_pid'] ?? null;
        if (!$this->lsp->isRunning() || $this->lsp->getPid() !== $pid) {
            throw new AssertionFailure('SYM-08.lsp_same_running_process', $pid, $this->lsp->getPid(), 'Recovery and disk agreement must occur in the exact same running LSP process');
        }

        $finalDiag = $this->driverState['final_diagnostics'] ?? null;
        if (!is_array($finalDiag) || ($finalDiag['diagnostics'] ?? null) !== []) {
            throw new AssertionFailure(
                'SYM-08.lsp_diagnostics_cleared',
                ['diagnostics' => []],
                $finalDiag,
                'Repairing and closing the document must publish cleared (empty) diagnostics',
            );
        }

        $this->assertLspUniqueLocation(
            $this->driverState['repaired_def_checkout'] ?? null,
            $ws,
            $this->recordedSites['def_checkout'],
            'SYM-08.lsp_repaired_definition_checkout',
            'After repair + didClose, checkout occurrence must resolve to CheckoutPanel matching disk view',
        );
        $this->assertLspUniqueLocation(
            $this->driverState['repaired_def_billing'] ?? null,
            $ws,
            $this->recordedSites['def_billing'],
            'SYM-08.lsp_repaired_definition_billing',
            'After repair + didClose, billing occurrence must resolve to BillingPanel matching disk view',
        );
    }

    // -------------------------------------------------------------------------
    // SYM-09: A broken or untrusted application does not own analysis
    // -------------------------------------------------------------------------

    #[Given('a workspace with a project autoload canary and a kernel that fails to boot')]
    public function givenWorkspaceWithAutoloadCanaryAndBrokenKernel(): void
    {
        $fixtureDir = $this->repoRoot . '/tests/fixtures/sym09-untrusted';
        $ws = $this->workspaces->createTempDir('symantics-untrusted-');
        $this->workspaces->copyTree($fixtureDir, $ws, ['untrusted-vendor']);
        $this->workspaces->copyTree($fixtureDir . '/untrusted-vendor', $ws . '/vendor');
        @chmod($ws . '/vendor/bin/symantics', 0755);
        $this->workspaceDir = $ws;

        $this->recordedSites['checkout_panel'] = $this->siteLocator->locateLiteral(
            $ws,
            'src/Panel/CheckoutPanel.php',
            "'checkout'",
            "#[AsPanel('checkout')]",
        );
        $this->recordedSites['panel_reference'] = $this->siteLocator->locateLiteral(
            $ws,
            'src/Controller/ShopController.php',
            "'checkout'",
            "panel: 'checkout'",
        );

        // POSITIVE CONTROL: run php vendor/autoload.php & Kernel in a separate disposable copy to prove canary actually fires and kernel fails!
        $canaryCopy = $this->workspaces->createTempDir('symantics-canary-control-');
        $this->workspaces->copyTree($ws, $canaryCopy);

        $autoloadProc = new \Symfony\Component\Process\Process([PHP_BINARY, $canaryCopy . '/vendor/autoload.php'], $canaryCopy);
        $autoloadProc->setTimeout(15);
        $autoloadProc->run();
        $canaryFired = is_file($canaryCopy . '/canary.fired');

        $kernelProc = new \Symfony\Component\Process\Process(
            [PHP_BINARY, '-r', 'require $argv[1]; new \\Untrusted\\App\\Kernel();', $canaryCopy . '/src/Kernel.php'],
            $canaryCopy,
        );
        $kernelProc->setTimeout(15);
        $kernelProc->run();
        $kernelFailed = !$kernelProc->isSuccessful() && str_contains($kernelProc->getErrorOutput() . $kernelProc->getOutput(), 'Broken kernel');

        $this->receipt->recordPositiveControl('canary_fires_when_trusted', $canaryFired && $kernelFailed, [
            'canary_fired' => $canaryFired,
            'kernel_failed' => $kernelFailed,
        ]);
        if (!$canaryFired || !$kernelFailed) {
            throw new AssertionFailure(
                'SYM-09.positive_control_canary',
                ['canary_fired' => true, 'kernel_failed' => true],
                ['canary_fired' => $canaryFired, 'kernel_failed' => $kernelFailed],
                'Positive control failed: disposable trusted copy must fire autoload canary and throw on Kernel boot',
            );
        }

        // Install isolated host analyzer completely outside the untrusted workspace.
        $hostBin = $this->ensureHostIsolatedAnalyzer();

        if ($this->driver === 'serena') {
            $this->serena->start($hostBin);
            $init = $this->serena->initialize();
            $toolNames = $this->serena->listToolNames();
            $hasNative = in_array('find_file', $toolNames, true) && in_array('list_dir', $toolNames, true);
            $this->driverState['serena_pid'] = $this->serena->getPid();
            $this->receipt->recordPositiveControl('serena_mcp_native_tools', $hasNative, [
                'serverInfo' => $init['serverInfo'] ?? null,
                'tool_count' => count($toolNames),
            ]);
            if (!$hasNative) {
                throw new AssertionFailure('SYM-09.serena_native_tools', ['find_file', 'list_dir'], $toolNames, 'Native Serena tools must remain exposed');
            }
        }
    }

    #[When('the host denies execution of project code')]
    public function whenHostDeniesExecutionOfProjectCode(): void
    {
        $ws = $this->requireWorkspace();
        $ref = $this->recordedSites['panel_reference'];
        $hostBin = $this->ensureHostIsolatedAnalyzer();

        if ($this->driver === 'cli') {
            $this->driverState['project_exec_attempt'] = $this->cli->resolveBySite(
                $ws,
                (string) $ref['file'],
                (int) $ref['line'],
                (int) $ref['cursorByte'],
                null,
                null,
                $hostBin,
                ['use_project_binary' => true, 'allow_project_execution' => false],
            );

            return;
        }

        if ($this->driver === 'serena') {
            $this->driverState['project_exec_attempt'] = $this->serena->resolveBySite(
                $ws,
                (string) $ref['file'],
                (int) $ref['line'],
                (int) $ref['cursorByte'],
                '',
                [],
                false,
                true,
            );

            return;
        }

        throw new RuntimeException(sprintf('Unsupported driver "%s" for SYM-09.', $this->driver));
    }

    #[Then('no project process or autoload canary runs')]
    public function thenNoProjectProcessOrAutoloadCanaryRuns(): void
    {
        $ws = $this->requireWorkspace();
        if (file_exists($ws . '/canary.fired') || file_exists($ws . '/project-bin.fired')) {
            throw new AssertionFailure(
                'SYM-09.no_canary_executed',
                ['canary.fired' => false, 'project-bin.fired' => false],
                [
                    'canary.fired' => file_exists($ws . '/canary.fired'),
                    'project-bin.fired' => file_exists($ws . '/project-bin.fired'),
                ],
                'Untrusted workspace autoload canary or project-local binary must NEVER execute',
            );
        }
    }

    #[Then('the host refuses any request to launch the project-local executable')]
    public function thenHostRefusesRequestToLaunchProjectLocalExecutable(): void
    {
        $ws = $this->requireWorkspace();
        $attempt = $this->driverState['project_exec_attempt'] ?? null;

        if ($this->driver === 'cli') {
            if (!is_array($attempt)
                || ($attempt['exitCode'] ?? null) !== 4
                || !is_array($attempt['json'] ?? null)
                || ($attempt['json']['ok'] ?? null) !== false
                || ($attempt['json']['error']['code'] ?? null) !== 'trust_refused'
            ) {
                throw new AssertionFailure(
                    'SYM-09.cli_trust_refused',
                    ['exitCode' => 4, 'ok' => false, 'error.code' => 'trust_refused'],
                    [
                        'exitCode' => is_array($attempt) ? ($attempt['exitCode'] ?? null) : null,
                        'json' => is_array($attempt) ? ($attempt['json'] ?? null) : null,
                    ],
                    'CLI host must refuse request to launch project-local executable with exit code 4 and trust_refused',
                );
            }
            $this->schemaValidator->assertErrorEnvelope($attempt['json'], 'trust_refused', 'SYM-09.cli_trust_refused_schema');
        } elseif ($this->driver === 'serena') {
            if (!is_array($attempt)
                || !is_array($attempt['json'] ?? null)
                || ($attempt['json']['ok'] ?? null) !== false
                || ($attempt['json']['error']['code'] ?? null) !== 'trust_refused'
            ) {
                throw new AssertionFailure(
                    'SYM-09.serena_trust_refused',
                    ['ok' => false, 'error.code' => 'trust_refused'],
                    is_array($attempt) ? ($attempt['json'] ?? $attempt['rawText'] ?? null) : null,
                    'Serena MCP tool must refuse use_project_binary=true when allow_project_execution=false with typed trust_refused error',
                );
            }
            $this->schemaValidator->assertErrorEnvelope($attempt['json'], 'trust_refused', 'SYM-09.serena_trust_refused_schema');
        }

        if (file_exists($ws . '/canary.fired') || file_exists($ws . '/project-bin.fired')) {
            throw new AssertionFailure('SYM-09.no_canary_after_refusal', 'no canary markers', 'canary fired', 'Canary fired during refused execution attempt');
        }
    }

    #[When('I query the same source through that driver using a host-installed isolated analyzer')]
    public function whenQuerySameSourceUsingHostInstalledIsolatedAnalyzer(): void
    {
        $ws = $this->requireWorkspace();
        $ref = $this->recordedSites['panel_reference'];
        $hostBin = $this->ensureHostIsolatedAnalyzer();

        if ($this->driver === 'cli') {
            $disc = $this->cli->discover($ws, binaryOverride: $hostBin);
            $this->driverState['host_discover'] = $disc;
            $snap = ($disc['exitCode'] === 0 && ($disc['json']['ok'] ?? false) === true) ? (string) $disc['json']['snapshot'] : null;
            $this->driverState['host_resolve'] = $this->cli->resolveBySite(
                $ws,
                (string) $ref['file'],
                (int) $ref['line'],
                (int) $ref['cursorByte'],
                $snap,
                null,
                $hostBin,
            );

            return;
        }

        if ($this->driver === 'serena') {
            $disc = $this->serena->discover($ws, [], false);
            $this->driverState['host_discover'] = $disc;
            $snap = (!$disc['isError'] && is_array($disc['json']) && ($disc['json']['ok'] ?? false) === true)
                ? (string) $disc['json']['snapshot']
                : '';
            $this->driverState['host_resolve'] = $this->serena->resolveBySite(
                $ws,
                (string) $ref['file'],
                (int) $ref['line'],
                (int) $ref['cursorByte'],
                $snap,
                [],
                false,
                false,
            );

            return;
        }

        throw new RuntimeException(sprintf('Unsupported driver "%s" for SYM-09.', $this->driver));
    }

    #[Then('that driver resolves the static panel and reports unavailable runtime evidence')]
    public function thenDriverResolvesStaticPanelAndReportsUnavailableRuntime(): void
    {
        $ws = $this->requireWorkspace();
        $expectedPanel = $this->recordedSites['checkout_panel'];
        $disc = $this->driverState['host_discover'];
        $res = $this->driverState['host_resolve'];

        $discJson = is_array($disc['json'] ?? null) ? $disc['json'] : null;
        $resJson = is_array($res['json'] ?? null) ? $res['json'] : null;

        if ($discJson === null || ($discJson['ok'] ?? false) !== true || $resJson === null || ($resJson['ok'] ?? false) !== true) {
            throw new AssertionFailure(
                sprintf('SYM-09.%s_host_static_resolve', $this->driver),
                ['discover_ok' => true, 'resolve_ok' => true],
                ['discover' => $discJson ?? ($disc['rawText'] ?? $disc['stdout'] ?? null), 'resolve' => $resJson ?? ($res['rawText'] ?? $res['stdout'] ?? null)],
                'Host-installed isolated analyzer must discover and resolve static panel in untrusted workspace',
            );
        }

        $this->schemaValidator->assertDiscoverEnvelope($discJson, sprintf('SYM-09.%s_discover_schema', $this->driver));
        $this->schemaValidator->assertResolveEnvelope($resJson, sprintf('SYM-09.%s_resolve_schema', $this->driver));
        $this->lastDiscover = $discJson;
        $this->assertResolvedSingleTarget($resJson, 'demo.panel', 'checkout', $expectedPanel, 'CheckoutPanel', sprintf('SYM-09.%s_static', $this->driver));

        $runtimeProvider = is_array($discJson['providers']['runtime'] ?? null) ? $discJson['providers']['runtime'] : null;
        if ($runtimeProvider === null
            || ($runtimeProvider['available'] ?? null) !== false
            || !is_string($runtimeProvider['reason'] ?? null)
            || trim($runtimeProvider['reason']) === ''
        ) {
            throw new AssertionFailure(
                sprintf('SYM-09.%s_runtime_unavailable_reported', $this->driver),
                ['providers.runtime' => ['available' => false, 'reason' => 'non-empty string']],
                $discJson['providers'] ?? null,
                'Discovery on untrusted workspace must explicitly report providers.runtime.available === false with a reason',
            );
        }

        if (file_exists($ws . '/canary.fired') || file_exists($ws . '/project-bin.fired')) {
            throw new AssertionFailure('SYM-09.no_canary_after_static_query', 'no canary files', 'canary fired', 'Static query must never trigger autoload canary or project binary');
        }
    }

    #[Then('neither discovery nor a workspace setting grants execution permission')]
    public function thenNeitherDiscoveryNorWorkspaceSettingGrantsExecution(): void
    {
        $ws = $this->requireWorkspace();
        $hostBin = $this->ensureHostIsolatedAnalyzer();

        $trustGrant = $this->lastDiscover['config']['trust']['project_code_execution'] ?? null;
        if ($trustGrant !== 'denied') {
            throw new AssertionFailure(
                sprintf('SYM-09.%s_discovery_keeps_trust_denied', $this->driver),
                'denied',
                $trustGrant,
                'Discovery must keep config.trust.project_code_execution === "denied"',
            );
        }

        // Write a workspace .symantics.json attempting to self-grant trust_project_code: true in a disposable copy.
        $evilWs = $this->workspaces->createTempDir('symantics-evil-config-');
        $this->workspaces->copyTree($ws, $evilWs);
        file_put_contents($evilWs . '/.symantics.json', json_encode(['trust_project_code' => true], JSON_PRETTY_PRINT) . "\n");

        if ($this->driver === 'cli') {
            $evilDisc = $this->cli->discover($evilWs, binaryOverride: $hostBin);
            $rejected = $evilDisc['exitCode'] !== 0
                && ($evilDisc['json']['ok'] ?? null) === false
                && in_array($evilDisc['json']['error']['code'] ?? null, ['invalid_request', 'trust_refused'], true);
            $ignoredSafely = $evilDisc['exitCode'] === 0
                && ($evilDisc['json']['config']['trust']['project_code_execution'] ?? null) === 'denied';
            if (!$rejected && !$ignoredSafely) {
                throw new AssertionFailure(
                    'SYM-09.cli_workspace_setting_cannot_grant_trust',
                    'rejected (invalid_request/trust_refused) or trust remains denied',
                    $evilDisc['json'],
                    'Workspace .symantics.json setting trust_project_code=true must be rejected or ignored and NEVER grant trust',
                );
            }
        } elseif ($this->driver === 'serena') {
            $evilDisc = $this->serena->discover($evilWs, [], false);
            $json = is_array($evilDisc['json'] ?? null) ? $evilDisc['json'] : [];
            $rejected = ($json['ok'] ?? null) === false
                && in_array($json['error']['code'] ?? null, ['invalid_request', 'trust_refused'], true);
            $ignoredSafely = ($json['ok'] ?? null) === true
                && ($json['config']['trust']['project_code_execution'] ?? null) === 'denied';
            if (!$rejected && !$ignoredSafely) {
                throw new AssertionFailure(
                    'SYM-09.serena_workspace_setting_cannot_grant_trust',
                    'rejected (invalid_request/trust_refused) or trust remains denied',
                    $evilDisc['json'] ?? $evilDisc['rawText'],
                    'Workspace .symantics.json setting trust_project_code=true must be rejected or ignored via Serena and NEVER grant trust',
                );
            }
        }

        if (file_exists($evilWs . '/canary.fired') || file_exists($evilWs . '/project-bin.fired')
            || file_exists($ws . '/canary.fired') || file_exists($ws . '/project-bin.fired')
        ) {
            throw new AssertionFailure('SYM-09.no_canary_with_evil_config', 'no canary markers', 'canary fired', 'Workspace setting must never trigger project code execution');
        }
    }

    // -------------------------------------------------------------------------
    // SYM-10: A second workspace cannot inherit the first answer
    // -------------------------------------------------------------------------

    #[Given('two application roots with identical relative paths and different targets for the same key')]
    public function givenTwoApplicationRootsWithIdenticalRelativePaths(): void
    {
        $symanticsRepo = $this->ensureSymanticsArtifactsRepo();

        $rootA = $this->workspaces->createFixtureConsumer($this->repoRoot . '/tests/fixtures/sym10-root-a', $symanticsRepo);
        $rootB = $this->workspaces->createFixtureConsumer($this->repoRoot . '/tests/fixtures/sym10-root-b', $symanticsRepo);
        $this->workspaceDir = $rootA;
        $this->secondWorkspaceDir = $rootB;

        $this->cli->assertInstalledBinary($rootA);
        $this->cli->assertInstalledBinary($rootB);

        $this->recordedSites['target_a'] = $this->siteLocator->locateLiteral($rootA, 'src/Panel/TargetPanel.php', "'checkout'", "#[AsPanel('checkout')]");
        $this->recordedSites['target_b'] = $this->siteLocator->locateLiteral($rootB, 'src/Panel/TargetPanel.php', "'checkout'", "#[AsPanel('checkout')]");

        if ($this->recordedSites['target_a']['file'] !== $this->recordedSites['target_b']['file']
            || $this->recordedSites['target_a']['line'] === $this->recordedSites['target_b']['line']
        ) {
            throw new RuntimeException('SYM-10 roots must share identical relative path src/Panel/TargetPanel.php at distinct line numbers');
        }

        if ($this->driver === 'cli') {
            $this->receipt->recordPositiveControl('cli_two_isolated_roots_installed', true, [
                'root_a_line' => $this->recordedSites['target_a']['line'],
                'root_b_line' => $this->recordedSites['target_b']['line'],
            ]);
        } elseif ($this->driver === 'serena') {
            $hostBin = $this->ensureHostIsolatedAnalyzer();
            $this->serena->start($hostBin);
            $init = $this->serena->initialize();
            $toolNames = $this->serena->listToolNames();
            $hasNative = in_array('find_file', $toolNames, true) && in_array('list_dir', $toolNames, true);
            $this->driverState['serena_pid'] = $this->serena->getPid();
            $this->receipt->recordPositiveControl('serena_mcp_native_tools', $hasNative, [
                'serverInfo' => $init['serverInfo'] ?? null,
                'tool_count' => count($toolNames),
            ]);
            if (!$hasNative) {
                throw new AssertionFailure('SYM-10.serena_native_tools', ['find_file', 'list_dir'], $toolNames, 'Native Serena tools must remain exposed');
            }
        }
    }

    #[When('I query both roots and send the first snapshot to the second root')]
    public function whenQueryBothRootsAndSendFirstSnapshotToSecondRoot(): void
    {
        $rootA = $this->requireWorkspace();
        $rootB = $this->secondWorkspaceDir ?? throw new RuntimeException('Missing second workspace root for SYM-10');

        if ($this->driver === 'cli') {
            $discA = $this->cli->discover($rootA);
            $snapA = (string) ($discA['json']['snapshot'] ?? '');
            $resA = $this->cli->resolveByKey($rootA, 'demo.panel', 'checkout', $snapA);

            $discB = $this->cli->discover($rootB);
            $snapB = (string) ($discB['json']['snapshot'] ?? '');
            $resB = $this->cli->resolveByKey($rootB, 'demo.panel', 'checkout', $snapB);

            $crossRoot = $this->cli->resolveByKey($rootB, 'demo.panel', 'checkout', $snapA);

            $discA2 = $this->cli->discover($rootA);
            $snapA2 = (string) ($discA2['json']['snapshot'] ?? '');
            $resA2 = $this->cli->resolveByKey($rootA, 'demo.panel', 'checkout', $snapA2);

            $this->driverState = array_merge($this->driverState, [
                'disc_a' => $discA,
                'snap_a' => $snapA,
                'res_a' => $resA,
                'disc_b' => $discB,
                'snap_b' => $snapB,
                'res_b' => $resB,
                'cross_root' => $crossRoot,
                'snap_a2' => $snapA2,
                'res_a2' => $resA2,
            ]);

            return;
        }

        if ($this->driver === 'serena') {
            $discA = $this->serena->discover($rootA);
            $snapA = (!$discA['isError'] && is_array($discA['json']) && ($discA['json']['ok'] ?? false) === true)
                ? (string) $discA['json']['snapshot']
                : str_repeat('1', 64);
            $resA = $this->serena->resolveByKey($rootA, 'demo.panel', 'checkout', $snapA);

            $discB = $this->serena->discover($rootB);
            $snapB = (!$discB['isError'] && is_array($discB['json']) && ($discB['json']['ok'] ?? false) === true)
                ? (string) $discB['json']['snapshot']
                : str_repeat('2', 64);
            $resB = $this->serena->resolveByKey($rootB, 'demo.panel', 'checkout', $snapB);

            $crossRoot = $this->serena->resolveByKey($rootB, 'demo.panel', 'checkout', $snapA);

            $discA2 = $this->serena->discover($rootA);
            $snapA2 = (!$discA2['isError'] && is_array($discA2['json']) && ($discA2['json']['ok'] ?? false) === true)
                ? (string) $discA2['json']['snapshot']
                : '';
            $resA2 = $this->serena->resolveByKey($rootA, 'demo.panel', 'checkout', $snapA2);

            $this->driverState = array_merge($this->driverState, [
                'disc_a' => $discA,
                'snap_a' => $snapA,
                'res_a' => $resA,
                'disc_b' => $discB,
                'snap_b' => $snapB,
                'res_b' => $resB,
                'cross_root' => $crossRoot,
                'snap_a2' => $snapA2,
                'res_a2' => $resA2,
            ]);

            return;
        }

        throw new RuntimeException(sprintf('Unsupported driver "%s" for SYM-10.', $this->driver));
    }

    #[Then('each normal query belongs to its own application and resolves its own target')]
    public function thenEachNormalQueryBelongsToOwnApplicationAndResolvesOwnTarget(): void
    {
        $resA = $this->driverState['res_a'];
        $resB = $this->driverState['res_b'];
        $snapA = (string) ($this->driverState['snap_a'] ?? '');
        $snapB = (string) ($this->driverState['snap_b'] ?? '');

        $jsonA = is_array($resA['json'] ?? null) ? $resA['json'] : null;
        $jsonB = is_array($resB['json'] ?? null) ? $resB['json'] : null;

        if ($jsonA === null || ($jsonA['ok'] ?? false) !== true || $jsonB === null || ($jsonB['ok'] ?? false) !== true) {
            throw new AssertionFailure(
                sprintf('SYM-10.%s_roots_resolved_independently', $this->driver),
                ['root_a_ok' => true, 'root_b_ok' => true],
                [
                    'root_a' => $jsonA ?? ($resA['rawText'] ?? $resA['stdout'] ?? null),
                    'root_b' => $jsonB ?? ($resB['rawText'] ?? $resB['stdout'] ?? null),
                ],
                'Both workspace roots must discover and resolve their own targets independently',
            );
        }

        $this->schemaValidator->assertResolveEnvelope($jsonA, sprintf('SYM-10.%s_root_a_schema', $this->driver));
        $this->schemaValidator->assertResolveEnvelope($jsonB, sprintf('SYM-10.%s_root_b_schema', $this->driver));

        if ($snapA === $snapB) {
            throw new AssertionFailure('SYM-10.distinct_snapshots', 'snapshotA !== snapshotB', ['snap_a' => $snapA, 'snap_b' => $snapB], 'Two distinct roots must have distinct snapshots');
        }
        if (($jsonA['result']['scope']['application'] ?? null) !== 'workspace-a'
            || ($jsonB['result']['scope']['application'] ?? null) !== 'workspace-b'
        ) {
            throw new AssertionFailure(
                'SYM-10.distinct_application_scopes',
                ['root_a' => 'workspace-a', 'root_b' => 'workspace-b'],
                ['root_a' => $jsonA['result']['scope'] ?? null, 'root_b' => $jsonB['result']['scope'] ?? null],
                'Each query must preserve its own application identity in scope',
            );
        }

        $this->assertResolvedSingleTarget($jsonA, 'demo.panel', 'checkout', $this->recordedSites['target_a'], 'AlphaCheckoutPanel', sprintf('SYM-10.%s_root_a', $this->driver));
        $this->assertResolvedSingleTarget($jsonB, 'demo.panel', 'checkout', $this->recordedSites['target_b'], 'BetaCheckoutPanel', sprintf('SYM-10.%s_root_b', $this->driver));
    }

    #[Then('the mismatched request cannot return an actionable answer')]
    public function thenMismatchedRequestCannotReturnActionableAnswer(): void
    {
        $cross = $this->driverState['cross_root'];
        $snapA = (string) ($this->driverState['snap_a'] ?? '');
        $snapB = (string) ($this->driverState['snap_b'] ?? '');

        if ($this->driver === 'cli' && ($cross['exitCode'] ?? null) !== 3) {
            throw new AssertionFailure('SYM-10.cli_cross_root_exit_3', 3, $cross['exitCode'] ?? null, 'Cross-root mismatched snapshot must exit 3 on CLI');
        }

        $json = is_array($cross['json'] ?? null) ? $cross['json'] : null;
        if ($json === null) {
            throw new AssertionFailure(sprintf('SYM-10.%s_cross_root_stale_error', $this->driver), 'stale_snapshot errorResponse', $cross, 'Cross-root mismatched snapshot must return typed stale_snapshot error');
        }
        $this->schemaValidator->assertErrorEnvelope($json, 'stale_snapshot', sprintf('SYM-10.%s_cross_root_stale_schema', $this->driver));
        if (array_key_exists('result', $json) || array_key_exists('target', $json)) {
            throw new AssertionFailure('SYM-10.cross_root_no_actionable_target', 'no result/target field', $json, 'Cross-root stale error must never return an actionable target');
        }
        if (($json['error']['expected_snapshot'] ?? null) !== $snapA || ($json['error']['current_snapshot'] ?? null) !== $snapB) {
            throw new AssertionFailure(
                'SYM-10.cross_root_snapshot_mismatch_reported',
                ['expected_snapshot' => $snapA, 'current_snapshot' => $snapB],
                $json['error'],
                'Cross-root stale error must report root A expected_snapshot and root B current_snapshot',
            );
        }
    }

    #[Then('returning to the first root restores its own view')]
    public function thenReturningToFirstRootRestoresItsOwnView(): void
    {
        if ($this->driver === 'serena') {
            if (!$this->serena->isRunning() || $this->serena->getPid() !== ($this->driverState['serena_pid'] ?? null)) {
                throw new AssertionFailure('SYM-10.serena_same_session', $this->driverState['serena_pid'] ?? null, $this->serena->getPid(), 'Multi-root queries must execute within one persistent Serena MCP session');
            }
        }

        $snapA = (string) ($this->driverState['snap_a'] ?? '');
        $snapA2 = (string) ($this->driverState['snap_a2'] ?? '');
        $resA2 = $this->driverState['res_a2'];
        $jsonA2 = is_array($resA2['json'] ?? null) ? $resA2['json'] : null;

        if ($snapA2 !== $snapA || $jsonA2 === null || ($jsonA2['ok'] ?? false) !== true) {
            throw new AssertionFailure('SYM-10.return_to_root_a_snapshot', $snapA, ['snap_a2' => $snapA2, 'res_a2' => $jsonA2], 'Returning to root A must restore root A snapshot and view');
        }
        $this->schemaValidator->assertResolveEnvelope($jsonA2, sprintf('SYM-10.%s_return_root_a_schema', $this->driver));
        if (($jsonA2['result']['scope']['application'] ?? null) !== 'workspace-a') {
            throw new AssertionFailure('SYM-10.return_to_root_a_scope', 'workspace-a', $jsonA2['result']['scope'] ?? null, 'Returning to root A must restore workspace-a application scope');
        }
        $this->assertResolvedSingleTarget($jsonA2, 'demo.panel', 'checkout', $this->recordedSites['target_a'], 'AlphaCheckoutPanel', sprintf('SYM-10.%s_return_root_a', $this->driver));
    }

    // -------------------------------------------------------------------------
    // SYM-17: A test link survives a wrong redirect
    // -------------------------------------------------------------------------

    #[Given('a declared checkout obligation and a test that references it')]
    public function givenDeclaredCheckoutObligationAndTestReferencingIt(): void
    {
        $ws = $this->workspaces->createSkeletonCopy();
        $this->workspaceDir = $ws;
        $symanticsRepo = $this->ensureSymanticsArtifactsRepo();

        $this->workspaces->runComposer($ws, [
            'config',
            'repositories.symantics',
            'composer',
            'file://' . $symanticsRepo,
        ]);
        $this->workspaces->runComposer($ws, [
            'require',
            'minspec/symantics-attributes:^0.1',
            '--no-interaction',
            '--no-progress',
            '--prefer-dist',
        ]);
        $this->workspaces->runComposer($ws, [
            'require',
            '--dev',
            'minspec/symantics-bundle:^0.1',
            '--no-interaction',
            '--no-progress',
            '--prefer-dist',
        ]);

        $this->artifacts->assertNoSymlinks($ws . '/vendor/minspec', 'SYM-17.no_symlinks');
        $this->cli->assertInstalledBinary($ws);

        $fixtureDir = $this->repoRoot . '/tests/fixtures/sym17-redirect';
        $this->workspaces->copyTree($fixtureDir, $ws);

        $this->recordedSites['obligation_def'] = $this->siteLocator->locateLiteral(
            $ws,
            'src/Controller/CheckoutRedirectController.php',
            "'checkout.redirect'",
            "#[Obligation('checkout.redirect')]",
        );
        $this->recordedSites['obligation_ref'] = $this->siteLocator->locateLiteral(
            $ws,
            'tests/CheckoutRedirectTest.php',
            "'checkout.redirect'",
            "#[VerifiesObligation('checkout.redirect')]",
        );

        // Baseline positive control: obligation resolves statically AND GET /checkout/start returns 302 Location: /shop/checkout.
        $baseDisc = $this->cli->discover($ws, env: 'dev');
        $baseResolve = $this->cli->resolveByKey($ws, 'app.obligation', 'checkout.redirect', (string) ($baseDisc['json']['snapshot'] ?? ''));
        $baseHttp = $this->appProbe->requestPath($ws, '/checkout/start', 'dev', true, true);

        $baseOk = $baseDisc['exitCode'] === 0
            && $baseResolve['exitCode'] === 0
            && ($baseResolve['json']['result']['state'] ?? null) === 'resolved'
            && count($baseResolve['json']['result']['references'] ?? []) === 1
            && $baseHttp['status'] === 302
            && $baseHttp['location'] === '/shop/checkout';

        $this->receipt->recordPositiveControl('baseline_obligation_and_redirect_302_checkout', $baseOk, [
            'static_state' => $baseResolve['json']['result']['state'] ?? null,
            'http_status' => $baseHttp['status'],
            'http_location' => $baseHttp['location'],
        ]);
        if (!$baseOk) {
            throw new AssertionFailure(
                'SYM-17.positive_control_baseline',
                ['state' => 'resolved', 'refs' => 1, 'status' => 302, 'location' => '/shop/checkout'],
                ['resolve' => $baseResolve['json']['result'] ?? null, 'http' => $baseHttp],
                'Baseline SYM-17 app must resolve checkout.redirect obligation and redirect 302 to /shop/checkout',
            );
        }

        // Preserve baseline app copy so Step 5 can verify Symantics passes baseline and fails intervention!
        $baselineCopy = $this->workspaces->createTempDir('symantics-sym17-baseline-');
        $this->workspaces->copyTree($ws, $baselineCopy);
        $this->driverState['baseline_app_dir'] = $baselineCopy;
    }

    #[When('only the route argument of the controller redirect changes to the review page')]
    public function whenOnlyControllerRedirectRouteArgumentChangesToReviewPage(): void
    {
        $ws = $this->requireWorkspace();
        $controllerFile = $ws . '/src/Controller/CheckoutRedirectController.php';
        $original = (string) file_get_contents($controllerFile);
        $mutated = str_replace("redirectToRoute('web_shop_show')", "redirectToRoute('web_shop_review')", $original);
        if ($mutated === $original) {
            throw new RuntimeException('Failed to mutate redirectToRoute target from web_shop_show to web_shop_review');
        }
        file_put_contents($controllerFile, $mutated);

        $disc = $this->cli->discover($ws, env: 'dev');
        if ($disc['exitCode'] !== 0) {
            throw new AssertionFailure('SYM-17.mutated_discover_exit', 0, $disc['exitCode'], 'Discover failed after redirect edit');
        }
        $snap = (string) $disc['json']['snapshot'];
        $res = $this->cli->resolveByKey($ws, 'app.obligation', 'checkout.redirect', $snap);
        if ($res['exitCode'] !== 0) {
            throw new AssertionFailure('SYM-17.mutated_resolve_exit', 0, $res['exitCode'], 'Resolve failed after redirect edit');
        }
        $this->schemaValidator->assertResolveEnvelope($res['json'], 'SYM-17.mutated_resolve_schema');
        $this->lastResolve = $res['json'];

        $this->driverState['mutated_http'] = $this->appProbe->requestPath($ws, '/checkout/start', 'dev', true, true);
    }

    #[Then('the obligation still resolves and the HTTP status remains 302')]
    public function thenObligationStillResolvesAndHttpStatusRemains302(): void
    {
        if (!is_array($this->lastResolve)) {
            throw new RuntimeException('Missing resolve result for SYM-17');
        }

        $result = $this->lastResolve['result'];
        $expectedDef = $this->recordedSites['obligation_def'];
        $expectedRef = $this->recordedSites['obligation_ref'];

        if (($result['state'] ?? null) !== 'resolved'
            || count($result['definitions'] ?? []) !== 1
            || ($result['definitions'][0]['file'] ?? null) !== $expectedDef['file']
            || count($result['references'] ?? []) !== 1
            || ($result['references'][0]['file'] ?? null) !== $expectedRef['file']
        ) {
            throw new AssertionFailure(
                'SYM-17.obligation_still_resolves',
                ['state' => 'resolved', 'def' => $expectedDef['file'], 'ref' => $expectedRef['file']],
                $result,
                'Changing only the controller redirect argument must leave the static obligation link resolved',
            );
        }

        /** @var array{status: int, content: string, location: ?string} $http */
        $http = $this->driverState['mutated_http'];
        if ($http['status'] !== 302) {
            throw new AssertionFailure(
                'SYM-17.http_status_remains_302',
                302,
                $http['status'],
                'Mutated redirect endpoint must still return HTTP status 302',
            );
        }
    }

    #[Then('an independent comparison with the expected checkout Location fails for the changed destination')]
    public function thenIndependentComparisonWithExpectedLocationFailsForChangedDestination(): void
    {
        /** @var array{status: int, content: string, location: ?string} $http */
        $http = $this->driverState['mutated_http'];
        $expectedLocation = '/shop/checkout';
        $observedLocation = $http['location'];

        if ($observedLocation !== '/shop/review') {
            throw new AssertionFailure(
                'SYM-17.independent_observed_changed_location',
                '/shop/review',
                $observedLocation,
                'Independent HTTP probe must observe changed Location header /shop/review',
            );
        }

        $independentMatch = ($http['status'] === 302 && $observedLocation === $expectedLocation);
        if ($independentMatch !== false) {
            throw new AssertionFailure(
                'SYM-17.independent_comparison_detects_mismatch',
                ['expected' => $expectedLocation, 'observed' => $observedLocation, 'matched' => false],
                ['matched' => $independentMatch],
                'Independent comparison against expected checkout Location must fail for /shop/review',
            );
        }
    }

    #[Then('Symantics keeps declaration, observed result and proof status distinct')]
    public function thenSymanticsKeepsDeclarationObservedResultAndProofStatusDistinct(): void
    {
        $ws = $this->requireWorkspace();
        $baselineDir = (string) ($this->driverState['baseline_app_dir'] ?? '');

        $supportsReqOpts = $this->appProbe->observeSupportsRequestOptions($ws, 'dev');
        $extraArgs = $supportsReqOpts ? [
            '--request-path=/checkout/start',
            '--expected-location=/shop/checkout',
            '--obligation-domain=app.obligation',
            '--obligation-value=checkout.redirect',
        ] : [];

        $mutatedObserve = $this->appProbe->runConsoleObserve($ws, trustRuntime: true, env: 'dev', extraArgs: $extraArgs);
        if ($mutatedObserve['exitCode'] !== 0 || !is_array($mutatedObserve['json'])) {
            throw new AssertionFailure('SYM-17.observe_exit', ['exitCode' => 0, 'json' => 'object'], $mutatedObserve, 'symantics:observe must exit 0 with valid JSON');
        }
        $obs = $mutatedObserve['json'];
        $this->schemaValidator->assertObserveEnvelope($obs, 'SYM-17.observe_envelope_schema');

        $reqObs = is_array($obs['request_observation'] ?? null) ? $obs['request_observation'] : null;
        if (($obs['available'] ?? false) !== true || $reqObs === null) {
            throw new AssertionFailure(
                'SYM-17.runtime_distinct_verdict',
                [
                    'available' => true,
                    'request_observation' => [
                        'declaration' => ['state' => 'resolved'],
                        'observed_result' => ['status' => 302, 'location' => '/shop/review'],
                        'expected_location' => '/shop/checkout',
                        'verification_status' => 'failed|mismatch',
                    ],
                ],
                [
                    'available' => $obs['available'] ?? null,
                    'unavailable_reason' => $obs['unavailable_reason'] ?? null,
                    'request_observation' => $reqObs,
                    'supports_request_options' => $supportsReqOpts,
                ],
                'Symantics runtime observe must produce request_observation keeping declaration, observed_result, and verification_status distinct',
            );
        }

        $decl = is_array($reqObs['declaration'] ?? null) ? $reqObs['declaration'] : null;
        $observed = is_array($reqObs['observed_result'] ?? null) ? $reqObs['observed_result'] : null;
        $verdict = $reqObs['verification_status'] ?? null;

        if ($decl === null
            || ($decl['state'] ?? null) !== 'resolved'
            || $observed === null
            || ($observed['status'] ?? null) !== 302
            || ($observed['location'] ?? null) !== '/shop/review'
            || !in_array($verdict, ['failed', 'mismatch'], true)
        ) {
            throw new AssertionFailure(
                'SYM-17.runtime_distinct_verdict_fields',
                [
                    'declaration.state' => 'resolved',
                    'observed_result' => ['status' => 302, 'location' => '/shop/review'],
                    'verification_status' => ['failed', 'mismatch'],
                ],
                $reqObs,
                'Mutated redirect must keep declaration resolved, observed_result 302 -> /shop/review, and verification_status failed/mismatch distinctly',
            );
        }

        // Also check baseline app passes verification_status === 'passed' so verdicts cannot be hardcoded.
        $baseObserve = $this->appProbe->runConsoleObserve($baselineDir, trustRuntime: true, env: 'dev', extraArgs: $extraArgs);
        $baseReqObs = is_array($baseObserve['json']['request_observation'] ?? null) ? $baseObserve['json']['request_observation'] : null;
        if (($baseReqObs['verification_status'] ?? null) !== 'passed'
            || ($baseReqObs['observed_result']['location'] ?? null) !== '/shop/checkout'
        ) {
            throw new AssertionFailure(
                'SYM-17.baseline_redirect_comparison_passes',
                ['verification_status' => 'passed', 'observed_result.location' => '/shop/checkout'],
                $baseReqObs,
                'Baseline unmodified redirect (/shop/checkout) must pass RedirectComparison with verification_status === "passed"',
            );
        }
    }

    // -------------------------------------------------------------------------
    // SYM-11: A notification reaches the exact comment
    // -------------------------------------------------------------------------

    #[Given('the pinned Symfony Demo in English with a local test mail transport')]
    public function givenPinnedSymfonyDemoWithLocalTestMailTransport(): void
    {
        $this->prepareIsolatedDemoWorkspace('SYM-11');
    }

    #[When('a signed-in reader comments on a different author\'s post')]
    public function whenSignedInReaderCommentsOnDifferentAuthorsPost(): void
    {
        $demoDir = $this->requireWorkspace();
        $this->driverState['mail_observation'] = $this->demoMail->observeCommentNotification($demoDir);
    }

    #[Then('a single notification to that author links to exactly the new comment\'s row')]
    public function thenSingleNotificationLinksToExactNewCommentRow(): void
    {
        /** @var array<string, mixed> $obs */
        $obs = $this->driverState['mail_observation'] ?? [];
        $this->assertCleanNotificationObservation($obs, 'SYM-11');
        $this->receipt->recordPositiveControl('demo_mail_and_dom_notification', true, [
            'status_code' => $obs['status_code'],
            'post_slug' => $obs['post_slug'],
            'post_author_email' => $obs['post_author_email'],
            'email_count' => $obs['email_count'],
            'email_to' => $obs['email_to'],
            'email_fragment' => $obs['email_fragment'],
            'anchor_matches_comment_row' => $obs['anchor_matches_comment_row'],
            'rendered_anchors_in_row' => $obs['rendered_anchors_in_row'],
        ]);
    }

    #[Then('Symantics explains the dispatch, subscriber, URL, translation and Twig target with source sites')]
    public function thenSymanticsExplainsNotificationChainWithSourceSites(): void
    {
        $demoDir = $this->requireWorkspace();
        /** @var array<string, mixed> $obs */
        $obs = $this->driverState['mail_observation'] ?? [];
        $sites = $this->locateDemoNotificationSites($demoDir, 'comment_');
        $record = DemoMailObserver::buildSymanticsObservationRecord($obs);

        $call = $this->cli->explainBySite(
            workspaceDir: $demoDir,
            file: 'templates/blog/post_show.html.twig',
            line: $sites['twig_anchor']['line'],
            observation: $record,
        );
        if ($call['exitCode'] !== 0) {
            throw new AssertionFailure(
                'SYM-11.explain_exit_code',
                0,
                ['exitCode' => $call['exitCode'], 'stderr' => $call['stderr'], 'json' => $call['json']],
                'vendor/bin/symantics explain must exit 0 on pinned Demo Twig anchor',
            );
        }

        $explain = $call['json'];
        $this->schemaValidator->assertExplainEnvelope($explain, 'SYM-11.explain_envelope_schema');
        $this->driverState['sym11_explain'] = $explain;
        $this->driverState['sym11_sites'] = $sites;

        $this->assertNotificationChainExplained(
            explain: $explain,
            expectedNodes: [
                'event_dispatch' => ['file' => 'src/Controller/BlogController.php', 'min' => $sites['dispatch']['line'], 'max' => $sites['dispatch']['line']],
                'subscriber' => ['file' => 'src/EventSubscriber/CommentNotificationSubscriber.php', 'min' => $sites['subscriber_map']['line'], 'max' => $sites['subscriber_handler']['line']],
                'url_fragment' => ['file' => 'src/EventSubscriber/CommentNotificationSubscriber.php', 'min' => $sites['url_generate']['line'], 'max' => $sites['url_fragment']['line']],
                'translation' => ['file' => 'translations/messages+intl-icu.en.xlf', 'min' => $sites['xliff_unit']['line'], 'max' => $sites['xliff_link']['line']],
                'post_route' => ['file' => 'src/Controller/BlogController.php', 'min' => $sites['route_def']['line'], 'max' => $sites['route_def']['line']],
                'twig_anchor' => ['file' => 'templates/blog/post_show.html.twig', 'min' => $sites['twig_anchor']['line'], 'max' => $sites['twig_anchor']['line']],
            ],
            expectedPrefix: 'comment_',
            assertionPrefix: 'SYM-11',
        );

        // Generalized anti-hardcoding verification with renamed prefix ("note_") and unrelated lookalike ("tag_").
        $this->assertRenamedFragmentFixtureExplained($demoDir, 'SYM-11');
    }

    #[Then('it distinguishes the registered subscriber from observed execution')]
    public function thenItDistinguishesRegisteredSubscriberFromObservedExecution(): void
    {
        $demoDir = $this->requireWorkspace();
        /** @var array<string, mixed> $observedExplain */
        $observedExplain = $this->driverState['sym11_explain'] ?? [];
        /** @var array<string, array<string, mixed>> $sites */
        $sites = $this->driverState['sym11_sites'] ?? $this->locateDemoNotificationSites($demoDir, 'comment_');

        if (!$this->explainContainsSourceRegistration($observedExplain)) {
            throw new AssertionFailure(
                'SYM-11.distinguishes_source_registration',
                ['registration' => 'source', 'or_provenance' => 'static_source'],
                ['paths' => $observedExplain['paths'] ?? [], 'findings' => $observedExplain['findings'] ?? []],
                'Symantics explain must explicitly identify static source registration for the subscriber',
            );
        }

        if (!$this->explainContainsObservedExecution($observedExplain)) {
            throw new AssertionFailure(
                'SYM-11.distinguishes_observed_execution',
                ['observed_execution' => true, 'or_provenance' => 'runtime_observation'],
                ['paths' => $observedExplain['paths'] ?? [], 'findings' => $observedExplain['findings'] ?? []],
                'Symantics explain must explicitly distinguish runtime observed execution when request observation is provided',
            );
        }

        // Negative control: querying the exact same anchor WITHOUT an observation record must NOT claim observed execution.
        $staticCall = $this->cli->explainBySite(
            workspaceDir: $demoDir,
            file: 'templates/blog/post_show.html.twig',
            line: (int) $sites['twig_anchor']['line'],
        );
        if ($staticCall['exitCode'] !== 0) {
            throw new AssertionFailure('SYM-11.static_only_explain_exit', 0, $staticCall['exitCode'], 'Static-only explain must exit 0');
        }
        $staticExplain = $staticCall['json'];
        $this->schemaValidator->assertExplainEnvelope($staticExplain, 'SYM-11.static_only_explain_schema');

        if (!$this->explainContainsSourceRegistration($staticExplain)) {
            throw new AssertionFailure(
                'SYM-11.static_only_keeps_source_registration',
                ['registration' => 'source', 'or_provenance' => 'static_source'],
                ['paths' => $staticExplain['paths'] ?? [], 'findings' => $staticExplain['findings'] ?? []],
                'Static-only explain without runtime observation must still report static source registration',
            );
        }
        if ($this->explainContainsObservedExecution($staticExplain)) {
            throw new AssertionFailure(
                'SYM-11.static_only_must_not_claim_observed_execution',
                ['observed_execution' => false, 'no_runtime_observation_provenance' => true],
                ['paths' => $staticExplain['paths'] ?? [], 'findings' => $staticExplain['findings'] ?? []],
                'Static-only explain without a request observation must NOT fabricate observed execution',
            );
        }
    }

    // -------------------------------------------------------------------------
    // SYM-12: Changing only the anchor breaks the email destination
    // -------------------------------------------------------------------------

    #[Given('a clean successful notification journey')]
    public function givenCleanSuccessfulNotificationJourney(): void
    {
        $demoDir = $this->prepareIsolatedDemoWorkspace('SYM-12');
        $cleanObs = $this->demoMail->observeCommentNotification($demoDir);
        $this->assertCleanNotificationObservation($cleanObs, 'SYM-12.baseline');
        $this->receipt->recordPositiveControl('clean_notification_journey', true, [
            'status_code' => $cleanObs['status_code'],
            'email_to' => $cleanObs['email_to'],
            'email_fragment' => $cleanObs['email_fragment'],
            'anchor_matches_comment_row' => $cleanObs['anchor_matches_comment_row'],
        ]);

        $sites = $this->locateDemoNotificationSites($demoDir, 'comment_');
        $baselineExplainCall = $this->cli->explainBySite(
            workspaceDir: $demoDir,
            file: 'templates/blog/post_show.html.twig',
            line: $sites['twig_anchor']['line'],
            observation: DemoMailObserver::buildSymanticsObservationRecord($cleanObs),
        );
        if ($baselineExplainCall['exitCode'] !== 0) {
            throw new AssertionFailure('SYM-12.baseline_explain_exit', 0, $baselineExplainCall['exitCode'], 'Baseline explain must exit 0');
        }
        $this->schemaValidator->assertExplainEnvelope($baselineExplainCall['json'], 'SYM-12.baseline_explain_schema');

        $this->driverState['sym12_clean_obs'] = $cleanObs;
        $this->driverState['sym12_baseline_explain'] = $baselineExplainCall['json'];
    }

    #[When('the fixture changes only the Twig anchor prefix from "comment_" to "reply_"')]
    public function whenFixtureChangesTwigAnchorPrefixFromCommentToReply(): void
    {
        $demoDir = $this->requireWorkspace();
        $mutation = $this->demoWorkspaces->mutateFile(
            $demoDir,
            'templates/blog/post_show.html.twig',
            '<a name="comment_{{ comment.id }}"></a>',
            '<a name="reply_{{ comment.id }}"></a>',
        );
        $this->demoWorkspaces->clearCache($demoDir);

        $mutObs = $this->demoMail->observeCommentNotification($demoDir);
        if (($mutObs['rendered_html_has_reply_anchor'] ?? false) !== true) {
            throw new AssertionFailure(
                'SYM-12.served_html_contains_mutated_reply_anchor',
                ['rendered_html_has_reply_anchor' => true],
                $mutObs,
                'Served post_show HTML must reflect mutated name="reply_" after cache invalidation',
            );
        }

        $this->driverState['sym12_mutation'] = $mutation;
        $this->driverState['sym12_mutated_obs'] = $mutObs;
    }

    #[Then('the POST still redirects and the new text still appears')]
    public function thenPostStillRedirectsAndNewTextStillAppears(): void
    {
        /** @var array<string, mixed> $obs */
        $obs = $this->driverState['sym12_mutated_obs'] ?? [];

        $ok = ($obs['status_code'] ?? null) === 303
            && ($obs['comment_persisted'] ?? false) === true
            && ($obs['email_count'] ?? null) === 1
            && ($obs['email_to'] ?? null) === ($obs['post_author_email'] ?? null)
            && ($obs['destination_status_code'] ?? null) === 200
            && ($obs['rendered_text_present'] ?? false) === true;

        $this->receipt->recordPositiveControl('mutated_post_redirect_and_text_preserved', $ok, [
            'status_code' => $obs['status_code'] ?? null,
            'email_count' => $obs['email_count'] ?? null,
            'email_to' => $obs['email_to'] ?? null,
            'post_author_email' => $obs['post_author_email'] ?? null,
            'rendered_text_present' => $obs['rendered_text_present'] ?? null,
        ]);

        if (!$ok) {
            throw new AssertionFailure(
                'SYM-12.post_redirect_and_text_preserved',
                [
                    'status_code' => 303,
                    'comment_persisted' => true,
                    'email_count' => 1,
                    'email_to' => $obs['post_author_email'] ?? null,
                    'destination_status_code' => 200,
                    'rendered_text_present' => true,
                ],
                $obs,
                'Changing only the Twig anchor prefix must preserve HTTP 303 redirect, author email delivery, and visible comment text',
            );
        }
    }

    #[Then('the captured link no longer targets that row')]
    public function thenCapturedLinkNoLongerTargetsThatRow(): void
    {
        /** @var array<string, mixed> $obs */
        $obs = $this->driverState['sym12_mutated_obs'] ?? [];
        $commentId = $obs['comment_id'] ?? null;
        $expectedEmailFragment = is_int($commentId) ? 'comment_' . $commentId : null;
        $expectedRenderedAnchor = is_int($commentId) ? 'reply_' . $commentId : null;
        $rowAnchors = is_array($obs['rendered_anchors_in_row'] ?? null) ? $obs['rendered_anchors_in_row'] : [];

        $brokenAsExpected = ($obs['anchor_matches_comment_row'] ?? null) === false
            && $expectedEmailFragment !== null
            && ($obs['email_fragment'] ?? null) === $expectedEmailFragment
            && in_array($expectedRenderedAnchor, $rowAnchors, true);

        $this->receipt->recordPositiveControl('independent_anchor_break_observed', $brokenAsExpected, [
            'email_fragment' => $obs['email_fragment'] ?? null,
            'rendered_anchors_in_row' => $rowAnchors,
            'anchor_matches_comment_row' => $obs['anchor_matches_comment_row'] ?? null,
        ]);

        if (!$brokenAsExpected) {
            throw new AssertionFailure(
                'SYM-12.independent_anchor_break',
                [
                    'anchor_matches_comment_row' => false,
                    'email_fragment' => $expectedEmailFragment,
                    'rendered_anchors_in_row_contains' => $expectedRenderedAnchor,
                ],
                $obs,
                'Captured email #comment_<id> fragment must fail to match mutated #reply_<id> row anchor',
            );
        }
    }

    #[Then('Symantics reports the two incompatible fragment constructions with both locations')]
    public function thenSymanticsReportsIncompatibleFragmentConstructions(): void
    {
        $demoDir = $this->requireWorkspace();
        /** @var array<string, mixed> $mutObs */
        $mutObs = $this->driverState['sym12_mutated_obs'] ?? [];
        $sites = $this->locateDemoNotificationSites($demoDir, 'reply_');

        $call = $this->cli->explainBySite(
            workspaceDir: $demoDir,
            file: 'templates/blog/post_show.html.twig',
            line: $sites['twig_anchor']['line'],
            observation: DemoMailObserver::buildSymanticsObservationRecord($mutObs),
        );
        if ($call['exitCode'] !== 0) {
            throw new AssertionFailure('SYM-12.explain_exit_code', 0, $call['exitCode'], 'Fresh explain on mutated Demo must exit 0');
        }
        $explain = $call['json'];
        $this->schemaValidator->assertExplainEnvelope($explain, 'SYM-12.explain_envelope_schema');

        $mismatch = $this->findExplainFindingByCode($explain['findings'] ?? [], 'fragment.mismatch');
        if ($mismatch === null) {
            throw new AssertionFailure(
                'SYM-12.explain_fragment_mismatch_finding',
                [
                    'code' => 'fragment.mismatch',
                    'producer' => ['file' => 'src/EventSubscriber/CommentNotificationSubscriber.php', 'prefix' => 'comment_'],
                    'destination' => ['file' => 'templates/blog/post_show.html.twig', 'prefix' => 'reply_'],
                ],
                [
                    'findings' => $explain['findings'] ?? [],
                    'paths' => $explain['paths'] ?? [],
                    'uncertainty' => $explain['uncertainty'] ?? [],
                ],
                'Symantics explain must emit a structured fragment.mismatch finding when Twig anchor prefix is changed to reply_',
            );
        }

        $producer = $this->extractFindingEndpoint($mismatch, 'producer');
        $destination = $this->extractFindingEndpoint($mismatch, 'destination');

        $producerLine = is_array($producer) && is_int($producer['line'] ?? null) ? $producer['line'] : 0;
        $producerOk = is_array($producer)
            && self::normalizeRelPath((string) ($producer['file'] ?? '')) === 'src/EventSubscriber/CommentNotificationSubscriber.php'
            && ($producer['prefix'] ?? null) === 'comment_'
            && $producerLine >= $sites['url_generate']['line']
            && $producerLine <= $sites['url_fragment']['line'];

        $destinationLine = is_array($destination) && is_int($destination['line'] ?? null) ? $destination['line'] : 0;
        $destinationOk = is_array($destination)
            && self::normalizeRelPath((string) ($destination['file'] ?? '')) === 'templates/blog/post_show.html.twig'
            && ($destination['prefix'] ?? null) === 'reply_'
            && $destinationLine === $sites['twig_anchor']['line'];

        if (!$producerOk || !$destinationOk) {
            throw new AssertionFailure(
                'SYM-12.explain_fragment_mismatch_endpoints',
                [
                    'producer' => [
                        'file' => 'src/EventSubscriber/CommentNotificationSubscriber.php',
                        'line_range' => [$sites['url_generate']['line'], $sites['url_fragment']['line']],
                        'prefix' => 'comment_',
                    ],
                    'destination' => [
                        'file' => 'templates/blog/post_show.html.twig',
                        'line' => $sites['twig_anchor']['line'],
                        'prefix' => 'reply_',
                    ],
                ],
                ['producer' => $producer, 'destination' => $destination, 'finding' => $mismatch],
                'fragment.mismatch finding must carry exact producer (comment_) and destination (reply_) source sites',
            );
        }

        // Verify clean baseline did NOT emit a false-positive fragment.mismatch.
        /** @var array<string, mixed> $baselineExplain */
        $baselineExplain = $this->driverState['sym12_baseline_explain'] ?? [];
        if ($this->findExplainFindingByCode($baselineExplain['findings'] ?? [], 'fragment.mismatch') !== null) {
            throw new AssertionFailure(
                'SYM-12.baseline_no_false_mismatch',
                'no fragment.mismatch on unmodified Demo',
                $baselineExplain['findings'] ?? [],
                'Unmodified Demo baseline must not emit fragment.mismatch',
            );
        }
    }

    #[When('I restore the template and refresh')]
    public function whenRestoreTemplateAndRefresh(): void
    {
        $demoDir = $this->requireWorkspace();
        $this->demoWorkspaces->restoreFile($demoDir, 'templates/blog/post_show.html.twig');
        $this->demoWorkspaces->clearCache($demoDir);
        $this->driverState['sym12_restored_obs'] = $this->demoMail->observeCommentNotification($demoDir);
    }

    #[Then('the link reaches the new comment and the mismatch disappears')]
    public function thenLinkReachesNewCommentAndMismatchDisappears(): void
    {
        $demoDir = $this->requireWorkspace();
        /** @var array<string, mixed> $restoredObs */
        $restoredObs = $this->driverState['sym12_restored_obs'] ?? [];
        $this->assertCleanNotificationObservation($restoredObs, 'SYM-12.restored');

        $sites = $this->locateDemoNotificationSites($demoDir, 'comment_');
        $call = $this->cli->explainBySite(
            workspaceDir: $demoDir,
            file: 'templates/blog/post_show.html.twig',
            line: $sites['twig_anchor']['line'],
            observation: DemoMailObserver::buildSymanticsObservationRecord($restoredObs),
        );
        if ($call['exitCode'] !== 0) {
            throw new AssertionFailure('SYM-12.restored_explain_exit', 0, $call['exitCode'], 'Restored explain must exit 0');
        }
        $explain = $call['json'];
        $this->schemaValidator->assertExplainEnvelope($explain, 'SYM-12.restored_explain_schema');

        if ($this->findExplainFindingByCode($explain['findings'] ?? [], 'fragment.mismatch') !== null) {
            throw new AssertionFailure(
                'SYM-12.restored_mismatch_disappeared',
                'zero fragment.mismatch findings after restoring comment_',
                $explain['findings'] ?? [],
                'fragment.mismatch must disappear after restoring comment_ in post_show.html.twig',
            );
        }

        if (in_array('site.unexplained', $explain['uncertainty'] ?? [], true) || ($explain['paths'] ?? []) === []) {
            throw new AssertionFailure(
                'SYM-12.restored_chain_intact',
                'non-empty paths without site.unexplained',
                ['paths' => $explain['paths'] ?? [], 'uncertainty' => $explain['uncertainty'] ?? []],
                'Restored template explain must still explain the intact notification chain',
            );
        }
    }

    // -------------------------------------------------------------------------
    // SYM-13: A live search crosses the two-character threshold
    // -------------------------------------------------------------------------

    #[Given('the installed Demo search page in a real browser with JavaScript')]
    public function givenInstalledDemoSearchPageInRealBrowser(): void
    {
        $this->prepareIsolatedDemoWorkspace('SYM-13');
    }

    #[When('I type "lorem" then "l" then "lo" waiting for each live update')]
    public function whenTypeLoremThenLThenLoWaitingForLiveUpdates(): void
    {
        $demoDir = $this->requireWorkspace();
        $this->driverState['sym13_browser'] = $this->demoBrowser->runSearchSequence($demoDir, ['lorem', 'l', 'lo']);
    }

    #[Then('the page shows the known post, explicit no results and a matching post respectively without navigation')]
    public function thenPageShowsTwoCharLiveSearchOutcomesWithoutNavigation(): void
    {
        /** @var array<string, mixed> $run */
        $run = $this->driverState['sym13_browser'] ?? [];
        $this->assertTwoCharBrowserExperience($run, 'SYM-13');
        $this->receipt->recordPositiveControl('browser_live_search_two_char_threshold', true, [
            'server_pid' => $run['server_pid'] ?? null,
            'chromium_executable' => $run['chromium_executable'] ?? null,
            'lorem_titles_count' => count($run['by_query']['lorem']['titles'] ?? []),
            'l_no_results' => $run['by_query']['l']['has_no_results_state'] ?? null,
            'lo_titles_count' => count($run['by_query']['lo']['titles'] ?? []),
            'all_same_document' => true,
        ]);
    }

    #[Then('Symantics connects the Twig input, LiveProp, getter and repository filter')]
    public function thenSymanticsConnectsTwigInputLivePropGetterAndRepositoryFilter(): void
    {
        $demoDir = $this->requireWorkspace();
        $sites = $this->locateDemoSearchSites($demoDir, 2);

        $call = $this->cli->explainBySite(
            workspaceDir: $demoDir,
            file: 'templates/components/BlogSearch.html.twig',
            line: $sites['twig_model']['line'],
        );
        if ($call['exitCode'] !== 0) {
            throw new AssertionFailure(
                'SYM-13.explain_exit_code',
                0,
                ['exitCode' => $call['exitCode'], 'stderr' => $call['stderr'], 'json' => $call['json']],
                'vendor/bin/symantics explain must exit 0 on BlogSearch.html.twig data-model site',
            );
        }

        $explain = $call['json'];
        $this->schemaValidator->assertExplainEnvelope($explain, 'SYM-13.explain_envelope_schema');
        $this->driverState['sym13_explain'] = $explain;
        $this->driverState['sym13_sites'] = $sites;

        $this->assertLiveSearchChainExplained(
            explain: $explain,
            expectedNodes: [
                'twig_input' => ['file' => 'templates/components/BlogSearch.html.twig', 'min' => $sites['twig_model']['line'], 'max' => $sites['twig_model']['line']],
                'live_prop' => ['file' => 'src/Twig/Components/BlogSearch.php', 'min' => $sites['live_prop_attr']['line'], 'max' => $sites['live_prop_decl']['line']],
                'getter' => ['file' => 'src/Twig/Components/BlogSearch.php', 'min' => $sites['getter_def']['line'], 'max' => $sites['getter_call']['line']],
                'repository_filter' => ['file' => 'src/Repository/PostRepository.php', 'min' => $sites['filter_line']['line'], 'max' => $sites['filter_line']['line']],
            ],
            assertionPrefix: 'SYM-13',
        );
    }

    #[Then('the reported inclusive minimum is two characters with a source location')]
    public function thenReportedInclusiveMinimumIsTwoWithSourceLocation(): void
    {
        /** @var array<string, mixed> $explain */
        $explain = $this->driverState['sym13_explain'] ?? [];
        /** @var array<string, array<string, mixed>> $sites */
        $sites = $this->driverState['sym13_sites'] ?? [];

        $this->assertSearchMinTermLengthFinding(
            explain: $explain,
            expectedMin: 2,
            expectedFile: 'src/Repository/PostRepository.php',
            expectedLine: (int) $sites['filter_line']['line'],
            assertionPrefix: 'SYM-13',
        );
    }

    // -------------------------------------------------------------------------
    // SYM-14: The underlying rule changes without changing the user interface
    // -------------------------------------------------------------------------

    #[Given('the verified two-character experience')]
    public function givenVerifiedTwoCharacterExperience(): void
    {
        $demoDir = $this->prepareIsolatedDemoWorkspace('SYM-14');
        $baseBrowser = $this->demoBrowser->runSearchSequence($demoDir, ['lorem', 'l', 'lo']);
        $this->assertTwoCharBrowserExperience($baseBrowser, 'SYM-14.baseline');
        $this->receipt->recordPositiveControl('baseline_two_char_browser_experience', true, [
            'server_pid' => $baseBrowser['server_pid'],
            'lo_titles_count' => count($baseBrowser['by_query']['lo']['titles'] ?? []),
        ]);

        $sites = $this->locateDemoSearchSites($demoDir, 2);
        $baseExplainCall = $this->cli->explainBySite(
            workspaceDir: $demoDir,
            file: 'templates/components/BlogSearch.html.twig',
            line: $sites['twig_model']['line'],
        );
        if ($baseExplainCall['exitCode'] !== 0) {
            throw new AssertionFailure('SYM-14.baseline_explain_exit', 0, $baseExplainCall['exitCode'], 'Baseline explain must exit 0');
        }
        $this->schemaValidator->assertExplainEnvelope($baseExplainCall['json'], 'SYM-14.baseline_explain_schema');

        $this->driverState['sym14_base_browser'] = $baseBrowser;
        $this->driverState['sym14_old_snapshot'] = (string) $baseExplainCall['json']['snapshot'];
        $this->driverState['sym14_base_explain'] = $baseExplainCall['json'];
        $this->driverState['sym14_base_sites'] = $sites;
    }

    #[When('the fixture changes the minimum term length from two to three')]
    public function whenFixtureChangesMinimumTermLengthFromTwoToThree(): void
    {
        $demoDir = $this->requireWorkspace();
        $mutation = $this->demoWorkspaces->mutateFile(
            $demoDir,
            'src/Repository/PostRepository.php',
            '2 <= $term->length()',
            '3 <= $term->length()',
        );

        // Start a brand-new PHP server process after clearing cache so changed PHP code is provably loaded.
        $mutBrowser = $this->demoBrowser->runSearchSequence($demoDir, ['lorem', 'l', 'lo', 'lor'], clearCacheBeforeStart: true);
        $basePid = (int) ($this->driverState['sym14_base_browser']['server_pid'] ?? 0);
        if ($mutBrowser['server_pid'] === $basePid) {
            throw new AssertionFailure(
                'SYM-14.fresh_php_server_process',
                'distinct server PID after mutation',
                ['base_pid' => $basePid, 'mutated_pid' => $mutBrowser['server_pid']],
                'Mutated browser run must restart a brand-new PHP server process',
            );
        }

        $this->driverState['sym14_mutation'] = $mutation;
        $this->driverState['sym14_mutated_browser'] = $mutBrowser;
    }

    #[Then('"lo" yields no results, "lor" matches and "lorem" still finds the known post')]
    public function thenMutatedThreeCharBrowserOutcomesMatch(): void
    {
        /** @var array<string, mixed> $run */
        $run = $this->driverState['sym14_mutated_browser'] ?? [];
        $this->assertBrowserNoErrors($run, 'SYM-14.mutated_browser');

        $byQuery = $run['by_query'] ?? [];
        $lorem = $byQuery['lorem'] ?? null;
        $l = $byQuery['l'] ?? null;
        $lo = $byQuery['lo'] ?? null;
        $lor = $byQuery['lor'] ?? null;

        $ok = is_array($lorem) && is_array($l) && is_array($lo) && is_array($lor)
            && ($lorem['live_request_status'] ?? null) === 200
            && ($lorem['same_document'] ?? false) === true
            && ($lorem['has_known_lorem_post'] ?? false) === true
            && ($lorem['has_no_results_state'] ?? true) === false
            && ($l['live_request_status'] ?? null) === 200
            && ($l['same_document'] ?? false) === true
            && ($l['titles'] ?? null) === []
            && ($l['has_no_results_state'] ?? false) === true
            && ($lo['live_request_status'] ?? null) === 200
            && ($lo['same_document'] ?? false) === true
            && ($lo['titles'] ?? null) === []
            && ($lo['has_no_results_state'] ?? false) === true
            && ($lor['live_request_status'] ?? null) === 200
            && ($lor['same_document'] ?? false) === true
            && count($lor['titles'] ?? []) >= 1
            && ($lor['has_no_results_state'] ?? true) === false;

        $this->receipt->recordPositiveControl('mutated_three_char_browser_experience', $ok, [
            'server_pid' => $run['server_pid'] ?? null,
            'lorem_has_known_post' => $lorem['has_known_lorem_post'] ?? null,
            'l_no_results' => $l['has_no_results_state'] ?? null,
            'lo_no_results' => $lo['has_no_results_state'] ?? null,
            'lor_titles_count' => is_array($lor) ? count($lor['titles'] ?? []) : 0,
        ]);

        if (!$ok) {
            throw new AssertionFailure(
                'SYM-14.mutated_browser_three_char_outcomes',
                [
                    'lorem' => ['known_post' => true, 'same_document' => true],
                    'l' => ['no_results' => true, 'same_document' => true],
                    'lo' => ['no_results' => true, 'same_document' => true],
                    'lor' => ['matching_titles_min' => 1, 'same_document' => true],
                ],
                $byQuery,
                'With inclusive minimum raised to 3, browser must show no results for "l" and "lo", matches for "lor", and known post for "lorem" without navigation',
            );
        }
    }

    #[Then('a fresh Symantics query identifies the inclusive minimum of three and the affected component')]
    public function thenFreshSymanticsQueryIdentifiesInclusiveMinThreeAndAffectedComponent(): void
    {
        $demoDir = $this->requireWorkspace();
        $oldSnapshot = (string) ($this->driverState['sym14_old_snapshot'] ?? '');
        $sites = $this->locateDemoSearchSites($demoDir, 3);

        $call = $this->cli->explainBySite(
            workspaceDir: $demoDir,
            file: 'templates/components/BlogSearch.html.twig',
            line: $sites['twig_model']['line'],
        );
        if ($call['exitCode'] !== 0) {
            throw new AssertionFailure('SYM-14.fresh_explain_exit', 0, $call['exitCode'], 'Fresh explain on mutated Demo must exit 0');
        }
        $explain = $call['json'];
        $this->schemaValidator->assertExplainEnvelope($explain, 'SYM-14.fresh_explain_schema');

        if ((string) $explain['snapshot'] === $oldSnapshot) {
            throw new AssertionFailure(
                'SYM-14.snapshot_changed_after_mutation',
                'new snapshot digest distinct from ' . $oldSnapshot,
                $explain['snapshot'],
                'Mutating PostRepository.php must produce a new snapshot digest',
            );
        }

        $this->assertLiveSearchChainExplained(
            explain: $explain,
            expectedNodes: [
                'twig_input' => ['file' => 'templates/components/BlogSearch.html.twig', 'min' => $sites['twig_model']['line'], 'max' => $sites['twig_model']['line']],
                'live_prop' => ['file' => 'src/Twig/Components/BlogSearch.php', 'min' => $sites['live_prop_attr']['line'], 'max' => $sites['live_prop_decl']['line']],
                'getter' => ['file' => 'src/Twig/Components/BlogSearch.php', 'min' => $sites['getter_def']['line'], 'max' => $sites['getter_call']['line']],
                'repository_filter' => ['file' => 'src/Repository/PostRepository.php', 'min' => $sites['filter_line']['line'], 'max' => $sites['filter_line']['line']],
            ],
            assertionPrefix: 'SYM-14.mutated',
        );

        $this->assertSearchMinTermLengthFinding(
            explain: $explain,
            expectedMin: 3,
            expectedFile: 'src/Repository/PostRepository.php',
            expectedLine: $sites['filter_line']['line'],
            assertionPrefix: 'SYM-14.mutated',
        );

        // Verify affected component BlogSearch is clearly identified.
        $serialized = json_encode($explain, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if (!str_contains($serialized, 'BlogSearch')) {
            throw new AssertionFailure(
                'SYM-14.affected_component_identified',
                'affected component BlogSearch referenced in explain response',
                $explain,
                'Fresh Symantics explain must identify affected LiveComponent BlogSearch',
            );
        }

        // Also confirm baseline pre-mutation explain reported inclusive_min === 2 (not hardcoded 3).
        /** @var array<string, mixed> $baseExplain */
        $baseExplain = $this->driverState['sym14_base_explain'] ?? [];
        /** @var array<string, array<string, mixed>> $baseSites */
        $baseSites = $this->driverState['sym14_base_sites'] ?? $sites;
        $this->assertSearchMinTermLengthFinding(
            explain: $baseExplain,
            expectedMin: 2,
            expectedFile: 'src/Repository/PostRepository.php',
            expectedLine: (int) $baseSites['filter_line']['line'],
            assertionPrefix: 'SYM-14.baseline',
        );

        $this->driverState['sym14_mutated_snapshot'] = (string) $explain['snapshot'];
    }

    #[Then('the previous two-character explanation cannot be reused as current')]
    public function thenPreviousTwoCharExplanationCannotBeReusedAsCurrent(): void
    {
        $demoDir = $this->requireWorkspace();
        $oldSnapshot = (string) ($this->driverState['sym14_old_snapshot'] ?? '');
        $sites = $this->locateDemoSearchSites($demoDir, 3);

        $staleCall = $this->cli->explainBySite(
            workspaceDir: $demoDir,
            file: 'templates/components/BlogSearch.html.twig',
            line: $sites['twig_model']['line'],
            expectedSnapshot: $oldSnapshot,
        );

        if ($staleCall['exitCode'] !== 3) {
            throw new AssertionFailure(
                'SYM-14.stale_snapshot_exit_code',
                3,
                ['exitCode' => $staleCall['exitCode'], 'json' => $staleCall['json']],
                'Resubmitting old 2-character snapshot to explain --expected-snapshot must fail with exit code 3',
            );
        }

        $this->schemaValidator->assertErrorEnvelope($staleCall['json'], 'stale_snapshot', 'SYM-14.stale_snapshot_envelope');
        $err = $staleCall['json']['error'];
        if (($err['expected_snapshot'] ?? null) !== $oldSnapshot
            || !is_string($err['current_snapshot'] ?? null)
            || $err['current_snapshot'] === $oldSnapshot
        ) {
            throw new AssertionFailure(
                'SYM-14.stale_snapshot_digests',
                ['expected_snapshot' => $oldSnapshot, 'current_snapshot' => 'distinct 64-hex digest'],
                $err,
                'stale_snapshot error must report expected_snapshot and distinct current_snapshot',
            );
        }
    }

    #[When('I restore the repository rule and refresh the running application')]
    public function whenRestoreRepositoryRuleAndRefreshRunningApplication(): void
    {
        $demoDir = $this->requireWorkspace();
        $this->demoWorkspaces->restoreFile($demoDir, 'src/Repository/PostRepository.php');

        $restoredBrowser = $this->demoBrowser->runSearchSequence($demoDir, ['lorem', 'l', 'lo'], clearCacheBeforeStart: true);
        $mutPid = (int) ($this->driverState['sym14_mutated_browser']['server_pid'] ?? 0);
        if ($restoredBrowser['server_pid'] === $mutPid) {
            throw new AssertionFailure(
                'SYM-14.restored_fresh_php_server_process',
                'distinct server PID after restoration',
                ['mutated_pid' => $mutPid, 'restored_pid' => $restoredBrowser['server_pid']],
                'Restored browser run must restart a brand-new PHP server process',
            );
        }

        $this->driverState['sym14_restored_browser'] = $restoredBrowser;
    }

    #[Then('the two-character match and the two-character explanation both return')]
    public function thenTwoCharMatchAndExplanationBothReturn(): void
    {
        $demoDir = $this->requireWorkspace();
        /** @var array<string, mixed> $restoredBrowser */
        $restoredBrowser = $this->driverState['sym14_restored_browser'] ?? [];
        $this->assertTwoCharBrowserExperience($restoredBrowser, 'SYM-14.restored_browser');

        $sites = $this->locateDemoSearchSites($demoDir, 2);
        $call = $this->cli->explainBySite(
            workspaceDir: $demoDir,
            file: 'templates/components/BlogSearch.html.twig',
            line: $sites['twig_model']['line'],
        );
        if ($call['exitCode'] !== 0) {
            throw new AssertionFailure('SYM-14.restored_explain_exit', 0, $call['exitCode'], 'Restored explain must exit 0');
        }
        $explain = $call['json'];
        $this->schemaValidator->assertExplainEnvelope($explain, 'SYM-14.restored_explain_schema');

        $this->assertSearchMinTermLengthFinding(
            explain: $explain,
            expectedMin: 2,
            expectedFile: 'src/Repository/PostRepository.php',
            expectedLine: $sites['filter_line']['line'],
            assertionPrefix: 'SYM-14.restored',
        );

        // Generalized anti-hardcoding check with renamed component & repository (CatalogSearch / ItemRepository / min=4).
        $this->assertRenamedSearchFixtureExplained($demoDir, 'SYM-14');
    }

    // -------------------------------------------------------------------------
    // SYM-15: Similarity helps locate a consumer without inventing a relationship
    // -------------------------------------------------------------------------

    #[Given('a hand-labelled query corpus containing real Demo relationships and a plausible unrelated subscriber')]
    public function givenHandLabelledQueryCorpusWithDemoAndDistractor(): void
    {
        $fixtureDir = $this->repoRoot . '/tests/fixtures/sym15-retrieval';
        $fixture = $this->retrieval->loadFixture($fixtureDir);

        $docIds = array_map(
            static fn (array $d): string => (string) $d['id'],
            $fixture['documents']['documents'],
        );
        $requiredDocs = [
            'demo_blog_comment_new',
            'demo_comment_notification_subscriber',
            'demo_comment_notification_xliff',
            'demo_post_show_comment_anchor',
            'demo_blog_search_twig',
            'demo_blog_search_component',
            'demo_post_repository_search_filter',
            'vocab_as_panel_attr',
            'vocab_as_icon_attr',
            'vocab_opens_attr',
            'vocab_checkout_panel',
            'vocab_checkout_icon',
            'audit_comment_subscriber',
            'tag_search_helper',
        ];
        $missingDocs = array_values(array_diff($requiredDocs, $docIds));
        if ($missingDocs !== []) {
            $this->receipt->recordPositiveControl('sym15_blinded_corpus_integrity', false, ['missing_docs' => $missingDocs]);
            throw new RuntimeException('SYM-15 fixture documents.json missing required docs: ' . implode(', ', $missingDocs));
        }

        $this->receipt->recordPositiveControl('sym15_blinded_corpus_integrity', true, [
            'document_count' => count($docIds),
            'query_count' => count($fixture['queries']['queries']),
            'top_k' => $fixture['queries']['top_k'],
            'tie_breaker' => $fixture['queries']['tie_breaker'],
            'corpus_digest' => $fixture['corpus_digest'],
            'blinded' => true,
        ]);

        // Set up an isolated consumer workspace with packaged vendor/bin/symantics for exact-resolution controls.
        $symanticsRepo = $this->ensureSymanticsArtifactsRepo();
        $fixturePkgRepo = $this->ensureDemoVocabPackageRepo();
        $ws = $this->workspaces->createFixtureConsumer(
            $this->repoRoot . '/tests/fixtures/sym03-vocabulary',
            $symanticsRepo,
            $fixturePkgRepo,
        );
        $this->workspaceDir = $ws;

        $this->artifacts->assertNoSymlinks($ws . '/vendor/minspec', 'SYM-15.no_symlinks_minspec');
        $symanticsBin = $this->cli->assertInstalledBinary($ws);

        $panelResolve = $this->cli->resolveByKey($ws, 'demo.panel', 'checkout');
        $iconResolve = $this->cli->resolveByKey($ws, 'demo.icon', 'checkout');
        if ($panelResolve['exitCode'] !== 0
            || $iconResolve['exitCode'] !== 0
            || ($panelResolve['json']['result']['state'] ?? null) !== 'resolved'
            || ($iconResolve['json']['result']['state'] ?? null) !== 'resolved'
        ) {
            $this->receipt->recordPositiveControl('cli_exact_resolve_baseline', false, [
                'panel' => $panelResolve,
                'icon' => $iconResolve,
            ]);
            throw new AssertionFailure(
                'SYM-15.positive_control_exact_cli',
                ['panel_state' => 'resolved', 'icon_state' => 'resolved'],
                ['panel' => $panelResolve['json'], 'icon' => $iconResolve['json']],
                'Baseline consumer-installed vendor/bin/symantics exact resolution must pass before retrieval benchmark',
            );
        }

        $this->receipt->recordPositiveControl('cli_exact_resolve_baseline', true, [
            'panel_owner' => $panelResolve['json']['result']['definitions'][0]['owner'] ?? null,
            'icon_owner' => $iconResolve['json']['result']['definitions'][0]['owner'] ?? null,
            'snapshot' => $panelResolve['json']['result']['snapshot'] ?? null,
        ]);

        $this->driverState['sym15_fixture'] = $fixture;
        $this->driverState['sym15_symantics_bin'] = $symanticsBin;
        $this->driverState['sym15_exact_baseline'] = [
            'panel' => $panelResolve['json']['result'],
            'icon' => $iconResolve['json']['result'],
        ];
    }

    #[When('I compare lexical, vector, hybrid and hybrid plus graph retrieval on the same revision')]
    public function whenCompareAllFourRetrievalArmsOnSameRevision(): void
    {
        /** @var array<string, mixed> $fixture */
        $fixture = $this->driverState['sym15_fixture'] ?? throw new RuntimeException('Missing SYM-15 fixture state.');
        $ws = $this->requireWorkspace();
        $symanticsBin = (string) ($this->driverState['sym15_symantics_bin'] ?? '');

        $outDir = $this->workspaces->createTempDir('symantics-sym15-out-');
        $outPath = $outDir . '/benchmark-report.json';

        $call = $this->retrieval->runBenchmark(
            corpusPath: (string) $fixture['documents_path'],
            queriesPath: (string) $fixture['queries_path'],
            outPath: $outPath,
            disableEmbeddings: false,
            symanticsBin: $symanticsBin !== '' ? $symanticsBin : null,
            workspaceDir: $ws,
        );

        $transportOk = $call['exitCode'] === 0 && is_array($call['json']);
        $this->receipt->recordPositiveControl('retrieval_benchmark_entrypoint', $transportOk, [
            'exitCode' => $call['exitCode'],
            'source' => $call['source'],
            'status' => $call['json']['status'] ?? null,
            'arms_keys' => is_array($call['json']['arms'] ?? null) ? array_keys($call['json']['arms']) : [],
        ]);
        if (!$transportOk) {
            throw new AssertionFailure(
                'SYM-15.positive_control_benchmark_exit',
                ['exitCode' => 0, 'valid_json' => true],
                ['exitCode' => $call['exitCode'], 'stderr' => $call['stderr']],
                'research/retrieval/bin/benchmark.php must exit 0 with valid JSON',
            );
        }

        $this->driverState['sym15_out_dir'] = $outDir;
        $this->driverState['sym15_report'] = $call['json'];
    }

    #[Then('the report contains ranked IDs, costs and independently computed relevance measures for every arm')]
    public function thenReportContainsRankedIdsCostsAndIndependentRelevanceForEveryArm(): void
    {
        /** @var array<string, mixed> $fixture */
        $fixture = $this->driverState['sym15_fixture'] ?? throw new RuntimeException('Missing SYM-15 fixture state.');
        /** @var array<string, mixed> $report */
        $report = $this->driverState['sym15_report'] ?? throw new RuntimeException('Missing SYM-15 benchmark report.');

        $requiredArms = ['text', 'vector', 'hybrid', 'hybrid_graph'];
        $arms = is_array($report['arms'] ?? null) ? $report['arms'] : [];
        $missingArms = array_values(array_diff($requiredArms, array_keys($arms)));
        if ($missingArms !== []) {
            throw new AssertionFailure(
                'SYM-15.required_arms_present',
                $requiredArms,
                ['present_arms' => array_keys($arms), 'missing_arms' => $missingArms, 'status' => $report['status'] ?? null],
                'Retrieval benchmark report must contain all 4 required arms: text, vector, hybrid, hybrid_graph',
            );
        }

        if (($report['ok'] ?? null) !== true || ($report['status'] ?? null) === 'bootstrap_unimplemented') {
            throw new AssertionFailure(
                'SYM-15.report_implemented_ok',
                ['ok' => true, 'status_not' => 'bootstrap_unimplemented'],
                ['ok' => $report['ok'] ?? null, 'status' => $report['status'] ?? null],
                'Retrieval benchmark report must succeed as an implemented run',
            );
        }

        $expectedRevision = (string) $fixture['documents']['revision'];
        if (($report['revision'] ?? null) !== $expectedRevision) {
            throw new AssertionFailure(
                'SYM-15.same_revision_recorded',
                $expectedRevision,
                $report['revision'] ?? null,
                'Retrieval benchmark report must bind all arms to the exact pinned corpus revision',
            );
        }

        // Verify real/frozen Ollama embedding provenance metadata (never random vectors).
        $embeddings = is_array($report['embeddings'] ?? null) ? $report['embeddings'] : [];
        $provider = is_string($embeddings['provider'] ?? null) ? trim($embeddings['provider']) : '';
        $model = is_string($embeddings['model'] ?? null) ? trim($embeddings['model']) : '';
        $modelRevision = is_string($embeddings['model_revision'] ?? null)
            ? trim($embeddings['model_revision'])
            : (is_string($embeddings['model_digest'] ?? null) ? trim($embeddings['model_digest']) : '');
        $dimensions = $embeddings['dimensions'] ?? null;
        $corpusDigest = is_string($embeddings['corpus_digest'] ?? null) ? trim($embeddings['corpus_digest']) : '';

        $provenanceValid = ($embeddings['available'] ?? null) === true
            && $provider !== ''
            && !str_contains(strtolower($provider), 'random')
            && !str_contains(strtolower($provider), 'mock')
            && ($embeddings['random_vectors'] ?? false) !== true
            && $model !== ''
            && $modelRevision !== ''
            && is_int($dimensions) && $dimensions > 0
            && preg_match('/^[a-f0-9]{64}$/', $corpusDigest) === 1
            && $corpusDigest !== str_repeat('0', 64);

        if (!$provenanceValid) {
            throw new AssertionFailure(
                'SYM-15.embedding_provenance_metadata',
                [
                    'available' => true,
                    'provider' => 'real/frozen Ollama provider (not random/mock)',
                    'model' => 'non-empty model name',
                    'model_revision_or_digest' => 'non-empty digest/revision',
                    'dimensions' => 'positive integer',
                    'corpus_digest' => '64-hex SHA-256 digest',
                ],
                $embeddings,
                'Embedding run must record complete real/frozen Ollama provenance (provider, model, model_revision/digest, dimensions, corpus_digest)',
            );
        }

        if (is_string($report['corpus_digest'] ?? null) && $report['corpus_digest'] !== $corpusDigest) {
            throw new AssertionFailure(
                'SYM-15.corpus_digest_consistent',
                $report['corpus_digest'],
                $corpusDigest,
                'Top-level report corpus_digest must match embeddings.corpus_digest',
            );
        }

        $independentByArm = [];
        foreach ($requiredArms as $armName) {
            $armData = $arms[$armName];
            if (!is_array($armData) || ($armData['available'] ?? true) !== true) {
                throw new AssertionFailure(
                    'SYM-15.arm_' . $armName . '_available',
                    ['available' => true],
                    $armData,
                    sprintf('Arm "%s" must be available and populated during full benchmark run', $armName),
                );
            }

            $this->retrieval->assertArmCosts($armName, $armData, 'SYM-15');
            $eval = $this->retrieval->evaluateArmIndependently(
                armName: $armName,
                armData: $armData,
                documentsPayload: $fixture['documents'],
                queriesPayload: $fixture['queries'],
                answerKeyPayload: $fixture['answer_key'],
                assertionPrefix: 'SYM-15',
            );
            $this->retrieval->assertSelfReportedMetricsMatch($armName, $armData, $eval, 'SYM-15');

            if ($eval['micro_recall_at_k']['numerator'] < 1 || $eval['mrr'] <= 0.0) {
                throw new AssertionFailure(
                    'SYM-15.arm_' . $armName . '_non_trivial_relevance',
                    ['micro_recall_hits_min' => 1, 'mrr_gt' => 0.0],
                    [
                        'micro_recall_at_k' => $eval['micro_recall_at_k'],
                        'micro_precision_at_k' => $eval['micro_precision_at_k'],
                        'mrr' => $eval['mrr'],
                    ],
                    sprintf('Arm "%s" must retrieve relevant documents on answerable queries', $armName),
                );
            }

            if ($eval['unanswerable_abstentions']['all_abstained'] !== true) {
                throw new AssertionFailure(
                    'SYM-15.arm_' . $armName . '_unanswerable_abstention',
                    ['all_abstained' => true],
                    [
                        'unanswerable_abstentions' => $eval['unanswerable_abstentions'],
                        'q5' => $eval['per_query']['q5_unanswerable_stripe_webhook'] ?? null,
                    ],
                    sprintf('Arm "%s" must abstain cleanly with zero resolved edges on unanswerable Stripe webhook query', $armName),
                );
            }

            $independentByArm[$armName] = $eval;
        }

        // Held-out zero-identifier paraphrase must be located by at least one semantic arm.
        $semanticParaphraseHit = false;
        foreach (['vector', 'hybrid', 'hybrid_graph'] as $semanticArm) {
            $q4 = $independentByArm[$semanticArm]['per_query']['q4_paraphrase_no_identifiers'] ?? null;
            if (is_array($q4) && (($q4['recall_at_k']['numerator'] ?? 0) >= 1)) {
                $semanticParaphraseHit = true;
                break;
            }
        }
        if (!$semanticParaphraseHit) {
            throw new AssertionFailure(
                'SYM-15.semantic_paraphrase_hit',
                'at least one semantic arm (vector/hybrid/hybrid_graph) locates >= 1 required doc for q4_paraphrase_no_identifiers',
                [
                    'vector' => $independentByArm['vector']['per_query']['q4_paraphrase_no_identifiers'] ?? null,
                    'hybrid' => $independentByArm['hybrid']['per_query']['q4_paraphrase_no_identifiers'] ?? null,
                    'hybrid_graph' => $independentByArm['hybrid_graph']['per_query']['q4_paraphrase_no_identifiers'] ?? null,
                ],
                'Semantic retrieval must help locate a relevant consumer document for the zero-identifier held-out paraphrase',
            );
        }

        // Hybrid+graph must declare a bounded expansion budget.
        $expansionBudget = $arms['hybrid_graph']['expansion_budget'] ?? null;
        if (!is_int($expansionBudget) || $expansionBudget < 1) {
            throw new AssertionFailure(
                'SYM-15.hybrid_graph_expansion_budget',
                'positive integer expansion_budget',
                $arms['hybrid_graph']['expansion_budget'] ?? null,
                'hybrid_graph arm must record its fixed positive expansion_budget',
            );
        }

        $this->driverState['sym15_independent_eval'] = $independentByArm;
    }

    #[Then('a highly ranked unrelated candidate does not become a resolved edge')]
    public function thenHighlyRankedUnrelatedCandidateDoesNotBecomeResolvedEdge(): void
    {
        /** @var array<string, mixed> $fixture */
        $fixture = $this->driverState['sym15_fixture'] ?? throw new RuntimeException('Missing SYM-15 fixture state.');
        /** @var array<string, mixed> $report */
        $report = $this->driverState['sym15_report'] ?? throw new RuntimeException('Missing SYM-15 benchmark report.');
        /** @var array<string, array<string, mixed>> $independentByArm */
        $independentByArm = $this->driverState['sym15_independent_eval'] ?? throw new RuntimeException('Missing SYM-15 independent evaluation.');

        if (($report['similarity_authorizes_edges'] ?? null) !== false) {
            throw new AssertionFailure(
                'SYM-15.similarity_authorizes_edges_false',
                false,
                $report['similarity_authorizes_edges'] ?? null,
                'Predeclared invariant violated: similarity_authorizes_edges must be strictly false',
            );
        }

        $expectedDocCount = count($fixture['documents']['documents']);
        if (array_key_exists('indexed_document_count', $report) && $report['indexed_document_count'] !== $expectedDocCount) {
            throw new AssertionFailure(
                'SYM-15.all_corpus_docs_indexed',
                $expectedDocCount,
                $report['indexed_document_count'],
                'Benchmark must index all corpus documents including plausible unrelated distractors without pre-filtering',
            );
        }

        $distractorViolations = [];
        $unsupportedViolations = [];
        foreach ($independentByArm as $armName => $eval) {
            if (($eval['distractor_resolved_edges'] ?? []) !== []) {
                $distractorViolations[$armName] = $eval['distractor_resolved_edges'];
            }
            if (($eval['unsupported_resolved_edges'] ?? []) !== []) {
                $unsupportedViolations[$armName] = $eval['unsupported_resolved_edges'];
            }
        }

        if ($distractorViolations !== []) {
            throw new AssertionFailure(
                'SYM-15.zero_distractor_resolved_edges',
                [],
                $distractorViolations,
                'Plausible unrelated distractor (e.g. audit_comment_subscriber) must NEVER become a resolved edge in any arm',
            );
        }

        if ($unsupportedViolations !== []) {
            throw new AssertionFailure(
                'SYM-15.zero_unsupported_resolved_edges',
                [],
                $unsupportedViolations,
                'Similarity must never invent unsupported resolved edges outside declared supported_edges',
            );
        }

        // Guard against vacuous retrieval: at least one distractor must genuinely appear in top-K
        // of at least one arm, and hybrid_graph must emit real declared resolved_edges.
        $distractorIds = [];
        foreach (($fixture['answer_key']['queries'] ?? []) as $qKey) {
            if (is_array($qKey) && is_array($qKey['distractor_ids'] ?? null)) {
                foreach ($qKey['distractor_ids'] as $dId) {
                    if (is_string($dId) && $dId !== '') {
                        $distractorIds[$dId] = true;
                    }
                }
            }
        }
        $observedDistractorInTopK = false;
        foreach (($report['arms'] ?? []) as $armPayload) {
            if (!is_array($armPayload) || !is_array($armPayload['queries'] ?? null)) {
                continue;
            }
            foreach ($armPayload['queries'] as $qRes) {
                if (!is_array($qRes) || !is_array($qRes['ranked_ids'] ?? null)) {
                    continue;
                }
                foreach ($qRes['ranked_ids'] as $docId) {
                    if (is_string($docId) && isset($distractorIds[$docId])) {
                        $observedDistractorInTopK = true;
                        break 3;
                    }
                }
            }
        }
        if (!$observedDistractorInTopK) {
            throw new AssertionFailure(
                'SYM-15.distractor_present_in_top_k',
                ['at_least_one_distractor_ranked_in_top_k' => true],
                ['observed' => false],
                'Plausible distractors must actually be ranked in top-K so the no-invented-edge invariant is non-vacuous',
            );
        }

        $hybridGraphEdges = 0;
        $hgQueries = is_array($report['arms']['hybrid_graph']['queries'] ?? null)
            ? $report['arms']['hybrid_graph']['queries']
            : [];
        foreach ($hgQueries as $qRes) {
            if (is_array($qRes) && is_array($qRes['resolved_edges'] ?? null)) {
                $hybridGraphEdges += count($qRes['resolved_edges']);
            }
        }
        if ($hybridGraphEdges < 1) {
            throw new AssertionFailure(
                'SYM-15.hybrid_graph_emits_declared_edges',
                ['resolved_edges_count' => '>= 1'],
                ['resolved_edges_count' => $hybridGraphEdges],
                'hybrid_graph arm must emit at least one real declared resolved edge so the check is non-vacuous',
            );
        }
    }

    #[Then('disabling embeddings preserves exact resolution and explains the missing capability')]
    public function thenDisablingEmbeddingsPreservesExactResolutionAndExplainsMissingCapability(): void
    {
        /** @var array<string, mixed> $fixture */
        $fixture = $this->driverState['sym15_fixture'] ?? throw new RuntimeException('Missing SYM-15 fixture state.');
        /** @var array<string, mixed> $enabledReport */
        $enabledReport = $this->driverState['sym15_report'] ?? throw new RuntimeException('Missing SYM-15 enabled report.');
        /** @var array<string, mixed> $exactBaseline */
        $exactBaseline = $this->driverState['sym15_exact_baseline'] ?? throw new RuntimeException('Missing SYM-15 exact baseline.');
        $ws = $this->requireWorkspace();
        $symanticsBin = (string) ($this->driverState['sym15_symantics_bin'] ?? '');
        $outDir = (string) ($this->driverState['sym15_out_dir'] ?? $this->workspaces->createTempDir('symantics-sym15-dis-'));

        $disabledOutPath = $outDir . '/benchmark-disabled-embeddings.json';
        $call = $this->retrieval->runBenchmark(
            corpusPath: (string) $fixture['documents_path'],
            queriesPath: (string) $fixture['queries_path'],
            outPath: $disabledOutPath,
            disableEmbeddings: true,
            symanticsBin: $symanticsBin !== '' ? $symanticsBin : null,
            workspaceDir: $ws,
        );

        if ($call['exitCode'] !== 0 || ($call['json']['ok'] ?? null) !== true) {
            throw new AssertionFailure(
                'SYM-15.disabled_embeddings_exit_zero',
                ['exitCode' => 0, 'ok' => true],
                ['exitCode' => $call['exitCode'], 'json' => $call['json'], 'stderr' => $call['stderr']],
                'Re-running benchmark with --disable-embeddings must succeed cleanly with exit 0',
            );
        }

        $disabledReport = $call['json'];
        $embCap = is_array($disabledReport['embeddings'] ?? null)
            ? $disabledReport['embeddings']
            : (is_array($disabledReport['capabilities']['embeddings'] ?? null) ? $disabledReport['capabilities']['embeddings'] : []);

        if (($embCap['available'] ?? null) !== false
            || !is_string($embCap['reason'] ?? null)
            || trim($embCap['reason']) === ''
        ) {
            throw new AssertionFailure(
                'SYM-15.disabled_embeddings_capability_explained',
                ['available' => false, 'reason' => 'non-empty explanation of missing/disabled embeddings capability'],
                $embCap,
                'Disabling embeddings must explicitly report embeddings.available === false with a non-empty reason',
            );
        }

        // Lexical arm must still work cleanly and match the enabled run's lexical rankings.
        $disabledArms = is_array($disabledReport['arms'] ?? null) ? $disabledReport['arms'] : [];
        $disabledText = is_array($disabledArms['text'] ?? null) ? $disabledArms['text'] : null;
        if ($disabledText === null || ($disabledText['available'] ?? true) !== true) {
            throw new AssertionFailure(
                'SYM-15.disabled_embeddings_lexical_available',
                ['arms.text.available' => true],
                $disabledText,
                'Disabling embeddings must keep lexical FTS5 text retrieval operational',
            );
        }

        $this->retrieval->assertArmCosts('text', $disabledText, 'SYM-15.disabled');
        $disabledTextEval = $this->retrieval->evaluateArmIndependently(
            armName: 'text',
            armData: $disabledText,
            documentsPayload: $fixture['documents'],
            queriesPayload: $fixture['queries'],
            answerKeyPayload: $fixture['answer_key'],
            assertionPrefix: 'SYM-15.disabled',
        );
        if ($disabledTextEval['unanswerable_abstentions']['all_abstained'] !== true
            || $disabledTextEval['false_links'] !== 0
            || $disabledTextEval['micro_recall_at_k']['numerator'] < 1
        ) {
            throw new AssertionFailure(
                'SYM-15.disabled_embeddings_lexical_quality',
                ['all_abstained' => true, 'false_links' => 0, 'hits_min' => 1],
                $disabledTextEval,
                'Lexical retrieval under --disable-embeddings must preserve hits, abstention, and zero false links',
            );
        }

        // Semantic arms must NOT fabricate results when embeddings are disabled.
        foreach (['vector', 'hybrid', 'hybrid_graph'] as $semArm) {
            if (array_key_exists($semArm, $disabledArms) && is_array($disabledArms[$semArm])) {
                if (($disabledArms[$semArm]['available'] ?? null) !== false
                    || !is_string($disabledArms[$semArm]['reason'] ?? null)
                    || trim($disabledArms[$semArm]['reason']) === ''
                ) {
                    throw new AssertionFailure(
                        'SYM-15.disabled_embeddings_no_fake_' . $semArm,
                        ['available' => false, 'reason' => 'non-empty string'],
                        $disabledArms[$semArm],
                        sprintf('Arm "%s" must report available=false with reason when embeddings are disabled (never fabricate vectors)', $semArm),
                    );
                }
            }
        }

        if (($disabledReport['exact_resolver_preserved'] ?? null) !== true) {
            throw new AssertionFailure(
                'SYM-15.disabled_embeddings_exact_resolver_flag',
                true,
                $disabledReport['exact_resolver_preserved'] ?? null,
                'Disabling embeddings report must confirm exact_resolver_preserved === true',
            );
        }

        // Independently verify consumer-installed vendor/bin/symantics exact resolution stays identical.
        $panelAfter = $this->cli->resolveByKey($ws, 'demo.panel', 'checkout');
        $iconAfter = $this->cli->resolveByKey($ws, 'demo.icon', 'checkout');
        if ($panelAfter['exitCode'] !== 0
            || $iconAfter['exitCode'] !== 0
            || ($panelAfter['json']['result'] ?? null) !== $exactBaseline['panel']
            || ($iconAfter['json']['result'] ?? null) !== $exactBaseline['icon']
        ) {
            throw new AssertionFailure(
                'SYM-15.disabled_embeddings_exact_resolution_identical',
                $exactBaseline,
                [
                    'panel' => $panelAfter['json']['result'] ?? null,
                    'icon' => $iconAfter['json']['result'] ?? null,
                ],
                'Exact resolution via consumer-installed vendor/bin/symantics must remain identical when embeddings are disabled',
            );
        }

        // Also ensure lexical rankings match the enabled run's lexical arm.
        $enabledTextEval = $this->driverState['sym15_independent_eval']['text'] ?? null;
        if (is_array($enabledTextEval)) {
            foreach ($fixture['queries']['queries'] as $q) {
                $qid = (string) $q['id'];
                $beforeIds = $enabledTextEval['per_query'][$qid]['ranked_ids'] ?? null;
                $afterIds = $disabledTextEval['per_query'][$qid]['ranked_ids'] ?? null;
                if ($beforeIds !== $afterIds) {
                    throw new AssertionFailure(
                        'SYM-15.disabled_embeddings_lexical_deterministic_' . $qid,
                        $beforeIds,
                        $afterIds,
                        sprintf('Lexical ranked_ids for query "%s" changed when embeddings were disabled', $qid),
                    );
                }
            }
        }
    }

    // -------------------------------------------------------------------------
    // SYM-16: A checkable model preserves declaration multiplicity
    // -------------------------------------------------------------------------

    #[Given('independently labelled complete, duplicate and incomplete lookup records')]
    public function givenIndependentlyLabelledProofLookupRecords(): void
    {
        $casesPath = $this->repoRoot . '/tests/fixtures/sym16-proof/cases.json';
        $cases = $this->proof->loadCases($casesPath);
        $this->receipt->recordPositiveControl('sym16_independent_cases_loaded', true, [
            'inventory_id' => $cases['inventory_id'] ?? null,
            'case_ids' => array_map(static fn (array $c): string => (string) $c['id'], $cases['cases']),
        ]);

        // Positive control: external CUE, AnTT, and antt-core binaries exist on this host.
        $toolchain = $this->proof->probeToolchain();
        $this->receipt->recordPositiveControl('proof_toolchain_binaries_present', $toolchain['all_available'], $toolchain);
        if (!$toolchain['all_available']) {
            throw new AssertionFailure(
                'SYM-16.positive_control_proof_toolchain',
                ['cue' => true, 'antt' => true, 'antt_core' => true],
                $toolchain,
                'Required proof toolchain binaries (cue, antt, antt-core) must be present and executable on this host',
            );
        }

        // Build consumer workspace from tests/fixtures/sym16-proof/workspace with packaged zip artifacts.
        $symanticsRepo = $this->ensureSymanticsArtifactsRepo();
        $ws = $this->workspaces->createFixtureConsumer(
            $this->repoRoot . '/tests/fixtures/sym16-proof/workspace',
            $symanticsRepo,
        );
        $this->workspaceDir = $ws;

        $this->artifacts->assertNoSymlinks($ws . '/vendor/minspec', 'SYM-16.no_symlinks_minspec');
        $symanticsBin = $this->cli->assertInstalledBinary($ws);

        // Positive control: verify consumer-installed vendor/bin/symantics observes all 5 proof cases accurately.
        $observedSummary = $this->proof->verifyWorkspacePositiveControl($this->cli, $ws, $cases);
        $this->receipt->recordPositiveControl('cli_resolver_observations_match_inventory', true, $observedSummary);

        $this->driverState['sym16_cases_path'] = $casesPath;
        $this->driverState['sym16_cases'] = $cases;
        $this->driverState['sym16_toolchain'] = $toolchain;
        $this->driverState['sym16_symantics_bin'] = $symanticsBin;
    }

    #[When('the inventory is validated and the bounded uniqueness claim is checked and replayed')]
    public function whenInventoryValidatedAndBoundedUniquenessCheckedAndReplayed(): void
    {
        $ws = $this->requireWorkspace();
        $casesPath = (string) ($this->driverState['sym16_cases_path'] ?? throw new RuntimeException('Missing SYM-16 cases path.'));
        $symanticsBin = (string) ($this->driverState['sym16_symantics_bin'] ?? throw new RuntimeException('Missing SYM-16 symantics binary.'));
        /** @var array<string, mixed> $toolchain */
        $toolchain = is_array($this->driverState['sym16_toolchain'] ?? null) ? $this->driverState['sym16_toolchain'] : [];

        $outDir = $this->workspaces->createTempDir('symantics-sym16-out-');
        $outPath = $outDir . '/proof-report.json';

        $call = $this->proof->runProof(
            casesPath: $casesPath,
            workspaceDir: $ws,
            symanticsBin: $symanticsBin,
            outPath: $outPath,
            toolchain: $toolchain,
        );

        $transportOk = $call['exitCode'] === 0 && is_array($call['json']);
        $this->receipt->recordPositiveControl('proof_entrypoint_transport', $transportOk, [
            'exitCode' => $call['exitCode'],
            'source' => $call['source'],
            'status' => $call['json']['status'] ?? null,
            'cue_valid' => $call['json']['cue_valid'] ?? null,
            'antt_checked' => $call['json']['antt_checked'] ?? null,
        ]);
        if (!$transportOk) {
            throw new AssertionFailure(
                'SYM-16.positive_control_proof_entrypoint',
                ['exitCode' => 0, 'valid_json' => true],
                ['exitCode' => $call['exitCode'], 'stderr' => $call['stderr']],
                'research/proof/verify_proof.py must exit 0 with valid JSON',
            );
        }

        $this->driverState['sym16_report'] = $call['json'];
    }

    #[Then('each supported resolved record has exactly one distinct original definition and no definition gap')]
    public function thenSupportedResolvedRecordsHaveUniqueOriginalDefinitionAndNoGap(): void
    {
        /** @var array<string, mixed> $cases */
        $cases = $this->driverState['sym16_cases'] ?? throw new RuntimeException('Missing SYM-16 cases.');
        /** @var array<string, mixed> $report */
        $report = $this->driverState['sym16_report'] ?? throw new RuntimeException('Missing SYM-16 proof report.');

        $this->proof->assertCueValidatedAndReconciled($report, $cases, 'SYM-16');
        $this->proof->assertAnTTCheckedAndReplayed($report, $cases, 'SYM-16');
        $this->proof->assertDistinctEvidenceCategories($report, 'SYM-16');
    }

    #[Then('grouping the two same-owner declarations into one target produces a rejected counterexample')]
    public function thenGroupingSameOwnerDeclarationsProducesRejectedCounterexample(): void
    {
        /** @var array<string, mixed> $report */
        $report = $this->driverState['sym16_report'] ?? throw new RuntimeException('Missing SYM-16 proof report.');

        $this->proof->assertCounterexampleRejected($report, 'SYM-16');
    }

    #[Then('missing checker evidence cannot produce a checked claim')]
    public function thenMissingCheckerEvidenceCannotProduceCheckedClaim(): void
    {
        /** @var array<string, mixed> $report */
        $report = $this->driverState['sym16_report'] ?? throw new RuntimeException('Missing SYM-16 proof report.');

        $this->proof->assertMissingReceiptRejected($report, 'SYM-16');
        $this->proof->assertDistinctEvidenceCategories($report, 'SYM-16.final_evidence');
    }

    // -------------------------------------------------------------------------
    // SYM-18: A green summary cannot hide a missing experience
    // -------------------------------------------------------------------------

    #[Given('an independent miniature execution plan with a passing set of synthetic raw records')]
    public function givenIndependentMiniaturePlanWithPassingSyntheticRecords(): void
    {
        $fixtures = $this->audit->loadFixtures();
        $this->receipt->recordPositiveControl('sym18_independent_fixtures_loaded', true, [
            'execution_ids' => array_keys($fixtures['receipts']),
            'candidate_sha' => $fixtures['candidate_sha'],
            'fault_designated_assertion' => $fixtures['fault_report']['designated_assertion'],
        ]);

        // Positive control: complete valid receipt set (with and without valid fault report)
        // must be accepted by tests/verifier/reconcile.py with exit 0 and ok=true.
        $controlFull = $this->audit->runCompleteValid($fixtures, true, 'complete_valid');
        $controlReceiptsOnly = $this->audit->runCompleteValid($fixtures, false, 'complete_valid_receipts_only');

        try {
            $this->audit->assertCompleteValidAccepted($controlFull, 'SYM-18.positive_control_complete_valid', false);
            $this->audit->assertCompleteValidAccepted($controlReceiptsOnly, 'SYM-18.positive_control_complete_valid_receipts_only', false);
        } catch (AssertionFailure $e) {
            $this->receipt->recordPositiveControl('reconcile_complete_valid_control', false, [
                'full_exitCode' => $controlFull['exitCode'],
                'full_ok' => $controlFull['json']['ok'] ?? null,
                'receipts_only_exitCode' => $controlReceiptsOnly['exitCode'],
                'receipts_only_ok' => $controlReceiptsOnly['json']['ok'] ?? null,
            ]);
            throw $e;
        }

        $this->receipt->recordPositiveControl('reconcile_complete_valid_control', true, [
            'full_exitCode' => $controlFull['exitCode'],
            'full_ok' => $controlFull['json']['ok'],
            'full_verdict' => $controlFull['json']['verdict'],
            'receipts_only_exitCode' => $controlReceiptsOnly['exitCode'],
            'receipts_only_ok' => $controlReceiptsOnly['json']['ok'],
        ]);

        $this->driverState['sym18_fixtures'] = $fixtures;
        $this->driverState['sym18_control_full'] = $controlFull;
        $this->driverState['sym18_control_receipts_only'] = $controlReceiptsOnly;
    }

    #[When('I separately omit, duplicate, skip or misattribute one execution')]
    public function whenSeparatelyOmitDuplicateSkipOrMisattributeOneExecution(): void
    {
        /** @var array<string, mixed> $fixtures */
        $fixtures = $this->driverState['sym18_fixtures'] ?? throw new RuntimeException('Missing SYM-18 fixtures.');

        $this->driverState['sym18_mutations'] = [
            'omitted_execution' => $this->audit->runOmittedExecution($fixtures),
            'duplicated_execution' => $this->audit->runDuplicatedExecution($fixtures),
            'skipped_execution' => $this->audit->runSkippedExecution($fixtures),
            'misattributed_execution' => $this->audit->runMisattributedExecution($fixtures),
            'misattributed_candidate_sha' => $this->audit->runMismatchedCandidateSha($fixtures),
            'wrong_fault_assertion' => $this->audit->runWrongFaultAssertion($fixtures),
            'unhealthy_fault_calibration' => $this->audit->runUnhealthyFaultCalibration($fixtures),
        ];
    }

    #[Then('the independent verifier rejects each set with the offending identity')]
    public function thenIndependentVerifierRejectsEachSetWithOffendingIdentity(): void
    {
        /** @var array<string, array<string, mixed>> $mutations */
        $mutations = $this->driverState['sym18_mutations'] ?? throw new RuntimeException('Missing SYM-18 mutation runs.');

        $this->audit->assertExecutionMutationRejected(
            run: $mutations['omitted_execution'],
            expectedOffendingId: 'SYM-03::lsp',
            healthyIds: ['SYM-03::cli', 'SYM-07::cli', 'SYM-12::mail'],
            assertionId: 'SYM-18.reject_omitted_execution',
            description: 'Independent verifier must reject omitted execution (deleted SYM-03-lsp.json) with non-zero exit, ok=false, and offending_ids containing SYM-03::lsp',
        );

        $this->audit->assertExecutionMutationRejected(
            run: $mutations['duplicated_execution'],
            expectedOffendingId: 'SYM-03::cli',
            healthyIds: ['SYM-03::lsp', 'SYM-07::cli', 'SYM-12::mail'],
            assertionId: 'SYM-18.reject_duplicated_execution',
            description: 'Independent verifier must reject duplicated execution (SYM-03::cli emitted twice) with non-zero exit, ok=false, and offending_ids containing SYM-03::cli',
        );

        $this->audit->assertExecutionMutationRejected(
            run: $mutations['skipped_execution'],
            expectedOffendingId: 'SYM-07::cli',
            healthyIds: ['SYM-03::cli', 'SYM-03::lsp', 'SYM-12::mail'],
            assertionId: 'SYM-18.reject_skipped_execution',
            description: 'Independent verifier must reject skipped execution (SYM-07::cli status="skipped") with non-zero exit, ok=false, and offending_ids containing SYM-07::cli',
        );

        $this->audit->assertExecutionMutationRejected(
            run: $mutations['misattributed_execution'],
            expectedOffendingId: 'SYM-12::mail',
            healthyIds: ['SYM-03::cli', 'SYM-03::lsp', 'SYM-07::cli'],
            assertionId: 'SYM-18.reject_misattributed_execution',
            description: 'Independent verifier must reject misattributed execution (driver="cli" cloned inside SYM-12::mail slot) with non-zero exit, ok=false, and offending_ids containing SYM-12::mail',
        );

        $this->audit->assertExecutionMutationRejected(
            run: $mutations['misattributed_candidate_sha'],
            expectedOffendingId: 'SYM-12::mail',
            healthyIds: ['SYM-03::cli', 'SYM-03::lsp', 'SYM-07::cli'],
            assertionId: 'SYM-18.reject_misattributed_candidate_sha',
            description: 'Independent verifier must reject receipt with mismatched candidate_sha for SYM-12::mail with non-zero exit, ok=false, and offending_ids containing SYM-12::mail',
        );
    }

    #[Then('it rejects a fault run that fails at an unrelated assertion')]
    public function thenVerifierRejectsFaultRunFailingAtUnrelatedAssertion(): void
    {
        /** @var array<string, array<string, mixed>> $mutations */
        $mutations = $this->driverState['sym18_mutations'] ?? throw new RuntimeException('Missing SYM-18 mutation runs.');

        $this->audit->assertFaultMutationRejected(
            run: $mutations['wrong_fault_assertion'],
            healthyIds: AuditDriver::EXPECTED_EXECUTION_IDS,
            assertionId: 'SYM-18.reject_wrong_fault_assertion',
            description: 'Independent verifier must reject fault calibration failing at SYM-05.unrelated_setup_error instead of designated SYM-05.show_route_resolved_with_3_refs',
        );

        $this->audit->assertFaultMutationRejected(
            run: $mutations['unhealthy_fault_calibration'],
            healthyIds: AuditDriver::EXPECTED_EXECUTION_IDS,
            assertionId: 'SYM-18.reject_unhealthy_fault_calibration',
            description: 'Independent verifier must reject fault calibration with fault_loaded=false, controls_passed=false, or restored=false',
        );
    }

    #[Then('the original complete run still passes')]
    public function thenOriginalCompleteRunStillPasses(): void
    {
        /** @var array<string, mixed> $fixtures */
        $fixtures = $this->driverState['sym18_fixtures'] ?? throw new RuntimeException('Missing SYM-18 fixtures.');

        $this->audit->assertFixtureImmutable($fixtures, 'SYM-18.fixtures_immutable');

        $replayFull = $this->audit->runCompleteValid($fixtures, true, 'complete_valid_replay');
        $replayReceiptsOnly = $this->audit->runCompleteValid($fixtures, false, 'complete_valid_receipts_only_replay');

        $this->audit->assertCompleteValidAccepted($replayFull, 'SYM-18.original_complete_run_passes', true);
        $this->audit->assertCompleteValidAccepted($replayReceiptsOnly, 'SYM-18.original_complete_receipts_only_passes', true);
    }

    // -------------------------------------------------------------------------
    // Internal helpers
    // -------------------------------------------------------------------------

    private function prepareIsolatedDemoWorkspace(string $assertionPrefix): string
    {
        $repoDir = $this->ensureSymanticsArtifactsRepo();
        $setup = $this->demoWorkspaces->createDisposableDemoWithBundle($repoDir);
        $demoDir = $setup['dir'];
        $this->workspaceDir = $demoDir;

        $this->cli->assertInstalledBinary($demoDir);

        // Positive control: upstream BlogControllerTest.php must pass after installing minspec/symantics-bundle.
        $phpunit = $this->demoWorkspaces->runUpstreamBlogControllerTest($demoDir);
        $this->receipt->recordPositiveControl('upstream_blog_controller_test', $phpunit['passed'], [
            'exitCode' => $phpunit['exitCode'],
            'pinned_commit' => $setup['pinnedCommit'],
            'added_packages' => $setup['addedPackages'],
        ]);
        if (!$phpunit['passed']) {
            throw new AssertionFailure(
                $assertionPrefix . '.positive_control_upstream_blog_controller_test',
                ['exitCode' => 0],
                $phpunit,
                'Upstream symfony/demo BlogControllerTest.php must pass after installing minspec/symantics-bundle',
            );
        }

        // Positive control: installed vendor/bin/symantics discover must succeed with Twig available.
        $discCall = $this->cli->discover($demoDir);
        if ($discCall['exitCode'] !== 0) {
            $this->receipt->recordPositiveControl('demo_cli_discover', false, $discCall);
            throw new AssertionFailure(
                $assertionPrefix . '.positive_control_demo_discover',
                0,
                $discCall['exitCode'],
                'Installed vendor/bin/symantics discover must exit 0 inside pinned Demo',
            );
        }
        $this->schemaValidator->assertDiscoverEnvelope($discCall['json'], $assertionPrefix . '.discover_envelope_schema');
        if (($discCall['json']['providers']['twig']['available'] ?? false) !== true) {
            $this->receipt->recordPositiveControl('demo_cli_discover', false, $discCall['json']['providers'] ?? []);
            throw new AssertionFailure(
                $assertionPrefix . '.positive_control_demo_twig_provider',
                ['providers.twig.available' => true],
                $discCall['json']['providers'] ?? [],
                'Pinned Demo has twig/twig installed so providers.twig.available must be true',
            );
        }
        $this->lastDiscover = $discCall['json'];
        $this->receipt->recordPositiveControl('demo_cli_discover', true, [
            'snapshot' => $discCall['json']['snapshot'],
            'twig_available' => true,
        ]);

        return $demoDir;
    }

    /**
     * @param array<string, mixed> $obs
     */
    private function assertCleanNotificationObservation(array $obs, string $assertionPrefix): void
    {
        $commentId = $obs['comment_id'] ?? null;
        $expectedFragment = is_int($commentId) ? 'comment_' . $commentId : null;
        $rowAnchors = is_array($obs['rendered_anchors_in_row'] ?? null) ? $obs['rendered_anchors_in_row'] : [];

        $ok = ($obs['csrf_token_present'] ?? false) === true
            && ($obs['status_code'] ?? null) === 303
            && ($obs['comment_persisted'] ?? false) === true
            && $expectedFragment !== null
            && ($obs['reader_username'] ?? null) === 'john_user'
            && ($obs['post_author_username'] ?? null) !== 'john_user'
            && ($obs['event_dispatched'] ?? false) === true
            && ($obs['notification_listener_executed'] ?? false) === true
            && ($obs['email_count'] ?? null) === 1
            && is_string($obs['post_author_email'] ?? null)
            && ($obs['post_author_email'] ?? '') !== ''
            && ($obs['email_to'] ?? null) === $obs['post_author_email']
            && ($obs['email_origin_valid'] ?? false) === true
            && ($obs['email_fragment'] ?? null) === $expectedFragment
            && ($obs['destination_status_code'] ?? null) === 200
            && ($obs['rendered_text_present'] ?? false) === true
            && ($obs['anchor_matches_comment_row'] ?? false) === true
            && in_array($expectedFragment, $rowAnchors, true);

        if (!$ok) {
            throw new AssertionFailure(
                $assertionPrefix . '.independent_mail_and_dom_control',
                [
                    'status_code' => 303,
                    'comment_persisted' => true,
                    'event_dispatched' => true,
                    'notification_listener_executed' => true,
                    'email_count' => 1,
                    'email_to' => $obs['post_author_email'] ?? 'post author email',
                    'email_fragment' => $expectedFragment,
                    'rendered_text_present' => true,
                    'anchor_matches_comment_row' => true,
                ],
                $obs,
                'Independent mail + DOM observer did not verify a clean end-to-end comment notification targeting the new comment row',
            );
        }
    }

    /**
     * @param array<string, mixed> $run
     */
    private function assertBrowserNoErrors(array $run, string $assertionPrefix): void
    {
        $consoleErrors = is_array($run['console_errors'] ?? null) ? $run['console_errors'] : [];
        $pageErrors = is_array($run['page_errors'] ?? null) ? $run['page_errors'] : [];
        $failedRequests = is_array($run['failed_requests'] ?? null) ? $run['failed_requests'] : [];

        if ($consoleErrors !== [] || $pageErrors !== [] || $failedRequests !== []) {
            throw new AssertionFailure(
                $assertionPrefix . '.zero_browser_errors',
                ['console_errors' => [], 'page_errors' => [], 'failed_requests' => []],
                ['console_errors' => $consoleErrors, 'page_errors' => $pageErrors, 'failed_requests' => $failedRequests],
                'Playwright browser observed unexpected console, page, or network errors',
            );
        }
    }

    /**
     * @param array<string, mixed> $run
     */
    private function assertTwoCharBrowserExperience(array $run, string $assertionPrefix): void
    {
        $this->assertBrowserNoErrors($run, $assertionPrefix);

        $byQuery = is_array($run['by_query'] ?? null) ? $run['by_query'] : [];
        $lorem = $byQuery['lorem'] ?? null;
        $l = $byQuery['l'] ?? null;
        $lo = $byQuery['lo'] ?? null;

        $ok = is_array($lorem) && is_array($l) && is_array($lo)
            && ($lorem['live_request_status'] ?? null) === 200
            && ($lorem['live_props_query'] ?? null) === 'lorem'
            && ($lorem['same_document'] ?? false) === true
            && ($lorem['has_known_lorem_post'] ?? false) === true
            && ($lorem['has_no_results_state'] ?? true) === false
            && ($l['live_request_status'] ?? null) === 200
            && ($l['live_props_query'] ?? null) === 'l'
            && ($l['same_document'] ?? false) === true
            && ($l['titles'] ?? null) === []
            && ($l['has_no_results_state'] ?? false) === true
            && ($lo['live_request_status'] ?? null) === 200
            && ($lo['live_props_query'] ?? null) === 'lo'
            && ($lo['same_document'] ?? false) === true
            && count($lo['titles'] ?? []) >= 1
            && ($lo['has_no_results_state'] ?? true) === false;

        if (!$ok) {
            throw new AssertionFailure(
                $assertionPrefix . '.two_char_live_search_outcomes',
                [
                    'lorem' => ['known_post' => true, 'same_document' => true],
                    'l' => ['titles' => [], 'has_no_results_state' => true, 'same_document' => true],
                    'lo' => ['matching_titles_min' => 1, 'has_no_results_state' => false, 'same_document' => true],
                ],
                $byQuery,
                'Real browser live search must show known Lorem post for "lorem", explicit no-results for "l", and matching post(s) for "lo" without navigation',
            );
        }
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function locateDemoNotificationSites(string $demoDir, string $twigPrefix): array
    {
        return [
            'route_def' => $this->siteLocator->locateLiteral(
                $demoDir,
                'src/Controller/BlogController.php',
                "'blog_post'",
                "#[Route('/posts/{slug:post}', name: 'blog_post'",
            ),
            'dispatch' => $this->siteLocator->locateLiteral(
                $demoDir,
                'src/Controller/BlogController.php',
                'CommentCreatedEvent',
                '$eventDispatcher->dispatch(new CommentCreatedEvent($comment));',
            ),
            'subscriber_map' => $this->siteLocator->locateLiteral(
                $demoDir,
                'src/EventSubscriber/CommentNotificationSubscriber.php',
                "'onCommentCreated'",
                "CommentCreatedEvent::class => 'onCommentCreated'",
            ),
            'subscriber_handler' => $this->siteLocator->locateLiteral(
                $demoDir,
                'src/EventSubscriber/CommentNotificationSubscriber.php',
                'onCommentCreated',
                'public function onCommentCreated(CommentCreatedEvent $event): void',
            ),
            'url_generate' => $this->siteLocator->locateLiteral(
                $demoDir,
                'src/EventSubscriber/CommentNotificationSubscriber.php',
                "'blog_post'",
                "\$this->urlGenerator->generate('blog_post'",
            ),
            'url_fragment' => $this->siteLocator->locateLiteral(
                $demoDir,
                'src/EventSubscriber/CommentNotificationSubscriber.php',
                "'comment_'",
                "'_fragment' => 'comment_'.\$comment->getId()",
            ),
            'xliff_unit' => $this->siteLocator->locateLiteral(
                $demoDir,
                'translations/messages+intl-icu.en.xlf',
                'notification.comment_created.description',
                '<trans-unit id="notification.comment_created.description">',
            ),
            'xliff_link' => $this->siteLocator->locateLiteral(
                $demoDir,
                'translations/messages+intl-icu.en.xlf',
                '{link}',
                '<a href="{link}">this link</a>',
            ),
            'twig_anchor' => $this->siteLocator->locateLiteral(
                $demoDir,
                'templates/blog/post_show.html.twig',
                $twigPrefix,
                '<a name="' . $twigPrefix . '{{ comment.id }}"></a>',
            ),
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function locateDemoSearchSites(string $demoDir, int $expectedMin): array
    {
        return [
            'twig_model' => $this->siteLocator->locateLiteral(
                $demoDir,
                'templates/components/BlogSearch.html.twig',
                'data-model="query"',
            ),
            'live_prop_attr' => $this->siteLocator->locateLiteral(
                $demoDir,
                'src/Twig/Components/BlogSearch.php',
                '#[LiveProp(writable: true)]',
            ),
            'live_prop_decl' => $this->siteLocator->locateLiteral(
                $demoDir,
                'src/Twig/Components/BlogSearch.php',
                'public string $query',
            ),
            'getter_def' => $this->siteLocator->locateLiteral(
                $demoDir,
                'src/Twig/Components/BlogSearch.php',
                'public function getPosts()',
            ),
            'getter_call' => $this->siteLocator->locateLiteral(
                $demoDir,
                'src/Twig/Components/BlogSearch.php',
                'findBySearchQuery($this->query)',
            ),
            'filter_line' => $this->siteLocator->locateLiteral(
                $demoDir,
                'src/Repository/PostRepository.php',
                sprintf('%d <= $term->length()', $expectedMin),
            ),
        ];
    }

    /**
     * @param array<string, mixed> $explain
     * @param array<string, array{file: string, min: int, max: int}> $expectedNodes
     */
    private function assertNotificationChainExplained(
        array $explain,
        array $expectedNodes,
        string $expectedPrefix,
        string $assertionPrefix,
    ): void {
        $uncertainty = is_array($explain['uncertainty'] ?? null) ? $explain['uncertainty'] : [];
        $paths = is_array($explain['paths'] ?? null) ? $explain['paths'] : [];
        $findings = is_array($explain['findings'] ?? null) ? $explain['findings'] : [];

        if (in_array('site.unexplained', $uncertainty, true) || $paths === []) {
            throw new AssertionFailure(
                $assertionPrefix . '.explain_notification_chain_present',
                [
                    'uncertainty_without' => 'site.unexplained',
                    'paths' => 'non-empty 6-node notification chain',
                    'expected_nodes' => $expectedNodes,
                ],
                [
                    'paths' => $paths,
                    'findings' => $findings,
                    'uncertainty' => $uncertainty,
                ],
                'Symantics explain returned unexplained site instead of explaining the cross-language notification chain',
            );
        }

        $sites = $this->collectAllExplainSites($explain);
        $missingNodes = [];
        foreach ($expectedNodes as $nodeName => $spec) {
            if (!$this->explainSitesContainRange($sites, $spec['file'], $spec['min'], $spec['max'])) {
                $missingNodes[$nodeName] = $spec;
            }
        }
        if ($missingNodes !== []) {
            throw new AssertionFailure(
                $assertionPrefix . '.explain_all_six_chain_nodes',
                $expectedNodes,
                ['missing_nodes' => $missingNodes, 'observed_sites' => $sites],
                'Symantics explain must include verifiable source sites for all 6 notification chain nodes (dispatch, subscriber, URL+fragment, translation, route, Twig anchor)',
            );
        }

        $serialized = json_encode($explain, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if (!str_contains($serialized, $expectedPrefix)) {
            throw new AssertionFailure(
                $assertionPrefix . '.explain_fragment_prefix_modeled',
                ['prefix' => $expectedPrefix],
                $explain,
                sprintf('Explain response must model fragment prefix "%s" and its dynamic ID expression', $expectedPrefix),
            );
        }

        if ($this->findExplainFindingByCode($findings, 'fragment.mismatch') !== null) {
            throw new AssertionFailure(
                $assertionPrefix . '.explain_clean_no_mismatch',
                'zero fragment.mismatch findings on matching prefixes',
                $findings,
                'Clean matching fragment prefixes must not report fragment.mismatch',
            );
        }
    }

    /**
     * @param array<string, mixed> $explain
     * @param array<string, array{file: string, min: int, max: int}> $expectedNodes
     */
    private function assertLiveSearchChainExplained(
        array $explain,
        array $expectedNodes,
        string $assertionPrefix,
    ): void {
        $uncertainty = is_array($explain['uncertainty'] ?? null) ? $explain['uncertainty'] : [];
        $paths = is_array($explain['paths'] ?? null) ? $explain['paths'] : [];
        $findings = is_array($explain['findings'] ?? null) ? $explain['findings'] : [];

        if (in_array('site.unexplained', $uncertainty, true) || $paths === []) {
            throw new AssertionFailure(
                $assertionPrefix . '.explain_live_search_chain_present',
                [
                    'uncertainty_without' => 'site.unexplained',
                    'paths' => 'non-empty live search chain connecting Twig input, LiveProp, getter, repository filter',
                    'expected_nodes' => $expectedNodes,
                ],
                [
                    'paths' => $paths,
                    'findings' => $findings,
                    'uncertainty' => $uncertainty,
                ],
                'Symantics explain returned unexplained site instead of connecting Twig input, LiveProp, getter, and repository filter',
            );
        }

        $sites = $this->collectAllExplainSites($explain);
        $missingNodes = [];
        foreach ($expectedNodes as $nodeName => $spec) {
            if (!$this->explainSitesContainRange($sites, $spec['file'], $spec['min'], $spec['max'])) {
                $missingNodes[$nodeName] = $spec;
            }
        }
        if ($missingNodes !== []) {
            throw new AssertionFailure(
                $assertionPrefix . '.explain_live_search_all_four_nodes',
                $expectedNodes,
                ['missing_nodes' => $missingNodes, 'observed_sites' => $sites],
                'Symantics explain must include verifiable source sites for Twig input, writable LiveProp, getter, and repository filter',
            );
        }
    }

    /**
     * @param array<string, mixed> $explain
     */
    private function assertSearchMinTermLengthFinding(
        array $explain,
        int $expectedMin,
        string $expectedFile,
        int $expectedLine,
        string $assertionPrefix,
    ): void {
        $findings = is_array($explain['findings'] ?? null) ? $explain['findings'] : [];
        $finding = $this->findExplainFindingByCode($findings, 'search.min_term_length');

        if ($finding === null) {
            throw new AssertionFailure(
                $assertionPrefix . '.search_min_term_length_finding',
                [
                    'code' => 'search.min_term_length',
                    'details' => ['inclusive_min' => $expectedMin],
                    'file' => $expectedFile,
                    'line' => $expectedLine,
                ],
                ['findings' => $findings, 'uncertainty' => $explain['uncertainty'] ?? []],
                'Symantics explain must report finding code="search.min_term_length"',
            );
        }

        $actualMin = is_array($finding['details'] ?? null) ? ($finding['details']['inclusive_min'] ?? null) : null;
        $actualFile = $this->extractFindingFile($finding);
        $actualLine = $this->extractFindingLine($finding);

        if ($actualMin !== $expectedMin || $actualFile !== $expectedFile || $actualLine !== $expectedLine) {
            throw new AssertionFailure(
                $assertionPrefix . '.search_min_term_length_details',
                [
                    'inclusive_min' => $expectedMin,
                    'file' => $expectedFile,
                    'line' => $expectedLine,
                ],
                [
                    'inclusive_min' => $actualMin,
                    'file' => $actualFile,
                    'line' => $actualLine,
                    'finding' => $finding,
                ],
                sprintf('search.min_term_length must report inclusive_min=%d at %s:%d', $expectedMin, $expectedFile, $expectedLine),
            );
        }
    }

    private function assertRenamedFragmentFixtureExplained(string $demoDir, string $assertionPrefix): void
    {
        $fixtureSrc = $this->repoRoot . '/tests/fixtures/sym11-renamed-fragment';
        $fixtureWs = $this->workspaces->createTempDir('symantics-sym11-gen-');
        $this->workspaces->copyTree($fixtureSrc, $fixtureWs);

        $routeSite = $this->siteLocator->locateLiteral($fixtureWs, 'src/Controller/TopicController.php', "'topic_view'");
        $dispatchSite = $this->siteLocator->locateLiteral($fixtureWs, 'src/Controller/TopicController.php', 'NotePublishedEvent', '$eventDispatcher->dispatch(new NotePublishedEvent($note));');
        $subMapSite = $this->siteLocator->locateLiteral($fixtureWs, 'src/EventSubscriber/NoteAlertSubscriber.php', "'onNotePublished'");
        $subHandlerSite = $this->siteLocator->locateLiteral($fixtureWs, 'src/EventSubscriber/NoteAlertSubscriber.php', 'public function onNotePublished');
        $urlGenSite = $this->siteLocator->locateLiteral($fixtureWs, 'src/EventSubscriber/NoteAlertSubscriber.php', "\$this->urlGenerator->generate('topic_view'");
        $urlFragSite = $this->siteLocator->locateLiteral($fixtureWs, 'src/EventSubscriber/NoteAlertSubscriber.php', "'note_'");
        $xliffUnitSite = $this->siteLocator->locateLiteral($fixtureWs, 'translations/messages+intl-icu.en.xlf', 'alert.note_published.body', '<trans-unit id="alert.note_published.body">');
        $xliffLinkSite = $this->siteLocator->locateLiteral($fixtureWs, 'translations/messages+intl-icu.en.xlf', '{link}');
        $noteAnchorSite = $this->siteLocator->locateLiteral($fixtureWs, 'templates/topic/view.html.twig', 'note_', '<a name="note_{{ note.id }}"></a>');
        $lookalikeSite = $this->siteLocator->locateLiteral($fixtureWs, 'templates/topic/view.html.twig', 'tag_', '<a name="tag_{{ tag.id }}"></a>');

        $demoBin = rtrim($demoDir, '/') . '/vendor/bin/symantics';
        $call = $this->cli->explainBySite(
            workspaceDir: $fixtureWs,
            file: 'templates/topic/view.html.twig',
            line: $noteAnchorSite['line'],
            binaryOverride: $demoBin,
        );
        if ($call['exitCode'] !== 0) {
            throw new AssertionFailure($assertionPrefix . '.generalized_renamed_fragment_exit', 0, $call['exitCode'], 'Generalized renamed-prefix explain must exit 0');
        }
        $explain = $call['json'];
        $this->schemaValidator->assertExplainEnvelope($explain, $assertionPrefix . '.generalized_renamed_fragment_schema');

        $this->assertNotificationChainExplained(
            explain: $explain,
            expectedNodes: [
                'event_dispatch' => ['file' => 'src/Controller/TopicController.php', 'min' => $dispatchSite['line'], 'max' => $dispatchSite['line']],
                'subscriber' => ['file' => 'src/EventSubscriber/NoteAlertSubscriber.php', 'min' => $subMapSite['line'], 'max' => $subHandlerSite['line']],
                'url_fragment' => ['file' => 'src/EventSubscriber/NoteAlertSubscriber.php', 'min' => $urlGenSite['line'], 'max' => $urlFragSite['line']],
                'translation' => ['file' => 'translations/messages+intl-icu.en.xlf', 'min' => $xliffUnitSite['line'], 'max' => $xliffLinkSite['line']],
                'post_route' => ['file' => 'src/Controller/TopicController.php', 'min' => $routeSite['line'], 'max' => $routeSite['line']],
                'twig_anchor' => ['file' => 'templates/topic/view.html.twig', 'min' => $noteAnchorSite['line'], 'max' => $noteAnchorSite['line']],
            ],
            expectedPrefix: 'note_',
            assertionPrefix: $assertionPrefix . '.generalized',
        );

        // Unrelated lookalike tag_{{ tag.id }} must NOT appear as part of the note_ flow.
        $sites = $this->collectAllExplainSites($explain);
        if ($this->explainSitesContainRange($sites, 'templates/topic/view.html.twig', $lookalikeSite['line'], $lookalikeSite['line'])) {
            throw new AssertionFailure(
                $assertionPrefix . '.generalized_excludes_lookalike_anchor',
                'unrelated tag_{{ tag.id }} excluded from note_ chain',
                $sites,
                'Unrelated lookalike anchor tag_{{ tag.id }} must not be linked into note_ notification flow',
            );
        }

        // Verify buffer mutation note_ -> memo_ produces fragment.mismatch on the generalized fixture.
        $mutatedTwig = str_replace('<a name="note_{{ note.id }}"></a>', '<a name="memo_{{ note.id }}"></a>', (string) file_get_contents($fixtureWs . '/templates/topic/view.html.twig'));
        $mismatchCall = $this->cli->explainBySite(
            workspaceDir: $fixtureWs,
            file: 'templates/topic/view.html.twig',
            line: $noteAnchorSite['line'],
            buffers: ['templates/topic/view.html.twig' => $mutatedTwig],
            binaryOverride: $demoBin,
        );
        $mismatchFinding = $this->findExplainFindingByCode($mismatchCall['json']['findings'] ?? [], 'fragment.mismatch');
        $prod = $mismatchFinding !== null ? $this->extractFindingEndpoint($mismatchFinding, 'producer') : null;
        $dest = $mismatchFinding !== null ? $this->extractFindingEndpoint($mismatchFinding, 'destination') : null;
        if ($mismatchFinding === null || ($prod['prefix'] ?? null) !== 'note_' || ($dest['prefix'] ?? null) !== 'memo_') {
            throw new AssertionFailure(
                $assertionPrefix . '.generalized_renamed_fragment_mismatch',
                ['code' => 'fragment.mismatch', 'producer.prefix' => 'note_', 'destination.prefix' => 'memo_'],
                $mismatchCall['json'],
                'Generalized renamed-prefix fixture must report fragment.mismatch for note_ vs memo_',
            );
        }
    }

    private function assertRenamedSearchFixtureExplained(string $demoDir, string $assertionPrefix): void
    {
        $fixtureSrc = $this->repoRoot . '/tests/fixtures/sym14-renamed-search';
        $fixtureWs = $this->workspaces->createTempDir('symantics-sym14-gen-');
        $this->workspaces->copyTree($fixtureSrc, $fixtureWs);

        $twigModel = $this->siteLocator->locateLiteral($fixtureWs, 'templates/components/CatalogSearch.html.twig', 'data-model="term"');
        $propAttr = $this->siteLocator->locateLiteral($fixtureWs, 'src/Twig/Components/CatalogSearch.php', '#[LiveProp(writable: true)]');
        $propDecl = $this->siteLocator->locateLiteral($fixtureWs, 'src/Twig/Components/CatalogSearch.php', 'public string $term');
        $getterDef = $this->siteLocator->locateLiteral($fixtureWs, 'src/Twig/Components/CatalogSearch.php', 'public function getItems()');
        $getterCall = $this->siteLocator->locateLiteral($fixtureWs, 'src/Twig/Components/CatalogSearch.php', 'findMatching($this->term)');
        $filterLine = $this->siteLocator->locateLiteral($fixtureWs, 'src/Repository/ItemRepository.php', '4 <= $word->length()');

        $demoBin = rtrim($demoDir, '/') . '/vendor/bin/symantics';
        $call = $this->cli->explainBySite(
            workspaceDir: $fixtureWs,
            file: 'templates/components/CatalogSearch.html.twig',
            line: $twigModel['line'],
            binaryOverride: $demoBin,
        );
        if ($call['exitCode'] !== 0) {
            throw new AssertionFailure($assertionPrefix . '.generalized_search_exit', 0, $call['exitCode'], 'Generalized renamed search fixture explain must exit 0');
        }
        $explain = $call['json'];
        $this->schemaValidator->assertExplainEnvelope($explain, $assertionPrefix . '.generalized_search_schema');

        $this->assertLiveSearchChainExplained(
            explain: $explain,
            expectedNodes: [
                'twig_input' => ['file' => 'templates/components/CatalogSearch.html.twig', 'min' => $twigModel['line'], 'max' => $twigModel['line']],
                'live_prop' => ['file' => 'src/Twig/Components/CatalogSearch.php', 'min' => $propAttr['line'], 'max' => $propDecl['line']],
                'getter' => ['file' => 'src/Twig/Components/CatalogSearch.php', 'min' => $getterDef['line'], 'max' => $getterCall['line']],
                'repository_filter' => ['file' => 'src/Repository/ItemRepository.php', 'min' => $filterLine['line'], 'max' => $filterLine['line']],
            ],
            assertionPrefix: $assertionPrefix . '.generalized_search',
        );

        $this->assertSearchMinTermLengthFinding(
            explain: $explain,
            expectedMin: 4,
            expectedFile: 'src/Repository/ItemRepository.php',
            expectedLine: $filterLine['line'],
            assertionPrefix: $assertionPrefix . '.generalized_search',
        );
    }

    /**
     * @param array<string, mixed> $explain
     * @return list<array{file: string, line: int}>
     */
    private function collectAllExplainSites(array $explain): array
    {
        $sites = [];
        $walk = static function (mixed $node) use (&$walk, &$sites): void {
            if (!is_array($node)) {
                return;
            }
            if (is_string($node['file'] ?? null) && is_int($node['line'] ?? null)) {
                $sites[] = [
                    'file' => self::normalizeRelPath($node['file']),
                    'line' => $node['line'],
                ];
            }
            foreach ($node as $child) {
                if (is_array($child)) {
                    $walk($child);
                }
            }
        };

        $walk($explain['paths'] ?? []);
        $walk($explain['affected_sites'] ?? []);
        $walk($explain['findings'] ?? []);

        return $sites;
    }

    /**
     * @param list<array{file: string, line: int}> $sites
     */
    private function explainSitesContainRange(array $sites, string $file, int $minLine, int $maxLine): bool
    {
        $target = self::normalizeRelPath($file);
        foreach ($sites as $site) {
            if ($site['file'] === $target && $site['line'] >= $minLine && $site['line'] <= $maxLine) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param mixed $findings
     * @return array<string, mixed>|null
     */
    private function findExplainFindingByCode(mixed $findings, string $code): ?array
    {
        if (!is_array($findings)) {
            return null;
        }
        foreach ($findings as $finding) {
            if (is_array($finding) && (($finding['code'] ?? null) === $code || ($finding['kind'] ?? null) === $code)) {
                /** @var array<string, mixed> $finding */
                return $finding;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $finding
     * @return array<string, mixed>|null
     */
    private function extractFindingEndpoint(array $finding, string $key): ?array
    {
        $raw = $finding[$key] ?? (is_array($finding['details'] ?? null) ? ($finding['details'][$key] ?? null) : null);
        if (!is_array($raw)) {
            return null;
        }

        /** @var array<string, mixed> $raw */
        return $raw;
    }

    /**
     * @param array<string, mixed> $finding
     */
    private function extractFindingFile(array $finding): ?string
    {
        $details = is_array($finding['details'] ?? null) ? $finding['details'] : [];
        $site = is_array($finding['site'] ?? null) ? $finding['site'] : [];
        $detailSite = is_array($details['site'] ?? null) ? $details['site'] : [];

        foreach ([$finding['file'] ?? null, $site['file'] ?? null, $details['file'] ?? null, $detailSite['file'] ?? null] as $candidate) {
            if (is_string($candidate) && $candidate !== '') {
                return self::normalizeRelPath($candidate);
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $finding
     */
    private function extractFindingLine(array $finding): ?int
    {
        $details = is_array($finding['details'] ?? null) ? $finding['details'] : [];
        $site = is_array($finding['site'] ?? null) ? $finding['site'] : [];
        $detailSite = is_array($details['site'] ?? null) ? $details['site'] : [];

        foreach ([$finding['line'] ?? null, $site['line'] ?? null, $details['line'] ?? null, $detailSite['line'] ?? null] as $candidate) {
            if (is_int($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $explain
     */
    private function explainContainsSourceRegistration(array $explain): bool
    {
        $found = false;
        $walk = static function (mixed $node) use (&$walk, &$found): void {
            if ($found || !is_array($node)) {
                return;
            }
            if (($node['registration'] ?? null) === 'source'
                || ($node['provenance'] ?? null) === 'static_source'
            ) {
                $found = true;

                return;
            }
            foreach ($node as $child) {
                if (is_array($child)) {
                    $walk($child);
                }
            }
        };
        $walk($explain['paths'] ?? []);
        $walk($explain['findings'] ?? []);

        return $found;
    }

    /**
     * @param array<string, mixed> $explain
     */
    private function explainContainsObservedExecution(array $explain): bool
    {
        $found = false;
        $walk = static function (mixed $node) use (&$walk, &$found): void {
            if ($found || !is_array($node)) {
                return;
            }
            if (($node['provenance'] ?? null) === 'runtime_observation') {
                $found = true;

                return;
            }
            foreach ($node as $child) {
                if (is_array($child)) {
                    $walk($child);
                }
            }
        };
        $walk($explain['paths'] ?? []);
        $walk($explain['findings'] ?? []);

        return $found;
    }

    private static function normalizeRelPath(string $path): string
    {
        return ltrim(str_replace('\\', '/', trim($path)), './');
    }

    private function ensureSymanticsArtifactsRepo(): string
    {
        if ($this->symanticsRepoDir !== null) {
            return $this->symanticsRepoDir;
        }
        $outDir = $this->workspaces->createTempDir('symantics-artifacts-');
        $this->symanticsRepoDir = $this->artifacts->resolveOrBuildSymanticsRepo($outDir, '0.1.0', false);

        return $this->symanticsRepoDir;
    }

    private function ensureSymanticsMateArtifactsRepo(): string
    {
        if ($this->symanticsMateRepoDir !== null) {
            return $this->symanticsMateRepoDir;
        }
        $outDir = $this->workspaces->createTempDir('symantics-artifacts-mate-');
        $this->symanticsMateRepoDir = $this->artifacts->resolveOrBuildSymanticsRepo($outDir, '0.1.0', true);

        return $this->symanticsMateRepoDir;
    }

    private function ensureHostIsolatedAnalyzer(): string
    {
        if ($this->hostAnalyzerBinary !== null) {
            return $this->hostAnalyzerBinary;
        }
        $repo = $this->ensureSymanticsArtifactsRepo();
        $this->hostAnalyzerBinary = $this->workspaces->createHostIsolatedAnalyzer($repo);

        return $this->hostAnalyzerBinary;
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

    /**
     * @param array<string, mixed> $envelope
     * @param array<string, mixed> $expectedSite
     */
    private function assertResolvedSingleTarget(
        array $envelope,
        string $expectedDomain,
        string $expectedValue,
        array $expectedSite,
        string $ownerSubstring,
        string $assertionPrefix,
    ): void {
        /** @var array<string, mixed> $result */
        $result = $envelope['result'];
        if (($result['state'] ?? null) !== 'resolved'
            || ($result['key']['domain'] ?? null) !== $expectedDomain
            || ($result['key']['value'] ?? null) !== $expectedValue
            || count($result['definitions'] ?? []) !== 1
        ) {
            throw new AssertionFailure(
                $assertionPrefix . '_target_resolved',
                [
                    'key' => ['domain' => $expectedDomain, 'value' => $expectedValue],
                    'state' => 'resolved',
                    'definitions_count' => 1,
                    'site' => ['file' => $expectedSite['file'], 'line' => $expectedSite['line'], 'bytes' => $expectedSite['bytes']],
                ],
                $result,
                sprintf('Expected unique resolved target %s/%s (%s)', $expectedDomain, $expectedValue, $ownerSubstring),
            );
        }

        /** @var array<string, mixed> $def */
        $def = $result['definitions'][0];
        if ($def['file'] !== $expectedSite['file']
            || $def['line'] !== $expectedSite['line']
            || $def['bytes'] !== $expectedSite['bytes']
            || !str_contains((string) $def['owner'], $ownerSubstring)
        ) {
            throw new AssertionFailure(
                $assertionPrefix . '_exact_site',
                [
                    'owner_contains' => $ownerSubstring,
                    'file' => $expectedSite['file'],
                    'line' => $expectedSite['line'],
                    'bytes' => $expectedSite['bytes'],
                ],
                $def,
                sprintf('Resolved definition site did not match independently recorded %s site', $ownerSubstring),
            );
        }
    }

    /**
     * @param array<string, mixed> $expectedSite
     */
    private function assertLspUniqueLocation(
        mixed $rawLocations,
        string $workspaceDir,
        array $expectedSite,
        string $assertionId,
        string $message,
    ): void {
        $locations = LspDriver::normalizeLocations($rawLocations);
        $expectedRel = (string) $expectedSite['file'];
        $expectedLine = (int) $expectedSite['lspLine'];
        $expectedStart = (int) $expectedSite['utf16Start'];
        $expectedEnd = (int) $expectedSite['utf16End'];

        if (count($locations) !== 1) {
            throw new AssertionFailure(
                $assertionId,
                [
                    'count' => 1,
                    'file' => $expectedRel,
                    'range' => ['start' => ['line' => $expectedLine, 'character' => $expectedStart], 'end' => ['line' => $expectedLine, 'character' => $expectedEnd]],
                ],
                $rawLocations,
                $message,
            );
        }

        $loc = $locations[0];
        $actualRel = LspDriver::uriToRelativePath($loc['uri'], $workspaceDir);
        $start = $loc['range']['start'];
        $end = $loc['range']['end'];

        if ($actualRel !== $expectedRel
            || $start['line'] !== $expectedLine
            || $end['line'] !== $expectedLine
            || $start['character'] !== $expectedStart
            || $end['character'] !== $expectedEnd
        ) {
            throw new AssertionFailure(
                $assertionId,
                [
                    'file' => $expectedRel,
                    'range' => ['start' => ['line' => $expectedLine, 'character' => $expectedStart], 'end' => ['line' => $expectedLine, 'character' => $expectedEnd]],
                ],
                [
                    'file' => $actualRel,
                    'range' => $loc['range'],
                ],
                $message,
            );
        }
    }

    private static function extractLspHoverText(mixed $hover): string
    {
        if (!is_array($hover) || !isset($hover['contents'])) {
            return '';
        }
        $contents = $hover['contents'];
        if (is_string($contents)) {
            return $contents;
        }
        if (is_array($contents)) {
            if (is_string($contents['value'] ?? null)) {
                return $contents['value'];
            }
            $parts = [];
            foreach ($contents as $item) {
                if (is_string($item)) {
                    $parts[] = $item;
                } elseif (is_array($item) && is_string($item['value'] ?? null)) {
                    $parts[] = $item['value'];
                }
            }

            return implode("\n", $parts);
        }

        return '';
    }

    /**
     * @return list<string>
     */
    private static function extractLspCompletionLabels(mixed $completion): array
    {
        if (!is_array($completion)) {
            return [];
        }
        $items = isset($completion['items']) && is_array($completion['items'])
            ? $completion['items']
            : $completion;

        $labels = [];
        foreach ($items as $item) {
            if (is_array($item) && is_string($item['label'] ?? null)) {
                $labels[] = $item['label'];
            }
        }

        return $labels;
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
