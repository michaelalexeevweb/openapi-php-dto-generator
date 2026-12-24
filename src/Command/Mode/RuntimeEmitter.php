<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Command\Mode;

use OpenapiPhpDtoGenerator\Command\Emit\DtoParts;
use OpenapiPhpDtoGenerator\Command\Emit\PhpEmission;
use OpenapiPhpDtoGenerator\Command\Emit\SchemaInterpreterRenderer;
use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Command\Generation\GenerationConfig;
use OpenapiPhpDtoGenerator\Command\Generation\RenderedClass;
use OpenapiPhpDtoGenerator\Command\Generation\SchemaRegistryView;
use OpenapiPhpDtoGenerator\Command\Schema\ConstraintExtractor;
use OpenapiPhpDtoGenerator\Command\Schema\NestedContainerValidation;
use OpenapiPhpDtoGenerator\Command\Schema\PropertyDetails;
use OpenapiPhpDtoGenerator\Command\Schema\SchemaBranches;
use OpenapiPhpDtoGenerator\Command\Schema\SchemaPlacement;
use OpenapiPhpDtoGenerator\Command\Schema\SchemaShapes;
use OpenapiPhpDtoGenerator\Command\Schema\TypeResolver;
use OpenapiPhpDtoGenerator\Command\Schema\WireSchema;
use OpenapiPhpDtoGenerator\Schema\SchemaClassifier;
use OpenapiPhpDtoGenerator\Service\DtoServiceSupport;
use RuntimeException;

/**
 * Runtime mode: DTOs implementing `GeneratedDtoInterface`, with the constraint, normalization and
 * presence-tracking metadata this library's own services read. No generated traits: the services are
 * the runtime.
 *
 * Made per run with the run's config, state and services (`DtoGenerator::beginRun()`).
 *
 * @phpstan-import-type SchemaProperty from GenerateDtoCommand
 * @phpstan-import-type SchemaMetadata from GenerateDtoCommand
 * @phpstan-type RuntimeConstructorParam array{
 *   type: string,
 *   name: string,
 *   defaultValue: string,
 *   isArray: bool,
 *   isPromoted: bool,
 *   docType: ?string,
 *   description: ?string,
 *   example: ?string,
 *   constraintsLine: ?string,
 *   shouldDocument: bool,
 *   tracksArgPresence: bool,
 *   presenceFlagName: string,
 *   usesUnsetSentinel: bool,
 *   presenceFromArgsOnly: bool
 * }
 * @phpstan-type RuntimeMethodProperty array{
 *     name: string,
 *     openApiName: string,
 *     nameSuffix: string,
 *     methodName: string,
 *     returnType: string,
 *     hasGuard: bool,
 *     docDescriptionLines: array<int, string>,
 *     docReturnType: ?string,
 *     expectedFormat: ?string,
 *     returnKind: string,
 *     phpDateFormat: ?string,
 *     isNullableTemporal: bool,
 *     temporalArrayNullable: bool,
 *     requiredLiteral: string,
 *     location: string,
 *     locationMethodName: ?string,
 *     presenceFlagName: string,
 *     presenceAlwaysTrue: bool,
 *     isMap: bool,
 *     arraysAreObjects: bool,
 *     mayHoldJsonObjectAsList: bool,
 *     hasArrayAdder: bool,
 *     arrayAdderMethodName: string,
 *     arrayAdderItemType: string,
 *     nullableArray: bool,
 *     usesUnsetSentinel: bool,
 *     getterUsesSentinel: bool,
 *     hasWireFormatter: bool,
 *     wireMethodName: string,
 *     wireReturnType: string,
 *     wireDocReturnType: ?string,
 *     unsetFallback: string,
 *     writeOnly: bool,
 *     isParameter: bool,
 * }
 *
 * @internal
 */
final class RuntimeEmitter implements ModeEmitter
{
    /**
     * The styles the deserializer reads a parameter by: OpenAPI's — 3.0 and 3.1 define seven, 3.2 adds
     * `cookie` for `in: cookie` — plus `json` (a `content` parameter or a JSON multipart part) and
     * `querystring` (OAS 3.2 `in: querystring`), which the generator sets.
     *
     * @var list<string>
     */
    private const array RUNTIME_PARAMETER_STYLES = [
        'form', 'simple', 'matrix', 'label', 'spaceDelimited', 'pipeDelimited', 'deepObject', 'cookie', 'json', 'querystring',
    ];

    public function __construct(
        private readonly GenerationConfig $config,
        private readonly SchemaRegistryView $view,
        private readonly SchemaPlacement $placement,
        private readonly PhpEmission $emission,
        private readonly SchemaShapes $shapes,
        private readonly NestedContainerValidation $nested,
        private readonly ConstraintExtractor $constraints,
        private readonly PropertyDetails $details,
        private readonly TypeResolver $types,
        private readonly SchemaClassifier $schemaClassifier,
        private readonly SchemaInterpreterRenderer $interpreter,
        private readonly DtoParts $parts,
        private readonly WireSchema $wire,
    ) {
        // A class that reaches itself is written once, as its wire schema, and pointed at where a decoded
        // array is judged by it (5.3.12): unrolled, the levels past the bound were judged by their type alone.
        $this->nested->standRecursionMarker(fn(string $ref, array $schema): ?array => $this->recursionMarked(ref: $ref, schema: $schema));
    }

    /**
     * A schema holding a reference to a class that reaches itself, as the marker of that class's fold beside
     * the schema's own keywords — in this mode the class's wire schema (`foldsNamedByWireSchema()`). Null for
     * a reference to anything that carries none: a union component, a discriminated base, an alias.
     *
     * @param array<string, mixed> $schema
     * @return array<string, mixed>|null
     */
    private function recursionMarked(string $ref, array $schema): ?array
    {
        $className = $this->nested->nestedRefClassName($ref, $this->view->constraintSourceFile());
        if ($className === null || !$this->wire->isNamedByItsOwnSchema($className)) {
            return null;
        }
        $admitsNull = ($schema['nullable'] ?? false) === true || $this->schemaClassifier->componentAdmitsNull($this->view->dtoSchemas()[$className]);
        $beside = array_diff_key($schema, ['$ref' => true, 'nullable' => true, 'x-opg-nullable' => true]);

        return [...$beside, 'x-openapi-recurse' => $className, ...($admitsNull ? ['nullable' => true] : [])];
    }

    /**
     * Constraints with every fold marker (`x-openapi-recurse`) written as the reference the runtime validator
     * follows: `x-php-schema-of` the class, whose `getOpenApiSchema()` is the fold, stored once.
     */
    private function foldsNamedByWireSchema(mixed $constraints): mixed
    {
        if (!is_array($constraints)) {
            return $constraints;
        }
        $named = [];
        foreach ($constraints as $keyword => $value) {
            if ($keyword === 'x-openapi-recurse' && is_string($value)) {
                $named['x-php-schema-of'] = $this->wire->qualifiedNameOf($value);

                continue;
            }
            $named[$keyword] = $this->foldsNamedByWireSchema($value);
        }

        return $named;
    }

    /** The model's own answer: runtime DTOs read the branch as the model spells it. */
    public function unionRefBranchChecks(string $ref, string $qualifiedBranchClass, ?array $definition): ?array
    {
        return null;
    }

    public function beginRendering(): void
    {
    }

    public function renderDto(string $namespace, string $className, array $schemaMetadata): RenderedClass
    {
        return new RenderedClass(
            code: $this->renderRuntimeDtoClass($namespace, $className, $schemaMetadata),
            traits: [],
            warnings: [],
        );
    }

    public function companions(string $namespace, string $className): array
    {
        return [];
    }

    /** Never asked: a runtime DTO uses no generated trait. */
    public function renderTrait(string $traitName, string $namespace): string
    {
        throw new RuntimeException(sprintf('Mode %s has no %s trait.', GenerateDtoCommand::ATTRIBUTE_MODE_RUNTIME, $traitName === $this->interpreter->wireFormatTraitName() ? 'wire-format' : 'validation'));
    }

    public function endRendering(): array
    {
        return [];
    }

    /**
     * Builds the property → allowEmptyValue map emitted as getParameterAllowEmptyValue().
     *
     * Only parameters whose spec states the keyword are listed: `true` allows `?flag=`,
     * `false` forbids it, and an absent entry means the spec is silent (legacy behaviour).
     *
     * @param array<int, SchemaProperty> $properties
     * @return array<int, array{name: string, allowEmptyValue: bool}>
     */
    private function resolveParameterAllowEmptyValueAssignments(array $properties): array
    {
        $result = [];

        foreach ($properties as $property) {
            if (($property['inQuery'] ?? false) !== true) {
                continue;
            }

            $allowEmptyValue = $property['allowEmptyValue'] ?? null;
            if (!is_bool($allowEmptyValue)) {
                continue;
            }

            $result[] = [
                'name' => $property['name'],
                'allowEmptyValue' => $allowEmptyValue,
            ];
        }

        return $result;
    }

    /**
     * The constraints a property typed by this union interface carries — `oneOf` / `anyOf` of "is that
     * class" — as PHP source, for `OPENAPI_UNION_CONSTRAINTS`: `DtoDeserializer::deserialize($request,
     * Union::class)` has no owner to read them from, so a body that IS the union was "has no
     * constructor". Null where the union is nested in another one, or a member is a union itself — the
     * decision symfony and yii3 share for their `OPENAPI_UNION_MEMBERS` (`undiscriminatedUnionMemberList()`). A
     * member of two unions redeclares the constant (`redeclaresUnionConstraints`), since a class
     * inheriting it from two interfaces is a fatal error at load time.
     *
     * @param array<string> $unionTypes
     */
    private function runtimeUnionInterfaceConstraints(string $namespace, string $className, array $unionTypes): ?string
    {
        $memberList = $this->parts->undiscriminatedUnionMemberList($className, $unionTypes);
        if ($memberList === null) {
            return $this->runtimeUnionInterfaceBuildableMembers(namespace: $namespace, className: $className, unionTypes: $unionTypes);
        }
        $branches = [];
        foreach ($memberList['members'] as $member) {
            $branches[] = sprintf("['x-php-instanceof' => %s::class]", $this->emission->formatClassNameForNamespace($member, $namespace));
        }

        return sprintf("['%s' => [%s]]", $memberList['keyword'], implode(', ', $branches));
    }

    /**
     * Where `undiscriminatedUnionMemberList()` names no members — a union nested in this one, a member that
     * is a union itself — the classes the value can be BUILT as, flattened: every concrete class that
     * implements this interface or one nested in it, as an `anyOf` of "is that class". A body the class's
     * wire schema judged (`getOpenApiSchema()`) only needs a class to hold it; without one, the property
     * typed by this interface was "Unsupported type" for every value. Null for a discriminated union,
     * which builds by its mapping, and where no class implements it.
     *
     * @param array<string> $unionTypes
     */
    private function runtimeUnionInterfaceBuildableMembers(string $namespace, string $className, array $unionTypes): ?string
    {
        if (array_key_exists($className, $this->view->discriminatorSchemas())) {
            return null;
        }
        $interfaces = [$className];
        $members = [];
        for ($index = 0; $index < count($interfaces); $index++) {
            foreach ($this->view->unionInterfacesByClass() as $class => $implemented) {
                if (!in_array($interfaces[$index], $implemented, true) || in_array($class, $members, true)) {
                    continue;
                }
                $members[] = $class;
            }
            foreach ($unionTypes as $type) {
                $short = PhpEmission::shortClassName($type);
                if ($index === 0 && !in_array($short, $interfaces, true) && in_array($short, array_merge([], ...array_values($this->view->unionInterfacesByClass())), true)) {
                    $interfaces[] = $short;
                }
            }
        }
        $members = array_values(array_diff($members, $interfaces));
        if ($members === []) {
            return null;
        }
        $branches = array_map(
            callback: fn(string $member): string => sprintf("['x-php-instanceof' => %s::class]", $this->emission->formatClassNameForNamespace($member, $namespace)),
            array: $members,
        );

        return sprintf("['anyOf' => [%s]]", implode(', ', $branches));
    }

