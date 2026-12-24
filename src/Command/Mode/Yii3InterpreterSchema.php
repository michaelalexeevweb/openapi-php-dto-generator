<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Command\Mode;

use OpenapiPhpDtoGenerator\Command\Emit\DtoParts;
use OpenapiPhpDtoGenerator\Command\Emit\InterpreterConstraintFilter;
use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Command\Generation\SchemaRegistryView;
use OpenapiPhpDtoGenerator\Command\Schema\ConstraintExtractor;
use OpenapiPhpDtoGenerator\Command\Schema\NestedContainerValidation;
use OpenapiPhpDtoGenerator\Command\Schema\SchemaBranches;
use OpenapiPhpDtoGenerator\Command\Schema\SchemaRegistryReads;
use OpenapiPhpDtoGenerator\Command\Schema\SchemaShapes;
use OpenapiPhpDtoGenerator\Command\Schema\UnionModel;
use OpenapiPhpDtoGenerator\Schema\SchemaClassifier;
use OpenapiPhpDtoGenerator\Service\DtoSchemaKeywords;

/**
 * The constraints a yii3 class hands the interpreter callback: the class schema with its inline `allOf`
 * merged, the branches the hydrator holds as decoded arrays spelled out, map values and union members
 * inlined, and what the native attributes already check pruned (`Yii3NativeRules`).
 *
 * Asked by `Yii3Emitter` only; asks nothing back and keeps no state. Made with the emitter.
 *
 * @phpstan-import-type SchemaProperty from GenerateDtoCommand
 *
 * @internal
 */
final class Yii3InterpreterSchema
{
    /** Keywords beside a `$ref` that assert nothing about the value (`nullable` is the reference's own). */
    private const array ANNOTATION_KEYWORDS = [
        'nullable', 'description', 'title', 'example', 'examples', 'deprecated', 'readOnly', 'writeOnly', 'default', 'externalDocs',
    ];

    public function __construct(
        private readonly SchemaRegistryView $view,
        private readonly SchemaShapes $shapes,
        private readonly SchemaRegistryReads $registry,
        private readonly UnionModel $unions,
        private readonly NestedContainerValidation $nested,
        private readonly ConstraintExtractor $constraints,
        private readonly SchemaClassifier $schemaClassifier,
        private readonly InterpreterConstraintFilter $constraintFilter,
        private readonly DtoParts $parts,
        private readonly Yii3HeldTypes $heldTypes,
        private readonly Yii3NativeRules $nativeRules,
    ) {
    }

    /**
     * The constraints the emitted interpreter enforces for a class: what no native rule covers.
     *
     * @param array<int, SchemaProperty> $properties
     * @return array<string, mixed>
     */
    public function interpreterConstraintsOf(string $className, array $properties): array
    {
        // `allowScalarKeywords: true`, unlike Symfony mode. That mode passes false because it has a
        // native `#[Assert\*]` for every scalar keyword; this one does not — `multipleOf`, `const` and
        // most `format` values have no yiisoft rule at all, and with false they were dropped from the
        // interpreter too and enforced NOWHERE. Measured: `{"f":7}` against `multipleOf: 3` was
        // accepted. What the emitted rules DO cover is pruned below instead, so one mistake is still
        // reported once.
        return $this->nativeRules->pruneNativelyCovered(
            constraints: $this->constraintFilter->filterInterpreterConstraints(
                constraints: $this->shapes->withConstraintSourceOf(
                    className: $className,
                    extraction: fn(): array => $this->constraints->extractValidationConstraints(
                        propertySchema: $this->withNullableClassItemsSpelledOut(
                            schema: $this->withHeldArrayBranchesSpelledOut(
                                schema: $this->withMapValuesInlined(
                                    schema: $this->classSchemaWithInlineAllOfMerged($this->view->dtoSchemas()[$className] ?? [], $className),
                                ),
                                className: $className,
                                properties: $properties,
                            ),
                            properties: $properties,
                        ),
                    ),
                ),
                allowScalarKeywords: true,
                unmaterializedProperties: $this->parts->mixedPropertyNames($properties) + $this->heldDecodedPropertyNames($properties),
                aroundNestedDtoProperties: $this->constraintFilter->propertiesBesideTheirReferencedClass(
                    classSchema: $this->classSchemaWithInlineAllOfMerged($this->view->dtoSchemas()[$className] ?? [], $className),
                    properties: $properties,
                    className: $className,
                ),
                // The built class's payload view holds only the names it declares; the others are
                // checked on the raw input by `undeclaredRequiredRule()`.
                requiredCheckedOnInput: $this->requiredCheckedOnInput($properties),
            ),
            properties: $properties,
        );
    }

    /**
     * Per property, the `required` names `undeclaredRequiredRule()` checks on the raw input — what
     * the interpreter must not judge again against the built class's payload view, which never holds them.
     *
     * @param array<int, SchemaProperty> $properties
     * @return array<string, list<string>>
     */
    private function requiredCheckedOnInput(array $properties): array
    {
        $checked = [];
        foreach ($properties as $property) {
            // A parameter gets no such rule (`validationAttributes()`), so the interpreter keeps its names.
            $isParameter = ($property['inQuery'] ?? false) === true
                || ($property['inPath'] ?? false) === true
                || ($property['inHeader'] ?? false) === true
                || ($property['inCookie'] ?? false) === true;
            $names = $isParameter ? [] : $this->nativeRules->undeclaredRequiredNames(ltrim($property['type'], '?'), $property['constraints'] ?? []);
            if ($names !== []) {
                $checked[$property['openApiName']] = $names;
            }
        }

        return $checked;
    }

