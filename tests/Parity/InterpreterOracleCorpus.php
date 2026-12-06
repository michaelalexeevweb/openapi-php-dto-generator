<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Parity;

use JsonException;
use OpenapiPhpDtoGenerator\Tests\Fuzz\FuzzRandom;

/**
 * The cases {@see InterpreterOracleTest} feeds to both interpreters: a schema node and a value, the value
 * as the JSON text a client sends, so each pass decodes it the way its reader does (associatively, or
 * with `\stdClass` objects).
 *
 * Four sources, each named in the case key:
 *
 *   jsts     every group of the JSON-Schema-Test-Suite copy whose schema needs no reference resolution
 *            (neither interpreter resolves `$ref` itself: the generator does that before either runs);
 *   keyword  every keyword of the semantics matrix, each in a few spellings, against one shared pool of
 *            boundary values — null, empties, numeric strings, huge integers, floats near the bounds,
 *            unicode, an object that looks like a list, numeric property names;
 *   format   every string format against strings picked for it, valid and invalid;
 *   combo    seeded random nestings of those keywords under allOf/anyOf/oneOf/not/if-then-else,
 *            properties and items, plus a self-similar (unrolled recursive) tree.
 *
 * Deterministic: the same corpus on every run, so a divergence it finds is reproducible by its key.
 */
final class InterpreterOracleCorpus
{
    private const string JSTS_DIRECTORY = __DIR__ . '/../fixtures/json-schema-test-suite';

    /** Keys whose value needs a resolver neither interpreter has. */
    private const array UNRESOLVED_KEYWORDS = ['$ref', '$dynamicRef', '$recursiveRef', '$anchor', '$dynamicAnchor', '$id'];

    /** Number of random nested schemas. */
    private const int COMBO_SCHEMAS = 400;

    private const int COMBO_SEED = 3_2_0;

    /**
     * The shared pool every keyword schema is judged against, as JSON text.
     */
    public const array VALUE_POOL = [
        'null', 'true', 'false',
        '0', '1', '-1', '2', '3', '10', '11', '100',
        '0.0', '1.0', '1.5', '2.5', '-0.5', '0.1', '0.3', '9.99', '10.0', '10.000001',
        '1e308', '-1e308', '1.7976931348623157e308',
        '9223372036854775807', '-9223372036854775808', '9223372036854775808', '18446744073709551616',
        '9.2233720368547758e18', '1e20', '4294967295', '4294967296', '2147483647', '2147483648', '-2147483649',
        '""', '"0"', '"1"', '"1.0"', '"-1"', '"1e3"', '" 1"', '"abc"', '"a"', '"ab"', '"abcd"', '"A1"',
        '"ñandú"', '"日本語"', '"😀"', '"é"', '"\u0000"', '"true"', '"null"',
        '[]', '[1]', '[1,2]', '[1,1]', '[1,"1"]', '["a","b"]', '[null]', '[[]]', '[{}]', '[1,2,3,4]', '[1.0,1]',
        '{}', '{"a":1}', '{"a":"x"}', '{"b":2}', '{"a":1,"b":2}', '{"a":null}', '{"0":"x"}', '{"1":"y"}',
        '{"0":"x","1":"y"}', '{"a":{"b":1}}', '{"x-a":1}', '{"aa":1,"ab":2}', '{"a":[]}', '{"a":{}}',
    ];