    /**
     * Renders a DTO in runtime mode: the class implements `GeneratedDtoInterface` and carries the
     * metadata this library's validator / normalizer / deserializer consume.
     *
     * @param SchemaMetadata $schemaMetadata
     */
    private function renderRuntimeDtoClass(string $namespace, string $className, array $schemaMetadata): string
    {
        $properties = $schemaMetadata['properties'];
        $extends = $schemaMetadata['extends'];
        $unionTypes = $schemaMetadata['unionTypes'];
        $discriminator = $schemaMetadata['discriminator'] ?? null;
        $isAbstract = $schemaMetadata['abstract'] ?? false;

        // A child (allOf/extends) class re-declares its parent's properties as constructor
        // parameters, so imports must cover their types too (e.g. an inherited DateTimeImmutable
        // param). Scan own + parent properties — the same parent set the constructor emits.
        $importScanProperties = $extends !== null
            ? array_merge($this->types->getParentProperties($extends), $properties)
            : $properties;

        $useStatements = $this->resolveRuntimeUseStatements(
            namespace: $namespace,
            className: $className,
            importScanProperties: $importScanProperties,
            extends: $extends,
            unionTypes: $unionTypes,
            discriminator: $discriminator,
        );

        if ($unionTypes !== []) {
            return $this->renderRuntimeUnionInterface(
                namespace: $namespace,
                className: $className,
                unionTypes: $unionTypes,
                useStatements: $useStatements,
            );
        }

        $classHead = $this->resolveRuntimeClassHead(
            namespace: $namespace,
            className: $className,
            extends: $extends,
            isAbstract: $isAbstract,
            useStatements: $useStatements,
        );

        $ownProperties = $this->details->deduplicatePropertiesByLastDefinition($properties);
        $parentProperties = $extends !== null
            ? $this->details->deduplicatePropertiesByLastDefinition($this->types->getParentProperties($extends))
            : [];

        $parentByName = $this->details->indexPropertiesByName($parentProperties);
        $ownByName = $this->details->indexPropertiesByName($ownProperties);

        $this->assertPropertyOverridesAreCompatible($className, $extends, $parentByName, $ownByName);

        $privateProperties = $this->resolveRuntimePrivateProperties(
            namespace: $namespace,
            ownProperties: $ownProperties,
            parentByName: $parentByName,
        );
        $constructorParams = $this->resolveRuntimeConstructorParams(
            namespace: $namespace,
            extends: $extends,
            ownProperties: $ownProperties,
            parentProperties: $parentProperties,
            ownByName: $ownByName,
            parentByName: $parentByName,
        );
        $constructorDocParams = array_values(
            array: array_filter(
                array: $constructorParams,
                callback: static fn(array $param): bool => $param['shouldDocument'],
            ),
        );

        $methodProperties = $this->resolveRuntimeMethodProperties(
            namespace: $namespace,
            ownProperties: $ownProperties,
            parentByName: $parentByName,
        );

        $discriminatorData = $discriminator !== null
            ? $this->resolveDiscriminatorRenderData($discriminator, $namespace)
            : null;

        $constraintContext = $this->runtimeConstraintContext(
            className: $className,
            extends: $extends,
            ownProperties: $ownProperties,
            parentByName: $parentByName,
        );
        $fastHydrator = $this->resolveFastHydratorPlan($ownProperties, $constructorParams, $extends, $discriminator);
        $parameterContext = $this->runtimeParameterContext($className, $ownProperties);

        $hydratorRefs = $this->resolveRuntimeHydratorRefs(
            namespace: $namespace,
            constructorParams: $constructorParams,
            hasFastHydrator: $fastHydrator !== null,
            useStatements: $useStatements,
        );

        return $this->emission->renderPhpTemplate(templateName: 'dto.php.twig', context: [
            'namespace' => $namespace,
            'imports' => $useStatements,
            'className' => $className,
            'classDeprecated' => $this->view->deprecatedByClass()[$className] ?? false,
            ...$this->runtimeSourceContext($className),
            'unionMembers' => null,
            // A member of two union interfaces — or of one, below a parent that may be a member of
            // another — would inherit `OPENAPI_UNION_CONSTRAINTS` twice, a fatal error at load. Its own
            // declaration overrides both; every interface keeps its own value.
            'redeclaresUnionConstraints' => count($this->view->unionInterfacesByClass()[$className] ?? []) > 1
                || (($this->view->unionInterfacesByClass()[$className] ?? []) !== [] && $extends !== null),
            'signature' => $classHead['signature'],
            'implementedInterfaces' => $classHead['implementedInterfaces'],
            'privateProperties' => $privateProperties,
            'constructorParams' => $constructorParams,
            'constructorDocParams' => $constructorDocParams,
            ...$this->runtimeConstructorBodyNames(
                extends: $extends,
                ownProperties: $ownProperties,
                parentProperties: $parentProperties,
                parentByName: $parentByName,
            ),
            'methodProperties' => $methodProperties,
            'discriminator' => $discriminatorData,
            'extends' => $extends,
            ...$constraintContext,
            'fastHydrator' => $fastHydrator,
            ...$this->runtimeWireContext($className, $importScanProperties),
            ...$hydratorRefs,
            'jsonExceptionRef' => $classHead['jsonExceptionRef'],
            ...$this->runtimeBodyNoteContext(
                methodProperties: $methodProperties,
                heldPrivately: $classHead['classModifiers'] === 'final ' && $extends === null,
            ),
            ...$parameterContext,
        ]);
    }

    /**
     * The properties the class declares itself; an inherited one stays its parent's.
     *
     * @param array<int, SchemaProperty> $ownProperties
     * @param array<string, SchemaProperty> $parentByName
     * @return list<array<string, mixed>>
     */
    private function resolveRuntimePrivateProperties(string $namespace, array $ownProperties, array $parentByName): array
    {
        $privateProperties = [];
        foreach ($ownProperties as $ownProperty) {
            if (array_key_exists($ownProperty['name'], $parentByName)) {
                continue;
            }

            $privateProperties[] = $this->resolvePropertyDeclarationData($ownProperty, $namespace);
        }

        return $privateProperties;
    }

    /**
     * What the constructor body names: the arguments it hands its parent, and the properties it
     * assigns itself.
     *
     * @param array<int, SchemaProperty> $ownProperties
     * @param array<int, SchemaProperty> $parentProperties
     * @param array<string, SchemaProperty> $parentByName
     * @return array{parentArgs: list<string>, assignments: list<string>}
     */
    private function runtimeConstructorBodyNames(?string $extends, array $ownProperties, array $parentProperties, array $parentByName): array
    {
        $parentArgs = [];
        if ($extends !== null && $parentProperties !== []) {
            foreach ($parentProperties as $parentProperty) {
                $parentArgs[] = $parentProperty['name'];
            }
        }

        $assignments = [];
        foreach ($ownProperties as $ownProperty) {
            if (array_key_exists($ownProperty['name'], $parentByName)) {
                continue;
            }
            $assignments[] = $ownProperty['name'];
        }

        return ['parentArgs' => $parentArgs, 'assignments' => $assignments];
    }

    /**
     * What the deserializer notes of the body beside the typed fields — see
     * `DtoServiceSupport::RECEIVED_UNDECLARED_KEYS` and `RECEIVED_JSON_OBJECTS`.
     *
     * @param list<RuntimeMethodProperty> $methodProperties
     * @param bool $heldPrivately whether the class is final and has no parent
     * @return array{noteVisibility: string, declaresJsonObjectNote: bool, receivedJsonObjectsName: string, receivedUndeclaredKeysName: string}
     */
    private function runtimeBodyNoteContext(array $methodProperties, bool $heldPrivately): array
    {
        // The note of a JSON object held as a list (`{}` as `[]`) is declared only where a property can hold one.
        $needsJsonObjectFields = array_filter(
            array: $methodProperties,
            callback: static fn(array $property): bool => $property['mayHoldJsonObjectAsList'] && !$property['writeOnly'] && !$property['isParameter'],
        ) !== [];

        return [
            // Protected in a hierarchy, so a parent's `toArray()` and the deserializer, which writes
            // the concrete class, share one slot; private in a final class with no parent.
            'noteVisibility' => $heldPrivately ? 'private' : 'protected',
            'declaresJsonObjectNote' => $needsJsonObjectFields,
            'receivedJsonObjectsName' => DtoServiceSupport::RECEIVED_JSON_OBJECTS,
            'receivedUndeclaredKeysName' => DtoServiceSupport::RECEIVED_UNDECLARED_KEYS,
        ];
    }

    /**
     * How the class's parameters are read: the three maps `getParameterStyles()` and its two
     * neighbours return.
     *
     * @param array<int, SchemaProperty> $ownProperties
     * @return array<string, mixed>
     */
    private function runtimeParameterContext(string $className, array $ownProperties): array
    {
        $parameterStyleAssignments = $this->resolveParameterStyleAssignments($ownProperties);
        $parameterAllowReservedAssignments = $this->resolveParameterAllowReservedAssignments($ownProperties);
        $parameterAllowEmptyValueAssignments = $this->resolveParameterAllowEmptyValueAssignments($ownProperties);

        return [
            // A base keeps the three parameter methods even when its own maps are empty: its children
            // call `parent::getParameterStyles()`, and a parent that skipped the method turns that
            // into `Call to undefined method`. Measured the hard way — the corpus's discriminated
            // unions and one plain `allOf` base both blew up before this flag existed.
            'isExtendedByAnother' => array_key_exists($className, $this->view->parentClasses()),
            'parameterStyleAssignments' => $parameterStyleAssignments,
            'parameterAllowReservedAssignments' => $parameterAllowReservedAssignments,
            'parameterAllowEmptyValueAssignments' => $parameterAllowEmptyValueAssignments,
        ];
    }

    /**
     * The `use` lines a runtime DTO file starts from: the classes its properties, parent, union
     * members and discriminator name, sorted and without repeats.
     *
     * @param array<int, SchemaProperty> $importScanProperties own properties and, for a child, its parent's
     * @param array<string> $unionTypes
     * @param array{propertyName: string, mapping: array<array-key, string>}|null $discriminator
     * @return list<string>
     */
    private function resolveRuntimeUseStatements(
        string $namespace,
        string $className,
        array $importScanProperties,
        ?string $extends,
        array $unionTypes,
        ?array $discriminator,
    ): array {
        $imports = $this->emission->collectGeneratedClassImports(
            namespace: $namespace,
            className: $className,
            properties: $importScanProperties,
            extends: $extends,
            unionTypes: $unionTypes,
            discriminator: $discriminator,
        );

        $useStatements = [];

        $needsDateTimeImport = $this->emission->needsDateTimeImmutableImport($importScanProperties);
        $needsUploadedFileImport = $this->emission->needsUploadedFileImport($importScanProperties);

        if ($needsDateTimeImport) {
            $useStatements[] = 'DateTimeImmutable';
        }
        if ($needsUploadedFileImport) {
            $useStatements[] = 'Symfony\Component\HttpFoundation\File\UploadedFile';
        }
        foreach ($imports as $import) {
            $useStatements[] = $import;
        }
        $useStatements = array_values(array_unique($useStatements));
        sort($useStatements);

        return $useStatements;
    }

    /**
     * Where the class comes from in the document — the same four template values for a class and
     * for a union interface.
     *
     * @return array<string, mixed>
     */
    private function runtimeSourceContext(string $className): array
    {
        return [
            'sourceEndpoint' => $this->view->endpointByClass()[$className] ?? null,
            'parameterSummary' => $this->view->parameterSummaryByClass()[$className] ?? null,
            'sourceSpecLink' => $this->placement->resolveSpecLink($className),
            'sourceRelated' => $this->view->relatedByClass()[$className] ?? null,
        ];
    }

