<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Command\Schema;

use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Command\Generation\DocumentLoader;
use OpenapiPhpDtoGenerator\Command\Generation\GenerationConfig;
use OpenapiPhpDtoGenerator\Command\Generation\GenerationRun;
use OpenapiPhpDtoGenerator\Schema\SchemaClassifier;
use OpenapiPhpDtoGenerator\Schema\SchemaKinds;
use RuntimeException;

/**
 * The properties of a class and their PHP types: `analyzeSchema()` builds a class's metadata (its
 * properties, parent, union types, discriminator) from the registered schema, extracting each property
 * with its type, nullability and constraints; inline objects and enums a property only implies are
 * registered as classes of their own on the way (`expandNestedSchemas()` before analysis, the rest
 * while every class is analysed, before the first is rendered).
 *
 * Made per run with the run's config, state and schema services (`DtoGenerator::beginRun()`).
 *
 * @phpstan-import-type SchemaProperty from GenerateDtoCommand
 * @phpstan-import-type SchemaMetadata from GenerateDtoCommand
 *
 * @internal
 */
final class TypeResolver
{
    /** @var array<string, true> classes whose `allOf` properties are being collected, see `allOfBranchProperties()` */
    private array $allOfPropertiesInProgress = [];

    /**
     * The properties of a class once the registry is complete, by class and the state the reading depends
     * on — see `getSchemaProperties()`.
     *
     * @var array<string, array<int, SchemaProperty>>
     */
    private array $schemaPropertiesRead = [];

    /** @var array<string, true> array aliases whose type is being resolved, see `resolveArrayAliasRefType()` */
    private array $arrayAliasesInProgress = [];

    /** @var array<string, string> the one class of each reference that reaches itself, see `sharedObjectClass()` */
    private array $sharedObjectClasses = [];

    /** @var array<string, bool> whether a reference reaches itself, by `sharedObjectReference()` */
    private array $sharedObjectsReachingThemselves = [];

    /** @var array<string, true> the references and classes one `holdsSharedObject()` walk went through */
    private array $sharedObjectsWalked = [];

    public function __construct(
        private readonly GenerationConfig $config,
        private readonly GenerationRun $run,
        private readonly DocumentLoader $documents,
        private readonly EnumRegistry $enums,
        private readonly SchemaShapes $shapes,
        private readonly SchemaRegistry $registry,
        private readonly InheritanceModel $inheritance,
        private readonly UnionModel $unions,
        private readonly ConstraintExtractor $constraints,
        private readonly PropertyDetails $details,
        private readonly SchemaClassifier $schemaClassifier,
    ) {
    }

    public function expandNestedSchemas(): void
    {
        $processed = [];

        while (true) {
            $unprocessed = array_diff(array_keys($this->run->dtoSchemas()), array_keys($processed));
            if ($unprocessed === []) {
                return;
            }

            foreach ($unprocessed as $className) {
                $processed[$className] = true;
                $schemaDefinition = $this->run->dtoSchemas()[$className];
                // Its references resolve against the document that declares it, as when it is rendered.
                $this->run->extraction->constraintSourceFile = $this->shapes->getSchemaSourceFile($className);
                try {
                    $this->collectNestedFromSchema(ownerClassName: $className, schemaDefinition: $schemaDefinition);
                } finally {
                    $this->run->extraction->constraintSourceFile = null;
                }
            }
        }
    }

    /**
     * @param array<mixed> $schemaDefinition
     */
    private function collectNestedFromSchema(string $ownerClassName, array $schemaDefinition): void
    {
        if (array_key_exists('allOf', $schemaDefinition) && is_array($schemaDefinition['allOf'])) {
            foreach ($schemaDefinition['allOf'] as $allOfItem) {
                if (!is_array($allOfItem)) {
                    continue;
                }

                if (array_key_exists('$ref', $allOfItem)) {
                    continue;
                }

                $this->collectNestedFromObjectSchema($ownerClassName, $allOfItem);
            }
        }

        // The `properties` written beside an `allOf` are the class's too (`analyzeSchema()` merges them):
        // skipped here, an inline class one of them implies — `z: {allOf: [{$ref: Four}, {required: [y]}]}`
        // beside `allOf: [{type: object}]` — was named by the class but never registered, and its file
        // never written: `Class "…Z" not found` at the first value (5.3.5).
        $this->collectNestedFromObjectSchema($ownerClassName, $schemaDefinition);
    }

    /**
     * @param array<mixed> $schemaDefinition
     */
    private function collectNestedFromObjectSchema(string $ownerClassName, array $schemaDefinition): void
    {
        $properties = $schemaDefinition['properties'] ?? null;
        if (!is_array($properties)) {
            return;
        }

        foreach ($properties as $propertyName => $propertySchema) {
            if (!is_array($propertySchema)) {
                continue;
            }

            $this->resolvePropertyType(
                propertySchema: $this->details->withAliasesInlined($propertySchema, $ownerClassName),
                ownerClassName: $ownerClassName,
                propertyName: (string)$propertyName,
            );
        }
    }

    /**
     * @param array<string, mixed> $schemaDefinition
     * @return SchemaMetadata
     */
    public function analyzeSchema(string $className, array $schemaDefinition): array
    {
        if (!$this->run->registryComplete()) {
            $this->schemaPropertiesRead = [];
        }
        if (array_key_exists('allOf', $schemaDefinition) && is_array($schemaDefinition['allOf'])) {
            return $this->analyzeAllOfSchema(className: $className, schemaDefinition: $schemaDefinition, allOf: $schemaDefinition['allOf']);
        }

        // Requirement-only arms beside the properties: a class, the arms checked at the class level.
        if ($this->shapes->hasClassLevelUnionArmsOnly($schemaDefinition)) {
            return [
                'properties' => $this->classLevelUnionObjectProperties(schemaDefinition: $schemaDefinition, className: $className),
                'extends' => null,
                'unionTypes' => [],
                'discriminator' => $this->run->discriminatorSchemas()[$className] ?? null,
            ];
        }

        $keyword = SchemaShapes::interfaceUnionKeyword($schemaDefinition);
        if ($keyword !== null) {
            return $this->analyzeUnionSchema(className: $className, schemaDefinition: $schemaDefinition, variants: $schemaDefinition[$keyword], keyword: $keyword);
        }

        // A plain-object schema that is a mapping target of a oneOf/anyOf discriminator base has no
        // allOf $ref linking it to the base, so link it here: it extends the abstract base.
        $memberBase = $this->inheritance->discriminatorBaseForMember($className);
        $memberExtends = ($memberBase !== null && $this->inheritance->memberExtendsUnionBase($className, $memberBase)) ? $memberBase : null;

        return [
            'properties' => $this->extractProperties(schemaDefinition: $schemaDefinition, ownerClassName: $className),
            'extends' => $memberExtends,
            'unionTypes' => [],
            'discriminator' => $this->run->discriminatorSchemas()[$className] ?? null,
        ];
    }

    /**
     * @param array<string, mixed> $schemaDefinition
     * @param array<mixed> $variants the branches under `$keyword`
     * @param 'oneOf'|'anyOf' $keyword
     * @return SchemaMetadata
     */
    private function analyzeUnionSchema(string $className, array $schemaDefinition, array $variants, string $keyword): array
    {
        if (array_key_exists($className, $this->run->discriminatorSchemas())) {
            return $this->discriminatorBaseMetadata($className, $schemaDefinition);
        }

        $unionTypes = $this->inheritance->collectUnionTypes(
            ownerClassName: $className,
            variants: $variants,
            keyword: $keyword,
            owner: $schemaDefinition,
        );

        return [
            'properties' => [],
            'extends' => null,
            'unionTypes' => $unionTypes,
            'discriminator' => null,
        ];
    }

    /**
     * A schema composed with `allOf`: one branch may be its parent, the others are merged as its own properties.
     *
     * @param array<string, mixed> $schemaDefinition
     * @param array<mixed> $allOf the schema's `allOf` branches
     * @return SchemaMetadata
     */
    private function analyzeAllOfSchema(string $className, array $schemaDefinition, array $allOf): array
    {
        $extends = $this->allOfParent($className, $allOf);
        // The base's parent arrives through the base, like the parent branch itself.
        $inheritedRef = $extends === null ? null : $this->inheritance->unionBaseParent($extends);

        $allProperties = $this->allOfOwnProperties(
            className: $className,
            schemaDefinition: $schemaDefinition,
            allOf: $allOf,
            extends: $extends,
            inheritedRef: $inheritedRef,
        );

        $allProperties = [
            ...$allProperties,
            ...$this->unionBranchOnlyProperties(
                schemaDefinition: $schemaDefinition,
                className: $className,
                declared: [...$allProperties, ...($extends === null ? [] : $this->getSchemaProperties($extends))],
            ),
        ];

        // Several branches may declare the same property: each narrows it, so they are merged, and
        // only types no value can satisfy at once are refused.
        $allProperties = $this->details->mergeRestatedProperties(
            properties: $this->details->withSiblingRequired($allProperties, $schemaDefinition),
            className: $className,
        );
        if ($extends !== null) {
            $allProperties = $this->withInheritedRestatements(
                properties: $allProperties,
                parentClassName: $extends,
                schemaDefinition: $schemaDefinition,
                className: $className,
            );
        }

        // Own properties must not collide — case-insensitively — with the inherited accessors.
        $inheritedNames = $extends === null
            ? []
            : array_map(
                callback: static fn(array $property): string => $property['name'],
                array: $this->getSchemaProperties($extends),
            );
        $allProperties = $this->details->dedupeCaseInsensitivePropertyNames($allProperties, $inheritedNames);

        return [
            'properties' => $allProperties,
            'extends' => $extends,
            'unionTypes' => [],
            'discriminator' => $this->run->discriminatorSchemas()[$className] ?? null,
        ];
    }

    /**
     * The class an `allOf` schema extends, null when every branch is merged.
     *
     * @param array<mixed> $allOf the schema's `allOf` branches
     */
    private function allOfParent(string $className, array $allOf): ?string
    {
        // Referenced class names, in declaration order, used to detect a discriminator base.
        $refClassNames = [];
        foreach ($allOf as $allOfItem) {
            if (is_array($allOfItem) && array_key_exists('$ref', $allOfItem) && is_string($allOfItem['$ref'])) {
                $refClassNames[] = $this->registry->schemaRefToClassName(
                    ref: $allOfItem['$ref'],
                    currentSourceFile: $this->shapes->getSchemaSourceFile($className),
                );
            }
        }

        // A discriminator variant is usually declared as `allOf: [$ref base, $ref mixin, ...]`.
        // The plain ref-count rule below would flatten every branch and drop the `extends base`
        // link, so `is_a($variant, $base)` fails at runtime and a property typed as the base
        // cannot hold the variant. When this schema is a mapping target of one of its own allOf
        // refs, make that ref the parent and merge the remaining branches as own properties.
        // Otherwise keep the historical rule: a single $ref means inheritance, multiple $refs
        // are merged.
        $discriminatorParent = $this->inheritance->findDiscriminatorBaseAmongRefs($className, $refClassNames);
        $extends = $discriminatorParent ?? $this->inheritance->singleRefParent($refClassNames);
        // A mapping target of a `oneOf` / `anyOf` discriminator base composed with `allOf` is a
        // member of that base as much as a plain object is: it extends the abstract base, and a
        // `$ref` it would otherwise extend is merged like any other branch. Unlinked, runtime
        // refused its payload — "Discriminator mapping class Kit must extend or implement Hue" —
        // and a property typed with the base could not hold it.
        // Runtime keeps the `$ref` parent: the base extends it when every member names it
        // (`unionBaseParent()`), and a member with a parent of its own does not extend the base.
        $memberBase = $discriminatorParent === null ? $this->inheritance->discriminatorBaseForMember($className) : null;
        if ($memberBase !== null && $this->inheritance->memberExtendsUnionBase($className, $memberBase)) {
            $extends = $memberBase;
        }

        return $extends;
    }

