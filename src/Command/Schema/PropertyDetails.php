<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Command\Schema;

use DateTimeImmutable;
use Exception;
use OpenapiPhpDtoGenerator\Command\Emit\PhpEmission;
use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Command\Generation\DocumentLoader;
use OpenapiPhpDtoGenerator\Command\Generation\DocumentValues;
use OpenapiPhpDtoGenerator\Command\Generation\GenerationConfig;
use OpenapiPhpDtoGenerator\Command\Generation\GenerationRun;
use OpenapiPhpDtoGenerator\Schema\SchemaClassifier;
use OpenapiPhpDtoGenerator\Service\DtoSchemaKeywords;
use RuntimeException;
use stdClass;

/**
 * Everything about a property besides its PHP type: the docblock type of a nested container, the
 * temporal format of a value, item or union branch, its default (read from the schema or a referenced
 * one, and rendered as PHP), description and example; how restated properties merge (`allOf`, a
 * subclass narrowing its parent) and how property and member names avoid each other.
 *
 * Made per run with the run's config, state and schema services (`DtoGenerator::beginRun()`).
 *
 * @phpstan-import-type SchemaProperty from GenerateDtoCommand
 *
 * @internal
 */
final class PropertyDetails
{
    /**
     * The recursion budget for a nested container's declared type, and — read as an equality — the
     * marker for the FIRST hop below the property. That hop is the one the deserializer hydrates, so
     * it is the one allowed to name a DTO; every hop under it counts down and stays `mixed`.
     */
    private const int NESTED_CONTAINER_DOC_DEPTH = 8;

    /**
     * Numeric bounds two `allOf` restatements of one property can meet in by taking the stricter
     * value — see `mergeRestatedConstraints()`.
     *
     * @var list<string>
     */
    private const array LOWER_BOUND_KEYWORDS = ['minLength', 'minimum', 'exclusiveMinimum', 'minItems', 'minProperties', 'minContains'];

    /** @var list<string> */
    private const array UPPER_BOUND_KEYWORDS = ['maxLength', 'maximum', 'exclusiveMaximum', 'maxItems', 'maxProperties', 'maxContains'];

    public function __construct(
        private readonly GenerationConfig $config,
        private readonly GenerationRun $run,
        private readonly DocumentLoader $documents,
        private readonly EnumRegistry $enums,
        private readonly SchemaShapes $shapes,
        private readonly SchemaRegistry $registry,
        private readonly UnionModel $unions,
        private readonly NestedContainerValidation $nested,
        private readonly ConstraintExtractor $constraints,
        private readonly SchemaClassifier $schemaClassifier,
    ) {
    }

    /**
     * A schema's `required` is a list of property NAMES, and anything else is a typo worth stopping for.
     *
     * `foreach` over a non-array in PHP does nothing at all, so `required: "s"` — one missing pair of
     * brackets, and YAML invites it — produced a class where `s` was OPTIONAL. The document said the
     * field must be sent, the emitted constructor said it need not be, and nothing anywhere said the
     * two disagreed. `required: true` is the same slip made by someone thinking of a Parameter Object,
     * where `required` IS a boolean.
     *
     * The empty list stays legal: a schema may declare `required: []`, and documents do.
     *
     * Only a SCHEMA's `required` reaches here. The Parameter and Header Objects have their own
     * boolean field of that name, read elsewhere, and it is untouched by this.
     */
    public function assertSchemaRequiredIsAListOfNames(mixed $required, string $ownerClassName): void
    {
        if (!is_array($required)) {
            throw new RuntimeException(sprintf(
                'Schema "%s" declares `required` as %s; it must be a list of property names. A bare '
                . '"name" is read as no requirement at all, which silently makes the property optional.',
                $ownerClassName,
                get_debug_type($required),
            ));
        }

        foreach ($required as $name) {
            // `int` belongs here as much as `string`: a property NAMED with digits (`"1": {...}`)
            // comes back from a YAML or JSON parser as an integer key, and the document listing it
            // under `required` is equally integer. That shape is supported and tested — measured the
            // moment this check refused it. What is left to reject is a value that cannot name a
            // property at all: a boolean, a null, a nested structure.
            if (is_string($name) || is_int($name)) {
                continue;
            }

            throw new RuntimeException(sprintf(
                'Schema "%s" lists %s in `required`; every entry must name a property.',
                $ownerClassName,
                get_debug_type($name),
            ));
        }
    }

    /**
     * A property schema with the aliases it names inlined — a free-form object, a scalar alias (as the
     * property, an item, a union branch or a map value), an array alias behind `allOf` — which is the
     * schema the property is typed by. `extractProperties()` and the nested-class pre-pass both read it:
     * a class the inlined schema synthesizes (the value class of a map component a property names) was
     * registered only while rendering, after the classes to write had been listed, so it was named in
     * the code and never written.
     *
     * @param array<string, mixed> $propertySchema
     * @return array<string, mixed>
     */
    public function withAliasesInlined(array $propertySchema, string $ownerClassName): array
    {
        $propertySchema = $this->unions->withoutNullTheReferenceRefuses($propertySchema);
        $propertySchema = $this->unions->inlineFreeFormObjectRef($propertySchema);
        $propertySchema = $this->unions->inlineSharedMemberUnionRef($propertySchema);
        // The alias the property names is on the path its branches are inlined along: one naming itself
        // further down stays the reference there.
        $aliasPath = [];
        $ref = $this->shapes->referenceOrSingleRefAllOf($propertySchema);
        $propertySchema = $this->unions->inlineScalarAliasRef($propertySchema, $ownerClassName);
        if ($ref !== null && !array_key_exists('$ref', $propertySchema)) {
            $aliasPath[] = $ref;
        }
        if (is_array($propertySchema['items'] ?? null)) {
            // An `items: {$ref: Alias}` names the same alias one level down.
            $propertySchema['items'] = $this->unions->inlineScalarAliasRef($propertySchema['items'], $ownerClassName);
        }

        return $this->unions->inlineScalarAliasBranches(propertySchema: $propertySchema, ownerClassName: $ownerClassName, aliasPath: $aliasPath);
    }

    /**
     * The type the values of a schema with no `type` name: `{const: tint}` admits the string `tint` and
     * nothing else, so the property is a `string`, as a typeless `enum` of strings is a string enum. It was
     * `mixed`, the one declaration that says nothing. The same holds for the `enum` no enum class can carry
     * — booleans and fractions, which is also how a 3.1 `const: true` or `const: 0.5` arrives here
     * ({@see SchemaNormalizer}). Values of different kinds, a `null` among them, a list or an object leave
     * the property untyped; so do an integer alone and, in yii3, any non-string value (below).
     *
     * @param array<string, mixed> $schema
     */
    public function typeOfTypelessValues(array $schema): ?string
    {
        if (array_key_exists('const', $schema)) {
            $values = [$schema['const']];
        } elseif (is_array($schema['enum'] ?? null) && $schema['enum'] !== []) {
            $values = $schema['enum'];
        } else {
            return null;
        }

        $types = array_values(array_unique(array_map(
            callback: static fn(mixed $value): ?string => match (true) {
                is_string($value) => 'string',
                is_int($value), is_float($value) => is_int($value) ? 'integer' : 'number',
                is_bool($value) => 'boolean',
                default => null,
            },
            array: array_values($values),
        )));
        if (in_array(null, $types, true)) {
            return null;
        }
        sort($types);
        // An integer alone stays untyped: `const: 1` admits the JSON `1.0` (2020-12 §6.1.1), and the
        // Symfony serializer refuses a float for an `int` property before any constraint runs. Beside a
        // fraction it is a `float`, which takes both.
        $type = match (true) {
            $types === ['integer', 'number'] => 'number',
            $types === ['integer'] => null,
            count($types) === 1 => $types[0],
            default => null,
        };

        // The yii3 hydrator casts a value to the property's scalar type before any rule runs: typed
        // `int`, `"4"` arrives as `4` and meets `const: 4` (README.support-matrix, "a numeric string for
        // `type: integer`"). Untyped, the value is held as sent and refused. A string type casts nothing.
        if ($type !== 'string' && $this->config->mode === GenerateDtoCommand::ATTRIBUTE_MODE_YII3) {
            return null;
        }

        return $type;
    }

