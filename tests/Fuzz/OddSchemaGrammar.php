<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Fuzz;

use OpenapiPhpDtoGenerator\Command\Schema\ReservedMemberNames;
use stdClass;

/**
 * Random OpenAPI ODDITIES — the shapes a real document holds that the keyword grammars never write, because a
 * keyword grammar writes clean JSON Schema: a discriminator on a union with a scalar, a `null` or an inline
 * member; mapping variants (bare names, references, entries missing or naming a schema outside the union);
 * a `$ref` to something that is no schema (`#/info`, a property, a missing component, `''`, a number);
 * keywords on a type they do not apply to; keyword values of the wrong JSON type; the 3.0 and 3.1 spellings
 * mixed in one document (`nullable` beside a type list, `exclusiveMinimum` as a flag and as a number,
 * `example` beside `examples`); compositions nested inside each other with references to aliases; objects nested
 * inline tens deep; boolean and empty schemas. Nothing here has to be satisfiable or even valid: the generator either refuses such a
 * document cleanly or writes classes that load — {@see OddShapeSoakTest}.
 *
 * The schemas may name the components of {@see helperComponents()}.
 */
final class OddSchemaGrammar
{
    public const string REF_PREFIX = '#/components/schemas/';

    private const int MAX_DEPTH = 3;

    /** References to something that is no schema, or no component at all. */
    private const array ODD_REFERENCES = [
        '#/info', '#/paths', '#/components/schemas/Gear/properties/a', '#/components/schemas/Gear/properties/b/items',
        '#/components/schemas/Missing', '#/components/schemas/Gear/', '#/components/schemas/Pet/oneOf/0', '#/components',
        '#', '', '#/components/schemas/Gear%20', '#/components/schemas/Gear/required',
    ];

    /**
     * Keywords a document may legally hold where they mean nothing or little: on a type they do not apply to,
     * annotations, the spelling of the other OpenAPI version.
     */
    private const array ODD_KEYWORDS = [
        ['maxLength', 3], ['minimum', 1], ['pattern', '^a'], ['format', 'int64'], ['format', 'date'], ['format', 'uri-template'],
        ['format', 'unknown-format'], ['required', ['a']], ['properties', ['a' => ['type' => 'integer']]], ['multipleOf', 0.5],
        ['minItems', 2], ['uniqueItems', true], ['additionalProperties', false], ['readOnly', true], ['writeOnly', true],
        ['deprecated', true], ['title', '*/ evil'], ['description', "line\n*/ @param <?php \\"], ['x-tag', ['a' => 1]],
        ['minProperties', 1], ['maxContains', 0], ['contentEncoding', 'base64'], ['example', ['a' => 1]], ['examples', ['a', 1]],
        ['nullable', true], ['exclusiveMinimum', true], ['exclusiveMaximum', 5], ['$id', 'urn:odd'], ['$anchor', 'odd'],
        ['items', ['type' => 'string']], ['enum', [1, 'a', null]], ['const', ['a' => [1, null]]],
    ];

    /** Keyword values of the wrong JSON type, or of no meaning: a document the generator must refuse cleanly. */
    private const array WRONG_KEYWORDS = [
        ['maxLength', '3'], ['maxLength', -1], ['minimum', '1'], ['pattern', 5], ['pattern', '^[a-z'], ['format', 123],
        ['enum', 'a'], ['enum', []], ['required', 'x'], ['required', ['zz']], ['properties', 'nope'], ['type', 'String'],
        ['type', 'int'], ['type', 5], ['type', []], ['type', 'file'], ['multipleOf', 0], ['uniqueItems', 'yes'],
        ['additionalProperties', 'no'], ['deprecated', 'yes'], ['nullable', 'yes'], ['exclusiveMinimum', '1'],
        ['discriminator', 't'], ['items', [['type' => 'string']]], ['examples', ['first' => ['value' => 1]]],
    ];

    private const array SCALAR_TYPES = ['string', 'integer', 'number', 'boolean', 'null'];

    private const array VALUES = [null, true, false, 0, 1, -1, 1.5, '', 'a', 'cat', 'Cat', [], ['a'], ['a' => 1]];

    public function __construct(
        private readonly FuzzRandom $random,
    ) {
    }