    /**
     * What the branches of an `allOf` schema, and the `properties` beside them, declare as its own — the
     * parent branch left out, in declaration order, before any merging.
     *
     * @param array<string, mixed> $schemaDefinition
     * @param array<mixed> $allOf the schema's `allOf` branches
     * @param ?string $extends the class the schema extends
     * @param ?string $inheritedRef the parent that arrives through `$extends`
     * @return array<int, SchemaProperty>
     */
    private function allOfOwnProperties(string $className, array $schemaDefinition, array $allOf, ?string $extends, ?string $inheritedRef): array
    {
        $allProperties = [];

        foreach ($allOf as $allOfItem) {
            if (!is_array($allOfItem)) {
                continue;
            }

            if (array_key_exists('$ref', $allOfItem) && is_string($allOfItem['$ref'])) {
                $refClassName = $this->registry->schemaRefToClassName(
                    ref: $allOfItem['$ref'],
                    currentSourceFile: $this->shapes->getSchemaSourceFile($className),
                );

                // The parent branch is inherited (its properties arrive via getParentProperties);
                // every other branch is merged as own properties.
                if ($refClassName === $extends || $refClassName === $inheritedRef) {
                    continue;
                }

                foreach ($this->getSchemaProperties($refClassName) as $property) {
                    $allProperties[] = $property;
                }
                continue;
            }

            foreach (
                $this->extractProperties(
                    schemaDefinition: $allOfItem,
                    ownerClassName: $className,
                    siblingProperties: $this->allOfBranchProperties($schemaDefinition, $className),
                ) as $property
            ) {
                $allProperties[] = $property;
            }
        }

        // The `properties` beside the `allOf` are the class's own as well — see `getSchemaProperties()`.
        if (is_array($schemaDefinition['properties'] ?? null) && $schemaDefinition['properties'] !== []) {
            foreach (
                $this->extractProperties(
                    schemaDefinition: $schemaDefinition,
                    ownerClassName: $className,
                    siblingProperties: $this->allOfBranchProperties($schemaDefinition, $className),
                ) as $property
            ) {
                $allProperties[] = $property;
            }
        }

        return $allProperties;
    }

    /**
     * Metadata for a oneOf/anyOf discriminator base: an abstract class that carries the
     * discriminator methods (its members extend it). It has no union members and no shared
     * properties of its own; in runtime it extends the parent all its members name (`unionBaseParent()`).
     *
     * @param array<string, mixed> $schemaDefinition
     * @return SchemaMetadata
     */
    private function discriminatorBaseMetadata(string $className, array $schemaDefinition): array
    {
        return [
            'properties' => $this->extractProperties($schemaDefinition, $className),
            'extends' => $this->inheritance->unionBaseParent($className),
            'unionTypes' => [],
            'discriminator' => $this->run->discriminatorSchemas()[$className],
            'abstract' => true,
        ];
    }

    /**
     * A property's `$ref` is relative to the file that declares its class, and EVERY reader of the
     * property resolves it — its type, its default, its temporal format, the null its target admits —
     * not only the constraint extraction. Read outside that file, a reference from another document
     * resolved against the root one, and a file of the same name beside the root, which does not
     * declare the schema, failed the whole generation. An inline object has no file of its own and
     * keeps the one it was found in.
     *
     * @param array<string, mixed> $schemaDefinition
     * @param array<string, string> $siblingProperties PHP name => wire name of what the `allOf` branches of the class declare
     * @return array<int, SchemaProperty>
     */
    private function extractProperties(array $schemaDefinition, string $ownerClassName, array $siblingProperties = []): array
    {
        return $this->shapes->withConstraintSourceOf(
            className: $ownerClassName,
            extraction: fn(): array => $this->extractPropertiesInOwnerFile(
                schemaDefinition: $schemaDefinition,
                ownerClassName: $ownerClassName,
                siblingProperties: $siblingProperties,
            ),
        );
    }

    /**
     * `extractProperties()` with the owner's file in force.
     *
     * @param array<string, mixed> $schemaDefinition
     * @param array<string, string> $siblingProperties PHP name => wire name of what the `allOf` branches of the class declare
     * @return array<int, SchemaProperty>
     */
    private function extractPropertiesInOwnerFile(array $schemaDefinition, string $ownerClassName, array $siblingProperties): array
    {
        $properties = $schemaDefinition['properties'] ?? [];
        $required = $schemaDefinition['required'] ?? [];

        $this->documents->assertDocumentNodeIsAnObject($properties, sprintf('%s.properties', $ownerClassName));
        if (!is_array($properties)) {
            return [];
        }

        $this->details->assertSchemaRequiredIsAListOfNames($required, $ownerClassName);

        $requiredMap = [];
        foreach ($required as $requiredProperty) {
            $requiredMap[(string)$requiredProperty] = true;
        }

        $result = [];
        /** @var array<string, string> $normalizedToOpenApiName */
        $normalizedToOpenApiName = [];
        // What every property's PHP name must clear, the same for each: built once per class, where rebuilt for
        // every property it made a class of N properties cost N^2 name normalizations (5.4.0).
        $classPropertyNames = [
            ...array_map(
                callback: $this->shapes->normalizePropertyName(...),
                array: array_map('strval', array_keys($properties)),
            ),
            ...array_map('strval', array_keys($siblingProperties)),
        ];
        $reserved = $this->details->generatedMemberNames($classPropertyNames);
        /** @var array<string, true> $claimedLower the keys of `$normalizedToOpenApiName`, lower-cased */
        $claimedLower = [];

        foreach ($properties as $propertyName => $propertySchema) {
            // A property whose WHOLE schema is a boolean. `true` is the empty schema and constrains
            // nothing; `false` admits no value at all, so the document is saying the key may never
            // carry one. Both were skipped here, which dropped the property from the emitted class
            // altogether — and a key the class does not declare is a key nothing checks, so
            // `{"f": "x"}` against `f: false` was accepted. `not: true` is the array spelling of
            // `false`: `true` matches every value, so "must NOT match it" holds for none.
            if (is_bool($propertySchema)) {
                $propertySchema = $propertySchema ? [] : ['not' => true];
            }

            if (!is_array($propertySchema)) {
                continue;
            }

            $openApiPropertyName = (string)$propertyName;

            $propertySchema = $this->constraints->applyDiscriminatorPropertyEnumIfNeeded(
                ownerClassName: $ownerClassName,
                propertyName: $openApiPropertyName,
                propertySchema: $propertySchema,
            );
            // Aliases are inlined FIRST: everything below reads the property's own keywords, and an
            // `enum` that arrives with the alias has to be marked for constraint validation like any
            // inline one — otherwise it is silently dropped and the values are never checked.
            $propertySchema = $this->details->withAliasesInlined($propertySchema, $ownerClassName);
            $propertySchema = $this->constraints->markInlineEnumValidation($propertySchema);

            [$type, $nullableBySchema] = $this->resolvePropertyType(
                propertySchema: $propertySchema,
                ownerClassName: $ownerClassName,
                propertyName: $openApiPropertyName,
            );
            $isRequired = array_key_exists($openApiPropertyName, $requiredMap);
            $nullable = $nullableBySchema || !$isRequired;
            $default = $this->resolvePropertyDefault($propertySchema, $type, $ownerClassName);
            $description = $this->details->extractDescription($propertySchema);
            $example = $this->details->extractExample($propertySchema);
            $temporalFormat = $this->details->resolveTemporalPhpDocFormat($propertySchema);
            $itemsTemporalFormat = $this->details->resolveItemsTemporalPhpDocFormat($propertySchema);
            $constraints = $this->extractPropertyConstraints(
                propertySchema: $propertySchema,
                type: $type,
                ownerClassName: $ownerClassName,
            );

            // A parameter whose name collides with another parameter's IN A DIFFERENT LOCATION is
            // keyed by a disambiguated string so both survive — `id` and `idQuery` — while the name
            // the REQUEST carries stays `id` for both. The PHP name comes from the key; the wire
            // name, which the alias map and the deserializer's field lookup want, comes from here.
            $wireName = is_string($propertySchema['x-parameter-name'] ?? null)
                ? $propertySchema['x-parameter-name']
                : $openApiPropertyName;

            $normalizedName = $this->claimPhpPropertyName(
                openApiPropertyName: $openApiPropertyName,
                ownerClassName: $ownerClassName,
                classPropertyNames: $classPropertyNames,
                reserved: $reserved,
                siblingProperties: $siblingProperties,
                normalizedToOpenApiName: $normalizedToOpenApiName,
                claimedLower: $claimedLower,
            );
            $normalizedToOpenApiName[$normalizedName] = $openApiPropertyName;
            $claimedLower[strtolower($normalizedName)] = true;

            $result[] = [
                'name' => $normalizedName,
                'openApiName' => $wireName,
                'type' => $type,
                'nullable' => $nullable,
                'schemaNullable' => $nullableBySchema,
                'required' => $isRequired,
                'default' => $default,
                'description' => $description,
                'example' => $example,
                'temporalFormat' => $temporalFormat,
                'unionTemporalFormats' => $this->details->unionTemporalFormats($propertySchema),
                'itemsTemporalFormat' => $itemsTemporalFormat,
                ...self::parameterBindingOf($propertySchema),
                'constraints' => $constraints,
                'readOnly' => (bool)($propertySchema['readOnly'] ?? false),
                'writeOnly' => (bool)($propertySchema['writeOnly'] ?? false),
                'deprecated' => (bool)($propertySchema['deprecated'] ?? false),
                'isMap' => $this->unions->isMapType($type),
                'isShapeUnion' => $this->unions->unionAdmitsNonListShape($propertySchema),
            ];
        }

        return $result;
    }

    /**
     * The `default` of a property: its own, or the one its reference declares.
     *
     * @param array<string, mixed> $propertySchema
     */
    private function resolvePropertyDefault(array $propertySchema, string $type, string $ownerClassName): mixed
    {
        $default = $this->details->extractDefaultValue($propertySchema, $type);
        if (!array_key_exists('default', $propertySchema)) {
            // No inline default on the property itself: a pure `$ref` (or single-ref allOf)
            // inherits the `default` declared on the referenced schema. OpenAPI 3.0/3.1 both
            // treat this as valid — the default belongs to the target schema.
            $referencedDefault = $this->details->resolveReferencedDefault($propertySchema, $ownerClassName);
            if ($referencedDefault !== null) {
                $default = $referencedDefault;
            }
        }

        return $default;
    }

    /**
     * The constraints of a property, extracted as the root of its own extraction and with its
     * owner's file in force.
     *
     * @param array<string, mixed> $propertySchema
     * @return array<string, mixed>
     */
    private function extractPropertyConstraints(array $propertySchema, string $type, string $ownerClassName): array
    {
        // A `$ref` the extraction resolves is relative to the file that declares this property; an
        // inline object has no file of its own and keeps the one it was found in.
        //
        // A property is the ROOT of its own extraction, even when its class is read in the middle of
        // another one — Laravel spells a `$ref` union member out from its class's properties while the
        // union is still being extracted. Read as a nested entry, the property skipped the inlining,
        // and a `$ref` to a list alias kept `type: array` and lost its `items.maxLength`.
        $sourceFileBefore = $this->run->extraction->constraintSourceFile;
        $rootUnmaterializedBefore = $this->run->extraction->constraintRootUnmaterialized;
        $extractionDepthBefore = $this->run->extraction->constraintExtractionDepth;
        $this->run->extraction->constraintSourceFile = $this->shapes->getSchemaSourceFile($ownerClassName) ?? $sourceFileBefore;
        $this->run->extraction->constraintRootUnmaterialized = ltrim($type, '?') === 'mixed';
        $this->run->extraction->constraintExtractionDepth = 0;
        try {
            $constraints = $this->constraints->extractValidationConstraints($propertySchema);
        } finally {
            $this->run->extraction->constraintSourceFile = $sourceFileBefore;
            $this->run->extraction->constraintRootUnmaterialized = $rootUnmaterializedBefore;
            $this->run->extraction->constraintExtractionDepth = $extractionDepthBefore;
        }
        $constraints = $this->unions->withOwnUnionBranchClassMarked(
            constraints: $constraints,
            propertySchema: $propertySchema,
            type: $type,
            ownerClassName: $ownerClassName,
        );
        return $this->unions->withUnionBranchMembersGrouped(
            constraints: $constraints,
            propertySchema: $propertySchema,
            type: $type,
            ownerClassName: $ownerClassName,
        );
    }