    /**
     * Strings chosen for the string formats, valid for one format or another and invalid for most.
     */
    public const array FORMAT_STRINGS = [
        '', ' ', 'abc',
        '2024-02-29', '2023-02-29', '2024-1-01', '2024-13-01', '20240101',
        '2024-02-29T12:30:00Z', '2024-02-29t12:30:00z', '2024-02-29 12:30:00Z', '2024-02-29T12:30:00+01:00',
        '2024-02-29T12:30:60Z', '2024-02-29T12:30:00.123456Z', '2024-02-29T12:30:00', 'tomorrow', '@1700000000',
        '12:30:00Z', '12:30:00+01:00', '12:30:00', '24:00:00Z', '23:59:60Z', '12:30:00.5Z',
        'a@example.com', 'a@b', 'a@', 'ф@example.com', 'a@пример.рф', 'a..b@example.com', '"a b"@example.com',
        '123e4567-e89b-12d3-a456-426614174000', '123E4567-E89B-12D3-A456-426614174000', '123e4567e89b12d3a456426614174000',
        '123e4567-e89b-12d3-a456-42661417400g',
        'http://example.com/path?q=1#f', 'urn:isbn:0451450523', '//example.com', '/relative', 'http://ex ample.com',
        'http://例え.jp/パス', 'mailto:a@example.com', '#frag', 'http://[::1]:80/', 'http://example.com/%zz',
        'http://example.com/{id}', '{+path}/x', '{', '{a,b}', '{?q*}',
        'P1D', 'PT1H', 'P1Y2M3DT4H5M6S', 'P', 'PT', 'P1W', 'P1.5D', '1D',
        '/a/b', '/a~0b/c~1d', '/a~2', 'a/b', '0', '1/a', '0#', '-1/a', '01',
        '^a+$', '[', '(?<n>a)', '\p{L}', 'a{2,1}',
        'example.com', 'ex_ample.com', '-example.com', 'a.b.c', 'пример.рф', 'xn--e1afmkfd.xn--p1ai', 'ex..ample',
        "\u{0301}a.com", 'a。b', 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa.com', 'localhost',
        '192.168.0.1', '256.0.0.1', '1.2.3', '::1', '2001:db8::1', '2001:db8:::1', '::ffff:192.168.0.1',
        'aGVsbG8=', 'aGVsbG8', 'aGVs bG8=', '!!!!', 'YQ==', 'YQ',
    ];

    public const array STRING_FORMATS = [
        'date', 'date-time', 'datetime', 'time', 'email', 'idn-email', 'uuid', 'uri', 'iri', 'uri-reference',
        'iri-reference', 'uri-template', 'duration', 'json-pointer', 'relative-json-pointer', 'regex', 'hostname',
        'idn-hostname', 'ipv4', 'ipv6', 'byte', 'password', 'binary', 'unknown-format',
    ];

    public const array NUMERIC_FORMATS = ['int32', 'int64', 'uint32', 'uint64', 'float', 'double'];

    /**
     * @return iterable<string, array{schema: array<string, mixed>|bool, json: string}>
     */
    public static function cases(): iterable
    {
        yield from self::jstsCases();
        yield from self::keywordCases();
        yield from self::formatCases();
        yield from self::comboCases();
    }

    /**
     * @return iterable<string, array{schema: array<string, mixed>|bool, json: string}>
     */
    private static function jstsCases(): iterable
    {
        $files = glob(self::JSTS_DIRECTORY . '/*.json') ?: [];
        sort($files);
        foreach ($files as $file) {
            $groups = self::decode((string)file_get_contents($file));
            if (!is_array($groups)) {
                continue;
            }
            foreach ($groups as $groupIndex => $group) {
                if (!is_object($group) || !property_exists($group, 'schema') || self::needsResolver($group->schema)) {
                    continue;
                }
                foreach (is_array($group->tests ?? null) ? $group->tests : [] as $testIndex => $test) {
                    yield sprintf('jsts %s #%d.%d', basename($file, '.json'), $groupIndex, $testIndex) => [
                        'schema' => self::schemaOf($group->schema),
                        'json' => self::encode(is_object($test) ? ($test->data ?? null) : null),
                    ];
                }
            }
        }
    }

    /**
     * @return iterable<string, array{schema: array<string, mixed>|bool, json: string}>
     */
    private static function keywordCases(): iterable
    {
        foreach (self::keywordSchemas() as $label => $schema) {
            foreach (self::VALUE_POOL as $json) {
                yield sprintf('keyword %s <- %s', $label, $json) => ['schema' => $schema, 'json' => $json];
            }
        }
    }

