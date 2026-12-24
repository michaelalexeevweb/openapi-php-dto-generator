<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Fuzz;

use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Tests\GenerationMode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

/**
 * The compositions of {@see CompositionSoakTest} — `allOf` / `anyOf` / `oneOf` nested up to three deep — through
 * EVERY mode, runtime the reference: each must generate where runtime does, and judge each payload as runtime
 * judges it, as a property and as a list item, through the mode's own request entry. {@see CompositionSoakTest}
 * generated runtime only, so a document the four framework modes refused to generate never showed: an `allOf`
 * branch restating a property with a class that includes the parent's (`items: WidgetRead` over `items:
 * Widget`) stopped them with a "merge conflict" until 5.3.4. The grammar here adds that family — a property
 * restated as its own class, a class that includes it, a list of either, an unrelated class, a scalar.
 *
 *     SOAK_SCHEMAS=100000 SOAK_SEED=7 vendor/bin/phpunit tests/Fuzz/FrameworkCompositionSoakTest.php
 */
#[Group('fuzz')]
#[RunTestsInSeparateProcesses]
final class FrameworkCompositionSoakTest extends TestCase
{
    use JudgesEveryModeAsRuntimeDoes;

    private const int DEFAULT_SCHEMAS = 60;

    /** A probe whose cycles symfony unrolled to 79 MB of output, until it no longer generated (5.3.8). */
    private const string CYCLE_UNROLLED_TO_MEGABYTES = '{"anyOf":[{"oneOf":[{"oneOf":[{"type":"object","properties":{"y":{"type":"string","maxLength":1},"b":{"oneOf":[{"allOf":[{"$ref":"#/components/schemas/Self"},{"required":["f"]}]},{"type":"null"}]}}},{"type":"object","properties":{"x":true},"required":["x"]},{"$ref":"#/components/schemas/Self"}]},{"allOf":[{"type":"object","properties":{"z":{"type":"string","maxLength":1}}},{"type":"object","properties":{"z":{"type":["integer","null"]}},"required":["z"]}],"type":["object","null"],"unevaluatedProperties":false},{"type":"object","properties":{"a":{"type":"integer","minimum":0}},"additionalProperties":false}],"properties":{"y":{"type":["integer","null"]}}},{"oneOf":[{"oneOf":[{"$ref":"#/components/schemas/Four"},{"type":"object","properties":{"x":{"type":["integer","null"]},"a":{"oneOf":[{"allOf":[{"$ref":"#/components/schemas/Self"},{"required":["f"]}]},{"type":"null"}]}}},{"$ref":"#/components/schemas/Three"}],"type":"object","if":{"type":"object","required":["b"]},"then":{"type":"object","properties":{"b":{"type":"integer"}}}},{"allOf":[{"$ref":"#/components/schemas/Self"},{"type":"object","properties":{"x":true},"required":["x"]}],"type":["object","null"]}]},{"allOf":[{"allOf":[{"type":"object","properties":{"y":{"anyOf":[{"$ref":"#/components/schemas/Self"},{"type":"null"}]},"a":{"type":"integer"}}},{"type":"object","properties":{"y":{"type":"integer","minimum":0}}},{"$ref":"#/components/schemas/Five"}]},{"oneOf":[{"type":"object","properties":{"y":true,"b":{"type":"integer"}},"required":["y"]},{"type":"object","properties":{"b":true}},{"$ref":"#/components/schemas/Self"}],"type":"object","properties":{"x":{"type":["integer","null"]}}}],"type":"object"}],"additionalProperties":false,"properties":{"z":{"type":"array","items":{"$ref":"#/components/schemas/Self"}}}}';
    private const int DEFAULT_BATCH = 30;

    /** The classes the restatement family names: a class, one that includes it, an unrelated one, a holder. */
    private const array RESTATEMENT_HELPERS = [
        'Widget' => ['type' => 'object', 'properties' => ['name' => ['type' => 'string'], 'tint' => ['type' => 'string']]],
        'WidgetRead' => ['allOf' => [['$ref' => self::REF_PREFIX . 'Widget'], ['type' => 'object', 'required' => ['tint']]]],
        'WidgetReadMore' => ['allOf' => [['$ref' => self::REF_PREFIX . 'WidgetRead'], ['type' => 'object', 'required' => ['name']]]],
        'Gadget' => ['type' => 'object', 'required' => ['tint'], 'properties' => ['tint' => ['type' => 'integer']]],
        // `Three` open: what a closed class means beside another `allOf` member in every framework mode — the
        // generator's documented reading, "inherited properties are no extra ones" (see `withOpenClosedAllOfMembers()`).
        'Five' => ['type' => 'object', 'required' => ['a'], 'properties' => ['a' => ['type' => 'string'], 'b' => ['type' => ['integer', 'null']]]],
        // Recursive: a union branch naming its own component beside a fragment, directly and through another class.
        'Tree' => [
            'type' => 'object',
            'properties' => [
                'v' => ['type' => 'integer'],
                'child' => ['oneOf' => [['allOf' => [['$ref' => self::REF_PREFIX . 'Tree'], ['required' => ['v']]]], ['type' => 'null']]],
            ],
        ],
        'Bough' => [
            'type' => 'object',
            'properties' => [
                'v' => ['type' => 'integer'],
                'child' => ['anyOf' => [['allOf' => [['$ref' => self::REF_PREFIX . 'Bough'], ['type' => 'object', 'properties' => ['y' => ['type' => 'integer']]]]], ['type' => 'string']]],
            ],
        ],
        'Root' => [
            'type' => 'object',
            'properties' => [
                'v' => ['type' => 'integer'],
                'child' => ['oneOf' => [['allOf' => [['$ref' => self::REF_PREFIX . 'Stem'], ['required' => ['v']]]], ['type' => 'null']]],
            ],
        ],
        'Stem' => ['type' => 'object', 'properties' => ['v' => ['type' => 'integer'], 'back' => ['$ref' => self::REF_PREFIX . 'Root']]],
        'Holder' => [
            'type' => 'object',
            'properties' => [
                'items' => ['type' => 'array', 'items' => ['$ref' => self::REF_PREFIX . 'Widget']],
                'one' => ['$ref' => self::REF_PREFIX . 'Widget'],
            ],
        ],
    ];

    /** A restated property: the same class, one that includes it, a list of either, an unrelated class, a scalar. */
    private const array RESTATEMENTS = [
        ['items', ['type' => 'array', 'items' => ['$ref' => self::REF_PREFIX . 'Widget']]],
        ['items', ['type' => 'array', 'items' => ['$ref' => self::REF_PREFIX . 'WidgetRead']]],
        ['items', ['type' => 'array', 'items' => ['$ref' => self::REF_PREFIX . 'WidgetReadMore']]],
        ['items', ['type' => 'array', 'items' => ['$ref' => self::REF_PREFIX . 'Gadget']]],
        ['one', ['$ref' => self::REF_PREFIX . 'WidgetRead']],
        ['one', ['$ref' => self::REF_PREFIX . 'Gadget']],
        ['one', ['type' => 'integer']],
    ];

