<?php

declare(strict_types=1);

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

use Minspec\Symantics\Analysis\Application\Analyzer;
use Minspec\Symantics\Analysis\Domain\Resolver;
use Minspec\SymanticsBundle\Command\ObserveCommand;
use Minspec\SymanticsBundle\Metadata\BuildMetadata;
use Minspec\SymanticsBundle\Registry\ContributorRegistry;

return static function (ContainerConfigurator $container): void {
    $services = $container->services()
        ->defaults()
        ->private();

    $services->set('minspec_symantics.resolver', Resolver::class)
        ->private();

    $services->set('minspec_symantics.analyzer', Analyzer::class)
        ->private()
        ->arg('$resolver', service('minspec_symantics.resolver'));

    $services->set('minspec_symantics.contributor_registry', ContributorRegistry::class)
        ->private()
        ->arg('$contributors', tagged_iterator('minspec_symantics.contributor'));

    $services->set('minspec_symantics.build_metadata', BuildMetadata::class)
        ->private()
        ->arg('$environment', param('minspec_symantics.environment'))
        ->arg('$trustRuntimeObservation', param('minspec_symantics.trust_runtime_observation'))
        ->arg('$contributorServiceIds', []);

    $services->set('minspec_symantics.command.observe', ObserveCommand::class)
        ->private()
        ->tag('console.command');
};