    /**
     * @return iterable<string, array{schema: array<string, mixed>|bool, json: string}>
     */
    private static function formatCases(): iterable
    {
        foreach (self::STRING_FORMATS as $format) {
            foreach ([['format' => $format], ['type' => 'string', 'format' => $format]] as $schema) {
                foreach (self::FORMAT_STRINGS as $string) {
                    $json = self::encode($string);
                    yield sprintf('format %s <- %s', self::encode($schema), $json) => ['schema' => $schema, 'json' => $json];
                }
            }
        }
        foreach (self::NUMERIC_FORMATS as $format) {
            foreach ([['format' => $format], ['type' => 'integer', 'format' => $format], ['type' => 'number', 'format' => $format]] as $schema) {
                foreach (self::VALUE_POOL as $json) {
                    yield sprintf('format %s <- %s', self::encode($schema), $json) => ['schema' => $schema, 'json' => $json];
                }
            }
        }
    }

    /**
     * @return iterable<string, array{schema: array<string, mixed>|bool, json: string}>
     */
    private static function comboCases(): iterable
    {
        $random = new FuzzRandom(self::COMBO_SEED);
        $atoms = array_values(self::keywordSchemas());
        for ($index = 0; $index < self::COMBO_SCHEMAS; $index++) {
            $schema = self::comboSchema($random, $atoms, 0);
            $values = [...$random->sample(self::VALUE_POOL, 12), ...self::valuesShapedFor($random, $schema, 6)];
            foreach (array_unique($values) as $json) {
                yield sprintf('combo #%d <- %s', $index, $json) => ['schema' => $schema, 'json' => $json];
            }
        }

        // A recursive tree, unrolled: the same node at every level, as the generator inlines it.
        $tree = ['type' => 'integer'];
        for ($level = 0; $level < 5; $level++) {
            $tree = [
                'type' => 'object',
                'required' => ['v'],
                'properties' => ['v' => ['type' => 'integer', 'minimum' => 0], 'kids' => ['type' => 'array', 'items' => $tree, 'maxItems' => 2]],
                'additionalProperties' => false,
            ];
        }
        $trees = [
            '{"v":1}', '{"v":1,"kids":[{"v":2},{"v":3,"kids":[{"v":4}]}]}', '{"v":1,"kids":[{"v":-2}]}',
            '{"v":1,"kids":[{"v":2,"kids":[{"v":3,"kids":[{"v":"x"}]}]}]}', '{"v":1,"kids":[{"v":2},{"v":3},{"v":4}]}',
            '{"v":1,"kids":[{"w":2}]}', '{"v":1,"kids":[{"v":2,"extra":true}]}', '{"kids":[]}', '{"v":1,"kids":{}}',
        ];
        foreach ($trees as $json) {
            yield 'combo tree <- ' . $json => ['schema' => $tree, 'json' => $json];
        }
    }

    /**
     * @param list<array<string, mixed>|bool> $atoms
     * @return array<string, mixed>|bool
     */
    private static function comboSchema(FuzzRandom $random, array $atoms, int $depth): array|bool
    {
        if ($depth >= 3 || $random->chance(0.3)) {
            return $random->pick($atoms);
        }
        $child = static fn(): array|bool => self::comboSchema($random, $atoms, $depth + 1);

        return match ($random->int(0, 9)) {
            0 => ['allOf' => [$child(), $child()]],
            1 => ['anyOf' => [$child(), $child()]],
            2 => ['oneOf' => [$child(), $child(), $child()]],
            3 => ['not' => $child()],
            4 => ['if' => $child(), 'then' => $child(), 'else' => $child()],
            5 => ['type' => 'object', 'properties' => ['a' => $child(), 'b' => $child()], 'required' => $random->pick([['a'], [], ['a', 'b']])],
            6 => ['type' => 'array', 'items' => $child(), 'minItems' => $random->int(0, 2)],
            7 => ['properties' => ['a' => $child()], 'unevaluatedProperties' => $random->pick([false, $child()]), 'anyOf' => [['properties' => ['b' => $child()]], $child()]],
            8 => ['prefixItems' => [$child()], 'unevaluatedItems' => $random->pick([false, $child()]), 'oneOf' => [['prefixItems' => [true, $child()]], $child()]],
            default => ['type' => [$random->pick(['object', 'array', 'string', 'integer']), 'null'], 'anyOf' => [$child(), $child()], 'not' => $child()],
        };
    }