    /**
     * The components every odd schema may name: two classes with a tag `t`, a plain class, a union with a
     * scalar member behind a discriminator, and aliases of a string, of a list, of a map and of an alias.
     *
     * @return array<string, mixed>
     */
    public static function helperComponents(): array
    {
        $string = ['type' => 'string'];
        $object = static fn(array $properties, array $more = []): array => ['type' => 'object', 'properties' => $properties] + $more;

        return [
            'Cat' => $object(['t' => $string, 'm' => ['type' => 'boolean']], ['required' => ['t']]),
            'Dog' => $object(['t' => $string, 'b' => ['type' => 'integer']], ['required' => ['t']]),
            'Gear' => $object(['a' => ['type' => 'integer'], 'b' => ['type' => 'array', 'items' => $string]]),
            'Pet' => ['oneOf' => [['$ref' => self::REF_PREFIX . 'Cat'], $string], 'discriminator' => ['propertyName' => 't']],
            'Label' => ['type' => 'string', 'maxLength' => 8],
            'Labels' => ['type' => 'array', 'items' => ['$ref' => self::REF_PREFIX . 'Label']],
            'Sizes' => ['type' => 'object', 'additionalProperties' => ['type' => 'integer']],
            'Tags' => ['$ref' => self::REF_PREFIX . 'Labels'],
        ];
    }

    /**
     * The OpenAPI version a schema is spelled in: the keyword spellings of either may appear in both.
     */
    public function version(): string
    {
        return $this->random->chance(0.35) ? '3.0.3' : '3.1.0';
    }

    /**
     * One odd schema.
     */
    public function schema(int $depth = 0): mixed
    {
        $deep = $depth >= self::MAX_DEPTH;
        $kind = $this->random->int(0, $deep ? 5 : 14);

        return match ($kind) {
            0 => $this->scalar(),
            1 => $this->random->pick([true, false, new stdClass(), ['type' => 'null'], ['nullable' => true]]),
            2 => $this->constOrEnum(),
            3 => $this->reference(),
            4 => $this->withOddKeyword($this->scalar()),
            5 => $this->spellingMix(),
            6, 7 => $this->discriminated(depth: $depth),
            8 => $this->composition(depth: $depth),
            9 => $this->container(depth: $depth),
            10 => $this->object(depth: $depth),
            11 => $this->withOddKeyword($this->schema($depth + 1)),
            12 => ['allOf' => [$this->reference(), $this->schema($depth + 1)]],
            14 => $this->inlineChain(),
            default => ['$ref' => self::REF_PREFIX . $this->random->pick(['Gear', 'Label', 'Labels', 'Sizes', 'Tags', 'Pet']), ...$this->oddKeywords(1)],
        };
    }

    /**
     * Objects nested inline twenty to forty-five deep, each level a class of its own: laravel once folded the whole
     * tail below every class of such a chain, N^4 work, and where the leaf kept a check the rules leave over wrote
     * it out again in every class above, N^3 bytes that did not load in 128 MB (5.4.0). Each level the branch of a
     * `oneOf` / `anyOf` beside a string, in a third of the chains: every class spelled the union's whole tail out
     * again, in every framework mode (5.4.0). The soak's generation budget and its loading of every class are the
     * checks.
     *
     * @return array<string, mixed>
     */
    private function inlineChain(): array
    {
        $union = $this->random->pick([null, null, 'oneOf', 'anyOf']);
        $schema = $this->random->chance(0.5) ? $this->scalar() : $this->withOddKeyword($this->scalar());
        for ($level = $this->random->int(20, 45); $level > 0; $level--) {
            $child = $union === null || !is_array($schema['properties'] ?? null) ? $schema : [$union => [$schema, ['type' => 'string']]];
            $schema = ['type' => 'object', 'properties' => ['p' => $child]] + ($this->random->chance(0.3) ? ['required' => ['p']] : []);
        }

        return $schema;
    }

    /** @return array<string, mixed> */
    private function scalar(): array
    {
        $type = $this->random->pick(self::SCALAR_TYPES);
        $schema = ['type' => $this->random->chance(0.2) ? [$type, $this->random->pick(self::SCALAR_TYPES)] : $type];
        // A keyword of ANOTHER type beside it.
        foreach ($this->random->sample([['minLength', 2], ['maximum', 5], ['pattern', '^a'], ['format', 'date-time'], ['minItems', 1], ['required', ['a']], ['format', 'uuid'], ['multipleOf', 2]], $this->random->int(0, 2)) as [$keyword, $value]) {
            $schema[$keyword] = $value;
        }

        return $schema;
    }

    /** @return array<string, mixed> */
    private function constOrEnum(): array
    {
        if ($this->random->chance(0.4)) {
            return ['const' => $this->random->pick(self::VALUES)];
        }
        $schema = ['enum' => $this->random->sample(self::VALUES, $this->random->int(1, 4))];
        if ($this->random->chance(0.5)) {
            $schema['type'] = $this->random->pick([...self::SCALAR_TYPES, ['string', 'null'], 'object', 'array']);
        }
        if ($this->random->chance(0.3)) {
            $schema['nullable'] = true;
        }

        return $schema;
    }