    /**
     * Where a parameter is bound from and how it is serialized, as the `x-parameter-*` keys say.
     *
     * @param array<string, mixed> $propertySchema
     * @return array{inPath: bool, inQuery: bool, inHeader: bool, inCookie: bool, inQueryString: bool, parameterStyle: ?string, parameterExplode: ?bool, allowReserved: bool, allowEmptyValue: ?bool}
     */
    private static function parameterBindingOf(array $propertySchema): array
    {
        $paramIn = $propertySchema['x-parameter-in'] ?? null;
        $isInPath = $paramIn === 'path';
        $isInQuery = $paramIn === 'query';
        $isInHeader = $paramIn === 'header';
        $isInCookie = $paramIn === 'cookie';
        // OAS 3.2 `in: querystring` binds the raw query string, so it is a source of its own.
        $isInQueryString = $paramIn === 'querystring';
        $parameterStyle = is_string($propertySchema['x-parameter-style'] ?? null)
            ? $propertySchema['x-parameter-style']
            : null;
        $parameterExplode = is_bool($propertySchema['x-parameter-explode'] ?? null)
            ? $propertySchema['x-parameter-explode']
            : null;
        $allowReserved = (bool)($propertySchema['x-parameter-allow-reserved'] ?? false);
        $allowEmptyValue = is_bool($propertySchema['x-parameter-allow-empty-value'] ?? null)
            ? $propertySchema['x-parameter-allow-empty-value']
            : null;

        return [
            'inPath' => $isInPath,
            'inQuery' => $isInQuery,
            'inHeader' => $isInHeader,
            'inCookie' => $isInCookie,
            'inQueryString' => $isInQueryString,
            'parameterStyle' => $parameterStyle,
            'parameterExplode' => $parameterExplode,
            'allowReserved' => $allowReserved,
            'allowEmptyValue' => $allowEmptyValue,
        ];
    }

    /**
     * The PHP name a property is emitted under: normalized, and clear of the names already taken,
     * of the generated members and of what the sibling `allOf` branches declare.
     *
     * @param list<string> $classPropertyNames the normalized names of the class's `properties`, then the PHP
     *     names of what its `allOf` branches declare
     * @param array<string, true> $reserved the members the class generates, see `generatedMemberNames()`
     * @param array<string, string> $siblingProperties PHP name => wire name of what the `allOf` branches of the class declare
     * @param array<string, string> $normalizedToOpenApiName PHP name => key of the properties named so far
     * @param array<string, true> $claimedLower its keys, lower-cased
     */
    private function claimPhpPropertyName(
        string $openApiPropertyName,
        string $ownerClassName,
        array $classPropertyNames,
        array $reserved,
        array $siblingProperties,
        array $normalizedToOpenApiName,
        array $claimedLower,
    ): string {
        $normalizedName = $this->shapes->normalizePropertyName($openApiPropertyName);
        $alreadyMappedOpenApiName = $normalizedToOpenApiName[$normalizedName] ?? null;
        if ($alreadyMappedOpenApiName !== null && $alreadyMappedOpenApiName !== $openApiPropertyName) {
            throw new RuntimeException(sprintf(
                'Property name collision in %s: "%s" and "%s" normalize to "$%s".',
                $ownerClassName,
                $alreadyMappedOpenApiName,
                $openApiPropertyName,
                $normalizedName,
            ));
        }
        // A name no property took in any case is kept as it is — what the disambiguation answers too, without
        // reading every name taken so far (each key of the map belongs to another wire key).
        $caseName = array_key_exists(strtolower($normalizedName), $claimedLower)
            ? $this->details->disambiguateCaseInsensitiveName($normalizedName, $openApiPropertyName, $normalizedToOpenApiName)
            : $normalizedName;
        // Another `allOf` branch emits this PHP name for a DIFFERENT wire key — its own rename of
        // `this`, say — so the two must not merge as an override; the same wire key is one.
        $siblingWireName = $siblingProperties[$caseName] ?? null;
        if ($siblingWireName !== null && $siblingWireName !== $openApiPropertyName) {
            $reserved[strtolower($caseName)] = true;
        }
        // Neither renamed nor reserved: nothing to clear, and the list of names taken is not built for it.
        if ($caseName === $normalizedName && !array_key_exists(strtolower($caseName), $reserved)) {
            return $caseName;
        }
        // The suffixed name must miss the properties still to come as well: `this` renamed to
        // `this2` beside a real `this2` later in the list was a collision the order decided. A
        // case-only rename (`NAme` to `nAme2`) is a new name too, with members of its own.
        $phpName = $this->details->avoidGeneratedMemberName(
            name: $caseName,
            reserved: $reserved,
            taken: [...array_keys($normalizedToOpenApiName), ...$classPropertyNames],
            renamed: $caseName !== $normalizedName,
        );
        if ($phpName !== $caseName) {
            $this->run->warnOnce(sprintf(
                '%s: property "%s" is generated as $%s, read through %s: its own name is taken by a member '
                . 'the generated class declares. The wire name stays "%s".',
                $ownerClassName,
                $openApiPropertyName,
                $phpName,
                ReservedMemberNames::accessorOf(mode: $this->config->mode, propertyName: $phpName),
                $openApiPropertyName,
            ));
        }

        return $phpName;
    }

    /**
     * A property's type, its references read against the document that declares its owner: a class is
     * typed while ANOTHER is rendered too (a value class of another document's map), and a reference
     * into a third document is relative to the owner's, not to the class being written.
     *
     * @param array<string, mixed> $propertySchema
     * @return array{0: string, 1: bool}
     */
    private function resolvePropertyType(array $propertySchema, string $ownerClassName, string $propertyName): array
    {
        $sourceFileBefore = $this->run->extraction->constraintSourceFile;
        $this->run->extraction->constraintSourceFile = $this->shapes->getSchemaSourceFile($ownerClassName) ?? $sourceFileBefore;
        try {
            return $this->resolvePropertyTypeOfOwner($propertySchema, $ownerClassName, $propertyName);
        } finally {
            $this->run->extraction->constraintSourceFile = $sourceFileBefore;
        }
    }

    /**
     * @param array<string, mixed> $propertySchema
     * @return array{0: string, 1: bool}
     */
    private function resolvePropertyTypeOfOwner(array $propertySchema, string $ownerClassName, string $propertyName): array
    {
        $nullable = $this->schemaClassifier->declaresNull($propertySchema);

        // B: a $ref pointing to a scalar property of an external schema is inlined as that scalar,
        // so we neither emit a bogus class name nor pull in the whole external document.
        if (array_key_exists('$ref', $propertySchema) && is_string($propertySchema['$ref'])) {
            $inlinedScalar = $this->shapes->tryInlineExternalScalarRef(
                ref: $propertySchema['$ref'],
                currentSourceFile: $this->shapes->getSchemaSourceFile($ownerClassName),
            );
            if ($inlinedScalar !== null) {
                if ($nullable) {
                    $inlinedScalar['nullable'] = true;
                }

                return $this->resolvePropertyType(
                    propertySchema: $inlinedScalar,
                    ownerClassName: $ownerClassName,
                    propertyName: $propertyName,
                );
            }
        }

        if (array_key_exists('allOf', $propertySchema) && is_array($propertySchema['allOf'])) {
            return $this->resolveAllOfPropertyType(
                propertySchema: $propertySchema,
                allOf: $propertySchema['allOf'],
                ownerClassName: $ownerClassName,
                propertyName: $propertyName,
                nullable: $nullable,
            );
        }

        foreach (['oneOf', 'anyOf'] as $unionKeyword) {
            if (array_key_exists($unionKeyword, $propertySchema) && is_array($propertySchema[$unionKeyword])) {
                return $this->resolveComposedUnionPropertyType(
                    propertySchema: $propertySchema,
                    keyword: $unionKeyword,
                    ownerClassName: $ownerClassName,
                    propertyName: $propertyName,
                );
            }
        }

        // `{$ref: Swatch, properties: {alpha}, unevaluatedProperties: false}` describes ONE object the
        // reference and the keywords beside it share — the same object `allOf: [$ref Swatch]` with those
        // keywords beside it describes. Typed as Swatch, the value lost every key Swatch does not
        // declare on hydration: `alpha` went unchecked and an undeclared key could no longer be refused.
        $sharedObject = $this->inheritance->referencedObjectSharedWithSiblings($propertySchema, $ownerClassName);
        if ($sharedObject !== null) {
            return [
                $this->sharedObjectClass(
                    propertySchema: $propertySchema,
                    sharedObject: $sharedObject,
                    ownerClassName: $ownerClassName,
                    propertyName: $propertyName,
                ),
                $nullable,
            ];
        }

        if (array_key_exists('$ref', $propertySchema) && is_string($propertySchema['$ref'])) {
            return $this->resolveRefPropertyType(
                ref: $propertySchema['$ref'],
                ownerClassName: $ownerClassName,
                propertyName: $propertyName,
                nullable: $nullable,
            );
        }

        if (
            array_key_exists('enum', $propertySchema) && is_array(
                value: $propertySchema['enum'],
            ) && $propertySchema['enum'] !== []
            && $this->enums->canGenerateBackedEnumFromSchema($propertySchema)
        ) {
            return $this->resolveInlineEnumPropertyType(
                propertySchema: $propertySchema,
                ownerClassName: $ownerClassName,
                propertyName: $propertyName,
                nullable: $nullable,
            );
        }

        $type = $propertySchema['type'] ?? $this->details->typeOfTypelessValues($propertySchema);

        if (is_array($type)) {
            $nonNullTypes = array_values(
                array: array_filter($type, static fn(mixed $item): bool => is_string($item) && $item !== 'null'),
            );
            $nullable = count($nonNullTypes) !== count($type);

            if (count($nonNullTypes) > 1) {
                return self::phpTypeOfSeveralSchemaTypes($nonNullTypes, $nullable);
            }

            $type = $nonNullTypes[0] ?? 'mixed';
        }

        if (!is_string($type)) {
            return ['mixed', $nullable];
        }

        if ($type === 'string') {
            $formatType = $this->details->mapStringFormatType($propertySchema['format'] ?? null);
            if ($formatType !== null) {
                return [$formatType, $nullable];
            }
        }

        if ($type === 'object') {
            return $this->resolveInlineObjectPropertyType(
                propertySchema: $propertySchema,
                ownerClassName: $ownerClassName,
                propertyName: $propertyName,
                nullable: $nullable,
            );
        }

        if ($type === 'array') {
            return $this->resolveArrayPropertyType(
                propertySchema: $propertySchema,
                ownerClassName: $ownerClassName,
                propertyName: $propertyName,
                nullable: $nullable,
            );
        }

        return [self::phpScalarType($type), $nullable];
    }

    /**
     * The type of a property that carries an `allOf`.
     *
     * @param array<string, mixed> $propertySchema
     * @param array<mixed> $allOf the keyword as the document spells it, boolean members included
     * @return array{0: string, 1: bool}
     */
    private function resolveAllOfPropertyType(
        array $propertySchema,
        array $allOf,
        string $ownerClassName,
        string $propertyName,
        bool $nullable,
    ): array {
        // Every member taking null takes it for the whole: `{allOf: [{type: [object, null]}], unevaluatedProperties:
        // false}` built a class that refused the null its schema takes (5.3.4).
        if (!$nullable) {
            $nullable = $this->schemaClassifier->componentAdmitsNull($propertySchema);
        }
        // A BOOLEAN member is a legal subschema — `true` is the empty schema, `false` is the one
        // nothing satisfies — and neither carries a type. Every reader below assumes an array:
        // `array_key_exists('$ref', false)` is a TypeError, and it was an uncaught one, so a
        // document with `allOf: [false]` anywhere took the whole run down with a stack trace and
        // wrote no files at all, in all five modes.
        //
        // The members are dropped HERE, for the type decision only. The constraints keep the
        // boolean untouched, which is what makes the document still mean something:
        // `DtoValidator` reads `allOf: [false]` in that spelling already and refuses every value
        // against it. Nothing to expand, nothing to translate.
        $schemaMembers = array_values(array_filter(
            array: $allOf,
            callback: static fn(mixed $member): bool => is_array($member),
        ));

        // Only booleans were there. `false` admits nothing and `true` constrains nothing, so
        // either way no type can be read off the keyword and the property stays `mixed`.
        if ($schemaMembers === []) {
            return ['mixed', $nullable];
        }

        $propertySchema['allOf'] = $schemaMembers;

        $normalizedAllOf = $this->inheritance->normalizeAllOfPropertySchema($propertySchema);
        if ($normalizedAllOf !== null) {
            return $this->resolvePropertyType(
                propertySchema: $normalizedAllOf,
                ownerClassName: $ownerClassName,
                propertyName: $propertyName,
            );
        }

        // Keep legacy allOf behavior for refs/objects: single ref -> ref type, multi-part -> merged DTO.
        // The ref is typed as a bare `$ref` is: an array alias is the list, not a class — `allOf: [$ref
        // Head]` beside `items` over `Head: {type: array}` was typed `Head`, a class no run writes.
        if (count($propertySchema['allOf']) === 1 && array_key_exists('$ref', $propertySchema['allOf'][0])) {
            return $this->resolveRefPropertyType(
                ref: (string)$propertySchema['allOf'][0]['$ref'],
                ownerClassName: $ownerClassName,
                propertyName: $propertyName,
                nullable: $nullable,
            );
        }

        // allOf wrapping a single composed union (e.g. `allOf: [{ oneOf: [...] }]`) resolves to
        // the union type, not an empty merged object. Without this the property collapses to a
        // standalone empty DTO whose toArray() is always [].
        // No `is_array()` on the member any more — the filter above left only arrays here, and
        // that is the whole point of it: every reader below this line used to assume as much.
        if (count($propertySchema['allOf']) === 1) {
            $only = $propertySchema['allOf'][0];
            foreach (['oneOf', 'anyOf'] as $unionKeyword) {
                if (array_key_exists($unionKeyword, $only) && is_array($only[$unionKeyword])) {
                    [$unionType, $unionNullable] = $this->resolveComposedUnionPropertyType(
                        propertySchema: $only,
                        keyword: $unionKeyword,
                        ownerClassName: $ownerClassName,
                        propertyName: $propertyName,
                    );
                    return [$unionType, $nullable || $unionNullable];
                }
            }
        }

        // Branches that describe no key — `allOf: [{maximum: 30}, {minimum: 20}]`, an `if` in one
        // branch and its `then` in another — admit any value. Merged into a class, they refused
        // the number they were written for with `Cannot deserialize nested DTO … from non-array
        // value`; the value stays `mixed` and the `allOf` is checked as the constraint it is.
        // Read as JSON Schema reads it, as every inline schema is: the OpenAPI convention that a schema
        // describing keys is an object is a COMPONENT's (README.support-matrix). An inline `allOf` of
        // `{maxItems: 3}` beside `unevaluatedProperties: false` admits a list, which the class refused.
        if (!$this->registry->shapesAnObject(schema: $propertySchema, convention: false)) {
            return ['mixed', $nullable];
        }

        return [$this->synthesizePropertyClass($propertySchema, $ownerClassName, $propertyName), $nullable];
    }