    /**
     * A class schema written as `allOf`, seen as the object the emitted class actually is.
     *
     * `analyzeSchema()` merges the INLINE branches of an `allOf` into the class's own properties and
     * leaves a single `$ref` branch as the parent to extend. The constraint path read the raw schema
     * instead, so a property written `bag: {allOf: [{type: object, required: [test], …}]}` produced a
     * synthesized class carrying `$test` and NO constraints at all: `allOf` is not a keyword this
     * mode's interpreter reads, and nothing else asserted the `required`. Measured 2026-08-31 — the
     * other four modes report the missing key once, yii3 reported nothing.
     *
     * Only the inline branches are merged. A `$ref` branch is inheritance: the parent class carries its
     * own constraints and enforces them for itself, so merging them here would report every violation
     * of a parent rule twice.
     *
     * @param array<mixed> $schemaDefinition
     * @return array<mixed>
     */
    private function classSchemaWithInlineAllOfMerged(array $schemaDefinition, string $ownerClass, bool $intoBuiltObject = true): array
    {
        $allOf = $schemaDefinition['allOf'] ?? null;
        if (!is_array($allOf) || $allOf === []) {
            return $schemaDefinition;
        }

        $merged = $schemaDefinition;
        $merged = array_diff_key($merged, ['allOf' => true]);
        $residual = [];

        foreach ($allOf as $branch) {
            if (!is_array($branch)) {
                continue;
            }

            if (array_key_exists('$ref', $branch)) {
                $branch = is_string($branch['$ref'])
                    ? $this->resolvedRefSchema($branch['$ref'], $ownerClass)
                    : [];
                if ($branch === []) {
                    continue;
                }
            }

            $required = [
                ...(is_array($merged['required'] ?? null) ? $merged['required'] : []),
                ...(is_array($branch['required'] ?? null) ? $branch['required'] : []),
            ];
            $properties = $this->parts->withRestatedPropertySchemas(
                properties: is_array($merged['properties'] ?? null) ? $merged['properties'] : [],
                restated: is_array($branch['properties'] ?? null) ? $branch['properties'] : [],
            );

            // A clashing keyword, or a fragment with its own `unevaluated*`, stays a fragment of its own (5.3.4).
            [$flat, $kept] = DtoParts::allOfFragmentSplit(merged: $merged, fragment: $branch, intoBuiltObject: $intoBuiltObject);
            $merged = [...$merged, ...$flat];
            if ($kept !== []) {
                $residual[] = $kept;
            }
            if ($required !== []) {
                $merged['required'] = array_values(array_unique($required));
            }

            if ($properties !== []) {
                $merged['properties'] = $properties;
            }
        }
        if ($residual !== []) {
            $merged['allOf'] = $residual;
        }

        return $merged;
    }

    /**
     * The object a `$ref` names, as a schema, for merging a parent's own assertions into a child.
     *
     * @return array<mixed>
     */
    private function resolvedRefSchema(string $ref, string $ownerClass): array
    {
        // Resolved against the file the `$ref` was WRITTEN IN, not against the root document. A child
        // schema in `sub/child.yaml` naming `../common/base.yaml#/…` means a sibling of `sub/`, and
        // resolving it from the root made generation fail outright with `Referenced OpenAPI file not
        // found`. Introduced with this helper in 2.15.12, measured with a three-file fixture in 2.15.18;
        // runtime mode always used the owning file, which is why only yii3 broke.
        $className = $this->registry->schemaRefToClassName(
            ref: $ref,
            currentSourceFile: $this->shapes->getSchemaSourceFile($ownerClass),
        );
        $definition = $this->view->dtoSchemas()[$className] ?? null;
        if (!is_array($definition)) {
            return [];
        }

        return $this->classSchemaWithInlineAllOfMerged($definition, $className);
    }

    /**
     * Takes a `readOnly` property name — and one with a schema `default` — out of the schema-level
     * `required` list.
     *
     * The interpreter runs over `toOpenApiValidationPayload()`, which is what the object HOLDS after
     * hydration — and a readOnly property is excluded from the input by `OPENAPI_WRITE_ONLY`, so that
     * payload never carries it. Left in `required`, the class contradicted itself: it both refused to
     * read the field from a request and then demanded the field be there. OpenAPI settles which half
     * is wrong — readOnly plus required takes effect on the RESPONSE only.
     *
     * A name the class declares no property for goes too, for the same reason: that payload can never
     * carry it, so every object — a correct response included — failed `field "x" is required`. The
     * generator warns that such a requirement is enforced nowhere, which is what the other four modes
     * do; this one enforced it everywhere. Kept where `additionalProperties` or `patternProperties` may
     * supply the key.
     *
     * Top level only. A nested `required` belongs to a nested schema, whose own properties are not
     * these.
     *
     * @param array<string, mixed> $constraints
     * @param array<int, SchemaProperty> $properties
     * @return array<string, mixed>
     */
    public function pruneReadOnlyFromRequired(array $constraints, array $properties): array
    {
        $required = $constraints['required'] ?? null;
        if (!is_array($required)) {
            return $constraints;
        }

        $waivedNames = [];
        $declaredNames = [];
        foreach ($properties as $property) {
            $declaredNames[] = $property['openApiName'];
            // A required property with a `default` is waived the same way: the default answers for an
            // absent key, as in every other mode — a body without `perPage` was refused as missing it.
            if (($property['readOnly'] ?? false) === true || ($property['default'] ?? null) !== null) {
                $waivedNames[] = $property['openApiName'];
            }
        }
        $opensTheObject = ($constraints['additionalProperties'] ?? false) !== false
            || array_key_exists('patternProperties', $constraints);
        $undeclaredNames = $opensTheObject
            ? []
            : array_filter($required, static fn(mixed $name): bool => !in_array($name, $declaredNames, true));

        if ($waivedNames === [] && $undeclaredNames === []) {
            return $constraints;
        }

        $kept = array_values(array_diff($required, $waivedNames, $undeclaredNames));

        // Rebuilt rather than unset: the result says what the constraints ARE, and "nothing is
        // required any more" is expressed by not writing the key. Walked in place so `required`
        // keeps its position — appending it instead would move it in every emitted constant.
        $rebuilt = [];
        foreach ($constraints as $keyword => $value) {
            if ($keyword !== 'required') {
                $rebuilt[$keyword] = $value;

                continue;
            }
            if ($kept !== []) {
                $rebuilt[$keyword] = $kept;
            }
        }

        return $rebuilt;
    }

