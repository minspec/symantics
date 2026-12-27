<?php

declare(strict_types=1);

namespace Minspec\Symantics\Analysis\Tests\Domain;

use Minspec\Symantics\Analysis\Domain\Fact;
use Minspec\Symantics\Analysis\Domain\FactRole;
use Minspec\Symantics\Analysis\Domain\Gap;
use Minspec\Symantics\Analysis\Domain\Resolver;
use Minspec\Symantics\Analysis\Domain\Scope;
use Minspec\Symantics\Analysis\Domain\SemanticKey;
use Minspec\Symantics\Analysis\Domain\Site;
use Minspec\Symantics\Analysis\Domain\SnapshotFacts;
use PHPUnit\Framework\TestCase;

/**
 * Pure domain extraction-rehearsal test for the semantic resolver.
 *
 * Imports only classes under Minspec\Symantics\Analysis\Domain\ and PHPUnit.
 * Must run in a disposable PHP-only directory without PhpParser, Symfony, Twig,
 * CLI, LSP, or access to the rest of the repository checkout.
 */
final class ResolverTest extends TestCase
{
    private const string SNAPSHOT = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    public function testPanelLookupResolvesToPanelAloneWhenIconSharesValue(): void
    {
        $scope = new Scope(application: 'app', environment: 'dev', view: 'source');
        $panelKey = new SemanticKey(domain: 'demo.panel', value: 'checkout');
        $iconKey = new SemanticKey(domain: 'demo.icon', value: 'checkout');

        $panelDef = new Site(
            owner: 'Fixture\\App\\Panel\\CheckoutPanel',
            file: 'src/Panel/CheckoutPanel.php',
            rule: 'attribute:Fixture\\Vocab\\AsPanel::$name',
            line: 9,
            bytes: [120, 130],
            ordinal: 0,
        );
        $iconDef = new Site(
            owner: 'Fixture\\App\\Icon\\CheckoutIcon',
            file: 'src/Icon/CheckoutIcon.php',
            rule: 'attribute:Fixture\\Vocab\\AsIcon::$name',
            line: 9,
            bytes: [115, 125],
            ordinal: 0,
        );
        $panelRef = new Site(
            owner: 'Fixture\\App\\Controller\\ShopController::show',
            file: 'src/Controller/ShopController.php',
            rule: 'attribute:Fixture\\Vocab\\Opens::$panel',
            line: 11,
            bytes: [210, 220],
            ordinal: 0,
        );

        $snapshot = new SnapshotFacts(
            scope: $scope,
            snapshot: self::SNAPSHOT,
            facts: [
                new Fact(key: $panelKey, role: FactRole::Definition, site: $panelDef),
                new Fact(key: $iconKey, role: FactRole::Definition, site: $iconDef),
                new Fact(key: $panelKey, role: FactRole::Reference, site: $panelRef),
            ],
            gaps: [],
        );

        $resolver = new Resolver();

        $panelResult = $resolver->resolve($snapshot, $panelKey);
        self::assertSame('resolved', $this->stateValue($panelResult));
        self::assertCount(1, $panelResult->definitions);
        self::assertSame('Fixture\\App\\Panel\\CheckoutPanel', $panelResult->definitions[0]->owner);
        self::assertSame('src/Panel/CheckoutPanel.php', $panelResult->definitions[0]->file);
        self::assertSame(9, $panelResult->definitions[0]->line);
        self::assertSame([120, 130], $panelResult->definitions[0]->bytes);
        self::assertCount(1, $panelResult->references);
        self::assertSame([], $panelResult->definitionGaps);
        self::assertSame([], $panelResult->referenceGaps);

        $serialized = $panelResult->toArray();
        self::assertSame(1, $serialized['version']);
        self::assertSame('resolved', $serialized['state']);
        self::assertSame(['domain' => 'demo.panel', 'value' => 'checkout'], $serialized['key']);
        self::assertCount(1, $serialized['definitions']);

        $iconResult = $resolver->resolve($snapshot, $iconKey);
        self::assertSame('resolved', $this->stateValue($iconResult));
        self::assertCount(1, $iconResult->definitions);
        self::assertSame('Fixture\\App\\Icon\\CheckoutIcon', $iconResult->definitions[0]->owner);
        self::assertSame([], $iconResult->references);
    }