    /**
     * A union renders an INTERFACE its members implement, with the union's own wire schema.
     *
     * @param array<string> $unionTypes
     * @param list<string> $useStatements
     */
    private function renderRuntimeUnionInterface(string $namespace, string $className, array $unionTypes, array $useStatements): string
    {
        // When this union is itself a branch of another union (a nested union), its interface
        // must extend the outer union interface so that its members satisfy the outer type too.
        $interfaceExtends = array_values(array_unique(array_map(
            callback: fn(string $type): string => $this->emission->formatClassNameForNamespace($type, $namespace),
            array: array_filter(
                array: $this->view->unionInterfacesByClass()[$className] ?? [],
                callback: static fn(string $parent): bool => $parent !== $className,
            ),
        )));

        return $this->emission->renderPhpTemplate(templateName: 'dto.php.twig', context: [
            'namespace' => $namespace,
            'imports' => $useStatements,
            'className' => $className,
            ...$this->runtimeSourceContext($className),
            // A union renders an INTERFACE: no body, so none of these are reached. They are
            // passed because the template is shared, not because this branch names them.
            'unsetValueRef' => 'UnsetValue',
            'closureRef' => 'Closure',
            'runtimeExceptionRef' => 'RuntimeException',
            'jsonExceptionRef' => 'JsonException',
            'unionMembers' => implode(
                separator: '|',
                array: array_map(
                    callback: fn(string $type): string => $this->emission->formatClassNameForNamespace($type, $namespace),
                    array: $unionTypes,
                ),
            ),
            'interfaceExtends' => $interfaceExtends,
            // The union's own wire schema: a body, a list item or a value that IS the union is judged by it.
            'unionWireSchema' => $this->wire->judgesTheUnion($className)
                ? $this->renderPhpLiteral($this->wire->of($className))
                : null,
            'unionConstraints' => $this->runtimeUnionInterfaceConstraints(
                namespace: $namespace,
                className: $className,
                unionTypes: $unionTypes,
            ),
            'signature' => null,
            'implementedInterfaces' => [],
            'privateProperties' => [],
            'constructorParams' => [],
            'parentArgs' => [],
            'assignments' => [],
            'methodProperties' => [],
            'discriminator' => null,
            'extends' => null,
            'constraintAssignments' => [],
        ]);
    }

    /**
     * The class line of a runtime DTO: its modifiers, `extends` and interfaces, and the library
     * classes the body names whatever its properties are.
     *
     * @param array<int, string> $useStatements collects the imports those classes need, sorted
     * @return array{classModifiers: string, signature: string, implementedInterfaces: array<int, string>, jsonExceptionRef: string}
     */
    private function resolveRuntimeClassHead(
        string $namespace,
        string $className,
        ?string $extends,
        bool $isAbstract,
        array &$useStatements,
    ): array {
        $classModifiers = $isAbstract
            ? 'abstract '
            : (array_key_exists($className, $this->view->parentClasses()) ? '' : 'final ');
        // Every library class this file names goes through libraryClassRef(), so a document that calls
        // a schema `Stringable` gets `\Stringable` here instead of an import that would collide with
        // its own class. {@see \OpenapiPhpDtoGenerator\Command\Emit\PhpEmission::libraryClassRef()}
        $fqcnNamespace = implode('\\', array_slice(explode('\\', $this->config->generatedDtoInterfaceImportFqcn), 0, -1));
        $generatedDtoInterfaceRef = $fqcnNamespace === $namespace
            ? 'GeneratedDtoInterface'
            : $this->emission->libraryClassRef($this->config->generatedDtoInterfaceImportFqcn, $namespace, $useStatements);
        $jsonExceptionRef = $this->emission->libraryClassRef('JsonException', $namespace, $useStatements);
        $stringableRef = $this->emission->libraryClassRef('Stringable', $namespace, $useStatements);
        $useStatements = array_values(array_unique($useStatements));
        sort($useStatements);

        $implementedInterfaces = array_values(array_unique([
            ...($this->view->unionInterfacesByClass()[$className] ?? []),
            $generatedDtoInterfaceRef,
            $stringableRef,
        ]));
        $implementedInterfaces = array_map(
            callback: fn(string $type): string => $this->emission->formatClassNameForNamespace($type, $namespace),
            array: $implementedInterfaces,
        );

        $signature = $classModifiers . 'class ' . $className;
        if ($extends !== null) {
            $signature .= ' extends ' . $this->emission->formatClassNameForNamespace($extends, $namespace);
        }

        return [
            'classModifiers' => $classModifiers,
            'signature' => $signature,
            'implementedInterfaces' => $implementedInterfaces,
            'jsonExceptionRef' => $jsonExceptionRef,
        ];
    }

    /**
     * A child may re-declare a parent's property only with a type the parent's admits.
     *
     * @param array<string, SchemaProperty> $parentByName
     * @param array<string, SchemaProperty> $ownByName
     */
    private function assertPropertyOverridesAreCompatible(string $className, ?string $extends, array $parentByName, array $ownByName): void
    {
        foreach ($ownByName as $name => $ownProperty) {
            if (!array_key_exists($name, $parentByName)) {
                continue;
            }

            if (!$this->isPropertyOverrideCompatible($parentByName[$name], $ownProperty)) {
                throw new RuntimeException(
                    message: sprintf(
                        'Property override conflict in %s extends %s for $%s: parent type %s, child type %s.',
                        $className,
                        (string)$extends,
                        $name,
                        $this->details->describePropertyType($parentByName[$name]),
                        $this->details->describePropertyType($ownProperty),
                    ),
                );
            }
        }
    }

    /**
     * The constructor's parameters in the order it declares them: the parent's (as the child
     * re-declares them) and then its own, required ones before optional ones.
     *
     * @param array<int, SchemaProperty> $ownProperties
     * @param array<int, SchemaProperty> $parentProperties
     * @param array<string, SchemaProperty> $ownByName
     * @param array<string, SchemaProperty> $parentByName
     * @return list<RuntimeConstructorParam>
     */
    private function resolveRuntimeConstructorParams(
        string $namespace,
        ?string $extends,
        array $ownProperties,
        array $parentProperties,
        array $ownByName,
        array $parentByName,
    ): array {
        $allConstructorParams = [];

        if ($extends !== null) {
            foreach ($parentProperties as $parentProperty) {
                $effectiveProperty = $ownByName[$parentProperty['name']] ?? $parentProperty;
                $allConstructorParams[] = $effectiveProperty;
            }
        }

        foreach ($ownProperties as $ownProperty) {
            if (array_key_exists($ownProperty['name'], $parentByName)) {
                continue;
            }
            $allConstructorParams[] = $ownProperty;
        }

        $constructorParams = [];
        foreach ($allConstructorParams as $property) {
            $tracksArgPresence = !array_key_exists($property['name'], $parentByName);
            $constructorParams[] = $this->resolveConstructorParameterData($property, $namespace, $tracksArgPresence);
        }
        $requiredConstructorParams = [];
        $optionalConstructorParams = [];

        foreach ($constructorParams as $constructorParam) {
            if ($constructorParam['defaultValue'] === '' && !$constructorParam['usesUnsetSentinel']) {
                $requiredConstructorParams[] = $constructorParam;
                continue;
            }

            $optionalConstructorParams[] = $constructorParam;
        }

        return [...$requiredConstructorParams, ...$optionalConstructorParams];
    }

    /**
     * The accessors of the properties the class declares itself; an inherited one keeps its parent's.
     *
     * @param array<int, SchemaProperty> $ownProperties
     * @param array<string, SchemaProperty> $parentByName
     * @return list<RuntimeMethodProperty>
     */
    private function resolveRuntimeMethodProperties(string $namespace, array $ownProperties, array $parentByName): array
    {
        $methodProperties = [];
        $severalLocationNames = $this->wireNamesInSeveralLocations($ownProperties);
        foreach ($ownProperties as $property) {
            if (array_key_exists($property['name'], $parentByName)) {
                continue;
            }
            $methodProperties[] = $this->resolveMethodPropertyData(
                property: $property,
                namespace: $namespace,
                nameInSeveralLocations: array_key_exists($property['openApiName'], $severalLocationNames),
            );
        }

        return $methodProperties;
    }

    /**
     * `parent::getObjectConstraints()` only where an ancestor declares it: a parent with no
     * schema-level keyword of its own emits no such method, and the call was a fatal.
     */
    private function ancestorDeclaresObjectConstraints(?string $extends): bool
    {
        $parentHasObjectConstraints = false;
        $ancestor = $extends;
        for ($guard = 0; $ancestor !== null && !$parentHasObjectConstraints && $guard < 20; $guard++) {
            $parentHasObjectConstraints = $this->resolveObjectConstraints($ancestor, $this->parts->allOfParentOf($ancestor)) !== [];
            $ancestor = $this->parts->allOfParentOf($ancestor);
        }

        return $parentHasObjectConstraints;
    }

    /**
     * The library classes the constructor and the generated hydrator name, where the class has them.
     *
     * @param list<RuntimeConstructorParam> $constructorParams
     * @param array<int, string> $useStatements collects the imports those classes need, sorted
     * @return array{unsetValueRef: string, closureRef: string, runtimeExceptionRef: string}
     */
    private function resolveRuntimeHydratorRefs(string $namespace, array $constructorParams, bool $hasFastHydrator, array &$useStatements): array
    {
        $needsUnsetValueImport = array_filter(
            array: $constructorParams,
            callback: static fn(array $param): bool => $param['usesUnsetSentinel'],
        ) !== [];
        $unsetValueRef = $needsUnsetValueImport
            ? $this->emission->libraryClassRef($this->config->unsetValueImportFqcn, $namespace, $useStatements)
            : 'UnsetValue';

        // The generated hydrator names two global classes. They are imported like every other class
        // this file uses rather than written fully qualified, so the emitted code reads the same way
        // throughout — unless the document owns the name, which libraryClassRef() answers for.
        $closureRef = 'Closure';
        $runtimeExceptionRef = 'RuntimeException';
        if ($hasFastHydrator) {
            $closureRef = $this->emission->libraryClassRef('Closure', $namespace, $useStatements);
            $runtimeExceptionRef = $this->emission->libraryClassRef('RuntimeException', $namespace, $useStatements);
        }

        if ($needsUnsetValueImport || $hasFastHydrator) {
            $useStatements = array_values(array_unique($useStatements));
            sort($useStatements);
        }

        return [
            'unsetValueRef' => $unsetValueRef,
            'closureRef' => $closureRef,
            'runtimeExceptionRef' => $runtimeExceptionRef,
        ];
    }

    /**
     * The constraints the class carries: the per-property map and the schema-level keywords.
     *
     * @param array<int, SchemaProperty> $ownProperties
     * @param array<string, SchemaProperty> $parentByName
     * @return array<string, mixed>
     */
    private function runtimeConstraintContext(string $className, ?string $extends, array $ownProperties, array $parentByName): array
    {
        $constraintAssignments = $this->resolveConstraintAssignments(properties: $ownProperties, parentByName: $parentByName);
        // Schema-LEVEL keywords, as opposed to the per-property map above. Only the ones the
        // runtime deserializer can act on are carried, and only when the document sets them.
        $objectConstraints = $this->resolveObjectConstraints($className, $extends);
        $parentHasObjectConstraints = $this->ancestorDeclaresObjectConstraints($extends);

        return [
            'parentHasObjectConstraints' => $parentHasObjectConstraints,
            'constraintAssignments' => $constraintAssignments,
            // `additionalProperties: {schema}` and `patternProperties`: the keys they admit are kept and
            // written back. Only the class that states it does; a subclass keeps its parent's through
            // `parent::toArray()`.
            'keepsUndeclared' => is_array($objectConstraints['additionalProperties'] ?? null)
                || (is_array($objectConstraints['patternProperties'] ?? null) && $objectConstraints['patternProperties'] !== []),
            'objectConstraints' => array_map(
                fn(string $name, mixed $value): array => [
                    'name' => $name,
                    'value' => $this->renderPhpLiteral($this->foldsNamedByWireSchema($value)),
                ],
                array_keys($objectConstraints),
                array_values($objectConstraints),
            ),
        ];
    }

