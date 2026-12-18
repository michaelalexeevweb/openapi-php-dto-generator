<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Runtime;

use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * What a document says that the generator cannot read as written. A value of the wrong type, or a schema
 * that contradicts itself, stops generation with the keyword and the JSON pointer it stands at; a
 * spelling the generator reads, converts or ignores is a warning, once, with its pointer. Before 3.2
 * each of the errors generated — `default: "abc"` on an integer as `= 0`, `enum: ["a", 1]` with `1` as
 * `"1"`, an uncompilable `pattern` refusing every payload at runtime — and none of the warnings was said.
 */
final class SpecDiagnosticsTest extends TestCase
{
    private const string AT = '#/components/schemas/Widget/properties/';

    private string $output;

    protected function setUp(): void
    {
        $this->output = sys_get_temp_dir() . '/spec-diagnostics-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->output . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->output);
    }

    /**
     * @param array<string, mixed> $property
     */
    #[DataProvider('errorCases')]
    public function testAWrongTypeOrAContradictionIsAGenerationError(array $property, string $message, string $version = '3.1.0'): void
    {
        try {
            $this->generate(properties: ['alpha' => $property], version: $version);
        } catch (RuntimeException $exception) {
            $this->assertSame($message, $exception->getMessage());

            return;
        }
        $this->fail('The document generated: ' . $message);
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>, 1: string, 2?: string}>
     */
    public static function errorCases(): iterable
    {
        $at = self::AT . 'alpha';

        // Numeric keywords.
        yield 'bound that is no number' => [['type' => 'integer', 'maximum' => 'large'], '"maximum" at ' . $at . '/maximum is "large", not a number.'];
        yield 'count that is a boolean' => [['type' => 'string', 'minLength' => true], '"minLength" at ' . $at . '/minLength is true, not a number.'];
        yield 'fractional count' => [['type' => 'string', 'maxLength' => 2.5], '"maxLength" at ' . $at . '/maxLength is 2.5, not a whole number.'];
        yield 'fractional count as a string' => [['type' => 'array', 'items' => ['type' => 'string'], 'maxItems' => '2.5'], '"maxItems" at ' . $at . '/maxItems is "2.5", not a whole number.'];
        yield 'negative count' => [['type' => 'array', 'items' => ['type' => 'string'], 'minItems' => -1], '"minItems" at ' . $at . '/minItems is -1; a count cannot be negative.'];
        yield 'multipleOf zero' => [['type' => 'number', 'multipleOf' => 0], '"multipleOf" at ' . $at . '/multipleOf is 0; it must be greater than 0.'];
        yield 'negative multipleOf' => [['type' => 'number', 'multipleOf' => -0.5], '"multipleOf" at ' . $at . '/multipleOf is -0.5; it must be greater than 0.'];

        // Empty ranges.
        yield 'minimum above maximum' => [['type' => 'integer', 'minimum' => 5, 'maximum' => 3], '"minimum" 5 at ' . $at . ' is not below "maximum" 3; no value is valid.'];
        yield 'exclusive bound meeting the other' => [['type' => 'number', 'exclusiveMinimum' => 3, 'maximum' => 3], '"exclusiveMinimum" 3 at ' . $at . ' is not below "maximum" 3; no value is valid.'];
        yield '3.0 exclusive flag meeting the other bound' => [
            ['type' => 'number', 'minimum' => 3, 'exclusiveMinimum' => true, 'maximum' => 3],
            '"minimum" 3 at ' . $at . ' is not below "maximum" 3; no value is valid.',
            '3.0.3',
        ];
        yield 'minLength above maxLength' => [['type' => 'string', 'minLength' => 4, 'maxLength' => 2], '"minLength" 4 at ' . $at . ' is not below "maxLength" 2; no value is valid.'];
        yield 'minProperties above maxProperties' => [['type' => 'object', 'minProperties' => 2, 'maxProperties' => 1], '"minProperties" 2 at ' . $at . ' is not below "maxProperties" 1; no value is valid.'];

        // `enum`.
        yield 'empty enum' => [['type' => 'string', 'enum' => []], '"enum" at ' . $at . '/enum is empty; no value is valid.'];
        yield 'string member of an integer enum' => [['type' => 'integer', 'enum' => [1, 'b']], '"enum" at ' . $at . '/enum/1 is "b", which is not of the schema\'s type integer.'];
        yield 'number member of a string enum' => [['type' => 'string', 'enum' => ['a', 1]], '"enum" at ' . $at . '/enum/1 is 1, which is not of the schema\'s type string.'];

        // Data values of the wrong type.
        yield 'number default of a string' => [['type' => 'string', 'default' => 5], '"default" at ' . $at . '/default is 5, which is not of the schema\'s type string.'];
        yield 'word default of an integer' => [['type' => 'integer', 'default' => 'abc'], '"default" at ' . $at . '/default is "abc", which is not of the schema\'s type integer.'];
        yield 'numeric word with a tail' => [['type' => 'integer', 'default' => '5abc'], '"default" at ' . $at . '/default is "5abc", which is not of the schema\'s type integer.'];
        yield 'boolean default of a number' => [['type' => 'number', 'default' => true], '"default" at ' . $at . '/default is true, which is not of the schema\'s type number.'];
        yield 'string default of a boolean' => [['type' => 'boolean', 'default' => 'true'], '"default" at ' . $at . '/default is "true", which is not of the schema\'s type boolean.'];
        yield 'fraction default of an integer' => [['type' => 'integer', 'default' => '2.5'], '"default" at ' . $at . '/default is "2.5", which is not of the schema\'s type integer.'];
        yield 'object default of a list' => [['type' => 'array', 'items' => ['type' => 'string'], 'default' => ['a' => 'b']], '"default" at ' . $at . '/default is {"a":"b"}, which is not of the schema\'s type array.'];
        yield 'null default of a schema refusing null' => [['type' => 'string', 'default' => null], '"default" at ' . $at . '/default is null, which is not of the schema\'s type string.'];
        yield 'const of another type' => [['type' => 'integer', 'const' => 'x'], '"const" at ' . $at . '/const is "x", which is not of the schema\'s type integer.'];

        // Data values the schema itself refuses.
        yield 'default below the minimum' => [['type' => 'integer', 'minimum' => 10, 'default' => 1], '"default" at ' . $at . '/default is 1, which the schema itself refuses: value must be greater than or equal to 10.'];
        yield 'default outside the enum' => [['type' => 'string', 'enum' => ['red', 'blue'], 'default' => 'green'], '"default" at ' . $at . '/default is "green", which the schema itself refuses: value must be one of: "red", "blue".'];
        yield 'default against the pattern' => [['type' => 'string', 'pattern' => '^[a-z]+$', 'default' => 'A1'], '"default" at ' . $at . '/default is "A1", which the schema itself refuses: value must match pattern ^[a-z]+$.'];
        yield 'default of another format' => [['type' => 'string', 'format' => 'date', 'default' => 'soon'], '"default" at ' . $at . '/default is "soon", which the schema itself refuses: value must match format date.'];
        yield 'list default with too few items' => [['type' => 'array', 'items' => ['type' => 'string'], 'minItems' => 2, 'default' => ['a']], '"default" at ' . $at . '/default is ["a"], which the schema itself refuses: value must contain at least 2 items.'];

        // Keywords of a fixed kind.
        yield 'pattern no regex compiles' => [['type' => 'string', 'pattern' => '([a-z'], '"pattern" at ' . $at . '/pattern is "([a-z", which is no valid regular expression (Compilation failed: missing terminating ] for character class at offset 5).'];
        yield 'pattern that is no string' => [['type' => 'string', 'pattern' => 5], '"pattern" at ' . $at . '/pattern is 5, not a string.'];
        yield 'additionalProperties of another kind' => [['type' => 'object', 'additionalProperties' => 'yes'], '"additionalProperties" at ' . $at . '/additionalProperties is "yes"; it must be a boolean or a schema.'];
        yield 'uniqueItems of another kind' => [['type' => 'array', 'items' => ['type' => 'string'], 'uniqueItems' => 'yes'], '"uniqueItems" at ' . $at . '/uniqueItems is "yes", not a boolean.'];
        yield 'readOnly and writeOnly' => [['type' => 'string', 'readOnly' => true, 'writeOnly' => true], '"readOnly" and "writeOnly" at ' . $at . ' are both true; the property could be neither sent nor received.'];
    }

