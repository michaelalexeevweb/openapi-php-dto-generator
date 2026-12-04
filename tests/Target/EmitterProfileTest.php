<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Target;

use InvalidArgumentException;
use OpenapiPhpDtoGenerator\Command\Target\Capabilities;
use OpenapiPhpDtoGenerator\Command\Target\Emission\BuiltUnionCollectionItems;
use OpenapiPhpDtoGenerator\Command\Target\Emission\DecodedUnionCollectionItems;
use OpenapiPhpDtoGenerator\Command\Target\Emission\DiscardableCopyResult;
use OpenapiPhpDtoGenerator\Command\Target\Emission\EmitterProfileFactory;
use OpenapiPhpDtoGenerator\Command\Target\Emission\NoDiscardCopyResult;
use OpenapiPhpDtoGenerator\Command\Target\Emission\Php84Syntax;
use OpenapiPhpDtoGenerator\Command\Target\Emission\Php85Syntax;
use OpenapiPhpDtoGenerator\Command\Target\Emission\PortableSyntax;
use OpenapiPhpDtoGenerator\Command\Target\Emission\Syntax;
use OpenapiPhpDtoGenerator\Command\Target\Target;
use OpenapiPhpDtoGenerator\Command\Target\Version;
use OpenapiPhpDtoGenerator\Tests\GenerationMode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Capabilities are the only place a version is compared; the profile picks a strategy per slot from them.
 */
final class EmitterProfileTest extends TestCase
{
    /**
     * A PHP target turns on no framework capability: PHP 99 in every mode still leaves the symfony
     * serializer's threshold off.
     */
    public function testNoPhpVersionTurnsAFrameworkCapabilityOn(): void
    {
        foreach (GenerationMode::cases() as $mode) {
            $future = Capabilities::of(new Target(mode: $mode->value, php: Version::fromString('99'), framework: null));

            $this->assertFalse($future->has(Capabilities::SYMFONY_UNION_COLLECTIONS), $mode->value);
        }
    }

    /**
     * PHP 8.4 syntax: on from `--php=8.4` in every mode whose output has a longer 8.3 spelling to replace;
     * runtime DTOs carry none, so it stays off there.
     */
    public function testPhp84SyntaxHasItsThreshold(): void
    {
        foreach (GenerationMode::cases() as $mode) {
            $php = static fn(string $version): Capabilities => Capabilities::of(new Target(mode: $mode->value, php: Version::fromString($version), framework: null));
            $applies = $mode !== GenerationMode::Runtime;

            $this->assertFalse($php('8.3')->has(Capabilities::PHP84_SYNTAX), $mode->value . ' 8.3');
            $this->assertSame($applies, $php('8.4')->has(Capabilities::PHP84_SYNTAX), $mode->value . ' 8.4');
            $this->assertSame($applies, $php('9')->has(Capabilities::PHP84_SYNTAX), $mode->value . ' 9');
        }
    }

    public function testTheSyntaxSlotPicksItsStrategy(): void
    {
        $minimum = EmitterProfileFactory::forTarget(Target::minimum('yii3'))->syntax;
        $php84 = EmitterProfileFactory::forTarget(new Target(mode: 'yii3', php: Version::fromString('8.4'), framework: null))->syntax;

        $php85 = EmitterProfileFactory::forTarget(new Target(mode: 'laravel', php: Version::fromString('8.5'), framework: null))->syntax;

        $this->assertInstanceOf(PortableSyntax::class, $minimum);
        $this->assertInstanceOf(Php84Syntax::class, $php84);
        $this->assertInstanceOf(Php85Syntax::class, $php85);
        foreach (Syntax::FEATURES as $feature) {
            $this->assertFalse($minimum->uses($feature), $feature);
            $this->assertSame(in_array($feature, Syntax::PHP84_FEATURES, true), $php84->uses($feature), $feature);
            $this->assertTrue($php85->uses($feature), $feature);
        }
    }

    /**
     * PHP 8.5 syntax: on from `--php=8.5` in the modes that have a construct it shortens (a cloned copy,
     * the last item of a list); symfony and yii3 have none, and keep the 8.4 strategy.
     */
    public function testPhp85SyntaxHasItsThreshold(): void
    {
        foreach (GenerationMode::cases() as $mode) {
            $php = static fn(string $version): Capabilities => Capabilities::of(new Target(mode: $mode->value, php: Version::fromString($version), framework: null));
            $applies = in_array($mode, [GenerationMode::Runtime, GenerationMode::Laravel, GenerationMode::LaravelData], true);

            $this->assertFalse($php('8.4')->has(Capabilities::PHP85_SYNTAX), $mode->value . ' 8.4');
            $this->assertSame($applies, $php('8.5')->has(Capabilities::PHP85_SYNTAX), $mode->value . ' 8.5');
            $this->assertSame($applies, $php('9')->has(Capabilities::PHP85_SYNTAX), $mode->value . ' 9');
        }
    }

