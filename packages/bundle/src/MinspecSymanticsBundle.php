<?php

declare(strict_types=1);

namespace Minspec\SymanticsBundle;

use Minspec\SymanticsBundle\Contract\SymanticsContributorInterface;
use Minspec\SymanticsBundle\DependencyInjection\Compiler\SymanticsContributorPass;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;

final class MinspecSymanticsBundle extends AbstractBundle
{
    protected string $extensionAlias = 'minspec_symantics';

    public function configure(DefinitionConfigurator $definition): void
    {
        $definition->rootNode()
            ->children()
                ->booleanNode('enabled')
                    ->defaultTrue()
                ->end()
                ->scalarNode('project_root')
                    ->defaultValue('%kernel.project_dir%')
                ->end()
                ->scalarNode('environment')
                    ->defaultValue('%kernel.environment%')
                ->end()
                ->booleanNode('trust_runtime_observation')
                    ->defaultFalse()
                ->end()
                ->arrayNode('sources')
                    ->scalarPrototype()->cannotBeEmpty()->end()
                    ->defaultValue(['src', 'templates', 'translations', 'config'])
                ->end()
                ->arrayNode('exclude')
                    ->scalarPrototype()->cannotBeEmpty()->end()
                    ->defaultValue([])
                ->end()
                ->arrayNode('runtime')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('collect_routes')->defaultTrue()->end()
                        ->booleanNode('collect_tags')->defaultTrue()->end()
                        ->booleanNode('collect_listeners')->defaultTrue()->end()
                    ->end()
                ->end()
            ->end();
    }

    /**
     * @param array<string, mixed> $config
     */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $container->parameters()
            ->set('minspec_symantics.enabled', (bool) ($config['enabled'] ?? true))
            ->set('minspec_symantics.project_root', (string) ($config['project_root'] ?? '%kernel.project_dir%'))
            ->set('minspec_symantics.environment', (string) ($config['environment'] ?? '%kernel.environment%'))
            ->set('minspec_symantics.trust_runtime_observation', (bool) ($config['trust_runtime_observation'] ?? false))
            ->set('minspec_symantics.sources', is_array($config['sources'] ?? null) ? $config['sources'] : ['src', 'templates', 'translations', 'config'])
            ->set('minspec_symantics.exclude', is_array($config['exclude'] ?? null) ? $config['exclude'] : [])
            ->set('minspec_symantics.runtime', is_array($config['runtime'] ?? null) ? $config['runtime'] : []);

        $builder->registerForAutoconfiguration(SymanticsContributorInterface::class)
            ->addTag(SymanticsContributorPass::CONTRIBUTOR_TAG);

        $container->import('../config/services.php');
    }

    public function build(ContainerBuilder $container): void
    {
        parent::build($container);
        $container->addCompilerPass(new SymanticsContributorPass());
    }
}