    /**
     * The items of a list of a generated class that admits null (`array<?Crate>`) written out for the
     * interpreter. `#[Collection]` drops what is not an array, the null among it, so such a list is
     * hydrated without it and its items stay the decoded arrays — which nothing checked: `[{"lid": 1}]`
     * passed a `type: string` of the class. The interpreter judges them against the class instead.
     *
     * @param array<string, mixed> $schema
     * @param array<int, SchemaProperty> $properties
     * @return array<string, mixed>
     */
    private function withNullableClassItemsSpelledOut(array $schema, array $properties): array
    {
        if (!is_array($schema['properties'] ?? null)) {
            return $schema;
        }
        foreach ($properties as $property) {
            $name = $property['openApiName'];
            $items = $schema['properties'][$name]['items'] ?? null;
            $itemType = $this->heldTypes->arrayItemType($property);
            if (
                !is_array($items)
                || $itemType === null
                || !str_starts_with($itemType, '?')
                || !$this->heldTypes->isGeneratedDtoType(substr($itemType, 1))
                || $this->heldTypes->isUnionInterface(substr($itemType, 1))
            ) {
                continue;
            }
            $schema['properties'][$name]['items'] = $this->nested->inlineNestedContainerValidation(schema: $items, belowMaterialization: true);
        }

        return $schema;
    }

    /**
     * The class schema with the object branch of every union the hydrator keeps as the decoded array
     * written out the way a value nothing materializes is: its `allOf` merged into one object and its
     * enums marked for inline validation.
     *
     * A union of a generated class beside `array` or `bool` (`ProbeDingo|bool|array`) is never built
     * into the class — the native caster takes the array first — so the interpreter judges the array
     * against the branch. That branch was still read as if the class checked it: an `allOf` of object
     * fragments was left for the class cascade and reduced to `{type: object}`, and a property enum was
     * dropped as one its PHP enum type checks. `{"dingo": {"tern": 5}}` and `{"macaw": {"llama": 60}}`
     * against `enum: [-5]` passed. A `$ref` branch is spelled out already (`unionRefTarget()`).
     *
     * @param array<string, mixed> $schema
     * @param array<int, SchemaProperty> $properties
     * @return array<string, mixed>
     */
    private function withHeldArrayBranchesSpelledOut(array $schema, string $className, array $properties): array
    {
        if (!is_array($schema['properties'] ?? null)) {
            return $schema;
        }
        foreach ($properties as $property) {
            $name = $property['openApiName'];
            $propertySchema = $schema['properties'][$name] ?? null;
            // A union of two or more classes is held as the decoded array too: its `allOf`-wrapped
            // object branches (`anyOf: [{allOf: [Olive…]}, {allOf: [Teal…]}]`) were left for classes
            // never built, and `{"ibex": {}}` passed both members' `required`.
            // An untyped union (`mixed`, emitted `string|int|float|bool|array|null`) holds the object as
            // decoded just the same: a member `allOf: [{type: string}, {$ref: Indigo}]` beside the object
            // branch types the property that way, and the branch's enum went into an enum type nothing
            // builds, its `$ref` to an enum component with it.
            if (
                !is_array($propertySchema)
                || (
                    !$this->holdsUnionClassAsArray($property['type'])
                    && !$this->holdsUnionInterfaceAsArray($property['type'])
                    && !$this->heldTypes->isUnionOfClasses($property['type'])
                    && $property['type'] !== 'mixed'
                )
            ) {
                continue;
            }
            $propertySchema = $this->withUnionComponentInlined($propertySchema, $className);
            $schema['properties'][$name] = $this->withHeldObjectBranchesSpelledOut($propertySchema, $className);
        }

        return $schema;
    }

