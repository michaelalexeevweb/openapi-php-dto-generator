<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Command\Schema;

use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Command\Generation\DocumentLoader;
use OpenapiPhpDtoGenerator\Command\Generation\GenerationConfig;
use OpenapiPhpDtoGenerator\Command\Generation\GenerationRun;
use OpenapiPhpDtoGenerator\Schema\SchemaClassifier;
use RuntimeException;

/**
 * What a schema node is, answered from the node and the schemas the run has registered, without
 * registering anything: a free-form or pattern-only map, a bare or class-level union and whether it
 * renders as one, a scalar or array definition, the component a local `$ref` names, the file a class
 * was declared in. Also the checks a schema passes when it is registered (declared types, Laravel
 * property names, PCRE-only escapes, required properties with a default).
 *
 * Made per run with the run's config, state and documents (`DtoGenerator::beginRun()`).
 *
 * @internal
 */
final class SchemaShapes
{
    /**
     * Keywords that bound a number or a string and nothing else — see `isValueBoundReference()`.
     *
     * @var list<string>
     */
    private const array SCALAR_BOUND_KEYWORDS = [
        'minimum', 'maximum', 'exclusiveMinimum', 'exclusiveMaximum', 'multipleOf',
        'minLength', 'maxLength', 'pattern', 'format',
    ];

    /** Keywords beside a `$ref` to a map that keep it a map: they count or name its keys, never shape a value. */
    private const array MAP_KEY_COUNT_KEYWORDS = ['minProperties', 'maxProperties', 'propertyNames', 'required', 'dependentRequired'];

    /** The seven type names JSON Schema and OpenAPI define between them. `null` is 3.1's. */
    private const array KNOWN_SCHEMA_TYPES = [
        'string',
        'number',
        'integer',
        'boolean',
        'array',
        'object',
        'null',
    ];

    /** Keys whose value is a single subschema. */
    private const array SUBSCHEMA_KEYS = [
        'items',
        'contains',
        'not',
        'propertyNames',
        'if',
        'then',
        'else',
        'contentSchema',
        'additionalProperties',
        'unevaluatedItems',
        'unevaluatedProperties',
    ];

    /** Keys whose value is a MAP of subschemas. */
    private const array SUBSCHEMA_MAP_KEYS = [
        'properties',
        'patternProperties',
        'dependentSchemas',
        '$defs',
    ];

    /** Keys whose value is a LIST of subschemas. */
    private const array SUBSCHEMA_LIST_KEYS = [
        'allOf',
        'anyOf',
        'oneOf',
        'prefixItems',
    ];

    /**
     * What makes an `allOf` member beside a union a schema in its own right rather than keywords that
     * hold at the union's level — see `allOfWrappedUnionWithSiblings()`.
     */
    private const array ALLOF_UNION_MEMBER_SCHEMA_KEYWORDS = [
        '$ref', 'properties', 'allOf', 'oneOf', 'anyOf', 'discriminator', 'unevaluatedProperties', 'unevaluatedItems',
    ];

    /**
     * Keywords a `oneOf` / `anyOf` arm may hold and still say nothing about WHAT the value is — only
     * which of the keys declared beside the union it must carry.
     */
    private const array CLASS_LEVEL_UNION_ARM_KEYWORDS = [
        'required', 'dependentRequired', 'minProperties', 'maxProperties', 'description', 'title',
    ];

    /**
     * Keywords that make a union branch name a type, a class or a shape — see `isTypeLessUnionBranch()`.
     *
     * @var list<string>
     */
    private const array TYPE_NAMING_BRANCH_KEYWORDS = [
        'type', '$ref', 'allOf', 'oneOf', 'anyOf', 'not', 'if', 'enum', 'const', 'properties', 'patternProperties',
        'additionalProperties', 'unevaluatedProperties', 'dependentSchemas', 'discriminator', 'items', 'prefixItems',
    ];

    /**
     * Keywords beside a `oneOf` / `anyOf` that bound the value as a whole and give it no shape of its
     * own: a union of values with one of them is still a value alias, inlined where it is referenced
     * with the keyword beside it — see `isScalarUnionSchema()`, `isMixedValueUnionSchema()`.
     *
     * @var list<string>
     */
    private const array VALUE_UNION_SIBLING_KEYWORDS = [
        'minimum', 'maximum', 'exclusiveMinimum', 'exclusiveMaximum', 'multipleOf',
        'minLength', 'maxLength', 'pattern', 'format',
        'minItems', 'maxItems', 'uniqueItems',
        'minProperties', 'maxProperties', 'required', 'dependentRequired', 'propertyNames',
    ];

    /**
     * Keywords that give an object schema a shape even when it declares no `properties` — their
     * presence means the schema is not free-form. See `isFreeFormObjectSchema()`.
     *
     * @var array<int, string>
     */
    public const array OBJECT_SHAPING_KEYWORDS = [
        '$ref',
        'allOf',
        'anyOf',
        'oneOf',
        'not',
        'if',
        'then',
        'else',
        'discriminator',
        'patternProperties',
        'propertyNames',
        'dependentSchemas',
        'dependentRequired',
        'unevaluatedProperties',
        'required',
    ];

    /**
     * The subset of `OBJECT_SHAPING_KEYWORDS` that constrains WHICH KEYS a payload may or must carry
     * without declaring a schema for any of them. On an object with no `properties` these do not shape
     * anything a DTO could hold, and materializing one produced a class with no properties that
     * silently swallowed the whole payload — measured at four keywords, in every mode:
     *
     *   - `required: [a]` — `a` must be there, its value is unconstrained;
     *   - `dependentRequired` — the same, conditionally;
     *   - `propertyNames` — constrains key names, values unconstrained;
     *   - `unevaluatedProperties: false` — with no `properties` to evaluate, forbids every key. The
     *     empty class was almost right and yet wrong in the way that matters: it ACCEPTED the keys and
     *     dropped them, instead of reporting them.
     *
     * So such a schema stays a map, and the keyword is enforced over the map by the validator (runtime)
     * or the emitted interpreter (symfony, laravel) — which is where every other key-level keyword,
     * `additionalProperties` and `patternProperties` included, is already enforced.
     *
     * They stay in `OBJECT_SHAPING_KEYWORDS` because `isScalarAliasSchema()` reads that list for a
     * different question: whether a `type: string` schema is a plain alias. A `required` beside a scalar
     * type is not, whatever it means.
     *
     * @var array<int, string>
     */
    public const array PROPERTY_KEY_CONSTRAINT_KEYWORDS = [
        'required',
        'dependentRequired',
        'propertyNames',
        'unevaluatedProperties',
    ];