    /**
     * The type of a property that is a `$ref` with nothing beside it to merge.
     *
     * @return array{0: string, 1: bool}
     */
    private function resolveRefPropertyType(string $ref, string $ownerClassName, string $propertyName, bool $nullable): array
    {
        $binaryType = $this->details->resolveBinaryRefType($ref, $this->shapes->getSchemaSourceFile($ownerClassName));
        if ($binaryType !== null) {
            return [$binaryType, $nullable];
        }

        $temporalType = $this->details->resolveTemporalRefType($ref, $this->shapes->getSchemaSourceFile($ownerClassName));
        if ($temporalType !== null) {
            return [$temporalType, $nullable];
        }

        // A $ref to a component schema whose top-level type is `array` is a type alias, not an
        // object: resolve it to the aliased array type (e.g. array<Item>) so the property
        // is typed as a list, instead of pointing at an empty generated class.
        $aliasArrayType = $this->resolveArrayAliasRefType(
            ref: $ref,
            ownerClassName: $ownerClassName,
            propertyName: $propertyName,
        );
        if ($aliasArrayType !== null) {
            return [$aliasArrayType, $nullable];
        }

        return [
            $this->registry->schemaRefToClassName(
                ref: $ref,
                currentSourceFile: $this->shapes->getSchemaSourceFile($ownerClassName),
            ),
            $nullable,
        ];
    }

    /**
     * The type of a property whose inline `enum` becomes a backed enum: the parent's, when the
     * property overrides an inherited one, or a class of its own.
     *
     * @param array<string, mixed> $propertySchema
     * @return array{0: string, 1: bool}
     */
    private function resolveInlineEnumPropertyType(array $propertySchema, string $ownerClassName, string $propertyName, bool $nullable): array
    {
        $parentEnumType = $this->resolveParentEnumTypeForOverride($ownerClassName, $propertyName, $propertySchema);
        if ($parentEnumType !== null) {
            return [$parentEnumType, $nullable];
        }

        $enumName = $ownerClassName . SchemaNames::normalizeClassName($propertyName);
        $type = $this->enums->resolveEnumBackingType($propertySchema);
        /** @var array<int, string|int> $values */
        $values = $this->enums->enumClassSpelling($propertySchema)['enum'];
        $enumName = $this->enums->registerSynthesizedEnum(
            enumName: $enumName,
            type: $type,
            values: $values,
            sourceFile: $this->shapes->getSchemaSourceFile($ownerClassName),
            varnames: EnumRegistry::extractEnumVarnames($propertySchema, $values),
            descriptions: EnumRegistry::extractEnumDescriptions($propertySchema, $values),
        );
        $this->shapes->recordSynthesizedOrigin($enumName, $ownerClassName, $propertyName);
        return [$enumName, $nullable];
    }

    /**
     * OAS 3.1 `type: [string, integer]` as a PHP union.
     *
     * @param array<int, string> $nonNullTypes
     * @return array{0: string, 1: bool}
     */
    private static function phpTypeOfSeveralSchemaTypes(array $nonNullTypes, bool $nullable): array
    {
        $phpUnionParts = array_values(
            array: array_unique(
                array: array_map(
                    callback: static fn(string $t): string => match ($t) {
                        'integer' => 'int',
                        'number' => 'float',
                        'string' => 'string',
                        'boolean' => 'bool',
                        'array' => 'array',
                        default => 'mixed',
                    },
                    array: $nonNullTypes,
                ),
            ),
        );

        // `mixed` cannot stand in a union — PHP refuses `string|mixed` at COMPILE time, so a
        // document writing `type: [string, object]` produced a file that could not be loaded at
        // all. One member that maps to nothing narrower therefore collapses the whole union:
        // `mixed` already includes every other member, so nothing is lost but the declaration.
        // It also swallows the nullability, because `?mixed` is a fatal for the same reason.
        if (in_array('mixed', $phpUnionParts, true)) {
            return ['mixed', false];
        }

        return [implode('|', $phpUnionParts), $nullable];
    }

    /**
     * The type of an inline `type: object` property: a map, or a class of its own.
     *
     * @param array<string, mixed> $propertySchema
     * @return array{0: string, 1: bool}
     */
    private function resolveInlineObjectPropertyType(array $propertySchema, string $ownerClassName, string $propertyName, bool $nullable): array
    {
        if ($this->shapes->isPatternPropertiesOnlyObjectSchema($propertySchema)) {
            $mapValueType = $this->resolvePatternPropertiesValueType(
                propertySchema: $propertySchema,
                ownerClassName: $ownerClassName,
                propertyName: $propertyName,
            );
            return ['array<string, ' . $mapValueType . '>', $nullable];
        }

        if ($this->shapes->isMapLikeObjectSchema($propertySchema)) {
            $mapValueType = $this->resolveAdditionalPropertiesValueType(
                propertySchema: $propertySchema,
                ownerClassName: $ownerClassName,
                propertyName: $propertyName,
            );
            return ['array<string, ' . $mapValueType . '>', $nullable];
        }

        return [$this->synthesizePropertyClass($propertySchema, $ownerClassName, $propertyName), $nullable];
    }

    /**
     * Registers the class an inline object of a property becomes, `<Owner><Property>`, in the
     * owner's file, and returns the name it was registered under.
     *
     * The same inline object in the same document met again below its own class is that class (5.4.0). A
     * union alias with an inline object member that names the alias again — `T: {anyOf: [{type: object,
     * properties: {k: {$ref: T}}}, {type: integer}]}` — is inlined where it is named, and its object made
     * a class per property: `HolderT`, then `HolderTK` for that class's `k`, `HolderTKK`, … — the registry
     * never completed, and the run ended when memory did, in every mode. A schema strictly inside another
     * is never equal to it, so only a reference that came round again finds one above itself.
     *
     * @param array<string, mixed> $schema
     */
    private function synthesizePropertyClass(array $schema, string $ownerClassName, string $propertyName): string
    {
        $sourceFile = $this->shapes->getSchemaSourceFile($ownerClassName);
        $inlineObject = 'inline:' . hash('xxh128', serialize([$sourceFile, $schema]));
        $above = $this->run->sharedObjectClassesAbove()[$ownerClassName] ?? [];
        if (array_key_exists($inlineObject, $above)) {
            return $above[$inlineObject];
        }
        $className = $this->registry->registerSynthesizedSchema(
            className: $ownerClassName . SchemaNames::normalizeClassName($propertyName),
            schemaDefinition: $schema,
            sourceFile: $sourceFile,
        );
        $this->shapes->recordSynthesizedOrigin($className, $ownerClassName, $propertyName);
        // Below every class its owner stands below (`GenerationRun::placeBelow()`), and below itself. Met again
        // while the classes render, the record analysis made — perhaps more since — is kept.
        $recorded = $this->run->sharedObjectClassesAbove()[$className] ?? null;
        if ($className !== $ownerClassName && ($recorded[$inlineObject] ?? null) !== $className) {
            $this->run->recordSharedObjectClasses(className: $className, classesAbove: [...($recorded ?? $above), $inlineObject => $className]);
        }

        return $className;
    }

    /**
     * The class of a reference that shares its object with the `unevaluatedProperties` beside it
     * (`InheritanceModel::referencedObjectSharedWithSiblings()`): `<Owner><Property>`, holding the
     * target's schema — and with it every such reference the target holds, the one that led here too.
     * `Vine: {properties: {next: {$ref: Vine, unevaluatedProperties: false}}}` makes `VineNext` out of
     * Vine's schema, which holds `next` again: built anew each time (`VineNextNext`, `VineNextNextNext`,
     * …) the registry never completed, and the run ended when memory did, in every mode (5.3.12).
     *
     * The same target with the same keywords beside it is the same schema, so a reference that reaches
     * itself — directly, through other classes, below a list, a map, an inline object or a union branch
     * — is ONE class, named where the document holds it first. One per property instead, a round
     * through four classes came to a class for every way through them, and the Laravel modes wrote
     * megabytes. A reference that does not reach itself keeps a class per property, as it always had.
     *
     * @param array<string, mixed> $propertySchema the reference and the keywords beside it
     * @param array<string, mixed> $sharedObject
     */
    private function sharedObjectClass(array $propertySchema, array $sharedObject, string $ownerClassName, string $propertyName): string
    {
        $reference = $this->sharedObjectReference($propertySchema, $ownerClassName);
        // Whatever the walk below misses, the way down from a class never holds the same reference twice.
        $above = $this->run->sharedObjectClassesAbove()[$ownerClassName] ?? [];
        if (array_key_exists($reference, $above)) {
            return $above[$reference];
        }
        if (!array_key_exists($reference, $this->sharedObjectsReachingThemselves)) {
            $this->sharedObjectsWalked = [];
            $this->sharedObjectsReachingThemselves[$reference] = $this->holdsSharedObject(
                schema: $sharedObject,
                reference: $reference,
                ownerClassName: $ownerClassName,
                branchesInherit: false,
            );
        }
        $reachesItself = $this->sharedObjectsReachingThemselves[$reference];
        if ($reachesItself && array_key_exists($reference, $this->sharedObjectClasses)) {
            return $this->sharedObjectClasses[$reference];
        }

        $className = $this->synthesizePropertyClass($sharedObject, $ownerClassName, $propertyName);
        // The class itself when one above holds the same object (`synthesizePropertyClass()`): placed there already.
        if (in_array($className, $above, true)) {
            return $className;
        }
        $this->run->recordSharedObjectClasses(
            className: $className,
            classesAbove: [...($this->run->sharedObjectClassesAbove()[$className] ?? $above), $reference => $className],
        );
        if ($reachesItself) {
            $this->sharedObjectClasses[$reference] = $className;
        }

        return $className;
    }

    /**
     * What tells one `sharedObjectClass()` reference from another: the class it names, the document it is
     * read against and the keywords beside it. Not the target's schema, which later passes rewrite: the
     * reference must stay the one it was when its class was built.
     *
     * @param array<string, mixed> $propertySchema
     */
    private function sharedObjectReference(array $propertySchema, string $ownerClassName): string
    {
        $sourceFile = $this->shapes->getSchemaSourceFile($ownerClassName);
        $ref = $propertySchema['$ref'] ?? null;

        return hash('xxh128', serialize([
            $sourceFile,
            is_string($ref) ? $this->registry->schemaRefToClassName(ref: $ref, currentSourceFile: $sourceFile) : null,
            array_diff_key($propertySchema, ['$ref' => true]),
        ]));
    }

