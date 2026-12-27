<?php

declare(strict_types=1);

namespace Minspec\Symantics\Attribute\Tests;

use Attribute;
use Minspec\Symantics\Attribute\Defines;
use Minspec\Symantics\Attribute\References;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;

final class MarkersTest extends TestCase
{
    public function testDefinesTargetsParameterIsNonRepeatableAndExposesDomain(): void
    {
        $class = new ReflectionClass(Defines::class);
        $attrs = $class->getAttributes(Attribute::class);

        self::assertCount(1, $attrs, 'Defines must declare #[Attribute(Attribute::TARGET_PARAMETER)].');
        /** @var Attribute $attribute */
        $attribute = $attrs[0]->newInstance();
        self::assertSame(
            Attribute::TARGET_PARAMETER,
            $attribute->flags,
            'Defines must target parameters only and must not be repeatable.',
        );

        self::assertTrue($class->hasProperty('domain'));
        $domainProp = new ReflectionProperty(Defines::class, 'domain');
        self::assertTrue($domainProp->isPublic());
        self::assertTrue($domainProp->isReadOnly());

        $marker = new Defines('demo.panel');
        self::assertSame('demo.panel', $marker->domain);
    }

    public function testReferencesTargetsParameterIsNonRepeatableAndExposesDomain(): void
    {
        $class = new ReflectionClass(References::class);
        $attrs = $class->getAttributes(Attribute::class);

        self::assertCount(1, $attrs, 'References must declare #[Attribute(Attribute::TARGET_PARAMETER)].');
        /** @var Attribute $attribute */
        $attribute = $attrs[0]->newInstance();
        self::assertSame(
            Attribute::TARGET_PARAMETER,
            $attribute->flags,
            'References must target parameters only and must not be repeatable.',
        );

        self::assertTrue($class->hasProperty('domain'));
        $domainProp = new ReflectionProperty(References::class, 'domain');
        self::assertTrue($domainProp->isPublic());
        self::assertTrue($domainProp->isReadOnly());

        $marker = new References('symfony.route');
        self::assertSame('symfony.route', $marker->domain);
    }

    public function testReflectionInstantiatesBothMarkersOnCarrierConstructorParameters(): void
    {
        $constructor = new ReflectionMethod(SampleCarrierAttribute::class, '__construct');
        $params = $constructor->getParameters();

        self::assertCount(2, $params);

        $definesAttrs = $params[0]->getAttributes(Defines::class);
        self::assertCount(1, $definesAttrs);
        $defines = $definesAttrs[0]->newInstance();
        self::assertInstanceOf(Defines::class, $defines);
        self::assertSame('acme.widget', $defines->domain);

        $referencesAttrs = $params[1]->getAttributes(References::class);
        self::assertCount(1, $referencesAttrs);
        $references = $referencesAttrs[0]->newInstance();
        self::assertInstanceOf(References::class, $references);
        self::assertSame('symfony.route', $references->domain);
    }
}

#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD)]
final class SampleCarrierAttribute
{
    public function __construct(
        #[Defines('acme.widget')]
        public readonly string $widget,
        #[References('symfony.route')]
        public readonly string $route,
    ) {
    }
}
