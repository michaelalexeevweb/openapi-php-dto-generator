<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Command\Schema;

use OpenapiPhpDtoGenerator\Command\Emit\PhpEmission;
use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Command\Generation\DocumentLoader;
use OpenapiPhpDtoGenerator\Command\Generation\GenerationConfig;
use OpenapiPhpDtoGenerator\Command\Generation\GenerationRun;
use OpenapiPhpDtoGenerator\Schema\SchemaClassifier;
use OpenapiPhpDtoGenerator\Schema\SchemaKinds;
use OpenapiPhpDtoGenerator\Service\DtoSchemaKeywords;

/**
 * Union branches, as the emitters see them: the branch a union is written as — a scalar alias or a
 * free-form object inlined, a shared-member union spelled out, enum references spelled out, the members
 * a branch groups, whether a branch admits a list, an object or null — the required names a union
 * leaves undeclared, and the union questions the Laravel emitters ask (undiscriminated union classes,
 * component members, classes that cannot be hydrated).
 *
 * Made per run with the run's config, state, registry services and inheritance
 * (`DtoGenerator::beginRun()`).
 *
 * @phpstan-import-type SchemaProperty from GenerateDtoCommand
 *
 * @internal
 */
final class UnionModel
{
    /**
     * A discriminator's values: the mapping's keys, in the order the tag's own enum lists them (5.3.6),
     * then any key the enum does not list, in mapping order. In mapping order alone the refusal's
     * sentence named the values otherwise than the schema did.
     *
     * @param array<array-key, mixed> $mapping
     * @return list<string>
     */
    public static function discriminatorValues(array $mapping, mixed $tagEnum): array
    {
        $values = array_map('strval', array_keys($mapping));
        if (!is_array($tagEnum)) {
            return $values;
        }
        $listed = [];
        foreach ($tagEnum as $member) {
            if (is_scalar($member) && in_array((string)$member, $values, true) && !in_array((string)$member, $listed, true)) {
                $listed[] = (string)$member;
            }
        }

        return [...$listed, ...array_values(array_diff($values, $listed))];
    }

    /**
     * The values of the discriminator `$className` declares, in the order its tag's enum lists them
     * (`discriminatorValues()`).
     *
     * @param array<array-key, mixed> $mapping
     * @return list<string>
     */
    public function discriminatorValuesOf(string $className, string $tag, array $mapping): array
    {
        $schema = $this->run->rawSchemasByClass()[$className] ?? $this->run->dtoSchemas()[$className] ?? null;

        return self::discriminatorValues(
            mapping: $mapping,
            tagEnum: is_array($schema) ? $this->registry->tagEnum(schema: $schema, tag: $tag) : null,
        );
    }

    /**
     * Whether a discriminator's tag is already held to exactly the mapping's values by its own enum, so a
     * second enum of those values beside it only repeats the check (5.3.6).
     *
     * @param array<array-key, mixed> $mapping
     */
    public static function tagEnumIsMapping(array $mapping, mixed $tagEnum): bool
    {
        if (!is_array($tagEnum)) {
            return false;
        }
        $values = array_map('strval', array_keys($mapping));
        $listed = array_map(static fn(mixed $member): ?string => is_scalar($member) ? (string)$member : null, array_values($tagEnum));
        sort($values);
        $listed = array_values(array_unique(array_filter($listed, static fn(?string $member): bool => $member !== null)));
        sort($listed);

        return $values === $listed;
    }

    /**
     * The keywords a branch of assertions alone holds: none of them shapes an object, so nothing is built
     * from such a branch ({@see laravelUnionComponentLeaves()}).
     */
    private const array CLASSLESS_BRANCH_KEYWORDS = [
        'required', 'not', 'minProperties', 'maxProperties', 'dependentRequired', 'if', 'then', 'else', 'description', 'title',
        'minimum', 'maximum', 'exclusiveMinimum', 'exclusiveMaximum', 'multipleOf', 'minLength', 'maxLength', 'pattern', 'format',
        'minItems', 'maxItems', 'uniqueItems', 'contains', 'minContains', 'maxContains', 'enum', 'const',
        // A list's keywords judge no object either (5.3.4: `allOf: [{items: false}, …]`).
        'items', 'prefixItems', 'unevaluatedItems',
    ];

    private bool $sawClasslessBranch = false;

    /** Whether a branch `laravelUnionComponentLeaves()` names no class for admits a JSON object. */
    private bool $sawClasslessObjectBranch = false;

    /** @var array<string, bool> union component => whether a branch of it names no class */
    private array $classlessBranchUnions = [];

    /** @var array<string, bool> union component => whether a branch of it that names no class admits an object */
    private array $classlessObjectBranchUnions = [];

    public function __construct(
        private readonly GenerationConfig $config,
        private readonly GenerationRun $run,
        private readonly SchemaShapes $shapes,
        private readonly SchemaRegistry $registry,
        private readonly InheritanceModel $inheritance,
        private readonly SchemaClassifier $schemaClassifier,
    ) {
    }

    /**
     * @param array<mixed> $branches
     */
    public function unionHasReferenceBranch(array $branches): bool
    {
        foreach ($branches as $branch) {
            if (is_array($branch) && array_key_exists('$ref', $branch)) {
                return true;
            }
        }

        return false;
    }

    /**
     * True when a property must be present in a REQUEST.
     *
     * `required` in the document does not answer that. OpenAPI: "If the property is marked as
     * readOnly being true and is in the required list, the required will take effect on the response
     * only." A readOnly property is server-owned, so a request that omits it is valid, and every
     * input-facing decision — constructor optionality, a `present` rule, a NotNull assertion, an
     * entry in a validation schema's `required` list — has to ask THIS instead.
     *
     * Runtime mode expresses the same rule through the `UnsetValue` sentinel; no other mode has one,
     * so there the property becomes plainly optional and nullable. Emitted as required it was worse
     * than wrong: laravel mode fed the constructor `serverId: null` for a `readonly int`, which is a
     * TypeError on every hydration, and symfony mode could not denormalize the class at all.
     *
     * @param SchemaProperty $property
     */
    public function propertyIsRequiredOnInput(array $property): bool
    {
        // Laravel, laravel-data and yii3 mode: a required property with a schema default takes the default
        // when the key is absent, as runtime does — `present` refused a body without `perPage` there. Symfony
        // does for a parameter (5.3.3: a required constructor argument refused a query without it), where only
        // the serializer calls the constructor; a body keeps demanding the property (README.symfony). The
        // generation warning names the schema.
        $parameter = ($property['inQuery'] ?? false) === true || ($property['inPath'] ?? false) === true
            || ($property['inHeader'] ?? false) === true || ($property['inCookie'] ?? false) === true;
        if (
            ($property['default'] ?? null) !== null
            && (
                in_array($this->config->mode, [GenerateDtoCommand::ATTRIBUTE_MODE_LARAVEL, GenerateDtoCommand::ATTRIBUTE_MODE_LARAVEL_DATA, GenerateDtoCommand::ATTRIBUTE_MODE_YII3], true)
                || ($this->config->mode === GenerateDtoCommand::ATTRIBUTE_MODE_SYMFONY && $parameter)
            )
        ) {
            return false;
        }

        return $property['required'] === true && ($property['readOnly'] ?? false) !== true;
    }

    /**
     * A `type: object` + `additionalProperties` schema (a string-keyed map) is represented as the
     * generic type `array<string, V>`. Such a field must serialize as a JSON object, not a JSON
     * array — otherwise dense integer-like keys (0, 1, 2, …) make json_encode emit a list and the
     * map's keys are lost.
     */
    public function isMapType(string $type): bool
    {
        return str_starts_with($type, 'array<string, ');
    }