    /**
     * Values built along the schema's own properties and items, so the nested keywords are reached.
     *
     * @param array<string, mixed>|bool $schema
     * @return list<string>
     */
    private static function valuesShapedFor(FuzzRandom $random, array|bool $schema, int $count): array
    {
        $values = [];
        for ($index = 0; $index < $count; $index++) {
            $values[] = self::encode(self::shapedValue($random, $schema, 0));
        }

        return $values;
    }

    /**
     * @param array<string, mixed>|bool $schema
     */
    private static function shapedValue(FuzzRandom $random, mixed $schema, int $depth): mixed
    {
        $leaf = static fn(): mixed => self::decode($random->pick(self::VALUE_POOL));
        if (!is_array($schema) || $depth > 4) {
            return $leaf();
        }
        foreach (['allOf', 'anyOf', 'oneOf'] as $keyword) {
            if (is_array($schema[$keyword] ?? null) && $schema[$keyword] !== [] && $random->chance(0.6)) {
                return self::shapedValue($random, $random->pick(array_values($schema[$keyword])), $depth + 1);
            }
        }
        if (is_array($schema['properties'] ?? null)) {
            $object = [];
            foreach ($schema['properties'] as $name => $propertySchema) {
                if ($random->chance(0.8)) {
                    $object[(string)$name] = self::shapedValue($random, $propertySchema, $depth + 1);
                }
            }
            if ($random->chance(0.2)) {
                $object['zz'] = $leaf();
            }

            return (object)$object;
        }
        if (array_key_exists('items', $schema) || array_key_exists('prefixItems', $schema)) {
            $list = [];
            $prefix = is_array($schema['prefixItems'] ?? null) ? array_values($schema['prefixItems']) : [];
            $length = $random->int(0, 3);
            for ($position = 0; $position < $length; $position++) {
                $list[] = self::shapedValue($random, $prefix[$position] ?? $schema['items'] ?? true, $depth + 1);
            }

            return $list;
        }

        return $leaf();
    }