    /**
     * Every object branch of a union held as the decoded array, written out — the branches of a union
     * NESTED in a branch as well (`oneOf: [{oneOf: [{…}, {type: object, allOf: [{…}]}]}, {type: null}]`).
     * The nested union is held as the same array, and its `allOf` branch was reduced to `{type: object}`
     * or to a branch "the class checks": `{}` passed a `required`.
     *
     * @param array<string, mixed> $schema
     * @return array<string, mixed>
     */
    private function withHeldObjectBranchesSpelledOut(array $schema, string $className, int $depth = 0): array
    {
        if ($depth >= 8) {
            return $schema;
        }
        // The implicit mapping names each member by the schema its `$ref` names: written out first, before a
        // member is spelled out below and has no `$ref` left to be named by. Read off the spelled-out members,
        // a member composed by `allOf` (`big_hound: {allOf: [$ref Hound, {…}]}`) was no tag at all, and its
        // valid body was refused as "discriminator kind must be one of: Kitten".
        $schema = $this->shapes->withImplicitDiscriminatorMapping($schema);
        // A union inside an `allOf` member is held as the same array (`oneOf: [{allOf: [{oneOf: [{…},
        // $ref Four]}]}, …]`): left as written, its `$ref` branch went to a class never built and the
        // union was dropped, so the outer branch matched every object (5.3.4).
        if (is_array($schema['allOf'] ?? null)) {
            foreach ($schema['allOf'] as $index => $member) {
                if (is_array($member) && !array_key_exists('$ref', $member)) {
                    $schema['allOf'][$index] = $this->withHeldObjectBranchesSpelledOut($member, $className, $depth + 1);
                }
            }
        }
        foreach (['oneOf', 'anyOf'] as $keyword) {
            if (!is_array($schema[$keyword] ?? null)) {
                continue;
            }
            foreach ($schema[$keyword] as $index => $branch) {
                // A bare `$ref` to a component built by `allOf` is the same branch behind a name:
                // spelled out by its reference, the fragments were still left for the class.
                $branchRef = is_array($branch) && count($branch) === 1 && is_string($branch['$ref'] ?? null) ? $branch['$ref'] : null;
                $referencedClass = $branchRef === null
                    ? null
                    : $this->registry->schemaRefToClassName(ref: $branchRef, currentSourceFile: $this->shapes->getSchemaSourceFile($className));
                if ($branchRef !== null && is_array($this->view->dtoSchemas()[$referencedClass]['allOf'] ?? null)) {
                    // Still the member it names: a tag that names it picks this branch (`x-discriminator-branches`).
                    $branch = [...$this->resolvedRefSchema($branchRef, $className), 'x-php-inlined-member' => $referencedClass];
                } elseif (is_array($branch)) {
                    // A `$ref` to a union COMPONENT is that union, held as the same array: its members
                    // were left as written, and a `{$ref: Teal, required: [marten]}` member went to a class
                    // never built — `{}` passed both members' `required` (fuzz seed 44013).
                    /** @var array<string, mixed> $branch */
                    $branch = $this->withUnionComponentInlined($branch, $className);
                }
                if (!is_array($branch) || array_key_exists('$ref', $branch)) {
                    continue;
                }
                $branch = $this->withHeldObjectBranchesSpelledOut($branch, $className, $depth + 1);
                if ($this->constraintFilter->interpreterShadowType($branch) !== 'object') {
                    $schema[$keyword][$index] = $branch;

                    continue;
                }
                $schema[$keyword][$index] = $this->nested->inlineNestedContainerValidation(
                    schema: $this->withAllOfFragmentsMerged($branch, $className),
                    belowMaterialization: true,
                );
            }
        }

        return $schema;
    }

    /**
     * A property `$ref` to a union COMPONENT, written out as that component's union.
     *
     * The inline spelling (`anyOf: [{…object…}, {type: array}]`) has its object branch checked against
     * the held array; behind a name the same union reached the interpreter as the component's, with the
     * object branch left to a class that is never built — reduced to `x-php-checked-by-class`, or with
     * its property `enum` moved into an enum type the array does not hold. `{"toucan": {"kiwi": 3}}`
     * passed a `multipleOf: 2`. Only a bare `$ref`, or one beside annotations that assert nothing
     * (`description`, `title`, …): beside `description: d` the union was left to the component, its
     * object member reduced to `{type: object}`, and `{"quokka": {"crane": "x"}}` passed an integer
     * `crane`. Other siblings leave the property as it is. The wrapper `allOf: [{$ref: Mauve}]` is the
     * same reference: behind it `{"jackal": {"tern": "x"}}` passed an integer `tern`.
     *
     * A member written `{$ref: Hen, properties: {…}}` is spelled out as `allOf: [{$ref: Hen}, {…}]`, the
     * way the same member inline on a property is read: left as the reference it was, the branch went
     * to a class the property never holds and was reduced to `x-php-checked-by-class`, so
     * `{"b": {"tern": "abc"}}` passed Hen's `maxLength: 2` beside a `null` member.
     *
     * @param array<string, mixed> $propertySchema
     * @return array<string, mixed>
     */
    private function withUnionComponentInlined(array $propertySchema, string $className): array
    {
        // The single-member wrapper `allOf: [{$ref: Mauve}]` names the same component: left as it was,
        // the union stayed the component's and its `allOf`-built object member was cut to `{type: object}`.
        $ref = $this->shapes->referenceOrSingleRefAllOf($propertySchema);
        $nullable = $this->schemaClassifier->honoursNullable($propertySchema);
        if ($ref === null) {
            return $propertySchema;
        }
        // The keyword that carries the reference; an `allOf` beside a `$ref` asserts and keeps the property.
        $carrier = array_key_exists('$ref', $propertySchema) ? '$ref' : 'allOf';
        foreach (array_keys($propertySchema) as $keyword) {
            if (
                $keyword !== $carrier
                && !in_array($keyword, self::ANNOTATION_KEYWORDS, true)
                && !str_starts_with($keyword, 'x-')
            ) {
                return $propertySchema;
            }
        }
        $componentClass = $this->registry->schemaRefToClassName(ref: $ref, currentSourceFile: $this->shapes->getSchemaSourceFile($className));
        $definition = $this->view->dtoSchemas()[$componentClass] ?? null;
        if (!is_array($definition) || (!is_array($definition['oneOf'] ?? null) && !is_array($definition['anyOf'] ?? null))) {
            return $propertySchema;
        }
        foreach (['oneOf', 'anyOf'] as $keyword) {
            if (!is_array($definition[$keyword] ?? null)) {
                continue;
            }
            $members = [];
            foreach ($definition[$keyword] as $member) {
                $members[] = is_array($member) ? $this->refWithSiblingsAsAllOf($member) : $member;
            }
            $definition[$keyword] = $members;
        }

        return $definition + ($nullable ? ['nullable' => true] : []);
    }