    /**
     * Classes a `discriminator` names: two unrelated ones, a base whose `mapping` names the classes that
     * `allOf`-include it — the two ways a polymorphic body is written — and a base whose subtypes include it
     * through a schema between them (`HaloRing: allOf [RingPiece]`, `RingPiece: allOf [Ring, …]`), which
     * was judged with its dispatch inside the intermediate and looped (5.3.7).
     */
    private const array DISCRIMINATOR_HELPERS = [
        'Circle' => ['type' => 'object', 'required' => ['kind', 'r'], 'properties' => ['kind' => ['type' => 'string'], 'r' => ['type' => 'integer']]],
        'Square' => ['type' => 'object', 'required' => ['kind'], 'properties' => ['kind' => ['type' => 'string'], 's' => ['type' => 'integer', 'minimum' => 0]]],
        'Shape' => [
            'type' => 'object',
            'required' => ['kind'],
            'properties' => ['kind' => ['type' => 'string']],
            'discriminator' => ['propertyName' => 'kind', 'mapping' => ['circle' => self::REF_PREFIX . 'RoundShape', 'square' => self::REF_PREFIX . 'BoxShape']],
        ],
        'RoundShape' => ['allOf' => [['$ref' => self::REF_PREFIX . 'Shape'], ['type' => 'object', 'required' => ['r'], 'properties' => ['r' => ['type' => 'integer']]]]],
        'BoxShape' => ['allOf' => [['$ref' => self::REF_PREFIX . 'Shape'], ['type' => 'object', 'properties' => ['s' => ['type' => 'integer', 'minimum' => 0]]]]],
        'Ring' => [
            'type' => 'object',
            'required' => ['kind'],
            'properties' => ['kind' => ['type' => 'string', 'enum' => ['halo', 'band']]],
            'discriminator' => ['propertyName' => 'kind', 'mapping' => ['halo' => self::REF_PREFIX . 'HaloRing', 'band' => self::REF_PREFIX . 'BandRing']],
        ],
        'RingPiece' => ['allOf' => [['$ref' => self::REF_PREFIX . 'Ring'], ['type' => 'object', 'required' => ['w'], 'properties' => ['w' => ['type' => 'integer', 'minimum' => 0]]]]],
        'HaloRing' => ['allOf' => [['$ref' => self::REF_PREFIX . 'RingPiece']]],
        'BandRing' => ['allOf' => [['$ref' => self::REF_PREFIX . 'RingPiece'], ['type' => 'object', 'properties' => ['g' => ['type' => 'string', 'maxLength' => 3]]]]],
    ];

    /**
     * Cycles through several components, three long (Hoop -> Coil -> Loop -> Hoop) and four long (Pebble ->
     * Stone -> Rock -> Sand -> Pebble), over the keys the payloads write: a recursive probe names their entry
     * now and then, beside its own reference.
     */
    private const array CYCLE_HELPERS = [
        'Hoop' => ['type' => 'object', 'properties' => ['a' => ['type' => 'integer', 'minimum' => 0], 'z' => ['anyOf' => [['$ref' => self::REF_PREFIX . 'Coil'], ['type' => 'null']]]]],
        'Coil' => ['type' => 'object', 'required' => ['x'], 'properties' => ['x' => ['type' => 'string'], 'y' => ['type' => 'array', 'items' => ['$ref' => self::REF_PREFIX . 'Loop']]]],
        'Loop' => ['oneOf' => [
            ['type' => 'object', 'required' => ['b'], 'properties' => ['b' => ['$ref' => self::REF_PREFIX . 'Hoop']]],
            ['type' => 'object', 'properties' => ['a' => ['enum' => [1, 'one']]], 'additionalProperties' => false],
        ]],
        'Pebble' => ['type' => 'object', 'minProperties' => 1, 'properties' => ['z' => ['$ref' => self::REF_PREFIX . 'Stone']]],
        'Stone' => ['type' => 'object', 'properties' => ['y' => ['type' => 'array', 'maxItems' => 2, 'items' => ['$ref' => self::REF_PREFIX . 'Rock']]]],
        'Rock' => ['type' => 'object', 'properties' => ['x' => ['anyOf' => [['$ref' => self::REF_PREFIX . 'Sand'], ['type' => 'integer']]]]],
        'Sand' => ['type' => 'object', 'required' => ['a'], 'properties' => ['a' => ['oneOf' => [['$ref' => self::REF_PREFIX . 'Pebble'], ['type' => 'string', 'maxLength' => 1]]]]],
    ];

    /** Payloads that tell the discriminated classes apart: each tag, a mapped alias, an unknown one, none. */
    private const array DISCRIMINATOR_PAYLOADS = [
        '{"kind":"circle","r":1}',
        // `Ring`'s values: its subtypes reach it through `RingPiece`, which requires `w`.
        '{"kind":"halo","w":1}',
        '{"kind":"band","w":0,"g":"ab"}',
        '{"kind":"band","g":"ab"}',
        '{"kind":"halo","w":-1}',
        '{"kind":"band","w":1,"g":"abcd"}',
        '{"z":{"kind":"halo","w":2}}',
        '{"z":[{"kind":"band","w":3},{"kind":"halo"}]}',
        '{"kind":"circle","s":1}',
        '{"kind":"square","s":1}',
        '{"kind":"square","s":-1}',
        '{"kind":"square","r":1}',
        '{"kind":"Circle","r":1}',
        '{"kind":"Square"}',
        '{"kind":"round","r":1}',
        '{"kind":"hexagon","r":1}',
        '{"kind":1,"r":1}',
        '{"r":1}',
        '{"z":{"kind":"circle","r":1}}',
        '{"z":{"kind":"square","r":"s"}}',
        '{"z":[{"kind":"square","s":2},{"kind":"circle"}]}',
    ];

    /** Payloads that tell the restated classes apart. */
    private const array RESTATEMENT_PAYLOADS = [
        '{"items":[{"name":"a","tint":"red"}]}',
        '{"items":[{"name":"a"}]}',
        '{"items":[{"tint":"red"}]}',
        '{"items":[{"tint":5}]}',
        '{"one":{"name":"a","tint":"red"}}',
        '{"one":{"name":"a"}}',
        '{"one":{"tint":5}}',
        '{"one":5}',
    ];