    /**
     * How a payload reaches the class: the media types of a request body, and the wire schemas it
     * is judged by.
     *
     * @param array<int, SchemaProperty> $importScanProperties own properties and, for a child, its parent's
     * @return array<string, mixed>
     */
    private function runtimeWireContext(string $className, array $importScanProperties): array
    {
        return [
            // Only on the class an operation names as its body: a subclass or a nested component says
            // nothing about how a request carries it, and the deserializer reads the method only where
            // the class declares it itself.
            'requestBodyMediaTypes' => array_key_exists($className, $this->view->requestBodyMediaTypes())
                ? $this->renderPhpLiteral($this->view->requestBodyMediaTypes()[$className])
                : null,
            // The schema the body is judged by before anything is built — see `WireSchema`. A component
            // only: an operation's request class also reads parameters, which this schema does not hold.
            'wireSchema' => $this->wire->judgesTheRuntimeBodyOf($className)
                ? $this->renderPhpLiteral($this->wire->of($className))
                : null,
            // The same, for a class that reads parameters: judged over every source's values — see `WireSchema`.
            'requestWireSchema' => $this->wire->judgesTheRequestOf($className)
                ? $this->renderPhpLiteral($this->wire->ofRequest(className: $className, phpNames: $this->phpNamesByLocation($importScanProperties)))
                : null,
        ];
    }

    /**
     * Decides whether an optional property is modelled with the UnsetValue sentinel so it can be
     * omitted from the serialized payload. Body fields always use it — even when they declare a
     * default, which then only seeds the constructor value (`T|UnsetValue|null = default`), leaving
     * `UnsetValue::UNSET` available for explicit omission. Parameters (path/query/header/cookie)
     * with a default keep the args-only presence model instead (their presence is inferred by the
     * deserializer), so they are excluded here.
     *
     * @param SchemaProperty $property
     */
    private function propertyUsesUnsetSentinel(array $property): bool
    {
        // A `readOnly` property is response-only by definition. OpenAPI: "If the property is marked
        // as readOnly being true and is in the required list, the required will take effect on the
        // response only" — so a REQUEST that omits it is valid, and the constructor has to be
        // callable without it. Emitted as required, it could not be: `DtoDeserializer` refuses to
        // pass a client-sent readOnly value, finds no default and no null to put in its place, and
        // the class became impossible to deserialize AT ALL. The sentinel is what makes "the
        // document requires it of a response, not of a request" expressible in a constructor.
        if ($property['required'] && ($property['readOnly'] ?? false) !== true) {
            return false;
        }

        $isParameter = ($property['inPath'] ?? false) === true
            || ($property['inQuery'] ?? false) === true
            || ($property['inHeader'] ?? false) === true
            || ($property['inCookie'] ?? false) === true;

        if ($isParameter) {
            return $property['default'] === null;
        }

        return true;
    }

    /**
     * The constructor default of an OPTIONAL property whose schema `default` does not admit null —
     * `page: {type: integer, default: 1}` — or null when that does not apply. Such a property always
     * has a value: the default when the key is missing, what was sent otherwise. It used to take and
     * answer `null` anyway (`int|UnsetValue|null $page = 1`, `getPage(): ?int`), so every reader
     * null-checked a value that cannot be null. A body field keeps `UnsetValue`, so it can still be
     * left out of the written payload, and reads as the default then; a parameter is `int $limit = 10`.
     *
     * @param SchemaProperty $property
     */
    private function runtimeDefaultInsteadOfNull(array $property, string $namespace): ?string
    {
        if ($property['required'] || $property['default'] === null || ($property['schemaNullable'] ?? true) !== false) {
            return null;
        }

        $phpType = $property['type'];
        if (str_contains($phpType, '<') || $phpType === 'array' || $phpType === '?array') {
            $phpType = 'array';
        } else {
            $phpType = $this->emission->formatPhpTypeForNamespace($phpType, $namespace);
        }
        // `mixed` admits null whatever the schema says: nothing to narrow.
        if ($phpType === 'mixed') {
            return null;
        }
        $rendered = $this->details->renderDefaultValue($property['default'], $phpType, $property['type']);

        return str_starts_with($rendered, ' = ') ? substr($rendered, 3) : null;
    }

    /**
     * @param SchemaProperty $property
     * @return array{
     *     description: ?string,
     *     example: ?string,
     *     constraintsLine: ?string,
     *     docVarType: ?string,
     *     type: string,
     *     name: string,
     *     providedFlagName: string,
     *     isArray: bool,
     *     usesUnsetSentinel: bool,
     *     unsetFallback: string,
     * }
     */
    private function resolvePropertyDeclarationData(array $property, string $namespace): array
    {
        $defaultInsteadOfNull = $this->runtimeDefaultInsteadOfNull($property, $namespace);
        if ($defaultInsteadOfNull !== null) {
            $property['nullable'] = false;
        }
        $phpType = $property['type'];
        $phpDocType = $property['type'];
        $isArray = false;

        if (str_contains($phpType, '<')) {
            $phpDocType = $this->emission->formatDocblockTypeForNamespace($phpType, $namespace);
            $phpType = 'array';
            $isArray = true;
        } elseif ($phpType === 'array' || $phpType === '?array') {
            // Direct array type (not generic)
            $isArray = true;
        } else {
            $phpType = $this->emission->formatPhpTypeForNamespace($phpType, $namespace);
            $phpDocType = $this->emission->formatDocblockTypeForNamespace($phpDocType, $namespace);
        }

        $usesUnsetSentinel = $this->propertyUsesUnsetSentinel($property);
        // An argument left out (`UnsetValue::UNSET`) is held as null unless a default stands in: the property
        // must take it. A REQUIRED `readOnly` list or map is left out of every request, and was declared
        // `array` — `Cannot assign null` on each one, and on `new` without it (5.4).
        $nullable = $property['nullable'] || ($usesUnsetSentinel && $defaultInsteadOfNull === null);
        $type = $this->details->composePhpTypeHint($phpType, $nullable);
        $description = $property['description'] ?? null;
        $example = $property['example'] ?? null;
        $constraints = is_array($property['constraints'] ?? null) ? $property['constraints'] : [];
        $constraintsLine = $this->formatConstraintsForDocBlock($constraints);
        $docVarType = null;
        if ($phpType !== $phpDocType) {
            $docVarType = $this->details->composePhpTypeHint($phpDocType, $nullable);
        }

        return [
            'description' => is_string($description) && $description !== '' ? $description : null,
            'example' => is_string($example) && $example !== '' ? $example : null,
            'constraintsLine' => $constraintsLine,
            'docVarType' => $docVarType,
            'type' => $type,
            'name' => $property['name'],
            'providedFlagName' => $this->normalizeProvidedFlagName($property['name']),
            'isArray' => $isArray,
            'usesUnsetSentinel' => $usesUnsetSentinel,
            // What an array property holds when the argument was `UnsetValue::UNSET`.
            'unsetFallback' => $defaultInsteadOfNull ?? 'null',
        ];
    }

    /**
     * @param SchemaProperty $property
     * @return RuntimeConstructorParam
     */
    private function resolveConstructorParameterData(array $property, string $namespace, bool $tracksArgPresence): array
    {
        $defaultInsteadOfNull = $this->runtimeDefaultInsteadOfNull($property, $namespace);
        if ($defaultInsteadOfNull !== null) {
            $property['nullable'] = false;
        }
        $phpType = $property['type'];
        $phpDocType = $property['type'];
        $isArray = false;

        if (str_contains($phpType, '<')) {
            $phpDocType = $this->emission->formatDocblockTypeForNamespace($phpType, $namespace);
            $phpType = 'array';
            $isArray = true;
        } elseif ($phpType === 'array' || $phpType === '?array') {
            // Direct array type (not generic)
            $isArray = true;
        } else {
            $phpType = $this->emission->formatPhpTypeForNamespace($phpType, $namespace);
            $phpDocType = $this->emission->formatDocblockTypeForNamespace($phpDocType, $namespace);
        }

        $type = $this->details->composePhpTypeHint($phpType, $property['nullable']);
        $defaultValue = $this->details->renderDefaultValue($property['default'], $phpType, $property['type']);

        // Optional, presence-tracked properties carry the UnsetValue sentinel so they can be
        // omitted. A declared default (if any) stays as the constructor default — the sentinel only
        // adds the ability to pass UnsetValue::UNSET explicitly. An inherited property is tracked by
        // the parent, but its argument still has to carry the sentinel THROUGH to it: defaulted to
        // `null`, an omitted argument reached the parent as an explicit null, so a child built in code
        // wrote `"name": null` for every inherited optional and failed its own validation.
        $usesUnsetSentinel = $this->propertyUsesUnsetSentinel($property);
        if ($usesUnsetSentinel) {
            // Add union type with UnsetValue and null. Strip any existing nullability first
            // (leading ? or a null union member) so the result never has a duplicate null.
            // null is emitted last to satisfy the ordered_types code-style rule
            // (null_adjustment: always_last).
            $baseType = strpos($type, '?') === 0 ? substr($type, 1) : $type;
            $members = array_filter(
                array: explode('|', $baseType),
                callback: static fn(string $member): bool => $member !== '' && $member !== 'null',
            );

            // `mixed` cannot take part in a union: `mixed|UnsetValue|null` is a COMPILE-TIME fatal, so an
            // optional property with no type in its schema (an empty schema, or one carrying only a
            // description) used to emit a class that could not be loaded at all. `mixed` already admits
            // the sentinel and null, so it stands alone and the presence tracking is unaffected — the
            // constructor default is still `UnsetValue::UNSET`.
            // A schema default that admits no null leaves the sentinel alone: the default stands in for it.
            $type = in_array('mixed', $members, true)
                ? 'mixed'
                : implode('|', $members) . ($defaultInsteadOfNull !== null ? '|UnsetValue' : '|UnsetValue|null');

            // No explicit default → the sentinel itself is the constructor default.
            if ($defaultValue === '') {
                // Not the bare short name: a document is allowed to call a schema `UnsetValue`, and
                // then this would read as ITS class and the constant would not exist.
                // {@see \OpenapiPhpDtoGenerator\Command\Emit\PhpEmission::libraryClassRef()}
                $ignoredImports = [];
                $defaultValue = ' = '
                    . $this->emission->libraryClassRef($this->config->unsetValueImportFqcn, $namespace, $ignoredImports)
                    . '::UNSET';
            }
        } elseif (!$property['required'] && $defaultValue === '' && $property['nullable']) {
            $defaultValue = ' = null';
        }

        $description = $property['description'] ?? null;
        $example = $property['example'] ?? null;
        $constraints = is_array($property['constraints'] ?? null) ? $property['constraints'] : [];
        $constraintsLine = $this->formatConstraintsForDocBlock($constraints);
        $docType = null;

        if ($phpType !== $phpDocType) {
            $docType = $this->details->composePhpTypeHint($phpDocType, $property['nullable']);
        }

        $normalizedDescription = is_string($description) && $description !== ''
            ? $this->parts->stripDocAnnotationSentenceDot($description)
            : null;
        $normalizedExample = is_string($example) && $example !== ''
            ? $this->parts->stripDocAnnotationSentenceDot($example)
            : null;
        $shouldDocument = $normalizedDescription !== null
            || $normalizedExample !== null
            || $constraintsLine !== null
            || $docType !== null;
        $presenceFlagName = $this->resolvePresenceFlagName($property);

        // An optional, default-valued parameter (path/query/header/cookie) cannot prove it
        // was "provided" from its constructor default, so its presence flag must start false
        // — the deserializer flips it on via reflection when the value really came in. Body
        // fields keep starting true so a hand-built DTO still serializes its default value.
        $isParameter = ($property['inPath'] ?? false) === true
            || ($property['inQuery'] ?? false) === true
            || ($property['inHeader'] ?? false) === true
            || ($property['inCookie'] ?? false) === true;
        $presenceFromArgsOnly = $tracksArgPresence
            && !$usesUnsetSentinel
            && $isParameter
            && !$property['required'];

        return [
            'type' => $type,
            'name' => $property['name'],
            'defaultValue' => $defaultValue,
            'isArray' => $isArray,
            'isPromoted' => !$isArray && $tracksArgPresence,
            'docType' => $docType,
            'description' => $normalizedDescription,
            'example' => $normalizedExample,
            'constraintsLine' => $constraintsLine,
            'shouldDocument' => $shouldDocument,
            'tracksArgPresence' => $tracksArgPresence,
            'presenceFlagName' => $presenceFlagName,
            'usesUnsetSentinel' => $usesUnsetSentinel,
            'presenceFromArgsOnly' => $presenceFromArgsOnly,
        ];
    }