    public function testEveryErrorOfTheDocumentIsInTheOneMessageInDocumentOrder(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(implode(separator: "\n", array: [
            '"default" at ' . self::AT . 'alpha/default is "abc", which is not of the schema\'s type integer.',
            '"maxLength" at ' . self::AT . 'beta/items/maxLength is -2; a count cannot be negative.',
        ]));

        $this->generate(properties: [
            'alpha' => ['type' => 'integer', 'default' => 'abc'],
            'beta' => ['type' => 'array', 'items' => ['type' => 'string', 'maxLength' => -2]],
        ]);
    }

    /**
     * An `example` or `examples` member only documents: one its schema contradicts changes no behaviour, so
     * it is a warning and the document generates — unlike a `default` or a `const` saying the same.
     *
     * @param array<string, mixed> $property
     */
    #[DataProvider('contradictingExampleCases')]
    public function testAContradictingExampleIsAWarning(array $property, string $message): void
    {
        $warnings = $this->generate(properties: ['alpha' => $property]);

        $this->assertSame([$message], $warnings);
        $this->assertFileExists($this->output . '/Widget.php');
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function contradictingExampleCases(): iterable
    {
        $at = self::AT . 'alpha';

        // Of another type.
        yield 'word example of an integer' => [['type' => 'integer', 'example' => 'many'], '"example" at ' . $at . '/example is "many", which is not of the schema\'s type integer; it is only documentation.'];
        yield 'examples member of another type' => [['type' => 'boolean', 'examples' => [true, 'no']], '"examples" at ' . $at . '/examples/1 is "no", which is not of the schema\'s type boolean; it is only documentation.'];
        yield 'timestamp example of a date' => [['type' => 'string', 'format' => 'date', 'example' => 1721125613], '"example" at ' . $at . '/example is 1721125613, which is not of the schema\'s type string; it is only documentation.'];
        yield 'multi-line text example of an object' => [['type' => 'object', 'example' => "shade: red\nsize: 3"], '"example" at ' . $at . '/example is "shade: red\nsize: 3", which is not of the schema\'s type object; it is only documentation.'];
        yield 'list example of an integer item' => [['type' => 'array', 'items' => ['type' => 'integer', 'example' => [1, 2]]], '"example" at ' . $at . '/items/example is [1,2], which is not of the schema\'s type integer; it is only documentation.'];

        // Refused by the schema's own keywords.
        yield 'example longer than allowed' => [['type' => 'string', 'maxLength' => 2, 'example' => 'long'], '"example" at ' . $at . '/example is "long", which the schema itself refuses: value length must be at most 2 characters; it is only documentation.'];
        yield 'example outside the enum' => [['type' => 'string', 'enum' => ['red', 'blue'], 'example' => 'green'], '"example" at ' . $at . '/example is "green", which the schema itself refuses: value must be one of: "red", "blue"; it is only documentation.'];
        yield 'date-time example without seconds' => [['type' => 'string', 'format' => 'date-time', 'example' => '2024-05-01T10:30'], '"example" at ' . $at . '/example is "2024-05-01T10:30", which the schema itself refuses: value must match format date-time; it is only documentation.'];
        yield 'examples member against the pattern' => [['type' => 'string', 'pattern' => '^[a-z]+$', 'examples' => ['abc', 'A1']], '"examples" at ' . $at . '/examples/1 is "A1", which the schema itself refuses: value must match pattern ^[a-z]+$; it is only documentation.'];
    }

    /**
     * The generated docblock quotes the example as the document wrote it; nothing else reads it.
     */
    public function testAContradictingExampleIsQuotedAsWritten(): void
    {
        $this->generate(properties: ['alpha' => ['type' => 'string', 'format' => 'date', 'example' => 1721125613]]);

        $this->assertStringContainsString('Example: 1721125613', (string)file_get_contents($this->output . '/Widget.php'));
    }

    public function testAParameterExampleIsJudgedByTheParameterSchema(): void
    {
        $warnings = $this->generate(properties: [], paths: ['/widgets' => ['get' => [
            'parameters' => [
                ['name' => 'page', 'in' => 'query', 'schema' => ['type' => 'integer'], 'example' => 'x'],
                ['name' => 'shades', 'in' => 'query', 'schema' => ['type' => 'array', 'items' => ['type' => 'string']], 'example' => 'red,blue'],
            ],
            'responses' => ['200' => ['description' => 'ok']],
        ]]]);

        $this->assertSame(expected: [
            '"example" at #/paths/~1widgets/get/parameters/0/example is "x", which is not of the schema\'s type integer; it is only documentation.',
            '"example" at #/paths/~1widgets/get/parameters/1/example is "red,blue", which is not of the schema\'s type array; it is only documentation.',
        ], actual: $warnings);
    }

    public function testAContradictingDefaultOrConstStaysAnError(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(implode(separator: "\n", array: [
            '"default" at ' . self::AT . 'alpha/default is "green", which the schema itself refuses: value must be one of: "red", "blue".',
            '"const" at ' . self::AT . 'beta/const is 1721125613, which is not of the schema\'s type string.',
        ]));

        $this->generate(properties: [
            'alpha' => ['type' => 'string', 'enum' => ['red', 'blue'], 'default' => 'green', 'example' => 'green'],
            'beta' => ['type' => 'string', 'format' => 'date', 'const' => 1721125613],
        ]);
    }

    /**
     * A numeric string where only a number is admitted is the ONE conversion: read as the number, said
     * once where it stands — in a bound, a `default`, an `enum` member, a `const`, an `example`.
     */
    public function testANumericStringWhereANumberIsExpectedIsConvertedWithAWarning(): void
    {
        $warnings = $this->generate(properties: [
            'size' => ['type' => 'integer', 'minimum' => '5', 'default' => '7', 'enum' => ['7', 8], 'example' => '8'],
            'ratio' => ['type' => 'number', 'const' => '0.5'],
            'count' => ['type' => 'string', 'maxLength' => '8', 'default' => '12'],
        ]);

        $this->assertSame(expected: [
            '"minimum" at ' . self::AT . 'size/minimum is the string "5"; read as the number 5 — write it as a number.',
            '"enum" at ' . self::AT . 'size/enum/0 is the string "7"; read as the number 7 — write it as a number.',
            '"default" at ' . self::AT . 'size/default is the string "7"; read as the number 7 — write it as a number.',
            '"example" at ' . self::AT . 'size/example is the string "8"; read as the number 8 — write it as a number.',
            '"const" at ' . self::AT . 'ratio/const is the string "0.5"; read as the number 0.5 — write it as a number.',
            '"maxLength" at ' . self::AT . 'count/maxLength is the string "8"; read as the number 8 — write it as a number.',
        ], actual: $warnings);
        $widget = (string)file_get_contents($this->output . '/WidgetSize.php');
        $this->assertStringContainsString('enum WidgetSize: int', $widget);
        $this->assertStringContainsString('case VALUE_7 = 7;', $widget);
        // A string's numeric default is a string: nothing converted, nothing said.
        $this->assertStringContainsString("= '12'", (string)file_get_contents($this->output . '/Widget.php'));
    }

    /**
     * A body the document describes as plain text — a string, binary or no schema at all — is one the
     * application reads whole; no DTO would hold it, so there is nothing to warn about. A structured
     * body in a media type the generated code does not read still gets the warning.
     */
    public function testATextBodyInAnUnreadMediaTypeIsNoWarning(): void
    {
        $body = static fn(array $content): array => ['/logs' => ['post' => [
            'requestBody' => ['content' => $content],
            'responses' => ['204' => ['description' => 'ok']],
        ]]];
        $warning = 'Request body at #/paths/~1logs/post/requestBody/content has only %s; the generated code reads JSON and form bodies, so this body stays empty.';

        $this->assertSame(expected: [], actual: $this->generate(properties: [], paths: $body([
            'application/x-ndjson' => ['schema' => ['type' => 'string']],
            'text/plain' => ['schema' => ['type' => 'string', 'format' => 'binary']],
            'application/octet-stream' => [],
        ])));
        $this->assertSame(expected: [sprintf($warning, 'application/x-ndjson, application/xml')], actual: $this->generate(properties: [], paths: $body([
            'application/x-ndjson' => ['schema' => ['type' => 'string']],
            'application/xml' => ['schema' => ['type' => 'object', 'properties' => ['q' => ['type' => 'string']]]],
        ])));
        $this->assertSame(expected: [sprintf($warning, 'text/csv')], actual: $this->generate(properties: [], paths: $body([
            'text/csv' => ['schema' => ['type' => 'array', 'items' => ['type' => 'string']]],
        ])));
        // JSON lines described by `itemSchema` are read, one line at a time.
        $this->assertSame(expected: [], actual: $this->generate(properties: [], paths: $body([
            'application/x-ndjson' => ['itemSchema' => ['type' => 'object', 'properties' => ['q' => ['type' => 'string']]]],
        ])));
    }

    /**
     * What is read, converted or ignored while the document is still usable: once each, with its pointer.
     */
    public function testA30DocumentGetsItsWarningsOnceEach(): void
    {
        $warnings = $this->generate(
            properties: [
                'const' => ['type' => 'string', 'const' => 'x'],
                'const2' => ['type' => 'string', 'const' => 'y'],
                'listed' => ['type' => ['string', 'null']],
                'phone' => ['type' => 'string', 'format' => 'phone'],
                'phone2' => ['type' => 'string', 'format' => 'phone'],
                'tuple' => ['type' => 'array', 'items' => [['type' => 'string']]],
                'bare' => ['type' => 'array'],
                'flag' => ['type' => 'integer', 'exclusiveMinimum' => true],
                'narrowed' => ['$ref' => '#/components/schemas/Label', 'maxLength' => 3],
            ],
            version: '3.0.3',
            paths: ['/widgets' => ['post' => [
                'parameters' => [
                    ['name' => 'legacy', 'in' => 'body', 'schema' => ['type' => 'string']],
                    ['name' => 'bare', 'in' => 'query'],
                ],
                'requestBody' => ['content' => ['application/xml' => ['schema' => ['type' => 'object', 'properties' => ['q' => ['type' => 'string']]]]]],
                'responses' => ['200' => ['description' => 'ok']],
            ]]],
            extraSchemas: ['Label' => ['type' => 'string']],
        );

        $this->assertSame(expected: [
            '"in" at #/paths/~1widgets/post/parameters/0/in is "body", which is no OpenAPI 3 parameter location (path, query, querystring, header, cookie); parameter "legacy" is skipped.',
            'Parameter "bare" at #/paths/~1widgets/post/parameters/1 has neither "schema" nor "content"; it is skipped.',
            'Request body at #/paths/~1widgets/post/requestBody/content has only application/xml; the generated code reads JSON and form bodies, so this body stays empty.',
            '"const" at ' . self::AT . 'const/const is an OpenAPI 3.1 keyword in a 3.0 document; it is read as 3.1 reads it.',
            '"type" at ' . self::AT . 'listed/type is ["string","null"], an OpenAPI 3.1 spelling in a 3.0 document; it is read as 3.1 reads it.',
            '"format" at ' . self::AT . 'phone/format is "phone", a format no mode checks; any value is accepted.',
            '"items" at ' . self::AT . 'tuple/items is a list (the draft-4 tuple form); it is ignored — use "prefixItems".',
            '"type" at ' . self::AT . 'bare/type is "array" without "items", which OpenAPI 3.0 requires; any item is accepted.',
            '"exclusiveMinimum" at ' . self::AT . 'flag/exclusiveMinimum is true beside no "minimum"; it is ignored.',
            '"$ref" at ' . self::AT . 'narrowed/$ref has "maxLength" beside it; OpenAPI 3.0 ignores what stands beside a $ref, the generator applies it.',
        ], actual: $warnings);
    }

    public function testA31DocumentGetsThe30SpellingsOnceEach(): void
    {
        $warnings = $this->generate(properties: [
            'maybe' => ['type' => 'string', 'nullable' => true],
            'other' => ['type' => 'string', 'nullable' => true],
            'low' => ['type' => 'integer', 'minimum' => 1, 'exclusiveMinimum' => true],
            'high' => ['type' => 'integer', 'maximum' => 9, 'exclusiveMaximum' => false],
        ]);

        $this->assertSame(expected: [
            '"nullable" at ' . self::AT . 'maybe/nullable is no OpenAPI 3.1 keyword; write "type": [..., "null"].',
            '"exclusiveMinimum" at ' . self::AT . 'low/exclusiveMinimum is a boolean, the OpenAPI 3.0 spelling, in a 3.1 document; it is read as 3.0 reads it.',
            '"exclusiveMaximum" at ' . self::AT . 'high/exclusiveMaximum is a boolean, the OpenAPI 3.0 spelling, in a 3.1 document; it is read as 3.0 reads it.',
        ], actual: $warnings);
    }

    /**
     * A pattern that is valid ECMA-262 but that PCRE cannot compile — an unbounded lookbehind — is a limit
     * of the engine, not an error of the document: it matches no value, said once. And a 3.0 `nullable`
     * beside an empty `enum` admits null, so that enum is not empty.
     */
    public function testWhatTheDocumentMayWriteIsNoError(): void
    {
        $warnings = $this->generate(properties: [
            'tail' => ['type' => 'string', 'pattern' => '(?<=a+)b'],
            'nothing' => ['type' => 'string', 'nullable' => true, 'enum' => []],
        ], version: '3.0.3');

        $this->assertSame(expected: [
            '"pattern" at ' . self::AT . 'tail/pattern is "(?<=a+)b", which PCRE cannot compile (Compilation failed: length of lookbehind assertion is not limited at offset 0); it matches no value.',
        ], actual: $warnings);
    }

    /**
     * A pattern from a document runs on every request. Nested repetition makes PCRE try every split of
     * the subject: PHP's backtrack limit stops it, but only after a few milliseconds per value — per list
     * item in a framework that checks every item. No step limit tells a long valid value of an ordinary
     * pattern from a short one built against a nested repetition, so the pattern is refused where it is
     * written (5.3.14): an error, unless `--allow-backtracking-patterns` makes it a warning. A plain
     * pattern stays silent.
     */
    public function testAPatternThatBacktracksCatastrophicallyIsAGenerationError(): void
    {
        $patterns = [
            'nested' => '^(a+)+$',
            'alternation' => '^(a|aa)+$',
            'requiredTail' => '^([a-zA-Z0-9]+[-_.]?)*@',
            'prefixed' => '^ab(c+)+d$',
            'uuid' => '^[a-f0-9]{8}(-[a-f0-9]{4}){3}-[a-f0-9]{12}$',
            'delimited' => '^(ab+)+$',
            'date' => '^\d{4}-\d{2}-\d{2}$',
        ];
        $properties = [];
        foreach ($patterns as $name => $pattern) {
            $properties[$name] = ['type' => 'string', 'pattern' => $pattern];
        }

        try {
            $this->generate(properties: $properties);
            $this->fail('a backtracking pattern was generated');
        } catch (RuntimeException $exception) {
            preg_match_all('~"pattern" at ' . preg_quote(self::AT, '~') . '(\w+)/pattern .*?--allow-backtracking-patterns~', $exception->getMessage(), $refused);
            $this->assertSame(expected: ['nested', 'alternation', 'requiredTail', 'prefixed'], actual: $refused[1], message: $exception->getMessage());
        }

        $warned = array_map(
            callback: static fn(string $warning): string => (string)preg_replace('~^"pattern" at ' . preg_quote(self::AT, '~') . '(\w+)/pattern .*~s', '$1', $warning),
            array: $this->generate(properties: $properties, allowBacktrackingPatterns: true),
        );

        $this->assertSame(expected: ['nested', 'alternation', 'requiredTail', 'prefixed'], actual: $warned);
    }

    /**
     * Object branches no field tells apart: a value several accept may become a branch whose own constraints
     * it breaks. Warned once per union; `required` on the branches or a `discriminator` silences it.
     */
    public function testAUnionOfObjectBranchesNoFieldTellsApartIsWarnedAbout(): void
    {
        $short = ['type' => 'object', 'properties' => ['a' => ['type' => 'string', 'maxLength' => 3]]];
        $count = ['type' => 'object', 'properties' => ['b' => ['type' => 'integer']]];
        $warnings = $this->generate(
            properties: [
                'loose' => ['anyOf' => [$short, $count]],
                'byRef' => ['oneOf' => [['$ref' => '#/components/schemas/Short'], ['$ref' => '#/components/schemas/Count']]],
                'required' => ['anyOf' => [$short + ['required' => ['a']], $count + ['required' => ['b']]]],
                'tagged' => ['oneOf' => [['$ref' => '#/components/schemas/Short'], ['$ref' => '#/components/schemas/Count']], 'discriminator' => ['propertyName' => 'a']],
                'scalars' => ['anyOf' => [['type' => 'string'], ['type' => 'integer']]],
            ],
            extraSchemas: ['Short' => $short, 'Count' => $count],
        );
        $apart = array_values(array_filter(
            array: $warnings,
            callback: static fn(string $warning): bool => str_contains($warning, 'no field tells apart'),
        ));

        $this->assertSame(expected: [
            '"anyOf" at ' . self::AT . 'loose has object branches no field tells apart (0, 1): none lists "required" and there is no "discriminator", so a value several branches accept may be built as a branch whose own constraints it breaks. Give each branch "required" fields of its own, or a "discriminator".',
            '"oneOf" at ' . self::AT . 'byRef has object branches no field tells apart (Short, Count): none lists "required" and there is no "discriminator", so a value several branches accept may be built as a branch whose own constraints it breaks. Give each branch "required" fields of its own, or a "discriminator".',
        ], actual: $apart);
    }

    /**
     * `admin` beside `аdmin` (Cyrillic first letter) are two fields that look like one; `role` beside
     * `rule` differ in a way a reader sees, and are not warned about.
     */
    public function testPropertiesWhoseNamesReadAlikeAreWarnedAbout(): void
    {
        $warnings = $this->generate(properties: [
            'admin' => ['type' => 'boolean'],
            "\u{0430}dmin" => ['type' => 'boolean'],
            'role' => ['type' => 'string'],
            'rule' => ['type' => 'string'],
        ]);

        $this->assertSame(expected: [
            '"properties" at #/components/schemas/Widget/properties names "admin" and "' . "\u{0430}" . 'dmin", which read alike ("'
            . "\u{0430}" . '" (U+0430) for "a"): two fields a reader cannot tell apart. Rename one.',
        ], actual: $warnings);
    }

    public function testASoundDocumentGetsNoDiagnostic(): void
    {
        $warnings = $this->generate(properties: [
            'size' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 9, 'default' => 3, 'example' => 4],
            'label' => ['type' => 'string', 'pattern' => '^[a-z]+$', 'default' => 'abc', 'example' => 'xyz'],
            'email' => ['type' => 'string', 'format' => 'email', 'example' => 'a@example.com'],
            'tags' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => ['a', 'b']], 'default' => ['a'], 'uniqueItems' => true],
            'maybe' => ['type' => ['string', 'null'], 'default' => null],
            'meta' => ['type' => 'object', 'additionalProperties' => ['type' => 'integer'], 'default' => []],
            // A property NAMED like a keyword is a name, and an example's content is data.
            'minimum' => ['type' => 'object', 'example' => ['maxLength' => 'x']],
        ]);

        $this->assertSame([], $warnings);
    }

    /**
     * @param array<string, mixed> $properties
     * @param array<string, mixed> $paths
     * @param array<string, mixed> $extraSchemas
     * @return list<string> the warnings of the run that carry a JSON pointer
     */
    private function generate(array $properties, string $version = '3.1.0', array $paths = [], array $extraSchemas = [], bool $allowBacktrackingPatterns = false): array
    {
        $generator = (new GenerateDtoCommand())->withBacktrackingPatternsAllowed($allowBacktrackingPatterns);
        $generator->generateFromArray(
            openApi: [
                'openapi' => $version,
                'info' => ['title' => 'Diagnostics', 'version' => '1'],
                'paths' => $paths,
                'components' => ['schemas' => ['Widget' => ['type' => 'object', 'properties' => $properties]] + $extraSchemas],
            ],
            outputDirectory: $this->output,
            namespace: 'Zoo\Diagnostics',
            mode: GenerateDtoCommand::ATTRIBUTE_MODE_RUNTIME,
        );

        return array_values(array_filter(
            array: $generator->getGenerationWarnings(),
            callback: static fn(string $warning): bool => str_contains($warning, ' at #/'),
        ));
    }
}