    public function resolveSingleParentClassName(string $className): ?string
    {
        $schemaDefinition = $this->run->dtoSchemas()[$className] ?? null;
        if (!is_array($schemaDefinition)) {
            return null;
        }

        $allOf = $schemaDefinition['allOf'] ?? null;
        if (!is_array($allOf)) {
            return null;
        }

        $ref = null;
        foreach ($allOf as $item) {
            if (!is_array($item) || !array_key_exists('$ref', $item) || !is_string($item['$ref'])) {
                continue;
            }

            if ($ref !== null) {
                return null;
            }

            $ref = $item['$ref'];
        }

        if ($ref === null) {
            return null;
        }

        return $this->registry->schemaRefToClassName(
            ref: $ref,
            currentSourceFile: $this->shapes->getSchemaSourceFile($className),
        );
    }

    /**
     * The docblock type of a container nested inside another container: `array<int>` for the items of
     * `array<array<int>>`, `array<string, int>` for the values of `array<string, array<string, int>>`.
     *
     * Its own resolver rather than a recursion into `resolvePropertyType()`, for two reasons.
     *
     * That one REGISTERS a synthesized class for an object-shaped item — and at this depth nothing
     * hydrates one, so the class would be emitted into the output and never referenced by anything.
     *
     * And it must promise no more than the generated code delivers. Casting reaches the SECOND level
     * of items and stops: a `$ref` to an object component two containers deep is hydrated into its DTO
     * and named here, a third container deep it is the `stdClass` `json_decode()` produced and is
     * named `mixed`. Everything else that would need CONVERTING is `mixed` at any nested depth — an
     * enum, a date, an uploaded file, and `number` too, because JSON hands `1` over as an int and
     * nothing widens it here.
     *
     * What survives is what `json_decode()` already produces in the declared form — `string`, `int`,
     * `bool` — plus containers, recursively.
     *
     * @param array<string, mixed> $schema the nested container's OWN schema
     */
    public function resolveNestedContainerDocType(
        array $schema,
        int $remainingDepth = self::NESTED_CONTAINER_DOC_DEPTH,
        ?string $currentSourceFile = null,
    ): string {
        if ($remainingDepth <= 0) {
            return 'mixed';
        }

        // `type: [array, "null"]` is a list too; the null is the caller's `?`. Read as `mixed`, a list
        // of nullable lists became `array<?mixed>` and runtime mode emitted `?mixed`, a fatal error.
        $type = $this->shapes->soleTypeBesidesNull($schema['type'] ?? null);

        if ($type === 'array') {
            $items = $schema['items'] ?? null;

            // No `items` is a list of anything, and says so: a bare `array` in item position is the MAP
            // form to `DtoDeserializer`, which then refused every JSON array the list held. Beside
            // `prefixItems`, `items` is not the schema of every member either — a tuple in a list was
            // `array<string>`, and Symfony 8's serializer refused its leading integer.
            return is_array($items) && !$this->hasPrefixItems($schema)
                ? 'array<' . $this->nestedContainerValueDocType($items, $remainingDepth, $currentSourceFile) . '>'
                : 'array<mixed>';
        }

        if ($type === 'object' || $this->shapes->isMapLikeObjectSchema($schema)) {
            // Runtime mode casts JSON objects to arrays two containers deep and no further: from the
            // third container on, an object or map is the `stdClass` `json_decode()` produced (kept so
            // an empty one still writes back as `{}`). Declared an array, `$x[0][0]['k']` passed PHPStan
            // and was a fatal error. `mixed`, not `stdClass`: the deserializer reads this declaration
            // to decide what to cast, and a class name there would be hydrated as a DTO. The other
            // modes hold an array there, as declared.
            if (
                $this->config->mode === GenerateDtoCommand::ATTRIBUTE_MODE_RUNTIME
                && $remainingDepth < self::NESTED_CONTAINER_DOC_DEPTH
            ) {
                return 'mixed';
            }

            $valueSchema = $schema['additionalProperties'] ?? null;

            // `patternProperties` is the other dictionary spelling. One value schema is a type; several
            // are a union nothing here can narrow, so `mixed`.
            if (!is_array($valueSchema) && is_array($schema['patternProperties'] ?? null)) {
                $patterned = array_values(array_filter($schema['patternProperties'], 'is_array'));
                $valueSchema = count($patterned) === 1 ? $patterned[0] : null;
            }

            return is_array($valueSchema)
                ? 'array<string, ' . $this->nestedContainerValueDocType($valueSchema, $remainingDepth, $currentSourceFile) . '>'
                : 'array<string, mixed>';
        }

        return 'mixed';
    }

    /**
     * One value of a nested container: another container, a scalar JSON already delivers in that form,
     * or `mixed`.
     *
     * @param array<string, mixed> $schema
     */
    private function nestedContainerValueDocType(
        array $schema,
        int $remainingDepth,
        ?string $currentSourceFile = null,
    ): string {
        // The null is this value's own `?`: stripped from the type below and given back here. A `$ref`
        // to a component that admits null (`Mauve: {type: object, nullable: true}`) admits it here too —
        // a map of them through a map component declared the value non-null and refused `{"ka": null}`.
        $ref = $schema['$ref'] ?? null;
        $referenced = is_string($ref) && str_starts_with($ref, '#/components/schemas/')
            ? $this->run->dtoSchemas()[SchemaNames::schemaClassName(SchemaNames::componentNameInPointer($ref))] ?? null
            : null;

        return $this->composePhpTypeHint(
            type: $this->nestedContainerValueBaseDocType($schema, $remainingDepth, $currentSourceFile),
            nullable: $this->schemaClassifier->declaresNull($schema) || (is_array($referenced) && $this->schemaClassifier->componentAdmitsNull($referenced)),
        );
    }

    /**
     * `nestedContainerValueDocType()` without the value's own null.
     *
     * @param array<string, mixed> $schema
     */
    private function nestedContainerValueBaseDocType(
        array $schema,
        int $remainingDepth,
        ?string $currentSourceFile,
    ): string {
        $type = $this->shapes->soleTypeBesidesNull($schema['type'] ?? null);

        if ($type === 'array' || $type === 'object' || $this->shapes->isMapLikeObjectSchema($schema)) {
            return $this->resolveNestedContainerDocType($schema, $remainingDepth - 1, $currentSourceFile);
        }

        // A `$ref` naming a scalar alias or an enum COMPONENT: the value here is that scalar, because
        // nothing casts it at this depth — an `enum` two containers deep arrives as the plain string
        // the payload carried, measured.
        $ref = $schema['$ref'] ?? null;
        if (is_string($ref)) {
            $definition = $this->nested->nestedScalarRefDefinition($ref, $currentSourceFile ?? $this->run->rootSpecFile());
            if ($definition !== null) {
                return $this->nestedScalarDocType($definition['type'] ?? null);
            }

            // A `$ref` to an OBJECT, on the FIRST hop below the property — the one hop the
            // deserializer now hydrates. Naming the class here used to be exactly the lie 2.15.4
            // removed, because the value was the `stdClass` `json_decode()` produced; it is the DTO
            // now, so the name is what is true. Deeper the hydration stops and so does the name.
            //
            // A discriminated union component there is named in Symfony mode too, where the definition
            // above leaves its branches out: the serializer builds it through the interface's
            // `#[DiscriminatorMap]` at this depth as it does one container up. Read as `mixed`, the
            // items of `array<array<Shape>>` stayed the decoded arrays and the getter promised nothing.
            if (
                $remainingDepth === self::NESTED_CONTAINER_DOC_DEPTH
                && ($this->nested->nestedObjectRefDefinition($ref, $currentSourceFile) !== null || $this->constraints->symfonyBuildsNestedUnionRef($ref, $currentSourceFile))
            ) {
                return $this->registry->schemaRefToClassName(ref: $ref, currentSourceFile: $currentSourceFile);
            }

            return 'mixed';
        }

        // `format: date` and an inline `enum` used to answer `mixed` here on the grounds that the
        // value is "really" a date or an enum case. It is not: one level up it becomes one, at this
        // depth nothing converts it, and `mixed` said less than was known — a consumer's PHPStan got
        // nothing where `string` was both true and useful.
        return $this->nestedScalarDocType($type);
    }

    /**
     * The PHP type of a scalar JSON value at a depth where nothing casts it.
     */
    private function nestedScalarDocType(mixed $type): string
    {
        return match ($type) {
            'integer' => 'int',
            'string' => 'string',
            'boolean' => 'bool',
            // JSON hands `1` over as an int and `1.5` as a float, and neither is widened here.
            // Measured: ONE `type: number` array held both in the same payload, so `float` alone
            // would have been a lie half the time.
            'number' => 'float|int',
            default => 'mixed',
        };
    }

