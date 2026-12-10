<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Fuzz;

/**
 * Defects the 5.0 soaks found that are still open, each with its minimal reproduction — so a soak run
 * stays green on what is already known and fails on anything new. Every entry is matched NARROWLY, by the
 * refusal message the deserializer gives (or the generator's error) and a fact about the schema; delete an
 * entry once its defect is fixed, and the soak holds the fix from then on.
 *
 * `SOAK_STRICT=1` excuses nothing: every finding is reported.
 */
final class OpenSoakFindings
{
    /**
     * The open defect a finding is an instance of, or null when it is new.
     *
     * @param string $spelling where the value sat (`inline`, `component`, `nested`, `item`) or `generation`
     * @param string $message the deserializer's refusal, or the generator's error
     * @param array<string, mixed>|bool|null $schema
     */
    public static function explain(string $spelling, string $message, array|bool|null $schema): ?string
    {
        if (getenv('SOAK_STRICT') === '1') {
            return null;
        }
        $encoded = (string)json_encode($schema);

        // A schema that is no object, but names an object or array keyword somewhere — a type list with
        // `array` / `object` beside a scalar, `not: {type: object}`, a type-less `minProperties` or
        // `unevaluatedProperties`, a union with an array member — is generated as a CLASS; a `$ref` to it
        // (or a union member of it) then builds every value as that class and refuses what the wire schema
        // accepted:
        //   components: {Sx: {type: [string, array]}}, f: {$ref: Sx}         body {"f": "a"} refused
        //   components: {Sx: {type: string, not: {type: object}}}             body {"f": "a"} refused
        //   components: {Sx: {minProperties: 1}}                              body {"f": 2}   refused
        //   f: {allOf: [{maxItems: 3}], unevaluatedProperties: false}         body {"f": []}  refused
        //   components: {Sx: {anyOf: [{if: true}, {if: true}]}}               body {"f": null} refused
        //   f: {allOf: [{maxItems: 0}, {minProperties: 2}]}                   body {"f": null} refused
        if (preg_match('/Cannot deserialize nested DTO \S+ from non-array value|" expects object, got |" must be of type object\.|" expects \w+\\\\\w+, got |^Unsupported type: /', $message) === 1) {
            return 'a non-object schema built as a class';
        }

        // An object with `patternProperties` and no `additionalProperties` is held as a MAP whose every
        // value is typed by the pattern's schema — a key the pattern does not match is refused when built:
        //   f: {type: object, patternProperties: {"^x": {type: string}}}      body {"f": {"a": 1}} refused
        if (str_contains($encoded, '"patternProperties"') && preg_match('/^param "[^"]*\.(?!x)[^".]+" expects /', $message) === 1) {
            return 'patternProperties typed every map value';
        }

        // A value under a key the pattern DOES match, valid for the pattern's schema, is refused when built —
        // the map value type is not the pattern's: its `null` is lost, a `format: date` is read as a date-time,
        // or `additionalProperties` types every value, the pattern's keys included:
        //   f: {type: object, patternProperties: {"^x": {type: [array, "null"]}}}           body {"f": {"x1": null}} refused
        //   f: {type: object, patternProperties: {"^x": {type: string, format: date}}}      body {"f": {"x1": "2024-02-29"}} refused
        //   f: {type: [object, "null"], patternProperties: {"^x": {type: integer}},
        //       additionalProperties: {type: object}}                                       body {"f": {"x1": 1}} refused
        if (str_contains($encoded, '"patternProperties"') && preg_match('/^param "[^"]*\.x[^".]*" expects /', $message) === 1) {
            return 'a pattern key typed by another schema';
        }

        // An array inside an `allOf` beside another member loses the null its items admit:
        //   f: {allOf: [{type: array, items: {type: [array, "null"]}}, {then: true}]}       body {"f": [null]} refused
        if (preg_match('/^param "[^"]*\.\d+" expects \w+, got null\./', $message) === 1 && self::hasMember(node: $schema, keywords: ['allOf'], wanted: static fn(array $member): bool => ($member['type'] ?? null) === 'array')) {
            return 'array items in an allOf lost their null';
        }

        // The wire schema written for a class differs from the document where a `oneOf` member is an `allOf` of
        // `{type: null}` and a union: null, which only the other member matches, is "more than one branch":
        //   components: {Sx: {oneOf: [{allOf: [{type: "null"}, {oneOf: [{type: string}, {enum: [1]}]}]},
        //                             {contains: true}]}}                                   body {"f": null} refused
        if (str_contains($message, 'matches more than one allowed oneOf branch') && self::hasMember(node: $schema, keywords: ['oneOf'], wanted: static fn(array $member): bool => array_key_exists('allOf', $member))) {
            return 'a oneOf of an allOf member counts null twice';
        }

        // A boolean member of an `anyOf` / `oneOf` breaks the PHP type: `true` is dropped, so the property is
        // typed by the other members alone and a value only `true` admits is refused; beside `false` a
        // `format: date` member is built as a date-time and a valid date refused:
        //   f: {anyOf: [true, {type: string}]}                                body {"f": 1} refused
        //   f: {oneOf: [{type: integer}, true]}                               body {"f": "a"} refused
        //   f: {oneOf: [{type: string, format: date}, false]}                 body {"f": "1999-12-31"} refused
        if (self::hasBooleanUnionMember($schema) && preg_match('/ expects /', $message) === 1) {
            return 'a boolean union member breaks the type';
        }

        // A union of object members is built as a member the body does NOT match — one that requires a key the
        // body lacks, or types a key differently — although another member accepted it:
        //   components: {Sx: {oneOf: [{unevaluatedProperties: false},
        //                             {properties: {c: {multipleOf: 2}}, required: [c]}]}}   body {"f": {}} refused
        //   components: {Sx: {type: object, oneOf: [{type: object}, {properties: {a: {type: string}}}]}}
        //                                                                                   body {"f": {"a": 1}} refused
        //   f: {anyOf: [{type: object, properties: {b: {type: "null"}}, required: [b]}, true]}   body {"f": {"a": 1}} refused
        if (preg_match('/^Required parameter "[^"]+" not found in request\.|^param "[^"]+" expects /', $message) === 1 && self::hasMember(node: $schema, keywords: ['anyOf', 'oneOf'], wanted: static fn(array $member): bool => array_key_exists('properties', $member) || array_key_exists('allOf', $member))) {
            return 'a union of objects built as a member the body does not match';
        }

        // As a list ITEM only, an object whose union is one member wrapping another union of type-less
        // members names an item class that was never written:
        //   f: {type: array, items: {type: object, anyOf: [{anyOf: [{minLength: 1}, {minItems: 1}]}]}}
        //                                                                                   body {"f": [{}]} refused
        //   → Cannot deserialize array item at "f.0": unknown type "…\PitemN0FItem"
        if (preg_match('/^Cannot deserialize array item at "[^"]+": unknown type "\S+Item"/', $message) === 1) {
            return 'a list item class never written';
        }

        // A crash, not a refusal: a component whose union member is itself an array-typed union wrapper
        // names an interface that was never written:
        //   components: {Sx: {oneOf: [{anyOf: [{anyOf: [{minimum: -1}], unevaluatedProperties: false}], type: array},
        //                             {maxLength: 3}], unevaluatedProperties: false}}       body {"f": "a"}
        //   → Error: Interface "…\SxOneOf1" not found
        if (preg_match('/^Error: Interface "\S+" not found/', $message) === 1) {
            return 'a union member interface never written';
        }

        // Two inline array members of a union whose items are objects both name their item class
        // `<Owner><Property>Item`, and generation stops:
        //   f: {anyOf: [{type: array, items: {type: object, properties: {b: {}}}},
        //               {type: array, items: {type: object, properties: {c: {}}}}]}
        if ($spelling === 'generation' && preg_match('/DTO schema name collision for \S+Item\b/', $message) === 1) {
            return 'item classes of two union arrays collide';
        }

        // A nullable closed object component (`type: [object, "null"]`, `additionalProperties: false`, no
        // `properties`) named by a property: the property's class name is taken twice and generation stops:
        //   components: {Sx: {type: [object, "null"], additionalProperties: false},
        //                Probe: {type: object, properties: {f: {$ref: Sx}}}}
        if ($spelling === 'generation' && preg_match('/DTO schema name collision for P\w+N\d+F\./', $message) === 1) {
            return 'a nullable closed object component collides with its holder';
        }

        // Two `allOf` members that each declare the same property as an inline object (or one an inline enum)
        // both name its class `<Owner><Property>`, and generation stops:
        //   components: {Sx: {allOf: [{properties: {a: {type: object, properties: {a: {const: 1}}}}},
        //                             {properties: {a: {type: object, properties: {b: false}}}}]}}
        if ($spelling === 'generation' && preg_match('/(?:DTO schema|Enum\/DTO) name collision for Sx\d+[A-Z]\w*\./', $message) === 1) {
            return 'allOf members declaring one inline object property collide';
        }

        // An `allOf` component with a `$ref` to a component that is NOT a class — an enum, a scalar — is written
        // as a class extending it: a PHP fatal error when it loads (enum), or `Class "…\Count" not found` on
        // first use (scalar, which writes no class):
        //   components: {Hue: {type: string, enum: [red, teal]},
        //                Sx: {allOf: [{anyOf: [{type: boolean}, {type: object}]}, {$ref: Hue}]}}
        //   components: {Count: {type: integer},
        //                Sx: {allOf: [{$ref: Count}, {type: object, properties: {a: {type: integer}}}]}}
        if ($spelling === 'generation' && preg_match('/generated class \w+ extends (the enum \w+|\w+, a class never written)/', $message) === 1) {
            return 'an allOf component extends a non-class';
        }

        // Not defects: the generator refuses, on purpose, a schema no value can satisfy — bounds that leave
        // nothing between them, or an `enum` member its declared scalar `type` cannot carry (an `allOf` of
        // `{type: string}` and `{enum: [null]}` merges into one) — a document mistake it names.
        if ($spelling === 'generation' && preg_match('/no value is valid|declares type \w+ but contains the /', $message) === 1) {
            return 'deliberate: the schema admits no value';
        }

        return null;
    }

