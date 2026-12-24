<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Command\Schema;

use Closure;
use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Command\Generation\DocumentLoader;
use OpenapiPhpDtoGenerator\Command\Generation\GenerationConfig;
use OpenapiPhpDtoGenerator\Command\Generation\GenerationRun;
use OpenapiPhpDtoGenerator\Schema\SchemaClassifier;
use OpenapiPhpDtoGenerator\Schema\SchemaKinds;
use OpenapiPhpDtoGenerator\Schema\SchemaNormalizer;
use RuntimeException;

/**
 * The schemas of a run, as classes: registering a schema under its class name (normalized on the way in,
 * schemas of other documents reached through their references), the class a `$ref` names and the
 * component it points at, and the shape questions registration itself has to ask — a scalar or array
 * alias, an object DTO, a union of scalars — which may reach a component of another document that is
 * registered on the way. Also the passes that reshape the registered schemas before they are analysed
 * (`allOf` union members hoisted, object references merged with their siblings, external value
 * components localized, laravel-data container items held and released), and the end-of-run check
 * that every local reference named a registered class.
 *
 * Made per run with the run's config, state, documents, placement, enums and shapes
 * (`DtoGenerator::beginRun()`); the registry itself is kept in the run and written through its named
 * methods (`registerDto()`, `replaceDtoSchema()`, …); the references it checks at the end
 * (`localSchemaReferences`, …) are its own.
 *
 * @internal
 */
final class SchemaRegistry implements SchemaRegistryReads
{
    /** Keywords beside a union that judge only an object's keys — see `isValueUnionWithKeyKeywords()`. */
    private const array OBJECT_KEY_UNION_SIBLINGS = ['unevaluatedProperties', 'additionalProperties', 'patternProperties', 'dependentSchemas'];

    /**
     * Local `#/components/schemas/…` references seen while resolving types, keyed by the class name
     * they resolve to. Read once at the end by {@see assertEveryLocalReferenceResolved()}.
     *
     * @var array<string, string>
     */
    private array $localSchemaReferences = [];

    /**
     * References into another document's components seen while resolving types, keyed by the class
     * name they resolve to. Read once at the end by {@see assertEveryLocalReferenceResolved()}: such a
     * class has to be written, not only registered.
     *
     * @var array<string, string>
     */
    private array $externalSchemaReferences = [];

    /** @var array<string, true> canonical external document and schema pointer */
    private array $registeredExternalSchemas = [];

    /** Set once the registered schemas went through `SchemaRegistry::hoistUnionMembersOfComponentAllOf()`. */
    private bool $allOfUnionsHoisted = false;

    public function __construct(
        private readonly GenerationConfig $config,
        private readonly GenerationRun $run,
        private readonly DocumentLoader $documents,
        private readonly SchemaPlacement $placement,
        private readonly EnumRegistry $enums,
        private readonly SchemaShapes $shapes,
        private readonly SchemaClassifier $schemaClassifier,
    ) {
    }

