<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Parity;

use DateTimeImmutable;
use Error;
use Illuminate\Http\Request as LaravelRequest;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory;
use Illuminate\Validation\ValidationException;
use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Service\DtoDeserializer;
use OpenapiPhpDtoGenerator\Service\DtoNormalizer;
use OpenapiPhpDtoGenerator\Tests\GenerationMode;
use OpenapiPhpDtoGenerator\Tests\LaravelData\LaravelDataContainer;
use OpenapiPhpDtoGenerator\Tests\Yii3\Yii3Container;
use RuntimeException;
use Spatie\LaravelData\Optional;
use stdClass;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Serializer\Normalizer\BackedEnumNormalizer;
use Symfony\Component\Serializer\Normalizer\DateTimeNormalizer;
use Symfony\Component\Serializer\Serializer;
use Symfony\Component\Validator\Validation;
use Throwable;

/**
 * What the two halves of the validation parity suite share: the mode harness, the data providers and
 * the helpers. The cases are split over `ValidationParityTest` and `ValidationParityContinuedTest` only so
 * CI can run them as separate jobs — together they are one suite, described on `ValidationParityTest`.
 */
trait ValidationParityCases
{
    use ComparesModes;
    use RunsPayloadsThroughModes;

    private const array RFC3339_DIVERGENCE_REASONS = [
        'symfony' => "the property is a DateTimeImmutable, so the serializer parses the string with PHP's free-form parser before any generated constraint runs",
        'yii3' => 'the RFC 3339 shape the raw string is matched against reads the offset `z` in either case, as `#[ToDateTime]`\'s `P` does',
        'runtime' => 'the deserializer reads the separator `t` and the zone `z` as their upper case, as RFC 3339 allows',
    ];

    protected function setUp(): void
    {
        $this->outputDirectory = __DIR__ . '/output-parity';
        if (!is_dir($this->outputDirectory)) {
            mkdir($this->outputDirectory, 0o755, true);
        }
    }

    protected function tearDown(): void
    {
        $this->deleteRecursively($this->outputDirectory);
    }

    private function deleteRecursively(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }
        foreach (scandir($directory) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $directory . DIRECTORY_SEPARATOR . $entry;
            is_dir($path) ? $this->deleteRecursively($path) : @unlink($path);
        }
        @rmdir($directory);
    }

    /**
     * @return array<string, array{0: string, 1: array<string, mixed>, 2: string, 3: string}>
     */
    public static function keywordProvider(): array
    {
        $cases = [
            'type string' => [['type' => 'string'], '{"f":"a"}', '{"f":5}'],
            'type integer' => [['type' => 'integer'], '{"f":5}', '{"f":"a"}'],
            'type union with null' => [['type' => ['string', 'null']], '{"f":null}', '{"f":5}'],
            // A conditional branch carrying `properties`: the enclosing schema must not treat those
            // rules as the DTO's own and strip them — the class has never heard of the condition.
            'then with properties' => [
                [
                    'type' => 'object',
                    'properties' => ['kind' => ['type' => 'string'], 'code' => ['type' => 'string']],
                    'if' => ['type' => 'object'],
                    'then' => ['properties' => ['code' => ['type' => 'string', 'minLength' => 7]]],
                ],
                '{"f":{"kind":"long","code":"loooong"}}',
                '{"f":{"kind":"long","code":"short"}}',
            ],
            // The same permission with `null` written FIRST — one document, two spellings.
            'type union null first' => [['type' => ['null', 'string']], '{"f":null}', '{"f":5}'],
            'enum' => [['type' => 'string', 'enum' => ['a', 'b']], '{"f":"a"}', '{"f":"z"}'],
            'const' => [['type' => 'string', 'const' => 'a'], '{"f":"a"}', '{"f":"b"}'],
            'minLength' => [['type' => 'string', 'minLength' => 3], '{"f":"abc"}', '{"f":"ab"}'],
            'maxLength' => [['type' => 'string', 'maxLength' => 2], '{"f":"ab"}', '{"f":"abc"}'],
            // Equal bounds: yiisoft throws "Use $exactly instead." for `min` equal to `max`, so yii3
            // mode refused every payload, valid ones too, until it emitted `exactly:`.
            'minLength equals maxLength' => [['type' => 'string', 'minLength' => 3, 'maxLength' => 3], '{"f":"abc"}', '{"f":"ab"}'],
            'pattern' => [['type' => 'string', 'pattern' => '^a'], '{"f":"ab"}', '{"f":"ba"}'],
            // Document strings that are PHP syntax inside a single-quoted literal: a quote, `\'`, a
            // trailing backslash. Escaped twice, the enforced value is no longer the document's and the
            // valid payload fails; not at all, the file does not parse.
            'enum with quotes and backslashes' => [
                ['type' => 'string', 'enum' => ["a'b\\c\\'d?>e*/f\${x}g\\", 'plain']],
                (string)json_encode(['f' => "a'b\\c\\'d?>e*/f\${x}g\\"]),
                (string)json_encode(['f' => "a'b\\c\\\\'d?>e*/f\${x}g\\\\"]),
            ],
            'const with quotes and backslashes' => [
                ['type' => 'string', 'const' => "a'b\\c\\'d?>e*/f\${x}g\\"],
                (string)json_encode(['f' => "a'b\\c\\'d?>e*/f\${x}g\\"]),
                (string)json_encode(['f' => "a\\'b\\c\\'d?>e*/f\${x}g\\"]),
            ],
            'pattern with quotes and backslashes' => [
                ['type' => 'string', 'pattern' => "^q'\\\\?\\'?>*/\\{x\\}\\\\$"],
                (string)json_encode(['f' => "q'\\'>>/{x}\\"]),
                (string)json_encode(['f' => "q\\'\\'>>/{x}\\"]),
            ],
            // ECMA-262 `$` is the very end; PCRE's also matched before a final newline, so an
            // allow-list pattern let "abc\n" through in every mode.
            // An `allOf` class: Symfony mode read its constraints from the raw schema, where every
            // property sits inside a branch, and emitted no callback — the uuid was checked by nothing.
            'allOf object keeps its property formats' => [['allOf' => [['type' => 'object', 'properties' => ['code' => ['type' => 'string', 'format' => 'uuid'], 'tags' => ['type' => 'array', 'uniqueItems' => true, 'items' => ['type' => 'string']]]]]], '{"f":{"code":"7f8d4c22-3d1f-4b6e-9c5a-2b1d3e4f5a6b","tags":["a","b"]}}', '{"f":{"code":"nope","tags":["a","a"]}}'],
            'pattern end before a trailing newline' => [['type' => 'string', 'pattern' => '^[a-z]+$'], '{"f":"abc"}', '{"f":"abc\n"}'],
            // ECMA-262 `[^]` is any character; PCRE read it as an unclosed class and every value failed.
            'pattern any-character class' => [['type' => 'string', 'pattern' => '^[^]$'], '{"f":"x"}', '{"f":"xy"}'],
            // ECMA-262 `.` stops at every line terminator, `\r` included.
            'pattern dot stops at a carriage return' => [['type' => 'string', 'pattern' => '^a.b$'], '{"f":"axb"}', '{"f":"a\rb"}'],
            'format uuid before a trailing newline' => [['type' => 'string', 'format' => 'uuid'], '{"f":"7f8d4c22-3d1f-4b6e-9c5a-2b1d3e4f5a6b"}', '{"f":"7f8d4c22-3d1f-4b6e-9c5a-2b1d3e4f5a6b\n"}'],
            // RFC 9562's nil and max UUIDs have no version nibble; runtime accepted them, the interpreter did not.
            'format uuid nil' => [['type' => 'string', 'format' => 'uuid'], '{"f":"00000000-0000-0000-0000-000000000000"}', '{"f":"00000000-0000-0000-0000-00000000000"}'],
            'format uuid max' => [['type' => 'string', 'format' => 'uuid'], '{"f":"ffffffff-ffff-ffff-ffff-ffffffffffff"}', '{"f":"ffffffff-ffff-ffff-ffff-fffffffffffg"}'],
            'format time before a trailing newline' => [['type' => 'string', 'format' => 'time'], '{"f":"10:00:00Z"}', '{"f":"10:00:00Z\n"}'],
            // A numeric format alone: laravel and laravel-data called a string-format checker they had
            // not emitted, so a wrong-typed value was "Call to undefined method", a 500.
            'int64 given a string' => [['type' => 'integer', 'format' => 'int64'], '{"f":5}', '{"f":"abc"}'],
            'minimum' => [['type' => 'integer', 'minimum' => 3], '{"f":3}', '{"f":2}'],
            'maximum' => [['type' => 'integer', 'maximum' => 3], '{"f":3}', '{"f":4}'],
            'exclusiveMinimum' => [['type' => 'integer', 'exclusiveMinimum' => 3], '{"f":4}', '{"f":3}'],
            'exclusiveMaximum' => [['type' => 'integer', 'exclusiveMaximum' => 3], '{"f":2}', '{"f":3}'],
            // The OpenAPI 3.0 spelling of the same two bounds: a BOOLEAN modifier on `minimum` /
            // `maximum` rather than a number of its own. Both spellings are legal and a document
            // may use either, so both are measured.
            'exclusiveMinimum as a 3.0 boolean' => [
                ['type' => 'integer', 'minimum' => 3, 'exclusiveMinimum' => true],
                '{"f":4}',
                '{"f":3}',
            ],
            'exclusiveMaximum as a 3.0 boolean' => [
                ['type' => 'integer', 'maximum' => 3, 'exclusiveMaximum' => true],
                '{"f":2}',
                '{"f":3}',
            ],
            'multipleOf' => [['type' => 'integer', 'multipleOf' => 3], '{"f":6}', '{"f":7}'],
            // A number the document wrote as a string is the number (3.2: `SchemaNormalizer`). Runtime and
            // yii3 enforced it before; the Symfony and Laravel rules and the interpreter's bounds ignored it.
            'minimum written as a string' => [['type' => 'integer', 'minimum' => '3'], '{"f":3}', '{"f":2}'],
            'maxLength written as a string' => [['type' => 'string', 'maxLength' => '2'], '{"f":"ab"}', '{"f":"abc"}'],
            'exclusiveMaximum written as a string' => [['type' => 'number', 'exclusiveMaximum' => '2.5'], '{"f":2.4}', '{"f":2.5}'],
            'minItems' => [['type' => 'array', 'items' => ['type' => 'string'], 'minItems' => 2], '{"f":["a","b"]}', '{"f":["a"]}'],
            'maxItems' => [['type' => 'array', 'items' => ['type' => 'string'], 'maxItems' => 1], '{"f":["a"]}', '{"f":["a","b"]}'],
            'minItems equals maxItems' => [
                ['type' => 'array', 'items' => ['type' => 'string'], 'minItems' => 2, 'maxItems' => 2],
                '{"f":["a","b"]}',
                '{"f":["a"]}',
            ],
            'uniqueItems' => [['type' => 'array', 'items' => ['type' => 'string'], 'uniqueItems' => true], '{"f":["a","b"]}', '{"f":["a","a"]}'],
            'items scalar rule' => [['type' => 'array', 'items' => ['type' => 'string', 'minLength' => 2]], '{"f":["ab"]}', '{"f":["a"]}'],
            'minProperties' => [['type' => 'object', 'additionalProperties' => ['type' => 'integer'], 'minProperties' => 2], '{"f":{"a":1,"b":2}}', '{"f":{"a":1}}'],
            'maxProperties' => [['type' => 'object', 'additionalProperties' => ['type' => 'integer'], 'maxProperties' => 1], '{"f":{"a":1}}', '{"f":{"a":1,"b":2}}'],
            'additionalProperties schema' => [['type' => 'object', 'additionalProperties' => ['type' => 'integer']], '{"f":{"a":1}}', '{"f":{"a":"x"}}'],
            'propertyNames' => [['type' => 'object', 'additionalProperties' => ['type' => 'integer'], 'propertyNames' => ['pattern' => '^x-']], '{"f":{"x-a":1}}', '{"f":{"y":1}}'],
            'patternProperties' => [['type' => 'object', 'patternProperties' => ['^x-' => ['type' => 'integer', 'minimum' => 5]]], '{"f":{"x-a":9}}', '{"f":{"x-a":1}}'],
            'dependentRequired' => [
                ['type' => 'object', 'properties' => ['a' => ['type' => 'string'], 'b' => ['type' => 'string']], 'dependentRequired' => ['a' => ['b']]],
                '{"f":{"a":"1","b":"2"}}',
                '{"f":{"a":"1"}}',
            ],
            'dependentSchemas' => [
                ['type' => 'object', 'properties' => ['a' => ['type' => 'string'], 'b' => ['type' => 'string']], 'dependentSchemas' => ['a' => ['properties' => ['b' => ['minLength' => 3]]]]],
                '{"f":{"a":"1","b":"abc"}}',
                '{"f":{"a":"1","b":"x"}}',
            ],
            'not' => [['type' => 'string', 'not' => ['const' => 'zz']], '{"f":"ok"}', '{"f":"zz"}'],
            'if then' => [['type' => 'string', 'if' => ['const' => 'a'], 'then' => ['minLength' => 3]], '{"f":"b"}', '{"f":"a"}'],
            'contains' => [['type' => 'array', 'items' => ['type' => 'string'], 'contains' => ['const' => 'hit']], '{"f":["hit"]}', '{"f":["miss"]}'],
            'minContains' => [['type' => 'array', 'items' => ['type' => 'string'], 'contains' => ['const' => 'hit'], 'minContains' => 2], '{"f":["hit","hit"]}', '{"f":["hit"]}'],
            'maxContains' => [['type' => 'array', 'items' => ['type' => 'string'], 'contains' => ['const' => 'hit'], 'maxContains' => 1], '{"f":["hit"]}', '{"f":["hit","hit"]}'],
            'prefixItems' => [['type' => 'array', 'prefixItems' => [['type' => 'string', 'minLength' => 2]]], '{"f":["ab"]}', '{"f":["a"]}'],
            'unevaluatedItems false' => [['type' => 'array', 'prefixItems' => [['type' => 'string']], 'unevaluatedItems' => false], '{"f":["a"]}', '{"f":["a","b"]}'],
            // The boolean subschema that CLOSES a tuple. The matrix carried its neighbour above and
            // not this one, which is exactly why the 2.15.27 fix could land in the runtime validator
            // alone and stay green: symfony and yii3 never even copied the keyword into their
            // emitted constraints, so nothing enforced it there.
            'items false closes a tuple' => [['type' => 'array', 'prefixItems' => [['type' => 'string']], 'items' => false], '{"f":["a"]}', '{"f":["a","b"]}'],
            // The rest of the BOOLEAN spellings. `items: false` above was the first of them and it
            // reached the matrix only in 2.15.36, after a fix had already landed in one validator and
            // stayed green everywhere else. Each of these is written so that a valid payload exists —
            // a position that refuses everything has none, and those are pinned in
            // `GeneratedConstraintsIntegrationTest` against runtime mode instead.
            'contains false' => [['contains' => false], '{"f":"s"}', '{"f":["a"]}'],
            'propertyNames false' => [['type' => 'object', 'propertyNames' => false], '{"f":{}}', '{"f":{"k":"v"}}'],
            'then false' => [['if' => ['type' => 'string'], 'then' => false], '{"f":5}', '{"f":"s"}'],
            'else false' => [['if' => ['const' => 'a'], 'else' => false], '{"f":"a"}', '{"f":"b"}'],
            'prefixItems false' => [['type' => 'array', 'prefixItems' => [false]], '{"f":[]}', '{"f":["a"]}'],
            // The valid payload carries `b` rather than being `{}`: an EMPTY object for a required
            // nested property is refused by laravel mode for a reason of its own, unrelated to
            // booleans, and a case has to fail for the reason it names.
            'dependentSchemas false' => [
                [
                    'type' => 'object',
                    'properties' => ['a' => ['type' => 'string'], 'b' => ['type' => 'string']],
                    'dependentSchemas' => ['a' => false],
                ],
                '{"f":{"b":"y"}}',
                '{"f":{"a":"x"}}',
            ],
            'anyOf with a false branch' => [['anyOf' => [false, ['type' => 'string']]], '{"f":"s"}', '{"f":5}'],
            'oneOf with a false branch' => [['oneOf' => [false, ['type' => 'string']]], '{"f":"s"}', '{"f":5}'],
            // `enum: []` admits nothing (testAnUnsatisfiableSchemaRefusesEveryValue), except that the 3.0
            // `nullable` keyword beside it still admits null, as it does beside any enum.
            'empty enum beside nullable admits only null' => [['type' => 'string', 'nullable' => true, 'enum' => []], '{"f":null}', '{"f":"a"}'],
            // A union beside an `allOf` is a constraint of the class the allOf makes, not an interface of
            // the same name: emitted as both, the members `implements` a class and PHP refused to load
            // them (see CompositionClassesLoadTest). Loaded, the class keeps checking its allOf; what the
            // union's own branches declare is measured by the two cases after it.
            'allOf beside anyOf checks the allOf' => [
                [
                    'allOf' => [['properties' => ['alpha' => ['type' => 'string']]]],
                    'anyOf' => [['properties' => ['beta' => ['type' => 'integer']]]],
                ],
                '{"f":{"alpha":"a","beta":1}}',
                '{"f":{"alpha":5,"beta":1}}',
            ],
            'allOf beside an anyOf of objects' => [
                [
                    'allOf' => [['properties' => ['alpha' => ['type' => 'string']]]],
                    'anyOf' => [
                        ['properties' => ['beta' => ['type' => 'integer']], 'required' => ['beta']],
                        ['properties' => ['gamma' => ['type' => 'boolean']], 'required' => ['gamma']],
                    ],
                ],
                '{"f":{"alpha":"a","beta":1}}',
                '{"f":{"alpha":"a"}}',
            ],
            'allOf beside a oneOf of objects' => [
                [
                    'allOf' => [['properties' => ['alpha' => ['type' => 'string']]]],
                    'oneOf' => [
                        ['properties' => ['beta' => ['type' => 'integer']], 'required' => ['beta']],
                        ['properties' => ['gamma' => ['type' => 'boolean']], 'required' => ['gamma']],
                    ],
                ],
                '{"f":{"alpha":"a","gamma":true}}',
                '{"f":{"alpha":"a","beta":1,"gamma":true}}',
            ],
            // A composition that admits NOTHING, one level down in every keyword that takes a subschema.
            // Each of these is the false branch that symfony, laravel, laravel-data and yii3 dropped:
            // the position below opened up, and the invalid payload was accepted there while runtime
            // refused it.
            'items with an unsatisfiable allOf' => [['type' => 'array', 'items' => ['allOf' => [true, false]]], '{"f":[]}', '{"f":["a"]}'],
            'prefixItems with an unsatisfiable anyOf' => [['type' => 'array', 'prefixItems' => [['anyOf' => [false, false]]]], '{"f":[]}', '{"f":["a"]}'],
            'contains with an unsatisfiable oneOf' => [['contains' => ['oneOf' => [false, false]]], '{"f":"s"}', '{"f":["a"]}'],
            'properties with an unsatisfiable allOf' => [
                ['type' => 'object', 'properties' => ['a' => ['allOf' => [true, false]], 'b' => ['type' => 'string']]],
                '{"f":{"b":"y"}}',
                '{"f":{"a":"x"}}',
            ],
            // No `properties` beside the map keywords: an object that declares some becomes a DTO, and a
            // closed DTO is a documented boundary of symfony and yii3 (README.support-matrix), not this one.
            'additionalProperties with an unsatisfiable anyOf' => [['type' => 'object', 'additionalProperties' => ['anyOf' => [false, false]]], '{"f":{}}', '{"f":{"c":1}}'],
            'patternProperties with an unsatisfiable allOf' => [['type' => 'object', 'patternProperties' => ['^x' => ['allOf' => [false]]]], '{"f":{"b":"y"}}', '{"f":{"xa":1}}'],
            'propertyNames with an unsatisfiable anyOf' => [['type' => 'object', 'propertyNames' => ['anyOf' => [false, false]]], '{"f":{}}', '{"f":{"k":"v"}}'],
            'dependentSchemas with an unsatisfiable allOf' => [
                [
                    'type' => 'object',
                    'properties' => ['a' => ['type' => 'string'], 'b' => ['type' => 'string']],
                    'dependentSchemas' => ['a' => ['allOf' => [true, false]]],
                ],
                '{"f":{"b":"y"}}',
                '{"f":{"a":"x"}}',
            ],
            'not of an unsatisfiable anyOf' => [['type' => 'string', 'not' => ['anyOf' => [false, false]]], '{"f":"a"}', '{"f":5}'],
            'if with an unsatisfiable allOf' => [['if' => ['allOf' => [true, false]], 'then' => false, 'else' => ['type' => 'string']], '{"f":"a"}', '{"f":5}'],
            'then with an unsatisfiable anyOf' => [['if' => ['type' => 'string'], 'then' => ['anyOf' => [false, false]]], '{"f":5}', '{"f":"s"}'],
            'else with an unsatisfiable oneOf' => [['if' => ['const' => 'a'], 'else' => ['oneOf' => [false, false]]], '{"f":"a"}', '{"f":"b"}'],
            'unevaluatedItems with an unsatisfiable anyOf' => [
                ['type' => 'array', 'prefixItems' => [['type' => 'string']], 'unevaluatedItems' => ['anyOf' => [false, false]]],
                '{"f":["a"]}',
                '{"f":["a","b"]}',
            ],
            'unevaluatedProperties with an unsatisfiable allOf' => [['type' => 'object', 'unevaluatedProperties' => ['allOf' => [false]]], '{"f":{}}', '{"f":{"c":1}}'],
            'allOf with a true branch' => [['allOf' => [true, ['type' => 'string', 'minLength' => 3]]], '{"f":"abc"}', '{"f":"ab"}'],
            'anyOf' => [['anyOf' => [['type' => 'string', 'minLength' => 3], ['type' => 'integer']]], '{"f":5}', '{"f":"ab"}'],
            'oneOf scalar' => [['oneOf' => [['type' => 'string', 'minLength' => 5], ['type' => 'string', 'pattern' => '^a']]], '{"f":"ab"}', '{"f":"abcdef"}'],
            'allOf of scalars' => [['allOf' => [['type' => 'string'], ['minLength' => 3]]], '{"f":"abc"}', '{"f":"ab"}'],
            'format email' => [['type' => 'string', 'format' => 'email'], '{"f":"a@b.co"}', '{"f":"nope"}'],
            'format uuid' => [['type' => 'string', 'format' => 'uuid'], '{"f":"7f8d4c22-3d1f-4b6e-9c5a-2b1d3e4f5a6b"}', '{"f":"nope"}'],
            'format uri-reference' => [['type' => 'string', 'format' => 'uri-reference'], '{"f":"/rel/path"}', '{"f":"has space "}'],
            'format date' => [['type' => 'string', 'format' => 'date'], '{"f":"2026-01-01"}', '{"f":"2026-13-45"}'],
            // The `Z` spelling of a UTC offset — the commonest one an API writes, and the one laravel
            // mode refused until 2.15.40. `date_format` does not merely parse: it formats the parsed
            // value back and compares the string, so `P` (`+00:00`) and `p` (`Z`) each round-trip one
            // spelling and refuse the other. Both are emitted now, and both are pinned: the matrix had
            // only ever sent an explicit numeric offset.
            // The invalid half is a string PHP cannot parse AT ALL, deliberately. Both other candidates
            // pin PHP's leniency rather than this keyword: `+99:99` is normalised into `+100:39`, and
            // `2026-13-45T99:99:99` overflows into a real date in 2027. A mode that casts before its
            // rules run — yii3 does — therefore accepts both, and the case would be measuring the
            // parser instead of the two offset spellings it exists to pin.
            'format date-time with Z' => [
                ['type' => 'string', 'format' => 'date-time'],
                '{"f":"2026-01-02T03:04:05Z"}',
                '{"f":"not a timestamp"}',
            ],
            // Milliseconds, as JavaScript's `toISOString()` writes them. Laravel's `date_format` with
            // `.u` formats back to six digits and compares strings, so laravel and laravel-data
            // refused this until 2.15.64.
            'format date-time with milliseconds' => [
                ['type' => 'string', 'format' => 'date-time'],
                '{"f":"2026-01-02T03:04:05.123Z"}',
                '{"f":"not a timestamp"}',
            ],
            // Any other fraction length: `date_format` round-trips only `.u`'s six digits and `.v`'s three,
            // so laravel and laravel-data refused this until 2.15.163, while a union of it was taken.
            'format date-time with one fraction digit' => [
                ['type' => 'string', 'format' => 'date-time'],
                '{"f":"2026-01-02T03:04:05.5Z"}',
                '{"f":"not a timestamp"}',
            ],
            'format date-time with a numeric offset' => [
                ['type' => 'string', 'format' => 'date-time'],
                '{"f":"2026-01-02T03:04:05+00:00"}',
                '{"f":"not a timestamp"}',
            ],
            // The container twins of the case above. A `format` one level down was the 2.15.3 bug —
            // the item was typed as a date and then nothing enforced it on the way out — and nothing
            // here asserted the way IN either, in any mode.
            'format date in a list' => [
                ['type' => 'array', 'items' => ['type' => 'string', 'format' => 'date']],
                '{"f":["2026-01-01"]}',
                '{"f":["2026-13-45"]}',
            ],
            'format date in a map' => [
                ['type' => 'object', 'additionalProperties' => ['type' => 'string', 'format' => 'date']],
                '{"f":{"a":"2026-01-01"}}',
                '{"f":{"a":"2026-13-45"}}',
            ],
            // An OBJECT two containers deep. Nothing is materialized down there, so no class checks
            // it and the check has to come from the emitted constraints — which for a long while it
            // did not: a value below its `minimum` and a missing `required` property were both
            // accepted in silence, in every mode.
            'object properties two containers deep' => [
                [
                    'type' => 'array',
                    'items' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => ['id' => ['type' => 'integer', 'minimum' => 5]],
                        ],
                    ],
                ],
                '{"f":[[{"id":9}]]}',
                '{"f":[[{"id":1}]]}',
            ],
            'object required two containers deep' => [
                [
                    'type' => 'array',
                    'items' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'required' => ['id'],
                            'properties' => ['id' => ['type' => 'integer']],
                        ],
                    ],
                ],
                '{"f":[[{"id":9}]]}',
                '{"f":[[{}]]}',
            ],
            // And the value that is not an object at all, where one was declared.
            'a scalar where an object belongs two containers deep' => [
                [
                    'type' => 'array',
                    'items' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => ['id' => ['type' => 'integer']],
                        ],
                    ],
                ],
                '{"f":[[{"id":9}]]}',
                '{"f":[["zzz"]]}',
            ],
            'format date-time in a list' => [
                ['type' => 'array', 'items' => ['type' => 'string', 'format' => 'date-time']],
                '{"f":["2026-01-01T10:00:00+00:00"]}',
                '{"f":["2026-13-45T99:99:99+00:00"]}',
            ],
            'format time' => [['type' => 'string', 'format' => 'time'], '{"f":"13:45:00Z"}', '{"f":"99:99"}'],
            'format duration' => [['type' => 'string', 'format' => 'duration'], '{"f":"P1DT2H"}', '{"f":"P"}'],
            'format regex' => [['type' => 'string', 'format' => 'regex'], '{"f":"^a.*$"}', '{"f":"(["}'],
            'format json-pointer' => [['type' => 'string', 'format' => 'json-pointer'], '{"f":"/a/b"}', '{"f":"a/b"}'],
            'format hostname' => [['type' => 'string', 'format' => 'hostname'], '{"f":"example.com"}', '{"f":"not a host"}'],
            'format ipv4' => [['type' => 'string', 'format' => 'ipv4'], '{"f":"1.2.3.4"}', '{"f":"999.1.1.1"}'],
            'format ipv6' => [['type' => 'string', 'format' => 'ipv6'], '{"f":"::1"}', '{"f":"zz::"}'],
            'format byte' => [['type' => 'string', 'format' => 'byte'], '{"f":"aGVsbG8="}', '{"f":"!!!"}'],
            'format int32' => [['type' => 'integer', 'format' => 'int32'], '{"f":5}', '{"f":2147483648}'],
            'format int64 fractional' => [['type' => 'number', 'format' => 'int64'], '{"f":42}', '{"f":1.5}'],
            'format uint32' => [['type' => 'integer', 'format' => 'uint32'], '{"f":5}', '{"f":-1}'],
            'format uint64' => [['type' => 'number', 'format' => 'uint64'], '{"f":5}', '{"f":-1}'],
            // Composition nested inside a subschema: the property-level attribute path does not
            // cover these, only the generated callback does.
            'anyOf inside items' => [
                ['type' => 'array', 'minItems' => 1, 'items' => ['anyOf' => [['type' => 'string', 'minLength' => 3], ['type' => 'string', 'pattern' => '^z']]]],
                '{"f":["abc"]}',
                '{"f":["ab"]}',
            ],
            'oneOf inside items' => [
                ['type' => 'array', 'minItems' => 1, 'items' => ['oneOf' => [['type' => 'string', 'minLength' => 3], ['type' => 'integer']]]],
                '{"f":["abc"]}',
                '{"f":["ab"]}',
            ],
            'allOf inside items' => [
                ['type' => 'array', 'minItems' => 1, 'items' => ['allOf' => [['type' => 'string'], ['minLength' => 3]]]],
                '{"f":["abc"]}',
                '{"f":["ab"]}',
            ],
            'not inside items' => [
                ['type' => 'array', 'minItems' => 1, 'items' => ['not' => ['const' => 'ab']]],
                '{"f":["ok"]}',
                '{"f":["ab"]}',
            ],
            'anyOf inside additionalProperties' => [
                [
                    'type' => 'object',
                    'additionalProperties' => ['anyOf' => [['type' => 'string', 'minLength' => 3], ['type' => 'string', 'pattern' => '^z']]],
                ],
                '{"f":{"k":"abc"}}',
                '{"f":{"k":"ab"}}',
            ],
            'anyOf inside not' => [
                ['type' => 'string', 'not' => ['anyOf' => [['const' => 'x'], ['const' => 'y']]]],
                '{"f":"ok"}',
                '{"f":"x"}',
            ],
            // `else` is the branch nothing exercised: `if/then` alone cannot tell "the else branch is
            // evaluated" from "no branch is evaluated", because both accept the same payload.
            'if else' => [
                ['type' => 'string', 'if' => ['const' => 'a'], 'then' => ['minLength' => 1], 'else' => ['minLength' => 4]],
                '{"f":"bbbb"}',
                '{"f":"bb"}',
            ],
            // An object with no `properties` that constrains only its KEYS stays a map, because a DTO
            // has nothing to hold what those keywords describe. The keyword is then enforced over the
            // map — which is the half that was missing: the schemas below used to become a class with
            // no properties that accepted the payload and dropped it.
            'required on a free-form object' => [
                ['type' => 'object', 'required' => ['a']],
                '{"f":{"a":1}}',
                '{"f":{"b":1}}',
            ],
            'dependentRequired on a free-form object' => [
                ['type' => 'object', 'dependentRequired' => ['kind' => ['x1']]],
                '{"f":{"kind":1,"x1":2}}',
                '{"f":{"kind":1}}',
            ],
            'propertyNames on a free-form object' => [
                ['type' => 'object', 'propertyNames' => ['pattern' => '^x']],
                '{"f":{"xa":1}}',
                '{"f":{"ya":1}}',
            ],
            'unevaluatedProperties false on a free-form object' => [
                ['type' => 'object', 'unevaluatedProperties' => false],
                '{"f":{}}',
                '{"f":{"a":1}}',
            ],
            // The formats the runtime validator and the Symfony matrix each cover on their own, brought
            // into the three-mode comparison so the support matrix can claim them for laravel too.
            'format idn-email' => [['type' => 'string', 'format' => 'idn-email'], '{"f":"a@b.co"}', '{"f":"nope"}'],
            // `uri` and `iri` are ABSOLUTE; only the `*-reference` forms take a relative value. The
            // emitted interpreter used to map all four to the reference check and accept `/rel/path`.
            'format uri' => [['type' => 'string', 'format' => 'uri'], '{"f":"https://a.example/x"}', '{"f":"/rel/path"}'],
            // The URL filter knows authority URIs only: framework modes refused a URN.
            'format uri as a URN' => [['type' => 'string', 'format' => 'uri'], '{"f":"urn:isbn:0451450523"}', '{"f":"urn: spaced"}'],
            // RFC 3986 in every mode (5.4): the URL filter and a loose pattern took a scheme opening with a digit,
            // a second fragment, `<` and a `%` without two hex digits, and refused `x:`, a scheme and an empty path.
            'format uri with a scheme and nothing else' => [['type' => 'string', 'format' => 'uri'], '{"f":"x:"}', '{"f":"1http://a"}'],
            'format uri with one fragment' => [['type' => 'string', 'format' => 'uri'], '{"f":"http://a/b?c#d"}', '{"f":"http://a/b?c#d#e"}'],
            'format uri of the characters the grammar allows' => [['type' => 'string', 'format' => 'uri'], '{"f":"http://a/~b;c=d"}', '{"f":"http://a/<b>"}'],
            'oneOf of two string members refuses an integer' => [['oneOf' => [['type' => 'string', 'maxLength' => 3], ['type' => 'string', 'minLength' => 5]]], '{"f":"ab"}', '{"f":1}'],
            'oneOf of two string members refuses an integer in a list' => [['type' => 'array', 'items' => ['oneOf' => [['type' => 'string', 'maxLength' => 3], ['type' => 'string', 'minLength' => 5]]]], '{"f":["ab"]}', '{"f":[1]}'],
            'format uri with percent-encoding' => [['type' => 'string', 'format' => 'uri'], '{"f":"http://example.com/%7A"}', '{"f":"http://example.com/%zz"}'],
            // Lenient like browsers and PHP (owner decision 5.4.0): brackets, braces, `|`, `^` and a backtick in
            // a path or query; brackets in a host only around an IP literal.
            'format uri with brackets in the query' => [['type' => 'string', 'format' => 'uri'], '{"f":"https://shop.example/items?filter[color]=red&ids[]=1"}', '{"f":"http://a[b]/c"}'],
            'format uri with the characters browsers take' => [['type' => 'string', 'format' => 'uri'], '{"f":"https://x.example/{id}?q=a|b^c`d"}', '{"f":"https://x.example/a\"b"}'],
            'format uri with an IP literal' => [['type' => 'string', 'format' => 'uri'], '{"f":"http://[::1]:8080/a?b#c"}', '{"f":"http://[::1/a"}'],
            'format uri-reference with a template path' => [['type' => 'string', 'format' => 'uri-reference'], '{"f":"/users/{id}"}', '{"f":"/a%zz"}'],
            'format hostname with a hyphen pair' => [['type' => 'string', 'format' => 'hostname'], '{"f":"r3---sn-abc.googlevideo.com"}', '{"f":"example.com."}'],
            // `url` is no JSON Schema format but reads as `uri` in every mode (5.3.5): runtime and laravel took any
            // text, symfony and yii3 judged a property by their own URL rule and a list item not at all.
            'format url' => [['type' => 'string', 'format' => 'url'], '{"f":"urn:isbn:0451450523"}', '{"f":""}'],
            'format url of an item' => [['type' => 'array', 'items' => ['type' => 'string', 'format' => 'url']], '{"f":["https://a.example/x"]}', '{"f":["x"]}'],
            // The filter checks an email's domain as ASCII; an internationalized one is what idn-email is for.
            'format idn-email with an internationalized domain' => [['type' => 'string', 'format' => 'idn-email'], '{"f":"cat@пример.рф"}', '{"f":"cat@@пример.рф"}'],
            'multipleOf rejects a near multiple' => [['type' => 'number', 'multipleOf' => 1], '{"f":3}', '{"f":1.0000000001}'],
            'multipleOf rejects a long decimal' => [['type' => 'number', 'multipleOf' => 0.1], '{"f":0.3}', '{"f":0.30000000001}'],
            // A key of digits arrives as a PHP int and is still a name.
            'propertyNames with a numeric key' => [['type' => 'object', 'additionalProperties' => ['type' => 'integer'], 'propertyNames' => ['maxLength' => 2]], '{"f":{"12":1}}', '{"f":{"12345":1}}'],
            'patternProperties with a numeric key' => [['type' => 'object', 'patternProperties' => ['^[0-9]+$' => ['minimum' => 5]]], '{"f":{"7":9}}', '{"f":{"7":1}}'],
            'additionalProperties false with a numeric key' => [['type' => 'object', 'patternProperties' => ['^x-' => []], 'additionalProperties' => false], '{"f":{"x-a":1}}', '{"f":{"42":1}}'],
            'format iri' => [
                ['type' => 'string', 'format' => 'iri'],
                '{"f":"https://пример.example/путь"}',
                '{"f":"/rel/path"}',
            ],
            'format iri-reference' => [
                ['type' => 'string', 'format' => 'iri-reference'],
                '{"f":"/rel/path"}',
                '{"f":"has space "}',
            ],
            'format uri-template' => [
                ['type' => 'string', 'format' => 'uri-template'],
                '{"f":"/a{/b}"}',
                '{"f":"/a{unclosed"}',
            ],
            'format idn-hostname' => [
                ['type' => 'string', 'format' => 'idn-hostname'],
                '{"f":"example.com"}',
                '{"f":"not a host"}',
            ],
            // RFC 5891 §4.2.3.2: a label must not BEGIN with a combining mark (U+302E here). ext-intl and
            // a current symfony/polyfill-intl-idn refuse it inside idn_to_ascii(); polyfill 1.15 — what
            // a prefer-lowest install resolves — does not, and accepted it. The valid side carries a
            // mark INSIDE a label (a decomposed `é`), which the rule leaves alone.
            'format idn-hostname refuses a label opening with a combining mark' => [
                ['type' => 'string', 'format' => 'idn-hostname'],
                '{"f":"e\u0301clair.\uc2e4\ub840.\ud14c\uc2a4\ud2b8"}',
                '{"f":"\u302e\uc2e4\ub840.\ud14c\uc2a4\ud2b8"}',
            ],
            'format relative-json-pointer' => [
                ['type' => 'string', 'format' => 'relative-json-pointer'],
                '{"f":"1/a"}',
                '{"f":"/a"}',
            ],
            'content base64 json' => [
                [
                    'type' => 'string',
                    'contentEncoding' => 'base64',
                    'contentMediaType' => 'application/json',
                    'contentSchema' => ['type' => 'object', 'required' => ['a'], 'properties' => ['a' => ['type' => 'integer', 'minimum' => 5]]],
                ],
                '{"f":"' . base64_encode('{"a":9}') . '"}',
                '{"f":"' . base64_encode('{"a":1}') . '"}',
            ],
        ];

        $provided = [];
        foreach ($cases as $key => [$schema, $valid, $invalid]) {
            $provided[$key] = [$key, $schema, $valid, $invalid];
        }

        return $provided;
    }

    /**
     * @return iterable<string, array{0: string, 1: array<string, mixed>}>
     */
    public static function unsatisfiableSchemas(): iterable
    {
        $cases = [
            'allOf true and false' => ['allOf' => [true, false]],
            'allOf false alone' => ['allOf' => [false]],
            'allOf string and false' => ['allOf' => [['type' => 'string'], false]],
            'allOf string and not everything' => ['allOf' => [['type' => 'string'], ['not' => []]]],
            'anyOf all false' => ['anyOf' => [false, false]],
            'anyOf false and not everything' => ['anyOf' => [false, ['not' => []]]],
            'oneOf all false' => ['oneOf' => [false, false]],
            'oneOf false alone' => ['oneOf' => [false]],
            // The neighbours that already held: the array spellings of `false` on their own.
            'not everything' => ['not' => []],
            'not true' => ['not' => true],
        ];
        foreach ($cases as $key => $schema) {
            yield $key => [$key, $schema];
        }
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>, string, string}>
     */
    public static function nullableInsideAllOfCases(): iterable
    {
        $nullableString = ['type' => 'string', 'nullable' => true];
        $cases = [
            'nullable allOf member' => [['allOf' => [$nullableString]], '{"f":null}', '{"f":[1]}'],
            'nullable allOf inside oneOf' => [['oneOf' => [['allOf' => [$nullableString]], ['type' => 'integer']]], '{"f":null}', '{"f":[1]}'],
            'nullable allOf inside anyOf' => [['anyOf' => [['allOf' => [$nullableString]], ['type' => 'integer']]], '{"f":null}', '{"f":[1]}'],
            'nullable allOf beside a typeless member' => [['allOf' => [$nullableString, ['minLength' => 1]]], '{"f":null}', '{"f":[1]}'],
            'nullable nested allOf' => [['allOf' => [['allOf' => [$nullableString]]]], '{"f":null}', '{"f":[1]}'],
            'nullable allOf item' => [['type' => 'array', 'items' => ['allOf' => [$nullableString]]], '{"f":[null]}', '{"f":[1]}'],
            'nullable allOf item inside oneOf' => [
                ['type' => 'array', 'items' => ['oneOf' => [['allOf' => [$nullableString]], ['type' => 'integer']]]],
                '{"f":[null]}',
                '{"f":[[1]]}',
            ],
            // The neighbours that already held: a plain optional string, a nullable property, and an
            // `allOf` member whose type alone keeps null out.
            'optional string refuses null' => [['type' => 'string'], '{"f":"a"}', '{"f":null}'],
            'nullable string admits null' => [['type' => 'string', 'minLength' => 1, 'nullable' => true], '{"f":null}', '{"f":""}'],
            'allOf string refuses null' => [['allOf' => [['type' => 'string']]], '{"f":"a"}', '{"f":null}'],
            'allOf nullable and plain string refuses null' => [['allOf' => [$nullableString, ['type' => 'string']]], '{"f":"a"}', '{"f":null}'],
        ];
        foreach ($cases as $key => [$schema, $validJson, $invalidJson]) {
            yield $key => [$key, $schema, $validJson, $invalidJson];
        }
    }

    /**
     * @return iterable<string, array{0: string, 1: array<string, mixed>, 2: array<string, mixed>, 3?: bool}>
     */
    public static function closedCompositionSpellings(): iterable
    {
        yield 'unevaluatedProperties false on the class' => ['closed class unevaluated', ['unevaluatedProperties' => false], []];
        yield 'additionalProperties false on the class' => ['closed class additional', ['additionalProperties' => false], []];
        yield 'additionalProperties false on the branch' => ['closed branch additional', [], ['additionalProperties' => false]];
        yield 'additionalProperties schema on the branch' => ['schema branch additional', [], ['additionalProperties' => ['type' => 'string']]];
        yield 'unevaluatedProperties schema on the branch' => ['schema branch unevaluated', [], ['unevaluatedProperties' => ['type' => 'string']], false];
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>, string}>
     */
    public static function inheritedRuleCases(): iterable
    {
        foreach (['open' => [], 'closed' => ['additionalProperties' => false]] as $shape => $closing) {
            yield $shape . ' format' => ['inherited format ' . $shape, $closing, '{"id":1,"u":"nope"}'];
            yield $shape . ' const' => ['inherited const ' . $shape, $closing, '{"id":1,"k":"y"}'];
            yield $shape . ' uniqueItems' => ['inherited unique ' . $shape, $closing, '{"id":1,"t":["a","a"]}'];
        }
    }

    public static function schemaAssertionCases(): iterable
    {
        $cases = [
            'nullable const null' => [['type' => ['string', 'null'], 'const' => null], '{"f":null}', '{"f":"red"}'],
            'nullable enum includes null' => [['type' => ['string', 'null'], 'enum' => ['red', null]], '{"f":null}', '{"f":"blue"}'],
            'nullable not const' => [['type' => ['string', 'null'], 'not' => ['const' => 'red']], '{"f":null}', '{"f":"red"}'],
            'nullable const' => [['type' => ['string', 'null'], 'const' => 'red'], '{"f":"red"}', '{"f":null}'],
            'nullable enum' => [['type' => ['string', 'null'], 'enum' => ['red', 'blue']], '{"f":"red"}', '{"f":null}'],
            'nullable not' => [['type' => ['string', 'null'], 'not' => ['type' => 'null']], '{"f":"red"}', '{"f":null}'],
            'nullable conditional' => [
                ['type' => ['string', 'null'], 'if' => ['type' => 'null'], 'then' => ['const' => 'red']],
                '{"f":"red"}', '{"f":null}',
            ],
            'nullable ignores string length' => [['type' => ['string', 'null'], 'minLength' => 3], '{"f":null}', '{"f":"r"}'],
            // The 3.0 `nullable` keyword admits null beside `const` — the documented deviation.
            'legacy nullable const' => [['type' => 'string', 'nullable' => true, 'const' => 'red'], '{"f":null}', '{"f":"blue"}'],
            'legacy nullable ignores length' => [['type' => 'string', 'nullable' => true, 'minLength' => 3], '{"f":null}', '{"f":"r"}'],
            'allOf conditional scope' => [
                ['type' => 'string', 'allOf' => [['if' => ['const' => 'red']], ['then' => ['const' => 'green']], ['minLength' => 3]]],
                '{"f":"red"}', '{"f":"r"}',
            ],
            'allOf parent bound' => [['type' => 'integer', 'minimum' => 1, 'allOf' => [['minimum' => 10]]], '{"f":11}', '{"f":5}'],
            'allOf preserves nullable scope' => [['nullable' => true, 'allOf' => [['type' => 'string'], ['minLength' => 1]]], '{"f":"red"}', '{"f":null}'],
        ];
        // A 3.1 tuple beside an object member of a `oneOf` (fuzz seed 17090): element i is held to
        // prefixItems[i], `items` only to the elements past them. The fuzz oracle applied `items` to
        // every element and filed the valid tuple as a value two members take.
        $tupleOrObject = ['oneOf' => [
            ['type' => 'object', 'properties' => ['raven' => ['type' => 'integer']], 'required' => ['raven']],
            ['type' => 'array', 'prefixItems' => [['type' => ['boolean', 'null']], ['type' => 'string', 'format' => 'uuid']], 'items' => ['type' => 'string', 'format' => 'date'], 'maxItems' => 4],
        ]];
        $cases['tuple beside an object: items past the prefix'] = [$tupleOrObject, '{"f":[null,"1202079e-debb-41a7-825e-6341bd175222","2026-10-25"]}', '{"f":[null,"1202079e-debb-41a7-825e-6341bd175222","x"]}'];
        $cases['tuple beside an object: prefix alone'] = [$tupleOrObject, '{"f":[true]}', '{"f":["2026-10-25","2026-10-25"]}'];
        $cases['tuple beside an object: four elements'] = [$tupleOrObject, '{"f":[null,"1202079e-debb-41a7-825e-6341bd175222","2026-10-25","2013-01-13"]}', '{"f":[null,"1202079e-debb-41a7-825e-6341bd175222","2026-10-25","2013-01-13","2013-01-14"]}'];
        $cases['tuple beside an object: the object'] = [$tupleOrObject, '{"f":{"raven":1}}', '{"f":{"raven":"x"}}'];
        foreach ([false, true] as $reverse) {
            $bounds = [['type' => 'integer', 'minimum' => 10], ['minimum' => 1]];
            $enums = [['type' => 'string', 'enum' => ['red']], ['enum' => ['red', 'blue']]];
            $cases['allOf enums ' . (int)$reverse] = [['allOf' => $reverse ? array_reverse($enums) : $enums], '{"f":"red"}', '{"f":"blue"}'];
            $patterns = [['type' => 'string', 'pattern' => '^a'], ['pattern' => 'z$']];
            $cases['allOf bounds ' . (int)$reverse] = [['allOf' => $reverse ? array_reverse($bounds) : $bounds], '{"f":11}', '{"f":5}'];
            $cases['allOf patterns ' . (int)$reverse] = [['allOf' => $reverse ? array_reverse($patterns) : $patterns], '{"f":"az"}', '{"f":"ab"}'];
        }
        // A mixed outer list keeps hydration independent of the nested assertion under test.
        foreach ([
            'nulls count toward maximum' => [['type' => 'array', 'maxItems' => 1], '[[null]]', '[[null,null]]'],
            'nulls count toward minimum' => [['type' => 'array', 'minItems' => 2], '[[null,1]]', '[[null]]'],
            'nulls participate in uniqueness' => [['type' => 'array', 'uniqueItems' => true], '[[null,1]]', '[[null,null]]'],
            'null object properties count' => [['type' => 'object', 'minProperties' => 1], '[{"x":null}]', '[{}]'],
        ] as $key => [$inner, $valid, $invalid]) {
            $cases[$key] = [['type' => 'array', 'items' => [], 'contains' => $inner], '{"f":' . $valid . '}', '{"f":' . $invalid . '}'];
        }
        foreach ($cases as $key => [$schema, $valid, $invalid]) {
            foreach (GenerationMode::cases() as $mode) {
                yield $key . ' / ' . $mode->value => [$mode, $key, $schema, $valid, $invalid];
            }
        }
    }

    public static function numericAndEqualityCases(): iterable
    {
        $cases = [
            'large unique numbers' => [['type' => 'array', 'items' => [], 'uniqueItems' => true], '[9007199254740993,9007199254740992.0]', '[9007199254740992,9007199254740992.0]'],
            'int64 unique boundary' => [['type' => 'array', 'items' => [], 'uniqueItems' => true], '[9223372036854775807,9223372036854775808.0]', '[-9223372036854775808,-9223372036854775808.0]'],
            'nested inclusive minimum' => [['type' => 'array', 'items' => [], 'contains' => ['type' => 'integer', 'minimum' => 10, 'exclusiveMinimum' => 1]], '[10]', '[5]'],
            'nested inclusive maximum' => [['type' => 'array', 'items' => [], 'contains' => ['type' => 'integer', 'maximum' => 1, 'exclusiveMaximum' => 10]], '[1]', '[5]'],
            'precise fractional minimum' => [['type' => 'number', 'minimum' => 0.1234567890123456], '0.1234567890123457', '0.1234567890123455'],
            'number enum' => [['type' => 'number', 'enum' => [1]], '1.0', '2'],
            'number const' => [['const' => 1], '1.0', '"1"'],
            'boolean const' => [['const' => false], 'false', '0'],
            'array const' => [['type' => 'array', 'items' => ['type' => 'integer'], 'const' => [1, 2]], '[1,2]', '[2,1]'],
            'object const' => [['type' => 'object', 'const' => ['a' => 1, 'b' => 2]], '{"b":2,"a":1.0}', '{"a":1,"b":3}'],
            'mixed enum' => [['enum' => [1, false]], '1.0', '"1"'],
            // An enum with no `type` is backed by what its members ARE. All integers made a STRING-backed
            // PHP enum: runtime refused `1` ("expects enum ProbeF, got 1") and laravel died on
            // `ProbeF::from(): Argument #1 must be of type string, int given`.
            'untyped integer enum' => [['enum' => [1, 2, 3]], '2', '4'],
            // Not `"1"`: symfony and laravel-data hand an int-backed enum a numeric string as its int,
            // the typed `type: integer` enum included — a leniency of the int backing, not of this case.
            'untyped integer enum refuses a string' => [['enum' => [1, 2, 3]], '1', '"alpha"'],
            'untyped zero enum refuses false' => [['enum' => [0]], '0', 'false'],
            'untyped one enum refuses true' => [['enum' => [1]], '1', 'true'],
            'untyped integer enum in a list' => [['type' => 'array', 'items' => ['enum' => [1, 2]]], '[2]', '[3]'],
            // Members of different kinds share no backing type, so there is no PHP enum to make: the
            // members stay an inline constraint, compared as JSON values.
            'untyped integer and string enum' => [['enum' => [1, 'alpha']], '1', '"1"'],
            'untyped integer and string enum takes its string' => [['enum' => [1, 'alpha']], '"alpha"', '2'],
            'untyped mixed enum' => [['enum' => [1, 'alpha', true]], 'true', 'false'],
            'untyped null enum' => [['enum' => [null]], 'null', '0'],
            'untyped float enum' => [['enum' => [1.5, 2]], '1.5', '1'],
            // Neighbours that already held: one shared kind with a `type`, and strings without one.
            'untyped string enum' => [['enum' => ['alpha', 'beta']], '"beta"', '"gamma"'],
            'typed integer enum' => [['type' => 'integer', 'enum' => [1, 2]], '2', '3'],
            'structural enum' => [['enum' => [['a' => 1, 'b' => 2]]], '{"b":2,"a":1.0}', '{"a":1,"b":3}'],
            'unique numbers' => [['type' => 'array', 'items' => [], 'uniqueItems' => true], '[1,"1",true,null]', '[1,1.0]'],
            'unique negative zero' => [['type' => 'array', 'items' => [], 'uniqueItems' => true], '[0,false]', '[0,-0.0]'],
            'unique object keys' => [['type' => 'array', 'items' => [], 'uniqueItems' => true], '[{"a":1},{"a":2}]', '[{"a":1,"b":2},{"b":2,"a":1.0}]'],
            'unique list order' => [['type' => 'array', 'items' => [], 'uniqueItems' => true], '[[1,2],[2,1]]', '[[1,2],[1.0,2]]'],
            'inclusive minimum survives' => [['type' => 'integer', 'minimum' => 10, 'exclusiveMinimum' => 1], '10', '5'],
            'inclusive maximum survives' => [['type' => 'integer', 'maximum' => 1, 'exclusiveMaximum' => 10], '1', '5'],
            'boolean exclusive minimum' => [['type' => 'integer', 'minimum' => 10, 'exclusiveMinimum' => true], '11', '10'],
            'boolean exclusive maximum' => [['type' => 'integer', 'maximum' => 10, 'exclusiveMaximum' => true], '9', '10'],
            'int32 upper bound' => [['type' => 'integer', 'format' => 'int32', 'minimum' => 0], '2147483647', '2147483648'],
            'int32 lower bound' => [['type' => 'integer', 'format' => 'int32', 'maximum' => 0], '-2147483648', '-2147483649'],
            'uint32 upper bound' => [['type' => 'integer', 'format' => 'uint32', 'minimum' => 0], '4294967295', '4294967296'],
            'uint32 lower bound' => [['type' => 'integer', 'format' => 'uint32', 'maximum' => 100], '0', '-1'],
            'tiny multiple' => [['type' => 'number', 'multipleOf' => 0.00000000001], '2e-11', '2.5e-11'],
            'tiny minimum' => [['type' => 'number', 'minimum' => 0.00000000002], '3e-11', '1e-11'],
            'tiny maximum' => [['type' => 'number', 'maximum' => 0.00000000002], '1e-11', '3e-11'],
            // Fractions divide in decimal, not by a float ratio within 1e-9.
            'tiny value multipleOf' => [['type' => 'number', 'multipleOf' => 0.1], '0.3', '1e-12'],
            'decimal multipleOf' => [['type' => 'number', 'multipleOf' => 0.05], '1.35', '1.351'],
            'nested decimal multipleOf' => [['type' => 'array', 'items' => [], 'contains' => ['type' => 'number', 'multipleOf' => 0.1]], '[0.7]', '[1e-12]'],
            // Two integers divide exactly; a float ratio cannot tell 2^53 + 1 from its neighbours.
            'integer multipleOf' => [['type' => 'integer', 'multipleOf' => 3], '9007199254740993', '9007199254740994'],
            'nested integer multipleOf' => [['type' => 'array', 'items' => [], 'contains' => ['type' => 'integer', 'multipleOf' => 3]], '[4611686018427387906]', '[4611686018427387905]'],
            // Hydrated dates have no public state: every date fingerprinted as `{}` and was a duplicate.
            'unique dates' => [['type' => 'array', 'items' => ['type' => 'string', 'format' => 'date'], 'uniqueItems' => true], '["2020-01-01","2020-01-02"]', '["2020-01-01","2020-01-01"]'],
            'unique date-times' => [['type' => 'array', 'items' => ['type' => 'string', 'format' => 'date-time'], 'uniqueItems' => true], '["2020-01-01T00:00:00+00:00","2021-01-01T00:00:00+00:00"]', '["2020-01-01T00:00:00+00:00","2020-01-01T00:00:00+00:00"]'],
            'unique objects with dates' => [['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['d' => ['type' => 'string', 'format' => 'date-time']]], 'uniqueItems' => true], '[{"d":"2020-01-01T00:00:00+00:00"},{"d":"2021-01-01T00:00:00+00:00"}]', '[{"d":"2020-01-01T00:00:00+00:00"},{"d":"2020-01-01T00:00:00+00:00"}]'],
        ];
        foreach ([9007199254740992, PHP_INT_MAX - 1] as $bound) {
            foreach (['minimum', 'maximum', 'exclusiveMinimum', 'exclusiveMaximum'] as $keyword) {
                $above = str_contains($keyword, 'Minimum') || $keyword === 'minimum';
                $exclusive = str_starts_with($keyword, 'exclusive');
                $valid = $exclusive ? $bound + ($above ? 1 : -1) : $bound;
                $invalid = $exclusive ? $bound : $bound + ($above ? -1 : 1);
                $inner = ['type' => 'integer', $keyword => $bound];
                $cases[$keyword . ' ' . $bound] = [
                    ['type' => 'array', 'items' => [], 'contains' => $inner],
                    '[' . $valid . ']', '[' . $invalid . ']',
                ];
            }
        }
        foreach ($cases as $key => [$schema, $valid, $invalid]) {
            foreach (GenerationMode::cases() as $mode) {
                yield $key . ' / ' . $mode->value => [$mode, $key, $schema, '{"f":' . $valid . '}', '{"f":' . $invalid . '}'];
            }
        }
    }

    /**
     * @return iterable<string, array{0: GenerationMode, 1: string, 2: string, 3: array<string, mixed>, 4: string, 5: string}>
     */
    public static function plainRespellingCases(): iterable
    {
        $alpha = ['a' => ['type' => 'string']];
        $cases = [
            'lone 3.0 exclusive flag beside another fragment bound' => [
                '3.0.3',
                ['allOf' => [['type' => 'integer', 'minimum' => 1], ['exclusiveMinimum' => true]]],
                '1',
                '0',
            ],
            '3.0 boolean exclusive maximum' => ['3.0.3', ['type' => 'integer', 'maximum' => 10, 'exclusiveMaximum' => true], '9', '10'],
            '3.0 false exclusive flag' => ['3.0.3', ['type' => 'integer', 'minimum' => 10, 'exclusiveMinimum' => false], '10', '9'],
            'integer multipleOf 1' => ['3.1.0', ['type' => 'integer', 'multipleOf' => 1, 'maximum' => 9.0], '9', '10'],
            'one-type list' => ['3.1.0', ['type' => ['integer']], '3', '"a"'],
            'unordered type list' => ['3.1.0', ['type' => ['integer', 'string']], '"a"', 'true'],
            'boolean const' => ['3.1.0', ['type' => 'boolean', 'const' => true], 'true', 'false'],
            'string format on an integer' => ['3.1.0', ['type' => 'integer', 'format' => 'date'], '5', '"2020-01-01"'],
            'empty items' => ['3.1.0', ['type' => 'array', 'items' => [], 'maxItems' => 2], '[1,"a"]', '[1,2,3]'],
            'empty required' => ['3.1.0', ['type' => 'object', 'properties' => $alpha, 'required' => []], '{}', '{"a":1}'],
            'true additionalProperties' => ['3.1.0', ['type' => 'object', 'properties' => $alpha, 'additionalProperties' => true], '{"b":1}', '{"a":1}'],
        ];
        foreach ($cases as $key => [$openApi, $schema, $valid, $invalid]) {
            foreach (GenerationMode::cases() as $mode) {
                yield $key . ' / ' . $mode->value => [$mode, $key, $openApi, $schema, '{"f":' . $valid . '}', '{"f":' . $invalid . '}'];
            }
        }
    }

    public static function patternAndNullCases(): iterable
    {
        $cases = [
            'empty pattern' => [['type' => 'string', 'pattern' => '^[A-Z]+$'], 'A', ''],
            'empty allowed' => [['type' => 'string', 'pattern' => '^A*$'], '', 'B'],
            'slash' => [['type' => 'string', 'pattern' => '^a/b$'], 'a/b', 'ab'],
            'escaped slash' => [['type' => 'string', 'pattern' => '^a\/b$'], 'a/b', 'ab'],
            'hash' => [['type' => 'string', 'pattern' => '^a#b$'], 'a#b', 'ab'],
            'escaped hash' => [['type' => 'string', 'pattern' => '^a\#b$'], 'a#b', 'ab'],
            'backslash hash' => [['type' => 'string', 'pattern' => '^a\\\#b$'], 'a\#b', 'a#b'],
            'delimiter class' => [['type' => 'string', 'pattern' => '^[#/]+$'], '#/', 'a'],
            'unicode' => [['type' => 'string', 'pattern' => '^.$'], 'ж', 'жж'],
            'emoji' => [['type' => 'string', 'pattern' => '^.$'], '🐈', '🐈🐈'],
            // ECMA-262 `\d` `\w` `\b` stay ASCII; PHP's `u` modifier alone made them Unicode.
            // ECMA-262 `\u` escapes: PCRE has none, `\x{…}` is its spelling.
            'unicode escape' => [['type' => 'string', 'pattern' => '^\u0041\u{1F408}$'], 'A🐈', 'B🐈'],
            'unicode escape class' => [['type' => 'string', 'pattern' => '^[\u0430-\u044F]+$'], 'кот', 'cat'],
            'ascii digit' => [['type' => 'string', 'pattern' => '^\d{2}$'], '42', '٤٢'],
            'ascii word' => [['type' => 'string', 'pattern' => '^\w+$'], 'cat_1', 'кот'],
            'ascii word class' => [['type' => 'string', 'pattern' => '^[\w-]+$'], 'a-b', 'а-б'],
            'ascii non-digit' => [['type' => 'string', 'pattern' => '^\D$'], '٣', '3'],
            'ascii boundary' => [['type' => 'string', 'pattern' => '\bcat'], 'жcat', 'acat'],
            'vertical tab' => [['type' => 'string', 'pattern' => '^\v$'], "\x0B", "\n"],
            'vertical tab rejects carriage return' => [['type' => 'string', 'pattern' => '^\v$'], "\x0B", "\r"],
            'vertical tab class' => [['type' => 'string', 'pattern' => '^[\v]$'], "\x0B", "\n"],
            'null type' => [['type' => 'null'], null, 'red'],
            'null type const' => [['type' => 'null', 'const' => null], null, 'red'],
            'null array type' => [['type' => ['null']], null, 'red'],
            'null items' => [['type' => 'array', 'items' => ['type' => 'null']], [null], ['red']],
            'null map' => [['type' => 'object', 'additionalProperties' => ['type' => 'null']], ['a' => null], ['a' => 'red']],
        ];
        foreach (['escaped slash', 'hash', 'escaped hash', 'backslash hash', 'delimiter class', 'unicode', 'emoji', 'ascii digit', 'ascii word class', 'null type', 'null array type'] as $key) {
            [$inner, $valid, $invalid] = $cases[$key];
            $cases['contains ' . $key] = [['type' => 'array', 'items' => [], 'contains' => $inner], [$valid], [$invalid]];
        }
        $cases['unicode property pattern'] = [['type' => 'object', 'patternProperties' => ['^.$' => ['type' => 'integer']], 'additionalProperties' => false], ['ж' => 1], ['жж' => 1]];
        $cases['unicode escape property pattern'] = [['type' => 'object', 'patternProperties' => ['^\u0061$' => ['type' => 'integer']], 'additionalProperties' => false], ['a' => 1], ['b' => 1]];
        $cases['ascii property pattern'] = [['type' => 'object', 'patternProperties' => ['^\w+$' => ['type' => 'integer']], 'additionalProperties' => false], ['cat' => 1], ['кот' => 1]];
        $cases['escaped property pattern'] = [['type' => 'object', 'patternProperties' => ['^a\#b$' => ['type' => 'integer']], 'additionalProperties' => false], ['a#b' => 1], ['ab' => 1]];
        $cases['regex format delimiter'] = [['type' => 'string', 'format' => 'regex'], '^a\#b$', '('];
        foreach (['email' => 'cat@example.com', 'idn-email' => 'cat@example.com', 'uuid' => '123e4567-e89b-42d3-a456-426614174000', 'hostname' => 'example.com', 'ipv4' => '127.0.0.1', 'ipv6' => '::1'] as $format => $valid) {
            $cases['empty ' . $format] = [['type' => 'string', 'format' => $format], $valid, ''];
            $cases['nullable ' . $format] = [['type' => ['string', 'null'], 'format' => $format], null, ''];
        }
        $cases['nullable pattern'] = [['type' => ['string', 'null'], 'pattern' => '^A+$'], null, ''];
        foreach ($cases as $key => [$schema, $valid, $invalid]) {
            foreach (GenerationMode::cases() as $mode) {
                yield $key . ' / ' . $mode->value => [$mode, $key, $schema, json_encode(['f' => $valid], JSON_THROW_ON_ERROR), json_encode(['f' => $invalid], JSON_THROW_ON_ERROR)];
            }
        }
    }

    /**
     * @return iterable<string, array{0: string, 1: array<string, mixed>, 2: string, 3: string}>
     */
    public static function typeSpecificKeywordCases(): iterable
    {
        // One or two values of another type per keyword, the suite's own among them: the generated
        // classes stay loaded for the rest of the run, so the matrix is sampled rather than crossed.
        // keyword schema, a value of another type it must pass, a value of its own type it refuses
        $cases = [
            'pattern ignores boolean' => [['pattern' => '^a*$'], true, 'abc'],
            'pattern ignores null' => [['pattern' => '^a*$'], null, 'abc'],
            'pattern ignores object' => [['pattern' => '^a*$'], ['b' => 1], 'abc'],
            'minLength ignores integer' => [['minLength' => 2], 1, 'a'],
            'maxLength ignores list' => [['maxLength' => 2], ['b', 'c', 'd'], 'abc'],
            'minimum ignores string' => [['minimum' => 5], 'x', 3],
            'maximum ignores boolean' => [['maximum' => 5], true, 7],
            'exclusiveMinimum ignores object' => [['exclusiveMinimum' => 5], ['b' => 1], 5],
            'exclusiveMaximum ignores string' => [['exclusiveMaximum' => 5], 'x', 5],
            'multipleOf ignores null' => [['multipleOf' => 2], null, 3],
            'multipleOf ignores string' => [['multipleOf' => 2], 'x', 3],
            'minItems ignores string' => [['minItems' => 4], 'x', [1]],
            'minItems ignores object' => [['minItems' => 4], ['b' => 1], [1]],
            'maxItems ignores integer' => [['maxItems' => 1], 12, [1, 2]],
            // Equal member values, so `uniqueItems` would have something to refuse were it applied.
            'uniqueItems ignores object' => [['uniqueItems' => true], ['b' => 1, 'c' => 1], [1, 1]],
            'contains ignores string' => [['contains' => ['const' => 1]], 'x', [2]],
            'minProperties ignores string' => [['minProperties' => 4], 'x', ['a' => 1]],
            'maxProperties ignores boolean' => [['maxProperties' => 1], true, ['a' => 1, 'b' => 2]],
            'required ignores integer' => [['required' => ['a']], 12, ['b' => 1]],
            'dependentRequired ignores string' => [['dependentRequired' => ['b' => ['a']]], 'x', ['b' => 1]],
            // A `type` LIST pins nothing either: `regex:` on `type: [string, integer]` refused the integer.
            'pattern beside a string-or-integer type' => [['type' => ['string', 'integer'], 'pattern' => '^a*$'], 5, 'abc'],
            'minimum beside a string-or-integer type' => [['type' => ['string', 'integer'], 'minimum' => 5], 'x', 3],
            'minItems beside a string-or-array type' => [['type' => ['string', 'array'], 'minItems' => 2], 'x', [1]],
            // Where `type` DOES pin the value the native rules stay, and so does the verdict.
            'pattern beside type string' => [['type' => 'string', 'pattern' => '^a*$'], 'aa', 'abc'],
            'pattern beside a nullable string' => [['type' => ['string', 'null'], 'pattern' => '^a*$'], null, 'abc'],
            'minLength beside type string' => [['type' => 'string', 'minLength' => 2], 'ab', 'a'],
            'minimum beside type integer' => [['type' => 'integer', 'minimum' => 5], 5, 3],
            'minItems beside type array' => [['type' => 'array', 'minItems' => 2], [1, 2], [1]],
            'maxProperties beside type object' => [['type' => 'object', 'maxProperties' => 1], ['a' => 1], ['a' => 1, 'b' => 2]],
            // And without `type`, a value of the keyword's own type that satisfies it still passes.
            'pattern alone on a matching string' => [['pattern' => '^a*$'], 'aa', 'abc'],
            'minItems alone on a long list' => [['minItems' => 2], [1, 2], [1]],
        ];
        foreach ($cases as $key => [$schema, $valid, $invalid]) {
            yield $key => [$key, $schema, json_encode(['f' => $valid], JSON_THROW_ON_ERROR), json_encode(['f' => $invalid], JSON_THROW_ON_ERROR)];
        }
    }

    /**
     * @return iterable<string, array{0: string, 1: array<string, mixed>, 2: array<string, mixed>, 3: string, 4: string}>
     */
    public static function untypedSchemaCases(): iterable
    {
        $small = ['Small' => ['maximum' => 5]];
        $pair = ['Pair' => ['prefixItems' => [['type' => 'integer'], ['$ref' => '#/components/schemas/Pair/prefixItems/0']]]];
        // schema, extra components, a value it must pass, a value it must refuse
        $cases = [
            'allOf of bounds' => [['allOf' => [['maximum' => 30], ['minimum' => 20]]], [], 25, 35],
            'allOf of bounds admits a string' => [['allOf' => [['maximum' => 30], ['minimum' => 20]]], [], 'x', 15],
            'allOf with a conditional branch' => [['allOf' => [['if' => ['exclusiveMaximum' => 0], 'then' => ['minimum' => -10]]]], [], -5, -100],
            'allOf with a tuple' => [['allOf' => [['prefixItems' => [['type' => 'integer']]]]], [], [1, 'x'], ['x']],
            'nested allOf of null' => [['allOf' => [['allOf' => [['type' => 'null']]]]], [], null, 123],
            'allOf of an empty branch and a number' => [['allOf' => [[], ['type' => 'number']]], [], 1, 'foo'],
            'ref to an untyped component' => [['$ref' => '#/components/schemas/Small'], $small, 3, 7],
            'ref to an untyped component admits a string' => [['$ref' => '#/components/schemas/Small'], $small, 'x', 9],
            'ref to an untyped tuple component' => [['$ref' => '#/components/schemas/Pair'], $pair, [1, 2], [1, 'x']],
            'properties without type' => [['properties' => ['alpha' => ['type' => 'integer']]], [], ['alpha' => 1], ['alpha' => []]],
            'properties without type admit a number' => [['properties' => ['alpha' => ['type' => 'integer']]], [], 12, ['alpha' => 'x']],
            'ref under properties without type' => [
                ['properties' => ['alpha' => ['$ref' => '#/components/schemas/Whole']]],
                ['Whole' => ['type' => 'integer']],
                ['alpha' => 1],
                ['alpha' => 'x'],
            ],
            'escaped pointer under properties without type' => [
                ['properties' => ['alpha' => ['$ref' => '#/components/schemas/alpha~1beta'], 'gamma' => ['$ref' => '#/components/schemas/gamma~0delta']]],
                ['alpha/beta' => ['type' => 'integer'], 'gamma~delta' => ['type' => 'integer']],
                ['alpha' => 1, 'gamma' => 2],
                ['gamma' => 'x'],
            ],
            'additionalProperties beside properties without type' => [
                ['properties' => ['colors' => ['type' => 'array']], 'additionalProperties' => ['type' => 'integer']],
                [],
                ['colors' => ['red'], 'beta' => 2],
                ['beta' => 'x'],
            ],
            'items without type ignore an object' => [['items' => ['type' => 'integer']], [], ['0' => 'x', 'length' => 1], [1, 'x']],
            'enum listing a ref-shaped object' => [
                ['$defs' => ['word' => ['type' => 'string']], 'enum' => [['$ref' => '#/$defs/word']]],
                [],
                ['$ref' => '#/$defs/word'],
                'x',
            ],
            'maxProperties ignores a list' => [['maxProperties' => 2], [], [1, 2, 3], ['a' => 1, 'b' => 2, 'c' => 3]],
            'required ignores a list' => [['required' => ['alpha']], [], [1, 2], ['beta' => 1]],
            'dependentRequired ignores a list' => [['dependentRequired' => ['alpha' => ['beta']]], [], ['alpha'], ['alpha' => 1]],
            // The other side of the list rule: where `type` pins `object`, a branch keyword still counts.
            'minProperties in a branch of an object' => [['type' => 'object', 'allOf' => [['minProperties' => 1]]], [], ['a' => 1], new stdClass()],
            'maxContains written as a decimal' => [['contains' => ['const' => 1], 'maxContains' => 2.0], [], [1, 1], [1, 1, 1]],
            'minContains written as a decimal' => [['contains' => ['const' => 1], 'minContains' => 2.0], [], [1, 1], [1]],
            'maxLength written as a decimal' => [['type' => 'string', 'maxLength' => 2.0], [], 'ab', 'abc'],
            'minItems written as a decimal' => [['type' => 'array', 'minItems' => 2.0], [], [1, 2], [1]],
            'maxProperties written as a decimal' => [['type' => 'object', 'maxProperties' => 1.0], [], ['a' => 1], ['a' => 1, 'b' => 2]],
        ];
        foreach ($cases as $key => [$schema, $components, $valid, $invalid]) {
            yield $key => [$key, $schema, $components, json_encode(['f' => $valid], JSON_THROW_ON_ERROR), json_encode(['f' => $invalid], JSON_THROW_ON_ERROR)];
        }
    }

    /**
     * @return iterable<string, array{0: string, 1: array<string, mixed>, 2: string, 3: string}>
     */
    public static function formatOnOtherTypeCases(): iterable
    {
        // format, a value of another type it must pass, a string (or a number) it refuses
        $cases = [
            'email ignores integer' => ['email', 12, 'nope'],
            'email ignores null' => ['email', null, 'nope'],
            'email ignores object' => ['email', ['a' => 1], 'nope'],
            'idn-email ignores integer' => ['idn-email', 12, 'nope'],
            'ipv4 ignores boolean' => ['ipv4', true, '1.2.3'],
            'ipv6 ignores list' => ['ipv6', [1], 'nope'],
            'date ignores integer' => ['date', 12, '2026-13-45'],
            'date ignores null' => ['date', null, '2026-13-45'],
            'date-time ignores float' => ['date-time', 1.5, 'nope'],
            'uuid ignores object' => ['uuid', ['a' => 1], 'nope'],
            // Formats no framework rule enforced: the neighbours that already agreed.
            'hostname ignores integer' => ['hostname', 12, '-nope-'],
            'uri ignores null' => ['uri', null, 'nope'],
            'int32 ignores string' => ['int32', 'x', 3000000000],
            'uint32 ignores list' => ['uint32', [1], -1],
        ];
        foreach ($cases as $key => [$format, $valid, $invalid]) {
            yield $key => [$key, ['format' => $format], json_encode(['f' => $valid], JSON_THROW_ON_ERROR), json_encode(['f' => $invalid], JSON_THROW_ON_ERROR)];
        }
        // `type: string` pins the value: there the format stays a native rule, refusing as before.
        yield 'email beside type string' => ['email-typed', ['type' => 'string', 'format' => 'email'], '{"f":"cat@example.com"}', '{"f":"nope"}'];
        // A phrase, not month 13: Symfony reads a date as `!Y-m-d`, which rolls month 13 over
        // (`testAnImpossibleCalendarDateIsRefusedWhereverTheGeneratorOwnsTheCheck`).
        yield 'date beside type string' => ['date-typed', ['type' => 'string', 'format' => 'date'], '{"f":"2026-01-02"}', '{"f":"tomorrow"}'];
    }

    /**
     * @return iterable<string, array{0: string, 1: array<string, mixed>, 2: string, 3: string}>
     */
    public static function unicodePropertyNameCases(): iterable
    {
        // The short spellings PCRE always knew are the neighbours: they must keep working.
        foreach (['Letter', 'L', 'Lowercase_Letter', 'General_Category=Letter', 'gc=Ll', 'Script=Greek', 'sc=Greek', 'Script_Extensions=Greek'] as $name) {
            yield 'pattern \p{' . $name . '}' => [
                'pattern-' . $name,
                ['type' => 'string', 'pattern' => '^\p{' . $name . '}+$'],
                '{"f":"π"}',
                '{"f":"1"}',
            ];
        }
        yield 'pattern \P{Letter}' => ['negated', ['type' => 'string', 'pattern' => '^\P{Letter}+$'], '{"f":"1"}', '{"f":"π"}'];
        yield 'pattern \p{Decimal_Number}' => ['decimal', ['type' => 'string', 'pattern' => '^\p{Decimal_Number}$'], '{"f":"٣"}', '{"f":"a"}'];
        yield 'pattern \p{Cased_Letter}' => ['cased', ['type' => 'string', 'pattern' => '^\p{Cased_Letter}$'], '{"f":"π"}', '{"f":"1"}'];
        yield 'pattern \p{Letter} in a class' => ['class', ['type' => 'string', 'pattern' => '^[\p{Letter}\d]+$'], '{"f":"π1"}', '{"f":"-"}'];
        yield 'pattern \p{Letter} without type' => ['untyped', ['pattern' => '\p{Letter}cole'], '{"f":"école"}', '{"f":"1cole"}'];
        yield 'pattern \p{Letter} on list items' => ['items', ['type' => 'array', 'items' => ['type' => 'string', 'pattern' => '^\p{Letter}+$']], '{"f":["π"]}', '{"f":["1"]}'];
        yield 'patternProperties \p{Letter}' => [
            'pattern-properties',
            ['type' => 'object', 'patternProperties' => ['^\p{Letter}+$' => ['type' => 'number']]],
            '{"f":{"π":1}}',
            '{"f":{"π":"x"}}',
        ];
        yield 'patternProperties \p{Letter} without type' => [
            'pattern-properties-untyped',
            ['patternProperties' => ['^\p{Letter}+$' => ['type' => 'number']]],
            '{"f":{"π":1}}',
            '{"f":{"π":"x"}}',
        ];
        yield 'patternProperties \p{Letter} closing the object' => [
            'pattern-properties-closed',
            ['type' => 'object', 'patternProperties' => ['^\p{Letter}+$' => ['type' => 'number']], 'additionalProperties' => false],
            '{"f":{"π":1}}',
            '{"f":{"1":1}}',
        ];
        yield 'propertyNames \p{Letter}' => ['property-names', ['type' => 'object', 'propertyNames' => ['pattern' => '^\p{Letter}+$']], '{"f":{"π":1}}', '{"f":{"1":1}}'];
    }

    /**
     * {@see verdict()} with every PHP warning raised as an `ErrorException`, the way an application's
     * error handler raises it — and regardless of `@`, as some do. A `preg_match()` warning on a
     * document pattern is then the 500 it is in production, and no longer passes for a refusal.
     *
     * @param array<string, mixed> $spec
     * @return array{valid: bool, invalid: bool}|string
     */
    private function verdictRaisingWarnings(GenerationMode $mode, array $spec, string $key, string $validJson, string $invalidJson): array|string
    {
        $warnings = [];
        set_error_handler(
            callback: static function (int $severity, string $message) use (&$warnings): bool {
                $warnings[] = $message;

                return true;
            },
            error_levels: E_WARNING,
        );
        try {
            $verdict = $this->verdict($mode, $spec, $key, $validJson, $invalidJson);
        } finally {
            restore_error_handler();
        }

        return $warnings === [] ? $verdict : 'warning: ' . $warnings[0];
    }

    public static function emptySchemaCases(): iterable
    {
        $cases = [
            'not empty' => [['type' => 'string', 'not' => []], 'red', 'blue', false],
            'not annotated' => [['type' => 'string', 'not' => ['title' => 'Anything']], 'red', 'blue', false],
            'not false control' => [['type' => 'string', 'minLength' => 2, 'not' => false], 'red', 'x', true],
            'if empty' => [['type' => 'string', 'if' => [], 'then' => ['minLength' => 3]], 'red', 'x', true],
            'if annotated' => [['type' => 'string', 'if' => ['description' => 'Anything'], 'then' => ['minLength' => 3]], 'red', 'x', true],
            'if empty ignores else' => [['type' => 'string', 'if' => [], 'then' => ['minLength' => 3], 'else' => false], 'red', 'x', true],
            'then empty' => [['type' => 'string', 'if' => ['const' => 'red'], 'then' => [], 'else' => false], 'red', 'blue', true],
            'else empty' => [['type' => 'string', 'if' => ['const' => 'red'], 'then' => false, 'else' => []], 'blue', 'red', true],
            'items empty evaluated' => [['type' => 'array', 'items' => [], 'unevaluatedItems' => false, 'maxItems' => 1], [1], [1, 2], true],
            'items annotated evaluated' => [['type' => 'array', 'items' => ['title' => 'Anything'], 'unevaluatedItems' => false, 'maxItems' => 1], [1], [1, 2], true],
            'contains empty minimum' => [['type' => 'array', 'contains' => []], [1], [], true],
            'contains empty maximum' => [['type' => 'array', 'contains' => [], 'maxContains' => 1], [1], [1, 2], true],
            'contains empty evaluates' => [['type' => 'array', 'contains' => [], 'unevaluatedItems' => false], [1], [], true],
            'prefix empty' => [['type' => 'array', 'prefixItems' => [[]], 'items' => false], [1], [1, 2], true],
            'oneOf empty' => [['oneOf' => [[], ['type' => 'string', 'minLength' => 3]]], 'x', 'red', true],
            'anyOf empty' => [['type' => 'string', 'maxLength' => 4, 'anyOf' => [[], ['minLength' => 3]]], 'x', 'lengthy', true],
            'allOf empty control' => [['type' => 'string', 'allOf' => [[], ['minLength' => 3]]], 'red', 'x', true],
            'properties empty evaluated' => [['type' => 'array', 'contains' => ['type' => 'object', 'properties' => ['a' => []], 'additionalProperties' => false]], [['a' => 1]], [['b' => 1]], true],
            'properties true evaluated' => [['type' => 'array', 'contains' => ['type' => 'object', 'properties' => ['a' => true], 'additionalProperties' => false]], [['a' => 1]], [['b' => 1]], true],
            'patternProperties empty evaluated' => [['type' => 'object', 'patternProperties' => ['^a$' => []], 'additionalProperties' => false], ['a' => 1], ['b' => 1], true],
            'patternProperties true evaluated' => [['type' => 'object', 'patternProperties' => ['^a$' => true], 'additionalProperties' => false], ['a' => 1], ['b' => 1], true],
            'content object' => [['type' => 'string', 'contentMediaType' => 'application/json', 'contentSchema' => ['type' => 'object']], '{}', '[]', true],
            'content array' => [['type' => 'string', 'contentMediaType' => 'application/json', 'contentSchema' => ['type' => 'array']], '[]', '{}', true],
            'content numeric keys' => [['type' => 'string', 'contentMediaType' => 'application/json', 'contentSchema' => ['type' => 'object', 'properties' => ['a' => ['type' => 'array']]]], '{"a":[1]}', '{"a":{"0":1}}', true],
            'content object props' => [['type' => 'string', 'contentMediaType' => 'application/json', 'contentSchema' => ['type' => 'object', 'required' => ['a'], 'properties' => ['a' => ['type' => 'integer']]]], '{"a":1}', '{"a":"x"}', true],
            // An applicator's own `unevaluated*` is an annotation the location above must read.
            'nested unevaluatedItems' => [['type' => 'array', 'allOf' => [['unevaluatedItems' => ['type' => 'string']]], 'unevaluatedItems' => false], ['x'], [1], true],
            'branch items evaluated' => [['type' => 'array', 'allOf' => [['items' => ['type' => 'integer']]], 'unevaluatedItems' => false], [1, 2], ['x'], true],
            'oneOf branch prefix' => [['type' => 'array', 'oneOf' => [['prefixItems' => [['type' => 'integer']]], ['prefixItems' => [['type' => 'string']]]], 'unevaluatedItems' => false], [1], [1, 2], true],
            'nested unevaluatedProperties' => [['type' => 'array', 'contains' => ['type' => 'object', 'allOf' => [['unevaluatedProperties' => ['type' => 'integer']]], 'unevaluatedProperties' => false]], [['a' => 1]], [['a' => 'x']], true],
            'branch properties evaluated' => [['type' => 'array', 'contains' => ['type' => 'object', 'allOf' => [['properties' => ['a' => ['type' => 'integer']]]], 'unevaluatedProperties' => false]], [['a' => 1]], [['a' => 1, 'b' => 2]], true],
            'if arm properties' => [['type' => 'array', 'contains' => ['type' => 'object', 'if' => ['required' => ['a']], 'then' => ['properties' => ['b' => ['type' => 'integer']]], 'properties' => ['a' => ['type' => 'integer']], 'unevaluatedProperties' => false]], [['a' => 1, 'b' => 2]], [['b' => 2]], true],
            'additional empty evaluated' => [['type' => 'object', 'additionalProperties' => [], 'unevaluatedProperties' => false, 'maxProperties' => 1], ['a' => 1], ['a' => 1, 'b' => 2], true],
        ];
        foreach ($cases as $key => [$schema, $valid, $invalid, $hasValid]) {
            foreach (GenerationMode::cases() as $mode) {
                yield $key . '/' . $mode->value => [$mode, $key, $schema, $valid, $invalid, $hasValid];
            }
        }
    }

    public static function interpreterPropertyNames(): iterable
    {
        foreach ([GenerationMode::Laravel, GenerationMode::LaravelData] as $mode) {
            foreach (['x-openapi-object', 'properties', 'fields', 'object', 'not'] as $name) {
                foreach ([false, true] as $root) {
                    yield $mode->value . '/' . $name . '/' . (int)$root => [$mode, $name, $root];
                }
            }
        }
    }

    /**
     * The documents beside the root one in the cross-file alias tests.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function crossFileAliasDocuments(): array
    {
        return [
            'other.json' => self::crossFileAliasTargets(),
            'third.json' => [
                'openapi' => '3.0.3',
                'info' => ['title' => 'P', 'version' => '1.0.0'],
                'components' => ['schemas' => ['Plate' => ['type' => 'object', 'properties' => ['depth' => ['type' => 'integer']]]]],
            ],
        ];
    }

    /**
     * The other document of the cross-file alias tests: an array alias, an object, a map, a scalar alias,
     * an object whose property uses the array alias of its own document, an alias of a component of its
     * own document and one of a third document's.
     *
     * @return array<string, mixed>
     */
    private static function crossFileAliasTargets(): array
    {
        return [
            'openapi' => '3.0.3',
            'info' => ['title' => 'O', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'Colours' => ['type' => 'array', 'maxItems' => 2, 'items' => ['type' => 'string']],
                'Circle' => ['type' => 'object', 'properties' => ['radius' => ['type' => 'integer']]],
                'Tags' => ['type' => 'object', 'additionalProperties' => ['type' => 'string']],
                'Label' => ['type' => 'string', 'maxLength' => 3],
                'Shades' => ['type' => 'array', 'maxItems' => 1, 'items' => ['type' => 'string']],
                'Bag' => ['type' => 'object', 'properties' => ['shades' => ['$ref' => '#/components/schemas/Shades']]],
                'Halo' => ['$ref' => '#/components/schemas/Circle'],
                'Disc' => ['$ref' => 'third.json#/components/schemas/Plate'],
            ]],
        ];
    }

    public static function modeDivergenceCases(): iterable
    {
        $optional = static function (array $schema): array {
            $spec = self::probeSpec($schema);
            $spec['components']['schemas']['Probe']['required'] = [];

            return $spec;
        };
        $withShade = static function (array $schema): array {
            $spec = self::probeSpec($schema);
            $spec['components']['schemas']['Shade'] = ['type' => 'string', 'enum' => ['red', 'blue']];

            return $spec;
        };
        $cases = [
            'untyped accepts null' => [self::probeSpec(['not' => ['const' => 5]]), '{"f":null}', '{"f":5}'],
            'union refuses null' => [self::probeSpec(['oneOf' => [['type' => 'string'], ['type' => 'integer']]]), '{"f":"a"}', '{"f":null}'],
            'anyOf union refuses null' => [self::probeSpec(['anyOf' => [['type' => 'string'], ['type' => 'integer']]]), '{"f":1}', '{"f":null}'],
            'optional nullable enum member' => [$optional(['type' => ['string', 'null'], 'enum' => ['red', 'blue', null]]), '{}', '{"f":"green"}'],
            'optional nullable enum null' => [$optional(['type' => ['string', 'null'], 'enum' => ['red', 'blue', null]]), '{"f":null}', '{"f":"green"}'],
            'nullable array enum items' => [self::probeSpec(['type' => ['array', 'null'], 'items' => ['type' => 'string', 'enum' => ['a', 'b']]]), '{"f":["a"]}', '{"f":["z"]}'],
            'item object maxProperties' => [self::probeSpec(['type' => 'array', 'items' => ['type' => 'object', 'maxProperties' => 1]]), '{"f":[{"a":1}]}', '{"f":[{"a":1,"b":2}]}'],
            'item object minProperties' => [self::probeSpec(['type' => 'array', 'items' => ['type' => 'object', 'minProperties' => 2]]), '{"f":[{"a":1,"b":2}]}', '{"f":[{"a":1}]}'],
            'enum items' => [self::probeSpec(['type' => 'array', 'items' => ['type' => 'string', 'enum' => ['a', 'b']]]), '{"f":["a"]}', '{"f":["z"]}'],
            'enum ref items' => [$withShade(['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Shade']]), '{"f":["red"]}', '{"f":["green"]}'],
            'enum map values' => [self::probeSpec(['type' => 'object', 'additionalProperties' => ['type' => 'string', 'enum' => ['a', 'b']]]), '{"f":{"k":"a"}}', '{"f":{"k":"z"}}'],
            'allOf enum and const' => [self::probeSpec(['allOf' => [['type' => 'string', 'enum' => ['a', 'b']], ['const' => 'a']]]), '{"f":"a"}', '{"f":"b"}'],
        ];
        foreach ($cases as $key => [$spec, $valid, $invalid]) {
            foreach (GenerationMode::cases() as $mode) {
                yield $key . '/' . $mode->value => [$mode, $key, $spec, $valid, $invalid];
            }
        }
    }

    public static function objectShapeCases(): iterable
    {
        $map = ['type' => 'object', 'additionalProperties' => ['type' => 'integer']];
        $withComponents = static function (array $schema): array {
            $spec = self::probeSpec($schema);
            $spec['components']['schemas']['Tally'] = ['type' => 'object', 'additionalProperties' => ['type' => 'integer']];
            $spec['components']['schemas']['Loose'] = ['type' => 'object'];
            $spec['components']['schemas']['Swatch'] = ['type' => 'object', 'properties' => ['colour' => ['type' => 'string']]];

            return $spec;
        };
        $swatchAnd = static fn(array $required): array => [
            '$ref' => '#/components/schemas/Swatch',
            'properties' => ['size' => ['type' => 'integer']],
        ] + ($required === [] ? [] : ['required' => $required]);
        $cases = [
            'inline map or null' => [self::probeSpec(['anyOf' => [$map, ['type' => 'null']]]), '{"f":{"a":1}}', '{"f":"x"}'],
            'map ref or null' => [$withComponents(['oneOf' => [['$ref' => '#/components/schemas/Tally'], ['type' => 'null']]]), '{"f":{"a":1}}', '{"f":{"a":"x"}}'],
            'map ref or null given null' => [$withComponents(['oneOf' => [['$ref' => '#/components/schemas/Tally'], ['type' => 'null']]]), '{"f":null}', '{"f":"x"}'],
            'free object or string' => [self::probeSpec(['anyOf' => [['type' => 'object'], ['type' => 'string']]]), '{"f":{"x":1}}', '{"f":true}'],
            'free object or string given a string' => [self::probeSpec(['anyOf' => [['type' => 'object'], ['type' => 'string']]]), '{"f":"s"}', '{"f":1}'],
            'free object or integer' => [self::probeSpec(['oneOf' => [['type' => 'object'], ['type' => 'integer']]]), '{"f":{"x":1}}', '{"f":"s"}'],
            'free object or null' => [self::probeSpec(['anyOf' => [['type' => 'object'], ['type' => 'null']]]), '{"f":{"k":1}}', '{"f":1}'],
            'free object or null given {}' => [self::probeSpec(['anyOf' => [['type' => 'object'], ['type' => 'null']]]), '{"f":{}}', '{"f":"s"}'],
            'free object ref or null' => [$withComponents(['anyOf' => [['$ref' => '#/components/schemas/Loose'], ['type' => 'null']]]), '{"f":{"k":1}}', '{"f":1}'],
            'list or object' => [self::probeSpec(['anyOf' => [['type' => 'array', 'items' => ['type' => 'string']], ['type' => 'object']]]), '{"f":{"x":1}}', '{"f":true}'],
            'list or object given a list' => [self::probeSpec(['anyOf' => [['type' => 'array', 'items' => ['type' => 'string']], ['type' => 'object']]]), '{"f":["a"]}', '{"f":1}'],
            'map or string' => [self::probeSpec(['anyOf' => [$map, ['type' => 'string']]]), '{"f":{"x":1}}', '{"f":1}'],
            'type object or null' => [self::probeSpec(['type' => ['object', 'null']]), '{"f":{"k":1}}', '{"f":1}'],
            'items of type object or null' => [self::probeSpec(['type' => 'array', 'items' => ['type' => ['object', 'null']]]), '{"f":[{"k":1},null]}', '{"f":[1]}'],
            'ref beside keys in items' => [$withComponents(['type' => 'array', 'items' => $swatchAnd([])]), '{"f":[{"size":2,"colour":"a"}]}', '{"f":[{"size":"x"}]}'],
            'ref beside required in items' => [$withComponents(['type' => 'array', 'items' => $swatchAnd(['size'])]), '{"f":[{"size":2}]}', '{"f":[{"colour":"a"}]}'],
            'ref beside keys in map values' => [$withComponents(['type' => 'object', 'additionalProperties' => $swatchAnd([])]), '{"f":{"k":{"size":2}}}', '{"f":{"k":{"size":"x"}}}'],
            'ref beside required in map values' => [$withComponents(['type' => 'object', 'additionalProperties' => $swatchAnd(['size'])]), '{"f":{"k":{"size":2}}}', '{"f":{"k":{}}}'],
            'ref beside required or null' => [$withComponents(['anyOf' => [$swatchAnd(['size']), ['type' => 'null']]]), '{"f":{"size":2}}', '{"f":{"colour":"a"}}'],
            'ref beside keys or null' => [$withComponents(['anyOf' => [$swatchAnd([]), ['type' => 'null']]]), '{"f":{"size":2}}', '{"f":{"size":"x"}}'],
        ];
        foreach ($cases as $key => [$spec, $valid, $invalid]) {
            foreach (GenerationMode::cases() as $mode) {
                yield $key . '/' . $mode->value => [$mode, $key, $spec, $valid, $invalid];
            }
        }
    }

    public static function modeSpecificShapeCases(): iterable
    {
        $optional = static function (array $schema): array {
            $spec = self::probeSpec($schema);
            $spec['components']['schemas']['Probe'] = ['type' => 'object', 'properties' => ['f' => $schema]];

            return $spec;
        };
        $withComponents = static function (array $schema, string $version = '3.1.0'): array {
            $spec = self::probeSpec($schema);
            $spec['openapi'] = $version;
            $spec['components']['schemas']['Pair'] = ['type' => 'array', 'items' => ['type' => 'integer'], 'maxItems' => 2];
            $spec['components']['schemas']['Tally'] = ['type' => 'object', 'additionalProperties' => ['type' => 'integer']];
            $spec['components']['schemas']['Swatch'] = ['type' => 'object', 'properties' => ['colour' => ['type' => 'string']]];
            $spec['components']['schemas']['Hue'] = ['type' => 'string'];

            return $spec;
        };
        $list = ['type' => 'array', 'items' => ['type' => 'integer'], 'minItems' => 2];
        $map = ['type' => 'object', 'additionalProperties' => ['type' => 'integer'], 'minProperties' => 1];
        $pairOrNull = ['anyOf' => [['$ref' => '#/components/schemas/Pair'], ['type' => 'null']]];
        $tallyOrNull = ['anyOf' => [['type' => 'object', 'additionalProperties' => ['type' => 'integer']], ['type' => 'null']]];
        $shape = static fn(array $keywords): array => ['type' => 'object', 'properties' => ['a' => ['type' => 'integer']]] + $keywords;
        $freeForm = static function (array $keywords): array {
            $spec = self::probeSpec([]);
            $spec['components']['schemas']['Probe'] = ['type' => 'object'] + $keywords;

            return $spec;
        };
        // Symfony and yii3 build the class from the payload and drop every undeclared key before a
        // rule runs: README.support-matrix lists it beside `additionalProperties: false`.
        // Runtime judges the body by its wire schema and the object built from it is not judged again,
        // so the write-back no longer counts the declared keys alone.
        $declaredOnly = [
            'symfony' => ['valid' => false, 'invalid' => false],
            'yii3' => ['valid' => false, 'invalid' => false],
        ];
        $undeclaredUnseen = ['symfony' => ['valid' => true, 'invalid' => true], 'yii3' => ['valid' => true, 'invalid' => true]];
        $cases = [
            'unsent list default within minItems' => [$optional($list + ['default' => [1, 2]]), '{}', '{"f":[1]}'],
            'list alias or null past maxItems' => [$withComponents($pairOrNull), '{"f":[1,2]}', '{"f":[1,2,3]}'],
            'list alias or null with a bad item' => [$withComponents($pairOrNull), '{"f":null}', '{"f":["x"]}'],
            'list alias or null or string' => [$withComponents(['anyOf' => [['$ref' => '#/components/schemas/Pair'], ['type' => 'null'], ['type' => 'string']]]), '{"f":"s"}', '{"f":[1,2,3]}'],
            'inline map or null with a bad value' => [self::probeSpec($tallyOrNull), '{"f":{"a":1}}', '{"f":{"a":"x"}}'],
            'map alias nullable through allOf (3.0)' => [$withComponents(['allOf' => [['$ref' => '#/components/schemas/Tally']], 'nullable' => true], '3.0.3'), '{"f":{"a":1}}', '{"f":{"a":"x"}}'],
            'map alias nullable through allOf given null (3.0)' => [$withComponents(['allOf' => [['$ref' => '#/components/schemas/Tally']], 'nullable' => true], '3.0.3'), '{"f":null}', '{"f":{"a":"x"}}'],
            'map alias through allOf' => [$withComponents(['allOf' => [['$ref' => '#/components/schemas/Tally']]]), '{"f":{"a":1}}', '{"f":{"a":"x"}}'],
            'string int32 past the integer range' => [self::probeSpec(['type' => 'string', 'format' => 'int32']), '{"f":"5000000000"}', '{"f":5}'],
            'string uint32 below zero' => [self::probeSpec(['type' => 'string', 'format' => 'uint32']), '{"f":"-1"}', '{"f":5}'],
            'integer int32 past the integer range' => [self::probeSpec(['type' => 'integer', 'format' => 'int32']), '{"f":5}', '{"f":5000000000}'],
            'object ref beside type object or null' => [$withComponents(['$ref' => '#/components/schemas/Swatch', 'type' => ['object', 'null']]), '{"f":{"colour":"a"}}', '{"f":null}'],
            'string ref beside type string or null' => [$withComponents(['$ref' => '#/components/schemas/Hue', 'type' => ['string', 'null']]), '{"f":"a"}', '{"f":null}'],
            'object ref or null' => [$withComponents(['anyOf' => [['$ref' => '#/components/schemas/Swatch'], ['type' => 'null']]]), '{"f":null}', '{"f":{"colour":5}}'],
            'integer with format date-time' => [self::probeSpec(['type' => 'integer', 'format' => 'date-time']), '{"f":1700000000}', '{"f":"x"}'],
            'integer with format uuid' => [self::probeSpec(['type' => 'integer', 'format' => 'uuid']), '{"f":5}', '{"f":"x"}'],
            'integer with format email' => [self::probeSpec(['type' => 'integer', 'format' => 'email']), '{"f":5}', '{"f":"x"}'],
            'string with format email' => [self::probeSpec(['type' => 'string', 'format' => 'email']), '{"f":"a@example.com"}', '{"f":"x"}'],
            'class minProperties counts undeclared keys' => [self::probeSpec($shape(['minProperties' => 2])), '{"f":{"a":1,"z":2}}', '{"f":{"a":1}}', $declaredOnly],
            'class maxProperties counts undeclared keys' => [self::probeSpec($shape(['maxProperties' => 1])), '{"f":{"a":1}}', '{"f":{"a":1,"z":2}}', $undeclaredUnseen],
            'class propertyNames sees undeclared keys' => [self::probeSpec($shape(['propertyNames' => ['maxLength' => 1]])), '{"f":{"a":1,"z":2}}', '{"f":{"a":1,"zz":2}}', $undeclaredUnseen],
            'class patternProperties sees undeclared keys' => [self::probeSpec($shape(['patternProperties' => ['^x' => ['type' => 'integer']]])), '{"f":{"a":1,"x1":2}}', '{"f":{"a":1,"x1":"s"}}', $undeclaredUnseen],
            'class minProperties met by declared keys' => [self::probeSpec($shape(['minProperties' => 1])), '{"f":{"a":1}}', '{"f":{}}'],
            // A class of no property, built from the body itself: runtime read such a class as one of
            // parameters and judged `{}` (5.3.15: `{"z":1}` refused by `minProperties: 1`, every bound
            // and name check passed) — `FreeFormClassBodyTest`. Symfony and yii3 build the class first and
            // see no key at all: the declared-keys row of README.support-matrix.md.
            'free-form class minProperties' => [$freeForm(['minProperties' => 1]), '{"z":1}', '{}', $declaredOnly],
            'free-form class maxProperties' => [$freeForm(['maxProperties' => 1]), '{"z":1}', '{"y":1,"z":2}', $undeclaredUnseen],
            'free-form class propertyNames' => [$freeForm(['propertyNames' => ['maxLength' => 1]]), '{"z":1}', '{"zz":1}', $undeclaredUnseen],
            // The keys a class's own `dependentSchemas` names are kept for its check in symfony and yii3 (5.4.0).
            'free-form class dependentSchemas' => [$freeForm(['dependentSchemas' => ['z' => ['required' => ['y']]]]), '{"z":1,"y":2}', '{"z":1}'],
            'free-form class const' => [$freeForm(['const' => ['z' => 1]]), '{"z":1}', '{"z":2}', $declaredOnly],
            // Symfony's `BackedEnumNormalizer` hands "1" to `Level::from()`, which takes it:
            // README.support-matrix lists it beside the numeric string for `type: integer`. laravel-data
            // did too until 3.0; its raw-body check refuses the string in a JSON body now.
            'integer enum given a numeric string' => [
                self::probeSpec(['type' => 'integer', 'enum' => [1, 2]]),
                '{"f":2}',
                '{"f":"1"}',
                ['symfony' => ['valid' => true, 'invalid' => true]],
            ],
        ];
        foreach ($cases as $key => $case) {
            [$spec, $valid, $invalid] = $case;
            $diverges = $case[3] ?? [];
            foreach (GenerationMode::cases() as $mode) {
                yield $key . '/' . $mode->value => [$mode, $key, $spec, $valid, $invalid, $diverges[$mode->value] ?? ['valid' => true, 'invalid' => false]];
            }
        }
    }

    public static function runtimeRoundTrips(): iterable
    {
        $withSwatch = static function (array $schema): array {
            $spec = self::probeSpec($schema);
            $spec['components']['schemas']['Swatch'] = ['type' => 'object', 'properties' => ['colour' => ['type' => 'string']]];

            return $spec;
        };
        $swatchAndSize = ['$ref' => '#/components/schemas/Swatch', 'properties' => ['size' => ['type' => 'integer']]];
        $objectOrNull = self::probeSpec(['anyOf' => [['type' => 'object'], ['type' => 'null']]]);
        $objectOrString = self::probeSpec(['anyOf' => [['type' => 'object'], ['type' => 'string']]]);
        $mapOrNull = self::probeSpec(['anyOf' => [['type' => 'object', 'additionalProperties' => ['type' => 'integer']], ['type' => 'null']]]);

        yield 'ref beside keys in items' => [$withSwatch(['type' => 'array', 'items' => $swatchAndSize]), 'items', '{"f":[{"colour":"a","size":2}]}'];
        yield 'ref beside keys in map values' => [$withSwatch(['type' => 'object', 'additionalProperties' => $swatchAndSize]), 'map', '{"f":{"k":{"colour":"a","size":2}}}'];
        yield 'type object or null' => [self::probeSpec(['type' => ['object', 'null']]), 'nullable', '{"f":{"k":1}}'];
        yield 'type object or null given null' => [self::probeSpec(['type' => ['object', 'null']]), 'nullable', '{"f":null}'];
        yield 'items of type object or null' => [self::probeSpec(['type' => 'array', 'items' => ['type' => ['object', 'null']]]), 'nullable-items', '{"f":[{"k":1},null]}'];
        yield 'object or null' => [$objectOrNull, 'object-or-null', '{"f":{"k":1}}'];
        yield 'object or null given {}' => [$objectOrNull, 'object-or-null', '{"f":{}}'];
        yield 'object or null given a digit key' => [$objectOrNull, 'object-or-null', '{"f":{"0":1}}'];
        yield 'object or string given {}' => [$objectOrString, 'object-or-string', '{"f":{}}'];
        yield 'object or string given a string' => [$objectOrString, 'object-or-string', '{"f":"s"}'];
        yield 'map or null given {}' => [$mapOrNull, 'map-or-null', '{"f":{}}'];
        yield 'map or null' => [$mapOrNull, 'map-or-null', '{"f":{"a":1}}'];
    }

    public static function unionMapValues(): iterable
    {
        $map = ['type' => 'object', 'additionalProperties' => ['type' => 'integer']];

        yield 'map or null' => [self::probeSpec(['anyOf' => [$map, ['type' => 'null']]]), 'or-null', '{"f":{"a":1}}', '{"f":{"a":"x"}}'];
        yield 'map or string' => [self::probeSpec(['anyOf' => [$map, ['type' => 'string']]]), 'or-string', '{"f":{"a":1}}', '{"f":{"a":"x"}}'];
        yield 'object or string given a list' => [self::probeSpec(['anyOf' => [['type' => 'object'], ['type' => 'string']]]), 'object-or-string', '{"f":{"a":1}}', '{"f":[1]}'];
        yield 'object or null given a list' => [self::probeSpec(['anyOf' => [['type' => 'object'], ['type' => 'null']]]), 'object-or-null', '{"f":{"a":1}}', '{"f":[]}'];
    }

    public static function arraysWhereObjectsBelong(): iterable
    {
        $extras = static function (array $extra): array {
            $spec = self::probeSpec(['type' => 'string']);
            $spec['components']['schemas']['Probe']['additionalProperties'] = $extra;

            return $spec;
        };
        $objectExtras = $extras(['type' => 'object']);
        $listOfObjectsExtras = $extras(['type' => 'array', 'items' => ['type' => 'object']]);
        $listOfLists = self::probeSpec(['type' => 'array', 'items' => ['type' => 'array', 'items' => ['type' => 'object']]]);

        yield 'extra object given a list' => [$objectExtras, 'extra', '{"f":"a","e":[1,2]}', false];
        yield 'extra object given []' => [$objectExtras, 'extra', '{"f":"a","e":[]}', false];
        yield 'extra object given an object' => [$objectExtras, 'extra', '{"f":"a","e":{"k":1}}', true];
        yield 'extra object given {}' => [$objectExtras, 'extra', '{"f":"a","e":{}}', true];
        yield 'extra list of objects given [[1]]' => [$listOfObjectsExtras, 'extra-list', '{"f":"a","e":[[1]]}', false];
        yield 'extra list of objects given [[]]' => [$listOfObjectsExtras, 'extra-list', '{"f":"a","e":[[]]}', false];
        yield 'extra list of objects given [{}]' => [$listOfObjectsExtras, 'extra-list', '{"f":"a","e":[{}]}', true];
        yield 'list of lists given [[[1]]]' => [$listOfLists, 'nested', '{"f":[[[1,2]]]}', false];
        yield 'list of lists given [[[]]]' => [$listOfLists, 'nested', '{"f":[[[]]]}', false];
        yield 'list of lists given [[{}]]' => [$listOfLists, 'nested', '{"f":[[{"a":1}]]}', true];
        yield 'list of lists given [[]]' => [$listOfLists, 'nested', '{"f":[[]]}', true];
    }

    public static function nullableEnumSpellings(): iterable
    {
        $cases = [
            '3.0 inline enum' => ['3.0.3', ['nullable' => true, 'type' => 'string', 'enum' => ['a', 'b']], true],
            '3.0 ref enum' => ['3.0.3', ['$ref' => '#/components/schemas/EnumView'], true],
            '3.0 inline const' => ['3.0.3', ['nullable' => true, 'type' => 'string', 'const' => 'a'], true],
            '3.1 type list enum' => ['3.1.0', ['type' => ['string', 'null'], 'enum' => ['a', 'b']], false],
            '3.1 type list enum with null' => ['3.1.0', ['type' => ['string', 'null'], 'enum' => ['a', 'b', null]], true],
        ];
        foreach ($cases as $key => [$version, $property, $nullAccepted]) {
            foreach (GenerationMode::cases() as $mode) {
                yield $key . '/' . $mode->value => [$mode, $key, $version, $property, $nullAccepted];
            }
        }
    }

    public static function additionalKeyCases(): iterable
    {
        $cases = [
            'inline' => ['type' => 'object', 'properties' => ['a' => ['type' => 'integer']], 'additionalProperties' => ['type' => 'string', 'maxLength' => 3]],
            'component' => ['$ref' => '#/components/schemas/Bag'],
        ];
        foreach (GenerationMode::cases() as $mode) {
            foreach ($cases as $key => $property) {
                yield $mode->value . ' ' . $key => [$mode, $key, $property];
            }
        }
    }

    public static function componentSubschemaCases(): iterable
    {
        $pet = ['type' => 'object', 'properties' => ['code' => ['type' => 'string', 'minLength' => 2]]];
        $inner = ['type' => 'object', 'properties' => ['z' => ['type' => 'string', 'minLength' => 2]]];
        $cases = [
            'property-of-a-component' => [
                ['$ref' => '#/components/schemas/Pet/properties/code'],
                ['Pet' => $pet],
                '{"f":"ab"}',
                '{"f":"a"}',
                ['valid' => true, 'invalid' => false],
            ],
            'defs-of-a-component' => [
                ['$ref' => '#/components/schemas/Holder/$defs/level'],
                ['Holder' => ['type' => 'object', '$defs' => ['level' => ['type' => 'integer', 'minimum' => 1]]]],
                '{"f":2}',
                '{"f":0}',
                ['valid' => true, 'invalid' => false],
            ],
            'boolean-false-component' => [
                ['$ref' => '#/components/schemas/Nothing'],
                ['Nothing' => false],
                '{"f":1}',
                '{"f":{}}',
                ['valid' => false, 'invalid' => false],
            ],
            'boolean-true-component' => [
                ['$ref' => '#/components/schemas/Anything'],
                ['Anything' => true],
                '{"f":[1,"a",null]}',
                '{"f":"text"}',
                ['valid' => true, 'invalid' => true],
            ],
            // The name the path spells, `WidgetPropertiesInner`, is a class the document already has
            // under another spelling: the pointer takes the next free name instead of stopping.
            'name-taken-under-another-spelling' => [
                ['$ref' => '#/components/schemas/Widget/properties/inner'],
                [
                    'widgetPropertiesInner' => ['type' => 'object', 'properties' => ['q' => ['type' => 'integer']]],
                    'Widget' => ['type' => 'object', 'properties' => ['inner' => $inner]],
                ],
                '{"f":{"z":"ab"}}',
                '{"f":{"z":"a"}}',
                ['valid' => true, 'invalid' => false],
            ],
            'name-taken-in-the-same-spelling' => [
                ['$ref' => '#/components/schemas/Widget/properties/inner'],
                [
                    'WidgetPropertiesInner' => ['type' => 'object', 'properties' => ['q' => ['type' => 'integer']]],
                    'Widget' => ['type' => 'object', 'properties' => ['inner' => $inner]],
                ],
                '{"f":{"z":"ab"}}',
                '{"f":{"z":"a"}}',
                ['valid' => true, 'invalid' => false],
            ],
            // Twenty-five levels down a chain: the name the path spells is past what a file system
            // accepts as a file name, so it is shortened.
            'deep-pointer' => [
                ['$ref' => '#/components/schemas/Deep/' . implode('/', array_fill(0, 25, 'properties/a'))],
                ['Deep' => self::propertyChain(28)],
                '{"f":{"a":{"a":{"a":"ab"}}}}',
                '{"f":{"a":{"a":{"a":"a"}}}}',
                ['valid' => true, 'invalid' => false],
            ],
        ];
        foreach (GenerationMode::cases() as $mode) {
            foreach ($cases as $key => [$property, $extra, $first, $second, $expected]) {
                yield $mode->value . ' ' . $key => [$mode, $key, $property, $extra, $first, $second, $expected];
            }
        }
    }

    /**
     * An object whose `a` holds an object whose `a` … `$levels` deep, ending in a string of at least
     * two characters.
     *
     * @return array<string, mixed>
     */
    private static function propertyChain(int $levels): array
    {
        $schema = ['type' => 'string', 'minLength' => 2];
        for ($level = 0; $level < $levels; $level++) {
            $schema = ['type' => 'object', 'properties' => ['a' => $schema]];
        }

        return $schema;
    }

    public static function nullableScalarAliasCases(): iterable
    {
        $cases = [
            'component' => ['$ref' => '#/components/schemas/CodeOrNull'],
            'inline-anyof' => ['anyOf' => [['type' => 'null'], ['$ref' => '#/components/schemas/Code']]],
            'inline-oneof' => ['oneOf' => [['$ref' => '#/components/schemas/Code'], ['type' => 'null']]],
        ];
        foreach (GenerationMode::cases() as $mode) {
            foreach ($cases as $key => $property) {
                yield $mode->value . ' ' . $key => [$mode, $key, $property];
            }
        }
    }

    public static function scalarAliasPositionCases(): iterable
    {
        $code = ['$ref' => '#/components/schemas/Code'];
        $count = ['$ref' => '#/components/schemas/Count'];
        $cases = [
            'anyof-two-aliases' => [
                ['anyOf' => [$code, $count]],
                [['{"f":"ab"}', '{"f":"a"}'], ['{"f":3}', '{"f":-1}'], ['{"f":3}', '{"f":true}'], ['{"f":"ab"}', '{"f":1.5}']],
            ],
            'anyof-alias-null-scalar' => [
                ['anyOf' => [$code, ['type' => 'null'], ['type' => 'integer']]],
                [['{"f":"ab"}', '{"f":"a"}'], ['{"f":null}', '{"f":1.5}'], ['{"f":-4}', '{"f":true}']],
            ],
            'oneof-alias-inline-scalar' => [
                ['oneOf' => [$count, ['type' => 'string']]],
                [['{"f":3}', '{"f":-1}'], ['{"f":"x"}', '{"f":true}']],
            ],
            'union-component' => [
                ['$ref' => '#/components/schemas/CodeOrCount'],
                [['{"f":"ab"}', '{"f":"a"}'], ['{"f":3}', '{"f":-1}']],
            ],
            'list-of-union-component' => [
                ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/CodeOrCount']],
                [['{"f":["ab",3]}', '{"f":["a"]}'], ['{"f":[]}', '{"f":[-1]}']],
            ],
            'map-of-union-component' => [
                ['type' => 'object', 'additionalProperties' => ['$ref' => '#/components/schemas/CodeOrCount']],
                [['{"f":{"k":"ab","j":3}}', '{"f":{"k":-1}}']],
            ],
            'allof-alias-and-bound' => [
                ['allOf' => [$count, ['maximum' => 10]]],
                [['{"f":5}', '{"f":true}'], ['{"f":5}', '{"f":"5"}'], ['{"f":0}', '{"f":11}'], ['{"f":10}', '{"f":-1}']],
            ],
            'map-of-string-alias' => [
                ['type' => 'object', 'additionalProperties' => $code],
                [['{"f":{"k":"ab"}}', '{"f":{"k":"abcd"}}'], ['{"f":{}}', '{"f":{"k":5}}']],
            ],
            'map-of-integer-alias' => [
                ['type' => 'object', 'additionalProperties' => $count],
                [['{"f":{"k":1,"j":0}}', '{"f":{"k":-1}}'], ['{"f":{}}', '{"f":{"k":"1"}}']],
            ],
            'map-with-key-constraint' => [
                ['type' => 'object', 'propertyNames' => ['maxLength' => 3], 'additionalProperties' => $code],
                [['{"f":{"k":"ab"}}', '{"f":{"k":"abcd"}}'], ['{"f":{"k":"ab"}}', '{"f":{"long":"ab"}}']],
            ],
            'map-of-true' => [
                ['type' => 'object', 'additionalProperties' => ['$ref' => '#/components/schemas/Any']],
                [['{"f":{"x":{},"y":[],"z":1}}', '{"f":5}']],
            ],
            'map-of-false' => [
                ['type' => 'object', 'additionalProperties' => ['$ref' => '#/components/schemas/Never']],
                [['{"f":{}}', '{"f":{"x":1}}']],
            ],
            // Neighbours that already worked and must keep working.
            'list-of-alias' => [
                ['type' => 'array', 'items' => $count],
                [['{"f":[0,4]}', '{"f":[-1]}']],
            ],
            'alias-or-null' => [
                ['anyOf' => [$code, ['type' => 'null']]],
                [['{"f":"ab"}', '{"f":"a"}'], ['{"f":null}', '{"f":5}']],
            ],
        ];
        foreach (GenerationMode::cases() as $mode) {
            foreach ($cases as $key => [$property, $pairs]) {
                yield $mode->value . ' ' . $key => [$mode, $key, $property, $pairs];
            }
        }
    }

    public static function integralFloatCases(): iterable
    {
        $cases = [
            'integer' => ['type' => 'integer'],
            'typed-enum' => ['type' => 'integer', 'enum' => [1, 2, 3]],
            'untyped-enum' => ['enum' => [1, 2, 3]],
            'enum-component' => ['$ref' => '#/components/schemas/Level'],
        ];
        foreach (GenerationMode::cases() as $mode) {
            foreach ($cases as $key => $property) {
                yield $mode->value . ' ' . $key => [$mode, $key, $property];
            }
        }
    }

    public static function nullForAnObjectCases(): iterable
    {
        $inline = ['type' => 'object', 'properties' => ['a' => ['type' => 'integer']]];
        $reference = ['$ref' => '#/components/schemas/Inner'];
        $cases = [];
        foreach (['30' => '3.0.3', '31' => '3.1.0'] as $short => $version) {
            foreach (['optional' => false, 'required' => true] as $presence => $required) {
                $cases['inline-' . $presence . '-' . $short] = [$version, $inline, $required, false];
                $cases['ref-' . $presence . '-' . $short] = [$version, $reference, $required, false];
            }
        }
        // The neighbours: the same object where null IS admitted.
        $cases['inline-nullable-30'] = ['3.0.3', $inline + ['nullable' => true], false, true];
        $cases['ref-nullable-allof-30'] = ['3.0.3', ['nullable' => true, 'allOf' => [$reference]], false, true];
        $cases['inline-type-null-31'] = ['3.1.0', ['type' => ['object', 'null'], 'properties' => ['a' => ['type' => 'integer']]], true, true];
        $cases['ref-oneof-null-31'] = ['3.1.0', ['oneOf' => [$reference, ['type' => 'null']]], true, true];

        foreach (GenerationMode::cases() as $mode) {
            foreach ($cases as $key => [$version, $property, $required, $nullAccepted]) {
                yield $mode->value . ' ' . $key => [$mode, $key, $version, $property, $required, $nullAccepted];
            }
        }
    }

    /**
     * @return iterable<string, array{0: string, 1: array<string, mixed>, 2: array<string, mixed>, 3: string, 4: string}>
     */
    public static function schemaResourceReferenceCases(): iterable
    {
        // Neighbours: the pointers that always resolved, through the same code now.
        yield 'pointer to a component' => [
            'ref-pointer-component',
            ['$ref' => '#/components/schemas/Shade'],
            ['Shade' => ['type' => 'string', 'maxLength' => 3]],
            '{"f":"red"}',
            '{"f":"crimson"}',
        ];
        yield 'pointer to an object component' => [
            'ref-pointer-object',
            ['$ref' => '#/components/schemas/Gadget'],
            ['Gadget' => [
                'type' => 'object',
                'required' => ['size'],
                'properties' => ['size' => ['type' => 'integer', 'maximum' => 9]],
            ]],
            '{"f":{"size":4}}',
            '{"f":{"size":40}}',
        ];

        yield 'an $anchor in a local $defs' => [
            'ref-anchor-defs',
            ['$ref' => '#count', '$defs' => ['count' => ['$anchor' => 'count', 'type' => 'integer']]],
            [],
            '{"f":3}',
            '{"f":"three"}',
        ];
        yield 'an $anchor on a component' => [
            'ref-anchor-component',
            ['$ref' => '#shade'],
            ['Shade' => ['$anchor' => 'shade', 'type' => 'string', 'maxLength' => 3]],
            '{"f":"red"}',
            '{"f":"crimson"}',
        ];
        yield 'an $anchor inside an object component' => [
            'ref-anchor-object',
            ['$ref' => '#widget'],
            ['Widget' => [
                '$anchor' => 'widget',
                'type' => 'object',
                'required' => ['size'],
                'properties' => ['size' => ['type' => 'integer', 'maximum' => 9]],
            ]],
            '{"f":{"size":4}}',
            '{"f":{"size":40}}',
        ];
        yield 'a relative $id resolved against the embedding resource' => [
            'ref-relative-id',
            [
                '$id' => 'https://example.com/shapes/root',
                '$ref' => 'circle',
                '$defs' => ['circle' => ['$id' => 'circle', 'type' => 'integer', 'minimum' => 5]],
            ],
            [],
            '{"f":7}',
            '{"f":2}',
        ];
        yield 'a pointer into an embedded resource' => [
            'ref-pointer-in-resource',
            [
                '$id' => 'https://example.com/shapes/root',
                '$ref' => 'palette#/$defs/hue',
                '$defs' => ['palette' => ['$id' => 'palette', '$defs' => ['hue' => ['type' => 'string', 'minLength' => 2]]]],
            ],
            [],
            '{"f":"teal"}',
            '{"f":"t"}',
        ];
        yield 'an absolute $id on a component' => [
            'ref-absolute-id',
            ['$ref' => 'https://example.com/shapes/square'],
            ['Square' => ['$id' => 'https://example.com/shapes/square', 'type' => 'number', 'maximum' => 4]],
            '{"f":3}',
            '{"f":5}',
        ];
        yield 'a URN $id and a pointer through it' => [
            'ref-urn-pointer',
            [
                '$id' => 'urn:uuid:5b3f7a1e-0000-4000-8000-00000000c0de',
                'type' => 'object',
                'properties' => ['alpha' => ['$ref' => 'urn:uuid:5b3f7a1e-0000-4000-8000-00000000c0de#/$defs/beta']],
                '$defs' => ['beta' => ['type' => 'string']],
            ],
            [],
            '{"f":{"alpha":"x"}}',
            '{"f":{"alpha":1}}',
        ];
        yield 'a URN $id and an $anchor through it' => [
            'ref-urn-anchor',
            [
                '$id' => 'urn:example:animals',
                'type' => 'object',
                'properties' => ['cat' => ['$ref' => 'urn:example:animals#whiskers']],
                '$defs' => ['whiskers' => ['$anchor' => 'whiskers', 'type' => 'integer']],
            ],
            [],
            '{"f":{"cat":12}}',
            '{"f":{"cat":"twelve"}}',
        ];
        yield 'a recursive pair of resources' => [
            'ref-recursive-resources',
            ['$ref' => 'https://example.com/tree'],
            ['Tree' => [
                '$id' => 'https://example.com/tree',
                'type' => 'object',
                'required' => ['nodes'],
                'properties' => ['nodes' => ['type' => 'array', 'items' => ['$ref' => 'node']]],
                '$defs' => ['node' => [
                    '$id' => 'https://example.com/node',
                    'type' => 'object',
                    'required' => ['value'],
                    'properties' => ['value' => ['type' => 'number'], 'subtree' => ['$ref' => 'tree']],
                ]],
            ]],
            '{"f":{"nodes":[{"value":1,"subtree":{"nodes":[{"value":2}]}}]}}',
            '{"f":{"nodes":[{"value":1,"subtree":{"nodes":[{"value":"two"}]}}]}}',
        ];
        yield 'a $dynamicRef bound by the outer resource (generic list)' => [
            'dynamic-ref-generic-list',
            [
                '$id' => 'https://example.com/colors',
                '$ref' => 'list',
                '$defs' => [
                    'color' => ['$dynamicAnchor' => 'item', 'type' => 'string'],
                    'list' => [
                        '$id' => 'list',
                        'type' => 'array',
                        'items' => ['$dynamicRef' => '#item'],
                        '$defs' => ['default' => ['$dynamicAnchor' => 'item']],
                    ],
                ],
            ],
            [],
            '{"f":["red","blue"]}',
            '{"f":["red",7]}',
        ];
        yield 'a $dynamicRef with no outer anchor stays on its own' => [
            'dynamic-ref-own-anchor',
            [
                '$id' => 'https://example.com/sizes',
                'type' => 'array',
                'items' => ['$dynamicRef' => '#size'],
                '$defs' => ['size' => ['$dynamicAnchor' => 'size', 'type' => 'integer']],
            ],
            [],
            '{"f":[1,2]}',
            '{"f":["big"]}',
        ];
    }

    /**
     * @return iterable<string, array{0: string, 1: array<string, mixed>, 2: array<string, mixed>, 3: string, 4: string, 5: bool, 6: bool}>
     */
    public static function unevaluatedAnnotationCases(): iterable
    {
        $colour = ['type' => 'string'];

        // Properties evaluated in place.
        yield 'properties beside an allOf branch' => [
            'uneval-allof-properties',
            ['type' => 'object', 'properties' => ['alpha' => $colour], 'allOf' => [['properties' => ['beta' => $colour]]], 'unevaluatedProperties' => false],
            [],
            '{"f":{"alpha":"red","beta":"blue"}}',
            '{"f":{"alpha":"red","beta":"blue","gamma":"green"}}',
            false,
            true,
        ];
        yield 'patternProperties in an allOf branch' => [
            'uneval-allof-pattern',
            ['type' => 'object', 'properties' => ['alpha' => $colour], 'allOf' => [['patternProperties' => ['^beta' => $colour]]], 'unevaluatedProperties' => false],
            [],
            '{"f":{"alpha":"red","betaOne":"blue"}}',
            '{"f":{"alpha":"red","betaOne":"blue","gamma":"green"}}',
            false,
            true,
        ];
        yield 'additionalProperties true beside it' => [
            'uneval-additional-true',
            ['type' => 'object', 'properties' => ['alpha' => $colour], 'additionalProperties' => true, 'unevaluatedProperties' => false],
            [],
            '{"f":{"alpha":"red","beta":"blue"}}',
            '{"f":{"alpha":1}}',
            false,
            false,
        ];
        yield 'additionalProperties true in an allOf branch' => [
            'uneval-allof-additional',
            ['type' => 'object', 'properties' => ['alpha' => $colour], 'allOf' => [['additionalProperties' => true]], 'unevaluatedProperties' => false],
            [],
            '{"f":{"alpha":"red","beta":"blue"}}',
            '{"f":{"alpha":1}}',
            false,
            false,
        ];
        yield 'unevaluatedProperties true in an allOf branch' => [
            'uneval-allof-inner-true',
            ['type' => 'object', 'properties' => ['alpha' => $colour], 'allOf' => [['unevaluatedProperties' => true]], 'unevaluatedProperties' => false],
            [],
            '{"f":{"alpha":"red","beta":"blue"}}',
            '{"f":{"alpha":1}}',
            false,
            false,
        ];
        yield 'the matching anyOf branch only' => [
            'uneval-anyof',
            [
                'type' => 'object',
                'properties' => ['alpha' => $colour],
                'anyOf' => [
                    ['properties' => ['beta' => ['const' => 'blue']], 'required' => ['beta']],
                    ['properties' => ['gamma' => ['const' => 'green']], 'required' => ['gamma']],
                ],
                'unevaluatedProperties' => false,
            ],
            [],
            '{"f":{"alpha":"red","beta":"blue"}}',
            '{"f":{"alpha":"red","beta":"blue","gamma":"grey"}}',
            false,
            false,
        ];
        yield 'the target of a $ref beside it' => [
            'uneval-ref',
            ['$ref' => '#/components/schemas/Swatch', 'properties' => ['alpha' => $colour], 'unevaluatedProperties' => false],
            ['Swatch' => ['type' => 'object', 'properties' => ['beta' => $colour]]],
            '{"f":{"alpha":"red","beta":"blue"}}',
            '{"f":{"alpha":"red","beta":"blue","gamma":"green"}}',
            false,
            true,
        ];

        // Items evaluated in place.
        yield 'items beside it' => [
            'uneval-items',
            ['type' => 'array', 'items' => $colour, 'unevaluatedItems' => false],
            [],
            '{"f":["red","blue"]}',
            '{"f":["red",1]}',
            false,
            false,
        ];
        yield 'prefixItems in an allOf branch' => [
            'uneval-allof-prefix',
            ['type' => 'array', 'prefixItems' => [$colour], 'allOf' => [['prefixItems' => [true, ['type' => 'number']]]], 'unevaluatedItems' => false],
            [],
            '{"f":["red",1]}',
            '{"f":["red",1,true]}',
            false,
            false,
        ];
        yield 'contains in allOf branches' => [
            'uneval-allof-contains',
            ['type' => 'array', 'allOf' => [['contains' => ['multipleOf' => 2]], ['contains' => ['multipleOf' => 3]]], 'unevaluatedItems' => ['multipleOf' => 5]],
            [],
            '{"f":[2,3,4,5,6]}',
            '{"f":[2,3,4,7,8]}',
            false,
            false,
        ];
        yield 'prefixItems of the matching anyOf branch' => [
            'uneval-anyof-prefix',
            [
                'type' => 'array',
                'prefixItems' => [['const' => 'red']],
                'anyOf' => [['prefixItems' => [true, ['const' => 'blue']]], ['prefixItems' => [true, true, ['const' => 'green']]]],
                'unevaluatedItems' => false,
            ],
            [],
            '{"f":["red","blue"]}',
            '{"f":["red","blue","grey"]}',
            false,
            false,
        ];
        yield 'prefixItems of a $ref target' => [
            'uneval-ref-prefix',
            ['$ref' => '#/components/schemas/Pair', 'prefixItems' => [$colour], 'unevaluatedItems' => false],
            ['Pair' => ['type' => 'array', 'prefixItems' => [true, $colour]]],
            '{"f":["red","blue"]}',
            '{"f":["red","blue","green"]}',
            false,
            false,
        ];

        // The same at the top of the body, where runtime and laravel read the raw request.
        yield 'root: properties beside an allOf branch' => [
            'uneval-root-allof-properties',
            ['type' => 'object', 'properties' => ['alpha' => $colour], 'allOf' => [['properties' => ['beta' => $colour]]], 'unevaluatedProperties' => false],
            [],
            '{"alpha":"red","beta":"blue"}',
            '{"alpha":"red","beta":"blue","gamma":"green"}',
            true,
            true,
        ];
        yield 'root: additionalProperties true in an allOf branch' => [
            'uneval-root-allof-additional',
            ['type' => 'object', 'properties' => ['alpha' => $colour], 'allOf' => [['additionalProperties' => true]], 'unevaluatedProperties' => false],
            [],
            '{"alpha":"red","beta":"blue"}',
            '{"alpha":1}',
            true,
            false,
        ];
        yield 'root: unevaluatedProperties true in an allOf branch' => [
            'uneval-root-allof-inner-true',
            ['type' => 'object', 'properties' => ['alpha' => $colour], 'allOf' => [['unevaluatedProperties' => true]], 'unevaluatedProperties' => false],
            [],
            '{"alpha":"red","beta":"blue"}',
            '{"alpha":1}',
            true,
            false,
        ];
        yield 'root: the then arm that applied' => [
            'uneval-root-then',
            [
                'type' => 'object',
                'properties' => ['alpha' => $colour],
                'if' => ['required' => ['alpha']],
                'then' => ['properties' => ['beta' => $colour]],
                'unevaluatedProperties' => false,
            ],
            [],
            '{"alpha":"red","beta":"blue"}',
            '{"beta":"blue"}',
            true,
            // `alpha`, which the `if` reads, is kept for the check in symfony and yii3 (5.4.0).
            false,
        ];
        yield 'root: a branch sees only its own evaluation' => [
            'uneval-root-cousin',
            ['type' => 'object', 'properties' => ['alpha' => $colour], 'allOf' => [['unevaluatedProperties' => false]]],
            [],
            '{}',
            '{"alpha":"red"}',
            true,
            false,
        ];
    }

    public static function enumBesideAScalarKeywordCases(): iterable
    {
        $cases = [
            'minimum rules a member out' => [['type' => 'integer', 'minimum' => 0, 'enum' => [-1, 2]], true, '{"f":2}', '{"f":-1}'],
            'minimum beside members it allows' => [['type' => 'integer', 'minimum' => 0, 'enum' => [1, 2]], true, '{"f":1}', '{"f":3}'],
            'minLength rules a member out' => [['type' => 'string', 'minLength' => 2, 'enum' => ['a', 'cd']], true, '{"f":"cd"}', '{"f":"a"}'],
            'pattern rules a member out' => [['type' => 'string', 'pattern' => '^c', 'enum' => ['ab', 'cd']], true, '{"f":"cd"}', '{"f":"ab"}'],
            'optional minimum' => [['type' => 'integer', 'minimum' => 0, 'enum' => [-1, 2]], false, '{"f":2}', '{"f":-1}'],
            'optional maximum' => [['type' => 'number', 'maximum' => 5, 'enum' => [1, 7]], false, '{}', '{"f":7}'],
            'list items' => [['type' => 'array', 'items' => ['type' => 'string', 'minLength' => 2, 'enum' => ['a', 'cd']]], true, '{"f":["cd"]}', '{"f":["a"]}'],
        ];
        foreach ($cases as $key => [$schema, $required, $valid, $invalid]) {
            foreach (GenerationMode::cases() as $mode) {
                yield $key . ' / ' . $mode->value => [$mode, $key, $schema, $required, $valid, $invalid];
            }
        }
    }

    public static function closedClassWithANestedPropertyCases(): iterable
    {
        $cases = [
            'a referenced class' => [false, '{"name":"a","leaf":{"v":"x"}}', '{"name":"a","leaf":{"v":1}}'],
            'the class itself' => [false, '{"name":"a","parent":{"name":"b"}}', '{"name":"a","parent":{"name":1}}'],
            'a nested class two levels down' => [false, '{"name":"a","parent":{"name":"b","leaf":{"v":"x"}}}', '{"name":"a","parent":{"name":"b","leaf":{"v":1}}}'],
            'a list of classes' => [false, '{"name":"a","leaves":[{"v":"x"}]}', '{"name":"a","leaves":[{"v":1}]}'],
            'a map' => [false, '{"name":"a","tags":{"k":1}}', '{"name":"a","tags":{"k":"x"}}'],
            'the only property' => [true, '{"flags":{"a":true}}', '{"flags":{"a":"x"}}'],
            'the only property, empty' => [true, '{"flags":{}}', '{"flags":{"a":"x"}}'],
        ];
        foreach ($cases as $key => [$onlyNested, $valid, $invalid]) {
            foreach (GenerationMode::cases() as $mode) {
                yield $key . ' / ' . $mode->value => [$mode, $key, $onlyNested, $valid, $invalid];
            }
        }
    }

    public static function objectDefaultCases(): iterable
    {
        $cases = [
            'every key absent' => ['{}', '{"e":{"x":"s"}}'],
            'one object sent' => ['{"e":{"x":2}}', '{"g":{"x":"s"}}'],
            'the referenced one sent' => ['{"g":{"x":2}}', '{"n":"s"}'],
        ];
        foreach ($cases as $key => [$valid, $invalid]) {
            foreach (GenerationMode::cases() as $mode) {
                yield $key . ' / ' . $mode->value => [$mode, $key, $valid, $invalid];
            }
        }
    }

    public static function wireShapeBelowRecursionCases(): iterable
    {
        $cases = [
            'top level' => [false, '{"value":1,"shape":{"x":1}}', '{"value":1,"shape":[1]}'],
            'one level down' => [false, '{"value":1,"child":{"value":1,"shape":{"x":1}}}', '{"value":1,"child":{"value":1,"shape":[1]}}'],
            'two levels down' => [false, '{"value":1,"child":{"value":1,"child":{"value":1,"shape":{}}}}', '{"value":1,"child":{"value":1,"child":{"value":1,"shape":[1]}}}'],
            'in a list item' => [false, '{"value":1,"kids":[{"value":1,"shape":{"x":1}}]}', '{"value":1,"kids":[{"value":1,"shape":[1]}]}'],
            'the self-reference itself' => [false, '{"value":1,"kids":[{"value":1,"kids":[{"value":1}]}]}', '{"value":1,"kids":[{"value":1,"kids":[[5]]}]}'],
            'below a root' => [true, '{"node":{"next":{"next":{"meta":{"a":1}}}}}', '{"node":{"next":{"next":{"meta":[1]}}}}'],
            'through a mutual reference' => [true, '{"node":{"other":{"back":{"meta":{"a":1}}}}}', '{"node":{"other":{"back":{"meta":[1]}}}}'],
        ];
        // The modes that refuse a JSON array for an object at all; the other two are the documented
        // divergence of that row, at every depth alike.
        foreach ($cases as $key => [$throughAnotherClass, $valid, $invalid]) {
            foreach ([GenerationMode::Runtime, GenerationMode::Laravel, GenerationMode::LaravelData] as $mode) {
                yield $key . ' / ' . $mode->value => [$mode, $key, $throughAnotherClass, $valid, $invalid];
            }
        }
    }

    /**
     * @return iterable<string, array{0: string, 1: array<string, mixed>, 2: array<string, mixed>, 3: string, 4: string}>
     */
    public static function listBelowACompositionMemberCases(): iterable
    {
        $listOfObjects = ['type' => 'array', 'items' => ['type' => 'object']];
        $jade = ['Jade' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['newt' => ['type' => 'string']]]]];
        $fox = ['Fox' => ['type' => 'object', 'properties' => ['newt' => ['type' => 'string']]]];
        $cases = [
            // Refused before the fix only where no union stood in the way: these were accepted.
            'oneOf list of objects or null' => [['oneOf' => [$listOfObjects, ['type' => 'null']]], [], '{"f":[{"a":1}]}', '{"f":[[1,2]]}'],
            'oneOf list of objects, empty inner list' => [['oneOf' => [$listOfObjects, ['type' => 'null']]], [], '{"f":[{}]}', '{"f":[[]]}'],
            'anyOf list of objects or integer' => [['anyOf' => [$listOfObjects, ['type' => 'integer']]], [], '{"f":3}', '{"f":[[1,2]]}'],
            'oneOf ref to a list of objects' => [['oneOf' => [['$ref' => '#/components/schemas/Jade'], ['type' => 'null']]], $jade, '{"f":[{"newt":"a"}]}', '{"f":[[1,2]]}'],
            'oneOf allOf ref to a list of objects' => [['oneOf' => [['allOf' => [['$ref' => '#/components/schemas/Jade']]], ['type' => 'null']]], $jade, '{"f":[{"newt":"a"}]}', '{"f":[[]]}'],
            'oneOf list of ref objects' => [['oneOf' => [['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Fox']], ['type' => 'null']]], $fox, '{"f":[{"newt":"a"}]}', '{"f":[[1,2]]}'],
            'anyOf map of objects or integer' => [['anyOf' => [['type' => 'object', 'additionalProperties' => ['type' => 'object']], ['type' => 'integer']]], [], '{"f":{"a":{}}}', '{"f":{"a":[1,2]}}'],
            'anyOf map of objects, empty inner list' => [['anyOf' => [['type' => 'object', 'additionalProperties' => ['type' => 'object']], ['type' => 'integer']]], [], '{"f":{"a":{"b":1}}}', '{"f":{"a":[]}}'],
            // Controls that already held.
            'no union' => [$listOfObjects, [], '{"f":[{"a":1}]}', '{"f":[[1,2]]}'],
            'union, null' => [['oneOf' => [$listOfObjects, ['type' => 'null']]], [], '{"f":null}', '{"f":[5]}'],
            'union, item of the wrong type' => [['oneOf' => [['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Fox']], ['type' => 'null']]], $fox, '{"f":null}', '{"f":[{"newt":3}]}'],
            'union of an object member' => [['oneOf' => [['type' => 'object'], ['type' => 'null']]], [], '{"f":{"a":1}}', '{"f":[1,2]}'],
            // Another member takes the list: it is not refused.
            'anyOf with a plain list member' => [['anyOf' => [$listOfObjects, ['type' => 'array']]], [], '{"f":[[1,2]]}', '{"f":"a"}'],
            'oneOf with a list of lists member' => [['oneOf' => [['type' => 'array', 'items' => ['type' => 'object', 'required' => ['a']]], ['type' => 'array', 'items' => ['type' => 'array']]]], [], '{"f":[[1,2]]}', '{"f":"a"}'],
        ];
        foreach ($cases as $key => [$schema, $extraSchemas, $valid, $invalid]) {
            yield $key => [$key, $schema, $extraSchemas, $valid, $invalid];
        }
    }

    public static function laravelModes(): iterable
    {
        yield 'laravel' => [GenerationMode::Laravel];
        yield 'laravel-data' => [GenerationMode::LaravelData];
    }

    public static function overflowingNumberCases(): iterable
    {
        $cases = [
            'multipleOf number' => '{"step":1e400}',
            'multipleOf integer' => '{"count":1e400}',
            'multipleOf list item' => '{"halves":[1e400]}',
            'multipleOf map value' => '{"weights":{"a":1e400}}',
            'plain number' => '{"ratio":1e400}',
            'negative plain number' => '{"ratio":-1e400}',
            'negative beside a maximum' => '{"limit":-1e400}',
            'beside a minimum' => '{"floor":1e400}',
            'plain list item' => '{"ratios":[1e400]}',
            'negative plain list item' => '{"ratios":[-1e400]}',
            'plain map value' => '{"scores":{"a":1e400}}',
            'negative plain map value' => '{"scores":{"a":-1e400}}',
            'anyOf number or string' => '{"either":1e400}',
            'negative anyOf number or string' => '{"either":-1e400}',
            'anyOf list item' => '{"eithers":[1e400]}',
            'oneOf beside a maximum' => '{"single":-1e400}',
        ];
        foreach ($cases as $key => $invalid) {
            foreach (GenerationMode::cases() as $mode) {
                yield $key . ' / ' . $mode->value => [$mode, $key, $invalid];
            }
        }
    }

    public static function everyMode(): iterable
    {
        foreach (GenerationMode::cases() as $mode) {
            yield $mode->value => [$mode];
        }
    }

    public static function nullWrappedOneOfCases(): iterable
    {
        foreach (['panda', 'koala', 'pandas', 'lemur', 'lemurs'] as $property) {
            foreach (GenerationMode::cases() as $mode) {
                yield $property . ' / ' . $mode->value => [$mode, $property];
            }
        }
    }

    public static function nullableInlineUnionCases(): iterable
    {
        foreach (['anyOf', 'oneOf'] as $outer) {
            foreach (['oneOf', 'anyOf'] as $inner) {
                // 3.0 has no outer keyword to vary: its idiom is generated once per inner one.
                foreach ($outer === 'anyOf' ? ['3.1.0', '3.0.3'] : ['3.1.0'] as $version) {
                    foreach (GenerationMode::cases() as $mode) {
                        yield $outer . ' of ' . $inner . ' ' . $version . ' / ' . $mode->value => [$mode, $outer, $inner, $version];
                    }
                }
            }
        }
    }

    public static function nullableAssertedInlineUnionCases(): iterable
    {
        $siblings = [
            'minProperties' => [['type' => 'object', 'minProperties' => 1], '{"urchin":0}', '{}'],
            'maxProperties' => [['maxProperties' => 1], '{"urchin":0}', '{"other":1,"tint":2}'],
            'required' => [['required' => ['other']], '{"urchin":0,"other":1}', '{"tint":2}'],
            'not' => [['not' => ['required' => ['tint']]], '{"urchin":0}', '{"tint":2}'],
        ];
        foreach ($siblings as $name => [$asserting, $bothJson, $refusedJson]) {
            foreach (['anyOf', 'oneOf'] as $outer) {
                foreach (['oneOf', 'anyOf'] as $inner) {
                    // 3.0 has no outer keyword to vary: its idiom is generated once per inner one.
                    foreach ($outer === 'anyOf' ? ['3.1.0', '3.0.3'] : ['3.1.0'] as $version) {
                        foreach (GenerationMode::cases() as $mode) {
                            yield $name . ' ' . $outer . ' of ' . $inner . ' ' . $version . ' / ' . $mode->value => [$mode, $outer, $inner, $version, $asserting, $bothJson, $refusedJson];
                        }
                    }
                }
            }
        }
    }

    public static function modesButSymfony(): iterable
    {
        foreach (GenerationMode::cases() as $mode) {
            if ($mode !== GenerationMode::Symfony) {
                yield $mode->value => [$mode];
            }
        }
    }

    /**
     * Probe → `child` and `kids[]` back to itself, with an object (`shape`) and a required integer on
     * every level.
     *
     * @return array<string, mixed>
     */
    private static function selfReferringSpec(): array
    {
        return [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Probe' => [
                        'type' => 'object',
                        'required' => ['value'],
                        'properties' => [
                            'value' => ['type' => 'integer'],
                            'shape' => ['type' => 'object', 'properties' => ['x' => ['type' => 'integer']]],
                            'child' => ['$ref' => '#/components/schemas/Probe'],
                            'kids' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Probe']],
                        ],
                    ],
                ],
            ],
        ];
    }

    /**
     * A root that does NOT refer to itself, holding a `Node` that does — directly (`next`) and through
     * another class (`other.back`).
     *
     * @return array<string, mixed>
     */
    private static function recursionBelowARootSpec(): array
    {
        return [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Node' => [
                        'type' => 'object',
                        'properties' => [
                            'meta' => ['type' => 'object'],
                            'next' => ['$ref' => '#/components/schemas/Node'],
                            'other' => ['$ref' => '#/components/schemas/Other'],
                        ],
                    ],
                    'Other' => [
                        'type' => 'object',
                        'properties' => [
                            'back' => ['$ref' => '#/components/schemas/Node'],
                            'n' => ['type' => 'integer'],
                        ],
                    ],
                    'Probe' => [
                        'type' => 'object',
                        'properties' => ['node' => ['$ref' => '#/components/schemas/Node']],
                    ],
                ],
            ],
        ];
    }

    /**
     * The errors a Laravel-mode class reports for a payload, the way the application sees them: laravel
     * through `rules()` and `withValidator()` over the raw body, laravel-data through a request.
     *
     * @param array<string, mixed> $spec
     * @return array<string, array<int, string>>
     */
    private function laravelModeErrors(GenerationMode $mode, array $spec, string $key, string $json): array
    {
        $fqcn = $this->generate($spec, $this->namespaceFor($mode, $key), $mode->value);
        if ($mode === GenerationMode::LaravelData) {
            LaravelDataContainer::boot();

            /** @var array<string, array<int, string>> */
            return LaravelDataContainer::withRequest(
                json: $json,
                work: static function (LaravelRequest $request) use ($fqcn): array {
                    try {
                        $fqcn::from($request);
                    } catch (ValidationException $exception) {
                        return $exception->errors();
                    }

                    return [];
                },
            );
        }

        /** @var array<string, array<int, mixed>> $rules */
        $rules = call_user_func([$fqcn, 'rules']);
        $validator = (new Factory(new Translator(new ArrayLoader(), 'en')))->make(json_decode($json, true), $rules);
        call_user_func([$fqcn, 'withValidator'], $validator, $json);
        $validator->fails();

        /** @var array<string, array<int, string>> */
        return $validator->errors()->toArray();
    }

    /**
     * @return array<string, array{array<string, mixed>, array<string, array<string, mixed>>, string, array<int, string>}>
     */
    public static function arrayAliasProvider(): array
    {
        $objects = ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Item']];
        $strings = ['type' => 'array', 'items' => ['type' => 'string'], 'minItems' => 1];
        $nullableStrings = [...$strings, 'type' => ['array', 'null']];
        $notAList = ['"x"', '{"k":{"value":"a@example.com"}}', '[{"value":"invalid"}]'];
        $notStrings = ['"x"', '[1]', '[]'];
        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];

        return [
            'list of objects' => [$objects, ['Items' => $objects], '[{"value":"a@example.com"}]', $notAList],
            'nullable list of objects' => [[...$objects, 'nullable' => true], ['Items' => [...$objects, 'nullable' => true]], 'null', $notAList],
            'list of strings' => [$strings, ['Items' => $strings], '["a"]', $notStrings],
            // The OpenAPI 3.1 spelling of a nullable list: it became an empty class before 2.15.59.
            'type list with null' => [$nullableStrings, ['Items' => $nullableStrings], 'null', $notStrings],
            'type list with null, a value' => [$nullableStrings, ['Items' => $nullableStrings], '["a"]', $notStrings],
            // An alias of an alias, which became an empty class as well.
            'alias of an alias' => [$strings, ['Items' => $ref('Strings'), 'Strings' => $strings], '["a"]', $notStrings],
            'alias of a nullable alias' => [
                [...$objects, 'nullable' => true],
                ['Items' => $ref('Objects'), 'Objects' => [...$objects, 'nullable' => true]],
                'null',
                $notAList,
            ],
        ];
    }

    /**
     * @return array<string, array{array<string, mixed>, array<string, array<string, mixed>>, string, string}>
     */
    public static function arrayAliasPositionProvider(): array
    {
        $ref = ['$ref' => '#/components/schemas/Strings'];
        $strings = ['Strings' => ['type' => 'array', 'items' => ['type' => 'string'], 'minItems' => 1]];
        $objects = [
            'Objects' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Item']],
            'Item' => [
                'type' => 'object',
                'required' => ['value'],
                'properties' => ['value' => ['type' => 'string', 'format' => 'email']],
            ],
        ];

        return [
            'oneOf branch' => [['oneOf' => [$ref, ['type' => 'integer']]], $strings, '{"f":["a"]}', '{"f":[1]}'],
            'allOf item' => [['type' => 'array', 'items' => ['allOf' => [$ref]]], $strings, '{"f":[["a"]]}', '{"f":[[1]]}'],
            'sibling maxItems' => [[...$ref, 'maxItems' => 1], $strings, '{"f":["a"]}', '{"f":["a","b"]}'],
            'uniqueItems' => [
                $ref,
                ['Strings' => ['type' => 'array', 'items' => ['type' => 'string'], 'uniqueItems' => true]],
                '{"f":["a","b"]}',
                '{"f":["a","a"]}',
            ],
            'map values' => [
                ['type' => 'object', 'additionalProperties' => ['$ref' => '#/components/schemas/Objects']],
                $objects,
                '{"f":{"k":[{"value":"a@example.com"}]}}',
                '{"f":{"k":[{"value":"invalid"}]}}',
            ],
            // A nullable alias as an `allOf` item accepts its null.
            'allOf item of a nullable alias' => [
                ['type' => 'array', 'items' => ['allOf' => [['$ref' => '#/components/schemas/NullableStrings']]]],
                ['NullableStrings' => ['type' => ['array', 'null'], 'items' => ['type' => 'string']]],
                '{"f":[null]}',
                '{"f":[[1]]}',
            ],
        ];
    }

    /**
     * @return array<string, array{array<string, mixed>, string, string}>
     */
    public static function itemlessNestedListProvider(): array
    {
        $lists = ['type' => 'array', 'items' => ['type' => 'array']];
        $map = ['type' => 'object', 'additionalProperties' => ['type' => 'array']];

        return [
            'list of lists, scalars' => [$lists, '{"f":[[1,"a",true]]}', '{"f":[1]}'],
            'list of lists, null' => [$lists, '{"f":[[null]]}', '{"f":["a"]}'],
            'list of lists, objects' => [$lists, '{"f":[[{"a":1}]]}', '{"f":[{"a":1}]}'],
            'map of lists' => [$map, '{"f":{"k":[1,{"a":1}]}}', '{"f":{"k":"x"}}'],
        ];
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: array<string, array<string, mixed>>, 2: string, 3: string, 4?: array<string, array{expected: mixed, reason: string}>}>
     */
    public static function pureAliasProvider(): array
    {
        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];
        $code = ['Code' => ['type' => 'string', 'minLength' => 2]];
        $kind = ['Kind' => ['type' => 'string', 'enum' => ['a', 'b']]];
        $item = ['Item' => ['type' => 'object', 'required' => ['v'], 'properties' => ['v' => ['type' => 'string']]]];

        return [
            'scalar alias' => [$ref('Alias'), $code + ['Alias' => $ref('Code')], '{"f":"ab"}', '{"f":"a"}'],
            'scalar alias through allOf' => [$ref('Alias'), $code + ['Alias' => ['allOf' => [$ref('Code')]]], '{"f":"ab"}', '{"f":"a"}'],
            'alias of a scalar alias' => [
                $ref('Outer'),
                $code + ['Inner' => $ref('Code'), 'Outer' => $ref('Inner') + ['description' => 'two hops']],
                '{"f":"ab"}',
                '{"f":"a"}',
            ],
            'enum alias' => [$ref('Alias'), $kind + ['Alias' => $ref('Kind')], '{"f":"a"}', '{"f":"z"}'],
            'enum alias as a list item' => [
                ['type' => 'array', 'items' => $ref('Alias')],
                $kind + ['Alias' => $ref('Kind')],
                '{"f":["a","b"]}',
                '{"f":["z"]}',
            ],
            'object alias' => [$ref('Alias'), $item + ['Alias' => $ref('Item')], '{"f":{"v":"x"}}', '{"f":{}}'],
            'object alias as a list item' => [
                ['type' => 'array', 'items' => $ref('Alias')],
                $item + ['Alias' => $ref('Item')],
                '{"f":[{"v":"x"}]}',
                '{"f":[{}]}',
            ],
            'nullable scalar alias' => [$ref('Alias'), $code + ['Alias' => $ref('Code') + ['nullable' => true]], '{"f":null}', '{"f":"a"}'],
            // Not an alias component, but the same reference read through a union: the enum's members
            // were checked against the null item the second branch allows.
            'enum or null as a list item' => [
                ['type' => 'array', 'items' => ['anyOf' => [$ref('Kind'), ['type' => 'null']]]],
                $kind,
                '{"f":["a",null]}',
                '{"f":["z"]}',
            ],
        ];
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: array<string, array<string, mixed>>, 2: string, 3: string, 4?: array<string, array{expected: mixed, reason: string}>}>
     */
    public static function crashShapeProvider(): array
    {
        // yiisoft's CollectionResolver skips an element it cannot build before any rule runs; since
        // 2.15.163 the raw `Each` asks every item whether it is an object first.
        $tag = ['Tag' => ['type' => 'object', 'required' => ['id'], 'properties' => ['id' => ['type' => 'integer']]]];
        $tagRef = ['$ref' => '#/components/schemas/Tag'];

        return [
            'type list of two named types' => [['type' => ['string', 'integer']], [], '{"f":5}', '{"f":true}'],
            'anyOf ref or null, null' => [['anyOf' => [$tagRef, ['type' => 'null']]], $tag, '{"f":null}', '{"f":{}}'],
            'oneOf ref or null, null' => [['oneOf' => [$tagRef, ['type' => 'null']]], $tag, '{"f":null}', '{"f":{}}'],
            'nullable date items' => [
                ['type' => 'array', 'items' => ['type' => ['string', 'null'], 'format' => 'date']],
                [],
                '{"f":[null,"2026-01-02"]}',
                // Symfony holds a nullable date item as its string since 3.0, the callback checking the
                // format: typed `?DateTimeImmutable`, the serializer's DateTimeNormalizer was handed the
                // null item and threw.
                '{"f":["x"]}',
            ],
            'nullable dto items' => [
                ['type' => 'array', 'items' => ['anyOf' => [$tagRef, ['type' => 'null']]]],
                $tag,
                '{"f":[null,{"id":1}]}',
                '{"f":[{}]}',
                // laravel-data holds a reference-or-null item for the interpreter (no `#[DataCollectionOf]`,
                // which has no null case), in 3.1 as in 3.0, so the null item is accepted. yii3 holds such a
                // list without `#[Collection]`, and the interpreter checks its items.
            ],
            // A non-object ITEM of a DTO list or map. Laravel had no rule on `f.*` and yii3's collection
            // hydrator skipped what it could not build, so `["x"]` hydrated to `[]` without an error.
            'string item in a list of DTOs' => [['type' => 'array', 'items' => $tagRef], $tag, '{"f":[{"id":1}]}', '{"f":["x"]}'],
            'null item in a list of DTOs' => [['type' => 'array', 'items' => $tagRef], $tag, '{"f":[{"id":1}]}', '{"f":[null]}'],
            'string value in a map of DTOs' => [
                ['type' => 'object', 'additionalProperties' => $tagRef],
                $tag,
                '{"f":{"k":{"id":1}}}',
                '{"f":{"k":"x"}}',
            ],
            // A `$ref` to a MAP component as a list item: its values were checked nowhere, while the same
            // map written inline was enforced in every mode.
            'map component as a list item' => [
                ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Colors']],
                ['Colors' => ['type' => 'object', 'additionalProperties' => ['type' => 'string', 'enum' => ['red', 'green']]]],
                '{"f":[{"k":"red"}]}',
                '{"f":[{"k":"blue"}]}',
            ],
            'map component as a property' => [
                ['$ref' => '#/components/schemas/Colors'],
                ['Colors' => ['type' => 'object', 'additionalProperties' => ['type' => 'string', 'enum' => ['red', 'green']]]],
                '{"f":{"k":"red"}}',
                '{"f":{"k":"blue"}}',
            ],
            'null in a free-form map' => [
                ['type' => 'object', 'additionalProperties' => []],
                [],
                '{"f":{"j":null,"k":1}}',
                '{"f":"x"}',
            ],
        ];
    }

    /**
     * @return array<string, array{array<string, mixed>, string, string}>
     */
    public static function nestedNullProvider(): array
    {
        $lists = static fn(array $item): array => ['type' => 'array', 'items' => ['type' => 'array', 'items' => $item]];
        $map = ['type' => 'object', 'additionalProperties' => ['type' => ['array', 'null'], 'items' => ['type' => 'string']]];

        return [
            'list of lists of nullable strings' => [$lists(['type' => ['string', 'null']]), '{"f":[["a",null]]}', '{"f":[[1]]}'],
            'the same, nullable: true' => [$lists(['type' => 'string', 'nullable' => true]), '{"f":[["a",null]]}', '{"f":[[1]]}'],
            'list of lists of nullable numbers' => [$lists(['type' => ['number', 'null']]), '{"f":[[1.5,null]]}', '{"f":[["a"]]}'],
            'inline map of nullable lists, null' => [$map, '{"f":{"k":null}}', '{"f":{"k":[1]}}'],
            'inline map of nullable lists, a list' => [$map, '{"f":{"k":["a"]}}', '{"f":{"k":"a"}}'],
        ];
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function recursiveDepthProvider(): array
    {
        $cases = [
            // A keyword the rules DO express, at each depth — this is the half that went missing.
            'root minimum' => '{"f":{"id":0}}',
            'child minimum' => '{"f":{"id":1,"children":[{"id":0}]}}',
            'grandchild minimum' => '{"f":{"id":1,"children":[{"id":2,"children":[{"id":0}]}]}}',
            'parent minimum' => '{"f":{"id":1,"parent":{"id":0}}}',
            'grandparent minimum' => '{"f":{"id":1,"parent":{"id":2,"parent":{"id":0}}}}',
            // A keyword no rule can express, which was already right and must stay right.
            'root not' => '{"f":{"id":1,"label":"forbidden"}}',
            'child not' => '{"f":{"id":1,"children":[{"id":2,"label":"forbidden"}]}}',
            'grandchild not' => '{"f":{"id":1,"children":[{"id":2,"children":[{"id":3,"label":"forbidden"}]}]}}',
            'child required' => '{"f":{"id":1,"children":[{"label":"x"}]}}',
            'grandchild required' => '{"f":{"id":1,"children":[{"id":2,"children":[{"label":"x"}]}]}}',
        ];

        $provided = [];
        foreach ($cases as $key => $invalidJson) {
            $provided[$key] = [$key, $invalidJson];
        }

        return $provided;
    }

    /**
     * @return array<string, mixed>
     */
    private static function containedUnionComponentSpec(): array
    {
        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];
        $integerField = static fn(string $name): array => [
            'type' => 'object',
            'required' => [$name],
            'properties' => [$name => ['type' => 'integer']],
        ];
        $tagged = static fn(string $name): array => [
            'type' => 'object',
            'required' => ['kind', $name],
            'properties' => ['kind' => ['type' => 'string'], $name => ['type' => 'integer']],
        ];

        return [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'Circle' => $integerField('radius'),
                'Square' => $integerField('side'),
                'Shape' => ['oneOf' => [$ref('Circle'), $ref('Square')]],
                'Disc' => $tagged('radius'),
                'Tile' => $tagged('side'),
                'Tagged' => [
                    'oneOf' => [$ref('Disc'), $ref('Tile')],
                    'discriminator' => [
                        'propertyName' => 'kind',
                        'mapping' => ['c' => '#/components/schemas/Disc', 's' => '#/components/schemas/Tile'],
                    ],
                ],
                'Probe' => ['type' => 'object', 'properties' => [
                    'list' => ['type' => 'array', 'items' => ['oneOf' => [$ref('Shape'), ['type' => 'string']]]],
                    'tagged' => ['type' => 'array', 'items' => ['anyOf' => [$ref('Tagged'), ['type' => 'string']]]],
                    'bag' => ['type' => 'object', 'additionalProperties' => ['anyOf' => [$ref('Shape'), ['type' => 'integer']]]],
                    'plain' => ['type' => 'array', 'items' => ['anyOf' => [$ref('Shape'), ['type' => 'null']]]],
                    'roster' => ['type' => 'array', 'items' => ['oneOf' => [$ref('Circle'), ['type' => 'string']]]],
                    'shapes' => ['type' => 'array', 'items' => $ref('Shape')],
                    'mix' => ['type' => 'array', 'items' => ['oneOf' => [$ref('Tagged'), $ref('Circle')]]],
                    'deep' => ['type' => 'array', 'items' => ['type' => 'array', 'items' => ['anyOf' => [$ref('Tagged'), ['type' => 'string']]]]],
                    'either' => ['oneOf' => [
                        ['type' => 'array', 'items' => ['anyOf' => [$ref('Tagged'), ['type' => 'string']]]],
                        ['type' => 'integer'],
                    ]],
                ]],
            ]],
        ];
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: array<string, array<string, mixed>>, 2: array<string, bool>, 3?: array<string, array<string, bool|null>>}>
     */
    public static function rendererSpellingProvider(): array
    {
        $date = ['type' => 'string', 'format' => 'date'];
        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];
        $kindObject = ['type' => 'object', 'properties' => ['kind' => ['type' => 'string']], 'required' => ['kind']];
        $shape = static fn(string $kind): array => [
            'type' => 'object',
            'properties' => ['kind' => ['type' => 'string', 'enum' => [$kind]]],
            'required' => ['kind'],
        ];
        // Symfony reads the date with `!Y-m-d`, and PHP takes a one-digit month or day there before any
        // generated constraint sees the string (README.support-matrix, the impossible calendar date row).
        $oneDigitInSymfony = static fn(array $payloads): array => ['symfony' => array_fill_keys($payloads, true)];

        return [
            'a one-digit month or day for format: date however spelled' => [
                [
                    'plover' => $date,
                    'heron' => ['type' => 'array', 'items' => $date],
                    'llama' => ['allOf' => [['format' => 'date'], ['type' => 'string']]],
                ],
                [],
                [
                    '{"plover":"2020-01-02"}' => true,
                    '{"plover":"2020-1-2"}' => false,
                    '{"plover":"2020-01-2"}' => false,
                    '{"heron":["2020-01-02"]}' => true,
                    '{"heron":["2020-1-2"]}' => false,
                    '{"llama":"2020-01-02"}' => true,
                    '{"llama":"2020-1-2"}' => false,
                ],
                $oneDigitInSymfony(['{"plover":"2020-1-2"}', '{"plover":"2020-01-2"}', '{"heron":["2020-1-2"]}', '{"llama":"2020-1-2"}']),
            ],
            'format: date as a union member beside a list or an integer enum' => [
                [
                    'badger' => ['anyOf' => [$date, ['type' => 'array']]],
                    'newt' => ['oneOf' => [['type' => 'integer', 'enum' => [2]], $date]],
                ],
                [],
                [
                    '{"badger":"2020-01-02"}' => true,
                    '{"badger":[1]}' => true,
                    '{"badger":"2020-1-2"}' => false,
                    '{"badger":"+1 day"}' => false,
                    '{"badger":"x"}' => false,
                    '{"newt":2}' => true,
                    '{"newt":"2020-01-02"}' => true,
                    '{"newt":"2020-1-2"}' => false,
                    '{"newt":"@0"}' => false,
                    '{"newt":"x"}' => false,
                ],
                $oneDigitInSymfony(['{"badger":"2020-1-2"}', '{"newt":"2020-1-2"}']),
            ],
            'a $ref to a list component of format: date' => [
                ['robin' => $ref('Saffron')],
                ['Saffron' => ['type' => 'array', 'items' => $date]],
                ['{"robin":["2020-01-02"]}' => true, '{"robin":["@0"]}' => false, '{"robin":["x"]}' => false],
            ],
            'a list beside one class that requires a key' => [
                [
                    'wren' => ['oneOf' => [$kindObject, ['type' => 'array']]],
                    'robin' => ['oneOf' => [$kindObject, ['type' => 'string'], ['type' => 'array']]],
                ],
                [],
                [
                    '{"wren":[1]}' => true,
                    '{"wren":[]}' => true,
                    '{"wren":{"kind":"a"}}' => true,
                    '{"wren":{"kind":5}}' => false,
                    '{"wren":5}' => false,
                    '{"robin":[false]}' => true,
                    '{"robin":"s"}' => true,
                    '{"robin":{"kind":"a"}}' => true,
                    '{"robin":{"kind":5}}' => false,
                ],
            ],
            'a list beside two classes' => [
                [
                    'vole' => ['anyOf' => [
                        ['type' => 'object', 'properties' => ['quokka' => ['type' => 'string']]],
                        ['type' => 'array', 'maxItems' => 1, 'items' => ['type' => 'integer']],
                        ['type' => 'object', 'properties' => ['plover' => ['type' => 'string']]],
                    ]],
                    // Pinned: one class beside the list was always right.
                    'wolf' => ['anyOf' => [
                        ['type' => 'object', 'properties' => ['quokka' => ['type' => 'string']]],
                        ['type' => 'array', 'maxItems' => 1, 'items' => ['type' => 'integer']],
                    ]],
                ],
                [],
                [
                    '{"vole":[1]}' => true,
                    '{"vole":{"quokka":"a"}}' => true,
                    '{"vole":{"plover":"b"}}' => true,
                    '{"vole":["g","g"]}' => false,
                    '{"vole":[null]}' => false,
                    '{"vole":[[2]]}' => false,
                    '{"vole":[{"quokka":5}]}' => false,
                    '{"vole":[1,2]}' => false,
                    '{"wolf":[1]}' => true,
                    '{"wolf":{"quokka":"a"}}' => true,
                    '{"wolf":["g"]}' => false,
                    '{"wolf":[1,2]}' => false,
                ],
            ],
            'a list of numbers as a union branch' => [
                [
                    'urchin' => ['anyOf' => [['type' => 'array', 'items' => ['type' => 'number']], ['type' => 'null']]],
                    'newt' => ['anyOf' => [['type' => 'array', 'items' => ['type' => 'number']], ['type' => 'boolean']]],
                    // Pinned: the plain list took an integer item.
                    'heron' => ['type' => 'array', 'items' => ['type' => 'number']],
                ],
                [],
                [
                    '{"urchin":[-34]}' => true,
                    '{"urchin":[1.5]}' => true,
                    '{"urchin":null}' => true,
                    '{"urchin":["1"]}' => false,
                    '{"urchin":[true]}' => false,
                    '{"newt":[5]}' => true,
                    '{"newt":true}' => true,
                    '{"newt":["x"]}' => false,
                    // An object is no list, whatever its values: `Type('array')` took both.
                    '{"urchin":{"zz":1}}' => false,
                    '{"newt":{"zz":1.5}}' => false,
                    '{"heron":[5]}' => true,
                    '{"heron":["5"]}' => false,
                ],
                // laravel-data casts a numeric string (README.support-matrix, the numeric string row).
                ['laravel-data' => ['{"heron":["5"]}' => null]],
            ],
            'format: email as a union branch' => [
                [
                    'urchin' => ['anyOf' => [['type' => 'boolean'], ['type' => 'string', 'format' => 'email']]],
                    'mail' => ['type' => 'string', 'format' => 'email'],
                ],
                [],
                [
                    '{"urchin":"a@example.com"}' => true,
                    '{"urchin":true}' => true,
                    '{"urchin":"a.@example.com"}' => false,
                    '{"urchin":"a..b@example.com"}' => false,
                    '{"mail":"a@example.com"}' => true,
                    '{"mail":"a.@example.com"}' => false,
                ],
            ],
            'a $ref class the PHP type folds into array' => [
                ['raven' => ['oneOf' => [['enum' => ['green']], $ref('Umber'), ['type' => 'object', 'required' => ['bison']]]]],
                ['Umber' => ['type' => 'object', 'properties' => ['plover' => ['type' => 'integer']]]],
                [
                    '{"raven":{"plover":65}}' => true,
                    '{"raven":"green"}' => true,
                    '{"raven":"blue"}' => false,
                    '{"raven":{"plover":"x"}}' => false,
                ],
            ],
            'a discriminated union nested in a union' => [
                ['koala' => ['oneOf' => [
                    [
                        'oneOf' => [$ref('Circle'), $ref('Square')],
                        'discriminator' => [
                            'propertyName' => 'kind',
                            'mapping' => ['circle' => '#/components/schemas/Circle', 'square' => '#/components/schemas/Square'],
                        ],
                    ],
                    ['type' => 'string'],
                ]]],
                ['Circle' => $shape('circle'), 'Square' => $shape('square')],
                [
                    '{"koala":{"kind":"square"}}' => true,
                    '{"koala":{"kind":"circle"}}' => true,
                    '{"koala":"x"}' => true,
                    '{"koala":{"kind":"oval"}}' => false,
                ],
            ],
            'a $ref with a sibling to a union whose object member is an allOf' => [
                ['quokka' => $ref('Teal') + ['description' => 'd']],
                ['Teal' => ['oneOf' => [
                    ['type' => 'object', 'allOf' => [['type' => 'object', 'properties' => ['crane' => ['type' => 'integer']]]]],
                    ['type' => 'array'],
                ]]],
                [
                    '{"quokka":{"crane":1}}' => true,
                    '{"quokka":[1]}' => true,
                    '{"quokka":{"crane":null}}' => false,
                    '{"quokka":{"crane":"x"}}' => false,
                ],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function nestedUnionInterfaceSpec(bool $required = false): array
    {
        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];
        $null = ['type' => 'null'];
        $properties = $required
            ? ['req' => ['oneOf' => [$ref('Shape'), $null]]]
            : [
                'nul' => ['oneOf' => [$ref('Shape'), $null]],
                'any' => ['anyOf' => [$ref('Shape'), $null]],
                'dove' => ['allOf' => [$ref('Shape')]],
                'wrap' => ['anyOf' => [['allOf' => [$ref('Shape')]], $null]],
                'herd' => ['type' => 'object', 'additionalProperties' => ['allOf' => [$ref('Shape')]]],
                'plain' => $ref('Shape'),
                'owl' => [...$ref('Shape'), 'description' => 'A shape.'],
                'flock' => ['type' => 'array', 'items' => ['allOf' => [$ref('Shape')]]],
                'arr' => ['type' => 'array', 'items' => ['oneOf' => [$ref('Shape'), $null]]],
                'tri' => ['oneOf' => [$ref('Shape'), ['type' => 'string'], $null]],
                'map' => ['type' => 'object', 'additionalProperties' => ['oneOf' => [$ref('Shape'), $null]]],
            ];

        return [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'Circle' => ['type' => 'object', 'properties' => ['radius' => ['type' => 'integer']]],
                'Square' => ['type' => 'object', 'properties' => ['side' => ['type' => 'integer']]],
                'Shape' => ['anyOf' => [$ref('Circle'), $ref('Square')]],
                'Probe' => ['type' => 'object', 'properties' => $properties] + ($required ? ['required' => ['req']] : []),
            ]],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function nestedUnionInterfaceSpec30(): array
    {
        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];

        return [
            'openapi' => '3.0.3',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'Circle' => ['type' => 'object', 'properties' => ['radius' => ['type' => 'integer']]],
                'Square' => ['type' => 'object', 'properties' => ['side' => ['type' => 'integer']]],
                'Shape' => ['anyOf' => [$ref('Circle'), $ref('Square')]],
                'Nshape' => ['anyOf' => [$ref('Circle'), $ref('Square')], 'nullable' => true],
                'Probe' => ['type' => 'object', 'properties' => [
                    'wren' => ['oneOf' => [$ref('Shape')], 'nullable' => true],
                    'lark' => ['allOf' => [$ref('Shape')], 'nullable' => true],
                    'dove' => ['allOf' => [$ref('Shape')]],
                    'kite' => $ref('Nshape'),
                    'hawk' => ['allOf' => [$ref('Circle')], 'nullable' => true],
                ]],
            ]],
        ];
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function unionChainDepthProvider(): array
    {
        $cases = [
            // B: the hop every version of the inlining reached.
            'B required' => '{"f":[{}]}',
            // C: reached from 2.15.8.
            'C minLength' => '{"f":[{"links":[{"code":"x"}]}]}',
            'C required' => '{"f":[{"links":[{}]}]}',
            // D: reached from 2.15.9.
            'D minLength' => '{"f":[{"links":[{"code":"abc","tags":[{"label":"z"}]}]}]}',
            'D required' => '{"f":[{"links":[{"code":"abc","tags":[{}]}]}]}',
        ];

        $provided = [];
        foreach (['oneOf', 'allOf'] as $branchKeyword) {
            foreach ($cases as $key => $invalidJson) {
                $provided[$branchKeyword . ' ' . $key] = [$key, $invalidJson, $branchKeyword];
            }
        }

        return $provided;
    }

    /**
     * @return array<string, array{0: string, 1: array<string, mixed>, 2: string, 3: string}>
     */
    public static function allOfUnderKeywordProvider(): array
    {
        $deep = ['allOf' => [[
            'type' => 'object',
            'required' => ['marker'],
            'properties' => ['marker' => ['type' => 'string', 'minLength' => 7]],
        ]]];

        return [
            'then' => [
                'then',
                ['type' => 'object', 'properties' => ['marker' => ['type' => 'string']], 'if' => ['type' => 'object']] + ['then' => $deep],
                '{"f":{"marker":"loooong"}}',
                '{"f":{"marker":"short"}}',
            ],
            'contains' => [
                'contains',
                ['type' => 'array', 'items' => ['type' => 'object']] + ['contains' => $deep],
                '{"f":[{"marker":"loooong"}]}',
                '{"f":[{"marker":"short"}]}',
            ],
        ];
    }

    /**
     * @return array<string, array{0: string, 1: array<string, mixed>, 2: string, 3: string}>
     */
    public static function objectWideProvider(): array
    {
        return [
            'minProperties' => [
                'minProperties',
                ['minProperties' => 3],
                '{"kind":"a","code":"b","extra":"c"}',
                '{"kind":"a","code":"b"}',
            ],
            'dependentRequired' => [
                'dependentRequired',
                ['dependentRequired' => ['kind' => ['code']]],
                '{"kind":"a","code":"b"}',
                '{"kind":"a"}',
            ],
            'not' => [
                'not',
                ['not' => ['required' => ['extra']]],
                '{"kind":"a","code":"b"}',
                '{"kind":"a","extra":"c"}',
            ],
            'conditional' => [
                'conditional',
                [
                    'if' => ['required' => ['kind']],
                    'then' => ['properties' => ['code' => ['type' => 'string', 'minLength' => 7]]],
                ],
                '{"kind":"a","code":"loooong"}',
                '{"kind":"a","code":"short"}',
            ],
        ];
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function applicatorRefProvider(): array
    {
        return [
            'contains' => ['contains', '{"f":[{"marker":"short"}]}'],
            'prefixItems' => ['prefixItems', '{"f":[{"marker":"short"}]}'],
            'unevaluatedItems' => ['unevaluatedItems', '{"f":["x",{"marker":"short"}]}'],
            // `marker` present makes the value MATCH what the reference describes, which `not` forbids.
            'not' => ['not', '{"f":{"marker":"anything"}}'],
            'then' => ['then', '{"f":{"marker":"short"}}'],
            'dependentSchemas' => ['dependentSchemas', '{"f":{"kind":"x","marker":"short"}}'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function applicatorProperty(string $keyword): array
    {
        $ref = ['$ref' => '#/components/schemas/Marked'];

        return match ($keyword) {
            'contains' => ['type' => 'array', 'items' => ['type' => 'object'], 'contains' => $ref],
            'prefixItems' => ['type' => 'array', 'prefixItems' => [$ref]],
            // `other` exists so the VALID payload can be non-empty: Laravel's `required` rule fails on
            // an empty array, so `{"f":{}}` would be rejected there for a reason that has nothing to do
            // with `not` — the probe, not the code.
            'not' => [
                'type' => 'object',
                'properties' => ['marker' => ['type' => 'string'], 'other' => ['type' => 'string']],
                'not' => $ref,
            ],
            'then' => [
                'type' => 'object',
                'properties' => ['marker' => ['type' => 'string']],
                'if' => ['type' => 'object'],
                'then' => $ref,
            ],
            'dependentSchemas' => [
                'type' => 'object',
                'properties' => ['kind' => ['type' => 'string'], 'marker' => ['type' => 'string']],
                'dependentSchemas' => ['kind' => $ref],
            ],
            default => [
                'type' => 'array',
                'prefixItems' => [['type' => 'string']],
                'unevaluatedItems' => $ref,
            ],
        };
    }

    /**
     * @return array<string, array<string, array{expected: array{valid: bool, invalid: bool}, reason: string}>>
     */
    private static function declaredUnionChainDivergences(): array
    {
        return [];
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function rootRecursiveDepthProvider(): array
    {
        $cases = [
            'root minimum' => '{"id":0}',
            'child minimum' => '{"id":1,"children":[{"id":0}]}',
            'grandchild minimum' => '{"id":1,"children":[{"id":2,"children":[{"id":0}]}]}',
            'child type' => '{"id":1,"children":[{"id":"nope"}]}',
            'child required' => '{"id":1,"children":[{"label":"x"}]}',
            'child not' => '{"id":1,"children":[{"id":2,"label":"forbidden"}]}',
            'grandchild not' => '{"id":1,"children":[{"id":2,"children":[{"id":3,"label":"forbidden"}]}]}',
        ];

        $provided = [];
        foreach ($cases as $key => $invalidJson) {
            $provided[$key] = [$key, $invalidJson];
        }

        return $provided;
    }

    /**
     * @return array<string, array{0: string, 1: bool, 2: array<string, bool>}>
     */
    public static function rfc3339DateTimeSpellings(): array
    {
        return [
            // RFC 3339 allows both lower case; three of five modes parse with patterns that spell `T` and `Z`.
            // Since 2.15.163 runtime's deserializer reads `t` and `z` as their upper case.
            'lowercase t and z' => ['2026-03-10t12:00:00z', false, ['symfony' => true, 'runtime' => true]],
            'lowercase t, numeric offset' => ['2026-03-10t12:00:00+02:00', false, ['symfony' => true, 'runtime' => true]],
            // Since 2.15.163 laravel and laravel-data judge the plain property with the interpreter's own
            // reader (the RFC 3339 shape and a warning-free parse), as a union of the same value already was:
            // `date_format` formats the parsed value back and compares strings, and no format writes `z`,
            // `-00:00` or a fraction of one, two, four or five digits back as it came.
            'lowercase z' => ['2026-03-10T12:00:00z', true, []],
            'lowercase z after a fraction' => ['2026-03-10T12:00:00.123z', true, []],
            'unknown local offset' => ['2026-03-10T12:00:00-00:00', true, []],
            'one fraction digit' => ['2026-03-10T12:00:00.5Z', true, []],
            'two fraction digits' => ['2026-03-10T12:00:00.12+02:00', true, []],
            'four fraction digits' => ['2026-03-10T12:00:00.1234Z', true, []],
            'five fraction digits' => ['2026-03-10T12:00:00.12345-05:30', true, []],
            // Refused everywhere the generator owns the check, and pinned so the reader above stays strict.
            'offset minute out of range' => ['2026-03-10T12:00:00+02:60', false, ['symfony' => true]],
            'offset hour 24' => ['2026-03-10T12:00:00+24:00', false, ['symfony' => true]],
            'leap second' => ['2026-03-10T23:59:60Z', false, ['symfony' => true]],
            // Not RFC 3339, accepted by all five: one of the shared patterns (see the support matrix's note).
            'no offset' => ['2026-03-10T12:00:00', true, []],
            'space separator, no offset' => ['2026-03-10 12:00:00', true, []],
            // Not RFC 3339, and not a shared pattern.
            'space separator, offset' => ['2026-03-10 12:00:00Z', false, ['symfony' => true]],
            // Since 2.15.163 yii3 matches the raw string against the interpreter's RFC 3339 shape before
            // `#[ToDateTime]`, whose `P` read all four as offsets.
            'offset without colon' => ['2026-03-10T12:00:00+0200', false, ['symfony' => true]],
            'offset of hours only' => ['2026-03-10T12:00:00+02', false, ['symfony' => true]],
            'zone name' => ['2026-03-10T12:00:00EST', false, ['symfony' => true]],
            // Laravel's `date_format` formatted `+25:00` back unchanged (laravel answered with a 500 from the
            // hydration after it); a `not_regex` refused it since 2.15.162, the RFC 3339 shape since 2.15.163.
            'offset hour out of range' => ['2026-03-10T12:00:00+25:00', false, ['symfony' => true]],
            // Neighbours every mode already accepted.
            'numeric offset' => ['2026-03-10T12:00:00-05:30', true, []],
            'fraction and Z' => ['2026-03-10T12:00:00.123456Z', true, []],
        ];
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function closedClassBesideAnObjectBranchCases(): array
    {
        return [
            'inline' => [['type' => 'object', 'required' => ['llama']], 'inline'],
            'ref' => [['$ref' => '#/components/schemas/Umbera'], 'ref'],
        ];
    }

    /**
     * A `oneOf` of a `format: date` string and a `format: date-time` string is ONE getter returning
     * `?DateTimeImmutable`, and both wire shapes belong to it. Runtime used to read only a top-level
     * `format`, found none, fell back to strict date-time and refused `"2026-12-01"` before the `oneOf`
     * was ever consulted — whichever order the branches came in.
     *
     * @return array<string, array{string, string, string}>
     */
    public static function dateOrDateTimeUnionCases(): array
    {
        $provided = [];
        foreach (['date first' => ['date', 'date-time'], 'date-time first' => ['date-time', 'date']] as $order => $formats) {
            foreach ([
                'date' => '"2026-12-01"',
                'date-time' => '"2026-12-01T10:00:00+00:00"',
                'Z date-time' => '"2026-12-01T10:00:00Z"',
                'midnight date-time' => '"2026-12-01T00:00:00Z"',
            ] as $shape => $validValue) {
                foreach ([
                    'impossible date' => '"2026-02-30"',
                    'garbage' => '"not a date"',
                    'empty' => '""',
                ] as $invalidShape => $invalidValue) {
                    $provided["{$order}, {$shape} / {$invalidShape}"] = [$formats[0], $formats[1], $validValue . '|' . $invalidValue];
                }
            }
        }

        return $provided;
    }

    /**
     * @return iterable<string, array{array<string, array<string, mixed>>, string, string}>
     */
    public static function crossBranchRequiredProvider(): iterable
    {
        $base = ['type' => 'object', 'properties' => ['name' => ['type' => 'string'], 'size' => ['type' => 'integer']]];
        $ref = ['$ref' => '#/components/schemas/Base'];
        $extra = ['extra' => ['type' => 'boolean']];

        yield 'a branch of required alone' => [['Base' => $base, 'Probe' => ['allOf' => [$ref, ['required' => ['name']]]]], '{"name":"a"}', '{}'];
        yield 'a typed branch of required alone' => [['Base' => $base, 'Probe' => ['allOf' => [$ref, ['type' => 'object', 'required' => ['name']]]]], '{"name":"a"}', '{"size":1}'];
        yield 'a branch with properties of its own' => [['Base' => $base, 'Probe' => ['allOf' => [$ref, ['type' => 'object', 'required' => ['name'], 'properties' => $extra]]]], '{"name":"a","extra":true}', '{"extra":true}'];
        yield 'beside the allOf' => [['Base' => $base, 'Probe' => ['required' => ['name'], 'allOf' => [$ref]]], '{"name":"a"}', '{}'];
        yield 'beside an allOf with a branch' => [['Base' => $base, 'Probe' => ['required' => ['name'], 'allOf' => [$ref, ['type' => 'object', 'properties' => $extra]]]], '{"name":"a"}', '{"extra":true}'];
        yield 'two inline branches' => [['Probe' => ['allOf' => [$base, ['required' => ['name']]]]], '{"name":"a"}', '{}'];
        // Two `$ref`s are merged rather than inherited, which is the other path a class is built by.
        yield 'two merged parents' => [
            [
                'Base' => $base,
                'Tagged' => ['type' => 'object', 'properties' => ['tag' => ['type' => 'string']]],
                'Probe' => ['allOf' => [$ref, ['$ref' => '#/components/schemas/Tagged'], ['required' => ['name', 'tag']]]],
            ],
            '{"name":"a","tag":"b"}',
            '{"name":"a"}',
        ];
        yield 'a grandparent property' => [
            [
                'Base' => $base,
                'Middle' => ['allOf' => [$ref, ['type' => 'object', 'properties' => $extra]]],
                'Probe' => ['allOf' => [['$ref' => '#/components/schemas/Middle'], ['required' => ['name']]]],
            ],
            '{"name":"a"}',
            '{"extra":true}',
        ];
        yield 'control: required in the parent' => [
            ['Base' => [...$base, 'required' => ['name']], 'Probe' => ['allOf' => [$ref, ['type' => 'object', 'properties' => $extra]]]],
            '{"name":"a"}',
            '{"extra":true}',
        ];
        yield 'control: required on the branch\'s own property' => [
            ['Base' => $base, 'Probe' => ['allOf' => [$ref, ['type' => 'object', 'required' => ['extra'], 'properties' => $extra]]]],
            '{"extra":true}',
            '{"name":"a"}',
        ];
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>, string}>
     */
    public static function restatedPropertyProvider(): iterable
    {
        $invalid = [
            'the parent\'s required' => '{"tag":"a","flag":true}',
            'the parent\'s maxLength' => '{"name":"abcd","tag":"a"}',
            'the branch\'s minLength' => '{"name":"a","tag":"a"}',
            'the parent\'s enum' => '{"name":"ab","tag":"zzz"}',
            'the parent\'s pattern' => '{"name":"AB","tag":"a"}',
        ];
        foreach (['inherited', 'merged', 'inline'] as $shape) {
            foreach (['typed' => ['type' => 'string', 'minLength' => 2], 'untyped' => ['minLength' => 2]] as $spelling => $restated) {
                foreach ($invalid as $rule => $json) {
                    yield $shape . ' ' . $spelling . ': ' . $rule => [$shape, $restated, $json];
                }
            }
            yield $shape . ' untyped: the parent\'s type' => [$shape, ['minLength' => 2], '{"name":12345,"tag":"a"}'];
            // The same keyword on both sides: neither value replaces the other, the stricter one decides.
            yield $shape . ' looser maxLength: the parent\'s' => [$shape, ['type' => 'string', 'maxLength' => 5], '{"name":"abcd","tag":"a"}'];
            yield $shape . ' tighter maxLength: the branch\'s' => [$shape, ['type' => 'string', 'maxLength' => 2], '{"name":"abc","tag":"a"}'];
            // Two patterns have no stricter one; both are kept and both must match.
            yield $shape . ' second pattern: the branch\'s' => [$shape, ['type' => 'string', 'pattern' => '^a'], '{"name":"bc","tag":"a"}'];
            yield $shape . ' second pattern: the parent\'s' => [$shape, ['type' => 'string', 'pattern' => '^a'], '{"name":"aB","tag":"a"}'];
        }
    }

    /**
     * @return iterable<string, array{bool, string, string}>
     */
    public static function implicitAllOfDiscriminatorProvider(): iterable
    {
        foreach (['explicit mapping' => true, 'no mapping' => false] as $spelling => $explicit) {
            yield $spelling . ': a cat' => [$explicit, '{"pet":{"kind":"Cat","name":"Tom","purr":true}}', '{"pet":{"kind":"Cat","purr":"loud"}}'];
            yield $spelling . ': a dog' => [$explicit, '{"pet":{"kind":"Dog","bark":true}}', '{"pet":{"kind":"Dog","bark":"loud"}}'];
            yield $spelling . ': the base\'s own rule' => [$explicit, '{"pet":{"kind":"Cat","name":"Tom"}}', '{"pet":{"kind":"Cat","name":5}}'];
        }
    }

    /**
     * The OAS `Pet`/`Cat`/`Dog` shape, with or without the mapping it implies.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function animalSchemas(bool $explicitMapping): array
    {
        $discriminator = ['propertyName' => 'kind'];
        if ($explicitMapping) {
            $discriminator['mapping'] = ['Cat' => '#/components/schemas/Cat', 'Dog' => '#/components/schemas/Dog'];
        }

        return [
            'Animal' => [
                'type' => 'object',
                'required' => ['kind'],
                'properties' => ['kind' => ['type' => 'string'], 'name' => ['type' => 'string']],
                'discriminator' => $discriminator,
            ],
            'Cat' => ['allOf' => [['$ref' => '#/components/schemas/Animal'], ['type' => 'object', 'properties' => ['purr' => ['type' => 'boolean']]]]],
            'Dog' => ['allOf' => [['$ref' => '#/components/schemas/Animal'], ['type' => 'object', 'properties' => ['bark' => ['type' => 'boolean']]]]],
        ];
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string, array<int, string>}>
     */
    public static function unionOfClassesProvider(): iterable
    {
        $alpha = ['$ref' => '#/components/schemas/Alpha'];
        $beta = ['$ref' => '#/components/schemas/Beta'];

        foreach (['oneOf', 'anyOf'] as $keyword) {
            yield $keyword . ' of two classes' => [[$keyword => [$alpha, $beta]], '{"f":{"a":"xy"}}', ['{"f":{"a":"x"}}', '{"f":{"b":5}}']];
            yield $keyword . ' of two classes or null' => [[$keyword => [$alpha, $beta, ['type' => 'null']]], '{"f":null}', ['{"f":{"a":"x"}}', '{"f":{"b":5}}']];
            yield $keyword . ' of classes in a list' => [['type' => 'array', 'items' => [$keyword => [$alpha, $beta]]], '{"f":[{"b":11}]}', ['{"f":[{"a":"x"}]}', '{"f":[{"b":5}]}']];
        }
        yield 'a discriminated oneOf' => [
            ['oneOf' => [$alpha, $beta], 'discriminator' => ['propertyName' => 'kind', 'mapping' => ['alpha' => '#/components/schemas/Alpha', 'beta' => '#/components/schemas/Beta']]],
            '{"f":{"kind":"beta","b":11}}',
            ['{"f":{"kind":"alpha","a":"x"}}', '{"f":{"kind":"beta","b":5}}'],
        ];
        yield 'control: a single class' => [$alpha, '{"f":{"a":"xy"}}', ['{"f":{"a":"x"}}']];
    }

    /**
     * @return iterable<string, array{string, array<int, string>, array<int, GenerationMode>}>
     */
    public static function scalarBesideClassProvider(): iterable
    {
        foreach (['anyOf', 'oneOf'] as $keyword) {
            yield $keyword . ': the class branch' => [$keyword, ['{"f":{"a":"x"}}'], [GenerationMode::Runtime, GenerationMode::Symfony]];
            yield $keyword . ': the scalar branches' => [$keyword, ['{"f":"abcd"}', '{"f":1}'], [GenerationMode::Runtime, GenerationMode::Symfony]];
        }
    }

    /**
     * @return iterable<string, array{array<string, mixed>, array<int, string>, array<int, string>}>
     */
    public static function classBranchBelowThePropertyProvider(): iterable
    {
        $union = static fn(string $keyword): array => [$keyword => [
            ['type' => 'string', 'maxLength' => 3],
            ['$ref' => '#/components/schemas/Alpha'],
        ]];
        foreach (['anyOf', 'oneOf'] as $keyword) {
            yield $keyword . ': list items' => [
                ['type' => 'array', 'items' => $union($keyword)],
                ['{"f":["ab",{"a":"xy"}]}'],
                ['{"f":["abcd"]}', '{"f":[{"a":"x"}]}'],
            ];
            yield $keyword . ': map values' => [
                ['type' => 'object', 'additionalProperties' => $union($keyword)],
                ['{"f":{"x":"ab","y":{"a":"xy"}}}'],
                ['{"f":{"x":"abcd"}}'],
            ];
        }
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>, string, string}>
     */
    public static function enumBesideAConstrainedStringProvider(): iterable
    {
        $digits = ['type' => 'string', 'pattern' => '^\d+$'];
        foreach (['oneOf', 'anyOf'] as $keyword) {
            yield $keyword . ': the enum, pattern' => [$keyword, $digits, '{"f":"red"}', '{"f":"abc"}'];
            yield $keyword . ': the other case, pattern' => [$keyword, $digits, '{"f":"blue"}', '{"f":true}'];
            yield $keyword . ': the pattern' => [$keyword, $digits, '{"f":"123"}', '{"f":"12a"}'];
            yield $keyword . ': the integer' => [$keyword, $digits, '{"f":42}', '{"f":null}'];
            yield $keyword . ': the enum, length' => [$keyword, ['type' => 'string', 'minLength' => 5], '{"f":"blue"}', '{"f":"abc"}'];
            yield $keyword . ': the string, length' => [$keyword, ['type' => 'string', 'minLength' => 5], '{"f":"longer"}', '{"f":"abcd"}'];
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function enumBranchBesideScalarProvider(): iterable
    {
        yield 'anyOf' => ['anyOf'];
        yield 'oneOf' => ['oneOf'];
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>, 1: array<int, string>, 2: array<int, string>, 3?: array<string, array<int, string>>}>
     */
    public static function objectBesideScalarProvider(): iterable
    {
        $shade = ['$ref' => '#/components/schemas/Shade'];
        $loose = ['$ref' => '#/components/schemas/Loose'];
        $inline = ['type' => 'object', 'required' => ['k'], 'properties' => ['k' => ['type' => 'integer']]];

        foreach (['anyOf', 'oneOf'] as $keyword) {
            yield $keyword . ': a class or a string' => [
                [$keyword => [$shade, ['type' => 'string']]],
                ['{"f":{"hue":"x"}}', '{"f":"ok"}'],
                ['{"f":5}', '{"f":true}', '{"f":[1]}', '{"f":{}}', '{"f":{"hue":5}}'],
            ];
            // A class nothing in it requires can be built from anything. Symfony's serializer tries the
            // class member first and, on 7.4.10, builds it from a scalar as well ("a scalar for a property
            // typed as a generated class"); newer releases refuse the scalar and fall through to the
            // string. A non-empty JSON list is the decoded `{"0":1}` once the framework has decoded it
            // ("a JSON array for a `type: object` property").
            yield $keyword . ': a class with nothing required or a string' => [
                [$keyword => [$loose, ['type' => 'string']]],
                ['{"f":{"hue":"x"}}', '{"f":{}}', '{"f":"ok"}'],
                ['{"f":5}', '{"f":true}', '{"f":[1]}', '{"f":{"hue":5}}'],
                [
                    GenerationMode::Symfony->value => ['{"f":5}', '{"f":true}', '{"f":[1]}'],
                    GenerationMode::Yii3->value => ['{"f":[1]}'],
                ],
            ];
            yield $keyword . ': a class or an integer' => [
                [$keyword => [$shade, ['type' => 'integer']]],
                ['{"f":{"hue":"x"}}', '{"f":3}'],
                ['{"f":"x"}', '{"f":{}}', '{"f":true}'],
            ];
            yield $keyword . ': an inline object or a string' => [
                [$keyword => [$inline, ['type' => 'string']]],
                ['{"f":{"k":1}}', '{"f":"s"}'],
                ['{"f":5}', '{"f":{}}', '{"f":{"k":"x"}}', '{"f":true}'],
            ];
            yield $keyword . ': a list of integers or a boolean' => [
                [$keyword => [['type' => 'array', 'items' => ['type' => 'integer']], ['type' => 'boolean']]],
                ['{"f":[1,2]}', '{"f":[]}', '{"f":true}'],
                ['{"f":["x"]}', '{"f":"x"}', '{"f":5}'],
            ];
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function libraryClassNameProvider(): iterable
    {
        foreach (['Widget', 'Context', 'Ignore', 'SerializedName', 'Assert', 'BackedEnum', 'DateTimeInterface', 'Validator', 'JsonSerializable', 'FormRequest', 'Rule'] as $component) {
            yield $component => [$component];
        }
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string, string}>
     */
    public static function integerExtremeLiteralProvider(): iterable
    {
        foreach (['smallest' => PHP_INT_MIN, 'largest' => PHP_INT_MAX, 'ordinary' => -5] as $label => $value) {
            yield $label . ': default' => [['type' => 'integer', 'default' => $value], '{}', '{"f":"x"}'];
            yield $label . ': enum case' => [
                ['type' => 'integer', 'enum' => [$value, 3]],
                sprintf('{"f":%d}', $value),
                '{"f":5}',
            ];
            yield $label . ': const' => [['type' => 'integer', 'const' => $value], sprintf('{"f":%d}', $value), '{"f":5}'];
        }
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string, string, array<string, array{expected: mixed, reason: string}>}>
     */
    public static function minPropertiesBesideExtraKeysProvider(): iterable
    {
        $uncountable = self::diverges(
            mode: GenerationMode::Symfony,
            expected: ['valid' => true, 'invalid' => true],
            reason: 'the serializer drops an undeclared key before validation, so on a schema that admits '
                . 'such keys the count is unknowable and the lower bound is not checked — a refusal there '
                . 'would refuse valid bodies (README.symfony: unknown JSON key)',
        );
        $schemaValue = ['additionalProperties' => ['type' => 'integer']];

        yield 'an extra key a value schema admits' => [$schemaValue, '{"alpha":"a","x":1}', '{"x":1}', self::diverges(
            mode: GenerationMode::Yii3,
            expected: ['valid' => false, 'invalid' => false],
            reason: 'OPEN, not a boundary: yii3 counts the declared properties of the hydrated object and '
                . 'refuses the valid body the way Symfony did — pinned so that fixing it fails here',
        )];
        yield 'too few keys where extras are admitted' => [$schemaValue, '{"alpha":"a","beta":"b"}', '{"alpha":"a"}', $uncountable];
        yield 'control: too few keys on a closed schema' => [['additionalProperties' => false], '{"alpha":"a","beta":"b"}', '{"alpha":"a"}', []];
        yield 'control: too few keys, unevaluated closed' => [['unevaluatedProperties' => false], '{"alpha":"a","count":1}', '{"alpha":"a"}', []];
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function symfonyOpenSchemaProvider(): iterable
    {
        yield 'an extra key any schema admits' => [['additionalProperties' => true], '{"alpha":"a","x1":"y"}'];
        yield 'an extra key a pattern admits' => [['patternProperties' => ['^x' => ['type' => 'integer']]], '{"alpha":"a","x1":1}'];
        yield 'a pattern beside a closed schema' => [['additionalProperties' => false, 'patternProperties' => ['^x' => ['type' => 'integer']]], '{"alpha":"a","x1":1}'];
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>, string, string, string}>
     */
    public static function closedComponentPositionProvider(): iterable
    {
        $ref = ['$ref' => '#/components/schemas/Inner'];
        $positions = [
            'alone' => [$ref, '%s'],
            'list item' => [['type' => 'array', 'items' => $ref], '[%s]'],
            'map value' => [['type' => 'object', 'additionalProperties' => $ref], '{"k":%s}'],
            'beside null' => [['anyOf' => [$ref, ['type' => 'null']]], '%s'],
        ];
        $invalid = [
            'additionalProperties' => '{"alpha":"ab","x":1}',
            'maxProperties' => '{"alpha":"a","beta":"b","gamma":"c","delta":"d"}',
            'dependentRequired' => '{"alpha":"a","gamma":"c"}',
        ];
        foreach ($positions as $position => [$property, $wrap]) {
            foreach ($invalid as $keyword => $value) {
                yield $position . ': ' . $keyword => [$position, $property, $wrap, $keyword, $value];
            }
        }
    }

    /**
     * @return iterable<string, array{bool, string, string}>
     */
    public static function plainStringDiscriminatorProvider(): iterable
    {
        yield 'unknown value' => [false, '{"f":{"kind":"Cat","lives":1}}', '{"f":{"kind":"Cow","lives":1}}'];
        yield 'the other variant\'s fields' => [false, '{"f":{"kind":"Dog","bark":true}}', '{"f":{"kind":"Dog","lives":1}}'];
        // The implicit map is the schema names behind the `$ref`s whichever keyword lists them.
        yield 'anyOf: unknown value' => [false, '{"f":{"kind":"Cat","lives":1}}', '{"f":{"kind":"Cow","lives":1}}', 'anyOf'];
        yield 'anyOf mapped: unknown value' => [true, '{"f":{"kind":"c","lives":1}}', '{"f":{"kind":"zz","lives":1}}', 'anyOf'];
        yield 'mapped: unknown value' => [true, '{"f":{"kind":"c","lives":1}}', '{"f":{"kind":"zz","lives":1}}'];
        yield 'mapped: a class name is not a mapped value' => [true, '{"f":{"kind":"d","bark":false}}', '{"f":{"kind":"Cat","lives":1}}'];
        yield 'mapped: the other variant\'s fields' => [true, '{"f":{"kind":"c","lives":1}}', '{"f":{"kind":"d","lives":1}}'];
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string, string}>
     */
    public static function booleanForIntegerProvider(): iterable
    {
        yield 'integer true' => [['type' => 'integer'], '{"f":1}', '{"f":true}'];
        yield 'integer false' => [['type' => 'integer'], '{"f":0}', '{"f":false}'];
        yield 'nullable integer' => [['type' => ['integer', 'null']], '{"f":null}', '{"f":true}'];
        yield 'int64' => [['type' => 'integer', 'format' => 'int64'], '{"f":5}', '{"f":true}'];
        yield 'number' => [['type' => 'number'], '{"f":1.5}', '{"f":true}'];
        yield 'int-backed enum' => [['$ref' => '#/components/schemas/Level'], '{"f":1}', '{"f":true}'];
        yield 'list of integers' => [['type' => 'array', 'items' => ['type' => 'integer']], '{"f":[1]}', '{"f":[true]}'];
        yield 'map of integers' => [['type' => 'object', 'additionalProperties' => ['type' => 'integer']], '{"f":{"a":1}}', '{"f":{"a":true}}'];
        yield 'integer of a referenced class' => [['$ref' => '#/components/schemas/Inner'], '{"f":{"n":1}}', '{"f":{"n":true}}'];
        yield 'integer of a list item class' => [['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Inner']], '{"f":[{"n":1}]}', '{"f":[{"n":true}]}'];
        yield 'integer of a map value class' => [['type' => 'object', 'additionalProperties' => ['$ref' => '#/components/schemas/Inner']], '{"f":{"a":{"n":1}}}', '{"f":{"a":{"n":true}}}'];
        yield 'integer two classes deep' => [['$ref' => '#/components/schemas/Outer'], '{"f":{"inner":{"n":1}}}', '{"f":{"inner":{"n":true}}}'];
        yield 'list of lists of integers' => [['type' => 'array', 'items' => ['type' => 'array', 'items' => ['type' => 'integer']]], '{"f":[[1]]}', '{"f":[[true]]}'];
    }

    /**
     * @return iterable<string, array{array<string, mixed>|null, string, string}>
     */
    public static function additionalPropertiesSchemaProvider(): iterable
    {
        $colors = ['$ref' => '#/components/schemas/Colors'];

        yield 'at the root' => [null, '{"name":"x","red":5}', '{"name":"x","red":"s"}'];
        yield 'behind a $ref' => [$colors, '{"f":{"name":"x","red":5}}', '{"f":{"name":"x","red":"s"}}'];
        yield 'in a list of them' => [['type' => 'array', 'items' => $colors], '{"f":[{"name":"x","red":5}]}', '{"f":[{"name":"x","red":"s"}]}'];
        yield 'a plain map' => [['type' => 'object', 'additionalProperties' => ['type' => 'integer']], '{"f":{"red":5}}', '{"f":{"red":"s"}}'];
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>, 1: string, 2: string, 3?: array<string, array{expected: array{valid: bool, invalid: bool}, reason: string}>}>
     */
    public static function nullableUnionProvider(): iterable
    {
        $animal = ['$ref' => '#/components/schemas/Animal'];
        $broken = '{"f":{"kind":"c"}}';

        yield 'oneOf with a null branch' => [['oneOf' => [$animal, ['type' => 'null']]], '{"f":null}', $broken];
        yield 'anyOf with a null branch' => [['anyOf' => [$animal, ['type' => 'null']]], '{"f":null}', $broken];
        yield 'null branch first' => [['oneOf' => [['type' => 'null'], $animal]], '{"f":null}', $broken];
        yield 'an OAS 3.0 nullable branch' => [['oneOf' => [$animal, ['nullable' => true]]], '{"f":null}', $broken];
        yield 'allOf with nullable' => [['allOf' => [$animal], 'nullable' => true], '{"f":null}', $broken];
        yield '$ref with nullable' => [[...$animal, 'nullable' => true], '{"f":null}', $broken];
        // The member is still checked once null is let through.
        yield 'oneOf with a null branch, a member' => [['oneOf' => [$animal, ['type' => 'null']]], '{"f":{"kind":"c","lives":9}}', $broken];
        yield 'oneOf with a null branch, an unknown value' => [['oneOf' => [$animal, ['type' => 'null']]], '{"f":{"kind":"d","size":2}}', '{"f":{"kind":"zz","size":2}}'];
        // Neighbours: without a null anywhere, null stays refused — and a plain object with a null branch
        // already admitted it.
        yield 'no null anywhere' => [$animal, '{"f":{"kind":"d","size":2}}', '{"f":null}'];
        yield 'a plain object or null' => [['oneOf' => [['$ref' => '#/components/schemas/Cat'], ['type' => 'null']]], '{"f":null}', $broken];
    }

    /**
     * @return iterable<string, array{array<string, mixed>, bool, string, string}>
     */
    public static function rawValueProvider(): iterable
    {
        $inlineEnum = ['type' => 'string', 'enum' => ['a', 'b']];
        $color = ['$ref' => '#/components/schemas/Color'];
        $widget = ['$ref' => '#/components/schemas/Widget'];
        $date = ['type' => 'string', 'format' => 'date'];
        $dateTime = ['type' => 'string', 'format' => 'date-time'];

        // An enum the hydrator cannot fill is left unset; optional, that read as "not sent".
        yield 'optional inline enum, unknown value' => [$inlineEnum, false, '{"f":"a"}', '{"f":"zzz"}'];
        yield 'optional enum $ref, unknown value' => [$color, false, '{"f":"red"}', '{"f":"zzz"}'];
        yield 'required inline enum, unknown value' => [$inlineEnum, true, '{"f":"b"}', '{"f":"zzz"}'];
        // Null for an optional property the schema does not let be null.
        yield 'optional object $ref, null' => [$widget, false, '{"f":{"id":1}}', '{"f":null}'];
        yield 'optional enum $ref, null' => [$color, false, '{"f":"blue"}', '{"f":null}'];
        yield 'optional inline enum, null' => [$inlineEnum, false, '{}', '{"f":null}'];
        yield 'optional string, null' => [['type' => 'string'], false, '{"f":"x"}', '{"f":null}'];
        yield 'optional nullable object $ref, null is fine' => [['oneOf' => [$widget, ['type' => 'null']]], false, '{"f":null}', '{"f":{"id":"x"}}'];
        yield 'optional nullable enum $ref, null is fine' => [[...$color, 'nullable' => true], false, '{"f":null}', '{"f":"zzz"}'];
        // An integer is not a date string, though the yii3 rule and the hydrator both take it as a timestamp.
        yield 'date given an integer' => [$date, true, '{"f":"2024-01-02"}', '{"f":20240102}'];
        yield 'optional date given an integer' => [$date, false, '{"f":"2024-01-02"}', '{"f":5}'];
        yield 'date-time given an integer' => [$dateTime, true, '{"f":"2024-01-02T03:04:05Z"}', '{"f":5}'];
        yield 'date given nonsense' => [$date, true, '{"f":"2024-01-02"}', '{"f":"nonsense"}'];
        // A union of scalars: the hydrator cast the value to one member, so nothing was refused.
        $numberOrBool = ['anyOf' => [['type' => 'number'], ['type' => 'boolean']]];
        yield 'number or boolean, a word' => [$numberOrBool, true, '{"f":1.5}', '{"f":"x"}'];
        yield 'number or boolean, a list' => [$numberOrBool, true, '{"f":true}', '{"f":[1]}'];
        yield 'number or boolean, an object' => [$numberOrBool, true, '{"f":2}', '{"f":{"a":1}}'];
        yield 'type list integer or boolean, a word' => [['type' => ['integer', 'boolean']], true, '{"f":3}', '{"f":"x"}'];
        yield 'type list integer or boolean, a fraction' => [['type' => ['integer', 'boolean']], true, '{"f":false}', '{"f":1.5}'];
        yield 'string or integer, a fraction' => [['oneOf' => [['type' => 'string'], ['type' => 'integer']]], true, '{"f":"x"}', '{"f":1.5}'];
        yield 'optional number or boolean, a word' => [$numberOrBool, false, '{}', '{"f":"x"}'];
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string, string}>
     */
    public static function deepCompositionProvider(): iterable
    {
        $listOf = static fn(array $items): array => ['type' => 'array', 'items' => $items];
        $mapOf = static fn(array $values): array => ['type' => 'object', 'additionalProperties' => $values];
        $shape = ['$ref' => '#/components/schemas/Shape'];
        $animal = ['$ref' => '#/components/schemas/Animal'];
        $plain = ['$ref' => '#/components/schemas/Plain'];

        yield 'control: plain list of lists' => [$listOf($listOf($plain)), '{"f":[[{"id":1}]]}', '{"f":[[{"id":"x"}]]}'];
        yield 'control: allOf one list deep' => [$listOf($shape), '{"f":[{"id":1,"side":2}]}', '{"f":[{"id":"x","side":2}]}'];
        yield 'allOf list of lists: parent property' => [$listOf($listOf($shape)), '{"f":[[{"id":1,"side":2}]]}', '{"f":[[{"id":"x","side":2}]]}'];
        yield 'allOf list of lists: own property' => [$listOf($listOf($shape)), '{"f":[[{"id":1,"side":2}]]}', '{"f":[[{"id":1}]]}'];
        yield 'allOf list of lists: a scalar item' => [$listOf($listOf($shape)), '{"f":[[{"id":1,"side":2}]]}', '{"f":[["str"]]}'];
        yield 'allOf map of lists' => [$mapOf($listOf($shape)), '{"f":{"a":[{"id":1,"side":2}]}}', '{"f":{"a":[{"id":"x","side":2}]}}'];
        yield 'allOf list of maps' => [$listOf($mapOf($shape)), '{"f":[{"a":{"id":1,"side":2}}]}', '{"f":[{"a":{"id":"x"}}]}'];
        yield 'union list of lists' => [$listOf($listOf($animal)), '{"f":[[{"kind":"cat","lives":9}]]}', '{"f":[[{"kind":"cat","lives":"x"}]]}'];
        yield 'union map of lists' => [$mapOf($listOf($animal)), '{"f":{"a":[{"kind":"dog","bark":true}]}}', '{"f":{"a":[{"kind":"dog"}]}}'];
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string, string}>
     */
    public static function discriminatedComponentBelowRawContainerProvider(): iterable
    {
        $shape = ['$ref' => '#/components/schemas/Shape'];
        $listOf = static fn(array $items): array => ['type' => 'array', 'items' => $items];
        $mapOf = static fn(array $values): array => ['type' => 'object', 'additionalProperties' => $values];
        $tupleTail = ['type' => 'array', 'prefixItems' => [['type' => 'integer']], 'items' => $shape];

        // Controls: one container down the variant is built, and refused by the serializer.
        yield 'control: list, no tag' => [$listOf($shape), '{"f":[{"kind":"oval","vole":"ab"}]}', '{"f":[{"vole":"g"}]}'];
        yield 'control: map, no tag' => [$mapOf($shape), '{"f":{"a":{"kind":"circle","vole":null}}}', '{"f":{"a":{"vole":"g"}}}'];
        yield 'control: tuple tail of a scalar' => [
            ['type' => 'array', 'prefixItems' => [['type' => 'integer']], 'items' => ['type' => 'string']],
            '{"f":[1,"ab"]}',
            '{"f":[1,2]}',
        ];

        yield 'tuple tail, no tag' => [$tupleTail, '{"f":[1,{"kind":"oval","vole":"ab"}]}', '{"f":[1,{"vole":"g"}]}'];
        yield 'tuple tail, the other member' => [$tupleTail, '{"f":[1,{"kind":"circle","vole":null}]}', '{"f":[1,{"kind":"oval","vole":"long"}]}'];
        yield 'tuple tail, wrong-typed field' => [$tupleTail, '{"f":[1,{"kind":"oval","vole":"ab"}]}', '{"f":[1,{"kind":"oval","vole":5}]}'];
        yield 'tuple tail, a string' => [$tupleTail, '{"f":[1,{"kind":"oval","vole":"ab"}]}', '{"f":[1,"long"]}'];
        yield 'tuple tail, two items' => [$tupleTail, '{"f":[-2,{"kind":"oval"},{"kind":"circle","vole":null}]}', '{"f":[-2,2,{"vole":"g"}]}'];
        yield 'tuple slot after a scalar' => [
            ['type' => 'array', 'prefixItems' => [['type' => 'integer'], $shape]],
            '{"f":[1,{"kind":"oval","vole":"ab"}]}',
            '{"f":[1,{"vole":"g"}]}',
        ];
        yield 'tuple slot alone' => [['type' => 'array', 'prefixItems' => [$shape]], '{"f":[{"kind":"circle","vole":null}]}', '{"f":[{"vole":"g"}]}'];
        yield 'list of lists' => [$listOf($listOf($shape)), '{"f":[[{"kind":"oval","vole":"ab"}]]}', '{"f":[[{"vole":"g"}]]}'];
        yield 'list of maps' => [$listOf($mapOf($shape)), '{"f":[{"a":{"kind":"oval","vole":"ab"}}]}', '{"f":[{"a":{"vole":"g"}}]}'];
        yield 'map of lists' => [$mapOf($listOf($shape)), '{"f":{"a":[{"kind":"circle","vole":null}]}}', '{"f":{"a":[{"vole":"g"}]}}'];
        yield 'map of tuples' => [$mapOf($tupleTail), '{"f":{"a":[1,{"kind":"oval","vole":"ab"}]}}', '{"f":{"a":[1,{"vole":"g"}]}}'];
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string, string}>
     */
    public static function regexEngineLimitProvider(): iterable
    {
        // A long run of letters is a JIT-stack error for this alternation inside a repeat.
        $letters = '^(?:[a-z]|_)+$';
        $percent = ['type' => 'integer', 'minimum' => 0, 'maximum' => 100];
        $longKey = str_repeat('a', 20000);
        yield 'patternProperties: a key the engine gives up on' => [
            ['type' => 'object', 'patternProperties' => [$letters => $percent]],
            '{"f":{"max_items":5}}',
            (string)json_encode(['f' => [$longKey => -999999]]),
        ];
        yield 'patternProperties: a short key out of range' => [
            ['type' => 'object', 'patternProperties' => [$letters => $percent]],
            '{"f":{"max_items":5}}',
            '{"f":{"max_items":999999}}',
        ];

        // Nested quantifiers: thirty letters and a stray character exhaust the backtrack limit.
        $nested = '^(?:(a+)+b|a+)$';
        yield 'patternProperties: a backtracking key' => [
            ['type' => 'object', 'patternProperties' => [$nested => $percent]],
            '{"f":{"aaa":5}}',
            (string)json_encode(['f' => [str_repeat('a', 30) . '!' => -5]]),
        ];
        $manyKeys = [];
        for ($index = 0; $index < 20000; $index++) {
            $manyKeys[str_repeat('a', 30) . '!' . $index] = 1;
        }
        yield 'patternProperties: twenty thousand backtracking keys' => [
            ['type' => 'object', 'patternProperties' => [$nested => $percent]],
            '{"f":{"aaa":5}}',
            (string)json_encode(['f' => $manyKeys]),
        ];

        $tag = '(?:<|%3[cC])(?:[a-z]|\s)*script';
        $hidden = '<' . str_repeat('a', 20000) . 'script>alert(1)</script>';
        yield 'not pattern: a value the engine gives up on' => [
            ['type' => 'string', 'maxLength' => 100000, 'not' => ['pattern' => $tag]],
            '{"f":"hello"}',
            (string)json_encode(['f' => $hidden]),
        ];
        yield 'not pattern: a short forbidden value' => [
            ['type' => 'string', 'maxLength' => 100000, 'not' => ['pattern' => $tag]],
            '{"f":"hello"}',
            '{"f":"<aaascript>"}',
        ];
        yield 'if pattern: a value the engine gives up on' => [
            ['type' => 'string', 'maxLength' => 100000, 'if' => ['pattern' => $tag], 'then' => ['maxLength' => 0]],
            '{"f":"hello"}',
            (string)json_encode(['f' => $hidden]),
        ];
        yield 'if pattern: a short value that takes then' => [
            ['type' => 'string', 'maxLength' => 100000, 'if' => ['pattern' => $tag], 'then' => ['maxLength' => 0]],
            '{"f":"hello"}',
            '{"f":"<aaascript>"}',
        ];
        yield 'propertyNames not pattern: a key the engine gives up on' => [
            ['type' => 'object', 'propertyNames' => ['not' => ['pattern' => $tag]]],
            '{"f":{"hello":1}}',
            (string)json_encode(['f' => [$hidden => 1]]),
        ];
        yield 'propertyNames not pattern: a short forbidden key' => [
            ['type' => 'object', 'propertyNames' => ['not' => ['pattern' => $tag]]],
            '{"f":{"hello":1}}',
            '{"f":{"<script>":1}}',
        ];

        yield 'pattern under maxLength: a long backtracking value' => [
            ['type' => 'string', 'maxLength' => 64, 'pattern' => '^(\w+\s?)*$'],
            '{"f":"alpha beta"}',
            (string)json_encode(['f' => str_repeat('a', 5000) . '!']),
        ];
        yield 'pattern: a short backtracking value' => [
            ['type' => 'string', 'maxLength' => 64, 'pattern' => '^(\w+\s?)*$'],
            '{"f":"alpha beta"}',
            (string)json_encode(['f' => str_repeat('a', 30) . '!']),
        ];
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string, string}>
     */
    public static function regexEngineLimitOverManyItemsProvider(): iterable
    {
        // A common "words" pattern; each item below burns the whole backtrack limit.
        $words = ['type' => 'string', 'maxLength' => 64, 'pattern' => '^([a-zA-Z0-9]+\s?)*$'];
        $burning = str_repeat('a', 26) . '!';
        $burningList = array_fill(start_index: 0, count: 10000, value: $burning);
        $named = ['type' => 'object', 'required' => ['name'], 'properties' => ['name' => $words]];
        $withWidget = static function (array $propertySchema) use ($named): array {
            $spec = self::probeSpec($propertySchema);
            $spec['components']['schemas']['Widget'] = $named;

            return $spec;
        };
        $widgets = ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Widget']];

        yield 'items pattern: ten thousand backtracking items' => [
            self::probeSpec(['type' => 'array', 'items' => $words]),
            '{"f":["alpha beta","gamma"]}',
            (string)json_encode(['f' => $burningList]),
        ];
        yield 'items pattern: one short mismatch' => [
            self::probeSpec(['type' => 'array', 'items' => $words]),
            '{"f":["alpha beta","gamma"]}',
            '{"f":["alpha","beta!"]}',
        ];
        yield 'items pattern under maxItems: ten thousand backtracking items' => [
            self::probeSpec(['type' => 'array', 'maxItems' => 20, 'items' => $words]),
            '{"f":["alpha beta","gamma"]}',
            (string)json_encode(['f' => $burningList]),
        ];
        yield 'items pattern under maxItems: too many good items' => [
            self::probeSpec(['type' => 'array', 'maxItems' => 2, 'items' => $words]),
            '{"f":["alpha beta","gamma"]}',
            '{"f":["alpha","beta","gamma"]}',
        ];
        yield 'items pattern: an item over its maxLength' => [
            self::probeSpec(['type' => 'array', 'items' => $words]),
            '{"f":["alpha beta","gamma"]}',
            (string)json_encode(['f' => ['alpha', str_repeat('b', 65)]]),
        ];
        yield 'items pattern: an item of the wrong type' => [
            self::probeSpec(['type' => 'array', 'items' => $words]),
            '{"f":["alpha beta","gamma"]}',
            '{"f":["alpha",7]}',
        ];
        yield 'nested items pattern: ten thousand backtracking items' => [
            self::probeSpec(['type' => 'array', 'items' => ['type' => 'array', 'items' => $words]]),
            '{"f":[["alpha beta"],["gamma"]]}',
            (string)json_encode(['f' => [$burningList]]),
        ];
        yield 'nested items pattern: one short mismatch' => [
            self::probeSpec(['type' => 'array', 'items' => ['type' => 'array', 'items' => $words]]),
            '{"f":[["alpha beta"],["gamma"]]}',
            '{"f":[["alpha"],["beta!"]]}',
        ];
        yield 'map values pattern: ten thousand backtracking values' => [
            self::probeSpec(['type' => 'object', 'additionalProperties' => $words]),
            '{"f":{"red":"alpha beta","blue":"gamma"}}',
            (string)json_encode(['f' => array_combine(
                keys: array_map(callback: static fn(int $i): string => 'k' . $i, array: range(0, 9999)),
                values: $burningList,
            )]),
        ];
        yield 'map values pattern: one short mismatch' => [
            self::probeSpec(['type' => 'object', 'additionalProperties' => $words]),
            '{"f":{"red":"alpha beta","blue":"gamma"}}',
            '{"f":{"red":"alpha","blue":"beta!"}}',
        ];
        yield 'inline object items pattern: one short mismatch' => [
            self::probeSpec(['type' => 'array', 'items' => $named]),
            '{"f":[{"name":"alpha beta"},{"name":"gamma"}]}',
            '{"f":[{"name":"alpha"},{"name":"beta!"}]}',
        ];
        yield '$ref items pattern: one short mismatch' => [
            $withWidget($widgets),
            '{"f":[{"name":"alpha beta"},{"name":"gamma"}]}',
            '{"f":[{"name":"alpha"},{"name":"beta!"}]}',
        ];
        yield '$ref items pattern: a missing name' => [
            $withWidget($widgets),
            '{"f":[{"name":"alpha beta"},{"name":"gamma"}]}',
            '{"f":[{"name":"alpha"},{}]}',
        ];
        yield '$ref property pattern: one short mismatch' => [
            $withWidget(['$ref' => '#/components/schemas/Widget']),
            '{"f":{"name":"alpha beta"}}',
            '{"f":{"name":"beta!"}}',
        ];
        yield 'property pattern: one short mismatch' => [
            self::probeSpec($words),
            '{"f":"alpha beta"}',
            '{"f":"beta!"}',
        ];
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string, string}>
     */
    public static function regexEngineLimitOverManyObjectsProvider(): iterable
    {
        $words = ['type' => 'string', 'maxLength' => 64, 'pattern' => '^([a-zA-Z0-9]+\s?)*$'];
        $named = ['type' => 'object', 'required' => ['name'], 'properties' => ['name' => $words]];
        $burningObjects = (string)json_encode([
            'f' => array_fill(start_index: 0, count: 3000, value: ['name' => str_repeat('a', 26) . '!']),
        ]);
        $validJson = '{"f":[{"name":"alpha beta"},{"name":"gamma"}]}';

        yield 'inline object items' => [
            self::probeSpec(['type' => 'array', 'items' => $named]),
            $validJson,
            $burningObjects,
        ];

        $spec = self::probeSpec(['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Widget']]);
        $spec['components']['schemas']['Widget'] = $named;
        yield '$ref items' => [$spec, $validJson, $burningObjects];
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string, string, array{valid: bool, invalid: bool, quick: bool}}>
     */
    public static function anyOfBranchTheEngineGivesUpOnProvider(): iterable
    {
        $words = ['type' => 'string', 'pattern' => '^([a-zA-Z0-9]+\s?)*$'];
        $short = ['type' => 'string', 'maxLength' => 64];
        $burning = str_repeat('a', 26) . '!';
        $burningList = (string)json_encode(['f' => array_fill(start_index: 0, count: 3000, value: $burning)]);
        $refused = ['valid' => true, 'invalid' => false, 'quick' => true];

        yield 'items anyOf: pattern first, three thousand backtracking items' => [
            ['type' => 'array', 'items' => ['anyOf' => [$words, $short]]],
            '{"f":["alpha beta","gamma"]}',
            $burningList,
            $refused,
        ];
        // `gamma!` is a quick mismatch of the pattern that the length branch takes; the long value is
        // refused by both branches at once, without a backtrack.
        yield 'items anyOf: pattern first, ordinary values' => [
            ['type' => 'array', 'items' => ['anyOf' => [$words, $short]]],
            '{"f":["alpha beta","gamma!"]}',
            (string)json_encode(['f' => ['alpha', '!' . str_repeat('b', 65)]]),
            $refused,
        ];
        yield 'items anyOf: length first, the pattern never runs' => [
            ['type' => 'array', 'items' => ['anyOf' => [$short, $words]]],
            '{"f":["alpha beta","gamma"]}',
            $burningList,
            ['valid' => true, 'invalid' => true, 'quick' => true],
        ];
        yield 'items anyOf: pattern first, no branch can take the value' => [
            ['type' => 'array', 'items' => ['anyOf' => [$words, ['type' => 'string', 'maxLength' => 3]]]],
            '{"f":["alpha beta","gamma"]}',
            $burningList,
            $refused,
        ];
        yield 'property anyOf: pattern first, one backtracking value' => [
            ['anyOf' => [$words, $short]],
            '{"f":"alpha beta"}',
            (string)json_encode(['f' => $burning]),
            $refused,
        ];
        yield 'property anyOf: pattern first, ordinary values' => [
            ['anyOf' => [$words, $short]],
            '{"f":"gamma!"}',
            (string)json_encode(['f' => '!' . str_repeat('b', 65)]),
            $refused,
        ];
        yield 'property anyOf: length first, the pattern never runs' => [
            ['anyOf' => [$short, $words]],
            '{"f":"alpha beta"}',
            (string)json_encode(['f' => $burning]),
            ['valid' => true, 'invalid' => true, 'quick' => true],
        ];
        // The pattern one level down inside the branch: Symfony read only a top-level `pattern` as the
        // sign to check the anyOf in its interpreter, so these went to Assert\AtLeastOneOf with the
        // nested pattern dropped, and the sibling took the value the other modes refuse.
        yield 'property anyOf: pattern under allOf in the branch' => [
            ['anyOf' => [['type' => 'string', 'allOf' => [['pattern' => $words['pattern']]]], $short]],
            '{"f":"alpha beta"}',
            (string)json_encode(['f' => $burning]),
            $refused,
        ];
        yield 'property anyOf: pattern in an anyOf inside the branch' => [
            ['anyOf' => [['anyOf' => [$words, ['type' => 'string', 'maxLength' => 3]]], $short]],
            '{"f":"alpha beta"}',
            (string)json_encode(['f' => $burning]),
            $refused,
        ];
        yield 'property anyOf: pattern under not in the branch' => [
            ['anyOf' => [['type' => 'string', 'not' => ['pattern' => $words['pattern']]], $short]],
            '{"f":"alpha beta"}',
            (string)json_encode(['f' => $burning]),
            $refused,
        ];
        yield 'property anyOf: pattern under if in the branch' => [
            ['anyOf' => [['type' => 'string', 'if' => ['pattern' => $words['pattern']], 'then' => ['maxLength' => 64]], $short]],
            '{"f":"alpha beta"}',
            (string)json_encode(['f' => $burning]),
            $refused,
        ];
        yield 'property anyOf: no pattern anywhere, the sibling still decides' => [
            ['anyOf' => [['type' => 'string', 'allOf' => [['minLength' => 40]]], $short]],
            '{"f":"alpha beta"}',
            (string)json_encode(['f' => str_repeat('b', 65) . '!']),
            ['valid' => true, 'invalid' => true, 'quick' => true],
        ];
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string, string}>
     */
    public static function gaveUpPhraseInTheRequestProvider(): iterable
    {
        $mapOrOne = [
            'type' => 'object',
            'anyOf' => [
                ['additionalProperties' => ['type' => 'string', 'pattern' => '^a']],
                ['maxProperties' => 1],
            ],
        ];

        yield 'map key spelling the phrase, the sibling matches' => [
            $mapOrOne,
            '{"f":{"x the regex engine gave up on pattern y":"b"}}',
            '{"f":{"x":"b","y":"c"}}',
        ];
        yield 'ordinary map key, the sibling matches' => [
            $mapOrOne,
            '{"f":{"x":"b"}}',
            '{"f":{"x the regex engine gave up on pattern y":"b","y":"c"}}',
        ];
        yield 'map key spelling the phrase, the pattern branch matches' => [
            $mapOrOne,
            '{"f":{"x the regex engine gave up on pattern y":"alpha","z":"amber"}}',
            '{"f":{"x the regex engine gave up on pattern y":"alpha","z":"blue"}}',
        ];
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string, string}>
     */
    public static function inlineEnumAnyOfBranchProvider(): iterable
    {
        $colors = ['type' => 'string', 'enum' => ['zz', 'teal']];
        $startsWithA = ['type' => 'string', 'pattern' => '^a'];
        $oneChar = ['type' => 'string', 'maxLength' => 1];

        yield 'pattern sibling, a member' => [self::probeSpec(['anyOf' => [$startsWithA, $colors]]), '{"f":"zz"}', '{"f":"qq"}'];
        yield 'pattern sibling, the sibling matches' => [self::probeSpec(['anyOf' => [$startsWithA, $colors]]), '{"f":"amber"}', '{"f":"qq"}'];
        yield 'length sibling, a member' => [self::probeSpec(['anyOf' => [$oneChar, $colors]]), '{"f":"teal"}', '{"f":"qq"}'];
        yield 'length sibling, the sibling matches' => [self::probeSpec(['anyOf' => [$oneChar, $colors]]), '{"f":"q"}', '{"f":"qq"}'];

        $spec = self::probeSpec(['anyOf' => [$startsWithA, ['$ref' => '#/components/schemas/Color']]]);
        $spec['components']['schemas']['Color'] = $colors;
        yield '$ref enum, a member' => [$spec, '{"f":"teal"}', '{"f":"qq"}'];
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string, string, array{valid: bool, invalid: bool}}>
     */
    public static function uncompilablePatternProvider(): iterable
    {
        $lookbehind = ['type' => 'string', 'pattern' => '(?<=a+)b'];
        $short = ['type' => 'string', 'maxLength' => 5];
        $decided = ['valid' => true, 'invalid' => false];

        yield 'anyOf: the sibling takes the value' => [
            ['anyOf' => [$lookbehind, $short]],
            '{"f":"xyz"}',
            '{"f":"abcdefgh"}',
            $decided,
        ];
        yield 'anyOf over items: the sibling takes each value' => [
            ['type' => 'array', 'items' => ['anyOf' => [$lookbehind, $short]]],
            '{"f":["xyz","ab"]}',
            '{"f":["xyz","abcdefgh"]}',
            $decided,
        ];
        yield 'oneOf: the sibling is the one match' => [
            ['oneOf' => [$lookbehind, $short]],
            '{"f":"xyz"}',
            '{"f":"abcdefgh"}',
            $decided,
        ];
        yield 'not: the pattern matches nothing' => [
            ['type' => 'string', 'not' => ['pattern' => '(?<=a+)b']],
            '{"f":"xyz"}',
            '{"f":7}',
            $decided,
        ];
        yield 'if: the condition does not hold, else applies' => [
            ['type' => 'string', 'if' => ['pattern' => '(?<=a+)b'], 'then' => ['maxLength' => 0], 'else' => ['maxLength' => 5]],
            '{"f":"xyz"}',
            '{"f":"abcdefgh"}',
            $decided,
        ];
        yield 'plain pattern: no value can pass' => [
            $lookbehind,
            '{"f":"xyz"}',
            '{"f":"ab"}',
            ['valid' => false, 'invalid' => false],
        ];
    }

    /**
     * The usual verdict, plus whether the invalid payload was answered within the budget. The classes
     * are generated and loaded by a warm-up run first, so the clock measures the request alone.
     *
     * @param array<string, mixed> $spec
     * @return array{valid: bool, invalid: bool, quick: bool}
     */
    private function timedVerdict(GenerationMode $mode, array $spec, string $key, string $validJson, string $invalidJson): array
    {
        $this->verdict(mode: $mode, spec: $spec, key: $key, validJson: $validJson, invalidJson: $validJson);
        $started = hrtime(true);
        $verdict = $this->verdict(mode: $mode, spec: $spec, key: $key, validJson: $validJson, invalidJson: $invalidJson);
        $seconds = (hrtime(true) - $started) / 1e9;

        // One second is the budget; the bound is generous because CI machines are slow, and the
        // failure it guards against took twenty.
        return [...$verdict, 'quick' => $seconds < 3.0];
    }

    /**
     * Runtime and Symfony only: they are the two modes that hydrate a union with no discriminator —
     * the Laravel modes and yii3 refuse to guess which member a payload is — so they are the two that
     * can be held to one answer on every shape the providers above list.
     *
     * @param array<string, mixed> $spec
     * @param array<int, string> $validJsons
     * @param array<int, string> $invalidJsons
     * @param array<int, GenerationMode> $modes
     */
    private function assertHydratingModesRefuse(
        array $spec,
        string $key,
        array $validJsons,
        array $invalidJsons,
        array $modes = [GenerationMode::Runtime, GenerationMode::Symfony],
    ): void {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        foreach ($modes as $mode) {
            foreach ($invalidJsons as $invalidJson) {
                foreach ($validJsons as $validJson) {
                    $this->assertSame(
                        expected: ['valid' => true, 'invalid' => false],
                        actual: $this->verdict(
                            mode: $mode,
                            spec: $spec,
                            key: $key,
                            validJson: $validJson,
                            invalidJson: $invalidJson,
                        ),
                        message: sprintf('%s: %s against %s', $mode->value, $invalidJson, $validJson),
                    );
                }
            }
        }
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private static function unionMemberSchemas(): array
    {
        return [
            'Alpha' => [
                'type' => 'object',
                'required' => ['a'],
                'properties' => ['kind' => ['type' => 'string'], 'a' => ['type' => 'string', 'minLength' => 2]],
            ],
            'Beta' => [
                'type' => 'object',
                'required' => ['b'],
                'properties' => ['kind' => ['type' => 'string'], 'b' => ['type' => 'integer', 'minimum' => 10]],
            ],
        ];
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>, 1: array<string, bool|null>}>
     */
    public static function nullableEnumBesideDateProvider(): iterable
    {
        $notScalar = [
            '{"okapi":[2]}' => false,
            '{"okapi":{"a":1}}' => false,
            '{"okapi":"x"}' => false,
        ];

        // Cause: a `null` branch.
        yield 'null branch' => [
            ['anyOf' => [['enum' => [0]], ['type' => 'string', 'format' => 'date'], ['type' => 'null']]],
            $notScalar + [
                '{"okapi":0}' => true,
                '{"okapi":"2020-01-01"}' => true,
                '{"okapi":null}' => true,
                '{"okapi":1}' => false,
            ],
        ];
        // Cause: the 3.0 `nullable`.
        yield 'nullable keyword' => [
            ['anyOf' => [['enum' => ['red']], ['type' => 'string', 'format' => 'date']], 'nullable' => true],
            $notScalar + [
                '{"okapi":"red"}' => true,
                '{"okapi":"2020-01-01"}' => true,
                '{"okapi":null}' => true,
                '{"okapi":0}' => false,
            ],
        ];
        // Cause: `oneOf` beside a date-time. `"x"` is left unasserted: Symfony mode's answer depends on
        // the serializer version.
        yield 'oneOf date-time' => [
            ['oneOf' => [['enum' => ['red']], ['type' => 'string', 'format' => 'date-time'], ['type' => 'null']]],
            ['{"okapi":"x"}' => null] + $notScalar + [
                '{"okapi":"red"}' => true,
                '{"okapi":"2020-01-01T10:00:00Z"}' => true,
                '{"okapi":null}' => true,
            ],
        ];
        yield 'not nullable' => [
            ['anyOf' => [['enum' => [0]], ['type' => 'string', 'format' => 'date']]],
            $notScalar + [
                '{"okapi":0}' => true,
                '{"okapi":"2020-01-01"}' => true,
                '{"okapi":null}' => false,
            ],
        ];
        yield 'integer beside a date' => [
            ['anyOf' => [['type' => 'integer'], ['type' => 'string', 'format' => 'date']], 'nullable' => true],
            $notScalar + [
                '{"okapi":1}' => true,
                '{"okapi":"2020-01-01"}' => true,
                '{"okapi":null}' => true,
            ],
        ];
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>}>
     */
    public static function discriminatedMemberOnItsOwnProvider(): iterable
    {
        // Cause: the base's `from()` checks the tag on a member call.
        yield 'anyOf holder' => [['anyOf' => [['type' => 'array', 'items' => ['type' => 'string']], ['$ref' => '#/components/schemas/Kit']]]];
        // Cause: the base's constructor takes the tag as a plain `string`.
        yield 'reference' => [['$ref' => '#/components/schemas/Kit']];
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>, 1: array<string, bool|null>, 2: list<string>, 3?: array<string, array<string, bool|null>>}>
     */
    public static function allOfUnionWithConstraintMembersProvider(): iterable
    {
        $mapOrInteger = ['anyOf' => [['type' => 'object', 'additionalProperties' => ['type' => 'string']], ['type' => 'integer']]];
        $mapOrIntegerPayloads = [
            '{"zebu":{"a":"s"}}' => true,
            '{"zebu":3}' => true,
            '{"zebu":{"a":5}}' => false,
            '{"zebu":"s"}' => false,
        ];
        $capped = $mapOrIntegerPayloads + [
            '{"zebu":{"a":"s","b":"t","c":"u"}}' => true,
            '{"zebu":{"a":"s","b":"t","c":"u","d":"v"}}' => false,
        ];

        // Cause: a keyword-only member beside the union.
        yield 'maxProperties member' => [
            ['allOf' => [$mapOrInteger, ['maxProperties' => 3]]],
            $capped,
            ['{"zebu":{"a":"s"}}', '{"zebu":3}'],
        ];
        // Cause: a member that only annotates.
        yield 'description member' => [
            ['allOf' => [$mapOrInteger, ['description' => 'd']]],
            $mapOrIntegerPayloads + ['{"zebu":{"a":"s","b":"t","c":"u","d":"v"}}' => true],
            ['{"zebu":{"a":"s"}}', '{"zebu":3}'],
        ];
        yield 'minimum member' => [
            ['allOf' => [$mapOrInteger, ['minimum' => 1]]],
            $mapOrIntegerPayloads + ['{"zebu":0}' => false],
            ['{"zebu":{"a":"s"}}', '{"zebu":3}'],
        ];
        // The member's `type: object` holds beside the union: the integer branch is out.
        yield 'object type member' => [
            ['allOf' => [$mapOrInteger, ['type' => 'object', 'maxProperties' => 3]]],
            ['{"zebu":3}' => false] + $capped,
            ['{"zebu":{"a":"s"}}'],
        ];
        // Cause: a `$ref` member inside the union.
        yield 'reference in the union' => [
            ['allOf' => [['oneOf' => [['$ref' => '#/components/schemas/Scarlet'], ['type' => 'array', 'items' => ['type' => 'integer']]]], ['maxProperties' => 3]]],
            [
                '{"zebu":{"otter":"o"}}' => true,
                '{"zebu":[1,2]}' => true,
                '{"zebu":{"otter":5}}' => false,
                '{"zebu":{}}' => false,
                '{"zebu":3}' => false,
                '{"zebu":"s"}' => false,
            ],
            ['{"zebu":{"otter":"o"}}', '{"zebu":[1,2]}'],
            // README.support-matrix, the EMPTY JSON container row: the framework hands symfony and yii3
            // the body decoded, `{}` is the empty list there, and the `array` member takes it.
            ['symfony' => ['{"zebu":{}}' => true], 'yii3' => ['{"zebu":{}}' => true]],
        ];
        // Cause: an inline object member inside the union.
        yield 'inline object in the union' => [
            ['allOf' => [['oneOf' => [['type' => 'object', 'properties' => ['gibbon' => ['type' => 'integer']], 'required' => ['gibbon']], ['type' => 'string']]], ['maxProperties' => 3]]],
            [
                '{"zebu":"x"}' => true,
                '{"zebu":{"gibbon":1}}' => true,
                '{"zebu":{"gibbon":"x"}}' => false,
                '{"zebu":{}}' => false,
                '{"zebu":3}' => false,
            ],
            ['{"zebu":"x"}', '{"zebu":{"gibbon":1}}'],
        ];
        // Cause: the same `allOf` one level down — a list item, a map value, a union member.
        $cappedUnion = ['allOf' => [$mapOrInteger, ['maxProperties' => 3]]];
        yield 'list item' => [
            ['type' => 'array', 'items' => $cappedUnion],
            [
                '{"zebu":[3,{"a":"s"}]}' => true,
                '{"zebu":[{"a":5}]}' => false,
                '{"zebu":[{"a":"s","b":"t","c":"u","d":"v"}]}' => false,
                '{"zebu":["s"]}' => false,
            ],
            ['{"zebu":[3,{"a":"s"}]}'],
        ];
        yield 'map value' => [
            ['type' => 'object', 'additionalProperties' => $cappedUnion],
            [
                '{"zebu":{"k":3,"j":{"a":"s"}}}' => true,
                '{"zebu":{"j":{"a":5}}}' => false,
                '{"zebu":{"j":{"a":"s","b":"t","c":"u","d":"v"}}}' => false,
            ],
            ['{"zebu":{"k":3,"j":{"a":"s"}}}'],
        ];
        yield 'union member' => [
            ['oneOf' => [['type' => 'string'], $cappedUnion]],
            [...$capped, '{"zebu":"s"}' => true, '{"zebu":true}' => false],
            ['{"zebu":{"a":"s"}}', '{"zebu":3}', '{"zebu":"s"}'],
        ];
        // Pinned: the one-member wrapper, and the keyword beside the union.
        yield 'one-member wrapper' => [
            ['allOf' => [$mapOrInteger]],
            $mapOrIntegerPayloads,
            ['{"zebu":{"a":"s"}}', '{"zebu":3}'],
        ];
        yield 'maxProperties beside the union' => [
            $mapOrInteger + ['maxProperties' => 3],
            $capped,
            ['{"zebu":{"a":"s"}}', '{"zebu":3}'],
        ];
    }

    /**
     * @return iterable<string, array{0: array<string, array<string, mixed>>, 1: array<string, bool|null>, 2: array<string, string|null>, 3?: array<string, array<string, bool|null>>}>
     */
    public static function componentAllOfOfAUnionProvider(): iterable
    {
        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];
        $members = [
            'Cat' => ['type' => 'object', 'properties' => ['paw' => ['type' => 'string']], 'required' => ['paw']],
            'Dog' => ['type' => 'object', 'properties' => ['bark' => ['type' => 'integer']], 'required' => ['bark']],
        ];
        $plum = ['Plum' => ['oneOf' => [$ref('Cat'), $ref('Dog')]]] + $members;
        $unionOnly = [
            '{"lynx":{"paw":"x"}}' => true,
            '{"lynx":{"bark":1}}' => true,
            '{"lynx":{}}' => false,
            '{"lynx":{"paw":5}}' => false,
            '{"lynx":{"paw":"x","bark":1}}' => false,
        ];
        $withTail = [
            '{"lynx":{"paw":"x","tail":"t"}}' => true,
            '{"lynx":{"bark":1}}' => true,
            '{"lynx":{"tail":"t"}}' => false,
            '{"lynx":{"paw":"x","tail":5}}' => false,
            '{"lynx":{"paw":"x","bark":1}}' => false,
        ];
        $tail = ['type' => 'object', 'properties' => ['tail' => ['type' => 'string']]];
        $tailWrittenBack = [
            '{"lynx":{"paw":"x","tail":"t"}}' => null,
            '{"lynx":{"bark":1}}' => null,
        ];

        // Cause: one `$ref` to a union — runtime extended the interface.
        yield 'one reference to a union' => [
            $plum + ['Sepia' => ['allOf' => [$ref('Plum')], 'description' => 'x']],
            $unionOnly,
            ['{"lynx":{"paw":"x"}}' => null, '{"lynx":{"bark":1}}' => null],
        ];
        // Cause: a union reference beside an object member — runtime extended the interface, laravel
        // and laravel-data dropped the union.
        yield 'reference to a union beside an object' => [
            $plum + ['Sepia' => ['allOf' => [$ref('Plum'), $tail]]],
            $withTail,
            $tailWrittenBack,
        ];
        yield 'inline union beside an object' => [
            $members + ['Sepia' => ['allOf' => [['oneOf' => [$ref('Cat'), $ref('Dog')]], $tail]]],
            $withTail,
            $tailWrittenBack,
        ];
        // The same with a discriminator on the union.
        $kinded = [
            'Plum' => ['oneOf' => [$ref('Cat'), $ref('Dog')], 'discriminator' => ['propertyName' => 'kind']],
            'Cat' => ['type' => 'object', 'properties' => ['kind' => ['type' => 'string'], 'paw' => ['type' => 'string']], 'required' => ['kind', 'paw']],
            'Dog' => ['type' => 'object', 'properties' => ['kind' => ['type' => 'string'], 'bark' => ['type' => 'integer']], 'required' => ['kind', 'bark']],
        ];
        yield 'reference to a discriminated union beside an object' => [
            $kinded + ['Sepia' => ['allOf' => [$ref('Plum'), $tail]]],
            [
                '{"lynx":{"kind":"Cat","paw":"x","tail":"t"}}' => true,
                '{"lynx":{"kind":"Dog","bark":1}}' => true,
                '{"lynx":{"tail":"t"}}' => false,
                '{"lynx":{"kind":"Cat","tail":"t"}}' => false,
                '{"lynx":{"kind":"Cat","paw":"x","tail":5}}' => false,
            ],
            [
                '{"lynx":{"kind":"Cat","paw":"x","tail":"t"}}' => null,
                '{"lynx":{"kind":"Dog","bark":1}}' => null,
            ],
        ];
        // Pinned: the same union written beside the `allOf`.
        yield 'union beside an object allOf' => [
            $members + ['Sepia' => ['allOf' => [$tail], 'oneOf' => [$ref('Cat'), $ref('Dog')]]],
            $withTail,
            $tailWrittenBack,
        ];
        // Pinned: the classic discriminator variant `allOf: [$ref base, {…}]`, and the single-`$ref` child.
        yield 'discriminator base variant' => [
            [
                'Sepia' => [
                    'type' => 'object',
                    'properties' => ['kind' => ['type' => 'string']],
                    'required' => ['kind'],
                    'discriminator' => ['propertyName' => 'kind', 'mapping' => ['cat' => '#/components/schemas/Cat']],
                ],
                'Cat' => ['allOf' => [$ref('Sepia'), ['type' => 'object', 'properties' => ['paw' => ['type' => 'string']], 'required' => ['paw']]]],
            ],
            [
                '{"lynx":{"kind":"cat","paw":"x"}}' => true,
                '{"lynx":{"kind":"cat"}}' => false,
                '{"lynx":{"kind":"cat","paw":5}}' => false,
            ],
            ['{"lynx":{"kind":"cat","paw":"x"}}' => null],
        ];
        yield 'single reference child' => [
            $members + ['Sepia' => ['allOf' => [$ref('Cat')], 'description' => 'x']],
            [
                '{"lynx":{"paw":"x"}}' => true,
                '{"lynx":{}}' => false,
                '{"lynx":{"paw":5}}' => false,
            ],
            ['{"lynx":{"paw":"x"}}' => null],
        ];
    }

    /**
     * @return iterable<string, array{0: array<string, array<string, mixed>>, 1: array<string, bool|null>, 2: list<string>}>
     */
    public static function discriminatorMemberWithAllOfProvider(): iterable
    {
        $kitProperties = ['kind' => ['type' => 'string'], 'paw' => ['type' => 'string']];

        yield 'required keys in an allOf member' => [
            ['Kit' => ['type' => 'object', 'properties' => $kitProperties, 'allOf' => [['required' => ['kind', 'paw']]]]],
            [
                '{"lynx":{"kind":"Kit","paw":"x"}}' => true,
                '{"lynx":{"kind":"Dog","bark":1}}' => true,
                '{"lynx":{"kind":"Kit"}}' => false,
                '{"lynx":{"kind":"Cow"}}' => false,
            ],
            ['{"lynx":{"kind":"Kit","paw":"x"}}', '{"lynx":{"kind":"Dog","bark":1}}'],
        ];
        yield 'allOf of a reference and an object' => [
            [
                'Fur' => ['type' => 'object', 'properties' => ['kind' => ['type' => 'string']], 'required' => ['kind']],
                'Kit' => ['allOf' => [['$ref' => '#/components/schemas/Fur'], ['type' => 'object', 'properties' => ['paw' => ['type' => 'string']], 'required' => ['paw']]]],
            ],
            [
                '{"lynx":{"kind":"Kit","paw":"x"}}' => true,
                '{"lynx":{"kind":"Dog","bark":1}}' => true,
                '{"lynx":{"kind":"Kit"}}' => false,
                '{"lynx":{"kind":"Cow"}}' => false,
            ],
            ['{"lynx":{"kind":"Kit","paw":"x"}}', '{"lynx":{"kind":"Dog","bark":1}}'],
        ];
    }

    /**
     * @return iterable<string, array{0: string, 1: array<string, mixed>, 2: array<string, bool|null>}>
     */
    public static function unionBranchNamingAnAliasProvider(): iterable
    {
        $azure = [
            'type' => 'object',
            'properties' => ['walrus' => ['type' => 'string'], 'bison' => ['type' => 'string', 'maxLength' => 1]],
            'required' => ['walrus', 'bison'],
        ];
        $anyOfPayloads = [
            '{"tapir":{"walrus":"x","bison":"e"}}' => true,
            '{"tapir":5}' => true,
            '{"tapir":[1,"s"]}' => true,
            '{"tapir":{"bison":"eb"}}' => false,
            '{"tapir":{"walrus":"x","bison":"eb"}}' => false,
            '{"tapir":{"walrus":"x"}}' => false,
            '{"tapir":"s"}' => false,
        ];
        $anyOf = static fn(string $branchRef): array => ['anyOf' => [
            ['type' => 'integer'],
            ['$ref' => $branchRef],
            ['type' => 'array'],
        ]];
        // Cause: an `anyOf` let any object through the alias branch.
        yield 'anyOf branch naming an alias' => [
            'tapir',
            ['Azure' => $azure, 'Amber' => ['$ref' => '#/components/schemas/Azure'], 'Union' => $anyOf('#/components/schemas/Amber')],
            $anyOfPayloads,
        ];
        yield 'anyOf branch naming the component' => [
            'tapir',
            ['Azure' => $azure, 'Union' => $anyOf('#/components/schemas/Azure')],
            $anyOfPayloads,
        ];

        $teal = ['type' => 'object', 'properties' => ['otter' => ['type' => 'string']], 'required' => ['otter']];
        $oneOfPayloads = [
            '{"tern":{"otter":"x"}}' => true,
            '{"tern":true}' => true,
            '{"tern":[1,2]}' => true,
            '{"tern":{"otter":5}}' => false,
            // `{}` decodes to the same empty array as `[]`, which the list branch takes in the modes that
            // judge the decoded array: either answer, as long as it is not a crash.
            '{"tern":{}}' => null,
            '{"tern":["s"]}' => false,
            '{"tern":"s"}' => false,
        ];
        $oneOf = static fn(string $branchRef): array => ['oneOf' => [
            ['$ref' => $branchRef],
            ['type' => 'boolean'],
            ['type' => 'array', 'items' => ['type' => 'integer']],
        ]];
        // Cause: a `oneOf` refused every object as no branch.
        yield 'oneOf branch naming an alias' => [
            'tern',
            ['Teal' => $teal, 'Scarlet' => ['$ref' => '#/components/schemas/Teal'], 'Union' => $oneOf('#/components/schemas/Scarlet')],
            $oneOfPayloads,
        ];
        yield 'oneOf branch naming the component' => [
            'tern',
            ['Teal' => $teal, 'Union' => $oneOf('#/components/schemas/Teal')],
            $oneOfPayloads,
        ];
    }

    /**
     * @return array<string, array{0: array<string, array<string, mixed>>, 1: array<string, bool>, 2?: array<string, array<string, bool|null>>}>
     */
    public static function componentUnionMemberProvider(): array
    {
        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];
        $wrapped = static fn(array $schema): array => ['allOf' => [$schema]];
        $coral = ['type' => 'object', 'properties' => ['yak' => ['type' => 'integer']], 'required' => ['yak']];
        $umber = ['type' => 'object', 'properties' => ['robin' => ['type' => 'string']], 'required' => ['robin']];
        $objects = [
            '{"f":{"yak":1}}' => true,
            '{"f":{"robin":"x"}}' => true,
            '{"f":{"yak":"x"}}' => false,
            '{"f":{}}' => false,
            '{"f":{"robin":null}}' => false,
        ];

        return [
            // Pinned: bare `$ref` members always worked.
            'bare $ref members' => [
                ['Coral' => $coral, 'Umber' => $umber, 'Saffron' => ['oneOf' => [$ref('Coral'), $ref('Umber')]]],
                $objects,
            ],
            'every member an allOf-wrapped $ref' => [
                ['Coral' => $coral, 'Umber' => $umber, 'Saffron' => ['oneOf' => [$wrapped($ref('Coral')), $wrapped($ref('Umber'))]]],
                $objects,
            ],
            'an allOf-wrapped $ref beside a bare one' => [
                ['Coral' => $coral, 'Umber' => $umber, 'Saffron' => ['oneOf' => [$wrapped($ref('Coral')), $ref('Umber')]]],
                $objects,
            ],
            'an allOf-wrapped $ref with annotations beside it' => [
                ['Coral' => $coral, 'Umber' => $umber, 'Saffron' => ['anyOf' => [
                    $wrapped($ref('Coral')),
                    $wrapped($ref('Umber')) + ['title' => 'Object', 'deprecated' => false],
                ]]],
                ['{"f":{"yak":1}}' => true, '{"f":{"robin":"x"}}' => true, '{"f":{"yak":"x"}}' => false, '{"f":{}}' => false],
            ],
            'an allOf-wrapped enum $ref beside object $refs' => [
                [
                    'Amber' => ['type' => 'integer', 'enum' => [-25, -20]],
                    'Coral' => $coral,
                    'Umber' => $umber,
                    'Saffron' => ['anyOf' => [$wrapped($ref('Amber')), $ref('Coral'), $ref('Umber')]],
                ],
                ['{"f":-20}' => true, '{"f":{"yak":1}}' => true, '{"f":{"robin":"x"}}' => true, '{"f":-7}' => false, '{"f":{}}' => false],
                // Symfony's serializer builds the class whose name sorts first (README.support-matrix.md).
                ['symfony' => ['{"f":{"robin":"x"}}' => null]],
            ],
            'an allOf-wrapped closed object beside an allOf-wrapped $ref' => [
                [
                    'Coral' => ['type' => 'object', 'additionalProperties' => false],
                    'Umber' => ['type' => 'object', 'properties' => ['robin' => ['type' => 'string'], 'egret' => ['type' => 'integer']]],
                    'Saffron' => ['oneOf' => [$wrapped($ref('Coral')), $wrapped($ref('Umber'))]],
                ],
                ['{"f":{"egret":2}}' => true, '{"f":{"robin":"x"}}' => true, '{"f":{"egret":"x"}}' => false, '{"f":{}}' => false],
            ],
            'an allOf-wrapped property-less object beside an allOf-wrapped $ref' => [
                [
                    'Umber' => ['type' => 'object', 'properties' => ['llama' => ['type' => 'string'], 'egret' => ['type' => 'integer']]],
                    'Saffron' => ['oneOf' => [$wrapped(['type' => 'object', 'required' => ['yak']]), $wrapped($ref('Umber'))]],
                ],
                ['{"f":{"egret":2}}' => true, '{"f":{"yak":2,"egret":3}}' => false, '{"f":{"yak":1}}' => false, '{"f":{"egret":"x"}}' => false],
            ],
            'an allOf-wrapped enum-property $ref beside an allOf-wrapped property-less object' => [
                [
                    'Coral' => ['type' => 'object', 'properties' => ['yak' => ['type' => 'number', 'enum' => [-2.5]]]],
                    'Saffron' => ['oneOf' => [$wrapped($ref('Coral')), $wrapped(['type' => 'object', 'required' => ['llama']])]],
                ],
                ['{"f":{"yak":-2.5}}' => true, '{"f":{"llama":1,"yak":-6}}' => true, '{"f":{"yak":-6}}' => false, '{"f":{"llama":1}}' => false],
            ],
            'two property-less objects' => [
                ['Saffron' => ['oneOf' => [['type' => 'object', 'required' => ['yak']], ['type' => 'object', 'required' => ['llama']]]]],
                ['{"f":{"yak":1}}' => true, '{"f":{"llama":1}}' => true, '{"f":{"yak":1,"llama":1}}' => false, '{"f":{}}' => false, '{"f":3}' => false],
            ],
            'two allOf-wrapped property-less objects' => [
                ['Saffron' => ['oneOf' => [$wrapped(['type' => 'object', 'required' => ['yak']]), $wrapped(['type' => 'object', 'required' => ['llama']])]]],
                ['{"f":{"yak":1}}' => true, '{"f":{"llama":1}}' => true, '{"f":{"yak":1,"llama":1}}' => false, '{"f":{}}' => false],
            ],
            'two objects bounded by their key count' => [
                ['Saffron' => ['oneOf' => [['type' => 'object', 'minProperties' => 2], ['type' => 'object', 'maxProperties' => 1]]]],
                ['{"f":{}}' => true, '{"f":{"a":1,"b":2}}' => true, '{"f":"x"}' => false],
            ],
            'a property-less object beside an object of properties' => [
                ['Saffron' => ['oneOf' => [
                    ['type' => 'object', 'required' => ['yak']],
                    ['type' => 'object', 'properties' => ['llama' => ['type' => 'integer']], 'required' => ['llama']],
                ]]],
                ['{"f":{"yak":1}}' => true, '{"f":{"llama":1}}' => true, '{"f":{"yak":1,"llama":1}}' => false, '{"f":{"llama":"x"}}' => false],
            ],
        ];
    }

    /**
     * @return array<string, array{0: string, 1: array<string, mixed>, 2: array<string, array<string, mixed>>, 3: array<string, bool>, 4?: array<string, array<string, bool|null>>}>
     */
    public static function generationCoreShapeProvider(): array
    {
        $hueObject = ['type' => 'object', 'properties' => ['hue' => ['type' => 'integer']]];
        $openLime = ['Lime' => ['type' => 'object']];
        $closedLime = ['Lime' => ['type' => 'object', 'required' => ['hue'], 'properties' => ['hue' => ['type' => 'string']]]];
        $stringLime = ['Lime' => ['type' => 'string', 'minLength' => 2]];
        // A scalar for a property typed by a generated class: symfony/serializer 7.4.10 builds an empty
        // object from it, 8.x refuses it — `testComponentShapesGenerateAndValidateInEveryMode` owns that.
        $symfonyScalarForAClass = static fn(string ...$json): array => ['symfony' => array_fill_keys($json, null)];
        // A key `additionalProperties: {schema}` admits beside named properties: symfony and yii3 drop it
        // unchecked (README.support-matrix).
        $extraKeyDroppedUnchecked = static fn(string ...$json): array => [
            'symfony' => array_fill_keys($json, true),
            'yii3' => array_fill_keys($json, true),
        ];

        $tally = ['Tally' => ['type' => 'object', 'additionalProperties' => ['type' => 'integer', 'minimum' => -9]]];
        $plate = [
            'Plate' => ['type' => 'object', 'properties' => ['size' => ['allOf' => [['$ref' => '#/components/schemas/Size']]]], 'required' => ['size']],
            'Size' => ['type' => 'integer', 'enum' => [20, 22]],
        ];
        $badgePayloads = ['{"f":true}' => true, '{"f":{"label":"x","size":22}}' => true, '{"f":{"label":"x","size":{"zz":1}}}' => false, '{"f":{"label":"x","size":21}}' => false, '{"f":{"size":22}}' => false];
        $plain = ['Plain' => ['type' => 'object', 'properties' => ['a' => ['type' => 'integer']], 'required' => ['a']]];
        $shapes = [
            'Shape' => ['anyOf' => [['$ref' => '#/components/schemas/Circle'], ['$ref' => '#/components/schemas/Square']], 'discriminator' => ['propertyName' => 'kind']],
            'Circle' => ['type' => 'object', 'properties' => ['kind' => ['type' => 'string', 'enum' => ['Circle']], 'radius' => ['type' => 'integer']], 'required' => ['kind']],
            'Square' => ['type' => 'object', 'properties' => ['kind' => ['type' => 'string', 'enum' => ['Square']], 'side' => ['type' => 'integer']], 'required' => ['kind']],
        ];

        return [
            // A 3.1 list item that is a reference or null: laravel-data held only the 3.0 spelling for the
            // interpreter, and the 3.1 one stayed `#[DataCollectionOf]`, which has no null case — `[null]` refused.
            'a 3.1 list item of a reference or null' => [
                '3.1.0',
                ['type' => 'array', 'items' => ['anyOf' => [['$ref' => '#/components/schemas/Lime'], ['type' => 'null']]]],
                $closedLime,
                ['{"f":[null]}' => true, '{"f":[{"hue":"x"},null]}' => true, '{"f":[{}]}' => false, '{"f":[3]}' => false],
            ],
            'a 3.0 list item of a nullable reference' => [
                '3.0.3',
                ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Lime', 'nullable' => true]],
                $closedLime,
                ['{"f":[null]}' => true, '{"f":[{"hue":"x"},null]}' => true, '{"f":[{}]}' => false, '{"f":[3]}' => false],
            ],
            // A component that names a map and bounds its key count, `Bounded: {$ref: Tally, maxProperties: 1}`:
            // generated as a class of its own with the bound alone, so the map's values went unchecked in
            // runtime, symfony and yii3, and symfony and yii3 dropped the bound too (metamorphic seed 99261,
            // the member extracted into a component). Now the map's body with the bound laid over it.
            'a component naming a map with a key-count bound beside it' => [
                '3.1.0',
                ['oneOf' => [['$ref' => '#/components/schemas/Bounded'], ['type' => 'null']]],
                ['Bounded' => ['$ref' => '#/components/schemas/Tally', 'maxProperties' => 1]] + $tally,
                ['{"f":null}' => true, '{"f":{"ka":-9}}' => true, '{"f":{"ka":-10}}' => false, '{"f":{"ka":1,"kb":2}}' => false],
            ],
            'a component naming a map with a key-count bound beside it, 3.0' => [
                '3.0.3',
                ['$ref' => '#/components/schemas/Bounded', 'nullable' => true],
                ['Bounded' => ['allOf' => [['$ref' => '#/components/schemas/Tally']], 'maxProperties' => 1]] + $tally,
                ['{"f":null}' => true, '{"f":{"ka":-9}}' => true, '{"f":{"ka":-10}}' => false, '{"f":{"ka":1,"kb":2}}' => false],
            ],
            'a component naming a list with an item-count bound beside it' => [
                '3.1.0',
                ['$ref' => '#/components/schemas/Pair'],
                ['Pair' => ['$ref' => '#/components/schemas/Scores', 'maxItems' => 2], 'Scores' => ['type' => 'array', 'items' => ['type' => 'integer', 'minimum' => 0]]],
                ['{"f":[1,2]}' => true, '{"f":[1,2,3]}' => false, '{"f":[-1]}' => false],
            ],
            // Pinned: the same bound written at the use site always held.
            'a map reference with a key-count bound beside it, inline' => [
                '3.1.0',
                ['oneOf' => [['$ref' => '#/components/schemas/Tally', 'maxProperties' => 1], ['type' => 'null']]],
                $tally,
                ['{"f":null}' => true, '{"f":{"ka":-9}}' => true, '{"f":{"ka":-10}}' => false, '{"f":{"ka":1,"kb":2}}' => false],
            ],
            // A component that names an object class and declares more keys beside it, `Badge: {$ref: Plate,
            // properties: {label}, required: [label]}`: registered from the keys beside the reference alone —
            // no `Plate`, its `size` neither declared nor checked — in every mode (metamorphic seed 99290, the
            // union member extracted into a component). Now the class extending `Plate`, as the same schema
            // written as the union member always was.
            'a component naming an object with properties beside it' => [
                '3.1.0',
                ['anyOf' => [['$ref' => '#/components/schemas/Badge'], ['type' => 'boolean']]],
                ['Badge' => ['$ref' => '#/components/schemas/Plate', 'properties' => ['label' => ['type' => 'string']], 'required' => ['label']]] + $plate,
                $badgePayloads,
            ],
            'a component naming an object with properties beside it, 3.0' => [
                '3.0.3',
                ['anyOf' => [['$ref' => '#/components/schemas/Badge'], ['type' => 'boolean']]],
                ['Badge' => ['$ref' => '#/components/schemas/Plate', 'properties' => ['label' => ['type' => 'string']], 'required' => ['label']]] + $plate,
                $badgePayloads,
            ],
            'a reference to an object with properties beside it, inline' => [
                '3.1.0',
                ['anyOf' => [['$ref' => '#/components/schemas/Plate', 'properties' => ['label' => ['type' => 'string']], 'required' => ['label']], ['type' => 'boolean']]],
                $plate,
                $badgePayloads,
            ],
            // A union member naming a component that only admits null, `anyOf: [{$ref: Shape}, {$ref:
            // Nothing}]`, `Nothing: {type: null}`: read as a union of two classes, and yii3 took a list for
            // it (metamorphic seed 99053, the null member extracted into a component). Now the null pair.
            'a union member naming a null component' => [
                '3.1.0',
                ['anyOf' => [['$ref' => '#/components/schemas/Shape'], ['$ref' => '#/components/schemas/Nothing']]],
                ['Nothing' => ['type' => 'null']] + $shapes,
                ['{"f":null}' => true, '{"f":{"kind":"Circle","radius":1}}' => true, '{"f":[1,2]}' => false, '{"f":3}' => false, '{"f":{"kind":"Oval"}}' => false],
            ],
            'a union member naming a null component beside an object' => [
                '3.1.0',
                ['anyOf' => [['$ref' => '#/components/schemas/Plain'], ['$ref' => '#/components/schemas/Nothing']]],
                ['Nothing' => ['type' => 'null']] + $plain,
                ['{"f":null}' => true, '{"f":{"a":1}}' => true, '{"f":[1,2]}' => false, '{"f":3}' => false],
            ],
            'a discriminated union component or null, inline' => [
                '3.1.0',
                ['anyOf' => [['$ref' => '#/components/schemas/Shape'], ['type' => 'null']]],
                $shapes,
                ['{"f":null}' => true, '{"f":{"kind":"Circle","radius":1}}' => true, '{"f":[1,2]}' => false, '{"f":3}' => false, '{"f":{"kind":"Oval"}}' => false],
            ],
            // A discriminated union component beside a class in an undiscriminated union. yii3 took `[1, 2]`:
            // its decoded list passes the dispatch's `if: {type: object}` (a list cannot be told from a map
            // keyed 0, 1 there), and the `then` asked `required` with no `type: object` beside it, which
            // a list skips. laravel `Unknown kind ""` (500) for `[1, 2]` the same way, and laravel-data a
            // `TypeError` (500) for `3`: spatie walks the FIRST data class of `Shape|Plain`, and the morph
            // base read its discriminator out of the integer. Symfony builds `Plain` first, by class name,
            // and reports its missing `a` for a valid `Circle` (support matrix, "an object only a member
            // whose class name does not sort first …").
            'a union of a discriminated union component and a class' => [
                '3.1.0',
                ['anyOf' => [['$ref' => '#/components/schemas/Shape'], ['$ref' => '#/components/schemas/Plain']]],
                $plain + $shapes,
                ['{"f":{"a":1}}' => true, '{"f":{"kind":"Circle","radius":1}}' => true, '{"f":[1,2]}' => false, '{"f":3}' => false, '{"f":null}' => false],
                ['symfony' => ['{"f":{"kind":"Circle","radius":1}}' => null]],
            ],
            'a union of a class and a discriminated union component' => [
                '3.1.0',
                ['anyOf' => [['$ref' => '#/components/schemas/Plain'], ['$ref' => '#/components/schemas/Shape']]],
                $plain + $shapes,
                ['{"f":{"a":1}}' => true, '{"f":{"kind":"Circle","radius":1}}' => true, '{"f":[1,2]}' => false, '{"f":3}' => false, '{"f":null}' => false],
                ['symfony' => ['{"f":{"kind":"Circle","radius":1}}' => null]],
            ],
            // Pinned: the plain spellings already named the branches apart.
            'oneOf of an inline object and an inline enum' => [
                '3.0.3',
                ['oneOf' => [$hueObject, ['type' => 'string', 'enum' => ['red', 'blue']]]],
                [],
                ['{"f":{"hue":3}}' => true, '{"f":"red"}' => true, '{"f":"green"}' => false, '{"f":{"hue":"x"}}' => false],
                $symfonyScalarForAClass('{"f":"green"}'),
            ],
            'anyOf of two inline enums' => [
                '3.0.3',
                ['anyOf' => [['type' => 'string', 'enum' => ['red']], ['type' => 'integer', 'enum' => [3]]]],
                [],
                ['{"f":"red"}' => true, '{"f":3}' => true, '{"f":"blue"}' => false, '{"f":4}' => false],
            ],
            'oneOf of an inline object and an allOf-wrapped enum' => [
                '3.0.3',
                ['oneOf' => [$hueObject, ['allOf' => [['type' => 'string', 'enum' => ['red', 'blue']]]]]],
                [],
                ['{"f":{"hue":3}}' => true, '{"f":"red"}' => true, '{"f":"green"}' => false, '{"f":{"hue":"x"}}' => false],
                $symfonyScalarForAClass('{"f":"green"}'),
            ],
            'anyOf of a $ref with an empty properties sibling and an untyped enum' => [
                '3.0.3',
                ['anyOf' => [['$ref' => '#/components/schemas/Lime', 'properties' => []], ['enum' => [-6]]]],
                $openLime,
                ['{"f":{"hue":1}}' => true, '{"f":-6}' => true, '{"f":-5}' => false, '{"f":"x"}' => false],
                $symfonyScalarForAClass('{"f":-5}', '{"f":"x"}'),
            ],
            'anyOf of a $ref with a properties sibling and an integer enum' => [
                '3.0.3',
                ['anyOf' => [['$ref' => '#/components/schemas/Lime', 'properties' => ['hue' => ['type' => 'integer']]], ['type' => 'integer', 'enum' => [-6]]]],
                $openLime,
                ['{"f":{"hue":1}}' => true, '{"f":-6}' => true, '{"f":-5}' => false, '{"f":{"hue":"x"}}' => false],
                $symfonyScalarForAClass('{"f":-5}'),
            ],
            'anyOf of an allOf-wrapped object and an inline enum' => [
                '3.0.3',
                ['anyOf' => [['allOf' => [$hueObject]], ['type' => 'string', 'enum' => ['red']]]],
                [],
                ['{"f":{"hue":3}}' => true, '{"f":"red"}' => true, '{"f":"blue"}' => false, '{"f":{"hue":"x"}}' => false],
                $symfonyScalarForAClass('{"f":"blue"}'),
            ],
            'anyOf of two allOf-wrapped enums' => [
                '3.0.3',
                ['anyOf' => [['allOf' => [['type' => 'string', 'enum' => ['red']]]], ['allOf' => [['type' => 'integer', 'enum' => [3]]]]]],
                [],
                ['{"f":"red"}' => true, '{"f":3}' => true, '{"f":"blue"}' => false, '{"f":4}' => false],
            ],
            // A nested union beside an inline object hands its inline enum the name it is given: the
            // object took the property's name too, and generation stopped on the collision.
            'oneOf of an inline object and a nested anyOf with an integer enum' => [
                '3.0.3',
                ['oneOf' => [$hueObject, ['anyOf' => [['type' => 'integer', 'enum' => [-7]], ['type' => 'string']]]]],
                [],
                ['{"f":{"hue":3}}' => true, '{"f":-7}' => true, '{"f":"x"}' => true, '{"f":-8}' => false, '{"f":{"hue":"x"}}' => false],
                $symfonyScalarForAClass('{"f":-8}'),
            ],
            'oneOf of an inline object and a nested oneOf with a string enum' => [
                '3.0.3',
                ['oneOf' => [$hueObject, ['oneOf' => [['type' => 'string', 'enum' => ['red']], ['type' => 'integer']]]]],
                [],
                ['{"f":{"hue":3}}' => true, '{"f":"red"}' => true, '{"f":4}' => true, '{"f":"blue"}' => false, '{"f":{"hue":"x"}}' => false],
                $symfonyScalarForAClass('{"f":"blue"}'),
            ],
            'oneOf of a nested anyOf with an integer enum and an inline object' => [
                '3.0.3',
                ['oneOf' => [['anyOf' => [['type' => 'integer', 'enum' => [-5]], ['type' => 'boolean']]], $hueObject]],
                [],
                ['{"f":{"hue":3}}' => true, '{"f":-5}' => true, '{"f":true}' => true, '{"f":-6}' => false, '{"f":{"hue":"x"}}' => false],
                $symfonyScalarForAClass('{"f":-6}'),
            ],
            // Pinned: a nested union beside an object of no keys or a list never collided.
            'oneOf of an empty object and a nested anyOf with an integer enum' => [
                '3.0.3',
                ['oneOf' => [['type' => 'object'], ['anyOf' => [['type' => 'integer', 'enum' => [-7]], ['type' => 'string']]]]],
                [],
                ['{"f":{"hue":3}}' => true, '{"f":-7}' => true, '{"f":"x"}' => true, '{"f":-8}' => false],
            ],
            'oneOf of a list and a nested anyOf with an integer enum' => [
                '3.0.3',
                ['oneOf' => [['type' => 'array', 'items' => ['type' => 'integer']], ['anyOf' => [['type' => 'integer', 'enum' => [-7]], ['type' => 'string']]]]],
                [],
                ['{"f":[1]}' => true, '{"f":-7}' => true, '{"f":"x"}' => true, '{"f":-8}' => false, '{"f":["x"]}' => false],
            ],
            'additionalProperties anyOf of a string $ref and null' => [
                '3.0.3',
                ['type' => 'object', 'properties' => ['hue' => ['type' => 'string']], 'additionalProperties' => ['anyOf' => [['$ref' => '#/components/schemas/Lime'], ['type' => 'null']]]],
                $stringLime,
                ['{"f":{"hue":"x","tan":"ab"}}' => true, '{"f":{"tan":null}}' => true, '{"f":{"tan":"a"}}' => false, '{"f":{"tan":3}}' => false],
                $extraKeyDroppedUnchecked('{"f":{"tan":"a"}}', '{"f":{"tan":3}}'),
            ],
            'additionalProperties oneOf of a string $ref and null' => [
                '3.0.3',
                ['type' => 'object', 'properties' => ['hue' => ['type' => 'string']], 'additionalProperties' => ['oneOf' => [['$ref' => '#/components/schemas/Lime'], ['type' => 'null']]]],
                $stringLime,
                ['{"f":{"tan":"ab"}}' => true, '{"f":{"tan":null}}' => true, '{"f":{"tan":"a"}}' => false, '{"f":{"tan":3}}' => false],
                $extraKeyDroppedUnchecked('{"f":{"tan":"a"}}', '{"f":{"tan":3}}'),
            ],
            'additionalProperties anyOf of an object $ref and null' => [
                '3.0.3',
                ['type' => 'object', 'properties' => ['hue' => ['type' => 'string']], 'additionalProperties' => ['anyOf' => [['$ref' => '#/components/schemas/Lime'], ['type' => 'null']]]],
                $closedLime,
                ['{"f":{"tan":{"hue":"x"}}}' => true, '{"f":{"tan":null}}' => true, '{"f":{"tan":{}}}' => false, '{"f":{"tan":3}}' => false],
                $extraKeyDroppedUnchecked('{"f":{"tan":{}}}', '{"f":{"tan":3}}'),
            ],
            // The same "Lime or null" for the keys a class does not declare, in the spellings the normalizer
            // writes as the nullable reference: the 3.1 null union and the 3.0 idioms. The reference beside
            // `nullable` was read as `{nullable: true}` alone, and Lime went unchecked in runtime, laravel
            // and laravel-data.
            'additionalProperties anyOf of an object $ref and null, 3.1' => [
                '3.1.0',
                ['type' => 'object', 'properties' => ['hue' => ['type' => 'string']], 'additionalProperties' => ['anyOf' => [['$ref' => '#/components/schemas/Lime'], ['type' => 'null']]]],
                $closedLime,
                ['{"f":{"tan":{"hue":"x"}}}' => true, '{"f":{"tan":null}}' => true, '{"f":{"tan":{}}}' => false, '{"f":{"tan":3}}' => false],
                $extraKeyDroppedUnchecked('{"f":{"tan":{}}}', '{"f":{"tan":3}}'),
            ],
            'additionalProperties the 3.0 nullable reference idiom' => [
                '3.0.3',
                ['type' => 'object', 'properties' => ['hue' => ['type' => 'string']], 'additionalProperties' => ['allOf' => [['$ref' => '#/components/schemas/Lime']], 'nullable' => true]],
                $closedLime,
                ['{"f":{"tan":{"hue":"x"}}}' => true, '{"f":{"tan":null}}' => true, '{"f":{"tan":{}}}' => false, '{"f":{"tan":3}}' => false],
                $extraKeyDroppedUnchecked('{"f":{"tan":{}}}', '{"f":{"tan":3}}'),
            ],
            // A component that is the 3.0 nullable idiom around a union of VALUES (a list, a string, a map):
            // no parent class, the union or null. Kept a class, it extended a union that has no class and
            // runtime died loading it; the other modes took a wrong map value.
            'a nullable allOf component around a union of values' => [
                '3.0.3',
                ['$ref' => '#/components/schemas/Extracted'],
                [
                    'Extracted' => ['allOf' => [['$ref' => '#/components/schemas/Mixed']], 'nullable' => true],
                    'Mixed' => ['oneOf' => [
                        ['type' => 'array', 'items' => ['type' => 'integer']],
                        ['type' => 'string', 'maxLength' => 2],
                        ['allOf' => [['$ref' => '#/components/schemas/Tally']]],
                    ]],
                    'Tally' => ['type' => 'object', 'additionalProperties' => ['type' => 'integer']],
                ],
                ['{"f":null}' => true, '{"f":[1]}' => true, '{"f":"ab"}' => true, '{"f":{"ka":1}}' => true, '{"f":"abc"}' => false, '{"f":{"ka":"zzq"}}' => false],
            ],
            // A nullable enum component named by a `prefixItems` slot, where nothing materializes: the
            // registered enum was inlined with its members and without its null, and `[null]` was refused
            // in every mode (fuzz seed 102054). The inline spelling, pinned beside it, always took it.
            'a prefixItems slot naming a nullable enum component' => [
                '3.1.0',
                ['type' => ['array', 'null'], 'prefixItems' => [['$ref' => '#/components/schemas/Mauve', 'default' => -12]], 'items' => ['type' => 'string']],
                ['Mauve' => ['type' => ['integer', 'null'], 'enum' => [-11, -12, null]]],
                ['{"f":[null]}' => true, '{"f":[-11]}' => true, '{"f":[3]}' => false, '{"f":[null,"a"]}' => true, '{"f":[null,1]}' => false],
            ],
            'a prefixItems slot naming a nullable enum component, 3.0' => [
                '3.0.3',
                ['type' => 'array', 'prefixItems' => [['$ref' => '#/components/schemas/Mauve']]],
                ['Mauve' => ['type' => 'integer', 'nullable' => true, 'enum' => [-11, -12]]],
                ['{"f":[null]}' => true, '{"f":[-11]}' => true, '{"f":[3]}' => false],
            ],
            'a prefixItems slot of a nullable enum, inline' => [
                '3.1.0',
                ['type' => 'array', 'prefixItems' => [['type' => ['integer', 'null'], 'enum' => [-11, -12, null]]]],
                [],
                ['{"f":[null]}' => true, '{"f":[-11]}' => true, '{"f":[3]}' => false],
            ],
            'additionalProperties a reference' => [
                '3.0.3',
                ['type' => 'object', 'properties' => ['hue' => ['type' => 'string']], 'additionalProperties' => ['$ref' => '#/components/schemas/Lime']],
                $closedLime,
                ['{"f":{"tan":{"hue":"x"}}}' => true, '{"f":{"tan":null}}' => false, '{"f":{"tan":{}}}' => false, '{"f":{"tan":3}}' => false],
                $extraKeyDroppedUnchecked('{"f":{"tan":null}}', '{"f":{"tan":{}}}', '{"f":{"tan":3}}'),
            ],
            'additionalProperties a 3.0 nullable reference' => [
                '3.0.3',
                ['type' => 'object', 'properties' => ['hue' => ['type' => 'string']], 'additionalProperties' => ['$ref' => '#/components/schemas/Lime', 'nullable' => true]],
                $closedLime,
                ['{"f":{"tan":{"hue":"x"}}}' => true, '{"f":{"tan":null}}' => true, '{"f":{"tan":{}}}' => false, '{"f":{"tan":3}}' => false],
                $extraKeyDroppedUnchecked('{"f":{"tan":{}}}', '{"f":{"tan":3}}'),
            ],
            'oneOf of a nullable $ref and an integer' => [
                '3.0.3',
                ['oneOf' => [['$ref' => '#/components/schemas/Lime', 'nullable' => true], ['type' => 'integer']]],
                $closedLime,
                ['{"f":{"hue":"x"}}' => true, '{"f":null}' => true, '{"f":3}' => true, '{"f":"zzq"}' => false, '{"f":{}}' => false],
                $symfonyScalarForAClass('{"f":3}'),
            ],
            'anyOf of a nullable $ref and an integer' => [
                '3.0.3',
                ['anyOf' => [['$ref' => '#/components/schemas/Lime', 'nullable' => true], ['type' => 'integer']]],
                $closedLime,
                ['{"f":{"hue":"x"}}' => true, '{"f":null}' => true, '{"f":3}' => true, '{"f":"zzq"}' => false, '{"f":{}}' => false],
                $symfonyScalarForAClass('{"f":3}'),
            ],
            'oneOf of a nullable allOf $ref and a short boolean list' => [
                '3.0.3',
                ['oneOf' => [['allOf' => [['$ref' => '#/components/schemas/Lime']], 'nullable' => true], ['type' => 'array', 'items' => ['type' => 'boolean'], 'maxItems' => 1]]],
                $closedLime,
                ['{"f":{"hue":"x"}}' => true, '{"f":null}' => true, '{"f":[true]}' => true, '{"f":[null]}' => false, '{"f":["zzq"]}' => false, '{"f":[true,false]}' => false, '{"f":3}' => false],
                $symfonyScalarForAClass('{"f":[true]}'),
            ],
            'class-level anyOf of required keys beside allOf' => [
                '3.1.0',
                ['$ref' => '#/components/schemas/Child'],
                [
                    'Child' => [
                        'allOf' => [['$ref' => '#/components/schemas/Base'], ['type' => 'object', 'properties' => ['b' => ['type' => 'string']]]],
                        'anyOf' => [['required' => ['a']], ['required' => ['b']]],
                    ],
                    'Base' => ['type' => 'object', 'properties' => ['a' => ['type' => 'string']]],
                ],
                ['{"f":{"a":"abc"}}' => true, '{"f":{"b":"x"}}' => true, '{"f":{"a":"x","b":"y"}}' => true, '{"f":{}}' => false],
            ],
            'class-level anyOf of object branches beside allOf' => [
                '3.1.0',
                ['$ref' => '#/components/schemas/Child'],
                [
                    'Child' => [
                        'allOf' => [['$ref' => '#/components/schemas/Base']],
                        'anyOf' => [
                            ['type' => 'object', 'properties' => ['a' => ['type' => 'string', 'minLength' => 3]]],
                            ['type' => 'object', 'properties' => ['z' => ['type' => 'integer']], 'required' => ['z']],
                        ],
                    ],
                    'Base' => ['type' => 'object', 'properties' => ['a' => ['type' => 'string']]],
                ],
                ['{"f":{"a":"abc"}}' => true, '{"f":{"z":1}}' => true, '{"f":{}}' => true, '{"f":{"a":"x","z":2}}' => true, '{"f":{"a":"x"}}' => false],
            ],
            'class-level oneOf of required keys beside allOf' => [
                '3.1.0',
                ['$ref' => '#/components/schemas/Child'],
                [
                    'Child' => [
                        'allOf' => [['$ref' => '#/components/schemas/Base'], ['type' => 'object', 'properties' => ['b' => ['type' => 'string']]]],
                        'oneOf' => [['required' => ['a']], ['required' => ['b']]],
                    ],
                    'Base' => ['type' => 'object', 'properties' => ['a' => ['type' => 'string']]],
                ],
                ['{"f":{"a":"abc"}}' => true, '{"f":{"b":"x"}}' => true, '{"f":{"a":"x","b":"y"}}' => false, '{"f":{}}' => false],
            ],
        ];
    }

    /**
     * @return array<string, array{0: string, 1: array<string, mixed>, 2: array<string, array<string, mixed>>, 3: array<string, bool>, 4?: array<string, array<string, bool|null>>}>
     */
    public static function componentShapeProvider(): array
    {
        $flagAlias = ['Flag' => ['type' => 'boolean']];
        // "a scalar for a property typed as a generated class": symfony/serializer builds an empty object.
        $symfonyBuildsAnEmptyObject = ['symfony' => ['{"f":{"a":3}}' => true]];
        // A scalar beside a class with required keys: under `#[MapRequestPayload]` the serializer tries the
        // class first and collects its failure — `testAnObjectBranchBesideAScalarBranchIsJudgedByTheBranchItMatches`
        // owns that answer, not these cases.
        $symfonyTriesTheClassFirst = static fn(string $json): array => ['symfony' => [$json => null]];

        return [
            'anyOf of two inline enums of different types' => [
                '3.0.3',
                ['anyOf' => [['type' => 'string', 'enum' => ['green']], ['type' => 'integer', 'enum' => [-20]]]],
                [],
                ['{"f":"green"}' => true, '{"f":-20}' => true, '{"f":"red"}' => false, '{"f":-19}' => false],
            ],
            'oneOf of two inline enums of different types' => [
                '3.1.0',
                ['oneOf' => [['type' => 'string', 'enum' => ['green', 'blue']], ['type' => 'integer', 'enum' => [-12, -8]]]],
                [],
                ['{"f":"blue"}' => true, '{"f":-8}' => true, '{"f":"red"}' => false, '{"f":-9}' => false],
            ],
            'oneOf of a closed object and an inline enum' => [
                '3.1.0',
                ['oneOf' => [['type' => 'object', 'additionalProperties' => false], ['type' => 'integer', 'enum' => [-12, -8]]]],
                [],
                ['{"f":{}}' => true, '{"f":-12}' => true, '{"f":{"a":1}}' => false, '{"f":3}' => false, '{"f":"x"}' => false],
                [
                    // An integer enum branch beside an object branch matching "more than one oneOf branch" is
                    // the union parity cases' concern; the class here is empty, so symfony/serializer 7.4.10
                    // builds it from a scalar ("a scalar for a property typed as a generated class"), and the
                    // extra key is "`additionalProperties: false` … on a DTO-shaped schema".
                    'runtime' => ['{"f":-12}' => null],
                    // A scalar for the empty class: built on serializer 7.4.10, refused from 7.4.23 on.
                    // The extra key is refused since symfony holds a union with a member that declares
                    // no properties as the array it arrived as, and the callback judges the `oneOf`.
                    'symfony' => ['{"f":3}' => null, '{"f":"x"}' => null],
                    'yii3' => ['{"f":{"a":1}}' => true],
                ],
            ],
            'map of allOf over a number alias' => [
                '3.0.3',
                ['type' => 'object', 'additionalProperties' => ['allOf' => [['$ref' => '#/components/schemas/Num']]]],
                ['Num' => ['type' => 'number']],
                ['{"f":{}}' => true, '{"f":{"a":1.5}}' => true, '{"f":{"a":"x"}}' => false],
            ],
            'map of allOf over a boolean alias' => [
                '3.0.3',
                ['type' => 'object', 'additionalProperties' => ['allOf' => [['$ref' => '#/components/schemas/Flag']]]],
                $flagAlias,
                ['{"f":{}}' => true, '{"f":{"a":true}}' => true, '{"f":{"a":"x"}}' => false],
            ],
            'map of allOf over an array alias' => [
                '3.0.3',
                ['type' => 'object', 'additionalProperties' => ['allOf' => [['$ref' => '#/components/schemas/Tags']]]],
                ['Tags' => ['type' => 'array', 'items' => ['type' => 'string']]],
                ['{"f":{}}' => true, '{"f":{"a":["x"]}}' => true, '{"f":{"a":[5]}}' => false, '{"f":{"a":"x"}}' => false],
            ],
            'array alias of a boolean alias' => [
                '3.1.0',
                ['$ref' => '#/components/schemas/Flags'],
                ['Flags' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Flag']]] + $flagAlias,
                ['{"f":[true]}' => true, '{"f":[]}' => true, '{"f":["x"]}' => false, '{"f":true}' => false],
            ],
            'component map of an inline object' => [
                '3.1.0',
                ['$ref' => '#/components/schemas/Shelf'],
                [
                    'Shelf' => [
                        'type' => 'object',
                        'additionalProperties' => ['type' => 'object', 'properties' => ['g' => ['type' => 'string']]],
                    ],
                ],
                ['{"f":{}}' => true, '{"f":{"a":{"g":"x"}}}' => true, '{"f":{"a":{"g":5}}}' => false, '{"f":{"a":3}}' => false],
                $symfonyBuildsAnEmptyObject,
            ],
            'map of an inline object' => [
                '3.1.0',
                ['type' => 'object', 'additionalProperties' => ['type' => 'object', 'properties' => ['g' => ['type' => 'string']]]],
                [],
                ['{"f":{}}' => true, '{"f":{"a":{"g":"x"}}}' => true, '{"f":{"a":{"g":5}}}' => false, '{"f":{"a":3}}' => false],
                $symfonyBuildsAnEmptyObject,
            ],
            'scalar component with a type list' => [
                '3.1.0',
                ['$ref' => '#/components/schemas/Count'],
                ['Count' => ['type' => ['integer', 'null'], 'minimum' => 2]],
                ['{"f":5}' => true, '{"f":null}' => true, '{"f":1}' => false, '{"f":"x"}' => false, '{"f":{}}' => false],
            ],
            'union component of an integer and an object' => [
                '3.1.0',
                ['$ref' => '#/components/schemas/Shape'],
                [
                    'Shape' => [
                        'oneOf' => [
                            ['type' => 'integer'],
                            ['type' => 'object', 'required' => ['vole'], 'properties' => ['vole' => ['type' => 'string']]],
                        ],
                    ],
                ],
                ['{"f":3}' => true, '{"f":{"vole":"x"}}' => true, '{"f":"x"}' => false, '{"f":{"vole":5}}' => false],
                $symfonyTriesTheClassFirst('{"f":3}'),
            ],
            'union component of an array and a string' => [
                '3.1.0',
                ['$ref' => '#/components/schemas/Bag'],
                ['Bag' => ['oneOf' => [['type' => 'array', 'items' => ['type' => 'integer']], ['type' => 'string']]]],
                ['{"f":[1]}' => true, '{"f":"x"}' => true, '{"f":{"zz":1}}' => false, '{"f":["a"]}' => false, '{"f":3}' => false],
            ],
            // The inline spelling of the two unions above, which always worked — the reference must agree.
            'inline union of an integer and an object' => [
                '3.1.0',
                ['oneOf' => [['type' => 'integer'], ['type' => 'object', 'required' => ['vole'], 'properties' => ['vole' => ['type' => 'string']]]]],
                [],
                ['{"f":3}' => true, '{"f":{"vole":"x"}}' => true, '{"f":"x"}' => false, '{"f":{"vole":5}}' => false],
                $symfonyTriesTheClassFirst('{"f":3}'),
            ],
            'inline union of an array and a string' => [
                '3.1.0',
                ['oneOf' => [['type' => 'array', 'items' => ['type' => 'integer']], ['type' => 'string']]],
                [],
                ['{"f":[1]}' => true, '{"f":"x"}' => true, '{"f":{"zz":1}}' => false, '{"f":["a"]}' => false, '{"f":3}' => false],
            ],
            'list of a union component of an array and a string' => [
                '3.1.0',
                ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Bag']],
                ['Bag' => ['oneOf' => [['type' => 'array', 'items' => ['type' => 'integer']], ['type' => 'string']]]],
                ['{"f":[[1],"x"]}' => true, '{"f":[]}' => true, '{"f":[3]}' => false, '{"f":[["a"]]}' => false],
            ],
            'map of a union component of an array and a string' => [
                '3.1.0',
                ['type' => 'object', 'additionalProperties' => ['$ref' => '#/components/schemas/Bag']],
                ['Bag' => ['oneOf' => [['type' => 'array', 'items' => ['type' => 'integer']], ['type' => 'string']]]],
                ['{"f":{"a":[1],"b":"x"}}' => true, '{"f":{}}' => true, '{"f":{"a":3}}' => false, '{"f":{"a":["a"]}}' => false],
            ],
            'nullable union component of a reference and an integer' => [
                '3.1.0',
                ['$ref' => '#/components/schemas/Mark'],
                [
                    'Mark' => ['anyOf' => [['$ref' => '#/components/schemas/Spot'], ['type' => 'integer'], ['type' => 'null']]],
                    'Spot' => ['type' => 'object', 'required' => ['x'], 'properties' => ['x' => ['type' => 'integer']]],
                ],
                ['{"f":4}' => true, '{"f":null}' => true, '{"f":{"x":1}}' => true, '{"f":"x"}' => false, '{"f":{"x":"a"}}' => false],
                $symfonyTriesTheClassFirst('{"f":4}'),
            ],
            'scalar component with a type list of two scalars' => [
                '3.1.0',
                ['$ref' => '#/components/schemas/Code'],
                ['Code' => ['type' => ['string', 'integer'], 'minLength' => 2]],
                ['{"f":"ab"}' => true, '{"f":7}' => true, '{"f":"a"}' => false, '{"f":true}' => false, '{"f":null}' => false],
            ],
            'list of a scalar component with a type list' => [
                '3.1.0',
                ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Count']],
                ['Count' => ['type' => ['integer', 'null'], 'minimum' => 2]],
                ['{"f":[5,null]}' => true, '{"f":[1]}' => false, '{"f":["x"]}' => false],
            ],
            'anyOf of allOf over a number alias and a string' => [
                '3.1.0',
                ['anyOf' => [['allOf' => [['$ref' => '#/components/schemas/Weight']]], ['type' => 'string']]],
                ['Weight' => ['type' => 'number']],
                ['{"f":2}' => true, '{"f":2.5}' => true, '{"f":"x"}' => true, '{"f":true}' => false, '{"f":{}}' => false],
            ],
            'oneOf of allOf over a string alias and null' => [
                '3.1.0',
                ['oneOf' => [['allOf' => [['$ref' => '#/components/schemas/Label']]], ['type' => 'null']]],
                ['Label' => ['type' => 'string', 'minLength' => 2]],
                ['{"f":"ab"}' => true, '{"f":null}' => true, '{"f":"a"}' => false, '{"f":5}' => false],
            ],
        ];
    }

    /**
     * @return array<string, array{0: string, 1: array<string, array<string, mixed>>, 2: array<string, bool>, 3?: array<string, array<string, bool|null>>}>
     */
    public static function typeResolutionShapeProvider(): array
    {
        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];
        $probe = static fn(array $properties): array => ['Probe' => ['type' => 'object', 'properties' => $properties]];
        $levelUnion = static fn(array $second): array => [
            'anyOf' => [['allOf' => [['type' => 'integer', 'enum' => [3, 4]]]], $second],
        ];
        $square = [
            'type' => 'object',
            'properties' => ['kind' => ['type' => 'string', 'enum' => ['square']], 'side' => ['type' => 'number']],
            'required' => ['kind', 'side'],
        ];
        $hexagon = [
            'type' => 'object',
            'properties' => ['kind' => ['type' => 'string', 'enum' => ['hexagon']]],
            'required' => ['kind'],
        ];
        $discriminator = [
            'propertyName' => 'kind',
            'mapping' => ['square' => '#/components/schemas/Square', 'hexagon' => '#/components/schemas/Hexagon'],
        ];
        $discriminatedPayloads = static fn(string $property, bool $nullable): array => [
            '{"' . $property . '":{"kind":"square","side":1}}' => true,
            '{"' . $property . '":{"kind":"hexagon"}}' => true,
            '{"' . $property . '":null}' => $nullable,
            '{"' . $property . '":{"kind":"square"}}' => false,
            '{"' . $property . '":{"kind":"circle"}}' => false,
            '{"' . $property . '":true}' => false,
            '{"' . $property . '":"zzq"}' => false,
            '{"' . $property . '":2.5}' => false,
        ];
        $countAlias = ['Count' => ['type' => 'integer'], 'Word' => ['type' => 'string'], 'Ochrea' => ['type' => 'number', 'enum' => [-1]]];
        $mapOf = static fn(array $value): array => ['type' => 'object', 'additionalProperties' => $value];

        return [
            // G1.1: an enum branch wrapped in `allOf` is named apart like a bare one.
            'allOf-wrapped enum beside a string enum' => [
                '3.1.0',
                $probe(['level' => $levelUnion(['type' => 'string', 'enum' => ['green']])]),
                ['{"level":3}' => true, '{"level":"green"}' => true, '{"level":5}' => false, '{"level":"red"}' => false],
            ],
            'allOf-wrapped enum beside an integer enum' => [
                '3.1.0',
                $probe(['level' => $levelUnion(['type' => 'integer', 'enum' => [5]])]),
                ['{"level":3}' => true, '{"level":5}' => true, '{"level":6}' => false],
            ],
            'allOf-wrapped enum below an inline object' => [
                '3.1.0',
                $probe(['llama' => ['type' => 'object', 'properties' => ['plover' => $levelUnion(['type' => 'string', 'enum' => ['green']])]]]),
                ['{"llama":{"plover":4}}' => true, '{"llama":{"plover":"green"}}' => true, '{"llama":{"plover":5}}' => false],
            ],
            // G1.2: a scalar alias reached through a nested or single-branch union is its scalar.
            'scalar alias behind nested unions' => [
                '3.1.0',
                $probe([
                    'a' => $mapOf(['anyOf' => [$ref('Count')]]),
                    'e' => $mapOf(['oneOf' => [$ref('Count')]]),
                    'b' => ['anyOf' => [['oneOf' => [$ref('Word'), ['type' => 'boolean']]], ['type' => 'null']]],
                    'c' => ['oneOf' => [['anyOf' => [$ref('Count'), ['type' => 'string']]], ['type' => 'null']]],
                    'd' => ['anyOf' => [['oneOf' => [$ref('Ochrea'), ['type' => 'boolean']]], ['type' => 'null']]],
                    'pet' => ['anyOf' => [['oneOf' => [['type' => 'boolean'], $ref('Count'), ['type' => 'object']]], ['type' => 'null']]],
                ]) + $countAlias,
                [
                    '{}' => true,
                    '{"a":{"k":1}}' => true,
                    '{"a":{"k":"x"}}' => false,
                    '{"e":{"k":2}}' => true,
                    '{"e":{"k":true}}' => false,
                    '{"b":"x"}' => true,
                    '{"b":true}' => true,
                    '{"b":null}' => true,
                    '{"b":1}' => false,
                    '{"c":5}' => true,
                    '{"c":"s"}' => true,
                    '{"c":true}' => false,
                    '{"d":-1}' => true,
                    '{"d":false}' => true,
                    '{"d":2}' => false,
                    '{"pet":3}' => true,
                    '{"pet":true}' => true,
                    '{"pet":"x"}' => false,
                ],
                [
                    // Not the type: the same unions written inline answer so too. Symfony checks no
                    // keyword of a union nested in a union, and yii3's `BooleanValue` takes `1` as true.
                    'symfony' => ['{"d":2}' => null],
                    'yii3' => ['{"b":1}' => null],
                ],
            ],
            // G1.3: a component union with at most one object member is that member, or that member
            // beside scalars — nothing is ambiguous.
            'union component with one object member' => [
                '3.1.0',
                $probe([
                    'cup' => $ref('Cup'),
                    'pet' => $ref('MaybeCat'),
                    'lid' => $ref('MaybeLid'),
                    'fox' => $ref('Mauve'),
                    'owl' => $ref('Coral'),
                    'mole' => $ref('Mole'),
                    'llama' => ['type' => 'object', 'properties' => ['crane' => $ref('Cup')]],
                ]) + [
                    'Cup' => ['oneOf' => [['type' => 'object', 'properties' => ['size' => ['type' => 'number']]], ['type' => 'null']]],
                    'Cat' => ['type' => 'object', 'properties' => ['size' => ['type' => 'number']]],
                    'MaybeCat' => ['oneOf' => [$ref('Cat'), ['type' => 'null']]],
                    'MaybeLid' => ['anyOf' => [$mapOf(['type' => 'string']), ['type' => 'null']]],
                    'Mauve' => ['oneOf' => [['type' => 'object']]],
                    'Coral' => ['anyOf' => [['type' => 'object', 'properties' => ['tern' => ['type' => 'number']]]]],
                    'Mole' => ['oneOf' => [['type' => 'string'], $mapOf(['type' => 'string'])]],
                ],
                [
                    '{"cup":{}}' => true,
                    '{"cup":{"size":1}}' => true,
                    '{"cup":null}' => true,
                    '{"cup":{"size":"x"}}' => false,
                    '{"pet":{"size":1}}' => true,
                    '{"pet":null}' => true,
                    '{"lid":{"a":"b"}}' => true,
                    '{"lid":null}' => true,
                    '{"lid":{"a":1}}' => false,
                    '{"fox":{"a":1}}' => true,
                    '{"owl":{"tern":1}}' => true,
                    '{"owl":"x"}' => false,
                    '{"mole":"x"}' => true,
                    '{"mole":{"a":"b"}}' => true,
                    '{"mole":3}' => false,
                    '{"llama":{"crane":{"size":2}}}' => true,
                ],
                // "a scalar for a property typed as a generated class": symfony/serializer builds an
                // empty object, as it does for the plain object property.
                ['symfony' => ['{"owl":"x"}' => null]],
            ],
            // G1.4: a union branch whose `allOf` folds to a scalar is a scalar branch.
            'allOf-wrapped scalar branches' => [
                '3.1.0',
                $probe([
                    'x' => $ref('Code'),
                    'y' => $ref('CodeOne'),
                    'a' => $ref('Either'),
                    'list' => ['type' => 'array', 'items' => $ref('Code')],
                ]) + [
                    'Str' => ['type' => 'string'],
                    'Code' => ['anyOf' => [['allOf' => [['type' => 'integer'], ['multipleOf' => 5]]], ['allOf' => [['type' => 'string'], ['minLength' => 1]]]]],
                    'CodeOne' => ['oneOf' => [['allOf' => [['type' => 'string'], ['minLength' => 1]]], ['allOf' => [['type' => 'integer'], ['minimum' => 1]]]]],
                    'Either' => ['oneOf' => [['allOf' => [$ref('Str')]], ['type' => 'object', 'properties' => ['size' => ['type' => 'number']]]]],
                ],
                [
                    '{"x":-35}' => true,
                    '{"x":"s"}' => true,
                    '{"x":true}' => false,
                    '{"x":""}' => false,
                    '{"x":-34}' => false,
                    '{"y":"abc"}' => true,
                    '{"y":5}' => true,
                    '{"y":0}' => false,
                    '{"a":"x"}' => true,
                    '{"a":{"size":1}}' => true,
                    '{"a":3}' => false,
                    '{"list":[5,"a"]}' => true,
                    '{"list":[true]}' => false,
                ],
                // Not the type: the same unions written inline answer so too — Symfony's callback does
                // not see the keywords of an `allOf` union branch, and builds a scalar into the class.
                ['symfony' => ['{"x":""}' => null, '{"x":-34}' => null, '{"a":3}' => null]],
            ],
            'nullable allOf-wrapped alias beside a map' => [
                '3.0.3',
                $probe(['j' => $ref('Jade')]) + [
                    'Int' => ['type' => 'integer'],
                    'Jade' => ['oneOf' => [['allOf' => [$ref('Int')], 'nullable' => true], $mapOf(['type' => 'string'])]],
                ],
                ['{"j":3}' => true, '{"j":null}' => true, '{"j":{"a":"b"}}' => true, '{"j":"x"}' => false, '{"j":{"a":1}}' => false],
            ],
            // G1.5: a `$ref` with sibling keywords is the referenced class merged with the siblings.
            'ref with siblings in a union branch and a nested property' => [
                '3.1.0',
                $probe([
                    'box' => ['type' => 'object', 'properties' => [
                        'q' => ['anyOf' => [$ref('Base') + ['properties' => ['hue' => ['type' => 'number']], 'required' => ['hue']], ['type' => 'null']]],
                        'owl' => $ref('Base') + ['properties' => ['bee' => ['type' => 'string']], 'required' => ['bee']],
                    ]],
                    'mix' => $ref('Mix'),
                ]) + [
                    'Base' => ['type' => 'object', 'properties' => ['size' => ['type' => 'integer']], 'required' => ['size']],
                    'Mix' => ['oneOf' => [['type' => 'string'], $ref('Base') + ['properties' => ['hue' => ['type' => 'string']], 'required' => ['hue']]]],
                ],
                [
                    '{"box":{"q":{"hue":-5,"size":-3}}}' => true,
                    '{"box":{"q":null}}' => true,
                    '{"box":{"q":{"size":1}}}' => false,
                    '{"box":{"owl":{"size":1,"bee":"x"}}}' => true,
                    '{"box":{"owl":{"size":1}}}' => false,
                    '{"mix":"s"}' => true,
                    '{"mix":{"size":1,"hue":"r"}}' => true,
                    '{"mix":{"size":1}}' => false,
                ],
                // Symfony tries the class first for a scalar beside it (see
                // `testAnObjectBranchBesideAScalarBranchIsJudgedByTheBranchItMatches`), and its callback
                // drops an `allOf` object branch from the union, inline as much as here.
                ['symfony' => ['{"mix":"s"}' => null, '{"mix":{"size":1,"hue":"r"}}' => null]],
            ],
            // G1.6: a union member extending a component makes that component non-final.
            'union member extending an empty component' => [
                '3.1.0',
                $probe(['pet' => $ref('Pet')]) + [
                    'Base' => ['type' => 'object'],
                    'Pet' => ['anyOf' => [[], ['type' => 'object', 'allOf' => [$ref('Base')]]]],
                ],
                ['{"pet":{}}' => true, '{"pet":{"a":1}}' => true],
            ],
            'union member extending a component with properties' => [
                '3.1.0',
                $probe(['pet' => $ref('Pet')]) + [
                    'Base' => ['type' => 'object', 'properties' => ['size' => ['type' => 'integer']]],
                    'Pet' => ['anyOf' => [[], ['type' => 'object', 'allOf' => [$ref('Base')]]]],
                ],
                ['{"pet":{}}' => true, '{"pet":{"size":1}}' => true],
            ],
            // G1.7: a nullable discriminated union keeps its discriminator.
            'nullable discriminated unions' => [
                '3.1.0',
                $probe([
                    'heron' => ['oneOf' => [['oneOf' => [$ref('Square'), $ref('Hexagon')], 'discriminator' => $discriminator], ['type' => 'null']]],
                    'nullable' => ['oneOf' => [$ref('Square'), $ref('Hexagon'), ['type' => 'null']], 'discriminator' => $discriminator],
                    'plain' => ['oneOf' => [$ref('Square'), $ref('Hexagon')], 'discriminator' => $discriminator],
                ]) + ['Square' => $square, 'Hexagon' => $hexagon],
                $discriminatedPayloads('heron', true) + $discriminatedPayloads('nullable', true) + $discriminatedPayloads('plain', false),
                // laravel-data refuses a valid member of an INLINE discriminated union, plain as much as
                // nullable — its rules, not the type this case is about.
                ['laravel-data' => [
                    '{"heron":{"kind":"square","side":1}}' => null,
                    '{"heron":{"kind":"hexagon"}}' => null,
                    '{"nullable":{"kind":"square","side":1}}' => null,
                    '{"nullable":{"kind":"hexagon"}}' => null,
                    '{"plain":{"kind":"square","side":1}}' => null,
                    '{"plain":{"kind":"hexagon"}}' => null,
                ]],
            ],
            // G1.8: an items-less array as a map value is a list.
            'items-less array as a map value' => [
                '3.1.0',
                $probe(['shelf' => $mapOf($ref('Row')), 'rack' => $mapOf(['anyOf' => [['type' => 'array']]])]) + ['Row' => ['type' => 'array']],
                ['{"shelf":{"ka":["blue"]}}' => true, '{"rack":{"ka":[1,"a"]}}' => true, '{"shelf":{"ka":"x"}}' => false, '{"rack":{"ka":3}}' => false],
            ],
            // G1.9: a temporal format survives `oneOf` → `allOf`.
            'date under oneOf and allOf' => [
                '3.1.0',
                $probe([
                    'b' => ['oneOf' => [['allOf' => [['type' => 'string', 'format' => 'date']]]]],
                    'box' => ['type' => 'object', 'properties' => ['b' => ['oneOf' => [['allOf' => [['type' => 'string', 'format' => 'date']]]]]]],
                ]),
                ['{"b":"2012-03-26"}' => true, '{"box":{"b":"2012-03-26"}}' => true, '{"b":"x"}' => false, '{"box":{"b":"2012-13-26"}}' => false],
                [
                    // Symfony's callback does not check a `format` under `oneOf` → `allOf`; the date is read as `!Y-m-d`, and PHP rolls month 13 over (README.support-matrix, the impossible calendar date row).
                    'symfony' => ['{"b":"x"}' => null, '{"box":{"b":"2012-13-26"}}' => true],
                ],
            ],
        ];
    }

    /**
     * @return array<string, array{0: string, 1: array<string, array<string, mixed>>, 2: array<string, bool|null>, 3?: array<string, array<string, bool|null>>, 4?: array<int, GenerationMode>}>
     */
    public static function constraintExtractionShapeProvider(): array
    {
        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];
        $probe = static fn(array $properties): array => ['Probe' => ['type' => 'object', 'properties' => $properties]];
        $cell = ['type' => 'object', 'properties' => ['hue' => ['type' => 'string', 'enum' => ['red', 'blue']]], 'required' => ['hue']];
        $shape = ['type' => 'object', 'properties' => ['ant' => ['type' => 'integer']]];
        $undeclaredKeysDropped = ['{"box":{"stray":1}}' => null, '{"jar":{"other":1}}' => null, '{"list":[{"stray":1}]}' => null];

        return [
            // G2.1: a declared property that extracts to nothing is still declared.
            'declared property extracting to nothing beside additionalProperties' => [
                '3.1.0',
                $probe([
                    'box' => ['type' => 'object', 'properties' => ['lid' => $ref('Shape')], 'additionalProperties' => false],
                    'jar' => ['type' => 'object', 'properties' => ['size' => $ref('Size')], 'additionalProperties' => ['type' => 'string']],
                    'tern' => ['type' => 'object', 'properties' => ['heron' => $ref('Mauve')]],
                    'robin' => ['type' => 'object', 'additionalProperties' => [
                        'type' => 'object',
                        'properties' => ['okapi' => $ref('Crimson')],
                        'additionalProperties' => ['type' => 'string', 'enum' => ['green']],
                    ]],
                    'list' => ['type' => 'array', 'items' => [
                        'type' => 'object',
                        'properties' => ['lemur' => $ref('Crimson')],
                        'additionalProperties' => false,
                    ]],
                ]) + [
                    'Shape' => ['type' => 'object', 'properties' => ['edges' => ['type' => 'integer']]],
                    'Size' => ['type' => 'integer', 'enum' => [18]],
                    'Mauve' => ['type' => 'object', 'properties' => ['gecko' => $ref('Cobalt')], 'additionalProperties' => false],
                    'Cobalt' => ['type' => 'integer', 'enum' => [-7]],
                    'Crimson' => ['type' => 'string', 'enum' => ['red']],
                ],
                [
                    '{"box":{"lid":{"edges":3}}}' => true,
                    '{"box":{"stray":1}}' => false,
                    '{"jar":{"size":18}}' => true,
                    '{"jar":{"size":17}}' => false,
                    '{"jar":{"other":"s"}}' => true,
                    '{"jar":{"other":1}}' => false,
                    '{"tern":{"heron":{"gecko":-7}}}' => true,
                    '{"tern":{"heron":{"gecko":-8}}}' => false,
                    '{"robin":{"kc":{"okapi":"red"}}}' => true,
                    '{"robin":{"kc":{"okapi":"blue"}}}' => false,
                    '{"robin":{"kc":{"other":"green"}}}' => true,
                    '{"robin":{"kc":{"other":"blue"}}}' => false,
                    '{"list":[{"lemur":"red"}]}' => true,
                    '{"list":[{"lemur":"blue"}]}' => false,
                    '{"list":[{"stray":1}]}' => false,
                ],
                // The serializer and the hydrator fill the typed object first: an undeclared key, or the
                // value of one `additionalProperties` describes, is gone before generated code runs —
                // README.support-matrix, the `additionalProperties` rows.
                [
                    'symfony' => $undeclaredKeysDropped + ['{"robin":{"kc":{"other":"blue"}}}' => null],
                    'yii3' => $undeclaredKeysDropped,
                ],
            ],
            // G2.2: a union `$ref` branch with sibling keywords keeps its target.
            'union ref branch with sibling keywords' => [
                '3.1.0',
                $probe([
                    'a' => ['oneOf' => [$ref('Count') + ['maximum' => 30], ['type' => 'string']]],
                    'b' => ['oneOf' => [$ref('Count') + ['maximum' => 30], ['type' => 'string', 'pattern' => '^[a-c]*$']]],
                    'mix' => $ref('Mix'),
                    'ibis' => ['oneOf' => [['type' => 'string'], $ref('Cube') + ['required' => ['koala']]]],
                    'pet' => ['oneOf' => [['type' => 'string'], $ref('Owl') + ['properties' => ['wing' => ['type' => 'string']]]]],
                    'lemur' => ['oneOf' => [
                        ['type' => 'array', 'items' => $ref('Leaf') + ['properties' => ['newt' => ['type' => 'boolean']]]],
                        ['type' => 'null'],
                    ]],
                    'egret' => ['anyOf' => [
                        $ref('Crimsonb') + ['properties' => ['crane' => ['type' => 'integer']]],
                        ['type' => 'string', 'pattern' => '^[a-c0-4]*$'],
                    ]],
                ]) + [
                    'Count' => ['type' => 'integer', 'enum' => [30]],
                    'Plain' => ['type' => 'object', 'properties' => ['flag' => ['type' => 'boolean']], 'required' => ['flag']],
                    'Mix' => ['oneOf' => [
                        ['type' => 'string'],
                        $ref('Plain') + ['properties' => ['hue' => ['type' => 'string']], 'required' => ['hue']],
                    ]],
                    'Cube' => ['type' => 'object', 'properties' => ['ocelot' => ['type' => 'boolean'], 'koala' => ['type' => 'string']], 'required' => ['ocelot']],
                    'Owl' => ['type' => 'object', 'properties' => ['eye' => ['type' => 'boolean']], 'required' => ['eye']],
                    'Leaf' => ['type' => 'object', 'properties' => ['raven' => ['type' => 'string']], 'required' => ['raven']],
                    'Crimsonb' => ['type' => 'object'],
                ],
                [
                    '{"a":30}' => true,
                    '{"a":"x"}' => true,
                    '{"a":29}' => false,
                    '{"b":30}' => true,
                    '{"b":"ab"}' => true,
                    '{"b":"zz"}' => false,
                    '{"mix":"x"}' => true,
                    '{"mix":{"flag":true,"hue":"r"}}' => true,
                    '{"mix":{"flag":true}}' => false,
                    '{"ibis":"chj"}' => true,
                    '{"ibis":{"ocelot":true,"koala":"k"}}' => true,
                    '{"ibis":{"ocelot":true}}' => false,
                    '{"ibis":true}' => false,
                    '{"pet":"x"}' => true,
                    '{"pet":{"eye":true}}' => true,
                    '{"pet":{"eye":true,"wing":"w"}}' => true,
                    '{"pet":{}}' => false,
                    '{"pet":{"eye":null}}' => false,
                    '{"pet":{"eye":true,"wing":1}}' => false,
                    '{"lemur":[{"raven":"r"}]}' => true,
                    '{"lemur":null}' => true,
                    '{"lemur":[{"raven":null}]}' => false,
                    '{"lemur":[5]}' => false,
                    '{"lemur":[{"raven":"r","newt":1}]}' => false,
                    '{"egret":{"crane":1}}' => true,
                    '{"egret":"ab"}' => true,
                    '{"egret":"caz"}' => false,
                    '{"egret":{"crane":"x"}}' => false,
                ],
                // Symfony tries the class member of `string|Class` first and holds what it built (see
                // `testAnObjectBranchBesideAScalarBranchIsJudgedByTheBranchItMatches`, README.support-matrix
                // "a scalar for a property typed as a generated class"); a class member beside a scalar
                // is not judged by the callback there either.
                [
                    'symfony' => [
                        '{"mix":"x"}' => null,
                        '{"mix":{"flag":true,"hue":"r"}}' => null,
                        '{"ibis":"chj"}' => null,
                        '{"ibis":{"ocelot":true,"koala":"k"}}' => null,
                        '{"pet":"x"}' => null,
                        '{"pet":{"eye":true}}' => null,
                        '{"pet":{"eye":true,"wing":"w"}}' => null,
                        '{"egret":{"crane":1}}' => null,
                        '{"egret":"ab"}' => null,
                        // Built into the class member, `"caz"` is an object to the callback. It used to be
                        // refused only because the class member, filtered to nothing, had left the union and
                        // every object with it — `{"egret": {"crane": 1}}` too.
                        '{"egret":"caz"}' => null,
                    ],
                    // `lemur` is the list of `Leaf` objects `type: [array, "null"]` spells, and yii3 builds
                    // each item into a `Leaf`: the use-site `newt` beside the reference is a key the class
                    // does not declare — README.support-matrix, "`properties` beside `allOf: [$ref]` … for a
                    // key the class does not declare", as for `{type: array, items: {$ref: Leaf, properties:
                    // {newt}}}`. Held decoded behind the null union, it was judged.
                    'yii3' => ['{"lemur":[{"raven":"r","newt":1}]}' => null],
                ],
            ],
            'container ref with sibling keywords' => [
                '3.1.0',
                $probe([
                    'heron' => ['oneOf' => [
                        ['type' => 'object', 'additionalProperties' => $ref('Leaf') + ['properties' => ['newt' => ['type' => 'boolean']]]],
                        ['type' => 'null'],
                    ]],
                    'stork' => ['type' => 'array', 'items' => ['type' => 'array', 'items' => $ref('Count') + ['minimum' => 0]]],
                ]) + [
                    'Leaf' => ['type' => 'object', 'properties' => ['raven' => ['type' => 'string']], 'required' => ['raven']],
                    'Count' => ['type' => 'integer', 'enum' => [30]],
                ],
                [
                    '{"heron":{"k":{"raven":"r","newt":true}}}' => true,
                    '{"heron":null}' => true,
                    '{"heron":{"k":{"newt":true}}}' => false,
                    '{"heron":{"k":{"raven":"r","newt":1}}}' => false,
                    '{"stork":[[30]]}' => true,
                    '{"stork":[[31]]}' => false,
                ],
            ],
            // OpenAPI 3.0 ignores the siblings of a `$ref`; the target is still the branch.
            'union ref branch with sibling keywords, 3.0' => [
                '3.0.3',
                $probe(['a' => ['oneOf' => [$ref('Count') + ['maximum' => 30], ['type' => 'string']]]]) + [
                    'Count' => ['type' => 'integer', 'enum' => [30]],
                ],
                ['{"a":30}' => true, '{"a":"x"}' => true, '{"a":29}' => false, '{"a":true}' => false],
            ],
            // G2.3: a bare `$ref` branch or a single-ref `allOf` branch keeps the whole union.
            'bare ref branch keeps the union' => [
                '3.1.0',
                $probe([
                    'fox' => ['anyOf' => [$ref('Shape'), ['type' => 'integer', 'minimum' => 10]]],
                    'owl' => ['oneOf' => [$ref('Shape'), ['type' => 'array', 'items' => ['type' => 'string']]]],
                    'hue' => ['anyOf' => [['allOf' => [$ref('Tint')]], ['type' => 'boolean']]],
                    'egret' => ['oneOf' => [['allOf' => [$ref('Ochre'), ['type' => 'integer']]]]],
                    'lark' => ['oneOf' => [['allOf' => [$ref('Ochre'), ['type' => 'integer']]], ['type' => 'string']]],
                    'ref' => $ref('ViaRef'),
                ]) + [
                    'Shape' => $shape,
                    'Tint' => ['type' => 'string', 'enum' => ['cyan', 'red']],
                    'Ochre' => ['type' => 'integer', 'enum' => [6]],
                    'ViaRef' => ['anyOf' => [$ref('Tint'), ['type' => 'integer', 'maximum' => 3]]],
                ],
                [
                    '{"fox":{"ant":1}}' => true,
                    '{"fox":12}' => true,
                    '{"fox":4}' => false,
                    '{"fox":{"ant":"x"}}' => false,
                    '{"owl":{"ant":1}}' => true,
                    '{"owl":["s"]}' => true,
                    '{"owl":[[2]]}' => false,
                    '{"hue":"cyan"}' => true,
                    '{"hue":true}' => true,
                    '{"hue":"zzq"}' => false,
                    '{"hue":2.5}' => false,
                    '{"hue":null}' => false,
                    '{"hue":{"a":1}}' => false,
                    '{"egret":6}' => true,
                    '{"egret":-33}' => false,
                    '{"lark":6}' => true,
                    '{"lark":"s"}' => true,
                    '{"lark":-33}' => false,
                    '{"ref":"cyan"}' => true,
                    '{"ref":2}' => true,
                    '{"ref":5}' => false,
                    '{"ref":"zzq"}' => false,
                ],
                // On the serializer release this suite pins, a class that requires nothing is built
                // from a scalar or a list as well — README.support-matrix "a scalar for a property
                // typed as a generated class".
                ['symfony' => ['{"fox":4}' => null, '{"owl":[[2]]}' => null]],
            ],
            'enum ref fragment inside a property allOf' => [
                '3.1.0',
                $probe([
                    'p' => ['allOf' => [$ref('Ochre'), ['type' => 'integer']]],
                    'q' => ['allOf' => [$ref('Ochre'), ['minimum' => 0]]],
                    'box' => ['type' => 'object', 'properties' => ['p' => ['allOf' => [$ref('Ochre'), ['type' => 'integer']]]]],
                ]) + ['Ochre' => ['type' => 'integer', 'enum' => [6]]],
                [
                    '{"p":6}' => true,
                    '{"p":-33}' => false,
                    '{"q":6}' => true,
                    '{"q":7}' => false,
                    '{"box":{"p":6}}' => true,
                    '{"box":{"p":-33}}' => false,
                ],
            ],
            'bare ref branch beside a date' => [
                '3.1.0',
                $probe(['elk' => ['oneOf' => [$ref('Shape'), ['type' => 'string', 'format' => 'date']]]]) + ['Shape' => $shape],
                ['{"elk":"2021-02-07"}' => true, '{"elk":{"ant":1}}' => true, '{"elk":"zzq"}' => false, '{"elk":{"ant":"x"}}' => false],
                [
                    // The serializer builds the class from the string first (the row above).
                    'symfony' => ['{"elk":"zzq"}' => null],
                    // The yii3 hydrator leaves a `Shape|DateTimeImmutable` property unset for an object,
                    // and the interpreter judges what the object holds.
                    'yii3' => ['{"elk":{"ant":"x"}}' => null],
                ],
            ],
            // G2.4: a properties-less object or an enum behind a `mixed` property is checked inline.
            'ref branch to a class nothing hydrates' => [
                '3.1.0',
                $probe([
                    'a' => ['anyOf' => [$ref('Empty')]],
                    'b' => ['anyOf' => [['type' => 'array', 'items' => ['type' => 'number']], $ref('Empty')]],
                    'bison' => ['anyOf' => [['allOf' => [[], $ref('Text')]], $ref('Azurea'), ['type' => 'null']]],
                ]) + [
                    'Empty' => ['type' => 'object', 'properties' => []],
                    'Text' => ['type' => 'string'],
                    'Azurea' => ['type' => 'integer', 'enum' => [-6, -5, -3]],
                ],
                [
                    '{"a":{"k":1}}' => true,
                    '{"a":{}}' => true,
                    '{"a":[null]}' => false,
                    '{"b":[1.5]}' => true,
                    '{"b":{"k":1}}' => true,
                    '{"b":["x"]}' => false,
                    '{"bison":"s"}' => true,
                    '{"bison":null}' => true,
                    '{"bison":-6}' => true,
                    '{"bison":-7}' => false,
                    '{"bison":{"zz":1}}' => false,
                ],
                // The generator emits `{type: object}` for the free-form branch; Symfony's attributes
                // and the yii3 interpreter still read a PHP list as an object there.
                [
                    'symfony' => ['{"a":[null]}' => null, '{"b":["x"]}' => null],
                    'yii3' => ['{"a":[null]}' => null],
                ],
            ],
            // G2.5: a nullable container union keeps its item and value checks.
            'nullable container union' => [
                '3.1.0',
                $probe([
                    'a' => ['oneOf' => [$ref('Rows'), ['type' => 'null']]],
                    'b' => ['oneOf' => [['type' => 'object', 'additionalProperties' => $ref('Cell')], ['type' => 'null']]],
                    'd' => ['oneOf' => [['type' => 'array', 'items' => $ref('Cell')], ['type' => 'null']]],
                    'f' => ['oneOf' => [$ref('CellRows'), ['type' => 'null']]],
                    'kiwi' => $ref('Lookup'),
                    'moth' => ['oneOf' => [['type' => 'object', 'additionalProperties' => $ref('Ring')], ['type' => 'null']]],
                    'c' => ['type' => 'array', 'prefixItems' => [['type' => 'boolean']], 'items' => $ref('Teal')],
                    // The same containers without the null branch were already checked.
                    'plainList' => ['type' => 'array', 'items' => $ref('Cell')],
                    'plainMap' => ['type' => 'object', 'additionalProperties' => $ref('Cell')],
                ]) + [
                    'Cell' => $cell,
                    'Rows' => ['type' => 'array', 'items' => $cell],
                    'CellRows' => ['type' => 'array', 'items' => $ref('Cell')],
                    'Lookup' => ['type' => 'object', 'additionalProperties' => $ref('Cell')],
                    'Hue' => ['type' => 'string', 'enum' => ['red', 'blue']],
                    'Ring' => [
                        'type' => 'object',
                        'properties' => ['hue' => $ref('Hue'), 'lit' => ['type' => 'boolean']],
                        'additionalProperties' => ['type' => 'integer', 'enum' => [3]],
                    ],
                    'Teal' => ['type' => 'object', 'properties' => ['raven' => ['type' => 'string']], 'required' => ['raven']],
                ],
                [
                    '{"a":[{"hue":"red"}]}' => true,
                    '{"a":null}' => true,
                    '{"a":[{"hue":"zzq"}]}' => false,
                    '{"b":{"k":{"hue":"blue"}}}' => true,
                    '{"b":null}' => true,
                    '{"b":{"k":{}}}' => false,
                    '{"b":{"k":{"hue":"zzq"}}}' => false,
                    '{"d":[{"hue":"red"}]}' => true,
                    '{"d":[{}]}' => false,
                    '{"f":[{"hue":"red"}]}' => true,
                    '{"f":[{"hue":null}]}' => false,
                    '{"kiwi":{"ka":{"hue":"red"}}}' => true,
                    '{"kiwi":{"ka":{"hue":7}}}' => false,
                    '{"moth":{"a":{"hue":"red","lit":true,"extra":3}}}' => true,
                    '{"moth":{"a":{"hue":"zzq"}}}' => false,
                    '{"moth":{"a":{"stray":4}}}' => false,
                    '{"moth":{"a":{"lit":null}}}' => false,
                    '{"c":[true,{"raven":"r"}]}' => true,
                    '{"c":[true,{}]}' => false,
                    '{"plainList":[{"hue":"red"}]}' => true,
                    '{"plainList":[{}]}' => false,
                    '{"plainMap":{"k":{"hue":"blue"}}}' => true,
                    '{"plainMap":{"k":{"hue":"zzq"}}}' => false,
                ],
                // `moth` is the map of `Ring` objects `type: [object, "null"]` spells, and Symfony builds
                // each value into a `Ring`: the undeclared `stray` is left behind before any validator
                // runs, its value unchecked — README.support-matrix, "a key `additionalProperties:
                // {schema}` admits beside the named properties", as for `{type: object,
                // additionalProperties: {$ref: Ring}}`. Held decoded behind the null union, it was judged.
                ['symfony' => ['{"moth":{"a":{"stray":4}}}' => null]],
            ],
            // G2.6: an enum below a container nothing hydrates is kept.
            'enum below a raw container' => [
                '3.1.0',
                $probe([
                    'seal' => ['oneOf' => [$ref('Ring'), ['type' => 'integer']]],
                    'clam' => ['oneOf' => [
                        ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['hue' => ['type' => 'string', 'enum' => ['red', 'blue']]]]],
                        ['type' => 'null'],
                    ]],
                    'fox' => ['type' => 'object', 'additionalProperties' => [
                        'type' => 'object',
                        'properties' => ['kind' => ['type' => 'string', 'enum' => ['circle']]],
                    ]],
                    'solo' => $ref('Solo'),
                    'koala' => ['oneOf' => [$ref('Disc'), $ref('Cone')], 'discriminator' => ['propertyName' => 'kind']],
                ]) + [
                    'Ring' => ['type' => 'object', 'properties' => ['hue' => ['type' => 'string', 'enum' => ['red', 'blue']]]],
                    'Solo' => ['anyOf' => [['type' => 'object', 'properties' => ['egret' => ['type' => 'integer', 'enum' => [-10]]]]]],
                    'Disc' => ['type' => 'object', 'properties' => [
                        'kind' => ['type' => 'string'],
                        'crane' => ['anyOf' => [['type' => 'string'], ['type' => 'integer', 'enum' => [5, 9]]]],
                    ]],
                    'Cone' => ['type' => 'object', 'properties' => ['kind' => ['type' => 'string', 'enum' => ['Cone']]], 'required' => ['kind']],
                ],
                [
                    '{"seal":{"hue":"red"}}' => true,
                    '{"seal":3}' => true,
                    '{"seal":{"hue":"zzq"}}' => false,
                    '{"clam":[{"hue":"red"}]}' => true,
                    '{"clam":[{"hue":"zzq"}]}' => false,
                    '{"fox":{"ka":{"kind":"circle"}}}' => true,
                    '{"fox":{"ka":{"kind":"zzq"}}}' => false,
                    '{"solo":{"egret":-10}}' => true,
                    '{"solo":{"egret":-34}}' => false,
                    '{"koala":{"kind":"Disc","crane":5}}' => true,
                    // Both variants match the tag strictly; the modes that dispatch by it accept.
                    '{"koala":{"kind":"Cone"}}' => null,
                    '{"koala":{"kind":"Disc","crane":6}}' => false,
                ],
            ],
            // A union of an object branch and a map Symfony holds as the decoded `?array`: no branch
            // class is built, so the callback judges every branch. An enum of an inline branch's
            // property (`bison`) had moved into a PHP enum the array never holds, and a `$ref` with
            // keywords beside it (`heron`, `lynx` beside a nested union) was left to its class as a
            // marker that matched every object. A bare `$ref` (`puma`) and a union Symfony builds as
            // classes (`kiwi`) already held.
            'symfony union held as an array keeps its branch checks' => [
                '3.1.0',
                $probe([
                    'bison' => ['anyOf' => [
                        ['type' => 'object', 'properties' => ['tern' => ['type' => 'string'], 'raven' => ['type' => 'integer', 'enum' => [0]]]],
                        ['type' => 'object', 'additionalProperties' => ['type' => 'boolean']],
                    ]],
                    'heron' => ['anyOf' => [
                        $ref('Sienna') + ['properties' => ['raven' => ['type' => 'integer', 'enum' => [0]]]],
                        ['type' => 'object', 'additionalProperties' => ['type' => 'boolean']],
                    ]],
                    'lynx' => ['anyOf' => [
                        $ref('Sienna') + ['properties' => ['raven' => ['type' => 'integer']]],
                        ['anyOf' => [['type' => 'string'], ['type' => 'object', 'additionalProperties' => ['type' => 'boolean']]]],
                    ]],
                    'puma' => ['anyOf' => [$ref('Umber'), ['type' => 'object', 'additionalProperties' => ['type' => 'boolean']]]],
                    'kiwi' => ['anyOf' => [
                        ['type' => 'object', 'properties' => ['raven' => ['type' => 'integer', 'enum' => [0]]]],
                        ['type' => 'string'],
                    ]],
                ]) + [
                    'Sienna' => ['type' => 'object', 'properties' => ['tern' => ['type' => 'string']]],
                    'Umber' => ['type' => 'object', 'properties' => ['tern' => ['type' => 'string', 'maxLength' => 2]]],
                ],
                [
                    '{"bison":{"raven":3}}' => false,
                    '{"bison":{"tern":5}}' => false,
                    '{"bison":{"raven":0,"tern":"a"}}' => true,
                    '{"bison":{"a":true}}' => true,
                    '{"heron":{"raven":3}}' => false,
                    '{"heron":{"tern":5}}' => false,
                    '{"heron":{"raven":0,"tern":"a"}}' => true,
                    '{"heron":{"a":true}}' => true,
                    '{"lynx":{"raven":"x"}}' => false,
                    '{"lynx":{"tern":5}}' => false,
                    '{"lynx":{"raven":0,"tern":"a"}}' => true,
                    '{"lynx":{"a":true}}' => true,
                    '{"lynx":"s"}' => true,
                    '{"puma":{"tern":"abc"}}' => false,
                    '{"puma":{"tern":"ab"}}' => true,
                    '{"puma":{"a":true}}' => true,
                    '{"kiwi":{"raven":3}}' => false,
                    '{"kiwi":{"raven":0}}' => true,
                    '{"kiwi":"s"}' => true,
                    '{"kiwi":5}' => false,
                ],
            ],
        ];
    }

    /**
     * @return array<string, array{0: string, 1: array<string, array<string, mixed>>, 2: array<string, bool|null>, 3?: array<string, array<string, bool|null>>}>
     */
    public static function runtimeAndInterpreterShapeProvider(): array
    {
        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];
        $probe = static fn(array $properties): array => ['Probe' => ['type' => 'object', 'properties' => $properties]];

        return [
            // G3.1: a raw array is judged against every branch, not waved through by a class branch.
            'raw array beside a class branch' => [
                '3.1.0',
                $probe([
                    'a' => ['anyOf' => [$ref('Empty')]],
                    'b' => ['anyOf' => [['type' => 'array', 'items' => ['type' => 'number']], $ref('Empty')]],
                    'c' => ['oneOf' => [$ref('Num'), ['type' => 'array', 'items' => ['type' => 'string', 'maxLength' => 4]]]],
                    'd' => ['oneOf' => [$ref('Num'), ['type' => 'object', 'additionalProperties' => ['type' => 'string']]]],
                ]) + [
                    'Empty' => ['type' => 'object', 'properties' => []],
                    'Num' => ['type' => 'integer', 'enum' => [-21]],
                ],
                [
                    '{}' => true,
                    '{"a":{}}' => true,
                    '{"a":{"k":1}}' => true,
                    '{"a":[null]}' => false,
                    '{"b":[1.5]}' => true,
                    '{"b":{}}' => true,
                    '{"b":[true]}' => false,
                    '{"c":-21}' => true,
                    '{"c":["ok"]}' => true,
                    '{"c":5}' => false,
                    '{"c":["toolong"]}' => false,
                    '{"c":[true]}' => false,
                    '{"d":-21}' => true,
                    '{"d":{"k":"s"}}' => true,
                    '{"d":{"k":null}}' => false,
                    '{"d":{"k":1}}' => false,
                ],
                // The class `Empty` has no properties, so symfony and yii3 type and check it as a
                // free-form `array`, which a JSON list satisfies: the generator half — `{type: object}`
                // for a properties-less object `$ref` branch — is not this interpreter's to close.
                [
                    'symfony' => ['{"a":[null]}' => null, '{"b":[true]}' => null],
                    'yii3' => ['{"a":[null]}' => null],
                ],
            ],
            // G3.2: an enum class branch matches no array at all.
            'array beside an enum class branch' => [
                '3.1.0',
                $probe(['macaw' => ['anyOf' => [$ref('Teal'), ['type' => 'array', 'items' => ['type' => 'string', 'minLength' => 1]]]]]) + [
                    'Teal' => ['type' => 'integer', 'enum' => [-16]],
                ],
                [
                    '{"macaw":-16}' => true,
                    '{"macaw":["a"]}' => true,
                    '{"macaw":-15}' => false,
                    '{"macaw":[""]}' => false,
                    '{"macaw":[null]}' => false,
                    '{"macaw":[{"zz":1}]}' => false,
                ],
            ],
            // G3.3: a union branch that filters to nothing is still an alternative.
            'union branch filtering to nothing' => [
                '3.1.0',
                $probe([
                    'yak' => ['oneOf' => [
                        ['type' => 'string'],
                        ['allOf' => [
                            ['type' => 'object', 'properties' => ['heron' => []]],
                            ['type' => 'object', 'properties' => ['macaw' => ['type' => 'string']], 'required' => ['macaw']],
                        ]],
                    ]],
                    'fox' => ['oneOf' => [
                        ['type' => 'array'],
                        ['type' => 'string'],
                        ['allOf' => [
                            ['type' => 'object', 'properties' => ['ant' => ['type' => 'integer']]],
                            ['type' => 'object', 'properties' => ['bee' => ['type' => 'string']], 'required' => ['bee']],
                        ]],
                    ]],
                ]),
                [
                    '{"yak":"s"}' => true,
                    '{"yak":{"macaw":"haa"}}' => true,
                    '{"yak":5}' => false,
                    '{"fox":{"bee":"x"}}' => true,
                    '{"fox":"s"}' => true,
                    '{"fox":[1]}' => true,
                    '{"fox":5}' => false,
                    '{"fox":{}}' => false,
                ],
                [
                    // README.support-matrix, 'a scalar for a property typed as a generated class': the
                    // serializer tries the class member first and collects its missing required property —
                    // on 7.4.10; newer releases refuse the scalar for the class and try the string member.
                    'symfony' => ['{"yak":"s"}' => null, '{"fox":"s"}' => null, '{"fox":{}}' => null],
                    // README.support-matrix, the EMPTY JSON array row: `{}` is `[]` once decoded.
                    'yii3' => ['{"fox":{}}' => null],
                ],
            ],
            // G3.4: every key of an object is checked against `additionalProperties`, list-like or not.
            'additionalProperties on list-like keys' => [
                '3.1.0',
                $probe([
                    'pole' => ['type' => 'object', 'additionalProperties' => ['type' => 'boolean']],
                    'vole' => ['anyOf' => [['type' => 'integer'], ['type' => 'object', 'additionalProperties' => ['type' => 'boolean']]]],
                ]),
                [
                    '{"pole":{"0":true,"1":false}}' => true,
                    '{"pole":{"0":1,"1":2}}' => false,
                    '{"pole":[1,2]}' => false,
                    '{"vole":3}' => true,
                    '{"vole":{"0":true}}' => true,
                    '{"vole":{"0":1,"1":2}}' => false,
                    '{"vole":{"1":1}}' => false,
                ],
            ],
            // G3.5: a JSON list is no object, inside a union too.
            'object branch beside a string' => [
                '3.0.3',
                $probe([
                    'fox' => ['anyOf' => [['type' => 'object'], ['type' => 'string']]],
                    'owl' => ['type' => 'object'],
                ]),
                [
                    '{"fox":{"k":1}}' => true,
                    '{"fox":"s"}' => true,
                    '{"fox":[2]}' => false,
                    '{"fox":5}' => false,
                    '{"owl":{"k":1}}' => true,
                    '{"owl":[2]}' => false,
                ],
                // README.support-matrix, 'a JSON array for a `type: object` property': the serializer and
                // the hydrator have decoded the body before anything can tell `[2]` from `{"0": 2}`.
                [
                    'symfony' => ['{"fox":[2]}' => null, '{"owl":[2]}' => null],
                    'yii3' => ['{"fox":[2]}' => null, '{"owl":[2]}' => null],
                ],
            ],
            // G3.6: a bare `array` map value is any container.
            'map of bare arrays' => [
                '3.1.0',
                $probe([
                    'shelf' => ['type' => 'object', 'additionalProperties' => $ref('Row')],
                    'rack' => ['type' => 'object', 'additionalProperties' => ['anyOf' => [['type' => 'array']]]],
                    'tray' => ['type' => 'object', 'additionalProperties' => ['anyOf' => [['type' => 'array'], ['type' => 'object']]]],
                    'bin' => ['type' => 'array', 'items' => ['type' => ['array', 'object']]],
                ]) + ['Row' => ['type' => 'array']],
                [
                    '{"shelf":{"ka":["blue"]}}' => true,
                    '{"shelf":{"ka":[]}}' => true,
                    '{"shelf":{"ka":"blue"}}' => false,
                    '{"rack":{"ka":[1,"x"]}}' => true,
                    '{"rack":{"ka":5}}' => false,
                    '{"tray":{"ka":[1]}}' => true,
                    '{"tray":{"ka":{"a":1}}}' => true,
                    '{"tray":{"ka":5}}' => false,
                    '{"bin":[[1],{"a":1}]}' => true,
                    '{"bin":[5]}' => false,
                ],
            ],
            // G3.7: an object branch is found below a nested union and behind a class.
            'object branch in a nested union' => [
                '3.1.0',
                $probe([
                    'b' => ['oneOf' => [['anyOf' => [['type' => 'integer'], ['type' => 'object']]]]],
                    'e' => ['anyOf' => [$ref('Free'), ['type' => 'string']]],
                ]) + ['Free' => ['type' => 'object', 'properties' => []]],
                [
                    '{"b":{"k":true}}' => true,
                    '{"b":3}' => true,
                    '{"b":"s"}' => false,
                    '{"e":{"x":1}}' => true,
                    '{"e":"s"}' => true,
                    '{"e":5}' => false,
                ],
            ],
            // G3.8: a date format below `oneOf` → `allOf` stays a date.
            'date below oneOf and allOf' => [
                '3.1.0',
                $probe(['b' => ['oneOf' => [['allOf' => [['type' => 'string', 'format' => 'date']]]]]]),
                [
                    '{"b":"2012-03-26"}' => true,
                    '{"b":"2012-13-26"}' => false,
                    '{"b":5}' => false,
                ],
                // Symfony: the date is read as `!Y-m-d`, and PHP rolls month 13 over (README.support-matrix, the impossible calendar date row).
                ['symfony' => ['{"b":"2012-13-26"}' => true]],
            ],
            // A JSON object beside an `array` branch and a class branch belongs to the class: the
            // array branch took it as a map, and the class's own rules were never read.
            'class branch beside an array branch' => [
                '3.0.3',
                $probe([
                    'fox' => ['anyOf' => [['type' => 'array'], $ref('Lime')]],
                    'elk' => ['oneOf' => [$ref('Lime'), ['type' => 'array', 'items' => ['type' => 'string']]]],
                ]) + [
                    'Lime' => [
                        'type' => 'object',
                        'required' => ['hue'],
                        'properties' => ['hue' => ['type' => 'string', 'maxLength' => 2]],
                        'additionalProperties' => false,
                    ],
                ],
                [
                    '{"fox":{"hue":"ab"}}' => true,
                    '{"fox":["x"]}' => true,
                    '{"fox":[]}' => true,
                    '{"fox":{"hue":"abc"}}' => false,
                    '{"fox":{}}' => false,
                    '{"fox":{"hue":7}}' => false,
                    '{"fox":{"hue":"a","stray":1}}' => false,
                    '{"fox":"x"}' => false,
                    '{"elk":{"hue":"ab"}}' => true,
                    '{"elk":["x"]}' => true,
                    '{"elk":[7]}' => false,
                    '{"elk":{"hue":"abc"}}' => false,
                    '{"elk":{}}' => false,
                    '{"elk":{"hue":"a","stray":1}}' => false,
                ],
                [
                    // An undeclared key is gone before generated code runs (README.support-matrix, the
                    // `additionalProperties: false` row); the serializer tries the class member first,
                    // and 7.4.10 collects its missing required key for a valid list (the row "a scalar
                    // for a property typed as a generated class").
                    'symfony' => [
                        '{"fox":["x"]}' => null,
                        '{"fox":[]}' => null,
                        '{"elk":["x"]}' => null,
                        '{"fox":{"hue":"a","stray":1}}' => null,
                        '{"elk":{"hue":"a","stray":1}}' => null,
                        // Held as the decoded array since 2.15.162, as in yii3 below.
                        '{"fox":{}}' => null,
                        '{"elk":{}}' => null,
                    ],
                    // `{}` decodes to the same empty PHP array as `[]`, so the array member takes it
                    // (README.support-matrix, the EMPTY JSON array row).
                    'yii3' => ['{"fox":{}}' => null, '{"elk":{}}' => null],
                ],
            ],
            // An empty object below a nested union whose every branch pins `object`.
            'empty object below a nested object union' => [
                '3.1.0',
                $probe([
                    'owl' => ['oneOf' => [['oneOf' => [['type' => 'object']]]]],
                    'emu' => ['anyOf' => [['anyOf' => [['type' => 'object']]]]],
                    'yak' => ['oneOf' => [['oneOf' => [['type' => 'object']]], ['type' => 'string']]],
                    'cat' => ['oneOf' => [['type' => 'object']]],
                ]),
                [
                    '{"owl":{}}' => true,
                    '{"owl":{"a":1}}' => true,
                    '{"owl":[]}' => false,
                    '{"owl":5}' => false,
                    '{"emu":{}}' => true,
                    '{"emu":[1]}' => false,
                    '{"yak":{}}' => true,
                    '{"yak":"s"}' => true,
                    '{"yak":[]}' => false,
                    '{"cat":{}}' => true,
                    '{"cat":[]}' => false,
                ],
                // An empty JSON array reads as `{}` once the framework decoded the body, and a
                // JSON list as an object in symfony and yii3 (README.support-matrix, the EMPTY JSON
                // array row and the JSON array for a `type: object` row).
                [
                    'symfony' => ['{"owl":[]}' => null, '{"emu":[1]}' => null, '{"yak":[]}' => null, '{"cat":[]}' => null],
                    'yii3' => ['{"owl":[]}' => null, '{"emu":[1]}' => null, '{"yak":[]}' => null, '{"cat":[]}' => null],
                    // README.support-matrix, the EMPTY JSON container row: laravel and laravel-data take `[]` for
                    // `type: object` as the empty object a PHP client sends (`json_encode([])`); runtime judges it as sent.
                    'laravel' => ['{"owl":[]}' => true, '{"yak":[]}' => true, '{"cat":[]}' => true],
                    'laravel-data' => ['{"owl":[]}' => true, '{"yak":[]}' => true, '{"cat":[]}' => true],
                ],
            ],
            // LV-R3-1: Laravel never runs a union member's own rules, so an enum on a property of an
            // INLINE object branch — written there or behind a `$ref` — is the interpreter's to check.
            'enum on a property of an inline object branch' => [
                '3.0.3',
                $probe([
                    'fox' => ['anyOf' => [['type' => 'string'], ['type' => 'object', 'properties' => ['hue' => ['type' => 'string', 'enum' => ['amber']]]]]],
                    'elk' => ['anyOf' => [['type' => 'object', 'properties' => ['hue' => $ref('Tint')]], ['type' => 'string']]],
                    'owl' => ['type' => 'object', 'properties' => ['hue' => $ref('Tint')]],
                    'yak' => ['anyOf' => [$ref('Swatch'), ['type' => 'string']]],
                ]) + [
                    'Tint' => ['type' => 'string', 'enum' => ['green']],
                    'Swatch' => ['type' => 'object', 'properties' => ['hue' => ['type' => 'string', 'enum' => ['green']], 'tone' => $ref('Tint')]],
                ],
                [
                    '{"fox":{"hue":"amber"}}' => true,
                    '{"fox":"x"}' => true,
                    '{"fox":{"hue":"teal"}}' => false,
                    '{"elk":{"hue":"green"}}' => true,
                    '{"elk":{"hue":"red"}}' => false,
                    '{"elk":{"hue":true}}' => false,
                    '{"elk":{"hue":null}}' => false,
                    '{"owl":{"hue":"green"}}' => true,
                    '{"owl":{"hue":null}}' => false,
                    '{"yak":{"tone":"green"}}' => true,
                    '{"yak":{"hue":"teal"}}' => false,
                    '{"yak":{"tone":"teal"}}' => false,
                ],
            ],
            // LV-R3-2: a `$ref` to a list alias on a union member keeps the keywords of its items.
            'list alias inside a union member class' => [
                '3.0.3',
                $probe([
                    'fox' => ['anyOf' => [$ref('Scarlet'), ['type' => 'string']]],
                    'owl' => $ref('Scarlet'),
                ]) + [
                    'Jade' => ['type' => 'array', 'items' => ['type' => 'string', 'maxLength' => 2]],
                    'Scarlet' => ['type' => 'object', 'properties' => [
                        'inl' => ['type' => 'array', 'items' => ['type' => 'string', 'maxLength' => 2]],
                        'plain' => $ref('Jade'),
                        'cnt' => ['allOf' => [$ref('Jade')], 'maxItems' => 1],
                    ]],
                ],
                [
                    '{"fox":{"plain":["ab"]}}' => true,
                    '{"fox":{"plain":["abcd"]}}' => false,
                    '{"fox":{"inl":["abcd"]}}' => false,
                    '{"fox":{"cnt":["a","b"]}}' => false,
                    '{"fox":{"cnt":["abcd"]}}' => false,
                    '{"owl":{"plain":["abcd"]}}' => false,
                ],
            ],
            // LV-R3-3: a scalar alias inside an `allOf` property of a union member is that scalar.
            'scalar alias in an allOf property of a union member' => [
                '3.1.0',
                $probe([
                    'owl' => ['oneOf' => [$ref('Box'), ['type' => 'string']]],
                    'cat' => ['oneOf' => [$ref('Crate'), ['type' => 'string']]],
                ]) + [
                    'Box' => ['type' => 'object', 'properties' => ['heron' => ['allOf' => [
                        ['type' => 'object', 'properties' => ['egret' => ['oneOf' => [$ref('Ochre'), ['type' => 'null']]]]],
                    ]]]],
                    'Crate' => ['type' => 'object', 'properties' => ['heron' => ['allOf' => [
                        ['type' => 'object', 'properties' => ['egret' => ['anyOf' => [$ref('Ochre'), ['type' => 'string']]]]],
                    ]]]],
                    'Ochre' => ['type' => 'number', 'minimum' => -1],
                ],
                [
                    '{"owl":{"heron":{"egret":7}}}' => true,
                    '{"owl":{"heron":{"egret":null}}}' => true,
                    '{"owl":{"heron":{"egret":-5}}}' => false,
                    '{"owl":{"heron":{"egret":"x"}}}' => false,
                    '{"cat":{"heron":{"egret":7}}}' => true,
                    '{"cat":{"heron":{"egret":"x"}}}' => true,
                    '{"cat":{"heron":{"egret":-5}}}' => false,
                ],
            ],
            // LV-R3-4: an EMPTY container is judged by what the raw body sent, `{}` or `[]`.
            'empty JSON container' => [
                '3.1.0',
                $probe([
                    'ant' => ['type' => 'array', 'items' => ['type' => 'integer']],
                    'bee' => ['oneOf' => [
                        ['type' => 'object', 'required' => ['zebu'], 'properties' => ['zebu' => ['type' => 'number']]],
                        ['type' => 'array'],
                    ]],
                    'dog' => ['type' => 'object', 'properties' => ['zebu' => ['type' => 'number']]],
                ]),
                [
                    '{"ant":[]}' => true,
                    '{"ant":{}}' => false,
                    '{"bee":[]}' => true,
                    '{"bee":{"zebu":1}}' => true,
                    '{"bee":{}}' => false,
                    '{"dog":{}}' => true,
                    '{"dog":[]}' => false,
                ],
                // README.support-matrix, the EMPTY JSON array row: the serializer and the hydrator decode
                // the body before anything can tell `{}` from `[]`; symfony also tries the object member
                // of `bee` first (the row "a scalar for a property typed as a generated class").
                [
                    'symfony' => ['{"ant":{}}' => null, '{"bee":[]}' => null, '{"bee":{}}' => null, '{"dog":[]}' => null],
                    'yii3' => ['{"ant":{}}' => null, '{"bee":{}}' => null, '{"dog":[]}' => null],
                    // README.support-matrix, the EMPTY JSON container row: laravel and laravel-data take `[]` for
                    // `type: object` as the empty object a PHP client sends (`json_encode([])`); runtime judges it as sent.
                    'laravel' => ['{"dog":[]}' => true],
                    'laravel-data' => ['{"dog":[]}' => true],
                ],
            ],
            // RT-C: `{}` held as `[]` in the `array`-typed field of a list-or-object union is judged on
            // re-validation as the object it arrived as, not as a list short of `minItems`.
            'empty object beside a list member with minItems' => [
                '3.0.3',
                $probe([
                    'fox' => ['anyOf' => [
                        ['type' => 'array', 'items' => ['type' => 'integer'], 'minItems' => 1],
                        ['type' => 'object'],
                    ]],
                ]),
                [
                    '{"fox":{}}' => true,
                    '{"fox":{"a":1}}' => true,
                    '{"fox":[1]}' => true,
                    '{"fox":[]}' => false,
                    '{"fox":["x"]}' => false,
                ],
                // README.support-matrix, the EMPTY JSON container row: the framework decodes the body
                // before anything can tell `{}` from `[]`, so `{}` is the empty list `minItems` refuses.
                // Symfony's answer goes through its serializer, whose version CI does not share.
                [
                    'symfony' => ['{"fox":{}}' => null],
                    'yii3' => ['{"fox":{}}' => false],
                ],
            ],
        ];
    }

    /**
     * @return array<string, array{0: string, 1: array<string, array<string, mixed>>, 2: array<string, bool|null>}>
     */
    public static function runtimeUnionBranchOfSeveralMembersProvider(): array
    {
        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];
        $probe = static fn(array $properties): array => ['Probe' => ['type' => 'object', 'properties' => $properties]];

        return [
            // A `oneOf` branch that is itself an `anyOf` of objects is ONE branch, though its members
            // become classes of their own beside the other branches': a payload two members of the
            // same `anyOf` accept matches that one branch, not two. A payload the `lion` branch and an
            // `anyOf` member both accept still matches two (`wren`), and a nested `oneOf` stays
            // exactly-one inside (`kite`).
            'anyOf nested as a oneOf branch is one branch' => [
                '3.1.0',
                $probe([
                    'newt' => ['oneOf' => [['anyOf' => [
                        ['type' => 'object', 'properties' => ['otter' => ['type' => 'integer']]],
                        ['type' => 'object', 'properties' => ['otter' => ['type' => 'integer'], 'marten' => ['type' => 'string']]],
                    ]]]],
                    'wren' => ['oneOf' => [
                        ['type' => 'object', 'properties' => ['kind' => ['const' => 'lion']], 'required' => ['kind']],
                        ['anyOf' => [
                            ['type' => 'object', 'properties' => ['otter' => ['type' => 'integer']], 'required' => ['otter']],
                            ['type' => 'object', 'properties' => ['marten' => ['type' => 'string']], 'required' => ['marten']],
                        ]],
                    ]],
                    'kite' => ['oneOf' => [
                        ['type' => 'string'],
                        ['oneOf' => [
                            ['type' => 'object', 'properties' => ['otter' => ['type' => 'integer']], 'required' => ['otter']],
                            ['type' => 'object', 'properties' => ['marten' => ['type' => 'string']], 'required' => ['marten']],
                        ]],
                    ]],
                    'lark' => ['anyOf' => [
                        ['type' => 'string'],
                        ['oneOf' => [
                            ['type' => 'object', 'properties' => ['otter' => ['type' => 'integer']], 'required' => ['otter']],
                            ['type' => 'object', 'properties' => ['marten' => ['type' => 'string']], 'required' => ['marten']],
                        ]],
                    ]],
                ]),
                [
                    '{"newt":{"marten":"jfai"}}' => true,
                    '{"newt":{"otter":1}}' => true,
                    '{"newt":{}}' => true,
                    '{"newt":{"otter":"x"}}' => false,
                    '{"wren":{"otter":1,"marten":"m"}}' => true,
                    '{"wren":{"otter":1}}' => true,
                    '{"wren":{"kind":"lion"}}' => true,
                    '{"wren":{"kind":"lion","otter":1}}' => false,
                    '{"wren":{}}' => false,
                    '{"kite":{"otter":1}}' => true,
                    '{"kite":"s"}' => true,
                    '{"kite":{"otter":1,"marten":"m"}}' => false,
                    '{"lark":{"otter":1}}' => true,
                    '{"lark":"s"}' => true,
                    '{"lark":{"otter":1,"marten":"m"}}' => false,
                ],
            ],
            // A `$ref` to a union component of classes, beside a scalar branch: the component's members
            // are what a payload object is built as — `anyOf` the first that takes it, so an object both
            // take is still one branch of the outer `oneOf` (`newt`) — as for the bare `$ref` (`fern`).
            // A component that is a `oneOf` refuses an object both members take (`toad`).
            'union component beside a scalar branch' => [
                '3.1.0',
                $probe([
                    'newt' => ['oneOf' => [$ref('Shape'), ['type' => 'string']]],
                    'moth' => ['anyOf' => [$ref('Shape'), ['type' => 'string']]],
                    'fern' => $ref('Shape'),
                    'toad' => ['oneOf' => [$ref('Form'), ['type' => 'integer']]],
                ]) + [
                    'Circle' => ['type' => 'object', 'properties' => ['radius' => ['type' => 'integer']]],
                    'Square' => ['type' => 'object', 'properties' => ['side' => ['type' => 'integer']]],
                    'Shape' => ['anyOf' => [$ref('Circle'), $ref('Square')]],
                    'Disc' => ['type' => 'object', 'properties' => ['radius' => ['type' => 'integer']], 'required' => ['radius']],
                    'Tile' => ['type' => 'object', 'properties' => ['side' => ['type' => 'integer']], 'required' => ['side']],
                    'Form' => ['oneOf' => [$ref('Disc'), $ref('Tile')]],
                ],
                [
                    '{"newt":{"radius":1}}' => true,
                    '{"newt":{"side":2}}' => true,
                    '{"newt":{"radius":1,"side":2}}' => true,
                    '{"newt":"x"}' => true,
                    '{"newt":5}' => false,
                    '{"moth":{"radius":1}}' => true,
                    '{"moth":"x"}' => true,
                    '{"moth":{"radius":1,"side":2}}' => true,
                    '{"moth":5}' => false,
                    '{"fern":{"radius":1}}' => true,
                    '{"fern":5}' => false,
                    '{"toad":{"radius":1}}' => true,
                    '{"toad":3}' => true,
                    '{"toad":{"radius":1,"side":2}}' => false,
                    '{"toad":{}}' => false,
                ],
            ],
        ];
    }

    /**
     * @return array<string, array{0: string, 1: array<string, array<string, mixed>>, 2: array<string, bool|null>, 3?: array<string, array<string, bool|null>>, 4?: list<GenerationMode>}>
     */
    public static function symfonyAndYii3RendererShapeProvider(): array
    {
        // A scalar for a union of a generated class and `bool`: symfony/serializer 7.4.10 builds an
        // empty object from it, newer releases refuse it. A scalar beside an `array` member has a test
        // of its own, `testSymfonyRefusesAScalarBesideAListAndAClass`.
        $symfonyScalarForAClass = static fn(string ...$json): array => ['symfony' => array_fill_keys($json, null)];
        // A valid list beside a class that REQUIRES a key: 7.4.10 collects the missing key while it tries
        // the class first (the row "a scalar for a property typed as a generated class").
        $symfonyListBesideARequiringClass = static fn(string ...$json): array => ['symfony' => array_fill_keys($json, null)];
        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];
        $probe = static fn(array $properties): array => ['Probe' => ['type' => 'object', 'properties' => $properties]];
        $ternJackal = [
            ['type' => 'object', 'properties' => ['tern' => ['type' => 'boolean']]],
            ['type' => 'object', 'properties' => ['jackal' => ['type' => 'string', 'pattern' => '^[^q]*$']]],
        ];
        $newtKoala = [
            ['type' => 'object', 'properties' => ['newt' => ['type' => 'string']]],
            ['type' => 'object', 'properties' => ['koala' => ['type' => 'integer', 'multipleOf' => 2]], 'required' => ['koala']],
        ];
        $ternJackalPayloads = static fn(string $name): array => [
            '{"' . $name . '":true}' => true,
            '{"' . $name . '":{"tern":true,"jackal":"ab"}}' => true,
            '{"' . $name . '":{"jackal":[2]}}' => false,
            '{"' . $name . '":{"tern":null}}' => false,
            '{"' . $name . '":{"jackal":"zqy"}}' => false,
            '{"' . $name . '":{"tern":5}}' => false,
            '{"' . $name . '":"x"}' => false,
        ];
        $koalaPayloads = static fn(string $name): array => [
            '{"' . $name . '":[1,"a"]}' => true,
            '{"' . $name . '":{"koala":4,"newt":"a"}}' => true,
            '{"' . $name . '":{"newt":"a"}}' => false,
            '{"' . $name . '":{"koala":3}}' => false,
            '{"' . $name . '":{"koala":4,"newt":5}}' => false,
        ];
        $shapes = [
            'Circle' => ['type' => 'object', 'properties' => ['kind' => ['type' => 'string'], 'r' => ['type' => 'integer']], 'required' => ['kind']],
            'Square' => ['type' => 'object', 'properties' => ['kind' => ['type' => 'string'], 'side' => ['type' => 'integer']], 'required' => ['kind']],
        ];
        $shapeUnion = static fn(?array $mapping): array => [
            'oneOf' => [$ref('Circle'), $ref('Square')],
            'discriminator' => ['propertyName' => 'kind'] + ($mapping === null ? [] : ['mapping' => $mapping]),
        ];
        $roundBox = ['round' => '#/components/schemas/Circle', 'box' => '#/components/schemas/Square'];
        $sharedMemberPayloads = [
            '{"a":{"kind":"round","r":1},"b":{"kind":"Circle","r":1}}' => true,
            '{"a":{"kind":"box","side":2},"b":{"kind":"Square","side":2}}' => true,
            '{"a":{"kind":"box","side":"q"}}' => false,
            '{"a":{"kind":"Circle"}}' => false,
            '{"b":{"kind":"Circle","r":"x"}}' => false,
            '{"b":{"kind":"round"}}' => false,
        ];
        $shapeMembers = [
            'Teal' => ['type' => 'object', 'properties' => ['kind' => ['type' => 'string']]],
            'Olive' => [
                'type' => 'object',
                'properties' => ['kind' => ['type' => 'string'], 'lemur' => ['type' => 'boolean']],
                'required' => ['kind', 'lemur'],
            ],
            'Shape' => [
                'oneOf' => [$ref('Teal'), $ref('Olive')],
                'discriminator' => [
                    'propertyName' => 'kind',
                    'mapping' => ['square' => '#/components/schemas/Teal', 'circle' => '#/components/schemas/Olive'],
                ],
            ],
        ];
        $urchinPayloads = [
            '{"urchin":[{"kind":"circle","lemur":true},{"kind":"square"}]}' => true,
            '{"urchin":[{"kind":"circle"}]}' => false,
            '{"urchin":[{"kind":"circle","lemur":5}]}' => false,
            '{"urchin":[{"kind":"hexagon"}]}' => false,
        ];

        return [
            // SY-1: symfony built every JSON list into an empty class — an invalid list accepted.
            'list of an enum beside an inline object' => [
                '3.0.3',
                $probe(['yak' => ['anyOf' => [
                    ['type' => 'array', 'items' => ['type' => 'string', 'enum' => ['amber']]],
                    ['type' => 'object', 'properties' => ['hyena' => ['type' => 'number']]],
                ]]]),
                [
                    '{"yak":["amber"]}' => true,
                    '{"yak":["zzq"]}' => false,
                    '{"yak":{"hyena":2}}' => true,
                    '{"yak":{"hyena":"x"}}' => false,
                ],
            ],
            'list of integers beside a $ref class' => [
                '3.1.0',
                $probe(['yak' => ['anyOf' => [['type' => 'array', 'items' => ['type' => 'integer']], $ref('Lime')]]]) + [
                    'Lime' => ['type' => 'object', 'properties' => ['llama' => ['type' => 'string']]],
                ],
                [
                    '{"yak":[1,2]}' => true,
                    '{"yak":["x"]}' => false,
                    '{"yak":{"llama":"a"}}' => true,
                    '{"yak":{"llama":5}}' => false,
                ],
            ],
            // With extra attributes refused, an object carrying an undeclared key falls through to the
            // `array` member and is judged there: refused when the class closes its keys.
            'object with an undeclared key beside a list member' => [
                '3.1.0',
                $probe(['yak' => ['anyOf' => [['type' => 'array', 'items' => ['type' => 'integer']], $ref('Lime')]]]) + [
                    'Lime' => ['type' => 'object', 'properties' => ['llama' => ['type' => 'string']], 'additionalProperties' => false],
                ],
                [
                    '{"yak":[1,2]}' => true,
                    '{"yak":{"llama":"a"}}' => true,
                    '{"yak":{"llama":"a","stray":1}}' => false,
                    '{"yak":["x"]}' => false,
                ],
                // An undeclared key is gone before generated code runs (README.support-matrix, the
                // `additionalProperties: false` row).
                ['yii3' => ['{"yak":{"llama":"a","stray":1}}' => null]],
            ],
            // SY-3: the second union had no members of its own, rendered as a class, and generation died.
            'two discriminated unions sharing members' => [
                '3.1.0',
                ['Probe' => ['type' => 'object', 'properties' => ['a' => $ref('ShapeA'), 'b' => $ref('ShapeB')]]]
                + ['ShapeA' => $shapeUnion($roundBox), 'ShapeB' => $shapeUnion(null)] + $shapes,
                $sharedMemberPayloads,
                [],
                // Runtime makes each member EXTEND its one base, so a member two bases share extends
                // neither; laravel-data refuses the shape at generation, by name.
                [GenerationMode::Runtime, GenerationMode::LaravelData],
            ],
            'two inline discriminated unions sharing members' => [
                '3.1.0',
                ['Probe' => ['type' => 'object', 'properties' => ['a' => $shapeUnion($roundBox), 'b' => $shapeUnion(null)]]] + $shapes,
                $sharedMemberPayloads,
                [],
                // Runtime and laravel-data read an inline discriminated union beside a second one with
                // the same members wrongly (an open defect of those modes, outside this table's renderers).
                [GenerationMode::Runtime, GenerationMode::LaravelData],
            ],
            // YI-1: the class branch is held as the decoded array; its `allOf` was left for the class.
            'allOf object beside a boolean' => [
                '3.1.0',
                $probe(['dingo' => ['anyOf' => [['type' => 'boolean'], ['type' => 'object', 'allOf' => $ternJackal]]]]),
                $ternJackalPayloads('dingo'),
                $symfonyScalarForAClass('{"dingo":"x"}'),
            ],
            'single-fragment allOf object beside a boolean' => [
                '3.1.0',
                $probe(['dingo' => ['anyOf' => [['type' => 'boolean'], ['allOf' => [[
                    'type' => 'object',
                    'properties' => ['tern' => ['type' => 'boolean'], 'jackal' => ['type' => 'string', 'pattern' => '^[^q]*$']],
                ]]]]]]),
                $ternJackalPayloads('dingo'),
                $symfonyScalarForAClass('{"dingo":"x"}'),
            ],
            '$ref to an allOf component beside a boolean' => [
                '3.1.0',
                $probe(['dingo' => ['anyOf' => [['type' => 'boolean'], $ref('Lime')]]]) + ['Lime' => ['allOf' => $ternJackal]],
                $ternJackalPayloads('dingo'),
                $symfonyScalarForAClass('{"dingo":"x"}'),
            ],
            'allOf object beside an array' => [
                '3.1.0',
                $probe(['raven' => ['anyOf' => [['type' => 'array'], ['allOf' => $newtKoala]]]]),
                $koalaPayloads('raven'),
                $symfonyListBesideARequiringClass('{"raven":[1,"a"]}'),
            ],
            // Pinned: the inline object spelling already worked.
            'inline object beside a boolean' => [
                '3.1.0',
                $probe(['dingo' => ['anyOf' => [['type' => 'boolean'], [
                    'type' => 'object',
                    'properties' => ['tern' => ['type' => 'boolean'], 'jackal' => ['type' => 'string', 'pattern' => '^[^q]*$']],
                ]]]]),
                $ternJackalPayloads('dingo'),
                $symfonyScalarForAClass('{"dingo":"x"}'),
            ],
            'inline object beside an array' => [
                '3.1.0',
                $probe(['raven' => ['anyOf' => [['type' => 'array'], [
                    'type' => 'object',
                    'properties' => ['newt' => ['type' => 'string'], 'koala' => ['type' => 'integer', 'multipleOf' => 2]],
                    'required' => ['koala'],
                ]]]]),
                $koalaPayloads('raven'),
                $symfonyListBesideARequiringClass('{"raven":[1,"a"]}'),
            ],
            // YI-2: an enum under the class branch was dropped as one its PHP enum type checks.
            'enum under an object beside a list' => [
                '3.1.0',
                $probe(['macaw' => ['anyOf' => [
                    ['type' => 'array', 'items' => ['type' => 'string']],
                    ['type' => 'object', 'properties' => [
                        'llama' => ['type' => 'integer', 'enum' => [-5]],
                        'puma' => ['type' => 'string', 'enum' => ['red']],
                    ]],
                ]]]),
                [
                    '{"macaw":["a"]}' => true,
                    '{"macaw":{"llama":-5,"puma":"red"}}' => true,
                    '{"macaw":{"llama":60}}' => false,
                    '{"macaw":{"llama":"x"}}' => false,
                    '{"macaw":{"puma":"blue"}}' => false,
                ],
                [],
                // An enum member under the class branch: runtime accepts it (an open defect of that mode).
                [GenerationMode::Runtime],
            ],
            'enum under an object beside a boolean' => [
                '3.1.0',
                $probe(['macaw' => ['anyOf' => [
                    ['type' => 'boolean'],
                    ['type' => 'object', 'properties' => ['llama' => ['type' => 'integer', 'enum' => [-5]]]],
                ]]]),
                [
                    '{"macaw":false}' => true,
                    '{"macaw":{"llama":-5}}' => true,
                    '{"macaw":{"llama":60}}' => false,
                    '{"macaw":{"llama":"x"}}' => false,
                ],
            ],
            // YI-3: typed `?int` / `?string` through the wrapper, but no type rule, so the caster coerced.
            'lone allOf-wrapped scalar union member' => [
                '3.1.0',
                $probe([
                    'ocelot' => ['anyOf' => [['allOf' => [['type' => 'integer']]]]],
                    'okapi' => ['oneOf' => [['allOf' => [['type' => 'string']]]]],
                    'plain' => ['allOf' => [['type' => 'integer']]],
                    'tapir' => ['anyOf' => [['type' => 'integer']]],
                ]),
                [
                    '{"ocelot":2,"okapi":"a","plain":3,"tapir":4}' => true,
                    '{"ocelot":[2]}' => false,
                    '{"ocelot":"x"}' => false,
                    '{"okapi":true}' => false,
                    '{"okapi":[1]}' => false,
                    '{"plain":[2]}' => false,
                    '{"tapir":[2]}' => false,
                ],
            ],
            'lone $ref-to-scalar union member' => [
                '3.1.0',
                $probe(['ocelot' => ['anyOf' => [$ref('Count')]]]) + ['Count' => ['type' => 'integer']],
                ['{"ocelot":2}' => true, '{"ocelot":[2]}' => false, '{"ocelot":"x"}' => false],
            ],
            // YI-4: the inline list got the discriminator's if/then, the `$ref`'d one only `type: array`.
            '$ref to a list of a discriminated union' => [
                '3.1.0',
                $probe(['urchin' => $ref('Shapes')]) + ['Shapes' => ['type' => 'array', 'items' => $ref('Shape')]] + $shapeMembers,
                $urchinPayloads,
                [],
                // laravel-data reads a list of a discriminated union wrongly (an open defect of that mode).
                [GenerationMode::LaravelData],
            ],
            'inline list of a discriminated union' => [
                '3.1.0',
                $probe(['urchin' => ['type' => 'array', 'items' => $ref('Shape')]]) + $shapeMembers,
                $urchinPayloads,
                [],
                // laravel-data reads a list of a discriminated union wrongly (an open defect of that mode).
                [GenerationMode::LaravelData],
            ],
            // Symfony typed the map value `?array<Fox>`, and the serializer checked the keys of the
            // inner list as strings: every non-empty list was refused. Declared `array<Fox>`, a null
            // value is refused instead — the README.support-matrix row on a `null` VALUE of a map
            // (`ArrayDenormalizer` takes no null). A nullable list COMPONENT of an enum (`otter`) is
            // held as the strings it arrives as since 2.15.159, as the inline list is, so its null is
            // accepted. The list of integers and the non-nullable map are the controls. The LIST-ITEM
            // position is the same boundary (`foxes`, and `kits` through a nullable `Foxes` component):
            // `ArrayDenormalizer` hands the null item to the inner `Fox[]` denormalization, which refuses it.
            'a map of nullable lists of a class or an enum' => [
                '3.0.3',
                [
                    'Fox' => ['type' => 'object', 'properties' => ['tail' => ['type' => 'string']]],
                    'Azure' => ['type' => 'array', 'items' => ['type' => 'integer', 'enum' => [3]]],
                    'Foxes' => ['type' => 'array', 'nullable' => true, 'items' => $ref('Fox')],
                ] + $probe([
                    'panda' => ['type' => 'object', 'additionalProperties' => ['type' => 'array', 'nullable' => true, 'items' => $ref('Fox')]],
                    'otter' => ['type' => 'object', 'additionalProperties' => ['allOf' => [$ref('Azure')], 'nullable' => true]],
                    'wolf' => ['type' => 'object', 'additionalProperties' => ['type' => 'array', 'nullable' => true, 'items' => ['type' => 'integer']]],
                    'lynx' => ['type' => 'object', 'additionalProperties' => ['type' => 'array', 'items' => $ref('Fox')]],
                    'foxes' => ['type' => 'array', 'items' => ['type' => 'array', 'nullable' => true, 'items' => $ref('Fox')]],
                    'kits' => ['type' => 'array', 'items' => $ref('Foxes')],
                ]),
                [
                    '{"panda":{"ka":[{"tail":"x"}]}}' => true,
                    '{"panda":{"ka":[{"tail":"x"}],"kb":[]}}' => true,
                    '{"panda":{"ka":[{"tail":5}]}}' => false,
                    '{"panda":{"ka":null}}' => true,
                    '{"otter":{"ka":[3]}}' => true,
                    '{"otter":{"ka":[4]}}' => false,
                    '{"otter":{"ka":null}}' => true,
                    '{"wolf":{"ka":[1,2]}}' => true,
                    '{"wolf":{"ka":null}}' => true,
                    '{"wolf":{"ka":["a"]}}' => false,
                    '{"lynx":{"ka":[{"tail":"x"}]}}' => true,
                    '{"lynx":{"ka":null}}' => false,
                    '{"foxes":[[{"tail":"x"}]]}' => true,
                    '{"foxes":[[{"tail":5}]]}' => false,
                    '{"foxes":[null]}' => true,
                    '{"kits":[[{"tail":"x"}]]}' => true,
                    '{"kits":[[{"tail":5}]]}' => false,
                    '{"kits":[null]}' => true,
                ],
                ['symfony' => ['{"panda":{"ka":null}}' => false, '{"foxes":[null]}' => false, '{"kits":[null]}' => false]],
            ],
            // Symfony checked a `{type: object}` member as the union's class, so any object that is
            // not a valid Lime was refused. It holds the value as the `array` the free-form member is.
            'a free-form object member beside a class' => [
                '3.0.3',
                [
                    'Lime' => ['type' => 'object', 'required' => ['hue'], 'properties' => ['hue' => ['type' => 'string']]],
                ] + $probe([
                    'fox' => ['anyOf' => [$ref('Lime'), ['type' => 'object']]],
                    'emu' => ['anyOf' => [['type' => 'array'], $ref('Lime'), ['type' => 'object']]],
                ]),
                [
                    '{"fox":{"any":1}}' => true,
                    '{"fox":{"hue":5}}' => true,
                    '{"fox":{"hue":"a"}}' => true,
                    '{"fox":5}' => false,
                    '{"fox":"x"}' => false,
                    '{"fox":[1]}' => false,
                    '{"emu":{"any":1}}' => true,
                    '{"emu":{"hue":"a"}}' => true,
                    '{"emu":[1]}' => true,
                    '{"emu":5}' => false,
                ],
                // README.support-matrix, "a JSON array for a `type: object` property": once decoded,
                // `[1]` and `{"0":1}` are one PHP value.
                ['symfony' => ['{"fox":[1]}' => true], 'yii3' => ['{"fox":[1]}' => true]],
            ],
            // Symfony dropped the branch's `required`, and pruned the property's `anyOf` as if the branch
            // class covered it. (The name was undeclared until 2.15.168, which refuses such a class.)
            'an object branch requiring a name beside a list' => [
                '3.0.3',
                $probe([
                    'fox' => ['anyOf' => [
                        ['type' => 'array', 'items' => ['type' => 'integer']],
                        ['type' => 'object', 'properties' => ['tail' => ['type' => 'string'], 'ear' => ['type' => 'integer']], 'required' => ['ear']],
                    ]],
                ]),
                [
                    '{"fox":{"tail":"x"}}' => false,
                    '{"fox":{"ear":1,"tail":"x"}}' => true,
                    '{"fox":{"ear":1,"tail":5}}' => false,
                    '{"fox":[1]}' => true,
                    '{"fox":["a"]}' => false,
                ],
            ],
            // Yii3 stringified a boolean or an integer before the rules ran when the declared type
            // kept `string` beside the date: `true` then failed the date format and the enum.
            'a boolean beside a string enum and a date' => [
                '3.0.3',
                $probe([
                    'otter' => ['oneOf' => [['type' => 'boolean'], ['type' => 'string', 'enum' => ['red']], ['type' => 'string', 'format' => 'date']]],
                ]),
                [
                    '{"otter":true}' => true,
                    '{"otter":"red"}' => true,
                    '{"otter":"2024-01-02"}' => true,
                    '{"otter":"blue"}' => false,
                    '{"otter":5}' => false,
                ],
                [],
                // Both laravel modes type the property without `string`: laravel crashes on the date,
                // laravel-data casts every string as a date-time (open defects of those modes).
                [GenerationMode::Laravel, GenerationMode::LaravelData],
            ],
            'a boolean or an integer in a date union' => [
                '3.0.3',
                $probe([
                    'mole' => ['oneOf' => [['type' => 'boolean'], ['type' => 'integer', 'enum' => [35]], ['type' => 'string', 'format' => 'date-time']]],
                    'vole' => ['oneOf' => [['type' => 'boolean'], ['type' => 'integer'], ['type' => 'string', 'format' => 'date']]],
                ]),
                [
                    '{"mole":35}' => true,
                    '{"mole":true}' => true,
                    '{"mole":"2024-01-02T03:04:05Z"}' => true,
                    '{"mole":36}' => false,
                    '{"mole":"blue"}' => false,
                    '{"vole":true}' => true,
                    '{"vole":7}' => true,
                    '{"vole":"2024-01-02"}' => true,
                    '{"vole":"blue"}' => false,
                ],
            ],
            // Yii3 held the property raw and checked the object branch with the constraints of the
            // branch class, whose enum had moved into a PHP type that is never built here.
            'an enum in an object branch beside a string spelled as allOf' => [
                '3.0.3',
                ['Cobalt' => ['type' => 'string']] + $probe([
                    'badger' => ['anyOf' => [
                        ['type' => 'object', 'properties' => ['newt' => ['type' => 'integer', 'enum' => [-9]]]],
                        ['allOf' => [[], $ref('Cobalt')]],
                    ]],
                    'ferret' => ['anyOf' => [
                        ['type' => 'object', 'properties' => ['newt' => ['type' => 'integer', 'enum' => [-9]]]],
                        ['type' => 'string'],
                    ]],
                ]),
                [
                    '{"badger":{"newt":-10}}' => false,
                    '{"badger":{"newt":-9}}' => true,
                    '{"badger":"x"}' => true,
                    '{"badger":5}' => false,
                    '{"ferret":{"newt":-10}}' => false,
                    '{"ferret":{"newt":-9}}' => true,
                    '{"ferret":"x"}' => true,
                ],
            ],
        ];
    }

    /**
     * @return array<string, array{0: array<string, array<string, mixed>>, 1: array<string, bool|null>, 2?: array<string, array<string, bool|null>>}>
     */
    public static function branchObjectShapeProvider(): array
    {
        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];
        $members = static fn(string $first, array $firstHue, string $second, array $secondHue): array => [
            $first => ['type' => 'object', 'properties' => [
                'kind' => ['type' => 'string', 'enum' => [strtolower($first)]],
                'hue' => $firstHue,
            ]],
            $second => ['type' => 'object', 'required' => ['kind', 'hue'], 'properties' => [
                'kind' => ['type' => 'string', 'enum' => [strtolower($second)]],
                'hue' => $secondHue,
            ]],
        ];
        $union = static fn(string $first, string $second): array => [
            'oneOf' => [$ref($first), $ref($second)],
            'discriminator' => ['propertyName' => 'kind', 'mapping' => [
                strtolower($first) => '#/components/schemas/' . $first,
                strtolower($second) => '#/components/schemas/' . $second,
            ]],
        ];
        $listHue = ['type' => 'array', 'items' => ['type' => 'string']];
        $objectHue = ['type' => 'object', 'properties' => ['red' => ['type' => 'boolean']]];
        $colours = ['type' => 'array', 'items' => ['type' => 'string', 'enum' => ['red', 'blue']]];
        $probe = static fn(array $properties): array => ['Probe' => ['type' => 'object', 'properties' => $properties]];
        $strings = ['type' => 'array', 'items' => ['type' => 'string']];
        $redObject = ['type' => 'object', 'required' => ['red']];
        $newtObject = ['type' => 'object', 'properties' => ['newt' => ['type' => 'string']]];

        return [
            'a list member beside an object member of a discriminated union' => [
                $members('Square', $listHue, 'Triangle', $objectHue)
                + ['Pet' => $union('Square', 'Triangle'), 'Probe' => ['type' => 'object', 'properties' => [
                    'pet' => $ref('Pet'),
                    'gem' => $union('Square', 'Triangle'),
                ]]],
                [
                    '{"pet":{"kind":"square","hue":["a"]}}' => true,
                    '{"pet":{"kind":"square","hue":[]}}' => true,
                    '{"pet":{"kind":"triangle","hue":{"red":true}}}' => true,
                    '{"pet":{"kind":"triangle","hue":["a"]}}' => false,
                    '{"pet":{"kind":"triangle","hue":5}}' => false,
                    '{"gem":{"kind":"square","hue":["a"]}}' => true,
                    '{"gem":{"kind":"triangle","hue":{"red":true}}}' => true,
                    '{"gem":{"kind":"triangle","hue":["a"]}}' => false,
                ],
                [
                    // README.support-matrix, "a JSON array for a `type: object` property": decoded, `["a"]`
                    // is `{"0":"a"}`. A scalar for the generated class: built on serializer 7.4.10,
                    // refused by newer releases.
                    'symfony' => [
                        '{"pet":{"kind":"triangle","hue":["a"]}}' => true,
                        '{"gem":{"kind":"triangle","hue":["a"]}}' => true,
                        '{"pet":{"kind":"triangle","hue":5}}' => null,
                    ],
                    'yii3' => ['{"pet":{"kind":"triangle","hue":["a"]}}' => true, '{"gem":{"kind":"triangle","hue":["a"]}}' => true],
                ],
            ],
            'the object member listed first' => [
                $members('Circle', $objectHue, 'Oval', $listHue)
                + ['Pet' => $union('Circle', 'Oval'), 'Probe' => ['type' => 'object', 'properties' => ['pet' => $ref('Pet')]]],
                [
                    '{"pet":{"kind":"oval","hue":["a"]}}' => true,
                    '{"pet":{"kind":"circle","hue":{"red":true}}}' => true,
                    '{"pet":{"kind":"circle","hue":["a"]}}' => false,
                ],
                [
                    // README.support-matrix, "a JSON array for a `type: object` property".
                    'symfony' => ['{"pet":{"kind":"circle","hue":["a"]}}' => true],
                    'yii3' => ['{"pet":{"kind":"circle","hue":["a"]}}' => true],
                ],
            ],
            'control: scalar members of a discriminated union' => [
                $members('Square', ['type' => 'integer'], 'Triangle', ['type' => 'string'])
                + ['Pet' => $union('Square', 'Triangle'), 'Probe' => ['type' => 'object', 'properties' => ['pet' => $ref('Pet')]]],
                [
                    '{"pet":{"kind":"square","hue":5}}' => true,
                    '{"pet":{"kind":"square","hue":"x"}}' => false,
                    '{"pet":{"kind":"triangle","hue":"x"}}' => true,
                    '{"pet":{"kind":"triangle","hue":5}}' => false,
                ],
            ],
            'a list beside an object branch asserted through allOf' => [
                ['Plum' => ['type' => 'object'], 'Probe' => ['type' => 'object', 'properties' => [
                    'fox' => ['anyOf' => [$colours, ['allOf' => [['type' => 'object']]]]],
                    'emu' => ['anyOf' => [$colours, ['allOf' => [[], ['allOf' => [$ref('Plum')]]]]]],
                    'owl' => ['anyOf' => [$colours, ['type' => 'object']]],
                ]]],
                [
                    '{"fox":["zzq"]}' => false,
                    '{"fox":[[2]]}' => false,
                    '{"fox":["red"]}' => true,
                    '{"fox":{"a":1}}' => true,
                    '{"fox":5}' => false,
                    '{"emu":["zzq"]}' => false,
                    '{"emu":["red"]}' => true,
                    '{"emu":{"a":1}}' => true,
                    '{"owl":["zzq"]}' => false,
                    '{"owl":[[2]]}' => false,
                    '{"owl":["red"]}' => true,
                    '{"owl":{"a":1}}' => true,
                    '{"owl":5}' => false,
                ],
            ],
            // A union of object members nested in a union with an `array` member: the list belongs to
            // the array member, and the nested union is no map keyed 0..n-1 for it. `[null]` passed as
            // such a map, and the `oneOf` counted `["x"]` twice.
            'a list beside a nested union of object members' => [
                $probe([
                    'lynx' => ['anyOf' => [['oneOf' => [$redObject, ['type' => 'object']]], $strings]],
                    'mole' => ['anyOf' => [['anyOf' => [['type' => 'object'], ['type' => 'boolean']]], $strings]],
                    'wren' => ['oneOf' => [['anyOf' => [$redObject, ['type' => 'object']]], $strings]],
                    // Controls: the object member a direct sibling, and a nested union of scalars.
                    'yak' => ['anyOf' => [['type' => 'object'], $strings]],
                    'ibis' => ['anyOf' => [['oneOf' => [['type' => 'integer'], ['type' => 'boolean']]], $strings]],
                    // The map boundary: no `array` member anywhere, so the decoded list is a map to symfony
                    // and yii3.
                    'kiwi' => ['type' => 'object'],
                ]),
                [
                    '{"lynx":[null]}' => false,
                    '{"lynx":[2.5]}' => false,
                    '{"lynx":["x"]}' => true,
                    '{"lynx":{"blue":1}}' => true,
                    '{"lynx":5}' => false,
                    '{"mole":[null]}' => false,
                    '{"mole":["x"]}' => true,
                    '{"mole":true}' => true,
                    '{"mole":{"blue":1}}' => true,
                    '{"wren":["x"]}' => true,
                    '{"wren":[null]}' => false,
                    '{"wren":{"red":1}}' => true,
                    '{"wren":{"blue":1}}' => true,
                    '{"yak":[null]}' => false,
                    '{"yak":["x"]}' => true,
                    '{"yak":{"blue":1}}' => true,
                    '{"ibis":[null]}' => false,
                    '{"ibis":["x"]}' => true,
                    '{"ibis":true}' => true,
                    '{"kiwi":[null]}' => false,
                    '{"kiwi":{"blue":1}}' => true,
                ],
                [
                    // README.support-matrix, "a JSON array for a `type: object` property".
                    'symfony' => ['{"kiwi":[null]}' => true],
                    'yii3' => ['{"kiwi":[null]}' => true],
                ],
            ],
            // Object items under the `array` member of a union: an inner list is no object. Without the
            // union (`$ref Jade`, `allOf: [$ref Jade]`) the laravel modes refused it from the raw body.
            'object items under the array member of a union' => [
                [
                    'Jade' => ['type' => 'array', 'items' => $newtObject],
                    ...$probe([
                        'puffin' => ['anyOf' => [['type' => 'array', 'items' => $newtObject], ['type' => 'integer']]],
                        'quail' => ['oneOf' => [$ref('Jade'), ['type' => 'boolean']]],
                        // Controls: no union around the list.
                        'robin' => $ref('Jade'),
                        'stork' => ['allOf' => [$ref('Jade')]],
                    ]),
                ],
                [
                    '{"puffin":[[1,2]]}' => false,
                    '{"puffin":[[]]}' => false,
                    '{"puffin":[5]}' => false,
                    '{"puffin":[{"newt":"a"}]}' => true,
                    '{"puffin":[{}]}' => true,
                    '{"puffin":7}' => true,
                    '{"quail":[[1,2]]}' => false,
                    '{"quail":[[]]}' => false,
                    '{"quail":[{"newt":"a"}]}' => true,
                    '{"quail":true}' => true,
                    '{"robin":[[1,2]]}' => false,
                    '{"robin":[{"newt":"a"}]}' => true,
                    '{"stork":[[1,2]]}' => false,
                    '{"stork":[{"newt":"a"}]}' => true,
                ],
                [
                    // Runtime refuses all four too ('param "puffin.0" expects object, got array'), so it
                    // takes the shared expectations above.
                    // README.support-matrix, "a JSON array for a `type: object` property" and "an EMPTY
                    // JSON container": decoded, `[1,2]` is `{"0":1,"1":2}` and `[]` is `{}`.
                    'symfony' => [
                        '{"puffin":[[1,2]]}' => null,
                        '{"puffin":[[]]}' => null,
                        '{"quail":[[1,2]]}' => null,
                        '{"quail":[[]]}' => null,
                        '{"robin":[[1,2]]}' => null,
                        '{"stork":[[1,2]]}' => null,
                    ],
                    'yii3' => [
                        '{"puffin":[[1,2]]}' => null,
                        '{"puffin":[[]]}' => null,
                        '{"quail":[[1,2]]}' => null,
                        '{"quail":[[]]}' => null,
                        '{"robin":[[1,2]]}' => null,
                        '{"stork":[[1,2]]}' => null,
                    ],
                    // README.support-matrix, the EMPTY JSON container row: laravel and laravel-data take `[]` for
                    // `type: object` as the empty object a PHP client sends (`json_encode([])`); runtime judges it as sent.
                    'laravel' => ['{"puffin":[[]]}' => true, '{"quail":[[]]}' => true],
                    'laravel-data' => ['{"puffin":[[]]}' => true, '{"quail":[[]]}' => true],
                ],
            ],
        ];
    }

    /**
     * Two inline object members and a list member, no discriminator. yii3 declared `array` twice — once
     * for the list, once to hold the union of classes as the decoded array — and the class did not load:
     * `Duplicate type array is redundant`. laravel-data resolved the FIRST class's rules on every value,
     * so a valid list and a valid object of the later member were refused for `gecko`.
     */
    public static function twoObjectsBesideAListCases(): iterable
    {
        $schema = ['oneOf' => [
            ['type' => 'object', 'properties' => ['gecko' => ['type' => 'integer']], 'required' => ['gecko']],
            ['type' => 'object', 'properties' => ['koala' => ['type' => 'integer']], 'required' => ['koala']],
            ['type' => 'array', 'minItems' => 2],
        ]];
        $cases = [
            'the first member' => ['{"gecko":1}', '{"gecko":"x"}'],
            'the list member' => ['[1,2]', '[1]'],
            'the later member' => ['{"koala":1}', '{"koala":"x"}'],
        ];
        foreach ($cases as $key => [$valid, $invalid]) {
            foreach (GenerationMode::cases() as $mode) {
                yield $key . ' / ' . $mode->value => [$mode, $key, $schema, '{"f":' . $valid . '}', '{"f":' . $invalid . '}'];
            }
        }
    }

    /**
     * A `format: date` member beside two of boolean, integer and number. yii3 stringified the value
     * ahead of `#[ToDateTime]`, and the cast read `"1"` and `"2.5"` back as the declared `int`: `true`
     * was refused by the integer's bound, `2.5` by both numeric branches or held truncated as 2.
     */
    public static function dateBesideTwoScalarKindsCases(): iterable
    {
        $date = ['type' => 'string', 'format' => 'date'];
        $shade = ['anyOf' => [$date, ['type' => 'boolean'], ['type' => 'integer', 'maximum' => -1]]];
        $flute = ['anyOf' => [$date, ['type' => 'boolean'], ['type' => 'number', 'minimum' => 5]]];
        $oboe = ['anyOf' => [$date, ['type' => 'integer', 'maximum' => 0], ['type' => 'number', 'minimum' => 2.2]]];
        $gong = ['anyOf' => [$date, ['type' => 'integer'], ['type' => 'number', 'minimum' => 2.2]]];
        $cases = [
            'boolean beside a bounded integer' => [$shade, 'true', '5'],
            'false beside a bounded integer' => [$shade, 'false', '0'],
            'boolean beside a bounded number' => [$flute, 'true', '4.5'],
            'false beside a bounded number' => [$flute, 'false', '-1'],
            // `1` and `0` are no booleans: the raw check let them pass as one, and the integer was
            // then held as a timestamp date out of its branch's bounds.
            'one is no boolean beside a bounded integer' => [$shade, 'true', '1'],
            'zero is no boolean beside a bounded number' => [$flute, 'false', '0'],
            'fraction beside a bounded integer' => [$oboe, '2.5', '1.5'],
            'fraction beside an integer' => [$gong, '2.5', '1.5'],
            // Neighbours that already held.
            'date beside a boolean and an integer' => [$shade, '"2024-01-02"', '3'],
            'number beside a boolean' => [$flute, '6.5', 'null'],
            'date beside two numerics' => [$gong, '"2024-01-02"', 'true'],
        ];
        foreach ($cases as $key => [$schema, $valid, $invalid]) {
            foreach (GenerationMode::cases() as $mode) {
                yield $key . ' / ' . $mode->value => [$mode, $key, $schema, '{"f":' . $valid . '}', '{"f":' . $invalid . '}'];
            }
        }
    }

    /**
     * @return array<string, array{0: string, 1: array<string, array<string, mixed>>, 2: array<string, bool|null>, 3?: array<string, array<string, bool|null>>}>
     */
    public static function perModeRendererShapeProvider(): array
    {
        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];
        $probe = static fn(array $properties): array => ['Probe' => ['type' => 'object', 'properties' => $properties]];
        $petUnion = [
            'oneOf' => [['$ref' => '#/components/schemas/Cat'], ['$ref' => '#/components/schemas/Dog']],
            'discriminator' => [
                'propertyName' => 'kind',
                'mapping' => ['cat' => '#/components/schemas/Cat', 'dog' => '#/components/schemas/Dog'],
            ],
        ];
        // Each member pins its own `kind`, so no payload matches both and the union is not ambiguous.
        $kindOf = static fn(string $kind): array => ['type' => 'string', 'enum' => [$kind]];
        $dog = ['type' => 'object', 'properties' => ['kind' => $kindOf('dog')]];
        $cat = ['type' => 'object', 'properties' => ['kind' => $kindOf('cat')]];

        return [
            // SY-R1: an `anyOf` `AtLeastOneOf` cannot spell is still checked.
            'anyOf with one branch or an allOf branch' => [
                '3.1.0',
                $probe([
                    'red' => ['anyOf' => [['type' => 'string', 'maxLength' => 5]]],
                    'egret' => ['anyOf' => [['type' => 'integer', 'maximum' => 20, 'multipleOf' => 5]]],
                    'plum' => ['anyOf' => [['allOf' => [['type' => 'integer'], ['type' => 'integer', 'multipleOf' => 5, 'maximum' => 20]]], ['type' => 'null']]],
                    'mixa' => ['anyOf' => [['allOf' => [['type' => 'string'], ['minLength' => 1]]], ['type' => 'integer']]],
                ]),
                [
                    '{}' => true,
                    '{"red":"abc"}' => true,
                    '{"red":"abcdefg"}' => false,
                    '{"egret":15}' => true,
                    '{"egret":25}' => false,
                    '{"egret":-84}' => false,
                    '{"plum":10}' => true,
                    '{"plum":null}' => true,
                    '{"plum":25}' => false,
                    '{"mixa":"a"}' => true,
                    '{"mixa":3}' => true,
                    '{"mixa":""}' => false,
                ],
            ],
            // SY-R2: a format inside `allOf` is checked.
            'format inside allOf' => [
                '3.1.0',
                $probe([
                    'pink' => ['allOf' => [['type' => 'string', 'format' => 'email']]],
                    'vole' => ['allOf' => [['format' => 'uuid'], ['type' => 'string']]],
                    'dove' => ['allOf' => [['type' => 'string'], ['format' => 'ipv4']]],
                    'wren' => ['allOf' => [$ref('Word'), ['format' => 'email']]],
                ]) + ['Word' => ['type' => 'string']],
                [
                    '{}' => true,
                    '{"pink":"a@b.co"}' => true,
                    '{"pink":"nope"}' => false,
                    '{"vole":"123e4567-e89b-12d3-a456-426614174000"}' => true,
                    '{"vole":"nope"}' => false,
                    '{"dove":"10.0.0.1"}' => true,
                    '{"dove":"nope"}' => false,
                    '{"wren":"a@b.co"}' => true,
                    '{"wren":"nope"}' => false,
                ],
            ],
            // SY-R3: an inline object branch of an `anyOf` is an object, not an array.
            'inline object branch of an anyOf' => [
                '3.1.0',
                $probe([
                    'lemur' => ['anyOf' => [['type' => 'object', 'properties' => ['badger' => ['type' => 'string']]], ['type' => 'null']]],
                    'llama' => ['anyOf' => [['type' => 'string', 'format' => 'date'], ['type' => 'object', 'properties' => ['lynx' => ['type' => 'integer']]]]],
                ]),
                [
                    '{}' => true,
                    '{"lemur":{}}' => true,
                    '{"lemur":{"badger":"x"}}' => true,
                    '{"lemur":null}' => true,
                    '{"lemur":{"badger":5}}' => false,
                    '{"lemur":7}' => false,
                    '{"llama":{"lynx":12}}' => true,
                    '{"llama":"2024-01-02"}' => true,
                    '{"llama":{"lynx":"x"}}' => false,
                    '{"llama":"zz"}' => false,
                ],
                // README.support-matrix "a scalar for a property typed as a generated class": built into
                // an empty object by older serializer releases.
                ['symfony' => ['{"lemur":7}' => null, '{"llama":"zz"}' => null]],
            ],
            // SY-R15: an optional property typed as a union with a DTO class refuses null.
            'union with a DTO class refuses null' => [
                '3.1.0',
                $probe([
                    'wombat' => ['anyOf' => [['type' => 'string'], ['type' => 'object', 'properties' => ['ferret' => ['type' => 'boolean']]]]],
                    'yak' => ['oneOf' => [['type' => 'array'], ['type' => 'object', 'properties' => ['llama' => ['type' => 'number']]]]],
                    'plum' => ['anyOf' => [['type' => 'string'], $ref('Leaf')]],
                ]) + ['Leaf' => ['type' => 'object', 'properties' => ['ferret' => ['type' => 'boolean']]]],
                [
                    '{}' => true,
                    '{"wombat":"x"}' => true,
                    '{"wombat":{"ferret":true}}' => true,
                    '{"wombat":null}' => false,
                    '{"yak":[1]}' => true,
                    '{"yak":{"llama":1.5}}' => true,
                    '{"yak":null}' => false,
                    '{"plum":"x"}' => true,
                    '{"plum":{"ferret":false}}' => true,
                    '{"plum":null}' => false,
                ],
            ],
            // SY-R17: a vacuous `{}` member of an `anyOf` admits null; under `oneOf` null matches twice.
            'vacuous anyOf member beside null' => [
                '3.1.0',
                $probe([
                    'toucan' => ['type' => 'object', 'properties' => ['bison' => ['anyOf' => [[], ['type' => 'null']]]], 'required' => ['bison']],
                    'heron' => ['type' => 'object', 'properties' => ['bison' => ['oneOf' => [[], ['type' => 'null']]]], 'required' => ['bison']],
                ]),
                [
                    '{}' => true,
                    '{"toucan":{"bison":null}}' => true,
                    '{"toucan":{"bison":5}}' => true,
                    '{"toucan":{}}' => false,
                    '{"heron":{"bison":null}}' => false,
                    '{"heron":{"bison":5}}' => true,
                ],
            ],
            // LV-A: a nullable inline discriminated union is hydrated.
            'nullable inline discriminated union' => [
                '3.1.0',
                $probe([
                    'pet' => ['anyOf' => [$petUnion, ['type' => 'null']]],
                    'den' => ['type' => 'object', 'properties' => ['pet' => ['anyOf' => [$petUnion, ['type' => 'null']]]]],
                ]) + ['Cat' => $cat, 'Dog' => $dog],
                [
                    '{}' => true,
                    '{"pet":{"kind":"cat"}}' => true,
                    '{"pet":{"kind":"dog"}}' => true,
                    '{"pet":null}' => true,
                    '{"pet":{"kind":"cow"}}' => false,
                    '{"pet":7}' => false,
                    '{"den":{"pet":{"kind":"cat"}}}' => true,
                    '{"den":{"pet":{"kind":"dog"}}}' => true,
                    '{"den":{"pet":null}}' => true,
                    '{"den":{"pet":{"kind":"cow"}}}' => false,
                ],
            ],
            // LV-A: the implicit mapping — each member by its schema name.
            'nullable inline discriminated union, implicit mapping' => [
                '3.1.0',
                $probe(['cub' => ['anyOf' => [
                    ['oneOf' => $petUnion['oneOf'], 'discriminator' => ['propertyName' => 'kind']],
                    ['type' => 'null'],
                ]]]) + ['Cat' => ['type' => 'object', 'properties' => ['kind' => $kindOf('Cat')]], 'Dog' => ['type' => 'object', 'properties' => ['kind' => $kindOf('Dog')]]],
                // laravel-data no longer builds the first member here: the union reaches it as one of
                // classes with no mapping to dispatch on, so the member the value matches is built.
                ['{}' => true, '{"cub":{"kind":"Cat"}}' => true, '{"cub":{"kind":"Dog"}}' => true, '{"cub":null}' => true, '{"cub":{"kind":"cow"}}' => false],
            ],
            // LV-A: an `anyOf` inner union.
            'nullable inline discriminated anyOf' => [
                '3.1.0',
                $probe(['kit' => ['oneOf' => [
                    ['anyOf' => $petUnion['oneOf'], 'discriminator' => $petUnion['discriminator']],
                    ['type' => 'null'],
                ]]]) + ['Cat' => $cat, 'Dog' => $dog],
                ['{}' => true, '{"kit":{"kind":"cat"}}' => true, '{"kit":{"kind":"dog"}}' => true, '{"kit":null}' => true, '{"kit":{"kind":"cow"}}' => false],
            ],
            // LV-C, LD-F1, LD-H, Y6: a date or an enum beside an object member of a union.
            'date or enum beside an object member' => [
                '3.1.0',
                $probe([
                    'day' => ['anyOf' => [['type' => 'string', 'format' => 'date'], ['type' => 'object', 'properties' => ['hour' => ['type' => 'integer']]]]],
                    'slot' => ['oneOf' => [['type' => 'integer', 'enum' => [7]], ['type' => 'string', 'format' => 'date']]],
                    'owl' => ['anyOf' => [['type' => 'string', 'format' => 'date-time'], ['type' => 'object', 'properties' => ['a' => ['type' => 'boolean']]]]],
                    'cow' => ['oneOf' => [['type' => 'integer', 'enum' => [-24]], ['type' => 'object', 'properties' => ['ant' => ['type' => 'integer']]]]],
                    'fox' => ['anyOf' => [['type' => 'integer', 'enum' => [-4]], ['type' => 'object', 'properties' => ['ant' => ['type' => 'string']]]]],
                ]),
                [
                    '{}' => true,
                    '{"day":"2024-01-02"}' => true,
                    '{"day":{"hour":3}}' => true,
                    '{"day":{"hour":"x"}}' => false,
                    '{"day":"zz"}' => false,
                    '{"slot":"2024-01-02"}' => true,
                    '{"slot":7}' => true,
                    '{"slot":8}' => false,
                    '{"owl":"2024-01-02T10:00:00Z"}' => true,
                    '{"owl":{"a":true}}' => true,
                    '{"owl":{"a":5}}' => false,
                    '{"cow":-24}' => true,
                    '{"cow":{"ant":5}}' => true,
                    '{"cow":{"ant":"x"}}' => false,
                    '{"cow":3}' => false,
                    '{"fox":-4}' => true,
                    '{"fox":{"ant":"x"}}' => true,
                    '{"fox":{"ant":5}}' => false,
                ],
                // README.support-matrix "a scalar for a property typed as a generated class".
                ['symfony' => ['{"day":"zz"}' => null, '{"cow":3}' => null]],
            ],
            // LD-F1: an enum beside a date.
            'enum beside a date' => [
                '3.1.0',
                $probe(['fox' => ['oneOf' => [['type' => 'integer', 'enum' => [-18]], ['type' => 'string', 'format' => 'date']]]]),
                ['{"fox":"2022-11-02"}' => true, '{"fox":-18}' => true, '{"fox":-17}' => false, '{"fox":"zz"}' => false],
            ],
            // LD-F2: a date under `oneOf` → `allOf`.
            'date under oneOf allOf' => [
                '3.1.0',
                $probe(['ant' => ['oneOf' => [['allOf' => [['type' => 'string', 'format' => 'date']]], ['type' => 'integer']]]]),
                ['{"ant":"2012-03-26"}' => true, '{"ant":4}' => true, '{"ant":"2012-13-26"}' => false, '{"ant":"x"}' => false],
                // Symfony: the date is read as `!Y-m-d`, and PHP rolls month 13 over (README.support-matrix, the impossible calendar date row).
                ['symfony' => ['{"ant":"2012-13-26"}' => true]],
            ],
            // LV-E, LV-F2: a discriminated member's own properties are checked.
            'discriminated member properties' => [
                '3.1.0',
                $probe(['pet' => $petUnion]) + [
                    'Cat' => [
                        'type' => 'object',
                        'properties' => [
                            'kind' => $kindOf('cat'),
                            'paw' => ['type' => 'integer', 'enum' => [-8]],
                            'fur' => $ref('Tone'),
                            'tags' => ['type' => 'array', 'items' => ['type' => 'integer', 'enum' => [4]]],
                            'toy' => $ref('Ball'),
                            'nums' => $ref('Nums'),
                            'bag' => ['type' => 'object'],
                        ],
                        'required' => ['kind'],
                    ],
                    'Tone' => ['type' => 'integer', 'enum' => [1, 2]],
                    'Ball' => ['type' => 'object', 'properties' => ['size' => ['type' => 'integer']]],
                    'Nums' => ['type' => 'array', 'items' => ['type' => 'integer']],
                    'Dog' => $dog,
                ],
                [
                    '{}' => true,
                    '{"pet":{"kind":"cat","paw":-8,"fur":1,"tags":[4],"toy":{"size":2},"nums":[1],"bag":{"a":1}}}' => true,
                    '{"pet":{"kind":"cat","paw":-7}}' => false,
                    '{"pet":{"kind":"cat","fur":"zz"}}' => false,
                    '{"pet":{"kind":"cat","fur":3}}' => false,
                    '{"pet":{"kind":"cat","tags":[5]}}' => false,
                    '{"pet":{"kind":"cat","toy":7}}' => false,
                    '{"pet":{"kind":"cat","toy":{"size":"x"}}}' => false,
                    '{"pet":{"kind":"cat","nums":"x"}}' => false,
                    '{"pet":{"kind":"cat","nums":[2.5]}}' => false,
                    '{"pet":{"kind":"cat","bag":[2]}}' => false,
                    '{"pet":{"kind":"dog"}}' => true,
                ],
                [
                    // README.support-matrix "a scalar for a property typed as a generated class" and "a
                    // JSON array for a `type: object` property".
                    'symfony' => ['{"pet":{"kind":"cat","toy":7}}' => null, '{"pet":{"kind":"cat","bag":[2]}}' => true],
                    // README.support-matrix "a JSON array for a `type: object` property".
                    'yii3' => ['{"pet":{"kind":"cat","bag":[2]}}' => true],
                ],
            ],
            // LV-E: a required `$ref` object member sent as null is refused.
            'discriminated member with a required object' => [
                '3.1.0',
                $probe(['pet' => $petUnion]) + [
                    'Cat' => [
                        'type' => 'object',
                        'properties' => ['kind' => $kindOf('cat'), 'toy' => $ref('Ball')],
                        'required' => ['kind', 'toy'],
                    ],
                    'Ball' => ['type' => 'object', 'properties' => ['size' => ['type' => 'integer']]],
                    'Dog' => $dog,
                ],
                [
                    '{"pet":{"kind":"cat","toy":{}}}' => true,
                    '{"pet":{"kind":"cat","toy":null}}' => false,
                    '{"pet":{"kind":"cat"}}' => false,
                ],
            ],
            // LV-F1 / LD-A: a free-form object branch refuses a list and writes an object back.
            'free-form object branch beside a string' => [
                '3.0.3',
                $probe(['bag' => ['anyOf' => [['type' => 'object'], ['type' => 'string']]]]),
                ['{}' => true, '{"bag":{"a":1}}' => true, '{"bag":"x"}' => true, '{"bag":[2]}' => false, '{"bag":[]}' => false],
                [
                    // README.support-matrix "a JSON array for a `type: object` property" and "an EMPTY JSON
                    // array `[]` for an object".
                    'symfony' => ['{"bag":[2]}' => true, '{"bag":[]}' => true],
                    'yii3' => ['{"bag":[2]}' => true, '{"bag":[]}' => true],
                    // README.support-matrix, the EMPTY JSON container row: laravel and laravel-data take `[]` for
                    // `type: object` as the empty object a PHP client sends (`json_encode([])`); runtime judges it as sent.
                    'laravel' => ['{"bag":[]}' => true],
                    'laravel-data' => ['{"bag":[]}' => true],
                ],
            ],
            // LD-B: an array member beside an inline object does not cascade the object's rules.
            'array member beside an inline object' => [
                '3.0.3',
                $probe([
                    'fox' => ['anyOf' => [['type' => 'object', 'properties' => ['ear' => ['type' => 'integer']], 'required' => ['ear']], ['type' => 'array']]],
                    'cat' => ['oneOf' => [['type' => 'object', 'properties' => ['paw' => ['type' => 'boolean']], 'required' => ['paw']], ['type' => 'number'], ['type' => 'array']]],
                ]),
                [
                    '{}' => true,
                    '{"fox":[1]}' => true,
                    '{"fox":[]}' => null,
                    '{"fox":{"ear":2}}' => true,
                    '{"fox":{"ear":"x"}}' => false,
                    '{"cat":1.5}' => true,
                    '{"cat":[true]}' => true,
                    '{"cat":{"paw":true}}' => true,
                    '{"cat":"s"}' => false,
                ],
                // README.support-matrix "a scalar for a property typed as a generated class": a class
                // that requires a property is tried first and refuses the other members on 7.4.10.
                ['symfony' => ['{"fox":[1]}' => null, '{"cat":1.5}' => null, '{"cat":[true]}' => null]],
            ],
            // Y1: a single-member scalar union keeps its type.
            'single-member scalar union' => [
                '3.1.0',
                $probe(['fox' => ['anyOf' => [['type' => 'string']]], 'owl' => ['oneOf' => [['type' => 'boolean']]]]),
                [
                    '{}' => true,
                    '{"fox":"a"}' => true,
                    '{"fox":[2]}' => false,
                    '{"fox":7}' => false,
                    '{"owl":true}' => true,
                    '{"owl":{"a":1}}' => false,
                    '{"owl":[2]}' => false,
                ],
            ],
            // Y3: an array member beside an object member.
            'array beside an object member' => [
                '3.1.0',
                $probe(['fox' => ['oneOf' => [['type' => 'array'], ['type' => 'object', 'properties' => ['ant' => ['type' => 'number']]]]]]),
                ['{}' => true, '{"fox":[1]}' => true, '{"fox":{"ant":1}}' => true, '{"fox":7}' => false, '{"fox":2.5}' => false, '{"fox":"s"}' => false],
                // README.support-matrix "a scalar for a property typed as a generated class".
                ['symfony' => ['{"fox":7}' => null, '{"fox":2.5}' => null, '{"fox":"s"}' => null]],
            ],
            // Y4: a union's object member is validated.
            'union object member is validated' => [
                '3.1.0',
                $probe([
                    'elk' => ['oneOf' => [['type' => 'object', 'properties' => ['cat' => ['type' => 'string', 'maxLength' => 1], 'dog' => ['type' => 'integer']], 'required' => ['dog']], ['type' => 'string', 'enum' => ['blue']]]],
                    'yak' => ['anyOf' => [['type' => 'string', 'format' => 'date'], ['type' => 'object', 'properties' => ['tern' => ['type' => 'integer']], 'required' => ['tern']]]],
                ]),
                [
                    '{}' => true,
                    '{"elk":{"cat":"g","dog":1}}' => true,
                    '{"elk":"blue"}' => true,
                    '{"elk":{"cat":"ga","dog":1}}' => false,
                    '{"elk":{"cat":"g"}}' => false,
                    '{"yak":{"tern":3}}' => true,
                    '{"yak":"2024-01-02"}' => true,
                    '{"yak":{"tern":true}}' => false,
                    '{"yak":{}}' => false,
                ],
                [
                    // README.support-matrix "a scalar for a property typed as a generated class".
                    'symfony' => ['{"elk":"blue"}' => null],
                ],
            ],
            // Y7: a list of lists and a map of lists refuse a scalar.
            'nested generic array types' => [
                '3.1.0',
                $probe([
                    'fox' => ['type' => 'array', 'items' => ['type' => 'array', 'items' => ['type' => 'number']]],
                    'owl' => ['type' => 'object', 'additionalProperties' => ['type' => 'array', 'items' => ['type' => 'number']]],
                ]),
                [
                    '{}' => true,
                    '{"fox":[[1.5]]}' => true,
                    '{"fox":true}' => false,
                    '{"fox":"s"}' => false,
                    '{"owl":{"a":[1]}}' => true,
                    '{"owl":"zzq"}' => false,
                ],
            ],
            // Y8: a list of DTOs refuses a JSON object.
            'list of DTOs fed an object' => [
                '3.1.0',
                $probe(['yak' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['ant' => ['type' => 'string']]]]]),
                ['{}' => true, '{"yak":[{"ant":"x"}]}' => true, '{"yak":{"zz":1}}' => false, '{"yak":{"zz":{"ant":"x"}}}' => false],
            ],
            // A `required` beside a `$ref` naming what a CLOSED class does not declare can never be met.
            'required name a closed referenced class does not declare' => [
                '3.1.0',
                ['Shape' => ['type' => 'object', 'properties' => ['tail' => ['type' => 'string']], 'additionalProperties' => false]]
                + ['Probe' => ['type' => 'object', 'properties' => [
                    'owl' => ['allOf' => [$ref('Shape')], 'required' => ['paw']],
                ]]],
                [
                    '{}' => true,
                    '{"owl":{"tail":"x"}}' => false,
                    '{"owl":{"tail":"x","paw":1}}' => false,
                ],
            ],
            // Y12: a `$ref` to an object without properties refuses null.
            'ref to a property-less object refuses null' => [
                '3.1.0',
                [
                    'Plain' => ['type' => 'object', 'properties' => []],
                    'Closed' => ['type' => 'object', 'additionalProperties' => false],
                ] + $probe(['emu' => $ref('Plain'), 'yak' => ['anyOf' => [$ref('Closed')]]]),
                ['{}' => true, '{"emu":{}}' => true, '{"yak":{}}' => true, '{"emu":null}' => false, '{"yak":null}' => false],
            ],
            // Y21: an object is not cast to true beside a boolean member.
            'boolean beside a class member' => [
                '3.1.0',
                [
                    'Olive' => ['type' => 'object', 'properties' => ['lynx' => ['type' => 'string'], 'egret' => ['type' => 'integer', 'maximum' => 3]]],
                ] + $probe(['owl' => ['anyOf' => [['type' => 'boolean'], $ref('Olive')]]]),
                [
                    '{}' => true,
                    '{"owl":true}' => true,
                    '{"owl":{"egret":2}}' => true,
                    '{"owl":{"egret":5}}' => false,
                    '{"owl":{"lynx":5}}' => false,
                    '{"owl":{"lynx":null}}' => false,
                ],
            ],
            // A typeless `const` / non-class `enum` is typed by its value: the declared type must not
            // refuse what the keyword admits, nor admit what it refuses.
            'typeless const and value enum typed by their values' => [
                '3.1.0',
                $probe([
                    'kind' => ['const' => 'tile'],
                    'size' => ['const' => 4],
                    'glazed' => ['const' => true],
                    'ratio' => ['const' => 0.5],
                    'finish' => ['enum' => [0.5, 1]],
                ]),
                [
                    '{}' => true,
                    '{"kind":"tile","size":4,"glazed":true,"ratio":0.5,"finish":1}' => true,
                    '{"finish":0.5}' => true,
                    '{"size":4.0}' => true,
                    '{"kind":"slab"}' => false,
                    '{"kind":4}' => false,
                    '{"size":5}' => false,
                    '{"size":"4"}' => false,
                    '{"glazed":false}' => false,
                    '{"glazed":"true"}' => false,
                    '{"glazed":1}' => false,
                    '{"ratio":0.25}' => false,
                    '{"ratio":"0.5"}' => false,
                    '{"finish":"1"}' => false,
                    '{"finish":2}' => false,
                    '{"kind":null}' => false,
                ],
            ],
        ];
    }

    /**
     * @return iterable<string, array{0: string, 1: array<string, mixed>, 2: array<string, array<string, mixed>>, 3: array<string, bool>, 4?: bool, 5?: array<string, array<string, bool|null>>, 6?: list<GenerationMode>}>
     */
    public static function discriminatedUnionShapeProvider(): iterable
    {
        $variant = static fn(string $tag, string $field): array => [
            'type' => 'object',
            'required' => ['kind', $field],
            'properties' => ['kind' => ['type' => 'string', 'enum' => [$tag]], $field => ['type' => 'integer']],
        ];
        $enumTagged = ['Circle' => $variant('circle', 'r'), 'Oval' => $variant('oval', 'w')];
        $mapped = [
            'propertyName' => 'kind',
            'mapping' => ['circle' => '#/components/schemas/Circle', 'oval' => '#/components/schemas/Oval'],
        ];
        $branches = [['$ref' => '#/components/schemas/Circle'], ['$ref' => '#/components/schemas/Oval']];
        $payloads = [
            '{"f":{"kind":"circle","r":1}}' => true,
            '{"f":{"kind":"oval","w":2}}' => true,
            '{"f":{"kind":"circle"}}' => false,
            '{"f":{"kind":"oval","r":1}}' => false,
            '{"f":{"kind":"zz","r":1}}' => false,
            '{"f":{"kind":{"zz":1}}}' => false,
            '{"f":{"kind":5,"r":1}}' => false,
            '{"f":{}}' => false,
            '{"f":"zzq"}' => false,
            '{"f":null}' => false,
        ];

        foreach (['oneOf', 'anyOf'] as $keyword) {
            foreach (['3.0.3', '3.1.0'] as $version) {
                yield sprintf('inline %s, enum tags, mapped, %s', $keyword, $version) => [
                    $version,
                    [$keyword => $branches, 'discriminator' => $mapped],
                    $enumTagged,
                    $payloads,
                ];
            }
            yield sprintf('component %s, enum tags, mapped', $keyword) => [
                '3.1.0',
                ['$ref' => '#/components/schemas/Shape'],
                $enumTagged + ['Shape' => [$keyword => $branches, 'discriminator' => $mapped]],
                $payloads,
            ];
        }
        foreach (['3.0.3', '3.1.0'] as $version) {
            yield 'optional component oneOf, enum tags, implicit mapping, ' . $version => [
                $version,
                ['$ref' => '#/components/schemas/Shape'],
                [
                    'Circle' => $variant('Circle', 'r'),
                    'Oval' => $variant('Oval', 'w'),
                    'Shape' => ['oneOf' => $branches, 'discriminator' => ['propertyName' => 'kind']],
                ],
                ['{}' => true, '{"f":{"kind":"Oval","w":2}}' => true, '{"f":null}' => false, '{"f":{"kind":"Oval"}}' => false],
                false,
            ];
            yield 'optional component oneOf, enum tags, mapped, ' . $version => [
                $version,
                ['$ref' => '#/components/schemas/Shape'],
                $enumTagged + ['Shape' => ['oneOf' => $branches, 'discriminator' => $mapped]],
                ['{}' => true, '{"f":{"kind":"oval","w":2}}' => true, '{"f":null}' => false, '{"f":"zzq"}' => false],
                false,
            ];
        }
        yield 'optional component oneOf of an integer and an object, no discriminator' => [
            '3.1.0',
            ['$ref' => '#/components/schemas/Mark'],
            ['Mark' => ['oneOf' => [['type' => 'integer'], ['type' => 'object', 'required' => ['x'], 'properties' => ['x' => ['type' => 'integer']]]]]],
            ['{}' => true, '{"f":{"x":1}}' => true, '{"f":null}' => false],
            false,
        ];
        yield 'optional nullable component oneOf, enum tags, mapped' => [
            '3.1.0',
            ['anyOf' => [['$ref' => '#/components/schemas/Shape'], ['type' => 'null']]],
            $enumTagged + ['Shape' => ['oneOf' => $branches, 'discriminator' => $mapped]],
            ['{}' => true, '{"f":null}' => true, '{"f":{"kind":"oval","w":2}}' => true, '{"f":{"kind":"oval"}}' => false],
            false,
        ];

        $plain = static fn(string $field): array => [
            'type' => 'object',
            'required' => ['kind', $field],
            'properties' => ['kind' => ['type' => 'string'], $field => ['type' => 'integer']],
        ];
        // Deeper inline positions: an inline object's property and list items.
        yield 'inline oneOf inside an inline object, enum tags, mapped' => [
            '3.1.0',
            ['type' => 'object', 'required' => ['g'], 'properties' => ['g' => ['oneOf' => $branches, 'discriminator' => $mapped]]],
            $enumTagged,
            [
                '{"f":{"g":{"kind":"circle","r":1}}}' => true,
                '{"f":{"g":{"kind":"oval","w":2}}}' => true,
                '{"f":{"g":{"kind":"zzq","r":1}}}' => false,
                '{"f":{"g":{"kind":"circle"}}}' => false,
                '{"f":{"g":{"kind":{"zz":1}}}}' => false,
                '{"f":{"g":{}}}' => false,
            ],
        ];
        yield 'list of an inline anyOf, enum tags, mapped' => [
            '3.1.0',
            ['type' => 'array', 'items' => ['anyOf' => $branches, 'discriminator' => $mapped]],
            $enumTagged,
            [
                '{"f":[{"kind":"circle","r":1},{"kind":"oval","w":2}]}' => true,
                '{"f":[]}' => true,
                '{"f":[{"kind":"zzq","r":1}]}' => false,
                '{"f":[{"kind":"oval"}]}' => false,
                '{"f":[{"kind":{"zz":1}}]}' => false,
                '{"f":[null]}' => false,
            ],
        ];

        $plainTagged = ['Circle' => $plain('r'), 'Oval' => $plain('w')];
        foreach (['oneOf', 'anyOf'] as $keyword) {
            yield sprintf('inline %s, plain string tags, mapped', $keyword) => [
                '3.1.0',
                [$keyword => $branches, 'discriminator' => $mapped],
                $plainTagged,
                $payloads,
            ];
        }
        // LV-R3-7: members that require nothing but the tag OVERLAP — each takes the other's payload.
        $loose = static fn(string $field, string $type): array => [
            'type' => 'object',
            'required' => ['kind'],
            'properties' => ['kind' => ['type' => 'string'], $field => ['type' => $type]],
        ];
        yield 'inline oneOf, overlapping members, implicit mapping' => [
            '3.0.3',
            ['oneOf' => [['$ref' => '#/components/schemas/Cat'], ['$ref' => '#/components/schemas/Dog']], 'discriminator' => ['propertyName' => 'kind']],
            ['Cat' => $loose('claws', 'integer'), 'Dog' => $loose('bark', 'string')],
            [
                '{"f":{"kind":"Cat","claws":3}}' => true,
                '{"f":{"kind":"Dog","bark":"woof"}}' => true,
                // The tag names Dog, whose `bark` fails; the bare `oneOf` matches Cat alone, which
                // leaves `bark` alone. Refused where the discriminator dispatches (laravel and, since
                // 2.15.153, laravel-data), accepted where the branches are counted (runtime).
                '{"f":{"kind":"Dog","bark":5}}' => null,
                '{"f":{"kind":"Cat","claws":"x"}}' => null,
            ],
            true,
            ['laravel' => ['{"f":{"kind":"Dog","bark":5}}' => false], 'laravel-data' => ['{"f":{"kind":"Dog","bark":5}}' => false]],
        ];
        yield 'component oneOf, plain string tags, implicit mapping' => [
            '3.1.0',
            ['$ref' => '#/components/schemas/Shape'],
            [
                'Circle' => $plain('r'),
                'Square' => $plain('s'),
                'Shape' => [
                    'oneOf' => [['$ref' => '#/components/schemas/Circle'], ['$ref' => '#/components/schemas/Square']],
                    'discriminator' => ['propertyName' => 'kind'],
                ],
            ],
            [
                '{"f":{"kind":"Circle","r":1}}' => true,
                '{"f":{"kind":"Square","s":2}}' => true,
                '{"f":{"kind":"Square","r":1}}' => false,
                '{"f":{"kind":"Cow","r":1}}' => false,
                '{"f":{"kind":{"zz":1}}}' => false,
                '{"f":{"kind":["Circle"],"r":1}}' => false,
                '{"f":{}}' => false,
                '{"f":null}' => false,
            ],
        ];

        // The same union on a property of an inline object that is itself a union branch: hoisted as it
        // is on a plain inline object, so symfony and yii3 dispatch by the tag there too. laravel-data
        // built the FIRST member there until 2.15.153, and a valid second member was a `CannotCastEnum`
        // 500; it dispatches by the tag in every position now.
        $tagged = static fn(string $kind, array $more = []): array => [
            'type' => 'object',
            'required' => ['kind'],
            'properties' => ['kind' => ['type' => 'string', 'enum' => [$kind]], ...$more],
        ];
        $heron = ['oneOf' => [['$ref' => '#/components/schemas/Amber'], ['$ref' => '#/components/schemas/Indigo']], 'discriminator' => ['propertyName' => 'kind']];
        foreach (['anyOf', 'oneOf', 'allOf'] as $keyword) {
            $holder = ['type' => 'object', 'required' => ['heron'], 'properties' => ['heron' => $heron]];
            yield sprintf('inline discriminator on a property of an inline %s branch', $keyword) => [
                '3.0.3',
                [$keyword => $keyword === 'allOf' ? [$holder] : [$holder, ['type' => 'string']]],
                ['Amber' => $tagged('Amber'), 'Indigo' => $tagged('Indigo', ['raven' => ['type' => 'integer']])],
                [
                    '{"f":{"heron":{"kind":"Indigo","raven":1}}}' => true,
                    '{"f":{"heron":{"kind":"Amber"}}}' => true,
                    '{"f":{"heron":{"raven":1}}}' => false,
                    '{"f":{"heron":{"kind":"Indigo","raven":"x"}}}' => false,
                    '{"f":{"heron":{"kind":"Cow"}}}' => false,
                    '{"f":{}}' => false,
                    '{"f":5}' => false,
                ],
            ];
        }
        // The control: the same union under a plain inline object property.
        yield 'inline discriminator on a property of an inline object' => [
            '3.0.3',
            ['type' => 'object', 'required' => ['heron'], 'properties' => ['heron' => $heron]],
            ['Amber' => $tagged('Amber'), 'Indigo' => $tagged('Indigo', ['raven' => ['type' => 'integer']])],
            [
                '{"f":{"heron":{"kind":"Indigo","raven":1}}}' => true,
                '{"f":{"heron":{"kind":"Amber"}}}' => true,
                '{"f":{"heron":{"raven":1}}}' => false,
                '{"f":{"heron":{"kind":"Cow"}}}' => false,
            ],
        ];
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: array<string, bool>, 2?: array<string, array<string, bool|null>>}>
     */
    public static function temporalAndEnumShapeProvider(): array
    {
        $date = ['type' => 'string', 'format' => 'date'];
        $dateTime = ['type' => 'string', 'format' => 'date-time'];
        $datePayloads = [
            '{"f":"2018-06-18"}' => true,
            '{"f":"not a date"}' => false,
            '{"f":5}' => false,
            '{"f":{"zz":1}}' => false,
        ];
        $dateTimePayloads = [
            '{"f":"2018-06-18T10:20:30Z"}' => true,
            '{"f":"not a timestamp"}' => false,
            '{"f":{"zz":1}}' => false,
        ];

        return [
            'an object or a list sent to a string enum' => [
                ['type' => 'string', 'enum' => ['amber', 'red']],
                [
                    '{"f":"amber"}' => true,
                    '{"f":"blue"}' => false,
                    '{"f":{"zz":1}}' => false,
                    '{"f":[1,2]}' => false,
                    '{"f":[]}' => false,
                    '{"f":5}' => false,
                ],
            ],
            'an object or a list sent to an integer enum' => [
                ['type' => 'integer', 'enum' => [1, 2]],
                [
                    '{"f":1}' => true,
                    '{"f":3}' => false,
                    '{"f":{"zz":1}}' => false,
                    '{"f":[1,2]}' => false,
                ],
            ],
            'an object sent to a nullable enum' => [
                ['type' => ['string', 'null'], 'enum' => ['amber', 'red', null]],
                [
                    '{"f":"red"}' => true,
                    '{"f":null}' => true,
                    '{"f":"blue"}' => false,
                    '{"f":{"zz":1}}' => false,
                    '{"f":["red"]}' => false,
                ],
            ],
            'an object sent to an enum with a default' => [
                ['type' => 'string', 'enum' => ['amber', 'red'], 'default' => 'red'],
                [
                    '{"f":"amber"}' => true,
                    '{"f":{"zz":1}}' => false,
                    '{"f":["amber"]}' => false,
                ],
            ],
            'an object or a list sent to an enum beside a string' => [
                ['anyOf' => [['type' => 'integer', 'enum' => [-16]], ['type' => 'string']]],
                [
                    '{"f":-16}' => true,
                    '{"f":"x"}' => true,
                    '{"f":-15}' => false,
                    '{"f":{"zz":1}}' => false,
                    '{"f":[1]}' => false,
                ],
            ],
            'format date in an allOf' => [['allOf' => [$date]], $datePayloads],
            'format date in an anyOf' => [['anyOf' => [$date]], $datePayloads],
            'format date in a oneOf' => [['oneOf' => [$date]], $datePayloads],
            'format date-time in an allOf' => [['allOf' => [$dateTime]], $dateTimePayloads],
            'format date-time in an anyOf' => [['anyOf' => [$dateTime]], $dateTimePayloads],
            'an integer or a date-time' => [
                ['oneOf' => [['type' => 'integer'], $dateTime]],
                [
                    '{"f":-27}' => true,
                    '{"f":"2018-06-18T10:20:30Z"}' => true,
                    '{"f":"not a timestamp"}' => false,
                    '{"f":true}' => false,
                    '{"f":{"zz":1}}' => false,
                ],
            ],
            'a boolean or a date-time' => [
                ['anyOf' => [['type' => 'boolean'], $dateTime]],
                [
                    '{"f":true}' => true,
                    '{"f":false}' => true,
                    '{"f":"2018-06-18T10:20:30Z"}' => true,
                    '{"f":"not a timestamp"}' => false,
                    '{"f":5}' => false,
                ],
            ],
            'a boolean or a date' => [
                ['anyOf' => [['type' => 'boolean'], $date]],
                [
                    '{"f":true}' => true,
                    '{"f":"2018-06-18"}' => true,
                    '{"f":"not a date"}' => false,
                    '{"f":5}' => false,
                ],
            ],
            'a list or a date' => [
                ['oneOf' => [['type' => 'array'], $date]],
                [
                    '{"f":[]}' => true,
                    '{"f":[1,"a"]}' => true,
                    '{"f":"2018-06-18"}' => true,
                    '{"f":"not a date"}' => false,
                    '{"f":5}' => false,
                ],
            ],
            'an integer, a list or a date' => [
                ['oneOf' => [['type' => 'integer', 'maximum' => -18], ['type' => 'array'], $date]],
                [
                    '{"f":-20}' => true,
                    '{"f":[]}' => true,
                    '{"f":"2018-06-18"}' => true,
                    // Beside an `array` member `#[ToString]` cannot stop `#[ToDateTime]` reading the int as a
                    // timestamp (README.support-matrix "an integer for a `oneOf` of `format: date`, `integer`
                    // and …"), but yii3 checks the integer member's `maximum` on the raw value first.
                    '{"f":-5}' => false,
                    '{"f":"not a date"}' => false,
                ],
            ],
            'a date-time or null, the 3.1 spelling' => [
                ['anyOf' => [$dateTime, ['type' => 'null']]],
                [
                    '{"f":"2018-06-18T10:20:30Z"}' => true,
                    '{"f":null}' => true,
                    '{"f":"not a timestamp"}' => false,
                    '{"f":5}' => false,
                ],
            ],
            'a date-time or null as a oneOf' => [
                ['oneOf' => [$dateTime, ['type' => 'null']]],
                [
                    '{"f":"2018-06-18T10:20:30Z"}' => true,
                    '{"f":null}' => true,
                    '{"f":"not a timestamp"}' => false,
                ],
            ],
            'a date or null, the 3.1 spelling' => [
                ['anyOf' => [$date, ['type' => 'null']]],
                [
                    '{"f":"2018-06-18"}' => true,
                    '{"f":null}' => true,
                    '{"f":"not a date"}' => false,
                ],
            ],
            'a date-time or null, the type array spelling' => [
                ['type' => ['string', 'null'], 'format' => 'date-time'],
                [
                    '{"f":"2018-06-18T10:20:30Z"}' => true,
                    '{"f":null}' => true,
                    '{"f":"not a timestamp"}' => false,
                ],
            ],
        ];
    }

    /**
     * @return array<string, array{0: string, 1: array<string, mixed>, 2: array<string, bool>, 3?: array<string, array<string, bool|null>>}>
     */
    public static function unionMemberKeywordProvider(): array
    {
        // "a scalar for a property typed as a generated class": symfony/serializer 7.4.10 builds an empty
        // object from a scalar when the class requires nothing; newer releases refuse it.
        $symfonyMayBuildAnEmptyObject = static fn(string ...$jsons): array => ['symfony' => array_fill_keys($jsons, null)];
        // "a JSON array for a `type: object` property": the serializer and the hydrator build the object
        // before any validator sees the raw body.
        $arrayAsObject = static fn(string $json): array => ['symfony' => [$json => true], 'yii3' => [$json => true]];

        return [
            'oneOf of an integer enum and an open object' => [
                '3.1.0',
                ['oneOf' => [['type' => 'integer', 'enum' => [-6]], ['type' => 'object']]],
                ['{"f":-6}' => true, '{"f":{}}' => true, '{"f":{"a":1}}' => true, '{"f":-5}' => false, '{"f":"x"}' => false],
                $symfonyMayBuildAnEmptyObject('{"f":-5}', '{"f":"x"}'),
            ],
            'anyOf of an integer enum and an open object' => [
                '3.1.0',
                ['anyOf' => [['type' => 'integer', 'enum' => [-6, 4]], ['type' => 'object']]],
                ['{"f":-6}' => true, '{"f":4}' => true, '{"f":{"a":1}}' => true, '{"f":-5}' => false],
                $symfonyMayBuildAnEmptyObject('{"f":-5}'),
            ],
            'oneOf of a number map and a short string list' => [
                '3.1.0',
                ['oneOf' => [
                    ['type' => 'object', 'additionalProperties' => ['type' => 'number']],
                    ['type' => 'array', 'items' => ['type' => 'string', 'maxLength' => 3]],
                ]],
                [
                    '{"f":["ab"]}' => true,
                    '{"f":[]}' => true,
                    '{"f":{"a":1.5}}' => true,
                    '{"f":[7]}' => false,
                    '{"f":["abcdef"]}' => false,
                    '{"f":{"a":"x"}}' => false,
                    '{"f":"ab"}' => false,
                ],
            ],
            'anyOf of a number map and a short string list' => [
                '3.1.0',
                ['anyOf' => [
                    ['type' => 'object', 'additionalProperties' => ['type' => 'number']],
                    ['type' => 'array', 'items' => ['type' => 'string', 'maxLength' => 3]],
                ]],
                ['{"f":["ab"]}' => true, '{"f":{"a":1.5}}' => true, '{"f":[7]}' => false, '{"f":["abcdef"]}' => false, '{"f":{"a":"x"}}' => false],
            ],
            'list of oneOf of a number map and a short string list' => [
                '3.1.0',
                ['type' => 'array', 'items' => ['oneOf' => [
                    ['type' => 'object', 'additionalProperties' => ['type' => 'number']],
                    ['type' => 'array', 'items' => ['type' => 'string', 'maxLength' => 3]],
                ]]],
                ['{"f":[["ab"]]}' => true, '{"f":[{"a":1.5}]}' => true, '{"f":[[7]]}' => false, '{"f":[["abcdef"]]}' => false],
            ],
            'anyOf of a lone open object' => [
                '3.1.0',
                ['anyOf' => [['type' => 'object']]],
                ['{"f":{}}' => true, '{"f":{"a":1}}' => true, '{"f":[1,2]}' => false, '{"f":"x"}' => false],
                $arrayAsObject('{"f":[1,2]}') + $symfonyMayBuildAnEmptyObject('{"f":"x"}'),
            ],
            'oneOf of a lone open object' => [
                '3.1.0',
                ['oneOf' => [['type' => 'object']]],
                ['{"f":{"a":1}}' => true, '{"f":[1,2]}' => false],
                $arrayAsObject('{"f":[1,2]}'),
            ],
            'inline oneOf of a string and an object with a required boolean' => [
                '3.1.0',
                ['oneOf' => [
                    ['type' => 'string'],
                    ['type' => 'object', 'properties' => ['g' => ['type' => 'boolean']], 'required' => ['g']],
                ]],
                ['{"f":"hi"}' => true, '{"f":{"g":true}}' => true, '{"f":{}}' => false, '{"f":{"g":"x"}}' => false, '{"f":5}' => false],
                // "a scalar for a property typed as a generated class": under `#[MapRequestPayload]`,
                // symfony/serializer 7.4.10 tries the class member first and, building it from the scalar,
                // collects "the class misses the "g" property" before the string member is tried; newer
                // releases refuse the scalar for the class and take the string.
                ['symfony' => ['{"f":"hi"}' => null]],
            ],
            'anyOf of a number enum and a string' => [
                '3.1.0',
                ['anyOf' => [['type' => 'number', 'enum' => [5]], ['type' => 'string']]],
                ['{"f":5}' => true, '{"f":"x"}' => true, '{"f":6}' => false, '{"f":true}' => false],
            ],
            'oneOf of a string enum and an integer' => [
                '3.1.0',
                ['oneOf' => [['type' => 'string', 'enum' => ['red']], ['type' => 'integer']]],
                ['{"f":"red"}' => true, '{"f":3}' => true, '{"f":"blue"}' => false],
            ],
            'oneOf of a long string and a number' => [
                '3.1.0',
                ['oneOf' => [['type' => 'string', 'minLength' => 3], ['type' => 'number']]],
                ['{"f":5}' => true, '{"f":2.5}' => true, '{"f":"abc"}' => true, '{"f":"ab"}' => false, '{"f":true}' => false],
            ],
            'anyOf of a short string and an integer' => [
                '3.1.0',
                ['anyOf' => [['type' => 'string', 'maxLength' => 2], ['type' => 'integer', 'minimum' => 10]]],
                ['{"f":12345}' => true, '{"f":"ab"}' => true, '{"f":"abc"}' => false, '{"f":5}' => false],
            ],
            'anyOf of a string and null, the 3.1 spelling' => [
                '3.1.0',
                ['anyOf' => [['type' => 'string'], ['type' => 'null']]],
                ['{"f":"x"}' => true, '{"f":null}' => true, '{"f":7}' => false, '{"f":true}' => false],
            ],
            'oneOf of an integer and null, the 3.1 spelling' => [
                '3.1.0',
                ['oneOf' => [['type' => 'integer'], ['type' => 'null']]],
                ['{"f":7}' => true, '{"f":null}' => true, '{"f":"x"}' => false, '{"f":true}' => false],
            ],
            'oneOf of a nullable number and a string, the 3.0 spelling' => [
                '3.0.3',
                ['oneOf' => [['type' => 'number', 'nullable' => true], ['type' => 'string']]],
                ['{"f":null}' => true, '{"f":1.5}' => true, '{"f":"x"}' => true, '{"f":true}' => false],
            ],
            'list of a nullable number or a string, the 3.0 spelling' => [
                '3.0.3',
                ['type' => 'array', 'items' => ['oneOf' => [['type' => 'number', 'nullable' => true], ['type' => 'string']]]],
                ['{"f":[null]}' => true, '{"f":[1.5]}' => true, '{"f":["x"]}' => true, '{"f":[true]}' => false],
            ],
            'oneOf of a nullable integer and a string, the 3.0 spelling' => [
                '3.0.3',
                ['oneOf' => [['type' => 'integer', 'nullable' => true], ['type' => 'string']]],
                ['{"f":null}' => true, '{"f":1}' => true, '{"f":"x"}' => true, '{"f":true}' => false],
            ],
            'map of a nullable number or a string, the 3.0 spelling' => [
                '3.0.3',
                ['type' => 'object', 'additionalProperties' => ['oneOf' => [['type' => 'number', 'nullable' => true], ['type' => 'string']]]],
                ['{"f":{"a":null}}' => true, '{"f":{"a":1}}' => true, '{"f":{"a":true}}' => false],
            ],
            'optional oneOf of a nullable number and a string, the 3.0 spelling' => [
                '3.0.3',
                ['type' => 'object', 'properties' => ['g' => ['oneOf' => [['type' => 'number', 'nullable' => true], ['type' => 'string']]]]],
                ['{"f":{"g":null}}' => true, '{"f":{}}' => true, '{"f":{"g":1}}' => true, '{"f":{"g":true}}' => false],
            ],
            'optional anyOf of a number and a nullable string, the 3.0 spelling' => [
                '3.0.3',
                ['type' => 'object', 'properties' => ['g' => ['anyOf' => [['type' => 'number'], ['type' => 'string', 'nullable' => true]]]]],
                ['{"f":{"g":null}}' => true, '{"f":{"g":"x"}}' => true, '{"f":{"g":true}}' => false],
            ],
            'optional anyOf of a string and null, the 3.1 spelling' => [
                '3.1.0',
                ['type' => 'object', 'properties' => ['g' => ['anyOf' => [['type' => 'string'], ['type' => 'null']]]]],
                ['{"f":{"g":null}}' => true, '{"f":{"g":"x"}}' => true, '{"f":{}}' => true, '{"f":{"g":7}}' => false, '{"f":{"g":true}}' => false],
            ],
            'anyOf of a number and a nullable string, the 3.0 spelling' => [
                '3.0.3',
                ['anyOf' => [['type' => 'number'], ['type' => 'string', 'nullable' => true]]],
                ['{"f":null}' => true, '{"f":1.5}' => true, '{"f":"x"}' => true, '{"f":true}' => false],
            ],
        ];
    }

    /**
     * @return array<string, array{0: string, 1: array<string, mixed>, 2: array<string, array<string, mixed>>, 3: array<string, bool>, 4?: array<string, array<string, bool|null>>}>
     */
    public static function containerShapeProvider(): array
    {
        $tuple = ['type' => 'array', 'prefixItems' => [['type' => 'integer']], 'items' => ['type' => 'string']];
        $weights = ['Weights' => ['type' => 'object', 'additionalProperties' => ['type' => 'number']]];
        $uuid = '"0b7e6c1a-3f4d-4c2b-9a8e-1d2c3b4a5f60"';

        return [
            // "a non-object ITEM of a list or map of DTOs" with an item class that requires nothing:
            // symfony/serializer 7.4.10 builds the null or the scalar into an empty object, and no
            // missing key refuses it (the `Tag` cases of `crashShapeProvider` require `id`). Left
            // unasserted for symfony: newer serializer releases refuse it.
            'non-object item of a list of requirement-free DTOs' => [
                '3.0.3',
                ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Lime']],
                ['Lime' => ['type' => 'object', 'properties' => ['llama' => ['type' => 'string']]]],
                [
                    '{"f":[{"llama":"x"}]}' => true,
                    '{"f":[{}]}' => true,
                    '{"f":[null]}' => false,
                    '{"f":["x"]}' => false,
                    '{"f":[7]}' => false,
                ],
                [
                    'symfony' => ['{"f":[null]}' => null, '{"f":["x"]}' => null, '{"f":[7]}' => null],
                ],
            ],
            'non-object value of a map of requirement-free DTOs' => [
                '3.0.3',
                ['type' => 'object', 'additionalProperties' => ['$ref' => '#/components/schemas/Lime']],
                ['Lime' => ['type' => 'object', 'properties' => ['llama' => ['type' => 'string']]]],
                [
                    '{"f":{"ka":{"llama":"x"}}}' => true,
                    '{"f":{"ka":null}}' => false,
                    '{"f":{"ka":"x"}}' => false,
                ],
                [
                    'symfony' => ['{"f":{"ka":null}}' => null, '{"f":{"ka":"x"}}' => null],
                ],
            ],
            'prefixItems before items' => [
                '3.1.0',
                $tuple,
                [],
                [
                    '{"f":[]}' => true,
                    '{"f":[-75]}' => true,
                    '{"f":[-75,"a"]}' => true,
                    '{"f":[-75,"a","b"]}' => true,
                    '{"f":["a"]}' => false,
                    '{"f":[-75,5]}' => false,
                    '{"f":[-75,"a",5]}' => false,
                ],
            ],
            'prefixItems of two before items' => [
                '3.1.0',
                ['type' => 'array', 'prefixItems' => [['type' => 'integer'], ['type' => 'boolean']], 'items' => ['type' => 'string']],
                [],
                ['{"f":[1,true,"a"]}' => true, '{"f":[1]}' => true, '{"f":[1,"a"]}' => false, '{"f":[1,true,2]}' => false],
            ],
            'prefixItems without items' => [
                '3.1.0',
                ['type' => 'array', 'prefixItems' => [['type' => 'integer']]],
                [],
                ['{"f":[1]}' => true, '{"f":[1,"a",true]}' => true, '{"f":["a"]}' => false],
            ],
            'prefixItems inside a list' => [
                '3.1.0',
                ['type' => 'array', 'items' => $tuple],
                [],
                ['{"f":[[-75],[-75,"a"]]}' => true, '{"f":[[-75,"a"],["a"]]}' => false, '{"f":[[-75,5]]}' => false],
            ],
            'declared property beside an additionalProperties schema' => [
                '3.1.0',
                ['type' => 'object', 'properties' => ['ibis' => ['type' => 'boolean']], 'additionalProperties' => ['type' => 'integer']],
                [],
                [
                    '{"f":{"ibis":true}}' => true,
                    '{"f":{"ibis":true,"x":3}}' => true,
                    '{"f":{"x":3}}' => true,
                    '{"f":{"ibis":true,"x":"a"}}' => false,
                    '{"f":{"ibis":3}}' => false,
                ],
                // "a key `additionalProperties: {schema}` admits beside the named properties": the
                // serializer and the hydrator fill the declared properties only.
                ['symfony' => ['{"f":{"ibis":true,"x":"a"}}' => true], 'yii3' => ['{"f":{"ibis":true,"x":"a"}}' => true]],
            ],
            'map of a nullable enum, the 3.1 spelling' => [
                '3.1.0',
                ['type' => 'object', 'additionalProperties' => ['anyOf' => [['type' => 'string', 'enum' => ['violet']], ['type' => 'null']]]],
                [],
                ['{"f":{"a":null}}' => true, '{"f":{"a":"violet"}}' => true, '{"f":{"a":"red"}}' => false, '{"f":{"a":3}}' => false],
            ],
            'list of a nullable enum, the 3.1 spelling' => [
                '3.1.0',
                ['type' => 'array', 'items' => ['anyOf' => [['type' => 'string', 'enum' => ['violet']], ['type' => 'null']]]],
                [],
                ['{"f":[null]}' => true, '{"f":["violet",null]}' => true, '{"f":["red"]}' => false, '{"f":[3]}' => false],
            ],
            'map of a nullable component enum' => [
                '3.1.0',
                ['type' => 'object', 'additionalProperties' => ['anyOf' => [['$ref' => '#/components/schemas/Hue'], ['type' => 'null']]]],
                ['Hue' => ['type' => 'string', 'enum' => ['violet', 'teal']]],
                ['{"f":{"a":null}}' => true, '{"f":{"a":"teal"}}' => true, '{"f":{"a":"red"}}' => false],
            ],
            'list of a nullable component enum' => [
                '3.1.0',
                ['type' => 'array', 'items' => ['anyOf' => [['$ref' => '#/components/schemas/Hue'], ['type' => 'null']]]],
                ['Hue' => ['type' => 'string', 'enum' => ['violet', 'teal']]],
                ['{"f":[null]}' => true, '{"f":["teal"]}' => true, '{"f":["red"]}' => false],
            ],
            'map of a nullable date' => [
                '3.1.0',
                ['type' => 'object', 'additionalProperties' => ['type' => ['string', 'null'], 'format' => 'date']],
                [],
                // Symfony holds a nullable date value as its string since 3.0, so its null is accepted.
                ['{"f":{"a":null}}' => true, '{"f":{"a":"2020-01-02"}}' => true, '{"f":{"a":5}}' => false],
            ],
            'map of a nullable enum, the 3.0 spelling' => [
                '3.0.3',
                ['type' => 'object', 'additionalProperties' => ['type' => 'string', 'enum' => ['violet', null], 'nullable' => true]],
                [],
                ['{"f":{"a":null}}' => true, '{"f":{"a":"violet"}}' => true, '{"f":{"a":"red"}}' => false],
            ],
            'map alias with a sibling maxProperties' => [
                '3.1.0',
                ['$ref' => '#/components/schemas/Weights', 'maxProperties' => 1],
                $weights,
                [
                    '{"f":{}}' => true,
                    '{"f":{"a":1.5}}' => true,
                    '{"f":{"a":"x"}}' => false,
                    '{"f":null}' => false,
                    '{"f":{"a":1,"b":2}}' => false,
                ],
            ],
            'map alias with a sibling minProperties' => [
                '3.1.0',
                ['$ref' => '#/components/schemas/Weights', 'minProperties' => 1],
                $weights,
                ['{"f":{"a":1.5}}' => true, '{"f":{}}' => false, '{"f":{"a":"x"}}' => false],
            ],
            'map alias' => [
                '3.1.0',
                ['$ref' => '#/components/schemas/Weights'],
                $weights,
                ['{"f":{"a":1.5}}' => true, '{"f":{"a":"x"}}' => false, '{"f":null}' => false],
            ],
            'array alias of a string alias' => [
                '3.1.0',
                ['$ref' => '#/components/schemas/Ids'],
                [
                    'Uuid' => ['type' => 'string', 'format' => 'uuid'],
                    'Ids' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Uuid'], 'minItems' => 1],
                ],
                ['{"f":[' . $uuid . ']}' => true, '{"f":[]}' => false, '{"f":["x"]}' => false, '{"f":[5]}' => false],
            ],
            'array of a string alias' => [
                '3.1.0',
                ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Uuid'], 'minItems' => 1],
                ['Uuid' => ['type' => 'string', 'format' => 'uuid']],
                ['{"f":[' . $uuid . ']}' => true, '{"f":[]}' => false, '{"f":["x"]}' => false],
            ],
            'optional array alias of a string alias' => [
                '3.1.0',
                ['type' => 'object', 'properties' => ['g' => ['$ref' => '#/components/schemas/Ids']]],
                [
                    'Uuid' => ['type' => 'string', 'format' => 'uuid'],
                    'Ids' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Uuid'], 'minItems' => 1],
                ],
                ['{"f":{"g":[' . $uuid . ']}}' => true, '{"f":{"g":[]}}' => false, '{"f":{"g":["x"]}}' => false],
            ],
            'map alias with a sibling maxProperties, one level down' => [
                '3.1.0',
                ['type' => 'object', 'properties' => ['g' => ['$ref' => '#/components/schemas/Weights', 'maxProperties' => 1]]],
                $weights,
                ['{"f":{"g":{"a":1.5}}}' => true, '{"f":{"g":{"a":"x"}}}' => false, '{"f":{"g":{"a":1,"b":2}}}' => false],
            ],
            'array alias of a number alias with sibling item counts' => [
                '3.1.0',
                ['$ref' => '#/components/schemas/Amber', 'minItems' => 1, 'maxItems' => 3],
                [
                    'Azure' => ['type' => 'number', 'minimum' => -3.5, 'exclusiveMaximum' => -2],
                    'Amber' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Azure']],
                ],
                ['{"f":[-3]}' => true, '{"f":[]}' => false, '{"f":[0]}' => false],
            ],
            'array alias with sibling item counts in a class extended beside its reference' => [
                '3.1.0',
                ['$ref' => '#/components/schemas/Crimson', 'properties' => ['lynx' => ['type' => 'boolean']]],
                [
                    'Azure' => ['type' => 'number', 'minimum' => -3.5, 'exclusiveMaximum' => -2],
                    'Amber' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Azure']],
                    'Crimson' => ['type' => 'object', 'properties' => ['quokka' => ['$ref' => '#/components/schemas/Amber', 'minItems' => 1, 'maxItems' => 3]], 'required' => ['quokka']],
                ],
                ['{"f":{"quokka":[-3]}}' => true, '{"f":{"quokka":[]}}' => false, '{"f":{"quokka":[0]}}' => false],
            ],
            'a JSON object for an array of integers' => [
                '3.1.0',
                ['type' => 'array', 'items' => ['type' => 'integer']],
                [],
                ['{"f":[1]}' => true, '{"f":[]}' => true, '{"f":{"zz":1}}' => false, '{"f":["a"]}' => false],
            ],
            'a JSON object for an array of strings' => [
                '3.1.0',
                ['type' => 'array', 'items' => ['type' => 'string']],
                [],
                ['{"f":["a"]}' => true, '{"f":{"zz":"a"}}' => false],
            ],
        ];
    }

    /**
     * @return iterable<string, array{0: string, 1: array<string, array<string, mixed>>, 2: array<string, bool>, 3?: array<string, array<string, bool|null>>}>
     */
    public static function schemaNormalisationShapeProvider(): iterable
    {
        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];
        $probe = static fn(array $properties, array $required = []): array => [
            'type' => 'object',
            'required' => $required,
            'properties' => $properties,
        ];

        // A `$ref` with sibling keywords as a list's items: both sides judge every item.
        $circle = ['type' => 'object', 'properties' => ['hue' => ['type' => 'integer']]];
        $siblingItems = $ref('Circle') + ['properties' => ['tail' => ['type' => 'string']]];
        $itemPayloads = [
            '{"fox":[{"hue":1,"tail":"a"}]}' => true,
            '{"fox":[]}' => true,
            '{"fox":[{"hue":"x"}]}' => false,
            '{"fox":[{"tail":5}]}' => false,
            '{"fox":"zzq"}' => false,
        ];
        $ringSpellings = [
            'an alias as a nullable union branch' => [['anyOf' => [$ref('Ring'), ['type' => 'null']]], ['{"fox":null}' => true]],
            'an alias referenced directly' => [$ref('Ring'), ['{"fox":null}' => false]],
            'an alias beside an integer' => [['anyOf' => [$ref('Ring'), ['type' => 'integer']]], ['{"fox":7}' => true]],
            'inline items, a nullable union branch' => [
                ['anyOf' => [['type' => 'array', 'items' => $siblingItems], ['type' => 'null']]],
                ['{"fox":null}' => true],
            ],
        ];
        foreach ($ringSpellings as $name => [$fox, $extra]) {
            yield 'list items: a $ref beside siblings, ' . $name => [
                '3.1.0',
                [
                    'Circle' => $circle,
                    'Ring' => ['type' => 'array', 'items' => $siblingItems],
                    'Probe' => $probe(['fox' => $fox]),
                ],
                $itemPayloads + $extra,
            ];
        }
        yield 'list items: a bare $ref, an alias as a nullable union branch' => [
            '3.1.0',
            [
                'Circle' => $circle,
                'Ring' => ['type' => 'array', 'items' => $ref('Circle')],
                'Probe' => $probe(['fox' => ['anyOf' => [$ref('Ring'), ['type' => 'null']]]]),
            ],
            ['{"fox":[{"hue":1}]}' => true, '{"fox":null}' => true, '{"fox":[{"hue":"x"}]}' => false],
        ];

        // A null-admitting array alias as a member of a union: the property admits null.
        foreach (['3.0.3' => ['type' => 'array', 'nullable' => true], '3.1.0' => ['type' => ['array', 'null']]] as $version => $saffron) {
            $mauve = $version === '3.0.3' ? ['type' => 'string', 'nullable' => true] : ['type' => ['string', 'null']];
            yield 'a null-admitting array alias as a union member, ' . $version => [
                $version,
                [
                    'Saffron' => $saffron,
                    'Mauve' => $mauve,
                    'Probe' => $probe(
                        properties: [
                            'heron' => ['oneOf' => [$ref('Saffron'), ['type' => 'integer']]],
                            'crane' => ['anyOf' => [$ref('Saffron'), ['type' => 'integer']]],
                            'pink' => ['oneOf' => [$ref('Saffron')]],
                            'stork' => ['oneOf' => [$ref('Mauve'), ['type' => 'integer']]],
                        ],
                        required: ['pink'],
                    ),
                ],
                [
                    '{"pink":null}' => true,
                    '{"pink":[1]}' => true,
                    '{"pink":[],"heron":null}' => true,
                    '{"pink":[],"heron":[1]}' => true,
                    '{"pink":[],"heron":5}' => true,
                    '{"pink":[],"crane":null}' => true,
                    '{"pink":[],"stork":null}' => true,
                    '{"pink":[],"heron":"zzq"}' => false,
                    '{"pink":"zzq"}' => false,
                    '{}' => false,
                ],
            ];
        }

        // 3.0: `nullable` beside `allOf: [$ref enum]`, as a branch of a union.
        $nullableIndigo = ['allOf' => [$ref('Indigo')], 'nullable' => true];
        yield 'a 3.0 nullable allOf of an enum $ref as a union branch' => [
            '3.0.3',
            [
                'Indigo' => ['type' => 'string', 'enum' => ['amber']],
                'Probe' => $probe([
                    'plover' => ['anyOf' => [$nullableIndigo]],
                    'green' => ['anyOf' => [$nullableIndigo, ['type' => 'integer']]],
                    'crow' => $nullableIndigo,
                    'pink' => ['anyOf' => [['allOf' => [['type' => 'string', 'enum' => ['amber']]], 'nullable' => true]]],
                ]),
            ],
            [
                '{"plover":null}' => true,
                '{"plover":"amber"}' => true,
                '{"plover":"zzq"}' => false,
                '{"green":null}' => true,
                '{"green":3}' => true,
                '{"green":"zzq"}' => false,
                '{"crow":null}' => true,
                '{"crow":"zzq"}' => false,
                '{"pink":null}' => true,
                '{"pink":"zzq"}' => false,
            ],
        ];

        // A component with properties whose `anyOf` arms only say which of them is required.
        $badge = [
            'type' => 'object',
            'properties' => ['red' => ['type' => 'string'], 'blue' => ['type' => 'integer']],
            'anyOf' => [['required' => ['red']], ['required' => ['blue']]],
        ];
        yield 'a component with properties and an anyOf of required lists' => [
            '3.0.3',
            ['Badge' => $badge, 'Probe' => $probe(['fox' => $ref('Badge')])],
            [
                '{"fox":{"red":"a"}}' => true,
                '{"fox":{"blue":1}}' => true,
                '{"fox":{"red":"a","blue":1}}' => true,
                '{}' => true,
                '{"fox":{}}' => false,
                '{"fox":{"red":5}}' => false,
                '{"fox":{"blue":"x"}}' => false,
            ],
        ];
        yield 'a root object with properties and an anyOf of required lists' => [
            '3.0.3',
            ['Probe' => $badge],
            ['{"red":"a"}' => true, '{"blue":1}' => true, '{}' => false, '{"red":5}' => false, '{"blue":"x"}' => false],
        ];
        yield 'a root object built from an allOf, beside an anyOf of required lists' => [
            '3.0.3',
            ['Probe' => [
                'allOf' => [['type' => 'object', 'properties' => $badge['properties']]],
                'anyOf' => $badge['anyOf'],
            ]],
            ['{"red":"a"}' => true, '{"blue":1}' => true, '{}' => false, '{"red":5}' => false],
        ];

        yield 'a nullable list of maps of nullable numbers' => [
            '3.0.3',
            ['Probe' => $probe([
                'dingo' => [
                    'type' => 'array',
                    'nullable' => true,
                    'items' => ['type' => 'object', 'additionalProperties' => ['type' => 'number', 'nullable' => true]],
                ],
            ])],
            [
                '{"dingo":null}' => true,
                '{"dingo":[{"a":1.5,"b":null}]}' => true,
                '{"dingo":[]}' => true,
                '{"dingo":[{"a":"zzq"}]}' => false,
            ],
        ];

        $date = ['type' => 'string', 'format' => 'date'];
        yield 'a date one union deeper' => [
            '3.0.3',
            ['Probe' => $probe([
                'red' => ['oneOf' => [['anyOf' => [$date]]]],
                'blue' => ['anyOf' => [$date]],
                'green' => ['allOf' => [$date]],
            ])],
            [
                '{"red":"2023-06-20"}' => true,
                '{"blue":"2023-06-20"}' => true,
                '{"green":"2023-06-20"}' => true,
                '{"red":"zzq"}' => false,
            ],
        ];

        // An array alias whose items are a nullable discriminated union, beside the inline spelling.
        $nullableShapeItems = ['anyOf' => [$ref('Shape'), ['type' => 'null']]];
        yield 'an array alias of nullable discriminated-union items' => [
            '3.1.0',
            [
                'Circle' => [
                    'type' => 'object',
                    'required' => ['kind'],
                    'properties' => ['kind' => ['type' => 'string', 'enum' => ['circle']]],
                ],
                'Square' => [
                    'type' => 'object',
                    'required' => ['kind'],
                    'properties' => [
                        'kind' => ['type' => 'string', 'enum' => ['square']],
                        'side' => ['type' => 'number', 'minimum' => 0],
                    ],
                ],
                'Shape' => [
                    'oneOf' => [$ref('Circle'), $ref('Square')],
                    'discriminator' => [
                        'propertyName' => 'kind',
                        'mapping' => ['circle' => '#/components/schemas/Circle', 'square' => '#/components/schemas/Square'],
                    ],
                ],
                'Shapes' => ['type' => 'array', 'items' => $nullableShapeItems],
                'Probe' => $probe([
                    'urchin' => $ref('Shapes'),
                    'bilby' => ['type' => 'array', 'items' => $nullableShapeItems],
                ]),
            ],
            [
                '{"urchin":[{"kind":"square","side":1}]}' => true,
                '{"urchin":[null,{"kind":"circle"}]}' => true,
                '{"urchin":[{"kind":"square","side":-1}]}' => false,
                '{"urchin":[{"kind":"square","side":true}]}' => false,
                '{"bilby":[{"kind":"square","side":1}]}' => true,
                '{"bilby":[null,{"kind":"circle"}]}' => true,
                '{"bilby":[{"kind":"square","side":-1}]}' => false,
            ],
            // support matrix: "a `null` ITEM of a nullable list of DTOs" — laravel-data builds a DTO out
            // of every element and has no null case.
            ['laravel-data' => ['{"urchin":[null,{"kind":"circle"}]}' => false, '{"bilby":[null,{"kind":"circle"}]}' => false]],
        ];
    }

    /**
     * @return iterable<string, array{0: string, 1: array<string, array<string, mixed>>, 2: array<string, bool|null>, 3?: array<string, array<string, bool|null>>}>
     */
    public static function laravelRendererShapeProvider(): iterable
    {
        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];
        $probe = static fn(array $properties): array => ['type' => 'object', 'properties' => $properties];

        // A union whose object member names its type one composition deeper still refuses a JSON list.
        yield 'object member inside a nested composition' => [
            '3.0.3',
            ['Probe' => $probe([
                'red' => ['anyOf' => [['anyOf' => [['type' => 'object'], ['type' => 'integer']]]]],
                'blue' => ['anyOf' => [['allOf' => [['type' => 'string']]], ['type' => 'object']]],
                // Pinned: the flat spellings already refused the list.
                'green' => ['anyOf' => [['type' => 'object'], ['type' => 'integer']]],
                'pink' => ['anyOf' => [['type' => 'string'], ['type' => 'object']]],
            ])],
            [
                '{"red":[2]}' => false,
                '{"blue":[2]}' => false,
                '{"green":[2]}' => false,
                '{"pink":[2]}' => false,
                '{"red":{"a":1}}' => true,
                '{"red":3}' => true,
                '{"blue":"s"}' => true,
                '{"blue":{"a":1}}' => true,
                '{"blue":true}' => false,
            ],
            // README.support-matrix "a JSON array for a `type: object` property".
            [
                'symfony' => ['{"red":[2]}' => true, '{"blue":[2]}' => true, '{"green":[2]}' => true, '{"pink":[2]}' => true],
                'yii3' => ['{"red":[2]}' => true, '{"blue":[2]}' => true, '{"green":[2]}' => true, '{"pink":[2]}' => true],
            ],
        ];

        $tagged = static fn(bool $enumTags): array => [
            'Cat' => ['type' => 'object', 'required' => ['kind'], 'properties' => [
                'kind' => $enumTags ? ['type' => 'string', 'enum' => ['cat']] : ['type' => 'string'],
                'paw' => ['type' => 'number'],
            ]],
            'Dog' => ['type' => 'object', 'required' => ['kind'], 'properties' => [
                'kind' => $enumTags ? ['type' => 'string', 'enum' => ['dog']] : ['type' => 'string'],
                'tail' => ['type' => 'number'],
            ]],
            'Pet' => [
                'oneOf' => [$ref('Cat'), $ref('Dog')],
                'discriminator' => ['propertyName' => 'kind', 'mapping' => [
                    'cat' => '#/components/schemas/Cat',
                    'dog' => '#/components/schemas/Dog',
                ]],
            ],
        ];
        $petLists = [
            'red' => ['type' => 'array', 'items' => $ref('Pet')],
            'blue' => $ref('Pet'),
            'green' => ['type' => 'array', 'items' => ['oneOf' => [$ref('Pet'), ['type' => 'null']]]],
            'pink' => ['oneOf' => [$ref('Pet'), ['type' => 'null']]],
        ];

        // A `null` item where the items admit null, as the property spelling admits it.
        yield 'null item of a list of a discriminated union' => [
            '3.0.3',
            $tagged(true) + ['Probe' => $probe($petLists)],
            [
                '{"green":[null]}' => true,
                '{"green":[null,{"kind":"dog","tail":1}]}' => true,
                '{"pink":null}' => true,
                '{"red":[null]}' => false,
                '{"green":[{"kind":"cat","paw":1}]}' => true,
                '{"green":[{"kind":"cat","paw":"x"}]}' => false,
                '{"green":[5]}' => false,
            ],
            // README.support-matrix "a `null` ITEM of a nullable list of DTOs": laravel-data resolves the
            // member of every item before any rule runs, and has no null case.
            ['laravel-data' => ['{"green":[null]}' => false, '{"green":[null,{"kind":"dog","tail":1}]}' => false]],
        ];

        // Every item is judged by the member its tag names: a cat's `paw` must be a number.
        yield 'member rules of a list of a discriminated union' => [
            '3.0.3',
            $tagged(false) + ['Probe' => $probe($petLists)],
            [
                '{"red":[{"kind":"cat","paw":"x"}]}' => false,
                '{"green":[{"kind":"cat","paw":"x"}]}' => false,
                '{"blue":{"kind":"cat","paw":"x"}}' => false,
                '{"red":[{"kind":"dog","tail":"x"}]}' => false,
                '{"green":[null]}' => true,
                '{"red":[]}' => true,
            ],
            ['laravel-data' => ['{"green":[null]}' => false]],
        ];

        // Nullable `allOf`-object items: each object item is still checked against the object.
        $walrus = ['type' => 'object', 'properties' => ['walrus' => ['type' => 'string', 'maxLength' => 2]]];
        $walrusPayloads = static fn(string $name, bool $nullable): array => [
            '{"' . $name . '":[{"walrus":"ab"}]}' => true,
            '{"' . $name . '":[{"walrus":"abc"}]}' => false,
            '{"' . $name . '":[{"walrus":5}]}' => false,
            '{"' . $name . '":[null]}' => $nullable,
            '{"' . $name . '":["x"]}' => false,
        ];
        yield 'nullable allOf-object items' => [
            '3.0.3',
            ['Probe' => $probe([
                'red' => ['type' => 'array', 'items' => ['allOf' => [$walrus], 'nullable' => true]],
                // Pinned: without `nullable`, and with the object spelled inline.
                'blue' => ['type' => 'array', 'items' => ['allOf' => [$walrus]]],
                'pink' => ['type' => 'array', 'items' => $walrus + ['nullable' => true]],
            ])],
            $walrusPayloads('red', true) + $walrusPayloads('blue', false) + $walrusPayloads('pink', true),
            // README.support-matrix "a non-object ITEM of a list or map of DTOs": depends on the
            // serializer release for an item class that requires nothing. README.support-matrix "a `null`
            // ITEM of a nullable list of DTOs": laravel-data's `#[DataCollectionOf]` built the null into
            // an empty item and wrote it back as `{}`; it is refused before that now. Since 2.15.155 the
            // `allOf` items are a class of their own too, and answer as the inline one does — yii3's
            // hydrator drops an item it cannot build, the first row again.
            [
                'symfony' => ['{"pink":["x"]}' => null, '{"red":["x"]}' => null, '{"blue":[null]}' => null, '{"blue":["x"]}' => null],
                'laravel-data' => ['{"pink":[null]}' => false, '{"red":[null]}' => false],
                'yii3' => ['{"blue":[null]}' => null, '{"blue":["x"]}' => null],
            ],
        ];

        // A class beside a free-form object: an object the class refuses is the free-form member's.
        yield 'class beside a free-form object' => [
            '3.0.3',
            [
                'Lime' => ['type' => 'object', 'required' => ['hue'], 'properties' => ['hue' => ['type' => 'string']]],
                'Probe' => $probe([
                    'red' => ['anyOf' => [['type' => 'array'], $ref('Lime'), ['type' => 'object']]],
                    'blue' => ['anyOf' => [$ref('Lime'), ['type' => 'object']]],
                    // Pinned: without the free-form member the class must match.
                    'green' => ['anyOf' => [['type' => 'array'], $ref('Lime')]],
                ]),
            ],
            [
                '{"red":{"any":1}}' => true,
                '{"blue":{"any":1}}' => true,
                '{"red":{"hue":5}}' => true,
                '{"blue":{"hue":5}}' => true,
                '{"red":{"hue":"x"}}' => true,
                '{"blue":{"hue":"x"}}' => true,
                '{"red":[1]}' => true,
                '{"blue":3}' => false,
                '{"green":{"hue":"x"}}' => true,
                '{"green":[1]}' => true,
                '{"green":{"hue":5}}' => false,
            ],
            // Symfony's serializer answers a union of a class and `array` by the serializer release (the
            // README.support-matrix row "a scalar for a union of an `array` member and a generated class").
            ['symfony' => [
                '{"red":{"any":1}}' => null,
                '{"blue":{"any":1}}' => null,
                '{"red":{"hue":5}}' => null,
                '{"blue":{"hue":5}}' => null,
                '{"red":[1]}' => null,
                '{"green":[1]}' => null,
            ]],
        ];

        // A null ITEM of a list or map of a plain class. laravel mode's `toArray()` mapped every item
        // through a closure typed `Fox $item`, a `TypeError` on the response side; laravel-data's
        // `#[DataCollectionOf]` built a `Fox` out of the null — `CannotCreateData` when `Fox` requires
        // a property, an empty `Owl` written back as `{}` when it requires none.
        $fox = ['type' => 'object', 'required' => ['tail'], 'properties' => ['tail' => ['type' => 'boolean']]];
        $orNull = static fn(array $schema): array => ['oneOf' => [$schema, ['type' => 'null']]];
        $nullableFoxes = ['type' => 'array', 'items' => $orNull($ref('Fox'))];
        yield 'null item of a list or map of a plain class' => [
            '3.0.3',
            [
                'Fox' => $fox,
                'Owl' => ['type' => 'object', 'properties' => ['hoot' => ['type' => 'string']]],
                'Inner' => $probe(['reds' => $nullableFoxes]),
                'Probe' => $probe([
                    'reds' => $nullableFoxes,
                    'blues' => ['type' => 'array', 'items' => ['nullable' => true] + $fox],
                    'owls' => ['type' => 'array', 'items' => $orNull($ref('Owl'))],
                    'pinks' => ['type' => 'object', 'additionalProperties' => $orNull($ref('Fox'))],
                    'inner' => $ref('Inner'),
                    // Pinned: items that admit no null refuse it in every mode.
                    'greens' => ['type' => 'array', 'items' => $ref('Fox')],
                ]),
            ],
            [
                '{"reds":[null]}' => true,
                '{"reds":[{"tail":true},null]}' => true,
                '{"blues":[null]}' => true,
                '{"owls":[null]}' => true,
                '{"pinks":{"k":null}}' => true,
                '{"inner":{"reds":[null]}}' => true,
                '{"reds":[{"tail":true}]}' => true,
                '{"blues":[{"tail":false}]}' => true,
                '{"owls":[{}]}' => true,
                '{"pinks":{"k":{"tail":true}}}' => true,
                '{"inner":{"reds":[{"tail":true}]}}' => true,
                '{"reds":[{}]}' => false,
                '{"reds":["x"]}' => false,
                '{"pinks":{"k":{}}}' => false,
                '{"greens":[null]}' => false,
            ],
            // README.support-matrix "a `null` ITEM of a nullable list of DTOs": refused before
            // `#[DataCollectionOf]` builds it. yii3 refuses the non-object item of `greens` since 2.15.163.
            ['laravel-data' => [
                '{"reds":[null]}' => false,
                '{"reds":[{"tail":true},null]}' => false,
                '{"blues":[null]}' => false,
                '{"owls":[null]}' => false,
                '{"pinks":{"k":null}}' => false,
                '{"inner":{"reds":[null]}}' => false,
            ]],
        ];

        // An inline union of classes whose FIRST member holds a discriminated union. laravel-data takes
        // that member as the property's class and reads the inner union's discriminator out of `toy`
        // whatever arrived — a string `toy` was a `TypeError` in `DataMorphClassResolver`, a 500, for a
        // valid dog as well as for an invalid cat.
        $toyUnion = [
            'oneOf' => [$ref('Ball'), $ref('Rope')],
            'discriminator' => ['propertyName' => 'kind'],
        ];
        yield 'discriminated union inside the first member of an inline class union' => [
            '3.0.3',
            [
                'Cat' => ['type' => 'object', 'required' => ['kind'], 'properties' => ['kind' => ['type' => 'string', 'enum' => ['cat']], 'toy' => $ref('Toy')]],
                'Dog' => ['type' => 'object', 'required' => ['kind'], 'properties' => ['kind' => ['type' => 'string', 'enum' => ['dog']], 'toy' => ['type' => 'string']]],
                'Toy' => $toyUnion,
                'Ball' => ['type' => 'object', 'required' => ['kind'], 'properties' => ['kind' => ['type' => 'string', 'enum' => ['Ball']]]],
                'Rope' => ['type' => 'object', 'required' => ['kind'], 'properties' => ['kind' => ['type' => 'string', 'enum' => ['Rope']]]],
                'Probe' => $probe([
                    'pet' => [
                        'oneOf' => [$ref('Cat'), $ref('Dog')],
                        'discriminator' => ['propertyName' => 'kind', 'mapping' => ['cat' => '#/components/schemas/Cat', 'dog' => '#/components/schemas/Dog']],
                    ],
                ]),
            ],
            [
                '{"pet":{"kind":"dog","toy":"red"}}' => true,
                '{"pet":{"kind":"dog"}}' => true,
                '{"pet":{"kind":"cat","toy":{"kind":"Ball"}}}' => true,
                '{"pet":{"kind":"cat"}}' => true,
                '{"pet":{"kind":"cat","toy":"red"}}' => false,
                '{"pet":{"toy":"red"}}' => false,
                '{"pet":{"kind":"cat","toy":{"kind":"Kite"}}}' => false,
            ],
            // README.support-matrix "a discriminated union inside the FIRST member of an inline union of
            // classes": laravel-data dispatches by the tag since 2.15.153, but its messages-and-attributes
            // resolver still reads Toy's discriminator out of whatever `toy` arrived, so a dog's string
            // `toy` is refused — a 422, where it was a `TypeError` before 2.15.151.
            ['laravel-data' => ['{"pet":{"kind":"dog","toy":"red"}}' => false]],
        ];

        // A string enum beside a `format: date` string, with and without a boolean beside them. laravel
        // handed the date string to the `BoxA|DateTimeImmutable` constructor as a string, a `TypeError`;
        // laravel-data ran its global ATOM date cast on every value, the enum's `red` and `true` included.
        $red = ['type' => 'string', 'enum' => ['red']];
        $date = ['type' => 'string', 'format' => 'date'];
        yield 'string enum beside a date' => [
            '3.0.3',
            ['Probe' => $probe([
                'hue' => ['oneOf' => [$red, $date]],
                'mood' => ['oneOf' => [['type' => 'boolean'], $red, $date]],
                'day' => ['anyOf' => [$red, $date]],
                // Pinned: a date beside a boolean or an integer, and an enum beside a boolean.
                'flag' => ['oneOf' => [['type' => 'boolean'], $date]],
                'count' => ['oneOf' => [['type' => 'integer'], $date]],
                'mark' => ['oneOf' => [['type' => 'boolean'], $red]],
            ])],
            [
                '{"hue":"2024-01-02"}' => true,
                '{"hue":"red"}' => true,
                '{"mood":"2024-01-02"}' => true,
                '{"mood":"red"}' => true,
                '{"mood":true}' => true,
                '{"mood":false}' => true,
                '{"day":"2024-01-02"}' => true,
                '{"day":"red"}' => true,
                '{"flag":true}' => true,
                '{"flag":"2024-01-02"}' => true,
                '{"count":3}' => true,
                '{"count":"2024-01-02"}' => true,
                '{"mark":true}' => true,
                '{"mark":"red"}' => true,
                '{"hue":"blue"}' => false,
                '{"hue":true}' => false,
                '{"mood":"blue"}' => false,
                '{"mood":3}' => false,
                '{"day":"2024-13-45"}' => false,
                '{"day":"+1 day"}' => false,
                '{"mark":"blue"}' => false,
            ],
            // Symfony reads the date beside the enum with `!Y-m-d` since 2.15.162, which refuses `+1 day`
            // and rolls month 13 over (README.support-matrix, the impossible calendar date row).
            ['symfony' => ['{"day":"2024-13-45"}' => true]],
        ];
    }

    /**
     * @return iterable<string, array{0: array<string, array<string, mixed>>, 1: array<string, bool>, 2?: array<string, array<string, bool|null>>, 3?: list<GenerationMode>}>
     */
    public static function runtimeUnionShapeProvider(): iterable
    {
        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];
        $probe = static fn(array $fox): array => ['type' => 'object', 'properties' => ['fox' => $fox]];
        $numberCircle = ['type' => 'object', 'properties' => ['hue' => ['type' => 'number']]];
        $stringCircle = ['type' => 'object', 'properties' => ['hue' => ['type' => 'string']]];

        yield 'a $ref with keys beside it, beside an array member' => [
            [
                'Probe' => $probe(['anyOf' => [$ref('Circle') + ['properties' => ['tail' => ['type' => 'number']]], ['type' => 'array']]]),
                'Circle' => $numberCircle,
            ],
            [
                '{"fox":{"hue":{"zz":1}}}' => false,
                '{"fox":{"hue":null}}' => false,
                '{"fox":{"tail":"x"}}' => false,
                '{"fox":{"hue":2,"tail":1}}' => true,
                '{"fox":[1]}' => true,
            ],
        ];
        yield 'a bare $ref beside an array member' => [
            ['Probe' => $probe(['anyOf' => [$ref('Circle'), ['type' => 'array']]]), 'Circle' => $numberCircle],
            ['{"fox":{"hue":null}}' => false, '{"fox":{"hue":2}}' => true, '{"fox":[1]}' => true],
        ];
        yield 'an inline object naming an enum component, beside an array member' => [
            [
                'Probe' => $probe(['anyOf' => [
                    ['type' => 'integer'],
                    ['type' => 'object', 'properties' => ['hue' => $ref('Size')]],
                    ['type' => 'array'],
                ]]),
                'Size' => ['type' => 'integer', 'enum' => [1]],
            ],
            [
                '{"fox":{"hue":{"zz":1}}}' => false,
                '{"fox":{"hue":2}}' => false,
                '{"fox":{"hue":1}}' => true,
                '{"fox":3}' => true,
                '{"fox":[1]}' => true,
            ],
        ];
        // A nested union holds its object member as the raw array: the spelled-out member is all that
        // checks it, and an enum component a property names has to arrive there as its members — with a
        // `description` or `title` beside the `$ref` as much as without one.
        $walrusObject = static fn(array $walrus): array => [
            'type' => 'object',
            'required' => ['walrus'],
            'properties' => ['walrus' => $walrus],
        ];
        $stringList = ['type' => 'array', 'items' => ['type' => 'string']];
        $ivory = ['type' => 'string', 'enum' => ['amber', 'teal']];
        $coral = ['type' => 'integer', 'enum' => [-10, -16]];
        yield 'a nested union object naming an enum component beside a description' => [
            [
                'Probe' => $probe(['anyOf' => [
                    ['oneOf' => [$walrusObject(['description' => 'heron'] + $ref('Ivory')), ['type' => 'string']]],
                    $stringList,
                ]]),
                'Ivory' => $ivory,
            ],
            ['{"fox":{"walrus":"zzq"}}' => false, '{"fox":{"walrus":5}}' => false, '{"fox":{"walrus":"amber"}}' => true, '{"fox":"x"}' => true, '{"fox":["x"]}' => true],
        ];
        yield 'a nested union object naming a bare enum component' => [
            [
                'Probe' => $probe(['anyOf' => [['oneOf' => [$walrusObject($ref('Ivory')), ['type' => 'string']]], $stringList]]),
                'Ivory' => $ivory,
            ],
            ['{"fox":{"walrus":"zzq"}}' => false, '{"fox":{"walrus":5}}' => false, '{"fox":{"walrus":"teal"}}' => true, '{"fox":["x"]}' => true],
        ];
        yield 'a nested union of two objects, one naming an enum component beside a title' => [
            [
                'Probe' => $probe(['anyOf' => [
                    ['oneOf' => [
                        [
                            'type' => 'object',
                            'required' => ['walrus', 'crane'],
                            'properties' => ['walrus' => ['type' => 'integer'], 'crane' => ['type' => 'string']],
                        ],
                        $walrusObject(['title' => 'Heron'] + $ref('Coral')),
                    ]],
                    $stringList,
                ]]),
                'Coral' => $coral,
            ],
            [
                '{"fox":{"walrus":"zzq"}}' => false,
                '{"fox":{"walrus":7}}' => false,
                '{"fox":{"walrus":-10}}' => true,
                '{"fox":{"walrus":7,"crane":"c"}}' => true,
                '{"fox":{"walrus":-10,"crane":"c"}}' => false,
                '{"fox":["x"]}' => true,
                '{"fox":[1]}' => false,
            ],
        ];
        yield 'a nested union of two objects, one naming a bare enum component' => [
            [
                'Probe' => $probe(['anyOf' => [
                    ['oneOf' => [
                        [
                            'type' => 'object',
                            'required' => ['walrus', 'crane'],
                            'properties' => ['walrus' => ['type' => 'integer'], 'crane' => ['type' => 'string']],
                        ],
                        $walrusObject($ref('Coral')),
                    ]],
                    $stringList,
                ]]),
                'Coral' => $coral,
            ],
            [
                '{"fox":{"walrus":"zzq"}}' => false,
                '{"fox":{"walrus":7}}' => false,
                '{"fox":{"walrus":-16}}' => true,
                // Only the first member matches: the built first class was judged against the second
                // member's spelling, whose `required: [walrus]` alone it met.
                '{"fox":{"walrus":7,"crane":"c"}}' => true,
                '{"fox":{"walrus":-10,"crane":"c"}}' => false,
                '{"fox":["x"]}' => true,
                '{"fox":[1]}' => false,
            ],
        ];
        yield 'a flat union of the same two objects beside an array member' => [
            [
                'Probe' => $probe(['oneOf' => [
                    [
                        'type' => 'object',
                        'required' => ['walrus', 'crane'],
                        'properties' => ['walrus' => ['type' => 'integer'], 'crane' => ['type' => 'string']],
                    ],
                    $walrusObject($ref('Coral')),
                    $stringList,
                ]]),
                'Coral' => $coral,
            ],
            [
                '{"fox":{"walrus":"zzq"}}' => false,
                '{"fox":{"walrus":7}}' => false,
                '{"fox":{"walrus":-16}}' => true,
                '{"fox":{"walrus":7,"crane":"c"}}' => true,
                '{"fox":{"walrus":-10,"crane":"c"}}' => false,
                '{"fox":["x"]}' => true,
                '{"fox":[1]}' => false,
            ],
        ];
        yield 'an inline object with an inline enum, beside an array member' => [
            ['Probe' => $probe(['anyOf' => [
                ['type' => 'array'],
                ['type' => 'number'],
                ['type' => 'object', 'properties' => ['hue' => ['type' => 'integer', 'enum' => [10]]]],
            ]])],
            ['{"fox":{"hue":-20}}' => false, '{"fox":{"hue":10}}' => true, '{"fox":2.5}' => true, '{"fox":[1]}' => true],
        ];
        yield 'the same without the array member' => [
            ['Probe' => $probe(['anyOf' => [
                ['type' => 'number'],
                ['type' => 'object', 'properties' => ['hue' => ['type' => 'integer', 'enum' => [10]]]],
            ]])],
            ['{"fox":{"hue":-20}}' => false, '{"fox":{"hue":10}}' => true, '{"fox":3}' => true],
        ];
        yield 'an allOf of a $ref and an object, beside an array member' => [
            [
                'Probe' => $probe(['anyOf' => [
                    ['type' => 'array'],
                    ['allOf' => [$ref('Circle'), ['type' => 'object', 'properties' => ['tail' => ['type' => 'boolean']]]]],
                ]]),
                'Circle' => $stringCircle,
            ],
            [
                '{"fox":{"hue":null}}' => false,
                '{"fox":{"tail":3}}' => false,
                '{"fox":{"hue":"a","tail":true}}' => true,
                '{"fox":[1]}' => true,
            ],
        ];
        yield 'an inline object requiring a name, beside an array member' => [
            ['Probe' => $probe(['anyOf' => [
                ['type' => 'object', 'properties' => ['cat' => ['type' => 'string', 'maxLength' => 1], 'dog' => ['type' => 'integer']], 'required' => ['dog']],
                ['type' => 'array'],
            ]])],
            ['{"fox":{"cat":"g","dog":1}}' => true, '{"fox":{"cat":"g"}}' => false, '{"fox":{"cat":"ga","dog":1}}' => false, '{"fox":[1]}' => true],
            [
                // Symfony holds the object in the `array` member, beside which the class is not checked.
                'symfony' => ['{"fox":{"cat":"g"}}' => null, '{"fox":{"cat":"ga","dog":1}}' => null],
            ],
        ];
        yield 'an empty list against a class beside a list member that refuses it' => [
            [
                'Probe' => $probe(['anyOf' => [['type' => 'array', 'minItems' => 1], $ref('Circle')]]),
                'Circle' => ['type' => 'object'] + $stringCircle,
            ],
            ['{"fox":[]}' => false, '{"fox":{}}' => true, '{"fox":[1]}' => true, '{"fox":{"hue":"a"}}' => true],
            [
                // The serializer builds `[]` into the class member; whether it does depends on its release.
                'symfony' => ['{"fox":[]}' => null],
                // The hydrator holds `{}` as the empty array, which the list member's `minItems` refuses.
                'yii3' => ['{"fox":{}}' => false],
            ],
        ];
        yield 'an empty list beside a number member' => [
            ['Probe' => $probe(['anyOf' => [['type' => 'array', 'minItems' => 1], ['type' => 'number']]])],
            ['{"fox":[]}' => false, '{"fox":[1]}' => true, '{"fox":2}' => true],
        ];
        yield 'a list against an object inside allOf, beside a list member' => [
            ['Probe' => $probe(['anyOf' => [
                ['type' => 'array', 'items' => ['type' => 'string', 'enum' => ['red']]],
                ['allOf' => [['type' => 'object']]],
            ]])],
            ['{"fox":["zzq"]}' => false, '{"fox":[[2]]}' => false, '{"fox":["red"]}' => true, '{"fox":{"a":1}}' => true, '{"fox":{}}' => true],
        ];
        yield 'a list against a plain object member, beside a list member' => [
            ['Probe' => $probe(['anyOf' => [
                ['type' => 'array', 'items' => ['type' => 'string', 'enum' => ['red']]],
                ['type' => 'object'],
            ]])],
            ['{"fox":["zzq"]}' => false, '{"fox":["red"]}' => true, '{"fox":{}}' => true],
        ];

        $shape = static fn(string $own): array => [
            'type' => 'object',
            'required' => ['kind'],
            'properties' => ['kind' => ['type' => 'string'], $own => ['type' => 'number']],
        ];
        $discriminated = [
            'oneOf' => [$ref('Circle'), $ref('Square')],
            'discriminator' => [
                'propertyName' => 'kind',
                'mapping' => ['circle' => '#/components/schemas/Circle', 'square' => '#/components/schemas/Square'],
            ],
        ];
        yield 'an inline discriminator over members that overlap' => [
            [
                'Probe' => ['type' => 'object', 'properties' => ['left' => $discriminated]],
                'Circle' => $shape('radius'),
                'Square' => $shape('side'),
            ],
            [
                '{"left":{"kind":"square","side":2}}' => true,
                '{"left":{"kind":"square","radius":1}}' => true,
                '{"left":{"kind":"circle","radius":1}}' => true,
                '{"left":{"kind":"circle","radius":"x"}}' => false,
                '{"left":{"kind":"tri"}}' => false,
            ],
        ];
        yield 'a member two discriminated unions share' => [
            [
                'Probe' => ['type' => 'object', 'properties' => [
                    'left' => $ref('ShapeA'),
                    'right' => $ref('ShapeB'),
                    'many' => ['type' => 'array', 'items' => $ref('ShapeA')],
                ]],
                'ShapeA' => $discriminated,
                'ShapeB' => $discriminated,
                'Circle' => $shape('radius'),
                'Square' => $shape('side'),
            ],
            [
                '{"left":{"kind":"circle","radius":1}}' => true,
                '{"right":{"kind":"square","side":1}}' => true,
                '{"many":[{"kind":"circle","radius":1},{"kind":"square","side":2}]}' => true,
                '{"left":{"kind":"circle","radius":"x"}}' => false,
                '{"many":[{"kind":"circle","radius":"x"}]}' => false,
                '{"left":{"kind":"tri"}}' => false,
            ],
            [],
            // laravel-data refuses to generate it: a member extends its morph base, and has one parent.
            [GenerationMode::LaravelData],
        ];
        yield 'a member of one discriminated union' => [
            [
                'Probe' => ['type' => 'object', 'properties' => ['left' => $ref('ShapeA')]],
                'ShapeA' => $discriminated,
                'Circle' => $shape('radius'),
                'Square' => $shape('side'),
            ],
            ['{"left":{"kind":"circle","radius":1}}' => true, '{"left":{"kind":"square","radius":1}}' => true, '{"left":{"kind":"circle","radius":"x"}}' => false, '{"left":{"kind":"tri"}}' => false],
        ];
    }

    /**
     * @return iterable<string, array{0: string, 1: array<string, array<string, mixed>>, 2: array<string, bool|null>, 3?: array<string, array<string, bool|null>>}>
     */
    public static function unionContainerConstraintProvider(): iterable
    {
        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];
        $probe = static fn(array $properties): array => ['type' => 'object', 'properties' => $properties];

        // A numeric branch beside a date branch and an array-typed member keeps its enum and bounds:
        // yii3 read the refused number as a Unix timestamp. The controls — no array member — already did.
        yield 'a numeric branch beside a date and an array-typed member' => [
            '3.1.0',
            [
                'Probe' => $probe([
                    'raven' => ['anyOf' => [['type' => 'number', 'enum' => [3]], ['type' => 'string', 'format' => 'date'], ['type' => 'object']]],
                    'heron' => ['anyOf' => [['type' => 'integer', 'minimum' => 3], ['type' => 'string', 'format' => 'date'], ['type' => 'object']]],
                    'egret' => ['anyOf' => [['type' => 'number', 'minimum' => 3], ['type' => 'string', 'format' => 'date-time'], ['type' => 'object']]],
                    'stork' => ['anyOf' => [['type' => 'number', 'enum' => [3]], ['type' => 'string', 'format' => 'date'], ['type' => 'array', 'items' => ['type' => 'string']]]],
                    'crane' => ['oneOf' => [['type' => 'string', 'format' => 'date'], ['type' => 'number', 'enum' => [5.5]], ['type' => 'object']]],
                    'plain' => ['anyOf' => [['type' => 'number', 'enum' => [3]], ['type' => 'string', 'format' => 'date']]],
                ]),
            ],
            [
                '{"raven":3}' => true,
                '{"raven":4}' => false,
                '{"raven":1}' => false,
                '{"raven":"2024-01-02"}' => true,
                '{"raven":"abc"}' => false,
                '{"heron":4}' => true,
                '{"heron":1}' => false,
                '{"egret":1.5}' => false,
                '{"egret":"2024-01-02T10:00:00+00:00"}' => true,
                '{"stork":["a"]}' => true,
                '{"stork":4}' => false,
                '{"stork":3}' => true,
                '{"crane":11}' => false,
                '{"crane":"2024-01-02"}' => true,
                '{"plain":4}' => false,
                '{"plain":3}' => true,
            ],
        ];

        // The controls of the next case: an integer branch's `maximum` beside a date and a boolean
        // member is carried by the raw check, and without the boolean member `#[ToString]` keeps the
        // integer from becoming a timestamp date.
        yield 'an integer branch beside a date: the carried bound and the guarded union' => [
            '3.0.3',
            [
                'Probe' => $probe([
                    'lemur' => ['oneOf' => [['type' => 'boolean'], ['type' => 'integer', 'maximum' => 5], ['type' => 'string', 'format' => 'date']]],
                    'otter' => ['oneOf' => [['type' => 'integer', 'multipleOf' => 5], ['type' => 'string', 'format' => 'date']]],
                ]),
            ],
            [
                '{"lemur":101}' => false,
                '{"lemur":5}' => true,
                '{"lemur":true}' => true,
                '{"lemur":"2024-01-02"}' => true,
                '{"otter":101}' => false,
                '{"otter":10}' => true,
                '{"otter":"2024-01-02"}' => true,
            ],
        ];

        // An integer branch beside a date and a boolean member keeps its `multipleOf` and its 3.0
        // `exclusiveMinimum: true` / `exclusiveMaximum: true` bounds: no `#[ToString]` guards that
        // union, yii3 read the refused integer as a Unix timestamp, and the raw check carried neither.
        yield 'an integer branch beside a date and a boolean: multipleOf and the 3.0 exclusive bounds' => [
            '3.0.3',
            [
                'Probe' => $probe([
                    'lemur' => ['oneOf' => [['type' => 'boolean'], ['type' => 'integer', 'multipleOf' => 5], ['type' => 'string', 'format' => 'date']]],
                    'otter' => ['oneOf' => [['type' => 'boolean'], ['type' => 'integer', 'minimum' => 5, 'exclusiveMinimum' => true], ['type' => 'string', 'format' => 'date']]],
                    'marten' => ['oneOf' => [['type' => 'boolean'], ['type' => 'integer', 'maximum' => 5, 'exclusiveMaximum' => true], ['type' => 'string', 'format' => 'date']]],
                    'badger' => ['oneOf' => [['type' => 'boolean'], ['type' => 'integer', 'multipleOf' => 2.5], ['type' => 'string', 'format' => 'date']]],
                ]),
            ],
            [
                '{"lemur":101}' => false,
                '{"lemur":10}' => true,
                '{"lemur":10.0}' => true,
                '{"lemur":true}' => true,
                '{"lemur":"2024-01-02"}' => true,
                '{"otter":3}' => false,
                '{"otter":5}' => false,
                '{"otter":6}' => true,
                '{"otter":false}' => true,
                '{"otter":"2024-01-02"}' => true,
                '{"marten":5}' => false,
                '{"marten":7}' => false,
                '{"marten":4}' => true,
                '{"marten":"2024-01-02"}' => true,
                '{"badger":5}' => true,
                '{"badger":7}' => false,
                '{"badger":"2024-01-02"}' => true,
            ],
            // Whether the serializer takes a whole float for `int` depends on its version.
            ['symfony' => ['{"lemur":10.0}' => null]],
        ];

        // The integer member beside a date may sit one level down — in a nested `anyOf` / `oneOf`, or
        // asserted through an `allOf`. yii3's raw check found only a direct branch, carried a bare
        // integer rule, and `#[ToDateTime]` read the refused integer as a timestamp date. `flat` is
        // the control that already refused.
        yield 'a nested integer member beside a date and a boolean' => [
            '3.1.0',
            [
                'Probe' => $probe([
                    'flat' => ['anyOf' => [['type' => 'string', 'format' => 'date'], ['type' => 'integer', 'maximum' => -30], ['type' => 'boolean']]],
                    'nested' => ['anyOf' => [['type' => 'string', 'format' => 'date'], ['anyOf' => [['type' => 'integer', 'maximum' => -30], ['type' => 'boolean']]]]],
                    'divided' => ['anyOf' => [['type' => 'string', 'format' => 'date'], ['oneOf' => [['type' => 'integer', 'multipleOf' => 5], ['type' => 'boolean']]]]],
                    'asserted' => ['anyOf' => [['type' => 'string', 'format' => 'date'], ['allOf' => [['type' => 'integer', 'maximum' => -30]]], ['type' => 'boolean']]],
                ]),
            ],
            [
                '{"flat":-25}' => false,
                '{"flat":-31}' => true,
                '{"nested":-25}' => false,
                '{"nested":-31}' => true,
                '{"nested":true}' => true,
                '{"nested":"2024-01-02"}' => true,
                '{"divided":-36}' => false,
                '{"divided":-35}' => true,
                '{"divided":"2024-01-02"}' => true,
                '{"asserted":-25}' => false,
                '{"asserted":-31}' => true,
                '{"asserted":false}' => true,
            ],
        ];

        // The 3.0 `exclusiveMinimum: true` of a nested integer member is the strict comparison.
        yield 'a nested integer member beside a date: the 3.0 exclusive bound' => [
            '3.0.3',
            [
                'Probe' => $probe([
                    'nested' => ['anyOf' => [['type' => 'string', 'format' => 'date'], ['anyOf' => [['type' => 'integer', 'minimum' => 5, 'exclusiveMinimum' => true], ['type' => 'boolean']]]]],
                ]),
            ],
            [
                '{"nested":5}' => false,
                '{"nested":3}' => false,
                '{"nested":6}' => true,
                '{"nested":true}' => true,
            ],
        ];

        // The items of a list of a `$ref` beside null are checked, as the map form and the
        // `allOf` + `nullable` items already were.
        $umber = ['type' => 'object', 'properties' => ['kind' => ['type' => 'string', 'enum' => ['Umber']]]];
        $sepia = ['type' => 'object', 'required' => ['cat'], 'properties' => ['cat' => ['type' => 'integer'], 'kind' => ['type' => 'string', 'maxLength' => 2]]];
        yield 'a list of a $ref beside null' => [
            '3.1.0',
            [
                'Umber' => $umber,
                'Sepia' => $sepia,
                'Probe' => $probe([
                    'ocelot' => ['type' => 'array', 'items' => ['oneOf' => [$ref('Umber'), ['type' => 'null']]]],
                    'margay' => ['type' => 'array', 'items' => ['anyOf' => [$ref('Sepia'), ['type' => 'null']]]],
                    'serval' => ['type' => 'object', 'additionalProperties' => ['oneOf' => [$ref('Umber'), ['type' => 'null']]]],
                ]),
            ],
            [
                '{"ocelot":[{"kind":"Saffron"}]}' => false,
                // Symfony 7.4.10 builds a scalar item into a requirement-free class (support matrix: "a
                // non-object ITEM of a list or map of DTOs"); a newer serializer refuses it.
                '{"ocelot":[5]}' => null,
                '{"ocelot":["x"]}' => null,
                '{"margay":[5]}' => false,
                '{"ocelot":[null]}' => true,
                '{"ocelot":[{"kind":"Umber"},null]}' => true,
                '{"ocelot":[]}' => true,
                '{"margay":[{}]}' => false,
                '{"margay":[{"cat":1,"kind":"abc"}]}' => false,
                '{"margay":[{"cat":1,"kind":"ab"}]}' => true,
                '{"serval":{"a":{"kind":"Saffron"}}}' => false,
                '{"serval":{"a":null}}' => true,
                '{"serval":{"a":{"kind":"Umber"}}}' => true,
            ],
            // README.support-matrix "a `null` VALUE of such a map": laravel-data's typed map value has no
            // null case. A list item is held for the interpreter since 3.0 and takes its null.
            ['laravel-data' => [
                '{"serval":{"a":null}}' => false,
            ]],
        ];
        // The same items behind a list component named beside a sibling keyword, the items a
        // discriminated union: yii3 held them as decoded arrays and checked none. The bare reference
        // and the inline list already were.
        $jade = ['oneOf' => [$ref('Umber'), $ref('Saffron')], 'discriminator' => ['propertyName' => 'kind']];
        yield 'a list component of a nullable union, beside a sibling keyword' => [
            '3.1.0',
            [
                'Umber' => ['type' => 'object', 'required' => ['kind'], 'properties' => ['kind' => ['type' => 'string', 'enum' => ['Umber']], 'cat' => ['type' => 'integer']]],
                'Saffron' => ['type' => 'object', 'required' => ['kind'], 'properties' => ['kind' => ['type' => 'string', 'enum' => ['Saffron']], 'egret' => ['type' => 'string', 'maxLength' => 0]]],
                'Jade' => $jade,
                'Ivory' => ['type' => 'array', 'items' => ['oneOf' => [$ref('Jade'), ['type' => 'null']]], 'minItems' => 1],
                'Probe' => $probe([
                    'ocelot' => $ref('Ivory') + ['maxItems' => 2],
                    'bare' => $ref('Ivory'),
                    'inline' => ['type' => 'array', 'items' => ['oneOf' => [$ref('Jade'), ['type' => 'null']]]],
                ]),
            ],
            [
                '{"ocelot":[{"kind":"Saffron","egret":"f"}]}' => false,
                '{"ocelot":[{"kind":"Saffron","egret":""}]}' => true,
                '{"ocelot":[{"kind":"Umber","cat":"x"}]}' => false,
                '{"ocelot":[{"kind":"Teal"}]}' => false,
                '{"ocelot":[null]}' => true,
                '{"ocelot":[]}' => false,
                '{"ocelot":[null,null,null]}' => false,
                '{"bare":[{"kind":"Saffron","egret":"f"}]}' => false,
                '{"bare":[{"kind":"Umber","cat":1}]}' => true,
                '{"inline":[{"kind":"Saffron","egret":"f"}]}' => false,
                '{"inline":[null]}' => true,
            ],
            // Support matrix: "a `null` ITEM of a nullable list of DTOs" — `DataCollectionOf` has no null case.
            ['laravel-data' => ['{"ocelot":[null]}' => false, '{"inline":[null]}' => false]],
        ];
        yield 'a list of an allOf $ref, nullable' => [
            '3.0.3',
            [
                'Umber' => $umber,
                'Probe' => $probe(['ocelot' => ['type' => 'array', 'items' => ['allOf' => [$ref('Umber')], 'nullable' => true]]]),
            ],
            [
                '{"ocelot":[{"kind":"Saffron"}]}' => false,
                '{"ocelot":[null]}' => true,
                '{"ocelot":[{"kind":"Umber"}]}' => true,
            ],
        ];

        // A null item of a scalar list or map branch beside a scalar branch is refused: inside `All`
        // symfony's `Type` takes null for valid.
        yield 'a null item of a scalar container branch' => [
            '3.1.0',
            [
                'Probe' => $probe([
                    'raven' => ['anyOf' => [['type' => 'array', 'items' => ['type' => 'boolean']], ['type' => 'string']]],
                    'heron' => ['anyOf' => [['type' => 'array', 'items' => ['type' => 'integer']], ['type' => 'string']]],
                    'egret' => ['anyOf' => [['type' => 'array', 'items' => ['type' => 'boolean']], ['type' => 'integer']]],
                    'stork' => ['anyOf' => [['type' => 'object', 'additionalProperties' => ['type' => 'boolean']], ['type' => 'string']]],
                    'crane' => ['anyOf' => [['type' => 'array', 'items' => ['type' => ['boolean', 'null']]], ['type' => 'string']]],
                ]),
            ],
            [
                '{"raven":[null]}' => false,
                '{"raven":[true]}' => true,
                '{"raven":"a"}' => true,
                '{"raven":[1]}' => false,
                '{"heron":[null]}' => false,
                '{"heron":[1]}' => true,
                '{"egret":[null]}' => false,
                '{"egret":[false]}' => true,
                '{"egret":2}' => true,
                '{"stork":{"a":null}}' => false,
                '{"stork":{"a":true}}' => true,
                '{"crane":[null]}' => true,
                '{"crane":[true]}' => true,
            ],
        ];
        yield 'a null item of a scalar container branch, 3.0 nullable items' => [
            '3.0.3',
            [
                'Probe' => $probe([
                    'raven' => ['anyOf' => [['type' => 'array', 'items' => ['type' => 'boolean', 'nullable' => true]], ['type' => 'string']]],
                    'heron' => ['anyOf' => [['type' => 'array', 'items' => ['type' => 'boolean']], ['type' => 'string']]],
                ]),
            ],
            [
                '{"raven":[null]}' => true,
                '{"raven":[true]}' => true,
                '{"raven":[1]}' => false,
                '{"heron":[null]}' => false,
            ],
        ];

        // A container branch of a property-level union whose items `$ref` a union component is held
        // raw, so its items are checked against the component's schema, not its class.
        $mauve = ['type' => 'object', 'properties' => ['kind' => ['type' => 'string'], 'ferret' => ['type' => 'string', 'pattern' => '^[a-c0-4]*$']]];
        $sienna = ['type' => 'object', 'required' => ['kind', 'plover'], 'properties' => ['kind' => ['enum' => ['square']], 'plover' => ['type' => 'boolean']]];
        $azure = [
            'anyOf' => [$ref('Mauve'), $ref('Sienna')],
            'discriminator' => ['propertyName' => 'kind', 'mapping' => ['circle' => '#/components/schemas/Mauve', 'square' => '#/components/schemas/Sienna']],
        ];
        $nullableAzure = ['oneOf' => [$ref('Azure'), ['type' => 'null']]];
        yield 'a container branch of $refs to a union component' => [
            '3.1.0',
            [
                'Mauve' => $mauve,
                'Sienna' => $sienna,
                'Azure' => $azure,
                'Amber' => ['oneOf' => [['type' => 'object', 'additionalProperties' => $nullableAzure], ['type' => 'null']]],
                'Coral' => $ref('Amber'),
                'Probe' => $probe([
                    'named' => $ref('Amber'),
                    'aliased' => $ref('Coral'),
                    'lynx' => ['oneOf' => [['type' => 'object', 'additionalProperties' => $nullableAzure], ['type' => 'null']]],
                    'puma' => ['oneOf' => [['type' => 'object', 'additionalProperties' => $nullableAzure], ['type' => 'string']]],
                    'tiger' => ['oneOf' => [['type' => 'array', 'items' => $nullableAzure], ['type' => 'null']]],
                    'jaguar' => ['oneOf' => [['type' => 'object', 'additionalProperties' => $ref('Azure')], ['type' => 'null']]],
                    'cougar' => ['type' => 'object', 'additionalProperties' => $ref('Azure')],
                    'otter' => ['anyOf' => [['type' => 'object', 'additionalProperties' => $nullableAzure], ['type' => 'array', 'items' => ['type' => 'string']], ['type' => 'integer']]],
                ]),
            ],
            [
                // No tag: the discriminator requires one, whichever member would take the rest.
                '{"lynx":{"ka":{"ferret":"010a11"}}}' => false,
                '{"named":{"ka":{"kind":"circle","ferret":"01"}}}' => true,
                '{"named":{"ka":{"kind":"circle","ferret":"zz"}}}' => false,
                '{"named":null}' => true,
                '{"named":{"ka":null}}' => true,
                '{"aliased":{"ka":{"kind":"circle","ferret":"01"}}}' => true,
                '{"aliased":{"ka":{"kind":"circle","ferret":"zz"}}}' => false,
                '{"lynx":{"ka":{"kind":"circle","ferret":"01"}}}' => true,
                '{"lynx":{"ka":{"kind":"circle","ferret":"zz"}}}' => false,
                '{"lynx":{"ka":null}}' => true,
                '{"lynx":null}' => true,
                '{"puma":{"ka":{"kind":"circle","ferret":"01"}}}' => true,
                '{"puma":{"ka":{"kind":"circle","ferret":"zz"}}}' => false,
                '{"puma":"a"}' => true,
                '{"tiger":[{"kind":"circle","ferret":"01"}]}' => true,
                '{"tiger":[{"kind":"circle","ferret":"zz"}]}' => false,
                '{"tiger":[null]}' => true,
                '{"jaguar":{"ka":{"kind":"circle","ferret":"01"}}}' => true,
                '{"jaguar":{"ka":{"kind":"circle","ferret":"zz"}}}' => false,
                '{"jaguar":{"ka":{"kind":"square","plover":true}}}' => true,
                '{"cougar":{"ka":{"kind":"circle","ferret":"zz"}}}' => false,
                '{"cougar":{"ka":{"kind":"circle","ferret":"01"}}}' => true,
                '{"otter":{"ka":{"kind":"circle","ferret":"01"}}}' => true,
                '{"otter":{"ka":{"kind":"circle","ferret":"zz"}}}' => false,
                '{"otter":["a"]}' => true,
                '{"otter":3}' => true,
            ],
            // `lynx` and `tiger` are the map and list of `Azure` items beside null that `type: [object |
            // array, "null"]` spells, and laravel-data builds each item through `#[DataCollectionOf]`:
            // README.support-matrix, "a `null` ITEM of a nullable list of DTOs … a discriminated union's
            // included" — the generated guard refuses the null, as for the plain `{type: array, items:
            // {oneOf: [{$ref: Azure}, {type: null}]}}`. Held decoded behind the null union, it was judged.
            ['laravel-data' => ['{"lynx":{"ka":null}}' => null, '{"tiger":[null]}' => null, '{"named":{"ka":null}}' => null]],
        ];
    }

    /**
     * @return iterable<string, array{0: string, 1: array<string, array<string, mixed>>, 2: array<string, bool>, 3?: array<string, array<string, bool|null>>}>
     */
    public static function rendererShapeProvider(): iterable
    {
        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];
        $probe = static fn(array $properties): array => ['type' => 'object', 'properties' => $properties];

        // An annotated reference to a 3.0 nullable alias (`{allOf: [$ref Core], nullable}`) admits null in
        // both spellings: `{$ref, description}` — which the normalizer writes as the wrapper — and the
        // wrapper itself. The wrapped spelling put the alias's null on the member, where no reader saw it.
        yield 'an annotated reference to a nullable alias' => [
            '3.0.3',
            [
                'Core' => ['type' => 'string', 'enum' => ['violet', 'cyan']],
                'Shade' => ['allOf' => [$ref('Core')], 'nullable' => true],
                'Probe' => $probe([
                    'bare' => $ref('Shade') + ['description' => 'A shade.', 'default' => 'cyan'],
                    'wrapped' => ['allOf' => [$ref('Shade')], 'description' => 'A shade.'],
                ]),
            ],
            [
                '{"bare":null}' => true,
                '{"bare":"violet"}' => true,
                '{"bare":"red"}' => false,
                '{"wrapped":null}' => true,
                '{"wrapped":"cyan"}' => true,
                '{"wrapped":"red"}' => false,
            ],
        ];

        // A union member written as an `allOf` of a type and a bound: the member is that type.
        $shortString = ['allOf' => [['type' => 'string'], ['maxLength' => 3]]];
        yield 'a multi-part allOf as the one union member' => [
            '3.0.3',
            ['Probe' => $probe(['zebu' => ['anyOf' => [$shortString]], 'lynx' => ['oneOf' => [$shortString]], 'panda' => $shortString])],
            [
                '{"zebu":true}' => false,
                '{"lynx":true}' => false,
                '{"zebu":2.5}' => false,
                '{"zebu":{"zz":1}}' => false,
                '{"panda":true}' => false,
                '{"zebu":"ab"}' => true,
                '{"lynx":"ab"}' => true,
                '{"zebu":"abcd"}' => false,
                '{}' => true,
            ],
        ];
        yield 'a multi-part allOf as the one union member, a format beside the type' => [
            '3.1.0',
            ['Probe' => $probe([
                'panda' => ['anyOf' => [['allOf' => [['format' => 'int64'], ['type' => 'integer']]]]],
                'tern' => ['type' => 'object', 'properties' => ['crane' => ['anyOf' => [['allOf' => [['format' => 'email'], ['type' => 'string']]]]]]],
            ])],
            [
                '{"panda":2.5}' => false,
                '{"panda":3}' => true,
                '{"tern":{"crane":{"zz":1}}}' => false,
                '{"tern":{"crane":"a@b.io"}}' => true,
            ],
        ];

        // An enum member beside a class and a scalar: the enum's backing value is a member too.
        $vole = ['type' => 'object', 'properties' => ['vole' => ['type' => 'string']]];
        $eight = ['type' => 'integer', 'enum' => [8]];
        yield 'an enum member beside a class and a scalar' => [
            '3.1.0',
            ['Probe' => $probe([
                'panda' => ['oneOf' => [['type' => 'string'], $eight, $vole]],
                'lynx' => ['oneOf' => [['type' => 'string'], $eight]],
                'heron' => ['oneOf' => [$eight, $vole]],
                'ibis' => ['oneOf' => [['type' => 'string'], ['type' => 'integer'], $vole]],
            ])],
            [
                '{"panda":8}' => true,
                '{"panda":9}' => false,
                '{"panda":"x"}' => true,
                '{"panda":{"vole":"a"}}' => true,
                '{"panda":{"vole":1}}' => false,
                '{"lynx":8}' => true,
                '{"heron":8}' => true,
                '{"heron":9}' => false,
                '{"ibis":8}' => true,
            ],
            // A scalar beside a class member is built into the class by older serializer releases —
            // the support matrix row "a scalar for a property typed as a generated class".
            ['symfony' => ['{"panda":9}' => null, '{"heron":9}' => null]],
        ];

        // A `$ref` to a union component of an object and an array: the object branch is checked as the
        // inline spelling's is.
        $kiwiBranch = $ref('Indigo') + ['properties' => ['kiwi' => ['type' => 'number', 'multipleOf' => 2]]];
        $tenBranch = ['type' => 'object', 'properties' => ['zebu' => ['type' => 'integer', 'enum' => [10]]]];
        yield 'a $ref to a union component of an object and an array' => [
            '3.1.0',
            [
                'Indigo' => ['type' => 'object', 'properties' => ['zebu' => ['type' => 'number']]],
                'Scarlet' => ['anyOf' => [$kiwiBranch, ['type' => 'array']]],
                'Ochre' => ['anyOf' => [['type' => 'array'], $tenBranch]],
                'Probe' => $probe([
                    'toucan' => $ref('Scarlet'),
                    'macaw' => ['anyOf' => [$kiwiBranch, ['type' => 'array']]],
                    'robin' => $ref('Ochre'),
                    'lark' => ['anyOf' => [['type' => 'array'], $tenBranch]],
                ]),
            ],
            [
                '{"toucan":{"zebu":{"zz":1}}}' => false,
                '{"toucan":{"zebu":"x"}}' => false,
                '{"toucan":{"kiwi":3}}' => false,
                '{"toucan":{"kiwi":null}}' => false,
                '{"toucan":{"kiwi":4,"zebu":1.5}}' => true,
                '{"toucan":[1,2]}' => true,
                '{"toucan":5}' => false,
                '{"macaw":{"kiwi":3}}' => false,
                '{"macaw":{"kiwi":4}}' => true,
                '{"robin":{"zebu":-20}}' => false,
                '{"robin":{"zebu":10}}' => true,
                '{"robin":[1,2]}' => true,
                '{"lark":{"zebu":-20}}' => false,
                '{"lark":{"zebu":10}}' => true,
            ],
        ];

        // An optional inline object wrapped in `allOf`, sent as null: refused like the bare object.
        foreach (['3.0.3', '3.1.0'] as $version) {
            yield 'an optional allOf-wrapped inline object sent as null, ' . $version => [
                $version,
                [
                    'Fern' => $vole,
                    'Probe' => $probe([
                        'lemur' => ['allOf' => [$vole]],
                        'gibbon' => ['allOf' => [['type' => 'object', 'properties' => []]]],
                        'civet' => $vole,
                        'pine' => $ref('Fern'),
                        'oak' => ['allOf' => [$ref('Fern')]],
                    ]),
                ],
                [
                    '{"lemur":null}' => false,
                    '{"gibbon":null}' => false,
                    '{"civet":null}' => false,
                    '{"pine":null}' => false,
                    '{"oak":null}' => false,
                    '{"lemur":{"vole":"a"}}' => true,
                    '{"lemur":{}}' => true,
                    '{"gibbon":{}}' => true,
                    '{}' => true,
                ],
            ];
        }

        // A list of a discriminated union inside a null or scalar union: the items are the union's.
        $shapeList = ['type' => 'array', 'items' => $ref('Shape')];
        $squareMinusOne = '[{"kind":"square","side":-1}]';
        yield 'a list of a discriminated union inside a null or scalar union' => [
            '3.1.0',
            [
                'Circle' => ['type' => 'object', 'properties' => ['kind' => ['type' => 'string', 'enum' => ['circle']]]],
                'Square' => [
                    'type' => 'object',
                    'properties' => ['kind' => ['type' => 'string', 'enum' => ['square']], 'side' => ['type' => 'number', 'minimum' => 0]],
                    'required' => ['kind'],
                ],
                'Shapes' => $shapeList,
                'Shape' => [
                    'oneOf' => [$ref('Circle'), $ref('Square')],
                    'discriminator' => [
                        'propertyName' => 'kind',
                        'mapping' => ['circle' => '#/components/schemas/Circle', 'square' => '#/components/schemas/Square'],
                    ],
                ],
                'Probe' => $probe([
                    'urchin' => $ref('Shapes'),
                    'quokka' => ['oneOf' => [$shapeList, ['type' => 'null']]],
                    'lynx' => ['oneOf' => [$shapeList, ['type' => 'integer']]],
                    'pika' => ['type' => ['array', 'null'], 'items' => $ref('Shape')],
                ]),
            ],
            [
                '{"quokka":' . $squareMinusOne . '}' => false,
                '{"quokka":[{"kind":"square","side":true}]}' => false,
                '{"quokka":[{"kind":null}]}' => false,
                '{"quokka":[{"kind":"oval"}]}' => false,
                '{"quokka":[{"kind":"square","side":1},{"kind":"circle"}]}' => true,
                '{"quokka":null}' => true,
                '{"lynx":' . $squareMinusOne . '}' => false,
                '{"lynx":[{"kind":"oval"}]}' => false,
                '{"lynx":[{"kind":"circle"}]}' => true,
                '{"lynx":3}' => true,
                '{"pika":' . $squareMinusOne . '}' => false,
                '{"urchin":' . $squareMinusOne . '}' => false,
            ],
        ];

        // A `$ref` union branch to a component that admits null itself: the union admits it too.
        // Beside it the controls — the reference as the whole property, a nullable scalar alias as
        // the branch — already did.
        foreach (['3.0.3' => ['type' => 'object', 'nullable' => true], '3.1.0' => ['type' => ['object', 'null']]] as $version => $nullableObject) {
            yield 'a $ref branch to a nullable object component, ' . $version => [
                $version,
                [
                    'Mauve' => $nullableObject + ['properties' => ['toucan' => ['type' => 'string']], 'required' => ['toucan']],
                    'Tint' => $version === '3.0.3' ? ['type' => 'string', 'nullable' => true] : ['type' => ['string', 'null']],
                    'Probe' => $probe([
                        'kiwi' => ['anyOf' => [$ref('Mauve'), ['type' => 'string']]],
                        'pear' => ['oneOf' => [$ref('Mauve'), ['type' => 'integer']]],
                        'whole' => $ref('Mauve'),
                        'plum' => ['anyOf' => [$ref('Tint'), ['type' => 'integer']]],
                    ]),
                ],
                [
                    '{"kiwi":null}' => true,
                    '{"kiwi":{"toucan":"x"}}' => true,
                    '{"kiwi":"a"}' => true,
                    '{"kiwi":5}' => false,
                    '{"kiwi":{}}' => false,
                    '{"pear":null}' => true,
                    '{"pear":3}' => true,
                    '{"pear":"a"}' => false,
                    '{"whole":null}' => true,
                    '{"plum":null}' => true,
                    '{"plum":true}' => false,
                ],
                // The serializer tries the class member first, and 7.4.10 collects its missing
                // `toucan` under `#[MapRequestPayload]` — README.support-matrix, "a scalar for a
                // property typed as a generated class". Newer releases differ, so unasserted.
                ['symfony' => ['{"kiwi":"a"}' => null, '{"pear":3}' => null]],
            ];
        }

        // An inline object branch beside a `$ref` to a list: the branch checks its properties —
        // an enum and a `$ref` to an enum — as it does beside an inline list.
        yield 'an inline object branch beside a $ref to a list' => [
            '3.0.3',
            [
                'Crate' => ['type' => 'array'],
                'Teal' => ['type' => 'integer', 'enum' => [5, 2]],
                'Probe' => $probe([
                    'bison' => ['oneOf' => [['type' => 'object', 'properties' => ['egret' => ['type' => 'integer', 'enum' => [-18]]]], $ref('Crate')]],
                    'lynx' => ['anyOf' => [$ref('Crate'), ['type' => 'object', 'properties' => ['yak' => $ref('Teal')]]]],
                    'heron' => ['oneOf' => [['type' => 'object', 'properties' => ['egret' => ['type' => 'integer', 'enum' => [-18]]]], ['type' => 'array']]],
                    // A branch with a `required` of its own keeps the enums of its properties.
                    'okapi' => ['anyOf' => [
                        ['type' => 'object', 'required' => ['zz'], 'properties' => ['egret' => ['type' => 'integer', 'enum' => [-18]], 'yak' => $ref('Teal'), 'zz' => ['type' => 'integer']]],
                        $ref('Crate'),
                    ]],
                ]),
            ],
            [
                '{"bison":{"egret":-84}}' => false,
                '{"bison":{"egret":-18}}' => true,
                '{"bison":[1,2]}' => true,
                '{"bison":5}' => false,
                '{"lynx":{"yak":true}}' => false,
                '{"lynx":{"yak":7}}' => false,
                '{"lynx":{"yak":5}}' => true,
                '{"lynx":[]}' => true,
                '{"heron":{"egret":-84}}' => false,
                '{"heron":{"egret":-18}}' => true,
                '{"okapi":{"zz":1,"egret":-84}}' => false,
                '{"okapi":{"zz":1,"yak":7}}' => false,
                '{"okapi":[1]}' => true,
            ],
        ];

        // A list item or map value that is a bare `$ref` to a component admitting null admits null
        // too — directly, through an alias, and for a free-form object or a map component. The
        // controls — the reference as the whole property, a nullable scalar item, the null spelled on
        // the item — already did.
        foreach (['3.0.3' => ['type' => 'object', 'nullable' => true], '3.1.0' => ['type' => ['object', 'null']]] as $version => $nullableObject) {
            yield 'a container of $refs to a nullable component, ' . $version => [
                $version,
                [
                    'Crate' => $nullableObject + ['properties' => ['lid' => ['type' => 'string']]],
                    'Azure' => $ref('Crate'),
                    'Loose' => $nullableObject,
                    'Hue' => $nullableObject + ['additionalProperties' => ['type' => 'string']],
                    'Word' => $version === '3.0.3' ? ['type' => 'string', 'nullable' => true] : ['type' => ['string', 'null']],
                    'Probe' => $probe([
                        'boxes' => ['type' => 'array', 'items' => $ref('Crate')],
                        'bag' => ['type' => 'object', 'additionalProperties' => $ref('Crate')],
                        'many' => ['type' => 'array', 'items' => $ref('Azure')],
                        'loose' => ['type' => 'array', 'items' => $ref('Loose')],
                        'maps' => ['type' => 'array', 'items' => $ref('Hue')],
                        'tags' => ['type' => 'array', 'items' => $ref('Word')],
                        'box' => $ref('Crate'),
                        'one' => $ref('Azure'),
                        'spelled' => ['type' => 'array', 'items' => $ref('Crate') + ['nullable' => true]],
                    ]),
                ],
                [
                    '{"boxes":[null]}' => true,
                    '{"boxes":[{"lid":"a"},null]}' => true,
                    '{"boxes":[{"lid":1}]}' => false,
                    '{"bag":{"k":null}}' => true,
                    '{"bag":{"k":{"lid":"a"}}}' => true,
                    '{"bag":{"k":{"lid":1}}}' => false,
                    '{"many":[null]}' => true,
                    '{"many":[{"lid":"a"}]}' => true,
                    '{"many":[{"lid":1}]}' => false,
                    '{"loose":[null]}' => true,
                    '{"loose":[{"x":1}]}' => true,
                    '{"loose":[5]}' => false,
                    '{"maps":[null]}' => true,
                    '{"maps":[{"a":"b"}]}' => true,
                    '{"maps":[{"a":1}]}' => false,
                    '{"tags":[null,"a"]}' => true,
                    '{"tags":[1]}' => false,
                    '{"box":null}' => true,
                    '{"one":null}' => true,
                    '{"spelled":[null]}' => true,
                    '{"spelled":[{"lid":1}]}' => false,
                ],
                // README.support-matrix "a `null` ITEM of a nullable list of DTOs": laravel-data's
                // `#[DataCollectionOf]` built the null into an empty `Crate`, written back as `{}`.
                ['laravel-data' => [
                    '{"boxes":[null]}' => false,
                    '{"boxes":[{"lid":"a"},null]}' => false,
                    '{"bag":{"k":null}}' => false,
                    '{"many":[null]}' => false,
                    // 3.0 reads `{$ref, nullable}` as the `allOf` idiom, held decoded: its null is accepted.
                    // In 3.1 `nullable` is no keyword, and the item is the plain reference again.
                    ...($version === '3.1.0' ? ['{"spelled":[null]}' => false] : []),
                ]],
            ];
        }

        // A map value that is a union of a free-form object, alone or beside null, is an object —
        // not the items-less list a bare `array` stands for. The controls — the plain object value,
        // the `allOf` of it, the union as a list item — already were.
        yield 'a map value that is a union of a free-form object' => [
            '3.1.0',
            [
                'Probe' => $probe([
                    'bag' => ['type' => 'object', 'additionalProperties' => ['anyOf' => [['type' => 'object']]]],
                    'm1' => ['type' => 'object', 'additionalProperties' => ['oneOf' => [['type' => 'object']]]],
                    'm3' => ['type' => 'object', 'additionalProperties' => ['anyOf' => [['type' => 'object'], ['type' => 'null']]]],
                    'plain' => ['type' => 'object', 'additionalProperties' => ['type' => 'object']],
                    'wrapped' => ['type' => 'object', 'additionalProperties' => ['allOf' => [['type' => 'object']]]],
                    'list' => ['type' => 'array', 'items' => ['anyOf' => [['type' => 'object']]]],
                    'whole' => ['anyOf' => [['type' => 'object']]],
                ]),
            ],
            [
                '{"bag":{"k":{"x":1}}}' => true,
                '{"bag":{"k":{}}}' => true,
                '{"bag":{"k":5}}' => false,
                '{"bag":{"k":null}}' => false,
                '{"m1":{"k":{"x":1}}}' => true,
                '{"m1":{"k":"a"}}' => false,
                '{"m3":{"k":{"x":1}}}' => true,
                '{"m3":{"k":null}}' => true,
                '{"m3":{"k":"a"}}' => false,
                '{"plain":{"k":{"x":1}}}' => true,
                '{"wrapped":{"k":{"x":1}}}' => true,
                '{"list":[{"x":1}]}' => true,
                '{"plain":{"k":{}}}' => true,
                '{"list":[{}]}' => true,
                '{"whole":{}}' => true,
                '{"list":[5]}' => false,
            ],
        ];
        // A list of a scalar UNION component wrapped in a one-branch `anyOf`, an `allOf`, or a `oneOf`
        // beside null was typed `array<Spoke>` — a class never written. Symfony refused every list at
        // deserialization (`must be one of "Spoke[]"`), runtime died on `unknown type "Spoke"` for the
        // `allOf`. The bare list (`wagon`) and a list of a scalar ALIAS (`raft`) already worked.
        $spokes = ['type' => 'array', 'items' => $ref('Spoke')];
        yield 'a wrapped list of a scalar union component' => [
            '3.1.0',
            [
                'Probe' => $probe([
                    'wagon' => $spokes,
                    'cart' => ['anyOf' => [$spokes]],
                    'sled' => ['allOf' => [$spokes]],
                    'barge' => ['oneOf' => [$spokes, ['type' => 'null']]],
                    'raft' => ['anyOf' => [['type' => 'array', 'items' => $ref('Plank')]]],
                ]),
                'Spoke' => ['oneOf' => [['type' => 'string'], ['type' => 'integer']]],
                'Plank' => ['type' => 'string'],
            ],
            [
                '{"wagon":["a",3]}' => true,
                '{"wagon":[true]}' => false,
                '{"cart":["a",3]}' => true,
                '{"cart":[true]}' => false,
                '{"sled":["a",3]}' => true,
                '{"sled":[true]}' => false,
                '{"barge":["a",3]}' => true,
                '{"barge":null}' => true,
                '{"barge":[true]}' => false,
                '{"raft":["a"]}' => true,
                '{"raft":[3]}' => false,
            ],
        ];
        // The same for a MAP of a scalar union component: wrapped in a one-member `allOf`, its values
        // were typed `array<string, Spoke>` — a class never written. Runtime refused to load the DTO,
        // the other modes named the missing class. The bare map (`hamper`) already worked.
        $spokeMap = ['type' => 'object', 'additionalProperties' => $ref('Spoke')];
        yield 'a wrapped map of a scalar union component' => [
            '3.1.0',
            [
                'Probe' => $probe([
                    'hamper' => $spokeMap,
                    'crate' => ['allOf' => [$spokeMap]],
                    'chest' => ['allOf' => [['allOf' => [$spokeMap]]]],
                ]),
                'Spoke' => ['oneOf' => [['type' => 'string'], ['type' => 'integer']]],
            ],
            [
                '{"hamper":{"a":"x","b":3}}' => true,
                '{"hamper":{"a":true}}' => false,
                '{"crate":{"a":"x","b":3}}' => true,
                '{"crate":{"a":true}}' => false,
                '{"chest":{"a":"x","b":3}}' => true,
                '{"chest":{"a":true}}' => false,
            ],
        ];
    }

    /**
     * @return iterable<string, array{array<string, mixed>, array<string, bool|null>}>
     */
    public static function inlineAllOfBranchOfArrayHeldUnionProvider(): iterable
    {
        $spec = static fn(array $properties, array $components = []): array => [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => ['Probe' => ['type' => 'object', 'properties' => $properties]] + $components],
        ];
        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];
        $indigo = ['Indigo' => ['type' => 'string']];
        $crimson = ['Crimson' => ['type' => 'integer', 'multipleOf' => 5, 'enum' => [0, -20, -10]]];
        $craneBranch = ['type' => 'object', 'allOf' => [['type' => 'object', 'properties' => ['crane' => ['type' => 'string']], 'required' => ['crane']]]];
        $ravenBranch = ['type' => 'object', 'allOf' => [['type' => 'object', 'properties' => ['raven' => ['type' => 'string', 'enum' => ['blue', 'amber']]]]]];
        $yakBranch = ['type' => 'object', 'allOf' => [['type' => 'object', 'properties' => ['yak' => $ref('Crimson')]]]];

        yield 'nested in a nullable union' => [
            $spec(['lynx' => ['oneOf' => [['oneOf' => [['type' => 'object', 'required' => ['gecko']], $craneBranch]], ['type' => 'null']]]]),
            [
                '{"lynx":{}}' => false,
                '{"lynx":{"crane":1}}' => false,
                '{"lynx":{"hyena":null}}' => false,
                '{"lynx":{"gecko":1,"crane":"a"}}' => false,
                '{"lynx":{"gecko":1}}' => true,
                '{"lynx":{"crane":"a"}}' => true,
                '{"lynx":null}' => true,
            ],
        ];
        yield 'nested in a nullable union, control without the outer union' => [
            $spec(['lynx' => ['oneOf' => [['type' => 'object', 'required' => ['gecko']], $craneBranch]]]),
            [
                '{"lynx":{}}' => false,
                '{"lynx":{"crane":1}}' => false,
                '{"lynx":{"gecko":1}}' => true,
                '{"lynx":{"crane":"a"}}' => true,
            ],
        ];
        yield 'beside an allOf string member, enum property' => [
            $spec(['lynx' => ['anyOf' => [$ravenBranch, ['allOf' => [['type' => 'string', 'enum' => ['violet', 'blue']], $ref('Indigo')]]]]], $indigo),
            [
                '{"lynx":{"raven":"zzq"}}' => false,
                '{"lynx":{"raven":"blue"}}' => true,
                '{"lynx":"violet"}' => true,
                '{"lynx":"amber"}' => false,
            ],
        ];
        yield 'beside an allOf string member, control with a plain string member' => [
            $spec(['sable' => ['anyOf' => [$ravenBranch, ['type' => 'string', 'enum' => ['violet', 'blue']]]]]),
            [
                '{"sable":{"raven":"zzq"}}' => false,
                '{"sable":{"raven":"blue"}}' => true,
                '{"sable":"violet"}' => true,
            ],
        ];
        yield 'beside an allOf string member, referenced enum property' => [
            $spec(['sable' => ['anyOf' => [$yakBranch, ['allOf' => [['type' => 'string'], $ref('Indigo')]]]]], $crimson + $indigo),
            [
                '{"sable":{"yak":7}}' => false,
                '{"sable":{"yak":2.5}}' => false,
                '{"sable":{"yak":-20}}' => true,
                '{"sable":"x"}' => true,
            ],
        ];
        yield 'an allOf branch of a nested anyOf' => [
            $spec(['gecko' => ['anyOf' => [
                ['anyOf' => [
                    ['allOf' => [['type' => 'object'], ['type' => 'object', 'properties' => ['zebu' => ['minimum' => 3.5, 'type' => 'number']], 'required' => ['zebu']]]],
                    ['type' => 'string', 'enum' => ['red', 'blue', 'cyan']],
                    ['type' => 'object', 'properties' => ['okapi' => [], 'zebu' => ['type' => 'number', 'minimum' => 3.5]], 'required' => ['zebu', 'okapi']],
                ]],
                ['type' => 'null'],
            ]]]),
            [
                '{"gecko":{}}' => false,
                '{"gecko":{"okapi":""}}' => false,
                '{"gecko":{"zebu":3}}' => false,
                '{"gecko":{"zebu":[2]}}' => false,
                '{"gecko":"green"}' => false,
                '{"gecko":{"zebu":4}}' => true,
                '{"gecko":{"zebu":4,"okapi":1}}' => true,
                '{"gecko":"red"}' => true,
                '{"gecko":null}' => true,
            ],
        ];
    }

    /**
     * The specs and payloads of {@see testARawObjectRefusesNullOnAPropertyTheClassDoesNotLetBeNull()}.
     *
     * @return iterable<string, array{0: string, 1: array<string, mixed>, 2: array<string, bool|null>}>
     */
    public static function rawObjectNullCases(): iterable
    {
        $probe = static fn(array $zebu): array => ['type' => 'object', 'properties' => ['zebu' => $zebu]];
        $nested = ['oneOf' => [
            ['oneOf' => [
                ['type' => 'object', 'properties' => ['gibbon' => ['type' => 'integer']], 'required' => ['gibbon']],
                ['$ref' => '#/components/schemas/Scarlet'],
            ]],
            ['type' => 'array', 'items' => ['type' => 'string']],
        ]];
        $flat = ['oneOf' => [
            ['type' => 'object', 'properties' => ['gibbon' => ['type' => 'integer']], 'required' => ['gibbon']],
            ['$ref' => '#/components/schemas/Scarlet'],
            ['type' => 'array', 'items' => ['type' => 'string']],
        ]];
        $scarlet = static fn(array $puffin): array => [
            'type' => 'object',
            'properties' => ['puffin' => $puffin],
            'required' => ['puffin'],
        ];
        $refusesNull = [
            '{"zebu":{"puffin":null}}' => false,
            '{"zebu":{"puffin":5}}' => false,
            '{"zebu":{}}' => false,
            '{"zebu":{"puffin":"a"}}' => true,
            '{"zebu":{"gibbon":1}}' => true,
        ];
        $takesNull = [
            '{"zebu":{"puffin":null}}' => true,
            '{"zebu":{"puffin":5}}' => false,
            '{"zebu":{"puffin":"a"}}' => true,
        ];

        yield 'nested union, non-nullable property' => [
            '3.0.3',
            ['Probe' => $probe($nested), 'Scarlet' => $scarlet(['type' => 'string'])],
            $refusesNull,
        ];
        yield 'flat union, non-nullable property' => [
            '3.0.3',
            ['Probe' => $probe($flat), 'Scarlet' => $scarlet(['type' => 'string'])],
            $refusesNull,
        ];
        yield 'nested union, optional non-nullable property' => [
            '3.0.3',
            ['Probe' => $probe($nested), 'Scarlet' => ['type' => 'object', 'properties' => ['puffin' => ['type' => 'string']]]],
            ['{"zebu":{"puffin":null}}' => false, '{"zebu":{"puffin":"a"}}' => true],
        ];
        yield 'nested union, nullable property' => [
            '3.0.3',
            ['Probe' => $probe($nested), 'Scarlet' => $scarlet(['type' => 'string', 'nullable' => true])],
            $takesNull,
        ];
        yield 'nested union, property typed string or null' => [
            '3.1.0',
            ['Probe' => $probe($nested), 'Scarlet' => $scarlet(['type' => ['string', 'null']])],
            $takesNull,
        ];
    }

    /**
     * @return iterable<string, array{0: string, 1: array<string, mixed>, 2: array<string, bool>, 3: list<string>, 4?: array<string, array<string, bool|null>>}>
     */
    public static function discriminatedUnionInsideAnInlineObjectProvider(): iterable
    {
        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];
        $object = static fn(array $pet): array => ['type' => 'object', 'properties' => ['pet' => $pet]];
        $plain = ['oneOf' => [$ref('Cat'), $ref('Dog')], 'discriminator' => ['propertyName' => 'kind']];
        $wrapped = self::wrappedPetUnion();
        $refHolder = static fn(array $pet): array => [...$ref('Base'), 'properties' => ['pet' => $pet]];
        $flat = ['oneOf' => [$ref('Cat'), $ref('Dog'), ['type' => 'null']], 'discriminator' => ['propertyName' => 'kind']];
        $colour = static fn(string $keyword): array => [
            $keyword => [['anyOf' => [$ref('Red'), $ref('Blue')], 'discriminator' => ['propertyName' => 'kind']], ['type' => 'null']],
        ];
        $pets = static fn(string $wrap, bool $nullable): array => [
            sprintf($wrap, '{"kind":"Dog","bark":1}') => true,
            sprintf($wrap, '{"kind":"Cat","purr":"r"}') => true,
            sprintf($wrap, 'null') => $nullable,
            sprintf($wrap, '{"kind":"Dog","bark":"x"}') => false,
            sprintf($wrap, '{"kind":"Cat"}') => false,
            sprintf($wrap, '{"kind":"Eel"}') => false,
        ];
        $orNull = static fn(array $schema): array => ['anyOf' => [$schema, ['type' => 'null']]];

        // Cause: the wrapped union on a property of an inline object that is a union branch.
        yield 'wrapped union in an anyOf branch' => [
            '3.1.0',
            $orNull($object($wrapped)),
            $pets('{"fox":{"pet":%s}}', true) + ['{"fox":null}' => true],
            ['{"fox":{"pet":{"kind":"Dog","bark":1}}}'],
        ];
        yield 'wrapped colour union in an anyOf branch' => [
            '3.1.0',
            $orNull($object($colour('anyOf'))),
            ['{"fox":{"pet":{"kind":"Blue","wing":true}}}' => true, '{"fox":{"pet":{"kind":"Red","tail":"t"}}}' => true, '{"fox":{"pet":{"kind":"Blue","wing":"x"}}}' => false],
            ['{"fox":{"pet":{"kind":"Blue","wing":true}}}', '{"fox":{"pet":{"kind":"Red","tail":"t"}}}'],
        ];
        yield 'wrapped colour union in a oneOf branch' => [
            '3.1.0',
            ['oneOf' => [$object($colour('anyOf')), ['type' => 'null']]],
            ['{"fox":{"pet":{"kind":"Blue","wing":true}}}' => true, '{"fox":{"pet":{"kind":"Blue","wing":"x"}}}' => false],
            ['{"fox":{"pet":{"kind":"Blue","wing":true}}}'],
        ];
        // Cause: a union on a property of a list item, or of a map value.
        yield 'plain union in a list item' => [
            '3.1.0',
            ['type' => 'array', 'items' => $object($plain)],
            $pets('{"fox":[{"pet":%s}]}', false),
            ['{"fox":[{"pet":{"kind":"Dog","bark":1}}]}'],
        ];
        yield 'wrapped union in a list item' => [
            '3.1.0',
            ['type' => 'array', 'items' => $object($wrapped)],
            $pets('{"fox":[{"pet":%s}]}', true),
            ['{"fox":[{"pet":{"kind":"Dog","bark":1}}]}'],
        ];
        yield 'nullable union in a list item, OAS 3.0' => [
            '3.0.3',
            ['type' => 'array', 'items' => $object([...$plain, 'nullable' => true])],
            $pets('{"fox":[{"pet":%s}]}', true),
            ['{"fox":[{"pet":{"kind":"Dog","bark":1}}]}'],
        ];
        yield 'wrapped union in a map value' => [
            '3.1.0',
            ['type' => 'object', 'additionalProperties' => $object($wrapped)],
            $pets('{"fox":{"ka":{"pet":%s}}}', true),
            ['{"fox":{"ka":{"pet":{"kind":"Dog","bark":1}}}}'],
        ];
        // The runtime built an inline `anyOf` with no mapping by the first member that took the payload:
        // `wing: "x"` rode along on a Red as an extra key.
        yield 'wrapped colour union in a plain inline object' => [
            '3.1.0',
            $object($colour('anyOf')),
            ['{"fox":{"pet":{"kind":"Blue","wing":true}}}' => true, '{"fox":{"pet":{"kind":"Red","tail":"t"}}}' => true, '{"fox":{"pet":{"kind":"Blue","wing":"x"}}}' => false],
            ['{"fox":{"pet":{"kind":"Blue","wing":true}}}', '{"fox":{"pet":{"kind":"Red","tail":"t"}}}'],
        ];
        // Cause: the union on a property of a `$ref` holder with sibling `properties` — a class of its
        // own — that is a union branch, a list item or a map value. The hoist walked only inline
        // subschemas there, so symfony typed the property as the plain union and built its first member.
        yield 'plain union in a referenced holder with properties in a oneOf branch' => [
            '3.1.0',
            ['oneOf' => [$refHolder($plain), ['type' => 'null']]],
            $pets('{"fox":{"pet":%s}}', false) + ['{"fox":null}' => true],
            ['{"fox":{"pet":{"kind":"Dog","bark":1}}}'],
        ];
        yield 'plain union in a referenced holder with properties in a list item' => [
            '3.1.0',
            ['type' => 'array', 'items' => $refHolder($plain)],
            $pets('{"fox":[{"pet":%s}]}', false),
            ['{"fox":[{"pet":{"kind":"Dog","bark":1}}]}'],
        ];
        yield 'plain union in a referenced holder with properties in a map value' => [
            '3.1.0',
            ['type' => 'object', 'additionalProperties' => $refHolder($plain)],
            $pets('{"fox":{"ka":{"pet":%s}}}', false),
            ['{"fox":{"ka":{"pet":{"kind":"Dog","bark":1}}}}'],
        ];
        yield 'wrapped union in a referenced holder with properties in an anyOf branch' => [
            '3.1.0',
            $orNull($refHolder($wrapped)),
            $pets('{"fox":{"pet":%s}}', true) + ['{"fox":null}' => true],
            ['{"fox":{"pet":{"kind":"Dog","bark":1}}}'],
        ];
        // Neighbours that already worked.
        yield 'plain union in a referenced holder with properties' => [
            '3.1.0',
            $refHolder($plain),
            $pets('{"fox":{"pet":%s}}', false),
            ['{"fox":{"pet":{"kind":"Dog","bark":1}}}'],
        ];
        yield 'plain union in an inline object in a oneOf branch' => [
            '3.1.0',
            ['oneOf' => [$object($plain), ['type' => 'null']]],
            $pets('{"fox":{"pet":%s}}', false) + ['{"fox":null}' => true],
            ['{"fox":{"pet":{"kind":"Dog","bark":1}}}'],
        ];
        yield 'wrapped union in a plain inline object' => [
            '3.1.0',
            $object($wrapped),
            $pets('{"fox":{"pet":%s}}', true),
            ['{"fox":{"pet":{"kind":"Dog","bark":1}}}'],
        ];
        yield 'wrapped union in a referenced holder' => [
            '3.1.0',
            $orNull($ref('Box')),
            $pets('{"fox":{"pet":%s}}', true),
            ['{"fox":{"pet":{"kind":"Dog","bark":1}}}'],
        ];
        yield 'flat union in an anyOf branch' => [
            '3.1.0',
            $orNull($object($flat)),
            $pets('{"fox":{"pet":%s}}', true),
            ['{"fox":{"pet":{"kind":"Dog","bark":1}}}'],
        ];
    }

    /**
     * `pet: oneOf: [{oneOf: [$ref Cat, $ref Dog], discriminator: kind}, {type: null}]`.
     *
     * @return array<string, mixed>
     */
    private static function wrappedPetUnion(): array
    {
        return ['oneOf' => [
            ['oneOf' => [['$ref' => '#/components/schemas/Cat'], ['$ref' => '#/components/schemas/Dog']], 'discriminator' => ['propertyName' => 'kind']],
            ['type' => 'null'],
        ]];
    }

    /**
     * @return iterable<string, array{bool, array<string, string>}>
     */
    public static function numericMappingKeyProvider(): iterable
    {
        $numeric = ['1' => '#/components/schemas/Red', '2' => '#/components/schemas/Blue'];
        $named = ['crimson' => '#/components/schemas/Red', 'navy' => '#/components/schemas/Blue'];

        yield 'inline, numeric keys' => [false, $numeric];
        yield 'component, numeric keys' => [true, $numeric];
        // Neighbours: string keys already worked.
        yield 'inline, named keys' => [false, $named];
        yield 'component, named keys' => [true, $named];
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>, 1: array<string, bool>}>
     */
    public static function objectUnionBranchClassProvider(): iterable
    {
        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];
        $openStoat = ['type' => 'object', 'properties' => ['stoat' => ['type' => 'integer']]];
        $requiredMarten = ['type' => 'object', 'properties' => ['marten' => ['type' => 'integer']], 'required' => ['marten']];

        // Cause R1: two inline object branches, the first open.
        yield 'two inline branches' => [
            ['oneOf' => [$openStoat, $requiredMarten]],
            [
                '{"plum":{"marten":1,"stoat":"x"}}' => true,
                '{"plum":{"stoat":1}}' => true,
                '{"plum":{"marten":1}}' => false,
                '{"plum":{"stoat":1,"marten":1}}' => false,
                '{"plum":{"stoat":"x"}}' => false,
            ],
        ];
        // Cause R1: an inline open branch beside a `$ref`.
        yield 'inline branch beside a ref' => [
            ['oneOf' => [$openStoat, $ref('Teal')]],
            [
                '{"plum":{"marten":1,"stoat":"x"}}' => true,
                '{"plum":{"stoat":1}}' => true,
                '{"plum":{"marten":1}}' => false,
            ],
        ];
        // Cause R2: an `allOf` around a `$ref` as a branch.
        yield 'allOf around a ref' => [
            ['oneOf' => [$ref('Olive'), ['allOf' => [$ref('Teal'), ['type' => 'object', 'properties' => ['newt' => ['type' => 'string']]]]]]],
            [
                '{"plum":{"stoat":1}}' => true,
                '{"plum":{"marten":1}}' => true,
                '{"plum":{"marten":1,"newt":"n"}}' => true,
                '{"plum":{"stoat":1,"marten":1}}' => false,
                '{"plum":{"marten":1,"newt":2}}' => false,
                '{"plum":{}}' => false,
            ],
        ];
        // Cause R2: a `$ref` with `properties: {}` beside it, against an open inline branch.
        yield 'ref with empty properties beside it' => [
            ['oneOf' => [$openStoat, ['properties' => [], '$ref' => '#/components/schemas/Teal']]],
            [
                '{"plum":{"stoat":1}}' => true,
                '{"plum":{"marten":1}}' => false,
                '{"plum":{"stoat":1,"marten":1}}' => false,
            ],
        ];
        // Cause R1 beside a scalar branch and a bare `$ref`.
        yield 'inline branch beside an integer and a ref' => [
            ['oneOf' => [['type' => 'integer'], $openStoat, $ref('Teal')]],
            [
                '{"plum":3}' => true,
                '{"plum":{"stoat":1}}' => true,
                '{"plum":{"marten":1,"stoat":"x"}}' => true,
                '{"plum":{"marten":1}}' => false,
                '{"plum":"x"}' => false,
            ],
        ];
        // Cause R1 on a nullable property.
        yield 'nullable inline branches' => [
            ['oneOf' => [$openStoat, $requiredMarten, ['type' => 'null']]],
            [
                '{"plum":null}' => true,
                '{"plum":{"marten":1,"stoat":"x"}}' => true,
                '{"plum":{"marten":1}}' => false,
            ],
        ];
        // Neighbour: two `$ref` branches already worked.
        yield 'two refs' => [
            ['oneOf' => [$ref('Olive'), $ref('Teal')]],
            [
                '{"plum":{"stoat":1}}' => true,
                '{"plum":{"marten":1}}' => true,
                '{"plum":{"stoat":1,"marten":1}}' => false,
            ],
        ];
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>, 1: array<string, bool>, 2: list<string>}>
     */
    public static function dateBesideObjectBranchesProvider(): iterable
    {
        $date = ['type' => 'string', 'format' => 'date-time'];
        $hue = ['type' => 'object', 'properties' => ['hue' => ['type' => 'integer']]];
        $tint = ['type' => 'object', 'properties' => ['tint' => ['type' => 'string']], 'required' => ['tint']];
        $dates = [
            '{"fox":"2024-01-02T03:04:05+00:00"}' => true,
            '{"fox":"nope"}' => false,
        ];

        // Cause: two object branches beside the date.
        yield 'date beside two object branches' => [
            ['anyOf' => [$date, $hue, $tint]],
            $dates + [
                '{"fox":{"hue":"zzq"}}' => false,
                '{"fox":{"hue":null}}' => false,
                '{"fox":{"tint":"a"}}' => true,
                '{"fox":{"hue":1}}' => true,
            ],
            ['{"fox":{"tint":"a"}}', '{"fox":{"hue":1}}'],
        ];
        // Neighbour: one object branch.
        yield 'date beside one object branch' => [
            ['anyOf' => [$date, $hue]],
            $dates + ['{"fox":{"hue":"zzq"}}' => false, '{"fox":{"hue":1}}' => true],
            ['{"fox":{"hue":1}}'],
        ];
        // Neighbour: two object branches, no date.
        yield 'two object branches without a date' => [
            ['anyOf' => [$hue, $tint]],
            ['{"fox":{"hue":"zzq"}}' => false, '{"fox":{"tint":"a"}}' => true, '{"fox":{"hue":1}}' => true],
            ['{"fox":{"tint":"a"}}'],
        ];
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>|null, 1: array<string, bool>, 2: list<string>}>
     */
    public static function unionOfClassesBelowTheRootProvider(): iterable
    {
        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];
        $walrus = ['oneOf' => [$ref('Red'), $ref('Blue')]];
        $colours = static fn(string $wrap): array => [
            sprintf($wrap, '{"kind":"Blue"}') => true,
            sprintf($wrap, '{"kind":"Blue","wing":true}') => true,
            sprintf($wrap, '{"kind":"Red","tail":"t"}') => true,
            sprintf($wrap, '{"kind":"Red"}') => false,
            sprintf($wrap, '{"kind":"Blue","wing":"x"}') => false,
            sprintf($wrap, '{"kind":"Zzz"}') => false,
            sprintf($wrap, '{"kind":"Ochre","urchin":null}') => false,
        ];

        // Cause: below the root, through a `$ref` holder, an inline object and a nullable inline object.
        $red = '{"hyena":{"walrus":{"kind":"Red","tail":"t"}}}';
        yield 'through a ref holder' => [$ref('Den'), $colours('{"hyena":{"walrus":%s}}'), [$red]];
        yield 'through an inline object' => [
            ['type' => 'object', 'properties' => ['walrus' => $walrus]],
            $colours('{"hyena":{"walrus":%s}}'),
            [$red],
        ];
        yield 'through a nullable inline object' => [
            ['anyOf' => [['type' => 'object', 'properties' => ['walrus' => $walrus]], ['type' => 'null']]],
            $colours('{"hyena":{"walrus":%s}}') + ['{"hyena":null}' => true],
            [$red],
        ];
        // Cause: members that disagree on a property's type, no enum.
        yield 'members disagreeing on a type' => [
            $ref('Vat'),
            [
                '{"hyena":{"walrus":{"shade":3}}}' => true,
                '{"hyena":{"walrus":{"shade":"a"}}}' => true,
                '{"hyena":{"walrus":{"shade":true}}}' => false,
                '{"hyena":{"walrus":{}}}' => false,
            ],
            ['{"hyena":{"walrus":{"shade":"a"}}}'],
        ];
        // Neighbour: the same union on the root.
        yield 'on the root' => [null, $colours('{"walrus":%s}'), ['{"walrus":{"kind":"Red","tail":"t"}}']];
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>, 1: array<string, bool>, 2: list<GenerationMode>}>
     */
    public static function listOfAUnionComponentProvider(): iterable
    {
        $members = [['$ref' => '#/components/schemas/Red'], ['$ref' => '#/components/schemas/Blue']];
        $payloads = [
            '{}' => true,
            '{"name":"a"}' => true,
            '{"shades":[]}' => true,
            '{"shades":[{"kind":"Blue","wing":"x"}]}' => false,
            '{"shades":[{"kind":"Red"}]}' => false,
            '{"shades":{"kind":"Red","tail":"t"}}' => false,
        ];

        // Cause: no discriminator.
        $notBuilding = [GenerationMode::Laravel];
        yield 'anyOf without a discriminator' => [['anyOf' => $members], $payloads, $notBuilding];
        yield 'oneOf without a discriminator' => [['oneOf' => $members], $payloads, $notBuilding];
        // Neighbour: the discriminated union.
        yield 'oneOf with a discriminator' => [['oneOf' => $members, 'discriminator' => ['propertyName' => 'kind']], $payloads, []];
    }

    /**
     * @return iterable<string, array{array<string, mixed>, array<string, bool>}>
     */
    public static function freeFormObjectByAnAllOfProvider(): iterable
    {
        $object = ['allOf' => [['type' => 'object']]];
        $list = static fn(array $items): array => ['type' => 'array', 'items' => $items];
        $map = static fn(array $values): array => ['type' => 'object', 'additionalProperties' => $values];

        // Cause: the `allOf` beside `null`, and a union of an object and a scalar as an item or value.
        yield 'list item anyOf of an allOf and null' => [
            $list(['anyOf' => [$object, ['type' => 'null']]]),
            ['{"fox":[{"a":1},null]}' => true, '{"fox":[[1,2]]}' => false, '{"fox":[5]}' => false],
        ];
        yield 'list item anyOf of an allOf and an integer' => [
            $list(['anyOf' => [$object, ['type' => 'integer']]]),
            ['{"fox":[{"a":1},5]}' => true, '{"fox":[[1,2]]}' => false, '{"fox":["a"]}' => false],
        ];
        yield 'list item anyOf of an object and an integer' => [
            $list(['anyOf' => [['type' => 'object'], ['type' => 'integer']]]),
            ['{"fox":[{"a":1},5]}' => true, '{"fox":[[1,2]]}' => false],
        ];
        yield 'list item anyOf of a class and a string' => [
            $list(['anyOf' => [['$ref' => '#/components/schemas/Lynx'], ['type' => 'string']]]),
            ['{"fox":["a",{"ear":"x"}]}' => true, '{"fox":[[1,2]]}' => false, '{"fox":[{"ear":1}]}' => false],
        ];
        yield 'map value anyOf of an allOf and a string' => [
            $map(['anyOf' => [$object, ['type' => 'string']]]),
            ['{"fox":{"ka":{"a":1},"kb":"x"}}' => true, '{"fox":{"ka":[1,2]}}' => false, '{"fox":{"ka":5}}' => false],
        ];
        yield 'map value anyOf of an allOf and null' => [
            $map(['anyOf' => [$object, ['type' => 'null']]]),
            ['{"fox":{"ka":{"a":1},"kb":null}}' => true, '{"fox":{"ka":[1,2]}}' => false],
        ];
        // Neighbours: the `allOf` alone as an item or value, and on the property beside `null`.
        yield 'list item allOf' => [$list($object), ['{"fox":[{"a":1}]}' => true, '{"fox":[[1,2]]}' => false]];
        yield 'map value allOf' => [$map($object), ['{"fox":{"ka":{"a":1}}}' => true, '{"fox":{"ka":[1,2]}}' => false]];
        yield 'property anyOf of an allOf and null' => [
            ['anyOf' => [$object, ['type' => 'null']]],
            ['{"fox":{"a":1}}' => true, '{"fox":null}' => true, '{"fox":[1,2]}' => false],
        ];
        // A list member keeps the list: the union is the interpreter's.
        yield 'list item anyOf of an allOf and an array' => [
            $list(['anyOf' => [$object, ['type' => 'array']]]),
            ['{"fox":[{"a":1},[1,2]]}' => true, '{"fox":[5]}' => false],
        ];
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>, 1: array<string, bool>, 2?: array<string, array<string, bool|null>>}>
     */
    public static function allOfWrapperWithSiblingsProvider(): iterable
    {
        $ochre = ['allOf' => [['$ref' => '#/components/schemas/Ochre']]];
        $unionItems = [
            '{"stoat":[{"kind":"circle","egret":3}]}' => true,
            '{"stoat":[{"kind":"hexagon"}]}' => true,
            '{"stoat":[]}' => true,
            '{"stoat":[{"kind":"zzq"}]}' => false,
            '{"stoat":[{"kind":"circle","egret":99}]}' => false,
            '{"stoat":[{"kind":"circle","egret":2.5}]}' => false,
        ];

        yield 'list items, no sibling' => [['stoat' => ['type' => 'array', 'items' => $ochre]], $unionItems];
        yield 'list items, description beside' => [
            ['stoat' => ['type' => 'array', 'items' => $ochre + ['description' => 'Wrapped.']]],
            $unionItems,
        ];
        yield 'list items, title and readOnly beside' => [
            ['stoat' => ['type' => 'array', 'items' => $ochre + ['title' => 'Wrapped', 'readOnly' => false]]],
            $unionItems,
        ];
        yield 'list items, nullable beside' => [
            ['stoat' => ['type' => 'array', 'items' => $ochre + ['nullable' => true]]],
            ['{"stoat":[null]}' => true] + $unionItems,
        ];
        $nested = [];
        foreach ($unionItems as $json => $accepted) {
            $nested[str_replace('"stoat":[', '"stoat":[[', substr($json, 0, -1)) . ']}'] = $accepted;
        }
        yield 'list of lists, description beside' => [
            ['stoat' => ['type' => 'array', 'items' => ['type' => 'array', 'items' => $ochre + ['description' => 'Wrapped.']]]],
            $nested,
        ];
        yield 'list items, plain class $ref with description beside' => [
            ['stoat' => ['type' => 'array', 'items' => ['allOf' => [['$ref' => '#/components/schemas/Amber']], 'description' => 'Wrapped.']]],
            [
                '{"stoat":[{"kind":"circle","egret":3}]}' => true,
                '{"stoat":[{"kind":"zzq"}]}' => false,
                '{"stoat":[{"kind":"circle","egret":99}]}' => false,
                '{"stoat":[{"kind":"circle","egret":2.5}]}' => false,
            ],
        ];
        yield 'map value, description beside' => [
            ['stoat' => ['type' => 'object', 'additionalProperties' => $ochre + ['description' => 'Wrapped.']]],
            [
                '{"stoat":{"a":{"kind":"circle","egret":3}}}' => true,
                '{"stoat":{"a":{"kind":"hexagon"}}}' => true,
                '{"stoat":{"a":{"kind":"zzq"}}}' => false,
                '{"stoat":{"a":{"kind":"circle","egret":99}}}' => false,
                '{"stoat":{"a":{"kind":"circle","egret":2.5}}}' => false,
            ],
        ];

        $tapir = ['type' => 'object', 'properties' => ['tapir' => ['type' => 'string', 'maxLength' => 1]]];
        $union = static fn(string $keyword): array => ['allOf' => [[$keyword => [
            ['type' => 'boolean'],
            ['allOf' => [['type' => 'object'], $tapir]],
        ]]]];
        $hyena = [
            '{"hyena":true}' => true,
            '{"hyena":{"tapir":"a"}}' => true,
            '{"hyena":{"tapir":7}}' => false,
            '{"hyena":{"tapir":"abc"}}' => false,
            '{"hyena":"x"}' => false,
        ];

        yield 'wrapped oneOf, no sibling' => [['hyena' => $union('oneOf')], $hyena];
        yield 'wrapped oneOf, nullable beside' => [['hyena' => $union('oneOf') + ['nullable' => true]], ['{"hyena":null}' => true] + $hyena];
        yield 'wrapped anyOf, nullable beside' => [['hyena' => $union('anyOf') + ['nullable' => true]], ['{"hyena":null}' => true] + $hyena];
        yield 'wrapped oneOf, minProperties beside' => [['hyena' => $union('oneOf') + ['minProperties' => 0]], $hyena];
        yield 'wrapped oneOf of a number and a multipleOf object, nullable beside' => [
            ['hyena' => ['allOf' => [['oneOf' => [
                ['type' => 'boolean'],
                ['type' => 'number', 'maximum' => -4.5],
                ['allOf' => [['type' => 'object', 'properties' => ['ocelot' => ['type' => 'integer', 'multipleOf' => 3]]], ['type' => 'object', 'properties' => []]]],
            ]]], 'nullable' => true]],
            [
                '{"hyena":null}' => true,
                '{"hyena":-5}' => true,
                '{"hyena":{"ocelot":6}}' => true,
                '{"hyena":{"ocelot":true}}' => false,
                '{"hyena":{"ocelot":4}}' => false,
                '{"hyena":3}' => false,
            ],
        ];
    }

    /**
     * @return iterable<string, array{0: string, 1: array<string, mixed>, 2: array<string, bool|null>, 3?: array<string, array<string, bool|null>>}>
     */
    public static function wrappedUnionBranchProvider(): iterable
    {
        $ivory = [
            'type' => 'object',
            'properties' => ['yak' => ['type' => 'number'], 'egret' => ['type' => 'number', 'maximum' => 1]],
            'required' => ['yak', 'egret'],
        ];
        $crim = ['anyOf' => [['type' => 'array', 'items' => ['type' => 'string']], ['$ref' => '#/components/schemas/Ivory']]];
        $cranePayloads = [
            '{"crane":{"yak":1,"egret":0.5}}' => true,
            '{"crane":["a","b"]}' => true,
            '{"crane":{"yak":1}}' => false,
            '{"crane":{"yak":1,"egret":5}}' => false,
            '{"crane":{"yak":-5.5}}' => false,
            '{"crane":{"egret":0}}' => false,
            '{"crane":[1]}' => false,
            '{"crane":"x"}' => false,
        ];
        $craneSchemas = static fn(array $crane, array $crimSchema): array => [
            'Probe' => ['type' => 'object', 'properties' => ['crane' => $crane]],
            'Crim' => $crimSchema,
            'Ivory' => $ivory,
        ];
        $crimRef = ['$ref' => '#/components/schemas/Crim'];
        yield 'property $ref to a union with a list member' => ['3.1.0', $craneSchemas($crimRef, $crim), $cranePayloads];
        yield 'property allOf over a union with a list member' => ['3.1.0', $craneSchemas(['allOf' => [$crimRef]], $crim), $cranePayloads];
        yield 'property allOf over a union with a date, a list and a null member' => [
            '3.1.0',
            $craneSchemas(['allOf' => [$crimRef]], ['anyOf' => [['type' => 'string', 'format' => 'date'], ...$crim['anyOf'], ['type' => 'null']]]),
            [
                '{"crane":"2024-01-02"}' => true,
                '{"crane":null}' => true,
                '{"crane":{"yak":1,"egret":0}}' => true,
                '{"crane":{"yak":-5.5}}' => false,
                '{"crane":{"egret":0}}' => false,
                '{"crane":{"yak":1,"egret":5}}' => false,
            ],
        ];

        $scarletRef = ['$ref' => '#/components/schemas/Scarlet'];
        $otterSchemas = static fn(array $olive, bool $discriminated): array => [
            'Probe' => ['type' => 'object', 'properties' => ['otter' => ['$ref' => '#/components/schemas/Olive']]],
            'Olive' => $olive,
            'Crimson' => ['type' => 'object', 'properties' => ['kind' => ['type' => 'string']]],
            'Azure' => ['type' => 'object', 'properties' => ['kind' => ['type' => 'string'], 'raven' => ['type' => 'string', 'minLength' => 2]]],
            'Scarlet' => ['oneOf' => [['$ref' => '#/components/schemas/Crimson'], ['$ref' => '#/components/schemas/Azure']]]
                + ($discriminated ? ['discriminator' => ['propertyName' => 'kind', 'mapping' => [
                    'oval' => '#/components/schemas/Crimson',
                    'circle' => '#/components/schemas/Azure',
                ]]] : []),
        ];
        $discriminatedItems = [
            '{"otter":[{"kind":"circle","raven":"ab"}]}' => true,
            '{"otter":[{"kind":"oval"}]}' => true,
            '{"otter":[]}' => true,
            '{"otter":["zzq"]}' => false,
            '{"otter":[{"kind":"circle","raven":"i"}]}' => false,
            '{"otter":[{"kind":"circle","raven":null}]}' => false,
        ];
        // Crimson admits every object, so an item Azure takes as well matches twice.
        $overlappingItems = [
            '{"otter":[{"kind":"circle","raven":"i"}]}' => true,
            '{"otter":[]}' => true,
            '{"otter":["zzq"]}' => false,
            '{"otter":[{"kind":"circle","raven":"ab"}]}' => false,
        ];
        foreach (['discriminated' => [true, $discriminatedItems], 'undiscriminated' => [false, $overlappingItems]] as $name => [$discriminated, $items]) {
            yield 'array component, items $ref, ' . $name => ['3.0.3', $otterSchemas(['type' => 'array', 'items' => $scarletRef], $discriminated), $items];
            yield 'array component, items allOf, ' . $name => ['3.0.3', $otterSchemas(['type' => 'array', 'items' => ['allOf' => [$scarletRef]]], $discriminated), $items];
            $inline = $otterSchemas([], $discriminated);
            $inline['Probe']['properties']['otter'] = ['type' => 'array', 'items' => ['allOf' => [$scarletRef]]];
            yield 'inline array, items allOf, ' . $name => ['3.0.3', array_diff_key($inline, ['Olive' => true]), $items];
        }
        // Since 3.0 the one-member `allOf` is the bare `items: {$ref: Azure}`, a list of DTOs: symfony's
        // serializer builds the string item into an empty `Azure`, which requires nothing — the
        // support-matrix row "a non-object ITEM of a list or map of DTOs", a framework boundary.
        yield 'array component, items allOf of a plain class' => [
            '3.0.3',
            $otterSchemas(['type' => 'array', 'items' => ['allOf' => [['$ref' => '#/components/schemas/Azure']]]], false),
            [
                '{"otter":[{"kind":"circle","raven":"ab"}]}' => true,
                '{"otter":["zzq"]}' => false,
                '{"otter":[{"kind":"circle","raven":"i"}]}' => false,
            ],
            ['symfony' => ['{"otter":["zzq"]}' => null]],
        ];

        $hyenaFragment = ['type' => 'object', 'properties' => ['hyena' => ['type' => 'string']], 'required' => ['hyena']];
        $toucanSchemas = static fn(string $keyword, array $branch): array => [
            'Probe' => ['type' => 'object', 'properties' => ['toucan' => [$keyword => [$branch, ['$ref' => '#/components/schemas/Azureb']]]]],
            'Azureb' => ['type' => 'object', 'properties' => ['sable' => ['type' => 'integer']], 'required' => ['sable']],
        ];
        $toucanPayloads = [
            '{"toucan":{"sable":16}}' => true,
            '{"toucan":{"sable":16,"llama":24}}' => true,
            '{"toucan":{"hyena":"x"}}' => true,
            '{"toucan":{}}' => false,
            '{"toucan":{"sable":"x"}}' => false,
            '{"toucan":{"hyena":3}}' => false,
        ];
        // Symfony's serializer builds the member whose class name sorts first, `Azureb` before `ProbeToucan`
        // (README.support-matrix, the inline undiscriminated union row): a value only the inline branch
        // takes is refused there, and one both take loses `hyena` on the way in.
        $boundary = ['symfony' => ['{"toucan":{"hyena":"x"}}' => null, '{"toucan":{"hyena":"x","sable":3}}' => null]];
        foreach (['bare allOf' => ['allOf' => [$hyenaFragment]], 'type beside allOf' => ['type' => 'object', 'allOf' => [['type' => 'object'], $hyenaFragment]]] as $name => $branch) {
            yield 'oneOf branch, ' . $name => ['3.1.0', $toucanSchemas('oneOf', $branch), ['{"toucan":{"hyena":"x","sable":3}}' => false] + $toucanPayloads, $boundary];
            yield 'anyOf branch, ' . $name => ['3.1.0', $toucanSchemas('anyOf', $branch), ['{"toucan":{"hyena":"x","sable":3}}' => true] + $toucanPayloads, $boundary];
        }
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>, 1: bool, 2: bool, 3: array<string, bool|null>, 4?: list<GenerationMode>}>
     */
    public static function unionComponentNestedBranchProvider(): iterable
    {
        $amber = ['$ref' => '#/components/schemas/Amber'];
        $scarlet = ['$ref' => '#/components/schemas/Scarlet'];
        $teal = ['$ref' => '#/components/schemas/Teal'];
        $disjoint = [
            '{"crane":{"macaw":"ab","lemur":3}}' => true,
            '{"crane":{"ibis":"x"}}' => true,
            '{"crane":{"macaw":"ab"}}' => false,
            '{"crane":{"macaw":"ab","lemur":"x"}}' => false,
        ];
        $overlapping = [
            '{"crane":{"macaw":"ab","lemur":3}}' => false,
            '{"crane":{"macaw":"ab"}}' => true,
            '{"crane":{"lemur":3}}' => false,
        ];
        $spellings = [
            'plain $ref' => [['oneOf' => [$amber, $scarlet]], false, []],
            'allOf wrapper' => [['oneOf' => [['allOf' => [$amber]], $scarlet]], false, []],
            'nested anyOf' => [['oneOf' => [['anyOf' => [$amber]], $scarlet]], false, []],
            'nested anyOf, nullable' => [['oneOf' => [['anyOf' => [$amber], 'nullable' => true], $scarlet]], false, []],
            'nested oneOf' => [['oneOf' => [['oneOf' => [$amber]], $scarlet]], false, []],
            'nested anyOf, on the property' => [['oneOf' => [['anyOf' => [$amber]], $scarlet]], true, [GenerationMode::Symfony]],
        ];
        foreach ($spellings as $name => [$olive, $inline, $skipped]) {
            yield $name . ', disjoint' => [$olive, $inline, false, $disjoint, $skipped];
            yield $name . ', overlapping' => [$olive, $inline, true, $overlapping, $skipped];
        }

        // Two members of ONE nested `anyOf` accepting the payload are one `oneOf` branch; two of a
        // nested `oneOf` are a refusal there as well.
        $both = ['{"crane":{"macaw":"ab","lemur":3}}' => true, '{"crane":{"heron":"x"}}' => true, '{"crane":{"lemur":3}}' => false];
        yield 'nested anyOf of two overlapping members' => [['oneOf' => [['anyOf' => [$amber, $scarlet]], $teal]], false, true, $both];
        yield 'nested oneOf of two overlapping members' => [
            ['oneOf' => [['oneOf' => [$amber, $scarlet]], $teal]],
            false,
            true,
            ['{"crane":{"macaw":"ab","lemur":3}}' => false] + $both,
        ];
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>, 1: array<string, array<string, mixed>>, 2: array<string, bool>, 3?: list<GenerationMode>}>
     */
    public static function unionComponentOfNestedUnionsProvider(): iterable
    {
        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];
        $refused = ['{"fox":{"zz":1}}' => false, '{"fox":{"hue":"x","shade":true}}' => false, '{"fox":5}' => false];
        $threeClasses = [
            '{"fox":{"hue":"red"}}' => true,
            '{"fox":{"tone":3}}' => true,
            '{"fox":{"shade":true}}' => true,
            '{"fox":{"tone":"x"}}' => false,
        ] + $refused;
        $twoClasses = [
            '{"fox":{"hue":"red"}}' => true,
            '{"fox":{"shade":true}}' => true,
            '{"fox":{"tone":3}}' => false,
        ] + $refused;
        $nestedPair = ['anyOf' => [['anyOf' => [$ref('Amber'), $ref('Coral')]], $ref('Scarlet')]];
        $wrapper = ['oneOf' => [['anyOf' => [$ref('Amber')]], $ref('Scarlet')]];

        yield 'nested anyOf of two classes' => [$ref('Shade'), ['Shade' => $nestedPair], $threeClasses];
        yield 'one-member anyOf wrapper' => [$ref('Shade'), ['Shade' => $wrapper], $twoClasses];
        yield 'member that is a union component' => [
            $ref('Shade'),
            ['Mix' => ['anyOf' => [$ref('Amber'), $ref('Coral')]], 'Shade' => ['anyOf' => [$ref('Mix'), $ref('Scarlet')]]],
            $threeClasses,
        ];
        yield 'list item, nested anyOf of two classes' => [
            ['type' => 'array', 'items' => $ref('Shade')],
            ['Shade' => $nestedPair],
            [
                '{"fox":[{"tone":3}]}' => true,
                '{"fox":[{"hue":"a"},{"shade":false}]}' => true,
                '{"fox":[{"zz":1}]}' => false,
                '{"fox":[{"hue":"x","shade":true}]}' => false,
            ],
        ];
        yield 'nested anyOf of two classes, on the property' => [$nestedPair, [], $threeClasses, [GenerationMode::Symfony]];
        yield 'one-member anyOf wrapper, on the property' => [$wrapper, [], $twoClasses, [GenerationMode::Symfony]];
    }

    /**
     * @return iterable<string, array{0: array<string, array<string, mixed>>, 1: array<string, mixed>, 2: array<string, bool>, 3?: array<string, array<string, bool|null>>}>
     */
    public static function mapBehindASingleRefAllOfProvider(): iterable
    {
        $wrapped = ['allOf' => [['$ref' => '#/components/schemas/Mauve']]];
        $both = static function (array $payloads): array {
            $table = [];
            foreach ($payloads as $value => $accepted) {
                $table['{"ibis":' . $value . '}'] = $accepted;
                $table['{"emu":' . $value . '}'] = $accepted;
            }

            return $table;
        };
        $cobalt = [
            'type' => 'object',
            'properties' => ['okapi' => ['type' => 'integer'], 'hyena' => ['type' => 'string', 'maxLength' => 0]],
        ];
        // Symfony: a scalar value of a map of requirement-free classes depends on the serializer release.
        $scalarValue = ['symfony' => ['{"ibis":{"ka":"x"}}' => null, '{"emu":{"ka":"x"}}' => null]];
        $cobaltPayloads = $both([
            '{"ka":{"okapi":2,"hyena":""}}' => true,
            '{}' => true,
            '{"ka":{"okapi":2.5}}' => false,
            '{"ka":{"okapi":null}}' => false,
            '{"ka":"x"}' => false,
            '{"ka":{"hyena":"i"}}' => false,
        ]);

        yield 'a $ref value' => [
            ['Mauve' => ['type' => 'object', 'additionalProperties' => ['$ref' => '#/components/schemas/Cobalt']], 'Cobalt' => $cobalt],
            $wrapped,
            $cobaltPayloads,
            $scalarValue,
        ];
        yield 'a $ref value, annotations beside the allOf' => [
            ['Mauve' => ['type' => 'object', 'additionalProperties' => ['$ref' => '#/components/schemas/Cobalt']], 'Cobalt' => $cobalt],
            $wrapped + ['description' => 'Wrapped.', 'readOnly' => false],
            $cobaltPayloads,
            $scalarValue,
        ];
        yield 'a $ref value, nullable beside the allOf' => [
            ['Mauve' => ['type' => 'object', 'additionalProperties' => ['$ref' => '#/components/schemas/Cobalt']], 'Cobalt' => $cobalt],
            $wrapped + ['nullable' => true],
            ['{"ibis":null}' => true] + $cobaltPayloads,
            $scalarValue,
        ];
        yield 'an inline value with an enum' => [
            ['Mauve' => ['type' => 'object', 'additionalProperties' => [
                'type' => 'object',
                'properties' => ['ferret' => ['type' => 'integer', 'enum' => [-36, -24]]],
                'required' => ['ferret'],
            ]]],
            $wrapped,
            $both([
                '{"ka":{"ferret":-24}}' => true,
                '{"ka":{"ferret":-102}}' => false,
                '{"ka":{}}' => false,
                '{"ka":"x"}' => false,
            ]),
        ];
        yield 'an inline value with a string enum and a bound' => [
            ['Mauve' => ['type' => 'object', 'additionalProperties' => [
                'type' => 'object',
                'properties' => ['hyena' => ['type' => 'string', 'maxLength' => 0], 'kind' => ['type' => 'string', 'enum' => ['red']]],
            ]]],
            $wrapped,
            $both([
                '{"ka":{"hyena":"","kind":"red"}}' => true,
                '{"ka":{"hyena":"i"}}' => false,
                '{"ka":{"kind":"zzq"}}' => false,
            ]),
        ];
        yield 'a discriminated union value' => [
            [
                'Coral' => [
                    'type' => 'object',
                    'properties' => ['kind' => ['type' => 'string', 'enum' => ['circle']], 'robin' => ['type' => 'string', 'enum' => ['red']]],
                    'required' => ['kind', 'robin'],
                ],
                'Umber' => [
                    'type' => 'object',
                    'properties' => ['kind' => ['type' => 'string', 'enum' => ['hexagon']], 'raven' => ['type' => 'boolean']],
                    'required' => ['kind'],
                ],
                'Crimson' => [
                    'oneOf' => [['$ref' => '#/components/schemas/Coral'], ['$ref' => '#/components/schemas/Umber']],
                    'discriminator' => [
                        'propertyName' => 'kind',
                        'mapping' => ['circle' => '#/components/schemas/Coral', 'hexagon' => '#/components/schemas/Umber'],
                    ],
                ],
                'Mauve' => ['type' => 'object', 'additionalProperties' => ['$ref' => '#/components/schemas/Crimson']],
            ],
            $wrapped,
            $both([
                '{"ka":{"kind":"circle","robin":"red"}}' => true,
                '{"ka":{"kind":"hexagon"}}' => true,
                '{"ka":{"kind":"zzq"}}' => false,
                '{"ka":{"kind":"circle","robin":"blue"}}' => false,
            ]),
        ];
        // Pinned: a list behind the same `allOf` was unwrapped already.
        yield 'a list component' => [
            ['Mauve' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Cobalt']], 'Cobalt' => $cobalt],
            $wrapped,
            $both([
                '[{"okapi":2}]' => true,
                '[{"okapi":2.5}]' => false,
                '["x"]' => false,
                '[{"hyena":"i"}]' => false,
            ]),
            [
                'symfony' => ['{"ibis":["x"]}' => null, '{"emu":["x"]}' => null],
            ],
        ];
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function nestedAllOfPartProvider(): iterable
    {
        $kiwi = ['properties' => ['kiwi' => ['type' => 'integer']], 'required' => ['kiwi']];

        yield 'typed part over an allOf' => [['allOf' => [['type' => 'object', 'allOf' => [$kiwi]]]]];
        yield 'bare part over a typed allOf' => [['allOf' => [['allOf' => [['type' => 'object'] + $kiwi]]]]];
        yield 'three levels' => [['allOf' => [['allOf' => [['allOf' => [['type' => 'object'] + $kiwi]]]]]]];
        yield 'nested part beside a sibling part' => [['allOf' => [['type' => 'object'], ['allOf' => [$kiwi]]]]];
        yield 'nested part naming a $ref beside a property' => [['allOf' => [['allOf' => [
            ['$ref' => '#/components/schemas/Kiwi'],
            ['properties' => ['plum' => ['type' => 'string']]],
        ]]]]];
        // Pinned: one level, and an `allOf` beside `type: object` on the property itself.
        yield 'one level' => [['allOf' => [['type' => 'object'] + $kiwi]]];
        yield 'allOf beside type on the property' => [['type' => 'object', 'allOf' => [$kiwi]]];
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>, 1: array<string, bool>, 2?: array<string, array<string, bool|null>>}>
     */
    public static function objectOnlyByAllOfProvider(): iterable
    {
        $crane = ['type' => 'object', 'properties' => ['crane' => ['type' => 'string']]];
        $list = static fn(array $items): array => ['type' => 'array', 'items' => $items];
        $listPayloads = [
            '{"fox":[{"crane":"a"}]}' => true,
            '{"fox":[[1,2]]}' => false,
            '{"fox":[["a"]]}' => false,
            '{"fox":[5]}' => false,
            '{"fox":[{"crane":1}]}' => false,
        ];

        // Cause: the object is an `allOf`.
        yield 'list item allOf' => [$list(['allOf' => [$crane]]), $listPayloads];
        yield 'list item anyOf of an allOf and null' => [
            $list(['anyOf' => [['allOf' => [['type' => 'object']]], ['type' => 'null']]]),
            ['{"fox":[{},null]}' => true, '{"fox":[[1,2]]}' => false, '{"fox":[5]}' => false],
        ];
        yield 'list item anyOf of a two-member allOf and null' => [
            $list(['anyOf' => [
                ['allOf' => [$crane, ['type' => 'object', 'properties' => ['fox' => ['type' => 'string']]]]],
                ['type' => 'null'],
            ]]),
            $listPayloads + ['{"fox":[null]}' => true],
        ];
        yield 'map value allOf' => [
            ['type' => 'object', 'additionalProperties' => ['allOf' => [['type' => 'object']]]],
            ['{"fox":{"a":{}}}' => true, '{"fox":{"a":[1,2]}}' => false, '{"fox":{"a":5}}' => false],
        ];
        // Neighbours: no `allOf`, and the `allOf` on the property itself.
        yield 'list item anyOf of an object and null' => [$list(['anyOf' => [$crane, ['type' => 'null']]]), $listPayloads];
        yield 'property allOf' => [
            ['allOf' => [$crane]],
            ['{"fox":{"crane":"a"}}' => true, '{"fox":[1,2]}' => false, '{"fox":{"crane":1}}' => false],
        ];
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>, 1: array<string, mixed>, 2: array<string, bool>, 3?: array<string, array<string, bool|null>>}>
     */
    public static function refWithSiblingsBesideAnObjectMemberProvider(): iterable
    {
        $sienna = ['type' => 'object', 'properties' => ['tern' => ['type' => 'string']], 'required' => ['tern']];
        $ravenBranch = ['$ref' => '#/components/schemas/Sienna', 'properties' => ['raven' => ['type' => 'integer', 'enum' => [0]]]];
        $booleanMap = ['type' => 'object', 'additionalProperties' => ['type' => 'boolean']];
        // Symfony types a union of a class and a map `array`, builds no class, and leaves the class
        // branch to the class that is never built (`x-php-checked-by-class`), its property enums moved
        // into enum types the array does not hold. An inline object member beside a map loses its enums
        // the same way. Not this question; left unasserted there.
        $unbuiltInSymfony = static fn(array $payloads): array => ['symfony' => array_fill_keys(keys: $payloads, value: null)];

        // Cause: beside a map, the branch was spelled by its siblings alone.
        yield 'beside a map' => [
            ['anyOf' => [$ravenBranch, $booleanMap]],
            $sienna,
            [
                '{"bison":{"tern":5}}' => false,
                '{"bison":{"raven":3}}' => false,
                '{"bison":{"tern":"a","raven":3}}' => false,
                '{"bison":{"tern":"a","raven":0}}' => true,
                '{"bison":{"tern":"a"}}' => true,
                '{"bison":{"lynx":true}}' => true,
                '{"bison":{"lynx":1}}' => false,
            ],
            $unbuiltInSymfony(['{"bison":{"tern":5}}', '{"bison":{"raven":3}}', '{"bison":{"tern":"a","raven":3}}', '{"bison":{"lynx":1}}']),
        ];
        yield 'beside a map, target requires nothing' => [
            ['anyOf' => [$ravenBranch, $booleanMap]],
            ['type' => 'object', 'properties' => ['tern' => ['type' => 'string']]],
            [
                '{"bison":{"raven":3}}' => false,
                '{"bison":{"raven":0}}' => true,
                '{"bison":{"tern":"a"}}' => true,
                '{"bison":{"tern":5}}' => false,
            ],
            $unbuiltInSymfony(['{"bison":{"raven":3}}', '{"bison":{"tern":5}}']),
        ];
        yield 'beside a map and a list' => [
            ['anyOf' => [
                ['$ref' => '#/components/schemas/Sienna', 'properties' => ['stoat' => ['type' => 'string'], 'raven' => ['type' => 'integer', 'enum' => [0]]]],
                ['allOf' => [['type' => 'string'], []]],
                ['type' => 'array', 'maxItems' => 3],
                $booleanMap,
            ]],
            $sienna,
            [
                '{"bison":{"raven":-65}}' => false,
                '{"bison":{"tern":"a","raven":-65}}' => false,
                '{"bison":{"tern":"a","raven":0}}' => true,
                '{"bison":"a"}' => true,
                '{"bison":[1]}' => true,
            ],
            $unbuiltInSymfony(['{"bison":{"raven":-65}}', '{"bison":{"tern":"a","raven":-65}}']),
        ];

        // Cause: a scalar member spelled by a composition counted as admitting an object.
        $shortTern = ['type' => 'object', 'properties' => ['tern' => ['type' => 'string', 'maxLength' => 1]]];
        $stoatBranch = ['$ref' => '#/components/schemas/Sienna', 'properties' => ['stoat' => ['type' => 'string']]];
        $scalarPayloads = [
            '{"bison":{"tern":"c0"}}' => false,
            '{"bison":{"tern":"c"}}' => true,
            '{"bison":{"stoat":5}}' => false,
            '{"bison":"a"}' => true,
            '{"bison":[1]}' => true,
            '{"bison":5}' => false,
        ];
        yield 'beside an allOf string' => [
            ['anyOf' => [$stoatBranch, ['allOf' => [['type' => 'string']]], ['type' => 'array']]],
            $shortTern,
            $scalarPayloads,
        ];
        yield 'beside an allOf string and an empty member' => [
            ['anyOf' => [$stoatBranch, ['allOf' => [['type' => 'string'], []]], ['type' => 'array']]],
            $shortTern,
            $scalarPayloads,
        ];
        yield 'beside a oneOf of scalars' => [
            ['anyOf' => [$stoatBranch, ['oneOf' => [['type' => 'string'], ['type' => 'integer']]], ['type' => 'array']]],
            $shortTern,
            [...$scalarPayloads, '{"bison":5}' => true, '{"bison":true}' => false],
        ];
        // Neighbours: a plain scalar member, and a member that does admit an object through a composition.
        yield 'beside a plain string' => [
            ['anyOf' => [$stoatBranch, ['type' => 'string'], ['type' => 'array']]],
            $shortTern,
            $scalarPayloads,
        ];
        yield 'beside an anyOf with a map' => [
            ['anyOf' => [$stoatBranch, ['anyOf' => [['type' => 'string'], $booleanMap]]]],
            $shortTern,
            [
                '{"bison":{"tern":"c0"}}' => false,
                '{"bison":{"tern":"c"}}' => true,
                '{"bison":"a"}' => true,
                '{"bison":{"lynx":true}}' => true,
            ],
            $unbuiltInSymfony(['{"bison":{"tern":"c0"}}']),
        ];
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>, 1: array<string, bool>, 2?: array<string, array<string, bool|null>>}>
     */
    public static function objectByAllOfAloneProvider(): iterable
    {
        $payloads = ['{"bark":{}}' => true, '{"bark":{"a":1}}' => true, '{"bark":[]}' => false, '{"bark":5}' => false];
        // Symfony and yii3 take a JSON list for an object: README.support-matrix, "a JSON array for a
        // `type: object` property".
        // Laravel and laravel-data take `[]` as the empty object a PHP client sends (`json_encode([])`):
        // README.support-matrix, the EMPTY JSON container row.
        $listTakenForAnObject = [
            'symfony' => ['{"bark":[]}' => null],
            'yii3' => ['{"bark":[]}' => null],
            'laravel' => ['{"bark":[]}' => true],
            'laravel-data' => ['{"bark":[]}' => true],
        ];

        // Cause: the object is an `allOf`.
        yield 'allOf object' => [['allOf' => [['type' => 'object']]], $payloads, $listTakenForAnObject];
        yield 'allOf object and an empty member' => [['allOf' => [['type' => 'object'], []]], $payloads, $listTakenForAnObject];
        // Neighbours: the plain object, and an `allOf` that also names a non-object type.
        yield 'object' => [['type' => 'object'], $payloads, $listTakenForAnObject];
        // Parts that disagree on `type` admit no value. yii3 declares the property as its `string` part,
        // and its hydrator dropped the object it could not cast to one, so the payload read as one
        // without the key and was accepted — until that part's raw type rule refused it.
        yield 'allOf object and string' => [
            ['allOf' => [['type' => 'object'], ['type' => 'string']]],
            ['{"bark":{}}' => false, '{"bark":{"a":1}}' => false, '{"bark":"a"}' => false, '{"bark":5}' => false, '{}' => true],
        ];
        yield 'allOf integer and string' => [
            ['allOf' => [['type' => 'integer'], ['type' => 'string']]],
            ['{"bark":{}}' => false, '{"bark":[1]}' => false, '{"bark":"a"}' => false, '{"bark":5}' => false, '{"bark":"5"}' => false, '{}' => true],
        ];
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>, 1: array<string, bool>, 2?: array<string, array<string, bool|null>>}>
     */
    public static function unionSiblingsProvider(): iterable
    {
        $tagged = static fn(string $own, string $ownType, array $extra = []): array => [
            'type' => 'object',
            'required' => ['kind'],
            'properties' => ['kind' => ['type' => 'string', ...$extra], $own => ['type' => $ownType]],
        ];
        $members = [
            'Mail' => $tagged('stamp', 'string'),
            'Crate' => $tagged('slats', 'integer'),
        ];
        $enumMembers = [
            'Mail' => $tagged('stamp', 'string', ['enum' => ['mail']]),
            'Crate' => $tagged('slats', 'integer', ['enum' => ['crate']]),
        ];
        $union = [['$ref' => '#/components/schemas/Mail'], ['$ref' => '#/components/schemas/Crate']];
        $discriminator = [
            'propertyName' => 'kind',
            'mapping' => ['mail' => '#/components/schemas/Mail', 'crate' => '#/components/schemas/Crate'],
        ];
        $probe = static fn(array $plain): array => ['type' => 'object', 'properties' => ['plain' => $plain]];
        $tagPayloads = [
            '{"plain":{"kind":"mail","stamp":"s"}}' => true,
            '{"plain":{"kind":"crate","slats":2}}' => true,
            '{"plain":{"kind":"crate","slats":"x"}}' => false,
            '{"plain":{"kind":"mail","stamp":5}}' => false,
        ];
        $ownValue = ['type' => 'object', 'properties' => ['value' => ['type' => 'integer']]];
        // Symfony's serializer keeps no key the member it builds does not declare, so a key only the
        // union's own `properties` name is gone before anything validates: README.support-matrix, "a
        // property beside a union of classes".
        $droppedInSymfony = static fn(array $payloads): array => ['symfony' => array_fill_keys(keys: $payloads, value: null)];
        // Without a discriminator symfony builds the member whose class name sorts first (`Crate`):
        // README.support-matrix, "an object only a member whose class name does not sort first …".
        $sortedFirstInSymfony = static fn(array $payloads): array => ['symfony' => array_fill_keys(keys: $payloads, value: null)];
        $valuePayloads = [
            '{"plain":{"kind":"mail","value":"x"}}' => false,
            '{"plain":{"kind":"mail","value":1}}' => true,
            '{"plain":{"kind":"crate","slats":2,"value":3}}' => true,
            '{"plain":{"kind":"crate","slats":"x","value":3}}' => false,
        ];

        // Cause: `type: object` beside an inline discriminated union.
        yield 'inline discriminated, type object' => [
            ['Probe' => $probe(['type' => 'object', 'oneOf' => $union, 'discriminator' => $discriminator]), ...$members],
            $tagPayloads,
        ];
        // Neighbour: the same union without `type`.
        yield 'inline discriminated' => [
            ['Probe' => $probe(['oneOf' => $union, 'discriminator' => $discriminator]), ...$members],
            $tagPayloads,
        ];

        // Cause: own properties beside a discriminated union component.
        yield 'discriminated component with own properties' => [
            ['Probe' => $probe(['$ref' => '#/components/schemas/Parcel']), 'Parcel' => [...$ownValue, 'oneOf' => $union, 'discriminator' => $discriminator], ...$members],
            $valuePayloads,
            $droppedInSymfony(['{"plain":{"kind":"mail","value":"x"}}']),
        ];
        // The members declare `value` too, so every mode holds it — symfony included.
        $declaringValue = ['type' => 'object', 'required' => ['kind', 'value'], 'properties' => ['kind' => ['type' => 'string'], 'value' => ['type' => 'integer']]];
        yield 'discriminated component with own properties the members declare' => [
            [
                'Probe' => $probe(['$ref' => '#/components/schemas/Parcel']),
                'Parcel' => [
                    'type' => 'object',
                    'required' => ['value'],
                    'properties' => ['value' => ['type' => 'integer', 'minimum' => 0]],
                    'oneOf' => $union,
                    'discriminator' => $discriminator,
                ],
                'Mail' => $declaringValue,
                'Crate' => $declaringValue,
            ],
            [
                '{"plain":{"kind":"mail","value":-1}}' => false,
                '{"plain":{"kind":"crate","value":-1}}' => false,
                '{"plain":{"kind":"mail","value":1}}' => true,
                '{"plain":{"kind":"crate","value":2}}' => true,
                '{"plain":{"kind":"mail"}}' => false,
            ],
        ];
        // Cause: own properties beside an inline discriminated union.
        yield 'inline discriminated with own properties' => [
            ['Probe' => $probe([...$ownValue, 'oneOf' => $union, 'discriminator' => $discriminator]), ...$members],
            $valuePayloads,
            $droppedInSymfony(['{"plain":{"kind":"mail","value":"x"}}']),
        ];
        yield 'inline discriminated with own required and maxLength' => [
            ['Probe' => $probe([
                'type' => 'object',
                'required' => ['value'],
                'properties' => ['value' => ['type' => 'integer'], 'note' => ['type' => 'string', 'maxLength' => 2]],
                'oneOf' => $union,
                'discriminator' => $discriminator,
            ]), ...$members],
            [
                '{"plain":{"kind":"mail"}}' => false,
                '{"plain":{"kind":"mail","value":5,"note":"long"}}' => false,
                '{"plain":{"kind":"mail","value":5,"note":"ok"}}' => true,
                '{"plain":{"kind":"crate","slats":1,"value":1}}' => true,
            ],
            $droppedInSymfony(['{"plain":{"kind":"mail"}}', '{"plain":{"kind":"mail","value":5,"note":"long"}}']),
        ];
        yield 'inline anyOf with own required and maxLength' => [
            ['Probe' => $probe([
                'type' => 'object',
                'required' => ['value'],
                'properties' => ['value' => ['type' => 'integer'], 'note' => ['type' => 'string', 'maxLength' => 2]],
                'anyOf' => $union,
            ]), ...$enumMembers],
            [
                '{"plain":{"kind":"mail"}}' => false,
                '{"plain":{"kind":"mail","value":5,"note":"long"}}' => false,
                '{"plain":{"kind":"mail","value":5,"note":"ok"}}' => true,
                '{"plain":{"kind":"crate","slats":1,"value":1}}' => true,
            ],
            $sortedFirstInSymfony(['{"plain":{"kind":"mail"}}', '{"plain":{"kind":"mail","value":5,"note":"long"}}', '{"plain":{"kind":"mail","value":5,"note":"ok"}}']),
        ];
        // Cause: an undiscriminated union component with own properties.
        yield 'undiscriminated component with own properties' => [
            ['Probe' => $probe(['$ref' => '#/components/schemas/Parcel']), 'Parcel' => [...$ownValue, 'oneOf' => $union], ...$enumMembers],
            [...$valuePayloads, '{"plain":{"kind":"mail","stamp":"s"}}' => true],
        ];
        yield 'inline undiscriminated with own properties' => [
            ['Probe' => $probe([...$ownValue, 'oneOf' => $union]), ...$enumMembers],
            [...$valuePayloads, '{"plain":{"kind":"mail","stamp":"s"}}' => true],
            $sortedFirstInSymfony(['{"plain":{"kind":"mail","value":"x"}}', '{"plain":{"kind":"mail","value":1}}', '{"plain":{"kind":"mail","stamp":"s"}}']),
        ];

        // Cause: held as the decoded value — a list item, a map value — a discriminated union was a
        // `oneOf` of its members' schemas, and the tag was read only once exactly one had matched.
        yield 'list and map of an inline discriminated union' => [
            ['Probe' => ['type' => 'object', 'properties' => [
                'list' => ['type' => 'array', 'items' => ['oneOf' => $union, 'discriminator' => $discriminator]],
                'map' => ['type' => 'object', 'additionalProperties' => ['oneOf' => $union, 'discriminator' => $discriminator]],
                'orNull' => ['type' => 'array', 'items' => ['oneOf' => [...$union, ['type' => 'null']], 'discriminator' => $discriminator]],
            ]], ...$members],
            [
                '{"list":[{"kind":"mail","stamp":"s"}]}' => true,
                '{"list":[{"kind":"crate","slats":2}]}' => true,
                '{"list":[{"kind":"crate","slats":"x"}]}' => false,
                '{"list":[{"kind":"zebra"}]}' => false,
                '{"map":{"a":{"kind":"mail","stamp":"s"}}}' => true,
                '{"map":{"a":{"kind":"crate","slats":"x"}}}' => false,
                '{"orNull":[null,{"kind":"mail","stamp":"s"}]}' => true,
                '{"orNull":[{"kind":"crate","slats":"x"}]}' => false,
            ],
        ];
        // The same check on the items of a list of an undiscriminated union component.
        yield 'list of an undiscriminated component with own properties' => [
            [
                'Probe' => $probe(['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Parcel']]),
                'Parcel' => [...$ownValue, 'oneOf' => $union],
                ...$enumMembers,
            ],
            [
                '{"plain":[{"kind":"crate","value":"x"}]}' => false,
                '{"plain":[{"kind":"crate","value":1}]}' => true,
                '{"plain":[{"kind":"crate","slats":"x"}]}' => false,
            ],
        ];

        // Cause: a second null branch in a nullable union component.
        $olive = ['type' => 'object', 'required' => ['leaf'], 'properties' => ['leaf' => ['type' => 'string']]];
        $teal = ['type' => 'object', 'required' => ['fin'], 'properties' => ['fin' => ['type' => 'integer']]];
        $shade = ['$ref' => '#/components/schemas/Shade'];
        yield 'nullable union component' => [
            [
                'Probe' => ['type' => 'object', 'properties' => [
                    'one' => $shade,
                    'many' => ['type' => 'array', 'items' => $shade],
                    'map' => ['type' => 'object', 'additionalProperties' => $shade],
                ]],
                'Shade' => ['oneOf' => [['$ref' => '#/components/schemas/Olive'], ['$ref' => '#/components/schemas/Teal'], ['type' => 'null']]],
                'Olive' => $olive,
                'Teal' => $teal,
            ],
            [
                '{"one":null}' => true,
                '{"many":[null]}' => true,
                '{"map":{"a":null}}' => true,
                '{"one":{"leaf":"a"}}' => true,
                '{"many":[{"fin":1},null]}' => true,
                '{"one":{"leaf":5}}' => false,
                '{"many":[{"fin":"x"}]}' => false,
            ],
        ];
    }

    /**
     * @return iterable<string, array{0: array<string, bool>}>
     */
    public static function deepObjectShapeProvider(): iterable
    {
        // Cause: no raw path two containers down.
        yield 'a list where the object is' => [[
            '{"ivies":[[[]]]}' => false,
            '{"ivies":[[[1]]]}' => false,
            '{"reed":{"k":[[1]]}}' => false,
            '{"pond":{"a":{"b":[1]}}}' => false,
            '{"lily":[{"a":[1]}]}' => false,
            '{"vine":[[["x"]]]}' => false,
            '{"vine":[[{"hue":"x","tint":[1]}]]}' => false,
        ]];
        // Neighbours: one container down was refused already, and the objects themselves pass.
        yield 'one level down and the objects' => [[
            '{"moss":[[1]]}' => false,
            '{"oak":{"leaf":[1]}}' => false,
            '{"ivies":[[{}]]}' => true,
            '{"ivies":[[{"a":1}]]}' => true,
            '{"reed":{"k":[{}]}}' => true,
            '{"pond":{"a":{"b":{}}}}' => true,
            '{"lily":[{"a":{}}]}' => true,
            '{"vine":[[{"hue":"x","tint":{}}]]}' => true,
            '{"moss":[{}]}' => true,
        ]];
    }

    /**
     * @return iterable<string, array{0: string, 1: array<string, mixed>, 2: array<string, mixed>, 3: array<string, bool>, 4?: array<string, array<string, bool|null>>}>
     */
    public static function nullablePropertyOfAnInlinedItemProvider(): iterable
    {
        $cat = ['$ref' => '#/components/schemas/Cat'];
        $payloads = [
            // Cause: the inlined property lost its `nullable`.
            '{"nullWrapped":[{"colour":null}]}' => true,
            '{"grid":[[{"colour":null}]]}' => true,
            // Neighbours: a wrong type is still refused there, a valid value passes, and the paths a
            // class answers for already took null.
            '{"nullWrapped":[{"colour":5}]}' => false,
            '{"nullWrapped":[{"colour":"red"}]}' => true,
            '{"nullWrapped":[null]}' => true,
            '{"grid":[[{"colour":5}]]}' => false,
            '{"grid":[[{"colour":"red"}]]}' => true,
            '{"plain":[{"colour":null}]}' => true,
            '{"plain":[{"colour":5}]}' => false,
            '{"single":{"colour":null}}' => true,
            '{"single":{"colour":5}}' => false,
            // A property that does not admit null keeps refusing it, and stays required.
            '{"pack":[[{"hue":null}]]}' => false,
            '{"pack":[[{}]]}' => false,
            '{"pack":[[{"hue":"red"}]]}' => true,
        ];

        yield '3.0 allOf and nullable' => ['3.0.3', ['allOf' => [$cat], 'nullable' => true], ['type' => 'string', 'nullable' => true], $payloads];
        yield '3.1 anyOf with null' => [
            '3.1.0',
            ['anyOf' => [$cat, ['type' => 'null']]],
            ['type' => ['string', 'null']],
            $payloads,
        ];
    }

    /**
     * @return iterable<string, array{0: array<string, bool>}>
     */
    public static function denseKeyedObjectForAListProvider(): iterable
    {
        // Cause: only an empty `{}` was refused where a `list` rule stands.
        yield 'an object keyed 0..n-1' => [[
            '{"leaf":{"0":1,"1":2}}' => false,
            '{"leaf":{"0":1}}' => false,
            '{"cell":{"0":[1]}}' => false,
            '{"cell":[{"0":1}]}' => false,
        ]];
        // Neighbours: the lists, a sparse object, the empty object, and a union that admits the object.
        yield 'lists and the object member' => [[
            '{"leaf":[1,2]}' => true,
            '{"leaf":{"1":1}}' => false,
            '{"leaf":{}}' => false,
            '{"cell":[[1],[]]}' => true,
            '{"mix":{"0":1}}' => true,
            '{"mix":[1]}' => true,
        ]];
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>}>
     */
    public static function annotatedNullableRefMemberVersions(): iterable
    {
        yield '3.0 nullable' => ['3.0.3', ['type' => 'object', 'nullable' => true]];
        yield '3.1 type null' => ['3.1.0', ['type' => ['object', 'null']]];
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function nullableMemberSwitch(): iterable
    {
        yield 'members refuse null' => [false];
        yield 'a member admits null' => [true];
    }

    /**
     * @return iterable<string, array{array<string, mixed>, array<string, bool>}>
     */
    public static function listOfAnAllOfWrappedUnionCases(): iterable
    {
        $members = ['oneOf' => [['$ref' => '#/components/schemas/Cat'], ['$ref' => '#/components/schemas/Dog']]];
        yield 'discriminated' => [
            $members + ['discriminator' => ['propertyName' => 'kind', 'mapping' => [
                'cat' => '#/components/schemas/Cat',
                'dog' => '#/components/schemas/Dog',
            ]]],
            ['{"kind":"cat","paw":1}' => true, '{"kind":"dog"}' => true, '{"kind":"cat"}' => false],
        ];
        yield 'undiscriminated' => [
            $members,
            ['{"kind":"cat"}' => true, '{"kind":"cat","paw":1}' => false, '{"paw":1}' => false],
        ];
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function referenceAnnotationSwitch(): iterable
    {
        yield 'bare reference' => [false];
        yield 'annotated reference' => [true];
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function discriminatorSwitch(): iterable
    {
        yield 'with a discriminator' => [true];
        yield 'without a discriminator' => [false];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function openApiVersions(): iterable
    {
        yield '3.0' => ['3.0.3'];
        yield '3.1' => ['3.1.0'];
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>, array<string, bool>}>
     */
    public static function valueUnionComponents(): iterable
    {
        $map = ['type' => 'object', 'additionalProperties' => ['type' => 'string']];
        $scalars = [['type' => 'string'], ['type' => 'integer']];
        $mapOrInt = ['anyOf' => [$map, ['type' => 'integer']]];
        $fourKeys = '{"a":"x","b":"x","c":"x","d":"x"}';

        yield 'scalars beside minimum' => [
            'mn',
            ['anyOf' => $scalars, 'minimum' => 3],
            ['5' => true, '"s"' => true, '1' => false, '{"a":"x"}' => false, 'true' => false],
        ];
        yield 'scalars beside maxLength' => [
            'ml',
            ['anyOf' => $scalars, 'maxLength' => 2],
            ['5' => true, '"ab"' => true, '"abc"' => false, '{"a":"b"}' => false],
        ];
        yield 'map or integer beside maxProperties' => [
            'mp',
            [...$mapOrInt, 'maxProperties' => 3],
            ['5' => true, '{"a":"x"}' => true, $fourKeys => false, '{"a":1}' => false, '"s"' => false],
        ];
        yield 'object or integer beside maxProperties' => [
            'ob',
            ['anyOf' => [['type' => 'object', 'properties' => array_fill_keys(keys: ['k', 'p', 'q', 'r'], value: ['type' => 'string'])], ['type' => 'integer']], 'maxProperties' => 3],
            ['5' => true, '{"k":"x"}' => true, '{"k":1}' => false, '{"k":"x","p":"x","q":"x","r":"x"}' => false, '"s"' => false],
        ];
        yield 'map or list beside maxProperties' => [
            'ls',
            ['anyOf' => [$map, ['type' => 'array', 'items' => ['type' => 'string']]], 'maxProperties' => 3],
            ['{"a":"x"}' => true, '["x"]' => true, $fourKeys => false, '[1]' => false, '5' => false],
        ];
        yield 'oneOf map or string beside minProperties' => [
            'on',
            ['oneOf' => [$map, ['type' => 'string']], 'minProperties' => 1],
            ['"s"' => true, '{"a":"x"}' => true, '{}' => false, '5' => false],
        ];
        yield 'two objects beside maxProperties' => [
            'tw',
            ['anyOf' => [['$ref' => '#/components/schemas/Olive'], ['$ref' => '#/components/schemas/Amber']], 'maxProperties' => 1],
            ['{"k":"x"}' => true, '{"m":1}' => true, '{"k":"x","m":1}' => false, '5' => false],
        ];
        yield 'map or integer alone' => [
            'nm',
            $mapOrInt,
            ['5' => true, '{"a":"x"}' => true, '{"a":1}' => false, '"s"' => false],
        ];
        yield 'allOf around map or integer' => [
            'wa',
            ['allOf' => [$mapOrInt]],
            ['5' => true, '{"a":"x"}' => true, '{"a":1}' => false, '"s"' => false],
        ];
        yield 'allOf around scalars and a key count' => [
            'wb',
            ['allOf' => [['anyOf' => $scalars], ['maxProperties' => 3]]],
            ['"s"' => true, '5' => true, '{"a":1}' => false],
        ];
        yield 'allOf around map or integer and a minimum' => [
            'wc',
            ['allOf' => [$mapOrInt, ['minimum' => 3]]],
            ['5' => true, '1' => false, '{"a":"x"}' => true, '{"a":1}' => false],
        ];
        yield 'allOf around map or integer and a key count' => [
            'wr',
            ['allOf' => [$mapOrInt, ['maxProperties' => 3]]],
            ['5' => true, '{"a":"x"}' => true, $fourKeys => false, '{"a":1}' => false],
        ];
        yield 'allOf around list or integer and a minimum' => [
            'wd',
            ['allOf' => [['anyOf' => [['type' => 'array', 'items' => ['type' => 'string']], ['type' => 'integer']]], ['minimum' => 3]]],
            ['["x"]' => true, '5' => true, '1' => false, '[1]' => false],
        ];
        yield 'a branch that only requires a key' => [
            'rq',
            ['anyOf' => [['required' => ['yak']], ['type' => 'object', 'properties' => ['owl' => ['type' => 'string']], 'required' => ['owl']]]],
            ['5' => true, '{"yak":1}' => true, '{"owl":"x"}' => true, '{"owl":1}' => false, '{}' => false],
        ];
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>, 1: array<string, mixed>, 2: array<string, bool|null>, 3?: list<GenerationMode>}>
     */
    public static function rawObjectAgainstTypedPropertiesCases(): iterable
    {
        $amber = ['$ref' => '#/components/schemas/Amber'];
        $teal = ['$ref' => '#/components/schemas/Teal'];
        $intMap = ['type' => 'object', 'additionalProperties' => ['type' => 'integer']];
        $closedLemur = ['type' => 'object', 'properties' => ['lemur' => ['type' => 'string']], 'additionalProperties' => false];
        $colours = ['type' => 'string', 'enum' => ['violet', 'blue']];

        yield 'enum property beside an integer map' => [
            ['bison' => $colours],
            ['oneOf' => [$amber, $intMap]],
            ['{"bison":"zzq"}' => false, '{"bison":3}' => true, '{"bison":"violet"}' => true, '{"lemur":"x"}' => true, '{"lemur":3}' => false, '{}' => false],
        ];
        yield 'nested class property beside an integer map' => [
            ['bison' => $teal],
            ['oneOf' => [$amber, $intMap]],
            ['{"bison":"zzq"}' => false, '{"bison":{"crane":1}}' => false, '{"bison":{"crane":7}}' => true, '{"bison":3}' => true],
        ];
        yield 'nested class property in an anyOf beside an integer map' => [
            ['bison' => $teal],
            ['oneOf' => [['anyOf' => [$amber, $closedLemur]], $intMap]],
            ['{"bison":3}' => true, '{"bison":{"crane":7}}' => true, '{"bison":{"crane":1}}' => false, '{"lemur":"x"}' => true],
        ];
        yield 'list of classes and enum beside an integer map' => [
            [
                'day' => ['type' => 'string', 'format' => 'date'],
                'pack' => ['type' => 'array', 'items' => $teal],
                'tint' => ['type' => 'string', 'enum' => ['red']],
            ],
            ['oneOf' => [$amber, $intMap]],
            [
                '{"pack":[{"crane":1}]}' => false,
                '{"tint":"blue"}' => false,
                '{"day":"x"}' => false,
                '{"pack":[{"crane":6}],"tint":"red","day":"2024-01-02"}' => true,
                '{"pack":[]}' => true,
            ],
        ];
        yield 'map of classes and list of enum values beside an integer map' => [
            [
                'flock' => ['type' => 'object', 'additionalProperties' => $teal],
                'hues' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => ['red', 'blue']]],
            ],
            ['oneOf' => [$amber, $intMap]],
            [
                '{"flock":{"k":{"crane":1}}}' => false,
                '{"flock":{"k":{"crane":6}}}' => true,
                '{"hues":["green"]}' => false,
                '{"hues":["red","blue"]}' => true,
            ],
        ];
        // A scalar item where the list holds classes: laravel and laravel-data built the member from the
        // validated array and crashed on it (a TypeError, `CannotCreateData`).
        yield 'scalar item of a list of classes beside an integer map' => [
            ['pack' => ['type' => 'array', 'items' => $teal]],
            ['oneOf' => [$amber, $intMap]],
            ['{"pack":["x"]}' => false, '{"pack":[{"crane":6}]}' => true],
        ];
        yield 'enum property in an anyOf beside a list' => [
            ['bison' => $colours],
            ['oneOf' => [['anyOf' => [$amber, $closedLemur]], ['type' => 'array', 'items' => ['type' => 'integer']]]],
            [
                '{"bison":"zzq","lemur":"red","egret":"bcabcabc"}' => false,
                '{"bison":"violet","lemur":"red"}' => true,
                '{"lemur":"red"}' => true,
                '[1]' => true,
            ],
        ];
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>, 1: array<string, bool>}>
     */
    public static function notBesideAClassCases(): iterable
    {
        $amber = ['$ref' => '#/components/schemas/Amber'];
        $notBlue = ['properties' => ['bison' => ['enum' => ['blue']]]];

        yield 'not beside a ref' => [
            [...$amber, 'not' => $notBlue],
            ['{"bison":"violet"}' => true, '{"bison":"blue"}' => false, '{"crane":1}' => false],
        ];
        yield 'not beside an allOf ref' => [
            ['allOf' => [$amber], 'not' => [...$notBlue, 'required' => ['bison']]],
            ['{"bison":"violet"}' => true, '{"bison":"blue"}' => false, '{"crane":1}' => true],
        ];
        yield 'not beside an allOf ref without required' => [
            ['allOf' => [$amber], 'not' => $notBlue],
            ['{"bison":"violet"}' => true, '{"bison":"blue"}' => false, '{"crane":1}' => false],
        ];
        yield 'not beside an inline object' => [
            ['type' => 'object', 'properties' => ['bison' => ['type' => 'string']], 'not' => ['properties' => ['bison' => ['minLength' => 4]]]],
            ['{"bison":"ab"}' => true, '{"bison":"abcd"}' => false, '{}' => false],
        ];
        yield 'not beside an inline object with required' => [
            ['type' => 'object', 'properties' => ['bison' => ['type' => 'string']], 'not' => ['properties' => ['bison' => ['const' => 'blue']], 'required' => ['bison']]],
            ['{"bison":"violet"}' => true, '{"bison":"blue"}' => false, '{}' => true],
        ];
        // Neighbours: the same `$ref` under anyOf and dependentSchemas, the latter beside `allOf` too.
        yield 'anyOf beside a ref' => [
            [...$amber, 'anyOf' => [['properties' => ['bison' => ['enum' => ['violet']]]], ['required' => ['crane']]]],
            ['{"bison":"violet"}' => true, '{"crane":1}' => true, '{"bison":"blue"}' => false],
        ];
        yield 'dependentSchemas beside a ref' => [
            [...$amber, 'dependentSchemas' => ['crane' => ['properties' => ['bison' => ['enum' => ['violet']]]]]],
            ['{"bison":"blue"}' => true, '{"crane":1,"bison":"violet"}' => true, '{"crane":1,"bison":"blue"}' => false],
        ];
        yield 'dependentSchemas beside an allOf ref' => [
            ['allOf' => [$amber], 'dependentSchemas' => ['crane' => ['properties' => ['bison' => ['enum' => ['violet']]]]]],
            ['{"bison":"blue"}' => true, '{"crane":1,"bison":"violet"}' => true, '{"crane":1,"bison":"blue"}' => false],
        ];
    }

    /**
     * What runtime, laravel and laravel-data write a payload back as — the modes that write one, so the
     * member that was BUILT shows, not just the verdict. Decoded, so the order of the keys is not
     * asserted: laravel-data writes a member's keys in its own order.
     *
     * @param array<string, mixed> $spec
     * @return list<mixed>
     */
    private function writtenBackByTheWritingModes(array $spec, string $key, string $json): array
    {
        $decoded = static fn(string $written): mixed => json_decode($written, true) ?? $written;

        return [
            $decoded($this->runtimeRoundTrip($spec, $key, $json)),
            $decoded($this->writtenBack(GenerationMode::Laravel, $spec, $key, $json)),
            $decoded($this->writtenBack(GenerationMode::LaravelData, $spec, $key, $json)),
        ];
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>, 1: array<string, bool|null>, 2?: list<string>}>
     */
    public static function allOfBranchObjectKeywordCases(): iterable
    {
        $probe = ['type' => 'object', 'properties' => ['urchin' => ['$ref' => '#/components/schemas/Cobalt']]];
        $crane = ['crane' => ['type' => 'string']];
        $closed = ['type' => 'object', 'properties' => $crane, 'additionalProperties' => false];
        $closedPayloads = [
            '{"urchin":{"crane":"a"}}' => true,
            '{"urchin":{}}' => true,
            '{"urchin":{"crane":"a","stray":"x"}}' => false,
            '{"urchin":{"crane":5}}' => false,
        ];

        // Pinned: the plain spelling, and a one-member `allOf` of a `$ref` parent.
        yield 'closed, plain' => [['Probe' => $probe, 'Cobalt' => $closed], $closedPayloads];
        yield 'closed parent of a one-member allOf' => [
            ['Probe' => $probe, 'Cobalt' => ['allOf' => [['$ref' => '#/components/schemas/Base']]], 'Base' => $closed],
            $closedPayloads,
        ];
        yield 'closed one-member allOf component' => [['Probe' => $probe, 'Cobalt' => ['allOf' => [$closed]]], $closedPayloads];
        yield 'closed one-member allOf, nested once more' => [['Probe' => $probe, 'Cobalt' => ['allOf' => [['allOf' => [$closed]]]]], $closedPayloads];
        yield 'closed one-member allOf inline' => [
            ['Probe' => ['type' => 'object', 'properties' => ['urchin' => ['allOf' => [$closed]]]]],
            $closedPayloads,
        ];
        yield 'closed branch of a two-branch allOf' => [
            ['Probe' => $probe, 'Cobalt' => ['allOf' => [$closed, ['type' => 'object', 'properties' => ['crane' => ['minLength' => 1]]]]]],
            [...$closedPayloads, '{"urchin":{"crane":""}}' => false],
        ];
        yield 'closed branch beside a $ref parent' => [
            [
                'Probe' => $probe,
                'Cobalt' => ['allOf' => [['$ref' => '#/components/schemas/Base'], $closed]],
                'Base' => ['type' => 'object', 'properties' => ['heron' => ['type' => 'string']]],
            ],
            [...$closedPayloads, '{"urchin":{"crane":"a","heron":"b"}}' => true],
        ];
        yield 'closed branch beside an open sibling branch' => [
            ['Probe' => $probe, 'Cobalt' => ['allOf' => [$closed, ['type' => 'object', 'properties' => ['heron' => ['type' => 'string']]]]]],
            [...$closedPayloads, '{"urchin":{"crane":"a","heron":"b"}}' => true],
        ];
        yield 'closed branch, a property declared beside the allOf' => [
            ['Probe' => $probe, 'Cobalt' => ['type' => 'object', 'properties' => ['heron' => ['type' => 'string']], 'allOf' => [$closed]]],
            [...$closedPayloads, '{"urchin":{"crane":"a","heron":"b"}}' => false, '{"urchin":{"heron":"b"}}' => false],
            ['{"urchin":{"crane":"a","heron":"b"}}', '{"urchin":{"heron":"b"}}'],
        ];

        // The class extends Mid, whose own branch closure it inherits beside its own branch's bound.
        yield 'closed branch of a parent beside a bounded branch' => [
            [
                'Probe' => $probe,
                'Cobalt' => ['allOf' => [['$ref' => '#/components/schemas/Mid'], ['type' => 'object', 'properties' => ['egret' => ['type' => 'string']], 'maxProperties' => 2]]],
                'Mid' => ['allOf' => [$closed, ['type' => 'object', 'properties' => ['heron' => ['type' => 'string']]]]],
            ],
            [
                '{"urchin":{"crane":"a","heron":"b"}}' => true,
                '{"urchin":{"crane":"a","stray":"x"}}' => false,
                '{"urchin":{"crane":5}}' => false,
            ],
        ];

        $typed = ['type' => 'object', 'properties' => $crane, 'additionalProperties' => ['type' => 'boolean']];
        $typedPayloads = [
            '{"urchin":{"crane":"a","egret":true}}' => true,
            '{"urchin":{"crane":"a","stray":{"zz":1}}}' => false,
            '{"urchin":{"crane":"a","stray":"y"}}' => false,
        ];
        yield 'additionalProperties schema, plain' => [['Probe' => $probe, 'Cobalt' => $typed], $typedPayloads];
        yield 'additionalProperties schema in a one-member allOf' => [['Probe' => $probe, 'Cobalt' => ['allOf' => [$typed]]], $typedPayloads];
        yield 'additionalProperties schema in a branch of two' => [
            ['Probe' => $probe, 'Cobalt' => ['allOf' => [$typed, ['type' => 'object', 'properties' => ['crane' => ['minLength' => 1]]]]]],
            $typedPayloads,
        ];

        $bounded = ['type' => 'object', 'properties' => [...$crane, 'heron' => ['type' => 'string']], 'maxProperties' => 1];
        $boundedPayloads = [
            '{"urchin":{"crane":"a"}}' => true,
            '{"urchin":{"crane":"a","heron":"b"}}' => false,
        ];
        yield 'maxProperties, plain' => [['Probe' => $probe, 'Cobalt' => $bounded], $boundedPayloads];
        yield 'maxProperties in a one-member allOf' => [['Probe' => $probe, 'Cobalt' => ['allOf' => [$bounded]]], $boundedPayloads];
        yield 'maxProperties in a branch of two' => [
            ['Probe' => $probe, 'Cobalt' => ['allOf' => [$bounded, ['type' => 'object', 'properties' => ['crane' => ['minLength' => 1]]]]]],
            $boundedPayloads,
        ];
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>, 1: array<string, mixed>, 2: array<string, bool|null>}>
     */
    public static function unionMemberOfAnotherDocumentCases(): iterable
    {
        $document = static fn(string $version, array $schemas): array => [
            'openapi' => $version,
            'info' => ['title' => 'T', 'version' => '1'],
            'paths' => [],
            'components' => ['schemas' => $schemas],
        ];
        $probe = static fn(array $properties): array => ['type' => 'object', 'properties' => $properties];
        $jadeaDocument = $document('3.0.3', [
            'Siennaa' => ['type' => 'boolean'],
            'Jadea' => ['type' => 'object', 'properties' => ['robin' => ['$ref' => '#/components/schemas/Siennaa']]],
        ]);
        $jadeaPayloads = [
            '{"sable":{"robin":false}}' => true,
            '{"sable":{}}' => true,
            '{"sable":"x"}' => true,
            '{"sable":null}' => true,
            '{"sable":5}' => false,
            '{"sable":{"robin":3}}' => false,
        ];
        $external = ['$ref' => 'ext.json#/components/schemas/Jadea'];

        yield 'string or a class of another document' => [
            $document('3.0.3', ['Probe' => $probe(['sable' => ['oneOf' => [['type' => 'string', 'nullable' => true], $external]]])]),
            $jadeaDocument,
            $jadeaPayloads,
        ];
        yield 'string or a class of another document, wrapped in allOf' => [
            $document('3.0.3', ['Probe' => $probe(['sable' => ['oneOf' => [['type' => 'string', 'nullable' => true], ['allOf' => [$external]]]]])]),
            $jadeaDocument,
            $jadeaPayloads,
        ];

        $azureDocument = $document('3.1.0', [
            'Azure' => ['type' => 'object', 'properties' => ['kind' => ['type' => 'string'], 'newt' => ['type' => 'integer']], 'required' => ['kind', 'newt']],
        ]);
        $amber = ['type' => 'object', 'properties' => ['kind' => ['type' => 'string'], 'tapir' => ['type' => 'integer']], 'required' => ['kind', 'tapir']];
        $members = [['$ref' => 'ext.json#/components/schemas/Azure'], ['$ref' => '#/components/schemas/Amber']];
        $taggedPayloads = [
            '{"bison":{"kind":"Amber","tapir":1}}' => true,
            '{"bison":{"kind":"Azure","newt":1}}' => true,
            '{"bison":{"kind":"zzq","tapir":2}}' => false,
            '{"bison":{"kind":"Azure"}}' => false,
            '{"bison":{"kind":"Amber","tapir":"x"}}' => false,
            '{"bison":{"kind":"Azure","tapir":1}}' => false,
        ];
        foreach (['anyOf', 'oneOf'] as $keyword) {
            yield 'discriminated ' . $keyword . ' with a member of another document' => [
                $document('3.1.0', [
                    'Probe' => $probe(['bison' => [$keyword => $members, 'discriminator' => ['propertyName' => 'kind']]]),
                    'Amber' => $amber,
                ]),
                $azureDocument,
                $taggedPayloads,
            ];
            yield 'discriminated ' . $keyword . ' component with a member of another document' => [
                $document('3.1.0', [
                    'Probe' => $probe(['bison' => ['$ref' => '#/components/schemas/Pet']]),
                    'Pet' => [$keyword => $members, 'discriminator' => ['propertyName' => 'kind']],
                    'Amber' => $amber,
                ]),
                $azureDocument,
                $taggedPayloads,
            ];
        }
        // Pinned: the same shapes within one document.
        yield 'string or a class of the same document' => [
            $document('3.0.3', [
                'Probe' => $probe(['sable' => ['oneOf' => [['type' => 'string', 'nullable' => true], ['$ref' => '#/components/schemas/Jadea']]]]),
                ...$jadeaDocument['components']['schemas'],
            ]),
            $jadeaDocument,
            $jadeaPayloads,
        ];
        yield 'discriminated anyOf within one document' => [
            $document('3.1.0', [
                'Probe' => $probe(['bison' => ['anyOf' => [['$ref' => '#/components/schemas/Azure'], ['$ref' => '#/components/schemas/Amber']], 'discriminator' => ['propertyName' => 'kind']]]),
                'Amber' => $amber,
                ...$azureDocument['components']['schemas'],
            ]),
            $azureDocument,
            $taggedPayloads,
        ];

        // A component union of this document mapping a member of the other one, which `--ref` places
        // where its own run writes it too: the member may not extend the union, so a holder is typed by
        // the members. Only the bare `$ref` was; the reference wrapped in `allOf` or beside a null kept
        // the base — runtime refused every Scarlet ("must extend or implement Teal"), laravel and
        // laravel-data died on a TypeError, and symfony typed the property by an interface Scarlet
        // does not implement.
        $scarletDocument = $document('3.1.0', [
            'Scarlet' => ['type' => 'object', 'properties' => ['kind' => ['type' => 'string', 'enum' => ['hexagon']], 'kiwi' => ['type' => 'integer']], 'required' => ['kind']],
        ]);
        $teal = [
            'oneOf' => [['$ref' => 'ext.json#/components/schemas/Scarlet'], ['$ref' => '#/components/schemas/Olive']],
            'discriminator' => ['propertyName' => 'kind', 'mapping' => ['hexagon' => 'ext.json#/components/schemas/Scarlet', 'square' => '#/components/schemas/Olive']],
        ];
        $olive = ['type' => 'object', 'properties' => ['kind' => ['type' => 'string', 'enum' => ['square']]], 'required' => ['kind']];
        $tealRef = ['$ref' => '#/components/schemas/Teal'];
        $tealPayloads = [
            '{"toucan":{"kind":"hexagon","kiwi":1}}' => true,
            '{"toucan":{"kind":"square"}}' => true,
            '{"toucan":{"kind":"hexagon","kiwi":"x"}}' => false,
            '{"toucan":{"kind":"zzq"}}' => false,
            '{"toucan":5}' => false,
        ];
        $tealSpellings = [
            'a bare reference' => [$tealRef, false],
            'a reference in a one-member allOf' => [['allOf' => [$tealRef]], false],
            'a reference beside a null in anyOf' => [['anyOf' => [$tealRef, ['type' => 'null']]], true],
            'a reference beside a null in oneOf' => [['oneOf' => [$tealRef, ['type' => 'null']]], true],
        ];
        foreach ($tealSpellings as $spelling => [$toucan, $admitsNull]) {
            yield 'discriminated union mapping a member of another document, held by ' . $spelling => [
                $document('3.1.0', ['Probe' => $probe(['toucan' => $toucan]), 'Teal' => $teal, 'Olive' => $olive]),
                $scarletDocument,
                [...$tealPayloads, '{"toucan":null}' => $admitsNull],
            ];
        }
        yield 'list of a discriminated union mapping a member of another document, beside a null' => [
            $document('3.1.0', [
                'Probe' => $probe(['toucan' => ['type' => 'array', 'items' => ['anyOf' => [$tealRef, ['type' => 'null']]]]]),
                'Teal' => $teal,
                'Olive' => $olive,
            ]),
            $scarletDocument,
            [
                '{"toucan":[{"kind":"hexagon","kiwi":1},{"kind":"square"}]}' => true,
                '{"toucan":[{"kind":"hexagon","kiwi":"x"}]}' => false,
                '{"toucan":[{"kind":"zzq"}]}' => false,
            ],
        ];
        yield 'list of a discriminated union mapping a member of another document, in a one-member allOf' => [
            $document('3.1.0', [
                'Probe' => $probe(['toucan' => ['type' => 'array', 'items' => ['allOf' => [$tealRef]]]]),
                'Teal' => $teal,
                'Olive' => $olive,
            ]),
            $scarletDocument,
            [
                '{"toucan":[{"kind":"hexagon","kiwi":1},{"kind":"square"}]}' => true,
                '{"toucan":[{"kind":"hexagon","kiwi":"x"}]}' => false,
                '{"toucan":[{"kind":"zzq"}]}' => false,
            ],
        ];
        yield 'map of a discriminated union mapping a member of another document, beside a null' => [
            $document('3.1.0', [
                'Probe' => $probe(['toucan' => ['type' => 'object', 'additionalProperties' => ['anyOf' => [$tealRef, ['type' => 'null']]]]]),
                'Teal' => $teal,
                'Olive' => $olive,
            ]),
            $scarletDocument,
            [
                '{"toucan":{"a":{"kind":"hexagon","kiwi":1},"b":{"kind":"square"}}}' => true,
                '{"toucan":{"a":{"kind":"hexagon","kiwi":"x"}}}' => false,
                '{"toucan":{"a":{"kind":"zzq"}}}' => false,
            ],
        ];

        // A discriminated union of the other document beside a scalar: laravel built its members by short
        // names it never imported — `Class "…\Azure" not found` for every valid tag.
        $crimsonDocument = $document('3.1.0', [
            'Crimson' => ['type' => 'object', 'properties' => ['kind' => ['type' => 'string', 'enum' => ['circle']]], 'required' => ['kind']],
            'Azure' => ['type' => 'object', 'properties' => ['kind' => ['type' => 'string', 'enum' => ['hexagon']], 'kiwi' => ['type' => 'integer']], 'required' => ['kind']],
            'Scarlet' => [
                'oneOf' => [['$ref' => '#/components/schemas/Crimson'], ['$ref' => '#/components/schemas/Azure']],
                'discriminator' => ['propertyName' => 'kind', 'mapping' => ['circle' => '#/components/schemas/Crimson', 'hexagon' => '#/components/schemas/Azure']],
            ],
        ]);
        $scarletRef = ['$ref' => 'ext.json#/components/schemas/Scarlet'];
        $urchinPayloads = [
            '{"urchin":{"kind":"hexagon","kiwi":-45}}' => true,
            '{"urchin":{"kind":"circle"}}' => true,
            '{"urchin":"x"}' => true,
            '{"urchin":{"kind":"hexagon","kiwi":"y"}}' => false,
            '{"urchin":{"kind":"zzq"}}' => false,
            '{"urchin":5}' => false,
        ];
        yield 'string or a discriminated union of another document' => [
            $document('3.1.0', ['Probe' => $probe(['urchin' => ['oneOf' => [['type' => 'string'], $scarletRef]]])]),
            $crimsonDocument,
            $urchinPayloads,
        ];
        yield 'string or a discriminated union of another document, wrapped in allOf' => [
            $document('3.1.0', ['Probe' => $probe(['urchin' => ['oneOf' => [['type' => 'string'], ['allOf' => [$scarletRef]]]]])]),
            $crimsonDocument,
            $urchinPayloads,
        ];
        // Pinned: the union of the other document held on its own.
        yield 'a discriminated union of another document' => [
            $document('3.1.0', ['Probe' => $probe(['urchin' => $scarletRef])]),
            $crimsonDocument,
            [
                '{"urchin":{"kind":"hexagon","kiwi":-45}}' => true,
                '{"urchin":{"kind":"circle"}}' => true,
                '{"urchin":{"kind":"zzq"}}' => false,
            ],
        ];
    }

    /**
     * @return iterable<string, array{0: string, 1: array<string, mixed>, 2?: array<string, mixed>, 3?: array<string, bool>}>
     */
    public static function nullableEnumContainerMemberCases(): iterable
    {
        $nonnull = ['$ref' => '#/components/schemas/Nonnull'];

        yield '3.0 nullable beside the reference' => ['3.0.3', [...$nonnull, 'nullable' => true]];
        yield 'nullable allOf wrapper component' => [
            '3.0.3',
            ['$ref' => '#/components/schemas/Coral'],
            ['Coral' => ['allOf' => [$nonnull], 'nullable' => true]],
        ];
        yield 'nullable allOf wrapper inline' => ['3.0.3', ['allOf' => [$nonnull], 'nullable' => true]];
        yield 'anyOf beside null' => ['3.1.0', ['anyOf' => [$nonnull, ['type' => 'null']]]];
        yield 'oneOf beside null' => ['3.1.0', ['oneOf' => [$nonnull, ['type' => 'null']]]];
        yield 'inline nullable enum' => ['3.0.3', ['type' => 'string', 'enum' => ['violet', 'cyan'], 'nullable' => true]];
        yield 'integer enum beside null' => [
            '3.1.0',
            ['anyOf' => [$nonnull, ['type' => 'null']]],
            ['Nonnull' => ['type' => 'integer', 'enum' => [4, 7]]],
            [
                '{"otter":{"ka":null}}' => true,
                '{"otter":{"ka":7}}' => true,
                '{"otter":{"ka":5}}' => false,
                '{"lynx":[4,null]}' => true,
                '{"lynx":[5]}' => false,
                '{"lynx":["x"]}' => false,
            ],
        ];
        // Pinned: the enum that lists `null` itself.
        yield 'enum listing null' => [
            '3.0.3',
            ['$ref' => '#/components/schemas/Coral'],
            ['Coral' => ['type' => 'string', 'enum' => ['violet', 'cyan', null], 'nullable' => true]],
        ];
    }

    /**
     * @return iterable<string, array{0: string, 1: array<string, mixed>, 2: array<string, bool|null>, 3?: array<string, array<string, bool|null>>}>
     */
    public static function scalarAllOfFoldCases(): iterable
    {
        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];
        $probe = static fn(array $properties): array => ['type' => 'object', 'properties' => $properties];
        $crimson = ['oneOf' => [['allOf' => [['type' => 'integer'], ['enum' => [6, 9, 0]]]], ['type' => 'null']]];
        $mauve = ['type' => 'number'];
        // README.support-matrix: laravel-data and yii3 take a numeric string for a number.
        $numericString = static fn(string $json): array => ['laravel-data' => [$json => null], 'yii3' => [$json => null]];

        yield 'enum fragment or null' => [
            '3.1.0',
            [
                'Probe' => $probe(['robin' => $ref('Ivory')]),
                'Ivory' => ['oneOf' => [['allOf' => [['type' => 'string'], ['enum' => ['violet']]]], ['type' => 'null']]],
            ],
            ['{"robin":"violet"}' => true, '{"robin":null}' => true, '{"robin":"red"}' => false, '{"robin":5}' => false, '{"robin":{"a":1}}' => false],
        ];
        yield 'enum fragments of two types' => [
            '3.0.3',
            [
                'Probe' => $probe(['robin' => $ref('Ivory')]),
                'Ivory' => ['oneOf' => [
                    ['allOf' => [['type' => 'string'], ['enum' => ['violet']]]],
                    ['allOf' => [[], ['type' => 'integer', 'enum' => [5, 8], 'minimum' => 5]]],
                ]],
            ],
            ['{"robin":"violet"}' => true, '{"robin":5}' => true, '{"robin":8}' => true, '{"robin":6}' => false, '{"robin":"red"}' => false],
        ];
        yield 'const fragment' => [
            '3.1.0',
            [
                'Probe' => $probe(['robin' => $ref('Ivory')]),
                'Ivory' => ['oneOf' => [['allOf' => [['type' => 'string'], ['const' => 'violet']]], ['type' => 'null']]],
            ],
            ['{"robin":"violet"}' => true, '{"robin":null}' => true, '{"robin":"red"}' => false],
        ];
        // Its canonical spelling, the pair as an `anyOf`: symfony's `AtLeastOneOf` spelled the `const`
        // branch as `Type('string')` and took `"red"` — now the callback reads the branch.
        yield 'const fragment, the anyOf spelling inline' => [
            '3.1.0',
            ['Probe' => $probe(['robin' => ['anyOf' => [['type' => 'string', 'const' => 'violet'], ['type' => 'null']]]])],
            ['{"robin":"violet"}' => true, '{"robin":null}' => true, '{"robin":"red"}' => false],
        ];
        yield 'enum fragment union referenced' => [
            '3.1.0',
            ['Probe' => $probe(['stoat' => $ref('Crimson')]), 'Crimson' => $crimson],
            ['{"stoat":6}' => true, '{"stoat":null}' => true, '{"stoat":-15}' => false, '{"stoat":"6"}' => false],
            // README.support-matrix: a numeric string for an integer `enum` builds the backed enum.
            ['symfony' => ['{"stoat":"6"}' => null], 'laravel-data' => ['{"stoat":"6"}' => null]],
        ];
        // Its canonical spelling, inline: yii3 held it as `?int` and its lenient raw `Integer` rule took
        // `"6"`, the enum then checked on the cast value — now the raw value is checked against the list.
        // It is a backed enum class like the referenced spelling, with the same numeric-string row.
        yield 'enum fragment union, the type-list spelling inline' => [
            '3.1.0',
            ['Probe' => $probe(['stoat' => ['type' => ['integer', 'null'], 'enum' => [6, 9, 0, null]]])],
            ['{"stoat":6}' => true, '{"stoat":null}' => true, '{"stoat":-15}' => false, '{"stoat":"6"}' => false],
            // README.support-matrix: a numeric string for an integer `enum` builds the backed enum.
            ['symfony' => ['{"stoat":"6"}' => null], 'laravel-data' => ['{"stoat":"6"}' => null]],
        ];
        yield 'enum fragment union as list items' => [
            '3.1.0',
            ['Probe' => $probe(['stoat' => ['type' => 'array', 'items' => $ref('Crimson')]]), 'Crimson' => $crimson],
            ['{"stoat":[0]}' => true, '{"stoat":[6,null]}' => true, '{"stoat":[-15]}' => false, '{"stoat":[{}]}' => false],
        ];
        yield 'enum fragment union in a map of lists' => [
            '3.1.0',
            [
                'Probe' => $probe(['stoat' => ['type' => 'object', 'additionalProperties' => ['type' => 'array', 'items' => $ref('Crimson')]]]),
                'Crimson' => $crimson,
            ],
            ['{"stoat":{"ka":[0]}}' => true, '{"stoat":{"ka":[6,null]}}' => true, '{"stoat":{"ka":[-15]}}' => false],
        ];
        yield 'reference with multipleOf wrapped, or null' => [
            '3.1.0',
            ['Probe' => $probe(['yak' => ['oneOf' => [['allOf' => [[...$ref('Mauve'), 'multipleOf' => 2]]], ['type' => 'null']]]]), 'Mauve' => $mauve],
            ['{"yak":4}' => true, '{"yak":-14}' => true, '{"yak":null}' => true, '{"yak":3}' => false, '{"yak":{"zz":1}}' => false],
        ];
        yield 'reference with enum wrapped, or null' => [
            '3.1.0',
            ['Probe' => $probe(['yak' => ['oneOf' => [['allOf' => [[...$ref('Mauve'), 'enum' => [4]]]], ['type' => 'null']]]]), 'Mauve' => $mauve],
            ['{"yak":4}' => true, '{"yak":null}' => true, '{"yak":5}' => false, '{"yak":"4"}' => false],
            $numericString('{"yak":"4"}'),
        ];
        yield 'reference with multipleOf wrapped, or string' => [
            '3.1.0',
            ['Probe' => $probe(['yak' => ['anyOf' => [['allOf' => [[...$ref('Mauve'), 'multipleOf' => 2]]], ['type' => 'string']]]]), 'Mauve' => $mauve],
            ['{"yak":4}' => true, '{"yak":"s"}' => true, '{"yak":3}' => false, '{"yak":true}' => false],
        ];
        yield 'reference with multipleOf wrapped alone' => [
            '3.1.0',
            ['Probe' => $probe(['yak' => ['allOf' => [[...$ref('Mauve'), 'multipleOf' => 2]]]]), 'Mauve' => $mauve],
            ['{"yak":4}' => true, '{"yak":3}' => false, '{"yak":"4"}' => false],
            $numericString('{"yak":"4"}'),
        ];
        yield 'reference with multipleOf wrapped, 3.0 nullable' => [
            '3.0.3',
            ['Probe' => $probe(['yak' => ['allOf' => [[...$ref('Mauve'), 'multipleOf' => 2]], 'nullable' => true]]), 'Mauve' => $mauve],
            ['{"yak":4}' => true, '{"yak":null}' => true, '{"yak":3}' => false],
        ];
        yield 'reference with multipleOf wrapped as map values' => [
            '3.1.0',
            ['Probe' => $probe(['yak' => ['type' => 'object', 'additionalProperties' => ['allOf' => [[...$ref('Mauve'), 'multipleOf' => 2]]]]]), 'Mauve' => $mauve],
            ['{"yak":{"k":4}}' => true, '{"yak":{"k":3}}' => false, '{"yak":{"k":{}}}' => false],
        ];
        yield 'bare reference with multipleOf' => [
            '3.1.0',
            ['Probe' => $probe(['yak' => [...$ref('Mauve'), 'multipleOf' => 2]]), 'Mauve' => $mauve],
            ['{"yak":4}' => true, '{"yak":3}' => false, '{"yak":"4"}' => false],
            $numericString('{"yak":"4"}'),
        ];
        yield 'date beside a one-member allOf string component' => [
            '3.0.3',
            ['Probe' => $probe(['panda' => ['allOf' => [['format' => 'date'], $ref('Ambera')]]]), 'Ambera' => ['allOf' => [['type' => 'string']]]],
            ['{"panda":"2026-02-03"}' => true, '{"panda":"nope"}' => false, '{"panda":5}' => false],
        ];
        yield 'date beside a string component' => [
            '3.0.3',
            ['Probe' => $probe(['panda' => ['allOf' => [['format' => 'date'], $ref('Ambera')]]]), 'Ambera' => ['type' => 'string']],
            ['{"panda":"2026-02-03"}' => true, '{"panda":"nope"}' => false, '{"panda":5}' => false],
        ];
        $nonnull = ['type' => 'object', 'properties' => ['wombat' => ['type' => 'string']], 'additionalProperties' => false];
        yield '3.0 nullable allOf-wrapped list items' => [
            '3.0.3',
            ['Probe' => $probe(['newt' => ['type' => 'array', 'items' => ['allOf' => [$ref('Nonnull')], 'nullable' => true]]]), 'Nonnull' => $nonnull],
            ['{"newt":[{"wombat":"x"},null]}' => true, '{"newt":[{"wombat":1}]}' => false],
        ];
        yield 'allOf-wrapped list items' => [
            '3.0.3',
            ['Probe' => $probe(['newt' => ['type' => 'array', 'items' => ['allOf' => [$ref('Nonnull')]]]]), 'Nonnull' => $nonnull],
            ['{"newt":[{"wombat":"x"}]}' => true, '{"newt":[{"wombat":1}]}' => false],
        ];
        // A union branch whose fragments reach the scalar through a `$ref` to an enum component, beside
        // TWO object branches: read as no scalar, the union became an interface of the object members
        // only and refused "red" as no object (runtime, laravel, laravel-data, yii3). One object branch
        // beside it, or the bare `$ref`, already worked — pinned as the neighbours.
        $teal = ['type' => 'string', 'enum' => ['red', 'violet']];
        $otter = ['type' => 'object', 'properties' => ['stoat' => ['type' => 'string']], 'required' => ['stoat']];
        $heron = ['type' => 'object', 'properties' => ['ocelot' => ['type' => 'string']], 'required' => ['ocelot']];
        $koala = ['{"koala":"red"}' => true, '{"koala":{"stoat":"x"}}' => true, '{"koala":{"ocelot":"x"}}' => true, '{"koala":"blue"}' => false, '{"koala":5}' => false, '{"koala":{}}' => false];
        foreach ([
            'enum reference fragment beside two object branches' => [$otter, ['allOf' => [['type' => 'string'], $ref('Teala')]], $heron],
            'bounded enum reference fragment beside two object branches' => [$otter, ['allOf' => [['type' => 'string', 'maxLength' => 4], $ref('Teala')]], $heron],
            'enum reference fragment beside one object branch' => [$otter, ['allOf' => [['type' => 'string'], $ref('Teala')]]],
            'bare enum reference beside two object branches' => [$otter, $ref('Teala'), $heron],
        ] as $label => $branches) {
            $payloads = str_starts_with($label, 'bounded') ? [...$koala, '{"koala":"violet"}' => false] : [...$koala, '{"koala":"violet"}' => true];
            if (str_contains($label, 'one object')) {
                $payloads = array_filter($payloads, static fn(string $json): bool => !str_contains($json, 'ocelot'), ARRAY_FILTER_USE_KEY);
            }
            // Symfony types the bare spelling `Teala|ProbeKoalaOneOf1|ProbeKoalaOneOf3` and its serializer
            // builds the class that sorts first, collecting its missing `stoat` — the README.support-matrix
            // row on an object only a member whose class name does not sort first accepts.
            $diverging = str_starts_with($label, 'bare') ? [GenerationMode::Symfony->value => ['{"koala":{"ocelot":"x"}}' => null]] : [];
            yield $label => [
                '3.0.3',
                ['Probe' => $probe(['koala' => $ref('Saffrona')]), 'Saffrona' => ['oneOf' => $branches], 'Teala' => $teal],
                $payloads,
                $diverging,
            ];
            yield $label . ', inline' => [
                '3.0.3',
                ['Probe' => $probe(['koala' => ['oneOf' => $branches]]), 'Teala' => $teal],
                $payloads,
                $diverging,
            ];
        }
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>, 1: array<string, bool|null>}>
     */
    public static function tupleTailCases(): iterable
    {
        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];
        $tuple = static fn(array $items): array => ['type' => 'array', 'prefixItems' => [['type' => 'string'], ['type' => 'string']], 'items' => $items];
        $table = static fn(string $wrap, bool $nullTail): array => [
            sprintf($wrap, '[""]') => true,
            sprintf($wrap, '["a","b"]') => true,
            sprintf($wrap, '["a","b",1.5,2]') => true,
            sprintf($wrap, '["a","b",1.5,null]') => $nullTail,
            sprintf($wrap, '[5]') => false,
            sprintf($wrap, '["a","b","c"]') => false,
        ];
        foreach ([
            'reference or null' => ['anyOf' => [$ref('Saffron'), ['type' => 'null']]],
            'reference' => $ref('Saffron'),
            'number or null' => ['type' => ['number', 'null']],
        ] as $label => $items) {
            yield $label . ' on the property' => [
                ['Probe' => ['type' => 'object', 'properties' => ['gecko' => $tuple($items)]], 'Saffron' => ['type' => 'number']],
                $table('{"gecko":%s}', $label !== 'reference'),
            ];
            yield $label . ' in an inline object' => [
                ['Probe' => ['type' => 'object', 'properties' => ['urchin' => ['type' => 'object', 'properties' => ['gecko' => $tuple($items)]]]], 'Saffron' => ['type' => 'number']],
                $table('{"urchin":{"gecko":%s}}', $label !== 'reference'),
            ];
        }
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function externalEnumInAllOfCases(): iterable
    {
        $amber = ['$ref' => 'other.json#/components/schemas/Amber'];

        yield 'type beside the reference' => [['allOf' => [['type' => 'string'], $amber]]];
        yield 'minLength beside the reference' => [['allOf' => [$amber, ['minLength' => 1]]]];
        yield 'the reference alone' => [['allOf' => [$amber]]];
    }

    /**
     * @return iterable<string, array{array<string, mixed>, array<string, bool>}>
     */
    public static function externalUnionComponentCases(): iterable
    {
        $amber = ['$ref' => 'other.json#/components/schemas/Amber'];

        yield 'the property' => [$amber, [
            '{"plover":{"ferret":9}}' => true,
            '{"plover":{"gibbon":"x"}}' => true,
            '{"plover":{"ferret":8}}' => false,
            '{"plover":5}' => false,
        ]];
        yield 'a list item' => [['type' => 'array', 'items' => $amber], [
            '{"plover":[{"ferret":9},{"gibbon":"x"}]}' => true,
            '{"plover":[{"ferret":8}]}' => false,
            '{"plover":[5]}' => false,
        ]];
    }

    /**
     * Every container twice: the reference into another document under test, and the local one that
     * already worked.
     *
     * @return iterable<string, array{array<string, mixed>, array<string, bool>}>
     */
    public static function externalEnumAsContainerValueCases(): iterable
    {
        $map = ['{"ocelot":{"ka":-6}}' => true, '{"ocelot":{"ka":5}}' => false, '{"ocelot":{"ka":null}}' => false];
        $list = ['{"ocelot":[-6]}' => true, '{"ocelot":[5]}' => false, '{"ocelot":[null]}' => false];
        foreach (['other document' => 'other.json#/components/schemas/Crimson', 'local' => '#/components/schemas/Crimson'] as $where => $ref) {
            yield 'map value / ' . $where => [['type' => 'object', 'additionalProperties' => ['$ref' => $ref]], $map];
            yield 'list item / ' . $where => [['type' => 'array', 'items' => ['$ref' => $ref]], $list];
        }
    }

    /**
     * Every position twice: the reference into another document under test, and the local one that
     * already worked.
     *
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function externalReferenceWithSiblingsCases(): iterable
    {
        foreach (['other document' => 'other.json#/components/schemas/Fox', 'local' => '#/components/schemas/Fox'] as $where => $ref) {
            $withSiblings = ['$ref' => $ref, 'properties' => ['egret' => ['type' => 'array', 'items' => ['enum' => ['violet']]]]];
            yield 'property / ' . $where => [$withSiblings];
            yield 'union branch / ' . $where => [['oneOf' => [$withSiblings, ['type' => 'null']]]];
        }
    }

    /**
     * The map component under test in both null spellings, beside the inline map and the list
     * component that already worked.
     *
     * @return iterable<string, array{string, array<string, mixed>, array<string, mixed>}>
     */
    public static function mapComponentOfNullableClassValuesCases(): iterable
    {
        $fernProperties = ['ear' => ['type' => 'integer']];
        $den = ['$ref' => '#/components/schemas/Den'];
        $inline = ['type' => 'object', 'additionalProperties' => ['$ref' => '#/components/schemas/Fern']];

        yield 'map component / 3.1 type list' => ['3.1.0', $den, ['type' => ['object', 'null'], 'properties' => $fernProperties]];
        yield 'map component / 3.0 nullable' => ['3.0.3', $den, ['type' => 'object', 'nullable' => true, 'properties' => $fernProperties]];
        yield 'inline map / 3.1 type list' => ['3.1.0', $inline, ['type' => ['object', 'null'], 'properties' => $fernProperties]];
        yield 'inline map / 3.0 nullable' => ['3.0.3', $inline, ['type' => 'object', 'nullable' => true, 'properties' => $fernProperties]];
    }

    /**
     * Every spelling twice: the reference into another document under test, and the local one that
     * already worked.
     *
     * @return iterable<string, array{array<string, mixed>, array<string, bool|null>}>
     */
    public static function externalDiscriminatedUnionCases(): iterable
    {
        $payloads = [
            '{"gecko":{"kind":"oval"}}' => true,
            '{"gecko":{"kind":"square"}}' => true,
            '{"gecko":{"kind":"zzz"}}' => false,
            '{"gecko":{}}' => false,
            '{"gecko":[1,2]}' => false,
        ];
        foreach (['other document' => 'other.json#/components/schemas/Shape', 'local' => '#/components/schemas/Shape'] as $where => $ref) {
            yield 'bare reference / ' . $where => [['$ref' => $ref], $payloads];
            yield 'beside a null branch / ' . $where => [
                ['anyOf' => [['$ref' => $ref], ['type' => 'null']]],
                $payloads + ['{"gecko":null}' => true],
            ];
        }
    }

    /**
     * Every case twice: the annotated reference under test, and the bare one that already worked.
     *
     * An undeclared key of a closed class member is the framework boundary README.support-matrix
     * documents for symfony and yii3 (the serializer and the hydrator leave it behind before any rule
     * runs) — unasserted there, unless a list member beside the class makes the property read it.
     *
     * @return iterable<string, array{0: string, 1: array<string, mixed>, 2: array<string, bool>, 3?: array<string, array<string, bool|null>>}>
     */
    public static function annotatedReferenceInAUnionBranchCases(): iterable
    {
        foreach (['annotated' => true, 'bare' => false] as $spelling => $annotated) {
            $ref = static fn(string $name): array => $annotated
                ? ['$ref' => '#/components/schemas/' . $name, 'description' => 'An annotated reference.']
                : ['$ref' => '#/components/schemas/' . $name];
            $seven = ['type' => 'integer', 'enum' => [7]];
            $closedPanda = ['type' => 'object', 'properties' => ['panda' => ['type' => 'number']], 'additionalProperties' => false];
            $numbers = ['type' => 'array', 'items' => ['type' => 'number']];

            yield 'a nullable enum branch beside a list / ' . $spelling => [
                '3.0.3',
                [
                    'Probe' => ['type' => 'object', 'properties' => ['dog' => ['$ref' => '#/components/schemas/Pet']]],
                    'Seven' => $seven,
                    'Pet' => ['anyOf' => [['allOf' => [$ref('Seven')], 'nullable' => true], $numbers]],
                ],
                [
                    '{"dog":7}' => true,
                    '{"dog":null}' => true,
                    '{"dog":[1.5]}' => true,
                    '{"dog":8}' => false,
                    '{"dog":[{"zz":1}]}' => false,
                    '{"dog":["a"]}' => false,
                ],
            ];
            yield 'a nullable enum branch beside a list and a closed object / ' . $spelling => [
                '3.0.3',
                [
                    'Probe' => ['type' => 'object', 'properties' => ['llama' => ['$ref' => '#/components/schemas/Teal']]],
                    'Indigo' => $seven,
                    'Teal' => ['anyOf' => [['allOf' => [$ref('Indigo')], 'nullable' => true], $numbers, $closedPanda]],
                ],
                [
                    '{"llama":7}' => true,
                    '{"llama":{"panda":1}}' => true,
                    '{"llama":{"stray":"x"}}' => false,
                    '{"llama":"s"}' => false,
                ],
            ];
            yield 'a nullable enum branch beside a closed object / ' . $spelling => [
                '3.0.3',
                [
                    'Probe' => ['type' => 'object', 'properties' => ['llama' => ['$ref' => '#/components/schemas/Teal']]],
                    'Indigo' => $seven,
                    'Teal' => ['anyOf' => [['allOf' => [$ref('Indigo')], 'nullable' => true], $closedPanda]],
                ],
                [
                    '{"llama":7}' => true,
                    '{"llama":{"panda":1}}' => true,
                    '{"llama":{"stray":"x"}}' => false,
                    '{"llama":8}' => false,
                ],
                ['symfony' => ['{"llama":{"stray":"x"}}' => null], 'yii3' => ['{"llama":{"stray":"x"}}' => null]],
            ];
            yield 'a class branch beside an integer / ' . $spelling => [
                '3.0.3',
                [
                    'Probe' => ['type' => 'object', 'properties' => ['llama' => ['anyOf' => [['type' => 'integer'], ['allOf' => [$ref('Coral')]]]]]],
                    'Coral' => ['type' => 'object', 'properties' => ['quokka' => ['type' => 'string', 'maxLength' => 4]], 'additionalProperties' => false],
                ],
                [
                    '{"llama":3}' => true,
                    '{"llama":{"quokka":"ab"}}' => true,
                    '{"llama":true}' => false,
                    '{"llama":"s"}' => false,
                    '{"llama":{"stray":1}}' => false,
                    '{"llama":{"quokka":"hgdec"}}' => false,
                ],
                ['symfony' => ['{"llama":{"stray":1}}' => null], 'yii3' => ['{"llama":{"stray":1}}' => null]],
            ];
        }
    }

    /**
     * @return iterable<string, array{array<string, mixed>, array<string, bool>}>
     */
    public static function narrowingComponentBodyCases(): iterable
    {
        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];
        $probe = static fn(array $gecko): array => ['type' => 'object', 'properties' => ['gecko' => $gecko]];
        $spellings = [
            'referenced' => [$ref('Extracted'), false],
            'nullable union' => [['oneOf' => [$ref('Extracted'), ['type' => 'null']]], true],
        ];
        foreach ($spellings as $spelling => [$gecko, $admitsNull]) {
            yield 'a number narrowed by an enum, ' . $spelling => [
                ['Probe' => $probe($gecko), 'Crimson' => ['type' => 'number'], 'Extracted' => [...$ref('Crimson'), 'enum' => [-0.5]]],
                [
                    '{"gecko":-0.5}' => true,
                    '{"gecko":3}' => false,
                    '{"gecko":true}' => false,
                    '{"gecko":"x"}' => false,
                    '{"gecko":null}' => $admitsNull,
                ],
            ];
            yield 'a string narrowed by an enum, ' . $spelling => [
                ['Probe' => $probe($gecko), 'Crimson' => ['type' => 'string'], 'Extracted' => [...$ref('Crimson'), 'enum' => ['red', 'blue']]],
                [
                    '{"gecko":"red"}' => true,
                    '{"gecko":"green"}' => false,
                    '{"gecko":3}' => false,
                    '{"gecko":null}' => $admitsNull,
                ],
            ];
            yield 'a number narrowed by a const, ' . $spelling => [
                ['Probe' => $probe($gecko), 'Crimson' => ['type' => 'number'], 'Extracted' => [...$ref('Crimson'), 'const' => 2.5]],
                ['{"gecko":2.5}' => true, '{"gecko":3}' => false, '{"gecko":{}}' => false],
            ];
            // The control that already worked: a bound beside the reference.
            yield 'a number narrowed by a bound, ' . $spelling => [
                ['Probe' => $probe($gecko), 'Crimson' => ['type' => 'number'], 'Extracted' => [...$ref('Crimson'), 'maximum' => 1]],
                ['{"gecko":0.5}' => true, '{"gecko":3}' => false, '{"gecko":true}' => false],
            ];
        }
        $map = ['type' => 'object', 'additionalProperties' => ['type' => 'boolean'], 'maxProperties' => 1];
        foreach ([
            'wrapped in a one-member allOf' => ['allOf' => [$map]],
            'wrapped beside an annotation' => ['allOf' => [$map], 'description' => 'A map.'],
            'bare' => $map,
        ] as $wrapping => $teal) {
            yield 'a map ' . $wrapping . ', referenced' => [
                ['Probe' => ['type' => 'object', 'properties' => ['ocelot' => $ref('Teal')]], 'Teal' => $teal],
                ['{"ocelot":{"ka":true}}' => true, '{"ocelot":{"ka":true,"kb":true}}' => false, '{"ocelot":{"ka":5}}' => false],
            ];
            yield 'a map ' . $wrapping . ', nullable union' => [
                ['Probe' => ['type' => 'object', 'properties' => ['ocelot' => ['anyOf' => [$ref('Teal'), ['type' => 'null']]]]], 'Teal' => $teal],
                [
                    '{"ocelot":{"ka":true}}' => true,
                    '{"ocelot":null}' => true,
                    '{"ocelot":{"ka":true,"kb":true}}' => false,
                    '{"ocelot":{"ka":5}}' => false,
                ],
            ];
        }
        // Seed 43054: the narrowed component one level down, under a class of its own.
        yield 'a number narrowed by an enum, in a nested class' => [
            [
                'Probe' => ['type' => 'object', 'properties' => ['lemur' => $ref('Den')]],
                'Den' => $probe($ref('Extracted')),
                'Crimson' => ['type' => 'number'],
                'Extracted' => [...$ref('Crimson'), 'enum' => [-0.5]],
            ],
            ['{"lemur":{"gecko":-0.5}}' => true, '{"lemur":{"gecko":true}}' => false, '{"lemur":{"gecko":3}}' => false],
        ];
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>, 1: array<string, bool>}>
     */
    public static function unionComponentBesideAScalarCases(): iterable
    {
        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];
        yield 'a oneOf component beside a boolean' => [
            [
                'Probe' => ['type' => 'object', 'properties' => ['marten' => ['anyOf' => [$ref('Coral'), ['type' => 'boolean']]]]],
                'Teal' => ['type' => 'object', 'properties' => ['llama' => ['type' => 'boolean']], 'required' => ['llama']],
                'Coral' => ['oneOf' => [
                    [...$ref('Teal'), 'properties' => ['marten' => ['type' => 'boolean']], 'required' => ['marten']],
                    ['type' => 'object', 'properties' => ['marten' => ['type' => 'boolean']], 'required' => ['marten']],
                ]],
            ],
            [
                '{"marten":{}}' => false,
                '{"marten":{"marten":{"zz":1}}}' => false,
                '{"marten":{"marten":true}}' => true,
                '{"marten":true}' => true,
            ],
        ];
        yield 'an anyOf component beside a list' => [
            [
                'Probe' => ['type' => 'object', 'properties' => ['egret' => ['anyOf' => [['type' => 'array', 'items' => ['type' => 'integer']], $ref('Azurea')]]]],
                'Sienna' => ['type' => 'object', 'properties' => ['jackal' => ['type' => 'boolean'], 'crane' => ['type' => 'string']], 'required' => ['jackal', 'crane']],
                'Azurea' => ['anyOf' => [
                    ['type' => 'object', 'properties' => ['panda' => ['type' => 'number']], 'required' => ['panda']],
                    [...$ref('Sienna'), 'properties' => ['ferret' => ['type' => 'integer']]],
                ]],
            ],
            [
                '{"egret":{"jackal":2.5,"crane":"x"}}' => false,
                '{"egret":{"jackal":false}}' => false,
                '{"egret":{"jackal":false,"crane":"x","ferret":"y"}}' => false,
                '{"egret":{"jackal":false,"crane":"x"}}' => true,
                '{"egret":{"panda":1}}' => true,
                '{"egret":[1,2]}' => true,
            ],
        ];
    }

    /**
     * Every shape twice: the split `allOf` under test, and the flat scalar control that already worked.
     *
     * @return iterable<string, array{0: array<string, mixed>, 1: array<string, bool>, 2?: array<string, array<string, bool|null>>, 3?: string}>
     */
    public static function splitScalarAllOfCases(): iterable
    {
        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];
        $probe = static fn(string $property, array $schema): array => ['type' => 'object', 'properties' => [$property => $schema]];
        $bounded = ['null' => true, '5' => true, '20' => false, '"x"' => false, '1.5' => false];
        $payloads = static function (string $property, array $answers): array {
            $table = [];
            foreach ($answers as $value => $accepted) {
                $table[sprintf('{"%s":%s}', $property, $value)] = $accepted;
            }

            return $table;
        };
        foreach ([
            'split' => ['allOf' => [['type' => 'integer'], ['maximum' => 15]]],
            'flat' => ['type' => 'integer', 'maximum' => 15],
        ] as $spelling => $ivory) {
            yield 'a nullable reference to a bounded integer, ' . $spelling => [
                ['Probe' => $probe('tapir', ['allOf' => [$ref('Ivory')], 'nullable' => true]), 'Ivory' => $ivory],
                $payloads('tapir', $bounded),
            ];
            // Split, the component's own `nullable` stands beside fragments whose `type` refuses null.
            yield 'a nullable referenced bounded integer, ' . $spelling => [
                ['Probe' => $probe('tapir', $ref('Ivory')), 'Ivory' => [...$ivory, 'nullable' => true]],
                $payloads('tapir', $spelling === 'split' ? array_replace($bounded, ['null' => false]) : $bounded),
            ];
            yield 'a list of nullable references to a bounded integer, ' . $spelling => [
                ['Probe' => $probe('tapir', ['type' => 'array', 'items' => ['allOf' => [$ref('Ivory')], 'nullable' => true]]), 'Ivory' => $ivory],
                $payloads('tapir', ['[null,5]' => true, '[20]' => false, '["x"]' => false]),
            ];
            yield 'a nullable reference to a bounded integer in a union branch, ' . $spelling => [
                ['Probe' => $probe('tapir', ['anyOf' => [['allOf' => [$ref('Ivory')], 'nullable' => true], ['type' => 'boolean']]]), 'Ivory' => $ivory],
                $payloads('tapir', ['null' => true, '5' => true, 'true' => true, '20' => false, '"x"' => false]),
            ];
            yield 'a non-nullable reference to a bounded integer, ' . $spelling => [
                ['Probe' => $probe('tapir', ['allOf' => [$ref('Ivory')]]), 'Ivory' => $ivory],
                $payloads('tapir', array_replace($bounded, ['null' => false])),
            ];
        }
        // The node's own `nullable` beside the fragments is not spread into them: the fragment `type`
        // refuses `null`, merged or not.
        yield 'a nullable inline split bounded integer' => [
            ['Probe' => $probe('tapir', ['allOf' => [['type' => 'integer'], ['maximum' => 15]], 'nullable' => true])],
            $payloads('tapir', array_replace($bounded, ['null' => false])),
        ];
        // Two fragments that bound the same keyword apart do not merge; each still holds.
        yield 'a nullable inline integer bounded twice' => [
            ['Probe' => $probe('tapir', ['allOf' => [['type' => 'integer', 'minimum' => 1], ['minimum' => 2]], 'nullable' => true])],
            $payloads('tapir', ['null' => false, '1' => false, '2' => true, '"x"' => false]),
        ];
        yield 'a nullable inline enumerated integer bounded twice' => [
            ['Probe' => $probe('tapir', ['allOf' => [['type' => 'integer', 'minimum' => 1], ['minimum' => 2, 'enum' => [2, 3]]], 'nullable' => true])],
            $payloads('tapir', ['null' => false, '1' => false, '2' => true, '4' => false]),
        ];
        // A 3.1 type list is JSON Schema: the `allOf` fragment that types the value refuses `null`.
        yield 'a 3.1 nullable type list beside an integer bounded twice' => [
            ['Probe' => $probe('tapir', ['type' => ['integer', 'null'], 'allOf' => [['type' => 'integer', 'minimum' => 1], ['minimum' => 2]]])],
            $payloads('tapir', ['null' => false, '1' => false, '2' => true]),
            [],
            '3.1.0',
        ];
        yield 'a nullable inline integer or string bounded twice' => [
            ['Probe' => $probe('tapir', ['anyOf' => [['type' => 'integer', 'minimum' => 1], ['type' => 'string']], 'nullable' => true])],
            $payloads('tapir', ['null' => true, '0' => false, '2' => true, '"x"' => true, 'true' => false]),
        ];
        // The nullable of one branch stays that branch's: the other branch's `type` still refuses `null`.
        yield 'a nullable branch beside a non-nullable typed one' => [
            ['Probe' => $probe('tapir', ['allOf' => [['type' => 'integer', 'nullable' => true], ['type' => 'integer', 'maximum' => 15]]])],
            $payloads('tapir', array_replace($bounded, ['null' => false])),
        ];
        foreach ([
            'split' => ['allOf' => [['type' => 'integer'], ['multipleOf' => 5, 'enum' => [15], 'maximum' => 15]]],
            'flat' => ['type' => 'integer', 'multipleOf' => 5, 'enum' => [15], 'maximum' => 15],
        ] as $spelling => $ivory) {
            yield 'a nullable reference to an enumerated integer, ' . $spelling => [
                ['Probe' => $probe('tapir', ['allOf' => [$ref('Ivory')], 'nullable' => true]), 'Ivory' => $ivory],
                $payloads('tapir', ['null' => true, '15' => true, '10' => false, '20' => false]),
            ];
        }
        foreach ([
            'split' => ['allOf' => [['type' => 'integer'], ['multipleOf' => 5]]],
            'flat' => ['type' => 'integer', 'multipleOf' => 5],
        ] as $spelling => $count) {
            yield 'a nullable reference to a stepped integer, ' . $spelling => [
                ['Probe' => $probe('apples', ['allOf' => [$ref('Count')], 'nullable' => true]), 'Count' => $count],
                $payloads('apples', ['null' => true, '10' => true, '7' => false, '"x"' => false]),
            ];
        }
        foreach ([
            'split' => static fn(array $narrowing): array => ['allOf' => [['type' => 'number'], $narrowing]],
            'flat' => static fn(array $narrowing): array => ['type' => 'number', ...$narrowing],
        ] as $spelling => $scarlet) {
            yield 'an enumerated number beside an empty member, ' . $spelling => [
                ['Probe' => $probe('bison', ['allOf' => [$ref('Scarlet'), []]]), 'Scarlet' => $scarlet(['enum' => [-2]])],
                $payloads('bison', ['-2' => true, '-10' => false, '"x"' => false]),
            ];
            yield 'a bounded number beside a bound, ' . $spelling => [
                ['Probe' => $probe('bison', ['allOf' => [$ref('Scarlet'), ['minimum' => -5]]]), 'Scarlet' => $scarlet(['maximum' => 0])],
                $payloads('bison', ['-2' => true, '5' => false, '-10' => false, '"x"' => false]),
            ];
            yield 'a bounded number beside a bound, inline, ' . $spelling => [
                ['Probe' => $probe('bison', ['allOf' => [$scarlet(['maximum' => 0]), ['minimum' => -5]]])],
                $payloads('bison', ['-2' => true, '5' => false, '-10' => false]),
            ];
        }
    }

    /**
     * Each wrapped spelling beside the bare or bound-apart control that already worked.
     *
     * @return iterable<string, array{0: array<string, mixed>, 1: array<string, bool|null>, 2?: array<string, array<string, bool|null>>}>
     */
    public static function allOfWrappedReferenceCases(): iterable
    {
        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];
        $probe = static fn(string $property, array $schema): array => ['type' => 'object', 'properties' => [$property => $schema]];
        $payloads = static function (string $property, array $answers): array {
            $table = [];
            foreach ($answers as $value => $accepted) {
                $table[sprintf('{"%s":%s}', $property, $value)] = $accepted;
            }

            return $table;
        };
        $coral = ['type' => 'array', 'items' => ['type' => 'string']];
        $boundList = ['{}' => null, '["x"]' => true, '["x","y"]' => false, '[1]' => false, '"x"' => false];
        foreach ([
            'wrapped with the bound' => ['allOf' => [[...$ref('Coral'), 'maxItems' => 1]]],
            'wrapped with the bound and an annotation' => ['allOf' => [[...$ref('Coral'), 'maxItems' => 1]], 'description' => 'A list.'],
            'bare with the bound' => [...$ref('Coral'), 'maxItems' => 1],
            'wrapped, bound apart' => ['allOf' => [$ref('Coral'), ['maxItems' => 1]]],
        ] as $spelling => $egret) {
            yield 'a bounded list component, ' . $spelling => [
                ['Probe' => $probe('egret', $egret), 'Coral' => $coral],
                $payloads('egret', [...$boundList, 'null' => false]),
            ];
            yield 'a bounded list component in a nullable union, ' . $spelling => [
                ['Probe' => $probe('egret', ['oneOf' => [$egret, ['type' => 'null']]]), 'Coral' => $coral],
                $payloads('egret', [...$boundList, 'null' => true]),
            ];
            yield 'a bounded list component behind an alias, ' . $spelling => [
                ['Probe' => $probe('stoat', $ref('Kiwi')), 'Kiwi' => $egret, 'Coral' => $coral],
                $payloads('stoat', [...$boundList, 'null' => false]),
            ];
            yield 'a bounded list component as a map value, ' . $spelling => [
                ['Probe' => $probe('dace', ['type' => 'object', 'additionalProperties' => $egret]), 'Coral' => $coral],
                $payloads('dace', ['{"k":["x"]}' => true, '{"k":["x","y"]}' => false, '{"k":[1]}' => false, '{"k":"x"}' => false]),
            ];
            yield 'a bounded list component as a list item, ' . $spelling => [
                ['Probe' => $probe('ibis', ['type' => 'array', 'items' => $egret]), 'Coral' => $coral],
                $payloads('ibis', ['[["x"]]' => true, '[["x","y"]]' => false, '[[1]]' => false, '["x"]' => false]),
            ];
        }
        $moss = ['type' => 'object', 'additionalProperties' => ['type' => 'integer']];
        foreach ([
            'wrapped with the bound' => ['allOf' => [[...$ref('Moss'), 'minProperties' => 1]]],
            'bare with the bound' => [...$ref('Moss'), 'minProperties' => 1],
        ] as $spelling => $heron) {
            yield 'a bounded map component, ' . $spelling => [
                ['Probe' => $probe('heron', $heron), 'Moss' => $moss],
                $payloads('heron', ['{"a":1}' => true, '{}' => false, '{"a":"x"}' => false, '[1]' => false]),
                // A JSON array for an object (README.support-matrix): the decoded body no longer tells.
                ['symfony' => ['{"heron":[1]}' => null], 'yii3' => ['{"heron":[1]}' => null]],
            ];
        }
        $scarlet = ['type' => 'object', 'additionalProperties' => ['type' => 'boolean']];
        $ochre = static fn(array|string $type): array => ['type' => $type, 'properties' => ['toucan' => ['type' => 'string']]];
        foreach ([
            'wrapped' => ['allOf' => [$ref('Target')]],
            'wrapped beside an annotation' => ['allOf' => [$ref('Target')], 'title' => 'Alias'],
            'bare' => $ref('Target'),
        ] as $spelling => $alias) {
            yield 'a map component alias, ' . $spelling => [
                ['Probe' => $probe('vole', $ref('Olive')), 'Olive' => $alias, 'Target' => $scarlet],
                $payloads('vole', ['{"a":true}' => true, '{"a":"x"}' => false, '[1,2]' => false, '"x"' => false]),
            ];
            yield 'an object component alias, ' . $spelling => [
                ['Probe' => $probe('crane', $ref('Teal')), 'Teal' => $alias, 'Target' => $ochre('object')],
                $payloads('crane', ['{"toucan":"x"}' => true, '{"toucan":1}' => false, '2.5' => false, '"x"' => false, 'null' => false]),
            ];
            yield 'a nullable object component alias, ' . $spelling => [
                ['Probe' => $probe('crane', $ref('Teal')), 'Teal' => $alias, 'Target' => $ochre(['object', 'null'])],
                $payloads('crane', ['{"toucan":"x"}' => true, '{"toucan":1}' => false, 'null' => true, '2.5' => false]),
            ];
        }
    }

    /**
     * @return iterable<string, array{0: string, 1: array<string, mixed>, 2: array<string, bool|null>, 3?: array<string, array<string, bool|null>>}>
     */
    public static function nestedAllOfWrapperCases(): iterable
    {
        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];
        $probe = static fn(array $schema): array => ['type' => 'object', 'properties' => ['fox' => $schema]];
        $payloads = static function (array $answers): array {
            $table = [];
            foreach ($answers as $value => $accepted) {
                $table[sprintf('{"fox":%s}', $value)] = $accepted;
            }

            return $table;
        };
        $teal = ['type' => 'array', 'items' => ['type' => 'integer'], 'maxItems' => 2];
        $cat = ['type' => 'object', 'properties' => ['ear' => ['type' => 'integer']], 'required' => ['ear']];
        $mint = ['type' => 'integer', 'maximum' => 5];
        $spellings = [
            'nested' => static fn(string $name): array => ['allOf' => [['allOf' => [$ref($name)], 'nullable' => true]]],
            'nested with annotations' => static fn(string $name): array => [
                'allOf' => [['allOf' => [$ref($name)], 'nullable' => true, 'description' => 'Inner.']],
                'title' => 'Outer',
            ],
            'nested three deep' => static fn(string $name): array => ['allOf' => [['allOf' => [['allOf' => [$ref($name)]]], 'nullable' => true]]],
            'one layer' => static fn(string $name): array => ['allOf' => [$ref($name)], 'nullable' => true],
            'bare' => static fn(string $name): array => [...$ref($name), 'nullable' => true],
        ];
        foreach ($spellings as $spelling => $wrap) {
            yield 'a list alias property, ' . $spelling => [
                '3.0.3',
                ['Probe' => $probe($wrap('Teal')), 'Teal' => $teal],
                $payloads(['[1]' => true, 'null' => true, '[1,2,3]' => false, '["x"]' => false]),
            ];
            yield 'a list alias map value, ' . $spelling => [
                '3.0.3',
                ['Probe' => $probe(['type' => 'object', 'additionalProperties' => $wrap('Teal')]), 'Teal' => $teal],
                $payloads(['{"ka":[-3],"kb":[]}' => true, '{"ka":null}' => true, '{"ka":[1,2,3]}' => false, '{"ka":["x"]}' => false]),
            ];
            yield 'a list alias list item, ' . $spelling => [
                '3.0.3',
                ['Probe' => $probe(['type' => 'array', 'items' => $wrap('Teal')]), 'Teal' => $teal],
                $payloads(['[[1],null]' => true, '[[1,2,3]]' => false, '[["x"]]' => false]),
            ];
            yield 'an object list item, ' . $spelling => [
                '3.0.3',
                ['Probe' => $probe(['type' => 'array', 'items' => $wrap('Cat')]), 'Cat' => $cat],
                $payloads(['[null]' => true, '[{"ear":1}]' => true, '[{"ear":"x"}]' => false, '[2]' => false]),
            ];
            yield 'an object map value, ' . $spelling => [
                '3.0.3',
                ['Probe' => $probe(['type' => 'object', 'additionalProperties' => $wrap('Cat')]), 'Cat' => $cat],
                $payloads(['{"k":null}' => true, '{"k":{"ear":1}}' => true, '{"k":{"ear":"x"}}' => false, '{"k":2}' => false]),
                // A null value of a map of DTOs, refused by the guard before laravel-data builds it (README.support-matrix).
                ['laravel-data' => ['{"fox":{"k":null}}' => false]],
            ];
            yield 'a scalar alias list item, ' . $spelling => [
                '3.0.3',
                ['Probe' => $probe(['type' => 'array', 'items' => $wrap('Mint')]), 'Mint' => $mint],
                $payloads(['[null]' => true, '[3]' => true, '[9]' => false, '["x"]' => false]),
            ];
        }
        $shapes = [
            'Circle' => [
                'type' => 'object',
                'properties' => ['kind' => ['type' => 'string', 'enum' => ['Circle']], 'radius' => ['type' => 'integer']],
                'required' => ['kind', 'radius'],
            ],
            'Square' => [
                'type' => 'object',
                'properties' => ['kind' => ['enum' => ['Square']], 'side' => ['type' => 'boolean']],
                'required' => ['kind', 'side'],
            ],
        ];
        $members = ['oneOf' => [$ref('Circle'), $ref('Square')]];
        foreach ([
            'discriminated' => $members + ['discriminator' => ['propertyName' => 'kind']],
            'undiscriminated' => $members,
        ] as $unionKind => $shape) {
            foreach ([
                'wrapped items' => ['allOf' => [$ref('Shape')]],
                'bare items' => $ref('Shape'),
            ] as $spelling => $items) {
                yield sprintf('a nullable list of a %s union component, %s', $unionKind, $spelling) => [
                    '3.1.0',
                    ['Probe' => $probe(['anyOf' => [['type' => 'array', 'items' => $items], ['type' => 'null']]]), 'Shape' => $shape, ...$shapes],
                    $payloads([
                        'null' => true,
                        '[{"kind":"Square","side":true}]' => true,
                        '[2.5]' => false,
                        '[{"side":false}]' => false,
                        '[{"kind":"Square"}]' => false,
                    ]),
                ];
            }
        }
    }

    /**
     * Each failing spelling beside the neighbour that already worked.
     *
     * @return iterable<string, array{0: array<string, mixed>, 1: array<string, bool|null>}>
     */
    public static function symfonyTemporalAndBranchEnumCases(): iterable
    {
        $instant = '2028-09-19T23:33:41Z';
        $dateTime = ['type' => 'string', 'format' => 'date-time'];
        $nullableDefaultPayloads = static fn(string $property): array => [
            '{}' => true,
            sprintf('{"%s":null}', $property) => true,
            sprintf('{"%s":"%s"}', $property, $instant) => true,
            sprintf('{"%s":"zzq"}', $property) => false,
            sprintf('{"%s":5}', $property) => false,
        ];
        foreach (['oneOf', 'anyOf'] as $keyword) {
            yield 'a nullable date-time ' . $keyword . ' component with a default' => [
                [
                    'Probe' => ['type' => 'object', 'properties' => ['stoat' => ['$ref' => '#/components/schemas/Umber', 'default' => $instant]]],
                    'Umber' => [$keyword => [$dateTime, ['type' => 'null']]],
                ],
                $nullableDefaultPayloads('stoat'),
            ];
            yield 'a nullable date-time ' . $keyword . ' with a default' => [
                ['Probe' => ['type' => 'object', 'properties' => ['ibis' => [$keyword => [$dateTime, ['type' => 'null']], 'default' => $instant]]]],
                $nullableDefaultPayloads('ibis'),
            ];
        }
        yield 'a nullable date-time type list with a default' => [
            ['Probe' => ['type' => 'object', 'properties' => ['heron' => ['type' => ['string', 'null'], 'format' => 'date-time', 'default' => $instant]]]],
            $nullableDefaultPayloads('heron'),
        ];

        $date = ['type' => 'string', 'format' => 'date'];
        $mapPayloads = [
            '{"newt":{"ka":"2020-01-02"}}' => true,
            '{"newt":{"ka":"+1 day"}}' => false,
            '{"newt":{"ka":"x"}}' => false,
            '{"newt":{"ka":5}}' => false,
        ];
        $listPayloads = [
            '{"newt":["2020-01-02"]}' => true,
            '{"newt":["+1 day"]}' => false,
            '{"newt":["x"]}' => false,
            '{"newt":[5]}' => false,
        ];
        $map = ['type' => 'object', 'additionalProperties' => $date];
        $list = ['type' => 'array', 'items' => $date];
        yield 'a date map wrapped in allOf' => [['Probe' => ['type' => 'object', 'properties' => ['newt' => ['allOf' => [$map]]]]], $mapPayloads];
        yield 'a date map' => [['Probe' => ['type' => 'object', 'properties' => ['newt' => $map]]], $mapPayloads];
        yield 'a date list wrapped in allOf' => [['Probe' => ['type' => 'object', 'properties' => ['newt' => ['allOf' => [$list]]]]], $listPayloads];
        yield 'a date list' => [['Probe' => ['type' => 'object', 'properties' => ['newt' => $list]]], $listPayloads];

        $objectBranch = ['type' => 'object', 'properties' => ['urchin' => ['type' => 'integer', 'enum' => [27, 15]]], 'required' => ['urchin']];
        $branchPayloads = [
            '{"wombat":{"urchin":27}}' => true,
            '{"wombat":{"walrus":4,"urchin":15}}' => true,
            '{"wombat":{"urchin":9}}' => false,
            '{"wombat":{"walrus":4,"urchin":9}}' => false,
            '{"wombat":"x"}' => false,
        ];
        yield 'an object branch enum beside an integer enum and a list' => [
            ['Probe' => ['type' => 'object', 'properties' => ['wombat' => ['anyOf' => [$objectBranch, ['type' => 'integer', 'enum' => [-2, -1]], ['type' => 'array']]]]]],
            [...$branchPayloads, '{"wombat":-2}' => true, '{"wombat":5}' => false],
        ];
        yield 'an object branch enum beside a list' => [
            ['Probe' => ['type' => 'object', 'properties' => ['wombat' => ['anyOf' => [$objectBranch, ['type' => 'array']]]]]],
            $branchPayloads,
        ];
    }

    /**
     * @param array<string, string|list<string>> $options
     */
    private function runGenerateCommand(array $options): void
    {
        $tester = new CommandTester(new GenerateDtoCommand());
        $tester->execute($options);
        $this->assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
    }

    /**
     * {@see payloadTableMisses()} for a document whose `ext.json` is generated beside it by `--ref`, into
     * a namespace of its own (`…\Ext`), in every mode.
     *
     * @param array<string, mixed> $main
     * @param array<string, mixed> $ext
     * @param array<string, bool|null> $payloads null: not asserted
     * @return list<string>
     */
    private function externalDocumentPayloadMisses(array $main, array $ext, string $key, array $payloads): array
    {
        $workingDirectory = (string)getcwd();
        $misses = [];
        try {
            foreach (GenerationMode::cases() as $mode) {
                $namespace = $this->namespaceFor($mode, $key);
                $root = $this->outputDirectory . '/' . $namespace;
                mkdir($root . '/documents', 0o755, true);
                file_put_contents($root . '/documents/ext.json', json_encode($ext, JSON_THROW_ON_ERROR));
                file_put_contents($root . '/documents/main.json', json_encode($main, JSON_THROW_ON_ERROR));
                chdir($root);
                $this->runGenerateCommand([
                    '--file' => 'documents/main.json',
                    '--directory' => 'Main',
                    '--namespace' => $namespace . '\Main',
                    '--mode' => $mode->value,
                    '--ref' => ['documents/ext.json=Ext=' . $namespace . '\Ext'],
                ]);
                $this->registerGeneratedAutoloader(namespace: $namespace . '\Main', target: $root . '/Main');
                $this->registerGeneratedAutoloader(namespace: $namespace . '\Ext', target: $root . '/Ext');
                if ($mode === GenerationMode::LaravelData) {
                    LaravelDataContainer::boot();
                }
                foreach ($payloads as $json => $expected) {
                    $outcome = $this->payloadOutcome($mode, $namespace . '\Main\Probe', (string)$json, self::SYMFONY_REQUEST_PAYLOAD_CONTEXT);
                    if ($expected === null) {
                        continue;
                    }
                    $wanted = $expected ? PayloadVerdict::Accepted : PayloadVerdict::Refused;
                    if ($outcome->verdict !== $wanted) {
                        $misses[] = sprintf('%s: %s %s (%s: %s)', $mode->value, $json, $outcome->verdict->value, $outcome->stage, $outcome->detail);
                    }
                }
            }
        } finally {
            chdir($workingDirectory);
        }

        return $misses;
    }

    /**
     * Generate the spec in every mode and run each payload through it, then collect every answer that
     * differs from the expected one — every mode and payload first, then one assertion: the table of
     * misses says more than the first. A crash is a miss whatever was expected.
     *
     * @param array<string, mixed> $spec
     * @param array<string, bool> $payloads JSON payload => accepted
     * @param array<string, array<string, bool|null>> $diverging mode => the payloads that mode answers otherwise;
     *     `null` leaves the payload unasserted, but a crash is still a miss
     * @param list<GenerationMode> $skippedModes
     * @param string $className the class the payload arrives as, when it is not `Probe` — an inline body's
     * @return list<string>
     */

    private function payloadTableMisses(
        array $spec,
        string $key,
        array $payloads,
        array $diverging = [],
        array $skippedModes = [],
        string $className = 'Probe',
    ): array {
        $misses = [];
        foreach (GenerationMode::cases() as $mode) {
            if (in_array($mode, $skippedModes, true)) {
                continue;
            }
            try {
                /** @var class-string $fqcn */
                $fqcn = substr($this->generate($spec, $this->namespaceFor($mode, $key), $mode->value), 0, -strlen('Probe')) . $className;
            } catch (Throwable $throwable) {
                $misses[] = sprintf('%s: generation failed: %s', $mode->value, $throwable->getMessage());

                continue;
            }
            if ($mode === GenerationMode::LaravelData) {
                LaravelDataContainer::boot();
            }
            foreach ($payloads as $json => $expected) {
                // Symfony as `#[MapRequestPayload]` runs it: a payload of the wrong type is a 422 there.
                $outcome = $this->payloadOutcome($mode, $fqcn, (string)$json, self::SYMFONY_REQUEST_PAYLOAD_CONTEXT);
                if (array_key_exists($json, $diverging[$mode->value] ?? [])) {
                    $expected = $diverging[$mode->value][$json];
                }
                // An unasserted answer is still an answer: a crash is a 500 whatever the verdict should be.
                if ($expected === null && $outcome->verdict !== PayloadVerdict::Crashed) {
                    continue;
                }
                $wanted = match ($expected) {
                    true => PayloadVerdict::Accepted,
                    false => PayloadVerdict::Refused,
                    // Unasserted: either verdict but a crash.
                    null => PayloadVerdict::Refused,
                };
                if ($outcome->verdict !== $wanted) {
                    $misses[] = sprintf(
                        '%s: %s %s, expected %s (%s: %s)',
                        $mode->value,
                        $json,
                        $outcome->verdict->value,
                        $wanted->value,
                        $outcome->stage,
                        $outcome->detail,
                    );
                }
            }
        }

        return $misses;
    }

    /**
     * The one place a mode name turns into an implementation. No `default` arm on purpose: a mode
     * added to `GenerationMode` without a verdict here fails with `UnhandledMatchError` instead of
     * quietly going unmeasured.
     *
     * @param array<string, mixed> $spec
     * @return array{valid: bool, invalid: bool}
     */
    private function verdict(GenerationMode $mode, array $spec, string $key, string $validJson, string $invalidJson): array
    {
        return match ($mode) {
            GenerationMode::Runtime => $this->runtimeVerdict($spec, $key, $validJson, $invalidJson),
            GenerationMode::Symfony => $this->symfonyVerdict($spec, $key, $validJson, $invalidJson),
            GenerationMode::Laravel => $this->laravelVerdict($spec, $key, $validJson, $invalidJson),
            GenerationMode::LaravelData => $this->laravelDataVerdict($spec, $key, $validJson, $invalidJson),
            GenerationMode::Yii3 => $this->yii3Verdict($spec, $key, $validJson, $invalidJson),
        };
    }

    /**
     * Hydration AND validation, as in every other mode: a payload the rules accept but the object
     * cannot hold is not "accepted" in any useful sense — and in this mode hydration is where several
     * rejections actually happen (an out-of-range enum, a nested shape that will not build).
     *
     * Through `ValidatingHydrator`, the setup README.yii3 makes mandatory: the hydrator casts before
     * any rule runs, and only the raw `#[Validate]` checks see what the payload actually said. A plain
     * `Hydrator` skips them by design, so measuring through it charged yii3 with gaps — a string cast
     * to `0`, an optional enum the hydrator could not fill and left absent — that the documented
     * setup does not have.
     *
     * @param array<string, mixed> $spec
     * @return array{valid: bool, invalid: bool}
     */
    private function yii3Verdict(array $spec, string $key, string $validJson, string $invalidJson): array
    {
        $fqcn = $this->generate($spec, $this->namespaceFor(GenerationMode::Yii3, $key), 'yii3');
        $this->skipYii3WithoutIntl($fqcn, $validJson, $key);

        $accepts = fn(string $json): bool => $this->yii3Outcome($fqcn, $json)->isAccepted();

        return ['valid' => $accepts($validJson), 'invalid' => $accepts($invalidJson)];
    }

    /**
     * The keyword cases yii3 mode cannot answer the common way, and why.
     *
     * Both reasons are properties of the FRAMEWORK, not gaps in the emitter, and both were measured
     * before being written down here.
     *
     * @return array<string, array<string, array{expected: mixed, reason: string}>>
     */
    private static function declaredDivergences(): array
    {
        $coerced = self::diverges(
            mode: GenerationMode::Yii3,
            expected: ['valid' => true, 'invalid' => true],
            reason: 'the hydrator CASTS before any rule runs — PhpNativeTypeCaster turned 5 into "5", so the '
            . 'type rule sees a valid value. Dropping that caster was measured too and is worse: '
            . 'valid payloads stop hydrating as well. Symfony mode diverges here for the same reason.',
        );

        // Symfony types the property `DateTimeImmutable`, so the serializer parses the string before
        // any constraint runs and PHP's parser is generous — the same leniency the scalar case
        // records. Pinned again one level down, because a container is reached through different
        // code and "the scalar diverges" is not proof that the item does.
        $lenientDateTime = self::diverges(
            mode: GenerationMode::Symfony,
            expected: ['valid' => true, 'invalid' => true],
            reason: 'the property is a DateTimeImmutable and the serializer parses the item before any '
            . 'constraint runs; PHP accepts what the schema does not, exactly as for a scalar '
            . 'date-time — see "a loose format: date-time string"',
        );

        // Symfony reads a `format: date` with `!Y-m-d`, which refuses a phrase or a date-time but rolls
        // `2026-13-45` over into 2027 instead of failing — README.support-matrix, the impossible
        // calendar date row. The keyword itself is pinned with a phrase by `testAFormatDateIsParsedStrictly`.
        $overflowingDate = self::diverges(
            mode: GenerationMode::Symfony,
            expected: ['valid' => true, 'invalid' => true],
            reason: 'the serializer reads the date as `!Y-m-d` before any constraint runs, and PHP rolls '
            . 'month 13 over instead of failing',
        );

        return [
            // A `false` branch can never match, so this `anyOf` collapses to the single `type: string`
            // branch and the property is typed `?string` — but no raw `#[Validate]` is emitted for a
            // composition, so the caster above reaches the value first. The boolean is carried into
            // the constraints correctly; what diverges is the coercion alone.
            'anyOf with a false branch' => $coerced,
            'oneOf with a false branch' => $coerced,
            'format date-time in a list' => $lenientDateTime,
            'format date' => $overflowingDate,
            'format date in a list' => $overflowingDate,
            'format date in a map' => $overflowingDate,
        ];
    }

    /**
     * Skip the yii3 arm when, and only when, THIS document actually needs ext-intl.
     *
     * One thing needs it: the `#[ToDateTime]` resolver a SCALAR temporal property carries — its
     * constructor defaults name `IntlDateFormatter`, so it cannot even be built without the
     * extension. Which documents that covers used to be guessed from the schema (`"format":"date"`
     * anywhere in it), and the guess went stale the moment a temporal CONTAINER stopped emitting the
     * attribute: those cases were skipped while hydrating and validating perfectly well. So the
     * object is asked instead — the resolver's own failure is the only witness that does not rot.
     */
    private function skipYii3WithoutIntl(string $fqcn, string $probeJson, string $key): void
    {
        if (extension_loaded('intl')) {
            return;
        }

        $payload = json_decode($probeJson, true);
        try {
            (new Yii3Container())->hydrate($fqcn, is_array($payload) ? $payload : []);
        } catch (Error $error) {
            if (!str_contains($error->getMessage(), 'IntlDateFormatter')) {
                return;
            }

            self::assertTrue(
                condition: GenerationMode::Yii3->isLast(),
                message: 'yii3 may be skipped for a missing ext-intl, and a skip aborts the whole test — so it '
                . 'must be the LAST case in GenerationMode, or the modes after it stop being measured.',
            );
            self::markTestSkipped(sprintf('yii3 mode needs ext-intl for a temporal property ("%s").', $key));
        } catch (Throwable) {
            // Anything else is a real verdict about this payload; the measurement below reports it.
        }
    }

    /**
     * The shape almost every case shares: one required property `f` carrying the schema under test.
     *
     * @param array<string, mixed> $propertySchema
     * @return array<string, mixed>
     */
    private static function probeSpec(array $propertySchema): array
    {
        return [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Probe' => [
                        'type' => 'object',
                        'required' => ['f'],
                        'properties' => ['f' => $propertySchema],
                    ],
                ],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $spec
     * @return array{valid: bool, invalid: bool}
     */
    private function runtimeVerdict(array $spec, string $key, string $validJson, string $invalidJson): array
    {
        $fqcn = $this->generate($spec, $this->namespaceFor(GenerationMode::Runtime, $key), 'runtime');

        // The runtime deserializer validates on the way in; normalizing re-checks the DTO.
        $accepts = fn(string $json): bool => $this->runtimeOutcome($fqcn, $json)->isAccepted();

        return ['valid' => $accepts($validJson), 'invalid' => $accepts($invalidJson)];
    }

    /**
     * The JSON a mode writes back for a payload it accepted (see `RunsPayloadsThroughModes`), or its
     * verdict and the evidence when it did not accept it.
     *
     * @param array<string, mixed> $spec
     */
    private function writtenBack(GenerationMode $mode, array $spec, string $key, string $json): string
    {
        $fqcn = $this->generate($spec, $this->namespaceFor($mode, $key), $mode->value);
        if ($mode === GenerationMode::LaravelData) {
            LaravelDataContainer::boot();
        }
        $outcome = $this->payloadOutcome($mode, $fqcn, $json, self::SYMFONY_REQUEST_PAYLOAD_CONTEXT);

        return $outcome->encoded ?? sprintf('%s (%s: %s)', $outcome->verdict->value, $outcome->stage, $outcome->detail);
    }

    /**
     * The JSON the runtime writes back for a payload it accepted, or the refusal.
     *
     * @param array<string, mixed> $spec
     */
    private function runtimeRoundTrip(array $spec, string $key, string $json): string
    {
        $fqcn = $this->generate($spec, $this->namespaceFor(GenerationMode::Runtime, $key), 'runtime');
        $request = Request::create(
            uri: '/',
            method: 'POST',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: $json,
        );
        try {
            return (new DtoNormalizer())->validateAndNormalizeToJson((new DtoDeserializer())->deserialize($request, $fqcn));
        } catch (RuntimeException $e) {
            return 'refused: ' . $e->getMessage();
        }
    }

    /**
     * A FormRequest hands the controller `toDto()`, so hydration is part of the verdict: a payload the
     * rules accept but the DTO cannot hold is not "accepted" in any useful sense.
     *
     * @param array<string, mixed> $spec
     * @return array{valid: bool, invalid: bool}
     */
    private function laravelVerdict(array $spec, string $key, string $validJson, string $invalidJson): array
    {
        $fqcn = $this->generate($spec, $this->namespaceFor(GenerationMode::Laravel, $key), 'laravel');

        $accepts = fn(string $json): bool => $this->laravelOutcome($fqcn, $json)->isAccepted();

        return ['valid' => $accepts($validJson), 'invalid' => $accepts($invalidJson)];
    }

    /**
     * laravel-data mode goes through the package's own entry point, and through a REQUEST: its default
     * `validation_strategy` is `OnlyRequests`, so `from($array)` would hydrate without validating
     * anything and every case would "pass". The request is also where the emitted interpreter finds the
     * raw body it needs for the `type: object` check.
     *
     * @param array<string, mixed> $spec
     * @return array{valid: bool, invalid: bool}
     */
    private function laravelDataVerdict(array $spec, string $key, string $validJson, string $invalidJson): array
    {
        $fqcn = $this->generate($spec, $this->namespaceFor(GenerationMode::LaravelData, $key), 'laravel-data');
        LaravelDataContainer::boot();

        $accepts = fn(string $json): bool => $this->laravelDataOutcome($fqcn, $json)->isAccepted();

        return ['valid' => $accepts($validJson), 'invalid' => $accepts($invalidJson)];
    }

    /**
     * @param array<string, mixed> $spec
     * @return array{valid: bool, invalid: bool}
     */
    private function symfonyVerdict(array $spec, string $key, string $validJson, string $invalidJson, array $context = []): array
    {
        $fqcn = $this->generate($spec, $this->namespaceFor(GenerationMode::Symfony, $key), 'symfony');

        $accepts = fn(string $json): bool => $this->symfonyOutcome($fqcn, $json, $context)->isAccepted();

        return ['valid' => $accepts($validJson), 'invalid' => $accepts($invalidJson)];
    }
}