    /**
     * Whether `$schema` holds the `sharedObjectClass()` reference `$reference` — in itself, in the target of
     * another such reference it holds, or in a class one of its `allOf` branches names, whose properties
     * it takes over. A plain reference is not followed: it is the class it names, and builds none.
     *
     * @param array<mixed> $schema
     * @param bool $branchesInherit whether `$schema` is the list of an `allOf`
     */
    private function holdsSharedObject(array $schema, string $reference, string $ownerClassName, bool $branchesInherit): bool
    {
        foreach ($schema as $keyword => $value) {
            if (!is_array($value)) {
                continue;
            }
            $followed = $this->schemaHeldThroughReference(schema: $value, ownerClassName: $ownerClassName, inherits: $branchesInherit);
            if ($followed !== null) {
                [$held, $heldSchema] = $followed;
                if ($held === $reference) {
                    return true;
                }
                if (!array_key_exists($held, $this->sharedObjectsWalked)) {
                    $this->sharedObjectsWalked[$held] = true;
                    if ($this->holdsSharedObject(schema: $heldSchema, reference: $reference, ownerClassName: $ownerClassName, branchesInherit: false)) {
                        return true;
                    }
                }
            }
            if ($this->holdsSharedObject(schema: $value, reference: $reference, ownerClassName: $ownerClassName, branchesInherit: $keyword === 'allOf')) {
                return true;
            }
        }

        return false;
    }

    /**
     * What a schema that is a reference brings into the class holding it: the object it shares with the
     * keywords beside it, under its `sharedObjectReference()` — or, as a branch of an `allOf`, the class it
     * names, under that name. Null for any other schema, and for a plain reference elsewhere.
     *
     * @param array<mixed> $schema
     * @return array{string, array<mixed>}|null
     */
    private function schemaHeldThroughReference(array $schema, string $ownerClassName, bool $inherits): ?array
    {
        $ref = $schema['$ref'] ?? null;
        if (!is_string($ref)) {
            return null;
        }
        /** @var array<string, mixed> $schema */
        $shared = $this->inheritance->referencedObjectSharedWithSiblings($schema, $ownerClassName);
        if ($shared !== null) {
            return [$this->sharedObjectReference($schema, $ownerClassName), $shared];
        }
        $className = $this->registry->schemaRefToClassName(ref: $ref, currentSourceFile: $this->shapes->getSchemaSourceFile($ownerClassName));
        $definition = $this->run->dtoSchemas()[$className] ?? null;

        return $inherits && is_array($definition) ? [$className, $definition] : null;
    }

    /**
     * The type of a `type: array` property, read off its `items`.
     *
     * @param array<string, mixed> $propertySchema
     * @return array{0: string, 1: bool}
     */
    private function resolveArrayPropertyType(array $propertySchema, string $ownerClassName, string $propertyName, bool $nullable): array
    {
        $items = $propertySchema['items'] ?? null;

        // `items` beside `prefixItems` judges only the positions past the tuple: typed by it, the
        // list made `[-75, "a"]` of `prefixItems: [{type: integer}], items: {type: string}` a list
        // of strings, and position 0 was refused. The members are told apart by the validator.
        if (!is_array($items) || $this->details->hasPrefixItems($propertySchema)) {
            return ['array', $nullable];
        }

        $itemNullable = $this->itemsAdmitNull($items);
        $itemPrefix = $itemNullable ? '?' : '';

        if (array_key_exists('$ref', $items) && is_string($items['$ref'])) {
            return $this->resolveRefItemsType(
                ref: $items['$ref'],
                itemPrefix: $itemPrefix,
                itemNullable: $itemNullable,
                ownerClassName: $ownerClassName,
                propertyName: $propertyName,
                nullable: $nullable,
            );
        }

        if (array_key_exists('enum', $items) && is_array($items['enum']) && $items['enum'] !== []) {
            $enumItemsType = $this->resolveEnumItemsType(
                items: $items,
                itemPrefix: $itemPrefix,
                ownerClassName: $ownerClassName,
                propertyName: $propertyName,
                nullable: $nullable,
            );
            if ($enumItemsType !== null) {
                return $enumItemsType;
            }
        }

        $itemsType = $this->shapes->soleTypeBesidesNull($items['type'] ?? null);

        // An object ITEM behind a composition — `items: {allOf: [{type: object, …}]}`, `{anyOf:
        // [{type: object, …}, {type: null}]}` — is an object with its own class, as the same schema
        // as a property or a map value is. Left to the type mapping below it became `mixed` and
        // stayed the decoded array: an empty item `{}` was written back as `[]`.
        $composedItemClass = $itemsType === null
            ? $this->composedObjectItemClass($items, $ownerClassName, $propertyName)
            : null;
        if ($composedItemClass !== null) {
            [$itemClassName, $itemClassNullable] = $composedItemClass;

            return ['array<' . $this->details->composePhpTypeHint($itemClassName, $itemNullable || $itemClassNullable) . '>', $nullable];
        }

        // A temporal ITEM behind a composition — `items: {allOf: [{format: date}]}`, `{oneOf:
        // [{format: date}]}`, `{anyOf: [{format: date}, {type: null}]}` — is a date, as the plain
        // `items: {format: date}` is and as the same schema is as a property or a map value. Left
        // to the mapping below the list stayed one of wire strings while every other spelling
        // held DateTimeImmutable objects.
        if ($itemsType === null && $this->details->unionBranchTemporalFormats(branch: $items, depth: 0) !== []) {
            $temporalItemsType = $this->composedTemporalItemsType(
                items: $items,
                itemNullable: $itemNullable,
                ownerClassName: $ownerClassName,
                propertyName: $propertyName,
                nullable: $nullable,
            );
            if ($temporalItemsType !== null) {
                return $temporalItemsType;
            }
        }

        // A list of lists. Left to the scalar mapping below it landed on `default => 'mixed'`, so
        // `array<array<int>>` was declared `array<mixed>` — and `mixed` is the one item type
        // `DtoNormalizer::validate()` skips, which is why a matrix with a scalar where a row
        // belonged passed in silence.
        if ($itemsType === 'array') {
            return [
                'array<' . $itemPrefix . $this->details->resolveNestedContainerDocType(
                    schema: $items,
                    currentSourceFile: $this->shapes->getSchemaSourceFile($ownerClassName),
                ) . '>',
                $nullable,
            ];
        }

        if ($itemsType === 'object') {
            return $this->resolveObjectItemsType(
                items: $items,
                itemPrefix: $itemPrefix,
                ownerClassName: $ownerClassName,
                propertyName: $propertyName,
                nullable: $nullable,
            );
        }

        if ($itemsType === 'string') {
            $itemsFormatType = $this->details->mapStringFormatType($items['format'] ?? null);
            if ($itemsFormatType !== null) {
                return ['array<' . $itemPrefix . $itemsFormatType . '>', $nullable];
            }
        }

        if (is_string($itemsType)) {
            return ['array<' . $this->details->composePhpTypeHint(self::phpScalarType($itemsType), $itemNullable) . '>', $nullable];
        }

        return ['array', $nullable];
    }

    /**
     * An item that names a nullable array alias admits null like the alias does.
     * So does an inline `allOf` item each of whose members admits null (5.3.4).
     *
     * @param array<string, mixed> $items
     */
    private function itemsAdmitNull(array $items): bool
    {
        return $this->schemaClassifier->declaresNull($items) || $this->registry->arrayAliasAllowsNull(
            ref: is_string($items['$ref'] ?? null) ? $items['$ref'] : null,
        ) || (
            is_array($items['allOf'] ?? null)
            && !array_key_exists('$ref', $items)
            && $this->schemaClassifier->componentAdmitsNull($items)
        );
    }

    /**
     * The type of a list whose `items` is a `$ref`.
     *
     * @return array{0: string, 1: bool}
     */
    private function resolveRefItemsType(
        string $ref,
        string $itemPrefix,
        bool $itemNullable,
        string $ownerClassName,
        string $propertyName,
        bool $nullable,
    ): array {
        $binaryItemType = $this->details->resolveBinaryRefType($ref, $this->shapes->getSchemaSourceFile($ownerClassName));
        if ($binaryItemType !== null) {
            return ['array<' . $itemPrefix . $binaryItemType . '>', $nullable];
        }

        $temporalItemType = $this->details->resolveTemporalRefType($ref, $this->shapes->getSchemaSourceFile($ownerClassName));
        if ($temporalItemType !== null) {
            return ['array<' . $itemPrefix . $temporalItemType . '>', $nullable];
        }

        // A component whose top level is a CONTAINER is a type alias, not an object — the
        // same thing the property level says two hundred lines up, and it has to be said
        // here too. Naming the class instead produced code that could not run: a `$ref` to
        // a `type: array` component wrote `array<StrList>` and no `StrList.php`, so a VALID
        // payload died with `unknown type "…\StrList"`; a `$ref` to a map component wrote
        // `array<IntMap>` and an EMPTY class, so `{"f":[{"a":7}]}` came back as `{"f":[{}]}`
        // — the keys silently gone.
        $aliasItemType = $this->resolveArrayAliasRefType(
            ref: $ref,
            ownerClassName: $ownerClassName,
            propertyName: $propertyName . 'Item',
            inAContainer: true,
        );
        if ($aliasItemType !== null) {
            return ['array<' . $itemPrefix . $aliasItemType . '>', $nullable];
        }

        $memberUnion = $this->unions->memberUnionOfRef($ref);
        if ($memberUnion !== null) {
            return ['array<' . $this->details->composePhpTypeHint($memberUnion, $itemNullable) . '>', $nullable];
        }

        return [
            'array<' . $itemPrefix . $this->registry->schemaRefToClassName(
                ref: $ref,
                currentSourceFile: $this->shapes->getSchemaSourceFile($ownerClassName),
            ) . '>',
            $nullable,
        ];
    }

    /**
     * The type of a list whose `items` carries an `enum`: a backed enum of its own, or `bool` for a
     * boolean one. Null for any other, which is typed by what follows.
     *
     * @param array<string, mixed> $items
     * @return array{0: string, 1: bool}|null
     */
    private function resolveEnumItemsType(
        array $items,
        string $itemPrefix,
        string $ownerClassName,
        string $propertyName,
        bool $nullable,
    ): ?array {
        if ($this->enums->canGenerateBackedEnumFromSchema($items)) {
            $enumName = $ownerClassName . SchemaNames::normalizeClassName($propertyName) . 'Item';
            $enumType = $this->enums->resolveEnumBackingType($items);
            /** @var array<int, string|int> $values */
            $values = $this->enums->enumClassSpelling($items)['enum'];
            $enumName = $this->enums->registerSynthesizedEnum(
                enumName: $enumName,
                type: $enumType,
                values: $values,
                sourceFile: $this->shapes->getSchemaSourceFile($ownerClassName),
                varnames: EnumRegistry::extractEnumVarnames($items, $values),
                descriptions: EnumRegistry::extractEnumDescriptions($items, $values),
            );
            $this->shapes->recordSynthesizedOrigin($enumName, $ownerClassName, $propertyName, arrayItem: true);
            return ['array<' . $itemPrefix . $enumName . '>', $nullable];
        }

        $itemEnumType = $items['type'] ?? null;
        if ($itemEnumType === 'boolean') {
            return ['array<' . $itemPrefix . 'bool>', $nullable];
        }

        return null;
    }

    /**
     * The type of a list whose item is a date behind a composition, or null when the item resolves
     * to something else or Symfony would refuse its null.
     *
     * @param array<string, mixed> $items
     * @return array{0: string, 1: bool}|null
     */
    private function composedTemporalItemsType(
        array $items,
        bool $itemNullable,
        string $ownerClassName,
        string $propertyName,
        bool $nullable,
    ): ?array {
        [$composedItemType, $composedItemNullable] = $this->resolvePropertyType(
            propertySchema: $items,
            ownerClassName: $ownerClassName,
            propertyName: $propertyName . 'Item',
        );
        // Not in Symfony mode when the item admits null: its `ArrayDenormalizer` hands a null
        // element to `DateTimeNormalizer`, which refuses it — the boundary the plain
        // `items: {type: [string, null], format: date}` hits (README.support-matrix). Held as
        // the strings it arrives as, the null the document allows stays accepted.
        $symfonyRefusesNullItem = $this->config->mode === GenerateDtoCommand::ATTRIBUTE_MODE_SYMFONY
            && ($itemNullable || $composedItemNullable);
        if ($composedItemType === 'DateTimeImmutable' && !$symfonyRefusesNullItem) {
            return ['array<' . $this->details->composePhpTypeHint('DateTimeImmutable', $itemNullable || $composedItemNullable) . '>', $nullable];
        }

        return null;
    }

