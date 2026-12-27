<?php

declare(strict_types=1);

namespace Minspec\Symantics\Analysis\Tests\Extraction;

use Minspec\Symantics\Analysis\Domain\FactRole;
use Minspec\Symantics\Analysis\Extraction\PhpAstParser;
use Minspec\Symantics\Analysis\Extraction\PhpAttributeExtractor;
use Minspec\Symantics\Analysis\Snapshot\SnapshotFile;
use PHPUnit\Framework\TestCase;

final class PhpAttributeExtractorTest extends TestCase
{
    public function testGroupedImportsAliasesReversedNamedArgsAndExactBytes(): void
    {
        $carrierCode = <<<'PHP'
<?php
declare(strict_types=1);
namespace Vendor\Catalog;

use Attribute;
use Minspec\Symantics\Attribute\{Defines as Decl, References as Ref};

#[Attribute(Attribute::TARGET_CLASS)]
final class DeclareChannel
{
    public function __construct(
        #[Decl('messaging.channel')]
        public readonly string $channel,
    ) {}
}

#[Attribute(Attribute::TARGET_METHOD | Attribute::IS_REPEATABLE)]
final class PublishesTo
{
    public function __construct(
        #[Ref('messaging.channel')]
        public readonly string $channel,
        #[Ref('symfony.route')]
        public readonly string $callbackRoute,
    ) {}
}
PHP;

        $usageCode = <<<'PHP'
<?php
declare(strict_types=1);
namespace App\Messaging;

use Vendor\Catalog\{DeclareChannel as ChannelDef, PublishesTo as Emit};

#[ChannelDef('0')]
final class ZeroChannel {}

final class Publisher
{
    #[Emit(callbackRoute: 'notify_done', channel: '0')] #[Emit('0', 'notify_alt')]
    public function send(): void {}
}
PHP;

        $result = $this->runExtractor([
            'vendor/acme/cat/src/Carriers.php' => $carrierCode,
            'src/Usage.php' => $usageCode,
        ]);

        self::assertSame([], $result->gaps);
        self::assertSame(['messaging.channel', 'symfony.route'], $result->domains);
        self::assertCount(2, $result->carriers);

        // 1 definition ('0') + 4 references (2 channel refs + 2 route refs)
        self::assertCount(5, $result->facts);

        $defFacts = array_values(array_filter(
            $result->facts,
            static fn ($f): bool => $f->role === FactRole::Definition && $f->key->domain === 'messaging.channel',
        ));
        self::assertCount(1, $defFacts);
        self::assertSame('0', $defFacts[0]->key->value);
        self::assertNotNull($defFacts[0]->site->bytes);
        [$s, $e] = $defFacts[0]->site->bytes;
        self::assertSame("'0'", substr($usageCode, $s, $e - $s));

        $channelRefs = array_values(array_filter(
            $result->facts,
            static fn ($f): bool => $f->role === FactRole::Reference && $f->key->domain === 'messaging.channel',
        ));
        self::assertCount(2, $channelRefs);
        self::assertSame(0, $channelRefs[0]->site->ordinal);
        self::assertSame(1, $channelRefs[1]->site->ordinal);
        self::assertNotSame($channelRefs[0]->site->bytes, $channelRefs[1]->site->bytes);
    }

    public function testReportsScopedGapsForInvalidMarkersTargetsArgumentsNonLiteralsAndProfileViolations(): void
    {
        $code = <<<'PHP'
<?php
declare(strict_types=1);
namespace App\EdgeCases;

use Attribute;
use Minspec\Symantics\Attribute\Defines;
use Minspec\Symantics\Attribute\References;

#[Attribute(Attribute::TARGET_CLASS)]
final class BadFrameworkDef
{
    public function __construct(
        #[Defines('symfony.route')]
        public readonly string $route,
    ) {}
}

#[Attribute(Attribute::TARGET_CLASS)]
final class ConflictingMarker
{
    public function __construct(
        #[Defines('ops.job')]
        #[References('ops.job')]
        public readonly string $job,
    ) {}
}

#[Attribute(Attribute::TARGET_CLASS)]
final class JobDef
{
    public function __construct(
        #[Defines('ops.job')]
        public readonly string $name,
    ) {}
}

#[JobDef(self::CONST_NAME)]
#[JobDef(' leading_space')]
final class NonLiteralAndRepeat
{
    public const string CONST_NAME = 'x';

    #[JobDef('wrong_target')]
    public function run(): void {}
}

#[JobDef(Name: 'wrong_case')]
final class CaseMismatch {}
PHP;

        $result = $this->runExtractor(['src/EdgeCases.php' => $code]);
        $gapCodes = array_values(array_unique(array_map(static fn ($g): string => $g->code, $result->gaps)));
        sort($gapCodes);

        self::assertContains('marker.invalid', $gapCodes);
        self::assertContains('carrier.target_or_repeat', $gapCodes);
        self::assertContains('value.nonliteral', $gapCodes);
        self::assertContains('argument.invalid', $gapCodes);
        self::assertSame([], $result->facts);
    }

    public function testReportsOutsideProfileAndParseErrorWildcardGaps(): void
    {
        $carrier = <<<'PHP'
<?php
namespace App\V;
use Attribute;
use Minspec\Symantics\Attribute\Defines;

#[Attribute(Attribute::TARGET_CLASS)]
final class Tag {
    public function __construct(#[Defines('meta.tag')] public readonly string $tag) {}
}
#[Tag(' bad ')]
final class InvalidTag {}
PHP;

        $broken = "<?php\nnamespace App\\Broken;\nfinal class Oops { public function (\n";

        $result = $this->runExtractor([
            'src/Tag.php' => $carrier,
            'src/Broken.php' => $broken,
        ]);

        $codes = array_map(static fn ($g): string => $g->domain . ':' . $g->role->value . ':' . $g->code, $result->gaps);
        self::assertContains('meta.tag:definition:value.outside_profile', $codes);
        self::assertContains('*:definition:php.parse', $codes);
        self::assertContains('*:reference:php.parse', $codes);
    }

    /**
     * @param array<string, string> $files
     */
    private function runExtractor(array $files): \Minspec\Symantics\Analysis\Extraction\ExtractionResult
    {
        $snapshotFiles = [];
        foreach ($files as $path => $content) {
            $snapshotFiles[$path] = new SnapshotFile(
                relativePath: $path,
                content: $content,
                sha256: hash('sha256', $content),
                fromBuffer: true,
                isPackageDeclaration: str_starts_with($path, 'vendor/'),
            );
        }

        $parsed = (new PhpAstParser())->parseAll($snapshotFiles);

        return (new PhpAttributeExtractor())->extract($parsed);
    }
}
