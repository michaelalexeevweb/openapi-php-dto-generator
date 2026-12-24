<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Schema;

use OpenapiPhpDtoGenerator\Schema\ConfusableNames;
use PHPUnit\Framework\TestCase;

/** The same answers with the intl extension (Spoofchecker) and without it (the lookalike table). */
final class ConfusableNamesTest extends TestCase
{
    public function testALookalikeLetterMakesTwoNamesReadAlike(): void
    {
        self::assertTrue(ConfusableNames::readAlike('admin', 'аdmin'));
        self::assertTrue(ConfusableNames::readAlike('price', 'рrice'));
        self::assertTrue(ConfusableNames::readAlike('id', 'ıd'));
        self::assertFalse(ConfusableNames::readAlike('admin', 'admin'));
        self::assertFalse(ConfusableNames::readAlike('role', 'rule'));
        self::assertFalse(ConfusableNames::readAlike('role', 'Role'));
    }

    public function testGroupsAndLettersNameTheLookalikes(): void
    {
        self::assertSame([['admin', 'аdmin']], ConfusableNames::groups(['admin', 'role', 'аdmin', 'rule']));
        self::assertSame('"а" (U+0430) for "a"', ConfusableNames::lookalikeLetters('аdmin'));
        self::assertSame('"ꓮ" (U+A4EE)', ConfusableNames::lookalikeLetters('ꓮdmin'));
        self::assertSame('', ConfusableNames::lookalikeLetters('admin'));
    }

    /**
     * `groups()` compares two ASCII names only where its table draws them the same: a pair the Unicode list calls
     * confusable and the table does not would lose its warning (5.4.0).
     */
    public function testEveryAsciiCharacterThatReadsLikeAnotherIsGrouped(): void
    {
        $characters = array_map(chr(...), range(0x20, 0x7E));
        $spellings = $characters;
        foreach ($characters as $first) {
            foreach ($characters as $second) {
                $spellings[] = $first . $second;
            }
        }

        $missed = [];
        foreach ($characters as $character) {
            foreach ($spellings as $spelling) {
                if (ConfusableNames::readAlike($character, $spelling) && ConfusableNames::groups([$character, $spelling]) === []) {
                    $missed[] = $character . ' ' . $spelling;
                }
            }
        }
        self::assertSame([], $missed);
    }

    /** The groups are those of comparing each name with the first name of every group before it. */
    public function testTheGroupsAreThoseOfComparingEveryPair(): void
    {
        mt_srand(54);
        $letters = ['m', 'r', 'n', 'l', 'I', '1', '|', '0', 'O', 'o', 'а', 'о', 'a', 'ı', 'i', '`', "'", '"', '7', 'é'];
        $grouped = 0;
        for ($round = 0; $round < 200; $round++) {
            $names = [];
            for ($count = 0; $count < 40; $count++) {
                $name = '';
                for ($length = mt_rand(1, 3); $length > 0; $length--) {
                    $name .= $letters[mt_rand(0, count($letters) - 1)];
                }
                $names[] = $name;
            }
            $names = array_values(array_unique($names));

            $expected = [];
            foreach ($names as $name) {
                foreach ($expected as $index => $group) {
                    if (ConfusableNames::readAlike($group[0], $name)) {
                        $expected[$index][] = $name;
                        continue 2;
                    }
                }
                $expected[] = [$name];
            }
            $expected = array_values(array_filter($expected, static fn(array $group): bool => count($group) > 1));
            $grouped += count($expected);

            self::assertSame($expected, ConfusableNames::groups($names));
        }
        self::assertGreaterThan(100, $grouped);
    }
}