    /**
     * Every disagreement this soak found, shrunk to its schema and the body that showed it (5.3.4): each stays
     * judged as runtime judges it, in every mode, on every run of the suite. JSON, as the shrinking wrote it.
     *
     * @var list<array{string, string}>
     */
    private const array REGRESSIONS = [
        // A union member (Hoop) whose property names a class (Coil) reaching back through a union (Loop): the
        // laravel fold of Coil, still being computed when Loop's branches reached it again, was left out, so
        // Hoop matched `{"z": []}` by `{type: object}` alone and was built — Coil without its required `x`, a
        // TypeError (laravel) or CannotCreateData (laravel-data) where runtime builds Four (seed 20261222013).
        ['{"anyOf":[{"oneOf":[{"allOf":[{"$ref":"#/components/schemas/Self"},{"$ref":"#/components/schemas/Hoop"}]},{"$ref":"#/components/schemas/Hoop"}]},{"$ref":"#/components/schemas/Four"}]}', '{"z":[]}'],
        // laravel: the branch `{anyOf: [{properties: {y: Self}}], properties: {y: integer}}` refuses `{"y": {}}`, the
        // walk that puts objects back judged it by the other branch (Self, which does not name `y`) and wrote `y`
        // as `{}`; the hydrator, matching by the class fold alone, built the first branch's class from it — a
        // TypeError on a `\stdClass` where runtime accepts (seed 20261224090).
        ['{"anyOf":[{"anyOf":[{"type":"object","properties":{"y":{"$ref":"#/components/schemas/Self"}}}],"properties":{"y":{"type":"integer"}}},{"$ref":"#/components/schemas/Self"}]}', '{"y":{}}'],
        // An `allOf` declaring `a` as a string and as an integer: generated as `mixed`, any value refused.
        ['{"allOf":[{"type":"object","properties":{"a":{"type":"string"}}},{"type":"object","properties":{"a":{"type":"integer"}}}]}', '{"a":"s"}'],
        ['{"allOf":[{"type":"object","properties":{"a":{"type":"string"}}},{"type":"object","properties":{"a":{"type":"integer"}}}]}', '{}'],
        // A narrower item class restated under `allOf`.
        ['{"allOf":[{"$ref":"#/components/schemas/Holder"},{"type":"object","properties":{"items":{"type":"array","items":{"$ref":"#/components/schemas/WidgetRead"}}}}]}', '{"items":[{"name":"a"}]}'],
        // laravel: union members that are nested unions with keywords beside, an `allOf` of a reference, assertions only.
        ['{"anyOf":[{"oneOf":[{"properties":{}}],"not":{"type":"object","required":["b"]}}],"type":["object","null"]}', '{"b":{},"x":[]}'],
        ['{"oneOf":[{"properties":{}},{"allOf":[{"$ref":"#/components/schemas/Two"}],"not":{"type":"object","required":["y"]}}],"type":["object","null"]}', '{"b":{},"x":[]}'],
        ['{"oneOf":[{"properties":{}},{"allOf":[{"$ref":"#/components/schemas/One"}],"type":["object","null"]}],"type":"object"}', '{"a":{},"x":2}'],
        ['{"anyOf":[{"required":["x"]},{"$ref":"#/components/schemas/Three"}],"type":"object"}', '{"a":"s"}'],
        ['{"oneOf":[{"allOf":[{"$ref":"#/components/schemas/One"},{"anyOf":[{"$ref":"#/components/schemas/Two"},{"$ref":"#/components/schemas/Three"}]}]},{"properties":{}}],"type":["object","null"]}', '{}'],
        // yii3: an `allOf` inside a `oneOf` branch, nested references, clashing fragments.
        ['{"allOf":[{"oneOf":[{"allOf":[{"$ref":"#/components/schemas/Two"},{"$ref":"#/components/schemas/Four"}],"type":["object","null"]},{"$ref":"#/components/schemas/One"}]},{"properties":{}}]}', '{}'],
        ['{"oneOf":[{"allOf":[{"oneOf":[{"properties":{}},{"$ref":"#/components/schemas/Four"}]},{"oneOf":[{"properties":{}},{"required":["x"]}]}],"type":"object"},{"properties":{}}]}', '{"y":null,"z":-1}'],
        ['{"oneOf":[{"allOf":[{"unevaluatedProperties":false}],"type":"object"},{"additionalProperties":{"type":"integer"}}]}', '{"x":2,"y":-1}'],
        // A branch asserting nothing (`{properties: {}}`) counts as matching.
        ['{"oneOf":[{"type":"string"},{"oneOf":[{"properties":{}},{"$ref":"#/components/schemas/Four"}]}]}', '{"y":1}'],
        ['{"oneOf":[{"oneOf":[{"type":"object","properties":{"x":{"type":"integer","minimum":0}},"additionalProperties":false},{"oneOf":[{"$ref":"#/components/schemas/One"}],"properties":{"b":{"type":["integer","null"]}}}]},{"$ref":"#/components/schemas/One"}]}', '{"a":1,"b":{},"z":"one"}'],
        // Both Laravel modes: `[]` beside an `allOf` or a union asking for an object.
        ['{"allOf":[{"$ref":"#/components/schemas/One"}],"minProperties":2}', '[]'],
        ['{"oneOf":[{"type":"object","properties":{"x":{"type":["integer","null"]}}},{"$ref":"#/components/schemas/Two"}],"minProperties":1}', '[]'],
        ['{"allOf":[{"properties":{}},{"anyOf":[{"type":"object"}],"minProperties":1}]}', '[]'],
        // symfony: `minProperties` beside a class, a union branch's `allOf`, nested class references, `Type('array')`.
        ['{"allOf":[{"$ref":"#/components/schemas/Three"},{"minProperties":1}]}', '{"a":"s"}'],
        ['{"allOf":[{"properties":{}},{"oneOf":[{"type":"object","properties":{"y":true}}],"minProperties":2}],"properties":{"a":{"type":"integer"}}}', '{"a":1,"y":{}}'],
        ['{"oneOf":[{"$ref":"#/components/schemas/One"},{"allOf":[{"type":"object","properties":{"y":{"type":"integer"}},"required":["y"]}],"then":{"type":"object","properties":{"a":{"type":"integer"}}}}]}', '{"a":1,"b":[]}'],
        ['{"oneOf":[{"anyOf":[{"allOf":[{"properties":{"x":{"type":"integer","minimum":0}},"required":["x"]}],"type":"object"}],"type":"object"},{"$ref":"#/components/schemas/Four"}]}', '{"y":null}'],
        ['{"oneOf":[{"type":"object","properties":{"z":{"type":"integer"}}},{"allOf":[{"$ref":"#/components/schemas/Two"},{"properties":{"y":{"type":["integer","null"]}}}]}]}', '{"z":-1}'],
        ['{"allOf":[{"$ref":"#/components/schemas/Two"},{"oneOf":[{"oneOf":[{"$ref":"#/components/schemas/Four"}],"type":"object"}],"then":{"type":"object","properties":{"x":{"type":"integer"}}}}]}', '{"x":1}'],
        ['{"anyOf":[{"$ref":"#/components/schemas/One"},{"oneOf":[{"$ref":"#/components/schemas/Three"},{"type":"object","properties":{"y":true}}],"type":"object","properties":{"a":{"type":"string","maxLength":1}}}],"unevaluatedProperties":false}', '{"a":1}'],
        // A property merged from two fragments admits null only where both do.
        ['{"anyOf":[{"allOf":[{"properties":{"a":{"type":["integer","null"]}},"required":["a"]},{"$ref":"#/components/schemas/One"}]},{"type":"object"}]}', '{"a":null,"y":1}'],
        // `unevaluatedProperties` beside fragments that evaluate keys; `if` / `then` kept together.
        ['{"allOf":[{"anyOf":[{"properties":{}},{"$ref":"#/components/schemas/Three"}]},{"anyOf":[{"anyOf":[{"type":"object","required":["z"]},{"type":"object","properties":{"a":{"type":"integer","minimum":0}}}]}],"unevaluatedProperties":false}]}', '{"a":2}'],
        ['{"allOf":[{"if":{"type":"object","required":["z"]}},{"anyOf":[{"$ref":"#/components/schemas/Four"},{"$ref":"#/components/schemas/Three"}],"if":{"type":"object","required":["b"]},"then":{"type":"object","properties":{"b":{"type":"integer"}}}}],"unevaluatedProperties":false}', '{"b":1,"y":1}'],
        ['{"allOf":[{"$ref":"#/components/schemas/Four"},{"anyOf":[{"properties":{"a":{"type":"integer"}}},{"allOf":[{"$ref":"#/components/schemas/Four"},{"$ref":"#/components/schemas/Two"}]}]}],"unevaluatedProperties":false}', '{"a":-1}'],
        ['{"allOf":[{"allOf":[{"anyOf":[{"properties":{"x":{"type":"integer"}}}],"not":{"type":"object","required":["z"]}}],"unevaluatedProperties":false},{"$ref":"#/components/schemas/Two"}]}', '{"x":-1}'],
        // A union's own discriminator mapping a tag the members' base does not: the base's tag enum holds.
        ['{"oneOf":[{"$ref":"#/components/schemas/RoundShape"},{"$ref":"#/components/schemas/BoxShape"}],"discriminator":{"propertyName":"kind","mapping":{"round":"#/components/schemas/RoundShape","square":"#/components/schemas/BoxShape"}}}', '{"kind":"round","r":1}'],
        ['{"anyOf":[{"$ref":"#/components/schemas/RoundShape"},{"$ref":"#/components/schemas/Square"}],"discriminator":{"propertyName":"kind","mapping":{"round":"#/components/schemas/RoundShape","square":"#/components/schemas/Square"}}}', '{"kind":"round","r":1}'],
        // An inline class implied by a property beside an `allOf`: registered and written.
        ['{"allOf":[{"type":"object","properties":{}}],"properties":{"z":{"allOf":[{"$ref":"#/components/schemas/Four"},{"required":["y"]}]}}}', '{"z":{"y":1}}'],
        // A probe naming itself in several branches: generated in seconds, not minutes and gigabytes.
        ['{"allOf":[{"anyOf":[{"anyOf":[{"$ref":"#/components/schemas/Self"},{"properties":{"y":{"type":"array","items":{"$ref":"#/components/schemas/Self"}}}},{"properties":{"x":{"oneOf":[{"allOf":[{"$ref":"#/components/schemas/Self"},{"required":["f"]}]},{"type":"null"}]}}}]}]},{"allOf":[{"allOf":[{"type":"object","properties":{"a":{"type":["integer","null"]},"b":{"type":"integer","minimum":0}},"required":["a"]},{"type":"object","properties":{"z":{"type":"integer","minimum":0}}},{"type":"object","properties":{"a":{"$ref":"#/components/schemas/Self"},"z":{"oneOf":[{"allOf":[{"$ref":"#/components/schemas/Self"},{"required":["f"]}]},{"type":"null"}]}}}]}]}]}', '{"f":{"a":null,"z":null}}'],
        // A union dropped for a branch no check reads judges less: a `oneOf` branch, a `not`, an `if` holding it
        // drop in turn, and so does `unevaluatedProperties` beside it — it matched twice or refused what was evaluated.
        ['{"oneOf":[{"oneOf":[{"allOf":[{"not":{"required":["b"]}},{"$ref":"#/components/schemas/Self"}]}],"then":{}},{}]}', '{"b":1}'],
        ['{"oneOf":[{"oneOf":[{},{"allOf":[{"$ref":"#/components/schemas/Self"},{"$ref":"#/components/schemas/Self"}]}],"not":{"required":["y"]}},{}]}', '{"a":{}}'],
        ['{"anyOf":[{"oneOf":[{"allOf":[{"$ref":"#/components/schemas/Self"},{"$ref":"#/components/schemas/One"}]},{"allOf":[{"required":["x"]}]}],"unevaluatedProperties":false}]}', '{"a":1}'],
        ['{"oneOf":[{"oneOf":[{"properties":{"y":{}}},{"allOf":[{"$ref":"#/components/schemas/Five"},{"$ref":"#/components/schemas/Self"}]}],"unevaluatedProperties":false}]}', '{"y":2}'],
        // yii3: `unevaluatedProperties` beside a branch that is a recursive marker reads what its fold evaluates.
        ['{"anyOf":[{"anyOf":[{},{"$ref":"#/components/schemas/Hoop"}]}],"unevaluatedProperties":false}', '{"a":1}'],
        // The count of repeated inlinings starts afresh with each property: run on across a large document, it cut
        // the unrolling of a class that came nowhere near it, and a branch read as "is that class" refused an array.
        ['{"oneOf":[{"$ref":"#/components/schemas/Pebble"},{"type":"object","properties":{"b":{"type":"integer"}}}],"properties":{"z":{"oneOf":[{"allOf":[{"$ref":"#/components/schemas/Self"},{"required":["f"]}]},{"type":"null"}]}}}', '{"b":{}}'],
        // yii3: an `allOf` branch naming a class that reaches itself is that class's fold beside the other
        // fragments; read unjudgeable, it took its union with it, and a fold that lost a union matched every
        // object in the `oneOf` around it.
        ['{"oneOf":[{"oneOf":[{"oneOf":[{"allOf":[{"required":["a"]},{"$ref":"#/components/schemas/Pebble"}]}]},{},{"properties":{"y":{"$ref":"#/components/schemas/Self"}}}]}]}', '{"y":{"f":{"a":"s"}}}'],
        // runtime: a class that reaches itself, as a union branch beside another fragment, is the type it
        // declares; extracted to nothing, it took the union, and the class was built over `{"x": 1}`.
        ['{"oneOf":[{"allOf":[{"properties":{"a":{}},"required":["a"]},{"$ref":"#/components/schemas/Pebble"}]},{"type":"object"}]}', '{"x":1}'],
        // laravel: a recursive class re-entered by its fold — the constant declared, the output megabytes, not tens.
        ['{"oneOf":[{"allOf":[{"oneOf":[{"oneOf":[{"type":"object","properties":{"a":{"anyOf":[{"$ref":"#/components/schemas/Self"},{"type":"null"}]}},"required":["a"]},{"$ref":"#/components/schemas/Self"}],"type":"object","properties":{"x":{"type":"integer"}}},{"allOf":[{"$ref":"#/components/schemas/Five"},{"type":"object","properties":{"a":{"anyOf":[{"$ref":"#/components/schemas/Self"},{"type":"null"}]}},"required":["a"]}],"type":"object"},{"anyOf":[{"$ref":"#/components/schemas/Self"},{"type":"object","properties":{"a":{"enum":[1,"one"]}},"required":["a"],"additionalProperties":{"type":"integer"}}],"minProperties":1}],"if":{"type":"object","required":["b"]},"then":{"type":"object","properties":{"b":{"type":"integer"}}}},{"allOf":[{"oneOf":[{"type":"object","properties":{"z":{"oneOf":[{"allOf":[{"$ref":"#/components/schemas/Self"},{"required":["f"]}]},{"type":"null"}]}},"required":["z"]},{"type":"object","properties":{"z":true},"required":["z"]},{"type":"object","properties":{"y":{"type":"string","maxLength":1},"b":{"type":"string","maxLength":1}}}]},{"oneOf":[{"$ref":"#/components/schemas/Three"},{"type":"object","properties":{"b":true},"additionalProperties":false}],"type":"object"},{"oneOf":[{"$ref":"#/components/schemas/Self"},{"$ref":"#/components/schemas/Two"}]}]}],"properties":{"a":{"$ref":"#/components/schemas/Self"}}},{"$ref":"#/components/schemas/Four"},{"oneOf":[{"oneOf":[{"anyOf":[{"type":"object","properties":{"y":{"type":"integer"}}},{"$ref":"#/components/schemas/Self"},{"type":"object","properties":{"z":true}}],"minProperties":2},{"allOf":[{"type":"object","properties":{"z":true,"x":{"type":["integer","null"]}}},{"type":"object","properties":{"x":{"enum":[1,"one"]}},"required":["x"]}],"properties":{"a":{"type":"array","items":{"$ref":"#/components/schemas/Self"}}}},{"type":"object","properties":{"a":{"type":["integer","null"]}}}]},{"anyOf":[{"allOf":[{"type":"object","properties":{"b":{"anyOf":[{"$ref":"#/components/schemas/Self"},{"type":"null"}]}}},{"$ref":"#/components/schemas/Self"}]},{"anyOf":[{"$ref":"#/components/schemas/Self"},{"$ref":"#/components/schemas/Four"}],"type":"object"},{"type":"object","properties":{"y":{"enum":[1,"one"]},"z":{"type":"string"}}}],"type":["object","null"],"properties":{"a":true}},{"$ref":"#/components/schemas/Four"}],"type":"object","minProperties":1}],"properties":{"z":{"$ref":"#/components/schemas/Self"}}}', '{"a":"one","b":2}'],
        // Cycles through three and four components, every class in them folded.
        ['{"type":"object","properties":{"a":{"$ref":"#/components/schemas/Hoop"},"b":{"anyOf":[{"$ref":"#/components/schemas/Pebble"},{"type":"null"}]}}}', '{"a":{"a":1,"z":{"x":"s","y":[{"b":{"a":2,"z":{"x":"t","y":[{"a":"two"}]}}}]}}}'],
        ['{"oneOf":[{"type":"object","properties":{"x":{"$ref":"#/components/schemas/Hoop"}}},{"type":"object","properties":{"y":{"$ref":"#/components/schemas/Pebble"}}}]}', '{"y":{"z":{"y":[{"x":{"a":"qq"}}]}}}'],
        // symfony: a component member of two unions listing their members redeclares the list.
        ['{"anyOf":[{"$ref":"#/components/schemas/Four"},{"$ref":"#/components/schemas/Four"}]}', '{"y":1}'],
        ['{"oneOf":[{"type":"object","properties":{"x":{"type":"integer"}}},{"$ref":"#/components/schemas/Four"},{"type":"object","properties":{"z":{"type":"integer"}}}]}', '{"y":1}'],
        // A property declared `true` is no additional one; `unevaluatedProperties` where a shadow cannot know.
        ['{"oneOf":[{"allOf":[{"properties":{"a":{"enum":[1,"one"]},"x":true},"additionalProperties":false},{"oneOf":[{"$ref":"#/components/schemas/One"},{"$ref":"#/components/schemas/Three"}]}]},{"$ref":"#/components/schemas/Three"}]}', '{"a":1,"x":"one"}'],
        ['{"anyOf":[{"allOf":[{"properties":{"b":true},"additionalProperties":{"type":"integer"}},{"oneOf":[{"type":"object"}],"properties":{}}]},{"type":"object","properties":{"b":{"type":"string"}}}]}', '{"b":{}}'],
        ['{"anyOf":[{"allOf":[{"properties":{}},{"oneOf":[{"type":"object","properties":{"b":true},"additionalProperties":{"type":"integer"}},{"$ref":"#/components/schemas/Three"}]}]},{"$ref":"#/components/schemas/Five"}]}', '{"b":"one","x":-1}'],
        ['{"allOf":[{"$ref":"#/components/schemas/One"},{"anyOf":[{"$ref":"#/components/schemas/Four"},{"oneOf":[{"$ref":"#/components/schemas/Two"},{"required":["b"]}]}]}],"unevaluatedProperties":false}', '{"y":null}'],
        ['{"allOf":[{"properties":{}},{"anyOf":[{"$ref":"#/components/schemas/Two"},{"oneOf":[{"type":"object"}],"not":{"type":"object","required":["b"]}}]}],"unevaluatedProperties":false}', '{"x":2}'],
        // laravel: a union member whose fold checks nothing matches every object.
        ['{"anyOf":[{"type":"object","properties":{"z":true}},{"type":"object","properties":{"z":true}}]}', '{}'],
        ['{"oneOf":[{"$ref":"#/components/schemas/Two"},{"oneOf":[{"type":"object","properties":{"a":{"type":"integer"}}},{"type":"object","properties":{"b":{"type":"integer"}}}]}]}', '{"x":1}'],
        ['{"oneOf":[{"type":"object","properties":{"z":{"type":"integer"}}},{"$ref":"#/components/schemas/Two"}]}', '{"x":1}'],
        // Recursive components whose union branch is `allOf: [$ref to itself, fragment]`: generation overflowed the stack.
        ['{"$ref":"#/components/schemas/Tree"}', '{"v":1}'],
        ['{"$ref":"#/components/schemas/Tree"}', '{"child":{"v":2}}'],
        ['{"$ref":"#/components/schemas/Tree"}', '{"child":{"child":{"v":"x"}}}'],
        ['{"$ref":"#/components/schemas/Tree"}', '{"child":"s"}'],
        ['{"$ref":"#/components/schemas/Bough"}', '{"v":1}'],
        ['{"$ref":"#/components/schemas/Bough"}', '{"child":{"v":2}}'],
        ['{"$ref":"#/components/schemas/Bough"}', '{"child":{"child":{"v":"x"}}}'],
        ['{"$ref":"#/components/schemas/Bough"}', '{"child":"s"}'],
        ['{"$ref":"#/components/schemas/Root"}', '{"v":1}'],
        ['{"$ref":"#/components/schemas/Root"}', '{"child":{"v":2}}'],
        ['{"$ref":"#/components/schemas/Root"}', '{"child":{"child":{"v":"x"}}}'],
        ['{"$ref":"#/components/schemas/Root"}', '{"child":"s"}'],
        // Inline `allOf` fragments disagreeing on `additionalProperties`: the later one decides, over every declared key.
        ['{"allOf":[{"type":"object","properties":{"a":{"type":"integer"}},"additionalProperties":true},{"type":"object","properties":{"b":{"type":"integer"}},"additionalProperties":false}]}', '{"a":1}'],
        ['{"allOf":[{"type":"object","properties":{"a":{"type":"integer"}},"additionalProperties":true},{"type":"object","properties":{"b":{"type":"integer"}},"additionalProperties":false}]}', '{"b":1}'],
        ['{"allOf":[{"type":"object","properties":{"a":{"type":"integer"}},"additionalProperties":true},{"type":"object","properties":{"b":{"type":"integer"}},"additionalProperties":false}]}', '{"b":"s"}'],
        ['{"allOf":[{"type":"object","properties":{"a":{"type":"integer"}},"additionalProperties":true},{"type":"object","properties":{"b":{"type":"integer"}},"additionalProperties":false}]}', '{"c":1}'],
        ['{"allOf":[{"type":"object","properties":{"a":{"type":"integer"}},"additionalProperties":false},{"type":"object","properties":{"b":{"type":"string"}},"additionalProperties":{"type":"integer"}}]}', '{"a":1}'],
        ['{"allOf":[{"type":"object","properties":{"a":{"type":"integer"}},"additionalProperties":false},{"type":"object","properties":{"b":{"type":"string"}},"additionalProperties":{"type":"integer"}}]}', '{"b":1}'],
        ['{"allOf":[{"type":"object","properties":{"a":{"type":"integer"}},"additionalProperties":false},{"type":"object","properties":{"b":{"type":"string"}},"additionalProperties":{"type":"integer"}}]}', '{"b":"s"}'],
        ['{"allOf":[{"type":"object","properties":{"a":{"type":"integer"}},"additionalProperties":false},{"type":"object","properties":{"b":{"type":"string"}},"additionalProperties":{"type":"integer"}}]}', '{"c":1}'],
        ['{"oneOf":[{"allOf":[{"type":"object","properties":{"a":{"type":"integer"}},"additionalProperties":true},{"type":"object","properties":{"b":{"type":"integer"}},"additionalProperties":false}]},{"type":"string"}]}', '{"a":1}'],
        ['{"oneOf":[{"allOf":[{"type":"object","properties":{"a":{"type":"integer"}},"additionalProperties":true},{"type":"object","properties":{"b":{"type":"integer"}},"additionalProperties":false}]},{"type":"string"}]}', '{"b":1}'],
        ['{"oneOf":[{"allOf":[{"type":"object","properties":{"a":{"type":"integer"}},"additionalProperties":true},{"type":"object","properties":{"b":{"type":"integer"}},"additionalProperties":false}]},{"type":"string"}]}', '{"b":"s"}'],
        ['{"oneOf":[{"allOf":[{"type":"object","properties":{"a":{"type":"integer"}},"additionalProperties":true},{"type":"object","properties":{"b":{"type":"integer"}},"additionalProperties":false}]},{"type":"string"}]}', '{"c":1}'],
        // A list item `oneOf: [$ref Hoop, $ref Self]`, Hoop a cycle: its written-out schema came out empty once cycles
        // were folded, and the raw item matched it as well (5.3.8).
        ['{"oneOf":[{"$ref":"#/components/schemas/Hoop"},{"$ref":"#/components/schemas/Self"}]}', '{"z":{"f":[{"a":{"f":{"b":{"f":{"b":null}},"x":{"f":[{}]}}}}]}}'],
        // Laravel knows a `{}` arrived and reads only an empty `[]` as both object and list.
        ['{"oneOf":[{"properties":{"z":{"$ref":"#/components/schemas/Self"}}},{"properties":{"y":{"type":"array"}}}]}', '{"y":{},"z":[]}'],
        // An item branch naming the class around the list, folded: it met the raw item as "is that class" (5.3.8).
        ['{"oneOf":[{"$ref":"#/components/schemas/Two"},{"$ref":"#/components/schemas/Self"}],"type":"object","properties":{"z":{"anyOf":[{"$ref":"#/components/schemas/Pebble"},{"type":"null"}]}}}', '{"x":"one"}'],
        // A closed branch naming the class around the list: its `unevaluatedProperties` was dropped before the class
        // was folded, and the raw item matched both branches (5.3.8).
        ['{"oneOf":[{"oneOf":[{"$ref":"#/components/schemas/Self"}],"unevaluatedProperties":false},{"$ref":"#/components/schemas/Self"}],"type":["object","null"]}', '{"x":1}'],
        // A class merged from `allOf` parts naming classes: the branches put back for `unevaluatedProperties` were bare
        // "is that class", and its own payload view matched no `oneOf` branch (5.3.9).
        ['{"allOf":[{"oneOf":[{"$ref":"#/components/schemas/Pebble"}],"type":"object"},{"anyOf":[{"$ref":"#/components/schemas/Hoop"},{"unevaluatedProperties":false}]}]}', '{"a":2,"y":null}'],
        // An `allOf` part's `oneOf` merged into a branch naming a class: the raw item was judged by the class's schema
        // alone, and the branch matched where its `oneOf` matched twice (5.3.9).
        ['{"oneOf":[{"allOf":[{"oneOf":[{"$ref":"#/components/schemas/Self"},{"$ref":"#/components/schemas/Four"}]},{"$ref":"#/components/schemas/Self"}]},{}]}', '{"b":null}'],
        // A closed item whose class branch has an `anyOf` merged into it: the keys that `anyOf` evaluates were counted
        // from the class's schema alone, and `{"y": -1}` was refused as unevaluated (5.3.10).
        ['{"anyOf":[{"allOf":[{"$ref":"#/components/schemas/Self"},{"anyOf":[{"required":["b"]},{"properties":{},"additionalProperties":{}}]}]}],"unevaluatedProperties":false}', '{"y":-1}'],
        // A class that reaches itself as a union branch inside an `allOf` member: the value is the class the `allOf`
        // builds, "is that class" matched none of those, and symfony refused every payload as matching no `anyOf`
        // branch (5.3.12) — the finding as shrunk, and as found.
        ['{"allOf":[{"anyOf":[{"$ref":"#/components/schemas/Pebble"}],"minProperties":1},{"$ref":"#/components/schemas/Four"}],"properties":{"z":{"type":"array"}}}', '{"y":1}'],
        ['{"allOf":[{"anyOf":[{"oneOf":[{"$ref":"#/components/schemas/Self"},{"$ref":"#/components/schemas/Self"}],"type":"object"},{"$ref":"#/components/schemas/Pebble"}],"minProperties":1},{"$ref":"#/components/schemas/Four"}],"type":["object","null"],"properties":{"z":{"type":"array","items":{"$ref":"#/components/schemas/Self"}}}}', '{"y":1}'],
        // A class branch below `unevaluatedProperties` / `unevaluatedItems`: no walk that attached the class's schema
        // for the decoded value followed those keywords, and a map typed `array<string, mixed>` was not read as
        // holding one — the valid value matched no branch in symfony (5.3.12).
        ['{"type":"object","unevaluatedProperties":{"oneOf":[{"$ref":"#/components/schemas/Two"},{"type":"string"}]}}', '{"k":{"x":1}}'],
        ['{"type":"array","unevaluatedItems":{"oneOf":[{"$ref":"#/components/schemas/Hoop"},{"type":"integer"}]}}', '[{"a":1,"z":null}]'],
        ['{"type":"object","unevaluatedProperties":{"type":"array","unevaluatedItems":{"anyOf":[{"$ref":"#/components/schemas/Self"},{"type":"string"}]}}}', '{"k":[{"f":{"k":["s"]}}]}'],
        // A closed `oneOf` branch naming a class, the body carrying a key no class declares: symfony and yii3 drop
        // the key (README.support-matrix), the closed branch matches as well, and both refuse — faithfully. The
        // soak took yii3's refusal for a finding: the `{}` it built for `a` came back from the built view as `[]`,
        // which the wire's judge refuses for a class, so what was built looked valid (5.3.12).
        ['{"allOf":[{"oneOf":[{"properties":{"a":{"$ref":"#/components/schemas/Self"}},"additionalProperties":false},{"properties":{}}]},{"type":"object","properties":{}}]}', '{"a":[],"b":[]}'],
        ['{"allOf":[{"oneOf":[{"properties":{"a":{"$ref":"#/components/schemas/Self"}},"additionalProperties":false},{"properties":{}}]},{"type":"object","properties":{}}]}', '{"a":{},"b":{}}'],
        // laravel: only the open branch meets the item, and it names no `x`: the walk put `x` back as the `{}` sent,
        // which the class the hydrator builds (the closed branch's, naming `x` as Self) took as its own — a TypeError.
        ['{"oneOf":[{"oneOf":[{"properties":{"x":{"$ref":"#/components/schemas/Self"}}}],"additionalProperties":false},{"properties":{}}],"type":"object","properties":{}}', '{"x":{},"y":1,"z":[]}'],
        // Unrolled, symfony wrote this one out to 79 MB; cycles are folded (5.3.8) — and `testACycleStaysSmall()`.
        [self::CYCLE_UNROLLED_TO_MEGABYTES, '{}'],
    ];

