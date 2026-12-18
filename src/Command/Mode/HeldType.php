<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Command\Mode;

/**
 * What the PHP side holds where a symfony constraint is applied, read off a property's PHP type: what the
 * serializer built, or the decoded value it left. `SymfonyRawBranches` walks a schema with it.
 *
 * The serializer builds a class only where the type names it — `Pet`, `array<Pet>`, `array<string, ?Pet>`. An
 * `array` or `mixed` member names nothing, so the value there, and every part of it, is as `json_decode()` left
 * it; `array<string, mixed>` is a map the serializer made of decoded parts.
 *
 * @internal
 */
final class HeldType
{
    /**
     * @param list<string> $members the members of the type, `?` and `null` left out
     */
    private function __construct(
        private readonly array $members,
    ) {
    }

    /** A type as the generator spells it: `?Pet`, `array|Pet`, `array<string, array<Pet|Toy>>`. */
    public static function ofPhpType(string $type): self
    {
        $members = [];
        foreach (self::splitOutsideBrackets($type, '|') as $member) {
            $member = ltrim(trim($member), '?');
            if ($member !== '' && $member !== 'null') {
                $members[] = $member;
            }
        }

        return new self($members);
    }

    /** The decoded value, all of it: a class's own payload view, a recursive fold, a part of an `array`. */
    public static function decoded(): self
    {
        return new self(['mixed']);
    }

    /** A value some class built and holds in a way not read here: a property of a nested DTO, a scalar. */
    public static function built(): self
    {
        return new self([]);
    }

    /**
     * Whether a JSON object may arrive here as the decoded array: the type has a member that is no class and
     * takes an array — `array`, `mixed`, `array<…>` of anything. Where the serializer cannot build a class beside
     * such a member it falls back to that member, and the object's keys are the keys of the array.
     */
    public function mayBeDecoded(): bool
    {
        foreach ($this->members as $member) {
            if ($member === 'array' || $member === 'mixed' || self::valuesOf($member) !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * What a part of the value — an item, a property, a value of a map — is held as: decoded below `array` and
     * `mixed`, what the brackets say below `array<…>`, and built below anything else.
     */
    public function part(): self
    {
        $parts = [];
        foreach ($this->members as $member) {
            if ($member === 'array' || $member === 'mixed') {
                return self::decoded();
            }
            $values = self::valuesOf($member);
            if ($values !== null) {
                $parts = [...$parts, ...self::ofPhpType($values)->members];
            }
        }

        return new self($parts);
    }

    /** The value type of `array<V>` / `array<K, V>`, or null for any other member. */
    private static function valuesOf(string $member): ?string
    {
        if (!str_starts_with($member, 'array<') || !str_ends_with($member, '>')) {
            return null;
        }
        $arguments = self::splitOutsideBrackets(substr($member, 6, -1), ',');

        return trim($arguments[count($arguments) - 1]);
    }

    /**
     * @param non-empty-string $separator
     * @return non-empty-list<string>
     */
    private static function splitOutsideBrackets(string $type, string $separator): array
    {
        $parts = [''];
        $depth = 0;
        foreach (str_split($type) as $character) {
            $depth += match ($character) {
                '<' => 1,
                '>' => -1,
                default => 0,
            };
            if ($character === $separator && $depth === 0) {
                $parts[] = '';

                continue;
            }
            $parts[count($parts) - 1] .= $character;
        }

        return $parts;
    }
}