    /**
     * Escapes PCRE defines and ECMA-262 does not. A schema `pattern` is ECMA-262 — under its `u` flag
     * `\h` is a syntax error, without it a plain `h` — while PHP reads `\h` as horizontal whitespace.
     * The PCRE meaning is almost certainly what the author meant, so it is kept; the warning says the
     * pattern would be refused or read differently by a JavaScript validator.
     */
    private const string PCRE_ONLY_ESCAPES = 'hHVRNKAzZGXCQEeago';

    public function __construct(
        private readonly GenerationConfig $config,
        private readonly GenerationRun $run,
        private readonly DocumentLoader $documents,
        private readonly SchemaClassifier $schemaClassifier,
    ) {
    }

    /**
     * A `$ref` whose siblings annotate it or bound the value it names — `enum`, `const`, a bound of a
     * number or a string — and give it no shape of its own: whatever the target is, the branch is.
     *
     * @param array<mixed> $branch
     */
    public function isValueBoundReference(array $branch): bool
    {
        foreach (array_keys($branch) as $keyword) {
            if (
                $keyword === '$ref'
                || $keyword === 'enum'
                || $keyword === 'const'
                || in_array($keyword, self::SCALAR_BOUND_KEYWORDS, true)
                || in_array($keyword, SchemaBranches::ALIAS_ANNOTATION_KEYWORDS, true)
                || in_array($keyword, SchemaBranches::NON_ASSERTING_KEYWORDS, true)
                || str_starts_with((string)$keyword, 'x-')
            ) {
                continue;
            }

            return false;
        }

        return true;
    }

    /**
     * Inside a container, a reference to a component that admits null admits null as the item or value,
     * and `anyOf` / `oneOf` of a `$ref` and `{type: null}` is the nullable reference — the same schema as
     * `{$ref: X, nullable: true}`. In a 3.1 document the normalizer has written that pair so already
     * (`SchemaNormalizer::RULE_NULL_PAIRED_REFERENCE`); 3.0 defines no `{type: null}`, and a 3.0 document
     * that writes one keeps the reading it had.
     *
     * @param array<string, mixed> $schema
     * @return array<string, mixed>
     */
    public function canonicalNullableRefContainers(array $schema): array
    {
        foreach (['items', 'additionalProperties'] as $key) {
            $value = $schema[$key] ?? null;
            if (!is_array($value)) {
                continue;
            }
            // Beside properties of its own the object is a class, not a map: its `additionalProperties`
            // are the class's extra keys, and the class stored under its own name keeps them as written.
            // Rewritten here only, the owner's copy of the inline object no longer equalled the stored
            // one — a name collision that stopped generation in every mode.
            if ($key === 'additionalProperties' && !$this->isMapLikeObjectSchema($schema)) {
                $schema[$key] = $this->canonicalNullableRefContainers($value);
                continue;
            }
            $nullPair = $this->schemaClassifier->nullPairedReference($value);
            if ($nullPair !== null) {
                $rest = [];
                foreach ($value as $keyword => $member) {
                    if ($keyword !== $nullPair['keyword']) {
                        $rest[$keyword] = $member;
                    }
                }
                // `nullable` beside the reference scopes everything beside it: an asserting keyword there
                // (`{anyOf: [{$ref: Count}, {type: null}], type: integer}`, whose `type` refuses null) would be
                // read as "or null" too. Such an item stays as written.
                if (self::onlyAnnotates($rest)) {
                    $value = ['$ref' => $nullPair['ref'], 'nullable' => true] + $rest;
                }
            }
            // A bare `$ref` item or value to a component that admits null — `nullable: true` on it,
            // `null` in its 3.1 `type`, a null branch, or any of those at the end of an alias chain —
            // admits null as the item, the way the same reference as a whole property already did.
            // Left on the target, the list was typed `array<Crate>` and every null item refused.
            $valueRef = $value['$ref'] ?? null;
            if (is_string($valueRef) && !array_key_exists('nullable', $value) && $this->schemaClassifier->referenceAdmitsNull($valueRef)) {
                $value['nullable'] = true;
            }
            $schema[$key] = $this->canonicalNullableRefContainers($value);
        }

        return $schema;
    }