    /** @return array<string, mixed> */
    private function reference(): array
    {
        if ($this->random->chance(0.85)) {
            return ['$ref' => self::REF_PREFIX . $this->random->pick(['Cat', 'Dog', 'Gear', 'Pet', 'Label', 'Labels', 'Sizes', 'Tags'])];
        }

        if ($this->random->chance(0.75)) {
            return ['$ref' => self::REF_PREFIX . $this->random->pick(['Gear/properties/a', 'Gear/properties/b/items', 'Pet/oneOf/0', 'Labels/items'])];
        }

        return ['$ref' => $this->random->chance(0.1) ? $this->random->pick([123, null, ['a']]) : $this->random->pick(self::ODD_REFERENCES)];
    }

    /**
     * The 3.0 and 3.1 spellings of the same meaning, mixed: either may land in a document of the other version.
     *
     * @return array<string, mixed>
     */
    private function spellingMix(): array
    {
        return $this->random->pick([
            ['type' => 'string', 'nullable' => true],
            ['type' => ['string', 'null'], 'nullable' => false],
            ['type' => ['integer', 'null'], 'nullable' => true, 'enum' => [1, null]],
            ['type' => 'integer', 'minimum' => 1, 'exclusiveMinimum' => true],
            ['type' => 'integer', 'exclusiveMinimum' => 1, 'maximum' => 9, 'exclusiveMaximum' => false],
            ['type' => 'number', 'exclusiveMaximum' => true],
            ['type' => 'string', 'example' => 'a', 'examples' => ['b']],
            ['type' => 'string', 'examples' => ['first' => ['value' => 'a']]],
            ['nullable' => true, 'allOf' => [['$ref' => self::REF_PREFIX . 'Gear']]],
            ['nullable' => true, 'oneOf' => [['$ref' => self::REF_PREFIX . 'Cat'], ['$ref' => self::REF_PREFIX . 'Dog']]],
            ['type' => 'array', 'items' => [['type' => 'string'], ['type' => 'integer']]],
            ['type' => 'array', 'prefixItems' => [['type' => 'string']], 'items' => false, 'nullable' => true],
            ['$ref' => self::REF_PREFIX . 'Gear', 'nullable' => true],
            ['type' => 'object', 'nullable' => true, 'additionalProperties' => ['nullable' => true, 'type' => 'integer']],
        ]);
    }

    /**
     * A union behind a discriminator, its members a mix of classes, inline objects, scalars and `null`, its
     * mapping one of the variants a document writes.
     *
     * @return array<string, mixed>
     */
    private function discriminated(int $depth): array
    {
        $candidates = [
            ['$ref' => self::REF_PREFIX . 'Cat'],
            ['$ref' => self::REF_PREFIX . 'Dog'],
            ['$ref' => self::REF_PREFIX . 'Gear'],
            ['$ref' => self::REF_PREFIX . 'Pet'],
            ['$ref' => self::REF_PREFIX . 'Label'],
            ['type' => 'object', 'required' => ['t'], 'properties' => ['t' => ['type' => 'string'], 'z' => ['type' => 'integer']]],
            ['type' => 'string'],
            ['type' => 'integer'],
            ['type' => 'null'],
            ['type' => 'array', 'items' => ['$ref' => self::REF_PREFIX . 'Cat']],
        ];
        $members = $this->random->sample($candidates, $this->random->int(1, 4));
        if ($depth < self::MAX_DEPTH && $this->random->chance(0.2)) {
            $members[] = $this->schema($depth + 1);
        }
        $schema = [$this->random->pick(['oneOf', 'anyOf']) => $members];
        $discriminator = ['propertyName' => $this->random->pick(['t', 't', 't', 'zzz', 'm'])];
        $mapping = match ($this->random->int(0, 12)) {
            0, 1, 2, 3 => null,
            4, 5 => ['cat' => self::REF_PREFIX . 'Cat', 'dog' => self::REF_PREFIX . 'Dog'],
            6, 7 => ['c' => 'Cat', 'd' => 'Dog'],
            8 => ['cat' => self::REF_PREFIX . 'Cat'],
            9 => ['cat' => self::REF_PREFIX . 'Cat', 'gear' => self::REF_PREFIX . 'Gear'],
            10 => ['1' => self::REF_PREFIX . 'Cat', "it's" => 'Dog'],
            11 => ['nope' => self::REF_PREFIX . 'Nope', '' => self::REF_PREFIX . 'Dog'],
            default => ['cat' => self::REF_PREFIX . 'Cat', 'cat2' => self::REF_PREFIX . 'Cat'],
        };
        if ($mapping !== null) {
            $discriminator['mapping'] = $mapping;
        }
        $schema['discriminator'] = match ($this->random->int(0, 30)) {
            0 => 't',
            1 => new stdClass(),
            default => $discriminator,
        };
        if ($this->random->chance(0.15)) {
            $schema['nullable'] = true;
        }

        return $schema;
    }

