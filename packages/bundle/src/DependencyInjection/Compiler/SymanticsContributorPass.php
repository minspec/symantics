<?php

declare(strict_types=1);

namespace Minspec\SymanticsBundle\DependencyInjection\Compiler;

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

final class SymanticsContributorPass implements CompilerPassInterface
{
    public const string CONTRIBUTOR_TAG = 'minspec_symantics.contributor';

    public function process(ContainerBuilder $container): void
    {
        $serviceIds = array_keys($container->findTaggedServiceIds(self::CONTRIBUTOR_TAG));
        sort($serviceIds, SORT_STRING);

        if ($container->hasDefinition('minspec_symantics.build_metadata')) {
            $metadataDef = $container->getDefinition('minspec_symantics.build_metadata');
            $metadataDef->setArgument('$contributorServiceIds', $serviceIds);
            $metadataDef->setPublic(false);
        }
    }
}
