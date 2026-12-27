<?php

declare(strict_types=1);

namespace Minspec\Symantics\Analysis\Config;

use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\ConfigurationInterface;

final class WorkspaceConfiguration implements ConfigurationInterface
{
    public const array DEFAULT_SOURCES = ['src', 'templates', 'translations', 'config'];

    public function getConfigTreeBuilder(): TreeBuilder
    {
        $treeBuilder = new TreeBuilder('symantics');
        $rootNode = $treeBuilder->getRootNode();

        $rootNode
            ->children()
                ->scalarNode('application')
                    ->defaultNull()
                    ->validate()
                        ->ifTrue(static fn (mixed $v): bool => $v !== null && (!is_string($v) || trim($v) === ''))
                        ->thenInvalid('Option "application" must be a non-empty string.')
                    ->end()
                ->end()
                ->scalarNode('environment')
                    ->defaultNull()
                    ->validate()
                        ->ifTrue(static fn (mixed $v): bool => $v !== null && (!is_string($v) || trim($v) === ''))
                        ->thenInvalid('Option "environment" must be a non-empty string.')
                    ->end()
                ->end()
                ->arrayNode('sources')
                    ->scalarPrototype()
                        ->cannotBeEmpty()
                        ->validate()
                            ->ifTrue(static fn (mixed $v): bool => !is_string($v) || trim($v) === '')
                            ->thenInvalid('Each entry in "sources" must be a non-empty string path.')
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('exclude')
                    ->defaultValue([])
                    ->scalarPrototype()
                        ->cannotBeEmpty()
                        ->validate()
                            ->ifTrue(static fn (mixed $v): bool => !is_string($v) || trim($v) === '')
                            ->thenInvalid('Each entry in "exclude" must be a non-empty string path.')
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('providers')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('php_attributes')->defaultTrue()->end()
                        ->booleanNode('symfony_routes')->defaultTrue()->end()
                        ->booleanNode('twig')->defaultTrue()->end()
                    ->end()
                ->end()
                ->scalarNode('route_name_prefix')
                    ->defaultValue('')
                    ->validate()
                        ->ifTrue(static fn (mixed $v): bool => !is_string($v))
                        ->thenInvalid('Option "route_name_prefix" must be a string.')
                    ->end()
                ->end()
            ->end();

        return $treeBuilder;
    }
}