    /**
     * @param SchemaProperty $property
     * @return RuntimeMethodProperty
     */
    private function resolveMethodPropertyData(array $property, string $namespace, bool $nameInSeveralLocations): array
    {
        $location = $this->propertyLocation($property);
        $defaultInsteadOfNull = $this->runtimeDefaultInsteadOfNull($property, $namespace);
        if ($defaultInsteadOfNull !== null) {
            $property['nullable'] = false;
        }
        // Whether an unset sentinel reads as null: not where the schema default stands in for it.
        $unsetReadsAsNull = $defaultInsteadOfNull === null;
        $phpType = $property['type'];
        $phpDocType = $property['type'];

        if (str_contains($phpType, '<')) {
            $phpDocType = $this->emission->formatDocblockTypeForNamespace($phpType, $namespace);
            $phpType = 'array';
        } else {
            $phpType = $this->emission->formatPhpTypeForNamespace($phpType, $namespace);
            $phpDocType = $this->emission->formatDocblockTypeForNamespace($phpDocType, $namespace);
        }

        $methodName = 'get' . ucfirst($property['name']);
        $usesUnsetSentinel = $this->propertyUsesUnsetSentinel($property);
        $needsInRequestGuard = !$property['required']
            && !($property['inPath'] ?? false)
            && !($property['inQuery'] ?? false)
            && !($property['inHeader'] ?? false)
            && !($property['inCookie'] ?? false);

        // Whether the constructor has already set this property's presence flag to true for good.
        // Mirrors the three-way branch in {@see resolveConstructorParameterData()}: the sentinel
        // branch derives the flag from the argument, the parameter-with-a-default branch starts it
        // false for the deserializer to flip, and everything else assigns a bare `true`. Only method
        // properties reach here — own properties, never inherited ones — so `tracksArgPresence` is
        // implied. The array adder reads this to skip a flag-raising guard that can never fire.
        $isParameterSource = ($property['inPath'] ?? false) === true
            || ($property['inQuery'] ?? false) === true
            || ($property['inHeader'] ?? false) === true
            || ($property['inCookie'] ?? false) === true;
        $presenceAlwaysTrue = !$usesUnsetSentinel
            && !($isParameterSource && !$property['required']);

        $returnData = $this->resolveMethodPropertyReturnData(
            property: $property,
            phpType: $phpType,
            phpDocType: $phpDocType,
            sentinelReadsAsNull: $usesUnsetSentinel && $unsetReadsAsNull,
        );
        $returnKind = $returnData['returnKind'];
        $returnType = $returnData['returnType'];
        $docReturnType = $returnData['docReturnType'];

        // Array fields are stored in a dedicated `?array` property (the constructor maps the
        // UnsetValue sentinel to null), so their getter must NOT emit the sentinel guard —
        // the property is never UnsetValue at read time. Non-array sentinel getters still do.
        $getterUsesSentinel = $usesUnsetSentinel && $phpType !== 'array';

        // Named after the property, not the getter: a `get…` prefix would put it beside the public
        // getters, and no other generated member starts with `wireFormOf`.
        $hasWireFormatter = $returnKind === 'temporal' || $returnKind === 'temporalArray';
        $wireMethodName = $hasWireFormatter ? 'wireFormOf' . ucfirst($property['name']) : '';

        return [
            'name' => $property['name'],
            'openApiName' => $property['openApiName'],
            'nameSuffix' => ucfirst($property['name']),
            'methodName' => $methodName,
            'returnType' => $returnType,
            'hasGuard' => $needsInRequestGuard,
            'docDescriptionLines' => $this->methodPropertyDocDescriptionLines($property),
            'docReturnType' => $docReturnType,
            'expectedFormat' => $returnData['expectedFormat'],
            'returnKind' => $returnKind,
            'temporalUnionOutput' => $returnKind === 'temporalUnion'
                ? $this->temporalUnionOutput(getter: $methodName, formats: $property['unionTemporalFormats'] ?? [])
                : null,
            'phpDateFormat' => $returnData['phpDateFormat'],
            'isNullableTemporal' => $returnData['isNullableTemporal'],
            // A temporal ARRAY getter maps over the items, so it needs to know whether the array
            // itself can be null (sentinel or `nullable: true`). A NULL ITEM needs no flag: the
            // mapper tests `instanceof`, which a null fails like any other non-date value.
            'temporalArrayNullable' => str_starts_with($returnType, '?'),
            'requiredLiteral' => $property['required'] ? 'true' : 'false',
            // Where the request carries it — `getNormalizationMap()` says so to the services.
            'location' => $location,
            // `is<Name>In<Location>()`, only where the document declares this parameter's name in
            // more than one location: elsewhere the location is fixed and `is<Name>Provided()` says
            // everything there is to say.
            'locationMethodName' => $nameInSeveralLocations
                ? 'is' . ucfirst($this->shapes->normalizePropertyName($property['openApiName'])) . 'In' . ucfirst($location)
                : null,
            'presenceFlagName' => $this->resolvePresenceFlagName($property),
            'presenceAlwaysTrue' => $presenceAlwaysTrue,
            ...$this->resolveMethodPropertyContainerData($property, $docReturnType),
            // Null too where a left-out argument is held as null: a REQUIRED `readOnly` list is written as
            // null when unset, and `array_values(null)` was a TypeError (5.4).
            'nullableArray' => $property['nullable'] || ($usesUnsetSentinel && $unsetReadsAsNull),
            'usesUnsetSentinel' => $usesUnsetSentinel,
            'getterUsesSentinel' => $getterUsesSentinel,
            'hasWireFormatter' => $hasWireFormatter,
            'wireMethodName' => $wireMethodName,
            'wireReturnType' => $returnData['wireReturnType'],
            'wireDocReturnType' => $returnData['wireDocReturnType'],
            // What the getter answers for `UnsetValue::UNSET`: null, or the schema default.
            'unsetFallback' => $defaultInsteadOfNull ?? 'null',
            'readOnly' => $property['readOnly'] ?? false,
            'writeOnly' => $property['writeOnly'] ?? false,
            'deprecated' => $property['deprecated'] ?? false,
            // A property bound to an OpenAPI parameter source (path/query/header/cookie)
            // is request transport, not response payload — excluded from serialization.
            'isParameter' => ($property['inPath'] ?? false)
                || ($property['inQuery'] ?? false)
                || ($property['inHeader'] ?? false)
                || ($property['inCookie'] ?? false),
        ];
    }

    /**
     * The getter's docblock text: the description, then the example.
     *
     * @param SchemaProperty $property
     * @return list<string>
     */
    private function methodPropertyDocDescriptionLines(array $property): array
    {
        $description = $property['description'] ?? null;
        $example = $property['example'] ?? null;

        $docDescriptionLines = [];
        if ($description !== null && $description !== '') {
            $docDescriptionLines[] = $description;
        }
        if (is_string($example) && $example !== '') {
            $docDescriptionLines[] = 'Example: ' . $example;
        }

        return $docDescriptionLines;
    }

    /**
     * What the getter returns and what `toArray()` writes for it: the value as it is held, or — for
     * a temporal one — the object from the getter and the schema's string from a private formatter.
     *
     * @param SchemaProperty $property with `nullable` already cleared where a schema default stands in for null
     * @param string $phpType the native type, in the class's namespace
     * @param string $phpDocType the docblock type, in the class's namespace
     * @param bool $sentinelReadsAsNull whether the getter answers null for `UnsetValue::UNSET`
     * @return array{
     *     returnKind: string,
     *     returnType: string,
     *     docReturnType: ?string,
     *     expectedFormat: ?string,
     *     phpDateFormat: ?string,
     *     isNullableTemporal: bool,
     *     wireReturnType: string,
     *     wireDocReturnType: ?string,
     * }
     */
    private function resolveMethodPropertyReturnData(array $property, string $phpType, string $phpDocType, bool $sentinelReadsAsNull): array
    {
        $temporalFormat = $property['temporalFormat'] ?? null;

        $docReturnType = null;
        $expectedFormat = null;
        $returnKind = 'direct';
        $returnType = $this->details->composePhpTypeHint($phpType, $property['nullable']);
        $phpDateFormat = null;
        $isNullableTemporal = false;

        $itemsTemporalFormat = $property['itemsTemporalFormat'] ?? null;
        $arrayItemPhpType = $phpType === 'array' ? $this->parts->resolveArrayItemPhpType($property['type']) : '';
        // An array (or map) of `format: date` items is stored as DateTimeImmutable objects and owes
        // the reader the same formatted string the scalar getter returns. Without this the items
        // leave as RFC 3339 date-times and the response contradicts its own schema.
        $isTemporalArray = $phpType === 'array'
            && is_string($itemsTemporalFormat)
            && ltrim($arrayItemPhpType, '?') === 'DateTimeImmutable';

        // A `format: date` / `date-time` value is a DateTimeImmutable wherever it sits — a plain
        // property, a list or map of them, a union branch — and its getter hands back the object. The
        // wire form (the string the schema declares) is written by a private formatter `toArray()`
        // calls; before 3.0 the plain spelling's getter returned that string and a `getXAsDateTime()`
        // twin returned the object, while a wrapped spelling of the same schema returned the object.
        $wireReturnType = '';
        $wireDocReturnType = null;
        if ($phpType === 'DateTimeImmutable' && $temporalFormat !== null) {
            $returnKind = 'temporal';
            $isNullableTemporal = $property['nullable'] || $sentinelReadsAsNull;
            $returnType = $isNullableTemporal ? '?DateTimeImmutable' : 'DateTimeImmutable';
            $wireReturnType = $isNullableTemporal ? '?string' : 'string';
            $expectedFormat = $temporalFormat;
            $phpDateFormat = $temporalFormat === 'Y-m-d' ? 'Y-m-d' : 'c';
        } elseif (
            in_array('DateTimeImmutable', explode('|', ltrim($phpType, '?')), true)
            && ($property['unionTemporalFormats'] ?? []) !== []
        ) {
            // A `oneOf` / `anyOf` with temporal branches: the getter keeps the object, the wire form is
            // the branch's string — see `temporalUnionOutput`. A non-temporal branch beside them
            // (`[date, integer]`) goes out as it came in.
            $returnKind = 'temporalUnion';
        } elseif ($isTemporalArray) {
            $returnKind = 'temporalArray';
            $expectedFormat = $itemsTemporalFormat;
            $phpDateFormat = $itemsTemporalFormat === 'Y-m-d' ? 'Y-m-d' : 'c';
            $docReturnType = $this->details->composePhpTypeHint($phpDocType, $property['nullable']);
            // The formatter hands back strings, so its docblock says strings.
            $wireDocReturnType = $this->details->composePhpTypeHint(
                type: $this->replaceTemporalItemTypeWithString($phpDocType),
                nullable: $property['nullable'],
            );
        } elseif ($phpType !== $phpDocType) {
            $docReturnType = $this->details->composePhpTypeHint($phpDocType, $property['nullable']);
        }

        if ($sentinelReadsAsNull) {
            $returnType = $this->ensureTypeAllowsNull($returnType);
            if (is_string($docReturnType)) {
                $docReturnType = $this->ensureTypeAllowsNull($docReturnType);
            }
            if (is_string($wireDocReturnType)) {
                $wireDocReturnType = $this->ensureTypeAllowsNull($wireDocReturnType);
            }
        }
        if ($returnKind === 'temporalArray') {
            $wireReturnType = $returnType;
        }

        return [
            'returnKind' => $returnKind,
            'returnType' => $returnType,
            'docReturnType' => $docReturnType,
            'expectedFormat' => $expectedFormat,
            'phpDateFormat' => $phpDateFormat,
            'isNullableTemporal' => $isNullableTemporal,
            'wireReturnType' => $wireReturnType,
            'wireDocReturnType' => $wireDocReturnType,
        ];
    }