    /**
     * A `{$ref: X, <assertions>}` union member as `allOf: [{$ref: X}, {<assertions>}]`: both judge the
     * value, and the spelling is one the object-branch inlining merges. Any other member as it is — a
     * bare reference, or one beside annotations and `nullable` only.
     *
     * @param array<mixed> $member
     * @return array<mixed>
     */
    private function refWithSiblingsAsAllOf(array $member): array
    {
        if (!is_string($member['$ref'] ?? null)) {
            return $member;
        }
        $siblings = [];
        $asserts = false;
        foreach ($member as $keyword => $value) {
            if ($keyword === '$ref') {
                continue;
            }
            $siblings[$keyword] = $value;
            if (!in_array($keyword, self::ANNOTATION_KEYWORDS, true) && !str_starts_with((string)$keyword, 'x-')) {
                $asserts = true;
            }
        }
        if (!$asserts) {
            return $member;
        }

        return ['allOf' => [['$ref' => $member['$ref']], $siblings]];
    }

    /**
     * An object schema with its `allOf` fragments merged into it, fragments of fragments included — the
     * way `classSchemaWithInlineAllOfMerged()` reads a class, as deep as the fragments nest.
     *
     * @param array<string, mixed> $schema
     * @return array<string, mixed>
     */
    private function withAllOfFragmentsMerged(array $schema, string $ownerClass): array
    {
        // A `false` fragment admits nothing, and merged it was lost (5.3.4): left as it stands, the interpreter
        // judges it.
        if (is_array($schema['allOf'] ?? null) && in_array(false, $schema['allOf'], true)) {
            return $schema;
        }
        for ($depth = 0; $depth < 8 && is_array($schema['allOf'] ?? null) && $schema['allOf'] !== []; $depth++) {
            $merged = $this->classSchemaWithInlineAllOfMerged($schema, $ownerClass, intoBuiltObject: false);
            // What is left under `allOf` clashes with what stands beside it: merging again changes nothing.
            if ($merged === $schema) {
                break;
            }
            $schema = $merged;
        }

        return $schema;
    }

    /**
     * The properties whose union holds the decoded array where a class stands in the type — beside an
     * `array` or `bool` member, or two classes and more (`Umber|array|null`, `Olive|Teal`). Nothing
     * builds a class there, so an `allOf` anywhere inside is the interpreter's, as under `mixed`: a
     * member `{type: object, allOf: [{required: [tern]}]}` of a union one property down was cut to
     * `{type: object}` and matched every object.
     *
     * @param array<int, SchemaProperty> $properties
     * @return array<string, true>
     */
    private function heldDecodedPropertyNames(array $properties): array
    {
        $held = [];
        foreach ($properties as $property) {
            if ($this->holdsUnionClassAsArray($property['type']) || $this->heldTypes->isUnionOfClasses($property['type'])) {
                $held[$property['openApiName']] = true;
            }
        }

        return $held;
    }

    /**
     * Whether a union INTERFACE beside scalars (`Coral|bool`, emitted `Coral|bool|array`) is held as the
     * decoded array: nothing builds an interface, so the object stays as sent, and its members are the
     * interpreter's to check — a `{$ref: Teal, required: [marten]}` member was left to a class never
     * built, and `{}` passed both members' `required` (fuzz seed 44013).
     */
    private function holdsUnionInterfaceAsArray(string $phpType): bool
    {
        $unionClass = $this->parts->unionClassBesideScalars($phpType);

        return $unionClass !== null && $this->heldTypes->isUnionInterface($unionClass);
    }

    /**
     * Whether a union's generated class member is never built and the property holds the decoded array
     * instead: beside an `array` member the hydrator keeps the array as sent, beside a `bool` one the
     * property is typed with `array` added for the same reason (`unionClassBesideBool()`).
     */
    private function holdsUnionClassAsArray(string $phpType): bool
    {
        $unionClass = $this->parts->unionClassBesideScalars($phpType);

        return $unionClass !== null
            && !$this->heldTypes->isUnionInterface($unionClass)
            && ($this->parts->unionHasArrayMember($phpType) || $this->heldTypes->unionClassBesideBool($phpType));
    }