    protected function setUp(): void
    {
        $this->outputDirectory = __DIR__ . '/output-framework-composition-soak';
        if (!is_dir($this->outputDirectory)) {
            mkdir($this->outputDirectory, 0o755, true);
        }
    }

    protected function tearDown(): void
    {
        SoakHarness::deleteRecursively($this->outputDirectory);
    }

    #[DataProvider('batches')]
    public function testEveryModeJudgesACompositionAsRuntimeDoes(int $seed, int $count): void
    {
        mt_srand($seed);
        $common = [...self::grammar('payloads'), ...self::RESTATEMENT_PAYLOADS];
        $nested = self::nestedPayloads();
        $schemas = [];
        $payloads = [];
        for ($index = 0; $index < $count; $index++) {
            $payloads[$index] = $common;
            switch (mt_rand(0, 9)) {
                case 0:
                case 1:
                    [$name, $restated] = self::RESTATEMENTS[mt_rand(0, count(self::RESTATEMENTS) - 1)];
                    $schemas[$index] = ['allOf' => [['$ref' => self::REF_PREFIX . 'Holder'], ['type' => 'object', 'properties' => [$name => $restated]]]];
                    break;
                case 2:
                case 3:
                    $schemas[$index] = self::recursive();
                    $payloads[$index] = [...$common, ...$nested];
                    break;
                case 4:
                    $schemas[$index] = self::discriminated();
                    $payloads[$index] = [...$common, ...self::DISCRIMINATOR_PAYLOADS];
                    break;
                default:
                    $schemas[$index] = self::withOpenClosedAllOfMembers(self::grammar('composition', 0, false, mt_rand(0, 7) === 0 ? 5 : 3));
                    break;
            }
        }
        mt_srand();

        $findings = $this->findings(schemas: $schemas, payloads: $payloads, key: (string)$seed);

        $report = getenv('SOAK_REPORT');
        if (is_string($report) && $report !== '' && $findings !== []) {
            file_put_contents($report, implode("\n", $findings) . "\n", FILE_APPEND);
        }
        $this->assertSame([], array_slice($findings, 0, 15), sprintf('%d finding(s)', count($findings)));
    }