    /**
     * A `oneOf` / `anyOf` with a bare `$ref` branch to a component that admits null —
     * `oneOf: [{$ref: Saffron}, {type: integer}]` with `Saffron: {type: array, nullable: true}`, or
     * `anyOf: [{$ref: Mauve}, {type: string}]` with `Mauve: {type: object, nullable: true}` (3.1:
     * `type: [object, "null"]`). The branch admits null, so the null has to reach the property the
     * same way it does for a property that IS that reference; left on the target, runtime refused the
     * null at deserialization, symfony refused it at deserialization or in its not-null callback, yii3
     * in its type rule, laravel in its union rule, and laravel-data died on the constructor.
     *
     * @param array<string, mixed> $schema
     */
    private function unionHasNullAdmittingRefBranch(array $schema): bool
    {
        if (array_key_exists('$ref', $schema)) {
            return false;
        }
        foreach (['oneOf', 'anyOf'] as $unionKey) {
            foreach (is_array($schema[$unionKey] ?? null) ? $schema[$unionKey] : [] as $branch) {
                if (!SchemaBranches::isAnnotatedReference($this->schemaClassifier, $branch)) {
                    continue;
                }
                if ($this->schemaClassifier->referenceAdmitsNull($branch['$ref'])) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether the array alias a `$ref` names admits null, in either spelling and through any chain.
     */
    public function arrayAliasAllowsNull(?string $ref): bool
    {
        $definition = $ref === null ? null : $this->arrayAliasDefinition($ref);

        return $definition !== null && $this->schemaClassifier->declaresNull($definition);
    }

    /**
     * Whether a component is an array alias and so gets no class of its own.
     *
     * @param array<string, mixed> $definition
     */
    public function isArrayAliasComponent(array $definition): bool
    {
        if ($this->shapes->isArrayAliasSchema($definition)) {
            return true;
        }

        $ref = $definition['$ref'] ?? null;

        return is_string($ref) && $this->arrayAliasDefinition($ref) !== null;
    }

    /**
     * Whether a component is generated as an object DTO: not a scalar, enum or array alias.
     */
    public function isObjectDtoComponent(string $className): bool
    {
        if (array_key_exists($className, $this->run->enumSchemas())) {
            return false;
        }
        $definition = $this->run->dtoSchemas()[$className] ?? null;

        return is_array($definition)
            && !$this->isScalarAliasSchema($definition)
            && !$this->isArrayAliasComponent($definition);
    }

    /**
     * A `$ref` to an object class with keywords beside it that describe more keys — `{$ref: Inner,
     * properties: {foo: …}}` — is both (JSON Schema 2020-12, OpenAPI 3.1): the class it names, and the
     * keys beside it. The property was typed by the named class alone and the keys beside it were
     * dropped, unchecked and unread. Written as `allOf: [{$ref}, {the keys}]`, it becomes the class
     * an `allOf` makes. An `unevaluated*` beside a `$ref` is handled where it is checked, and the
     * annotations stay where they are.
     *
     * @param array<string, mixed> $schema
     * @return array<string, mixed>
     */
    private function objectReferenceWithItsSiblings(array $schema): array
    {
        $ref = $schema['$ref'] ?? null;
        $prefix = '#/components/schemas/';
        if (!is_string($ref) || !str_contains($ref, $prefix)) {
            return $schema;
        }
        $keys = ['properties', 'patternProperties', 'additionalProperties', 'propertyNames', 'required', 'dependentRequired', 'minProperties', 'maxProperties'];
        if (array_intersect_key($schema, array_flip($keys)) === []) {
            return $schema;
        }
        // A reference into ANOTHER document's components names the class that document's schema is
        // registered as (`componentPointer()`). Only the local spelling was merged, so `{$ref:
        // other.json#/components/schemas/Fox, properties: {egret: …}}` was typed the bare `Fox` and
        // symfony and yii3 never checked `egret`. The `allOf` keeps the reference as written: it is
        // read against the same document as the schema around it.
        $pointer = $this->componentPointer($ref);
        if ($pointer === null) {
            return $schema;
        }
        $targetClass = SchemaNames::schemaClassName(substr($pointer, strlen($prefix)));
        if (!$this->isObjectDtoComponent($targetClass)) {
            return $schema;
        }
        // A target with an `unevaluated*` of its own judges its own keys only — the `$ref` is a new
        // scope — and a class extending it would widen that scope to the keys beside: left as it was.
        $target = $this->run->dtoSchemas()[$targetClass] ?? [];
        if (array_key_exists('unevaluatedProperties', $target) || array_key_exists('unevaluatedItems', $target)) {
            return $schema;
        }
        if ($this->shapes->mapReferenceNarrowedByKeyCount($schema, $target)) {
            return $schema;
        }

        $kept = [];
        $beside = [];
        foreach ($schema as $keyword => $value) {
            if ($keyword === '$ref' || $keyword === '$defs') {
                continue;
            }
            // On top, where an `unevaluated*` sees what BOTH branches evaluate.
            if (
                in_array($keyword, SchemaBranches::ALIAS_ANNOTATION_KEYWORDS, true)
                || in_array($keyword, SchemaBranches::NON_ASSERTING_KEYWORDS, true)
                || in_array($keyword, ['unevaluatedProperties', 'unevaluatedItems'], true)
            ) {
                $kept[$keyword] = $value;
                continue;
            }
            $beside[$keyword] = $value;
        }

        return $kept + ['allOf' => [['$ref' => $ref], ['type' => 'object'] + $beside]];
    }

    /**
     * A union with a branch that is a value but no object — a number, a list — beside branches that
     * are objects: `oneOf: [{type: integer}, {type: object, …}]`, `oneOf: [{type: array}, {type: string}]`.
     * No class can stand for it: kept one, it became a union interface (or an empty class) that the
     * number or the list can never be, so a property naming it refused every valid value, laravel died
     * on hydration and the runtime accepted an object it should not have. Written inline, the same union
     * has always worked — so a reference to it is inlined like a scalar alias, and its object branches
     * get their classes where it is used.
     *
     * The same restriction as `isScalarUnionSchema()`: the union keyword, annotations and keywords that
     * bound the value — `{anyOf: [<map>, {type: integer}], maxProperties: 3}` is inlined with its key
     * count, which then holds for the map and says nothing about the number. A union of two classes
     * with a key count beside it still has two object branches and stays an interface.
     *
     * A union with ONE object member and nothing else but `null` — `oneOf: [{$ref: Cat}, {type: null}]`,
     * `anyOf: [{type: object, properties: …}]`, `oneOf: [{type: object}]` — is not ambiguous either: it
     * is that object, nullable or not. Kept a class, it became a union interface with one member and the
     * warning that no mode can hydrate it — true, and every payload refused or crashed. Inlined, the
     * property is `?Cat` / its own class, as the same union written on the property has always been.
     *
     * @param array<string, mixed> $schema
     */
    private function isMixedValueUnionSchema(array $schema): bool
    {
        $branches = $this->shapes->bareUnionBranches(schema: $schema, valueSiblings: true);
        if ($branches === null) {
            return false;
        }
        foreach ($branches as $branch) {
            // A `true` branch admits every value: the union is a loose value, whatever else it lists. A
            // `false` branch admits none and adds nothing.
            if ($branch === true) {
                return true;
            }
        }
        $branches = array_values(array_filter($branches, static fn(mixed $branch): bool => $branch !== false));
        foreach ($branches as $branch) {
            if (!is_array($branch)) {
                return false;
            }
        }
        // A union that names itself — `Cyclic: {anyOf: [{$ref: Cyclic}, {type: array}]}` — cannot be
        // written out where it is used: every inlining finds the reference again. It stays a class.
        if ($this->shapes->unionReachesItself($schema)) {
            return false;
        }
        $objectBranches = 0;
        foreach ($branches as $branch) {
            // `allOf: [{$ref: Str}]`, `allOf: [{type: string}, {minLength: 1}]`: a scalar, wrapped.
            if (array_key_exists('allOf', $branch) && $this->allOfFoldsToScalar(branch: $branch, depth: 1)) {
                return true;
            }
            /** @var array<string, mixed> $branch */
            if (SchemaBranches::isNullUnionBranch($this->schemaClassifier, $branch)) {
                continue;
            }
            // An object the union holds as the decoded array — no properties of its own, only keys it
            // requires or counts (`{type: object, required: [yak]}`), or a map — is a value as well: no
            // member class can stand for it, and one was written that the owner's constraints never
            // named, so the payload it alone accepts was refused as "Unsupported type".
            if ($this->shapes->isDecodedObjectBranch($branch)) {
                return true;
            }
            // A branch that names no type — `{required: [yak]}`, `{minProperties: 1}` — admits every
            // value that is no object, so the union is a loose value, as the same union written on the
            // property is (`mixed`). Kept an interface, a number was refused as no array and an object
            // only that branch takes crashed the constructor.
            if ($this->shapes->isTypeLessUnionBranch($branch)) {
                return true;
            }
            if ($this->shapesAnObject($branch)) {
                ++$objectBranches;

                continue;
            }
            if (array_key_exists('type', $branch) || array_key_exists('$ref', $branch) || $this->isScalarUnionSchema($branch, depth: 1)) {
                return true;
            }
            // Anything else — `{}`, an untyped enum — is no second object either.
        }

        return $objectBranches === 1;
    }

    /**
     * A union with a keyword about an object's keys beside it, one of whose branches admits a value that is
     * no object: `{anyOf: [{type: boolean}, {not: {type: integer}}], unevaluatedProperties: false}`, `{oneOf:
     * [{type: integer}, {minLength: 2}], additionalProperties: false}`. The keyword judges the keys of an
     * object and says nothing of a string; the union admits both. The OpenAPI convention read the keyword as
     * "an object" and a class was written that the string it admits could not be built of — laravel and
     * laravel-data validated `{"f": "abc"}` and died building it, symfony checked nothing — while the wire
     * schema and the runtime held it as the union of values it is. It is a value, as the same union with a
     * bound beside it is (`isMixedValueUnionSchema()`); the keyword still judges an object.
     *
     * A branch is read as a component's member is: `{required: [a]}` names an object, and a union of such
     * branches with the keyword beside it stays a class.
     *
     * @param array<string, mixed> $schema
     */
    private function isValueUnionWithKeyKeywords(array $schema): bool
    {
        $rest = [];
        foreach ($schema as $keyword => $value) {
            if (!in_array($keyword, self::OBJECT_KEY_UNION_SIBLINGS, true)) {
                $rest[$keyword] = $value;
            }
        }
        if (count($rest) === count($schema) || $this->enums->isEnumSchema($schema)) {
            return false;
        }
        $branches = $this->shapes->bareUnionBranches(schema: $rest, valueSiblings: true);
        if ($branches === null || $this->shapes->unionReachesItself($schema)) {
            return false;
        }
        foreach ($branches as $branch) {
            if ($branch === true) {
                return true;
            }
            if (is_array($branch) && array_diff($this->admittedKinds($branch), ['null', 'object']) !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a reference names a backed-enum component — a scalar value, though its own class. An
     * `allOf` fragment naming one (`allOf: [{type: string}, {$ref: Hue}]`) folds to that scalar like a
     * fragment naming a plain alias: read as no scalar, a union of it and two object branches became a
     * union interface of the objects only, and every enum value was refused as no object.
     */
    private function isEnumComponentReference(string $ref): bool
    {
        $pointer = $this->componentPointer($ref);
        if ($pointer === null) {
            return false;
        }
        $enum = $this->run->enumSchemas()[SchemaNames::schemaClassName(SchemaNames::componentNameInPointer($pointer))] ?? null;

        return is_array($enum) && $this->shapes->hasScalarValues($enum);
    }

    /**
     * Whether an `allOf` branch merges into a scalar: every member a scalar fragment — `{type:
     * integer}`, `{multipleOf: 5}` — or the one member a reference to a scalar alias (3.0's way to put
     * `nullable` beside it), and at least one of them naming the scalar type. Read as no scalar, a union
     * of such branches became an EMPTY class that refused every number and string the inline spelling
     * accepts, and one beside an object became a union interface nothing hydrates.
     *
     * @param array<mixed> $branch
     */
    public function allOfFoldsToScalar(array $branch, int $depth): bool
    {
        $allOf = $branch['allOf'] ?? null;
        if (!is_array($allOf) || $allOf === [] || $depth >= DocumentLoader::SHAPE_PROBE_DEPTH) {
            return false;
        }
        $beside = [];
        foreach ($branch as $keyword => $value) {
            if ($keyword !== 'allOf') {
                $beside[$keyword] = $value;
            }
        }

        $typed = false;
        foreach ([...$allOf, $beside] as $fragment) {
            if (!is_array($fragment)) {
                return false;
            }
            if (array_key_exists('$ref', $fragment)) {
                // A reference to a scalar folds beside keyword-only fragments too — `allOf: [{$ref:
                // Num}, {multipleOf: 0.5}]` is the scalar `allOf: [{type: number}, {multipleOf: 0.5}]`
                // spells inline. An annotation beside the reference asserts nothing, and a bound or an
                // `enum` beside it (`{$ref: Num, multipleOf: 2}`) bounds that scalar: read as no scalar,
                // the wrapped reference named the alias's class, which is never written.
                if (
                    !is_string($fragment['$ref'])
                    || !$this->shapes->isValueBoundReference($fragment)
                    || !$this->shapes->hasScalarValues($fragment)
                    || (
                        !$this->isScalarUnionBranch(branch: ['$ref' => $fragment['$ref']], depth: $depth)
                        && !$this->isEnumComponentReference($fragment['$ref'])
                    )
                ) {
                    return false;
                }
                $typed = true;

                continue;
            }
            foreach ([...SchemaShapes::OBJECT_SHAPING_KEYWORDS, 'properties', 'items', 'prefixItems', 'additionalProperties'] as $keyword) {
                if (array_key_exists($keyword, $fragment)) {
                    return false;
                }
            }
            // An `enum` or `const` of scalar values is a bound of the scalar the other fragments type —
            // `allOf: [{type: integer}, {enum: [6, 9, 0]}]` is the integer `{type: integer, enum: [6, 9,
            // 0]}` spells inline. Kept out, a union of such branches became an EMPTY class.
            if (!$this->shapes->hasScalarValues($fragment)) {
                return false;
            }
            if (!array_key_exists('type', $fragment)) {
                continue;
            }
            $types = is_array($fragment['type']) ? $fragment['type'] : [$fragment['type']];
            foreach ($types as $type) {
                if (!in_array($type, ['string', 'integer', 'number', 'boolean', 'null'], true)) {
                    return false;
                }
            }
            $typed = true;
        }

        return $typed;
    }

    /**
     * A `$ref` branch is a scalar when its target is one and the keywords beside it only annotate or
     * bound that value — `{$ref: Amount, enum: [-5, -3.5], exclusiveMinimum: -5.5}` (3.1) is still a
     * number. Read as no scalar, a union holding it beside classes became a union interface, and every
     * number, boolean or string its scalar members accept was refused as no object.
     *
     * @param array<mixed> $branch
     */
    private function isScalarUnionBranch(array $branch, int $depth): bool
    {
        $ref = $branch['$ref'] ?? null;
        if (is_string($ref)) {
            $pointer = $this->componentPointer($ref);
            if (!$this->shapes->isValueBoundReference($branch) || $pointer === null) {
                return false;
            }
            $definition = $this->run->dtoSchemas()[SchemaNames::schemaClassName(SchemaNames::componentNameInPointer($pointer))] ?? null;

            // A component that is a scalar wrapped in an `allOf` — `{allOf: [{type: string}]}` — is
            // that scalar as much as its bare spelling.
            return is_array($definition)
                && !$this->enums->isEnumSchema($definition)
                && (
                    $this->isScalarUnionSchema($definition, depth: $depth + 1)
                    || (array_key_exists('type', $definition) && $this->isScalarAliasSchema($definition))
                    || (array_key_exists('allOf', $definition) && $this->allOfFoldsToScalar(branch: $definition, depth: $depth + 1))
                );
        }
        /** @var array<string, mixed> $branch */
        if ($this->isScalarUnionSchema($branch, depth: $depth + 1)) {
            return true;
        }
        if (array_key_exists('allOf', $branch)) {
            return $this->allOfFoldsToScalar(branch: $branch, depth: $depth + 1);
        }

        return array_key_exists('type', $branch) && $this->isScalarAliasSchema($branch);
    }

    /**
     * A union whose every branch is a scalar value — `anyOf: [{$ref: Code}, {$ref: Count}]`,
     * `oneOf: [{$ref: Count}, {type: string}, {type: null}]` — is a scalar alias of its own: a value of
     * one of those types, never an object. Kept a class, it became a union interface no value can
     * implement, and a property naming it refused every string and number (laravel died on the
     * constructor). Referenced, it is inlined like any scalar alias, and its branches with it.
     *
     * Only the two union keywords, annotations and keywords that bound the value as a whole
     * (`VALUE_UNION_SIBLING_KEYWORDS`: `{anyOf: [string, integer], minimum: 3}` is the scalar, checked
     * for its minimum where it is inlined): a `type`, a `discriminator`, an `allOf` or a keyword that
     * shapes an object beside the union keeps the schema what it was.
     *
     * @param array<string, mixed> $schema
     */
    private function isScalarUnionSchema(array $schema, int $depth): bool
    {
        if ($depth >= DocumentLoader::SHAPE_PROBE_DEPTH) {
            return false;
        }
        $branches = $this->shapes->bareUnionBranches(schema: $schema, valueSiblings: true);
        if ($branches === null) {
            return false;
        }
        foreach ($branches as $branch) {
            if (!is_array($branch) || !$this->isScalarUnionBranch(branch: $branch, depth: $depth)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether a schema is generated as an OBJECT — a DTO class — although it may carry no `type`.
     *
     * JSON Schema answers "never without `type: object`": `properties` and its siblings ignore a value
     * that is not an object, so `{properties: {a: …}}` admits `12` and `[]`. This generator keeps a
     * narrower convention, because ordinary OpenAPI documents rely on it: a component or an `allOf`
     * that describes KEYS (`properties`, `required`, `additionalProperties`, …, a `discriminator`) is
     * an object, written with `type: object` or not — `Pet: {properties: …}` and `allOf: [{$ref:
     * Base}, {properties: …}]` are classes, and turning every such class into `mixed` would take the
     * typed DTO away from documents that never meant anything else. That part is a declared
     * divergence from the suite (README.support-matrix).
     *
     * What the convention never covered is a schema that describes no key at all: an `allOf` of
     * bounds, an `if`/`then`/`else`, a tuple. Those are values of any type and are not objects here.
     * An `allOf`/`oneOf`/`anyOf` is an object when one of its branches is; a `$ref` when its target
     * is; a reference this method cannot follow (another document, a cycle past the depth cap) keeps
     * the class it always had.
     */
    public function shapesAnObject(mixed $schema, int $depth = 0, bool $convention = true): bool
    {
        if (!is_array($schema) || array_key_exists('enum', $schema) || array_key_exists('const', $schema)) {
            return false;
        }
        $kinds = SchemaKinds::admitted(schema: $schema, target: $this->kindTarget(), depth: $depth, convention: $convention);

        return array_values(array_diff($kinds, ['null'])) === ['object'];
    }

    /**
     * The JSON types a schema admits a value of ({@see SchemaKinds::admitted()}), its references read
     * through the run's registry: a component of another document by the pointer its class is registered
     * under — taken for an object, an ENUM of another document in an `allOf` became the parent of a class
     * that could never extend it. A reference that names no registered schema keeps the class it names.
     *
     * @return list<string>
     */
    public function admittedKinds(mixed $schema, int $depth = 0): array
    {
        return SchemaKinds::admitted(schema: $schema, target: $this->kindTarget(), depth: $depth);
    }

    /**
     * Whether the node itself is an object by the OpenAPI convention alone ({@see SchemaKinds::isObjectByConvention()}).
     *
     * @param array<array-key, mixed> $schema
     */
    public function isObjectByConvention(array $schema): bool
    {
        return SchemaKinds::isObjectByConvention(schema: $schema, target: $this->kindTarget());
    }

    /**
     * The schema a `$ref` names, for {@see SchemaKinds} and {@see NullStance} to follow.
     *
     * @return Closure(string): (array<array-key, mixed>|null)
     */
    public function kindTargetClosure(): Closure
    {
        return $this->kindTarget();
    }

    /**
     * @return Closure(string): (array<array-key, mixed>|null)
     */
    private function kindTarget(): Closure
    {
        $prefix = '#/components/schemas/';

        return function (string $ref) use ($prefix): ?array {
            $pointer = $this->componentPointer($ref);
            if ($pointer === null) {
                return null;
            }
            $className = SchemaNames::schemaClassName(substr($pointer, strlen($prefix)));
            $target = array_key_exists($className, $this->run->enumSchemas())
                ? ($this->run->rawSchemasByClass()[$className] ?? $this->run->enumSchemas()[$className])
                : ($this->run->dtoSchemas()[$className] ?? null);

            return is_array($target) ? $target : null;
        };
    }

    /**
     * An untyped schema that says nothing about an object's keys — `{minimum: 5}`, `{if: …, then: …}`,
     * `{allOf: [{maximum: 30}, {minimum: 20}]}`, `{prefixItems: […]}`. JSON Schema lets it hold ANY
     * value, so it is an alias of `mixed`, exactly as `{type: string}` is an alias of a string: no class
     * is written for it, a reference to it is replaced by the schema itself, and the property it types
     * stays `mixed` and is checked by the validator or the emitted interpreter in every mode.
     *
     * Materialized as a class instead, as it was, a `$ref` to it refused every number with `Cannot
     * deserialize nested DTO … from non-array value` and every list with `expects object`, and the
     * keywords it carries were checked by nothing.
     *
     * The schema that writes no keyword at all (`{}`, a bare `description`) is one too, as the inline
     * `{}` is `mixed`. It used to keep an empty final class, which held no scalar and lost every key of
     * an object (symfony wrote `3` back as `[]`, yii3 died calling a method the class did not have).
     *
     * Kept a class: a union, an enum that becomes a PHP enum, and anything `shapesAnObject()` recognises.
     * An `enum` no PHP enum can hold — `[6, "foo", [], true, {"foo": 12}]` — is a value like any other:
     * kept a class, it was written as an EMPTY one, which refused the `6` it lists and took any object.
     *
     * @param array<string, mixed> $schema
     */
    public function isUntypedValueSchema(array $schema): bool
    {
        return !array_key_exists('type', $schema)
            && (!array_key_exists('enum', $schema) || !$this->enums->isEnumSchema($schema))
            && !$this->shapes->rendersAsUnion($schema)
            && !$this->shapesAnObject($schema);
    }

    /**
     * Whether a class is written for the schema registered under `$className`: an alias of another component,
     * of a list or of a scalar is a value its references resolve to, and gets no class of its own.
     */
    public function writesAClass(string $className): bool
    {
        $schema = $this->run->dtoSchemas()[$className] ?? null;

        return is_array($schema)
            && !$this->isAliasComponent($schema)
            && !$this->isArrayAliasComponent($schema)
            && !$this->isScalarAliasSchema($schema);
    }

    /**
     * A schema that describes a scalar VALUE rather than an object: a plain top-level scalar `type`
     * and no object shape. A backed-enum schema is excluded — it has a generated class of its own —
     * and so is anything carrying `properties` or a composition keyword, which would make the
     * "scalar type" a contradiction the caller should not silently resolve.
     *
     * @param array<string, mixed> $schema
     */
    public function isScalarAliasSchema(array $schema): bool
    {
        if (
            $this->isUntypedValueSchema($schema)
            || $this->isScalarUnionSchema($schema, depth: 0)
            || $this->isMixedValueUnionSchema($schema)
            || $this->isValueUnionWithKeyKeywords($schema)
        ) {
            return true;
        }

        // A schema that admits a value other than an object is a value, never a class — whatever object
        // keyword it carries in a `not`, an `if` or one member of a union (`admittedKinds()`): a union
        // interface is implemented by classes only. An enum class keeps its own reading.
        if (!$this->enums->isEnumSchema($schema)) {
            $kinds = array_values(array_diff($this->admittedKinds($schema), ['null']));
            if ($kinds !== [] && $kinds !== ['object'] && $kinds !== ['array']) {
                return true;
            }
        }

        // `null` is a scalar too: a component `{type: null}` was materialized as an empty DTO, and a
        // `$ref` to it then refused the one value the schema allows.
        $scalarTypes = ['string', 'integer', 'number', 'boolean', 'null'];
        // A type LIST of scalars — `[integer, "null"]`, the 3.1 spelling of a nullable count — names a
        // scalar value just the same. Read as no scalar, the component became an empty class and a
        // property naming it refused every number ("must be an object").
        $types = $schema['type'] ?? null;
        $types = is_array($types) ? $types : [$types];
        $nonScalarTypes = array_filter(
            array: $types,
            callback: static fn(mixed $member): bool => !in_array($member, $scalarTypes, true),
        );
        if ($types === [] || $nonScalarTypes !== []) {
            return false;
        }

        if (array_key_exists('properties', $schema) || $this->enums->isEnumSchema($schema)) {
            return false;
        }

        // A scalar `type` is what the value is, whatever a composition beside it adds: `{type: string,
        // anyOf: [{maxLength: 2}, {minLength: 4}]}` is a string, judged by the whole schema. Written as a
        // class, the string it admits could not be built. Only an applicator that could name an object
        // (`$ref`, a branch with `properties` or `type: object`) keeps the old reading.
        foreach (SchemaShapes::OBJECT_SHAPING_KEYWORDS as $keyword) {
            if (array_key_exists($keyword, $schema) && !$this->composesOnlyScalarConstraints(keyword: $keyword, value: $schema[$keyword])) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether a composition keyword beside a scalar `type` only constrains that scalar further: its
     * subschemas carry no `$ref`, no `properties` and no object `type` anywhere.
     */
    private function composesOnlyScalarConstraints(string $keyword, mixed $value): bool
    {
        if (!in_array($keyword, ['allOf', 'anyOf', 'oneOf', 'not', 'if', 'then', 'else'], true)) {
            return false;
        }
        $encoded = (string)json_encode($value);

        return !str_contains($encoded, '"$ref"')
            && !str_contains($encoded, '"properties"')
            && !str_contains($encoded, '"discriminator"')
            && preg_match('/"type":(?:"(?:object|array)"|\[[^\]]*"(?:object|array)")/', $encoded) !== 1;
    }

    /**
     * @param array<mixed> $node
     */
    public function scanExternalSchemaRefs(array $node, ?string $currentSourceFile): void
    {
        foreach ($node as $key => $value) {
            if ($key === '$ref' && is_string($value)) {
                $this->ensureSchemaRefRegistered(ref: $value, currentSourceFile: $currentSourceFile);
                continue;
            }

            // Discriminator children are addressed as plain string values in `discriminator.mapping`,
            // not as `$ref` nodes, so the generic walk below would miss them. Register each mapping
            // target (and its transitive refs) so subtype DTOs are emitted, not just referenced.
            if ($key === 'discriminator' && is_array($value)) {
                $mapping = $value['mapping'] ?? null;
                if (is_array($mapping)) {
                    foreach ($mapping as $mappingRef) {
                        if (is_string($mappingRef)) {
                            $this->ensureSchemaRefRegistered(ref: $mappingRef, currentSourceFile: $currentSourceFile);
                        }
                    }
                }
            }

            if (is_array($value)) {
                $this->scanExternalSchemaRefs(node: $value, currentSourceFile: $currentSourceFile);
            }
        }
    }

    public function schemaRefToClassName(string $ref, ?string $currentSourceFile = null): string
    {
        $prefix = '#/components/schemas/';

        if (str_starts_with($ref, $prefix)) {
            $schemaName = SchemaNames::componentNameInPointer($ref);
            if ($schemaName === '') {
                return 'mixed';
            }

            $className = SchemaNames::schemaClassName($schemaName);
            // Recorded, not checked: while the classes are analysed, schemas are still being
            // registered — an inline object becomes its own schema, a discriminator variant gets
            // synthesised — so a reference can legitimately be resolved before its target exists. The
            // question is answered once, at the end, by {@see assertEveryLocalReferenceResolved()}.
            // Once the registry is complete, a reference to a class it holds has nothing left to
            // answer; only one to a class it lacks is kept for that report.
            if (
                !$this->run->registryComplete()
                || (!array_key_exists($className, $this->run->dtoSchemas()) && !array_key_exists($className, $this->run->enumSchemas()))
            ) {
                $this->localSchemaReferences[$className] ??= $ref;
            }

            return $className;
        }

        $resolvedExternal = $this->documents->resolveExternalSchemaPointer($ref, $currentSourceFile);
        if ($resolvedExternal === null) {
            return 'mixed';
        }

        [$externalFile, $pointer] = $resolvedExternal;

        $schemaName = SchemaNames::externalPointerSchemaName($pointer);
        if ($schemaName === null) {
            // Deeper pointer (e.g. .../properties/id): not a class. Scalars are inlined upstream
            // (see resolvePropertyType); anything else is unsupported as a class reference.
            return 'mixed';
        }

        $this->registerExternalSchema(externalFile: $externalFile, schemaName: $schemaName);
        $className = SchemaNames::schemaClassName($schemaName);
        $this->externalSchemaReferences[$className] ??= $ref;

        return $className;
    }

    /**
     * @param array<string, mixed> $schemaDefinition
     */
    private function collectDiscriminatorMetadata(string $className, array $schemaDefinition): void
    {
        $discriminator = $schemaDefinition['discriminator'] ?? null;
        if (!is_array($discriminator)) {
            return;
        }

        $propertyName = $discriminator['propertyName'] ?? null;
        if (!is_string($propertyName) || trim($propertyName) === '') {
            throw new RuntimeException(
                message: sprintf('Discriminator propertyName must be a non-empty string in %s.', $className),
            );
        }

        // A framework mode writes a schema with an `allOf` as a CLASS (`rendersAsUnion()`), and the
        // `oneOf` / `anyOf` beside it as a check of that object (`classLevelUnionsBesideAllOf()`). Made
        // a discriminator base, its members were written `implements` / `extends` that final class —
        // `Gear cannot implement ProbeF - it is not an interface`, a fatal on load. Runtime keeps
        // classes, so it makes the base an abstract class its members extend.
        if (
            $this->config->mode !== GenerateDtoCommand::ATTRIBUTE_MODE_RUNTIME
            && is_array($schemaDefinition['allOf'] ?? null)
            && $this->shapes->hasUnionMembers($schemaDefinition)
        ) {
            return;
        }
        $mapping = $discriminator['mapping'] ?? null;

        // An ABSENT mapping is not an error. OAS says the implicit mapping is the schema NAME behind each
        // `$ref` of the union, and documents lean on that — writing `mapping` out is the exception, not
        // the rule. Refusing it stopped generation dead on a document that is perfectly valid; the
        // implicit map is built here from the union's own members. A mapping that IS written wins, and
        // an EMPTY one written by hand is still an error, because it says "no member matches anything".
        if ($mapping === null) {
            $mapping = $this->shapes->implicitDiscriminatorMapping($schemaDefinition);

            // An object base has no union members to name: its variants point at it, each through an
            // `allOf`, which is the polymorphism example of the specification itself. They are not all
            // registered yet, so the map is built once they are — `resolvePendingAllOfDiscriminators()`.
            if ($mapping === [] && !$this->shapes->hasUnionMembers($schemaDefinition)) {
                $this->run->deferAllOfDiscriminator(className: $className, propertyName: $propertyName);

                return;
            }
        }

        if (!is_array($mapping) || $mapping === []) {
            throw new RuntimeException(sprintf('Discriminator mapping must be a non-empty map in %s.', $className));
        }

        // Two tags may name one schema (`dog`, `puppy`): every mode builds the class from either and writes back
        // the tag the object holds (symfony through `writeOpenApiTag`).
        $normalizedMapping = [];

        foreach ($mapping as $mappingKey => $ref) {
            // A numeric key — `{"1": Red}`, valid OpenAPI — is an integer once the document is decoded.
            // The tag on the wire is still the string, and every consumer compares it as one.
            $mappingValue = (string)$mappingKey;
            if ($mappingValue === '') {
                throw new RuntimeException(
                    message: sprintf('Discriminator mapping key must be a non-empty string in %s.', $className),
                );
            }

            if (!is_string($ref)) {
                throw new RuntimeException(
                    message: sprintf(
                        'Discriminator mapping value for "%s" in %s must be a schema $ref string.',
                        $mappingValue,
                        $className,
                    ),
                );
            }

            $targetClass = $this->schemaRefToClassName(
                ref: $ref,
                currentSourceFile: $this->shapes->getSchemaSourceFile($className),
            );
            if ($targetClass === 'mixed') {
                throw new RuntimeException(
                    message: sprintf(
                        'Discriminator mapping value for "%s" in %s must reference #/components/schemas/*.',
                        $mappingValue,
                        $className,
                    ),
                );
            }

            $normalizedMapping[$mappingValue] = $targetClass;
        }

        $this->run->registerDiscriminator(className: $className, discriminator: [
            'propertyName' => $propertyName,
            'mapping' => $normalizedMapping,
        ]);
    }

    /**
     * The `type: array` component a `$ref` names — of this document or of another one (see
     * `registeredComponentPointer()`) — following references between components.
     *
     * Two spellings were missed when only `type === 'array'` counted, and both lost far more than
     * their constraints: the component became an empty class, the property was typed with it, and
     * valid payloads were refused in four modes while Symfony accepted invalid ones.
     *   - `type: [array, "null"]`, the OpenAPI 3.1 way to write a nullable list;
     *   - an alias of an alias, `Contacts: {$ref: ContactList}`.
     * Keywords on an outer component win over the one it names, as sibling keywords do on a property.
     *
     * @return array<string, mixed>|null
     */
    public function arrayAliasDefinition(string $ref): ?array
    {
        $outer = [];
        $visited = [];
        $sourceFile = null;
        while (!in_array($ref, $visited, true)) {
            $visited[] = $ref;
            $pointer = $this->registeredComponentPointer(ref: $ref, sourceFile: $sourceFile);
            $definition = $pointer === null ? null : $this->shapes->localSchemaDefinitionForRef($pointer);
            if ($pointer === null || $definition === null) {
                return null;
            }

            $next = $definition['$ref'] ?? null;
            if (!is_string($next)) {
                return $this->shapes->isArrayAliasSchema($definition) ? $outer + $definition : null;
            }

            $outer += array_diff_key($definition, ['$ref' => true]);
            // The next link is read against the document that declares this one.
            $sourceFile = $this->shapes->getSchemaSourceFile(SchemaNames::schemaClassName(SchemaNames::componentNameInPointer($pointer)));
            $ref = $next;
        }

        return null;
    }

    /**
     * Whether a `$ref` names a list or a map component — in either spelling, through aliases.
     */
    private function namesAContainerComponent(string $ref): bool
    {
        return $this->arrayAliasDefinition($ref) !== null || $this->shapes->mapComponentDefinition($ref) !== null;
    }

    /**
     * The `#/components/schemas/…` pointer a `$ref` names its component by. A reference into ANOTHER
     * document's components (`other.yaml#/components/schemas/Colours`) names the class that document's
     * schema is registered as — class names are one namespace across the documents of a run — so it
     * is registered here and read by its local pointer, as `scalarAliasDefinition()` reads one. Left to
     * the local reading, an array alias of another document was typed as a class no run writes.
     *
     * `$sourceFile` is the document the reference is written in; by default the one being read, else
     * the root document. Null when the reference names no component — or, read against such a default,
     * names none from there: a reader that knows no file only asks what kind of schema a reference
     * names, and a reference that is broken is reported where the documents are walked
     * (`scanExternalSchemaRefs()`), against the right file.
     */
    public function registeredComponentPointer(string $ref, ?string $sourceFile = null): ?string
    {
        $prefix = '#/components/schemas/';
        if (str_starts_with($ref, $prefix)) {
            return $ref;
        }

        try {
            $resolved = $this->documents->resolveExternalSchemaPointer($ref, $sourceFile ?? $this->run->extraction->constraintSourceFile ?? $this->run->rootSpecFile());
            $schemaName = $resolved === null ? null : SchemaNames::externalPointerSchemaName($resolved[1]);
            if ($resolved === null || $schemaName === null) {
                return null;
            }
            $this->registerExternalSchema(externalFile: $resolved[0], schemaName: $schemaName);
        } catch (RuntimeException $exception) {
            if ($sourceFile !== null) {
                throw $exception;
            }

            return null;
        }

        return $resolved[1];
    }

    /**
     * The `#/components/schemas/X` pointer a reference names its component by: a local one as written,
     * one into another document's components as the pointer its class is registered under
     * (`registeredComponentPointer()`); null when it names no component.
     *
     * A component the run has registered is read by its name, class names being one namespace across
     * the documents of a run. The reader does not know the file the reference is written in: a relative
     * `person.yml#/…` written in `common/contact.yml` resolved against the root document named a file
     * that does not define it, and stopped generation.
     */
    public function componentPointer(string $ref): ?string
    {
        $prefix = '#/components/schemas/';
        if (str_starts_with($ref, $prefix)) {
            return $ref;
        }
        $at = strpos($ref, $prefix);
        if ($at === false) {
            return null;
        }
        $schemaName = SchemaNames::externalPointerSchemaName(substr($ref, $at));
        $className = $schemaName === null ? null : SchemaNames::schemaClassName($schemaName);
        if ($className !== null && (array_key_exists($className, $this->run->dtoSchemas()) || array_key_exists($className, $this->run->enumSchemas()))) {
            return $prefix . $schemaName;
        }

        return $this->registeredComponentPointer($ref);
    }

    /**
     * The enum a discriminated schema's tag property is held to — written there or named by its `$ref` —
     * for the dispatch to list the mapping's values in that order.
     *
     * @param array<array-key, mixed> $schema
     */
    public function tagEnum(array $schema, string $tag): mixed
    {
        $property = is_array($schema['properties'] ?? null) ? $schema['properties'][$tag] ?? null : null;
        if (!is_array($property)) {
            return null;
        }
        if (array_key_exists('enum', $property)) {
            return $property['enum'];
        }

        return is_string($property['$ref'] ?? null) ? ($this->localComponentDefinition($property['$ref'])['enum'] ?? null) : null;
    }

    /**
     * The schema a `#/components/schemas/X` reference names, as the document wrote it — a reference
     * into another document's components read by its registered pointer (`componentPointer()`).
     *
     * @return array<string, mixed>|null
     */
    public function localComponentDefinition(string $ref): ?array
    {
        $prefix = '#/components/schemas/';
        $ref = $this->componentPointer($ref);
        if ($ref === null) {
            return null;
        }
        $className = SchemaNames::schemaClassName(substr($ref, strlen($prefix)));
        // The RAW schema: an enum component's registered form keeps its members, not its `nullable`.
        $definition = $this->run->rawSchemasByClass()[$className] ?? $this->run->dtoSchemas()[$className] ?? null;

        return is_array($definition) ? $definition : null;
    }

    /**
     * laravel-data: a list item that is a 3.0 nullable reference (`{$ref: X, nullable: true}`, marked
     * {@see SchemaNormalizer::HONOURED_NULLABLE} by the normalizer) as `{allOf: [{$ref: X}], nullable:
     * true}` — the spelling laravel-data holds as the decoded array, checked by the interpreter, so a
     * `null` item is accepted. As the bare reference it was a `#[DataCollectionOf(X)]`, which has no null
     * case (README.support-matrix). A 3.1 `{$ref, nullable}` carries no marker: no keyword, null refused.
     * A UNION target stays bare: its items have no `#[DataCollectionOf]` either way, and the bare
     * reference is the union's typed list; a list or a map target too.
     *
     * @param array<mixed> $items
     * @return array<mixed>|null
     */
    private function laravelDataHeldNullableReferenceItem(array $items): ?array
    {
        $ref = $items['$ref'] ?? null;
        // A 3.1 "X or null" item (`anyOf: [{$ref: X}, {type: null}]`) is marked the same way by the normalizer
        // and held the same way: it stayed the `#[DataCollectionOf]` 2.x wrote, its null refused, while the
        // 3.0 spelling of the same list took the null.
        if (($items[SchemaNormalizer::HONOURED_NULLABLE] ?? null) !== true || !is_string($ref)) {
            return null;
        }
        $target = $this->localComponentDefinition($ref);
        if (is_array($target) && !array_key_exists('properties', $target) && (is_array($target['oneOf'] ?? null) || is_array($target['anyOf'] ?? null))) {
            return null;
        }
        // A list or a map is no DTO: there is no `#[DataCollectionOf]` to escape, the bare reference is
        // typed as the container it names, a null item included. One registered after this class is
        // released before generation (`releaseLaravelDataHeldContainerItems()`).
        if ($this->namesAContainerComponent($ref)) {
            return null;
        }
        $wrapper = ['allOf' => [['$ref' => $items['$ref']]]];
        foreach ($items as $keyword => $value) {
            if ($keyword !== '$ref' && $keyword !== SchemaNormalizer::HONOURED_NULLABLE) {
                $wrapper[$keyword] = $value;
            }
        }

        return $wrapper;
    }

    /**
     * laravel-data: the list items below a property that are a 3.0 nullable reference, at any depth of
     * lists and inside the branches of a union, held wrapped (`laravelDataHeldNullableReferenceItem()`).
     * The other modes read the bare reference the normalizer writes — `{$ref: X, A}` for an item wrapped
     * as `{allOf: [{$ref: X}], A}` — and need nothing here.
     *
     * @param array<mixed> $schema
     * @return array<mixed>
     */
    private function withLaravelDataNullableReferenceItemsHeld(array $schema): array
    {
        foreach (['oneOf', 'anyOf'] as $keyword) {
            $members = $schema[$keyword] ?? null;
            if (!is_array($members) || !array_is_list($members)) {
                continue;
            }
            $schema[$keyword] = array_map(
                callback: fn(mixed $member): mixed => is_array($member) ? $this->withLaravelDataNullableReferenceItemsHeld($member) : $member,
                array: $members,
            );
        }
        $items = $schema['items'] ?? null;
        if (!is_array($items)) {
            return $schema;
        }
        $schema['items'] = $this->withLaravelDataNullableReferenceItemsHeld($this->laravelDataHeldNullableReferenceItem($items) ?? $items);

        return $schema;
    }

    /**
     * laravel-data: the properties of a schema with their 3.0 nullable reference list items held
     * (`withLaravelDataNullableReferenceItemsHeld()`). An `allOf` that wraps one union and constraints
     * reaches here as that union with them beside it (normalizer rule 7).
     *
     * @param array<string, mixed> $schemaDefinition
     * @return array<string, mixed>
     */
    private function withLaravelDataPropertiesHeld(array $schemaDefinition): array
    {
        $properties = $schemaDefinition['properties'] ?? null;
        if ($this->config->mode !== GenerateDtoCommand::ATTRIBUTE_MODE_LARAVEL_DATA || !is_array($properties)) {
            return $schemaDefinition;
        }
        $held = [];
        foreach ($properties as $name => $propertySchema) {
            $held[$name] = is_array($propertySchema) ? $this->withLaravelDataNullableReferenceItemsHeld($propertySchema) : $propertySchema;
        }
        $schemaDefinition['properties'] = $held;

        return $schemaDefinition;
    }

    /**
     * Registers a class the generator NAMES itself — an inline object below a property, the item class of
     * a list, a merged `allOf` — under `$className`, or under the first of `$className`2, 3, … that is
     * free or already holds the same schema, and returns the name it used. Two different schemas reach one
     * synthesized name where the document gives them no names of their own: two array members of one
     * union, each with inline object items (`<Owner><Property>Item`), or two `allOf` members declaring
     * one property as different inline objects. Generation stopped on the collision.
     *
     * @param array<string, mixed> $schemaDefinition
     */
    public function registerSynthesizedSchema(string $className, array $schemaDefinition, ?string $sourceFile): string
    {
        $stored = $this->storedForm(schemaDefinition: $schemaDefinition, sourceFile: $sourceFile);
        $isEnum = $this->enums->isEnumSchema($schemaDefinition);
        $candidate = $className;
        $suffix = 1;
        // A name another document holds is taken too, however alike the schemas: a class belongs to one
        // document (`registerSchema()` stops on a second one).
        while (
            array_key_exists($candidate, $this->run->dtoSchemas()) && $this->run->dtoSchemas()[$candidate] !== $stored
            || array_key_exists($candidate, $this->run->enumSchemas()) && !$isEnum
            || array_key_exists($candidate, $this->run->schemaSourceFiles()) && $this->run->schemaSourceFiles()[$candidate] !== $sourceFile
            || array_key_exists($candidate, $this->run->enumSourceFiles()) && $this->run->enumSourceFiles()[$candidate] !== $sourceFile
        ) {
            $suffix++;
            $candidate = $className . $suffix;
        }
        $this->registerSchema(className: $candidate, schemaDefinition: $schemaDefinition, sourceFile: $sourceFile);

        return $candidate;
    }

    /**
     * The schema as `registerSchema()` stores it, to compare a new one with what a name already holds.
     *
     * @param array<string, mixed> $schemaDefinition
     * @return array<string, mixed>
     */
    private function storedForm(array $schemaDefinition, ?string $sourceFile): array
    {
        $schemaDefinition = $this->withLaravelDataPropertiesHeld($schemaDefinition);
        if (($schemaDefinition['nullable'] ?? null) === true && is_array($schemaDefinition['type'] ?? null) && in_array('null', $schemaDefinition['type'], true)) {
            $schemaDefinition = array_diff_key($schemaDefinition, ['nullable' => true]);
        }
        if ($this->allOfUnionsHoisted) {
            $schemaDefinition = $this->withUnionMembersOfAllOfHoisted(schema: $schemaDefinition, sourceFile: $sourceFile);
        }
        if ($this->run->referencesNormalized()) {
            $schemaDefinition = $this->withNormalizedReferences($schemaDefinition, $sourceFile);
        }

        return $schemaDefinition;
    }

    /**
     * @param array<string, mixed> $schemaDefinition
     * @param string|null $componentName the schema's name in its document, for a component; null for a
     *                                   schema met inline, which has none
     */
    public function registerSchema(string $className, array $schemaDefinition, ?string $sourceFile, ?string $componentName = null): void
    {
        $this->run->assertRegistryTakes($className);
        $schemaDefinition = $this->withLaravelDataPropertiesHeld($schemaDefinition);
        // One spelling of "admits null": a `nullable: true` beside a `type` that lists `null` says nothing
        // more. Reached once with it (a reference whose target admits null is marked so at the property) and
        // once without, one class was two schemas and generation stopped on a name collision.
        if (($schemaDefinition['nullable'] ?? null) === true && is_array($schemaDefinition['type'] ?? null) && in_array('null', $schemaDefinition['type'], true)) {
            $schemaDefinition = array_diff_key($schemaDefinition, ['nullable' => true]);
        }
        $namespace = $this->placement->resolveNamespaceForSourceFile($sourceFile);
        $outputDirectory = $this->placement->resolveOutputDirectoryForSourceFile($sourceFile);
        if (in_array($this->config->mode, [GenerateDtoCommand::ATTRIBUTE_MODE_LARAVEL, GenerateDtoCommand::ATTRIBUTE_MODE_LARAVEL_DATA], true)) {
            $this->shapes->assertLaravelPropertyNamesAreUnambiguous($schemaDefinition);
        }
        $this->shapes->warnAboutPcreOnlyEscapes($schemaDefinition, $className);
        $this->shapes->warnAboutRequiredPropertiesWithDefault($schemaDefinition, $className);

        // Registries are keyed by generated class name. A different document is not the same
        // schema, even when its definition happens to look identical or its namespace is mapped.
        foreach ([$this->run->schemaSourceFiles(), $this->run->enumSourceFiles()] as $sources) {
            if (array_key_exists($className, $sources) && $sources[$className] !== $sourceFile) {
                $previousSource = $sources[$className] ?? 'the in-memory document';
                $nextSource = $sourceFile ?? 'the in-memory document';
                throw new RuntimeException(
                    message: 'Schema source collision for ' . $className . ': ' . $previousSource . ' and '
                    . $nextSource . '. Use distinct schema names; namespace mappings do not disambiguate the registry.',
                );
            }
        }

        // Keep the raw definition (including enums, which otherwise return early below) so a
        // referencing property can later read keywords declared on the target, e.g. `default`.
        $this->run->recordRawSchema(className: $className, schema: $schemaDefinition);

        $this->shapes->assertDeclaredTypesAreKnown($schemaDefinition, $className);

        // `deprecated` on the schema ITSELF, which until 2.15.33 reached nothing: the keyword was
        // honoured on a property and dropped on the class the property belonged to. An operation
        // marked deprecated stamps the same keyword onto the schemas it produces, so its request,
        // parameter and response classes carry the notice too.
        if (($schemaDefinition['deprecated'] ?? false) === true) {
            $this->run->markDeprecated(className: $className);
        }

        $this->enums->assertEnumMembersMatchDeclaredType($className, $schemaDefinition);

        if ($this->enums->isEnumSchema($schemaDefinition)) {
            $type = $this->enums->resolveEnumBackingType($schemaDefinition);
            /** @var array<int, string|int> $values */
            $values = $this->enums->enumClassSpelling($schemaDefinition)['enum'];
            $this->enums->registerEnum(
                enumName: $className,
                type: $type,
                values: $values,
                sourceFile: $sourceFile,
                varnames: EnumRegistry::extractEnumVarnames($schemaDefinition, $values),
                descriptions: EnumRegistry::extractEnumDescriptions($schemaDefinition, $values),
            );
            return;
        }

        if (array_key_exists($className, $this->run->enumSchemas())) {
            throw new RuntimeException(sprintf('Enum/DTO name collision for %s.', $className));
        }

        // Once the stored schemas are normalized (`inlineNullSchemaReferences()`), a schema registered
        // later — an inline object met again while rendering, or for the first time — is normalized
        // the same way, so the same schema compares equal and a new one is not left raw.
        if ($this->allOfUnionsHoisted) {
            $schemaDefinition = $this->withUnionMembersOfAllOfHoisted(schema: $schemaDefinition, sourceFile: $sourceFile);
        }
        if ($this->run->referencesNormalized()) {
            $schemaDefinition = $this->withNormalizedReferences($schemaDefinition, $sourceFile);
        }

        if (array_key_exists($className, $this->run->dtoSchemas())) {
            if ($this->run->dtoSchemas()[$className] !== $schemaDefinition) {
                throw new RuntimeException(sprintf('DTO schema name collision for %s.', $className));
            }

            if (($this->run->schemaNamespaces()[$className] ?? $namespace) !== $namespace) {
                throw new RuntimeException(sprintf('DTO schema namespace collision for %s.', $className));
            }
            return;
        }

        $this->run->registerDto(className: $className, schema: $schemaDefinition, sourceFile: $sourceFile, namespace: $namespace, outputDirectory: $outputDirectory);
        if ($componentName !== null) {
            $this->run->recordComponentName(className: $className, componentName: $componentName);
        }
        $this->collectDiscriminatorMetadata(className: $className, schemaDefinition: $schemaDefinition);
    }

    public function ensureSchemaRefRegistered(string $ref, ?string $currentSourceFile): void
    {
        $ref = $this->documents->stripDocumentSelfPrefix($ref);

        if (str_starts_with($ref, '#/components/schemas/')) {
            // A local pointer inside an external document addresses a sibling schema of THAT file,
            // not the root spec. Register it (and its own transitive refs) against the external
            // file so same-file children of a cross-file ref target are emitted too. Local pointers
            // of the root document are already handled by registerDocumentSchemas.
            if ($currentSourceFile !== null && $currentSourceFile !== $this->run->rootSpecFile()) {
                $schemaName = SchemaNames::externalPointerSchemaName($ref);
                if ($schemaName !== null) {
                    $this->registerExternalSchema(externalFile: $currentSourceFile, schemaName: $schemaName);
                }
            }

            return;
        }

        $resolved = $this->documents->resolveExternalSchemaPointer(ref: $ref, currentSourceFile: $currentSourceFile);
        if ($resolved === null) {
            return;
        }

        [$externalFile, $pointer] = $resolved;
        $schemaName = SchemaNames::externalPointerSchemaName($pointer);
        if ($schemaName === null) {
            // Deeper pointer (e.g. .../properties/id). A scalar target is inlined at type-resolution
            // time (see resolvePropertyType); nothing to register here, so we do NOT pull the whole
            // external document and its unrelated schema graph.
            return;
        }

        // Register only the referenced schema (plus its transitive refs), not every schema in the file.
        $this->registerExternalSchema(externalFile: $externalFile, schemaName: $schemaName);
    }

    /**
     * Register a single schema from an external document (plus its transitive refs), instead of
     * registering every schema declared in that file.
     */
    public function registerExternalSchema(string $externalFile, string $schemaName): void
    {
        $reference = $externalFile . '#/components/schemas/' . $schemaName;
        if (array_key_exists($reference, $this->registeredExternalSchemas)) {
            return;
        }
        $className = SchemaNames::schemaClassName($schemaName);

        $definition = $this->documents->externalSchemasOf($externalFile)[$schemaName] ?? null;
        if (!is_array($definition)) {
            // The pointer names a schema the external document does not define. Returning quietly
            // here is what made a typo invisible: the CALLER has already turned the reference into a
            // TYPE NAME, so the emitted class type-hints a class nobody generates. That output passes
            // `php -l` and autoloading and dies on the first request with
            // `must be of type …\Missing`. A reference that resolves to nothing is a broken document,
            // and the place to say so is here, not on a staging server.
            throw new RuntimeException(sprintf(
                'Referenced schema "%s" not found in %s. The reference resolves to a file that does '
                . 'not define it, so the generated code would name a class that is never emitted.',
                $schemaName,
                $externalFile,
            ));
        }

        // Mark before walking children so local and cross-document cycles terminate.
        $this->registeredExternalSchemas[$reference] = true;

        if ($this->shapes->namesExternalSchemaOfItsOwnName($definition, $schemaName)) {
            $aliasRef = $definition['$ref'];
            if (is_string($aliasRef)) {
                $this->ensureSchemaRefRegistered(ref: $aliasRef, currentSourceFile: $externalFile);
            }
            return;
        }

        $this->registerSchema(
            className: $className,
            schemaDefinition: $definition,
            sourceFile: $externalFile,
            componentName: $schemaName,
        );
        $this->scanExternalSchemaRefs(node: $definition, currentSourceFile: $externalFile);
    }

    /**
     * The definition behind a `$ref` when it names a scalar alias, otherwise null.
     *
     * A ref into another FILE is resolved too, the same way `resolveBinaryRefType()` does it: the
     * alias gets no class file either, so leaving an external one on class-name typing produced a
     * property typed with a class that is never written — a missing-class fatal instead of the
     * previous (useless but loadable) empty class.
     *
     * @return array<string, mixed>|null
     */
    public function scalarAliasDefinition(string $ref, ?string $currentSourceFile = null): ?array
    {
        $prefix = '#/components/schemas/';
        if (!str_starts_with($ref, $prefix)) {
            $resolvedExternal = $this->documents->resolveExternalSchemaPointer($ref, $currentSourceFile ?? $this->run->rootSpecFile());
            if ($resolvedExternal === null) {
                return null;
            }

            [$externalFile, $pointer] = $resolvedExternal;
            $externalSchemaName = SchemaNames::externalPointerSchemaName($pointer);
            if ($externalSchemaName !== null) {
                $this->registerExternalSchema(externalFile: $externalFile, schemaName: $externalSchemaName);
            }
            $ref = $pointer;

            if (!str_starts_with($ref, $prefix)) {
                return null;
            }
        }

        $definition = $this->run->dtoSchemas()[SchemaNames::schemaClassName(SchemaNames::componentNameInPointer($ref))] ?? null;

        return is_array($definition) && $this->isScalarAliasSchema($definition) ? $definition : null;
    }

    /**
     * `anyOf` / `oneOf` of a scalar alias and `{type: null}` — the OpenAPI 3.1 spelling of "this alias,
     * or null" — rewritten to `{$ref: Alias, nullable: true}`, the reference every reader below knows.
     * Left a union, a property was typed by the alias's class, which is never written (a value has no
     * class), and a component became an empty union interface: the runtime refused every string with
     * `Unsupported type`, laravel could not hydrate it, and laravel-data died on the constructor.
     * A union around an OBJECT is left alone: it is typed `?Obj` already.
     *
     * @param array<string, mixed> $schema
     * @return array<string, mixed>
     */
    private function nullableScalarAliasUnion(array $schema, ?string $sourceFile): array
    {
        if (array_key_exists('$ref', $schema)) {
            return $schema;
        }
        foreach (['anyOf', 'oneOf'] as $unionKey) {
            $branches = $schema[$unionKey] ?? null;
            if (!is_array($branches) || count($branches) !== 2) {
                continue;
            }
            $refs = array_values(array_filter($branches, fn(mixed $b): bool => SchemaBranches::isAnnotatedReference($this->schemaClassifier, $b)));
            $nulls = array_values(array_filter($branches, static fn(mixed $b): bool => is_array($b) && array_keys($b) === ['type'] && $b['type'] === 'null'));
            if (count($refs) !== 1 || count($nulls) !== 1) {
                continue;
            }
            $ref = $refs[0]['$ref'];
            if ($this->scalarAliasDefinition($ref, $sourceFile) === null) {
                continue;
            }
            $rest = [];
            foreach ($schema as $keyword => $value) {
                if ($keyword === $unionKey) {
                    continue;
                }
                // `nullable` beside the reference scopes everything beside it: an asserting keyword there —
                // `{anyOf: [{$ref: Count}, {type: null}], type: integer}`, where `type` refuses the null — would
                // be read as "or null" too, and null was accepted. Such a union stays as written.
                if (
                    !in_array($keyword, SchemaBranches::ALIAS_ANNOTATION_KEYWORDS, true)
                    && !in_array($keyword, SchemaBranches::NON_ASSERTING_KEYWORDS, true)
                    && !str_starts_with($keyword, 'x-')
                ) {
                    return $schema;
                }
                $rest[$keyword] = $value;
            }

            return ['$ref' => $ref, 'nullable' => true] + $rest;
        }

        return $schema;
    }

    /**
     * One property's schema with its reference normalized — see `withNormalizedReferences()`.
     *
     * @param array<string, mixed> $propertySchema
     * @return array<string, mixed>
     */
    private function normalizedPropertySchema(array $propertySchema, ?string $sourceFile): array
    {
        $propertySchema = $this->shapes->canonicalNullableRefContainers($propertySchema);
        $propertySchema = $this->nullableScalarAliasUnion(schema: $propertySchema, sourceFile: $sourceFile);
        $sourceFileBefore = $this->run->extraction->constraintSourceFile;
        $this->run->extraction->constraintSourceFile = $sourceFile ?? $sourceFileBefore;
        try {
            $propertySchema = $this->objectReferenceWithItsSiblings($propertySchema);
        } finally {
            $this->run->extraction->constraintSourceFile = $sourceFileBefore;
        }
        $ref = $propertySchema['$ref'] ?? null;
        // A `$ref` to a component that is itself `nullable: true` (3.0) admits null like the
        // component does; the flag lived on the target, where the property never looked.
        // A union component with a null branch, `oneOf: [A, B, {type: 'null'}]`, is the 3.1 way of
        // writing the same thing.
        // `allOf: [$ref Olive]` is Olive, its null included.
        $wrappedRef = $ref ?? $this->shapes->referenceOrSingleRefAllOf($propertySchema);
        if (
            is_string($wrappedRef)
            && !array_key_exists('nullable', $propertySchema)
            && $this->schemaClassifier->componentAdmitsNull($this->localComponentDefinition($wrappedRef) ?? [])
        ) {
            $propertySchema['nullable'] = true;
        }
        // The same for an array alias reached through other components or spelled
        // `type: [array, "null"]`: it is typed as the list, so its null has to arrive here.
        if (!array_key_exists('nullable', $propertySchema) && $this->arrayAliasAllowsNull($ref)) {
            $propertySchema['nullable'] = true;
        }
        if (!array_key_exists('nullable', $propertySchema) && $this->unionHasNullAdmittingRefBranch($propertySchema)) {
            $propertySchema['nullable'] = true;
        }
        // An inline `allOf` admits null where each member does — `allOf: [{properties: {}}, {type: [object,
        // null]}]` — and the class merged from it has to as well: yii3 refused the null, laravel and
        // laravel-data died on it (5.3.4).
        if (
            !is_string($wrappedRef)
            && !array_key_exists('nullable', $propertySchema)
            && is_array($propertySchema['allOf'] ?? null)
            && $this->schemaClassifier->componentAdmitsNull($propertySchema)
        ) {
            $propertySchema['nullable'] = true;
        }
        $alias = is_string($ref) ? $this->scalarAliasDefinition($ref, $sourceFile) : null;
        if ($alias === null || !in_array($alias['type'] ?? null, ['null', ['null']], true)) {
            return $propertySchema;
        }
        $inlined = [];
        foreach ($propertySchema as $keyword => $value) {
            if ($keyword !== '$ref') {
                $inlined[$keyword] = $value;
            }
        }

        return $inlined + $alias;
    }

    /**
     * The schema with its own properties normalized (`normalizedPropertySchema()`), and those of each
     * inline `allOf` branch, nested `allOf` included. A branch's properties are merged into the class
     * as written (`classSchemaWithInlineAllOfMerged()`), so a `$ref` there to a component admitting
     * null lost the null the same property outside the `allOf` got. A `$ref` branch is left alone:
     * it is a component, normalized as one.
     *
     * @param array<string, mixed> $schema
     * @return array<string, mixed>
     */
    private function withNormalizedMemberProperties(array $schema, ?string $sourceFile): array
    {
        if (is_array($schema['properties'] ?? null)) {
            $properties = [];
            foreach ($schema['properties'] as $name => $propertySchema) {
                $properties[$name] = is_array($propertySchema)
                    ? $this->normalizedPropertySchema(propertySchema: $propertySchema, sourceFile: $sourceFile)
                    : $propertySchema;
            }
            $schema['properties'] = $properties;
        }
        if (is_array($schema['allOf'] ?? null)) {
            $branches = [];
            foreach ($schema['allOf'] as $index => $branch) {
                $branches[$index] = is_array($branch) && !array_key_exists('$ref', $branch)
                    ? $this->withNormalizedMemberProperties(schema: $branch, sourceFile: $sourceFile)
                    : $branch;
            }
            $schema['allOf'] = $branches;
        }

        return $schema;
    }

    /**
     * The schema with each property's reference normalized: a nullable-reference union in a
     * container, the `nullable` of a referenced 3.0 component, a reference to the null schema
     * inlined. Idempotent — applied to its own result it changes nothing — which is what lets
     * `registerSchema()` compare a re-registration against the stored, already normalized copy.
     *
     * @param array<string, mixed> $schema
     * @return array<string, mixed>
     */
    public function withNormalizedReferences(array $schema, ?string $sourceFile): array
    {
        // A reader that takes no file — `arrayAliasAllowsNull()` — resolves a reference into another
        // document against the one being read, so the schema's own document is the one in effect.
        $sourceFileBefore = $this->run->extraction->constraintSourceFile;
        $this->run->extraction->constraintSourceFile = $sourceFile ?? $sourceFileBefore;
        try {
            return $this->withNormalizedMemberProperties(
                schema: $schema,
                sourceFile: $sourceFile,
            );
        } finally {
            $this->run->extraction->constraintSourceFile = $sourceFileBefore;
        }
    }

    /**
     * A component `allOf` member that is a union of objects — `{$ref: Plum}` where Plum is `oneOf: [Cat,
     * Dog]`, or an inline `{oneOf: […]}` — becomes that union written BESIDE the `allOf`: the object as a
     * whole must be one of the branches, and the class is built from the other members. Every mode
     * already reads a union there (`classLevelUnionsBesideAllOf()`).
     *
     * Left inside, the `$ref` was the parent class: runtime wrote `final class Sepia extends Plum`, a
     * class extending an INTERFACE, which PHP refuses at load — every request touching it a 500; laravel
     * and laravel-data merged the members into a class of the sibling's keys alone, so a payload of no
     * branch, or of both, was accepted and a branch's key dropped.
     *
     * Hoisted only where nothing is lost: one union per keyword, the keyword not already written beside
     * the `allOf`, every branch an object; a union from another file only when its branches are bare
     * references, which are rebased onto the class name. Anything else stays a member — and is still
     * never extended (`refClassNamesToExtend()`).
     */
    public function hoistUnionMembersOfComponentAllOf(): void
    {
        foreach ($this->run->dtoSchemas() as $className => $schema) {
            $this->run->replaceDtoSchema(className: $className, schema: $this->withUnionMembersOfAllOfHoisted(
                schema: $schema,
                sourceFile: $this->shapes->getSchemaSourceFile($className),
            ));
        }
        // From here on every registration is hoisted on the way in — see `registerSchema()`: an inline
        // object expanded later (`{f: {allOf: [{$ref: One}, {oneOf: […]}]}}`) is the same class as the
        // component written so, and kept its union inside the `allOf` — the keys only its branches
        // name were never declared, dropped on hydration, and the class refused `{"a": 1, "x": 1}`.
        $this->allOfUnionsHoisted = true;
    }

    /**
     * One schema with its `allOf` union members written beside the `allOf` — see
     * `hoistUnionMembersOfComponentAllOf()`; the schema itself when none can move.
     *
     * @param array<mixed> $schema
     * @return array<mixed>
     */
    private function withUnionMembersOfAllOfHoisted(array $schema, ?string $sourceFile): array
    {
        $allOf = $schema['allOf'] ?? null;
        if (!is_array($allOf) || !array_is_list($allOf)) {
            return $schema;
        }
        $kept = [];
        $hoisted = [];
        foreach ($allOf as $member) {
            $union = is_array($member) ? $this->allOfMemberUnion(member: $member, sourceFile: $sourceFile) : null;
            if ($union === null || array_key_exists($union['keyword'], $schema) || array_key_exists($union['keyword'], $hoisted)) {
                $kept[] = $member;

                continue;
            }
            $hoisted[$union['keyword']] = $union['branches'];
            if ($union['remainder'] !== []) {
                $kept[] = $union['remainder'];
            }
        }
        if ($hoisted === []) {
            return $schema;
        }
        // An `allOf` left with no member still makes the schema a class (`rendersAsUnion()`), and the
        // union beside it judges an object.
        $schema['allOf'] = $kept === [] ? [['type' => 'object']] : $kept;

        return [...$schema, ...$hoisted];
    }

    /**
     * The union an `allOf` member stands for — see `hoistUnionMembersOfComponentAllOf()` — with what is
     * left of an inline member once its union is taken out (its discriminator goes with the union).
     * Null when the member is no union of objects that can move.
     *
     * @param array<mixed> $member
     * @return array{keyword: string, branches: list<mixed>, remainder: array<mixed>}|null
     */
    private function allOfMemberUnion(array $member, ?string $sourceFile): ?array
    {
        $ref = $member['$ref'] ?? null;
        if (is_string($ref)) {
            if (array_diff(array_keys($member), ['$ref', 'description', 'title']) !== []) {
                return null;
            }
            $targetClass = $this->schemaRefToClassName(ref: $ref, currentSourceFile: $sourceFile);
            $target = $this->run->dtoSchemas()[$targetClass] ?? null;
            if (!is_array($target) || !$this->shapes->rendersAsUnion($target) || $this->isScalarAliasSchema($target)) {
                return null;
            }
            $targetSourceFile = $this->shapes->getSchemaSourceFile($targetClass);
            $union = $this->allOfMemberUnion(member: $target, sourceFile: $targetSourceFile);
            // The component is the union and nothing else: keywords of its own would be lost on the move.
            if ($union === null) {
                return null;
            }
            foreach (array_keys($union['remainder']) as $keyword) {
                if (!in_array($keyword, ['type', 'example', 'examples', 'externalDocs', 'deprecated'], true) && !str_starts_with((string)$keyword, 'x-')) {
                    return null;
                }
            }
            if ($targetSourceFile === $sourceFile) {
                return [...$union, 'remainder' => []];
            }
            $rebased = [];
            foreach ($union['branches'] as $branch) {
                $branchRef = is_array($branch) ? $branch['$ref'] ?? null : null;
                if (!is_string($branchRef) || count($branch) !== 1) {
                    return null;
                }
                $rebased[] = ['$ref' => '#/components/schemas/' . $this->schemaRefToClassName(
                    ref: $branchRef,
                    currentSourceFile: $targetSourceFile,
                )];
            }

            return ['keyword' => $union['keyword'], 'branches' => $rebased, 'remainder' => []];
        }

        /** @var array<string, mixed> $member */
        if (!$this->shapes->rendersAsUnion($member)) {
            return null;
        }
        $keywords = array_values(array_filter(
            array: ['oneOf', 'anyOf'],
            callback: static fn(string $keyword): bool => is_array($member[$keyword] ?? null),
        ));
        if (count($keywords) !== 1 || !array_is_list($member[$keywords[0]]) || $member[$keywords[0]] === []) {
            return null;
        }
        // An `unevaluated*` beside the union reads what the union evaluated: moved apart, it was left a
        // member of its own that evaluates nothing and refused every key.
        if (array_key_exists('unevaluatedProperties', $member) || array_key_exists('unevaluatedItems', $member)) {
            return null;
        }
        foreach ($member[$keywords[0]] as $branch) {
            if (!is_array($branch) || !$this->shapesAnObject($branch)) {
                return null;
            }
        }
        $remainder = [];
        foreach ($member as $keyword => $value) {
            if (!in_array($keyword, [$keywords[0], 'discriminator', 'description', 'title'], true)) {
                $remainder[$keyword] = $value;
            }
        }

        return ['keyword' => $keywords[0], 'branches' => $member[$keywords[0]], 'remainder' => $remainder];
    }

    /**
     * `objectReferenceWithItsSiblings()` over every component's properties, BEFORE the inline objects
     * are expanded into classes of their own: the `allOf` it writes is one of them.
     */
    public function mergeObjectReferenceSiblings(): void
    {
        foreach ($this->run->dtoSchemas() as $className => $schema) {
            // Read against the document that declares the class: a reference into a third document is
            // relative to it, not to the root one (`objectReferenceWithItsSiblings()` resolves it).
            $this->run->replaceDtoSchema(className: $className, schema: $this->shapes->withConstraintSourceOf(
                className: $className,
                extraction: fn(): array => $this->componentWithObjectReferenceSiblings($schema),
            ));
        }
    }

    /**
     * One component with `objectReferenceWithItsSiblings()` applied — see `mergeObjectReferenceSiblings()`.
     *
     * @param array<string, mixed> $schema
     * @return array<string, mixed>
     */
    private function componentWithObjectReferenceSiblings(array $schema): array
    {
        // The component's own top as well: `Badge: {$ref: Plate, properties: {label: …}, required: [label]}`
        // registered the keys beside the reference alone — no `Plate`, its properties neither declared nor
        // checked — where the same schema written as a union member or a property built the class that
        // extends `Plate`.
        $schema = $this->objectReferenceWithItsSiblings($schema);
        $schema = $this->propertiesWithObjectReferenceSiblings($schema, depth: 0);
        // A union component's branches are value positions too: `Mix: {oneOf: [{type: string},
        // {$ref: Base, properties: {hue: …}}]}` typed the second branch as the bare `Base`, and the
        // `hue` its `required` insists on was dropped on the way in — every valid object refused.
        // An `allOf` fragment's properties are the component's own: `Beige: {allOf: [{properties:
        // {raven: {$ref: Ochre, properties: {puffin: …}}}}]}` typed `raven` as the bare `Ochre`.
        foreach (['anyOf', 'oneOf'] as $keyword) {
            $branches = $schema[$keyword] ?? null;
            if (!is_array($branches) || !array_is_list($branches)) {
                continue;
            }
            $rewritten = [];
            foreach ($branches as $branch) {
                $rewritten[] = is_array($branch) ? $this->objectReferencesWithTheirSiblings($branch) : $branch;
            }
            $schema[$keyword] = $rewritten;
        }
        if (is_array($schema['allOf'] ?? null) && array_is_list($schema['allOf'])) {
            $schema['allOf'] = $this->allOfFragmentsWithObjectReferenceSiblings($schema['allOf'], depth: 0);
        }
        // So are the items of an array alias and the values of a map component: `Ring: {type:
        // array, items: {$ref: Circle, properties: {tail: …}}}` kept the bare `Circle` as its item,
        // where the same list written inline on a property judged both sides — `tail` went
        // unchecked and was dropped on the way through, and as a union branch the alias kept the
        // siblings only, so the target's own properties went unchecked instead.
        if ($this->shapes->isArrayAliasSchema($schema) && is_array($schema['items'] ?? null)) {
            $schema['items'] = $this->objectReferencesWithTheirSiblings($schema['items'], depth: 1);
        }
        if ($this->shapes->isMapLikeObjectSchema($schema) && is_array($schema['additionalProperties'] ?? null)) {
            $schema['additionalProperties'] = $this->objectReferencesWithTheirSiblings($schema['additionalProperties'], depth: 1);
        }
        return $schema;
    }

    /**
     * `objectReferencesWithTheirSiblings()` over every property of a schema.
     *
     * @param array<mixed> $schema
     * @return array<mixed>
     */
    private function propertiesWithObjectReferenceSiblings(array $schema, int $depth): array
    {
        if (!is_array($schema['properties'] ?? null) || array_is_list($schema['properties'])) {
            return $schema;
        }
        $properties = [];
        foreach ($schema['properties'] as $name => $propertySchema) {
            $properties[$name] = is_array($propertySchema)
                ? $this->objectReferencesWithTheirSiblings($propertySchema, $depth)
                : $propertySchema;
        }
        $schema['properties'] = $properties;

        return $schema;
    }

    /**
     * `objectReferenceWithItsSiblings()` at the property and at every place inside it that holds a
     * schema of its own value: the items of a list, the values of a map, a branch of a union. Applied
     * at the property alone, `items: {$ref: Inner, properties: {foo: …}}` kept the bare `Inner`: a
     * wrong `foo` passed, a valid one was dropped on the way through, and a `required: [foo]` beside
     * it refused every map value, judged against the `Inner` that had dropped `foo`.
     *
     * @param array<string, mixed> $schema
     * @return array<string, mixed>
     */
    public function objectReferencesWithTheirSiblings(array $schema, int $depth = 0): array
    {
        $schema = $this->objectReferenceWithItsSiblings($schema);
        if ($depth > 32) {
            return $schema;
        }
        // The properties of an inline object one level down are properties all the same: below
        // `box: {type: object, properties: {owl: {$ref: Base, properties: {bee: …}}}}` the owl was
        // typed by a merged class that was never registered, so never written.
        /** @var array<string, mixed> $schema */
        $schema = $this->propertiesWithObjectReferenceSiblings($schema, $depth + 1);
        foreach (['items', 'additionalProperties'] as $keyword) {
            if (is_array($schema[$keyword] ?? null)) {
                $schema[$keyword] = $this->objectReferencesWithTheirSiblings($schema[$keyword], $depth + 1);
            }
        }
        // An `allOf` fragment's properties merge into the object it builds: left out, a property
        // declared in a fragment kept the bare `$ref` while the same property declared directly got
        // the merged class, and the keys beside the `$ref` were dropped and checked nowhere.
        foreach (['prefixItems', 'anyOf', 'oneOf'] as $keyword) {
            $branches = $schema[$keyword] ?? null;
            if (!is_array($branches) || !array_is_list($branches)) {
                continue;
            }
            $rewritten = [];
            foreach ($branches as $branch) {
                $rewritten[] = is_array($branch) ? $this->objectReferencesWithTheirSiblings($branch, $depth + 1) : $branch;
            }
            $schema[$keyword] = $rewritten;
        }
        if (is_array($schema['allOf'] ?? null) && array_is_list($schema['allOf'])) {
            $schema['allOf'] = $this->allOfFragmentsWithObjectReferenceSiblings($schema['allOf'], $depth + 1);
        }

        return $schema;
    }

    /**
     * `objectReferencesWithTheirSiblings()` over the fragments of an `allOf`: a fragment's properties
     * are the properties of the object the `allOf` builds. Left out, `allOf: [{properties: {raven:
     * {$ref: Ochre, properties: {puffin: …}}}}]` typed `raven` as the bare `Ochre` — `puffin` was
     * dropped on the way in and checked nowhere — where the same property declared directly got the
     * merged class. A fragment that is itself `{$ref: Ochre, properties: {puffin: …}}` becomes the two
     * fragments `{$ref: Ochre}` and `{properties: {puffin: …}}` side by side: nested one `allOf`
     * deeper, both the target's keys and the ones beside it were dropped.
     *
     * @param list<mixed> $fragments
     * @return list<mixed>
     */
    private function allOfFragmentsWithObjectReferenceSiblings(array $fragments, int $depth): array
    {
        $rewritten = [];
        foreach ($fragments as $fragment) {
            if (!is_array($fragment)) {
                $rewritten[] = $fragment;
                continue;
            }
            $wasReference = array_key_exists('$ref', $fragment);
            $fragment = $this->objectReferencesWithTheirSiblings($fragment, $depth);
            $inner = $fragment['allOf'] ?? null;
            // Spliced only when what stays on top beside the new `allOf` is pure annotation: an
            // `unevaluated*` has to see both halves together, and a `nullable` or `default` means
            // something to the fragment as a whole — those keep their own scope.
            $annotations = ['allOf', 'description', 'title', 'example', 'examples', 'deprecated', 'externalDocs', '$comment'];
            $onTop = array_diff(array_keys($fragment), $annotations);
            if ($wasReference && $onTop === [] && is_array($inner) && array_is_list($inner)) {
                foreach ($inner as $innerFragment) {
                    $rewritten[] = $innerFragment;
                }
                continue;
            }
            // An inline fragment that is an `allOf` itself — `{type: object, allOf: [{properties: {kiwi}}]}`
            // — is its keywords and its fragments side by side, one level up: every reader of a class's
            // `allOf` looks at its fragments' own `properties` and `required`, so a nested one built a
            // class with no properties that took any object. The fragments below were spliced already
            // (the recursion above runs first), so any depth arrives flat. `unevaluated*` reads what the
            // fragments evaluated together and keeps its scope, as above.
            if (
                !$wasReference
                && !array_key_exists('$ref', $fragment)
                && is_array($inner)
                && array_is_list($inner)
                && !array_key_exists('unevaluatedProperties', $fragment)
                && !array_key_exists('unevaluatedItems', $fragment)
                // `{allOf: [{$ref: X}], nullable: true}` is "X, or null" (the 3.0 idiom, README.validation):
                // its `nullable` scopes the wrapper. Spliced, it became the fragment `{nullable: true}` beside
                // X — "X and anything" — and the null both sides of the outer `allOf` admit was refused.
                && !array_key_exists('nullable', $fragment)
                && !array_key_exists(SchemaNormalizer::HONOURED_NULLABLE, $fragment)
            ) {
                $own = [];
                foreach ($fragment as $keyword => $value) {
                    if ($keyword !== 'allOf') {
                        $own[$keyword] = $value;
                    }
                }
                if ($onTop !== []) {
                    $rewritten[] = $own;
                }
                foreach ($inner as $innerFragment) {
                    $rewritten[] = $innerFragment;
                }
                continue;
            }
            $rewritten[] = $fragment;
        }

        return $rewritten;
    }

    /**
     * A `$ref` into another document's components that names a MAP, an ARRAY ALIAS or an ALIAS of
     * another component there is read by the local pointer its class is registered under — what a
     * reference of the root document to such a component is, so it is typed and redirected the same
     * way. A map component is typed as the map wherever a local reference names it; named across files,
     * it stayed its class, which symfony and yii3 never checked the values of: `{"k": 1}` passed a map
     * of strings. An alias (`Ring: {$ref: Circle}` in the other document) was typed as the class `Ring`,
     * which is never written.
     */
    public function localizeExternalValueComponentReferences(): void
    {
        foreach ($this->run->dtoSchemas() as $className => $schema) {
            $this->run->extraction->constraintSourceFile = $this->shapes->getSchemaSourceFile($className);
            try {
                $this->run->replaceDtoSchema(className: $className, schema: $this->withExternalValueComponentsLocalized($schema));
            } finally {
                $this->run->extraction->constraintSourceFile = null;
            }
        }
    }

    private function withExternalValueComponentsLocalized(mixed $node): mixed
    {
        if (!is_array($node)) {
            return $node;
        }

        $ref = $node['$ref'] ?? null;
        $prefix = '#/components/schemas/';
        if (is_string($ref) && !str_starts_with($ref, $prefix) && str_contains($ref, $prefix)) {
            $pointer = $this->registeredComponentPointer($ref);
            $definition = $pointer === null ? null : $this->shapes->localSchemaDefinitionForRef($pointer);
            if (
                $pointer !== null
                && $definition !== null
                && (
                    $this->shapes->mapComponentDefinition($pointer) !== null
                    || $this->arrayAliasDefinition($pointer) !== null
                    || $this->isAliasComponent($definition)
                )
            ) {
                $node['$ref'] = $pointer;
            }
        }

        $localized = [];
        foreach ($node as $key => $value) {
            if (in_array($key, SchemaNormalizer::DATA_VALUED_KEYWORDS, true)) {
                $localized[$key] = $value;
            } elseif (in_array($key, ['properties', 'patternProperties', 'dependentSchemas', '$defs'], true) && is_array($value)) {
                // Keyed by names, which may spell a data keyword: `properties: {default: {$ref: …}}`.
                $localized[$key] = array_map($this->withExternalValueComponentsLocalized(...), $value);
            } else {
                $localized[$key] = $this->withExternalValueComponentsLocalized($value);
            }
        }

        return $localized;
    }

    /**
     * Whether a component only names another one — `X: {$ref: Y}`, annotations or a `nullable` beside it
     * (`SchemaClassifier::aliasTarget()`) — and so gets no class of its own: the normalizer has written
     * every reference to it as the end of its chain (rule 5). Followed to that end: a chain that loops
     * or names nothing is no alias, and its component keeps the class it always had.
     *
     * @param array<array-key, mixed> $definition
     */
    public function isAliasComponent(array $definition): bool
    {
        $visited = [];
        $ref = $this->schemaClassifier->aliasTarget($definition);
        if ($ref === null) {
            return false;
        }
        while (is_string($ref) && !in_array($ref, $visited, true) && count($visited) < 64) {
            $visited[] = $ref;
            $target = $this->localComponentDefinition($ref);
            if ($target === null) {
                return false;
            }
            $ref = $this->schemaClassifier->aliasTarget($target);
        }

        return $ref === null;
    }

    /**
     * A component that is an `allOf` around one union of values, with members that only constrain —
     * `{allOf: [{anyOf: [<map>, {type: integer}]}]}`, `{allOf: [{anyOf: [string, integer]}, {maxProperties:
     * 3}]}` — is that union with the keywords beside it (`allOfWrappedUnionWithSiblings()`), and so the
     * value alias the union is. The same `allOf` written as a value (a property, an item, a map value, a
     * union member) is that union already — normalizer rule 7, which leaves a component's top alone; as a component it was merged into a class of no properties: a number was refused as no object,
     * a map accepted unchecked and written back `{}`.
     *
     * Only a union that IS a value is unwrapped here; an `allOf` around a union of classes keeps the
     * class it always had.
     */
    public function foldAllOfWrappedValueUnionComponents(): void
    {
        foreach ($this->run->dtoSchemas() as $className => $schema) {
            if (!is_array($schema['allOf'] ?? null)) {
                continue;
            }
            $merged = $this->shapes->allOfWrappedUnionWithSiblings($schema);
            if ($merged === null || !$this->isScalarAliasSchema($merged)) {
                continue;
            }
            /** @var array<string, mixed> $merged */
            $this->run->replaceDtoSchema(className: $className, schema: $merged);
        }
    }

    /**
     * laravel-data: an item held by `laravelDataHeldNullableReferenceItem()` before the component it names
     * was registered, back to the bare reference the normalizer wrote, where that component turned out a
     * list or a map — typed as that container, as every other mode types it.
     */
    public function releaseLaravelDataHeldContainerItems(): void
    {
        if ($this->config->mode !== GenerateDtoCommand::ATTRIBUTE_MODE_LARAVEL_DATA) {
            return;
        }
        foreach ($this->run->dtoSchemas() as $className => $schema) {
            $properties = $schema['properties'] ?? null;
            if (!is_array($properties)) {
                continue;
            }
            $released = [];
            foreach ($properties as $name => $propertySchema) {
                $released[$name] = is_array($propertySchema) ? $this->withHeldContainerItemsReleased($propertySchema) : $propertySchema;
            }
            $schema['properties'] = $released;
            $this->run->replaceDtoSchema(className: $className, schema: $schema);
        }
    }

    /**
     * See `releaseLaravelDataHeldContainerItems()`; the walk of `withLaravelDataNullableReferenceItemsHeld()`.
     *
     * @param array<mixed> $schema
     * @return array<mixed>
     */
    private function withHeldContainerItemsReleased(array $schema): array
    {
        foreach (['oneOf', 'anyOf'] as $keyword) {
            $members = $schema[$keyword] ?? null;
            if (is_array($members) && array_is_list($members)) {
                $schema[$keyword] = array_map(
                    callback: fn(mixed $member): mixed => is_array($member) ? $this->withHeldContainerItemsReleased($member) : $member,
                    array: $members,
                );
            }
        }
        $items = $schema['items'] ?? null;
        if (!is_array($items)) {
            return $schema;
        }
        $ref = $this->schemaClassifier->wrappedReference($items);
        if ($ref !== null && ($items['nullable'] ?? null) === true && count($items['allOf'] ?? []) === 1 && $this->namesAContainerComponent($ref)) {
            $bare = ['$ref' => $ref];
            foreach ($items as $keyword => $value) {
                if ($keyword !== 'allOf') {
                    $bare[$keyword] = $value;
                }
            }
            $items = $bare + [SchemaNormalizer::HONOURED_NULLABLE => true];
        }
        $schema['items'] = $this->withHeldContainerItemsReleased($items);

        return $schema;
    }

    /**
     * Every local `$ref` seen while resolving types has to have named a schema that exists.
     *
     * Asked at the END, and that timing is the whole design: schemas are registered both up front
     * (the document's own `components.schemas`) and DURING rendering — an inline object is extracted
     * into its own schema, a discriminator variant is synthesised — so a reference resolved early may
     * name a class that only appears later. Checking at resolution time reports 68 false positives on
     * this repository's own corpus; checking once at the end reports none.
     *
     * The silence this replaces: `$ref: '#/components/schemas/Missing'` reported
     * `[OK] Generated 1 DTO class(es)`, emitted `private readonly Missing $thing`, generated no such
     * class, and the result passed `php -l` and autoloading before dying at the first construction
     * with `must be of type …\Missing`. Generation is the only moment where the document and the code
     * are both in hand.
     *
     * Enums count as resolved: a `$ref` to an enum schema names a generated enum, not a DTO.
     */
    public function assertEveryLocalReferenceResolved(): void
    {
        $unresolved = [];
        foreach ($this->localSchemaReferences as $className => $ref) {
            if (
                array_key_exists($className, $this->run->dtoSchemas())
                || array_key_exists($className, $this->run->enumSchemas())
            ) {
                continue;
            }

            $unresolved[] = sprintf('%s (would name class "%s")', $ref, $className);
        }
        // A schema of another document is registered as it is reached, so it is there — but an array
        // alias is written as no class: one of another document was typed as one, and generation
        // reported success. (A scalar alias is named here by readers that never write the name, and
        // is inlined where a type is written — see `scalarAliasDefinition()`.)
        foreach ($this->externalSchemaReferences as $className => $ref) {
            $definition = $this->run->dtoSchemas()[$className] ?? null;
            if (
                array_key_exists($className, $this->run->enumSchemas())
                || (is_array($definition) && !$this->isArrayAliasComponent($definition))
            ) {
                continue;
            }

            $unresolved[] = sprintf('%s (would name class "%s", which is never written)', $this->documents->writtenReference($ref), $className);
        }

        if ($unresolved === []) {
            return;
        }

        sort($unresolved);

        throw new RuntimeException(sprintf(
            'Unresolvable reference%s: the document declares no such schema, so the generated code '
            . 'would name a class that is never emitted. %s',
            count($unresolved) === 1 ? '' : 's',
            implode('; ', $unresolved),
        ));
    }
}