    /**
     * The open defect a 3.0 / 3.1 verdict difference is an instance of, or null when it is new.
     *
     * @param array<string, mixed> $older the schema in its 3.0 spelling
     * @param array<string, mixed> $newer the schema in its 3.1 spelling
     */
    public static function explainVersionDifference(string $spelling, string $json, bool $olderAccepts, array $older, array $newer): ?string
    {
        if (getenv('SOAK_STRICT') === '1') {
            return null;
        }

        // A nullable REFERENCE that is itself a member of a composition answers differently by spelling — the
        // 3.0 `{$ref: X, nullable: true}` and the 3.1 pair `anyOf: [{$ref: X}, {type: null}]`, as a member of an
        // `allOf` / `anyOf` / `oneOf`. Either side can be the wrong one:
        //   3.0 refuses null: f: {allOf: [{$ref: Count, nullable: true}, {type: integer, nullable: true}]}
        //   3.1 refuses 4 (component): Sx: {anyOf: [{enum: [4]}, {anyOf: [{$ref: Hue}, {type: null}]}]}
        //   3.1 refuses 1 (list item): items: {allOf: [{type: number}, {anyOf: [{$ref: Count}, {type: null}]}]}
        //   3.1 refuses {"a": 1}: f: {allOf: [{anyOf: [{$ref: Fox}, {type: null}]}, {additionalProperties: {exclusiveMinimum: 1}}]}
        //       (3.0 reads Fox's `a` as inherited, no extra key — the documented reading; 3.1 does not)
        //   3.1 accepts [null] (list item): items: {allOf: [{type: string}, {anyOf: [{$ref: Fox}, {type: null}]}]}
        $compositions = ['allOf', 'anyOf', 'oneOf'];
        $nullableReference = static fn(array $member): bool => array_key_exists('$ref', $member) && ($member['nullable'] ?? false) === true;
        $nullPair = static fn(array $member): bool => is_array($member['anyOf'] ?? null) && in_array(['type' => 'null'], $member['anyOf'], true)
            && array_filter($member['anyOf'], static fn(mixed $branch): bool => is_array($branch) && array_key_exists('$ref', $branch)) !== [];
        if (self::hasMember(node: $older, keywords: $compositions, wanted: $nullableReference) || self::hasMember(node: $newer, keywords: $compositions, wanted: $nullPair)) {
            return 'a nullable reference inside a composition answers by spelling';
        }

        // 3.0: a `nullable` member of a composition decides null for the whole of it — two nullable
        // `oneOf` members both match null (refused in 3.1), and a nullable `allOf` member lets null past a
        // member that refuses it (README.validation: folding must not spread `nullable` into another branch):
        //   3.0 f: {oneOf: [{type: boolean, nullable: true}, {type: integer, nullable: true}]}  body {"f": null} accepted
        //   3.0 f: {allOf: [{type: boolean, nullable: true}, {anyOf: [{type: object}, {type: string}]}]}  accepted
        if (str_contains($json, 'null') && self::hasMember(node: $older, keywords: ['oneOf', 'anyOf', 'allOf'], wanted: static fn(array $member): bool => array_key_exists('type', $member) && ($member['nullable'] ?? false) === true)) {
            return '3.0: a nullable member decides null for its composition';
        }

        return null;
    }

