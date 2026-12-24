<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Command\Mode;

use Closure;
use OpenapiPhpDtoGenerator\Command\Emit\DtoParts;
use OpenapiPhpDtoGenerator\Command\Emit\InlineBranchFolds;
use OpenapiPhpDtoGenerator\Command\Emit\InterpreterConstraintFilter;
use OpenapiPhpDtoGenerator\Command\Emit\PhpEmission;
use OpenapiPhpDtoGenerator\Command\Emit\SchemaInterpreterRenderer;
use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Command\Generation\GenerationConfig;
use OpenapiPhpDtoGenerator\Command\Generation\RenderedClass;
use OpenapiPhpDtoGenerator\Command\Generation\SchemaRegistryView;
use OpenapiPhpDtoGenerator\Command\Schema\ConstraintExtractor;
use OpenapiPhpDtoGenerator\Command\Schema\InheritanceModel;
use OpenapiPhpDtoGenerator\Command\Schema\NestedContainerValidation;
use OpenapiPhpDtoGenerator\Command\Schema\PropertyDetails;
use OpenapiPhpDtoGenerator\Command\Schema\SchemaBranches;
use OpenapiPhpDtoGenerator\Command\Schema\SchemaNames;
use OpenapiPhpDtoGenerator\Command\Schema\SchemaPlacement;
use OpenapiPhpDtoGenerator\Command\Schema\SchemaRegistryReads;
use OpenapiPhpDtoGenerator\Command\Schema\SchemaShapes;
use OpenapiPhpDtoGenerator\Command\Schema\TypeResolver;
use OpenapiPhpDtoGenerator\Command\Schema\UnionModel;
use OpenapiPhpDtoGenerator\Command\Schema\WireSchema;
use OpenapiPhpDtoGenerator\Schema\SchemaClassifier;

/**
 * Symfony attribute-mode rendering: plain DTOs decorated with Symfony Validator / Serializer
 * attributes — `#[Assert\*]`, `#[Groups]`, `#[SerializedName]`, `#[Ignore]` — and the class shape
 * that carries them.
 *
 * The keywords no attribute can express are checked by the walker in
 * {@see SchemaInterpreterRenderer}, which this mode enters through an `#[Assert\Callback]`. That
 * walker is shared with laravel, laravel-data and yii3, and lived HERE until it was extracted —
 * which is why its methods used to be named after this mode.
 *
 * Made per run with the run's config, state and services (`DtoGenerator::beginRun()`).
 *
 * @phpstan-import-type SchemaProperty from GenerateDtoCommand
 * @phpstan-import-type SchemaMetadata from GenerateDtoCommand
 * @phpstan-type SymfonyParam array{
 *     declaredType: string,
 *     docType: ?string,
 *     name: string,
 *     required: bool,
 *     serializedName: ?string,
 *     default: string,
 *     attributes: array<int, string>,
 *     docDescription: ?string,
 *     getter: string,
 *     setter: string,
 *     providedFlag: string,
 *     providedGetter: string,
 *     presenceFallback: string,
 *     contextAttribute: ?string,
 *     factoryType: string,
 *     factoryDefault: string,
 *     factoryDocType: ?string,
 *     temporalFormatter: ?string,
 *     wireShape: ?string,
 *     inputType: string,
 *     nullRefusedByCallback: bool,
 *     constructorType: string,
 *     constructorDocType: ?string,
 *     queryReader: ?string,
 *     queryList: bool,
 *     queryBoolText: bool,
 *     enumReader: ?string,
 *     inputDocType: ?string,
 *     assignedValue: string,
 *     constructorValue: string,
 *     temporalDefault: ?string,
 *     writesHeldTag: bool,
 * }
 *
 * @internal
 */
final class SymfonyEmitter implements ModeEmitter
{
    private readonly InlineBranchFolds $branchFolds;

    /**
     * Whether the generated Symfony DTOs carry `read`/`write` serialization groups. Set once per
     * run from the whole schema set — see `documentNeedsSerializationGroups()` for why it is all
     * classes or none.
     */
    private bool $serializationGroupsRequired = false;

    /**
     * Cache for `symfonyClassesUnderADateContext()` — computed once per run, after every schema is
     * registered.
     *
     * @var array<string, true>|null
     */
    private ?array $symfonyClassesUnderADateContext = null;

    /**
     * Cache for `symfonyReceivedUndeclaredNames()`, computed once per run like the one above.
     *
     * @var array<string, list<string>>|null
     */
    private ?array $symfonyReceivedUndeclaredNames = null;

    /**
     * Whether a rendered property holds a list or map of enums, dates or DTOs. The PHP type says only
     * `array`; the item type is in the phpdoc, which the serializer reads through an extractor the
     * application may not have — see `missingPhpdocTypeExtractorWarnings()`.
     */
    private bool $symfonyItemsTypedInPhpdoc = false;

    /**
     * The warnings the class being rendered raised, returned with it (`renderDto()`).
     *
     * @var list<string>
     */
    private array $symfonyClassWarnings = [];

    public function __construct(
        private readonly GenerationConfig $config,
        private readonly SchemaRegistryView $view,
        private readonly SchemaPlacement $placement,
        private readonly PhpEmission $emission,
        private readonly SchemaShapes $shapes,
        private readonly SchemaRegistryReads $registry,
        private readonly InheritanceModel $inheritance,
        private readonly UnionModel $unions,
        private readonly NestedContainerValidation $nested,
        private readonly ConstraintExtractor $constraints,
        private readonly PropertyDetails $details,
        private readonly TypeResolver $types,
        private readonly SchemaClassifier $schemaClassifier,
        private readonly SchemaInterpreterRenderer $interpreter,
        private readonly InterpreterConstraintFilter $constraintFilter,
        private readonly WireSchema $wire,
        private readonly DtoParts $parts,
        private readonly SymfonySchemaDecisions $decisions,
        private readonly SymfonyRawBranches $rawBranches,
    ) {
        $this->branchFolds = new InlineBranchFolds(view: $view);
    }

    /**
     * A branch that names a union component keeps "is that interface" for a member the serializer built,
     * and carries its members written out for the decoded array a `mixed` property holds. Any other
     * branch is left to the model.
     */
    public function unionRefBranchChecks(string $ref, string $qualifiedBranchClass, ?array $definition): ?array
    {
        if (is_array($definition) && $this->shapes->rendersAsUnion($definition)) {
            // A union of classes beside a value, split (`PetOrText: oneOf: [$ref PetOrTextMembers, string]`), is
            // no interface: nothing implements it. Reaching itself it is not written out, and "is that
            // interface" refused its member and its value alike; its fold judges both.
            if ($this->unionMembersOf(PhpEmission::shortClassName($qualifiedBranchClass)) === [] && $this->nested->refReachesItself($ref)) {
                $fold = $this->constraints->recursiveFoldMarker($this->constraints->constraintRefClassName($ref) ?? '');
                if ($fold !== []) {
                    return $fold;
                }
            }

            return $this->decisions->symfonyUnionComponentBranch(ref: $ref, interface: $qualifiedBranchClass);
        }
        // A list, a map or a value alias is no class. Where it holds itself it is written out in place until it
        // recurs, and the reference left there was "is that class" of a class nothing writes: a list of lists
        // of itself refused every list three levels down. Its fold judges it, as a class's does (5.3.12).
        if ($this->nested->refReachesItself($ref) && $this->nested->inlineArrayAliasForConstraints(['$ref' => $ref]) !== ['$ref' => $ref]) {
            $fold = $this->constraints->recursiveFoldMarker($this->constraints->constraintRefClassName($ref) ?? '');

            return $fold === [] ? null : $fold;
        }

        return null;
    }

    /** Every schema is registered by now, which is what makes the document-wide decision reliable. */
    public function beginRendering(): void
    {
        $this->serializationGroupsRequired = $this->documentNeedsSerializationGroups();
        $this->resetSymfonyReachabilityCache();
    }

    public function renderDto(string $namespace, string $className, array $schemaMetadata): RenderedClass
    {
        $this->symfonyClassWarnings = [];
        // Symfony DTOs are flattened: inherited properties are merged into a single standalone
        // constructor (no `extends`/parent::__construct chaining), which maps cleanly onto the
        // Symfony serializer/validator without partially-initialised parent state.
        $rendered = $this->interpreter->recordingTraitUses(fn(): string => $this->renderSymfonyDtoClass(
            namespace: $namespace,
            className: $className,
            properties: $this->parts->flattenedProperties($className, $schemaMetadata['properties']),
            unionTypes: $schemaMetadata['unionTypes'],
            discriminator: $schemaMetadata['discriminator'] ?? null,
            extends: $schemaMetadata['extends'],
            isAbstract: $schemaMetadata['abstract'] ?? false,
        ));
        $warnings = $this->symfonyClassWarnings;
        $this->symfonyClassWarnings = [];

        return new RenderedClass(code: $rendered['code'], traits: $rendered['traits'], warnings: $warnings);
    }

    public function companions(string $namespace, string $className): array
    {
        return [];
    }

    public function renderTrait(string $traitName, string $namespace): string
    {
        return match ($traitName) {
            $this->interpreter->wireFormatTraitName() => $this->renderSymfonyWireFormatTrait($namespace),
            SchemaInterpreterRenderer::WIRE_VALIDATOR_NAME => $this->interpreter->renderWireValidatorFile($namespace),
            default => $this->renderSymfonyValidationTrait(namespace: $namespace, traitName: $traitName),
        };
    }

    public function endRendering(): array
    {
        return [
            ...$this->missingPhpdocTypeExtractorWarnings(),
            ...$this->interpreter->wireRecipeWarnings(
                keywordsByClass: $this->wire->keyKeywordsOfJsonBodies(),
                buildsFirst: '#[MapRequestPayload]',
                recipe: 'README.symfony.md, "Judging the body as the client sent it"',
            ),
        ];
    }