    /**
     * Whether every keyword only annotates — nothing in it refuses a value.
     *
     * @param array<array-key, mixed> $keywords
     */
    private static function onlyAnnotates(array $keywords): bool
    {
        foreach (array_keys($keywords) as $keyword) {
            if (
                !in_array($keyword, SchemaBranches::ALIAS_ANNOTATION_KEYWORDS, true)
                && !in_array($keyword, SchemaBranches::NON_ASSERTING_KEYWORDS, true)
                && !str_starts_with((string)$keyword, 'x-')
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * `{$ref: Weights, maxProperties: 1}` where `Weights` is a map (`additionalProperties: {type: number}`):
     * the keywords beside the reference only count or name keys the map already admits, so the property
     * stays the map — `inlineFreeFormObjectRef()` lays them over it. Made an `allOf` class, the property
     * became an empty DTO: the map's values went unchecked, `null` and too many keys passed in Symfony,
     * and nested one level down the class was never written at all.
     *
     * Only keywords the map does not carry itself: one of its own beside the reference must hold
     * TOGETHER with it, which overlaying would not do.
     *
     * @param array<string, mixed> $schema
     * @param array<string, mixed> $target
     */
    public function mapReferenceNarrowedByKeyCount(array $schema, array $target): bool
    {
        if (!$this->isFreeFormObjectSchema($target)) {
            return false;
        }
        foreach (array_keys($schema) as $keyword) {
            if ($keyword === '$ref' || in_array($keyword, SchemaBranches::ALIAS_ANNOTATION_KEYWORDS, true) || in_array($keyword, SchemaBranches::NON_ASSERTING_KEYWORDS, true)) {
                continue;
            }
            if (!in_array($keyword, self::MAP_KEY_COUNT_KEYWORDS, true) || array_key_exists($keyword, $target)) {
                return false;
            }
        }

        return true;
    }

    /**
     * A component that only names a schema of another document BY THAT SCHEMA'S OWN NAME — `Circle:
     * {$ref: other.yaml#/components/schemas/Circle}` — re-exports it: the class of that name is the
     * other document's, so the component registers nothing of its own. Under ANOTHER name (`LocalCircle:
     * {$ref: …Circle}`) it is an alias, registered as one, and every reference to it names its target
     * (normalizer rule 5): skipped as well, the local name named no class at all and every reference to it
     * stopped generation as unresolvable.
     *
     * @param array<string, mixed> $schemaDefinition
     */
    public function namesExternalSchemaOfItsOwnName(array $schemaDefinition, string $schemaName): bool
    {
        if (!$this->isPureExternalSchemaAlias($schemaDefinition)) {
            return false;
        }
        $pointer = explode('#', (string)$schemaDefinition['$ref'], 2)[1] ?? '';
        $targetName = SchemaNames::externalPointerSchemaName('#' . $pointer);

        return $targetName === null || SchemaNames::schemaClassName($targetName) === SchemaNames::schemaClassName($schemaName);
    }

    /**
     * @param array<string, mixed> $schemaDefinition
     */
    public function isPureExternalSchemaAlias(array $schemaDefinition): bool
    {
        if (count($schemaDefinition) !== 1) {
            return false;
        }

        $ref = $schemaDefinition['$ref'] ?? null;

        return is_string($ref)
            && $ref !== ''
            && !str_starts_with($ref, '#/components/schemas/');
    }

    /**
     * Every `type` a schema declares has to be one JSON Schema defines. A typo is not a subtle one.
     *
     * `type: strng` cost the property its checking, twice over and silently: the emitted property
     * became `mixed` instead of `string`, and the validator — which matches a value against a type it
     * recognises — accepted every value there is. Neighbouring keywords stayed, so `minLength` still
     * fired when the value happened to be a string and never otherwise. A document with one letter
     * missing validated nothing and said nothing.
     *
     * The walk visits SCHEMA POSITIONS only, never values. That distinction is the whole reason it is
     * written out by key rather than recursing over everything: `example: {type: banana}` is DATA — a
     * sample payload with a field called `type` — and a walker that could not tell the difference
     * would refuse valid documents.
     *
     * 3.1 allows a list (`type: [string, 'null']`), so each member is checked. `null` is accepted
     * whatever the document's version claims: refusing it in a 3.0 document would reject something no
     * parser or reader would misunderstand, and this is a check for typos, not for version policing.
     *
     * @param array<mixed> $schema
     */
    public function assertDeclaredTypesAreKnown(array $schema, string $ownerClassName): void
    {
        $type = $schema['type'] ?? null;
        if ($type !== null) {
            foreach (is_array($type) ? $type : [$type] as $member) {
                if (is_string($member) && in_array($member, self::KNOWN_SCHEMA_TYPES, true)) {
                    continue;
                }

                throw new RuntimeException(sprintf(
                    'Schema "%s" declares type %s, which is not a JSON Schema type. Allowed: %s. '
                    . 'An unrecognised type is dropped, leaving the value unchecked.',
                    $ownerClassName,
                    is_string($member) ? '"' . $member . '"' : get_debug_type($member),
                    implode(', ', self::KNOWN_SCHEMA_TYPES),
                ));
            }
        }

        foreach (self::SUBSCHEMA_KEYS as $key) {
            $child = $schema[$key] ?? null;
            if (is_array($child)) {
                $this->assertDeclaredTypesAreKnown($child, $ownerClassName);
            }
        }

        foreach ([...self::SUBSCHEMA_MAP_KEYS, ...self::SUBSCHEMA_LIST_KEYS] as $key) {
            $group = $schema[$key] ?? null;
            if (!is_array($group)) {
                continue;
            }

            foreach ($group as $child) {
                if (is_array($child)) {
                    $this->assertDeclaredTypesAreKnown($child, $ownerClassName);
                }
            }
        }
    }

    /**
     * `{allOf: [{oneOf: […]}], <siblings>}` — one union wrapped, anything beside it — as `{oneOf: […],
     * <siblings>}`: an `allOf` of one member says what that member says, and the siblings keep asserting
     * beside it. A `nullable: true` or `minProperties` beside the wrapper once kept it wrapped, and yii3,
     * which spells out object branches only on a top-level union, held the union's object branch as a raw
     * array nothing checked.
     *
     * The same for an `allOf` of the union and members that only constrain or annotate —
     * `{allOf: [{anyOf: […]}, {maxProperties: 3}]}` is `{anyOf: […], maxProperties: 3}`, the keywords of
     * every member holding at one level. With the extra member the `allOf` was merged into a class of no
     * properties instead, in every mode: a scalar branch was refused as no object, an object broke the
     * union and the member unseen, and what passed was written back as `{}`. A `true` member constrains
     * nothing and is dropped.
     *
     * Null when no member or more than one is a union, the union carries a `$ref` (a 3.0 `$ref` takes its
     * siblings differently), another member is a schema in its own right (`$ref`, `properties`, a
     * composition, `false`) or reads what its own branch evaluated (`unevaluated*`), or two of them share
     * a keyword, whose two values would both have to hold.
     *
     * @param array<mixed> $schema
     * @return array<mixed>|null
     */
    public function allOfWrappedUnionWithSiblings(array $schema): ?array
    {
        $allOf = $schema['allOf'] ?? null;
        if (!is_array($allOf) || $allOf === []) {
            return null;
        }
        $union = null;
        $constraintMembers = [];
        foreach ($allOf as $member) {
            if ($member === true) {
                continue;
            }
            if (!is_array($member)) {
                return null;
            }
            if (is_array($member['oneOf'] ?? null) || is_array($member['anyOf'] ?? null)) {
                if ($union !== null || array_key_exists('$ref', $member)) {
                    return null;
                }
                $union = $member;

                continue;
            }
            foreach (self::ALLOF_UNION_MEMBER_SCHEMA_KEYWORDS as $keyword) {
                if (array_key_exists($keyword, $member)) {
                    return null;
                }
            }
            $constraintMembers[] = $member;
        }
        if ($union === null) {
            return null;
        }
        if ($constraintMembers !== [] && (array_key_exists('unevaluatedProperties', $union) || array_key_exists('unevaluatedItems', $union))) {
            return null;
        }
        $besideAllOf = [];
        foreach ($schema as $keyword => $value) {
            if ($keyword !== 'allOf') {
                $besideAllOf[$keyword] = $value;
            }
        }
        $merged = $union;
        foreach ([...$constraintMembers, $besideAllOf] as $part) {
            foreach ($part as $keyword => $value) {
                if (array_key_exists($keyword, $merged)) {
                    return null;
                }
                $merged[$keyword] = $value;
            }
        }

        return $merged;
    }

    /** @param array<string, mixed> $schema */
    public function assertLaravelPropertyNamesAreUnambiguous(array $schema): void
    {
        // Every place a property is NAMED, not only where it is declared: `required` and both sides
        // of `dependentRequired` become Laravel paths too, and `a.b` there read as a nested key.
        $names = is_array($schema['properties'] ?? null) ? array_keys($schema['properties']) : [];
        foreach (is_array($schema['required'] ?? null) ? $schema['required'] : [] as $name) {
            $names[] = $name;
        }
        foreach (is_array($schema['dependentRequired'] ?? null) ? $schema['dependentRequired'] : [] as $trigger => $dependents) {
            $names[] = $trigger;
            foreach (is_array($dependents) ? $dependents : [] as $name) {
                $names[] = $name;
            }
        }
        // Laravel mode writes a dot as `\.` in a rule key, which Laravel reads as a literal dot. An
        // asterisk has no such escape. laravel-data reads a mapped name as a nested path wherever it reads one,
        // with no escape either: `ValidationPath::property()` splits it on the dots, so the rules it infers
        // for `#[MapName('a.b')]` judge `{"a": {"b": …}}` (and clash with a nested `a`'s own `a.b` rules), and
        // `ValidatePropertiesDataPipe::removeUnmappedPropertyNames()` drops the value read off the literal key
        // when no such nested path exists. The `\.` the rules are written with does not reach either.
        $unsafe = $this->config->mode === GenerateDtoCommand::ATTRIBUTE_MODE_LARAVEL ? '*' : '.*';
        foreach ($names as $name) {
            if (is_scalar($name) && strpbrk((string)$name, $unsafe) !== false) {
                throw new RuntimeException(
                    message: 'Laravel validation cannot safely represent property name "' . $name . '". '
                    . ($unsafe === '*'
                        ? 'Rename properties containing asterisks, or use another generation mode.'
                        : 'laravel-data reads a dot in a property name as a nested path, with no escape (laravel mode writes it as `\.`). '
                        . 'Rename properties containing dots or asterisks, or use another generation mode.'),
                );
            }
        }
        foreach (self::SUBSCHEMA_MAP_KEYS as $key) {
            if (is_array($schema[$key] ?? null)) {
                foreach ($schema[$key] as $child) {
                    if (is_array($child)) {
                        $this->assertLaravelPropertyNamesAreUnambiguous($child);
                    }
                }
            }
        }
        foreach (self::SUBSCHEMA_LIST_KEYS as $key) {
            if (is_array($schema[$key] ?? null)) {
                foreach ($schema[$key] as $child) {
                    if (is_array($child)) {
                        $this->assertLaravelPropertyNamesAreUnambiguous($child);
                    }
                }
            }
        }
        foreach (['items', 'additionalProperties', 'not', 'if', 'then', 'else', 'contains'] as $key) {
            if (is_array($schema[$key] ?? null)) {
                $this->assertLaravelPropertyNamesAreUnambiguous($schema[$key]);
            }
        }
    }

    /**
     * Walk a JSON pointer (#/components/schemas/Name/properties/x/...) inside an external document
     * and return the addressed node, or null when it cannot be resolved.
     */
    public function resolveExternalPointerNode(string $filePath, string $pointer): mixed
    {
        $prefix = '#/components/schemas/';
        if (!str_starts_with($pointer, $prefix)) {
            return null;
        }

        $segments = explode('/', substr($pointer, strlen($prefix)));
        $schemaName = array_shift($segments);
        if ($schemaName === '') {
            return null;
        }

        $node = $this->documents->externalSchemasOf($filePath)[$schemaName] ?? null;
        foreach ($segments as $segment) {
            if (!is_array($node) || !array_key_exists($segment, $node)) {
                return null;
            }
            $node = $node[$segment];
        }

        return $node;
    }

    /**
     * @param array<string, mixed> $schema
     */
    private function isScalarSchemaDefinition(array $schema): bool
    {
        if (array_key_exists('$ref', $schema)) {
            return false;
        }

        return in_array($schema['type'] ?? null, ['string', 'integer', 'number', 'boolean'], true)
            && !array_key_exists('properties', $schema)
            && !array_key_exists('items', $schema);
    }

    /**
     * Inline (B): when a $ref points deeper than a top-level external schema and the target is a
     * scalar, return that scalar sub-schema so the caller can treat it as if it were declared inline.
     * Avoids dragging the whole external document in just to reuse a primitive property type.
     *
     * @return array<string, mixed>|null
     */
    public function tryInlineExternalScalarRef(string $ref, ?string $currentSourceFile): ?array
    {
        if (str_starts_with($ref, '#/components/schemas/')) {
            return null;
        }

        $resolved = $this->documents->resolveExternalSchemaPointer(ref: $ref, currentSourceFile: $currentSourceFile);
        if ($resolved === null) {
            return null;
        }

        [$externalFile, $pointer] = $resolved;
        if (SchemaNames::externalPointerSchemaName($pointer) !== null) {
            return null;
        }

        $node = $this->resolveExternalPointerNode($externalFile, $pointer);

        return is_array($node) && $this->isScalarSchemaDefinition($node) ? $node : null;
    }

    /**
     * The mapping a `discriminator` implies when the document does not spell one out.
     *
     * OAS: the implicit value for each member is the schema name the `$ref` points at, so
     * `oneOf: [$ref Cat, $ref Dog]` with `propertyName: kind` means `kind: "Cat"` selects `Cat`. Only
     * `$ref` members can take part — an inline branch has no name to be selected by, and a document
     * mixing the two needs an explicit `mapping` for the inline half.
     *
     * The `allOf` references count only where there is no `oneOf` / `anyOf`: beside a union they are what
     * every variant also is, not variants. `allOf: [$ref Cat, {anyOf: [$ref Gear], discriminator: …, format:
     * …}]` is held as that union beside `allOf: [$ref Cat, …]`, and `Cat` among the members made the class
     * extend `Cat` while `Cat` extended it — a cycle every mode wrote and none could load.
     *
     * @param array<mixed> $schemaDefinition
     * @return array<string, string>
     */
    public function implicitDiscriminatorMapping(array $schemaDefinition): array
    {
        $mapping = [];

        foreach ($this->hasUnionMembers($schemaDefinition) ? ['oneOf', 'anyOf'] : ['allOf'] as $unionKey) {
            $members = $schemaDefinition[$unionKey] ?? null;
            if (!is_array($members)) {
                continue;
            }

            foreach ($members as $member) {
                if (!is_array($member) || !is_string($member['$ref'] ?? null)) {
                    continue;
                }

                $ref = $member['$ref'];
                $name = substr($ref, (int)strrpos($ref, '/') + 1);
                if ($name !== '') {
                    $mapping[$name] = $ref;
                }
            }
        }

        return $mapping;
    }

    /**
     * The schema with the implicit mapping of its discriminator written out — each `oneOf` / `anyOf` member
     * named by the schema its `$ref` names ({@see implicitDiscriminatorMapping()}) — where it has a tag, union
     * members and no `mapping`; as it was otherwise. For a step that spells the members out: afterwards
     * they hold no `$ref` to be named by.
     *
     * @param array<string, mixed> $schema
     * @return array<string, mixed>
     */
    public function withImplicitDiscriminatorMapping(array $schema): array
    {
        $discriminator = $schema['discriminator'] ?? null;
        if (
            !is_array($discriminator)
            || !is_string($discriminator['propertyName'] ?? null)
            || array_key_exists('mapping', $discriminator)
            || !$this->hasUnionMembers($schema)
        ) {
            return $schema;
        }
        $mapping = $this->implicitDiscriminatorMapping($schema);

        return $mapping === [] ? $schema : [...$schema, 'discriminator' => [...$discriminator, 'mapping' => $mapping]];
    }

    /**
     * @param array<mixed> $schemaDefinition
     */
    public function hasUnionMembers(array $schemaDefinition): bool
    {
        return is_array($schemaDefinition['oneOf'] ?? null) || is_array($schemaDefinition['anyOf'] ?? null);
    }

    /**
     * Whether a registered schema becomes a union INTERFACE rather than a class — the one answer
     * analyzeSchema() gives, asked before it runs.
     *
     * An `allOf` beside the `oneOf`/`anyOf` makes the schema a CLASS: analyzeSchema() merges the allOf
     * branches into properties and never reaches the union arms. Linking the union members anyway made
     * each of them `implements` that class — `X cannot implement Y - it is not an interface`, a fatal on
     * load that no `catch` sees — and laravel mode, asking the same question its own way, wrote a
     * "union with no discriminator" throw for a class that hydrates itself. The union stays what it is
     * for a class: a validation constraint (see extractValidationConstraints()).
     *
     * @param array<mixed> $schemaDefinition
     */
    public function rendersAsUnion(array $schemaDefinition): bool
    {
        if (array_key_exists('allOf', $schemaDefinition) && is_array($schemaDefinition['allOf'])) {
            return false;
        }
        if ($this->hasClassLevelUnionArmsOnly($schemaDefinition)) {
            return false;
        }

        return (array_key_exists('oneOf', $schemaDefinition) && is_array($schemaDefinition['oneOf']))
            || (array_key_exists('anyOf', $schemaDefinition) && is_array($schemaDefinition['anyOf']));
    }

    /**
     * The union keyword whose members a union schema's interface names: `oneOf` where there is one, the
     * `anyOf` beside an empty `oneOf` (it gives the interface no member). Null for a schema with neither.
     * What implements the interface is read from the same keyword (`InheritanceModel::detectUnionInterfaces()`).
     *
     * @param array<mixed> $schemaDefinition
     * @return 'oneOf'|'anyOf'|null
     */
    public static function interfaceUnionKeyword(array $schemaDefinition): ?string
    {
        if (
            is_array($schemaDefinition['oneOf'] ?? null)
            && ($schemaDefinition['oneOf'] !== [] || !is_array($schemaDefinition['anyOf'] ?? null))
        ) {
            return 'oneOf';
        }

        return is_array($schemaDefinition['anyOf'] ?? null) ? 'anyOf' : null;
    }

    /**
     * An object with `properties` of its own whose `oneOf` / `anyOf` arms only say which of them are
     * required — `{properties: {red, blue}, anyOf: [{required: [red]}, {required: [blue]}]}`. The arms
     * name no type and no class, so the schema is the CLASS of its properties, and the union is a check
     * on that object as a whole. Read as a union instead, the class had no properties at all in runtime
     * mode — every key dropped, `{}` accepted — and Symfony kept the properties but lost the arms.
     *
     * @param array<mixed> $schemaDefinition
     */
    public function hasClassLevelUnionArmsOnly(array $schemaDefinition): bool
    {
        if (!is_array($schemaDefinition['properties'] ?? null) || $schemaDefinition['properties'] === []) {
            return false;
        }
        $arms = 0;
        foreach (['oneOf', 'anyOf'] as $keyword) {
            $branches = $schemaDefinition[$keyword] ?? null;
            if ($branches === null) {
                continue;
            }
            if (!is_array($branches) || $branches === []) {
                return false;
            }
            foreach ($branches as $branch) {
                if (!is_array($branch) || !$this->isClassLevelUnionArm($branch)) {
                    return false;
                }
                $arms++;
            }
        }

        return $arms > 0;
    }

    /**
     * One arm `hasClassLevelUnionArmsOnly()` accepts: no `type`, no `$ref` — only requirements, or
     * `properties` that narrow a key without shaping a class of their own
     * (`{properties: {size: {maximum: 3}}}`). Such an arm is an assertion on the object the schema
     * already is; read as a union member, it became a class of its own, the owner a union interface
     * without its properties, and a requirement-only sibling arm was dropped from the union.
     * An arm with `type: object` stays a union member — that is a class, not a fragment.
     *
     * @param array<mixed> $branch
     */
    private function isClassLevelUnionArm(array $branch): bool
    {
        if ($branch === []) {
            return false;
        }
        foreach ($branch as $keyword => $value) {
            if (in_array($keyword, self::CLASS_LEVEL_UNION_ARM_KEYWORDS, true)) {
                continue;
            }
            if ($keyword !== 'properties' || !is_array($value) || $value === []) {
                return false;
            }
            foreach ($value as $fragment) {
                if (!is_array($fragment) || !$this->isPropertyConstraintFragment($fragment)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * A property subschema inside a class-level arm that only constrains the value — a scalar `type`,
     * bounds, `enum`, `const`, `pattern` — and names no class: no `$ref`, no object or array shape, no
     * nested composition.
     *
     * @param array<mixed> $fragment
     */
    private function isPropertyConstraintFragment(array $fragment): bool
    {
        foreach (['$ref', 'properties', 'items', 'allOf', 'anyOf', 'oneOf', 'additionalProperties', 'patternProperties'] as $shaping) {
            if (array_key_exists($shaping, $fragment)) {
                return false;
            }
        }
        $types = $fragment['type'] ?? [];

        return !in_array('object', (array)$types, true) && !in_array('array', (array)$types, true);
    }

    /**
     * @param array<string, mixed> $variant
     */
    public function isInlineObjectVariant(array $variant): bool
    {
        if (($variant['type'] ?? null) === 'object') {
            return true;
        }

        // OpenAPI often omits type when object-like structure is obvious.
        return array_key_exists('properties', $variant) && is_array($variant['properties']);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function localSchemaDefinitionForRef(string $ref): ?array
    {
        $prefix = '#/components/schemas/';
        if (!str_starts_with($ref, $prefix)) {
            return null;
        }

        $schemaName = substr($ref, strlen($prefix));
        if ($schemaName === '') {
            return null;
        }

        $definition = $this->run->dtoSchemas()[SchemaNames::schemaClassName($schemaName)] ?? null;

        return is_array($definition) ? $definition : null;
    }

    /**
     * Runs `$extraction` with references resolved against the document that declares `$className`.
     *
     * A renderer reads OTHER classes' constraints while one class is being rendered — Symfony's
     * callback reachability walks every schema, the object-level and interpreter readers take any
     * class name. Those ran in the context of the class being rendered, so a relative `$ref` written
     * in a schema of `b/schema.yml` was looked up next to whichever document that happened to be:
     * `Referenced OpenAPI file not found: rows.yml#/components/schemas/Cell`.
     *
     * @template T
     * @param callable(): T $extraction
     * @return T
     */
    public function withConstraintSourceOf(string $className, callable $extraction): mixed
    {
        $sourceFileBefore = $this->run->extraction->constraintSourceFile;
        $this->run->extraction->constraintSourceFile = $this->getSchemaSourceFile($className) ?? $sourceFileBefore;
        try {
            return $extraction();
        } finally {
            $this->run->extraction->constraintSourceFile = $sourceFileBefore;
        }
    }

    /**
     * @param array<string, mixed> $propertySchema
     */
    public function isMapLikeObjectSchema(array $propertySchema): bool
    {
        $properties = $propertySchema['properties'] ?? null;
        if (is_array($properties) && $properties !== []) {
            return false;
        }

        if (array_key_exists('additionalProperties', $propertySchema)) {
            return ($propertySchema['additionalProperties'] ?? null) !== false;
        }

        return $this->isFreeFormObjectSchema($propertySchema);
    }

    /**
     * An inline union branch that says nothing about the value's type: no `type`, no reference, no
     * composition, no keyword that declares a schema for a key — only keys it requires or counts, or
     * bounds of another type. The same branch written on the property types it `mixed`.
     *
     * @param array<string, mixed> $branch
     */
    public function isTypeLessUnionBranch(array $branch): bool
    {
        foreach (self::TYPE_NAMING_BRANCH_KEYWORDS as $keyword) {
            if (array_key_exists($keyword, $branch)) {
                return false;
            }
        }

        return true;
    }

    /**
     * An inline union branch that is an object held as the decoded array — a free-form object, one
     * that only requires or counts its keys, a map — rather than a class of its own.
     *
     * @param array<string, mixed> $branch
     */
    public function isDecodedObjectBranch(array $branch): bool
    {
        return !array_key_exists('$ref', $branch)
            && $this->isInlineObjectVariant($branch)
            && ($this->isMapLikeObjectSchema($branch) || $this->isPatternPropertiesOnlyObjectSchema($branch));
    }

    /**
     * Whether a `$ref` branch of this union, followed through the bare unions it names, leads back to
     * this same schema.
     *
     * @param array<string, mixed> $schema
     */
    public function unionReachesItself(array $schema): bool
    {
        $pending = [$schema];
        $seen = [];
        while ($pending !== []) {
            $current = array_shift($pending);
            foreach ($this->bareUnionBranches($current) ?? [] as $branch) {
                $ref = is_array($branch) ? ($branch['$ref'] ?? null) : null;
                if (!is_string($ref) || !str_starts_with($ref, '#/components/schemas/')) {
                    continue;
                }
                $className = SchemaNames::schemaClassName(SchemaNames::componentNameInPointer($ref));
                $target = $this->run->dtoSchemas()[$className] ?? null;
                if (!is_array($target) || in_array($className, $seen, true)) {
                    continue;
                }
                if ($target === $schema) {
                    return true;
                }
                $seen[] = $className;
                $pending[] = $target;
            }
        }

        return false;
    }

    /**
     * The branches of a schema that is ONE union keyword and annotations, otherwise null.
     *
     * With `$valueSiblings`, keywords that bound the VALUE beside the union are allowed too — see
     * `VALUE_UNION_SIBLING_KEYWORDS`: the question whether a union is a value alias asks it.
     *
     * @param array<string, mixed> $schema
     * @return array<mixed>|null
     */
    public function bareUnionBranches(array $schema, bool $valueSiblings = false): ?array
    {
        $unionKeys = array_values(array_intersect(['anyOf', 'oneOf'], array_keys($schema)));
        if (count($unionKeys) !== 1) {
            return null;
        }
        foreach (array_keys($schema) as $keyword) {
            if (
                $keyword !== $unionKeys[0]
                && !in_array($keyword, SchemaBranches::ALIAS_ANNOTATION_KEYWORDS, true)
                && !in_array($keyword, SchemaBranches::NON_ASSERTING_KEYWORDS, true)
                && !str_starts_with($keyword, 'x-')
                && (!$valueSiblings || !in_array($keyword, self::VALUE_UNION_SIBLING_KEYWORDS, true))
            ) {
                return null;
            }
        }
        $branches = $schema[$unionKeys[0]];

        return is_array($branches) && $branches !== [] ? $branches : null;
    }

    /**
     * Whether the `enum` and `const` of a schema, where it has them, hold scalar values only — a list or
     * an object among them is no bound a scalar fragment can carry.
     *
     * @param array<mixed> $schema
     */
    public function hasScalarValues(array $schema): bool
    {
        $values = [];
        if (array_key_exists('enum', $schema)) {
            if (!is_array($schema['enum'])) {
                return false;
            }
            $values = array_values($schema['enum']);
        }
        if (array_key_exists('const', $schema)) {
            $values[] = $schema['const'];
        }
        foreach ($values as $value) {
            if ($value !== null && !is_scalar($value)) {
                return false;
            }
        }

        return true;
    }

    /**
     * `{type: object}` with nothing else on it allows any properties — it is the same free-form
     * object as `{type: object, additionalProperties: true}`, only spelled shorter. Materializing
     * it into a DTO class produced a class with no properties, which silently swallowed the whole
     * payload, so it is treated as a map instead.
     *
     * Any keyword that gives the object a shape (composition, a reference, conditional or
     * pattern-based subschemas) disqualifies it: those schemas do describe properties, just not
     * inline.
     *
     * A keyword that constrains the KEYS without declaring a schema for any of them does NOT —
     * see `PROPERTY_KEY_CONSTRAINT_KEYWORDS`.
     *
     * @param array<string, mixed> $schema
     */
    public function isFreeFormObjectSchema(array $schema): bool
    {
        // `type: [object, null]` too, the OpenAPI 3.1 spelling of `{type: object, nullable: true}`:
        // read as `object` alone, it became an empty class and every key the client sent was dropped.
        $type = $schema['type'] ?? null;
        if (is_array($type)) {
            $type = array_values(array_diff($type, ['null'])) === ['object'] ? 'object' : null;
        }
        if ($type !== 'object') {
            return false;
        }

        $properties = $schema['properties'] ?? null;
        if (is_array($properties) && $properties !== []) {
            return false;
        }

        foreach (self::OBJECT_SHAPING_KEYWORDS as $keyword) {
            if (
                array_key_exists($keyword, $schema)
                && !in_array($keyword, self::PROPERTY_KEY_CONSTRAINT_KEYWORDS, true)
                && !(in_array($keyword, ['if', 'then', 'else'], true) && self::namesNoProperty($schema[$keyword]))
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether a conditional subschema of an object (`if`, `then`, `else`) says nothing a class could hold: it
     * names no property, only what every key or value must be (`additionalProperties`, `patternProperties`,
     * `propertyNames`), which keys there are (`required`, counts) and annotations. The object beside it is the
     * free-form map it was without it (5.4.0): a map under `then` — `{type: object, if: {maxProperties: 9},
     * then: {additionalProperties: $ref Self}}` — became a class with no properties, every key dropped where
     * the value was built and none checked where the built class was judged.
     */
    private static function namesNoProperty(mixed $subschema): bool
    {
        if (is_bool($subschema)) {
            return true;
        }
        if (!is_array($subschema)) {
            return false;
        }
        foreach ($subschema as $keyword => $value) {
            $keyless = in_array($keyword, ['additionalProperties', 'patternProperties', 'propertyNames', 'minProperties', 'maxProperties', 'type', 'nullable'], true)
                || in_array($keyword, self::PROPERTY_KEY_CONSTRAINT_KEYWORDS, true)
                || in_array($keyword, SchemaBranches::NON_ASSERTING_KEYWORDS, true)
                || in_array($keyword, SchemaBranches::ALIAS_ANNOTATION_KEYWORDS, true)
                || (is_string($keyword) && str_starts_with($keyword, 'x-'));
            if (!$keyless || ($keyword === 'type' && $value !== 'object')) {
                return false;
            }
        }

        return true;
    }

    /**
     * `patternProperties`-only object schemas are dictionary-shaped and should keep payload data as
     * a map; materializing them to an empty DTO makes the dynamic keys unreachable.
     *
     * @param array<string, mixed> $propertySchema
     */
    public function isPatternPropertiesOnlyObjectSchema(array $propertySchema): bool
    {
        if (($propertySchema['type'] ?? null) !== 'object') {
            return false;
        }

        if (!is_array($propertySchema['patternProperties'] ?? null) || $propertySchema['patternProperties'] === []) {
            return false;
        }

        return !is_array($propertySchema['properties'] ?? null) || $propertySchema['properties'] === [];
    }

    /**
     * The component a local `$ref` names when it is a MAP — `additionalProperties` or `patternProperties`
     * and no `properties` — for the constraints only. Such a reference is typed as the map wherever it
     * is used, and nothing validates it as a class, so as a list item its values went unchecked in every
     * mode while the same schema written inline was enforced.
     *
     * @return array<string, mixed>|null
     */
    public function mapComponentDefinition(string $ref): ?array
    {
        $definition = $this->localSchemaDefinitionForRef($ref);
        if ($definition === null || array_key_exists('properties', $definition)) {
            return null;
        }

        return $this->isMapLikeObjectSchema($definition) || $this->isPatternPropertiesOnlyObjectSchema($definition)
            ? $definition
            : null;
    }

    /**
     * `type: array`, or `type: [array, "null"]` in either order.
     *
     * @param array<string, mixed> $schema
     */
    public function isArrayAliasSchema(array $schema): bool
    {
        $type = $schema['type'] ?? null;

        return $type === 'array' || (is_array($type) && $this->soleTypeBesidesNull($type) === 'array');
    }

    /**
     * The `$ref` a schema consists of: its own, or the one inside a single-reference `allOf`.
     *
     * @param array<string, mixed> $schema
     */
    public function referenceOrSingleRefAllOf(array $schema): ?string
    {
        return $this->schemaClassifier->consistsOfReference($schema);
    }

    public function getSchemaSourceFile(string $className): ?string
    {
        return $this->run->schemaSourceFiles()[$className] ?? null;
    }

    /**
     * Records the field a nameless nested DTO was inlined from, as "OwnerClass.property" (with a
     * "[]" suffix when the DTO is the item type of an array property). Surfaced as a `From:` doc
     * line so a synthesised DTO's origin is discoverable.
     */
    public function recordSynthesizedOrigin(
        string $className,
        string $ownerClassName,
        string $propertyName,
        bool $arrayItem = false,
    ): void {
        // Rendering meets a class analysis named already, reached another way at times — the items of `f` as a
        // property `fItem`, the same class — and the registry, complete, keeps where analysis found it (5.4.0).
        // Written over while the classes rendered, its `From:` line depended on which rendered first.
        if ($this->run->registryComplete() && array_key_exists($className, $this->run->relatedByClass())) {
            return;
        }
        $this->run->recordRelated(className: $className, origin: $ownerClassName . '.' . $propertyName . ($arrayItem ? '[]' : ''));

        // A synthesised DTO belongs to exactly one operation, so it inherits its owner's endpoint
        // (the `Route:` line). The owner's entry is already set by the time its properties resolve;
        // for deeper nesting the owner is itself a synthesised class that inherited it in turn.
        if (array_key_exists($ownerClassName, $this->run->endpointByClass())) {
            $this->run->recordEndpoint(className: $className, endpoint: $this->run->endpointByClass()[$ownerClassName]);
        }
    }

    public function normalizePropertyName(string $name): string
    {
        $normalized = trim($this->withoutFormatCharacters($name));
        if ($normalized === '') {
            return 'value';
        }

        // Split camelCase/PascalCase and keep arbitrary separators from OpenAPI keys.
        $normalized = preg_replace('/([a-z0-9])([A-Z])/', '$1 $2', $normalized) ?? $normalized;
        $normalized = preg_replace('/([A-Z]+)([A-Z][a-z])/', '$1 $2', $normalized) ?? $normalized;
        // `\x80-\xFF` is kept because PHP identifiers accept it: `$имя` and `$名前` are legal property
        // names, and stripping those bytes left NOTHING behind — every non-ASCII name collapsed to the
        // `value` fallback below, so one such property was emitted under a name that says nothing and
        // two were a hard generation failure: "Property name collision: "имя" and "名前" normalize to
        // "$value"". The wire name is unaffected either way; `openApiName` carries it.
        $splitResult = preg_split('/[^A-Za-z0-9\x80-\xFF]+/', $normalized);
        $parts = array_values(array_filter($splitResult !== false ? $splitResult : [], static fn(string $part): bool => $part !== ''));

        if ($parts === []) {
            return 'value';
        }

        $first = strtolower($parts[0]);
        $propertyName = $first;

        for ($index = 1, $count = count($parts); $index < $count; $index++) {
            $propertyName .= ucfirst(strtolower($parts[$index]));
        }

        if (is_numeric($propertyName[0])) {
            return 'value' . $propertyName;
        }

        return $propertyName;
    }

    /**
     * A name with its Unicode format characters (category Cf) taken out, for use as a PHP identifier.
     * They render as nothing or reorder the text around them — U+200B, U+2060, U+FEFF, the bidi
     * controls — so `$is<U+200B>admin` beside `$isAdmin` was two properties that read as one, and a
     * U+202E made a line display differently from what it does. They are dropped, not turned into a
     * separator: a reader sees no boundary there either. Two names that meet afterwards are a collision
     * like any other. The wire name keeps them; it is data.
     *
     * Every other character outside ASCII that is not a letter, a digit or a mark becomes a space — a
     * word boundary, as an ASCII separator is. PHP takes any byte above 0x7F in an identifier, so U+2028
     * made `$code<U+2028>Injected` a property that displays as two lines, U+00A0 one that reads as two
     * words, and U+2212 MINUS SIGN `$total−discount` one that reads as a subtraction.
     *
     * Text that is not UTF-8 cannot be read character by character, so every non-ASCII byte goes.
     */
    public function withoutFormatCharacters(string $name): string
    {
        $withoutFormat = preg_replace('/\p{Cf}+/u', '', $name);
        if ($withoutFormat === null) {
            return (string)preg_replace('/[\x80-\xFF]+/', '', $name);
        }

        return (string)preg_replace('/[^\x00-\x7F\p{L}\p{N}\p{M}]+/u', ' ', $withoutFormat);
    }

    /**
     * The 3.1 spelling of a nullable container value, `type: [string, "null"]`, read as the 3.0 one.
     *
     * `SchemaClassifier::declaresNull()` already answers the permission half for both spellings. This answers
     * the other half: what the value IS once the permission is set aside. Without it a list under 3.1
     * declared a bare `array` — the item type gone, so `DtoNormalizer::validate()` skipped the items
     * altogether — and a map declared `array<string, string>`, which forbade the very null the
     * document had just allowed. Only a single named type survives; a genuine 3.1 union of two types
     * is a claim no one item type can carry, and it is left alone for the caller to fall through on.
     */
    public function soleTypeBesidesNull(mixed $type): mixed
    {
        if (!is_array($type)) {
            return $type;
        }

        $named = array_values(array_filter($type, static fn(mixed $t): bool => $t !== 'null'));

        return count($named) === 1 ? $named[0] : $type;
    }

    /**
     * A `required` property that also declares a `default`. OpenAPI applies a default only to an
     * ABSENT key, which `required` forbids, so the two contradict each other — and the modes settle it
     * differently. Said here, so the document can be fixed.
     *
     * @param array<array-key, mixed> $schema
     */
    public function warnAboutRequiredPropertiesWithDefault(array $schema, string $className): void
    {
        $properties = $schema['properties'] ?? null;
        $required = $schema['required'] ?? null;
        if (!is_array($properties) || !is_array($required)) {
            return;
        }
        foreach ($required as $name) {
            $property = is_string($name) ? ($properties[$name] ?? null) : null;
            if (is_array($property) && array_key_exists('default', $property) && $property['default'] !== null) {
                $this->run->warnOnce(sprintf(
                    'Schema "%s" lists "%s" in `required` and gives it a `default`. A default applies only '
                    . 'to an absent key, which `required` forbids. Every mode lets the default win and accepts '
                    . 'the key left out, but a symfony request body, which demands it — remove one of the two.',
                    $className,
                    $name,
                ));
            }
        }
    }

    /**
     * @param array<array-key, mixed> $schema
     */
    public function warnAboutPcreOnlyEscapes(array $schema, string $className): void
    {
        foreach ($schema as $keyword => $value) {
            $patterns = match (true) {
                $keyword === 'pattern' && is_string($value) => [$value],
                $keyword === 'patternProperties' && is_array($value) => array_map('strval', array_keys($value)),
                default => [],
            };
            foreach ($patterns as $pattern) {
                if (preg_match('/(?<!\\\)(?:\\\\\\\)*\\\([' . self::PCRE_ONLY_ESCAPES . '])/', $pattern, $match) === 1) {
                    $this->run->warnOnce(sprintf(
                        'Pattern "%s" in %s uses \%s, which ECMA-262 does not define; it is checked with its PCRE meaning.',
                        $pattern,
                        $className,
                        $match[1],
                    ));
                }
            }
            if (is_array($value)) {
                $this->warnAboutPcreOnlyEscapes($value, $className);
            }
        }
    }
}
