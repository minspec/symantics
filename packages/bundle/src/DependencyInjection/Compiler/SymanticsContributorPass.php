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

        /** @var array<string, list<string>> $taggedServices */
        $taggedServices = [];
        $allTags = $container->findTags();
        sort($allTags, SORT_STRING);
        foreach ($allTags as $tag) {
            $ids = array_keys($container->findTaggedServiceIds($tag));
            sort($ids, SORT_STRING);
            $taggedServices[$tag] = $ids;
        }

        $rawEnv = $container->hasParameter('minspec_symantics.environment')
            ? $container->getParameter('minspec_symantics.environment')
            : ($container->hasParameter('kernel.environment') ? $container->getParameter('kernel.environment') : 'dev');
        $resolvedEnv = (string) $container->getParameterBag()->resolveValue($rawEnv);

        $containerClass = $container->hasParameter('kernel.container_class')
            ? (string) $container->getParameterBag()->resolveValue($container->getParameter('kernel.container_class'))
            : '';

        $buildId = 'symantics-build-' . substr(hash('sha256', json_encode([
            'environment' => $resolvedEnv,
            'container_class' => $containerClass,
            'contributors' => $serviceIds,
            'tags' => $taggedServices,
        ], JSON_THROW_ON_ERROR)), 0, 16);

        if ($container->hasDefinition('minspec_symantics.build_metadata')) {
            $metadataDef = $container->getDefinition('minspec_symantics.build_metadata');
            $metadataDef->setArgument('$contributorServiceIds', $serviceIds);
            $metadataDef->setArgument('$taggedServices', $taggedServices);
            $metadataDef->setArgument('$buildId', $buildId);
            $metadataDef->setPublic(false);
        }
    }
}
