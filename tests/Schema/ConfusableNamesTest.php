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
}