    /**
     * How a property that holds an array goes out and takes items: as a list, a map or an object,
     * and through which adder.
     *
     * @param SchemaProperty $property
     * @param ?string $docReturnType the getter's docblock type, where it says more than the native one
     * @return array{
     *     isMap: bool,
     *     itemsAreMaps: bool,
     *     valuesAreMaps: bool,
     *     isList: bool,
     *     arraysAreObjects: bool,
     *     mayHoldJsonObjectAsList: bool,
     *     hasArrayAdder: bool,
     *     arrayAdderMethodName: string,
     *     arrayAdderItemType: string,
     *     arrayAdderItemNullable: bool,
     * }
     */
    private function resolveMethodPropertyContainerData(array $property, ?string $docReturnType): array
    {
        return [
            // A map (array<string, V>) is keyed: its adder takes ($key, $item) and it serializes
            // as a JSON object. A list adder takes ($item) only.
            'isMap' => $property['isMap'] ?? false,
            // A LIST of maps must keep its items objects too, otherwise an empty item encodes as
            // [] while the very same map at property level encodes as {}.
            'itemsAreMaps' => $this->describesListOfMaps($docReturnType ?? $property['type']),
            // A map of maps keeps its VALUES objects too: cast at the outer level only, `{"a":{}}`
            // went out as `{"a":[]}` and the deserializer refused its own output.
            'valuesAreMaps' => ($property['isMap'] ?? false) === true && $this->describesMapOfMaps($docReturnType ?? $property['type']),
            // A LIST is reindexed on the way out. `type: array` says the wire form is a JSON ARRAY, and
            // its keys are not part of that contract — but PHP's are: hand the constructor the result of
            // `array_filter()` and the property holds [0 => …, 2 => …], which `json_encode()` writes as
            // `{"0":…,"2":…}`, an object where the document promised a list. `validate()` reports it
            // (and still does — it reads the property, not this view), but a consumer who skips
            // validation had no way to notice. A MAP is deliberately excluded: there the keys ARE the
            // data.
            // A `oneOf`/`anyOf` that admits a non-array branch is excluded too: its PHP type is a
            // bare `array` (the generic branches widen and fold into one), so the type says "list"
            // for a value that may well be a map. Only the value knows, so it goes out RAW.
            'isList' => str_starts_with($property['type'], 'array')
                && ($property['isMap'] ?? false) !== true
                && ($property['isShapeUnion'] ?? false) !== true,
            // …except when the union's only container IS an object — `anyOf: [{type: object}, {type:
            // null}]`, `[map, string]`: then a PHP array in it can only be that object, and goes out
            // as one, as a `type: object` map does. Raw, `{}` came back as `[]`.
            // Only where the PHP type can hold an array at all: a union typed by its one class
            // (`type: object, oneOf: [$ref Item], nullable: true` is `?Item`) holds the object, never
            // an array, and the check would be dead code in every such class.
            'arraysAreObjects' => ($property['isShapeUnion'] ?? false) === true
                && is_array($property['constraints'] ?? null)
                && DtoServiceSupport::admitsObjectContainerOnly($property['constraints'])
                && preg_match('/(?<![A-Za-z0-9_\\\])(array|mixed)(?![A-Za-z0-9_])/', $property['type']) === 1,
            // …and when the union holds a list AND an object (`anyOf: [{type: array}, {type: object}]`),
            // its PHP type is `array` for both: `{}` is the same empty array as `[]`, and `{"0": 1}` the
            // list `[1]` is. The deserializer notes which it was in `DtoServiceSupport`; `toArray()` asks
            // it, as `DtoNormalizer` does, so an object it received is not written back as a list.
            'mayHoldJsonObjectAsList' => $this->parts->holdsJsonObjectAsList($property),
            'hasArrayAdder' => str_starts_with($property['type'], 'array'),
            'arrayAdderMethodName' => 'addItemTo' . ucfirst($property['name']),
            'arrayAdderItemType' => $this->parts->resolveArrayItemPhpType($property['type']),
            'arrayAdderItemNullable' => str_starts_with($this->parts->resolveArrayItemPhpType($property['type']), '?'),
        ];
    }

    /**
     * Where a request carries the property: its parameter location, or `body`.
     *
     * @param SchemaProperty $property
     */
    private function propertyLocation(array $property): string
    {
        return match (true) {
            ($property['inPath'] ?? false) === true => 'path',
            ($property['inQuery'] ?? false) === true => 'query',
            ($property['inHeader'] ?? false) === true => 'header',
            ($property['inCookie'] ?? false) === true => 'cookie',
            ($property['inQueryString'] ?? false) === true => 'querystring',
            default => 'body',
        };
    }

    /**
     * The wire names the class declares in more than one parameter location — `id` in the path AND
     * in a cookie. Each is a property of its own (`id`, `idCookie`); these are the names that also
     * get an `is<Name>In<Location>()` per location, so a caller can ask by the name the document uses.
     *
     * @param array<int, SchemaProperty> $properties
     * @return array<string, true>
     */
    private function wireNamesInSeveralLocations(array $properties): array
    {
        $locationsByWireName = [];
        foreach ($properties as $property) {
            $location = $this->propertyLocation($property);
            if ($location === 'body') {
                continue;
            }
            $locationsByWireName[$property['openApiName']][$location] = true;
        }

        return array_map(
            callback: static fn(): bool => true,
            array: array_filter(
                array: $locationsByWireName,
                callback: static fn(array $locations): bool => count($locations) > 1,
            ),
        );
    }

    /**
     * @param SchemaProperty $property
     */
    private function resolvePresenceFlagName(array $property): string
    {
        return $this->normalizeProvidedFlagName($property['name']);
    }

    /**
     * Each property's PHP name by where the request carries it and under what name — `query\0id`, and
     * `\0name` for a body field: the one key a parameter is unique by (OpenAPI: its name and location).
     *
     * @param array<int, SchemaProperty> $properties
     * @return array<string, string>
     */
    private function phpNamesByLocation(array $properties): array
    {
        $names = [];
        foreach ($properties as $property) {
            $location = match (true) {
                ($property['inPath'] ?? false) => 'path',
                ($property['inQuery'] ?? false) => 'query',
                ($property['inHeader'] ?? false) => 'header',
                ($property['inCookie'] ?? false) => 'cookie',
                ($property['inQueryString'] ?? false) => 'querystring',
                default => '',
            };
            $names[$location . "\0" . $property['openApiName']] = $property['name'];
        }

        return $names;
    }

    private function ensureTypeAllowsNull(string $type): string
    {
        // `mixed` already includes null, and saying so twice is a fatal: "Type mixed cannot be marked as
        // nullable since mixed already includes null". Same reason `composePhpTypeHint()` special-cases it.
        if ($type === 'mixed') {
            return 'mixed';
        }

        if (str_starts_with($type, '?') || str_contains($type, '|null')) {
            return $type;
        }

        if (str_contains($type, '|')) {
            return $type . '|null';
        }

        return '?' . $type;
    }

    /**
     * @param array{propertyName: string, mapping: array<array-key, string>} $discriminator
     * @return array{propertyName: string, mappingEntries: array<int, array{value: string, targetClass: string}>}
     */
    private function resolveDiscriminatorRenderData(array $discriminator, string $namespace): array
    {
        // Raw values: the template escapes each where it puts it in quotes (`|php_string`), so escaping
        // here as well would write `it\\\'s` for `it's` — see TemplateEscapingTest.
        $mappingEntries = [];
        foreach ($discriminator['mapping'] as $value => $targetClass) {
            $mappingEntries[] = [
                'value' => (string)$value,
                'targetClass' => $this->emission->formatClassNameForNamespace($targetClass, $namespace),
            ];
        }

        return [
            'propertyName' => $discriminator['propertyName'],
            'mappingEntries' => $mappingEntries,
        ];
    }

    /**
     * Builds the property → {style, explode} map emitted as getParameterStyles().
     * Only parameter-bound properties (path/query/header/cookie) carry serialization
     * style; the deserializer uses it to split delimited array values.
     *
     * @param array<int, SchemaProperty> $properties
     * @return array<int, array{name: string, style: string, explode: string}>
     */
    private function resolveParameterStyleAssignments(array $properties): array
    {
        $result = [];

        foreach ($properties as $property) {
            // Body properties normally have no serialization style — unless an Encoding Object
            // gave them one (a JSON part, or a delimited form field), which the deserializer needs
            // just as much as it needs a query parameter's style.
            $isParameter = ($property['inPath'] ?? false) === true
                || ($property['inQuery'] ?? false) === true
                || ($property['inHeader'] ?? false) === true
                || ($property['inCookie'] ?? false) === true
                || ($property['inQueryString'] ?? false) === true;
            if (!$isParameter && !is_string($property['parameterStyle'] ?? null)) {
                continue;
            }

            $style = $property['parameterStyle'] ?? null;
            $explode = $property['parameterExplode'] ?? null;
            if (!is_string($style) || !is_bool($explode)) {
                continue;
            }
            // The document wrote this string — on a parameter, on a multipart part's `encoding`, or as
            // `x-parameter-style` itself — and it lands in the generated class. Copied as it came,
            // `form'.touch(…).'` closed the quotes and ran on every request that read the parameter.
            if (!in_array($style, self::RUNTIME_PARAMETER_STYLES, true)) {
                throw new RuntimeException(sprintf(
                    'Parameter "%s" has style "%s", which is not an OpenAPI parameter style (%s).',
                    $property['name'],
                    $style,
                    implode(', ', self::RUNTIME_PARAMETER_STYLES),
                ));
            }

            $result[] = [
                'name' => $property['name'],
                'style' => $style,
                'explode' => $explode ? 'true' : 'false',
            ];
        }

        return $result;
    }

    /**
     * Builds the property → allowReserved map emitted as getParameterAllowReserved().
     *
     * @param array<int, SchemaProperty> $properties
     * @return array<int, array{name: string, allowReserved: bool}>
     */
    private function resolveParameterAllowReservedAssignments(array $properties): array
    {
        $result = [];

        foreach ($properties as $property) {
            $isParameter = ($property['inQuery'] ?? false) === true;
            if (!$isParameter) {
                continue;
            }

            if (($property['allowReserved'] ?? false) !== true) {
                continue;
            }

            $result[] = [
                'name' => $property['name'],
                'allowReserved' => true,
            ];
        }

        return $result;
    }