    /**
     * @return iterable<string, array{int, int}>
     */
    public static function batches(): iterable
    {
        $total = (int)(getenv('SOAK_SCHEMAS') ?: self::DEFAULT_SCHEMAS);
        $size = max(1, (int)(getenv('SOAK_BATCH') ?: self::DEFAULT_BATCH));
        $seed = (int)(getenv('SOAK_SEED') ?: 1);
        for ($first = 0; $first < $total; $first += $size) {
            yield sprintf('seed %d, schemas %d-%d', $seed, $first, min($total, $first + $size) - 1) => [$seed * 1_000_003 + $first, min($size, $total - $first)];
        }
    }

    public function testEveryFindingStaysFixed(): void
    {
        $schemas = array_map(static fn(array $regression): mixed => json_decode($regression[0], true), self::REGRESSIONS);
        $payloads = array_values(array_unique([...array_map(static fn(array $regression): string => $regression[1], self::REGRESSIONS), '{}', '[]', '{"a":1}']));

        $this->assertSame([], $this->findings(schemas: $schemas, payloads: array_fill_keys(array_keys($schemas), $payloads), key: 'regressions'));
    }

    /**
     * A probe full of cycles stays below a few megabytes in every mode. Judged by verdicts alone, output growing
     * to tens of megabytes passes until generation runs out of memory: symfony wrote
     * {@see CYCLE_UNROLLED_TO_MEGABYTES} out to 79 MB (5.3.8), laravel a recursive class to tens (5.3.5).
     */
    #[DataProvider('modes')]
    public function testACycleStaysSmall(GenerationMode $mode): void
    {
        $namespace = $this->namespaceFor($mode, 'fcs-size');
        $this->generate(spec: self::document([json_decode(self::CYCLE_UNROLLED_TO_MEGABYTES, true)]), namespace: $namespace, mode: $mode->value);

        $files = glob($this->outputDirectory . '/' . $namespace . '/*.php');
        $this->assertNotSame([], $files);
        $this->assertLessThan(4 * 1024 * 1024, array_sum(array_map(filesize(...), $files === false ? [] : $files)));
    }