    /**
     * The class schema with every value the hydrator does NOT build written out in place, so the
     * interpreter checks it.
     *
     * The other modes build an object per value and validate it through it. The yii3 hydrator builds one
     * only for a property typed by a class and for the items of a list (`#[Collection]`) — so a map of
     * objects, and anything typed by a union interface, holds the decoded arrays. With the `$ref` left as
     * it was, the constraints kept at most `type: object` and NOTHING checked the values:
     * `{"byId": {"k": {"id": 0}}}` passed a `minimum: 1`. Inlined, the interpreter checks each value, an
     * array or an object `create()` was given alike.
     *
     * @param array<string, mixed> $schema
     * @return array<string, mixed>
     */
    private function withMapValuesInlined(array $schema): array
    {
        if (!is_array($schema['properties'] ?? null)) {
            return $schema;
        }

        $properties = [];
        foreach ($schema['properties'] as $name => $property) {
            if (is_array($property)) {
                $union = $this->nullableUnionValueSchema($property);
                if ($union !== null) {
                    $property = $union;
                }
                $property = $this->withEnumBranchesInlined($property);
                // A property `$ref` to a MAP component is the map: its values are held as decoded as
                // the inline spelling's, and were checked by nothing behind the reference. A bare `$ref`
                // to a LIST component likewise: its items, a discriminated union held as decoded arrays,
                // were left `type: array` where the inline `items: {$ref: Shape}` got the members. Not
                // beside sibling keywords, which read the target as an in-place applicator.
                $mapRef = $this->shapes->referenceOrSingleRefAllOf($property);
                $bareListRef = $mapRef !== null && SchemaBranches::isAnnotatedReference($this->schemaClassifier, $property) && $this->registry->arrayAliasDefinition($mapRef) !== null;
                if ($mapRef !== null && ($this->shapes->mapComponentDefinition($mapRef) !== null || $bareListRef)) {
                    $property = $this->nested->inlineArrayAliasForConstraints($property);
                } elseif ($mapRef !== null && !array_key_exists('items', $property) && $this->registry->arrayAliasDefinition($mapRef) !== null) {
                    // Beside sibling keywords the reference stays the applicator it is, but its `items`
                    // judge every item all the same: `{$ref: Shelf, maxItems: 2}` of a list of a nullable
                    // union held its items as decoded arrays, and checked none of them.
                    $aliasItems = $this->nested->inlineArrayAliasForConstraints($property)['items'] ?? null;
                    if (is_array($aliasItems)) {
                        $property['items'] = $aliasItems;
                    }
                }
                foreach (['items', 'additionalProperties'] as $container) {
                    if (!is_array($property[$container] ?? null)) {
                        continue;
                    }
                    $union = $this->nullableUnionValueSchema($property[$container]);
                    if ($union !== null) {
                        $property[$container] = $union;
                        continue;
                    }
                    $ref = $this->shapes->referenceOrSingleRefAllOf($property[$container]);
                    // An inline object value is held as decoded too, so an enum or a `$ref` under it
                    // has no class to check it either.
                    $heldRaw = $ref !== null
                        ? $this->nested->nestedObjectRefDefinition($ref, $this->view->constraintSourceFile()) !== null
                        : is_array($property[$container]['properties'] ?? null);
                    if ($container === 'additionalProperties' && $heldRaw) {
                        // Depth two: below where anything is materialized, which is what makes it
                        // inline the `$ref` itself and everything under it.
                        $property[$container] = $this->nested->inlineNestedContainerValidation(
                            schema: $property[$container],
                            depth: 2,
                        );
                    }
                }
            }
            $properties[$name] = $property;
        }
        $schema['properties'] = $properties;

        return $schema;
    }

    /**
     * A `oneOf`/`anyOf` with an enum `$ref` among its branches, the enum written out in place.
     *
     * Such a branch extracts to nothing — elsewhere the enum CLASS is the check — and a branch that
     * asserts nothing makes the whole keyword unenforceable, so it was dropped: `Scope|int` accepted
     * `"nope"`. This mode keeps the value as sent (see the property type), so the branches have to
     * judge it.
     *
     * @param array<string, mixed> $schema
     * @return array<string, mixed>
     */
    private function withEnumBranchesInlined(array $schema): array
    {
        foreach (['oneOf', 'anyOf'] as $keyword) {
            if (!is_array($schema[$keyword] ?? null)) {
                continue;
            }
            $branches = [];
            foreach ($schema[$keyword] as $branch) {
                $ref = is_array($branch) ? $this->shapes->referenceOrSingleRefAllOf($branch) : null;
                $definition = $ref !== null ? $this->nested->nestedScalarRefDefinition($ref, $this->view->constraintSourceFile() ?? $this->view->rootSpecFile()) : null;
                // The branch's 3.0 `nullable` stays with the members: `{allOf: [{$ref: Kind}], nullable:
                // true}` written out as the bare enum refused the very null the branch admits.
                $branches[] = is_array($definition) && is_array($definition['enum'] ?? null)
                    ? $definition + ['x-php-inline-enum' => true] + ($this->schemaClassifier->honoursNullable($branch) ? ['nullable' => true] : [])
                    : $branch;
            }
            $schema[$keyword] = $branches;
        }

        return $schema;
    }