    /**
     * Whether a schema admits a JSON list: `type: array` itself, or in a `oneOf` / `anyOf` / `allOf`
     * branch at any depth. A schema that names no type at all is not counted — its bare `array` is
     * the object a union of free-form objects stands for.
     *
     * @param array<mixed> $schema
     */
    public function admitsAList(array $schema): bool
    {
        $type = $schema['type'] ?? null;
        if ($type === 'array' || (is_array($type) && in_array('array', $type, true))) {
            return true;
        }
        foreach (['oneOf', 'anyOf', 'allOf'] as $keyword) {
            foreach (is_array($schema[$keyword] ?? null) ? $schema[$keyword] : [] as $branch) {
                if (is_array($branch) && $this->admitsAList($branch)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * A bare `array` as a map VALUE is the map form to `DtoDeserializer`, which then refused the JSON
     * list an items-less `type: array` holds — `{"shelf": {"a": ["blue"]}}` came back "expects object,
     * got array". A list of anything says so, as `resolveNestedContainerDocType()` does inline.
     */
    public function itemsLessListAsList(string $valueType): string
    {
        return $valueType === 'array' ? 'array<mixed>' : $valueType;
    }

    /**
     * The declared type of a map VALUE. Symfony mode leaves the `?` off a nullable LIST whose items
     * the serializer builds — a class, an enum, a date: symfony/serializer's `ArrayDenormalizer` does
     * not reset the context's key type for a nullable value, so `?array<string, ?array<Fox>>` had the
     * keys of the inner list checked as strings and refused every non-empty list. Without the `?` the
     * list is read; a null value is then refused at deserialization (README.support-matrix, "a null
     * VALUE of a nullable map"). A list of builtin scalars is never denormalized item by item and
     * keeps it.
     */
    public function composeMapValueTypeHint(string $type, bool $nullable): string
    {
        if ($nullable && $this->config->mode === GenerateDtoCommand::ATTRIBUTE_MODE_SYMFONY && $this->isListOfBuiltObjects($type)) {
            return $type;
        }

        return $this->composePhpTypeHint($type, $nullable);
    }

    /**
     * Whether a docblock type is a list (possibly nested) whose innermost items are not builtin.
     */
    private function isListOfBuiltObjects(string $type): bool
    {
        if (!str_starts_with($type, 'array<') || str_starts_with($type, 'array<string, ')) {
            return false;
        }
        $item = $type;
        while (preg_match('/^\??array<(?:string, |int, )?(.+)>$/', $item, $matches) === 1) {
            $item = $matches[1];
        }
        foreach (explode('|', ltrim($item, '?')) as $member) {
            if (!in_array(strtolower($member), ['int', 'float', 'string', 'bool', 'true', 'false', 'null', 'mixed', 'array', 'object'], true)) {
                return true;
            }
        }

        return false;
    }

    public function mapStringFormatType(mixed $format): ?string
    {
        if (!is_string($format)) {
            return null;
        }

        return match ($format) {
            'binary' => 'UploadedFile',
            'date', 'date-time', 'datetime' => 'DateTimeImmutable',
            default => null,
        };
    }

    /**
     * The temporal formats of a `oneOf` / `anyOf`'s branches — `[date]`, `[date-time]` or both — which
     * decide how the union's `DateTimeImmutable` goes back out. A union has no `format` of its own, so
     * the value left as the PHP object, and `toJson()` wrote `{"date": …, "timezone": …}`.
     *
     * @param array<string, mixed> $propertySchema
     * @return list<string>
     */
    public function unionTemporalFormats(array $propertySchema): array
    {
        $branches = $propertySchema['oneOf'] ?? $propertySchema['anyOf'] ?? null;
        if (!is_array($branches)) {
            return [];
        }
        $formats = [];
        foreach ($branches as $branch) {
            foreach (is_array($branch) ? $this->unionBranchTemporalFormats(branch: $branch, depth: 0) : [] as $format) {
                $formats[$format] = true;
            }
        }

        return array_keys($formats);
    }

    /**
     * The `date` / `date-time` formats one union branch can hold — its own `format`, the one format the
     * members of an `allOf` branch agree on, or every format of a nested `oneOf` / `anyOf`:
     * `oneOf: [{allOf: [{type: string, format: date}]}]` is typed
     * `DateTimeImmutable` from the member, and without its format a valid `2012-03-26` was read as a
     * date-time and refused. A nested union, `oneOf: [{anyOf: [{format: date}]}]`, was not looked
     * into, and laravel-data cast the date with the date-time format — a 500.
     *
     * @param array<mixed> $branch
     * @return list<string>
     */
    public function unionBranchTemporalFormats(array $branch, int $depth): array
    {
        $format = $branch['format'] ?? null;
        if (in_array($format, ['date', 'date-time'], true)) {
            return [$format];
        }
        if ($depth >= DocumentLoader::SHAPE_PROBE_DEPTH) {
            return [];
        }
        $formats = [];
        foreach (['oneOf', 'anyOf'] as $unionKey) {
            foreach (is_array($branch[$unionKey] ?? null) ? $branch[$unionKey] : [] as $member) {
                foreach (is_array($member) ? $this->unionBranchTemporalFormats(branch: $member, depth: $depth + 1) : [] as $memberFormat) {
                    $formats[$memberFormat] = true;
                }
            }
        }
        if ($formats !== []) {
            return array_keys($formats);
        }
        $agreed = [];
        foreach (is_array($branch['allOf'] ?? null) ? $branch['allOf'] : [] as $member) {
            foreach (is_array($member) ? $this->unionBranchTemporalFormats(branch: $member, depth: $depth + 1) : [] as $memberFormat) {
                $agreed[$memberFormat] = true;
            }
        }

        return count($agreed) === 1 ? array_keys($agreed) : [];
    }

    /**
     * @param array<string, mixed> $propertySchema
     */
    public function resolveTemporalPhpDocFormat(array $propertySchema): ?string
    {
        $format = $propertySchema['format'] ?? null;
        if (is_string($format)) {
            return $this->mapTemporalPhpDocFormat($format);
        }

        if (array_key_exists('$ref', $propertySchema) && is_string($propertySchema['$ref'])) {
            return $this->resolveTemporalRefPhpDocFormat($propertySchema['$ref']);
        }

        return $this->resolveCompositionTemporalPhpDocFormat($propertySchema);
    }

    /**
     * The temporal format an `allOf` carries in its branches: `allOf: [{type: string, format: date}]`.
     * The property is typed `DateTimeImmutable` from the branch, so the format must come from there too
     * — without it a `date` was read and written as a date-time, and a valid `2018-06-18` was refused.
     * Every branch applies, so the one temporal format among them is the property's.
     *
     * A `oneOf` / `anyOf` is left alone: its formats travel as `unionTemporalFormats`, and its getter
     * hands out the `DateTimeImmutable` itself.
     *
     * @param array<string, mixed> $propertySchema
     */
    private function resolveCompositionTemporalPhpDocFormat(array $propertySchema): ?string
    {
        $branches = $propertySchema['allOf'] ?? null;
        if (!is_array($branches)) {
            return null;
        }
        $formats = [];
        foreach ($branches as $branch) {
            $format = is_array($branch) ? $this->resolveTemporalPhpDocFormat($branch) : null;
            if ($format !== null) {
                $formats[$format] = true;
            }
        }

        return count($formats) === 1 ? array_key_first($formats) : null;
    }

    /**
     * The temporal format of an ARRAY ITEM (or map value), or null when the items are not temporal.
     *
     * `items: {type: string, format: date}` types the item as `DateTimeImmutable` exactly like the
     * scalar case, so the getter owes the reader the same `Y-m-d` string. Without this the format is
     * known only to the schema and the item leaves as an RFC 3339 date-time — a response that
     * contradicts the spec it was generated from.
     *
     * @param array<string, mixed> $propertySchema
     */
    public function resolveItemsTemporalPhpDocFormat(array $propertySchema, int $depth = 0): ?string
    {
        // A `$ref` to a list component (`on: $ref Saffron`, `Saffron: {type: array, items: {format:
        // date}}`) holds the same dates: read through it, its items were written out as date-times.
        $ref = $propertySchema['$ref'] ?? null;
        if (is_string($ref) && $depth < 8 && !array_key_exists('items', $propertySchema) && !array_key_exists('additionalProperties', $propertySchema)) {
            $definition = $this->registry->localComponentDefinition($ref);

            return is_array($definition) ? $this->resolveItemsTemporalPhpDocFormat($definition, $depth + 1) : null;
        }
        // A list or map wrapped in `allOf` (`allOf: [{type: array, items: {format: date}}]`) holds the
        // same dates, as `resolveCompositionTemporalPhpDocFormat()` reads a wrapped scalar: every part
        // applies, so the one temporal item format among them is the property's. Without it symfony
        // typed the values `DateTimeImmutable` but parsed `+1 day` freely, and the runtime read a valid
        // `2020-01-02` as a date-time.
        $parts = $propertySchema['allOf'] ?? null;
        if (is_array($parts) && $depth < 8 && !array_key_exists('items', $propertySchema) && !array_key_exists('additionalProperties', $propertySchema)) {
            $formats = [];
            foreach ($parts as $part) {
                $format = is_array($part) ? $this->resolveItemsTemporalPhpDocFormat($part, $depth + 1) : null;
                if ($format !== null) {
                    $formats[$format] = true;
                }
            }

            return count($formats) === 1 ? array_key_first($formats) : null;
        }
        $items = $propertySchema['items'] ?? $propertySchema['additionalProperties'] ?? null;
        // A map typed by its patterns alone (`patternProperties: {"^x": {format: date}}`, no value schema of
        // its own) holds the dates its patterns agree on: without this its values were written out whole,
        // as `{"date": …, "timezone": …}` objects.
        if (!is_array($items) && is_array($propertySchema['patternProperties'] ?? null) && $propertySchema['patternProperties'] !== []) {
            $formats = [];
            foreach ($propertySchema['patternProperties'] as $valueSchema) {
                $formats[] = is_array($valueSchema) ? ($this->resolveTemporalPhpDocFormat($valueSchema) ?? $this->nullableUnionTemporalPhpDocFormat($valueSchema)) : null;
            }
            $formats = array_values(array_unique($formats));

            return count($formats) === 1 ? $formats[0] : null;
        }
        if (!is_array($items) || $this->hasPrefixItems($propertySchema)) {
            return null;
        }

        return $this->resolveTemporalPhpDocFormat($items) ?? $this->nullableUnionTemporalPhpDocFormat($items);
    }

    /**
     * The temporal format of an item that is a date OR null: `anyOf: [{type: string, format: date},
     * {type: 'null'}]`, the date also behind an `allOf` wrapper. The item is typed `?DateTimeImmutable`,
     * so the getter owes the reader the `Y-m-d` string the plain `format: date` item gets — without it a
     * map value went out as an RFC 3339 date-time, and the runtime parsed a valid date as one.
     *
     * @param array<string, mixed> $items
     */
    private function nullableUnionTemporalPhpDocFormat(array $items): ?string
    {
        foreach (['oneOf', 'anyOf'] as $keyword) {
            $branches = $items[$keyword] ?? null;
            if (!is_array($branches) || !array_is_list($branches)) {
                continue;
            }
            $formats = [];
            foreach ($branches as $branch) {
                if (!is_array($branch)) {
                    return null;
                }
                $type = $branch['type'] ?? null;
                if ($type === 'null' || $type === ['null']) {
                    continue;
                }
                $format = $this->resolveTemporalPhpDocFormat($branch);
                if ($format === null) {
                    return null;
                }
                $formats[$format] = true;
            }

            return count($formats) === 1 ? array_key_first($formats) : null;
        }

        return null;
    }

    /**
     * Whether an array schema names its leading positions with `prefixItems`, so its `items` is not the
     * schema of every member.
     *
     * @param array<string, mixed> $schema
     */
    public function hasPrefixItems(array $schema): bool
    {
        return is_array($schema['prefixItems'] ?? null) && $schema['prefixItems'] !== [];
    }

    /**
     * The temporal format of the component a `$ref` names, following a chain of bare aliases
     * (`Jade: {$ref: Sienna}`, `Sienna: {type: string, format: date}`) to the one that writes it. Read
     * one hop deep, a list of `Jade` lost its `Y-m-d`, and symfony took `"now"` for a date.
     *
     * @param list<string> $visited the references already followed, against a cycle
     */
    private function resolveTemporalRefPhpDocFormat(string $ref, array $visited = []): ?string
    {
        $prefix = '#/components/schemas/';
        if (!str_starts_with($ref, $prefix) || in_array($ref, $visited, true)) {
            return null;
        }

        $schemaName = substr($ref, strlen($prefix));
        if ($schemaName === '') {
            return null;
        }

        $className = SchemaNames::schemaClassName($schemaName);
        $definition = $this->run->dtoSchemas()[$className] ?? $this->run->rawSchemasByClass()[$className] ?? null;
        if (!is_array($definition)) {
            return null;
        }

        $format = $definition['format'] ?? null;
        if (is_string($format)) {
            return $this->mapTemporalPhpDocFormat($format);
        }
        $next = $definition['$ref'] ?? null;

        return is_string($next) ? $this->resolveTemporalRefPhpDocFormat(ref: $next, visited: [...$visited, $ref]) : null;
    }

    private function mapTemporalPhpDocFormat(string $format): ?string
    {
        return match ($format) {
            'date' => 'Y-m-d',
            'date-time', 'datetime' => 'yyyy-MM-dd HH:mm:ss',
            default => null,
        };
    }

    /**
     * Symfony: an array alias held one container deep — `items: {$ref: Days}` over `Days: {type: array,
     * nullable: true, items: {format: date}}` — is typed as the same list written inline there
     * (`resolveNestedContainerDocType()`): `array<?array<string>>`, the callback checking the format and
     * the enum. Typed as the alias's top-level list, `array<?array<DateTimeImmutable>>`,
     * symfony/serializer's `ArrayDenormalizer` handed a null item to the inner `DateTimeImmutable[]`
     * denormalization, which refused the null the document allows; and a non-nullable alias left the
     * date to `DateTimeNormalizer`, which reads `"x"` as a military time zone, where the callback
     * refuses it. Only dates and enums move to the strings they arrive as: a class stays a class
     * (README.support-matrix, "a null VALUE of … a map of nullable LISTS of classes"), and a union the
     * nested typing cannot name keeps its own type.
     *
     * @param array<string, mixed> $definition
     */
    public function symfonyAliasInAContainerType(string $type, array $definition, ?string $sourceFile): string
    {
        if ($this->config->mode !== GenerateDtoCommand::ATTRIBUTE_MODE_SYMFONY || !$this->isListOfBuiltObjects($type)) {
            return $type;
        }
        $nested = $this->resolveNestedContainerDocType(schema: $definition, currentSourceFile: $sourceFile);

        return $this->isListOfBuiltObjects($nested) || str_contains($nested, 'mixed') ? $type : $nested;
    }

    public function resolveBinaryRefType(string $ref, ?string $currentSourceFile = null): ?string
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
                $this->registry->registerExternalSchema(externalFile: $externalFile, schemaName: $externalSchemaName);
            }
            $ref = $pointer;
        }

        $schemaName = substr($ref, strlen($prefix));
        if ($schemaName === '') {
            return null;
        }

        $className = SchemaNames::schemaClassName($schemaName);
        $definition = $this->run->dtoSchemas()[$className] ?? null;
        if (!is_array($definition)) {
            return null;
        }

        if (($definition['type'] ?? null) === 'string' && (($definition['format'] ?? null) === 'binary')) {
            return 'UploadedFile';
        }

        return null;
    }

    public function resolveTemporalRefType(string $ref, ?string $currentSourceFile = null): ?string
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
                $this->registry->registerExternalSchema(externalFile: $externalFile, schemaName: $externalSchemaName);
            }
            $ref = $pointer;
        }

        $schemaName = substr($ref, strlen($prefix));
        if ($schemaName === '') {
            return null;
        }

        $className = SchemaNames::schemaClassName($schemaName);
        $definition = $this->run->dtoSchemas()[$className] ?? null;
        if (!is_array($definition)) {
            return null;
        }

        if (($definition['type'] ?? null) !== 'string') {
            return null;
        }

        $formatType = $this->mapStringFormatType($definition['format'] ?? null);
        return $formatType === 'DateTimeImmutable' ? 'DateTimeImmutable' : null;
    }

    /**
     * @param array<int, SchemaProperty> $properties
     * @return array<int, SchemaProperty>
     */
    public function deduplicatePropertiesByLastDefinition(array $properties): array
    {
        $latestByName = [];
        foreach ($properties as $property) {
            $latestByName[$property['name']] = $property;
        }

        $result = [];
        $seen = [];

        for ($i = count($properties) - 1; $i >= 0; $i--) {
            $name = $properties[$i]['name'];
            if (array_key_exists($name, $seen)) {
                continue;
            }

            $result[] = $latestByName[$name];
            $seen[$name] = true;
        }

        return array_reverse($result);
    }

    /**
     * @param array<int, SchemaProperty> $properties
     * @return array<string, SchemaProperty>
     */
    public function indexPropertiesByName(array $properties): array
    {
        $result = [];
        foreach ($properties as $property) {
            $result[$property['name']] = $property;
        }

        return $result;
    }

    /**
     * One property per name for a class built from several `allOf` branches. A branch that restates a
     * property another branch (or the parent) declares NARROWS it — under `allOf` both schemas hold —
     * so the two are merged rather than the later one replacing the earlier: the parent's `required`,
     * `maxLength` and enum stayed behind while only the branch's `minLength` was checked. Only a real
     * conflict, two types no value can satisfy at once, is refused.
     *
     * The merged property keeps the position of the first declaration, which is where the class lists it.
     *
     * @param array<int, SchemaProperty> $properties
     * @return array<int, SchemaProperty>
     */
    public function mergeRestatedProperties(array $properties, string $className): array
    {
        /** @var array<string, int> $positionByName */
        $positionByName = [];
        $merged = [];
        foreach ($properties as $property) {
            $position = $positionByName[$property['name']] ?? null;
            if ($position === null) {
                $positionByName[$property['name']] = count($merged);
                $merged[] = $property;
                continue;
            }

            $merged[$position] = $this->mergePropertyRestatement($merged[$position], $property, $className);
        }

        return $merged;
    }

    /**
     * Two declarations no value satisfies at once — `a: string` and `a: integer` under one `allOf`: the key can
     * only be absent. Every mode keeps a `mixed` slot judged by BOTH declarations, which refuses any value sent
     * (5.3.4; symfony, laravel-data, yii3 stopped the whole generation with "Property merge conflict" before,
     * a valid document — every body that leaves the key out — generating nothing). Warned: it is rarely meant.
     *
     * @param SchemaProperty $earlier
     * @param SchemaProperty $later
     * @return SchemaProperty
     */
    private function mergeIrreconcilableRestatement(array $earlier, array $later, string $className): array
    {
        $this->run->warnOnce(sprintf(
            'Property %s::$%s is declared as %s and as %s under one allOf: a value sent must satisfy both; it is generated as mixed and judged by both declarations.',
            $className,
            $earlier['name'],
            $this->describePropertyType($earlier),
            $this->describePropertyType($later),
        ));
        if ($this->config->mode === GenerateDtoCommand::ATTRIBUTE_MODE_RUNTIME) {
            return [...$earlier, 'type' => 'mixed', 'nullable' => false, 'required' => $earlier['required'] || $later['required']];
        }

        return [
            ...$earlier,
            'type' => 'mixed',
            'nullable' => false,
            'required' => $earlier['required'] || $later['required'],
            'constraints' => ['allOf' => [$earlier['constraints'] ?? [], $later['constraints'] ?? []]],
        ];
    }

    /**
     * The property both declarations describe at once.
     *
     * @param SchemaProperty $earlier
     * @param SchemaProperty $later
     * @return SchemaProperty
     */
    public function mergePropertyRestatement(array $earlier, array $later, string $className): array
    {
        $type = $this->narrowerRestatedType($earlier['type'], $later['type']);
        // Runtime judges the body by the wire schema, where the two declarations are both checked: no value
        // satisfies them at once, so the key can only be absent, and the class needs no more than a slot
        // that holds whatever is built. Refused, a valid document — every body that leaves the key out —
        // generated nothing.
        if ($type === null) {
            return $this->mergeIrreconcilableRestatement(earlier: $earlier, later: $later, className: $className);
        }

        // The declaration that carries the narrower type also carries what belongs to it — a temporal
        // format, an item type; with equal types the later one does, as a restatement always did.
        $property = $type === $later['type'] ? $later : $earlier;
        $required = $earlier['required'] || $later['required'];
        // Null is admitted where both declarations admit it, and one that takes any value (`mixed`, from
        // `true` or `{}`) takes null: `z: [integer, null]` beside `z: true` is a nullable integer — merged as
        // a plain one, the valid `{"z": null}` failed to build.
        $admitsNull = static fn(array $declaration): bool => $declaration['type'] === 'mixed' || ($declaration['schemaNullable'] ?? $declaration['nullable']);
        $schemaNullable = $admitsNull($earlier) && $admitsNull($later);
        $property['required'] = $required;
        $property['schemaNullable'] = $schemaNullable;
        $property['nullable'] = $schemaNullable || !$required;
        $property['default'] = $later['default'] ?? $earlier['default'];
        $property['description'] = $later['description'] ?? $earlier['description'];
        $property['example'] = $later['example'] ?? $earlier['example'];
        $property['constraints'] = $this->mergeRestatedConstraints($earlier['constraints'] ?? [], $later['constraints'] ?? []);
        // The joined keywords admit null only where both declarations do: `a: [integer, null]` beside
        // `a: integer` kept the first one's `nullable`, the validation took `{"a": null}` and the class,
        // typed `int`, died on it (5.3.4).
        if (!$schemaNullable && ($property['constraints']['nullable'] ?? false) === true) {
            $property['constraints'] = array_diff_key($property['constraints'], ['nullable' => true]);
        }
        foreach (['readOnly', 'writeOnly', 'deprecated'] as $flag) {
            $property[$flag] = ($earlier[$flag] ?? false) || ($later[$flag] ?? false);
        }

        return $property;
    }

    /**
     * The PHP type a value of both declarations has, or null when no value has both. An untyped
     * restatement (`{minLength: 2}`) is `mixed` and adds no type of its own; an enum narrows the
     * scalar it is backed by.
     */
    public function narrowerRestatedType(string $earlier, string $later): ?string
    {
        if ($earlier === $later || $later === 'mixed') {
            return $earlier;
        }
        if ($earlier === 'mixed') {
            return $later;
        }
        if (($this->run->enumSchemas()[$earlier]['type'] ?? null) === $later) {
            return $earlier;
        }
        if (($this->run->enumSchemas()[$later]['type'] ?? null) === $earlier) {
            return $later;
        }
        // A class restated as one that `allOf`-includes it — `items: WidgetRead` over `items: Widget`, where
        // `WidgetRead` is `allOf: [Widget, {required: [tint]}]` — narrows it: every WidgetRead is a Widget,
        // and the narrower is what the class holds (5.3.4; a "merge conflict" before, where 2.x took it).
        // Through `array<…>` and `?…` alike, the same wrapper on both sides.
        $innerEarlier = self::restatedTypeCore($earlier);
        $innerLater = self::restatedTypeCore($later);
        if ($innerEarlier['wrapper'] === $innerLater['wrapper']) {
            if ($this->dtoIncludes(class: $innerLater['class'], included: $innerEarlier['class'], depth: 0)) {
                return $later;
            }
            if ($this->dtoIncludes(class: $innerEarlier['class'], included: $innerLater['class'], depth: 0)) {
                return $earlier;
            }
        }

        return null;
    }

    /**
     * A property type as its class and what wraps it: `?array<Widget>` is `Widget` in `array<…>`.
     *
     * @return array{class: string, wrapper: string}
     */
    private static function restatedTypeCore(string $type): array
    {
        $core = ltrim($type, '?');
        $wrapper = '';
        while (preg_match('/^array<\??(.+?)(\|null)?>$/', $core, $match) === 1) {
            $wrapper .= 'array<';
            $core = $match[1];
        }

        return ['class' => ltrim($core, '\\'), 'wrapper' => $wrapper];
    }

    /**
     * Whether the schema of DTO `$class` includes the schema of DTO `$included` through `allOf`, at any depth.
     */
    private function dtoIncludes(string $class, string $included, int $depth): bool
    {
        if ($depth > 16 || !array_key_exists($class, $this->run->dtoSchemas()) || !array_key_exists($included, $this->run->dtoSchemas())) {
            return false;
        }
        $allOf = $this->run->dtoSchemas()[$class]['allOf'] ?? null;
        foreach (is_array($allOf) ? $allOf : [] as $member) {
            $ref = is_array($member) ? ($member['$ref'] ?? null) : null;
            if (!is_string($ref)) {
                continue;
            }
            $member = $this->registry->schemaRefToClassName(ref: $ref, currentSourceFile: $this->shapes->getSchemaSourceFile($class));
            if ($member === $included || $this->dtoIncludes(class: $member, included: $included, depth: $depth + 1)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Both declarations' rules. Keywords only one side sets are simply joined, which keeps the result
     * the flat map every mode reads; a bound both set keeps the stricter value, which is what both
     * together allow. Any other keyword both set to different values cannot be joined that way, so the
     * two maps are kept whole under an `allOf`, which every mode's interpreter enforces.
     *
     * @param array<string, mixed> $earlier
     * @param array<string, mixed> $later
     * @return array<string, mixed>
     */
    private function mergeRestatedConstraints(array $earlier, array $later): array
    {
        $merged = $earlier;
        foreach ($later as $keyword => $value) {
            $current = $merged[$keyword] ?? null;
            if ($current === null || $current === $value) {
                $merged[$keyword] = $value;
                continue;
            }

            $bothNumeric = (is_int($current) || is_float($current)) && (is_int($value) || is_float($value));
            if ($bothNumeric && in_array($keyword, self::LOWER_BOUND_KEYWORDS, true)) {
                $merged[$keyword] = max($current, $value);
                continue;
            }
            if ($bothNumeric && in_array($keyword, self::UPPER_BOUND_KEYWORDS, true)) {
                $merged[$keyword] = min($current, $value);
                continue;
            }

            return ['allOf' => [$earlier, $later]];
        }

        return $merged;
    }

    /**
     * @param SchemaProperty $property
     */
    public function describePropertyType(array $property): string
    {
        return $this->composePhpTypeHint($property['type'], $property['nullable']);
    }

    public function composePhpTypeHint(string $type, bool $nullable): string
    {
        if (!$nullable) {
            return $type;
        }

        // `mixed` already includes null — `?mixed` is a fatal error
        // ("Type mixed cannot be marked as nullable since mixed already includes null").
        if ($type === 'mixed') {
            return 'mixed';
        }

        // Only the TOP-LEVEL members decide: `array<string, float|null>` is one member, a list, and a
        // `null` inside its brackets is the value's, not the property's. Read as a whole the string
        // "contained null", so a nullable list of such maps was documented non-nullable and Symfony
        // refused the null at deserialization.
        $members = $this->topLevelTypeMembers($type);
        if (count($members) > 1) {
            return in_array('null', $members, true) ? $type : $type . '|null';
        }

        return '?' . $type;
    }

    /**
     * The members of a PHP / phpdoc union type at its top level, generic arguments and array shapes
     * left whole: `array<int|null>|string` is `array<int|null>` and `string`.
     *
     * @return list<string>
     */
    public function topLevelTypeMembers(string $type): array
    {
        $members = [];
        $depth = 0;
        $current = '';
        foreach (str_split($type) as $character) {
            if (in_array($character, ['<', '{', '('], true)) {
                $depth++;
            } elseif (in_array($character, ['>', '}', ')'], true)) {
                $depth--;
            } elseif ($character === '|' && $depth === 0) {
                $members[] = trim($current);
                $current = '';
                continue;
            }
            $current .= $character;
        }
        $members[] = trim($current);

        return $members;
    }

    /**
     * The keys one branch of a class-level union names: its `properties` and its `required`. A `$ref`
     * branch names those of the component it points to — its own and its inline `allOf` members',
     * read off the schema and not resolved further, so a branch referring back to the class cannot
     * loop. Skipped, the union `oneOf: [$ref Cat, $ref Dog]` beside an `allOf` refused every payload:
     * Cat's `paw` was dropped on hydration before the union looked for it.
     *
     * @param array<mixed> $branch
     * @return list<mixed>
     */
    public function unionBranchKeyNames(array $branch, string $className): array
    {
        $ref = $branch['$ref'] ?? null;
        $schemas = [$branch];
        if (is_string($ref)) {
            $target = $this->run->dtoSchemas()[$this->registry->schemaRefToClassName(ref: $ref, currentSourceFile: $this->shapes->getSchemaSourceFile($className))] ?? null;
            $schemas = is_array($target) && !$this->shapes->rendersAsUnion($target) ? [$target] : [];
            foreach (is_array($target['allOf'] ?? null) ? $target['allOf'] : [] as $member) {
                if (is_array($member) && !array_key_exists('$ref', $member)) {
                    $schemas[] = $member;
                }
            }
        }
        $names = [];
        foreach ($schemas as $schema) {
            $names = [
                ...$names,
                ...array_keys(is_array($schema['properties'] ?? null) ? $schema['properties'] : []),
                ...array_values(is_array($schema['required'] ?? null) ? $schema['required'] : []),
            ];
        }

        return $names;
    }

    /**
     * `required` written BESIDE an `allOf` binds the properties its branches declare — it is a keyword
     * of the same schema. Each branch was read on its own, so a property listed there came out optional:
     * typed nullable and tracked for presence, while the validation, built from the whole schema, did
     * require it. The flag is set here, where the branches meet.
     *
     * A `required` inside one inline branch binds the whole object just the same: `allOf: [$ref Base,
     * {required: [name]}]` requires the `name` Base declares. Reading only the outer list left it
     * optional, and `{}` went through.
     *
     * @param array<int, SchemaProperty> $properties
     * @param array<string, mixed> $schemaDefinition
     * @return array<int, SchemaProperty>
     */
    public function withSiblingRequired(array $properties, array $schemaDefinition): array
    {
        $required = $this->allOfRequiredNames($schemaDefinition);
        if ($required === []) {
            return $properties;
        }

        $marked = [];
        foreach ($properties as $property) {
            if (!$property['required'] && in_array($property['openApiName'], $required, true)) {
                $property['required'] = true;
                $property['nullable'] = $property['schemaNullable'] ?? $property['nullable'];
            }
            $marked[] = $property;
        }

        return $marked;
    }

    /**
     * Every name a `required` of an `allOf` class lists: the one beside the `allOf` and the one in each
     * inline branch. A `$ref` branch's list is its own class's business and arrives with its properties.
     *
     * @param array<string, mixed> $schemaDefinition
     * @return list<string>
     */
    public function allOfRequiredNames(array $schemaDefinition): array
    {
        $lists = [$schemaDefinition['required'] ?? null];
        foreach (is_array($schemaDefinition['allOf'] ?? null) ? $schemaDefinition['allOf'] : [] as $branch) {
            if (is_array($branch) && !array_key_exists('$ref', $branch)) {
                $lists[] = $branch['required'] ?? null;
            }
        }

        $names = [];
        foreach ($lists as $list) {
            foreach (is_array($list) ? $list : [] as $name) {
                if (is_string($name) || is_int($name)) {
                    $names[(string)$name] = true;
                }
            }
        }

        // A digit name comes back from the keys as an int; `openApiName` is always a string.
        return array_map('strval', array_keys($names));
    }

    /**
     * The same rule as `disambiguateCaseInsensitiveName()`, applied to an ALREADY assembled property
     * list — an `allOf` merge builds its list from several branches, each with its own naming pass,
     * so a case-only clash between two branches (or against an inherited property) only becomes
     * visible here.
     *
     * `$reservedNames` are the PHP names a subclass cannot use because its parent already defines the
     * accessor: `Discriminator` declares `name`, so `Discriminator2`'s own `NAme` must not render as
     * `getNAme()`, which PHP would treat as an override of `getName()`.
     *
     * @param array<int, SchemaProperty> $properties
     * @param array<int, string> $reservedNames
     * @return array<int, SchemaProperty>
     */
    public function dedupeCaseInsensitivePropertyNames(array $properties, array $reservedNames = []): array
    {
        /** @var array<string, string> $assigned normalized PHP name => OpenAPI name */
        $assigned = [];
        foreach ($reservedNames as $reservedName) {
            $assigned[$reservedName] = "\0reserved";
        }

        /** @var array<string, string> $namesByOpenApiName */
        $namesByOpenApiName = [];

        foreach ($properties as $index => $property) {
            $openApiName = $property['openApiName'];

            // A property repeated by two merged branches keeps one PHP name (the branches are
            // asserted compatible elsewhere), otherwise the duplicate would be renamed to `x2`.
            if (array_key_exists($openApiName, $namesByOpenApiName)) {
                $properties[$index]['name'] = $namesByOpenApiName[$openApiName];
                continue;
            }

            $name = $this->disambiguateCaseInsensitiveName($property['name'], $openApiName, $assigned);
            $name = $this->avoidGeneratedMemberName(
                name: $name,
                reserved: $this->generatedMemberNames(array_column($properties, 'name')),
                taken: array_keys($assigned),
            );
            $assigned[$name] = $openApiName;
            $namesByOpenApiName[$openApiName] = $name;
            $properties[$index]['name'] = $name;
        }

        return $properties;
    }

    /**
     * The names the emitted class takes for itself beside the document's properties: `$this`, which
     * no parameter may be called; the members of `ReservedMemberNames` — runtime's bag of undeclared
     * keys and its notes of the body it was sent, Laravel's presence bookkeeping, yii3's kept wire form,
     * the interpreter's static flags, and the names whose getter is one of the class's own methods
     * (`constraints` for runtime's `getConstraints()`); the members each property brings
     * (`memberNamesOfProperty()`). A document property spelled like one of them generated a class PHP
     * refused to compile — "Cannot redeclare", "Cannot use $this as parameter".
     *
     * @param list<string> $propertyNames the PHP names of the class's properties
     * @return array<string, true> lower-cased
     */
    public function generatedMemberNames(array $propertyNames): array
    {
        $reserved = ['this' => true, ...ReservedMemberNames::propertyNames($this->config->mode)];
        foreach ($propertyNames as $propertyName) {
            foreach ($this->memberNamesOfProperty($propertyName) as $memberName) {
                $reserved[$memberName] = true;
            }
        }

        return $reserved;
    }

    /**
     * The members the emitted class declares for ONE property beside the property itself: the
     * `<property>Provided` flag of runtime and Symfony mode, Laravel's `get<Property>AsDateTime()`.
     *
     * @return list<string> lower-cased
     */
    private function memberNamesOfProperty(string $propertyName): array
    {
        return match ($this->config->mode) {
            GenerateDtoCommand::ATTRIBUTE_MODE_RUNTIME => [strtolower($this->normalizeTrackingFlagName($propertyName, 'Provided'))],
            GenerateDtoCommand::ATTRIBUTE_MODE_SYMFONY => [strtolower($propertyName . 'Provided')],
            // `get<Name>AsDateTime()` of a date property: a property `<name>AsDateTime` beside it would
            // declare the same getter. Reserved for every property — the name list does not say which
            // are dates — so the rename does not hang on the type.
            GenerateDtoCommand::ATTRIBUTE_MODE_LARAVEL => [strtolower($propertyName . 'AsDateTime')],
            default => [],
        };
    }

    public function normalizeTrackingFlagName(string $propertyName, string $suffix): string
    {
        // Same class as `normalizePropertyName()`, and for the same reason: PHP identifiers accept
        // `\x80-\xFF`, and stripping those bytes collapsed every non-ASCII name to `value` — so two
        // such properties emitted `$valueProvided` twice and the class would not even load
        // ("Cannot redeclare P::$valueProvided"). The flag name has to track the property name.
        // The format characters go first, as they do from the property name the flag sits beside.
        $splitResult = preg_split('/[^A-Za-z0-9\x80-\xFF]+/', $this->shapes->withoutFormatCharacters($propertyName));
        $parts = array_values(array_filter($splitResult !== false ? $splitResult : [], static fn(string $part): bool => $part !== ''));

        if ($parts === []) {
            $camel = 'value';
        } else {
            $first = $parts[0];
            $camel = strtoupper($first) === $first ? strtolower($first) : lcfirst($first);

            for ($i = 1, $count = count($parts); $i < $count; $i++) {
                $part = $parts[$i];
                $camel .= ucfirst(strtolower($part));
            }
        }

        if (is_numeric($camel[0])) {
            $camel = 'value' . $camel;
        }

        return $camel . $suffix;
    }

    /**
     * A property named like a generated member gets a numeric suffix, as a case-only collision does:
     * only the PHP name changes, the wire name stays the document's.
     *
     * @param array<string, true> $reserved
     * @param list<string> $taken
     * @param bool $renamed the name is already a rename, so its own generated members are new as well
     */
    public function avoidGeneratedMemberName(string $name, array $reserved, array $taken, bool $renamed = false): string
    {
        $takenLower = array_flip(array_map('strtolower', $taken));
        if (
            !array_key_exists(strtolower($name), $reserved)
            && !($renamed && $this->renamedMemberCollides(candidate: $name, reserved: [], takenLower: $takenLower))
        ) {
            return $name;
        }
        $suffix = 2;
        while ($this->renamedMemberCollides(candidate: $name . $suffix, reserved: $reserved, takenLower: $takenLower)) {
            $suffix++;
        }

        return $name . $suffix;
    }

    /**
     * The new name and the members it brings along: `this` renamed to `this2` declares `$this2Provided`,
     * and a real `this2Provided` beside it was "Cannot redeclare".
     *
     * @param array<string, true> $reserved
     * @param array<string, int> $takenLower
     */
    private function renamedMemberCollides(string $candidate, array $reserved, array $takenLower): bool
    {
        foreach ([strtolower($candidate), ...$this->memberNamesOfProperty($candidate)] as $memberName) {
            if (array_key_exists($memberName, $reserved) || array_key_exists($memberName, $takenLower)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Two OpenAPI keys that differ only in case (`name` and `NAme`) produce two DISTINCT PHP
     * properties — property names are case-sensitive — but their accessors are not: PHP method names
     * are case-insensitive, so `getName()` and `getNAme()` are the same method. In Symfony mode that
     * is a fatal "Cannot redeclare"; in runtime mode the child's `getNAme()` silently OVERRIDES the
     * parent's `getName()` (covariant return type, so it parses), and reading `name` returns the
     * value of `NAme`. Both are wrong and both are reachable from a perfectly valid document.
     *
     * The second and later spellings therefore get a numeric suffix (`$nAme2`, `getNAme2()`). Only
     * the PHP identifier changes: the wire name is carried by `#[SerializedName]` in Symfony mode
     * and by the php-to-OpenAPI name map in runtime mode, so payloads are unaffected.
     *
     * An EXACT normalized collision (`first_name` and `firstName` both become `$firstName`) still
     * throws in the caller — there the two keys are indistinguishable in PHP, and silently renaming
     * one would hide a modelling mistake.
     *
     * @param array<string, string> $normalizedToOpenApiName normalized PHP name => OpenAPI name
     */
    public function disambiguateCaseInsensitiveName(
        string $normalizedName,
        string $openApiPropertyName,
        array $normalizedToOpenApiName,
    ): string {
        $taken = [];
        $takenExactly = [];
        foreach ($normalizedToOpenApiName as $takenName => $takenOpenApiName) {
            if ($takenOpenApiName === $openApiPropertyName) {
                continue;
            }
            $taken[strtolower($takenName)] = true;
            $takenExactly[$takenName] = true;
        }

        // An identically spelled name is a property OVERRIDE — a subclass redeclaring a parent
        // property, or two allOf branches declaring the same one. That is a different question
        // (answered by the override/merge compatibility checks) and must not be renamed away.
        if (array_key_exists($normalizedName, $takenExactly)) {
            return $normalizedName;
        }

        if (!array_key_exists(strtolower($normalizedName), $taken)) {
            return $normalizedName;
        }

        $suffix = 2;
        while (array_key_exists(strtolower($normalizedName . $suffix), $taken)) {
            $suffix++;
        }

        return $normalizedName . $suffix;
    }

    /**
     * @param array<string, mixed> $propertySchema
     */
    public function extractDefaultValue(array $propertySchema, string $type): mixed
    {
        if (!array_key_exists('default', $propertySchema)) {
            return null;
        }

        return DocumentValues::plain($propertySchema['default']);
    }

    /**
     * Recovers the `default` declared on a referenced schema when the property itself only carries
     * a `$ref` (optionally wrapped in a single-ref allOf). Returns null when the property is not a
     * pure reference or the target declares no default.
     *
     * @param array<string, mixed> $propertySchema
     */
    public function resolveReferencedDefault(array $propertySchema, string $ownerClassName): mixed
    {
        $ref = $this->singleRefOf($propertySchema);
        if ($ref === null) {
            return null;
        }

        return $this->defaultFromRef(
            ref: $ref,
            currentSourceFile: $this->shapes->getSchemaSourceFile($ownerClassName),
            depth: 0,
        );
    }

    /**
     * Returns the `$ref` string when the schema is a pure reference — either a direct `$ref` or an
     * allOf with exactly one ref-only branch — otherwise null.
     *
     * @param array<string, mixed> $schema
     */
    private function singleRefOf(array $schema): ?string
    {
        if (array_key_exists('$ref', $schema) && is_string($schema['$ref'])) {
            return $schema['$ref'];
        }

        if (array_key_exists('allOf', $schema) && is_array($schema['allOf']) && count($schema['allOf']) === 1) {
            $first = $schema['allOf'][0];
            if (is_array($first) && array_key_exists('$ref', $first) && is_string($first['$ref'])) {
                return $first['$ref'];
            }
        }

        return null;
    }

    /**
     * Walks a $ref (internal or external) to the target schema node and returns its `default`,
     * following one further level of pure-reference indirection. Bounded by $depth to guard
     * against reference cycles.
     */
    private function defaultFromRef(string $ref, ?string $currentSourceFile, int $depth): mixed
    {
        if ($depth > 10) {
            return null;
        }

        $resolved = $this->resolveSchemaNodeByRef($ref, $currentSourceFile);
        if ($resolved === null) {
            return null;
        }

        [$node, $nodeSourceFile] = $resolved;

        if (array_key_exists('default', $node)) {
            return DocumentValues::plain($node['default']);
        }

        $nestedRef = $this->singleRefOf($node);
        if ($nestedRef !== null) {
            return $this->defaultFromRef(ref: $nestedRef, currentSourceFile: $nodeSourceFile, depth: $depth + 1);
        }

        return null;
    }

    /**
     * Resolves a $ref (internal `#/components/schemas/Name` or external `file#/...`) to its raw
     * schema node and the source file that node belongs to (for chained ref resolution). Returns
     * null when the target cannot be located.
     *
     * @return array{0: array<string, mixed>, 1: ?string}|null
     */
    public function resolveSchemaNodeByRef(string $ref, ?string $currentSourceFile): ?array
    {
        $prefix = '#/components/schemas/';

        if (str_starts_with($ref, $prefix)) {
            $schemaName = substr($ref, strlen($prefix));
            if ($schemaName === '' || str_contains($schemaName, '/')) {
                return null;
            }

            $className = SchemaNames::schemaClassName($schemaName);
            $node = $this->run->rawSchemasByClass()[$className] ?? null;

            return is_array($node) ? [$node, $this->shapes->getSchemaSourceFile($className)] : null;
        }

        $resolvedExternal = $this->documents->resolveExternalSchemaPointer($ref, $currentSourceFile);
        if ($resolvedExternal === null) {
            return null;
        }

        [$externalFile, $pointer] = $resolvedExternal;
        $node = $this->shapes->resolveExternalPointerNode($externalFile, $pointer);

        return is_array($node) ? [$node, $externalFile] : null;
    }

    /**
     * @param array<string, mixed> $propertySchema
     */
    public function extractDescription(array $propertySchema): ?string
    {
        if (!array_key_exists('description', $propertySchema)) {
            return null;
        }

        $description = $propertySchema['description'];
        if (!is_string($description) || trim($description) === '') {
            return null;
        }

        // Normalize multiline descriptions
        $description = trim($description);
        return str_replace('*/', '* /', preg_replace('/\s+/', ' ', $description) ?? $description);
    }

    /**
     * @param array<string, mixed> $propertySchema
     */
    public function extractExample(array $propertySchema): ?string
    {
        // OAS 3.2 adds `serializedExample` (the encoded form); use it when no plain example exists.
        $exampleKey = match (true) {
            array_key_exists('example', $propertySchema) => 'example',
            array_key_exists('serializedExample', $propertySchema) => 'serializedExample',
            default => null,
        };
        if ($exampleKey === null) {
            return null;
        }

        // `{"0": "a"}` shown as the object it is, not as the mark the loader gave it (`DocumentValues`).
        $example = DtoSchemaKeywords::schemaValue($propertySchema[$exampleKey]);

        if (is_string($example)) {
            $normalized = trim($example);
            if ($normalized === '') {
                return null;
            }

            return str_replace('*/', '* /', preg_replace('/\s+/', ' ', $normalized) ?? $normalized);
        }

        if (is_int($example) || is_float($example) || is_bool($example) || is_array($example) || $example instanceof stdClass) {
            $encoded = json_encode($example, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            return is_string($encoded) ? str_replace('*/', '* /', $encoded) : null;
        }

        return null;
    }

    /**
     * The schema `default` as a PHP default expression (` = …`), or `''` when there is none to give.
     * `$declaredType` is the property's type as the generator spells it (`array<string>`, `array<string,
     * int>`, …): a container default is written as it is held from it ({@see containerDefaultLiteral()}).
     */
    public function renderDefaultValue(mixed $defaultValue, string $phpType, string $declaredType): string
    {
        if ($defaultValue === null) {
            return '';
        }

        // A temporal default is NOT an enum case, and the branch below would name one that does not
        // exist: `format: date, default: "2020-01-01"` produced
        // `DateTimeImmutable::VALUE_2020_01_01` — a fatal on class load in symfony mode and on the
        // first defaulted construction in runtime and laravel. Measured in all three. `new` is legal
        // in a PARAMETER default (PHP 8.1), which is where those two put it.
        if ($phpType === 'DateTimeImmutable') {
            return $this->renderTemporalDefaultValue($defaultValue);
        }

        // Handle enum types - need to use the enum case
        if (
            !str_contains($phpType, '|') && !in_array(
                needle: $phpType,
                haystack: ['int', 'float', 'string', 'bool', 'array', 'mixed'],
                strict: true,
            )
        ) {
            // It's an enum or custom type. Resolve the case name against the registered enum so the
            // default references the same case the enum declares (honouring x-enum-varnames). Fall
            // back to value-derived naming for enums not registered here (e.g. external types).
            if (is_string($defaultValue) || is_int($defaultValue)) {
                $enumCaseName = $this->enums->resolveEnumCaseNameForValue($phpType, $defaultValue);
                if ($enumCaseName === null) {
                    $usedNames = [];
                    $enumCaseName = EnumRegistry::buildEnumCaseName($defaultValue, $usedNames);
                }
                return ' = ' . $phpType . '::' . $enumCaseName;
            }
        }

        // Handle scalar types
        if ($phpType === 'int') {
            return ' = ' . PhpEmission::numericLiteral((int)$defaultValue);
        }

        if ($phpType === 'float') {
            return ' = ' . (float)$defaultValue;
        }

        if ($phpType === 'bool') {
            return $defaultValue === true ? ' = true' : ' = false';
        }

        if ($phpType === 'string') {
            $escaped = PhpEmission::escapeSingleQuoted((string)$defaultValue);
            return " = '" . $escaped . "'";
        }

        if ($phpType === 'array') {
            // A container the property holds in another form (objects, enum cases, dates) keeps the
            // empty default it always had: no constant expression builds those.
            return ' = ' . ($this->containerDefaultLiteral(default: $defaultValue, declaredType: $declaredType) ?? '[]');
        }

        return '';
    }

    /**
     * A container `default` as the property holds it, as a PHP literal: `[]`, or a list
     * (`array<V>`) or a map (`array<string, V>`) of plain scalars V as the document lists them. Null
     * for a default the property holds in another form — items that are objects, enum cases or dates —
     * or that does not have the container's shape. A valid `type: array, default: ["a"]` was `= []`.
     */
    public function containerDefaultLiteral(mixed $default, string $declaredType): ?string
    {
        if (!is_array($default)) {
            return null;
        }
        if ($default === []) {
            return '[]';
        }
        $type = ltrim($declaredType, '?\\');
        if (!str_starts_with($type, 'array<') || !str_ends_with($type, '>')) {
            return null;
        }
        $inner = substr($type, 6, -1);
        $isMap = str_starts_with($inner, 'string, ');
        $item = $isMap ? substr($inner, strlen('string, ')) : $inner;
        if (!$isMap && (str_contains($item, ',') || !array_is_list($default))) {
            return null;
        }
        $nullableItems = str_starts_with($item, '?') || str_ends_with($item, '|null');
        $item = preg_replace('/^\?|\|null$/', '', $item) ?? $item;
        $entries = [];
        foreach ($default as $key => $value) {
            $fits = match ($item) {
                'int' => is_int($value),
                'float' => is_int($value) || is_float($value),
                'string' => is_string($value),
                'bool' => is_bool($value),
                default => false,
            } || ($value === null && $nullableItems);
            if (!$fits) {
                return null;
            }
            $literal = match (true) {
                $value === null => 'null',
                is_float($value) || ($item === 'float' && is_int($value)) => var_export((float)$value, true),
                default => var_export($value, true),
            };
            $entries[] = $isMap ? var_export((string)$key, true) . ' => ' . $literal : $literal;
        }

        return '[' . implode(', ', $entries) . ']';
    }

    /**
     * A `format: date` / `date-time` default as a constructor-parameter default expression.
     *
     * Parsed here rather than trusted: a document may carry anything under `default`, and a value
     * `DateTimeImmutable` cannot read would move the failure from generation time (where the spec
     * author can see it) to every request. An unusable default is simply not emitted.
     */
    private function renderTemporalDefaultValue(mixed $defaultValue): string
    {
        if (!is_string($defaultValue) || $defaultValue === '') {
            return '';
        }

        try {
            new DateTimeImmutable($defaultValue);
        } catch (Exception) {
            return '';
        }

        return " = new DateTimeImmutable('" . PhpEmission::escapeSingleQuoted($defaultValue) . "')";
    }
}