    /**
     * The findings' document generates the same classes with its components listed backwards — a fold made, a
     * member registered while one class renders must not change what the next one writes
     * (`ComponentOrderIndependenceTest` checks the demo corpus; this document is the one full of cycles).
     */
    #[DataProvider('modes')]
    public function testTheComponentOrderDecidesNothing(GenerationMode $mode): void
    {
        $document = self::document(array_map(static fn(array $regression): mixed => json_decode($regression[0], true), self::REGRESSIONS));
        $reversed = $document;
        $reversed['components']['schemas'] = array_reverse($document['components']['schemas'], true);

        $asListed = $this->generatedFiles(document: $document, directory: $this->outputDirectory . '/order-listed', mode: $mode);
        $asReversed = $this->generatedFiles(document: $reversed, directory: $this->outputDirectory . '/order-reversed', mode: $mode);

        $this->assertSame(array_keys($asListed), array_keys($asReversed));
        $this->assertSame([], array_keys(array_filter($asListed, static fn(string $code, string $file): bool => $asReversed[$file] !== $code, ARRAY_FILTER_USE_BOTH)));
    }

    /**
     * @return iterable<string, array{GenerationMode}>
     */
    public static function modes(): iterable
    {
        foreach (GenerationMode::cases() as $mode) {
            yield $mode->value => [$mode];
        }
    }