    public function testSecondPanelDefinitionSurvivesAsAmbiguous(): void
    {
        $scope = new Scope(application: 'app', environment: 'dev', view: 'source');
        $panelKey = new SemanticKey(domain: 'demo.panel', value: 'checkout');
        $iconKey = new SemanticKey(domain: 'demo.icon', value: 'checkout');

        $panelDef1 = new Site(
            owner: 'Fixture\\App\\Panel\\CheckoutPanel',
            file: 'src/Panel/CheckoutPanel.php',
            rule: 'attribute:Fixture\\Vocab\\AsPanel::$name',
            line: 9,
            bytes: [120, 130],
            ordinal: 0,
        );
        $panelDef2 = new Site(
            owner: 'Fixture\\App\\Panel\\AlternateCheckoutPanel',
            file: 'src/Panel/AlternateCheckoutPanel.php',
            rule: 'attribute:Fixture\\Vocab\\AsPanel::$name',
            line: 9,
            bytes: [120, 130],
            ordinal: 0,
        );
        $iconDef = new Site(
            owner: 'Fixture\\App\\Icon\\CheckoutIcon',
            file: 'src/Icon/CheckoutIcon.php',
            rule: 'attribute:Fixture\\Vocab\\AsIcon::$name',
            line: 9,
            bytes: [115, 125],
            ordinal: 0,
        );

        $snapshot = new SnapshotFacts(
            scope: $scope,
            snapshot: self::SNAPSHOT,
            facts: [
                new Fact(key: $panelKey, role: FactRole::Definition, site: $panelDef1),
                new Fact(key: $panelKey, role: FactRole::Definition, site: $panelDef2),
                new Fact(key: $iconKey, role: FactRole::Definition, site: $iconDef),
            ],
            gaps: [],
        );

        $result = (new Resolver())->resolve($snapshot, $panelKey);

        self::assertSame('ambiguous', $this->stateValue($result));
        self::assertSame([], $result->definitionGaps);
        self::assertCount(2, $result->definitions);

        $owners = array_map(static fn (Site $site): string => $site->owner, $result->definitions);
        sort($owners);
        self::assertSame([
            'Fixture\\App\\Panel\\AlternateCheckoutPanel',
            'Fixture\\App\\Panel\\CheckoutPanel',
        ], $owners);
    }

    public function testDefinitionGapProducesUnknownWhileRetainingBothObservedCandidates(): void
    {
        $scope = new Scope(application: 'app', environment: 'dev', view: 'source');
        $panelKey = new SemanticKey(domain: 'demo.panel', value: 'checkout');
        $iconKey = new SemanticKey(domain: 'demo.icon', value: 'checkout');

        $panelDef1 = new Site(
            owner: 'Fixture\\App\\Panel\\CheckoutPanel',
            file: 'src/Panel/CheckoutPanel.php',
            rule: 'attribute:Fixture\\Vocab\\AsPanel::$name',
            line: 9,
            bytes: [120, 130],
            ordinal: 0,
        );
        $panelDef2 = new Site(
            owner: 'Fixture\\App\\Panel\\AlternateCheckoutPanel',
            file: 'src/Panel/AlternateCheckoutPanel.php',
            rule: 'attribute:Fixture\\Vocab\\AsPanel::$name',
            line: 9,
            bytes: [120, 130],
            ordinal: 0,
        );
        $iconDef = new Site(
            owner: 'Fixture\\App\\Icon\\CheckoutIcon',
            file: 'src/Icon/CheckoutIcon.php',
            rule: 'attribute:Fixture\\Vocab\\AsIcon::$name',
            line: 9,
            bytes: [115, 125],
            ordinal: 0,
        );

        $snapshot = new SnapshotFacts(
            scope: $scope,
            snapshot: self::SNAPSHOT,
            facts: [
                new Fact(key: $panelKey, role: FactRole::Definition, site: $panelDef1),
                new Fact(key: $panelKey, role: FactRole::Definition, site: $panelDef2),
                new Fact(key: $iconKey, role: FactRole::Definition, site: $iconDef),
            ],
            gaps: [
                new Gap(domain: 'demo.panel', role: FactRole::Definition, code: 'source.missing'),
            ],
        );

        $resolver = new Resolver();

        $panelResult = $resolver->resolve($snapshot, $panelKey);
        self::assertSame('unknown', $this->stateValue($panelResult));
        self::assertSame(['source.missing'], $panelResult->definitionGaps);
        self::assertCount(2, $panelResult->definitions, 'Observed panel candidates must be retained even when unknown.');

        // Unrelated domain without a definition gap stays resolved.
        $iconResult = $resolver->resolve($snapshot, $iconKey);
        self::assertSame('resolved', $this->stateValue($iconResult));
        self::assertSame([], $iconResult->definitionGaps);
        self::assertCount(1, $iconResult->definitions);
    }