    /**
     * Data for the generated straight-line hydrator, or null when this class cannot have one.
     *
     * Emitted only for a shape the method expresses COMPLETELY: no inheritance, no discriminator,
     * and every property a plain body field with no parameter source, no serialization style, no
     * `readOnly` rule and no default. Everything else keeps the general loop in `DtoDeserializer` —
     * a partially-correct fast path is worse than none, because the two routes would then answer
     * differently and nothing would say so.
     *
     * Note what is NOT in that list: casting, `fieldConstraints`, error wording. Those stay with
     * the deserializer, reached through the `$cast` closure, so the generated method holds no
     * semantics of its own to drift from.
     *
     * @param array<int, SchemaProperty> $properties
     * @param array<int, array<string, mixed>> $constructorParams in the order the constructor declares them
     * @param array{propertyName: string, mapping: array<array-key, string>}|null $discriminator
     * @return array<int, array{name: string, value: string, given: string, wireName: string, required: bool, declaredType: string}>|null
     */
    private function resolveFastHydratorPlan(
        array $properties,
        array $constructorParams,
        ?string $extends,
        ?array $discriminator,
    ): ?array {
        if ($extends !== null || $discriminator !== null || $properties === []) {
            return null;
        }

        // The plan follows the CONSTRUCTOR's parameter order, which is required-first and therefore
        // not the schema's order. Reading it off the property list instead passed a slug where a
        // status was expected — a wrong-type TypeError, caught by the benchmark corpus and missed by
        // 564 generated equivalence cases, none of which interleaved required with optional.
        $byName = [];
        foreach ($properties as $property) {
            $byName[$property['name']] = $property;
        }

        $ordered = [];
        $declaredTypes = [];
        foreach ($constructorParams as $constructorParam) {
            $orderedProperty = $byName[$constructorParam['name']] ?? null;
            if ($orderedProperty === null) {
                return null;
            }
            $ordered[] = $orderedProperty;
            // The constructor's own declared type, carried so the generated method can state it. The
            // `$cast` closure returns `mixed`, so without it a static analyser reads the argument as
            // `mixed|null` against a `string` parameter and reports a null it cannot reach.
            $declaredTypes[$constructorParam['name']] = $constructorParam['type'];
        }
        if (count($ordered) !== count($properties)) {
            return null;
        }

        $plan = [];
        foreach ($ordered as $property) {
            $boundToAParameter = ($property['inPath'] ?? false)
                || ($property['inQuery'] ?? false)
                || ($property['inHeader'] ?? false)
                || ($property['inCookie'] ?? false)
                || ($property['inQueryString'] ?? false);
            if (
                $boundToAParameter
                || ($property['allowReserved'] ?? false)
                || ($property['allowEmptyValue'] ?? null) === false
                || ($property['parameterStyle'] ?? null) !== null
                || ($property['readOnly'] ?? false)
                || $property['default'] !== null
            ) {
                return null;
            }

            // The method's locals are named apart from its parameters (`$data`, `$cast`, `$errors`) and
            // from each other: named after the property itself, a property `data` overwrote the input
            // array, and every key read after it came from null — a TypeError, a 500, for any request
            // DTO with a `data` field that is not its last. Property names are already distinct
            // without regard to case, so the prefixed ones are too.
            $plan[] = [
                'name' => $property['name'],
                'value' => 'valueOf' . ucfirst($property['name']),
                'given' => 'given' . ucfirst($property['name']),
                'wireName' => $property['openApiName'],
                'required' => $property['required'],
                'declaredType' => $declaredTypes[$property['name']],
            ];
        }

        return $plan;
    }

