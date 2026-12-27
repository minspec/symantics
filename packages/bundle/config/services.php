<?php

declare(strict_types=1);

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

use Minspec\Symantics\Analysis\Application\Analyzer;
use Minspec\Symantics\Analysis\Domain\Resolver;
use Minspec\SymanticsBundle\Command\ObserveCommand;
use Minspec\SymanticsBundle\Metadata\BuildMetadata;
use Minspec\SymanticsBundle\Registry\ContributorRegistry;
use Minspec\SymanticsBundle\Runtime\RedirectComparison;
use Minspec\SymanticsBundle\Runtime\RuntimeObserver;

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
        ->arg('$contributorServiceIds', [])
        ->arg('$taggedServices', [])
        ->arg('$buildId', '');

    $services->set('minspec_symantics.redirect_comparison', RedirectComparison::class)
        ->private();

    $services->set('minspec_symantics.runtime_observer', RuntimeObserver::class)
        ->private()
        ->arg('$projectRoot', param('minspec_symantics.project_root'))
        ->arg('$environment', param('minspec_symantics.environment'))
        ->arg('$router', service('router')->nullOnInvalid())
        ->arg('$eventDispatcher', service('event_dispatcher')->nullOnInvalid())
        ->arg('$buildMetadata', service('minspec_symantics.build_metadata'))
        ->arg('$analyzer', service('minspec_symantics.analyzer'));

    $services->set('minspec_symantics.command.observe', ObserveCommand::class)
        ->private()
        ->arg('$observer', service('minspec_symantics.runtime_observer'))
        ->arg('$httpKernel', service('http_kernel')->nullOnInvalid())
        ->arg('$analyzer', service('minspec_symantics.analyzer'))
        ->arg('$redirectComparison', service('minspec_symantics.redirect_comparison'))
        ->arg('$projectRoot', param('minspec_symantics.project_root'))
        ->arg('$environment', param('minspec_symantics.environment'))
        ->tag('console.command');
};