    /**
     * Each keyword of the matrix in a few spellings.
     *
     * @return array<string, array<string, mixed>|bool>
     */
    public static function keywordSchemas(): array
    {
        $schemas = [
            'true' => true,
            'false' => false,
            'empty' => [],
            'not-empty' => ['not' => []],
        ];
        foreach (['string', 'integer', 'number', 'boolean', 'array', 'object', 'null'] as $type) {
            $schemas['type ' . $type] = ['type' => $type];
        }
        $more = [
            'type string|null' => ['type' => ['string', 'null']],
            'type integer|string' => ['type' => ['integer', 'string']],
            'type array|object' => ['type' => ['array', 'object']],
            'nullable string' => ['type' => 'string', 'nullable' => true],
            'nullable integer min' => ['type' => 'integer', 'nullable' => true, 'minimum' => 2],
            'enum mixed' => ['enum' => [1, '1', null]],
            'enum strings' => ['enum' => ['a', 'b']],
            'enum structured' => ['enum' => [[1], ['a' => 1]]],
            'enum float' => ['enum' => [1.0, 2.5]],
            'enum bool' => ['enum' => [true]],
            'enum typed' => ['type' => 'string', 'enum' => ['a', 'ab', '1']],
            'const 1' => ['const' => 1],
            'const "1"' => ['const' => '1'],
            'const null' => ['const' => null],
            'const []' => ['const' => []],
            'const object' => ['const' => ['a' => 1]],
            'const false' => ['const' => false],
            'const 1.0' => ['const' => 1.0],
            'minimum 0' => ['minimum' => 0],
            'minimum 1.5' => ['type' => 'number', 'minimum' => 1.5],
            'maximum 10' => ['maximum' => 10],
            'maximum huge' => ['type' => 'integer', 'maximum' => 9223372036854775807],
            'exclusiveMinimum 0' => ['exclusiveMinimum' => 0],
            'exclusiveMaximum 10' => ['type' => 'number', 'exclusiveMaximum' => 10],
            'exclusive 3.0 bool' => ['type' => 'number', 'minimum' => 1, 'exclusiveMinimum' => true, 'maximum' => 10, 'exclusiveMaximum' => true],
            'range integer' => ['type' => 'integer', 'minimum' => -1, 'maximum' => 3],
            'multipleOf 2' => ['multipleOf' => 2],
            'multipleOf 0.1' => ['type' => 'number', 'multipleOf' => 0.1],
            'multipleOf 0.01' => ['multipleOf' => 0.01],
            'multipleOf 1e-8' => ['multipleOf' => 1.0E-8],
            'multipleOf 1.5' => ['type' => 'number', 'multipleOf' => 1.5],
            'multipleOf 3 integer' => ['type' => 'integer', 'multipleOf' => 3],
            'minLength 1' => ['minLength' => 1],
            'minLength 3' => ['type' => 'string', 'minLength' => 3],
            'maxLength 0' => ['maxLength' => 0],
            'maxLength 2' => ['type' => 'string', 'maxLength' => 2],
            'pattern ^a' => ['pattern' => '^a'],
            'pattern digits' => ['type' => 'string', 'pattern' => '\d+'],
            'pattern letters' => ['pattern' => '^\p{L}+$'],
            'pattern accent' => ['pattern' => 'é'],
            'pattern anchored' => ['pattern' => '^[a-c]{1,2}$'],
            'pattern word' => ['pattern' => '^\w+$'],
            'minItems 1' => ['minItems' => 1],
            'maxItems 1' => ['type' => 'array', 'maxItems' => 1],
            'uniqueItems' => ['uniqueItems' => true],
            'uniqueItems false' => ['type' => 'array', 'uniqueItems' => false],
            'items integer' => ['items' => ['type' => 'integer']],
            'items false' => ['items' => false],
            'items typed list' => ['type' => 'array', 'items' => ['type' => 'string', 'minLength' => 1]],
            'prefixItems' => ['prefixItems' => [['type' => 'integer'], ['type' => 'string']]],
            'prefixItems closed' => ['prefixItems' => [['type' => 'integer']], 'items' => false],
            'prefixItems + items' => ['prefixItems' => [['type' => 'integer']], 'items' => ['type' => 'string']],
            'contains' => ['contains' => ['type' => 'integer', 'minimum' => 2]],
            'minContains 2' => ['contains' => ['type' => 'integer'], 'minContains' => 2],
            'maxContains 1' => ['contains' => ['type' => 'integer'], 'maxContains' => 1],
            'minContains 0' => ['contains' => ['type' => 'string'], 'minContains' => 0],
            'unevaluatedItems false' => ['prefixItems' => [['type' => 'integer']], 'unevaluatedItems' => false],
            'unevaluatedItems schema' => ['allOf' => [['prefixItems' => [true]]], 'unevaluatedItems' => ['type' => 'string']],
            'minProperties 1' => ['minProperties' => 1],
            'maxProperties 1' => ['type' => 'object', 'maxProperties' => 1],
            'required a' => ['required' => ['a']],
            'required numeric' => ['type' => 'object', 'required' => ['0']],
            'properties a' => ['properties' => ['a' => ['type' => 'integer']]],
            'properties numeric' => ['properties' => ['0' => ['type' => 'string'], '1' => ['type' => 'integer']]],
            'properties nested' => ['type' => 'object', 'properties' => ['a' => ['type' => 'object', 'properties' => ['b' => ['type' => 'string']]]]],
            'additionalProperties false' => ['properties' => ['a' => true], 'additionalProperties' => false],
            'additionalProperties schema' => ['type' => 'object', 'additionalProperties' => ['type' => 'integer']],
            'patternProperties' => ['patternProperties' => ['^a' => ['type' => 'integer']], 'additionalProperties' => false],
            'patternProperties digits' => ['patternProperties' => ['^\d+$' => ['type' => 'string']]],
            'propertyNames' => ['propertyNames' => ['pattern' => '^[a-z]+$']],
            'propertyNames maxLength' => ['type' => 'object', 'propertyNames' => ['maxLength' => 1]],
            'propertyNames false' => ['propertyNames' => false],
            'dependentRequired' => ['dependentRequired' => ['a' => ['b']]],
            'dependentSchemas' => ['dependentSchemas' => ['a' => ['required' => ['b']]]],
            'dependentSchemas false' => ['dependentSchemas' => ['a' => false]],
            'unevaluatedProperties false' => ['properties' => ['a' => true], 'unevaluatedProperties' => false],
            'unevaluatedProperties allOf' => ['allOf' => [['properties' => ['a' => true]]], 'unevaluatedProperties' => ['type' => 'integer']],
            'allOf' => ['allOf' => [['type' => 'integer'], ['minimum' => 2]]],
            'allOf false' => ['allOf' => [true, false]],
            'anyOf' => ['anyOf' => [['type' => 'string', 'maxLength' => 1], ['type' => 'integer']]],
            'anyOf objects' => ['anyOf' => [['type' => 'object', 'required' => ['a']], ['type' => 'object', 'required' => ['b']]]],
            'anyOf list or object' => ['anyOf' => [['type' => 'array'], ['type' => 'object', 'required' => ['0']]]],
            'oneOf' => ['oneOf' => [['type' => 'integer'], ['type' => 'number', 'minimum' => 2]]],
            'oneOf strings' => ['oneOf' => [['type' => 'string', 'minLength' => 2], ['type' => 'string', 'pattern' => '^a']]],
            'oneOf null' => ['oneOf' => [['type' => 'null'], ['type' => 'string']]],
            'not integer' => ['not' => ['type' => 'integer']],
            'not not' => ['not' => ['not' => ['type' => 'string']]],
            'if-then-else' => ['if' => ['type' => 'integer'], 'then' => ['minimum' => 2], 'else' => ['type' => 'string']],
            'if-then' => ['if' => ['properties' => ['a' => ['const' => 1]], 'required' => ['a']], 'then' => ['required' => ['b']]],
            'if-else' => ['if' => ['minLength' => 2], 'else' => ['const' => 'a']],
            'then alone' => ['then' => ['type' => 'integer']],
            'contentEncoding' => ['type' => 'string', 'contentEncoding' => 'base64'],
            'contentMediaType' => ['contentMediaType' => 'application/json'],
            'contentSchema' => ['contentEncoding' => 'base64', 'contentMediaType' => 'application/json', 'contentSchema' => ['type' => 'object', 'required' => ['a']]],
            'mixed types bounds' => ['minimum' => 1, 'minLength' => 2, 'minItems' => 2, 'minProperties' => 2],
            'unknown keyword' => ['frobnicate' => ['type' => 'string'], 'x-vendor' => 1],
        ];

        return [...$schemas, ...$more];
    }

    /**
     * @return array<string, mixed>|bool
     */
    private static function schemaOf(mixed $schema): array|bool
    {
        if (is_bool($schema)) {
            return $schema;
        }
        $array = self::toArray($schema);

        return is_array($array) ? $array : [];
    }

    private static function toArray(mixed $value): mixed
    {
        if (is_object($value)) {
            $value = get_object_vars($value);
        }
        if (!is_array($value)) {
            return $value;
        }

        return array_map(self::toArray(...), $value);
    }

    private static function needsResolver(mixed $schema): bool
    {
        if (is_object($schema)) {
            $schema = get_object_vars($schema);
        }
        if (!is_array($schema)) {
            return false;
        }
        foreach ($schema as $key => $value) {
            if (in_array($key, self::UNRESOLVED_KEYWORDS, true) || self::needsResolver($value)) {
                return true;
            }
        }

        return false;
    }

    private static function decode(string $json): mixed
    {
        try {
            return json_decode($json, false, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }
    }

    public static function encode(mixed $value): string
    {
        return (string)json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    }
}