    /**
     * True when a `oneOf`/`anyOf` property admits a wire shape that is NOT a JSON array — a map, an
     * object or a scalar. The PHP type cannot answer this: a union of `type: array` and
     * `type: object` collapses to a bare `array` (every generic branch is widened to `array` and the
     * duplicates fold into one), which is indistinguishable from a plain list, while `isMap` only
     * recognises `array<string, V>`. Such a property therefore fell through to "list" and was
     * reindexed on the way out, which destroys a map's keys. It must be serialized RAW instead:
     * `array_values()` breaks the map branch, `(object)` breaks the list branch, and only the value
     * itself knows which branch it is.
     *
     * @param array<string, mixed> $propertySchema
     */
    public function unionAdmitsNonListShape(array $propertySchema): bool
    {
        foreach (['oneOf', 'anyOf'] as $keyword) {
            $variants = $propertySchema[$keyword] ?? null;
            if (!is_array($variants)) {
                continue;
            }

            foreach ($variants as $variant) {
                if (!is_array($variant) || SchemaBranches::isNullUnionBranch($this->schemaClassifier, $variant)) {
                    continue;
                }

                if (!$this->unionBranchIsList($variant, [])) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether ONE union branch promises a JSON array. Unknown shapes (an external `$ref`, a
     * `$ref` cycle) answer false: raw pass-through is the safe side — it can only lose a
     * reindex, never a key.
     *
     * @param array<string, mixed> $branch
     * @param array<int, string> $visitedRefs
     */
    private function unionBranchIsList(array $branch, array $visitedRefs): bool
    {
        $isNestedUnion = false;
        foreach (['oneOf', 'anyOf'] as $keyword) {
            $variants = $branch[$keyword] ?? null;
            if (!is_array($variants)) {
                continue;
            }

            $isNestedUnion = true;
            foreach ($variants as $variant) {
                if (!is_array($variant) || SchemaBranches::isNullUnionBranch($this->schemaClassifier, $variant)) {
                    continue;
                }

                if (!$this->unionBranchIsList($variant, $visitedRefs)) {
                    return false;
                }
            }
        }

        if ($isNestedUnion) {
            return true;
        }

        $ref = $branch['$ref'] ?? null;
        if (is_string($ref)) {
            $definition = $this->shapes->localSchemaDefinitionForRef($ref);
            if ($definition === null || in_array($ref, $visitedRefs, true)) {
                return false;
            }

            $visitedRefs[] = $ref;

            return $this->unionBranchIsList($definition, $visitedRefs);
        }

        $type = $branch['type'] ?? null;
        if (is_array($type)) {
            // OAS 3.1 type union (`type: [array, object]`): a list only when every member says so.
            $sawArray = false;
            foreach ($type as $member) {
                if ($member === 'null') {
                    continue;
                }

                if ($member !== 'array') {
                    return false;
                }

                $sawArray = true;
            }

            return $sawArray;
        }

        return $type === 'array';
    }

    /**
     * A union Symfony holds as the decoded array: a `$ref` to an enum component as a BRANCH of a union
     * below it — `gibbon: {anyOf: [{$ref: Rank, multipleOf: 2}, {type: null}]}` on an inline object
     * branch — spelled as the enum's members, the keywords beside the reference kept, at any depth.
     * The array never holds the PHP enum, so "is a Rank" refused every valid `-10`; and a property that
     * only names the enum was left unchecked where the class it sits on is held decoded.
     *
     * @param array<string, mixed> $schema
     * @return array<string, mixed>
     */
    public function withEnumReferencesSpelledOut(array $schema, int $depth = 0): array
    {
        if ($depth >= 16) {
            return $schema;
        }
        $ref = $schema['$ref'] ?? null;
        if (is_string($ref)) {
            $enum = $this->run->enumSchemas()[$this->registry->schemaRefToClassName($ref, $this->run->extraction->constraintSourceFile ?? $this->run->rootSpecFile())] ?? null;
            if (!is_array($enum) || (is_array($schema['enum'] ?? null) && $schema['enum'] !== [])) {
                return $schema;
            }
            $spelled = [];
            foreach ($schema as $keyword => $value) {
                if ($keyword !== '$ref') {
                    $spelled[$keyword] = $value;
                }
            }
            $spelled['type'] = $enum['type'] === 'int' ? 'integer' : 'string';
            $spelled['enum'] = array_values($enum['values']);
            $spelled['x-php-inline-enum'] = true;
            if ($this->schemaClassifier->componentAdmitsNull($this->registry->localComponentDefinition($ref) ?? [])) {
                $spelled['nullable'] = true;
            }

            return $spelled;
        }
        foreach (['oneOf', 'anyOf', 'allOf'] as $keyword) {
            if (is_array($schema[$keyword] ?? null)) {
                $schema[$keyword] = array_map(
                    callback: fn(mixed $branch): mixed => is_array($branch) ? $this->withEnumReferencesSpelledOut($branch, $depth + 1) : $branch,
                    array: $schema[$keyword],
                );
            }
        }
        foreach (['properties', 'patternProperties'] as $keyword) {
            if (is_array($schema[$keyword] ?? null)) {
                $schema[$keyword] = array_map(
                    callback: fn(mixed $property): mixed => is_array($property) ? $this->withEnumReferencesSpelledOut($property, $depth + 1) : $property,
                    array: $schema[$keyword],
                );
            }
        }
        foreach (['items', 'additionalProperties'] as $keyword) {
            if (is_array($schema[$keyword] ?? null)) {
                $schema[$keyword] = $this->withEnumReferencesSpelledOut($schema[$keyword], $depth + 1);
            }
        }

        return $schema;
    }

    /**
     * Runtime, yii3, and a union Symfony holds as the decoded array: an inline object union branch with
     * the enums of its properties kept as members — an inline `enum`, a `$ref` to an enum
     * component, and an `enum` beside a `$ref` — at any depth of inline objects.
     *
     * Each such property becomes a PHP enum, so the extraction drops its members as the type's
     * business. A branch spelled out rather than marked as its class (`withOwnUnionBranchClassMarked()`)
     * is the check the payload meets as a plain array, where no enum type was ever built: the branch
     * read `{egret: {type: integer}}` and passed `-84` for `enum: [-18]`. Kept, the members also judge
     * a built class, whose enum value the validator compares by its backing value.
     *
     * @param array<string, mixed> $schema
     * @return array<string, mixed>
     */
    public function withPropertyEnumsSpelledOut(array $schema): array
    {
        if (!is_array($schema['properties'] ?? null)) {
            return $schema;
        }
        $properties = [];
        foreach ($schema['properties'] as $name => $property) {
            if (!is_array($property)) {
                $properties[$name] = $property;

                continue;
            }
            $ref = $property['$ref'] ?? null;
            if (is_string($ref)) {
                $className = $this->registry->schemaRefToClassName($ref, $this->run->extraction->constraintSourceFile ?? $this->run->rootSpecFile());
                $enum = $this->run->enumSchemas()[$className] ?? null;
                $hasSiblingEnum = is_array($property['enum'] ?? null) && $property['enum'] !== [];
                // The keywords beside the reference — a `description`, a `title` — go along with the
                // members. Kept as the raw `$ref` instead, the property was scrubbed with it, and a raw
                // held nested-union member took `{"walrus": "zzq"}` for `enum: [amber, teal]`.
                $siblings = [];
                foreach ($property as $keyword => $value) {
                    if ($keyword !== '$ref') {
                        $siblings[$keyword] = $value;
                    }
                }
                $properties[$name] = is_array($enum) && !$hasSiblingEnum
                    ? [
                        ...$siblings,
                        'type' => $enum['type'] === 'int' ? 'integer' : 'string',
                        'enum' => array_values($enum['values']),
                        'x-php-inline-enum' => true,
                        ...($this->schemaClassifier->componentAdmitsNull($this->registry->localComponentDefinition($ref) ?? []) ? ['nullable' => true] : []),
                    ]
                    : $property;
                // A `$ref` with an `enum` beside it (an OpenAPI 3.1 sibling, which asserts) is a PHP enum
                // of its own as well: its members are kept the same way as an inline `enum`'s.
                if ($hasSiblingEnum) {
                    $properties[$name]['x-php-inline-enum'] = true;
                }

                continue;
            }
            if (is_array($property['enum'] ?? null) && $property['enum'] !== []) {
                $property['x-php-inline-enum'] = true;
            }
            $properties[$name] = $this->withPropertyEnumsSpelledOut($property);
        }
        $schema['properties'] = $properties;

        return $schema;
    }

    /**
     * Runtime: a `oneOf` branch that is itself an `anyOf` stands for every class its members became, and
     * says so — `x-php-union-members` lists them — so `DtoDeserializer` counts them as ONE branch.
     *
     * The members of the nested union are members of the property's PHP type beside the other branches'
     * (`ProbeNewt|ProbeNewtAnyOf1|ProbeNewtAnyOf2`). Counted one by one, a payload two members of the
     * same `anyOf` accept matched "more than one oneOf branch", and the valid payload was refused. A
     * nested `oneOf` is left alone: two of its members accepting a payload is a refusal there too.
     *
     * The other way round, an `anyOf` branch that is itself a `oneOf` lists its classes in
     * `x-php-one-of-members`: under the `anyOf` the deserializer took the first class that accepted the
     * payload, and a payload two of that `oneOf`'s classes accept passed.
     *
     * @param array<string, mixed> $constraints
     * @param array<string, mixed> $propertySchema
     * @return array<string, mixed>
     */
    public function withUnionBranchMembersGrouped(array $constraints, array $propertySchema, string $type, string $ownerClassName): array
    {
        $outer = is_array($propertySchema['oneOf'] ?? null) ? 'oneOf' : 'anyOf';
        [$inner, $marker] = $outer === 'oneOf' ? ['anyOf', 'x-php-union-members'] : ['oneOf', 'x-php-one-of-members'];
        $variants = $propertySchema[$outer] ?? null;
        $branches = $constraints[$outer] ?? null;
        if (
            $this->config->mode !== GenerateDtoCommand::ATTRIBUTE_MODE_RUNTIME
            || !is_array($variants)
            || !array_is_list($variants)
            || !is_array($branches)
            || !array_is_list($branches)
            || count($branches) < count($variants)
        ) {
            return $constraints;
        }
        $typeMembers = array_values(array_filter(
            array: explode('|', ltrim($type, '?')),
            callback: static fn(string $member): bool => $member !== 'null',
        ));
        $membersByBranch = $this->run->unionMembersByBranch()[$ownerClassName . '|' . implode('|', $typeMembers)] ?? [];
        foreach ($variants as $index => $variant) {
            if (!is_array($variant) || !is_array($variant[$inner] ?? null) || !is_array($branches[$index])) {
                continue;
            }
            // A discriminated `oneOf` picks its member by the tag: two members are no second match.
            if ($inner === 'oneOf' && array_key_exists('discriminator', $variant)) {
                continue;
            }
            $classes = [];
            foreach ($membersByBranch[$index] ?? [] as $member) {
                if (array_key_exists($member, $this->run->dtoSchemas())) {
                    $classes[] = ltrim(($this->run->schemaNamespaces()[$member] ?? $this->run->baseNamespace()) . '\\' . $member, '\\');
                }
            }
            if (count($classes) > 1) {
                $branches[$index][$marker] = $classes;
            }
        }
        $constraints[$outer] = $branches;

        return $constraints;
    }

    /**
     * Runtime: a union branch that synthesizes a class of its own — an inline object, a `$ref` with
     * keywords beside it, an `allOf` merged into one object — is "is that class", as a bare `$ref` is.
     *
     * `DtoDeserializer` builds the one class that accepts the payload, and the validator counts the
     * branches again against that BUILT object. Spelled out, a branch judged the object of another
     * class: an open `{type: object, properties: {stoat: …}}` matched a built `{marten: 1}` whose
     * `stoat` the other class had dropped, and an `allOf` around a `$ref` lost its `$ref` half and
     * matched any object — a valid payload was refused as matching two `oneOf` branches. Beside an
     * `array` member the spelling read `type: object`, so the JSON object was taken as a map and the
     * class was never built. Marked, each class judges the value itself, inherited properties, enums
     * and nested references included.
     *
     * The branches that become classes are matched to the classes of the PHP type in order — the type
     * lists its members in branch order, a bare `$ref` naming its own target — and only when the two
     * counts agree. A branch that `require`s a name it does not declare stays spelled out: the class
     * holds no such key, and only the spelling can ask the payload for it.
     *
     * @param array<string, mixed> $constraints
     * @param array<string, mixed> $propertySchema
     * @return array<string, mixed>
     */
    public function withOwnUnionBranchClassMarked(array $constraints, array $propertySchema, string $type, string $ownerClassName): array
    {
        if ($this->config->mode !== GenerateDtoCommand::ATTRIBUTE_MODE_RUNTIME) {
            return $constraints;
        }

        return $this->withUnionBranchClassesMarked(constraints: $constraints, propertySchema: $propertySchema, type: $type, ownerClassName: $ownerClassName);
    }

    /**
     * @param array<string, mixed> $constraints
     * @param array<string, mixed> $propertySchema
     * @return array<string, mixed>
     */
    private function withUnionBranchClassesMarked(array $constraints, array $propertySchema, string $type, string $ownerClassName): array
    {
        foreach (['oneOf', 'anyOf'] as $unionKey) {
            $variants = $propertySchema[$unionKey] ?? null;
            $branches = $constraints[$unionKey] ?? null;
            if (!is_array($variants) || !array_is_list($variants) || !is_array($branches) || !array_is_list($branches) || count($branches) < count($variants)) {
                continue;
            }
            $classes = $this->unionBranchClasses(variants: $variants, type: $type, ownerClassName: $ownerClassName);
            if ($classes === []) {
                continue;
            }
            foreach ($classes as $branchIndex => $branchClass) {
                $variant = $variants[$branchIndex];
                if (!is_array($variant)) {
                    continue;
                }
                $marker = ['x-php-instanceof' => ltrim(($this->run->schemaNamespaces()[$branchClass] ?? $this->run->baseNamespace()) . '\\' . $branchClass, '\\')];
                // A `required` name the branch does not declare has no slot in its class: building the
                // class says nothing about it, so the marker keeps it, for the raw payload to answer.
                // Dropped, `{$ref: Teal, required: [zebu]}` matched `{"marten": 1}`.
                $undeclaredRequired = $this->undeclaredRequiredNames($variant);
                if ($undeclaredRequired !== []) {
                    $marker['required'] = $undeclaredRequired;
                }
                $branch = $branches[$branchIndex];
                // The class says nothing of null, its schema may: `{allOf: [{type: [object, null]}], …}` as a branch
                // took the null as the class was built, and the marker refused it (5.3.4).
                if (is_array($branch) && ($this->schemaClassifier->honoursNullable($branch) || $this->schemaClassifier->componentAdmitsNull($variant))) {
                    $marker['nullable'] = true;
                }
                $branches[$branchIndex] = $marker;
            }
            $constraints[$unionKey] = $branches;
        }

        return $constraints;
    }

    /**
     * The branches of a property's `oneOf` / `anyOf` written in place as a plain object that the generator wrote a
     * class for, by union keyword and branch index: what the framework modes write once per class file and point at,
     * instead of spelling the branch out again in every class above it (`InlineBranchFolds`, 5.4.0).
     *
     * @param array<string, mixed> $propertySchema
     * @return array<string, array<int, string>>
     */
    public function inlineUnionBranchClasses(array $propertySchema, string $type, string $ownerClassName): array
    {
        $found = [];
        foreach (['oneOf', 'anyOf'] as $unionKey) {
            $variants = $propertySchema[$unionKey] ?? null;
            if (!is_array($variants) || !array_is_list($variants)) {
                continue;
            }
            foreach ($this->unionBranchClasses(variants: $variants, type: $type, ownerClassName: $ownerClassName) as $index => $branchClass) {
                if ($this->isInlineClassBranch($variants[$index])) {
                    $found[$unionKey][$index] = $branchClass;
                }
            }
        }

        return $found;
    }

    /**
     * The union branches that become classes, matched to the classes of the PHP type in order — the type lists its
     * members in branch order, a bare `$ref` naming its own target — and only when the two counts agree and no
     * other branch holds an object as the decoded array; by branch index. Empty otherwise.
     *
     * @param list<mixed> $variants
     * @return array<int, string>
     */
    private function unionBranchClasses(array $variants, string $type, string $ownerClassName): array
    {
        $typeMembers = explode('|', ltrim($type, '?'));
        $classIndexes = [];
        $namedByOthers = [];
        foreach ($variants as $index => $variant) {
            if (is_bool($variant)) {
                continue;
            }
            // A non-schema branch is skipped by the extraction, and the indexes no longer line up.
            if (!is_array($variant)) {
                return [];
            }
            if ($this->inheritance->unionBranchTypeOfItsOwn($variant, $ownerClassName) === 'class') {
                $classIndexes[] = $index;

                continue;
            }
            // `allOf: [{$ref: Teal}]` is Teal wrapped, typed and marked as the bare `$ref`: read as a
            // branch of no class, its untyped `allOf` admitted an object and the union stayed
            // spelled out, so the open object beside it matched the built Teal as well.
            $ref = $this->shapes->referenceOrSingleRefAllOf($variant);
            $referencedClass = is_string($ref)
                ? $this->registry->schemaRefToClassName($ref, $this->shapes->getSchemaSourceFile($ownerClassName) ?? $this->run->rootSpecFile())
                : null;
            if ($referencedClass !== null) {
                $namedByOthers[] = $referencedClass;
            }
            // A branch that holds an object as the decoded array — a map, a free-form object, a
            // nested union — leaves a payload no class was built from, where a marked branch is
            // undecided: only the spelling can still refuse it.
            $heldAs = $referencedClass !== null && in_array($referencedClass, $typeMembers, true)
                ? null
                : (is_string($ref) ? $this->registry->localComponentDefinition($ref) : $variant);
            if ($heldAs !== null && $this->unionBranchAdmitsAnObject($heldAs)) {
                return [];
            }
        }
        $candidates = array_values(array_filter(
            array: $typeMembers,
            callback: fn(string $member): bool => array_key_exists($member, $this->run->dtoSchemas()) && !in_array($member, $namedByOthers, true),
        ));
        if ($classIndexes === [] || count($candidates) !== count($classIndexes)) {
            return [];
        }

        return array_combine($classIndexes, $candidates);
    }

    /**
     * Whether a union branch that is no class of its own may still take a JSON object: `type: object`
     * (a map, a free-form object), or no type at all beside no `enum` / `const`.
     *
     * An untyped branch composed of others is typed by them, as `DtoDeserializer::declaredBranchTypes()`
     * and `unionBranchTypes()` read it: every `allOf` member constrains, so one that admits no object
     * excludes it, and a nested `oneOf` / `anyOf` admits one only through a branch that does. Read by
     * the top-level `type` alone, `allOf: [{type: string}]` and `oneOf: [string, integer]` counted as
     * admitting an object, the union beside them was never marked, and a class branch spelled out by
     * its siblings let `{"tern": "c0"}` past the `maxLength: 1` of the class it extends.
     *
     * @param array<string, mixed> $branch
     */
    private function unionBranchAdmitsAnObject(array $branch, int $depth = 0): bool
    {
        $type = $branch['type'] ?? null;
        if ($type !== null) {
            return $type === 'object' || (is_array($type) && in_array('object', $type, true));
        }
        if (array_key_exists('enum', $branch) || array_key_exists('const', $branch) || SchemaBranches::isNullOnlyBranch($branch)) {
            return false;
        }
        // Past the probe depth nothing more is known, and an untyped branch admits.
        if ($depth >= DocumentLoader::SHAPE_PROBE_DEPTH) {
            return true;
        }
        foreach (is_array($branch['allOf'] ?? null) ? $branch['allOf'] : [] as $member) {
            if ($member === false) {
                return false;
            }
            if (!is_array($member)) {
                continue;
            }
            /** @var array<string, mixed> $member */
            if (!$this->unionBranchAdmitsAnObject($member, $depth + 1)) {
                return false;
            }
        }
        foreach (['oneOf', 'anyOf'] as $unionKey) {
            $subBranches = $branch[$unionKey] ?? null;
            if (!is_array($subBranches) || $subBranches === []) {
                continue;
            }
            $someAdmits = false;
            foreach ($subBranches as $subBranch) {
                if (!is_bool($subBranch) && !is_array($subBranch)) {
                    continue;
                }
                /** @var array<string, mixed>|bool $subBranch */
                if ($subBranch === true || (is_array($subBranch) && $this->unionBranchAdmitsAnObject($subBranch, $depth + 1))) {
                    $someAdmits = true;

                    break;
                }
            }
            if (!$someAdmits) {
                return false;
            }
        }

        return true;
    }

    /**
     * A union branch written in place as a plain object, no reference, composition or required name it does not
     * declare: the class the generator wrote for it is that branch, and nothing else.
     */
    private function isInlineClassBranch(mixed $branch): bool
    {
        return is_array($branch)
            && array_intersect(array_keys($branch), ['$ref', 'allOf', 'anyOf', 'oneOf', 'not', 'if', 'then', 'else', 'discriminator']) === []
            && $this->undeclaredRequiredNames($branch) === [];
    }

    /**
     * The names a branch lists in `required` — its own and its `allOf` members' — that none of its
     * `properties` declares, the properties of a `$ref` target and of `allOf` members counted. A
     * reference this document cannot resolve declares nothing that is known, so its names all count.
     *
     * @param array<mixed> $branch
     * @return list<string>
     */
    public function undeclaredRequiredNames(array $branch): array
    {
        $declared = $this->declaredPropertyNames($branch);
        $undeclared = [];
        foreach ($this->requiredNamesThroughAllOf($branch) as $name) {
            if (!in_array($name, $declared, true) && !in_array($name, $undeclared, true)) {
                $undeclared[] = $name;
            }
        }

        return $undeclared;
    }

    /**
     * @param array<mixed> $schema
     * @return list<string>
     */
    private function requiredNamesThroughAllOf(array $schema, int $depth = 0): array
    {
        $names = array_values(array_filter(
            array: is_array($schema['required'] ?? null) ? $schema['required'] : [],
            callback: is_string(...),
        ));
        if ($depth >= DocumentLoader::SHAPE_PROBE_DEPTH) {
            return $names;
        }
        foreach (is_array($schema['allOf'] ?? null) ? $schema['allOf'] : [] as $member) {
            if (is_array($member)) {
                $names = [...$names, ...$this->requiredNamesThroughAllOf($member, $depth + 1)];
            }
        }

        return $names;
    }

    /**
     * The property names a schema declares: its `properties`, its `allOf` members' and those of the
     * component a `$ref` names, at any depth.
     *
     * @param array<mixed> $schema
     * @return list<string>
     */
    private function declaredPropertyNames(array $schema, int $depth = 0): array
    {
        $names = array_map(strval(...), array_keys(is_array($schema['properties'] ?? null) ? $schema['properties'] : []));
        if ($depth >= DocumentLoader::SHAPE_PROBE_DEPTH) {
            return $names;
        }
        $ref = $schema['$ref'] ?? null;
        $target = is_string($ref) ? $this->registry->localComponentDefinition($ref) : null;
        if ($target !== null) {
            $names = [...$names, ...$this->declaredPropertyNames($target, $depth + 1)];
        }
        foreach (is_array($schema['allOf'] ?? null) ? $schema['allOf'] : [] as $member) {
            if (is_array($member)) {
                $names = [...$names, ...$this->declaredPropertyNames($member, $depth + 1)];
            }
        }

        return $names;
    }

    /**
     * Whether an inline object branch lists in `required` a name its `properties` do not declare.
     *
     * @param array<mixed> $branch
     */
    public function requiresAnUndeclaredName(array $branch): bool
    {
        $required = is_array($branch['required'] ?? null) ? $branch['required'] : [];
        $declared = is_array($branch['properties'] ?? null) ? $branch['properties'] : [];
        foreach ($required as $name) {
            if (!is_string($name) || !array_key_exists($name, $declared)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A union branch that only adds `null`: `{type: null}`, or the 3.0 idiom `{nullable: true}` with
     * nothing else that would type it — the two `resolveComposedUnionPropertyType()` skips.
     *
     * @param array<string, mixed> $branch
     */
    public function isNullBranch(array $branch): bool
    {
        return SchemaBranches::isNullUnionBranch(schemaClassifier: $this->schemaClassifier, variant: $branch);
    }

    /**
     * A `type` list beside a `$ref` narrows the referenced schema, as every sibling keyword does under
     * JSON Schema 2020-12 — it cannot widen it. `{$ref: Swatch, type: [object, "null"]}` against a
     * `type: object` component admits no null: both have to hold. Read as a nullable reference, it
     * admitted `null` in every mode, and a scalar alias spelled so admitted it in yii3. `null` is
     * dropped from the list where the component's own `type` excludes it. 3.0's `nullable: true`
     * beside a `$ref` is untouched — README.validation explains that deliberate deviation.
     *
     * @param array<string, mixed> $propertySchema
     * @return array<string, mixed>
     */
    public function withoutNullTheReferenceRefuses(array $propertySchema): array
    {
        $ref = $propertySchema['$ref'] ?? null;
        $type = $propertySchema['type'] ?? null;
        if (!is_string($ref) || !is_array($type) || !in_array('null', $type, true)) {
            return $propertySchema;
        }
        $definition = $this->shapes->localSchemaDefinitionForRef($ref);
        $referencedType = $definition['type'] ?? null;
        if ($definition === null || $referencedType === null || $this->schemaClassifier->declaresNull($definition) || $this->schemaClassifier->componentAdmitsNull($definition)) {
            return $propertySchema;
        }

        $narrowed = array_values(array_filter($type, static fn(mixed $member): bool => $member !== 'null'));
        $propertySchema['type'] = count($narrowed) === 1 ? $narrowed[0] : $narrowed;

        return $propertySchema;
    }

    /**
     * A property that is a pure `$ref` to a free-form object component gets the referenced schema
     * inlined. Resolving the type alone is not enough: the constraints are read from the property
     * schema, and a bare `$ref` carries none, so the map would lose its `type: object` and the
     * deserializer would then reject a JSON object as "expects array".
     *
     * Sibling keywords on the property win over the referenced schema, per JSON Schema 2020-12.
     *
     * @param array<string, mixed> $propertySchema
     * @return array<string, mixed>
     */
    public function inlineFreeFormObjectRef(array $propertySchema): array
    {
        $ref = $propertySchema['$ref'] ?? null;
        if (!is_string($ref)) {
            return $propertySchema;
        }

        $prefix = '#/components/schemas/';
        if (!str_starts_with($ref, $prefix)) {
            return $propertySchema;
        }

        $definition = $this->run->dtoSchemas()[SchemaNames::schemaClassName(substr($ref, strlen($prefix)))] ?? null;
        if (!is_array($definition) || !$this->shapes->isFreeFormObjectSchema($definition)) {
            return $propertySchema;
        }

        $propertySchema = array_diff_key($propertySchema, ['$ref' => true]);

        // Its values read as the type reads them, as for a list alias (`inlineArrayAliasForConstraints()`):
        // a value `$ref` to a class component that admits null — `type: [object, null]`, 3.0 `nullable:
        // true` — admits a null value. Inlined as written, the property was typed `array<string, ?Fern>`
        // while its constraints said only `type: object`, and runtime refused `{"ka": null}`.
        return $propertySchema + $this->shapes->canonicalNullableRefContainers($definition);
    }

    /**
     * Runtime: a `$ref` to a discriminated `oneOf`/`anyOf` component one of whose members does not extend
     * it, spelled as that union inline: a member another discriminated union maps as well, or one that
     * keeps a parent of its own ({@see memberExtendsUnionBase()}).
     *
     * Such a member extends neither base — a class has one parent — so it is no instance of the
     * abstract class the reference names, and a property typed with that class could hold none of its
     * members: every payload was refused as "Discriminator mapping class Circle must extend or
     * implement ShapeA". Inline, the property is typed by its members (`Circle|Square`) and the
     * deserializer picks the member by the tag (`x-discriminator-map`), as for a discriminator written
     * on the property itself. Siblings of the `$ref` (`description`, `nullable`) win.
     *
     * The reference the schema consists of counts as the bare one ({@see unionReferenceTheSchemaConsistsOf()}):
     * `allOf: [$ref Teal]` and `anyOf: [$ref Teal, {type: null}]` kept the base, and a member placed by
     * `--ref` — never linked to it — was refused by runtime and a `TypeError` in laravel and laravel-data.
     *
     * @param array<string, mixed> $propertySchema
     * @return array<string, mixed>
     */
    public function inlineSharedMemberUnionRef(array $propertySchema): array
    {
        $inlined = $this->sharedMemberUnionRefInlined($propertySchema);
        if ($inlined !== $propertySchema) {
            return $inlined;
        }

        return $this->sharedMemberUnionBranchesInlined($propertySchema);
    }

    /**
     * The same union as a BRANCH of another, undiscriminated union — written on the property
     * (`oneOf: [$ref Pet, {type: integer}]`) or a component the property names (`$ref PetOrTag`): the
     * branch is the union inline, so the property is typed by the members (`Cat|Dog|int`) and the tag
     * picks one. Kept as the base, a member placed by `--ref` was refused by runtime ("must extend or
     * implement Pet") and a `TypeError` in laravel and laravel-data, as the bare reference was.
     *
     * @param array<string, mixed> $propertySchema
     * @return array<string, mixed>
     */
    private function sharedMemberUnionBranchesInlined(array $propertySchema): array
    {
        if (!in_array($this->config->mode, [GenerateDtoCommand::ATTRIBUTE_MODE_RUNTIME, GenerateDtoCommand::ATTRIBUTE_MODE_LARAVEL, GenerateDtoCommand::ATTRIBUTE_MODE_LARAVEL_DATA], true)) {
            return $propertySchema;
        }
        $union = $propertySchema;
        $siblings = [];
        $ref = $propertySchema['$ref'] ?? null;
        if (is_string($ref)) {
            $definition = $this->registry->localComponentDefinition($ref);
            if ($definition === null || array_key_exists('discriminator', $definition)) {
                return $propertySchema;
            }
            $union = $definition;
            foreach ($propertySchema as $keyword => $value) {
                if ($keyword !== '$ref') {
                    $siblings[$keyword] = $value;
                }
            }
        }
        if (array_key_exists('discriminator', $union)) {
            return $propertySchema;
        }
        $changed = false;
        foreach (['oneOf', 'anyOf'] as $keyword) {
            $branches = $union[$keyword] ?? null;
            if (!is_array($branches) || !array_is_list($branches)) {
                continue;
            }
            foreach ($branches as $index => $branch) {
                if (!is_array($branch) || !is_string($branch['$ref'] ?? null)) {
                    continue;
                }
                $inlinedBranch = $this->sharedMemberUnionRefInlined($branch);
                if ($inlinedBranch !== $branch) {
                    $branches[$index] = $inlinedBranch;
                    $changed = true;
                }
            }
            $union[$keyword] = $branches;
        }

        return $changed ? $siblings + $union : $propertySchema;
    }

    /**
     * @param array<string, mixed> $propertySchema
     * @return array<string, mixed>
     */
    private function sharedMemberUnionRefInlined(array $propertySchema): array
    {
        $reference = $this->unionReferenceTheSchemaConsistsOf($propertySchema);
        if (!in_array($this->config->mode, [GenerateDtoCommand::ATTRIBUTE_MODE_RUNTIME, GenerateDtoCommand::ATTRIBUTE_MODE_LARAVEL, GenerateDtoCommand::ATTRIBUTE_MODE_LARAVEL_DATA], true) || $reference === null) {
            return $propertySchema;
        }
        $baseClass = $this->componentClassOfReference($reference['ref']);
        if ($baseClass === null) {
            return $propertySchema;
        }
        $definition = $this->run->dtoSchemas()[$baseClass] ?? null;
        $mapping = $this->run->discriminatorSchemas()[$baseClass]['mapping'] ?? null;
        if (!is_array($definition) || !is_array($mapping) || !$this->inheritance->isOneOfDiscriminatorBase($baseClass)) {
            return $propertySchema;
        }
        $sharesAMember = false;
        foreach ($mapping as $memberClass) {
            if (!$this->inheritance->memberExtendsUnionBase($memberClass, $baseClass)) {
                $sharesAMember = true;
            }
        }
        if (!$sharesAMember) {
            return $propertySchema;
        }
        $inlined = [];
        foreach ($propertySchema as $keyword => $value) {
            if (!in_array($keyword, $reference['wrappers'], true)) {
                $inlined[$keyword] = $value;
            }
        }
        if ($reference['nullable']) {
            $inlined['nullable'] = true;
        }

        return $inlined + $definition;
    }

    /**
     * The reference a property's schema consists of, read through the spellings that only wrap it: the
     * bare `$ref`, a one-member `allOf: [$ref X]`, and `anyOf` / `oneOf: [$ref X, {type: null}]` — X with
     * null admitted (`nullable`). `wrappers` are the keywords that spelled it, the ones an inlined X
     * replaces. Null for any other shape.
     *
     * @param array<mixed> $schema
     * @return array{ref: string, nullable: bool, wrappers: list<string>}|null
     */
    public function unionReferenceTheSchemaConsistsOf(array $schema): ?array
    {
        if (is_string($schema['$ref'] ?? null)) {
            return ['ref' => $schema['$ref'], 'nullable' => false, 'wrappers' => ['$ref']];
        }
        $wrappers = array_values(array_intersect(['allOf', 'anyOf', 'oneOf'], array_keys($schema)));
        if (count($wrappers) !== 1) {
            return null;
        }
        $members = $schema[$wrappers[0]];
        if (!is_array($members) || !array_is_list($members)) {
            return null;
        }
        $references = [];
        $nullable = false;
        foreach ($members as $member) {
            if (!is_array($member)) {
                return null;
            }
            if ($wrappers[0] !== 'allOf' && $this->isNullBranch($member)) {
                $nullable = true;

                continue;
            }
            $references[] = $member;
        }
        if (count($references) !== 1 || ($wrappers[0] !== 'allOf' && !$nullable)) {
            return null;
        }
        $reference = $references[0];
        if ($this->isSingleRefAllOf($reference)) {
            $reference = $reference['allOf'][0];
        }
        if (!SchemaBranches::isAnnotatedReference($this->schemaClassifier, $reference)) {
            return null;
        }

        return ['ref' => $reference['$ref'], 'nullable' => $nullable, 'wrappers' => $wrappers];
    }

    /**
     * The members a `$ref` to a discriminated union stands for, as a PHP union (`Cat|Dog`), where one of
     * them does not extend the union ({@see inlineSharedMemberUnionRef()}) — the type of a list item or a
     * map value that names it. Typed with the union's class, the list held members that are no instance
     * of it: runtime's `addItemToPets(new Cat())` was a `TypeError`, laravel's `fromValidated()` closure
     * returning `Pet` one too. Null where the class holds them all.
     *
     * laravel-data keeps the base: it builds a list item by the class its docblock names, and the morph
     * base picks the member by the tag there, extended or not; a union names no class it could build.
     */
    public function memberUnionOfRef(string $ref): ?string
    {
        if ($this->config->mode === GenerateDtoCommand::ATTRIBUTE_MODE_LARAVEL_DATA || array_key_exists('$ref', $this->inlineSharedMemberUnionRef(['$ref' => $ref]))) {
            return null;
        }
        $baseClass = $this->componentClassOfReference($ref);
        $mapping = $baseClass === null ? [] : $this->run->discriminatorSchemas()[$baseClass]['mapping'] ?? [];

        return implode('|', array_values(array_unique($mapping)));
    }

    /**
     * The class of the component a `$ref` names — one of this document (`#/components/schemas/Pet`) or of
     * another (`common/pets.yaml#/components/schemas/Pet`), read by the pointer its class is registered
     * under ({@see SchemaRegistry::componentPointer()}). Only the bare local spelling was read: a `$ref`
     * from the root to a discriminated union of a `--ref` document whose members live in a third one kept
     * the abstract base, which those members never extend ("must extend or implement Pet").
     */
    public function componentClassOfReference(string $ref): ?string
    {
        $pointer = $this->registry->componentPointer($ref);

        return $pointer === null ? null : SchemaNames::schemaClassName(substr($pointer, strlen('#/components/schemas/')));
    }

    /**
     * A component whose top-level `type` is a scalar is a TYPE ALIAS, exactly like a `type: array`
     * component — `Uuid: {type: string, format: uuid}` names a string, it does not describe an
     * object. Materializing it produced a class with no properties, the referencing property was
     * typed with that class, and then every request carrying the field failed with
     * `Cannot deserialize nested DTO Uuid from non-array value`. The endpoint could not be used at
     * all, in either mode.
     *
     * The reference is therefore replaced by the referenced schema itself (siblings on the property
     * win, so a local `description` or `nullable` still overrides), which puts the property back on
     * the ordinary scalar path: the right PHP type AND the alias's own `format`/`minLength`/`enum`
     * as constraints.
     *
     * A named enum that CAN become a backed enum keeps its class — `isScalarAliasSchema()` excludes
     * it. One that cannot (a `nullable` enum carrying `null`, a `type: number` enum) is inlined and
     * validated as an enum constraint on a scalar property, which is what the inline spelling of the
     * same schema has always done.
     *
     * @param array<string, mixed> $propertySchema
     * @return array<string, mixed>
     */
    public function inlineScalarAliasRef(array $propertySchema, string $ownerClassName): array
    {
        $ref = $propertySchema['$ref'] ?? null;
        $sourceFile = $this->shapes->getSchemaSourceFile($ownerClassName);

        // `allOf: [{$ref: Alias}]` with nothing else is the same reference, spelled longer.
        if (!is_string($ref) && $this->isSingleRefAllOf($propertySchema)) {
            /** @var array<int, array<string, mixed>> $allOf */
            $allOf = $propertySchema['allOf'];
            $onlyRef = $allOf[0]['$ref'] ?? null;
            if (is_string($onlyRef) && $this->registry->scalarAliasDefinition($onlyRef, $sourceFile) !== null) {
                $propertySchema = array_diff_key($propertySchema, ['allOf' => true]);
                $propertySchema['$ref'] = $onlyRef;
                $ref = $onlyRef;
            }
        }

        if (!is_string($ref)) {
            return $propertySchema;
        }

        $definition = $this->registry->scalarAliasDefinition($ref, $sourceFile);
        if ($definition === null) {
            return $propertySchema;
        }

        $propertySchema = array_diff_key($propertySchema, ['$ref' => true]);

        return $this->besideReferencedSchema(
            own: $propertySchema,
            target: $this->aliasChainInlined(definition: $definition, sourceFile: $sourceFile, depth: 0),
        );
    }

    /**
     * A scalar alias named where a value sits one level down — a branch of an `anyOf` / `oneOf` /
     * `allOf` beside other branches, the value schema of a map (`additionalProperties`) — is the schema
     * it names, exactly as `inlineScalarAliasRef()` makes it for the property itself and for `items`.
     * Left a reference, the property was typed by the alias's class, which is never written: `Code|Count`,
     * `Code|int|null`, `array<string, Code>`. The runtime refused every value with `Unsupported type` /
     * `unknown type`, laravel died on the constructor or on `Class not found` before reading the
     * payload, laravel-data could not find the data class, and the alias's keywords went unchecked
     * where a value was let through. A branch or map value that names an object class is left alone.
     *
     * The two-branch "alias or null" union never gets here — `nullableScalarAliasUnion()` has made it
     * the alias, nullable, already.
     *
     * @param array<string, mixed> $propertySchema
     * @param list<string> $aliasPath the aliases already inlined on the way here, see `inlineScalarAliasValue()`
     * @return array<string, mixed>
     */
    public function inlineScalarAliasBranches(array $propertySchema, string $ownerClassName, int $depth = 0, array $aliasPath = []): array
    {
        foreach (['anyOf', 'oneOf', 'allOf'] as $compositionKey) {
            $branches = $propertySchema[$compositionKey] ?? null;
            if (!is_array($branches)) {
                continue;
            }
            $inlinedBranches = [];
            foreach ($branches as $index => $branch) {
                $inlinedBranches[$index] = is_array($branch)
                    ? $this->inlineScalarAliasValue(schema: $branch, ownerClassName: $ownerClassName, depth: $depth, aliasPath: $aliasPath)
                    : $branch;
            }
            $propertySchema[$compositionKey] = $inlinedBranches;
        }

        $items = $propertySchema['items'] ?? null;
        if (is_array($items)) {
            $propertySchema['items'] = $this->inlineScalarAliasValue(schema: $items, ownerClassName: $ownerClassName, depth: $depth, aliasPath: $aliasPath);
        }
        $valueSchema = $propertySchema['additionalProperties'] ?? null;
        if (is_array($valueSchema) && $this->staysAMap($propertySchema)) {
            $propertySchema['additionalProperties'] = $this->inlineScalarAliasValue(schema: $valueSchema, ownerClassName: $ownerClassName, depth: $depth, aliasPath: $aliasPath);
        }

        return $propertySchema;
    }

    /**
     * Whether an object schema is typed as a map rather than extracted into a class of its own. Only
     * then may its `additionalProperties` be rewritten here: a class is extracted from the schema as
     * the document wrote it, and a rewritten copy would no longer be the same schema — the two
     * collide on the class name.
     *
     * @param array<string, mixed> $schema
     */
    private function staysAMap(array $schema): bool
    {
        if (!$this->shapes->isMapLikeObjectSchema($schema)) {
            return false;
        }
        foreach (SchemaShapes::OBJECT_SHAPING_KEYWORDS as $keyword) {
            if (
                array_key_exists($keyword, $schema)
                && !in_array($keyword, SchemaShapes::PROPERTY_KEY_CONSTRAINT_KEYWORDS, true)
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * One value position of `inlineScalarAliasBranches()`: the alias it names inlined, then the same
     * done one level further down — a union component inlined here brings branches that name aliases
     * of their own.
     *
     * @param array<mixed> $schema
     * @param list<string> $aliasPath
     * @return array<mixed>
     */
    private function inlineScalarAliasValue(array $schema, string $ownerClassName, int $depth, array $aliasPath): array
    {
        if ($depth >= DocumentLoader::SHAPE_PROBE_DEPTH) {
            return $schema;
        }
        /** @var array<string, mixed> $schema */
        if (!is_string($schema['$ref'] ?? null) && !$this->isSingleRefAllOf($schema)) {
            // A bare `oneOf` / `anyOf` one level down — a union inside a union, a union as a map value
            // — names its aliases one level further down still: `anyOf: [{oneOf: [$ref Word, bool]},
            // null]` was typed `Word|bool|null`, and its class is never written.
            if ($this->isBareUnionSchema($schema)) {
                return $this->inlineScalarAliasBranches(propertySchema: $schema, ownerClassName: $ownerClassName, depth: $depth + 1, aliasPath: $aliasPath);
            }

            // A list one level down names its items' alias the way the property's own list does
            // (`withAliasesInlined()`): `anyOf: [{type: array, items: {$ref: Spoke}}]` with `Spoke` a
            // scalar union was typed `array<Spoke>`, a class that is never written — Symfony refused
            // every list at deserialization, runtime died on `unknown type`. A list is no class, so
            // rewriting its items collides with nothing.
            if ($this->shapes->soleTypeBesidesNull($schema['type'] ?? null) === 'array' && is_array($schema['items'] ?? null)) {
                $schema['items'] = $this->inlineScalarAliasValue(schema: $schema['items'], ownerClassName: $ownerClassName, depth: $depth + 1, aliasPath: $aliasPath);

                return $schema;
            }

            // A map one level down the same: `allOf: [{type: object, additionalProperties: {$ref:
            // Shade}}]` with `Shade` a scalar union is the bare map spelled longer, and was typed
            // `array<string, Shade>`, a class that is never written — runtime refused to load the DTO,
            // the other modes named a missing type. A map is no class either (`staysAMap()`).
            if (is_array($schema['additionalProperties'] ?? null) && $this->staysAMap($schema)) {
                $schema['additionalProperties'] = $this->inlineScalarAliasValue(
                    schema: $schema['additionalProperties'],
                    ownerClassName: $ownerClassName,
                    depth: $depth + 1,
                    aliasPath: $aliasPath,
                );

                return $schema;
            }

            // An `allOf` that folds to a scalar names its alias in a fragment — `allOf: [{$ref: Num},
            // {multipleOf: 0.5}]` — and is inlined fragment by fragment, as the property's own `allOf`
            // is: left a reference, the branch had no type, and beside a union of classes the property
            // was `mixed` in symfony and any value in yii3. Such an `allOf` shapes no object, so no
            // class is extracted from it to collide with.
            if (array_key_exists('allOf', $schema) && $this->registry->allOfFoldsToScalar(branch: $schema, depth: $depth)) {
                return $this->inlineScalarAliasBranches(propertySchema: $schema, ownerClassName: $ownerClassName, depth: $depth + 1, aliasPath: $aliasPath);
            }

            // Any other inline subschema is left exactly as written: one that shapes an object is
            // extracted into a class of its own from the document, and a copy rewritten here would no
            // longer be the same schema — the two collide on the class name.
            return $schema;
        }
        // An alias already inlined on this path names itself — a value position holding a union of maps
        // and lists of itself — and stays the reference: the property is typed by the first level, and the
        // constraint extraction meets the reference with its own cycle bounds and folds. Inlined again down
        // every branch to the probe depth, two branches came to 2^8 copies — a 14-line document wrote 4.6 MB,
        // and three branches exhausted memory (5.4.0).
        $ref = $this->shapes->referenceOrSingleRefAllOf($schema);
        if ($ref !== null && in_array($ref, $aliasPath, true)) {
            return $schema;
        }
        $inlined = $this->inlineScalarAliasRef($schema, $ownerClassName);
        if (array_key_exists('$ref', $inlined)) {
            return $inlined;
        }

        return $this->inlineScalarAliasBranches(
            propertySchema: $inlined,
            ownerClassName: $ownerClassName,
            depth: $depth + 1,
            aliasPath: $ref === null ? $aliasPath : [...$aliasPath, $ref],
        );
    }

    /**
     * A schema that is only a `oneOf` or an `anyOf` — no keyword beside it that shapes an object, so no
     * class is ever extracted from it as the document wrote it, and its branches may be rewritten.
     *
     * @param array<mixed> $schema
     */
    private function isBareUnionSchema(array $schema): bool
    {
        if (!is_array($schema['oneOf'] ?? null) && !is_array($schema['anyOf'] ?? null)) {
            return false;
        }
        foreach (SchemaShapes::OBJECT_SHAPING_KEYWORDS as $keyword) {
            if (!in_array($keyword, ['oneOf', 'anyOf'], true) && array_key_exists($keyword, $schema)) {
                return false;
            }
        }

        return !array_key_exists('properties', $schema)
            && !array_key_exists('additionalProperties', $schema)
            && !array_key_exists('items', $schema)
            && !array_key_exists('type', $schema);
    }

    /**
     * A `$ref`'s target together with the keywords written beside the `$ref` — both apply (JSON Schema
     * 2020-12 §8.2.3.1). Merged key by key, a keyword on both sides kept one and lost the other:
     * `{$ref: Bar, prefixItems: [A]}` over `Bar: {prefixItems: [B, C]}` checked one tuple, and the
     * `unevaluatedItems: false` beside it then refused the item the other one evaluates. So where the
     * two share an asserting keyword, or the referring side carries an `unevaluated*`, the asserting
     * keywords of each become a branch of an `allOf`; the annotations and the `unevaluated*` stay on
     * top, where they see what both branches evaluate. Otherwise the plain merge stands — it is the
     * same schema, and the generated code does not change.
     *
     * @param array<string, mixed> $own the referring schema, its `$ref` removed
     * @param array<string, mixed> $target
     * @return array<string, mixed>
     */
    public function besideReferencedSchema(array $own, array $target): array
    {
        $top = [];
        $ownAsserting = [];
        foreach ($own as $keyword => $value) {
            if (
                in_array($keyword, ['unevaluatedItems', 'unevaluatedProperties'], true)
                || in_array($keyword, SchemaBranches::ALIAS_ANNOTATION_KEYWORDS, true)
                || in_array($keyword, SchemaBranches::NON_ASSERTING_KEYWORDS, true)
                || str_starts_with($keyword, 'x-')
            ) {
                $top[$keyword] = $value;
                continue;
            }
            $ownAsserting[$keyword] = $value;
        }

        $sharesAKeyword = array_intersect_key($ownAsserting, $target) !== [];
        $seesThrough = array_key_exists('unevaluatedItems', $own) || array_key_exists('unevaluatedProperties', $own);
        if ((!$sharesAKeyword && !$seesThrough) || $ownAsserting === []) {
            return $own + $target;
        }

        return $top + ['allOf' => [$ownAsserting, $target]];
    }

    /**
     * An alias definition whose own `$ref` names another alias, with that one inlined too. One level
     * left the inner `$ref` in place, and the property was typed by the class of an alias — a class
     * that is never written. The two apply together, as a `$ref` beside other keywords does in JSON
     * Schema 2020-12: merged key by key, `{$ref: Bar, prefixItems: [A]}` over `Bar: {prefixItems: [B, C]}`
     * would keep one `prefixItems` and lose the other, so they become two `allOf` branches.
     *
     * @param array<string, mixed> $definition
     * @return array<string, mixed>
     */
    public function aliasChainInlined(array $definition, ?string $sourceFile, int $depth): array
    {
        $ref = $definition['$ref'] ?? null;
        if (!is_string($ref) || $depth >= DocumentLoader::SHAPE_PROBE_DEPTH) {
            // A split scalar alias (`Ivory: {allOf: [{type: integer}, {maximum: 15}]}`) is inlined as the
            // flat scalar it spells, so a `nullable` beside the reference relaxes that scalar's `type`:
            // inlined split, the `nullable` stood beside fragments whose `type` refused the null.
            return $this->inheritance->scalarAllOfFlattened($definition);
        }
        $inner = $this->registry->scalarAliasDefinition($ref, $sourceFile);
        if ($inner === null) {
            return $definition;
        }

        $own = [];
        foreach ($definition as $keyword => $value) {
            if ($keyword !== '$ref') {
                $own[$keyword] = $value;
            }
        }
        $innerInlined = $this->aliasChainInlined(definition: $inner, sourceFile: $sourceFile, depth: $depth + 1);

        return $this->besideReferencedSchema(own: $own, target: $innerInlined);
    }

    /**
     * `allOf: [{$ref: Alias}]`: one fragment, and that fragment is the reference — bare, or with only
     * annotations beside it (`{$ref: Count, description: d}`, see `isAnnotatedReference()`). Accepting
     * the bare spelling only left the annotated one wrapped, and a union branch, a map value or a
     * nullable property naming a scalar or list alias that way was typed by the alias's class, which
     * is never written. A sibling that asserts (3.1 `{$ref: Count, type: integer}`) still keeps it out.
     *
     * @param array<string, mixed> $schema
     */
    public function isSingleRefAllOf(array $schema): bool
    {
        return $this->schemaClassifier->wrappedReference($schema) !== null;
    }

    /**
     * The schema a pointer INTO a component names — `#/components/schemas/Pair/prefixItems/0`, the
     * spelling a relative `#/prefixItems/0` takes once its root is a component. No class is ever
     * generated for such a target, so it is only ever inlined; left unresolved, the subschema that
     * held it extracted to nothing and its position went unchecked.
     *
     * @return array<string, mixed>|null
     */
    public function schemaInsideComponent(string $ref): ?array
    {
        $prefix = '#/components/schemas/';
        if (!str_starts_with($ref, $prefix)) {
            return null;
        }
        $segments = array_map(
            callback: static fn(string $segment): string => str_replace(['~1', '~0'], ['/', '~'], $segment),
            array: explode('/', substr($ref, strlen($prefix))),
        );
        if (count($segments) < 2) {
            return null;
        }

        $className = SchemaNames::schemaClassName(array_shift($segments));
        $node = $this->run->rawSchemasByClass()[$className] ?? $this->run->dtoSchemas()[$className] ?? null;
        foreach ($segments as $segment) {
            if (!is_array($node) || !array_key_exists($segment, $node)) {
                return null;
            }
            $node = $node[$segment];
        }

        return is_array($node) ? $node : null;
    }

    /**
     * Whether a property with this schema is typed `mixed`, the answer `resolvePropertyType()` gives
     * for an untyped schema: no class is written for it or for anything below it. A `type`, an enum
     * and a union materialize; an `allOf` does when it shapes an object; a `$ref` unless it names an
     * untyped value schema.
     *
     * @param array<string, mixed> $schema
     */
    public function staysUnmaterialized(array $schema): bool
    {
        if (
            array_key_exists('type', $schema)
            || array_key_exists('enum', $schema)
            || array_key_exists('oneOf', $schema)
            || array_key_exists('anyOf', $schema)
        ) {
            return false;
        }

        $ref = $schema['$ref'] ?? null;
        if (is_string($ref)) {
            $alias = $this->registry->scalarAliasDefinition($ref, $this->run->extraction->constraintSourceFile ?? $this->run->rootSpecFile());

            return $alias !== null && $this->registry->isUntypedValueSchema($alias);
        }

        return !array_key_exists('allOf', $schema) || !$this->registry->shapesAnObject($schema);
    }

    /**
     * Whether a union's branches already have one that accepts null, so it is not added twice.
     *
     * @param array<int, array<string, mixed>|bool> $branches
     */
    public function unionBranchesAcceptNull(array $branches): bool
    {
        foreach ($branches as $branch) {
            // The always-true branch accepts null like everything else; the never-true one accepts nothing.
            if ($branch === true) {
                return true;
            }
            if ($branch === false) {
                continue;
            }
            // A branch whose `not` takes null refuses it, whatever its `type` or `nullable` say: `{type: [object,
            // null], not: {type: null}}` was taken for the null branch, none was added, and null was refused (5.3.4).
            $not = $branch['not'] ?? null;
            if ($not === true || (is_array($not) && (DtoSchemaKeywords::typeAdmitsNull($not['type'] ?? null) || in_array(null, is_array($not['enum'] ?? null) ? $not['enum'] : [], true)))) {
                continue;
            }
            // A `oneOf` two of whose members take null refuses it, whatever `nullable` the branch carries: `{oneOf:
            // [{type: null}, {maximum: 6}]}` was taken for the null branch, none was added, and null was refused (5.3.4).
            if (is_array($branch['oneOf'] ?? null) && count(array_filter($branch['oneOf'], self::memberMatchesNull(...))) > 1) {
                continue;
            }
            $type = $branch['type'] ?? null;
            if (DtoSchemaKeywords::typeAdmitsNull($type)) {
                return true;
            }
            // A branch of an `allOf` takes null where every member does: `{allOf: [{type: [object, null]}]}` was
            // read as the object alone, and the runtime refused the null the branch takes (5.3.4).
            if (is_array($branch['allOf'] ?? null) && $this->schemaClassifier->componentAdmitsNull($branch)) {
                return true;
            }
            // A branch carrying `nullable` — an inline one, or a `$ref` to a component that admits
            // null — lets the null through itself; a `{type: null}` beside it matched it twice.
            if ($this->schemaClassifier->honoursNullable($branch)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a `oneOf` member counts null as a match, as the interpreters count it: through a `type` that lists
     * null, or as an untyped member that asserts nothing of null. 3.0's "or null" (`nullable` alone) is no match.
     */
    private static function memberMatchesNull(mixed $member): bool
    {
        if (is_bool($member)) {
            return $member;
        }
        if (!is_array($member)) {
            return false;
        }
        if (array_key_exists('type', $member)) {
            return DtoSchemaKeywords::typeAdmitsNull($member['type']) || ($member[ConstraintExtractor::NULL_IS_TYPED] ?? false) === true;
        }
        if (is_array($member['enum'] ?? null)) {
            return in_array(null, $member['enum'], true);
        }
        if (array_key_exists('const', $member)) {
            return $member['const'] === null;
        }

        return array_intersect(array_keys($member), ['not', 'oneOf', 'anyOf', 'allOf', 'if', '$ref', 'x-php-instanceof', 'x-php-checked-by-class']) === [];
    }

    /**
     * The union base a property (or its array items) resolves to, when that base has no discriminator.
     *
     * @param SchemaProperty $property
     * @return array{class: string, keyword: string}|null
     */
    public function undiscriminatedUnionTypeOf(array $property): ?array
    {
        // The Laravel modes build a PROPERTY typed as such a component into the member it matches, when
        // every member is a class — a `$ref`, an inline or `allOf` object — or a union of them (`laravelUnionComponentMembers()`). Laravel builds a list item or map value of it the same way;
        // laravel-data holds those items as arrays, so they stay warned about there.
        $builtAsMember = in_array($this->config->mode, [GenerateDtoCommand::ATTRIBUTE_MODE_LARAVEL, GenerateDtoCommand::ATTRIBUTE_MODE_LARAVEL_DATA], true)
            && $this->laravelUndiscriminatedUnionClasses($property) !== [];
        $itemClass = $this->laravelDtoItemClass($property);
        $itemBuiltAsMember = $itemClass !== null
            && $this->config->mode === GenerateDtoCommand::ATTRIBUTE_MODE_LARAVEL
            && $this->laravelUnionComponentMembers($itemClass) !== [];
        foreach ([$builtAsMember ? null : $this->laravelDtoClass($property), $itemBuiltAsMember ? null : $itemClass] as $candidate) {
            if ($candidate === null || array_key_exists($candidate, $this->run->discriminatorSchemas())) {
                continue;
            }

            $schema = $this->run->dtoSchemas()[$candidate] ?? null;
            if (!is_array($schema) || !$this->shapes->rendersAsUnion($schema)) {
                continue;
            }

            foreach (['oneOf', 'anyOf'] as $keyword) {
                if (array_key_exists($keyword, $schema) && $this->collectsObjectUnionMembers($schema[$keyword], $candidate)) {
                    return ['class' => $candidate, 'keyword' => $keyword];
                }
            }
        }

        return null;
    }

    /**
     * The bare class name of a scalar-or-class type hint, or null for a generic/builtin one.
     */
    public function laravelBaseTypeName(string $phpType): ?string
    {
        $base = ltrim($phpType, '?');
        if ($base === '' || str_contains($base, '<') || str_contains($base, '|')) {
            return null;
        }

        $base = PhpEmission::shortClassName($base);

        return preg_match('/^[A-Z]/', $base) === 1 ? $base : null;
    }

    public function laravelIsEnumClass(string $className): bool
    {
        return array_key_exists($className, $this->run->enumSchemas());
    }

    /**
     * @param SchemaProperty $property
     */
    public function laravelDtoClass(array $property): ?string
    {
        $base = $this->laravelBaseTypeName($property['type']);

        return $base !== null && array_key_exists($base, $this->run->dtoSchemas()) ? $base : null;
    }

    /**
     * The generated class behind `array<X>`, when X is one of ours — a list of DTOs or of enums.
     *
     * @param SchemaProperty $property
     */
    public function laravelDtoItemClass(array $property): ?string
    {
        // A MAP counts, not only a list: `array<string, Tag>` carries the same class in the same
        // position as `array<Tag>`, and every caller asks the same question — "what class sits
        // inside this container". Matching lists alone left a map of DTOs unhydrated AND
        // unvalidated, with the docblock still promising the class. The value type is the last
        // segment either way; a nested generic cannot match, because `<` is not in the class
        // character set.
        if (preg_match('/^\??array<(?:[A-Za-z_][A-Za-z0-9_]*,\s*)?\??([A-Za-z_][A-Za-z0-9_\\\]*)>$/', $property['type'], $matches) !== 1) {
            return null;
        }

        $itemClass = PhpEmission::shortClassName($matches[1]);
        if ($this->laravelIsEnumClass($itemClass)) {
            return $itemClass;
        }
        // An alias of a scalar or a list writes no class: named here from a discriminated union of one
        // alias (`additionalProperties: {anyOf: [$ref Label], discriminator: …}`), laravel-data wrote
        // `#[DataCollectionOf(Label::class)]`, and every transform threw `CannotFindDataClass`.
        $schema = $this->run->dtoSchemas()[$itemClass] ?? null;

        return is_array($schema) && !$this->registry->isScalarAliasSchema($schema) && !$this->registry->isArrayAliasComponent($schema)
            ? $itemClass
            : null;
    }

    /**
     * The classes of a union of them (see `unionClassMembers()`) that the value alone has to choose
     * between: `[]` where an inline `discriminator` names the member instead — both Laravel modes
     * dispatch on its tag (see `laravelInlineDiscriminator()`). A property typed as a union COMPONENT of
     * classes counts too, with the component's members (see `laravelUnionComponentMembers()`).
     *
     * A list member beside them is no class (`Olive|Teal|array`): the classes are still chosen between,
     * for a JSON object — the caller tells it from the list by its keys. Left out, laravel-data
     * resolved the FIRST class's rules on every value, and a valid list or Teal was refused for Olive's
     * `required`.
     *
     * @param SchemaProperty $property
     * @return list<string>
     */
    public function laravelUndiscriminatedUnionClasses(array $property): array
    {
        $constraints = $property['constraints'] ?? [];
        // The discriminator may also sit one level down, inside the union a nullable wrapper holds.
        $levels = [$constraints];
        foreach (['anyOf', 'oneOf'] as $keyword) {
            foreach (is_array($constraints[$keyword] ?? null) ? $constraints[$keyword] : [] as $branch) {
                $levels[] = is_array($branch) ? $branch : [];
            }
        }
        $members = array_filter(
            array: $this->unionMembersBesideNull($property['type']),
            callback: static fn(string $member): bool => $member !== 'array',
        );
        $classes = $this->unionClassMembers(implode('|', $members));
        foreach ($levels as $index => $level) {
            if (array_key_exists('discriminator', $level)) {
                return [];
            }
            if (!array_key_exists('x-discriminator-property', $level)) {
                continue;
            }
            // A discriminated branch beside another class (`anyOf: [{oneOf: [$ref Car, $ref Bike], discriminator:
            // …}, $ref Other]`, typed `Car|Bike|Other`) names no member of an object its tag misses: the classes are
            // chosen between here, as 5.3 did. Left to the tag, nothing built `{"name": "n"}` — a TypeError, a 500.
            $mapped = is_array($level['x-discriminator-map'] ?? null) ? $level['x-discriminator-map'] : [];
            if ($index === 0 || $classes === [] || array_diff(array_map(PhpEmission::shortClassName(...), $classes), $mapped) === []) {
                return [];
            }
        }

        if ($classes !== []) {
            return $classes;
        }

        // `lynx: {$ref: Shade}` with `Shade: {anyOf: [$ref Olive, $ref Teal]}` — the same choice, spelled
        // as a component. The property is typed as the interface, which has no factory, so the request
        // died on the generator's own "no discriminator" throw (laravel) or a TypeError (laravel-data)
        // for every payload the validator had accepted. The members are known here, so it is built as
        // the inline `Olive|Teal` is.
        $component = $this->laravelDtoClass($property);

        return $component === null ? [] : $this->laravelUnionComponentMembers($component);
    }

    /**
     * The discriminator of the one branch of a property's `oneOf` / `anyOf` that is a discriminated union of
     * classes written inline (`x-discriminator-property` / `x-discriminator-map` beside its tag dispatch),
     * where every class of the PHP type is one it maps and the rest are values (`Cat|Dog|int`); null otherwise.
     * Laravel builds an object of such a property as the member its tag names.
     *
     * @param SchemaProperty $property
     * @return array{propertyName: string, mapping: array<array-key, string>}|null
     */
    public function laravelDiscriminatedBranchBesideValues(array $property): ?array
    {
        $constraints = $property['constraints'] ?? [];
        $found = null;
        // At any depth of composition: the dispatch sits one union down where the union is wrapped (`allOf:
        // [$ref PetOrText]`, `anyOf: [$ref PetOrText, {type: boolean}]`), and tried member by member there,
        // `{"kind": "Hound", "bark": 1}` was built as the Kitten that does not close its object. Two dispatches
        // (`oneOf: [$ref PetOrText, $ref PetOrNum]`) are one where no tag names two classes.
        $pending = [$constraints];
        while ($pending !== []) {
            $node = array_pop($pending);
            foreach (['oneOf', 'anyOf', 'allOf'] as $keyword) {
                foreach (is_array($node[$keyword] ?? null) ? $node[$keyword] : [] as $branch) {
                    if (!is_array($branch)) {
                        continue;
                    }
                    $propertyName = $branch['x-discriminator-property'] ?? null;
                    $mapping = $branch['x-discriminator-map'] ?? null;
                    if (!is_string($propertyName) || !is_array($mapping) || $mapping === []) {
                        $pending[] = $branch;

                        continue;
                    }
                    $mapping = array_filter($mapping, is_string(...));
                    if ($found !== null && $found['propertyName'] !== $propertyName) {
                        return null;
                    }
                    foreach ($mapping as $tagValue => $class) {
                        if (($found['mapping'][$tagValue] ?? $class) !== $class) {
                            return null;
                        }
                    }
                    // `+`, not a spread: a numeric tag is an integer key, which a spread renumbers.
                    $found = ['propertyName' => $propertyName, 'mapping' => ($found['mapping'] ?? []) + $mapping];
                }
            }
        }
        // The classes of the type; a value member (`int`, `array` — a list beside them) is the scalars' side.
        $classes = [];
        foreach ($this->unionMembersBesideNull($property['type']) as $member) {
            $short = PhpEmission::shortClassName($member);
            if (array_key_exists($short, $this->run->dtoSchemas()) && !array_key_exists($short, $this->run->enumSchemas())) {
                $classes[] = $short;
            }
        }
        if ($found === null || $classes === [] || array_diff($classes, $found['mapping']) !== [] || array_diff($found['mapping'], $classes) !== []) {
            return null;
        }

        return $found;
    }

    /**
     * For each class a discriminated union BRANCH of a property's `oneOf` / `anyOf` maps (`x-discriminator-map`,
     * at any depth of composition), the tag property and the tags that name it. Beside
     * other classes (`anyOf: [$ref Pet, $ref Other]`, typed `Kitten|Hound|Other`) such a tag names the member before
     * the members are tried by their own schemas: a Kitten that requires nothing took every Hound, `bark` lost. A class two tag
     * properties name is left out.
     *
     * @param SchemaProperty $property
     * @return array<string, array{propertyName: string, tags: list<string>}>
     */
    public function laravelDiscriminatorTagsByClass(array $property): array
    {
        $byClass = [];
        $conflicting = [];
        $pending = [$property['constraints'] ?? []];
        while ($pending !== []) {
            $node = array_pop($pending);
            foreach (['oneOf', 'anyOf', 'allOf'] as $keyword) {
                foreach (is_array($node[$keyword] ?? null) ? $node[$keyword] : [] as $branch) {
                    if (!is_array($branch)) {
                        continue;
                    }
                    $pending[] = $branch;
                    $propertyName = $branch['x-discriminator-property'] ?? null;
                    $mapping = $branch['x-discriminator-map'] ?? null;
                    if (!is_string($propertyName) || !is_array($mapping)) {
                        continue;
                    }
                    foreach ($mapping as $tagValue => $class) {
                        if (!is_string($class)) {
                            continue;
                        }
                        if (($byClass[$class]['propertyName'] ?? $propertyName) !== $propertyName) {
                            $conflicting[$class] = true;
                        }
                        $tags = $byClass[$class]['tags'] ?? [];
                        $tags[] = (string)$tagValue;
                        $byClass[$class] = ['propertyName' => $propertyName, 'tags' => array_values(array_unique($tags))];
                    }
                }
            }
        }

        return array_diff_key($byClass, $conflicting);
    }

    /**
     * The members a request body that IS an undiscriminated union of classes is tried against, in
     * document order, and whether exactly one must match: `oneOf` written over the classes themselves.
     * A member reached through a nested union counts with that union's classes, where "exactly one"
     * would count them twice, so such a body takes the first match as `anyOf` does. Null for any other
     * class — not a request payload, discriminated, or with a member that names no class.
     *
     * Laravel mode gives such a body its FormRequest from it, since an interface has no `rules()` or
     * `fromValidated()` to call.
     *
     * @return array{members: list<string>, exactlyOne: bool}|null
     */
    public function laravelUnionBodyMembers(string $className): ?array
    {
        if (!array_key_exists($className, $this->run->requestPayloadClasses()) || !$this->inheritance->rendersAsUnionInterface($className)) {
            return null;
        }
        $members = $this->laravelUnionComponentMembers($className);
        if ($members === []) {
            return null;
        }
        $schema = $this->run->dtoSchemas()[$className] ?? [];
        $branches = $schema['oneOf'] ?? null;
        $exactlyOne = false;
        if (is_array($branches)) {
            $classBranches = array_filter(
                array: $branches,
                callback: static fn(mixed $branch): bool => $branch !== ['type' => 'null'],
            );
            $exactlyOne = count($classBranches) === count($members);
        }

        return ['members' => $members, 'exactlyOne' => $exactlyOne];
    }

    /**
     * The member classes of a union component of classes with no discriminator (`Shade: {anyOf: [$ref
     * Olive, $ref Teal]}`, or with members written inline — see `laravelUnionComponentLeaves()`), in
     * document order; `[]` for anything else — a member that names no class, or a discriminated one,
     * which leaves the class to the "no discriminator" throw.
     *
     * A branch that is itself a union — written inline (`{anyOf: [$ref Olive, $ref Teal]}`, the
     * one-member wrapper `{anyOf: [$ref Olive]}` too) or a `$ref` to another such component — counts with
     * its own classes, flattened and de-duplicated, as `unionClassMembers()` reads the same nesting
     * written on the property. The validator has already decided which branch holds, so building the
     * first class a value matches is enough. Left out, the property stayed typed as the interface, and
     * every payload the validator accepted died on that throw (laravel) or a TypeError (laravel-data).
     *
     * @return list<string>
     */
    public function laravelUnionComponentMembers(string $className): array
    {
        if (!$this->isUnhydratableUnionClass($className)) {
            return [];
        }
        $this->sawClasslessBranch = false;
        $this->sawClasslessObjectBranch = false;
        $members = $this->laravelUnionComponentLeaves(schema: $this->run->dtoSchemas()[$className] ?? [], ownerClassName: $className, seen: [$className]);
        $this->classlessBranchUnions[$className] = $this->sawClasslessBranch;
        // A member list that gives up (`null`) builds nothing either: every object is held as sent.
        $this->classlessObjectBranchUnions[$className] = $this->sawClasslessObjectBranch || $members === null || $members === [];

        // One class is enough: the union of one object branch (`{properties, anyOf: [{properties}]}`) is
        // that class, which the validator has already judged the value against.
        return $members !== null && $members !== [] ? $members : [];
    }

    /**
     * Whether a union component's members (`laravelUnionComponentMembers()`) leave out a branch of assertions
     * alone: a value only that branch takes has no class to be built as.
     */
    public function laravelUnionComponentHasClasslessBranch(string $className): bool
    {
        if (!array_key_exists($className, $this->classlessBranchUnions)) {
            $this->laravelUnionComponentMembers($className);
        }

        return $this->classlessBranchUnions[$className] ?? false;
    }

    /**
     * Whether a JSON object an undiscriminated union component admits can be one no member class is built
     * for: a branch that names no class takes objects (`{const: {k: 1}}`, `{required: [a]}`, a map, a union
     * of values that admits an object), or no branch names a class at all. The validator accepts such an
     * object, and there is no class to build it as.
     */
    public function laravelUnionComponentHoldsClasslessObject(string $className): bool
    {
        if (!$this->isUnhydratableUnionClass($className)) {
            return false;
        }
        if (!array_key_exists($className, $this->classlessObjectBranchUnions)) {
            $this->laravelUnionComponentMembers($className);
        }

        return $this->classlessObjectBranchUnions[$className] ?? false;
    }

    /**
     * The properties with every union component holding a classless object
     * (`laravelUnionComponentHoldsClasslessObject()`) held as the decoded value it arrives as, as runtime mode
     * holds it (`TypeSoundness`): `Shade` becomes `mixed`, `array<Shade>` becomes `array<mixed>`. Typed as the
     * interface, an object only such a branch takes died on the constructor's TypeError (laravel-data), on
     * the "no discriminator" throw (laravel), or was built into the one class member it is no instance of.
     *
     * @param array<int, SchemaProperty> $properties
     * @return array<int, SchemaProperty>
     */
    public function laravelWithClasslessObjectUnionsHeld(array $properties): array
    {
        $held = [];
        foreach ($properties as $index => $property) {
            foreach ($this->unionMembersBesideNull($property['type']) as $member) {
                if ($this->namesClasslessObjectUnion($member)) {
                    $property['type'] = 'mixed';
                }
            }
            $type = preg_replace_callback(
                pattern: '/\??\\\?[A-Za-z_][A-Za-z0-9_\\\]*/',
                callback: fn(array $match): string => $this->namesClasslessObjectUnion($match[0]) ? 'mixed' : $match[0],
                subject: $property['type'],
            );
            if (is_string($type)) {
                // `mixed` admits null: a `Shade|null` item is `mixed` alone.
                $property['type'] = str_replace(['mixed|null', 'null|mixed'], 'mixed', $type);
            }
            $held[$index] = $property;
        }

        return $held;
    }

    /**
     * Whether a PHP type member (`Shade`, `?\Ns\Shade`) names a union component holding a classless object.
     */
    private function namesClasslessObjectUnion(string $member): bool
    {
        $class = PhpEmission::shortClassName(ltrim($member, '?\\'));

        return array_key_exists($class, $this->run->dtoSchemas()) && $this->laravelUnionComponentHoldsClasslessObject($class);
    }

    /**
     * Records a union branch `laravelUnionComponentLeaves()` names no class for, and whether it admits an object.
     */
    private function noteClasslessBranch(mixed $branch): void
    {
        $this->sawClasslessBranch = true;
        if (in_array('object', SchemaKinds::admitted(schema: $branch, convention: false), true)) {
            $this->sawClasslessObjectBranch = true;
        }
    }

    /**
     * Whether a union branch is, or holds, an object a class is made of: a `$ref`, `properties` of its own, or
     * such a member of an `allOf` / `oneOf` / `anyOf` in it. A free-form object (`{type: [integer, object]}`), a
     * map (`{patternProperties: …}`) and a union of assertions alone are held as sent (5.3.4).
     */
    private static function branchNamesAClass(mixed $branch): bool
    {
        if (!is_array($branch)) {
            return false;
        }
        // `properties` makes the class even empty: `collectUnionTypes()` builds one for `{properties: {}}`.
        if (array_key_exists('$ref', $branch) || is_array($branch['properties'] ?? null)) {
            return true;
        }
        foreach (['allOf', 'oneOf', 'anyOf'] as $keyword) {
            foreach (is_array($branch[$keyword] ?? null) ? $branch[$keyword] : [] as $member) {
                if (self::branchNamesAClass($member)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * `{allOf: [{enum: [null, 1]}, {multipleOf: 2}]}`: an `allOf` whose members only assert, naming no class.
     *
     * @param array<array-key, mixed> $branch
     */
    private function isAllOfOfAssertionsAlone(array $branch): bool
    {
        if (!is_array($branch['allOf'] ?? null) || $branch['allOf'] === [] || array_diff(array_keys($branch), [...self::CLASSLESS_BRANCH_KEYWORDS, 'allOf']) !== []) {
            return false;
        }
        // A member typed other than object makes the `allOf` no object at all, whatever its siblings declare.
        foreach ($branch['allOf'] as $member) {
            if (is_array($member) && array_key_exists('type', $member) && !in_array('object', (array)$member['type'], true) && !array_key_exists('$ref', $member)) {
                return true;
            }
        }
        foreach ($branch['allOf'] as $member) {
            // A member typed other than object (`{type: [string, number]}`) asserts as well.
            $typedNoObject = is_array($member) && array_key_exists('type', $member) && !in_array('object', (array)$member['type'], true);
            if (!is_array($member) || array_diff(array_keys($member), [...self::CLASSLESS_BRANCH_KEYWORDS, ...($typedNoObject ? ['type'] : [])]) !== []) {
                return false;
            }
        }

        return true;
    }

    /**
     * The classes the `oneOf` / `anyOf` of a union schema stands for, read through nested inline unions
     * and `$ref`s to other undiscriminated union components (see `laravelUnionComponentMembers()`);
     * `null` when a branch is anything else. `$seen` holds the components already entered, so a
     * component that reaches itself gives up instead of recursing.
     *
     * A branch written inline as an object, or as an `allOf` that merges into one, is the member class
     * `collectUnionTypes()` registered for it under `$ownerClassName` (`RedAnyOf2`). Left out, a union
     * with such a member was never built: laravel threw "a union with no discriminator" and laravel-data
     * died on a TypeError for every object the validator had accepted.
     *
     * @param array<array-key, mixed> $schema
     * @param list<string> $seen
     * @return list<string>|null
     */
    private function laravelUnionComponentLeaves(array $schema, string $ownerClassName, array $seen): ?array
    {
        $keyword = is_array($schema['oneOf'] ?? null) ? 'oneOf' : 'anyOf';
        $branches = $schema[$keyword] ?? null;
        if (!is_array($branches)) {
            return null;
        }

        $members = [];
        foreach (array_values($branches) as $index => $branch) {
            // The null schema in any spelling — `{type: null}`, `{enum: [null]}`, `{const: null}` — builds nothing,
            // and the branch `false` takes no value at all.
            if ($branch === false) {
                continue;
            }
            // `true` takes any value and names no class: a branch of assertions alone, as `{}` is (5.3.4).
            if ($branch === true || $branch === []) {
                $this->noteClasslessBranch($branch);

                continue;
            }
            if (!is_array($branch) || $this->isNullBranch($branch)) {
                if (is_array($branch)) {
                    continue;
                }

                return null;
            }
            // A nested inline union, `nullable` beside it the only other keyword: its classes are members.
            $keywords = array_keys($branch);
            $nestedKeywords = array_values(array_intersect($keywords, ['anyOf', 'oneOf']));
            if (count($nestedKeywords) === 1 && array_diff($keywords, ['anyOf', 'oneOf', 'nullable']) === []) {
                $inlineMember = InheritanceModel::inlineUnionMemberClassName(ownerClassName: $ownerClassName, keyword: $keyword, index: $index);
                $nested = $this->laravelUnionComponentLeaves(
                    schema: $branch,
                    ownerClassName: $inlineMember,
                    seen: $seen,
                );
                if ($nested === null) {
                    return null;
                }
                $members = array_values(array_unique([...$members, ...$nested]));

                continue;
            }
            // The 3.0 `{$ref: Olive, nullable: true}`, or `{$ref: Olive, title: …}`, is still the Olive
            // member; its null reaches the property through `SchemaClassifier::componentAdmitsNull()`.
            $ref = SchemaBranches::isAnnotatedReference($this->schemaClassifier, $branch) ? $branch['$ref'] : null;
            // `{allOf: [$ref Two], not: {…}}`: one class, the rest assertions the validator has already judged
            // the value by — the member is that class (5.3.4; laravel threw "a union with no discriminator"
            // for every item of a list of it).
            $allOfOnly = is_array($branch['allOf'] ?? null) && count($branch['allOf']) === 1 ? $branch['allOf'][array_key_first($branch['allOf'])] : null;
            if (
                $ref === null
                && is_array($allOfOnly)
                && SchemaBranches::isAnnotatedReference($this->schemaClassifier, $allOfOnly)
                && array_diff(array_keys($branch), ['allOf', 'type', 'not', 'required', 'minProperties', 'maxProperties', 'if', 'then', 'else', 'dependentRequired', 'description', 'title', 'nullable']) === []
                && in_array($branch['type'] ?? 'object', ['object', ['object', 'null'], ['null', 'object']], true)
                && !array_key_exists(InheritanceModel::inlineUnionMemberClassName(ownerClassName: $ownerClassName, keyword: $keyword, index: $index), $this->run->dtoSchemas())
            ) {
                $ref = $allOfOnly['$ref'];
            }
            // A branch of assertions alone (`{required: [x]}`, `{not: {…}}`) names no class: nothing is built
            // from it, the validator judged it, and the members are the other branches' classes (5.3.4;
            // laravel threw "a union with no discriminator" for every item, `{"a": "s"}` of `Three` too).
            // So does a branch of keywords that say nothing of an object's shape — numeric, string and array
            // bounds, `enum` / `const` — and one whose `type` leaves object out (5.3.4; `{exclusiveMaximum:
            // 10}` beside an object branch threw "a union with no discriminator").
            $branchTypes = array_key_exists('type', $branch) ? (array)$branch['type'] : null;
            if (
                $ref === null
                && (
                    array_diff(array_keys($branch), self::CLASSLESS_BRANCH_KEYWORDS) === []
                    || ($branchTypes !== null && !in_array('object', $branchTypes, true))
                    // A map (`{additionalProperties: {type: array}}`) is held as its array, and an `allOf` of
                    // assertions alone makes no class either: each was taken for a member, and every list
                    // item was "a union with no discriminator" (5.3.4).
                    || $this->shapes->isMapLikeObjectSchema($branch)
                    || $this->shapes->isPatternPropertiesOnlyObjectSchema($branch)
                    || $this->isAllOfOfAssertionsAlone($branch)
                    // A free-form object, alone or beside scalars (`{type: [integer, object, null]}`), is held as sent.
                    || !self::branchNamesAClass($branch)
                )
            ) {
                $this->noteClasslessBranch($branch);
                continue;
            }
            if (is_string($ref)) {
                $member = $this->registry->schemaRefToClassName($ref, $this->run->extraction->constraintSourceFile ?? $this->run->rootSpecFile());
            } elseif (
                $this->inheritance->isObjectUnionMemberOfItsOwn($branch, $ownerClassName)
                // Any branch the generator registered a class for is that member — a nested inline union with
                // other keywords beside it (`{oneOf: […], not: {…}}`), entered below like a `$ref` to one, or an
                // `allOf` of a reference and a union (5.3.4; laravel threw "a union with no discriminator" for
                // every item of a list of them).
                || array_key_exists(InheritanceModel::inlineUnionMemberClassName(ownerClassName: $ownerClassName, keyword: $keyword, index: $index), $this->run->dtoSchemas())
            ) {
                $member = InheritanceModel::inlineUnionMemberClassName(ownerClassName: $ownerClassName, keyword: $keyword, index: $index);
            } else {
                // No class was made of the branch (`{properties: {}, additionalProperties: false}` holds `{}` alone):
                // it names none, and the members are the other branches' classes (5.3.4; laravel threw "a union
                // with no discriminator" for an item only another branch takes).
                $this->noteClasslessBranch($branch);

                continue;
            }
            $memberSchema = $this->run->dtoSchemas()[$member] ?? null;
            // An inline branch the generator made no class of (`{properties: {}, additionalProperties: false}` holds
            // `{}` alone) names none: the members are the other branches' classes (5.3.4).
            if ($memberSchema === null && !is_string($ref)) {
                $this->noteClasslessBranch($branch);

                continue;
            }
            if (!is_array($memberSchema) || array_key_exists($member, $this->run->discriminatorSchemas())) {
                return null;
            }
            if ($this->shapes->rendersAsUnion($memberSchema)) {
                if (in_array($member, $seen, true) || !$this->isUnhydratableUnionClass($member)) {
                    return null;
                }
                $nested = $this->laravelUnionComponentLeaves(schema: $memberSchema, ownerClassName: $member, seen: [...$seen, $member]);
                if ($nested === null) {
                    return null;
                }
                $members = array_values(array_unique([...$members, ...$nested]));

                continue;
            }
            if (!in_array($member, $members, true)) {
                $members[] = $member;
            }
        }

        return $members;
    }

    /**
     * Whether a generated class is a union interface NOTHING can hydrate a payload into: a `oneOf`/`anyOf`
     * over object members with no `discriminator` to choose between them.
     *
     * The same condition {@see warnAboutUnhydratableUnionProperties()} reports at generation time, asked
     * about the class rather than about a property, so an emitter can decline to write a call that cannot
     * work. `LaravelEmitter::laravelNestedDtoExpression()` is the one that used to write it.
     */
    public function isUnhydratableUnionClass(string $class): bool
    {
        if (array_key_exists($class, $this->run->discriminatorSchemas())) {
            return false;
        }

        $schema = $this->run->dtoSchemas()[$class] ?? null;
        if (!is_array($schema) || !$this->shapes->rendersAsUnion($schema)) {
            return false;
        }

        foreach (['oneOf', 'anyOf'] as $keyword) {
            if (array_key_exists($keyword, $schema) && $this->collectsObjectUnionMembers($schema[$keyword], $class)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a union has referenced, inline or nested object members that become an interface.
     * A union of SCALARS becomes a PHP union type (`int|string`) instead, which hydrates fine.
     *
     * `$ownerClassName` is the union's class, which an `allOf` member (and a `$ref` with siblings,
     * written as one) resolves its references against — as `collectUnionTypes()` does.
     */
    private function collectsObjectUnionMembers(mixed $variants, string $ownerClassName): bool
    {
        if (!is_array($variants)) {
            return false;
        }

        foreach ($variants as $variant) {
            if (!is_array($variant)) {
                continue;
            }

            // Inline objects, `allOf` objects and nested unions are materialized by collectUnionTypes()
            // too. They produce the same interface as referenced members, so hydration needs the same
            // treatment instead of calling a factory that interface does not have. An `allOf` member
            // was not counted: symfony typed the property as the bare interface and refused every
            // object, laravel called the interface's missing `fromValidated()`.
            if (
                $this->inheritance->isObjectUnionMemberOfItsOwn($variant, $ownerClassName)
                || $this->collectsObjectUnionMembers($variant['oneOf'] ?? null, $ownerClassName)
                || $this->collectsObjectUnionMembers($variant['anyOf'] ?? null, $ownerClassName)
            ) {
                return true;
            }

            if (!is_string($variant['$ref'] ?? null)) {
                continue;
            }

            $memberClass = $this->registry->schemaRefToClassName($variant['$ref']);
            if (array_key_exists($memberClass, $this->run->dtoSchemas())) {
                return true;
            }
        }

        return false;
    }

    /**
     * The top-level members of a PHP type, without `null` — generics (`array<int, X|Y>`) stay whole.
     *
     * @return list<string>
     */
    public function unionMembersBesideNull(string $phpType): array
    {
        $members = [];
        $depth = 0;
        $current = '';
        foreach (str_split(ltrim(trim($phpType), '?')) as $character) {
            $depth += match ($character) {
                '<' => 1,
                '>' => -1,
                default => 0,
            };
            if ($character === '|' && $depth === 0) {
                $members[] = trim($current);
                $current = '';

                continue;
            }
            $current .= $character;
        }
        $members[] = trim($current);

        return array_values(array_filter(
            array: $members,
            callback: static fn(string $member): bool => $member !== '' && $member !== 'null',
        ));
    }

    /**
     * The generated classes of a union holding TWO or more of them — `Olive|Teal`, `Olive|Teal|null`,
     * `Olive|Teal|string` — in declaration order, or `[]` for any other type. Beside them only scalars,
     * enums and `DateTimeImmutable` may stand: a plain `array` member makes a JSON object ambiguous
     * between a class and the free-form value, and that is left alone.
     *
     * The wire value alone does not say which class it is, so a mode building one has to ask each
     * member's own schema — the validator has already decided that one of them matches.
     *
     * @return list<string>
     */
    public function unionClassMembers(string $phpType): array
    {
        $classes = [];
        foreach ($this->unionMembersBesideNull($phpType) as $member) {
            if (in_array($member, ['string', 'int', 'float', 'bool', 'DateTimeImmutable'], true)) {
                continue;
            }
            $short = PhpEmission::shortClassName($member);
            if ($short === 'DateTimeImmutable' || array_key_exists($short, $this->run->enumSchemas())) {
                continue;
            }
            if (!array_key_exists($short, $this->run->dtoSchemas())) {
                return [];
            }
            $classes[] = $short;
        }

        return count($classes) >= 2 ? $classes : [];
    }
}