    /**
     * The type of a list of `type: object` items: a list of maps, or of a class of its own.
     *
     * @param array<string, mixed> $items
     * @return array{0: string, 1: bool}
     */
    private function resolveObjectItemsType(
        array $items,
        string $itemPrefix,
        string $ownerClassName,
        string $propertyName,
        bool $nullable,
    ): array {
        // Free-form / pattern-keyed item objects have no fixed properties: synthesizing a
        // DTO for them would yield a class with an empty constructor and the payload data
        // would be dropped at deserialization. Keep them as maps instead.
        // So is an item union none of whose branches is an object of its own — `{type: object, anyOf: [{oneOf:
        // [{else: true}, {type: number}]}]}`: the interface it became had no member to build (5.3.4).
        if (
            $this->shapes->isPatternPropertiesOnlyObjectSchema($items)
            || $this->shapes->isMapLikeObjectSchema($items)
            || ($this->shapes->rendersAsUnion($items) && !array_key_exists('discriminator', $items) && !array_key_exists('properties', $items) && !$this->aBranchIsAnObjectOfItsOwn([...(is_array($items['oneOf'] ?? null) ? $items['oneOf'] : []), ...(is_array($items['anyOf'] ?? null) ? $items['anyOf'] : [])]))
            // …or one of whose branches takes an object and names no class (`{properties: {}}`, `{if: …, then:
            // …}`): an item only that branch takes has no class to be built as — laravel threw "a union with
            // no discriminator" for `{}` (5.3.4).
            || ($this->shapes->rendersAsUnion($items) && !array_key_exists('discriminator', $items) && !array_key_exists('properties', $items) && $this->aBranchIsAClasslessObject([...(is_array($items['oneOf'] ?? null) ? $items['oneOf'] : []), ...(is_array($items['anyOf'] ?? null) ? $items['anyOf'] : [])]))
        ) {
            return [
                'array<' . $itemPrefix . $this->details->resolveNestedContainerDocType(
                    schema: $items,
                    currentSourceFile: $this->shapes->getSchemaSourceFile($ownerClassName),
                ) . '>',
                $nullable,
            ];
        }

        $nestedClassName = $ownerClassName . SchemaNames::normalizeClassName($propertyName) . 'Item';
        $nestedClassName = $this->registry->registerSynthesizedSchema(
            className: $nestedClassName,
            schemaDefinition: $items,
            sourceFile: $this->shapes->getSchemaSourceFile($ownerClassName),
        );
        $this->shapes->recordSynthesizedOrigin($nestedClassName, $ownerClassName, $propertyName, arrayItem: true);
        $this->run->placeBelow($nestedClassName, $ownerClassName);

        return ['array<' . $itemPrefix . $nestedClassName . '>', $nullable];
    }

    /**
     * The PHP type of a scalar schema `type`; `mixed` for any other.
     */
    private static function phpScalarType(string $schemaType): string
    {
        return match ($schemaType) {
            'integer' => 'int',
            'number' => 'float',
            'string' => 'string',
            'boolean' => 'bool',
            default => 'mixed',
        };
    }

    /**
     * The class of a list item that is ONE object behind a composition: an `allOf` that merges into a
     * class, or an `anyOf` / `oneOf` whose only branch besides `null` is such an object. Resolved the
     * way a map value is — through `resolvePropertyType()` under the name `<Owner><Property>Item` —
     * and null for anything else (a union of two objects, a `$ref` that names its own class, a
     * scalar), which keeps the item type it had.
     *
     * @param array<string, mixed> $items
     * @return array{string, bool}|null the class name and whether the composition admits null
     */
    private function composedObjectItemClass(array $items, string $ownerClassName, string $propertyName): ?array
    {
        if (is_array($items['allOf'] ?? null)) {
            $isOneObject = $this->inheritance->unionBranchTypeOfItsOwn($items, $ownerClassName) === 'class';
        } else {
            $keyword = is_array($items['anyOf'] ?? null) ? 'anyOf' : (is_array($items['oneOf'] ?? null) ? 'oneOf' : null);
            if ($keyword === null) {
                return null;
            }
            $branches = array_values(array_filter(
                array: $items[$keyword],
                callback: fn(mixed $branch): bool => !is_array($branch) || !$this->unions->isNullBranch($branch),
            ));
            $isOneObject = count($branches) === 1 && is_array($branches[0])
                && $this->inheritance->unionBranchTypeOfItsOwn($branches[0], $ownerClassName) === 'class';
        }
        if (!$isOneObject) {
            return null;
        }

        $itemPropertyName = $propertyName . 'Item';
        [$itemType, $itemNullable] = $this->resolvePropertyType($items, $ownerClassName, $itemPropertyName);
        if ($itemType !== $ownerClassName . SchemaNames::normalizeClassName($itemPropertyName)) {
            // A reference that reaches itself is the class built for it further up, under the name it has there
            // (`sharedObjectClass()`).
            return in_array($itemType, $this->sharedObjectClasses, true) ? [$itemType, $itemNullable] : null;
        }
        $this->shapes->recordSynthesizedOrigin($itemType, $ownerClassName, $propertyName, arrayItem: true);

        return [$itemType, $itemNullable];
    }

    /**
     * If child schema overrides inherited enum with subset values,
     * reuse parent enum type to keep constructor/parent signature compatible.
     *
     * @param array<string, mixed> $propertySchema
     */
    private function resolveParentEnumTypeForOverride(
        string $ownerClassName,
        string $propertyName,
        array $propertySchema,
    ): ?string {
        $childValues = $propertySchema['enum'] ?? null;
        if (!is_array($childValues) || $childValues === []) {
            return null;
        }

        $parentClassName = $this->details->resolveSingleParentClassName($ownerClassName);
        if ($parentClassName === null) {
            return null;
        }

        $parentProperties = $this->details->indexPropertiesByName(
            properties: $this->details->deduplicatePropertiesByLastDefinition($this->getParentProperties($parentClassName)),
        );
        $parentProperty = $parentProperties[$this->shapes->normalizePropertyName($propertyName)] ?? null;
        if (!is_array($parentProperty)) {
            return null;
        }

        $parentType = $parentProperty['type'];
        if (!array_key_exists($parentType, $this->run->enumSchemas())) {
            return null;
        }

        $parentEnum = $this->run->enumSchemas()[$parentType];
        $parentValues = $parentEnum['values'];
        if ($parentValues === []) {
            return null;
        }

        foreach ($childValues as $childValue) {
            if (!in_array($childValue, $parentValues, true)) {
                return null;
            }
        }

        return $parentType;
    }