    /**
     * `#[\NoDiscard]`: on from `--php=8.5` in the modes that emit a method returning a changed copy.
     */
    public function testNoDiscardHasItsThreshold(): void
    {
        foreach (GenerationMode::cases() as $mode) {
            $profile = static fn(string $version): object => EmitterProfileFactory::forTarget(new Target(mode: $mode->value, php: Version::fromString($version), framework: null))->copyResult;
            $applies = in_array($mode, [GenerationMode::Runtime, GenerationMode::Laravel, GenerationMode::Yii3], true);

            $this->assertInstanceOf(DiscardableCopyResult::class, $profile('8.4'), $mode->value . ' 8.4');
            $this->assertInstanceOf($applies ? NoDiscardCopyResult::class : DiscardableCopyResult::class, $profile('8.5'), $mode->value . ' 8.5');
            $this->assertSame($applies ? '#[\NoDiscard]' : '', $profile('8.5')->attribute(), $mode->value . ' 8.5');
        }
    }

    /**
     * The generator's own parse check needs a parser that reads the target's syntax: 8.3 reads none of
     * 8.4's, 8.4 none of 8.5's. `#[\NoDiscard]` and `array_last()` parse anywhere, so a mode whose 8.5
     * output has only those (yii3) is still checked on 8.4.
     */
    public function testTheRunningPhpParsesOnlyTheSyntaxItHas(): void
    {
        $capabilities = static fn(string $mode, string $php): Capabilities => Capabilities::of(new Target(mode: $mode, php: Version::fromString($php), framework: null));
        $running = static fn(string $version): Version => Version::fromString($version);

        $this->assertTrue($capabilities('laravel', '8.3')->parsesOn($running('8.3')));
        $this->assertFalse($capabilities('laravel', '8.4')->parsesOn($running('8.3')));
        $this->assertTrue($capabilities('laravel', '8.4')->parsesOn($running('8.4')));
        $this->assertFalse($capabilities('laravel', '8.5')->parsesOn($running('8.4')));
        $this->assertTrue($capabilities('laravel', '8.5')->parsesOn($running('8.5')));
        $this->assertTrue($capabilities('yii3', '8.5')->parsesOn($running('8.4')));
        $this->assertTrue($capabilities('runtime', '8.4')->parsesOn($running('8.3')));
    }

    public function testAnUnknownSyntaxFeatureIsAnError(): void
    {
        $this->expectException(InvalidArgumentException::class);

        EmitterProfileFactory::forTarget(Target::minimum('yii3'))->syntax->uses('propertyHooks');
    }

    public function testTheMinimumTargetTurnsNothingOn(): void
    {
        foreach (GenerationMode::cases() as $mode) {
            $minimum = Capabilities::of(Target::minimum($mode->value));

            $this->assertFalse($minimum->has(Capabilities::SYMFONY_UNION_COLLECTIONS), $mode->value);
            $this->assertFalse($minimum->has(Capabilities::PHP84_SYNTAX), $mode->value);
            $this->assertFalse($minimum->has(Capabilities::PHP85_SYNTAX), $mode->value);
            $this->assertFalse($minimum->has(Capabilities::NO_DISCARD), $mode->value);
        }
    }

    #[DataProvider('frameworkThresholdProvider')]
    public function testFrameworkCapabilitiesHaveTheirThresholds(Target $target, string $capability, bool $expected): void
    {
        $this->assertSame($expected, Capabilities::of($target)->has($capability));
    }

    /**
     * @return array<string, array{Target, string, bool}>
     */
    public static function frameworkThresholdProvider(): array
    {
        $php = Version::fromString('8.3');
        $symfony = static fn(string $version): Target => new Target(mode: 'symfony', php: $php, framework: Version::fromString($version));
        $laravel = static fn(string $version): Target => new Target(mode: 'laravel', php: $php, framework: Version::fromString($version));

        return [
            'symfony 8.1 is below' => [$symfony('8.1'), Capabilities::SYMFONY_UNION_COLLECTIONS, false],
            'symfony 8.2 is the threshold' => [$symfony('8.2'), Capabilities::SYMFONY_UNION_COLLECTIONS, true],
            'symfony 9 is above' => [$symfony('9'), Capabilities::SYMFONY_UNION_COLLECTIONS, true],
            'laravel 99 has no symfony serializer' => [$laravel('99'), Capabilities::SYMFONY_UNION_COLLECTIONS, false],
        ];
    }

    public function testTheFrameworkSlotsPickTheirStrategies(): void
    {
        $minimumSymfony = EmitterProfileFactory::forTarget(Target::minimum('symfony'));
        $symfony82 = EmitterProfileFactory::forTarget(new Target(mode: 'symfony', php: Version::fromString('8.3'), framework: Version::fromString('8.2')));

        $this->assertInstanceOf(DecodedUnionCollectionItems::class, $minimumSymfony->unionCollectionItems);
        $this->assertFalse($minimumSymfony->unionCollectionItems->buildsDiscriminatedUnionItems());
        $this->assertInstanceOf(BuiltUnionCollectionItems::class, $symfony82->unionCollectionItems);
        $this->assertTrue($symfony82->unionCollectionItems->buildsDiscriminatedUnionItems());
    }
}
