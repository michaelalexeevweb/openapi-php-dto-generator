<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Runtime;

use OpenapiPhpDtoGenerator\Contract\GeneratedDtoInterface;
use OpenapiPhpDtoGenerator\Service\DtoScalarCasting;
use OpenapiPhpDtoGenerator\Tests\GenerationMode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;

/**
 * `DtoScalarCasting` asked directly: the sentence each refusal answers with, the text forms a number or a
 * boolean may take, and the line end a strict integer or number may not carry. Each case pins a decision that
 * mutation testing (`infection.json5`) found no other test holding.
 */
final class ScalarCastingEdgesTest extends TestCase
{
    private DtoScalarCasting $casting;

    protected function setUp(): void
    {
        $this->casting = new DtoScalarCasting();
    }

    public function testAnIntegerOutOfRangeIsToldApartFromAFraction(): void
    {
        $this->assertSame(
            sprintf('param "n" must be within integer range (%d to %d), got 100000000000000000000.', PHP_INT_MIN, PHP_INT_MAX),
            $this->refusal(fn(): int => $this->casting->castJsonInt(1e20, 'n')),
        );
        $this->assertSame('param "n" expects int, got float.', $this->refusal(fn(): int => $this->casting->castJsonInt(1.5, 'n')));
        $this->assertSame('param "n" expects int, got float.', $this->refusal(fn(): int => $this->casting->castJsonInt(INF, 'n')));
    }

    public function testATextNumberThatOverflowsIsNotFinite(): void
    {
        $this->assertSame('param "n" must be a finite number.', $this->refusal(fn(): float => $this->casting->castJsonFloat(INF, 'n')));
        $this->assertSame('param "n" must be a finite number.', $this->refusal(fn(): float => $this->casting->castTextFloat('1e400', 'n')));
        $this->assertSame('param "n" must be a finite number.', $this->refusal(fn(): float => $this->casting->castTextFloat(INF, 'n')));
    }

    #[DataProvider('textWithALineEnd')]
    public function testANumberWithATrailingLineEndIsNotANumber(string $text): void
    {
        $this->assertFalse($this->casting->isStrictIntValue($text));
        $this->assertSame('param "n" expects float, got string.', $this->refusal(fn(): float => $this->casting->castTextFloat($text, 'n')));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function textWithALineEnd(): iterable
    {
        yield 'integer' => ["12\n"];
        yield 'number' => ["1.5\n"];
    }

    public function testANumberIsABooleanAndAnUnknownWordIsNot(): void
    {
        $this->assertTrue($this->casting->castTextBool(1, 'b'));
        $this->assertFalse($this->casting->castTextBool(0, 'b'));
        $this->assertTrue($this->casting->castTextBool(0.5, 'b'));
        $this->assertSame('param "b" expects bool, got string.', $this->refusal(fn(): bool => $this->casting->castTextBool('maybe', 'b')));
    }

    public function testAnEmptyTemporalValueNamesTheFormatItMissed(): void
    {
        $this->assertSame(
            'param "d" expects a valid date in Y-m-d format, got empty string.',
            $this->refusal(fn(): object => $this->casting->parseDateTimeStrict('', 'd', 'Y-m-d')),
        );
        $this->assertSame(
            'param "d" expects a valid date in Y-m-d format or a valid date-time, got empty string.',
            $this->refusal(fn(): object => $this->casting->parseDateTimeStrict('', 'd', 'date|date-time')),
        );
        $this->assertSame(
            'param "d" expects a valid date-time, got empty string.',
            $this->refusal(fn(): object => $this->casting->parseDateTimeStrict('', 'd', null)),
        );
    }

    public function testTypeNamesAreTheOnesJsonUses(): void
    {
        $this->assertSame('float', $this->casting->getTypeString(1.5));
        $this->assertSame('null', $this->casting->getTypeString(null));
        $this->assertSame('bool', $this->casting->getTypeString(true));
        $this->assertSame('array', $this->casting->getTypeString([1, 2]));
        $this->assertSame('object', $this->casting->getTypeString(['a' => 1]));
        $this->assertSame('object', $this->casting->getTypeString(new stdClass()));
        $this->assertSame('param "x" expects int, got array.', $this->casting->expectsTypeMessage('x', 'int', [1]));
    }

    public function testAnUnknownEnumValueIsQuoted(): void
    {
        $this->assertSame(
            'Invalid enum value "nope": must be one of: "runtime", "symfony", "laravel", "laravel-data", "yii3".',
            $this->refusal(fn(): object => $this->casting->castToEnum('nope', GenerationMode::class)),
        );
    }

    public function testAWholeFloatIsTheIntegerCaseItEquals(): void
    {
        $this->assertSame(IntBackedLevel::High, $this->casting->castToEnum(2.0, IntBackedLevel::class));
        $this->assertSame(
            'Invalid enum value 2.5: must be one of: 1, 2.',
            $this->refusal(fn(): object => $this->casting->castToEnum(2.5, IntBackedLevel::class)),
        );
        $this->assertSame(
            'Invalid enum value true: must be one of: 1, 2.',
            $this->refusal(fn(): object => $this->casting->castToEnum(true, IntBackedLevel::class)),
        );
        $this->assertSame(
            'Invalid enum value 3: must be one of: 1, 2.',
            $this->refusal(fn(): object => $this->casting->castToEnum(3.0, IntBackedLevel::class)),
        );
    }

    public function testANullForAnInterfaceOfTheApplicationNamesNoClass(): void
    {
        $refusal = $this->refusal(function (): void {
            $this->casting->refuseNullUnlessAllowed(
                paramPath: 'pet',
                typeName: GeneratedDtoInterface::class,
                source: 'json',
                allowsNull: false,
                schemaAllowsNull: false,
            );
        });

        $this->assertSame('param "pet" expects object, got null.', $refusal);
    }

    private function refusal(callable $cast): string
    {
        try {
            $cast();
        } catch (RuntimeException $refusal) {
            return $refusal->getMessage();
        }
        $this->fail('the value was taken');
    }
}