    /**
     * @param array<string, mixed> $document
     * @return array<string, string> file name => content, the document-ordered lists sorted
     */
    private function generatedFiles(array $document, string $directory, GenerationMode $mode): array
    {
        mkdir($directory, 0o755, true);
        (new GenerateDtoCommand())->generateFromArray(openApi: $document, outputDirectory: $directory, namespace: 'OrderCheck', mode: $mode->value);
        $files = [];
        foreach (glob($directory . '/*.php') ?: [] as $file) {
            $files[basename($file)] = GeneratedOutputInvariants::withDocumentOrderedListsSorted((string)file_get_contents($file));
        }
        ksort($files);

        return $files;
    }

    public function testShrinkOneFinding(): void
    {
        $this->shrinkOneFinding();
    }

    /**
     * A random composition naming the probe class that holds it ({@see SELF_REFERENCE}): some of its references
     * and property values turned into the probe itself, so that it recurses — beside a fragment under a union
     * branch, as a nullable property, as a list. One at least: a property `z` when the walk turned none.
     *
     * @return array<string, mixed>
     */
    private static function recursive(): array
    {
        /** @var array<string, mixed> $schema */
        $schema = self::withSelfReferences(self::grammar('composition', 0, false, mt_rand(0, 3) === 0 ? 4 : 3));
        if (!str_contains((string)json_encode($schema), self::SELF_REFERENCE)) {
            $schema['properties'] = [...(is_array($schema['properties'] ?? null) ? $schema['properties'] : []), 'z' => self::selfValue()];
        }

        return self::withOpenClosedAllOfMembers($schema);
    }