    /**
     * Whether a union branch, or a branch of a pure union nested in one, is an object a class is made of.
     *
     * @param array<array-key, mixed> $branches
     */
    private function aBranchIsAnObjectOfItsOwn(array $branches): bool
    {
        foreach ($branches as $branch) {
            if (!is_array($branch)) {
                continue;
            }
            // A nested union that admits a value besides an object is a value too: it gets no class.
            if ((is_array($branch['oneOf'] ?? null) || is_array($branch['anyOf'] ?? null)) && $this->registry->isScalarAliasSchema($branch)) {
                continue;
            }
            if (array_key_exists('$ref', $branch) || (is_array($branch['properties'] ?? null) && $branch['properties'] !== [])) {
                return true;
            }
            // An `allOf` makes a class only of a member that is one: `allOf: [{type: object}, {type: string}]` makes none.
            if (is_array($branch['allOf'] ?? null) && $this->aBranchIsAnObjectOfItsOwn($branch['allOf'])) {
                return true;
            }
            if ($this->aBranchIsAnObjectOfItsOwn([...(is_array($branch['oneOf'] ?? null) ? $branch['oneOf'] : []), ...(is_array($branch['anyOf'] ?? null) ? $branch['anyOf'] : [])])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a union branch can be an object no class is made of: `true`, or a branch that admits an object (no
     * `type`, or one listing `object`) and is no object of its own (`aBranchIsAnObjectOfItsOwn()`). A nested union
     * of nothing else is asked of its own branches.
     *
     * @param array<mixed> $branches
     */
    private function aBranchIsAClasslessObject(array $branches): bool
    {
        foreach ($branches as $branch) {
            if ($branch === true) {
                return true;
            }
            if (!is_array($branch)) {
                continue;
            }
            $nestedUnion = [...(is_array($branch['oneOf'] ?? null) ? $branch['oneOf'] : []), ...(is_array($branch['anyOf'] ?? null) ? $branch['anyOf'] : [])];
            if ($nestedUnion !== [] && array_diff(array_keys($branch), ['oneOf', 'anyOf', 'type', 'nullable', 'description', 'title']) === []) {
                if ($this->aBranchIsAClasslessObject($nestedUnion)) {
                    return true;
                }

                continue;
            }
            $type = $branch['type'] ?? null;
            if ($type !== null && !in_array('object', (array)$type, true)) {
                continue;
            }
            if (SchemaBranches::isNullUnionBranch($this->schemaClassifier, $branch)) {
                continue;
            }
            if (!$this->aBranchIsAnObjectOfItsOwn([$branch])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a branch of a union takes every value: `true`, the empty schema, or a union of its own (alone,
     * annotations aside) with such a branch.
     *
     * @param array<array-key, mixed> $branches
     */
    private static function aBranchTakesAnything(array $branches): bool
    {
        foreach ($branches as $branch) {
            // `then` / `else` without an `if` and annotations assert nothing either (5.3.4: `{else: true}`).
            // So does an empty `properties` (`{properties: {}}`).
            if ($branch === true || (is_array($branch) && ($branch['properties'] ?? []) === [] && array_diff(array_keys($branch), ['then', 'else', 'properties', 'description', 'title', '$comment', 'default', 'examples', 'deprecated']) === [])) {
                return true;
            }
            if (!is_array($branch) || array_diff(array_keys($branch), ['anyOf', 'oneOf', 'description', 'title']) !== []) {
                continue;
            }
            foreach (['anyOf', 'oneOf'] as $keyword) {
                if (is_array($branch[$keyword] ?? null) && self::aBranchTakesAnything($branch[$keyword])) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $propertySchema
     * @return array{0: string, 1: bool}
     */
    private function resolveComposedUnionPropertyType(
        array $propertySchema,
        string $keyword,
        string $ownerClassName,
        string $propertyName,
    ): array {
        $variants = $propertySchema[$keyword] ?? null;
        if (!is_array($variants)) {
            return ['mixed', $this->schemaClassifier->honoursNullable($propertySchema)];
        }

        // A branch that takes every value — `true`, `{}`, a union holding one — leaves no PHP type narrower than
        // `mixed`: typed as the other branches, `{oneOf: [true, {const: 2.5}]}` died on `[1, 1]` in the Laravel
        // modes and symfony refused `"2024-13-01"` as no case of an enum (5.3.4). The validator judges the rest.
        if (self::aBranchTakesAnything($variants)) {
            return ['mixed', true];
        }

        $nullable = $this->schemaClassifier->honoursNullable($propertySchema);
        // What the property says beside its union narrows every branch (`type: object` beside them).
        $ownKinds = SchemaKinds::admitted(schema: array_diff_key($propertySchema, ['oneOf' => true, 'anyOf' => true]), convention: false);
        $types = [];
        $membersByBranch = [];
        $branchKinds = [];
        foreach ($variants as $index => $variant) {
            $branchKinds[$index] = is_array($variant)
                ? $this->inheritance->unionBranchTypeOfItsOwn($variant, $ownerClassName) ?? $this->inheritance->nestedUnionTypeOfItsOwn($variant, $ownerClassName, 0)
                : null;
        }
        // Two or more inline branches that each become a type — two objects too — each take a name of
        // their own; sharing the property's name stopped a valid document on a name collision.
        $nameBranchesApart = count(array_filter($branchKinds, static fn(?string $kind): bool => $kind !== null)) > 1;

        foreach ($variants as $index => $variant) {
            if (!is_array($variant)) {
                continue;
            }

            // Two inline branches that each become a type — two enums of different backing types, an
            // enum beside an object — would both take the property's name, and the second was a name
            // collision that stopped generation in every mode. Then each takes the branch's own name,
            // as a nested union member does (`collectUnionTypes()`); one such branch keeps the
            // property's name, as it always had.
            $branchPropertyName = $nameBranchesApart && $branchKinds[$index] !== null
                ? $propertyName . ($keyword === 'oneOf' ? 'OneOf' : 'AnyOf') . ((int)$index + 1)
                : $propertyName;

            // The null schema, or the OpenAPI 3.0 idiom for "X or null" — a bare `{nullable: true}` branch (no
            // type/$ref/composition): it just adds null to the union, instead of resolving to `mixed` and
            // collapsing the whole union to mixed.
            if (SchemaBranches::isNullUnionBranch($this->schemaClassifier, $variant)) {
                $nullable = true;
                continue;
            }

            // A branch no value satisfies (`{type: string, oneOf: [{type: integer}, {type: object}]}`) holds
            // nothing: a class built from the object inside it stood for no value, and was taken for the
            // class of another branch.
            $sharedKinds = SchemaKinds::intersect($ownKinds, SchemaKinds::admitted(schema: $variant, target: $this->registry->kindTargetClosure(), convention: false));
            if ($sharedKinds === []) {
                continue;
            }
            // …and one that shares null alone with it holds null alone: `{type: [string, null]}` beside `type:
            // [array, null]` typed the property `?string`, and the `[]` laravel reads as `{}` died on it (5.3.4).
            if ($sharedKinds === ['null']) {
                $nullable = true;

                continue;
            }

            [$variantType, $variantNullable] = $this->resolvePropertyType($variant, $ownerClassName, $branchPropertyName);
            if ($variantNullable) {
                $nullable = true;
            }

            // A null branch LATER in the list still admits null: `anyOf: [{}, {type: null}]` stopped at
            // the `{}` and read as not nullable, so Symfony's `NotNull` refused the null it allows.
            // Under `oneOf` the null matching twice is the `oneOf`'s to refuse, which it checks itself.
            if ($variantType === 'mixed') {
                return ['mixed', $nullable || SchemaBranches::listsANullBranch($this->schemaClassifier, $variants)];
            }

            if (str_contains($variantType, '<')) {
                $variantType = 'array';
            }

            // A nested union comes back as one `string|array` string: split, so a member it shares with
            // a sibling (`array` beside it) is named once — PHP refuses `string|array|array` at load time.
            foreach (explode('|', $variantType) as $member) {
                $types[] = $member;
                $membersByBranch[$index][] = $member;
            }
        }

        $types = array_values(array_unique($types));
        // Read by runtime alone (`UnionModel::withUnionBranchMembersGrouped()`): the framework modes record nothing, and
        // met again while a class rendered, the same owner and types held another union's branches (5.4.0).
        if ($this->config->mode === GenerateDtoCommand::ATTRIBUTE_MODE_RUNTIME) {
            $this->run->recordUnionMembersByBranch(key: $ownerClassName . '|' . implode('|', $types), membersByBranch: $membersByBranch);
        }
        if ($types === []) {
            return ['mixed', $nullable];
        }

        if (count($types) === 1) {
            return [$types[0], $nullable];
        }

        return [implode('|', $types), $nullable];
    }

    /**
     * @param array<string, mixed> $propertySchema
     */
    private function resolvePatternPropertiesValueType(
        array $propertySchema,
        string $ownerClassName,
        string $propertyName,
    ): string {
        $patternProperties = $propertySchema['patternProperties'] ?? null;
        if (!is_array($patternProperties) || $patternProperties === []) {
            return 'mixed';
        }
        // A key no pattern matches is free, or `additionalProperties`'s: only where the map admits no other key
        // is every value of the pattern's type. Typed as the pattern's class, `{"a": 1}` beside `^x` died in
        // laravel and laravel-data, which built the class out of the 1 (5.3.4).
        if (($propertySchema['additionalProperties'] ?? true) !== false) {
            return 'mixed';
        }

        $valueTypes = [];
        foreach ($patternProperties as $schema) {
            if (!is_array($schema)) {
                continue;
            }
            [$resolvedType, $resolvedNullable] = $this->resolvePropertyType(
                propertySchema: $schema,
                ownerClassName: $ownerClassName,
                propertyName: $propertyName . 'PatternValue',
            );
            // A union is a claim no single value type can carry, as for `additionalProperties`: laravel-data built
            // `ProbeFPatternValue` out of the `[1]` its `|array` member takes (5.3.4).
            if (str_contains($resolvedType, '|') || str_contains($resolvedType, '<')) {
                return 'mixed';
            }
            // A value the pattern admits null for is one: `{"x1": null}` reached a closure taking an array (5.3.4).
            $valueTypes[$this->details->composePhpTypeHint($resolvedType, $resolvedNullable || $this->schemaClassifier->declaresNull($schema))] = true;
        }

        $resolved = array_keys($valueTypes);
        if ($resolved === []) {
            return 'mixed';
        }

        return count($resolved) === 1 ? $resolved[0] : 'mixed';
    }

    /**
     * @param array<string, mixed> $propertySchema
     */
    private function resolveAdditionalPropertiesValueType(
        array $propertySchema,
        string $ownerClassName,
        string $propertyName,
    ): string {
        $additionalProperties = $propertySchema['additionalProperties'] ?? true;

        // A key a `patternProperties` pattern matches is judged by that pattern's schema, not by
        // `additionalProperties`: typed as the class the latter makes, `{"x1": "zz"}` was built as one (5.3.4).
        if ($additionalProperties === true || (is_array($propertySchema['patternProperties'] ?? null) && $propertySchema['patternProperties'] !== [])) {
            return 'mixed';
        }

        if (!is_array($additionalProperties)) {
            return 'mixed';
        }

        // `nullable` on the VALUE, spelled the way `items` spells it one branch over. Without this the
        // map declared `array<string, string>` for a schema that permits nulls, and the declaration is
        // what `DtoNormalizer::validate()` reads: the null the document allows was reported as one the
        // type forbids. The list spelling of the same schema had always been honest here.
        $valueNullable = $this->schemaClassifier->declaresNull($additionalProperties);
        // A `$ref` to a component that admits null (`Mauve: {type: object, nullable: true}`) admits it as
        // a value too: declared non-null, `{"ka": null}` was refused for a map of them.
        $valueRef = $additionalProperties['$ref'] ?? null;
        if (!$valueNullable && is_string($valueRef) && str_starts_with($valueRef, '#/components/schemas/')) {
            $valueComponent = $this->run->dtoSchemas()[SchemaNames::schemaClassName(SchemaNames::componentNameInPointer($valueRef))] ?? null;
            $valueNullable = is_array($valueComponent) && $this->schemaClassifier->componentAdmitsNull($valueComponent);
        }

        // An `allOf` every member of which admits null admits it as a value: `allOf: [{type: [object, null]},
        // {properties: {}}]` was declared as the class alone, and `{"z": null}` crashed the builder (5.3.4).
        if (!$valueNullable && is_array($additionalProperties['allOf'] ?? null)) {
            $valueNullable = $this->schemaClassifier->componentAdmitsNull($additionalProperties);
        }

        // A map whose values are themselves containers. Resolved WITHOUT the general resolver, which
        // would both synthesize a class nothing at that depth hydrates and name types the generated
        // code does not deliver — see `resolveNestedContainerDocType()`. It used to collapse to a bare
        // `mixed`, the one item type `DtoNormalizer::validate()` skips entirely.
        // A `$ref` to a CONTAINER component names an alias, not a class — the same reading the
        // property level and the `items` branch take. Without it the value collapsed to `mixed`,
        // which was true but said less than was known.
        if (is_string($additionalProperties['$ref'] ?? null)) {
            $aliasValueType = $this->resolveArrayAliasRefType(
                ref: $additionalProperties['$ref'],
                ownerClassName: $ownerClassName,
                propertyName: $propertyName . 'Value',
                inAContainer: true,
            );
            if ($aliasValueType !== null) {
                // A nullable array alias admits null as a value, as it does as a property or an item.
                $valueNullable = $valueNullable || $this->registry->arrayAliasAllowsNull($additionalProperties['$ref']);

                return $this->details->composeMapValueTypeHint($this->details->itemsLessListAsList($aliasValueType), $valueNullable);
            }
            $memberUnion = $this->unions->memberUnionOfRef($additionalProperties['$ref']);
            if ($memberUnion !== null) {
                return $this->details->composeMapValueTypeHint($memberUnion, $valueNullable);
            }
        }

        // A value with fixed `properties` is a DTO and stays one: that IS hydrated at this depth, and
        // the map-like predicate says no to it for exactly that reason.
        if (
            $this->shapes->soleTypeBesidesNull($additionalProperties['type'] ?? null) === 'array'
            || $this->shapes->isPatternPropertiesOnlyObjectSchema($additionalProperties)
            || $this->shapes->isMapLikeObjectSchema($additionalProperties)
        ) {
            return $this->details->composeMapValueTypeHint(
                type: $this->details->resolveNestedContainerDocType(
                    schema: $additionalProperties,
                    currentSourceFile: $this->shapes->getSchemaSourceFile($ownerClassName),
                ),
                nullable: $valueNullable,
            );
        }

        [$valueType, $resolvedNullable] = $this->resolvePropertyType($additionalProperties, $ownerClassName, $propertyName . 'Value');

        // A union is a claim no single item type can carry.
        if (str_contains($valueType, '<') || str_contains($valueType, '|')) {
            return 'mixed';
        }
        // Only where the value IS a list: a union of free-form objects (`anyOf: [{type: object}]`)
        // resolves to the same bare `array`, and turned into the list form it refused every object.
        // It is declared `mixed`, as a union of an object and a scalar already is: the decoded JSON
        // object stays itself and the union constraint judges it. As `array<string, mixed>` the
        // empty `{}` arrived as an empty list, which the `type: object` branch then refused.
        $valueType = $this->details->admitsAList($additionalProperties)
            ? $this->details->itemsLessListAsList($valueType)
            : ($valueType === 'array' ? 'mixed' : $valueType);

        // And null where the resolver found it, as the property itself is: `anyOf: [{enum: [violet]},
        // {type: null}]` is the enum class or null, and declared without the `?` the null value the
        // document allows was refused in four modes.
        return $this->details->composeMapValueTypeHint($valueType, $valueNullable || $resolvedNullable);
    }

    /**
     * If $ref points at a component schema whose top-level type is `array`, returns the aliased
     * array type (e.g. `array<Item>`) so a property referencing it is typed as a list rather
     * than an empty generated class. Returns null for object schemas. A reference into another
     * document is redirected only when it names an array alias there; its other kinds keep the
     * class-name typing.
     *
     * `$inAContainer` is set where the alias is a list ITEM or map VALUE — see
     * `symfonyAliasInAContainerType()`.
     */
    private function resolveArrayAliasRefType(string $ref, string $ownerClassName, string $propertyName, bool $inAContainer = false): ?string
    {
        $prefix = '#/components/schemas/';
        $isLocal = str_starts_with($ref, $prefix);
        // An array alias of another document is the list too; it is read by the pointer it is
        // registered under. Its other kinds keep their class.
        $ref = $this->registry->registeredComponentPointer(ref: $ref, sourceFile: $this->shapes->getSchemaSourceFile($ownerClassName)) ?? '';
        if ($ref === '' || (!$isLocal && $this->registry->arrayAliasDefinition($ref) === null)) {
            return null;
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

        // A free-form object component is an alias too — for a map. Without this a `$ref` to
        // `{type: object}` points at a generated class with no properties, which drops the payload.
        if ($this->shapes->isFreeFormObjectSchema($definition)) {
            return 'array<string, mixed>';
        }

        $definition = $this->registry->arrayAliasDefinition($ref);
        if ($definition === null) {
            return null;
        }

        // Resolve relative to the alias schema itself so its `items` $ref resolves correctly. An item
        // naming a scalar alias is that alias, as on a property: `items: {$ref: Flag}` over
        // `Flag: {type: boolean}` typed the list `array<Flag>`, a class that is never written.
        $definition = $this->unions->inlineScalarAliasBranches(propertySchema: $definition, ownerClassName: $className);
        // Items of `anyOf: [{$ref: Shape}, {type: null}]` are the nullable reference, read as such the
        // way a property's own items are (`withNormalizedReferences()`); left a union, the alias was
        // typed a bare list and its discriminated items were never built or checked.
        $definition = $this->shapes->canonicalNullableRefContainers($definition);
        // An alias that holds itself (`Tree: {type: array, items: {$ref: Tree}}`) has no finite PHP type: the
        // list it recurs into is a list, and its wire schema judges every level (`WireSchema::classTarget()`).
        if (array_key_exists($ref, $this->arrayAliasesInProgress)) {
            return 'array';
        }
        $this->arrayAliasesInProgress[$ref] = true;
        try {
            [$type] = $this->resolvePropertyType($definition, $className, $propertyName);
        } finally {
            $this->arrayAliasesInProgress = array_diff_key($this->arrayAliasesInProgress, [$ref => true]);
        }

        return $inAContainer
            ? $this->details->symfonyAliasInAContainerType(type: $type, definition: $definition, sourceFile: $this->shapes->getSchemaSourceFile($className))
            : $type;
    }

    /**
     * @return array<int, SchemaProperty>
     */
    public function getParentProperties(string $parentClassName): array
    {
        // Resolve recursively: a parent may itself be an allOf composition (deep inheritance
        // chain, e.g. a discriminator variant that is also a discriminator base). A flat read
        // of `properties` would return nothing for such a parent, so the child would drop the
        // grandparent's constructor arguments and omit parent::__construct().
        return $this->getSchemaProperties($parentClassName);
    }

    /**
     * Recursively get all properties from a schema, including inherited ones.
     *
     * @param array<string, true> $visiting allOf ancestry on the current recursion path, used to
     *                                       detect (and reject) circular allOf inheritance
     * @return array<int, SchemaProperty>
     */
    public function getSchemaProperties(string $className, array $visiting = []): array
    {
        // Read once per class (5.3.14): a class is read again for every `allOf` that reaches it, so
        // `S0: allOf [S1, S1]`, `S1: allOf [S2, S2]`, … read the last class 2^N times — 30 such lines held
        // the generator for hours. The reading depends on the class, the source file its constraints are
        // read against and the readings in progress around it; a cycle is still reported, never kept.
        // While classes are analysed the registry still grows, so a reading is kept for the analysis of
        // one class only (`analyzeSchema()` forgets them); once it is complete, for the run.
        $allOfInProgress = array_keys($this->allOfPropertiesInProgress);
        $aliasesInProgress = array_keys($this->arrayAliasesInProgress);
        sort($allOfInProgress);
        sort($aliasesInProgress);
        $key = implode("\0", [$this->run->registryComplete() ? 'complete' : 'analysis', $className, $this->run->extraction->constraintSourceFile ?? '', implode(',', $allOfInProgress), implode(',', $aliasesInProgress)]);
        if (array_key_exists($className, $visiting)) {
            return $this->schemaPropertiesUnread(className: $className, visiting: $visiting);
        }
        if (!array_key_exists($key, $this->schemaPropertiesRead)) {
            $this->schemaPropertiesRead[$key] = $this->schemaPropertiesUnread(className: $className, visiting: $visiting);
        }

        return $this->schemaPropertiesRead[$key];
    }

    /**
     * @param array<string, true> $visiting
     * @return array<int, SchemaProperty>
     */
    private function schemaPropertiesUnread(string $className, array $visiting): array
    {
        $schemaDefinition = $this->run->dtoSchemas()[$className] ?? null;
        if ($schemaDefinition === null) {
            return [];
        }

        // A discriminated union that extends its members' common parent holds that parent's properties.
        $unionParent = $this->inheritance->unionBaseParent($className);
        if ($unionParent !== null) {
            return $this->details->dedupeCaseInsensitivePropertyNames(properties: $this->details->mergeRestatedProperties(
                properties: [
                    ...$this->getSchemaProperties($unionParent, $visiting),
                    ...$this->extractProperties($schemaDefinition, $className),
                ],
                className: $className,
            ));
        }

        // If schema has allOf with inheritance, collect parent properties first
        if (array_key_exists('allOf', $schemaDefinition) && is_array($schemaDefinition['allOf'])) {
            if (array_key_exists($className, $visiting)) {
                throw new RuntimeException(sprintf(
                    'Circular allOf inheritance detected involving %s (cycle: %s). '
                    . 'A schema cannot transitively compose itself via allOf.',
                    $className,
                    implode(' -> ', [...array_keys($visiting), $className]),
                ));
            }
            $visiting[$className] = true;

            $allProperties = [];

            foreach ($schemaDefinition['allOf'] as $allOfItem) {
                if (!is_array($allOfItem)) {
                    continue;
                }

                if (array_key_exists('$ref', $allOfItem) && is_string($allOfItem['$ref'])) {
                    $parentClass = $this->registry->schemaRefToClassName(
                        ref: $allOfItem['$ref'],
                        currentSourceFile: $this->shapes->getSchemaSourceFile($className),
                    );
                    // Recursively get parent properties
                    foreach ($this->getSchemaProperties($parentClass, $visiting) as $prop) {
                        $allProperties[] = $prop;
                    }
                    continue;
                }

                foreach (
                    $this->extractProperties(
                        schemaDefinition: $allOfItem,
                        ownerClassName: $className,
                        siblingProperties: $this->allOfBranchProperties($schemaDefinition, $className),
                    ) as $property
                ) {
                    $allProperties[] = $property;
                }
            }

            // `properties` written BESIDE the `allOf` belong to the same object as the branches': the
            // keyword sits in the same schema. Read only through the branches, they were dropped from
            // the class — `{properties: {alpha}, allOf: [{properties: {beta}}]}` hydrated `beta` alone,
            // `alpha` went unchecked, and a closed object refused the very key its document declared.
            if (is_array($schemaDefinition['properties'] ?? null) && $schemaDefinition['properties'] !== []) {
                foreach (
                    $this->extractProperties(
                        schemaDefinition: $schemaDefinition,
                        ownerClassName: $className,
                        siblingProperties: $this->allOfBranchProperties($schemaDefinition, $className),
                    ) as $property
                ) {
                    $allProperties[] = $property;
                }
            }

            $allProperties = [
                ...$allProperties,
                ...$this->unionBranchOnlyProperties(schemaDefinition: $schemaDefinition, className: $className, declared: $allProperties),
            ];

            return $this->details->dedupeCaseInsensitivePropertyNames(properties: $this->details->mergeRestatedProperties(
                properties: $this->details->withSiblingRequired($allProperties, $schemaDefinition),
                className: $className,
            ));
        }

        return $this->classLevelUnionObjectProperties(schemaDefinition: $schemaDefinition, className: $className);
    }

    /**
     * The properties of a class that is no `allOf`: its own, and — when its `anyOf` / `oneOf` arms are
     * class-level checks (`hasClassLevelUnionArmsOnly()`) — the keys only those arms name, untyped, as
     * `unionBranchOnlyProperties()` adds them beside an `allOf`. Left out, `{properties: {size},
     * anyOf: [{required: [size]}, {required: [tag]}]}` dropped `tag` on hydration and refused
     * `{"tag": 1}` that its second arm accepts. A closed object (`additionalProperties: false`) admits
     * no key it does not declare, so nothing is added there.
     *
     * @param array<string, mixed> $schemaDefinition
     * @return array<int, SchemaProperty>
     */
    private function classLevelUnionObjectProperties(array $schemaDefinition, string $className): array
    {
        $declared = $this->extractProperties($schemaDefinition, $className);
        if (!$this->shapes->hasClassLevelUnionArmsOnly($schemaDefinition) || ($schemaDefinition['additionalProperties'] ?? null) === false) {
            return $declared;
        }

        return [
            ...$declared,
            ...$this->unionBranchOnlyProperties(schemaDefinition: $schemaDefinition, className: $className, declared: $declared),
        ];
    }

    /**
     * The keys only an `anyOf` / `oneOf` beside the `allOf` names — in a branch's `properties` or its
     * `required` — as optional properties of any value. The union judges the object as a whole
     * (`classLevelUnionsBesideAllOf()`), and a key the class does not declare is dropped on hydration
     * before it runs: `anyOf: [{properties: {a: {minLength: 3}}}, {required: [z]}]` refused
     * `{"a": "x", "z": 2}`, its `z` gone. Typed by nothing here: which branch holds is the union's to say.
     *
     * @param array<string, mixed> $schemaDefinition
     * @param array<int, SchemaProperty> $declared
     * @return array<int, SchemaProperty>
     */
    private function unionBranchOnlyProperties(array $schemaDefinition, string $className, array $declared): array
    {
        $declaredNames = array_map(static fn(array $property): string => $property['openApiName'], $declared);
        $names = [];
        foreach (['anyOf', 'oneOf'] as $keyword) {
            foreach (is_array($schemaDefinition[$keyword] ?? null) ? $schemaDefinition[$keyword] : [] as $branch) {
                if (!is_array($branch)) {
                    continue;
                }
                foreach ($this->details->unionBranchKeyNames(branch: $branch, className: $className) as $name) {
                    // A name that reads as an integer ("7") is an int key of `properties`: read as the string it is.
                    if ((is_string($name) || is_int($name)) && !in_array((string)$name, $declaredNames, true)) {
                        $names[(string)$name] = [];
                    }
                }
            }
        }
        if ($names === []) {
            return [];
        }

        return $this->extractProperties(schemaDefinition: ['type' => 'object', 'properties' => $names], ownerClassName: $className);
    }

    /**
     * The properties a child inherits but narrows: restated in a branch, or named by one of its
     * `required` lists. The parent keeps the storage and the accessors; the child's entry is the
     * merged view of the property, which is what its constructor and its own rules have to follow —
     * without it the inherited property stayed as optional and as loosely checked as the parent left it.
     *
     * @param array<int, SchemaProperty> $properties the child's own, already merged
     * @param array<string, mixed> $schemaDefinition
     * @return array<int, SchemaProperty>
     */
    private function withInheritedRestatements(array $properties, string $parentClassName, array $schemaDefinition, string $className): array
    {
        $inherited = $this->details->indexPropertiesByName(
            properties: $this->details->deduplicatePropertiesByLastDefinition($this->getSchemaProperties($parentClassName)),
        );

        $result = [];
        $restated = [];
        foreach ($properties as $property) {
            $parentProperty = $inherited[$property['name']] ?? null;
            // Types no value satisfies at once are left as the child wrote them: the mode that cannot
            // emit such an override says so in its own words ("Property override conflict").
            if ($parentProperty !== null) {
                $restated[$property['name']] = true;
                $narrower = $this->details->narrowerRestatedType($parentProperty['type'], $property['type']);
                // Runtime judges the body by the wire schema, which checks both declarations: where the
                // child's type is another — none satisfies both, or it narrows the parent's, which PHP's
                // invariant property types refuse in a subclass — the parent's slot holds every body that
                // passes, and the child declares nothing of its own.
                if ($this->config->mode === GenerateDtoCommand::ATTRIBUTE_MODE_RUNTIME && $narrower !== $parentProperty['type']) {
                    continue;
                }
                if ($narrower !== null) {
                    $property = $this->details->mergePropertyRestatement($parentProperty, $property, $className);
                }
            }
            $result[] = $property;
        }

        $required = $this->details->allOfRequiredNames($schemaDefinition);
        foreach ($inherited as $name => $parentProperty) {
            if (
                array_key_exists($name, $restated)
                || $parentProperty['required']
                || !in_array($parentProperty['openApiName'], $required, true)
            ) {
                continue;
            }
            $parentProperty['required'] = true;
            $parentProperty['nullable'] = $parentProperty['schemaNullable'] ?? $parentProperty['nullable'];
            $result[] = $parentProperty;
        }

        return $result;
    }

    /**
     * Every property the `allOf` branches of a class declare — inline, or on a referenced component
     * with whatever it composes and renames itself — as PHP name => wire name. Each branch is read on
     * its own, so a rename in one (`this` to `this2`) could not see a real `this2` in another, and
     * the two were merged into one property.
     *
     * @param array<mixed> $schemaDefinition
     * @return array<string, string>
     */
    private function allOfBranchProperties(array $schemaDefinition, string $className): array
    {
        $properties = [];
        // The `properties` beside the `allOf` are one more branch for this purpose: the class declares them too.
        $branches = [
            ...(is_array($schemaDefinition['allOf'] ?? null) ? $schemaDefinition['allOf'] : []),
            ['properties' => $schemaDefinition['properties'] ?? []],
        ];
        foreach ($branches as $branch) {
            if (!is_array($branch)) {
                continue;
            }
            if (is_string($branch['$ref'] ?? null)) {
                $refClassName = $this->registry->schemaRefToClassName(
                    ref: $branch['$ref'],
                    currentSourceFile: $this->shapes->getSchemaSourceFile($className),
                );
                // A cycle through `allOf` is reported where the class is built; here its raw names do.
                if (array_key_exists($refClassName, $this->allOfPropertiesInProgress)) {
                    $branch = $this->run->dtoSchemas()[$refClassName] ?? [];
                } else {
                    $this->allOfPropertiesInProgress[$refClassName] = true;
                    try {
                        foreach ($this->getSchemaProperties($refClassName) as $property) {
                            $properties[$property['name']] = $property['openApiName'];
                        }
                    } finally {
                        $this->allOfPropertiesInProgress = array_diff_key($this->allOfPropertiesInProgress, [$refClassName => true]);
                    }
                    continue;
                }
            }
            foreach (array_keys(is_array($branch['properties'] ?? null) ? $branch['properties'] : []) as $propertyName) {
                $properties[$this->shapes->normalizePropertyName((string)$propertyName)] ??= (string)$propertyName;
            }
        }

        return $properties;
    }
}