    /**
     * Whether a member of one of these compositions, anywhere in the schema, is one `$wanted` picks.
     *
     * @param list<string> $keywords
     * @param callable(array<string, mixed>): bool $wanted
     */
    private static function hasMember(mixed $node, array $keywords, callable $wanted): bool
    {
        if (!is_array($node)) {
            return false;
        }
        foreach ($node as $keyword => $value) {
            if (in_array($keyword, ['enum', 'const'], true) || !is_array($value)) {
                continue;
            }
            if (in_array($keyword, $keywords, true) && array_filter($value, static fn(mixed $member): bool => is_array($member) && $wanted($member)) !== []) {
                return true;
            }
            if (self::hasMember(node: $value, keywords: $keywords, wanted: $wanted)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a boolean stands as a member of an `anyOf` / `oneOf` anywhere in the schema.
     */
    private static function hasBooleanUnionMember(mixed $node): bool
    {
        if (!is_array($node)) {
            return false;
        }
        foreach ($node as $keyword => $value) {
            if (in_array($keyword, ['enum', 'const'], true)) {
                continue;
            }
            if (in_array($keyword, ['anyOf', 'oneOf'], true) && is_array($value) && (in_array(true, $value, true) || in_array(false, $value, true))) {
                return true;
            }
            if (self::hasBooleanUnionMember($value)) {
                return true;
            }
        }

        return false;
    }
}