    private static function withSelfReferences(mixed $node): mixed
    {
        if (!is_array($node)) {
            return $node;
        }
        if (array_key_exists('$ref', $node) && mt_rand(0, 1) === 0) {
            return ['$ref' => self::cycleEntry()];
        }
        $result = [];
        foreach ($node as $key => $value) {
            if ($key === 'properties' && is_array($value)) {
                $properties = [];
                foreach ($value as $name => $property) {
                    $properties[$name] = mt_rand(0, 3) === 0 ? self::selfValue() : self::withSelfReferences($property);
                }
                $result[$key] = $properties;
                continue;
            }
            $result[$key] = self::withSelfReferences($value);
        }

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    /** The probe itself mostly, the entry of a longer cycle now and then. */
    private static function cycleEntry(): string
    {
        return match (mt_rand(0, 5)) {
            0 => self::REF_PREFIX . 'Hoop',
            1 => self::REF_PREFIX . 'Pebble',
            default => self::SELF_REFERENCE,
        };
    }

    private static function selfValue(): array
    {
        $self = ['$ref' => self::cycleEntry()];

        return match (mt_rand(0, 3)) {
            0 => $self,
            1 => ['anyOf' => [$self, ['type' => 'null']]],
            2 => ['oneOf' => [['allOf' => [$self, ['required' => ['f']]]], ['type' => 'null']]],
            default => ['type' => 'array', 'items' => $self],
        };
    }

    /**
     * Objects over the keys the grammar writes whose values are, now and then, a probe object again — as the
     * property probe holds one (`{"f": …}`) and as the item probe does (`{"f": [ … ]}`).
     *
     * @return list<string>
     */
    private static function nestedPayloads(): array
    {
        $payloads = [];
        while (count($payloads) < 16) {
            $payloads[] = self::nestedPayload(depth: 0);
        }

        return array_values(array_unique($payloads));
    }

    private static function nestedPayload(int $depth): string
    {
        $values = ['1', '"s"', 'null', '{}', '[]'];
        $pairs = [];
        foreach (['a', 'b', 'x', 'y', 'z'] as $key) {
            if (mt_rand(0, 2) !== 0) {
                continue;
            }
            $value = $depth < 3 && mt_rand(0, 1) === 0
                ? sprintf(mt_rand(0, 1) === 0 ? '{"f":%s}' : '{"f":[%s]}', self::nestedPayload(depth: $depth + 1))
                : $values[mt_rand(0, count($values) - 1)];
            $pairs[] = sprintf('"%s":%s', $key, $value);
        }

        return '{' . implode(',', $pairs) . '}';
    }

    /**
     * A union of classes told apart by a `discriminator` — with or without a `mapping`, an alias in it, one of
     * the classes inheriting the tag from a base — or a base itself (its subtypes including it directly, or
     * through a schema between them), bare, as a property, or as a list.
     *
     * @return array<string, mixed>
     */
    private static function discriminated(): array
    {
        $circle = ['$ref' => self::REF_PREFIX . (mt_rand(0, 1) === 0 ? 'Circle' : 'RoundShape')];
        $square = ['$ref' => self::REF_PREFIX . (mt_rand(0, 1) === 0 ? 'Square' : 'BoxShape')];
        $discriminator = ['propertyName' => 'kind'];
        switch (mt_rand(0, 2)) {
            case 0:
                $discriminator['mapping'] = ['circle' => $circle['$ref'], 'square' => $square['$ref']];
                break;
            case 1:
                $discriminator['mapping'] = ['round' => $circle['$ref'], 'square' => $square['$ref']];
                break;
            default:
                break;
        }
        $schema = match (mt_rand(0, 5)) {
            0 => ['$ref' => self::REF_PREFIX . 'Shape'],
            1 => ['$ref' => self::REF_PREFIX . 'Ring'],
            2 => ['anyOf' => [$circle, $square], 'discriminator' => $discriminator],
            default => ['oneOf' => [$circle, $square], 'discriminator' => $discriminator],
        };

        return match (mt_rand(0, 3)) {
            0 => ['type' => 'object', 'properties' => ['z' => $schema]],
            1 => ['type' => 'object', 'properties' => ['z' => ['type' => 'array', 'items' => $schema]]],
            default => $schema,
        };
    }

    /**
     * The closed helper `Three` as a direct member of an `allOf` beside others, read as `Five`, the same class
     * open. The framework modes merge an `allOf` into one class, whose properties are no extra keys for a closed
     * member — the generator's documented reading, which plain JSON Schema and so runtime do not share
     * ({@see CompositionSoakTest} keeps closed objects out of an `allOf` for the same reason).
     */
    private static function withOpenClosedAllOfMembers(mixed $node): mixed
    {
        if (!is_array($node)) {
            return $node;
        }
        $result = [];
        foreach ($node as $key => $value) {
            $value = self::withOpenClosedAllOfMembers($value);
            if ($key === 'allOf' && is_array($value) && count($value) > 1) {
                $value = array_map(
                    static fn(mixed $member): mixed => $member === ['$ref' => self::REF_PREFIX . 'Three'] ? ['$ref' => self::REF_PREFIX . 'Five'] : $member,
                    $value,
                );
            }
            $result[$key] = $value;
        }

        return $result;
    }

    /**
     * The grammar of {@see CompositionSoakTest}, called as it is: one grammar, two soaks.
     */
    private static function grammar(string $method, mixed ...$arguments): mixed
    {
        return (new ReflectionMethod(CompositionSoakTest::class, $method))->invoke(null, ...$arguments);
    }

    /**
     * The helpers of {@see CompositionSoakTest} and the classes the restatement family names.
     *
     * @return array<string, mixed>
     */
    private static function helperComponents(): array
    {
        /** @var array<string, mixed> $helpers */
        $helpers = (new ReflectionClass(CompositionSoakTest::class))->getConstant('HELPERS');

        return [...$helpers, ...self::RESTATEMENT_HELPERS, ...self::DISCRIMINATOR_HELPERS, ...self::CYCLE_HELPERS];
    }
}