    /**
     * `unionValueSchema()` for every spelling of "this union, or null": `nullable` beside the
     * reference, and a `oneOf`/`anyOf` of the reference and a null branch.
     *
     * The second spelling has no `$ref` of its own, so it was not recognised as the union at all; its
     * branches extracted to nothing — the reference is a class check elsewhere — and the property kept
     * no constraint, so a member missing a required field, or a discriminator value no member answers
     * to, was hydrated as given.
     *
     * @param array<string, mixed> $schema
     * @return array<string, mixed>|null
     */
    private function nullableUnionValueSchema(array $schema): ?array
    {
        $union = $this->unionValueSchema($schema);
        if ($union !== null) {
            return $union + ($this->schemaClassifier->honoursNullable($schema) ? ['nullable' => true] : []);
        }

        foreach (['oneOf', 'anyOf'] as $keyword) {
            $branches = $schema[$keyword] ?? null;
            if (!is_array($branches) || count($branches) !== 2) {
                continue;
            }
            $member = null;
            $nullBranches = 0;
            foreach ($branches as $branch) {
                if (!is_array($branch)) {
                    continue;
                }
                if (SchemaBranches::isNullUnionBranch($this->schemaClassifier, $branch)) {
                    $nullBranches++;
                    continue;
                }
                // Marked nullable, so a union without a discriminator lists null as a member of its
                // own — `nullable` beside a `oneOf` admits nothing the members refuse.
                $member = $this->unionValueSchema($branch + ['nullable' => true]);
            }
            if ($member !== null && $nullBranches === 1) {
                return $member + ['nullable' => true];
            }
        }

        return null;
    }

    /**
     * The schema a value typed by a union interface is checked against, or null when it is not one.
     *
     * A discriminated union becomes an `if`/`then`/`else` chain on the discriminator — the interpreter
     * picks the branch on an OBJECT only, and here the value is the decoded array. Without a
     * discriminator the members are a `oneOf` (or `anyOf`) of their schemas.
     *
     * @param array<string, mixed> $schema
     * @return array<string, mixed>|null
     */
    private function unionValueSchema(array $schema): ?array
    {
        $ref = $this->shapes->referenceOrSingleRefAllOf($schema);
        // A union of another document is one too: read as local pointers only, it was no union, and
        // `{"kind": "zzz"}` — even a list — went through a property typed by it unchecked.
        $className = $ref === null ? null : $this->constraints->constraintRefClassName($ref);
        if ($className === null || !$this->heldTypes->isUnionInterface($className)) {
            return null;
        }
        $union = $this->view->dtoSchemas()[$className] ?? [];

        $discriminator = is_array($union['discriminator'] ?? null) ? $union['discriminator'] : [];
        $property = $discriminator['propertyName'] ?? null;
        $mapping = is_array($discriminator['mapping'] ?? null) ? $discriminator['mapping'] : [];
        // A union that leaves `mapping` out still has one: OAS names each member by the schema name
        // behind its `$ref`. Reading only the written map left the chain empty, so the members fell
        // through to a bare `oneOf` and neither the value nor the member it names was checked.
        if ($mapping === [] && is_string($property) && $this->shapes->hasUnionMembers($union)) {
            $mapping = $this->shapes->implicitDiscriminatorMapping($union);
        }
        $memberSchemas = [];
        foreach ($mapping as $value => $memberRef) {
            $memberSchemas[$value] = is_string($memberRef) ? $this->memberSchema($memberRef, $this->shapes->getSchemaSourceFile($className)) : [];
        }
        // An object base that leaves `mapping` out has its variants named by the schemas that `allOf`
        // it; the document spells none of them, so the map the generator built is read instead.
        if ($mapping === [] && !$this->shapes->hasUnionMembers($union)) {
            foreach ($this->view->discriminatorSchemas()[$className]['mapping'] ?? [] as $value => $memberClass) {
                $memberSchemas[$value] = $this->memberSchemaOfClass($memberClass);
            }
        }
        if (is_string($property) && $memberSchemas !== []) {
            $chain = null;
            foreach (array_reverse($memberSchemas, true) as $value => $memberSchema) {
                // `type` and `required` in the condition, not only the value: `properties` asserts
                // nothing about a value that is not an object, so a null — or an object without the
                // property — matched the first member and was checked as it. Now neither matches any
                // member, and the keywords around the chain report what is wrong.
                $link = [
                    'if' => ['type' => 'object', 'required' => [$property], 'properties' => [$property => ['const' => (string)$value]]],
                    'then' => $memberSchema,
                ];
                if ($chain !== null) {
                    $link['else'] = $chain;
                }
                $chain = $link;
            }

            $dispatched = [
                'type' => 'object',
                'required' => [$property],
                // Marked inline: an `enum` is otherwise taken for one a generated enum class enforces.
                'properties' => [$property => ['enum' => $this->unions->discriminatorValuesOf(className: $className, tag: $property, mapping: $memberSchemas), 'x-php-inline-enum' => true]],
            ] + $chain;
            // The component's own `properties` / `required` judge the value as much as the member the
            // tag names does: left out of the chain, `{"kind": "mail", "value": "x"}` passed the
            // component's `value: {type: integer}`. Merged beside the tag's own entry; a schema the
            // component gives the tag itself joins the tag's `enum` under an `allOf`.
            $own = $this->unionOwnKeywords($union, $className);
            $ownRequired = is_array($own['required'] ?? null) ? $own['required'] : [];
            $properties = is_array($own['properties'] ?? null) ? $own['properties'] : [];
            $tagSchema = $dispatched['properties'][$property];
            $ownTag = $properties[$property] ?? null;
            $ownTagEnum = $this->registry->tagEnum(schema: ['properties' => [$property => $ownTag]], tag: $property);
            if (is_array($ownTag) && UnionModel::tagEnumIsMapping(mapping: $memberSchemas, tagEnum: $ownTagEnum)) {
                // The tag's own enum lists exactly the mapped values: the dispatch's would only repeat it (5.3.6).
                $properties[$property] = $ownTag;
            } else {
                $properties[$property] = is_array($ownTag) && $ownTag !== []
                    ? ['allOf' => [$tagSchema, $ownTag]]
                    : $tagSchema;
            }
            $dispatched['properties'] = $properties;
            $dispatched['required'] = array_values(array_unique([$property, ...$ownRequired]));

            return $dispatched;
        }

        foreach (['oneOf', 'anyOf'] as $keyword) {
            if (is_array($union[$keyword] ?? null) && $union[$keyword] !== []) {
                $nullable = $this->schemaClassifier->honoursNullable($schema);
                $members = [];
                foreach ($union[$keyword] as $member) {
                    $member = is_array($member) ? $member : [];
                    // A bare reference is the member's class. Anything else — inline keywords, or a
                    // reference with assertions beside it (`allOf: [{$ref: Teal}, {required: [zebu]}]`)
                    // — written out in full: left as it was, the reference went to a class the
                    // property never holds, and `{"fox": {"marten": "x"}}` passed both members.
                    $bareRef = is_string($member['$ref'] ?? null) && $this->refWithSiblingsAsAllOf($member) === $member;
                    $memberRef = $bareRef || ($this->unions->isSingleRefAllOf($member) && array_keys($member) === ['allOf'])
                        ? $this->shapes->referenceOrSingleRefAllOf($member)
                        : null;
                    $member = $memberRef !== null
                        ? $this->memberSchema($memberRef, $this->shapes->getSchemaSourceFile($className))
                        : $this->nested->inlineNestedContainerValidation(
                            schema: $this->withAllOfFragmentsMerged($this->refWithSiblingsAsAllOf($member), $className),
                            depth: 2,
                        );
                    // Every member is a generated class, so an object: said outright, a member of
                    // object keywords alone no longer matches the null the branch below admits.
                    $members[] = $nullable && !array_key_exists('type', $member) ? ['type' => 'object'] + $member : $member;
                }
                // `nullable` beside the reference is lost on a list of member schemas, every one of which
                // refuses null — so null is a member of its own. Unless a member already is one: the
                // component's own `{type: 'null'}` made null match two `oneOf` branches, and refused it.
                if ($nullable && !$this->someMemberAdmitsNull($members)) {
                    $members[] = ['type' => 'null'];
                }

                return $this->unionOwnKeywords($union, $className) + [$keyword => $members];
            }
        }

        return null;
    }

