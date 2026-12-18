<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Symfony;

use OpenapiPhpDtoGenerator\Command\Mode\HeldType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What a symfony property holds, read off its PHP type: an array member may hold a decoded JSON object, and a
 * part of the value is decoded unless the brackets name what the serializer builds of it.
 */
final class HeldTypeTest extends TestCase
{
    /**
     * @param list<bool> $decodedByLevel whether the value may be decoded: the property, its parts, their parts, …
     */
    #[DataProvider('types')]
    public function testADecodedValueIsWhereTheTypeNamesNoClass(string $type, array $decodedByLevel): void
    {
        $held = HeldType::ofPhpType($type);
        $read = [];
        foreach ($decodedByLevel as $ignored) {
            $read[] = $held->mayBeDecoded();
            $held = $held->part();
        }

        $this->assertSame($decodedByLevel, $read);
    }

    /**
     * @return iterable<string, array{string, list<bool>}>
     */
    public static function types(): iterable
    {
        yield 'a class' => ['Pebble', [false, false]];
        yield 'a nullable class' => ['?Pebble', [false, false]];
        yield 'a union of classes and scalars' => ['Pebble|Hoop|string', [false, false]];
        yield 'an array' => ['array', [true, true, true]];
        yield 'a nullable array' => ['?array', [true, true, true]];
        yield 'mixed' => ['mixed', [true, true, true]];
        yield 'an array beside a class' => ['array|Pebble', [true, true, true]];
        yield 'a list of classes' => ['array<Pebble>', [true, false, false]];
        yield 'a list of nullable classes' => ['array<?Pebble>', [true, false, false]];
        yield 'a map of classes' => ['array<string, Pebble>', [true, false, false]];
        yield 'a list of a union of classes' => ['array<Pebble|Hoop>', [true, false, false]];
        yield 'a map of anything' => ['array<string, mixed>', [true, true, true]];
        yield 'a list of maps of anything' => ['array<array<string, mixed>>', [true, true, true]];
        yield 'a list of lists of classes' => ['array<array<Pebble>>', [true, true, false, false]];
        yield 'a map of lists of classes beside a scalar' => ['array<string, array<Pebble>>|int', [true, true, false]];
        yield 'a class beside a map of anything' => ['Pebble|array<string, mixed>', [true, true]];
        yield 'a list of scalars' => ['array<int>', [true, false]];
    }
}