    /**
     * `readOnly`/`writeOnly` can only be enforced in Symfony mode through serialization groups, and
     * groups are all-or-nothing per class: as soon as ANY attribute of a class carries a group, the
     * normalizer drops every attribute that carries none. So a document containing a single
     * `writeOnly` field forces groups onto every generated class — otherwise normalizing with
     * `['groups' => 'read']` empties the classes that have none (a nested DTO comes out as `[]`).
     *
     * Conversely, a document that uses neither keyword gets no group attributes at all: they would
     * be pure noise in the generated code.
     */
    private function documentNeedsSerializationGroups(): bool
    {
        foreach ($this->view->dtoSchemas() as $schemaDefinition) {
            if ($this->schemaDeclaresReadOrWriteOnly($schemaDefinition)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed>|mixed $schema
     */
    private function schemaDeclaresReadOrWriteOnly(mixed $schema): bool
    {
        if (!is_array($schema)) {
            return false;
        }

        if (($schema['readOnly'] ?? null) === true || ($schema['writeOnly'] ?? null) === true) {
            return true;
        }

        foreach ($schema as $value) {
            if ($this->schemaDeclaresReadOrWriteOnly($value)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A list or map whose item is a `oneOf` / `anyOf` of ONE discriminated union component beside scalar
     * members — `items: {oneOf: [$ref Shape, {type: string}]}` — typed with that union, `array<Shape|string>`,
     * where the emitter profile builds such items (`UnionCollectionItems`, symfony/serializer 8.2).
     *
     * Typed a bare `array`, the item stays the decoded JSON, which is all a serializer before 8.2 can
     * give: it does not denormalize the items of a union collection. 8.2 does, and builds `Shape` through
     * its `#[DiscriminatorMap]`, so a getter hands out the member objects; `#[Assert\Valid]` cascades into
     * them and steps over the strings. The callback still judges every item against the schema, built or
     * not, so a verdict is the decoded reading's.
     *
     * Only one container deep: 8.2 leaves a list of lists of a union (`array<array<Shape|string>>`) the
     * decoded arrays, so a nested container keeps its decoded type.
     *
     * @param array<int, SchemaProperty> $properties
     * @return array<int, SchemaProperty>
     */
    private function symfonyWithDiscriminatedUnionItemsTyped(string $className, array $properties): array
    {
        $schemaProperties = $this->view->dtoSchemas()[$className]['properties'] ?? null;
        if (!$this->config->emitterProfile->unionCollectionItems->buildsDiscriminatedUnionItems() || !is_array($schemaProperties)) {
            return $properties;
        }
        foreach ($properties as $index => $property) {
            $schema = $schemaProperties[$property['openApiName']] ?? null;
            // Only a container held decoded — one whose type names no class yet.
            if (!is_array($schema) || preg_match('/^\??array(?:<[^A-Z\\\]*>)?$/', $property['type']) !== 1) {
                continue;
            }
            $typed = $this->symfonyDiscriminatedUnionContainerType($schema, $className);
            if ($typed !== null) {
                $properties[$index]['type'] = (str_starts_with($property['type'], '?') ? '?' : '') . $typed;
            }
        }

        return $properties;
    }

    /**
     * `array<Shape|string>` for a list, `array<string, Shape|string>` for a map, whose item
     * `symfonyDiscriminatedUnionItemType()` types; null for anything else.
     *
     * @param array<mixed> $schema
     */
    private function symfonyDiscriminatedUnionContainerType(array $schema, string $className): ?string
    {
        $type = $schema['type'] ?? null;
        $types = is_array($type) ? array_values(array_diff($type, ['null'])) : [$type];
        if ($types === ['array'] && is_array($schema['items'] ?? null) && !$this->details->hasPrefixItems($schema)) {
            $item = $this->symfonyDiscriminatedUnionItemType($schema['items'], $className);

            return $item === null ? null : 'array<' . $item . '>';
        }
        $keyed = false;
        foreach (['properties', 'patternProperties', 'propertyNames'] as $keysKeyword) {
            $keyed = $keyed || array_key_exists($keysKeyword, $schema);
        }
        if ($types === ['object'] && !$keyed && is_array($schema['additionalProperties'] ?? null)) {
            $item = $this->symfonyDiscriminatedUnionItemType($schema['additionalProperties'], $className);

            return $item === null ? null : 'array<string, ' . $item . '>';
        }

        return null;
    }

    /**
     * `Shape|string` for an item that is exactly a `oneOf` / `anyOf` of a `$ref` to ONE discriminated
     * union component — an interface with a `#[DiscriminatorMap]` the serializer builds through — and
     * one or more `string` / `boolean` members, which the serializer takes as sent. Null otherwise: a
     * second class would be tried in order rather than by the tag, an integer or number member would
     * meet `42.0`, and a member another document writes implements no interface of this one.
     *
     * @param array<mixed> $item
     */
    private function symfonyDiscriminatedUnionItemType(array $item, string $className): ?string
    {
        $keys = array_keys($item);
        if ($keys !== ['oneOf'] && $keys !== ['anyOf']) {
            return null;
        }
        $branches = $item[$keys[0]];
        if (!is_array($branches)) {
            return null;
        }
        $union = null;
        $members = [];
        foreach ($branches as $branch) {
            if (!is_array($branch)) {
                return null;
            }
            $ref = $branch['$ref'] ?? null;
            if (is_string($ref) && array_keys($branch) === ['$ref']) {
                $refClass = $this->registry->schemaRefToClassName(ref: $ref, currentSourceFile: $this->shapes->getSchemaSourceFile($className));
                if (
                    $union !== null
                    || !$this->inheritance->isOneOfDiscriminatorBase($refClass)
                    || ($this->view->discriminatorSchemas()[$refClass]['mapping'] ?? []) === []
                    || $this->constraints->symfonyUnionClassHasMemberWrittenElsewhere($refClass)
                ) {
                    return null;
                }
                $union = $refClass;
                $members[] = $refClass;
                continue;
            }
            $scalar = match ($branch['type'] ?? null) {
                'string' => 'string',
                'boolean' => 'bool',
                default => null,
            };
            if ($scalar === null || array_diff(array_keys($branch), self::SYMFONY_BUILT_UNION_SCALAR_KEYWORDS) !== []) {
                return null;
            }
            $members[] = $scalar;
        }

        return $union === null || count($members) < 2 ? null : implode('|', array_values(array_unique($members)));
    }

    /**
     * Renders a DTO in Symfony mode: a plain data class with promoted public readonly
     * constructor properties decorated with Symfony Validator (#[Assert\*]) and Serializer
     * (#[SerializedName]) attributes. No library runtime, interface, or normalization map.
     *
     * @param array<int, SchemaProperty> $properties
     * @param array<int, string> $unionTypes
     * @param array{propertyName: string, mapping: array<array-key, string>}|null $discriminator
     */
    private function renderSymfonyDtoClass(
        string $namespace,
        string $className,
        array $properties,
        array $unionTypes,
        ?array $discriminator = null,
        ?string $extends = null,
        bool $isAbstract = false,
    ): string {
        // A oneOf/anyOf schema (and a discriminated base) is a type, not a data class: rendering it
        // as a class produces an empty object that cannot hold any branch. Symfony DTOs are
        // flattened and a schema can belong to several unions, so the union becomes an interface
        // the members implement.
        if ($unionTypes !== [] || ($isAbstract && $discriminator !== null)) {
            return $this->renderSymfonyUnionInterface(
                namespace: $namespace,
                className: $className,
                unionTypes: $unionTypes,
                discriminator: $discriminator,
            );
        }
        // The allOf pattern: an object base with a discriminator whose variants extend it. Flattened,
        // a variant cannot extend anything, so the base becomes the interface the variants implement
        // — with the getters of the base's own properties, which every variant inherits.
        if ($this->isSymfonyAllOfDiscriminatorBase($className)) {
            return $this->renderSymfonyUnionInterface(
                namespace: $namespace,
                className: $className,
                unionTypes: [],
                discriminator: $discriminator,
                sharedProperties: $properties,
            );
        }

        $properties = $this->decisions->symfonyWithUnionListsTyped($className, $properties);
        $properties = $this->symfonyWithDiscriminatedUnionItemsTyped($className, $properties);
        $properties = $this->decisions->symfonyWithNullableEnumMembersHeldAsStrings($properties);
        $heldAsArray = $this->decisions->symfonyFreeFormObjectUnionsHeldAsArray($className, $properties);
        $properties = $this->decisions->symfonyWithFreeFormObjectUnionsHeldAsArray($className, $properties);
        $heldDecoded = $this->decisions->symfonyUndiscriminatedUnionsHeldDecoded($className, $properties);
        $properties = $this->decisions->symfonyWithUndiscriminatedUnionsHeldDecoded($properties);

        $useStatements = $this->symfonyDtoImports(namespace: $namespace, className: $className, properties: $properties, unionTypes: $unionTypes);
        ['params' => $params, 'needsGroups' => $needsGroups, 'coveredByAttributes' => $coveredByAttributes] = $this->symfonyDtoParams(
            namespace: $namespace,
            className: $className,
            properties: $properties,
        );
        ['constraints' => $validationConstraints, 'queryBoolTextNames' => $queryBoolTextNames] = $this->symfonyDtoValidationConstraints(
            className: $className,
            properties: $properties,
            params: $params,
            coveredByAttributes: $coveredByAttributes,
            heldDecoded: $heldDecoded,
            heldAsArray: $heldAsArray,
        );

        $receivedUndeclared = $this->symfonyReceivedUndeclaredSetters(className: $className, params: $params);
        $receivedUndeclaredKeysProperty = $receivedUndeclared['property'] ?? null;
        $unreadQueryValuesProperty = $queryBoolTextNames === []
            ? null
            : $this->symfonyUnreadQueryValuesProperty(params: $params, receivedUndeclaredKeysProperty: $receivedUndeclaredKeysProperty);
        $payloadExtras = array_values(array_filter([$receivedUndeclaredKeysProperty, $unreadQueryValuesProperty], static fn(?string $extra): bool => $extra !== null));
        ['consts' => $validationConsts, 'methods' => $validationMethods, 'payloadConstant' => $payloadConstant] = $this->symfonyDtoValidationMembers(
            className: $className,
            properties: $properties,
            params: $params,
            validationConstraints: $validationConstraints,
            payloadExtras: $payloadExtras,
        );

        if ($this->symfonyDtoUsesAssert($validationMethods, $params)) {
            $useStatements[] = 'Symfony\Component\Validator\Constraints as Assert';
        }
        // The serializer's attributes, the callback's context and the formatters' `DateTimeInterface` are
        // written out in full; the rendered file imports each one under its short name only where no
        // class of the document owns that name. A schema named `Context` or `Ignore` was a file that
        // never loaded, and in a sibling the import silently retargeted a property's type.
        ['wireShapes' => $wireShapes, 'writesWireShapes' => $writesWireShapes] = $this->symfonyDtoWireUsage($params);
        $implementedInterfaces = [];
        foreach ($this->symfonyDtoUnionInterfaces($className, $extends) as $unionInterface) {
            $this->emission->appendImportForClass($useStatements, $unionInterface, $namespace, $className);
            $implementedInterfaces[] = $this->emission->formatClassNameForNamespace($unionInterface, $namespace);
        }

        $useStatements = array_values(array_unique($useStatements));
        sort($useStatements);

        return $this->emission->renderPhpTemplate(templateName: 'dto.symfony.php.twig', context: [
            'namespace' => $namespace,
            'imports' => $useStatements,
            'className' => $className,
            'classDeprecated' => $this->view->deprecatedByClass()[$className] ?? false,
            'implementedInterfaces' => $implementedInterfaces,
            'redeclaresUnionMemberList' => $this->parts->redeclaresUnionMemberList($className),
            'unionMembers' => null,
            'interfaceExtends' => [],
            'discriminatorMap' => null,
            'sourceEndpoint' => $this->view->endpointByClass()[$className] ?? null,
            'parameterSummary' => $this->view->parameterSummaryByClass()[$className] ?? null,
            'sourceSpecLink' => $this->placement->resolveSpecLink($className),
            'sourceRelated' => $this->view->relatedByClass()[$className] ?? null,
            'extends' => null,
            'params' => $params,
            'wireShapes' => $wireShapes,
            'writesWireShapes' => $writesWireShapes,
            'payloadConstBlock' => $payloadConstant,
            'factoryLocal' => $this->symfonyFactoryLocalName($params),
            'interpreterTraitUse' => $this->interpreter->generatedTraitUses(
                interpreterConstants: $validationConsts,
                // The loop behind the payload view lives in the wire-format trait, with the formatters and readers.
                // So does `writeOpenApiTag`, which reads nothing of the class.
                usesWireFormat: $writesWireShapes || $payloadConstant !== '' || in_array(true, array_column($params, 'writesHeldTag'), true),
            ),
            'wireValidationBlock' => $this->wire->judgesTheJsonBodyOf($className)
                ? $this->interpreter->wireValidationMembers(wireSchema: $this->wire->of($className), isRequestBody: $this->wire->isJsonRequestBody($className))
                : '',
            'validationConstsBlock' => $validationConsts,
            // Where the constants as written name the class holding a fold (`x-openapi-fold-of`, 5.4.0): a trait
            // older than those markers lacks the method, and Symfony refuses the DTO at once.
            'foldsReadableAttribute' => $validationConsts === '' ? '' : $this->interpreter->foldReadingChoice(
                qualifiedClassName: ltrim(($this->view->schemaNamespaces()[$className] ?? $this->view->baseNamespace()) . '\\' . $className, '\\'),
                reading: "#[\\Symfony\\Component\\Validator\\Constraints\\Callback('" . SchemaInterpreterRenderer::FOLDS_READABLE_METHOD . "')]\n",
                plain: '',
            ),
            'validationMethodsBlock' => $validationMethods,
            'serializationGroups' => $needsGroups,
            'receivedUndeclared' => $receivedUndeclared,
            'unreadQueryValues' => $unreadQueryValuesProperty,
            'queryBoolTextNames' => $queryBoolTextNames,
        ]);
    }

    /**
     * The imports a DTO's property types need: the date and upload classes and the generated classes they name.
     *
     * @param array<int, SchemaProperty> $properties
     * @param array<int, string> $unionTypes
     * @return array<int, string>
     */
    private function symfonyDtoImports(string $namespace, string $className, array $properties, array $unionTypes): array
    {
        $useStatements = [];
        if ($this->emission->needsDateTimeImmutableImport($properties)) {
            $useStatements[] = 'DateTimeImmutable';
        }
        if ($this->emission->needsUploadedFileImport($properties)) {
            $useStatements[] = 'Symfony\Component\HttpFoundation\File\UploadedFile';
        }
        foreach ($this->emission->collectGeneratedClassImports($namespace, $className, $properties, null, $unionTypes, null) as $import) {
            $useStatements[] = $import;
        }

        return $useStatements;
    }

    /**
     * A DTO's constructor parameters, with what the class reads of them as a whole: whether an attribute
     * names a serialization group, and the keywords each property's attributes already check.
     *
     * @param array<int, SchemaProperty> $properties
     * @return array{params: list<SymfonyParam>, needsGroups: bool, coveredByAttributes: array<string, array<int, string>>}
     */
    private function symfonyDtoParams(string $namespace, string $className, array $properties): array
    {
        $params = [];
        $needsGroups = false;
        $coveredByAttributes = [];
        foreach ($properties as $property) {
            $coveredByAttributes[$property['openApiName']] = $this->decisions->symfonyKeywordsCoveredByAttributes($property);
            $param = $this->resolveSymfonyParam(
                property: $property,
                namespace: $namespace,
                underADateContext: array_key_exists($className, $this->symfonyClassesUnderADateContext()),
                writesHeldTag: $property['name'] === $property['openApiName'] && in_array($property['openApiName'], $this->symfonyMappedTags($className), true),
            );
            foreach ($param['attributes'] as $attribute) {
                if (str_contains($attribute, 'Groups(')) {
                    $needsGroups = true;
                }
            }
            $params[] = $param;
        }

        return ['params' => $params, 'needsGroups' => $needsGroups, 'coveredByAttributes' => $coveredByAttributes];
    }

    /**
     * What the class's callback checks, once the attributes, the PHP types and the constructor have taken
     * their part — empty where nothing is left — and the query booleans kept as text, PHP name => OpenAPI name.
     *
     * @param array<int, SchemaProperty> $properties
     * @param array<int, SymfonyParam> $params
     * @param array<string, array<int, string>> $coveredByAttributes keywords by OpenAPI property name
     * @param array<string, true> $heldDecoded
     * @param array<string, true> $heldAsArray
     * @return array{constraints: array<mixed>, queryBoolTextNames: array<string, string>}
     */
    private function symfonyDtoValidationConstraints(
        string $className,
        array $properties,
        array $params,
        array $coveredByAttributes,
        array $heldDecoded,
        array $heldAsArray,
    ): array {
        $schemaDefinition = $this->view->dtoSchemas()[$className] ?? [];
        $validationConstraints = $this->symfonyClassConstraints(
            className: $className,
            schemaDefinition: $schemaDefinition,
            properties: $properties,
            params: $params,
            forceRootCallbackBounds: $this->symfonyForcedRootCallbackBounds(schemaDefinition: $schemaDefinition, properties: $properties),
            heldDecoded: $heldDecoded,
            heldAsArray: $heldAsArray,
        );
        // The null an optional object setter now admits — see `resolveSymfonyParam()` — is refused
        // here, at the field's path: `type: object` passes the nested DTO and nothing else.
        foreach ($params as $param) {
            if (!$param['nullRefusedByCallback']) {
                continue;
            }
            $openApiName = $param['serializedName'] ?? $param['name'];
            $existing = is_array($validationConstraints['properties'][$openApiName] ?? null)
                ? $validationConstraints['properties'][$openApiName]
                : [];
            // A union's other members are values too: only the null is refused there.
            $isUnion = count($this->unions->unionMembersBesideNull($param['declaredType'])) > 1;
            if ($isUnion && !array_key_exists('not', $existing)) {
                $validationConstraints['properties'][$openApiName] = ['not' => ['type' => 'null']] + $existing;
            } elseif (!$isUnion && !array_key_exists('type', $existing)) {
                $validationConstraints['properties'][$openApiName] = ['type' => 'object'] + $existing;
            }
        }
        $validationConstraints = $this->decisions->withoutKeywordsAttributesCover(
            constraints: $validationConstraints,
            coveredByAttributes: $coveredByAttributes,
        );
        // An optional query boolean whose text reads as none (`?flag=x`) is kept as it came, and its
        // `type` refuses it at the field: the property itself holds a boolean only.
        $queryBoolTextNames = [];
        foreach ($params as $param) {
            if (!$param['queryBoolText']) {
                continue;
            }
            $openApiName = $param['serializedName'] ?? $param['name'];
            $queryBoolTextNames[$param['name']] = $openApiName;
            $existing = is_array($validationConstraints['properties'][$openApiName] ?? null)
                ? $validationConstraints['properties'][$openApiName]
                : [];
            $validationConstraints['properties'][$openApiName] = ['type' => 'boolean'] + $existing;
        }
        if (self::constraintsAreInert($validationConstraints)) {
            $validationConstraints = [];
        }

        return ['constraints' => $validationConstraints, 'queryBoolTextNames' => $queryBoolTextNames];
    }

    /**
     * The properties whose bounds the class's callback checks whatever an attribute could say, by OpenAPI name.
     *
     * @param array<mixed> $schemaDefinition
     * @param array<int, SchemaProperty> $properties
     * @return array<string, true>
     */
    private function symfonyForcedRootCallbackBounds(array $schemaDefinition, array $properties): array
    {
        $forceRootCallbackBounds = [];
        $schemaProperties = is_array($schemaDefinition['properties'] ?? null) ? $schemaDefinition['properties'] : [];
        foreach ($properties as $property) {
            // A union with a member another document writes is held as the decoded array, and its
            // members are written out in place (`symfonyContainerUnionReferenceInlined()`): an `anyOf` of
            // them has no `AtLeastOneOf` spelling, so left to the attribute it was checked by nothing —
            // `{"kind": "Azure"}` passed a member that requires `newt`.
            $propertySchema = $schemaProperties[$property['openApiName']] ?? null;
            if (
                $this->decisions->shouldForceRootCallbackForProperty($property)
                || (is_array($propertySchema) && $this->decisions->symfonyUnionHasMemberWrittenElsewhere($propertySchema))
            ) {
                $forceRootCallbackBounds[$property['openApiName']] = true;
            }
        }

        return $forceRootCallbackBounds;
    }

    /**
     * The class schema's constraints as the interpreter takes them: extracted, filtered down to what the
     * callback judges, with the class-level branches put back and every raw branch attached.
     *
     * @param array<mixed> $schemaDefinition
     * @param array<int, SchemaProperty> $properties
     * @param array<int, SymfonyParam> $params
     * @param array<string, true> $forceRootCallbackBounds
     * @param array<string, true> $heldDecoded
     * @param array<string, true> $heldAsArray
     * @return array<string, mixed>
     */
    private function symfonyClassConstraints(
        string $className,
        array $schemaDefinition,
        array $properties,
        array $params,
        array $forceRootCallbackBounds,
        array $heldDecoded,
        array $heldAsArray,
    ): array {
        $extractedClassConstraints = $this->decisions->symfonyExtractedClassConstraints(
            className: $className,
            schemaDefinition: $schemaDefinition,
            mixedProperties: $this->parts->mixedPropertyNames($properties),
        );
        // What each property holds is what its PHP type says, the type the class is written with.
        $heldTypes = [];
        foreach ($properties as $property) {
            $heldTypes[$property['openApiName']] = HeldType::ofPhpType($property['type']);
        }
        $writtenOut = $this->symfonyClassesWrittenOut(className: $className, schemaDefinition: $schemaDefinition);
        // Attached before the filter as well as after it: a closing keyword beside a class branch is kept only
        // where the branch can judge the decoded array (`appliesAClassBranch()`), and the filter decides that.
        $extractedClassConstraints = $this->rawBranches->ofClass(
            constraints: $extractedClassConstraints,
            heldTypes: $heldTypes,
            writtenOut: $writtenOut,
        );
        $validationConstraints = $this->constraintFilter->filterInterpreterConstraints(
            constraints: $extractedClassConstraints,
            allowScalarKeywords: false,
            // Nothing is built below a union held as the decoded value: the callback judges all of it.
            forceScalarOnProperties: $forceRootCallbackBounds + $heldDecoded,
            unmaterializedProperties: $this->parts->mixedPropertyNames($properties) + $heldDecoded + $heldAsArray,
            aroundNestedDtoProperties: $this->constraintFilter->propertiesBesideTheirReferencedClass(
                classSchema: $this->parts->classSchemaWithInlineAllOfMerged(schemaDefinition: $schemaDefinition, className: $className),
                properties: $properties,
                className: $className,
            ),
        );
        $validationConstraints = $this->symfonyWithClassLevelAnyOf(
            filtered: $validationConstraints,
            className: $className,
            extracted: $extractedClassConstraints,
        );
        $validationConstraints = $this->symfonyWithAllOfParentObjectKeywords(
            filtered: $this->symfonyWithoutUncountableMinProperties($validationConstraints),
            className: $className,
        );

        // Sealed once every step that adds or puts back a branch is done: those came back bare, and a class merged
        // from `allOf: [{oneOf: [$ref Pebble]}, …]` refused every payload (5.3.9).
        return $this->rawBranches->ofClass(
            constraints: $this->parts->withUnevaluatedPropertiesEvaluated(
                constraints: $this->pruneConstraintsCoveredByPhpType($this->symfonyDateTimeSpellingKeywordsLeftToTheWire($className, $validationConstraints, $properties), $params),
                className: $className,
            ),
            heldTypes: $heldTypes,
            writtenOut: $writtenOut,
        );
    }

    /**
     * The schema a class is judged by below a property of `$className` that holds the decoded value, by property
     * and class: written out the first time a branch names it, once per class (`SymfonyRawBranches::ofClass()`).
     *
     * @param array<mixed> $schemaDefinition
     * @return Closure(string, string): (array<string, mixed>|null)
     */
    private function symfonyClassesWrittenOut(string $className, array $schemaDefinition): Closure
    {
        $references = $this->decisions->symfonyPropertyReferences(className: $className, schemaDefinition: $schemaDefinition);
        $writtenOut = [];

        return function (string $property, string $class) use ($className, $references, &$writtenOut): ?array {
            // As the document spells the reference: a class of another document is found through that path
            // alone. A class the property's schema names nowhere is left to its fold, which needs no reference.
            $ref = $references[$property][$class] ?? null;
            if ($ref === null) {
                return null;
            }
            if (!array_key_exists($ref, $writtenOut)) {
                $writtenOut[$ref] = $this->decisions->symfonyClassWrittenOut(className: $className, ref: $ref);
            }

            return $writtenOut[$ref];
        };
    }

    /**
     * The validation members of a DTO: the interpreter's constants, the methods beside them, and the
     * `OPENAPI_PAYLOAD` constant its payload view reads.
     *
     * @param array<int, SchemaProperty> $properties
     * @param array<int, SymfonyParam> $params
     * @param array<mixed> $validationConstraints
     * @param list<string> $payloadExtras
     * @return array{consts: string, methods: string, payloadConstant: string}
     */
    private function symfonyDtoValidationMembers(string $className, array $properties, array $params, array $validationConstraints, array $payloadExtras): array
    {
        $recursiveSchemas = array_map(
            $this->constraintFilter->interpreterRecursiveFold(...),
            $this->rawBranches->foldsReachedFrom($validationConstraints),
        );
        // Each inline class branch written once and pointed at, where the tail below it was spelled out again (5.4.0).
        if (is_array($validationConstraints['properties'] ?? null)) {
            $factored = $this->branchFolds->factored(ownerClass: $className, properties: $validationConstraints['properties'], entries: $recursiveSchemas);
            $validationConstraints['properties'] = $factored['properties'];
            $recursiveSchemas += $factored['entries'];
            ksort($recursiveSchemas);
        }
        // The entry Symfony calls, `validateOpenApiConstraints()`, is in the validation trait with the rest.
        $validationParts = [
            // A cycle below a raw container is re-entered through its fold, as in yii3 (5.3.8).
            'consts' => $this->interpreter->renderInterpreterConstants(
                constraints: $validationConstraints,
                recursiveSchemas: $recursiveSchemas,
                qualifiedClassName: ltrim(($this->view->schemaNamespaces()[$className] ?? $this->view->baseNamespace()) . '\\' . $className, '\\'),
            ),
            'methods' => '',
        ];

        // Every class with properties carries its payload view, the interpreter's or not: an enclosing
        // DTO may still need to see it as a payload (`uniqueItems` over DTO items, `const`, a subschema
        // applied to the nested object), and its properties are private. A class is read by documents
        // other than its own (a `--ref`ed component file), so whether some callback reads it is not
        // knowable from one run, and a file that depended on it changed with whichever run wrote it last.
        // A class without properties needs it too when the interpreter judges it (`{}` against a closed
        // or a `$ref`'d schema): the entry reads it.
        $payloadConstant = '';
        if ($params !== [] || $validationParts['consts'] !== '' || $payloadExtras !== []) {
            $payloadConstant = $this->renderSymfonyPayloadConstant($params);
            if ($payloadExtras !== []) {
                $validationParts['methods'] = $this->renderSymfonyReceivedUndeclaredPayloadMethod($payloadExtras);
            }
        }
        $cascade = $this->renderSymfonyScalarUnionCascade($properties);
        // After the methods, which end on their closing brace: a blank line between them.
        $validationParts['methods'] = $validationParts['methods'] !== '' && $cascade !== ''
            ? rtrim($validationParts['methods']) . "\n" . $cascade
            : $validationParts['methods'] . $cascade;

        return ['consts' => $validationParts['consts'], 'methods' => $validationParts['methods'], 'payloadConstant' => $payloadConstant];
    }

    /**
     * @param array<int, SymfonyParam> $params
     */
    private function symfonyDtoUsesAssert(string $validationMethods, array $params): bool
    {
        // Only where an attribute uses it: since NotNull and the empty callback went, many classes
        // carry no constraint at all, and an unused import trips `no_unused_imports` in the consumer.
        $usesAssert = str_contains($validationMethods, 'Assert\\');
        foreach ($params as $param) {
            foreach ($param['attributes'] as $attribute) {
                $usesAssert = $usesAssert || str_contains($attribute, 'Assert\\');
            }
        }

        return $usesAssert;
    }

    /**
     * What a DTO takes of the wire-format trait: the properties written in a wire shape, and whether any
     * formatter, shape writer or query reader of the trait is called at all.
     *
     * @param array<int, SymfonyParam> $params
     * @return array{wireShapes: array<int, SymfonyParam>, writesWireShapes: bool}
     */
    private function symfonyDtoWireUsage(array $params): array
    {
        $queryReaders = [];
        $queryListReaders = [];
        foreach ($params as $param) {
            if ($param['queryReader'] !== null) {
                $queryReaders[$param['queryReader']] = $param['queryReader'];
            }
            if ($param['queryList']) {
                $queryListReaders['readOpenApiQueryList'] = 'readOpenApiQueryList';
            }
            if ($param['enumReader'] !== null) {
                $queryListReaders[$param['enumReader']] = $param['enumReader'];
            }
        }
        $temporalFormatters = [];
        $wireShapes = [];
        foreach ($params as $param) {
            if ($param['temporalFormatter'] !== null) {
                $temporalFormatters[$param['temporalFormatter']] = $param['temporalFormatter'];
            }
            if ($param['wireShape'] !== null) {
                $wireShapes[] = $param;
            }
        }

        return [
            'wireShapes' => $wireShapes,
            // The formatters, the empty-object writer and the query readers live in the wire-format trait.
            'writesWireShapes' => $temporalFormatters !== [] || $wireShapes !== [] || $queryReaders !== [] || $queryListReaders !== [],
        ];
    }

    /**
     * The union interfaces a DTO implements.
     *
     * @return array<int, string>
     */
    private function symfonyDtoUnionInterfaces(string $className, ?string $extends): array
    {
        // A member two discriminated unions share has no one base to extend, so it implements each
        // interface whose own mapping names it (`symfonyDiscriminatedMembers()`).
        $unionInterfaces = $this->parts->implementedUnionInterfaces($className, $extends);
        foreach ($this->view->discriminatorSchemas() as $baseClass => $meta) {
            if (
                $baseClass !== $className
                && $this->inheritance->isOneOfDiscriminatorBase($baseClass)
                && in_array($className, $meta['mapping'], true)
                && !in_array($baseClass, $unionInterfaces, true)
                && !$this->inheritance->memberIsWrittenByItsOwnDocument($className, $baseClass)
            ) {
                $unionInterfaces[] = $baseClass;
            }
        }

        return $unionInterfaces;
    }

    /**
     * The tag properties of the `#[DiscriminatorMap]`s that name the class. The serializer writes such a class
     * with the tag of the first map it takes part in (an interface it implements, in declaration order), not
     * the one it was read through, and not the one a plain property of the class was sent with; a tag property
     * the class declares under the same PHP name is written as it holds it instead (`writeOpenApiTag`).
     *
     * @return list<string>
     */
    private function symfonyMappedTags(string $className): array
    {
        $tags = [];
        foreach ($this->view->discriminatorSchemas() as $baseClass => $meta) {
            // A class of another document its own run writes names no union of this one, and is written as that run
            // writes it: no map rewrites its tag.
            if ($baseClass !== $className && in_array($className, $meta['mapping'], true) && !$this->inheritance->memberIsWrittenByItsOwnDocument($className, $baseClass)) {
                $tags[] = $meta['propertyName'];
            }
        }

        return array_values(array_unique($tags));
    }

    private function resetSymfonyReachabilityCache(): void
    {
        $this->symfonyClassesUnderADateContext = null;
        $this->symfonyReceivedUndeclaredNames = null;
    }

    /**
     * The object-wide keywords of what the class is built from with `allOf` — a `$ref`'d parent's `not`,
     * `anyOf` / `oneOf`, `if`/`then`/`else`, `minProperties`, `dependentRequired`, … — down the whole
     * chain (`A allOf $ref B`, `B allOf $ref C`), one `allOf` entry per branch, never merged, so two
     * parents that both carry a `not` keep both.
     *
     * Symfony writes the child as one flat class with the parent's properties merged in
     * (`classSchemaWithInlineAllOfMerged()`), and nothing extends the parent, so its object-wide keywords
     * were carried nowhere: `{"yak": {"size": 7}}` passed Square, built from `allOf: [$ref Circle]`,
     * while Circle itself refused it against its `not`. The class's own inline branches are merged into
     * its schema already and are not repeated here.
     *
     * @param array<string, mixed> $filtered
     * @return array<string, mixed>
     */
    private function symfonyWithAllOfParentObjectKeywords(array $filtered, string $className): array
    {
        $parts = [];
        foreach ($this->symfonyAllOfParentObjectKeywords(className: $className, visitedClasses: [$className], ownInlineBranches: false) as $part) {
            // A parent's lower bound counts what the class declares, and the child may admit keys it
            // does not: `symfonyWithoutUncountableMinProperties()` with the child's own permission.
            $countable = $this->symfonyWithoutUncountableMinProperties([
                ...$part,
                ...array_intersect_key($filtered, ['additionalProperties' => true, 'patternProperties' => true]),
            ]);
            $filteredPart = $this->constraintFilter->filterInterpreterConstraints(
                constraints: array_intersect_key($countable, $part),
                allowScalarKeywords: true,
            );
            if ($filteredPart !== []) {
                $parts[] = $filteredPart;
            }
        }
        if ($parts === []) {
            return $filtered;
        }

        return [...$filtered, 'allOf' => [...(is_array($filtered['allOf'] ?? null) ? $filtered['allOf'] : []), ...$parts]];
    }

    /**
     * The object-wide keywords of each `allOf` branch a class inherits, extracted with their `$ref`s
     * spelled out — see `symfonyWithAllOfParentObjectKeywords()`.
     *
     * `properties` and `required` stay out: the class declares the parent's properties itself, and
     * repeating them would report one violation twice. A parent's `anyOf` / `oneOf` naming classes is
     * taken only where it judges that parent as a whole (beside its own `allOf`): a discriminator base's
     * `oneOf: [$ref Cat, $ref Dog]` describes its variants, not a check every variant must pass.
     * A parent's own `additionalProperties` / `patternProperties` makes its `minProperties` uncountable.
     *
     * @param list<string> $visitedClasses the chain walked so far, so a cycle ends
     * @param bool $ownInlineBranches whether the class's inline branches are taken — false for the class
     *                                the constraints are built for, whose schema has them merged in
     * @return list<array<string, mixed>>
     */
    private function symfonyAllOfParentObjectKeywords(string $className, array $visitedClasses, bool $ownInlineBranches): array
    {
        $allOf = $this->view->dtoSchemas()[$className]['allOf'] ?? null;
        if (!is_array($allOf)) {
            return [];
        }

        $parts = [];
        foreach ($allOf as $branch) {
            if (!is_array($branch)) {
                continue;
            }
            $ref = $branch['$ref'] ?? null;
            if (!is_string($ref)) {
                $part = $ownInlineBranches ? $this->symfonyBranchObjectKeywords(sourceClass: $className, branch: $branch) : [];
                if ($part !== []) {
                    $parts[] = $part;
                }
                continue;
            }

            $parentClass = $this->registry->schemaRefToClassName(ref: $ref, currentSourceFile: $this->shapes->getSchemaSourceFile($className));
            $parentSchema = $this->view->dtoSchemas()[$parentClass] ?? null;
            if (in_array($parentClass, $visitedClasses, true) || !is_array($parentSchema)) {
                continue;
            }
            $part = $this->symfonyBranchObjectKeywords(sourceClass: $parentClass, branch: $parentSchema);
            if ($part !== []) {
                $parts[] = $part;
            }
            $parts = [
                ...$parts,
                ...$this->symfonyAllOfParentObjectKeywords(
                    className: $parentClass,
                    visitedClasses: [...$visitedClasses, $parentClass],
                    ownInlineBranches: true,
                ),
            ];
        }

        return $parts;
    }

    /**
     * The object-wide keywords one `allOf` branch asserts, extracted with its `$ref`s spelled out.
     *
     * @param array<mixed> $branch
     * @return array<string, mixed>
     */
    private function symfonyBranchObjectKeywords(string $sourceClass, array $branch): array
    {
        $objectWide = [];
        foreach ([...self::SYMFONY_INHERITED_OBJECT_KEYWORDS, 'anyOf', 'oneOf'] as $keyword) {
            if (!array_key_exists($keyword, $branch)) {
                continue;
            }
            $unionNamesClasses = in_array($keyword, ['anyOf', 'oneOf'], true)
                && (!is_array($branch[$keyword]) || $this->unions->unionHasReferenceBranch($branch[$keyword]));
            if (!$unionNamesClasses) {
                $objectWide[$keyword] = $branch[$keyword];
            }
        }

        $extracted = $objectWide === [] ? [] : $this->shapes->withConstraintSourceOf(
            className: $sourceClass,
            extraction: fn(): array => $this->constraints->extractValidationConstraints(
                $this->nested->inlineNestedContainerValidation(schema: $objectWide, belowMaterialization: true),
            ),
        );
        $part = [];
        foreach ([...self::SYMFONY_INHERITED_OBJECT_KEYWORDS, 'anyOf', 'oneOf'] as $keyword) {
            if (array_key_exists($keyword, $extracted)) {
                $part[$keyword] = $extracted[$keyword];
            }
        }

        // A union of classes beside the parent's own `allOf` does judge the parent as a whole.
        $parentSchema = $this->view->dtoSchemas()[$sourceClass] ?? [];
        if ($parentSchema === $branch && is_array($parentSchema['allOf'] ?? null) && $parentSchema['allOf'] !== []) {
            foreach (['anyOf', 'oneOf'] as $keyword) {
                if (is_array($branch[$keyword] ?? null) && $this->unions->unionHasReferenceBranch($branch[$keyword])) {
                    $part[$keyword] = $this->constraints->classLevelUnionWithReferencesInlined(
                        className: $sourceClass,
                        keyword: $keyword,
                        branches: $branch[$keyword],
                    );
                }
            }
        }

        // The keys the document gives a schema of their own are dropped by the serializer, so a lower
        // bound beside them cannot be counted.
        $additional = $branch['additionalProperties'] ?? null;
        $patterns = $branch['patternProperties'] ?? null;
        if (array_key_exists('minProperties', $part) && (is_array($additional) || $additional === true || (is_array($patterns) && $patterns !== []))) {
            $part = array_diff_key($part, ['minProperties' => true]);
        }

        return $part;
    }

    /**
     * The class-level `anyOf` beside the `allOf` the class is built from. The filter leaves an `anyOf`
     * to the property's `AtLeastOneOf`, and at the class level there is no property to carry one, so
     * it was checked by nothing: `{allOf: [$ref Base, …], anyOf: [{required: [a]}, {required: [b]}]}`
     * accepted `{}`. The callback carries it, as it already carries a `oneOf` there.
     *
     * A class-level `oneOf` with a `$ref` branch is replaced by its spelled-out form as well: the callback
     * judges the class's own payload, which is never an instance of a branch class, so "is a Cat"
     * matched no branch and every payload of `{allOf: […], oneOf: [$ref Cat, $ref Dog]}` was refused.
     *
     * @param array<string, mixed> $filtered
     * @param array<string, mixed> $extracted
     * @return array<string, mixed>
     */
    private function symfonyWithClassLevelAnyOf(array $filtered, string $className, array $extracted): array
    {
        // Its class branches judge the class's own payload view, an array: each points at its class's stored
        // schema for it, as the class's own branches do (`symfonyExtractedClassConstraints()`, 5.3.8).
        $unions = $this->rawBranches->ofDecoded($this->constraints->classLevelUnionsBesideAllOf(className: $className, extracted: $extracted));
        $oneOf = $unions['oneOf'] ?? null;
        $schemaOneOf = $this->view->dtoSchemas()[$className]['oneOf'] ?? null;
        if (is_array($oneOf) && is_array($schemaOneOf) && $this->unions->unionHasReferenceBranch($schemaOneOf)) {
            $filtered = [...$filtered, ...$this->constraintFilter->filterInterpreterConstraints(constraints: ['oneOf' => $oneOf], allowScalarKeywords: true)];
        }
        $anyOf = $unions['anyOf'] ?? null;
        if (!is_array($anyOf)) {
            return $filtered;
        }

        return [...$filtered, ...$this->constraintFilter->filterInterpreterConstraints(constraints: ['anyOf' => $anyOf], allowScalarKeywords: true)];
    }

    /**
     * The class's own `minProperties`, dropped where the payload may carry keys the class does not
     * declare.
     *
     * The serializer drops an undeclared key before anything validates, so the callback counts only
     * the declared ones that arrived. Where the document gives other keys a schema of their own —
     * `additionalProperties: {…}` or `true`, `patternProperties` — they are part of the payload it
     * describes, the count is short by however many were dropped, and `{"alpha":"a","x":1}` against
     * `minProperties: 2` came back a 422 although the document allows it. A lower bound that cannot
     * be counted refuses valid bodies, so it is not checked there. `maxProperties` stays: the count it
     * reads can only be too low, which never refuses a valid body.
     *
     * A schema that merely does not forbid other keys keeps the bound: there the dropped key is the
     * documented "unknown JSON key" of README.symfony, and counting what the class declares is what
     * makes `minProperties` mean anything in this mode at all.
     *
     * @param array<string, mixed> $constraints
     * @return array<string, mixed>
     */
    private function symfonyWithoutUncountableMinProperties(array $constraints): array
    {
        if (!array_key_exists('minProperties', $constraints)) {
            return $constraints;
        }

        $additional = $constraints['additionalProperties'] ?? null;
        $patterns = $constraints['patternProperties'] ?? null;
        if (!is_array($additional) && $additional !== true && (!is_array($patterns) || $patterns === [])) {
            return $constraints;
        }

        $countable = [];
        foreach ($constraints as $keyword => $value) {
            if ($keyword !== 'minProperties') {
                $countable[$keyword] = $value;
            }
        }

        return $countable;
    }

    /**
     * Class names inside a PHP type string: `?Foo`, `array<Foo>`, `Foo|Bar`, `array<string, Foo>`.
     *
     * @return array<int, string>
     */
    private function generatedClassNamesInType(string $type): array
    {
        $names = [];
        $candidates = preg_split('/[<>|,\s]+/', $type);
        foreach ($candidates === false ? [] : $candidates as $candidate) {
            $candidate = ltrim(trim($candidate), '?\\');
            if ($candidate === '') {
                continue;
            }
            $short = PhpEmission::shortClassName($candidate);
            if (array_key_exists($short, $this->view->dtoSchemas())) {
                $names[] = $short;
            }
        }

        return $names;
    }

    /**
     * @return array<int, string>
     */
    private function unionMembersOf(string $interfaceName): array
    {
        $members = [];
        foreach ($this->view->unionInterfacesByClass() as $memberClass => $interfaces) {
            if (in_array($interfaceName, $interfaces, true)) {
                $members[] = $memberClass;
            }
        }

        return $members;
    }

    /**
     * The expression that is true once an optional property holds something other than its initial
     * value: what tells a key `PropertyNormalizer` wrote, since it bypasses the setter. A temporal
     * default is a fresh object per instance, so it is compared by value.
     */
    private function symfonyPresenceFallback(string $name, string $phpType, string $defaultLiteral, ?string $temporalDefault): string
    {
        if ($temporalDefault !== null) {
            return sprintf('$this->%s != %s', $name, $temporalDefault);
        }

        $literal = ltrim($defaultLiteral, ' =');
        // A `float` property coerces an integer default on assignment: `= 5` holds `5.0`, which `!== 5`.
        if (ltrim($phpType, '?') === 'float' && preg_match('/^-?\d+$/', $literal) === 1) {
            $literal .= '.0';
        }

        return sprintf('$this->%s !== %s', $name, $literal);
    }

    /**
     * The validation trait of Symfony mode: the interpreter every DTO of a namespace shares, plus the
     * reporter its `#[Assert\Callback]` entry calls.
     */
    private function renderSymfonyValidationTrait(string $namespace, string $traitName): string
    {
        $reporter = <<<'PHP'
    /**
     * Symfony calls it through `#[Callback]`: the DTO's payload view judged against its own schema constant.
     */
    #[\Symfony\Component\Validator\Constraints\Callback]
    public function validateOpenApiConstraints(\Symfony\Component\Validator\Context\ExecutionContextInterface $context): void
    {
        $this->reportOpenApiViolations($context, self::OPENAPI_VALIDATION_CONSTRAINTS);
    }

    /**
     * Judges this DTO's payload view against `$schema` and reports every message as a violation, at the
     * field the message names.
     *
     * One validation reports `OPENAPI_MAX_VALIDATION_ERRORS` violations at most: a list that holds as many is
     * refused already, and neither this object nor one nested in it adds to it. An object nested
     * `OPENAPI_MAX_VALIDATION_DEPTH` levels deep is not walked: the first one met there says so, once, and the
     * objects nested in it say nothing more.
     *
     * @param array<string, mixed> $schema
     */
    private function reportOpenApiViolations(\Symfony\Component\Validator\Context\ExecutionContextInterface $context, array $schema): void
    {
        $remaining = self::OPENAPI_MAX_VALIDATION_ERRORS - count($context->getViolations());
        if ($remaining <= 0) {
            return;
        }
        $ownPath = $context->getPropertyPath();
        if ($ownPath !== '' && substr_count($ownPath, '.') + substr_count($ownPath, '[') + 1 >= self::OPENAPI_MAX_VALIDATION_DEPTH) {
            $failure = self::openApiViolation('payload exceeds maximum validation depth.');
            foreach ($context->getViolations() as $reported) {
                $above = $reported->getPropertyPath();
                if ($reported->getCode() === $failure['code'] && str_starts_with($ownPath, $above) && in_array($ownPath[strlen($above)] ?? '', ['', '.', '['], true)) {
                    return;
                }
            }
            $context->buildViolation($failure['message'])->setCode($failure['code'])->addViolation();

            return;
        }
        foreach (array_slice($this->validateOpenApiNode($this->toOpenApiValidationPayload(), $schema, 'payload', 0), 0, $remaining) as $error) {
            $failure = self::openApiViolation($error);
            // The code is the failure's (`type`, `required`, …), for an application that maps its own words.
            $violation = $context->buildViolation($failure['message'])->setCode($failure['code']);
            $path = self::openApiViolationPath($error);
            if ($path !== null) {
                $violation->atPath($path);
            }
            $violation->addViolation();
        }
    }
PHP;

        return $this->interpreter->renderInterpreterTraitFile(
            namespace: $namespace,
            traitName: $traitName,
            purpose: ' * The OpenAPI schema interpreter of the Symfony-mode DTOs: it checks what the constraint attributes'
                . "\n * cannot say — `oneOf`, `not`, `if`, a `format` Symfony words differently — through the DTO's"
                . "\n * `#[Assert\\Callback]`.",
            reporter: $reporter,
            branches: $this->interpreter->renderEveryInterpreterBranch(
                valueKinds: ['enum' => true, 'temporal' => true],
                payloadIsHydratedObject: true,
                // Symfony cascades into each nested DTO's own constraints; below a raw container nothing is
                // built, and a cycle there re-enters its class's fold (5.3.8).
                resolvesRecursiveRefs: true,
                judgesUnionsAroundNestedDtos: true,
                // Its serializer reads every `DateTimeImmutable` property with PHP's free-form parser, so a
                // date-time the interpreter meets as a string is judged as leniently as the one beside it.
                readsDateTimeLeniently: true,
                readsRawJsonShapes: false,
            ),
        );
    }

    /**
     * The wire-format trait of Symfony mode: the helpers the serializer calls through a property's
     * `#[Context]` callback, and the readers a query parameter's constructor argument goes through.
     * Each DTO that uses it declares `OPENAPI_WIRE_SHAPES`, the one thing the helpers read of it.
     */
    private function renderSymfonyWireFormatTrait(string $namespace): string
    {
        $methods = <<<'PHP'
    /**
     * @internal what the generated validation reads, under the schema's names; output goes through the serializer
     *
     * @return array<string, mixed>
     */
    public function toOpenApiValidationPayload(): array
    {
        return $this->openApiDeclaredPayload();
    }

    /**
     * The DTO's properties under their OpenAPI names, as its `OPENAPI_PAYLOAD` lists them: PHP property =>
     * [OpenAPI name, the getter that says it was provided — null for a property that always is].
     *
     * @return array<string, mixed>
     */
    private function openApiDeclaredPayload(): array
    {
        $payload = [];
        foreach (self::OPENAPI_PAYLOAD as $property => [$openApiName, $providedGetter]) {
            if ($providedGetter === null || $this->{$providedGetter}()) {
                $payload[$openApiName] = $this->{$property};
            }
        }

        return $payload;
    }

    /**
     * The discriminator tag the DTO holds, written as it is. A class a `#[DiscriminatorMap]` names is written
     * with the tag of the first map it takes part in, whatever its property holds — `{"kind": "cat"}` read
     * through one mapping came back `{"kind": "Kitten"}` from another, and the class held by a plain property
     * lost its own value. The serializer calls it through the tag property's #[Context] callback.
     *
     * `$tag` is the one the map would write; it is required by the Symfony normalization-callback signature
     * (value, object, attribute), which passes the arguments by position. A member built in code with its tag
     * left unset writes that one: `{"meow": 3}` alone could not be read back as the member.
     */
    public static function writeOpenApiTag(mixed $tag, object $object, string $attribute): mixed
    {
        return $object->{$attribute} ?? $tag;
    }

    /**
     * A `format: date` value the way the schema writes it — a date, never a timestamp. The serializer
     * calls it through the property's #[Context] callback; a container is written item by item, and
     * anything that is not a date passes through for validation to report.
     */
    public static function formatOpenApiDate(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map(self::formatOpenApiDate(...), $value);
        }

        return $value instanceof \DateTimeInterface ? $value->format('Y-m-d') : $value;
    }

    /**
     * A `format: date-time` value the way the schema writes it, keeping the sub-second precision the
     * value carries. The serializer calls it through the property's #[Context] callback; a container
     * is written item by item, and anything that is not a date passes through for validation to report.
     */
    public static function formatOpenApiDateTime(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map(self::formatOpenApiDateTime(...), $value);
        }
        if (!$value instanceof \DateTimeInterface) {
            return $value;
        }

        return $value->format('u') === '000000' ? $value->format('c') : $value->format('Y-m-d\TH:i:s.uP');
    }

    /**
     * A map, or an object held as an array, with nothing in it is `{}`, not the `[]` PHP spells it as.
     * The serializer calls it through the property's #[Context] callback, and keeps the empty array
     * object it returns under `PRESERVE_EMPTY_OBJECTS`; a value of a date map is formatted first.
     *
     * `$object` is unused: it is required by the Symfony normalization-callback signature (value, object,
     * attribute), which passes the arguments by position, and `$attribute` comes after it.
     */
    public static function writeOpenApiObjects(mixed $value, object $object, string $attribute): mixed
    {
        [$shape, $formatter] = self::OPENAPI_WIRE_SHAPES[$attribute] ?? ['', null];
        if ($formatter !== null) {
            $value = self::{$formatter}($value);
        }

        return $shape === '' ? $value : self::openApiEmptyObjects($value, $shape);
    }

    /**
     * `$shape` is `object`, `object<…>` for a map of such values, or `list<…>` for a list of them.
     */
    private static function openApiEmptyObjects(mixed $value, string $shape): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        $opening = strpos($shape, '<');
        if ($opening !== false) {
            $itemShape = substr($shape, $opening + 1, -1);
            $value = array_map(
                static fn(mixed $item): mixed => self::openApiEmptyObjects($item, $itemShape),
                $value,
            );
        }

        return $value === [] && !str_starts_with($shape, 'list') ? new \ArrayObject() : $value;
    }

    /**
     * A query list item by item, as the URL carries it: Symfony casts a single query value to the
     * declared type but not the items of a list. An item that does not read as the type is kept, for
     * validation to report at its index.
     *
     * @param array<mixed> $items
     * @return array<mixed>
     */
    private static function readOpenApiQueryInts(array $items): array
    {
        return array_map(
            static fn (mixed $item): mixed => is_string($item)
                ? filter_var($item, \FILTER_VALIDATE_INT, \FILTER_NULL_ON_FAILURE) ?? $item
                : $item,
            $items,
        );
    }

    /**
     * A query list item by item, as the URL carries it: Symfony casts a single query value to the
     * declared type but not the items of a list. An item that does not read as the type is kept, for
     * validation to report at its index.
     *
     * @param array<mixed> $items
     * @return array<mixed>
     */
    private static function readOpenApiQueryFloats(array $items): array
    {
        return array_map(
            static fn (mixed $item): mixed => is_string($item)
                ? filter_var($item, \FILTER_VALIDATE_FLOAT, \FILTER_NULL_ON_FAILURE) ?? $item
                : $item,
            $items,
        );
    }

    /**
     * A query list item by item, as the URL carries it: Symfony casts a single query value to the
     * declared type but not the items of a list. An item that does not read as the type is kept, for
     * validation to report at its index.
     *
     * @param array<mixed> $items
     * @return array<mixed>
     */
    private static function readOpenApiQueryBools(array $items): array
    {
        return array_map(
            static fn (mixed $item): mixed => is_string($item)
                ? filter_var($item, \FILTER_VALIDATE_BOOL, \FILTER_NULL_ON_FAILURE) ?? $item
                : $item,
            $items,
        );
    }

    /**
     * An optional query boolean's text, read as runtime reads it: `1`, `true`, `yes`, `on` and `0`, `false`,
     * `no`, `off`, in any case. Null for any other text, which the DTO keeps for validation to refuse.
     */
    private static function readOpenApiQueryBool(string $value): ?bool
    {
        return match (strtolower($value)) {
            '1', 'true', 'yes', 'on' => true,
            '0', 'false', 'no', 'off' => false,
            default => null,
        };
    }

    /**
     * A query list in either form the URL carries it: PHP's `ids[]=1&ids[]=22` arrives as a list, the
     * spec's own `ids=1,22` as one string, split here on the delimiter the parameter's `style` names.
     * A parameter without one sends an item per key, so a lone string is a list of one. An empty value
     * (`?ids=`) is no item, in either form, as the runtime reads it.
     *
     * @param array<mixed>|string $value
     * @param ?non-empty-string $delimiter
     * @return array<mixed>
     */
    private static function readOpenApiQueryList(array|string $value, ?string $delimiter): array
    {
        if (is_array($value)) {
            return $value;
        }
        if ($value === '') {
            return [];
        }

        return $delimiter === null ? [$value] : explode($delimiter, $value);
    }

    /**
     * Query items read as cases of a string-backed enum. An item that names no case is kept, for
     * validation to report at its index.
     *
     * @param class-string<\BackedEnum> $enum
     * @param array<mixed> $items
     * @return array<mixed>
     */
    private static function readOpenApiQueryEnums(string $enum, array $items): array
    {
        return array_map(
            static fn (mixed $item): mixed => is_string($item) ? $enum::tryFrom($item) ?? $item : $item,
            $items,
        );
    }

    /**
     * Query items read as cases of an int-backed enum. An item that names no case is kept, for
     * validation to report at its index.
     *
     * @param class-string<\BackedEnum> $enum
     * @param array<mixed> $items
     * @return array<mixed>
     */
    private static function readOpenApiQueryIntEnums(string $enum, array $items): array
    {
        return array_map(
            static function (mixed $item) use ($enum): mixed {
                $number = is_string($item) ? filter_var($item, \FILTER_VALIDATE_INT, \FILTER_NULL_ON_FAILURE) : null;

                return is_int($number) ? $enum::tryFrom($number) ?? $item : $item;
            },
            $items,
        );
    }
PHP;

        return $this->interpreter->renderGeneratedTraitFile(
            namespace: $namespace,
            traitName: $this->interpreter->wireFormatTraitName(),
            purpose: ' * How the Symfony-mode DTOs write their values to the wire and read a query list from it: the'
                . "\n * date formatters and the empty-object writer the serializer calls through a property's"
                . "\n * `#[Context]` callback, and the query-list readers. The only thing of a DTO they read is its"
                . "\n * `OPENAPI_WIRE_SHAPES` constant.",
            body: rtrim($methods),
        );
    }

    /**
     * The payload view's data: PHP property => [OpenAPI name, the presence getter, or null for a required
     * property, which is always there]. The loop that reads it is the wire-format trait's
     * `toOpenApiValidationPayload()`.
     *
     * @param array<int, array{name: string, required: bool, serializedName: ?string, providedGetter: string}> $params
     */
    private function renderSymfonyPayloadConstant(array $params): string
    {
        if ($params === []) {
            return '    private const array OPENAPI_PAYLOAD = [];';
        }
        $lines = [];
        foreach ($params as $param) {
            $lines[] = sprintf(
                '        %s => [%s, %s],',
                $this->emission->phpStringLiteral($param['name']),
                $this->emission->phpStringLiteral($param['serializedName'] ?? $param['name']),
                $param['required'] === true ? 'null' : $this->emission->phpStringLiteral($param['providedGetter']),
            );
        }

        return "    /** PHP property => [OpenAPI name, presence getter; null: always sent]. */\n"
            . "    private const array OPENAPI_PAYLOAD = [\n" . implode("\n", $lines) . "\n    ];";
    }

    /**
     * A class that keeps the keys it received and does not declare — the names a schema using the class
     * requires (`hood: {allOf: [$ref Hood], required: [fin]}`) — puts them in its payload view after its
     * own properties: the trait's view, overridden. Without them the enclosing class's callback reads
     * Hood's view, finds no `fin` and refuses the payload that sent it. So does a query class with an
     * optional boolean whose text read as none (`?flag=x`): the text, for its `type` to refuse.
     *
     * @param list<string> $extraProperties the `#[Ignore]` arrays, by OpenAPI name, laid over the view
     */
    private function renderSymfonyReceivedUndeclaredPayloadMethod(array $extraProperties): string
    {
        $extras = implode(', ', array_map(static fn(string $property): string => '$this->' . $property, $extraProperties));

        return <<<PHP
    /**
     * @internal what the generated validation reads, under the schema's names; output goes through the serializer
     *
     * @return array<string, mixed>
     */
    public function toOpenApiValidationPayload(): array
    {
        // Then what the class keeps beside its properties, as received.
        return array_replace(\$this->openApiDeclaredPayload(), {$extras});
    }
PHP;
    }

    /**
     * The `#[Ignore]` array an optional query boolean's unreadable text waits in for the callback: a name
     * no property, presence flag or kept-keys array of the class takes.
     *
     * @param list<array{name: string, providedFlag: string}> $params
     */
    private function symfonyUnreadQueryValuesProperty(array $params, ?string $receivedUndeclaredKeysProperty): string
    {
        $taken = [];
        foreach ($params as $param) {
            $taken[strtolower($param['name'])] = true;
            $taken[strtolower($param['providedFlag'])] = true;
        }
        if ($receivedUndeclaredKeysProperty !== null) {
            $taken[strtolower($receivedUndeclaredKeysProperty)] = true;
        }

        return $this->symfonyFreeAttributeName(candidate: 'unreadQueryValues', taken: $taken);
    }

    /**
     * Whether a pruned constraint tree can never report anything: it holds only `properties` and
     * `items` that lead to more of the same, and `nullable`, which merely relaxes a `type` check that
     * is no longer there. Emitting the interpreter for it added a constant, a callback and some two
     * hundred lines to a class that the PHP types already describe completely. A boolean `true`
     * subschema (`items: {}` arrives as one) accepts everything as well.
     *
     * @param array<mixed>|bool $schema
     */
    private static function constraintsAreInert(array|bool $schema): bool
    {
        if (!is_array($schema)) {
            return $schema;
        }
        foreach ($schema as $keyword => $value) {
            if ($keyword === 'nullable') {
                continue;
            }
            if ($keyword === 'items' && (is_array($value) || is_bool($value)) && self::constraintsAreInert($value)) {
                continue;
            }
            if ($keyword !== 'properties' || !is_array($value)) {
                return false;
            }
            foreach ($value as $propertySchema) {
                if ((!is_array($propertySchema) && !is_bool($propertySchema)) || !self::constraintsAreInert($propertySchema)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * The keywords that judge a string by its spelling — `minLength`, `maxLength`, `pattern`, and the
     * values it must equal, `const` and `enum`: on the built date they compared a DateTimeImmutable, and
     * `const: '2024-01-01'` refused every value, the one it names included.
     *
     * @var list<string>
     */
    private const array SPELLING_KEYWORDS = ['minLength', 'maxLength', 'pattern', 'const', 'enum'];

    /**
     * The callback's constraints without the spelling keywords of a value held as a `date-time`
     * `DateTimeImmutable` — the property itself, or the items of a list or map of them. They judge the
     * string the client sent, which the built date no longer tells: `2024-01-01T00:00:00Z` was judged as
     * `2024-01-01T00:00:00+00:00`, so `pattern: 'Z$'` refused it, and a fraction past six digits was cut
     * before `maxLength` saw it. The wire check judges them as sent (`validateOpenApiBody()`). A `date`
     * keeps them: the date it holds is written back as the one string it was read from, `Y-m-d`
     * (`stripPhpEnforcedKeywords()` keeps its `format` for that). Without `--wire-validation` nothing judges
     * them, and the run says so.
     *
     * @param array<string, mixed> $constraints
     * @param array<int, SchemaProperty> $properties
     * @return array<string, mixed>
     */
    private function symfonyDateTimeSpellingKeywordsLeftToTheWire(string $className, array $constraints, array $properties): array
    {
        if (!is_array($constraints['properties'] ?? null)) {
            return $constraints;
        }
        $leftToTheWire = [];
        foreach ($properties as $property) {
            $propertySchema = $constraints['properties'][$property['openApiName']] ?? null;
            if (!is_array($propertySchema)) {
                continue;
            }
            $judged = $propertySchema;
            if ($this->symfonyPropertyIsTemporalScalar($property) && ($property['temporalFormat'] ?? null) !== 'Y-m-d') {
                $judged = array_diff_key($propertySchema, array_flip(self::SPELLING_KEYWORDS));
            } elseif ($this->parts->propertyHasTemporalItems($property) && ($property['itemsTemporalFormat'] ?? null) !== 'Y-m-d') {
                foreach (['items', 'additionalProperties'] as $keyword) {
                    if (is_array($propertySchema[$keyword] ?? null)) {
                        $judged[$keyword] = array_diff_key($propertySchema[$keyword], array_flip(self::SPELLING_KEYWORDS));
                    }
                }
            }
            if ($judged !== $propertySchema) {
                $leftToTheWire[] = $property['openApiName'];
                $constraints['properties'][$property['openApiName']] = $judged;
            }
        }
        if ($leftToTheWire !== [] && !$this->config->wireValidation) {
            $this->symfonyClassWarnings[] = sprintf(
                '%s: minLength, maxLength, pattern, const or enum beside format: date-time (%s) judge the string the client sent, '
                    . 'which the DateTimeImmutable #[MapRequestPayload] builds no longer tells: they are not enforced '
                    . 'unless the body is judged first by the generated validateOpenApiBody() (README.symfony.md, '
                    . '"Judging the body as the client sent it"; generate with --wire-validation to have it).',
                $className,
                implode(', ', $leftToTheWire),
            );
        }

        return $constraints;
    }

    /**
     * Drops property-level keywords the generated PHP type already guarantees: a
     * `DateTimeImmutable` property cannot violate `type: string` / `format: date-time`, an enum
     * class cannot hold a value outside its `enum`, and a scalar type hint cannot hold the wrong
     * JSON type. Keeping them would emit an interpreter (and its helpers) into DTOs whose schema
     * needs no runtime checking at all.
     *
     * @param array<string, mixed> $constraints
     * @param array<int, array{name: string, declaredType: string, serializedName: string|null}> $params
     * @return array<string, mixed>
     */
    private function pruneConstraintsCoveredByPhpType(array $constraints, array $params): array
    {
        if (!is_array($constraints['properties'] ?? null)) {
            return $constraints;
        }

        $declaredTypeByOpenApiName = [];
        foreach ($params as $param) {
            $declaredTypeByOpenApiName[$param['serializedName'] ?? $param['name']] = $param['declaredType'];
        }

        foreach ($constraints['properties'] as $openApiName => $propertySchema) {
            if (!is_array($propertySchema) || !array_key_exists($openApiName, $declaredTypeByOpenApiName)) {
                continue;
            }
            $constraints['properties'][$openApiName] = $this->stripPhpEnforcedKeywords(
                propertySchema: $propertySchema,
                declaredType: $declaredTypeByOpenApiName[$openApiName],
            );
        }

        // Nothing left to check anywhere: drop the map so no callback is emitted for this DTO.
        $hasMeaningfulPropertyConstraints = false;
        foreach ($constraints['properties'] as $propertySchema) {
            if ($propertySchema !== []) {
                $hasMeaningfulPropertyConstraints = true;
                break;
            }
        }
        if (
            !$hasMeaningfulPropertyConstraints
            && !array_key_exists('additionalProperties', $constraints)
            && !array_key_exists('unevaluatedProperties', $constraints)
        ) {
            $constraints = array_diff_key($constraints, ['properties' => true]);
        }

        return $constraints;
    }

    /**
     * @param array<string, mixed> $propertySchema
     * @return array<string, mixed>
     */
    private function stripPhpEnforcedKeywords(array $propertySchema, string $declaredType): array
    {
        $type = ltrim($declaredType, '?');
        $short = PhpEmission::shortClassName($type);

        if ($short === 'DateTimeImmutable') {
            // A `date` beside a spelling keyword keeps its `format`: the callback writes the date as that
            // string, `Y-m-d`, before the keyword judges it. Without it the date was judged as a timestamp,
            // `2024-01-01T00:00:00+00:00`, which passed `minLength: 11` and failed `maxLength: 10`.
            $spelled = ($propertySchema['format'] ?? null) === 'date' && array_intersect_key($propertySchema, array_flip(self::SPELLING_KEYWORDS)) !== [];
            if (!$spelled && in_array($propertySchema['format'] ?? null, ['date', 'date-time', 'datetime'], true)) {
                $propertySchema = array_diff_key($propertySchema, ['format' => true]);
            }
            if (($propertySchema['type'] ?? null) === 'string') {
                $propertySchema = array_diff_key($propertySchema, ['type' => true]);
            }

            return $propertySchema;
        }

        if (array_key_exists($short, $this->view->enumSchemas())) {
            return array_filter(
                array: $propertySchema,
                callback: static fn(string $keyword): bool => $keyword !== 'type'
                    && ($keyword !== 'enum' || str_starts_with($declaredType, '?')),
                mode: ARRAY_FILTER_USE_KEY,
            );
        }

        if (array_key_exists($short, $this->view->dtoSchemas())) {
            if (($propertySchema['type'] ?? null) === 'object') {
                $propertySchema = array_diff_key($propertySchema, ['type' => true]);
            }

            return $propertySchema;
        }

        $scalarByPhpType = ['int' => 'integer', 'float' => 'number', 'string' => 'string', 'bool' => 'boolean'];
        if (array_key_exists($type, $scalarByPhpType) && ($propertySchema['type'] ?? null) === $scalarByPhpType[$type]) {
            $propertySchema = array_diff_key($propertySchema, ['type' => true]);
        }

        return $propertySchema;
    }

    /**
     * Renders a oneOf/anyOf schema (or a discriminated base) as a marker interface its members
     * implement. With a discriminator the interface also carries `#[DiscriminatorMap]`, which is
     * what lets the Symfony serializer denormalize the payload into the right branch.
     *
     * @param array<int, string> $unionTypes
     * @param array{propertyName: string, mapping: array<array-key, string>}|null $discriminator
     * @param array<int, SchemaProperty> $sharedProperties the base's own properties, for an allOf base
     */
    private function renderSymfonyUnionInterface(
        string $namespace,
        string $className,
        array $unionTypes,
        ?array $discriminator,
        array $sharedProperties = [],
    ): string {
        $imports = [];
        $interfaceGetters = [];
        foreach ($sharedProperties as $property) {
            $interfaceGetters[] = $this->resolveSymfonyParam($property, $namespace);
        }
        if ($sharedProperties !== []) {
            foreach ($this->emission->collectGeneratedClassImports($namespace, $className, $sharedProperties, null, [], null) as $import) {
                $imports[] = $import;
            }
            if ($this->emission->needsDateTimeImmutableImport($sharedProperties)) {
                $imports[] = 'DateTimeImmutable';
            }
        }
        $memberNames = $unionTypes !== [] ? $unionTypes : $this->symfonyDiscriminatedMembers($className, $discriminator);
        foreach ($memberNames as $member) {
            $this->emission->appendImportForClass($imports, $member, $namespace, $className);
        }

        // A nested union: this interface is itself a branch of an outer one.
        $interfaceExtends = [];
        foreach ($this->view->unionInterfacesByClass()[$className] ?? [] as $outerUnion) {
            if ($outerUnion === $className) {
                continue;
            }
            $this->emission->appendImportForClass($imports, $outerUnion, $namespace, $className);
            $interfaceExtends[] = $this->emission->formatClassNameForNamespace($outerUnion, $namespace);
        }

        $discriminatorMap = null;
        if ($discriminator !== null && $discriminator['mapping'] !== []) {
            $entries = [];
            foreach ($discriminator['mapping'] as $discriminatorValue => $mappedClass) {
                $this->emission->appendImportForClass($imports, $mappedClass, $namespace, $className);
                $entries[] = sprintf(
                    "'%s' => %s::class",
                    PhpEmission::escapeSingleQuoted((string)$discriminatorValue),
                    $this->emission->formatClassNameForNamespace($mappedClass, $namespace),
                );
            }
            $discriminatorMap = sprintf(
                "#[\\Symfony\\Component\\Serializer\\Attribute\\DiscriminatorMap(typeProperty: '%s', mapping: [%s])]",
                PhpEmission::escapeSingleQuoted($discriminator['propertyName']),
                implode(', ', $entries),
            );
        }

        // The serializer cannot build an interface with no `#[DiscriminatorMap]`, so a body that IS the
        // union is a 500 under `#[MapRequestPayload]`; the members it names are what an application
        // tries the payload against itself (README.symfony, "A body that is a union without a discriminator"):
        // `unionMemberList` below.

        $imports = array_values(array_unique($imports));
        sort($imports);

        return $this->emission->renderPhpTemplate(templateName: 'dto.symfony.php.twig', context: [
            'namespace' => $namespace,
            'imports' => $imports,
            'className' => $className,
            'unionMemberList' => $this->parts->unionMemberListFor($className, $unionTypes, $discriminator, $namespace),
            'sourceEndpoint' => $this->view->endpointByClass()[$className] ?? null,
            'parameterSummary' => $this->view->parameterSummaryByClass()[$className] ?? null,
            'sourceSpecLink' => $this->placement->resolveSpecLink($className),
            'sourceRelated' => $this->view->relatedByClass()[$className] ?? null,
            'extends' => null,
            'params' => [],
            'interpreterTraitUse' => '',
            'validationConstsBlock' => '',
            'validationMethodsBlock' => '',
            'implementedInterfaces' => [],
            'unionMembers' => $memberNames === []
                ? null
                : implode(separator: '|', array: array_map(
                    callback: fn(string $member): string => $this->emission->formatClassNameForNamespace($member, $namespace),
                    array: $memberNames,
                )),
            'interfaceExtends' => $interfaceExtends,
            'interfaceGetters' => $interfaceGetters,
            'discriminatorMap' => $discriminatorMap,
        ]);
    }

    /**
     * The members of a discriminated interface: the schemas its OWN mapping names, in schema order.
     *
     * Not `discriminatorMembers()` alone: that asks each schema for its one base, and a schema two
     * discriminated unions share (`ShapeA` and `ShapeB` both `oneOf: [Circle, Square]`) has none, so
     * the interface had no members, rendered as a class and failed on variables only a class has.
     *
     * @param array{propertyName: string, mapping: array<array-key, string>}|null $discriminator
     * @return array<int, string>
     */
    private function symfonyDiscriminatedMembers(string $className, ?array $discriminator): array
    {
        $mapped = $discriminator === null ? [] : array_values($discriminator['mapping']);
        $members = [];
        foreach (array_keys($this->view->dtoSchemas()) as $candidate) {
            if ($candidate !== $className && in_array($candidate, $mapped, true)) {
                $members[] = $candidate;
            }
        }

        return $members !== [] ? $members : $this->parts->discriminatorMembers($className);
    }

    /**
     * An object schema with a discriminator mapping to OTHER schemas — the variants `allOf` it. In
     * runtime mode it is a parent class; here it is an interface with `#[DiscriminatorMap]`. A base
     * that maps a value to itself is a concrete type of its own and stays a class.
     */
    private function isSymfonyAllOfDiscriminatorBase(string $className): bool
    {
        // yii3 shares the interface lookup, but keeps the base a class of its own.
        return $this->config->mode === GenerateDtoCommand::ATTRIBUTE_MODE_SYMFONY && $this->parts->isAllOfDiscriminatorBase($className);
    }

    /**
     * The object-wide keywords a class built from `allOf: [$ref Parent]` inherits from the parent — see
     * `symfonyAllOfParentObjectKeywords()`.
     *
     * @var array<int, string>
     */
    private const array SYMFONY_INHERITED_OBJECT_KEYWORDS = [
        'minProperties',
        'maxProperties',
        'dependentRequired',
        'dependentSchemas',
        'propertyNames',
        'patternProperties',
        'not',
        'if',
        'then',
        'else',
    ];

    /**
     * What a scalar member beside a discriminated union may say and still be typed as the bare scalar in
     * `array<Shape|string>` (`symfonyDiscriminatedUnionItemType()`): its own keywords stay the callback's.
     *
     * @var list<string>
     */
    private const array SYMFONY_BUILT_UNION_SCALAR_KEYWORDS = [
        'type',
        'minLength',
        'maxLength',
        'pattern',
        'format',
        'enum',
        'const',
        'title',
        'description',
    ];

    /**
     * @param SchemaProperty $property
     * @return SymfonyParam
     */
    private function resolveSymfonyParam(array $property, string $namespace, bool $underADateContext = false, bool $writesHeldTag = false): array
    {
        ['phpType' => $phpType, 'docType' => $docType] = $this->symfonyParamTypes(property: $property, namespace: $namespace);

        // NOT `$property['required']`: a readOnly property is required of a RESPONSE only. Emitted
        // as a required constructor parameter it made the class undeserializable outright —
        // `MissingConstructorArgumentsException` for any payload that omitted the server-owned field,
        // under every combination of serialization groups.
        $required = $this->unions->propertyIsRequiredOnInput($property);

        // An optional property is nullable with a default (null unless the schema declares one).
        // It is NOT a constructor parameter: the serializer fills it through the setter, and the
        // setter is what records that the payload carried the key — see the class docblock. A query
        // list is the one exception — see `$queryList` below.
        // `nullable` on the property also covers "optional", which is what the runtime mode needs;
        // here only the schema's own word counts, since an optional property WITH a default never
        // holds null unless the schema allows it — `?Kind $kind = Kind::A` invited a null the
        // document rejects.
        $schemaNullable = $property['schemaNullable'] ?? $property['nullable'];

        [
            'defaultLiteral' => $defaultLiteral,
            'temporalDefault' => $temporalDefault,
            'factoryDefault' => $factoryDefault,
            'hasDefault' => $hasDefault,
        ] = $this->symfonyParamDefaults(property: $property, phpType: $phpType, required: $required);
        $declaredNullable = $schemaNullable || (!$required && !$hasDefault);
        $declaredType = $this->details->composePhpTypeHint($phpType, $declaredNullable);
        // An optional property whose null is a VALUE: the schema lets it be null, or it has no type.
        $nullIsAValue = $schemaNullable || ($phpType === 'mixed' && !$this->symfonyUntypedValueRefusesNull($property));

        [
            'inputType' => $inputType,
            'nullRefusedByCallback' => $nullRefusedByCallback,
            'untypedRequiredObject' => $untypedRequiredObject,
            'emptyQueryIsAbsent' => $emptyQueryIsAbsent,
            'queryScalar' => $queryScalar,
        ] = $this->symfonyParamInput(
            property: $property,
            phpType: $phpType,
            required: $required,
            schemaNullable: $schemaNullable,
            defaultLiteral: $defaultLiteral,
        );
        [
            'queryReader' => $queryReader,
            'inputDocType' => $inputDocType,
            'factoryDocType' => $factoryDocType,
            'assignedValue' => $assignedValue,
        ] = $this->symfonyParamQueryReading(
            property: $property,
            docType: $docType,
            required: $required,
            schemaNullable: $schemaNullable,
            declaredNullable: $declaredNullable,
        );

        [
            'constructorType' => $constructorType,
            'constructorDocType' => $constructorDocType,
            'constructorValue' => $constructorValue,
            'queryList' => $queryList,
            'queryBoolText' => $queryBoolText,
        ] = $this->symfonyParamConstructor(
            property: $property,
            namespace: $namespace,
            phpType: $phpType,
            required: $required,
            schemaNullable: $schemaNullable,
            untypedRequiredObject: $untypedRequiredObject,
            queryScalar: $queryScalar,
            declaredType: $declaredType,
            inputDocType: $inputDocType,
            queryReader: $queryReader,
            assignedValue: $assignedValue,
        );

        // A map is a PHP array to the serializer, and the empty one encodes as `[]`: `{"widths": {}}` came
        // back `{"widths": []}`. A property held as a generated class is the serializer's own object, and
        // `PRESERVE_EMPTY_OBJECTS` is the caller's choice there (README.support-matrix).
        $wireShape = array_key_exists(PhpEmission::shortClassName(ltrim($property['type'], '?')), $this->view->dtoSchemas())
            ? null
            : $this->parts->emptyObjectWireShape(type: $property['type'], constraints: $property['constraints'] ?? []);

        return [
            'declaredType' => $declaredType,
            'docType' => $docType !== null ? $this->details->composePhpTypeHint($docType, $declaredNullable) : null,
            'name' => $property['name'],
            'required' => $required,
            'serializedName' => $property['name'] !== $property['openApiName'] ? $property['openApiName'] : null,
            'default' => $defaultLiteral,
            'attributes' => $this->resolveSymfonyAttributes($property),
            'docDescription' => $this->parts->resolveDocDescription($property),
            'getter' => 'get' . ucfirst($property['name']),
            // A temporal property is a DateTimeImmutable to the code that reads it, and the string
            // the schema asks for on the wire: `format: date` must not grow a time part, and a
            // date-time must keep the sub-second precision the payload had. Symfony's
            // DateTimeNormalizer has one fixed pattern and can express neither, so the property hands
            // the serializer a callback of the DTO's own through #[Context].
            'temporalFormatter' => $this->symfonyTemporalFormatter($property),
            'wireShape' => $wireShape,
            'temporalDefault' => $temporalDefault,
            'inputType' => $required ? $declaredType : $inputType,
            'nullRefusedByCallback' => $nullRefusedByCallback,
            // A required property that may be null takes an UNTYPED constructor parameter. For a typed
            // nullable one the serializer passes null when the key is missing, so `{}` came in as
            // `{"score": null}`; without a type it reports the key missing at its path instead, and still
            // reads the value by the property's type. The docblock keeps the type for every other caller.
            'constructorType' => $constructorType,
            'constructorDocType' => $constructorDocType,
            'queryReader' => $queryReader,
            'queryList' => $queryList !== null,
            'queryBoolText' => $queryBoolText,
            'enumReader' => $queryList['enumReader'] ?? null,
            'inputDocType' => $inputDocType,
            'assignedValue' => $assignedValue,
            'constructorValue' => $constructorValue,
            'setter' => 'set' . ucfirst($property['name']),
            'emptyQueryIsAbsent' => $emptyQueryIsAbsent,
            // A query scalar's docblock is its description alone: the serializer reads `@var` before the
            // setter's or the constructor's type, and those say how `?x=` reads.
            'queryScalarDoc' => $queryScalar && $docType === null,
            'providedFlag' => $property['name'] . 'Provided',
            'providedGetter' => 'is' . ucfirst($property['name']) . 'Provided',
            // Symfony's PropertyNormalizer writes the private property by reflection and never calls
            // the setter, so the flag alone missed every key it filled. The property starts at a known
            // value — null, the schema default, or the temporal default the constructor builds — and
            // one that differs from it was written by someone, the setter or a normalizer.
            'presenceFallback' => $this->symfonyPresenceFallback(
                name: $property['name'],
                phpType: $phpType,
                defaultLiteral: $defaultLiteral,
                temporalDefault: $temporalDefault,
            ),
            ...$this->symfonyParamFactoryArgument(
                required: $required,
                schemaNullable: $schemaNullable,
                declaredType: $declaredType,
                defaultLiteral: $defaultLiteral,
                temporalDefault: $temporalDefault,
            ),
            'factoryDefault' => $factoryDefault,
            'factoryDocType' => $factoryDocType,
            'contextAttribute' => $this->symfonyParamContextAttribute(
                property: $property,
                underADateContext: $underADateContext,
                nullIsAValue: $nullIsAValue,
                declaredNullable: $declaredNullable,
                wireShape: $wireShape,
                writesHeldTag: $writesHeldTag,
            ),
            'writesHeldTag' => $writesHeldTag,
        ];
    }

    /**
     * How `create()` takes the property: an optional one as nullable. Where the schema lets the property
     * be null, the argument is written as passed — `null` included — and its default is the property's
     * own, so leaving it out keeps the schema default. Anywhere else null means "not set": the setter
     * refuses it, or (an untyped property) the schema never said null is a value — `{}`, `false` and
     * `not: true` alike, where writing null for every argument left out made the DTO `create()` built
     * invalid.
     *
     * @return array{factoryType: string, factoryWritesNull: bool, factoryOptionalDefault: string}
     */
    private function symfonyParamFactoryArgument(
        bool $required,
        bool $schemaNullable,
        string $declaredType,
        string $defaultLiteral,
        ?string $temporalDefault,
    ): array {
        return [
            'factoryType' => $required ? $declaredType : $this->details->composePhpTypeHint(ltrim($declaredType, '?'), true),
            'factoryWritesNull' => !$required && $schemaNullable,
            'factoryOptionalDefault' => match (true) {
                !$required && $schemaNullable && $temporalDefault !== null => ' = ' . $temporalDefault,
                !$required && $schemaNullable && $defaultLiteral !== '' => $defaultLiteral,
                default => ' = null',
            },
        ];
    }

    /**
     * The property's `#[Context]`. Symfony writes every property it can read; whether a null belongs in
     * the output is set per property, since a parent's context reaches its children. Null on an optional
     * property the schema does not let be null can only mean "never set", so it is dropped; a nullable
     * one keeps its null even under a parent, or a global, that skips them.
     *
     * @param SchemaProperty $property
     * @param bool $nullIsAValue the schema lets the property be null, or it has no type
     */
    private function symfonyParamContextAttribute(
        array $property,
        bool $underADateContext,
        bool $nullIsAValue,
        bool $declaredNullable,
        ?string $wireShape,
        bool $writesHeldTag,
    ): ?string {
        return $this->symfonyContextAttribute(
            name: $property['name'],
            writesHeldTag: $writesHeldTag,
            skipNullValues: $nullIsAValue ? false : ($declaredNullable ? true : null),
            temporalFormatter: $this->symfonyTemporalFormatter($property),
            writesEmptyObjects: $wireShape !== null,
            strictDate: $this->symfonyDateParsedStrictly($property),
            freeDate: $underADateContext
                && !$this->symfonyDateParsedStrictly($property)
                && str_contains($property['type'], 'DateTimeImmutable'),
            refuseExtraAttributes: $this->parts->unionClassBesideScalars($property['type']) !== null
                && $this->parts->unionHasArrayMember($property['type']),
            holdsGeneratedObjects: $this->symfonyHoldsGeneratedObjects($property['type']),
        );
    }

    /**
     * The parameter's PHP type as the namespace spells it, and the docblock type a generic one needs.
     *
     * @param SchemaProperty $property
     * @return array{phpType: string, docType: ?string}
     */
    private function symfonyParamTypes(array $property, string $namespace): array
    {
        $phpType = $property['type'];
        $docType = null;

        if (str_contains($phpType, '<')) {
            $docType = $this->emission->formatDocblockTypeForNamespace($phpType, $namespace);
            // A list beside other members (`array<Shape>|int`, see `symfonyWithUnionListsTyped()`)
            // keeps them natively; a list alone is `array`, its nullability the schema's below.
            // Unique: `array|…|array<string, mixed>` folds to one `array`, which PHP refuses to name twice.
            $nativeMembers = array_values(array_unique(array_map(
                callback: static fn(string $member): string => str_contains($member, '<') ? 'array' : $member,
                array: $this->details->topLevelTypeMembers(ltrim($phpType, '?')),
            )));
            $phpType = count($nativeMembers) > 1
                ? $this->emission->formatPhpTypeForNamespace(implode('|', $nativeMembers), $namespace)
                : 'array';
        } else {
            $phpType = $this->emission->formatPhpTypeForNamespace($phpType, $namespace);
        }

        return ['phpType' => $phpType, 'docType' => $docType];
    }

    /**
     * Where the schema's default goes: the property initialiser, the constructor body (a temporal one), or
     * `create()` (a required property's). An optional property without one starts as null.
     *
     * @param SchemaProperty $property
     * @return array{defaultLiteral: string, temporalDefault: ?string, factoryDefault: string, hasDefault: bool}
     */
    private function symfonyParamDefaults(array $property, string $phpType, bool $required): array
    {
        $default = $property['default'] ?? null;
        // A temporal default is `new DateTimeImmutable(...)`, and PHP forbids `new` in a PROPERTY
        // initialiser — which is what an optional property here is, since the serializer fills it
        // through the setter rather than the constructor. The constructor BODY is the one place that
        // can hold the expression, so the property is left uninitialised and assigned there. The PHP
        // type decides, as it does for `renderDefaultValue()`: a date-time beside a null spelled as a
        // `oneOf` / `anyOf` carries its format as `unionTemporalFormats`, not `temporalFormat`, and its
        // `new` landed in the initialiser — "New expressions are not supported in this context".
        $temporalDefault = null;
        $defaultLiteral = '';
        if (!$required && $default !== null) {
            $rendered = $this->details->renderDefaultValue($default, $phpType, $property['type']);
            if (PhpEmission::shortClassName(ltrim($phpType, '?')) === 'DateTimeImmutable') {
                $expression = ltrim($rendered, ' =');
                $temporalDefault = $expression === '' ? null : $expression;
            } else {
                $defaultLiteral = $rendered;
            }
        }
        // A REQUIRED property's default lives in `create()` only. The constructor is what the
        // serializer calls, and a default there would let a request that omits the field through
        // without an error; the factory is what code building a response calls, and it is where
        // the default saves the caller from repeating it. PHP allows `new` in a parameter default,
        // so a temporal default needs no special case here.
        $factoryDefault = '';
        if ($required && $default !== null) {
            $factoryDefault = $this->details->renderDefaultValue($default, $phpType, $property['type']);
        }

        // Without a usable default an optional property starts as null, so its type must admit it.
        $hasDefault = $defaultLiteral !== '' || $temporalDefault !== null;
        if (!$required && !$hasDefault) {
            $defaultLiteral = ' = null';
        }

        return [
            'defaultLiteral' => $defaultLiteral,
            'temporalDefault' => $temporalDefault,
            'factoryDefault' => $factoryDefault,
            'hasDefault' => $hasDefault,
        ];
    }

    /**
     * What a caller — the serializer included — may hand the setter, and how a null or an empty query value
     * reaches it.
     *
     * @param SchemaProperty $property
     * @return array{inputType: string, nullRefusedByCallback: bool, untypedRequiredObject: bool, emptyQueryIsAbsent: bool, queryScalar: bool}
     */
    private function symfonyParamInput(array $property, string $phpType, bool $required, bool $schemaNullable, string $defaultLiteral): array
    {
        // `#[MapQueryString]` casts a single query value to the declared scalar, but leaves the items
        // of a list as the strings the URL carried, so `?ids[]=1` reached the property as `['1']` and
        // failed its own item check. The DTO reads such a list through a method of its own, the way
        // `filter_var` does for `#[MapQueryParameter]`; an item that does not read as the type stays a
        // string, for validation to report at its index.
        // What a caller — the serializer included — may hand in: null only where the schema allows it.
        // The property of an optional field is nullable for the "never set" state alone; a setter that
        // took null as well let `{"limit": null}` and `?limit=` through as "not given" (the serializer
        // turns an empty query value into null for a nullable type). A non-nullable setter makes the
        // serializer refuse both at the field's path.
        $inputType = $this->details->composePhpTypeHint($phpType, $schemaNullable);
        // A generated object class is the exception: given `null` for it, the serializer does not
        // refuse — it denormalizes the null into an EMPTY object, `new Inner()`, and the typed
        // parameter takes it, so `{"inner": null}` passed as `{"inner": {}}` (refused only by accident,
        // where the class requires a property). The parameter admits the null instead, so it arrives
        // as itself: an optional setter stores it, and the interpreter refuses it at the field's path
        // (`nullRefusedByCallback`); a required constructor parameter is untyped — a nullable type
        // would turn a missing key into null — and assigning null to the property refuses it.
        // Only a class whose schema PINS `object`: an untyped one (`{properties: …}` with no `type`)
        // admits every value, null included, and keeps the old reading.
        $nullRefusedByCallback = false;
        $untypedRequiredObject = false;
        // Through `allOf` too: `allOf: [{type: object, properties: …}]` builds a class whose own schema
        // names no `type`, and `{"lemur": null}` passed as an empty object.
        $targetPinsObject = $this->symfonySchemaPinsObject($this->view->dtoSchemas()[ltrim($property['type'], '?\\')] ?? []);
        // A union with a class member (`string|Leaf`) is read the same way: the serializer turned the
        // null into `new Leaf()` — the optional case only, a required union keeps its typed parameter.
        $unionClass = $this->parts->unionClassBesideScalars($property['type']);
        $unionTargetPinsObject = $unionClass !== null && $this->symfonySchemaPinsObject($this->view->dtoSchemas()[$unionClass] ?? []);
        if (!$schemaNullable && !$required && $defaultLiteral === ' = null' && $unionTargetPinsObject) {
            $inputType = $this->details->composePhpTypeHint($phpType, true);
            $nullRefusedByCallback = true;
        }
        if (!$schemaNullable && $targetPinsObject) {
            if ($required) {
                // A class whose constructor requires an argument cannot be built from that null —
                // `(array) null` lacks the argument — so the serializer refuses it at the class's
                // own field, and the parameter keeps its type: an absent key is then reported with
                // the class's name, not `of type unknown`.
                $untypedRequiredObject = !$this->symfonyClassConstructorRequiresAnArgument($property['type']);
            } elseif ($defaultLiteral === ' = null') {
                $inputType = $this->details->composePhpTypeHint($phpType, true);
                $nullRefusedByCallback = true;
            }
        }
        // `?tint=` — the empty value of an optional query parameter the empty text is no value of (an enum, a
        // number, a boolean, a date) — is a parameter not sent (5.3.2), as in every mode. The serializer
        // reads a query value as CSV, where an empty string is null for a nullable type: the setter takes
        // null, and null leaves the parameter unset. Only a query class, which holds no JSON body: there
        // `{"limit": null}` stays refused. Only where `allowEmptyValue` is not stated.
        // Not a boolean: Symfony reads one with `FILTER_BOOL`, where `""` is false and `x` is null, so a
        // nullable setter would take an invalid `?flag=x` as not sent (README.support-matrix).
        $emptyQueryIsAbsent = ltrim($phpType, '?') !== 'bool' && !$required && DtoParts::emptyQueryValueIsNotSent($property);
        // A query cannot send null: a nullable type only let the serializer read `?x=` — and, for a boolean,
        // an invalid `?flag=x` — as null, past `allowEmptyValue: false` and a required parameter alike. A
        // query scalar takes its type as is, unless the empty value is a parameter not sent (5.3.3).
        $queryScalar = ($property['inQuery'] ?? false) === true && !str_starts_with(ltrim($phpType, '?'), 'array') && ltrim($phpType, '?') !== 'mixed';
        if ($emptyQueryIsAbsent) {
            $inputType = $this->details->composePhpTypeHint($phpType, true);
        } elseif ($queryScalar && !$nullRefusedByCallback) {
            $inputType = $this->details->composePhpTypeHint(ltrim($phpType, '?'), false);
        }

        return [
            'inputType' => $inputType,
            'nullRefusedByCallback' => $nullRefusedByCallback,
            'untypedRequiredObject' => $untypedRequiredObject,
            'emptyQueryIsAbsent' => $emptyQueryIsAbsent,
            'queryScalar' => $queryScalar,
        ];
    }

    /**
     * How a query or path list of numbers or booleans is read from the URL's strings: the DTO's own reader,
     * and the docblock types loosened to the text the serializer hands over.
     *
     * @param SchemaProperty $property
     * @return array{queryReader: ?string, inputDocType: ?string, factoryDocType: ?string, assignedValue: string}
     */
    private function symfonyParamQueryReading(array $property, ?string $docType, bool $required, bool $schemaNullable, bool $declaredNullable): array
    {
        $queryReader = null;
        $inputDocType = $docType !== null ? $this->details->composePhpTypeHint($docType, $schemaNullable) : null;
        $factoryDocType = $docType !== null ? $this->details->composePhpTypeHint($docType, $required ? $declaredNullable : true) : null;
        if (
            (($property['inQuery'] ?? false) === true || ($property['inPath'] ?? false) === true)
            && preg_match('/^array<\??(int|float|bool)(\|null)?>$/', $property['type'], $itemMatch) === 1
        ) {
            $queryReader = 'readOpenApiQuery' . ucfirst($itemMatch[1]) . 's';
            $itemPattern = '/\b' . $itemMatch[1] . '\b/';
            $loosened = $itemMatch[1] === 'bool' ? 'bool|string' : $itemMatch[1] . '|numeric-string';
            $inputDocType = $inputDocType === null ? null : (string)preg_replace($itemPattern, $loosened, $inputDocType, 1);
            $factoryDocType = $factoryDocType === null ? null : (string)preg_replace($itemPattern, $loosened, $factoryDocType, 1);
        }
        $assignedValue = '$' . $property['name'];
        if ($queryReader !== null) {
            $assignedValue = $schemaNullable
                ? sprintf('$%1$s === null ? null : self::%2$s($%1$s)', $property['name'], $queryReader)
                : sprintf('self::%s($%s)', $queryReader, $property['name']);
        }

        return [
            'queryReader' => $queryReader,
            'inputDocType' => $inputDocType,
            'factoryDocType' => $factoryDocType,
            'assignedValue' => $assignedValue,
        ];
    }

    /**
     * The constructor parameter: its type, its docblock type and the value the constructor assigns — a
     * query list split, an optional query boolean read from the URL's text.
     *
     * @param SchemaProperty $property
     * @return array{constructorType: string, constructorDocType: ?string, constructorValue: string, queryList: array{delimiter: ?string, enumReader: ?string, enumClass: ?string, docType: string}|null, queryBoolText: bool}
     */
    private function symfonyParamConstructor(
        array $property,
        string $namespace,
        string $phpType,
        bool $required,
        bool $schemaNullable,
        bool $untypedRequiredObject,
        bool $queryScalar,
        string $declaredType,
        ?string $inputDocType,
        ?string $queryReader,
        string $assignedValue,
    ): array {
        // A query list as the spec's `style` sends it — `?ids=1,22` — reaches the DTO as one string.
        // The serializer reads a setter by the PROPERTY's type, a list, and refuses the string before
        // the setter runs; a constructor parameter it reads by the parameter's own type once that
        // admits a type the property does not. So a query list is a constructor parameter of
        // `array|string`, optional ones included, and the DTO splits the string itself.
        $queryList = $schemaNullable ? null : $this->symfonyQueryList($property, $namespace);
        // A required parameter whose type admits null is left untyped: the serializer fills a missing
        // argument of a nullable TYPE with null, and only an untyped one is reported missing. `mixed`
        // admits null as well — `required: [a]` with `a: {}` took `{}` as `a: null` (JSON-Schema-Test-Suite,
        // dynamicRef.json, "incorrect extended schema").
        $untypedRequired = $required && ($schemaNullable || $phpType === 'mixed');
        $constructorType = $untypedRequired || $untypedRequiredObject ? '' : $declaredType;
        if ($required && $queryScalar) {
            $constructorType = $this->details->composePhpTypeHint(ltrim($phpType, '?'), false);
        }
        $constructorDocType = $untypedRequired || $untypedRequiredObject ? ($inputDocType ?? $declaredType) : $inputDocType;
        if ($required && $queryScalar) {
            // The serializer reads the docblock first: a `?bool` there read `?flag=x` as null, then false.
            $constructorDocType = $inputDocType === null ? null : (string)preg_replace('/^\?/', '', $inputDocType);
        }
        // An optional query boolean is a constructor parameter of `?string`, read by the DTO itself (5.3.5).
        // The serializer reads a boolean by the Symfony version it is: 7.4.6 refused `?flag=` as "must be
        // bool", a later 7.4 reads `?flag=` as false and, through a nullable type, `?flag=x` as not sent.
        // A string parameter takes the URL's text as it came in every version, and the DTO answers: the
        // empty text is a parameter not sent, the words runtime reads are the boolean, and anything else
        // is kept for its callback to refuse at the field. So is a list (`?flag[]=true`, 5.3.6): typed `?string`,
        // the serializer refused it with "should be of type null|string", naming no boolean.
        $queryBoolText = !$required
            && ltrim($phpType, '?') === 'bool'
            && DtoParts::emptyQueryValueIsNotSent($property);
        if ($queryBoolText) {
            $constructorType = 'array|string|null';
            $constructorDocType = null;
        }
        $constructorValue = $assignedValue;
        if ($queryList !== null) {
            $constructorType = $required ? 'array|string' : 'array|string|null';
            $constructorDocType = $queryList['docType'] . ($required ? '|string' : '|string|null');
            $constructorValue = sprintf(
                'self::readOpenApiQueryList($%s, %s)',
                $property['name'],
                $queryList['delimiter'] === null ? 'null' : var_export($queryList['delimiter'], true),
            );
            if ($queryReader !== null) {
                $constructorValue = sprintf('self::%s(%s)', $queryReader, $constructorValue);
            } elseif ($queryList['enumReader'] !== null) {
                $constructorValue = sprintf('self::%s(%s::class, %s)', $queryList['enumReader'], $queryList['enumClass'], $constructorValue);
            }
        }

        return [
            'constructorType' => $constructorType,
            'constructorDocType' => $constructorDocType,
            'constructorValue' => $constructorValue,
            'queryList' => $queryList,
            'queryBoolText' => $queryBoolText,
        ];
    }

    /**
     * Whether a property's PHP type names a generated class anywhere — itself, a list or map of it, a
     * union member — so that an object of ours is what the serializer writes there.
     */
    private function symfonyHoldsGeneratedObjects(string $type): bool
    {
        preg_match_all('/[A-Za-z_\\\][A-Za-z0-9_\\\]*/', $type, $matches);
        foreach ($matches[0] as $name) {
            if (array_key_exists(PhpEmission::shortClassName(ltrim($name, '\\')), $this->view->dtoSchemas())) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the generated class a property holds takes at least one constructor argument without a
     * default — a property required on input, nullable or not. `null` for such a class cannot become
     * an empty object: the serializer misses the argument and reports it at the class's field. A union
     * or a discriminated base is an interface here and answers no.
     */
    private function symfonyClassConstructorRequiresAnArgument(string $type): bool
    {
        $class = PhpEmission::shortClassName(ltrim($type, '?'));
        $definition = $this->view->dtoSchemas()[$class] ?? null;
        if (
            !is_array($definition)
            || array_key_exists('oneOf', $definition)
            || array_key_exists('anyOf', $definition)
            || array_key_exists('discriminator', $definition)
            || $this->isSymfonyAllOfDiscriminatorBase($class)
        ) {
            return false;
        }
        foreach ($this->parts->flattenedProperties($class, []) as $property) {
            if ($this->unions->propertyIsRequiredOnInput($property)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a class schema admits objects only: its own `type` is `object` (or a list of it without
     * `null`), or one `allOf` part — every part must hold — pins it so. A part `nullable: true` pins nothing.
     * A `$ref` part pins what the component it names pins: `Teal: {allOf: [{$ref: Ochre}]}` extends an
     * object, and unread, the setter took `2.5`, `"x"` and `null` as an empty Teal.
     *
     * @param array<mixed> $schema
     */
    private function symfonySchemaPinsObject(array $schema, int $depth = 0): bool
    {
        // The class's own `nullable` is the property's to answer (`$schemaNullable`), as before.
        if ($depth > 0 && $this->schemaClassifier->honoursNullable($schema)) {
            return false;
        }
        $type = $schema['type'] ?? null;
        if ($type === 'object' || (is_array($type) && in_array('object', $type, true) && !in_array('null', $type, true))) {
            return true;
        }
        $allOf = $schema['allOf'] ?? null;
        if ($type !== null || !is_array($allOf) || $depth > 8) {
            return false;
        }
        foreach ($allOf as $part) {
            if (is_array($part) && is_string($part['$ref'] ?? null) && SchemaBranches::isAnnotatedReference($this->schemaClassifier, $part)) {
                $part = $this->registry->localComponentDefinition($part['$ref']) ?? [];
            }
            if (is_array($part) && $this->symfonySchemaPinsObject($part, $depth + 1)) {
                return true;
            }
        }

        return false;
    }

    /**
     * An untyped (`mixed`) property admits null unless its schema pins the value: `{}` takes null like
     * anything else, so its null is kept on the way out, but `const: zed` does not — and a property
     * never set was written as `"c": null`, a response its own schema refuses. Only the keywords that
     * settle it alone are read; anything subtler keeps the null, as before.
     *
     * @param SchemaProperty $property
     */
    private function symfonyUntypedValueRefusesNull(array $property): bool
    {
        $constraints = is_array($property['constraints'] ?? null) ? $property['constraints'] : [];
        if (array_key_exists('const', $constraints)) {
            return $constraints['const'] !== null;
        }
        if (is_array($constraints['enum'] ?? null)) {
            return !in_array(null, $constraints['enum'], true);
        }
        $type = $constraints['type'] ?? null;
        if (is_string($type)) {
            return $type !== 'null' && ($constraints['nullable'] ?? null) !== true;
        }
        if (is_array($type) && $type !== []) {
            return !in_array('null', $type, true) && ($constraints['nullable'] ?? null) !== true;
        }

        return false;
    }

    /**
     * The local `create()` builds the DTO in. Its parameters are the property names, so the local
     * takes the first camelCase name none of them uses.
     *
     * @param array<int, array{name: string}> $params
     */
    private function symfonyFactoryLocalName(array $params): string
    {
        $taken = array_column($params, 'name');
        $candidate = 'dto';
        $suffix = 1;
        while (in_array($candidate, $taken, true)) {
            $candidate = 'builtDto' . ($suffix === 1 ? '' : $suffix);
            $suffix++;
        }

        return $candidate;
    }

    /**
     * How a query or path list of scalars or enum cases arrives as one string, or null for anything
     * else: the delimiter its `style` joins the items with — null for `form` exploded, which sends one
     * item per key, so a lone string is a list of one — the enum it holds, and the type the constructor
     * takes. A path list is `simple`, comma-joined; `label` and `matrix` are left to the bracket form.
     *
     * @param SchemaProperty $property
     * @return array{delimiter: ?string, enumReader: ?string, enumClass: ?string, docType: string}|null
     */
    private function symfonyQueryList(array $property, string $namespace): ?array
    {
        if (
            (($property['inQuery'] ?? false) !== true && ($property['inPath'] ?? false) !== true)
            || preg_match('/^array<(\?)?([A-Za-z_\\\][\w\\\]*)(\|null)?>$/', $property['type'], $itemMatch) !== 1
        ) {
            return null;
        }

        $style = $property['parameterStyle'] ?? 'form';
        $explode = $property['parameterExplode'] ?? $style === 'form';
        $delimiter = match ($style) {
            'form' => $explode ? null : ',',
            'spaceDelimited' => ' ',
            'pipeDelimited' => '|',
            'simple' => ',',
            default => false,
        };
        if ($delimiter === false) {
            return null;
        }

        $itemType = $itemMatch[2];
        $enumReader = null;
        $enumClass = null;
        $itemDocType = match ($itemType) {
            'int', 'float' => $itemType . '|numeric-string',
            'bool' => 'bool|string',
            'string' => 'string',
            default => null,
        };
        if ($itemDocType === null) {
            $enum = $this->view->enumSchemas()[PhpEmission::shortClassName($itemType)] ?? null;
            if ($enum === null) {
                return null;
            }
            $enumClass = $this->emission->formatPhpTypeForNamespace($itemType, $namespace);
            $enumReader = $enum['type'] === 'int' ? 'readOpenApiQueryIntEnums' : 'readOpenApiQueryEnums';
            $itemDocType = $enumClass . '|string';
        }
        $itemNullable = $itemMatch[1] === '?' || ($itemMatch[3] ?? '') === '|null';

        return [
            'delimiter' => $delimiter,
            'enumReader' => $enumReader,
            'enumClass' => $enumClass,
            'docType' => 'array<' . $itemDocType . ($itemNullable ? '|null' : '') . '>',
        ];
    }

    /**
     * The one #[Context] a property carries, or null when it needs none: its own null policy and,
     * for a date, the DTO's formatter as the serializer callback.
     *
     * A `format: date` is also READ with the one pattern it allows (`!Y-m-d`). Without it the
     * DateTimeNormalizer hands the string to `new DateTimeImmutable()`, which takes any phrase PHP
     * understands: `"x"` became today, `"tomorrow"` and a full date-time passed. The context reaches the
     * items of a list and the values of a map through the ArrayDenormalizer. A calendar date that rolls
     * over (`2026-02-30`) still parses (README.support-matrix).
     *
     * A union of `array` and one generated class (`array|Lime`) also refuses extra attributes while it
     * is read: the serializer tries the class first, and the object normalizer takes ANY PHP array, so
     * every JSON list became an empty class — an invalid list accepted, a valid one losing its items.
     * With extra attributes refused a list fails the class (its keys `0`, `1`, … are none of the
     * class's) and falls through to the `array` member; the interpreter then judges what the member
     * holds. A JSON object with an undeclared key takes the same way, and an empty `[]` still becomes
     * the class (README.support-matrix, the EMPTY JSON array row).
     */
    private function symfonyContextAttribute(
        string $name,
        bool $writesHeldTag,
        ?bool $skipNullValues,
        ?string $temporalFormatter,
        bool $writesEmptyObjects,
        bool $strictDate,
        bool $freeDate,
        bool $refuseExtraAttributes,
        bool $holdsGeneratedObjects,
    ): ?string {
        $entries = [];
        if ($skipNullValues !== null) {
            $entries[] = '\Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer::SKIP_NULL_VALUES => ' . ($skipNullValues ? 'true' : 'false');
        }
        // One callback per property: a map's own writes its values through the date formatter as well.
        $callback = $writesEmptyObjects ? 'writeOpenApiObjects' : $temporalFormatter;
        // A discriminator tag is a string or an enum: no other callback writes it.
        if ($writesHeldTag) {
            $callback = 'writeOpenApiTag';
        }
        if ($callback !== null) {
            $entries[] = sprintf(
                '\Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer::CALLBACKS => [%s => [self::class, %s]]',
                var_export($name, true),
                var_export($callback, true),
            );
        }
        // The callback hands back an empty `ArrayObject`, which the serializer keeps only with this set.
        // A generated object with nothing to write leaves as `[]` without it too; the context reaches
        // the object below — an item of a list, a value of a map, a union member — and everything
        // beneath it, so a nested empty DTO is written `{}`.
        if ($writesEmptyObjects || $holdsGeneratedObjects) {
            $entries[] = '\Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer::PRESERVE_EMPTY_OBJECTS => true';
        }
        $denormalizationEntries = [];
        if ($strictDate) {
            $denormalizationEntries[] = "\\Symfony\\Component\\Serializer\\Normalizer\\DateTimeNormalizer::FORMAT_KEY => '!Y-m-d'";
        }
        // Under a parent's strict date context a date-time is read freely again: no pattern is PHP's
        // own parser, as everywhere else in this mode.
        if ($freeDate) {
            $denormalizationEntries[] = '\Symfony\Component\Serializer\Normalizer\DateTimeNormalizer::FORMAT_KEY => null';
        }
        if ($refuseExtraAttributes) {
            $denormalizationEntries[] = '\Symfony\Component\Serializer\Normalizer\AbstractNormalizer::ALLOW_EXTRA_ATTRIBUTES => false';
        }
        $denormalization = $denormalizationEntries === [] ? null : implode(",\n            ", $denormalizationEntries);

        if ($entries === [] && $denormalization === null) {
            return null;
        }
        if ($callback === null && $denormalization === null) {
            return '#[\Symfony\Component\Serializer\Attribute\Context(normalizationContext: [' . implode(', ', $entries) . '])]';
        }

        if ($denormalization === null) {
            // With a callback the line runs long; one entry per line, as php-cs-fixer would lay it out.
            return "#[\\Symfony\\Component\\Serializer\\Attribute\\Context(normalizationContext: [\n        " . implode(",\n        ", $entries) . ",\n    ])]";
        }

        $arguments = [];
        if ($entries !== []) {
            $arguments[] = "normalizationContext: [\n            " . implode(",\n            ", $entries) . ",\n        ]";
        }
        $arguments[] = "denormalizationContext: [\n            " . $denormalization . ",\n        ]";

        return "#[\\Symfony\\Component\\Serializer\\Attribute\\Context(\n        " . implode(",\n        ", $arguments) . ",\n    )]";
    }

    /**
     * The static formatter a date property hands the serializer, or null when it holds no dates.
     *
     * @param SchemaProperty $property
     */
    private function symfonyTemporalFormatter(array $property): ?string
    {
        $format = null;
        if ($this->symfonyPropertyIsTemporalScalar($property)) {
            $format = $property['temporalFormat'] ?? null;
        } elseif ($this->parts->propertyHasTemporalItems($property)) {
            $format = $property['itemsTemporalFormat'] ?? null;
        } elseif (in_array('DateTimeImmutable', array_map(PhpEmission::shortClassName(...), $this->unions->unionMembersBesideNull($property['type'])), true)) {
            // A date beside other members — `DateTimeImmutable|Shade`, `int|DateTimeImmutable` — went out
            // as the serializer's RFC 3339 timestamp, `2024-01-02T00:00:00+00:00` for a `format: date`.
            // The formatter passes every other value through.
            $unionFormats = $property['unionTemporalFormats'] ?? [];
            $format = match ($unionFormats) {
                ['date'] => 'Y-m-d',
                ['date-time'] => 'c',
                default => null,
            };
        }
        if (!is_string($format)) {
            return null;
        }

        return $format === 'Y-m-d' ? 'formatOpenApiDate' : 'formatOpenApiDateTime';
    }

    /**
     * Whether a `format: date` property is read with its one pattern (see `symfonyContextAttribute()`).
     * Beside a plain `array`, a backed enum or a generated class it is: without it `+1 day`, `now` and
     * `@0` passed `DateTimeImmutable|array`, `Level|DateTimeImmutable` and `DateTimeImmutable|Shade`.
     * The context reaches the class's own properties too, so every class reachable from such a
     * property hands its other temporal properties the free parse back (`symfonyClassesUnderADateContext()`).
     *
     * @param SchemaProperty $property
     */
    private function symfonyDateParsedStrictly(array $property): bool
    {
        if ($this->symfonyTemporalFormatter($property) !== 'formatOpenApiDate') {
            return false;
        }
        if ($this->symfonyPropertyIsTemporalScalar($property) || $this->parts->propertyHasTemporalItems($property)) {
            return true;
        }
        foreach ($this->unions->unionMembersBesideNull($property['type']) as $member) {
            if (
                PhpEmission::shortClassName($member) !== 'DateTimeImmutable'
                && !in_array($member, ['int', 'float', 'string', 'bool', 'true', 'false', 'array'], true)
                && !array_key_exists(PhpEmission::shortClassName($member), $this->view->enumSchemas())
                && !array_key_exists(PhpEmission::shortClassName($member), $this->view->dtoSchemas())
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * Per class, the names a property elsewhere requires of the value it holds as that class and the
     * class declares no property for: `hood: {allOf: [$ref Hood], required: [fin]}` gives Hood `fin`.
     *
     * The serializer hydrates declared attributes only and leaves any other key behind before a
     * validator runs, so the enclosing class's callback read Hood's payload view, found no `fin` and
     * refused the payload that sent it. Each such name gets a setter on Hood
     * (`symfonyReceivedUndeclaredSetters()`), which keeps the value for the payload view — the runtime
     * DTO keeps the same key among its received undeclared keys.
     *
     * The use sites are read off the class's OWN document as written, every time, and those of this run
     * are added only for a class no other run writes. A class of a `--ref`ed document lives in a place two
     * runs write, and the referring run builds none of that document's classes but the ones it reaches:
     * counted over the run, the two runs gave it different setters and the last one decided the file. The
     * referring document's own use site of such a class is therefore not kept — the run warns, and
     * README.cli (the `--ref` section) states it.
     *
     * @return array<string, list<string>>
     */
    private function symfonyReceivedUndeclaredNames(): array
    {
        if ($this->symfonyReceivedUndeclaredNames !== null) {
            return $this->symfonyReceivedUndeclaredNames;
        }
        $names = [];
        foreach (array_keys($this->view->dtoSchemas()) as $className) {
            // The class's own `then` / `dependentRequired` / … read off its own schema: the same in every run.
            // And the tag of a union that names a class declaring no tag property: the union's check reads it off
            // the built member, which held no `kind` — `{"kind": "mole", "dig": 1}` was refused as tagless.
            $own = array_values(array_unique([
                ...$this->symfonyUseSiteNamesInOwnDocument($className),
                ...$this->parts->undeclaredNamesReadByOwnConditions($className),
                ...array_diff($this->symfonyMappedTags($className), array_column($this->types->getSchemaProperties($className), 'openApiName')),
            ]));
            if ($own !== []) {
                $names[$className] = $own;
            }
        }
        foreach (array_keys($this->view->dtoSchemas()) as $className) {
            foreach ($this->types->getSchemaProperties($className) as $property) {
                $heldType = ltrim($property['type'], '?');
                if (str_contains($heldType, '|')) {
                    continue;
                }
                $required = $this->parts->undeclaredRequiredNamesOfHeldClass(heldType: $heldType, constraints: $property['constraints'] ?? []);
                if ($required === []) {
                    continue;
                }
                $heldClass = PhpEmission::shortClassName($heldType);
                if (!$this->placement->isGeneratedIntoASharedPlace($heldClass)) {
                    $names[$heldClass] = array_values(array_unique([...$names[$heldClass] ?? [], ...$required]));

                    continue;
                }
                $dropped = array_values(array_diff($required, $names[$heldClass] ?? []));
                if ($dropped !== []) {
                    $this->warnSymfonyReceivedKeysOfSharedClass(
                        className: $className,
                        property: $property['openApiName'],
                        heldClass: $heldClass,
                        dropped: $dropped,
                    );
                }
            }
        }

        return $this->symfonyReceivedUndeclaredNames = $names;
    }

    /**
     * The names `symfonyReceivedUndeclaredNames()` gives a class from its own document: every node of it
     * that names the class (`$ref`, or an `allOf` member that is one) beside a `required` the class does
     * not declare, wherever it sits — a property, an item, a request body. Each run reads the same text,
     * so each writes the class the same way.
     *
     * @return list<string>
     */
    private function symfonyUseSiteNamesInOwnDocument(string $className): array
    {
        $document = $this->shapes->getSchemaSourceFile($className) ?? $this->view->rootSpecFile() ?? '';
        $openApi = $this->view->preparedDocuments()[$document] ?? null;
        if (!is_array($openApi)) {
            return [];
        }
        $names = [];
        $pending = [$openApi];
        while ($pending !== []) {
            $node = array_pop($pending);
            if ($this->symfonyNodeNamesClass(node: $node, className: $className)) {
                $names = [...$names, ...$this->parts->undeclaredRequiredNamesOfHeldClass(heldType: $className, constraints: $node)];
            }
            // Reversed onto the stack, so the document is read in its own order.
            foreach (array_reverse($node) as $child) {
                if (is_array($child)) {
                    $pending[] = $child;
                }
            }
        }

        return array_values(array_unique($names));
    }

    /**
     * @param array<array-key, mixed> $node
     */
    private function symfonyNodeNamesClass(array $node, string $className): bool
    {
        // A node declaring properties of its own beside the reference is a class of its own, which
        // extends the referenced one and holds its keys itself.
        if (!is_array($node['required'] ?? null) || array_key_exists('properties', $node)) {
            return false;
        }
        $references = [$node['$ref'] ?? null];
        foreach (is_array($node['allOf'] ?? null) ? $node['allOf'] : [] as $member) {
            if (is_array($member) && array_key_exists('properties', $member)) {
                return false;
            }
            $references[] = is_array($member) ? $member['$ref'] ?? null : null;
        }
        $prefix = '#/components/schemas/';
        foreach ($references as $reference) {
            if (
                is_string($reference)
                && str_starts_with($reference, $prefix)
                && SchemaNames::schemaClassName(substr($reference, strlen($prefix))) === $className
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<string> $dropped
     */
    private function warnSymfonyReceivedKeysOfSharedClass(string $className, string $property, string $heldClass, array $dropped): void
    {
        $warning = sprintf(
            '%s.%s requires %s of %s, a class of %s that %s does not declare: the class is shared, and is '
                . 'written as its own document reads it, so symfony mode does not keep %s and refuses a payload '
                . 'that sends it. Declare %s on %s, or require it where %s uses the class.',
            $className,
            $property,
            implode(', ', $dropped),
            $heldClass,
            basename((string)$this->shapes->getSchemaSourceFile($heldClass)),
            $heldClass,
            count($dropped) === 1 ? 'it' : 'them',
            count($dropped) === 1 ? 'it' : 'them',
            $heldClass,
            basename((string)$this->shapes->getSchemaSourceFile($heldClass)),
        );
        $this->symfonyClassWarnings[] = $warning;
    }

    /**
     * The setters `symfonyReceivedUndeclaredNames()` asks of a class, wire name => method name, and the
     * property they write. A setter is an attribute of the class to the serializer; its
     * `#[SerializedName]` maps the wire name onto it, and having no getter it is never written out. Each
     * name is picked clear of the class's own properties, their presence flags and of one another.
     *
     * @param array<int, array{name: string, providedFlag: string}> $params
     * @return array{property: string, setters: array<string, string>, writeGroup: bool}|null
     */
    private function symfonyReceivedUndeclaredSetters(string $className, array $params): ?array
    {
        $names = $this->symfonyReceivedUndeclaredNames()[$className] ?? [];
        if ($names === []) {
            return null;
        }
        $taken = [];
        foreach ($params as $param) {
            $taken[strtolower($param['name'])] = true;
            $taken[strtolower($param['providedFlag'])] = true;
        }
        $property = $this->symfonyFreeAttributeName(candidate: 'receivedUndeclaredKeys', taken: $taken);
        $taken[strtolower($property)] = true;
        $setters = [];
        foreach ($names as $name) {
            $attribute = $this->symfonyFreeAttributeName(candidate: 'received' . ucfirst($this->shapes->normalizePropertyName($name)), taken: $taken);
            $taken[strtolower($attribute)] = true;
            $setters[$name] = 'set' . ucfirst($attribute);
        }

        // Under serialization groups an attribute outside the `write` group is not denormalized at all.
        return ['property' => $property, 'setters' => $setters, 'writeGroup' => $this->serializationGroupsRequired];
    }

    /**
     * @param array<string, true> $taken lower-cased
     */
    private function symfonyFreeAttributeName(string $candidate, array $taken): string
    {
        $name = $candidate;
        $suffix = 2;
        while (array_key_exists(strtolower($name), $taken)) {
            $name = $candidate . $suffix;
            $suffix++;
        }

        return $name;
    }

    /**
     * The generated classes a strict `format: date` context can reach: every class reachable — through
     * its properties, or a union interface through its members — from a date property held beside a
     * generated class (`DateTimeImmutable|Shade`, see `symfonyDateParsedStrictly()`). The serializer
     * hands a property's denormalization context down to what it builds, so a `date-time` there would
     * be read as `!Y-m-d`; their temporal properties reset the pattern (`symfonyContextAttribute()`).
     *
     * @return array<string, true>
     */
    private function symfonyClassesUnderADateContext(): array
    {
        if ($this->symfonyClassesUnderADateContext !== null) {
            return $this->symfonyClassesUnderADateContext;
        }
        $reached = [];
        foreach (array_keys($this->view->dtoSchemas()) as $className) {
            foreach ($this->types->getSchemaProperties($className) as $property) {
                if (
                    !$this->symfonyDateParsedStrictly($property)
                    || $this->symfonyPropertyIsTemporalScalar($property)
                    || $this->parts->propertyHasTemporalItems($property)
                ) {
                    continue;
                }
                foreach ($this->generatedClassNamesInType($property['type']) as $referenced) {
                    $this->symfonyCollectReachableClasses(className: $referenced, reached: $reached);
                }
            }
        }

        return $this->symfonyClassesUnderADateContext = $reached;
    }

    /**
     * @param array<string, true> $reached
     */
    private function symfonyCollectReachableClasses(string $className, array &$reached): void
    {
        if (array_key_exists($className, $reached) || !array_key_exists($className, $this->view->dtoSchemas())) {
            return;
        }
        $reached[$className] = true;
        foreach ([...$this->unionMembersOf($className), ...$this->decisions->symfonyUnionRefMembers($className)] as $member) {
            $this->symfonyCollectReachableClasses(className: $member, reached: $reached);
        }
        foreach ($this->types->getSchemaProperties($className) as $property) {
            foreach ($this->generatedClassNamesInType($property['type']) as $referenced) {
                $this->symfonyCollectReachableClasses(className: $referenced, reached: $reached);
            }
        }
    }

    /**
     * Whether this property is a temporal SCALAR — the one shape whose default cannot be written as
     * a property initialiser.
     *
     * @param SchemaProperty $property
     */
    private function symfonyPropertyIsTemporalScalar(array $property): bool
    {
        return is_string($property['temporalFormat'] ?? null)
            && PhpEmission::shortClassName(ltrim($property['type'], '?')) === 'DateTimeImmutable';
    }

    /**
     * Maps OpenAPI constraints to Symfony Validator attribute lines. Covers the common scalar,
     * string, numeric and array constraints plus cascade validation. Complex schema keywords that
     * need cross-field logic are handled by the class-level callback block emitted separately.
     *
     * @param SchemaProperty $property
     * @return array<int, string>
     */
    private function resolveSymfonyAttributes(array $property): array
    {
        // A keyword the property's type does not pin is the callback's, which applies it to its own
        // type only — see `shouldForceRootCallbackForProperty()`.
        $constraints = $this->decisions->symfonyAttributeConstraints($property);
        $attributes = [];

        // A schema with no `type` admits null like any other JSON value — the runtime rule since
        // 2.15.49. What else it asserts (`enum`, `const`, `not`) the callback still judges.
        $untyped = $property['type'] === 'mixed'
            && !array_key_exists('type', $constraints)
            && !array_key_exists('nullable', $constraints);
        // Only where the PHP type itself admits null: on `string $name` the serializer fails on the
        // type before the validator runs, and a hand-built DTO cannot hold null there at all, so the
        // assertion never fired.
        $typeAdmitsNull = $property['type'] === 'mixed'
            || str_starts_with($property['type'], '?')
            || in_array('null', explode('|', $property['type']), true);
        // A `type` list naming null (`[integer, object, null]`) admits it as well, where the PHP type fell back
        // to `mixed` and the property's own `nullable` was never set: `{"b": null}` was refused (5.3.4).
        $constraintsAdmitNull = ($constraints['nullable'] ?? false) === true;
        if ($this->unions->propertyIsRequiredOnInput($property) && !$property['nullable'] && !$constraintsAdmitNull && !$untyped && $typeAdmitsNull) {
            $attributes[] = '#[Assert\NotNull]';
        }

        // OpenAPI allowEmptyValue (query parameters only). Symfony binds the query string itself,
        // so an explicit `false` can only be honoured as a constraint on the bound value: NotBlank
        // rejects "" while still accepting "0" and " ". `true` and a silent spec add nothing.
        // Not on a boolean: `NotBlank` takes false for blank, so `?flag=0` was refused, and Symfony reads
        // `?flag=` as false before any constraint runs anyway (README.support-matrix).
        if (($property['inQuery'] ?? false) === true && ($property['allowEmptyValue'] ?? null) === false && ltrim($property['type'], '?') !== 'bool') {
            $attributes[] = '#[Assert\NotBlank(allowNull: true)]';
        }

        // Scalar/value-level constraints (Length, Range, Regex, EqualTo, format-based, ...).
        if (!$this->decisions->shouldSkipSymfonyScalarAttributesForProperty($property)) {
            foreach ($this->decisions->scalarConstraintSpecs($constraints) as $spec) {
                $attributes[] = $spec['args'] === ''
                    ? '#[Assert\\' . $spec['name'] . ']'
                    : '#[Assert\\' . $spec['name'] . '(' . $spec['args'] . ')]';
            }
        }

        $finiteGuard = $this->symfonyFiniteGuard(property: $property, constraints: $constraints);
        if ($finiteGuard !== null) {
            $attributes[] = $finiteGuard;
        }

        // Array/map size — minItems/maxItems (lists) and minProperties/maxProperties (inline maps)
        // both count elements of the backing PHP array, so they share a single Count attribute.
        $count = [];
        $countMin = $constraints['minItems'] ?? null;
        $countMax = $constraints['maxItems'] ?? null;
        if (!$this->decisions->shouldCallbackValidateObjectPropertyBounds($property)) {
            $countMin ??= $constraints['minProperties'] ?? null;
            $countMax ??= $constraints['maxProperties'] ?? null;
        }
        // A JSON OBJECT for a `type: array` property: the serializer hands `{"zz": 1}` over as the PHP
        // array `['zz' => 1]`, which an `array` parameter holds and the callback, that leaves `type`
        // to the PHP type, never questioned — the one mode accepting it. Its keys still say what it was.
        if ($this->symfonySchemaIsAList($constraints, $property['type'])) {
            $attributes[] = "#[Assert\\Type('list')]";
        }

        $countMin = $this->decisions->symfonyIntegralCount($countMin);
        $countMax = $this->decisions->symfonyIntegralCount($countMax);
        if ($countMin !== null) {
            $count[] = 'min: ' . $countMin;
        }
        if ($countMax !== null) {
            $count[] = 'max: ' . $countMax;
        }
        // The callback took them where the property's unsent value breaks them — see
        // `symfonyDefaultBreaksItsKeywords()`; the attribute would refuse `{}`.
        if ($count !== [] && !$this->decisions->symfonyDefaultBreaksItsKeywords($property)) {
            $attributes[] = '#[Assert\Count(' . implode(', ', $count) . ')]';
        }

        // Typed map values (additionalProperties: { schema }) of an enum, a date or a DTO: every value
        // is that class, which nothing but `Assert\Type` can say. Any other value gets no attribute,
        // for the reason the list items below give: the callback owns its `type` — it reads `42.0` as
        // the integer JSON Schema 2020-12 §6.1.1 calls it, where `Assert\Type('int')` refuses it — so
        // it owns the value's bounds as well, or `{"a":"x"}` against `maximum: 10` is reported twice.
        $mapValueTypeExpression = $this->symfonyPreferredTypeForMapValue($property['type']);
        if (is_array($constraints['additionalProperties'] ?? null) && $mapValueTypeExpression !== null) {
            $attributes[] = '#[Assert\All([new Assert\Type(' . $mapValueTypeExpression . ')])]';
        }

        // anyOf — the value must satisfy at least one branch. Where no `Assert\AtLeastOneOf` spells it,
        // the callback owns it — see `shouldForceRootCallbackForProperty()`.
        $atLeastOneOf = $this->decisions->symfonyAtLeastOneOf(property: $property, constraints: $constraints);
        if ($atLeastOneOf !== null) {
            $attributes[] = $atLeastOneOf;
        }

        // Per-item constraints for arrays of enums and dates (array of DTOs cascades via Valid instead).
        // A SCALAR item gets none: the callback owns its `type`, and an `Assert\Range` beside it asked
        // `"x"` about its bound as well — measured, `?ids[]=x` against `minimum: 1` came back as both
        // `field "ids"[0] must be of type integer.` and `This value should be a valid number.` The
        // callback checks a bound only on a value of the bound's type, so it owns the bounds too.
        // A query list of enum cases is read by the DTO, not the serializer, so an item that names no
        // case reaches validation as the string it was. Where the item constraints carry the `enum`,
        // the callback reports it, and `Assert\Type` beside it would say the same thing twice; where
        // they do not, `Assert\Type` is the only check the item gets.
        $items = $constraints['items'] ?? null;
        $queryEnumList = ($this->symfonyQueryList($property, '')['enumClass'] ?? null) !== null;
        if ((is_array($items) || $queryEnumList) && !$this->decisions->symfonyPropertyCascades($property)) {
            $itemTypeExpression = $this->symfonyPreferredTypeForArrayItem($property['type']);
            if ($itemTypeExpression !== null && !($queryEnumList && is_array($items) && array_key_exists('enum', $items))) {
                $attributes[] = '#[Assert\All([new Assert\Type(' . $itemTypeExpression . ')])]';
            }
        }

        // Serialization groups. `read` is the response direction, `write` the request one, so a
        // readOnly field is only in `read` and a writeOnly field only in `write`. Marking just
        // those two would be worse than useless: the moment a group is passed in the serializer
        // context, every UNMARKED attribute disappears, so the plain fields have to be in both
        // groups. Only emitted when the document uses one of the keywords at all.
        if ($this->serializationGroupsRequired) {
            $readable = ($property['writeOnly'] ?? false) !== true;
            $writable = ($property['readOnly'] ?? false) !== true;

            if (!$readable && !$writable) {
                // readOnly and writeOnly together is a contradiction; runtime mode drops such a
                // field in both directions, and #[Ignore] is the exact equivalent here.
                $attributes[] = '#[\Symfony\Component\Serializer\Attribute\Ignore]';
            } else {
                $groups = [];
                if ($readable) {
                    $groups[] = "'read'";
                }
                if ($writable) {
                    $groups[] = "'write'";
                }
                $attributes[] = '#[\Symfony\Component\Serializer\Attribute\Groups([' . implode(', ', $groups) . '])]';
            }
        }

        if ($this->decisions->symfonyPropertyCascades($property)) {
            $attributes[] = '#[Assert\Valid]';
        }

        if (
            $this->symfonyPreferredTypeForArrayItem(ltrim($property['type'], '?')) !== null
            || $mapValueTypeExpression !== null
            || ($this->decisions->symfonyPropertyCascades($property) && $this->decisions->symfonyTypeIsContainer($property))
        ) {
            $this->symfonyItemsTypedInPhpdoc = true;
        }

        return $attributes;
    }

    /**
     * `list<Tone>` and `array<Line>` exist only in the phpdoc, and Symfony reads a phpdoc type through
     * `PhpStanExtractor` or `PhpDocExtractor` — which `framework.property_info` registers only when
     * their packages are installed as production dependencies (`ContainerBuilder::willBeAvailable()`).
     * Without one, an enum item stays the string it was and its `Assert\Type` refuses it, and a DTO
     * item stays an array `Assert\Valid` has nothing to cascade into. A class the generator's own
     * process cannot load says the application cannot either; phpstan's phar is prefixed and does
     * not count.
     *
     * @return list<string>
     */
    private function missingPhpdocTypeExtractorWarnings(): array
    {
        if (!$this->symfonyItemsTypedInPhpdoc) {
            return [];
        }
        $classExists = $this->config->classExists;
        $phpDocExtractor = $classExists('phpDocumentor\Reflection\DocBlockFactoryInterface');
        $phpStanExtractor = $classExists('PHPStan\PhpDocParser\Parser\PhpDocParser')
            && $classExists('phpDocumentor\Reflection\Types\ContextFactory');
        if ($phpDocExtractor || $phpStanExtractor) {
            return [];
        }

        return ['The generated DTOs declare list items of an enum, a date or a DTO in phpdoc only '
            . '(PHP has no generics), and no phpdoc type extractor can load, so the Symfony serializer leaves those '
            . 'items as strings and arrays: an enum item fails its Assert\Type, a DTO item is never validated. '
            . 'Install symfony/serializer-pack (composer require serializer); or, without the pack, put '
            . 'phpstan/phpdoc-parser + phpdocumentor/type-resolver (or phpdocumentor/reflection-docblock) in "require" '
            . '(not "require-dev") — see "Serializer wiring the generated DTOs rely on" in README.symfony.md.'];
    }

    /**
     * A JSON number past the float range (`1e400`) decodes to INF, which the serializer hands to a
     * `float` property and no JSON encoder writes back. Only a bound on each side refuses it there, so a
     * property short of one gets a finite `Range` for the missing side alone, which leaves the messages
     * of its own bounds as they were. A `multipleOf` carries the guard already, in its `Sequentially`.
     * List items and map values are the callback's, whose `number` type check asks `is_finite()`.
     *
     * @param SchemaProperty $property
     * @param array<string, mixed> $constraints
     */
    private function symfonyFiniteGuard(array $property, array $constraints): ?string
    {
        $members = array_diff(explode('|', ltrim($property['type'], '?')), ['null']);
        if (!in_array('float', $members, true) || array_diff($members, ['int', 'float']) !== []) {
            return null;
        }

        $range = [];
        if (!$this->decisions->shouldSkipSymfonyScalarAttributesForProperty($property)) {
            if (is_int($constraints['multipleOf'] ?? null) || is_float($constraints['multipleOf'] ?? null)) {
                return null;
            }
            $isNumber = static fn(mixed $bound): bool => is_int($bound) || is_float($bound);
            if (!$isNumber($constraints['minimum'] ?? null) && !$isNumber($constraints['exclusiveMinimum'] ?? null)) {
                $range[] = 'min: -\PHP_FLOAT_MAX';
            }
            if (!$isNumber($constraints['maximum'] ?? null) && !$isNumber($constraints['exclusiveMaximum'] ?? null)) {
                $range[] = 'max: \PHP_FLOAT_MAX';
            }
        } else {
            $range = ['min: -\PHP_FLOAT_MAX', 'max: \PHP_FLOAT_MAX'];
        }

        return $range === [] ? null : '#[Assert\Range(' . implode(', ', $range) . ')]';
    }

    private function symfonyPreferredTypeForArrayItem(string $propertyType): ?string
    {
        if (preg_match('/^array<(.+)>$/', $propertyType, $matches) !== 1) {
            return null;
        }

        $itemType = ltrim(trim($matches[1]), '?');
        if ($itemType === '' || $itemType === 'mixed') {
            return null;
        }

        $short = PhpEmission::shortClassName($itemType);
        if (array_key_exists($short, $this->view->enumSchemas()) || $itemType === 'DateTimeImmutable') {
            return $short . '::class';
        }

        return null;
    }

    private function symfonyPreferredTypeForMapValue(string $propertyType): ?string
    {
        if (preg_match('/^array<string,\s*(.+)>$/', $propertyType, $matches) !== 1) {
            return null;
        }

        $valueType = ltrim(trim($matches[1]), '?');
        if ($valueType === '' || $valueType === 'mixed') {
            return null;
        }

        $short = PhpEmission::shortClassName($valueType);
        if (
            array_key_exists($short, $this->view->enumSchemas())
            || array_key_exists($short, $this->view->dtoSchemas())
            || $valueType === 'DateTimeImmutable'
        ) {
            return $short . '::class';
        }

        return null;
    }

    /**
     * The cascade `Assert\Valid` cannot give a `string|Alpha` property, as a callback of its own: it
     * validates the object such a property holds, at the property's path, exactly where the attribute
     * would have reported it.
     *
     * @param array<int, SchemaProperty> $properties
     */
    private function renderSymfonyScalarUnionCascade(array $properties): string
    {
        $lines = [];
        foreach ($properties as $property) {
            if (!$this->decisions->symfonyScalarUnionCascades($property)) {
                continue;
            }
            $name = $property['name'];
            // A list member (`array<Shape>|int`) is cascaded into the same way: the validator walks
            // the objects of an array it is given.
            $holdsList = false;
            foreach ($this->details->topLevelTypeMembers(ltrim($property['type'], '?')) as $member) {
                $holdsList = $holdsList || str_starts_with($member, 'array<');
            }
            $lines[] = $holdsList
                ? sprintf('        if (is_object($this->%1$s) || is_array($this->%1$s)) {', $name)
                : sprintf('        if (is_object($this->%s)) {', $name);
            $lines[] = sprintf("            \$context->getValidator()->inContext(\$context)->atPath('%s')->validate(\$this->%s, null, \$context->getGroup());", $name, $name);
            $lines[] = '        }';
        }
        if ($lines === []) {
            return '';
        }

        $body = implode("\n", $lines);

        return <<<PHP

    /**
     * Cascades into the object a property holds beside a scalar member of its type. `#[Assert\\Valid]`
     * would do it, but Symfony throws when that attribute meets the scalar instead.
     */
    #[Assert\\Callback]
    private function validateOpenApiUnionMembers(\\Symfony\\Component\\Validator\\Context\\ExecutionContextInterface \$context): void
    {
{$body}
    }

PHP;
    }

    /**
     * Whether the schema is `type: array` (null aside) on a property the PHP type holds as an array.
     *
     * @param array<string, mixed> $constraints
     */
    private function symfonySchemaIsAList(array $constraints, string $phpType): bool
    {
        $arrayType = ltrim($phpType, '?');

        return $this->shapes->soleTypeBesidesNull($constraints['type'] ?? null) === 'array'
            && ($arrayType === 'array' || str_starts_with($arrayType, 'array<'));
    }
}