    public function testMissingKeyPreservesReferencesAndReferenceGapDoesNotDemoteUniqueDefinition(): void
    {
        $scope = new Scope(application: 'app', environment: 'dev', view: 'source');
        $missingKey = new SemanticKey(domain: 'ui.component', value: 'Accordion:Item');
        $routeKey = new SemanticKey(domain: 'symfony.route', value: 'web_shop_show');

        $missingRef = new Site(
            owner: 'Fixture\\Ui\\Page\\FaqPage',
            file: 'src/Page/FaqPage.php',
            rule: 'attribute:Fixture\\Ui\\Vocabulary\\UsesComponent::$component',
            line: 9,
            bytes: [140, 156],
            ordinal: 0,
        );
        $routeDef = new Site(
            owner: 'Fixture\\Routes\\Controller\\ShopController::show',
            file: 'src/Controller/ShopController.php',
            rule: 'symfony:route',
            line: 14,
            bytes: [290, 296],
            ordinal: 0,
        );
        $routeRef = new Site(
            owner: 'templates/shop/show.html.twig',
            file: 'templates/shop/show.html.twig',
            rule: 'twig:path',
            line: 1,
            bytes: [17, 32],
            ordinal: 0,
        );

        $snapshot = new SnapshotFacts(
            scope: $scope,
            snapshot: self::SNAPSHOT,
            facts: [
                new Fact(key: $missingKey, role: FactRole::Reference, site: $missingRef),
                new Fact(key: $routeKey, role: FactRole::Definition, site: $routeDef),
                new Fact(key: $routeKey, role: FactRole::Reference, site: $routeRef),
            ],
            gaps: [
                new Gap(domain: 'symfony.route', role: FactRole::Reference, code: 'twig.dynamic'),
            ],
        );

        $resolver = new Resolver();

        $missingResult = $resolver->resolve($snapshot, $missingKey);
        self::assertSame('missing', $this->stateValue($missingResult));
        self::assertSame([], $missingResult->definitions);
        self::assertSame([], $missingResult->definitionGaps);
        self::assertCount(1, $missingResult->references);
        self::assertSame('src/Page/FaqPage.php', $missingResult->references[0]->file);

        $routeResult = $resolver->resolve($snapshot, $routeKey);
        self::assertSame(
            'resolved',
            $this->stateValue($routeResult),
            'A reference gap must not demote a uniquely resolved definition to unknown.',
        );
        self::assertCount(1, $routeResult->definitions);
        self::assertCount(1, $routeResult->references);
        self::assertSame([], $routeResult->definitionGaps);
        self::assertSame(['twig.dynamic'], $routeResult->referenceGaps);
    }

    public function testIdenticalSiteDeduplicatesWhileDistinctSitesOnSameOwnerSurvive(): void
    {
        $scope = new Scope(application: 'app', environment: 'dev', view: 'source');
        $dedupKey = new SemanticKey(domain: 'symfony.route', value: 'web_shop_show');
        $dupKey = new SemanticKey(domain: 'symfony.route', value: 'web_shop_dup');

        $sameSite = new Site(
            owner: 'Fixture\\Routes\\Controller\\ShopController::show',
            file: 'src/Controller/ShopController.php',
            rule: 'symfony:route',
            line: 14,
            bytes: [290, 296],
            ordinal: 0,
        );
        $dupSite1 = new Site(
            owner: 'Fixture\\Routes\\Controller\\ShopController::show',
            file: 'src/Controller/ShopController.php',
            rule: 'symfony:route',
            line: 15,
            bytes: [320, 326],
            ordinal: 0,
        );
        $dupSite2 = new Site(
            owner: 'Fixture\\Routes\\Controller\\ShopController::show',
            file: 'src/Controller/ShopController.php',
            rule: 'symfony:route',
            line: 16,
            bytes: [355, 361],
            ordinal: 1,
        );

        $snapshot = new SnapshotFacts(
            scope: $scope,
            snapshot: self::SNAPSHOT,
            facts: [
                new Fact(key: $dedupKey, role: FactRole::Definition, site: $sameSite),
                new Fact(key: $dedupKey, role: FactRole::Definition, site: $sameSite),
                new Fact(key: $dupKey, role: FactRole::Definition, site: $dupSite1),
                new Fact(key: $dupKey, role: FactRole::Definition, site: $dupSite2),
            ],
            gaps: [],
        );

        $resolver = new Resolver();

        $dedupResult = $resolver->resolve($snapshot, $dedupKey);
        self::assertSame('resolved', $this->stateValue($dedupResult));
        self::assertCount(1, $dedupResult->definitions);

        $dupResult = $resolver->resolve($snapshot, $dupKey);
        self::assertSame('ambiguous', $this->stateValue($dupResult));
        self::assertCount(2, $dupResult->definitions);
    }

    private function stateValue(object $result): string
    {
        $state = $result->state;

        return $state instanceof \BackedEnum ? (string) $state->value : (string) $state;
    }
}
