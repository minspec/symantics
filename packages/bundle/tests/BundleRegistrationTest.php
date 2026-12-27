<?php

declare(strict_types=1);

namespace Minspec\SymanticsBundle\Tests;

use FilesystemIterator;
use Minspec\SymanticsBundle\MinspecSymanticsBundle;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Component\Config\Definition\ArrayNode;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\Argument\IteratorArgument;
use Symfony\Component\DependencyInjection\Argument\ServiceLocatorArgument;
use Symfony\Component\DependencyInjection\Argument\TaggedIteratorArgument;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpKernel\Kernel;

final class BundleRegistrationTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/symantics-bundle-test-' . bin2hex(random_bytes(6));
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

    public function testBundleDefinesConfigurationTreeAndBootsCleanly(): void
    {
        $bundle = new MinspecSymanticsBundle();
        $extension = $bundle->getContainerExtension();
        self::assertNotNull($extension);
        self::assertSame('minspec_symantics', $extension->getAlias());

        $configuration = $extension->getConfiguration([], new ContainerBuilder());
        self::assertNotNull($configuration, 'MinspecSymanticsBundle must define a configuration tree in configure().');

        $tree = $configuration->getConfigTreeBuilder()->buildTree();
        self::assertInstanceOf(ArrayNode::class, $tree);
        self::assertNotEmpty(
            $tree->getChildren(),
            'MinspecSymanticsBundle::configure() must expose explicit runtime configuration options.',
        );

        $inspector = new ContainerInspectorPass();
        $kernel = new MinimalSymanticsTestKernel($this->tempDir, $inspector);
        $kernel->boot();
        $kernel->shutdown();

        self::assertNotEmpty($inspector->prefixedServiceIds, 'Bundle kernel boot must register minspec_symantics.* services.');
    }

    public function testBundleRegistersPrivatePrefixedServicesAndCollectsTaggedContributors(): void
    {
        $inspector = new ContainerInspectorPass();
        $kernel = new MinimalSymanticsTestKernel($this->tempDir, $inspector, registerTestContributor: true);
        $kernel->boot();
        $kernel->shutdown();

        self::assertNotEmpty(
            $inspector->prefixedServiceIds,
            'MinspecSymanticsBundle must register explicit services prefixed with minspec_symantics.',
        );

        foreach ($inspector->prefixedServicePublicFlags as $serviceId => $isPublic) {
            self::assertFalse(
                $isPublic,
                sprintf('Bundle service "%s" must be private.', $serviceId),
            );
        }

        self::assertTrue(
            $inspector->collectsTaggedContributors,
            'MinspecSymanticsBundle must collect trusted contributors tagged with minspec_symantics.contributor.',
        );
    }
}

final class MinimalSymanticsTestKernel extends Kernel
{
    public function __construct(
        private readonly string $workDir,
        private readonly ContainerInspectorPass $inspector,
        private readonly bool $registerTestContributor = false,
    ) {
        parent::__construct('test', true);
    }

    public function registerBundles(): iterable
    {
        return [
            new FrameworkBundle(),
            new MinspecSymanticsBundle(),
        ];
    }

    public function registerContainerConfiguration(LoaderInterface $loader): void
    {
        $loader->load(function (ContainerBuilder $container): void {
            $container->loadFromExtension('framework', [
                'secret' => 'test-secret',
                'test' => true,
                'http_method_override' => false,
                'handle_all_throwables' => true,
            ]);
            $container->loadFromExtension('minspec_symantics', []);

            if ($this->registerTestContributor) {
                $def = new Definition(DummySymanticsContributor::class);
                $def->addTag('minspec_symantics.contributor');
                $container->setDefinition('test.symantics.dummy_contributor', $def);
            }
        });
    }

    protected function build(ContainerBuilder $container): void
    {
        $container->addCompilerPass($this->inspector);
    }

    public function getProjectDir(): string
    {
        return $this->workDir;
    }

    public function getCacheDir(): string
    {
        return $this->workDir . '/cache';
    }

    public function getLogDir(): string
    {
        return $this->workDir . '/log';
    }
}

final class ContainerInspectorPass implements CompilerPassInterface
{
    /** @var list<string> */
    public array $prefixedServiceIds = [];

    /** @var array<string, bool> */
    public array $prefixedServicePublicFlags = [];

    public bool $collectsTaggedContributors = false;

    public function process(ContainerBuilder $container): void
    {
        foreach ($container->getDefinitions() as $id => $definition) {
            if (!str_starts_with($id, 'minspec_symantics.')) {
                continue;
            }
            $this->prefixedServiceIds[] = $id;
            $this->prefixedServicePublicFlags[$id] = $definition->isPublic();

            foreach ($definition->getArguments() as $arg) {
                if ($this->argumentReferencesContributor($arg)) {
                    $this->collectsTaggedContributors = true;
                }
            }
            foreach ($definition->getMethodCalls() as $call) {
                foreach ($call[1] ?? [] as $arg) {
                    if ($this->argumentReferencesContributor($arg)) {
                        $this->collectsTaggedContributors = true;
                    }
                }
            }
        }
    }

    private function argumentReferencesContributor(mixed $arg): bool
    {
        if ($arg instanceof TaggedIteratorArgument && $arg->getTag() === 'minspec_symantics.contributor') {
            return true;
        }
        if ($arg instanceof ServiceLocatorArgument) {
            $tagged = $arg->getTaggedIteratorArgument();
            if ($tagged !== null && $tagged->getTag() === 'minspec_symantics.contributor') {
                return true;
            }
            foreach ($arg->getValues() as $value) {
                if ($this->argumentReferencesContributor($value)) {
                    return true;
                }
            }
        }
        if ($arg instanceof Reference && (string) $arg === 'test.symantics.dummy_contributor') {
            return true;
        }
        if ($arg instanceof IteratorArgument) {
            foreach ($arg->getValues() as $value) {
                if ($this->argumentReferencesContributor($value)) {
                    return true;
                }
            }
        }
        if (is_array($arg)) {
            foreach ($arg as $item) {
                if ($this->argumentReferencesContributor($item)) {
                    return true;
                }
            }
        }

        return false;
    }
}

final class DummySymanticsContributor
{
}