    /**
     * The object-wide keywords this mode carries in `getObjectConstraints()`.
     *
     * Everything here describes the OBJECT, not one of its properties, so no per-property rule can
     * stand in for it. `properties` and `required` are excluded on purpose — see the method below.
     */
    private const array RUNTIME_OBJECT_LEVEL_KEYWORDS = [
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
     * What may stand beside a one-member `allOf` for the class to be read as that member: annotations,
     * and the `type` the member states anyway.
     */
    private const array RUNTIME_UNWRAP_ANNOTATIONS = ['type', 'title', 'description', 'deprecated', 'example', 'examples'];

    /**
     * Schema-level keywords the runtime can enforce, emitted only when the document sets them.
     *
     * `additionalProperties: false` closes the object: a key the schema never declared makes the
     * payload invalid. The hydrating modes cannot see such a key — it is dropped on the way into a
     * typed property — but runtime mode holds the raw body, so here it is enforceable. Emitted as
     * its OWN method rather than a reserved key inside `getConstraints()`, which is a per-PROPERTY
     * map and would collide with a property of that name.
     *
     * Since 2.15.16 the closed flag has company: everything in
     * `RUNTIME_OBJECT_LEVEL_KEYWORDS` above, which is what a document states about the object as a
     * whole and no per-property rule can express.
     *
     * A class spelled as an `allOf` carries what its branches say about the keys of the object too —
     * see `allOfBranchKeyConstraints()`; a lone inline branch is read as the class itself.
     *
     * @param string|null $extends the class this one extends, whose own method it inherits
     * @return array<string, mixed>
     */
    private function resolveObjectConstraints(string $className, ?string $extends = null): array
    {
        $schema = self::withLoneAllOfBranchUnwrapped($this->view->dtoSchemas()[$className] ?? []);
        $extracted = $this->shapes->withConstraintSourceOf(
            className: $className,
            extraction: fn(): array => $this->constraints->extractValidationConstraints($schema),
        );
        $evaluation = $this->parts->unevaluatedPropertiesEvaluation(schema: $schema, extracted: $extracted);

        // `unevaluatedProperties: false` closes the object on the declared names only while nothing else
        // evaluates a key. An `additionalProperties` beside it evaluates every key it is asked about, so
        // the keyword has nothing left to refuse; an in-place applicator evaluates keys the class never
        // declares — that case is the validator's, through the evaluation slot below.
        $additional = array_key_exists('additionalProperties', $schema) ? $schema['additionalProperties'] : null;
        $hasAdditional = array_key_exists('additionalProperties', $schema);
        $closedByUnevaluated = array_key_exists('unevaluatedProperties', $schema) && $schema['unevaluatedProperties'] === false;
        $closed = $additional === false || ($closedByUnevaluated && !$hasAdditional && $evaluation === []);

        $objectConstraints = $closed ? ['additionalProperties' => false] : [];
        if ($evaluation !== []) {
            $objectConstraints = [...$objectConstraints, ...$evaluation];
            if (array_key_exists('unevaluatedProperties', $extracted) && !$hasAdditional) {
                $objectConstraints['unevaluatedProperties'] = $extracted['unevaluatedProperties'];
            }
        }

        // The keywords a document states about the OBJECT AS A WHOLE. Until 2.15.16 this slot carried
        // the closed-object flag and nothing else, so `minProperties`, `dependentRequired`, `not` and a
        // conditional written at the top level of a component were emitted NOWHERE in this mode and
        // checked by nothing — measured against Symfony and yii3, which refused the same payloads.
        //
        // `properties` and `required` are deliberately absent: the per-property map and the required
        // flags already own them, and repeating them here would report every violation twice. What is
        // left is exactly what no per-property rule can express. (The evaluation slot above carries the
        // NAMES over empty schemas, which check nothing.)
        foreach (self::RUNTIME_OBJECT_LEVEL_KEYWORDS as $keyword) {
            if (array_key_exists($keyword, $extracted)) {
                $objectConstraints[$keyword] = $extracted[$keyword];
            }
        }

        // An `anyOf` / `oneOf` beside the `allOf` the class is built from judges the object as a whole,
        // and nothing else carried it: `{allOf: [$ref Base, …], anyOf: [{required: [a]}, {required: [b]}]}`
        // accepted `{}`.
        $objectConstraints = [...$objectConstraints, ...$this->constraints->classLevelUnionsBesideAllOf(className: $className, extracted: $extracted)];

        // What the `allOf` branches say about the keys: `allOf: [{properties: {crane}, additionalProperties:
        // false}, …]` emitted nothing here and the stray key was dropped unchecked. The evaluation slot
        // carries the branches itself where `unevaluatedProperties` reads them. The parent the class
        // extends brings its own; an `allOf` it already carries is kept in front, not overwritten.
        $branchParts = $evaluation === [] ? $this->parts->allOfBranchKeyConstraints(
            schema: $schema,
            className: $className,
            objectKeywords: self::RUNTIME_OBJECT_LEVEL_KEYWORDS,
            inheritedParent: $extends,
        ) : [];
        if ($branchParts !== []) {
            $inherited = $extends === null ? [] : ($this->resolveObjectConstraints($extends, $this->parts->allOfParentOf($extends))['allOf'] ?? []);
            $objectConstraints['allOf'] = [...(is_array($inherited) ? array_values($inherited) : []), ...$branchParts];
        }

        // A `required` name the class does not declare — the one exception to "`required` is not
        // here": no property carries a flag for it, so nothing else would ask. The deserializer asks
        // it of the raw body; a component's own list and the root's were checked by nothing, and
        // `{"vole": "x"}` was built into a class that requires `panda`.
        $undeclaredRequired = $this->parts->undeclaredRequiredNamesOfClass(schema: $schema, sourceClass: $className);
        if ($undeclaredRequired !== []) {
            $objectConstraints['required'] = $undeclaredRequired;
        }

        // A SCHEMA for the keys the class does not declare: each such value must match it. Not
        // emitted, an `{"a":1,"b":2}` against `additionalProperties: {type: string}` was accepted.
        // A reference first: beside a `nullable` the extraction keeps the `nullable` alone (it leaves a
        // reference to what hydrates it), and the class it names went unchecked.
        $extraIsReference = is_array($schema['additionalProperties'] ?? null) && array_key_exists('$ref', $schema['additionalProperties']);
        if (!$closed && !$extraIsReference && is_array($schema['additionalProperties'] ?? null) && is_array($extracted['additionalProperties'] ?? null)) {
            $objectConstraints['additionalProperties'] = $extracted['additionalProperties'];
        } elseif (!$closed && $extraIsReference) {
            $extraSchema = $schema['additionalProperties'];
            // `additionalProperties: {$ref: Gear}`: on a property such a map is typed and hydrated, so
            // the extraction leaves the reference alone — but beside named properties nothing
            // materializes the extra keys, and the key was neither checked against Gear nor kept.
            //
            // A reference to a generated class is checked BY that class: the deserializer hydrates
            // each extra value through it and keeps what was sent. An inlined copy stops after a few
            // levels of a component that holds itself, and accepted a wrong value below that.
            $extraClass = $this->extraPropertiesDtoClass(className: $className, schema: $extraSchema);
            if ($extraClass !== null) {
                $objectConstraints['additionalProperties'] = ['x-php-dto' => $extraClass['class']]
                    + ($extraClass['nullable'] ? ['nullable' => true] : []);

                return $objectConstraints;
            }
            $extraKeys = $this->shapes->withConstraintSourceOf(
                className: $className,
                extraction: fn(): array => $this->constraints->extractValidationConstraints($this->nested->inlineNestedContainerValidation(
                    schema: $extraSchema,
                    belowMaterialization: true,
                )),
            );
            if ($extraKeys !== []) {
                $objectConstraints['additionalProperties'] = $extraKeys;
            }
        }

        return $objectConstraints;
    }

    /**
     * A class schema that is nothing but a one-member `allOf` of an inline schema, beside annotations,
     * read as that member — `{allOf: [{properties: {crane}, additionalProperties: false}]}` says what
     * the member says. The closure and an `additionalProperties` schema then go through the class's own
     * slots, so an extra key a schema admits is kept and written back as in the plain spelling.
     *
     * @param array<string, mixed> $schema
     * @return array<string, mixed>
     */
    private static function withLoneAllOfBranchUnwrapped(array $schema): array
    {
        $allOf = $schema['allOf'] ?? null;
        if (!is_array($allOf) || count($allOf) !== 1) {
            return $schema;
        }
        $member = $allOf[array_key_first($allOf)];
        if (!is_array($member) || array_key_exists('$ref', $member)) {
            return $schema;
        }
        $unwrapped = [];
        foreach ($schema as $keyword => $value) {
            if ($keyword === 'allOf') {
                continue;
            }
            if (!in_array($keyword, self::RUNTIME_UNWRAP_ANNOTATIONS, true)) {
                return $schema;
            }
            $unwrapped[$keyword] = $value;
        }
        foreach ($member as $keyword => $value) {
            $unwrapped[(string)$keyword] = $value;
        }

        return self::withLoneAllOfBranchUnwrapped($unwrapped);
    }

    /**
     * The fully qualified generated class a `{$ref: X}` names, when X is an object DTO the deserializer
     * can hydrate — not an enum, not a union interface, not a scalar alias — and whether null is
     * allowed instead: X is nullable, or the reference says so. Annotations beside the reference
     * (`description`, `title`, …) do not change what it points at.
     *
     * @param array<mixed> $schema
     * @return array{class: string, nullable: bool}|null
     */
    private function extraPropertiesDtoClass(string $className, array $schema): ?array
    {
        $ref = $schema['$ref'] ?? null;
        if (!is_string($ref)) {
            return null;
        }
        foreach (array_keys($schema) as $keyword) {
            if ($keyword !== '$ref' && !in_array($keyword, SchemaBranches::ALIAS_ANNOTATION_KEYWORDS, true)) {
                return null;
            }
        }
        $refClass = $this->nested->nestedRefClassName($ref, $this->shapes->getSchemaSourceFile($className));
        $refSchema = $refClass === null ? null : $this->view->dtoSchemas()[$refClass] ?? null;
        if (
            $refClass === null
            || !is_array($refSchema)
            || array_key_exists($refClass, $this->view->enumSchemas())
            || array_key_exists('oneOf', $refSchema)
            || array_key_exists('anyOf', $refSchema)
            || !($this->shapes->soleTypeBesidesNull($refSchema['type'] ?? null) === 'object' || array_key_exists('properties', $refSchema) || array_key_exists('allOf', $refSchema))
        ) {
            return null;
        }

        return [
            'class' => ltrim(($this->view->schemaNamespaces()[$refClass] ?? $this->view->baseNamespace()) . '\\' . $refClass, '\\'),
            'nullable' => $this->schemaClassifier->honoursNullable($schema) || $this->schemaClassifier->declaresNull($refSchema),
        ];
    }

    /**
     * A property the class declares again over its parent's keeps the parent's rules as well: a member
     * of a union component with `properties` of its own extends that component, and JSON Schema applies
     * both schemas to the value — `Parcel.value: {minimum: 0}` beside `Mail.value: {type: integer}`
     * refused nothing below zero once the member's constraints replaced the parent's. An `allOf` child
     * already arrives with the two merged, and then nothing is added. A keyword both give differently
     * goes along as one more `allOf` branch. Generator markers (`x-…`) and `nullable` stay the class's.
     *
     * @param array<int, SchemaProperty> $properties
     * @param array<string, SchemaProperty> $parentByName
     * @return array<int, array{name: string, value: string}>
     */
    private function resolveConstraintAssignments(array $properties, array $parentByName = []): array
    {
        $result = [];

        foreach ($properties as $property) {
            $constraints = $property['constraints'] ?? [];
            $inherited = $parentByName[$property['name']]['constraints'] ?? [];
            $differing = [];
            foreach ($inherited as $keyword => $value) {
                // Generator markers and the 3.0 `nullable` describe the PHP side of one class, not a
                // rule both apply.
                if (str_starts_with($keyword, 'x-') || $keyword === 'nullable') {
                    continue;
                }
                if (!array_key_exists($keyword, $constraints)) {
                    $constraints[$keyword] = $value;
                } elseif ($constraints[$keyword] !== $value) {
                    $differing[$keyword] = $value;
                }
            }
            if ($differing !== []) {
                $constraints['allOf'] = [...(is_array($constraints['allOf'] ?? null) ? $constraints['allOf'] : []), $differing];
            }
            if ($constraints === []) {
                continue;
            }

            $result[] = [
                'name' => $property['name'],
                'value' => $this->renderPhpLiteral($this->foldsNamedByWireSchema($constraints)),
            ];
        }

        return $result;
    }

    private function renderPhpLiteral(mixed $value): string
    {
        if ($value === null) {
            return 'null';
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if (is_int($value) || is_float($value)) {
            return PhpEmission::numericLiteral($value);
        }

        if (is_string($value)) {
            $escaped = PhpEmission::escapeSingleQuoted($value);
            return "'" . $escaped . "'";
        }

        if (is_array($value)) {
            $items = [];
            $isList = array_is_list($value);
            foreach ($value as $key => $item) {
                $itemLiteral = $this->renderPhpLiteral($item);
                if (is_string($key)) {
                    $escapedKey = PhpEmission::escapeSingleQuoted($key);
                    $items[] = "'" . $escapedKey . "' => " . $itemLiteral;
                    continue;
                }
                // An integer key of a map — a discriminator mapping's `"1"`, decoded — keeps its key:
                // dropped, the map came out as a list and its tags as 0, 1, ….
                if (!$isList) {
                    $items[] = $key . ' => ' . $itemLiteral;
                    continue;
                }

                $items[] = $itemLiteral;
            }

            return '[' . implode(', ', $items) . ']';
        }

        return 'null';
    }

    /**
     * @param array<string, mixed> $constraints
     */
    private function formatConstraintsForDocBlock(array $constraints): ?string
    {
        if ($constraints === []) {
            return null;
        }

        $priority = [
            'minimum',
            'exclusiveMinimum',
            'maximum',
            'exclusiveMaximum',
            'multipleOf',
            'minLength',
            'maxLength',
            'pattern',
            'format',
            'minItems',
            'maxItems',
            'uniqueItems',
            'contains',
            'minContains',
            'maxContains',
            'oneOf',
            'anyOf',
            'if',
            'then',
            'else',
        ];

        $parts = [];
        foreach ($priority as $key) {
            if (!array_key_exists($key, $constraints)) {
                continue;
            }

            $value = $constraints[$key];
            if (is_bool($value)) {
                $parts[] = $key . '=' . ($value ? 'true' : 'false');
                continue;
            }

            if (is_array($value)) {
                if (in_array($key, ['oneOf', 'anyOf'], true)) {
                    $formattedUnion = $this->formatUnionConstraintsForDocBlock($key, $value);
                    if ($formattedUnion !== null) {
                        $parts[] = $formattedUnion;
                    }
                    continue;
                }

                $parts[] = $key . '=' . json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                continue;
            }

            $parts[] = $key . '=' . (string)$value;
        }

        if ($parts === []) {
            return null;
        }

        return implode(', ', $parts);
    }

    /**
     * @param array<int, mixed> $variants
     */
    private function formatUnionConstraintsForDocBlock(string $keyword, array $variants): ?string
    {
        $formattedVariants = [];

        foreach ($variants as $variant) {
            if (!is_array($variant)) {
                continue;
            }

            $variantText = $this->formatFlatConstraintsForDocBlock($variant);
            if ($variantText === null) {
                continue;
            }

            $formattedVariants[] = '(' . $variantText . ')';
        }

        if ($formattedVariants === []) {
            return null;
        }

        return $keyword . '=' . implode(' | ', $formattedVariants);
    }

    /**
     * @param array<string, mixed> $constraints
     */
    private function formatFlatConstraintsForDocBlock(array $constraints): ?string
    {
        $priority = [
            'type',
            'minimum',
            'exclusiveMinimum',
            'maximum',
            'exclusiveMaximum',
            'multipleOf',
            'minLength',
            'maxLength',
            'pattern',
            'format',
            'minItems',
            'maxItems',
            'uniqueItems',
            'contains',
            'minContains',
            'maxContains',
            'if',
            'then',
            'else',
        ];

        $parts = [];
        foreach ($priority as $key) {
            if (!array_key_exists($key, $constraints)) {
                continue;
            }

            $value = $constraints[$key];
            if (is_bool($value)) {
                $parts[] = $key . '=' . ($value ? 'true' : 'false');
                continue;
            }

            if (is_array($value)) {
                $parts[] = $key . '=' . json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                continue;
            }

            $parts[] = $key . '=' . (string)$value;
        }

        if ($parts === []) {
            return null;
        }

        return implode(', ', $parts);
    }

    /**
     * The wire form of a temporal union's value: a date-only union writes `Y-m-d`, a date-time-only one
     * RFC 3339, and `[date, date-time]` writes a UTC midnight — what the date branch reads a date as —
     * back as the date it was. A value of a non-temporal branch, and null, go out unchanged.
     *
     * @param list<string> $formats
     */
    private function temporalUnionOutput(string $getter, array $formats): string
    {
        $value = sprintf('$this->%s()', $getter);
        $date = "\$temporal->format('Y-m-d')";
        // Sub-seconds only when there are some, as `DtoNormalizer` writes a date-time.
        $dateTime = "(\$temporal->format('u') === '000000' ? \$temporal->format('Y-m-d\\TH:i:sP') : \$temporal->format('Y-m-d\\TH:i:s.uP'))";
        $written = match (true) {
            !in_array('date-time', $formats, true) => $date,
            !in_array('date', $formats, true) => $dateTime,
            default => sprintf("(\$temporal->format('H:i:s.u') === '00:00:00.000000' && \$temporal->getOffset() === 0 ? %s : %s)", $date, $dateTime),
        };

        return sprintf('($temporal = %s) instanceof \DateTimeInterface ? %s : $temporal', $value, $written);
    }

    /** `array<string, array<string, V>>`: a map whose values are maps themselves. */
    private function describesMapOfMaps(?string $docType): bool
    {
        if ($docType === null || preg_match('/^\??array<(.*)>$/is', trim($docType), $matches) !== 1) {
            return false;
        }

        $inner = trim($matches[1]);
        $depth = 0;
        $length = strlen($inner);
        for ($i = 0; $i < $length; $i++) {
            $character = $inner[$i];
            if ($character === '<') {
                $depth++;
            } elseif ($character === '>') {
                $depth--;
            } elseif ($character === ',' && $depth === 0) {
                return preg_match('/^\??array<[^<>]*,/is', trim(substr($inner, $i + 1))) === 1;
            }
        }

        return false;
    }

    /**
     * Whether a doc type describes a LIST whose items are maps — `array<array<string, V>>`, as
     * opposed to a map itself (`array<string, V>`) or a list of scalars (`array<V>`).
     */
    private function describesListOfMaps(?string $docType): bool
    {
        if ($docType === null || preg_match('/^\??(?:array|list)<(.*)>$/is', trim($docType), $matches) !== 1) {
            return false;
        }

        $inner = trim($matches[1]);

        // A depth-0 comma means this type is a map itself, not a list.
        $depth = 0;
        $length = strlen($inner);
        for ($i = 0; $i < $length; $i++) {
            $character = $inner[$i];
            if ($character === '<') {
                $depth++;
            } elseif ($character === '>') {
                $depth--;
            } elseif ($character === ',' && $depth === 0) {
                return false;
            }
        }

        // The item is a map when it is itself a generic carrying a key type.
        return preg_match('/^\??(?:array|list)<[^<>]*,/is', $inner) === 1;
    }

    /**
     * Retypes a temporal array/map docblock type to what the getter actually returns: strings.
     *
     * `array<DateTimeImmutable>` becomes `array<string>`, `array<string, DateTimeImmutable>` becomes
     * `array<string, string>`. The item type is the only place that name can occur in this docblock,
     * so a plain replacement is exact.
     */
    private function replaceTemporalItemTypeWithString(string $docType): string
    {
        return str_replace('DateTimeImmutable', 'string', $docType);
    }

    /**
     * @param SchemaProperty $parentProperty
     * @param SchemaProperty $childProperty
     */
    private function isPropertyOverrideCompatible(array $parentProperty, array $childProperty): bool
    {
        if ($parentProperty['type'] !== $childProperty['type']) {
            return false;
        }

        if (!$parentProperty['nullable'] && $childProperty['nullable']) {
            return false;
        }

        return true;
    }

    private function normalizeProvidedFlagName(string $propertyName): string
    {
        return $this->details->normalizeTrackingFlagName($propertyName, 'Provided');
    }
}
