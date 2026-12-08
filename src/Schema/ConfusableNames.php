<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Schema;

use Spoofchecker;

use function array_key_exists;
use function class_exists;
use function count;
use function dechex;
use function implode;
use function ord;
use function preg_split;
use function sprintf;
use function strlen;
use function strtoupper;
use function strtr;

/**
 * Names a reader cannot tell apart: `admin` beside `аdmin`, whose first letter is Cyrillic. Each is a
 * valid name and a different key, so two such properties are two fields that look like one, and a
 * `required` entry spelled with the other letter names a field the schema does not have.
 *
 * With the intl extension, two names are confusable when {@see Spoofchecker::areConfusable()} says so: the
 * whole Unicode confusables list. Without it, when they read the same once every letter of
 * {@see LOOKALIKES} is replaced by the Latin letter it looks like: the Cyrillic and Greek letters drawn
 * as a Latin one in common fonts.
 *
 * @internal
 */
final class ConfusableNames
{
    /** Letter => the Latin letter it is drawn as. */
    private const array LOOKALIKES = [
        // Cyrillic
        'а' => 'a', 'е' => 'e', 'о' => 'o', 'р' => 'p', 'с' => 'c', 'у' => 'y', 'х' => 'x', 'і' => 'i',
        'ј' => 'j', 'ѕ' => 's', 'һ' => 'h', 'ԁ' => 'd', 'ԛ' => 'q', 'ԝ' => 'w', 'ӏ' => 'l',
        'А' => 'A', 'В' => 'B', 'Е' => 'E', 'К' => 'K', 'М' => 'M', 'Н' => 'H', 'О' => 'O', 'Р' => 'P',
        'С' => 'C', 'Т' => 'T', 'Х' => 'X', 'У' => 'Y', 'І' => 'I', 'Ј' => 'J', 'Ѕ' => 'S', 'Ԛ' => 'Q',
        'Ԝ' => 'W', 'Ӏ' => 'I',
        // Greek
        'ο' => 'o', 'α' => 'a', 'ν' => 'v', 'ρ' => 'p', 'κ' => 'k', 'ι' => 'i',
        'Α' => 'A', 'Β' => 'B', 'Ε' => 'E', 'Ζ' => 'Z', 'Η' => 'H', 'Ι' => 'I', 'Κ' => 'K', 'Μ' => 'M',
        'Ν' => 'N', 'Ο' => 'O', 'Ρ' => 'P', 'Τ' => 'T', 'Υ' => 'Y', 'Χ' => 'X',
        // Latin letters drawn as another
        'ı' => 'i',
    ];

    private static ?Spoofchecker $spoofchecker = null;

    /** Whether two different names read alike. */
    public static function readAlike(string $first, string $second): bool
    {
        if ($first === $second) {
            return false;
        }
        if (!class_exists(Spoofchecker::class)) {
            return strtr($first, self::LOOKALIKES) === strtr($second, self::LOOKALIKES);
        }
        if (self::$spoofchecker === null) {
            self::$spoofchecker = new Spoofchecker();
            self::$spoofchecker->setChecks(
                Spoofchecker::SINGLE_SCRIPT_CONFUSABLE | Spoofchecker::MIXED_SCRIPT_CONFUSABLE | Spoofchecker::WHOLE_SCRIPT_CONFUSABLE,
            );
        }

        return self::$spoofchecker->areConfusable($first, $second);
    }

    /**
     * The first of `$candidates` that reads like `$name` without being it, or null.
     *
     * @param iterable<array-key, string> $candidates
     */
    public static function lookalikeOf(string $name, iterable $candidates): ?string
    {
        foreach ($candidates as $candidate) {
            if (self::readAlike($name, $candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * The names of `$names` that read alike, in groups of two or more.
     *
     * @param iterable<array-key, string> $names
     * @return list<list<string>>
     */
    public static function groups(iterable $names): array
    {
        $groups = [];
        foreach ($names as $name) {
            foreach ($groups as $index => $group) {
                if (self::readAlike($group[0], $name)) {
                    $groups[$index][] = $name;
                    continue 2;
                }
            }
            $groups[] = [$name];
        }
        $alike = [];
        foreach ($groups as $group) {
            if (count($group) > 1) {
                $alike[] = $group;
            }
        }

        return $alike;
    }

    /** The letters of `$name` outside ASCII: `"а" (U+0430) for "a"`, joined; empty when there are none. */
    public static function lookalikeLetters(string $name): string
    {
        $letters = [];
        $characters = preg_split('//u', $name, -1, PREG_SPLIT_NO_EMPTY);
        foreach ($characters === false ? [] : $characters as $character) {
            if (strlen($character) > 1) {
                $letters[$character] = sprintf('"%s" (U+%04s)', $character, strtoupper(dechex(self::codePoint($character))))
                    . (array_key_exists($character, self::LOOKALIKES) ? sprintf(' for "%s"', self::LOOKALIKES[$character]) : '');
            }
        }

        return implode(', ', $letters);
    }

    /** The code point of one UTF-8 character of two to four bytes. */
    private static function codePoint(string $character): int
    {
        $length = strlen($character);
        $codePoint = ord($character[0]) & (0xFF >> ($length + 1));
        for ($index = 1; $index < $length; $index++) {
            $codePoint = ($codePoint << 6) | (ord($character[$index]) & 0x3F);
        }

        return $codePoint;
    }
}