    /** @return array<string, mixed> */
    private function composition(int $depth): array
    {
        $keyword = $this->random->pick(['allOf', 'anyOf', 'oneOf', 'not', 'if']);
        if ($keyword === 'not') {
            return ['not' => $this->schema($depth + 1)];
        }
        if ($keyword === 'if') {
            $schema = ['if' => $this->schema($depth + 1)];
            if ($this->random->chance(0.6)) {
                $schema['then'] = $this->schema($depth + 1);
            }
            if ($this->random->chance(0.4)) {
                $schema['else'] = $this->schema($depth + 1);
            }

            return $schema;
        }
        $members = [];
        for ($count = $this->random->int(0, 3); $count > 0; $count--) {
            $members[] = $this->random->chance(0.4) ? $this->reference() : $this->schema($depth + 1);
        }
        $schema = [$keyword => $members];
        // A second composition beside the first, or a type beside it.
        if ($this->random->chance(0.3)) {
            $schema[$this->random->pick(['allOf', 'anyOf', 'oneOf'])] = [$this->schema($depth + 1), $this->reference()];
        }
        if ($this->random->chance(0.3)) {
            $schema['type'] = $this->random->pick(['object', 'string', ['object', 'null']]);
        }

        return $schema;
    }

    /** @return array<string, mixed> */
    private function container(int $depth): array
    {
        return match ($this->random->int(0, 4)) {
            0 => ['type' => 'array', 'items' => $this->schema($depth + 1)],
            1 => ['type' => 'object', 'additionalProperties' => $this->schema($depth + 1)],
            2 => ['type' => 'array', 'prefixItems' => [$this->schema($depth + 1), $this->reference()], 'items' => $this->random->pick([false, true, ['type' => 'integer']])],
            3 => ['type' => 'array', 'items' => $this->schema($depth + 1), 'contains' => $this->reference(), 'uniqueItems' => true],
            default => ['items' => $this->schema($depth + 1)],
        };
    }

    /** @return array<string, mixed> */
    private function object(int $depth): array
    {
        $properties = [];
        // One name a generated class may declare for itself (`constraints`, `openApiListsAreArrays`, …) is in the pool.
        $pool = ['a', 't', '0', 'class', 'b-c', 'é', $this->random->pick(self::reservedMemberNames())];
        foreach ($this->random->sample($pool, $this->random->int(0, 3)) as $name) {
            $properties[$name] = $this->schema($depth + 1);
        }
        $schema = ['type' => $this->random->pick(['object', 'object', ['object', 'null']]), 'properties' => $properties === [] ? new stdClass() : $properties];
        if ($this->random->chance(0.5)) {
            $declared = array_map(strval(...), array_keys($properties));
            $schema['required'] = $this->random->chance(0.1) || $declared === [] ? ['zz'] : $this->random->sample($declared, $this->random->int(1, count($declared)));
        }
        if ($this->random->chance(0.3)) {
            $schema['additionalProperties'] = $this->random->pick([false, true, ['type' => 'integer'], $this->reference()]);
        }
        if ($this->random->chance(0.15)) {
            $schema['unevaluatedProperties'] = false;
        }
        if ($this->random->chance(0.15)) {
            $schema['patternProperties'] = ['^x-' => $this->schema($depth + 1)];
        }

        return $schema;
    }

    /**
     * Every name `ReservedMemberNames` holds for any mode, and the names whose accessor is one of its methods.
     *
     * @return list<string>
     */
    private static function reservedMemberNames(): array
    {
        $names = ReservedMemberNames::MAGIC_METHODS;
        foreach (ReservedMemberNames::METHODS as $mode => $methods) {
            foreach ($methods as $method) {
                $names = [...$names, $method, ...ReservedMemberNames::propertiesWhoseAccessorIs(mode: $mode, method: $method)];
            }
        }
        foreach (ReservedMemberNames::PROPERTIES as $properties) {
            $names = [...$names, ...$properties];
        }

        return array_values(array_unique($names));
    }

    /**
     * The schema with odd keywords beside what it says; a boolean schema is spelled as its object form first.
     */
    private function withOddKeyword(mixed $schema): mixed
    {
        if (!is_array($schema)) {
            $schema = $schema === false ? ['not' => new stdClass()] : [];
        }

        return [...$schema, ...$this->oddKeywords($this->random->int(1, 2))];
    }

    /** @return array<string, mixed> */
    private function oddKeywords(int $count): array
    {
        $keywords = [];
        foreach ($this->random->sample($this->random->chance(0.3) ? self::WRONG_KEYWORDS : self::ODD_KEYWORDS, $count) as [$keyword, $value]) {
            $keywords[$keyword] = $value;
        }

        return $keywords;
    }
}