    /**
     * Whether a member schema of a union admits null by itself: `{type: 'null'}`, a type list with
     * `null` in it, or `nullable: true`.
     *
     * @param list<array<mixed>> $members
     */
    private function someMemberAdmitsNull(array $members): bool
    {
        foreach ($members as $member) {
            $type = $member['type'] ?? null;
            if (DtoSchemaKeywords::typeAdmitsNull($type) || $this->schemaClassifier->honoursNullable($member)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The object keywords a union component carries beside its `oneOf`/`anyOf` — `type`, `required`,
     * `properties`, a key count or key names — which judge every member alike. A union checked as its
     * members' list lost them: `{"plain": {"value": "x", "kind": "mail"}}` passed the component's
     * `value: {type: integer}`, and an object of two keys passed a `maxProperties: 1` beside the union.
     *
     * @param array<mixed> $union
     * @return array<string, mixed>
     */
    private function unionOwnKeywords(array $union, string $className): array
    {
        $own = [];
        foreach (['type', 'required', 'properties', 'minProperties', 'maxProperties', 'dependentRequired', 'propertyNames'] as $keyword) {
            if (array_key_exists($keyword, $union)) {
                $own[$keyword] = $union[$keyword];
            }
        }

        return $own === [] ? [] : $this->shapes->withConstraintSourceOf(
            className: $className,
            extraction: fn(): array => $this->nested->inlineNestedContainerValidation(schema: $own, depth: 2),
        );
    }

    /**
     * One member of a union, written out: its own properties with the inline `allOf` branches merged,
     * and every `$ref` below it inlined.
     *
     * @return array<string, mixed>
     */
    private function memberSchema(string $ref, ?string $sourceFile = null): array
    {
        // A member of another document (`ext.json#/components/schemas/Dog`) is read relative to the
        // union's own document: read as nothing, its `then` was empty and the member went unchecked.
        $className = $this->registry->schemaRefToClassName($ref, $sourceFile ?? $this->view->rootSpecFile());
        if (!array_key_exists($className, $this->view->dtoSchemas())) {
            return [];
        }

        return $this->memberSchemaOfClass($className);
    }

    /**
     * @return array<string, mixed>
     */
    private function memberSchemaOfClass(string $className): array
    {
        // The member's `$ref`s are written relative to ITS document: read against the holder's, a member
        // of another document named a same-named file beside the root, and generation failed.
        return $this->shapes->withConstraintSourceOf(
            className: $className,
            extraction: fn(): array => $this->nested->inlineNestedContainerValidation(
                schema: $this->classSchemaWithInlineAllOfMerged($this->view->dtoSchemas()[$className] ?? [], $className),
                depth: 2,
            ),
        );
    }
}
