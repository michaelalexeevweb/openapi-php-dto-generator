<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Command\Mode;

use OpenapiPhpDtoGenerator\Command\Emit\DtoParts;
use OpenapiPhpDtoGenerator\Command\Emit\LaravelPropertyRules;
use OpenapiPhpDtoGenerator\Command\Emit\LaravelValidationRules;
use OpenapiPhpDtoGenerator\Command\Emit\PhpEmission;
use OpenapiPhpDtoGenerator\Command\Emit\SchemaInterpreterRenderer;
use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Command\Generation\GenerationConfig;
use OpenapiPhpDtoGenerator\Command\Generation\RenderedClass;
use OpenapiPhpDtoGenerator\Command\Generation\SchemaRegistryView;
use OpenapiPhpDtoGenerator\Command\Schema\PropertyDetails;
use OpenapiPhpDtoGenerator\Command\Schema\SchemaPlacement;
use OpenapiPhpDtoGenerator\Command\Schema\SchemaShapes;
use OpenapiPhpDtoGenerator\Command\Schema\TypeResolver;
use OpenapiPhpDtoGenerator\Command\Schema\UnionModel;
use OpenapiPhpDtoGenerator\Command\Schema\WireSchema;
use RuntimeException;

/**
 * Laravel-mode emitter: a plain DTO that carries a `rules()` array for `illuminate/validation`.
 *
 * The target is deliberately FIRST-PARTY. `FormRequest` and the validator ship with the framework, so
 * the generated code needs nothing installed — no `spatie/laravel-data`, and none of this package
 * either. An application wires it up in one line:
 *
 *     public function rules(): array { return UserPostRequestData::rules(); }   // in its FormRequest
 *     $dto = UserPostRequestData::fromValidated($request->validated());
 *
 * What Laravel's rule vocabulary CANNOT express (composition, conditionals, `contains`,
 * `unevaluated*`, `content*`, `propertyNames`, `discriminator`) is not silently dropped: those
 * keywords are collected per document and reported through `getGenerationWarnings()` until the
 * interpreter emitter is shared with the Symfony renderer — see `.todo.codegeneration_laravel`, M2.
 *
 * Made per run with the run's config, state and services (`DtoGenerator::beginRun()`).
 *
 * @phpstan-import-type SchemaProperty from GenerateDtoCommand
 * @phpstan-type LaravelParam array{declaredType: string, docType: ?string, name: string, required: bool,
 *     openApiName: string, default: string, docDescription: ?string, getter: string,
 *     providedGetter: string, temporalGetterBody: ?string, temporalObjectGetter: string,
 *     temporalGetterReturnType: string, temporalGetterDocType: ?string, temporalObjectDocType: ?string,
 *     isTemporal: bool, isTemporalItems: bool, isEnum: bool, isDto: bool, itemClass: ?string,
 *     isDtoList: bool, toArrayExpression: string, needsIntCoercion: bool}
 *
 * @internal
 */
final class LaravelEmitter implements ModeEmitter
{
    /**
     * The classes each class's payload shape names (through union members), for telling a cyclic edge
     * from a plain one. This emitter's alone, and new with every run.
     *
     * @var array<string, list<string>>
     */
    private array $laravelPayloadEdgesCache = [];

    /** The wire-format trait's helpers a class may call; one called means the class `use`s the trait. */
    private const array LARAVEL_WIRE_FORMAT_TRAIT_HELPERS = ['openApiIntIfIntegral', 'openApiIntValue', 'openApiFloatValue', 'openApiBoolValue', 'openApiDate', 'openApiJsonObjects', 'openApiJsonValue'];

    /**
     * Whether a rendered class carries the interpreter, so its FormRequest knows whether there is a
     * `withValidator()` to forward. Filled while the DTO is rendered, read when its FormRequest is.
     *
     * @var array<string, bool>
     */
    private array $laravelClassesWithInterpreter = [];

    public function __construct(
        private readonly GenerationConfig $config,
        private readonly SchemaRegistryView $view,
        private readonly SchemaPlacement $placement,
        private readonly PhpEmission $emission,
        private readonly SchemaShapes $shapes,
        private readonly UnionModel $unions,
        private readonly PropertyDetails $details,
        private readonly TypeResolver $types,
        private readonly SchemaInterpreterRenderer $interpreter,
        private readonly DtoParts $parts,
        private readonly LaravelValidationRules $laravelRules,
        private readonly LaravelPropertyRules $propertyRules,
        private readonly WireSchema $wire,
    ) {
    }

    /** The interpreter spells the branch out (`LaravelValidationRules`), as laravel-data does. */
    public function unionRefBranchChecks(string $ref, string $qualifiedBranchClass, ?array $definition): array
    {
        return $this->laravelRules->laravelSpelledOutRefBranch($ref);
    }

    public function beginRendering(): void
    {
        $this->resetLaravelRenderState();
    }

    public function renderDto(string $namespace, string $className, array $schemaMetadata): RenderedClass
    {
        // Laravel DTOs are flattened for the same reason Symfony ones are: the payload is validated as
        // one flat rule set and hydrated by a single factory, so a partially initialised parent would
        // have nothing to hydrate it.
        $this->propertyRules->assertLaravelPathTreeFits($className);
        $rendered = $this->interpreter->recordingTraitUses(fn(): string => $this->renderLaravelDtoClass(
            namespace: $namespace,
            className: $className,
            properties: $this->unions->laravelWithClasslessObjectUnionsHeld($this->parts->flattenedProperties($className, $schemaMetadata['properties'])),
            unionTypes: $schemaMetadata['unionTypes'],
            discriminator: $schemaMetadata['discriminator'] ?? null,
            isAbstract: $schemaMetadata['abstract'] ?? false,
        ));

        return new RenderedClass(code: $rendered['code'], traits: $rendered['traits'], warnings: []);
    }

    /** The FormRequest: the first-party entry point for an INCOMING payload. */
    public function companions(string $namespace, string $className): array
    {
        if (!$this->laravelEmitsFormRequestFor($className)) {
            return [];
        }

        return [$className . 'FormRequest' => $this->renderLaravelFormRequestClass($namespace, $className)];
    }

    public function renderTrait(string $traitName, string $namespace): string
    {
        return $traitName === $this->interpreter->wireFormatTraitName()
            ? $this->renderLaravelWireFormatTrait($namespace)
            : $this->laravelRules->renderLaravelValidationTrait(namespace: $namespace, traitName: $traitName);
    }

    public function endRendering(): array
    {
        return [];
    }

    /**
     * @param array<int, SchemaProperty> $properties
     * @param array<int, string> $unionTypes
     * @param array<string, mixed>|null $discriminator
     */
    private function renderLaravelDtoClass(
        string $namespace,
        string $className,
        array $properties,
        array $unionTypes,
        ?array $discriminator,
        bool $isAbstract = false,
    ): string {
        // A union schema is an interface in Symfony mode for the serializer's sake; here nothing
        // resolves it automatically, so the same shape is used and the members implement it. A
        // DISCRIMINATED union arrives as an abstract base with no unionTypes — it is the same interface,
        // and the generated hydration switches on the discriminator to pick a member.
        if ($unionTypes !== [] || ($isAbstract && is_array($discriminator))) {
            return $this->renderLaravelUnionInterface($namespace, $className, $unionTypes, $discriminator);
        }
        // The allOf pattern: the base is the interface its variants implement, with the getters of its
        // own properties, which every variant inherits.
        if ($this->propertyRules->laravelIsAllOfDiscriminatorBase($className)) {
            return $this->renderLaravelUnionInterface(
                namespace: $namespace,
                className: $className,
                unionTypes: [],
                discriminator: $this->view->discriminatorSchemas()[$className],
                sharedProperties: $properties,
            );
        }

        return $this->renderLaravelPlainDtoClass($namespace, $className, $properties);
    }

    /**
     * The class itself: what its properties state, the interpreter beside the rules, the interfaces it
     * implements, and the template that holds them.
     *
     * @param array<int, SchemaProperty> $properties
     */
    private function renderLaravelPlainDtoClass(string $namespace, string $className, array $properties): string
    {
        // A parameters DTO is handed the request BODY as `$rawJson` by its FormRequest; a body field that
        // happens to share a parameter's name says nothing about that parameter.
        $readsRawBody = !array_key_exists($className, $this->view->parameterPayloadClasses());
        $parts = $this->laravelCollectProperties($namespace, $className, $properties, $readsRawBody);
        $useStatements = $parts['useStatements'];
        $params = $parts['params'];
        $scalarTypePaths = $parts['scalarTypePaths'];
        $listOrMapKeys = $parts['listOrMapKeys'];

        // Everything the rule vocabulary cannot express is enforced by the emitted interpreter, entered
        // from `withValidator()`. The rules stay the native, translatable first line; the interpreter is
        // the authority on the rest of the schema.
        $objectShapePaths = array_values(array_unique($parts['objectShapePaths']));
        $nestedVars = $this->propertyRules->laravelNestedTemplateVars(
            className: $className,
            nestedChildren: $parts['nestedChildren'],
            objectPaths: $objectShapePaths,
            scalarPaths: $scalarTypePaths,
            checksScalarPaths: $readsRawBody,
        );
        $checksPaths = $nestedVars['checksObjectPaths'] || $nestedVars['checksScalarPaths'];

        $interpreter = $this->laravelInterpreterParts($className, $properties, $readsRawBody);
        $hasWithValidator = $interpreter['consts'] !== '' || $checksPaths;
        $this->laravelClassesWithInterpreter[$className] = $hasWithValidator;
        // `withValidator()` is emitted for every class now (it keeps `validated()` containers whole). The
        // template names the validator, the FormRequest base and PHP's own classes in full, so a schema
        // called `Validator` or `JsonSerializable` gets them under an alias instead of a fatal.
        $this->emission->importLibraryClass(fqcn: 'Illuminate\Validation\Validator', namespace: $namespace, useStatements: $useStatements);
        // The template spells `\stdClass` out; the import shortens it unless the document owns a
        // `StdClass` here, where the import would be a fatal and the full name is the only safe one.
        $freeFormPaths = array_values(array_unique($parts['freeFormPaths']));
        // Below a level where the schema holds itself the paths come from the body, as the shape
        // checks' do — through `rawNodesAt()`, which those checks bring.
        $recursiveFreeForm = $readsRawBody
            && $nestedVars['reachesRecursion']
            && $checksPaths
            && $this->laravelReachesFreeFormClass($className);
        $listOrMapPaths = array_values(array_unique($parts['listOrMapPaths']));
        // A judged class has no shape checks of its own (the wire schema owns them), so they bring no `\stdClass`.
        if ((($checksPaths && !$interpreter['judgesWire']) || $freeFormPaths !== [] || $recursiveFreeForm || $listOrMapPaths !== [] || $listOrMapKeys !== []) && !$this->emission->namespaceDeclaresClass('stdClass', $namespace)) {
            $useStatements[] = 'stdClass';
        }

        $interfaces = $this->laravelInterfaceParts($className, $namespace, $useStatements);

        $useStatements = array_values(array_unique($useStatements));
        sort($useStatements);

        return $this->interpreter->withGeneratedTraitUses(
            php: $this->emission->renderPhpTemplate(templateName: 'dto.laravel.php.twig', context: [
                'namespace' => $namespace,
                'imports' => $useStatements,
                'className' => $className,
                'parameterReads' => $this->laravelRules->laravelParameterReads($properties),
                'rulesKeyType' => $this->laravelRules->laravelRulesKeyType(array_column($parts['rules'], 'path')),
                'rootIsObject' => $readsRawBody && array_key_exists($className, $this->view->requestPayloadClasses()),
                'implementedInterfaces' => $interfaces['implementedInterfaces'],
                'redeclaresUnionMemberList' => $this->parts->redeclaresUnionMemberList($className),
                'parameterLocations' => $this->laravelParameterLocations($className),
                'ownDiscriminatorProperty' => $interfaces['ownDiscriminator']['property'] ?? null,
                'ownDiscriminatorVariants' => $interfaces['ownVariants'],
                'ownDiscriminatorUnions' => array_map(PhpEmission::shortClassName(...), $interfaces['ownDiscriminator']['unions'] ?? []),
                'interpreterConstsBlock' => $interpreter['consts'],
                'judgesWire' => $interpreter['judgesWire'],
                ...$this->laravelWireJudgeContext($properties),
                // Emit the object-level pass only where the document actually states something about the
                // object: otherwise every class with an interpreter would carry three inert lines.
                'hasObjectConstraints' => $interpreter['hasObjectConstraints'],
                'usesInterpreter' => $interpreter['consts'] !== '',
                'foldsReadableGuard' => $interpreter['foldsReadableGuard'],
                'interpreterTraitUse' => SchemaInterpreterRenderer::GENERATED_TRAIT_USES_PLACEHOLDER,
                ...$this->laravelSourceContext($className),
                'params' => $params,
                'toArrayParams' => $this->parts->inSchemaOrder($className, $params),
                'heldContainersLiteral' => $interpreter['judgesWire'] ? $this->laravelHeldContainersLiteral($className, $properties) : null,
                'readsHeldRawObjects' => $interpreter['judgesWire'] && $this->parts->openObjectKeyFlags($properties, $this->wire->openObjectKeys($className)) !== [],
                'payloadAlias' => $this->laravelPayloadAlias($className),
                'payloadShape' => $this->laravelPayloadShapeOf($className, $properties, $params, $parts['payloadEntries']),
                'payloadImports' => $parts['payloadImports'],
                'rules' => $parts['rules'],
                'hydrators' => $parts['hydrators'],
                'ignoredKeys' => $parts['ignoredKeys'],
                ...$this->laravelWireHelperContext($properties, $params),
                'objectShapePaths' => $objectShapePaths,
                'scalarTypePaths' => $scalarTypePaths,
                'readsEmptyContainers' => $interpreter['readsEmptyContainers'],
                'readsRawJsonShapes' => $interpreter['readsRawJsonShapes'],
                'freeFormPaths' => $freeFormPaths,
                'recursiveFreeForm' => $recursiveFreeForm,
                'listOrMapPaths' => $listOrMapPaths,
                'listOrMapKeys' => $listOrMapKeys,
                'arrayLevels' => $parts['arrayLevels'],
                'collectsFreeFormPaths' => $readsRawBody,
                // The DTO's docblock points to the FormRequest generated for it, where there is one, rather
                // than showing how to write one by hand.
                'generatedFormRequest' => $this->laravelEmitsFormRequestFor($className) ? $className . 'FormRequest' : null,
                'rawPathsEscapeDots' => $nestedVars['nestedPathsEscapeDots'] || array_filter(
                    array: [...$objectShapePaths, ...array_keys($scalarTypePaths)],
                    callback: static fn(string $rawPath): bool => str_contains($rawPath, '\.'),
                ) !== [],
                ...$nestedVars,
                'unionMembers' => null,
                'interfaceExtends' => [],
            ]),
            usesValidation: $interpreter['consts'] !== '',
            // Every DTO implements `JsonSerializable` through it.
            usesWireFormat: true,
            validationHelpers: [],
            wireHelpers: [...LaravelValidationRules::LARAVEL_SHARED_TRAIT_HELPERS, ...self::LARAVEL_WIRE_FORMAT_TRAIT_HELPERS],
        );
    }

    /**
     * What the properties of a class state, gathered in one pass: constructor parameters, rules,
     * hydrators, the paths the wire-shape checks read, the payload's shape and the imports.
     *
     * @param array<int, SchemaProperty> $properties
     * @param bool $readsRawBody whether the class is handed the request body (a parameters DTO is not)
     * @return array{
     *     useStatements: list<string>,
     *     params: list<LaravelParam>,
     *     rules: list<array{path: string, rules: string}>,
     *     hydrators: list<array{name: string, expression: string}>,
     *     ignoredKeys: list<string>,
     *     objectShapePaths: list<string>,
     *     scalarTypePaths: array<string, string>,
     *     freeFormPaths: list<string>,
     *     listOrMapPaths: list<string>,
     *     listOrMapKeys: list<string>,
     *     arrayLevels: array<array-key, int>,
     *     nestedChildren: list<array{class: string, suffix: string}>,
     *     payloadImports: array<string, string>,
     *     payloadEntries: array<string, array{optional: bool, type: string}>,
     * }
     */
    private function laravelCollectProperties(string $namespace, string $className, array $properties, bool $readsRawBody): array
    {
        $useStatements = [];
        $params = [];
        $rules = [];
        $hydrators = [];
        $ignoredKeys = [];

        $objectShapePaths = [];
        $scalarTypePaths = [];
        $freeFormPaths = [];
        $listOrMapPaths = [];
        $listOrMapKeys = [];
        $arrayLevels = [];
        $nestedChildren = [];
        $payloadImports = [];
        $payloadEntries = [];
        foreach ($properties as $property) {
            $param = $this->resolveLaravelParam($property, $namespace);
            $params[] = $param;
            $payloadType = $this->laravelPayloadPropertyType(
                property: $property,
                ownerClass: $className,
                namespace: $namespace,
                imports: $payloadImports,
            );
            // Two parameters of one name in different places (a query `tenant` and a header `tenant`) are
            // one key of the validated array: it is optional unless both require it, and either type.
            $earlier = $payloadEntries[$property['openApiName']] ?? null;
            $payloadEntries[$property['openApiName']] = $earlier === null
                ? ['optional' => !$param['required'], 'type' => $payloadType]
                : [
                    'optional' => $earlier['optional'] || !$param['required'],
                    'type' => $earlier['type'] === $payloadType ? $payloadType : $earlier['type'] . '|' . $payloadType,
                ];
            $rules[] = [
                'path' => $this->propertyRules->laravelPathSegment($property['openApiName']),
                'rules' => $this->propertyRules->laravelRulesLiteral($this->propertyRules->laravelRulesForProperty($property, true)),
            ];
            foreach ($this->propertyRules->laravelItemRulesForProperty($property) as $path => $itemRules) {
                $rules[] = ['path' => $path, 'rules' => $this->propertyRules->laravelRulesLiteral($itemRules)];
            }
            $child = $this->propertyRules->laravelComposedChild($property);
            if ($child !== null) {
                $nestedChildren[] = $child;
            } else {
                foreach ($this->propertyRules->laravelNestedRules($property, [$className]) as $path => $nestedRules) {
                    $rules[] = ['path' => $path, 'rules' => $this->propertyRules->laravelRulesLiteral($nestedRules)];
                }
            }
            foreach ($this->propertyRules->laravelObjectShapePaths($property, '', [$className], recurse: $child === null) as $objectPath) {
                $objectShapePaths[] = $objectPath;
            }
            if ($readsRawBody) {
                foreach ($this->propertyRules->laravelScalarTypePaths($property, '', [$className], recurse: $child === null) as $scalarPath => $scalarType) {
                    $scalarTypePaths[$scalarPath] = $scalarType;
                }
            }
            if ($readsRawBody) {
                foreach ($this->propertyRules->laravelFreeFormPaths(property: $property, prefix: '', visitedClasses: [$className], depth: 0) as $freeFormPath) {
                    $freeFormPaths[] = $freeFormPath;
                }
            }
            if ($readsRawBody) {
                foreach ($this->laravelRules->laravelListOrMapPaths(property: $property, prefix: '', visitedClasses: [$className], depth: 0) as $listOrMapPath) {
                    $listOrMapPaths[] = $listOrMapPath;
                }
            }
            if ($this->parts->holdsJsonObjectAsList($property) && ($property['writeOnly'] ?? null) !== true) {
                $listOrMapKeys[] = $property['openApiName'];
            }
            $hydrators[] = $this->laravelHydratorFor($property, $param);
            $arrayLevel = $this->laravelArrayLevel($property, $param);
            if ($arrayLevel !== null) {
                $arrayLevels[$property['openApiName']] = $arrayLevel;
            }
            if (($property['readOnly'] ?? null) === true) {
                $ignoredKeys[] = $property['openApiName'];
            }

            foreach ($this->laravelRules->laravelImportsForProperty($property, $namespace, $className) as $import) {
                $useStatements[] = $import;
            }
        }

        return [
            'useStatements' => $useStatements,
            'params' => $params,
            'rules' => $rules,
            'hydrators' => $hydrators,
            'ignoredKeys' => $ignoredKeys,
            'objectShapePaths' => $objectShapePaths,
            'scalarTypePaths' => $scalarTypePaths,
            'freeFormPaths' => $freeFormPaths,
            'listOrMapPaths' => $listOrMapPaths,
            'listOrMapKeys' => $listOrMapKeys,
            'arrayLevels' => $arrayLevels,
            'nestedChildren' => $nestedChildren,
            'payloadImports' => $payloadImports,
            'payloadEntries' => $payloadEntries,
        ];
    }

    /**
     * The emitted interpreter of a class, and the wire schema beside its constants where the class
     * judges its body.
     *
     * @param array<int, SchemaProperty> $properties
     * @return array{consts: string, readsRawJsonShapes: bool, foldsReadableGuard: string, readsEmptyContainers: bool, hasObjectConstraints: bool, judgesWire: bool}
     */
    private function laravelInterpreterParts(string $className, array $properties, bool $readsRawBody): array
    {
        $interpreterConstraints = $this->laravelRules->laravelInterpreterConstraints($properties, $className);
        $recursiveSchemas = $this->laravelRules->laravelRecursiveSchemas();
        $readsEmptyContainers = $readsRawBody && $this->laravelRules->laravelReadsEmptyContainers(
            className: $className,
            interpreterConstraints: $interpreterConstraints,
            recursiveSchemas: $recursiveSchemas,
        );
        $interpreter = $this->laravelRules->renderLaravelInterpreterBlock(
            className: $className,
            constraints: $interpreterConstraints,
            // A class whose fold carries no assertion needs no entry: the marker pointing at it resolves
            // to nothing, which is what "nothing left to check here" means.
            recursiveSchemas: $recursiveSchemas,
            readsRawBody: $readsEmptyContainers,
        );
        // The schema the body is judged by, whole, before anything is built (5.0): one judge for the
        // payload. Beside the interpreter's constants, so the class uses the trait.
        $wireSchema = $this->wire->judgesTheBodyOf($className) ? $this->wire->of($className) : null;
        if ($wireSchema !== null) {
            $interpreter['consts'] .= $this->laravelRules->renderLaravelWireSchemaMembers(
                wireSchema: $wireSchema,
                declaresShapesFlag: $interpreter['readsRawJsonShapes'],
                openObjectKeys: $this->parts->openObjectKeyFlags($properties, $this->wire->openObjectKeys($className)),
                asSentDefinitions: $this->wire->asSentDefinitions($className, $wireSchema),
            );
        }

        return [
            'consts' => $interpreter['consts'],
            'readsRawJsonShapes' => $interpreter['readsRawJsonShapes'],
            'foldsReadableGuard' => $interpreter['foldsReadableGuard'],
            'readsEmptyContainers' => $readsEmptyContainers,
            'hasObjectConstraints' => $interpreterConstraints['object'] !== [],
            'judgesWire' => $wireSchema !== null,
        ];
    }

    /** Whether a class reachable from this one holds a free-form value, whose paths then come from the body. */
    private function laravelReachesFreeFormClass(string $className): bool
    {
        return array_filter(
            array: array_keys($this->laravelRules->laravelReachableClasses($className)),
            callback: fn(string $reached): bool => $this->propertyRules->laravelNestedValidationPlan($reached)['freeFormPaths'] !== [],
        ) !== [];
    }

    /**
     * The interfaces a class implements — its unions' and `JsonSerializable` — and the discriminator
     * constants a variant of several unions restates.
     *
     * @param array<int, string> $useStatements
     * @return array{
     *     implementedInterfaces: list<string>,
     *     ownDiscriminator: array{property: string, variants: array<string, string>, unions: array<int, string>}|null,
     *     ownVariants: list<array{value: string, className: string}>,
     * }
     */
    private function laravelInterfaceParts(string $className, string $namespace, array &$useStatements): array
    {
        // A member of a discriminated union has to implement its interface, or the union-typed property
        // it is hydrated into rejects it.
        $implementedInterfaces = [];
        foreach ($this->laravelRules->laravelImplementedUnionInterfaces($className) as $unionInterface) {
            $this->emission->appendImportForClass($useStatements, $unionInterface, $namespace, $className);
            $implementedInterfaces[] = $this->emission->formatClassNameForNamespace($unionInterface, $namespace);
        }
        $ownDiscriminator = $this->laravelVariantOwnDiscriminator($className);
        $ownVariants = [];
        foreach ($ownDiscriminator['variants'] ?? [] as $value => $variant) {
            $this->emission->appendImportForClass($useStatements, $variant, $namespace, $className);
            $ownVariants[] = ['value' => $value, 'className' => PhpEmission::shortClassName($variant)];
        }
        // `json_encode()` and `response()->json()` write the DTO as `toArray()` does. PHP's own interface,
        // nothing of a framework's.
        $implementedInterfaces[] = $this->emission->libraryClassRef('JsonSerializable', $namespace, $useStatements);

        return ['implementedInterfaces' => $implementedInterfaces, 'ownDiscriminator' => $ownDiscriminator, 'ownVariants' => $ownVariants];
    }

    /**
     * The keys the wire schema's judge is reached through.
     *
     * @param array<int, SchemaProperty> $properties
     * @return array{wireRuleKeys: list<string>, wireJudgeAttribute: ?string}
     */
    private function laravelWireJudgeContext(array $properties): array
    {
        return [
            // One judge (5.0): where the wire schema decides, a rule only carries its key — and the whole
            // value under it — to `validated()`; `sometimes` asserts nothing.
            'wireRuleKeys' => array_values(array_unique(array_map(
                callback: fn(array $property): string => $this->propertyRules->laravelPathSegment($property['openApiName']),
                array: $properties,
            ))),
            // The judge runs once, under the first key — named as Laravel hands it to the rule, its dots
            // literal; a class with no property judges under a key of its own.
            'wireJudgeAttribute' => $properties === [] ? null : array_values($properties)[0]['openApiName'],
        ];
    }

    /**
     * Where in the document the class comes from, for its docblock.
     *
     * @return array<string, mixed>
     */
    private function laravelSourceContext(string $className): array
    {
        return [
            'sourceEndpoint' => $this->view->endpointByClass()[$className] ?? null,
            'parameterSummary' => $this->view->parameterSummaryByClass()[$className] ?? null,
            'sourceSpecLink' => $this->placement->resolveSpecLink($className),
            'sourceRelated' => $this->view->relatedByClass()[$className] ?? null,
        ];
    }

    /**
     * The docblock shape of the payload `fromValidated()` takes.
     *
     * @param array<int, SchemaProperty> $properties
     * @param list<LaravelParam> $params
     * @param array<string, array{optional: bool, type: string}> $payloadEntries
     */
    private function laravelPayloadShapeOf(string $className, array $properties, array $params, array $payloadEntries): string
    {
        // A key holding `*/` would close the docblock the shape sits in, and one holding a line
        // break — U+2028 and NEL included, which a phpDoc parser splits on — would start a docblock
        // line of its own, read as a tag when it begins with `@`; such a payload is the wider
        // `array<string, mixed>`.
        return array_filter(
            array: array_column($properties, 'openApiName'),
            callback: static fn(string $name): bool => str_contains($name, '*/')
                || preg_match('/[\n\v\f\r]|\xC2\x85|\xE2\x80[\xA8\xA9]/', $name) === 1,
        ) !== []
            ? 'array<string, mixed>'
            : $this->laravelPayloadShape(
                entries: $payloadEntries,
                order: array_column($this->parts->inSchemaOrder($className, $params), 'openApiName'),
            );
    }

    /**
     * Which wire-format helpers the class's hydrator and writer call.
     *
     * @param array<int, SchemaProperty> $properties
     * @param list<LaravelParam> $params
     * @return array{needsJsonObjectHelper: bool, needsJsonValueHelper: bool, needsIntCoercionHelper: bool, scalarCoercionHelpers: array<int, string>}
     */
    private function laravelWireHelperContext(array $properties, array $params): array
    {
        return [
            'needsJsonObjectHelper' => $this->laravelNeedsJsonObjectHelper($properties),
            'needsJsonValueHelper' => $this->laravelNeedsJsonValueHelper($properties),
            'needsIntCoercionHelper' => $this->laravelNeedsIntCoercionHelper($params),
            'scalarCoercionHelpers' => $this->laravelScalarCoercionHelpers($params),
        ];
    }

    /**
     * The discriminator values a union interface publishes in `VARIANTS`: value => variant class.
     *
     * @param array<string, mixed>|null $discriminator
     * @return array<string, string>
     */
    private function laravelPublishedVariants(?array $discriminator): array
    {
        $mapping = is_array($discriminator) && is_array($discriminator['mapping'] ?? null) ? $discriminator['mapping'] : [];
        $variants = [];
        foreach ($mapping as $value => $variant) {
            if (is_string($variant) && array_key_exists($variant, $this->view->dtoSchemas())) {
                $variants[(string)$value] = $variant;
            }
        }

        return $variants;
    }

    /**
     * The discriminator constants a variant has to declare itself, because it is a variant of more than
     * one discriminated union.
     *
     * Each union's interface publishes `DISCRIMINATOR_PROPERTY` and `VARIANTS`, and PHP refuses a class
     * that inherits one constant from two interfaces: "inherits both … which is ambiguous", a fatal on
     * autoload of a document that generated without a word. A constant the class declares itself
     * overrides both, so the variant restates them: the property the unions agree on and every value any
     * of them maps. `Animal::VARIANTS` keeps reading its own union's map, which is what callers use.
     *
     * Unions that discriminate by different properties, or map one value to different classes, have no
     * single answer to restate; generation stops and says so rather than writing a class that cannot load.
     *
     * @return array{property: string, variants: array<string, string>, unions: array<int, string>}|null
     */
    private function laravelVariantOwnDiscriminator(string $className): ?array
    {
        $unions = [];
        foreach ($this->laravelRules->laravelImplementedUnionInterfaces($className) as $unionInterface) {
            if ($this->laravelPublishedVariants($this->view->discriminatorSchemas()[$unionInterface] ?? null) !== []) {
                $unions[] = $unionInterface;
            }
        }
        if (count($unions) < 2) {
            return null;
        }

        $propertyNames = [];
        $variants = [];
        foreach ($unions as $union) {
            $propertyNames[] = $this->view->discriminatorSchemas()[$union]['propertyName'];
            foreach ($this->laravelPublishedVariants($this->view->discriminatorSchemas()[$union]) as $value => $variant) {
                if (($variants[$value] ?? $variant) !== $variant) {
                    throw new RuntimeException(sprintf(
                        '%s is a variant of the discriminated unions %s, which map the value "%s" to different classes; laravel mode cannot declare one VARIANTS map for it.',
                        $className,
                        implode(', ', $unions),
                        $value,
                    ));
                }
                $variants[$value] = $variant;
            }
        }
        $propertyNames = array_values(array_unique($propertyNames));
        if (count($propertyNames) > 1) {
            throw new RuntimeException(sprintf(
                '%s is a variant of the discriminated unions %s, which discriminate by different properties (%s); laravel mode cannot declare one DISCRIMINATOR_PROPERTY for it.',
                $className,
                implode(', ', $unions),
                implode(', ', $propertyNames),
            ));
        }

        return ['property' => $propertyNames[0], 'variants' => $variants, 'unions' => $unions];
    }

    /**
     * @param array<int, string> $unionTypes
     * @param array<string, mixed>|null $discriminator
     * @param array<int, SchemaProperty> $sharedProperties the base's own properties, for an allOf base
     */
    private function renderLaravelUnionInterface(
        string $namespace,
        string $className,
        array $unionTypes,
        ?array $discriminator,
        array $sharedProperties = [],
    ): string {
        $interfaceExtends = [];
        foreach ($this->parts->implementedUnionInterfaces($className, null) as $unionInterface) {
            $interfaceExtends[] = $this->emission->formatClassNameForNamespace($unionInterface, $namespace);
        }

        $imports = [];
        // Every member is JsonSerializable, so a value typed as the union can be encoded as one.
        if ($interfaceExtends === []) {
            $interfaceExtends[] = $this->emission->libraryClassRef('JsonSerializable', $namespace, $imports);
        }
        $interfaceGetters = [];
        foreach ($sharedProperties as $property) {
            $interfaceGetters[] = $this->resolveLaravelParam($property, $namespace);
            // Only what a getter's signature names: the rules and the hydrator stay with the variants.
            if ($this->parts->temporalGetterBody($property) !== null || $this->parts->temporalArrayGetterBody($property) !== null) {
                $imports[] = 'DateTimeImmutable';
            }
            if ($this->propertyRules->laravelIsUploadedFileProperty($property)) {
                $imports[] = 'Symfony\Component\HttpFoundation\File\UploadedFile';
            }
            foreach ([$this->propertyRules->laravelEnumClass($property), $this->unions->laravelDtoClass($property), $this->unions->laravelDtoItemClass($property)] as $referenced) {
                if ($referenced !== null) {
                    $this->emission->appendImportForClass($imports, $referenced, $namespace, $className);
                }
            }
        }
        // The discriminator's map, public: a caller validating one variant on its own — an item of a
        // batch, say — picks the class by the value and calls that class's `rules()` directly.
        $variants = [];
        foreach ($this->laravelPublishedVariants($discriminator) as $value => $variant) {
            $this->emission->appendImportForClass($imports, $variant, $namespace, $className);
            $variants[] = ['value' => $value, 'className' => PhpEmission::shortClassName($variant)];
        }

        $imports = array_values(array_unique($imports));
        sort($imports);

        return $this->emission->renderPhpTemplate(templateName: 'dto.laravel.php.twig', context: [
            'namespace' => $namespace,
            'imports' => $imports,
            'interfaceGetters' => $interfaceGetters,
            'discriminatorVariants' => $variants,
            'className' => $className,
            'classDeprecated' => $this->view->deprecatedByClass()[$className] ?? false,
            'sourceEndpoint' => $this->view->endpointByClass()[$className] ?? null,
            'parameterSummary' => $this->view->parameterSummaryByClass()[$className] ?? null,
            'sourceSpecLink' => $this->placement->resolveSpecLink($className),
            'sourceRelated' => $this->view->relatedByClass()[$className] ?? null,
            'params' => [],
            'toArrayParams' => [],
            'rules' => [],
            'hydrators' => [],
            'implementedInterfaces' => [],
            'ignoredKeys' => [],
            'needsJsonObjectHelper' => false,
            'needsIntCoercionHelper' => false,
            'scalarCoercionHelpers' => [],
            'objectShapePaths' => [],
            'scalarTypePaths' => [],
            'nestedChildren' => [],
            'nestedValidation' => null,
            'selfReachable' => false,
            'reachesRecursion' => false,
            'rawPathsSelectMembers' => false,
            'checksObjectPaths' => false,
            'checksScalarPaths' => false,
            'generatedFormRequest' => null,
            'rawPathsEscapeDots' => false,
            'interpreterConstsBlock' => '',
            'hasObjectConstraints' => false,
            // What code validating without the generated FormRequest tries a body that IS this union against
            // (README.laravel, "One FormRequest base class instead of the generated ones"); a member of two
            // such unions redeclares the constant.
            'unionMemberList' => $this->parts->unionMemberListFor($className, $unionTypes, $discriminator, $namespace),
            // Rendered as an interface; the discriminator is documented, not enforced here (nothing
            // in Laravel resolves a polymorphic payload on its own).
            'unionMembers' => $unionTypes,
            'interfaceExtends' => $interfaceExtends,
            'discriminatorProperty' => is_array($discriminator) && is_string($discriminator['propertyName'] ?? null)
                ? $discriminator['propertyName']
                : null,
        ]);
    }

    /**
     * The name of the `@phpstan-type` a class declares for the array `fromValidated()` takes:
     * `<Class>Payload`, with a numeric suffix where a generated class already carries that name — an
     * alias PHPStan reads beside a class of the same name is a different type in every file.
     */
    private function laravelPayloadAlias(string $className): string
    {
        $short = PhpEmission::shortClassName($className);
        $alias = $short . 'Payload';
        for ($suffix = 2; array_key_exists($alias, $this->view->dtoSchemas()) || array_key_exists($alias, $this->view->enumSchemas()); $suffix++) {
            $alias = $short . 'Payload' . $suffix;
        }

        return $alias;
    }

    /**
     * The `array{…}` of a class's payload, a key once each, in schema order.
     *
     * @param array<string, array{optional: bool, type: string}> $entries
     * @param array<int, string> $order
     */
    private function laravelPayloadShape(array $entries, array $order): string
    {
        $written = [];
        foreach ($order as $openApiName) {
            $entry = $entries[$openApiName] ?? null;
            if ($entry === null || array_key_exists($openApiName, $written)) {
                continue;
            }
            $written[$openApiName] = sprintf(
                '%s%s: %s',
                $this->laravelPayloadKey($openApiName),
                $entry['optional'] ? '?' : '',
                $entry['type'],
            );
        }

        return sprintf('array{%s}', implode(', ', $written));
    }

    /**
     * A key of an array shape: bare where PHPStan reads it as a name, quoted (`'first-name'`) anywhere
     * else.
     */
    private function laravelPayloadKey(string $openApiName): string
    {
        return preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $openApiName) === 1
            ? $openApiName
            : $this->emission->phpStringLiteral($openApiName);
    }

    /**
     * The WIRE type of one payload key: what the JSON carries, not what the DTO holds — an enum is its
     * backing value, a date its string, a nested object the shape of its own class. Null only where the
     * schema allows it, so an optional key is `key?: T`, not `key?: ?T`.
     *
     * @param SchemaProperty $property
     * @param array<string, string> $imports alias => class, the shapes this one imports
     */
    private function laravelPayloadPropertyType(array $property, string $ownerClass, string $namespace, array &$imports): string
    {
        $schemaNullable = $property['schemaNullable'] ?? $property['nullable'];
        $type = $this->laravelPayloadType(
            type: $property['type'],
            ownerClass: $ownerClass,
            namespace: $namespace,
            imports: $imports,
            // A query, path, header or cookie value is a string on the wire, and Laravel's rules hand it
            // over as one: `?page=5` reaches `fromValidated()` as `'5'`.
            stringScalars: array_key_exists($ownerClass, $this->view->parameterPayloadClasses()),
        );
        $members = $this->laravelPayloadTopLevelMembers($type);
        $withoutNull = array_values(array_filter($members, static fn(string $member): bool => $member !== 'null'));
        if ($withoutNull === [] || in_array('mixed', $withoutNull, true)) {
            return 'mixed';
        }
        if ($schemaNullable === true) {
            $withoutNull[] = 'null';
        }

        return implode('|', array_values(array_unique($withoutNull)));
    }

    /**
     * The wire form of a generator type string: `?array<string, ?Swatch>` is
     * `array<array-key, SwatchPayload|null>|null`.
     *
     * A map is `array<array-key, …>`: a JSON key that reads as a number (`"702"`) is an int key once
     * PHP holds it, so `array<string, …>` would refuse a payload the document allows.
     *
     * @param array<string, string> $imports alias => class
     */
    private function laravelPayloadType(string $type, string $ownerClass, string $namespace, array &$imports, bool $stringScalars): string
    {
        $type = trim($type);
        $nullable = str_starts_with($type, '?');
        $mapped = [];
        foreach ($this->laravelPayloadTopLevelMembers(ltrim($type, '?')) as $member) {
            $memberType = $this->laravelPayloadMemberType(
                member: $member,
                ownerClass: $ownerClass,
                namespace: $namespace,
                imports: $imports,
                stringScalars: $stringScalars,
            );
            foreach ($this->laravelPayloadTopLevelMembers($memberType) as $piece) {
                $mapped[] = $piece;
            }
        }
        if ($nullable) {
            $mapped[] = 'null';
        }

        return implode('|', array_values(array_unique($mapped)));
    }

    /**
     * @param array<string, string> $imports alias => class
     */
    private function laravelPayloadMemberType(string $member, string $ownerClass, string $namespace, array &$imports, bool $stringScalars): string
    {
        if (preg_match('/^array<(.+)>$/s', $member, $generic) === 1) {
            $arguments = $this->laravelPayloadTopLevelMembers($generic[1], ',');
            $value = $this->laravelPayloadType(
                type: $arguments[count($arguments) - 1],
                ownerClass: $ownerClass,
                namespace: $namespace,
                imports: $imports,
                stringScalars: $stringScalars,
            );

            return count($arguments) === 1 ? sprintf('list<%s>', $value) : sprintf('array<array-key, %s>', $value);
        }

        $short = PhpEmission::shortClassName($member);

        return match (true) {
            in_array($member, ['null', 'mixed', 'string'], true) => $member,
            $member === 'int' => $stringScalars ? 'int|numeric-string' : 'int',
            // A JSON `2` is an integer to PHP, and a float property takes it.
            $member === 'float' => $stringScalars ? 'float|int|numeric-string' : 'float|int',
            $member === 'bool' => $stringScalars ? 'bool|string' : 'bool',
            in_array($member, ['array', 'iterable'], true) => 'array<mixed>',
            $member === 'object' => 'object',
            $short === 'DateTimeImmutable' => 'string',
            array_key_exists($short, $this->view->enumSchemas()) => $this->view->enumSchemas()[$short]['type'] === 'int'
                ? ($stringScalars ? 'int|numeric-string' : 'int')
                : 'string',
            array_key_exists($short, $this->view->dtoSchemas()) => $this->laravelPayloadOfClass(
                className: $short,
                ownerClass: $ownerClass,
                imports: $imports,
                visiting: [],
            ),
            default => $this->emission->formatPhpTypeForNamespace($member, $namespace),
        };
    }

    /**
     * The payload of a nested generated class: its imported `<Class>Payload`, or for a union interface
     * the union of its members' payloads.
     *
     * PHPStan refuses a type alias that reaches itself ("Circular definition"), through an import
     * included. So a class that names itself, and an edge between two classes that reach each other
     * whose target sorts AFTER its owner, is the wider `array<string, mixed>` instead. Inside a cycle
     * the remaining edges all point down the name order, so none of them closes a loop again, and
     * every other edge keeps its shape: `Widget` ⇄ `Gadget` keeps `part: GadgetPayload` and widens
     * `owner` alone.
     *
     * @param array<string, string> $imports alias => class
     * @param list<string> $visiting the union interfaces already entered
     */
    private function laravelPayloadOfClass(string $className, string $ownerClass, array &$imports, array $visiting): string
    {
        $members = $this->laravelPayloadUnionMembers($className);
        if ($members !== null) {
            if ($members === [] || in_array($className, $visiting, true)) {
                return 'array<string, mixed>';
            }
            $shapes = [];
            foreach ($members as $memberClass) {
                $shapes[] = $this->laravelPayloadOfClass(
                    className: PhpEmission::shortClassName($memberClass),
                    ownerClass: $ownerClass,
                    imports: $imports,
                    visiting: [...$visiting, $className],
                );
            }

            return implode('|', array_values(array_unique($shapes)));
        }

        if ($className === $ownerClass || (strcmp($ownerClass, $className) < 0 && $this->laravelPayloadReaches($className, $ownerClass))) {
            return 'array<string, mixed>';
        }
        $alias = $this->laravelPayloadAlias($className);
        $imports[$alias] = $this->propertyRules->laravelDtoClassRef($className);

        return $alias;
    }

    /**
     * The member classes of a class rendered as an interface — a union component, a discriminated base
     * — or null for a class of its own, which declares a payload.
     *
     * @return list<string>|null
     */
    private function laravelPayloadUnionMembers(string $className): ?array
    {
        if (
            $this->propertyRules->laravelIsAllOfDiscriminatorBase($className)
            || (array_key_exists($className, $this->view->discriminatorSchemas()) && $this->laravelRules->laravelDiscriminatorBaseIsInterface($className))
        ) {
            return array_values(array_map(PhpEmission::shortClassName(...), $this->view->discriminatorSchemas()[$className]['mapping']));
        }
        $schema = $this->view->dtoSchemas()[$className] ?? null;
        if (is_array($schema) && $this->shapes->rendersAsUnion($schema)) {
            return array_map(PhpEmission::shortClassName(...), $this->unions->laravelUnionComponentMembers($className));
        }

        return null;
    }

    /**
     * Whether the payload of `$from` names `$to`, directly or through other payloads.
     */
    private function laravelPayloadReaches(string $from, string $to): bool
    {
        $seen = [$from => true];
        $queue = [$from];
        while ($queue !== []) {
            $current = array_pop($queue);
            foreach ($this->laravelPayloadEdges($current) as $next) {
                if ($next === $to) {
                    return true;
                }
                if (!array_key_exists($next, $seen)) {
                    $seen[$next] = true;
                    $queue[] = $next;
                }
            }
        }

        return false;
    }

    /**
     * The generated classes one class's payload names, union interfaces read through to their members.
     * A superset is safe here — it only turns an edge wider — so every class a property type mentions
     * counts.
     *
     * @return list<string>
     */
    private function laravelPayloadEdges(string $className): array
    {
        if (array_key_exists($className, $this->laravelPayloadEdgesCache)) {
            return $this->laravelPayloadEdgesCache[$className];
        }
        $this->laravelPayloadEdgesCache[$className] = [];

        $edges = [];
        $members = $this->laravelPayloadUnionMembers($className);
        if ($members !== null) {
            $edges = $members;
        } else {
            foreach ($this->types->getSchemaProperties($className) as $property) {
                preg_match_all('/[A-Za-z_\\\][A-Za-z0-9_\\\]*/', $property['type'], $names);
                foreach ($names[0] as $name) {
                    $short = PhpEmission::shortClassName($name);
                    if (array_key_exists($short, $this->view->dtoSchemas())) {
                        $edges[] = $short;
                    }
                }
            }
        }
        $expanded = [];
        foreach (array_values(array_unique($edges)) as $edge) {
            $expanded[] = $edge;
            foreach ($this->laravelPayloadUnionMembers($edge) ?? [] as $member) {
                $expanded[] = $member;
            }
        }

        return $this->laravelPayloadEdgesCache[$className] = array_values(array_unique($expanded));
    }

    /**
     * The members of a type string split at `$separator` outside `<…>` and `{…}`.
     *
     * @return list<string>
     */
    private function laravelPayloadTopLevelMembers(string $type, string $separator = '|'): array
    {
        $members = [];
        $depth = 0;
        $current = '';
        foreach (str_split($type) as $character) {
            $depth += match ($character) {
                '<', '{' => 1,
                '>', '}' => -1,
                default => 0,
            };
            if ($character === $separator && $depth === 0) {
                $members[] = trim($current);
                $current = '';

                continue;
            }
            $current .= $character;
        }
        $members[] = trim($current);

        return array_values(array_filter($members, static fn(string $member): bool => $member !== ''));
    }

    /**
     * The constructor default a schema `default` becomes, or `''` when PHP cannot spell one.
     *
     * An OBJECT default (`{type: object, default: {x: 1}}`, a `$ref` with a default) and a union one
     * have no constant expression, so the property gets none — and is then an optional property like
     * any other, nullable and null when absent, as in the other modes. Read as "has a default" it was
     * declared non-nullable with nothing to fall back on, and `fromValidated()` died with a TypeError
     * on every payload that left the key out.
     *
     * @param SchemaProperty $property
     */
    private function laravelDefaultLiteral(array $property, string $phpType): string
    {
        $default = $property['default'] ?? null;

        return $default === null ? '' : $this->details->renderDefaultValue($default, $phpType, $property['type']);
    }

    /**
     * @param SchemaProperty $property
     * @return LaravelParam
     */
    private function resolveLaravelParam(array $property, string $namespace): array
    {
        $phpType = $property['type'];
        $docType = null;

        if (str_contains($phpType, '<')) {
            $docType = $this->emission->formatDocblockTypeForNamespace($phpType, $namespace);
            $phpType = 'array';
        } else {
            $phpType = $this->emission->formatPhpTypeForNamespace($phpType, $namespace);
        }

        // NOT `$property['required']`: a readOnly property is absent from a request, `fromValidated()`
        // hands the constructor `null` for it, and a required parameter has nowhere to put that.
        $required = $this->unions->propertyIsRequiredOnInput($property);
        // `nullable` on the property also covers "optional"; only the schema's own word counts here, as in
        // Symfony mode. An optional property WITH a default never holds null unless the schema allows it
        // — `?Kind $kind = Kind::A` invited a null the document rejects.
        $schemaNullable = $property['schemaNullable'] ?? $property['nullable'];
        $renderedDefault = $this->laravelDefaultLiteral(property: $property, phpType: $phpType);
        $declaredNullable = $schemaNullable || (!$required && $renderedDefault === '');
        $declaredType = $this->details->composePhpTypeHint($phpType, $declaredNullable);

        if ($required) {
            $defaultLiteral = '';
        } elseif ($renderedDefault !== '') {
            $defaultLiteral = $renderedDefault;
        } else {
            $defaultLiteral = ' = null';
        }

        $itemClass = $this->unions->laravelDtoItemClass($property);

        return [
            'declaredType' => $declaredType,
            'docType' => $docType !== null ? $this->details->composePhpTypeHint($docType, $declaredNullable) : null,
            'name' => $property['name'],
            'required' => $required,
            // Required OF THE RESPONSE, which is a different question from `$required` above and the
            // only one `toArray()` may ask. A readOnly property is absent from every request, so its
            // request-presence flag is false forever — gating output on it dropped the field from the
            // response of a DTO the SERVER had just built and filled.
            'readOnly' => ($property['readOnly'] ?? false) === true,
            // An optional property the SCHEMA lets be null is always written, null included, as in Symfony
            // mode: its constructor default is that same null, so a builder passing `photo: null` could not
            // be told from one passing nothing, and the key silently left the response.
            'schemaNullable' => $schemaNullable,
            'openApiName' => $property['openApiName'],
            'default' => $defaultLiteral,
            // The bare expression after ` = `, which the constructor compares an argument against.
            'defaultExpression' => $defaultLiteral === '' ? null : substr($defaultLiteral, strlen(' = ')),
            'docDescription' => $this->parts->resolveDocDescription($property),
            'getter' => 'get' . ucfirst($property['name']),
            'providedGetter' => 'is' . ucfirst($property['name']) . 'Provided',
            // Scalar first, then the container: `items: {format: date}` types the ITEM as
            // DateTimeImmutable and owes the reader the same formatted string the scalar getter
            // returns. Both bodies come from the Symfony renderer — hydration differs between the
            // modes, the FORMATTING does not, and a second copy of it is a second thing to drift.
            'temporalGetterBody' => $this->parts->temporalGetterBody($property)
                ?? $this->parts->temporalArrayGetterBody($property),
            'temporalObjectGetter' => 'get' . ucfirst($property['name']) . 'AsDateTime',
            // A temporal SCALAR reads as a string; a temporal CONTAINER stays an array and only its
            // items become strings, so there the declared type is unchanged and the docblock carries
            // the difference.
            'temporalGetterReturnType' => str_replace('DateTimeImmutable', 'string', $declaredType),
            'temporalGetterDocType' => $docType !== null
                ? str_replace('DateTimeImmutable', 'string', $this->details->composePhpTypeHint($docType, $declaredNullable))
                : null,
            'temporalObjectDocType' => $docType !== null
                ? $this->details->composePhpTypeHint($docType, $declaredNullable)
                : null,
            'isTemporal' => $this->parts->temporalGetterBody($property) !== null,
            'isTemporalItems' => $this->parts->temporalArrayGetterBody($property) !== null,
            'isEnum' => $this->propertyRules->laravelEnumClass($property) !== null,
            'isDto' => $this->unions->laravelDtoClass($property) !== null,
            'itemClass' => $itemClass,
            'isDtoList' => $itemClass !== null,
            'toArrayExpression' => $this->laravelToArrayExpression($property),
            'needsIntCoercion' => $this->laravelPropertyAcceptsInt($declaredType),
            // An int-backed enum is read the way an `int` is: `?level=1` arrives as `"1"`, which
            // `Rule::enum` accepts and `Enum::from()` refuses under strict types — a 500 after the
            // validator had said yes.
            'scalarCoercion' => $this->laravelScalarCoercion($declaredType)
                ?? ($this->propertyRules->laravelIsIntBackedEnum($this->propertyRules->laravelEnumClass($property)) ? 'int' : null),
            'itemScalarCoercion' => $this->laravelItemScalarCoercion($property['type'])
                ?? ($this->propertyRules->laravelIsIntBackedEnum($this->unions->laravelDtoItemClass($property)) ? 'int' : null),
        ];
    }

    /**
     * How one property is built from `validated()` data: the named-argument name plus the PHP
     * expression that produces the value. Hydration is OURS in this mode — `validated()` returns
     * plain arrays, so dates, enums and nested DTOs are cast here rather than by a serializer.
     *
     * @param SchemaProperty $property
     * @param array<string, mixed> $param
     * @return array{name: string, expression: string}
     */
    private function laravelHydratorFor(array $property, array $param): array
    {
        $key = $this->emission->phpStringLiteral($property['openApiName']);
        $raw = sprintf('$data[%s]', $key);

        // `validated()` builds its result out of the LEAVES it could extract, so a container holding
        // nothing extractable loses its key entirely — `{"f":{}}`, `{"f":[{}]}`, `{"f":{"k":{}}}` and
        // `{"f":[[{}]]}` all arrive with `f` absent, even though the property has rules of its own and
        // `present` passed on it. Every branch below that treats the value as an array then died on it:
        // `Child::fromValidated(null)`, `array_map(..., null)`, and the constructor itself. A 500 AFTER
        // the validator said yes, which is the worst disagreement this mode can have.
        //
        // The key WAS sent, so an empty array is the faithful reconstruction. Only the required
        // non-nullable path needs it — every other one is wrapped in an `($data[...] ?? null) === null`
        // guard below, where absent has to stay absent.
        $containerRaw = $property['required'] === true && $property['nullable'] !== true
            ? sprintf('(%s ?? [])', $raw)
            : $raw;

        $raw = $this->laravelHydratorScalarAccess($property, $param, $key);
        $raw = $this->laravelHydratorUnionClassBesideScalars($property, $param, $key, $raw);
        $raw = $this->laravelHydratorDiscriminatedBranch($property, $key, $raw);
        // `Olive|Teal`: two classes, and the array alone does not say which. Handed over raw, the
        // constructor threw a TypeError — a 500 on every valid object. The validator has already decided
        // the value matches a member (and, for `oneOf`, exactly one), so the first member whose own
        // schema accepts it is the one built.
        // Where the tag names the member (above), no member is tried by its schema: that choice, laid over it,
        // built `{"kind": "Hound", "bark": 1}` as the Kitten that does not close its object.
        $unionClasses = $this->unions->laravelDiscriminatedBranchBesideValues($property) === null
            ? $this->unions->laravelUndiscriminatedUnionClasses($property)
            : [];
        // A union COMPONENT (`$ref: Shade`) is such a union too, though the type names one class.
        $builtAsUnionMember = $unionClasses !== [];
        if ($unionClasses !== []) {
            $raw = $this->laravelHydratorUnionOfClasses($property, $unionClasses, $key, $raw);
        }

        $value = $this->laravelHydratorValue(
            property: $property,
            param: $param,
            key: $key,
            raw: $raw,
            containerRaw: $containerRaw,
            builtAsUnionMember: $builtAsUnionMember,
        );

        // A readOnly property is server-owned: runtime mode ignores whatever the client sent, so the
        // field stays unset and is omitted from the response. Hydration mirrors that by treating the key
        // as absent.
        // An absent key with a schema default is that default; the type no longer admits null there.
        if (($property['readOnly'] ?? null) === true) {
            return ['name' => $property['name'], 'expression' => $param['defaultExpression'] ?? 'null'];
        }

        return ['name' => $property['name'], 'expression' => $this->laravelHydratorAbsenceGuard($property, $param, $key, $value)];
    }

    /**
     * How many containers stand around the classes a property is built of — 0 for a class, a union with one or a
     * value held as an array — or null where nothing is built from an array: a scalar, a value held as sent.
     *
     * @param SchemaProperty $property
     * @param array<string, mixed> $param
     */
    private function laravelArrayLevel(array $property, array $param): ?int
    {
        $members = array_map(PhpEmission::shortClassName(...), explode('|', ltrim((string)$param['declaredType'], '?')));
        if (($property['readOnly'] ?? null) === true || array_intersect($members, ['mixed', 'object', 'stdClass']) !== []) {
            return null;
        }
        $built = array_filter(
            array: array_diff($members, ['null', 'string', 'int', 'float', 'bool', 'true', 'false', 'DateTimeImmutable']),
            callback: fn(string $member): bool => !$this->unions->laravelIsEnumClass($member),
        );
        $itemClass = $this->unions->laravelDtoItemClass($property);

        return match (true) {
            $built === [] => null,
            $this->laravelNestedDtoContainerExpression($property['type'], '$data', $property['openApiName']) !== null => 2,
            $itemClass !== null && !$this->unions->laravelIsEnumClass($itemClass) => 1,
            default => 0,
        };
    }

    /**
     * The validated value of a property read as its scalar type: coerced where the wire's spelling is
     * wider than PHP's, a date or an enum case of a union built.
     *
     * @param SchemaProperty $property
     * @param array<string, mixed> $param
     */
    private function laravelHydratorScalarAccess(array $property, array $param, string $key): string
    {
        $raw = sprintf('$data[%s]', $key);

        // A JSON `42.0` is an integer per the spec and passes validation, but PHP decodes it to a float
        // and an `int` property cannot hold it — the constructor threw a TypeError, i.e. a 500 after a
        // successful validation. Coerce exactly the values the spec calls integers.
        //
        // A property of ONE scalar type also takes what Laravel's rules let through as that type: a
        // query, path or header value is a string on the wire (`?page=5`), and the body rules are lenient
        // the same way (`integer` passes `"5"`). Handed over as it came, an `int` property threw a
        // TypeError — a 500 after the validator said yes. A union such as `int|string` is left alone:
        // there `"5"` is a legitimate string.
        $raw = match ($param['scalarCoercion']) {
            'int' => sprintf('self::openApiIntValue(%s)', $raw),
            'float' => sprintf('self::openApiFloatValue(%s)', $raw),
            'bool' => sprintf('self::openApiBoolValue(%s)', $raw),
            default => $this->laravelPropertyAcceptsInt($param['declaredType'])
                ? sprintf('self::openApiIntIfIntegral(%s)', $raw)
                : $raw,
        };
        // `BoxA|DateTimeImmutable`: a string that is no enum case is the date. Parsed behind the
        // `tryFrom()` below, it was handed over as the string — a TypeError after validation passed.
        if ($this->laravelRules->laravelStringEnumsBesideDate($property['type']) !== []) {
            $raw = sprintf('(is_string(%1$s) ? new DateTimeImmutable(%1$s) : %2$s)', sprintf('$data[%s]', $key), $raw);
        }
        return $this->laravelRules->laravelWithUnionEnumCast($param['declaredType'], sprintf('$data[%s]', $key), $raw);
    }

    /**
     * The one class of a union beside scalars, built where the value is its array.
     *
     * @param SchemaProperty $property
     * @param array<string, mixed> $param
     */
    private function laravelHydratorUnionClassBesideScalars(array $property, array $param, string $key, string $raw): string
    {
        // `Shade|string`: the validator has already decided the value matches one member, and only the
        // class arrives as an array. Handed over as that array, the constructor threw a TypeError — a
        // 500 on every valid object.
        $unionDtoMember = $this->parts->unionClassBesideScalars($param['declaredType']);
        if ($unionDtoMember !== null) {
            // Beside an `array` member the class is the array with keys — a list stays the list — and
            // beside a free-form object too, only the one the class accepts.
            $classMatch = $this->laravelRules->laravelClassMatchCondition($property, sprintf('$data[%s]', $key));
            $raw = sprintf(
                $this->parts->unionHasArrayMember($param['declaredType'])
                    ? '(is_array(%1$s) && !array_is_list(%1$s)' . ($classMatch === null ? '' : ' && ' . $classMatch) . ' ? %2$s : (%3$s))'
                    : '(is_array(%1$s) ? %2$s : (%3$s))',
                sprintf('$data[%s]', $key),
                $this->laravelNestedDtoExpression(
                    dtoClass: $unionDtoMember,
                    rawAccess: sprintf('$data[%s]', $key),
                    wireName: $property['openApiName'],
                ),
                $raw,
            );
        }

        return $raw;
    }

    /**
     * A discriminated union written as one BRANCH of a union beside scalars (`oneOf: [$ref Pet, {type:
     * integer}]` with Pet inline, typed `Cat|Dog|int`): an object is the member its tag names. Tried member
     * by member instead, `{"kind": "dog", "bark": 1}` matched the Cat that does not close its object first and
     * was built as one — `bark` lost.
     *
     * @param SchemaProperty $property
     */
    private function laravelHydratorDiscriminatedBranch(array $property, string $key, string $raw): string
    {
        $discriminator = $this->unions->laravelDiscriminatedBranchBesideValues($property);
        if ($discriminator === null) {
            return $raw;
        }
        $access = sprintf('$data[%s]', $key);

        return sprintf(
            '(%s ? %s : (%s))',
            $this->laravelRules->laravelUnionClassesObjectCondition(phpType: $property['type'], valueAccess: $access),
            $this->laravelDiscriminatorMatch(
                rawAccess: $access,
                propertyName: $discriminator['propertyName'],
                mapping: $discriminator['mapping'],
                // Beside a map (`anyOf: [$ref PetOrText, $ref Tags]`, typed `Kitten|Hound|string|array`) an object
                // whose tag names no member is the map's, held as sent: thrown on, `{"a": 1}` was a 500 the
                // validator had accepted.
                keepsUnknownTag: $this->parts->unionHasArrayMember($property['type']),
            ),
            $raw,
        );
    }

    /**
     * A union of classes the value alone chooses between: the first member whose own schema accepts it.
     *
     * @param SchemaProperty $property
     * @param non-empty-list<string> $unionClasses
     */
    private function laravelHydratorUnionOfClasses(array $property, array $unionClasses, string $key, string $raw): string
    {
        $access = sprintf('$data[%s]', $key);
        $arms = [];
        foreach ($this->laravelRules->laravelTaggedMemberConditions(property: $property, classNames: $unionClasses, valueAccess: $access) as $memberClass => $condition) {
            $arms[] = sprintf('%s => %s', $condition, $this->laravelNestedDtoExpression(dtoClass: $memberClass, rawAccess: $access, wireName: $property['openApiName']));
        }
        $lastClass = array_pop($unionClasses);
        foreach ($unionClasses as $memberClass) {
            $arms[] = sprintf(
                '%s => %s',
                $this->laravelRules->laravelUnionMemberMatchCondition($memberClass, $access),
                $this->laravelNestedDtoExpression(dtoClass: $memberClass, rawAccess: $access, wireName: $property['openApiName']),
            );
        }
        // Beside a free-form object branch (`ProbeOlive|array|ProbeTeal`), an object no member takes is that
        // branch's, held as sent: built as the last member, `{"a": "a"}` lacked its required key, a TypeError (5.3.4).
        if (in_array('array', explode('|', ltrim($property['type'], '?')), true)) {
            $arms[] = sprintf(
                '%s => %s',
                $this->laravelRules->laravelUnionMemberMatchCondition($lastClass, $access),
                $this->laravelNestedDtoExpression(dtoClass: $lastClass, rawAccess: $access, wireName: $property['openApiName']),
            );
            $arms[] = 'default => ' . $access;
        } else {
            $arms[] = 'default => ' . $this->laravelNestedDtoExpression(dtoClass: $lastClass, rawAccess: $access, wireName: $property['openApiName']);
        }

        return sprintf(
            '(%s ? match (true) { %s } : (%s))',
            $this->laravelRules->laravelUnionClassesObjectCondition(phpType: $property['type'], valueAccess: $access),
            implode(', ', $arms),
            $raw,
        );
    }

    /**
     * The expression a present, non-null value is built by: a date, an enum, a nested DTO, a container
     * of any of them — or the value as it came.
     *
     * @param SchemaProperty $property
     * @param array<string, mixed> $param
     */
    private function laravelHydratorValue(
        array $property,
        array $param,
        string $key,
        string $raw,
        string $containerRaw,
        bool $builtAsUnionMember,
    ): string {
        $enumClass = $this->propertyRules->laravelEnumClass($property);
        $dtoClass = $this->unions->laravelDtoClass($property);
        $itemClass = $this->unions->laravelDtoItemClass($property);

        $itemsNullable = $this->propertyRules->laravelItemsNullable($property);
        $inlineDiscriminator = $this->laravelRules->laravelInlineDiscriminator($property);
        $keptDiscriminator = $this->laravelDiscriminatorBesideKeptUnion($property);
        $nestedDtoContainer = $this->laravelNestedDtoContainerExpression($property['type'], $containerRaw, $property['openApiName']);

        return match (true) {
            // A calendar day is the day sent in any process zone (`openApiDate()`).
            $param['isTemporal'] === true && ($property['temporalFormat'] ?? null) === 'Y-m-d' => sprintf('self::openApiDate(%s)', $raw),
            $param['isTemporal'] === true => sprintf('new DateTimeImmutable(%s)', $raw),
            // A `oneOf` of a `format: date` and a `format: date-time` string has no single format to
            // read back, but its type is still a date — and `validated()` hands over the string. The
            // constructor threw a TypeError on it, a 500 after the validator had accepted the payload.
            PhpEmission::shortClassName(ltrim($property['type'], '?')) === 'DateTimeImmutable' => sprintf(
                'new DateTimeImmutable(%s)',
                $raw,
            ),
            // A date beside another scalar — `oneOf: [{type: integer}, {format: date-time}]`, typed
            // `int|DateTimeImmutable`. With no `string` member, a string can only be the date, and it
            // was handed over as the string: a TypeError, a 500 on every valid date.
            $this->parts->isTemporalScalarUnion($property['type']) => sprintf(
                '(is_string(%1$s) ? new DateTimeImmutable(%1$s) : %2$s)',
                sprintf('$data[%s]', $key),
                $raw,
            ),
            // The ITEMS of a temporal container, cast the same way the scalar above is. Without this
            // the property held the strings `validated()` handed over while its docblock promised
            // `array<DateTimeImmutable>` — a lie PHPStan downstream was already believing. `array_map`
            // keeps string keys, so a MAP of dates survives as a map.
            // A null item the document allows is handed over as null: a closure typed `string $item`
            // threw a TypeError on it, a 500 after the validator had accepted the payload.
            $param['isTemporalItems'] === true && $itemsNullable => sprintf(
                'array_map(static fn(?string $item): ?DateTimeImmutable => $item === null ? null : %s, %s)',
                $this->laravelTemporalItem($property),
                $containerRaw,
            ),
            $param['isTemporalItems'] === true => sprintf(
                'array_map(static fn(string $item): DateTimeImmutable => %s, %s)',
                $this->laravelTemporalItem($property),
                $containerRaw,
            ),
            $enumClass !== null => sprintf('%s::from(%s)', PhpEmission::shortClassName($enumClass), $raw),
            // `Circle|Square` written inline: handed over as the array it arrived as, the constructor
            // refused it — a TypeError, a 500 for every request the validator had accepted.
            $inlineDiscriminator !== null => $this->laravelDiscriminatorMatch(
                rawAccess: $containerRaw,
                propertyName: $inlineDiscriminator['propertyName'],
                mapping: $inlineDiscriminator['mapping'],
            ),
            $keptDiscriminator !== null => $this->laravelDiscriminatorMatch(
                rawAccess: $containerRaw,
                propertyName: $keptDiscriminator['propertyName'],
                mapping: $keptDiscriminator['mapping'],
            ),
            $dtoClass !== null && !$builtAsUnionMember => $this->laravelNestedDtoExpression(
                dtoClass: $dtoClass,
                rawAccess: $containerRaw,
                wireName: $property['openApiName'],
            ),
            $itemClass !== null && $this->unions->laravelIsEnumClass($itemClass) && $itemsNullable => sprintf(
                'array_map(static fn(int|string|null $item): ?%1$s => $item === null ? null : %1$s::from(%3$s), %2$s)',
                PhpEmission::shortClassName($itemClass),
                $containerRaw,
                $this->propertyRules->laravelIsIntBackedEnum($itemClass) ? 'self::openApiIntValue($item)' : '$item',
            ),
            $itemClass !== null && $this->unions->laravelIsEnumClass($itemClass) => sprintf(
                'array_map(static fn(int|string $item): %1$s => %1$s::from(%3$s), %2$s)',
                PhpEmission::shortClassName($itemClass),
                $containerRaw,
                $this->propertyRules->laravelIsIntBackedEnum($itemClass) ? 'self::openApiIntValue($item)' : '$item',
            ),
            // The ITEM is built exactly the way a scalar nested value is — through the one place
            // that knows a discriminated union base is an interface with no `fromValidated()` to
            // call. Emitting `%1$s::fromValidated($item)` here was the array half of that same
            // mistake: the scalar path dispatched on the discriminator, the items path called the
            // interface, and the request died on `Error: Call to undefined method`.
            $itemClass !== null && $itemsNullable => sprintf(
                'array_map(static fn(?array $item): ?%s => $item === null ? null : %s, %s)',
                PhpEmission::shortClassName($itemClass),
                $this->laravelNestedDtoExpression($itemClass, '$item', $property['openApiName']),
                $containerRaw,
            ),
            $itemClass !== null => sprintf(
                'array_map(static fn(array $item): %s => %s, %s)',
                PhpEmission::shortClassName($itemClass),
                $this->laravelNestedDtoExpression($itemClass, '$item', $property['openApiName']),
                $containerRaw,
            ),
            // DTOs two containers deep — `array<array<Tag>>`, `array<string, array<Tag>>`, a list of maps
            // of them. Declared as the class, as in runtime and Symfony mode, but handed over as the
            // plain arrays `validated()` holds, so `->getId()` on one was a fatal error.
            $nestedDtoContainer !== null => $nestedDtoContainer,
            // The ITEMS of a list or map of one scalar type, for the reason the scalar above is cast: a
            // query string carries `?ids[]=3` as `["3"]`, which passed `ids.*: integer` and reached a
            // property documented `array<int>` as strings.
            $param['itemScalarCoercion'] !== null => sprintf(
                'array_map(self::openApi%sValue(...), %s)',
                ucfirst($param['itemScalarCoercion']),
                $containerRaw,
            ),
            // A container with no class of its own — a list of lists, a map of scalars — still reaches
            // a constructor parameter typed `array`, so it needs the same accessor.
            default => $param['declaredType'] === 'array' || str_starts_with($param['declaredType'], '?array')
                ? $containerRaw
                : $raw,
        };
    }

    /**
     * The built value behind the guard for an absent or null key: the schema default, null, or no guard
     * where the key is required and not nullable.
     *
     * @param SchemaProperty $property
     * @param array<string, mixed> $param
     */
    private function laravelHydratorAbsenceGuard(array $property, array $param, string $key, string $value): string
    {
        // An optional key with a schema default: absent means that default, as the constructor's own
        // default says. Handing over null instead lost it — `getType()` answered null for a query
        // parameter the document defaults to `all_vendors`. A null is still handed over only where the
        // schema allows one; elsewhere the rules have refused it before this runs.
        $default = $param['defaultExpression'];
        if ($param['required'] !== true && $default !== null && $default !== 'null') {
            $admitsNull = str_starts_with($param['declaredType'], '?')
                || array_intersect(['null', 'mixed'], explode('|', $param['declaredType'])) !== [];
            $value = $admitsNull
                ? sprintf('!array_key_exists(%1$s, $data) ? %2$s : ($data[%1$s] === null ? null : %3$s)', $key, $default, $value)
                : sprintf('($data[%s] ?? null) === null ? %s : %s', $key, $default, $value);
        } elseif ($property['required'] !== true || $property['nullable'] === true) {
            // An optional key is absent from `validated()` when it was not sent, and may be an explicit
            // null when it was — both have to reach the constructor as null without touching the cast.
            $value = sprintf('($data[%s] ?? null) === null ? null : %s', $key, $value);
        }

        return $value;
    }

    /**
     * The expression that builds a container whose VALUES are containers of DTOs, or null when the
     * type is not that shape. One level of `array_map` per container, null kept where `?` allows it.
     */
    private function laravelNestedDtoContainerExpression(string $type, string $rawAccess, string $wireName): ?string
    {
        $outer = $this->laravelContainerValueType($type);
        if ($outer === null) {
            return null;
        }
        $inner = $this->laravelContainerValueType($outer);
        if ($inner === null) {
            return null;
        }

        $leafNullable = str_starts_with($inner, '?');
        $leaf = ltrim($inner, '?');
        if (!array_key_exists($leaf, $this->view->dtoSchemas()) || $this->unions->laravelIsEnumClass($leaf)) {
            return null;
        }

        $build = $this->laravelNestedDtoExpression($leaf, '$item', $wireName);
        $itemClosure = $leafNullable
            ? sprintf('static fn(?array $item): ?%s => $item === null ? null : %s', PhpEmission::shortClassName($leaf), $build)
            : sprintf('static fn(array $item): %s => %s', PhpEmission::shortClassName($leaf), $build);
        $rowClosure = str_starts_with($outer, '?')
            ? sprintf('static fn(?array $row): ?array => $row === null ? null : array_map(%s, $row)', $itemClosure)
            : sprintf('static fn(array $row): array => array_map(%s, $row)', $itemClosure);

        return sprintf('array_map(%s, %s)', $rowClosure, $rawAccess);
    }

    /**
     * The `toArray()` side of `laravelNestedDtoContainerExpression()`, or null when the type is not
     * a container of containers of DTOs.
     */
    private function laravelNestedDtoContainerToWire(string $type, string $access): ?string
    {
        $outer = $this->laravelContainerValueType($type);
        if ($outer === null) {
            return null;
        }
        $inner = $this->laravelContainerValueType($outer);
        if ($inner === null) {
            return null;
        }

        $leaf = ltrim($inner, '?');
        if (!array_key_exists($leaf, $this->view->dtoSchemas()) || $this->unions->laravelIsEnumClass($leaf)) {
            return null;
        }

        $itemMapper = $this->laravelItemToWireMapper($leaf);

        $isMap = static fn(string $container): bool => preg_match('/^\??array<\s*(?:string|int)\s*,/', $container) === 1;
        $row = $isMap($outer)
            ? sprintf('self::openApiJsonObjects(array_map(%s, $row))', $itemMapper)
            : sprintf('array_map(%s, array_values($row))', $itemMapper);
        // A row that is no array — a null where `?` allows it, or what a DTO built by hand holds — goes
        // out as it is: typed `array $row`, the closure threw a TypeError at it.
        $rowClosure = sprintf('static fn(mixed $row): mixed => is_array($row) ? %s : $row', $row);

        return $isMap($type)
            ? sprintf('self::openApiJsonObjects(array_map(%s, %s))', $rowClosure, $access)
            : sprintf('array_map(%s, array_values(%s))', $rowClosure, $access);
    }

    /**
     * The value type of `array<V>` / `array<K, V>` (with any leading `?` on the container dropped), or
     * null when the type is not a generic container.
     */
    private function laravelContainerValueType(string $type): ?string
    {
        $type = ltrim($type, '?');
        if (!str_starts_with($type, 'array<') || !str_ends_with($type, '>')) {
            return null;
        }

        $inner = substr($type, 6, -1);
        $depth = 0;
        $length = strlen($inner);
        for ($i = 0; $i < $length; $i++) {
            $character = $inner[$i];
            if ($character === '<') {
                $depth++;
            } elseif ($character === '>') {
                $depth--;
            } elseif ($character === ',' && $depth === 0) {
                return trim(substr($inner, $i + 1));
            }
        }

        return trim($inner);
    }

    /**
     * How one property goes back onto the wire. Nothing serializes this DTO for us in this mode, so
     * an enum has to be unwrapped to its backing value, a nested DTO recursed into, and a temporal
     * value formatted the way the schema declares it.
     *
     * @param SchemaProperty $property
     */
    private function laravelToArrayExpression(array $property): string
    {
        if (($property['writeOnly'] ?? null) === true) {
            return '';
        }

        $name = $property['name'];
        $propertyAccess = '$this->' . $name;
        // The same answer `resolveLaravelParam()` gives: an optional property with a schema default is
        // not nullable, and `?->` on it read as if it were.
        $nullable = ($property['schemaNullable'] ?? $property['nullable']) === true
            || (!$this->unions->propertyIsRequiredOnInput($property) && $this->laravelDefaultLiteral(
                property: $property,
                phpType: str_contains($property['type'], '<') ? 'array' : $property['type'],
            ) === '');
        $arrow = $nullable ? '?->' : '->';

        if ($this->parts->temporalGetterBody($property) !== null) {
            return sprintf('$this->%s()', 'get' . ucfirst($name));
        }

        // A temporal container goes out through its getter for the same reason the scalar does — the
        // getter is the one place that knows `format: date` must not grow a time part. A MAP still
        // needs the object cast around it: `type: object` is `{}` on the wire even when empty, and
        // `json_encode()` cannot tell an empty map from an empty list.
        if ($this->parts->temporalArrayGetterBody($property) !== null) {
            $formatted = sprintf('$this->%s()', 'get' . ucfirst($name));

            if (($property['isMap'] ?? null) !== true) {
                return $formatted;
            }

            return $nullable
                ? sprintf('%s === null ? null : self::openApiJsonObjects(%s)', $propertyAccess, $formatted)
                : sprintf('self::openApiJsonObjects(%s)', $formatted);
        }

        if ($this->propertyRules->laravelEnumClass($property) !== null) {
            return $propertyAccess . $arrow . 'value';
        }

        // DTOs two containers deep (see `laravelNestedDtoContainerExpression()`): each one written out
        // with its own `toArray()`, lists reindexed and maps kept as JSON objects at both levels.
        $nestedWire = $this->laravelNestedDtoContainerToWire($property['type'], $propertyAccess);
        if ($nestedWire !== null) {
            return $nullable ? sprintf('%s === null ? null : %s', $propertyAccess, $nestedWire) : $nestedWire;
        }

        // A map must encode as a JSON object, empty or not — `type: object` says so, and runtime mode
        // casts for exactly that reason. Nothing third-party sits in the way here. The cast is deep: a
        // free-form value can nest maps at any level, and each one is an object on the wire.
        if (($property['isMap'] ?? null) === true) {
            return $this->laravelMapToWire($property, $propertyAccess, $nullable);
        }

        if ($this->unions->laravelDtoClass($property) !== null || $this->laravelRules->laravelInlineDiscriminator($property) !== null) {
            // Held as `mixed` — an inline `discriminator` over branches that are no class, say only
            // `{type: null}` — the property takes what a DTO built by hand puts there, and `->toArray()` on
            // an int was an Error. A DTO goes out as its `jsonSerialize()`, as below; anything else as it
            // is, null included.
            if (!$this->laravelHoldsObjectType($property['type'])) {
                return sprintf('%1$s instanceof JsonSerializable ? %1$s->jsonSerialize() : %1$s', $propertyAccess);
            }
            // `jsonSerialize()`, not `toArray()`: the object with nothing to write, or with properties named
            // `0..n-1`, is the array PHP cannot tell from a LIST, and `jsonSerialize()` hands it back as
            // the object. Spelled long-hand for the nullable case: `?->` reads the same, and is kept off.
            return $nullable
                ? sprintf('%s === null ? null : %s->jsonSerialize()', $propertyAccess, $propertyAccess)
                : sprintf('%s->jsonSerialize()', $propertyAccess);
        }

        $itemsWire = $this->laravelItemListToWire($property, $propertyAccess, $nullable);
        if ($itemsWire !== null) {
            return $itemsWire;
        }

        // A container whose type says nothing about its items — the items are a union of classes, or
        // the property itself is a union of a list and a map — is written through `openApiJsonValue()`: a
        // DTO item as its `toArray()`, which `json_encode()` would otherwise write as `{}` from private
        // state. A union that admits a map goes out keyed as the value is, as in runtime mode;
        // `array_values()` turned `{"702": "label"}` into `["label"]`.
        if ($this->laravelIsUntypedContainer($property)) {
            return $this->laravelUntypedContainerToWire($property, $propertyAccess, $nullable);
        }

        // A LIST is reindexed on the way out, for the reason spelled out in `RuntimeEmitter`: the
        // document promised a JSON array, PHP keys are not part of that promise, and the result of an
        // `array_filter()` handed to the constructor would otherwise be written as `{"0":…,"2":…}`. A
        // MAP never reaches here — it returned above, where its keys ARE the data.
        if ($this->laravelDescribesList($property)) {
            return $this->laravelListToWire($property, $propertyAccess, $nullable);
        }

        return $this->laravelUnionToWire($property, $propertyAccess);
    }

    /**
     * The properties `toArray()` writes by the wire schema, `wire name => PHP name`, or null for none: those that
     * may hold a container the class built no object for (`DtoParts::holdsUntypedContainers()`), whose empty
     * containers, at any depth, the schema decides: `{}` for an object, `[]` for a list. A class held below
     * wrote itself, and is not walked. The writers per property guess below what the type names: a class held
     * as the array it decoded to (three containers deep nothing builds it), the value of a union of a class
     * and an object of no class, a `prefixItems` position, a `patternProperties` value. The schema names
     * each of them.
     *
     * @param array<int, SchemaProperty> $properties
     */
    private function laravelHeldContainersLiteral(string $className, array $properties): ?string
    {
        $entries = [];
        foreach ($properties as $property) {
            if (
                ($property['writeOnly'] ?? null) !== true
                && $this->parts->holdsUntypedContainers($property['type'])
                && $this->wire->describesBelow($className, $property['openApiName'])
            ) {
                $entries[] = $this->emission->phpStringLiteral($property['openApiName']) . ' => ' . $this->emission->phpStringLiteral($property['name']);
            }
        }

        return $entries === [] ? null : '[' . implode(', ', array_values(array_unique($entries))) . ']';
    }

    /**
     * Whether the PHP type admits classes and interfaces only, null aside (`Fox`, `?Shape`,
     * `Circle|Square|null`): nothing else gets past the constructor, so `->toArray()` cannot miss.
     */
    private function laravelHoldsObjectType(string $type): bool
    {
        $members = array_diff(explode('|', ltrim($type, '?')), ['null']);
        foreach ($members as $member) {
            if (preg_match('/^[A-Za-z_\\\][\w\\\]*$/', $member) !== 1 || in_array(strtolower($member), ['int', 'float', 'string', 'bool', 'true', 'false', 'mixed', 'array', 'object', 'iterable'], true)) {
                return false;
            }
        }

        return $members !== [];
    }

    /**
     * A map on the wire: a JSON object, empty or not, at every level.
     *
     * @param SchemaProperty $property
     */
    private function laravelMapToWire(array $property, string $propertyAccess, bool $nullable): string
    {
        // `openApiJsonObjects()` converts ARRAYS and hands anything else back untouched, so a map whose
        // VALUES are DTOs or enums has to be flattened first — otherwise the objects reach
        // `json_encode()`, which sees only public state and writes `{}` for a DTO whose properties
        // are private. `array_map()` over one array keeps the string keys, so the map survives.
        // A value the document types as an object — `{type: object}`, or an object member of a
        // union without an array one — is `{}` when empty; `openApiJsonObjects()` alone wrote the empty
        // value back as `[]`, since `array_is_list([])` holds.
        $valueClass = $this->unions->laravelDtoItemClass($property);
        $objectValues = $valueClass === null ? $this->laravelObjectItemWriter($property) : null;
        $mapped = match (true) {
            $valueClass !== null => sprintf('array_map(%s, %s)', $this->laravelItemToWireMapper($valueClass), $propertyAccess),
            $objectValues !== null => sprintf('array_map(%s, %s)', $objectValues, $propertyAccess),
            default => $propertyAccess,
        };

        return $nullable
            ? sprintf('%s === null ? null : self::openApiJsonObjects(%s)', $propertyAccess, $mapped)
            : sprintf('self::openApiJsonObjects(%s)', $mapped);
    }

    /**
     * A list whose items are objects — maps, DTOs or enums, or objects through a union — written item by
     * item; null where the property is no such list.
     *
     * @param SchemaProperty $property
     */
    private function laravelItemListToWire(array $property, string $propertyAccess, bool $nullable): ?string
    {
        if ($this->laravelDescribesListOfMaps($property['type'])) {
            $itemSchema = $this->propertyRules->laravelConstraintsFor($property)['items'] ?? null;
            // An item that is no array — a value a caller put in by hand — is written as it is, for the
            // validation to name: typed `?array`, the mapper threw a TypeError at it.
            $mapper = sprintf(
                'static fn(mixed $item): mixed => is_array($item) ? %s : $item',
                is_array($itemSchema) ? $this->laravelObjectFromSchema($itemSchema, '$item', 0) : 'self::openApiJsonObjects($item)',
            );

            return $nullable
                ? sprintf('%s === null ? null : array_map(%s, array_values(%s))', $propertyAccess, $mapper, $propertyAccess)
                : sprintf('array_map(%s, array_values(%s))', $mapper, $propertyAccess);
        }

        $itemClass = $this->unions->laravelDtoItemClass($property);
        if ($itemClass !== null) {
            $mapper = $this->laravelItemToWireMapper($itemClass);

            return $nullable
                ? sprintf('%s === null ? null : array_map(%s, array_values(%s))', $propertyAccess, $mapper, $propertyAccess)
                : sprintf('array_map(%s, array_values(%s))', $mapper, $propertyAccess);
        }

        // A list whose items are objects only through a union or an `allOf`, or one list further down
        // (`items: {anyOf: [{type: object}, {type: integer}]}`, `items: {type: array, items: {type:
        // object}}`): an empty item is `{}`. `openApiJsonValue()` cannot tell it from an empty list and
        // wrote `[]`; the writer asks the schema instead.
        $objectItems = $this->laravelObjectItemWriter($property);
        if ($objectItems !== null) {
            $wire = sprintf('array_map(%s, array_values(%s))', $objectItems, $propertyAccess);

            return $nullable ? sprintf('%s === null ? null : %s', $propertyAccess, $wire) : $wire;
        }

        return null;
    }

    /**
     * A container whose type says nothing about its items, written through `openApiJsonValue()`.
     *
     * @param SchemaProperty $property
     */
    private function laravelUntypedContainerToWire(array $property, string $propertyAccess, bool $nullable): string
    {
        $wire = ($property['isShapeUnion'] ?? false) === true
            ? sprintf('self::openApiJsonValue(%s)', $propertyAccess)
            : sprintf('array_map(self::openApiJsonValue(...), array_values(%s))', $propertyAccess);
        // A list-or-map union holds `{}` and `{"0": 1}` as the PHP lists `[]` and `[1]`;
        // `fromValidated()` noted the keys the body sent an object for.
        if ($this->parts->holdsJsonObjectAsList($property)) {
            $wire = sprintf(
                '(in_array(%s, $this->receivedJsonObjectKeys, true) && is_array(%s) && array_is_list(%s) ? (object)%s : %s)',
                $this->emission->phpStringLiteral($property['openApiName']),
                $propertyAccess,
                $propertyAccess,
                $wire,
                $wire,
            );
        }

        return $nullable ? sprintf('%s === null ? null : %s', $propertyAccess, $wire) : $wire;
    }

    /**
     * A list, reindexed on the way out — alone or as one member of a union.
     *
     * @param SchemaProperty $property
     */
    private function laravelListToWire(array $property, string $propertyAccess, bool $nullable): string
    {
        // `array|bool`: the list is one member, and `array_values()` on the other was a TypeError.
        $topLevelMembers = array_diff(explode('|', ltrim((string)preg_replace('/<.*>/s', '', $property['type']), '?')), ['null']);
        // `anyOf: [{type: object}, {type: string}]`: the array is the OBJECT member, and
        // `array_values()` wrote `{"a": 1}` back as `[1]`.
        if (count($topLevelMembers) > 1 && $this->propertyRules->laravelUnionAdmitsObjectButNoArray($this->propertyRules->laravelConstraintsFor($property))) {
            return sprintf('is_array(%1$s) ? (object)%1$s : %1$s', $propertyAccess);
        }
        // `anyOf: [{anyOf: [{type: object}, {type: boolean}]}, {type: array}]`: the object member sits
        // in a nested union, and `array_values()` wrote `{"a": 1}` back as `[1]`. The array may be
        // either, so it goes out keyed as it is.
        $admittedTypes = $this->parts->admittedJsonTypes($this->propertyRules->laravelConstraintsFor($property));
        if (count($topLevelMembers) > 1 && $admittedTypes !== null && in_array('object', $admittedTypes, true)) {
            return $propertyAccess;
        }
        if (count($topLevelMembers) > 1) {
            return sprintf('is_array(%1$s) ? array_values(%1$s) : %1$s', $propertyAccess);
        }

        return $nullable
            ? sprintf('%s === null ? null : array_values(%s)', $propertyAccess, $propertyAccess)
            : sprintf('array_values(%s)', $propertyAccess);
    }

    /**
     * A scalar or a union of members: a class member as its `toArray()`, an enum member as its value, a
     * date formatted, the rest as they are.
     *
     * @param SchemaProperty $property
     */
    private function laravelUnionToWire(array $property, string $propertyAccess): string
    {
        // A union with one class member writes the object the way a plain nested DTO is written; the
        // scalar members go out as they are.
        $unionDtoMember = $this->parts->unionClassBesideScalars($property['type']);
        $wire = $unionDtoMember === null
            ? $this->laravelUnionEnumToWire($property, $propertyAccess)
            : sprintf(
                '%1$s instanceof %2$s ? %1$s->jsonSerialize() : (%3$s)',
                $propertyAccess,
                PhpEmission::shortClassName($unionDtoMember),
                $this->laravelUnionEnumToWire($property, $propertyAccess),
            );

        // A date beside other members — `DateTimeImmutable|Shade`, `int|DateTimeImmutable` — went out as
        // the PHP object, which `json_encode()` writes as `{"date": …, "timezone_type": 3}`. So did a union
        // of ONE temporal member (`anyOf: [{format: date}]`, `oneOf: [{format: date-time}, {type: null}]`),
        // collapsed to `?DateTimeImmutable` with no `temporalFormat` for the getter above to read.
        $collapsedTemporalUnion = PhpEmission::shortClassName(ltrim($property['type'], '?')) === 'DateTimeImmutable'
            && ($property['unionTemporalFormats'] ?? []) !== [];
        if ($collapsedTemporalUnion || (str_contains($property['type'], '|') && in_array('DateTimeImmutable', array_map(PhpEmission::shortClassName(...), $this->unions->unionMembersBesideNull($property['type'])), true))) {
            $formatted = ($property['unionTemporalFormats'] ?? []) === ['date']
                ? sprintf("%s->format('Y-m-d')", $propertyAccess)
                : sprintf("(%1\$s->format('u') === '000000' ? %1\$s->format('c') : %1\$s->format('Y-m-d\\TH:i:s.uP'))", $propertyAccess);

            return sprintf('%1$s instanceof DateTimeImmutable ? %2$s : (%3$s)', $propertyAccess, $formatted, $wire);
        }

        return $wire;
    }

    /**
     * A union with an enum member writes the case's value, the way a plain enum property does.
     *
     * @param SchemaProperty $property
     */
    private function laravelUnionEnumToWire(array $property, string $propertyAccess): string
    {
        foreach (explode('|', str_replace('?', '', $property['type'])) as $member) {
            $enumName = PhpEmission::shortClassName(trim($member));
            if (str_contains($property['type'], '|') && array_key_exists($enumName, $this->view->enumSchemas())) {
                return sprintf('%1$s instanceof %2$s ? %1$s->value : %1$s', $propertyAccess, $enumName);
            }
        }

        return $propertyAccess;
    }

    /**
     * The expression that writes the array `$access`, which the document types as an object with
     * schema `$schema`, as a JSON object. Where the schema says what its VALUES are — a map of objects,
     * a map of lists of objects — each value is written by that schema too: `openApiJsonObjects()` alone
     * guessed every level below with `array_is_list()`, and an empty object two containers down went
     * out as `[]`.
     *
     * @param array<array-key, mixed> $schema
     */
    private function laravelObjectFromSchema(array $schema, string $access, int $depth): string
    {
        // A class held as the array it decoded to (three containers deep nothing builds it): its own empty
        // objects are found by its wire schema — `openApiJsonObjects()` alone wrote `{"tags":{}}` back `[]`.
        $class = $this->propertyRules->laravelReferencedClass($schema);
        if ($class !== null && $this->wire->judgesTheBodyOf($class)) {
            return sprintf(
                // An empty one comes back a `\stdClass` already, which `openApiJsonObjects()` does not take.
                "(static fn(mixed \$held): mixed => is_array(\$held) ? self::openApiJsonObjects(\$held) : \$held)(self::openApiEmptyObjectsBySchema(%s, ['x-php-schema-of' => %s::class], 0))",
                $access,
                $this->propertyRules->laravelDtoClassRef($class),
            );
        }
        // A recursion into a list component (`Tree: {type: array, items: {$ref: Tree}}`) is no object: its
        // empty lists stay `[]` — `openApiJsonObjects()` wrote `{"tree":[[],[[]]]}` back `[[],[{}]]`.
        $recursion = $schema['x-openapi-recurse'] ?? null;
        $definition = is_string($recursion) ? $this->view->dtoSchemas()[$recursion] ?? null : null;
        if (is_array($definition) && in_array('array', (array)($definition['type'] ?? []), true)) {
            return sprintf('self::openApiJsonValue(%s)', $access);
        }

        $values = $schema['additionalProperties'] ?? null;
        $properties = $schema['properties'] ?? null;
        $valueWriter = is_array($values) && $values !== [] && (!is_array($properties) || $properties === [])
            ? $this->laravelValueFromSchema($values, $depth + 1)
            : null;

        return $valueWriter === null
            ? sprintf('self::openApiJsonObjects(%s)', $access)
            : sprintf('(object)array_map(%s, %s)', $valueWriter, $access);
    }

    /**
     * The closure that writes one value by its schema when the schema says something `openApiJsonObjects()`
     * cannot see — an object, or a list that holds one at some depth — or null when the value can be
     * left to it.
     *
     * @param array<array-key, mixed> $schema
     */
    private function laravelValueFromSchema(array $schema, int $depth): ?string
    {
        $types = $depth > LaravelPropertyRules::LARAVEL_SHAPE_PATH_DEPTH ? null : $this->parts->admittedJsonTypes($schema);
        if ($types === null) {
            return null;
        }
        if (in_array('object', $types, true) && !in_array('array', $types, true)) {
            $composed = array_intersect(['anyOf', 'oneOf', 'allOf'], array_keys($schema)) !== [];

            return sprintf(
                'static fn(mixed $item): mixed => is_array($item) ? %s : %s',
                $this->laravelObjectFromSchema($schema, '$item', $depth),
                $composed ? 'self::openApiJsonValue($item)' : '$item',
            );
        }
        $items = $schema['items'] ?? null;
        if (array_values(array_diff($types, ['null'])) !== ['array'] || !is_array($items)) {
            return null;
        }
        $itemWriter = $this->laravelValueFromSchema($items, $depth + 1);

        return $itemWriter === null
            ? null
            : sprintf('static fn(mixed $item): mixed => is_array($item) ? array_map(%s, array_values($item)) : $item', $itemWriter);
    }

    /**
     * The closure that writes one item (of a list) or value (of a map) whose schema admits an object
     * and no array — `{type: object}`, `anyOf: [{type: object}, {type: integer}]`, `allOf: [{type:
     * object}]` — possibly under further lists (`items: {type: array, items: {type: object}}`). An
     * array there IS the object, so it is written as one, `{}` when empty; anything else goes through
     * `openApiJsonValue()`. Null when the container is not such a list or map, or the items could also be
     * an array: a union with an array member is left to the value, as before.
     *
     * @param SchemaProperty $property
     */
    private function laravelObjectItemWriter(array $property): ?string
    {
        if (($property['isShapeUnion'] ?? false) === true || !str_starts_with(ltrim($property['type'], '?'), 'array')) {
            return null;
        }
        $constraints = $this->propertyRules->laravelConstraintsFor($property);
        $isMap = ($property['isMap'] ?? null) === true;
        $containerTypes = $this->parts->admittedJsonTypes($constraints);
        if ($containerTypes === null || array_values(array_diff($containerTypes, ['null'])) !== [$isMap ? 'object' : 'array']) {
            return null;
        }

        $schema = $constraints[$isMap ? 'additionalProperties' : 'items'] ?? null;
        $depth = 0;
        while (is_array($schema)) {
            $types = $this->parts->admittedJsonTypes($schema);
            if ($types === null) {
                return null;
            }
            if (in_array('object', $types, true) && !in_array('array', $types, true)) {
                // A list of `{type: object}` items, at the top, is already written by the list-of-maps
                // mapper; this writer is for what that one does not reach.
                // A union member beside the object may be a generated class or an enum, which
                // `openApiJsonValue()` writes; a plain `type: object` leaves nothing but null beside an array.
                $composed = array_intersect(['anyOf', 'oneOf', 'allOf'], array_keys($schema)) !== [];
                $writer = sprintf(
                    'static fn(mixed $item): mixed => is_array($item) ? %s : %s',
                    $this->laravelObjectFromSchema($schema, '$item', 0),
                    $composed ? 'self::openApiJsonValue($item)' : '$item',
                );
                for ($level = 0; $level < $depth; $level++) {
                    $writer = sprintf('static fn(mixed $row): mixed => is_array($row) ? array_map(%s, array_values($row)) : $row', $writer);
                }

                return $writer;
            }
            if (array_values(array_diff($types, ['null'])) !== ['array']) {
                return null;
            }
            $schema = $schema['items'] ?? null;
            $depth++;
        }

        return null;
    }

    /**
     * A bare `array`: no item type the generator could name, so the value decides how it is written.
     *
     * @param SchemaProperty $property
     */
    private function laravelIsUntypedContainer(array $property): bool
    {
        return ltrim($property['type'], '?') === 'array' && ($property['isMap'] ?? null) !== true;
    }

    /**
     * @param array<int, SchemaProperty> $properties
     */
    private function laravelNeedsJsonValueHelper(array $properties): bool
    {
        foreach ($properties as $property) {
            if (($property['writeOnly'] ?? null) !== true && ($this->laravelIsUntypedContainer($property) || str_contains($this->laravelToArrayExpression($property), 'self::openApiJsonValue('))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether this property is a LIST — an array whose keys the wire form does not carry.
     *
     * @param SchemaProperty $property
     */
    private function laravelDescribesList(array $property): bool
    {
        return str_starts_with($property['type'], 'array')
            && ($property['isMap'] ?? null) !== true;
    }

    /**
     * The closure that turns ONE container value into its wire form: an enum into its backing value,
     * a DTO into its array. Used by both containers — a list maps it over the items, a map maps it
     * over the values and then casts the result.
     *
     * The closure takes ANY item and writes one that is not the class as it is — a null (`array<?Fox>`,
     * an item `oneOf: [$ref, null]`), and whatever else a DTO built by hand holds where PHP's `array`
     * lets it: an int, a string, a nested array. Typed `Fox $item` or `?JsonSerializable $item`, each
     * was a TypeError in `toArray()`; written as it is, the application's own validation of the
     * response sees the real value, as in runtime mode.
     */
    private function laravelItemToWireMapper(string $itemClass): string
    {
        if ($this->unions->laravelIsEnumClass($itemClass)) {
            return sprintf('static fn(mixed $item): mixed => $item instanceof %s ? $item->value : $item', PhpEmission::shortClassName($itemClass));
        }

        // A DTO item goes out as its `jsonSerialize()` — `toArray()`, with an object that has nothing to
        // write as `{}` — asked of the interface every Laravel DTO implements rather than of the item
        // class. Laravel mode flattens `allOf`, so a variant `allOf: [$ref Base, {…}]` does NOT extend
        // `Base`, yet the schema admits it wherever `Base` is: asked `instanceof Base`, a map of variants
        // would go out as the objects. `openApiJsonObjects()` leaves a non-array alone, so a cast item
        // survives the map cast that follows it.
        return 'static fn(mixed $item): mixed => $item instanceof JsonSerializable ? $item->jsonSerialize() : $item';
    }

    /**
     * Forgets which classes of the PREVIOUS document carried an interpreter.
     *
     * Hygiene, not a fix: the map is keyed by class name and is always written before it is read for
     * that class, and a class the new document does not declare is never rendered and so never asked
     * about — measured across two generations from one Command instance, with and without an
     * interpreter, and the output was identical either way. It is cleared anyway so a second document
     * cannot inherit a fact about the first, which is the same reason
     * `resetSymfonyReachabilityCache()` exists next to it.
     */
    private function resetLaravelRenderState(): void
    {
        $this->laravelClassesWithInterpreter = [];
        $this->laravelRules->forgetLaravelRecursiveFolds();
    }

    /**
     * The path, header and cookie parameters of a parameters DTO, OpenAPI name => `in`, in document
     * order: Laravel validates the query string and the body only, so the code validating the request
     * has to bring these in itself — without them a required one's `present` rule fails on every
     * request. Empty for any other class.
     *
     * @return array<string, string>
     */
    private function laravelParameterLocations(string $className): array
    {
        if (!array_key_exists($className, $this->view->parameterPayloadClasses())) {
            return [];
        }
        $locations = [];
        $properties = $this->view->dtoSchemas()[$className]['properties'] ?? [];
        foreach (is_array($properties) ? $properties : [] as $name => $schema) {
            // A name that reads as an integer (`7`) is an int key of the map.
            $name = (string)$name;
            $in = is_array($schema) ? ($schema['x-parameter-in'] ?? null) : null;
            if (in_array($in, ['path', 'header', 'cookie'], true)) {
                $locations[$name] = $in;
            }
        }

        return $locations;
    }

    /**
     * The FormRequest for a request-payload class: the first-party place where Laravel resolves,
     * validates and only then hands the controller a typed object.
     *
     * It is deliberately thin — `rules()`, `withValidator()` and `toDto()` all delegate to the DTO — so
     * the two files never disagree, and an application that prefers its own FormRequest can ignore this
     * one and call the same three methods.
     */
    private function renderLaravelFormRequestClass(string $namespace, string $dtoClassName): string
    {
        if ($this->laravelHasVariantFormRequest($dtoClassName)) {
            return $this->renderLaravelVariantFormRequestClass($namespace, $dtoClassName);
        }
        $unionBody = $this->unions->laravelUnionBodyMembers($dtoClassName);
        if ($unionBody !== null) {
            return $this->renderLaravelUnionMembersFormRequestClass(
                namespace: $namespace,
                dtoClassName: $dtoClassName,
                members: $unionBody['members'],
                exactlyOne: $unionBody['exactlyOne'],
            );
        }

        $hasInterpreter = $this->laravelClassesWithInterpreter[$dtoClassName] ?? false;

        // `withValidator()` is always forwarded: besides the interpreter it keeps the containers
        // `validated()` returns whole (see the DTO's method).
        $imports = [];
        $this->emission->importLibraryClass(fqcn: 'Illuminate\Foundation\Http\FormRequest', namespace: $namespace, useStatements: $imports);
        $this->emission->importLibraryClass(fqcn: 'Illuminate\Validation\Validator', namespace: $namespace, useStatements: $imports);
        sort($imports);

        // Laravel validates the query string and the body only. A parameter declared `in: path`,
        // `header` or `cookie` is elsewhere, and without being brought in its `present` rule failed
        // on every request — the FormRequest answered 422 whatever was sent.
        $located = ['path' => [], 'header' => [], 'cookie' => []];
        foreach ($this->laravelParameterLocations($dtoClassName) as $name => $in) {
            $located[$in][] = $name;
        }

        return $this->emission->renderPhpTemplate(templateName: 'formrequest.laravel.php.twig', context: [
            'namespace' => $namespace,
            'imports' => $imports,
            'className' => $dtoClassName . 'FormRequest',
            'dtoClassName' => $dtoClassName,
            'payloadAlias' => $this->laravelPayloadAlias($dtoClassName),
            'hasInterpreter' => $hasInterpreter,
            'judgesWire' => $this->wire->judgesTheBodyOf($dtoClassName),
            'pathParameters' => $located['path'],
            'headerParameters' => $located['header'],
            'cookieParameters' => $located['cookie'],
            'readsParameters' => $this->laravelRules->laravelParameterReads($this->types->getSchemaProperties($dtoClassName)) !== [],
            'rulesKeyType' => $this->laravelRules->laravelRulesKeyType(array_column($this->types->getSchemaProperties($dtoClassName), 'openApiName')),
            'sourceEndpoint' => $this->view->endpointByClass()[$dtoClassName] ?? null,
            'sourceSpecLink' => $this->placement->resolveSpecLink($dtoClassName),
        ]);
    }

    /**
     * A body that is one of several variants — a discriminated `oneOf`/`anyOf`, or the base of the
     * allOf pattern — is an interface, with no `rules()` or `fromValidated()` of its own. Its FormRequest
     * reads the discriminator and takes everything from the variant it names.
     */
    private function laravelHasVariantFormRequest(string $className): bool
    {
        return $this->laravelRules->laravelDiscriminatorBaseIsInterface($className)
            && ($this->view->discriminatorSchemas()[$className]['mapping'] ?? []) !== [];
    }

    private function renderLaravelVariantFormRequestClass(string $namespace, string $dtoClassName): string
    {
        $discriminator = $this->view->discriminatorSchemas()[$dtoClassName];
        $imports = [];
        $this->emission->importLibraryClass(fqcn: 'Illuminate\Foundation\Http\FormRequest', namespace: $namespace, useStatements: $imports);
        $this->emission->importLibraryClass(fqcn: 'Illuminate\Validation\Validator', namespace: $namespace, useStatements: $imports);
        $this->emission->importLibraryClass(fqcn: 'LogicException', namespace: $namespace, useStatements: $imports);
        // The template names the facade in full, as the enum rule does; a document's own `Rule` gets it
        // an alias from the import pass instead of this plain import.
        if (!$this->emission->namespaceDeclaresClass('Rule', $namespace)) {
            $imports[] = 'Illuminate\Validation\Rule';
        }
        $arms = [];
        foreach ($discriminator['mapping'] as $value => $variant) {
            $this->emission->appendImportForClass($imports, $variant, $namespace, $dtoClassName . 'FormRequest');
            $arms[] = ['value' => (string)$value, 'variant' => PhpEmission::shortClassName($variant)];
        }
        $imports = array_values(array_unique($imports));
        sort($imports);

        return $this->emission->renderPhpTemplate(templateName: 'formrequest.laravel-union.php.twig', context: [
            'namespace' => $namespace,
            'imports' => $imports,
            'className' => $dtoClassName . 'FormRequest',
            'dtoClassName' => $dtoClassName,
            'discriminatorProperty' => $discriminator['propertyName'],
            'arms' => $arms,
            'sourceEndpoint' => $this->view->endpointByClass()[$dtoClassName] ?? null,
            'sourceSpecLink' => $this->placement->resolveSpecLink($dtoClassName),
        ]);
    }

    /**
     * A body that is an undiscriminated union of classes is an interface too, and nothing in the
     * payload names the member: its FormRequest tries every member's rules and schema checks, and
     * takes the member the `oneOf` / `anyOf` rule leaves.
     *
     * @param list<string> $members
     */
    private function renderLaravelUnionMembersFormRequestClass(string $namespace, string $dtoClassName, array $members, bool $exactlyOne): string
    {
        $imports = [];
        $this->emission->importLibraryClass(fqcn: 'Illuminate\Foundation\Http\FormRequest', namespace: $namespace, useStatements: $imports);
        $this->emission->importLibraryClass(fqcn: 'Illuminate\Validation\Validator', namespace: $namespace, useStatements: $imports);
        $this->emission->importLibraryClass(fqcn: 'LogicException', namespace: $namespace, useStatements: $imports);
        $memberNames = [];
        foreach ($members as $member) {
            $this->emission->appendImportForClass($imports, $member, $namespace, $dtoClassName . 'FormRequest');
            $memberNames[] = PhpEmission::shortClassName($member);
        }
        $imports = array_values(array_unique($imports));
        sort($imports);

        return $this->emission->renderPhpTemplate(templateName: 'formrequest.laravel-members.php.twig', context: [
            'namespace' => $namespace,
            'imports' => $imports,
            'className' => $dtoClassName . 'FormRequest',
            'dtoClassName' => $dtoClassName,
            'members' => $memberNames,
            'exactlyOne' => $exactlyOne,
            'sourceEndpoint' => $this->view->endpointByClass()[$dtoClassName] ?? null,
            'sourceSpecLink' => $this->placement->resolveSpecLink($dtoClassName),
        ]);
    }

    /**
     * A FormRequest is emitted for the classes that describe an INCOMING payload — a request body or an
     * operation's parameters — and for nothing else: a response DTO or a shared component has no
     * request to validate.
     */
    private function laravelEmitsFormRequestFor(string $className): bool
    {
        return $this->config->mode === GenerateDtoCommand::ATTRIBUTE_MODE_LARAVEL
            && $this->config->laravelFormRequest
            && array_key_exists($className, $this->view->requestPayloadClasses())
            && (
                ($this->laravelClassesWithInterpreter[$className] ?? null) !== null
                || $this->laravelHasVariantFormRequest($className)
                || $this->unions->laravelUnionBodyMembers($className) !== null
            );
    }

    /**
     * `array<array<string, V>>` — a list whose members are maps, so each member has to be cast on the
     * way out or an empty one encodes as `[]` (the same defect section 12 fixed in runtime mode).
     */
    private function laravelDescribesListOfMaps(string $phpType): bool
    {
        return preg_match('/^\??array<\??array<string, /', $phpType) === 1;
    }

    /**
     * Whether the class needs the deep map-to-object cast helper.
     *
     * @param array<int, SchemaProperty> $properties
     */
    private function laravelNeedsJsonObjectHelper(array $properties): bool
    {
        foreach ($properties as $property) {
            if (($property['isMap'] ?? null) === true || $this->laravelDescribesListOfMaps($property['type']) || $this->laravelObjectItemWriter($property) !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * The expression emitted where a payload would have to become an undiscriminated union member.
     *
     * It throws, and it says the same thing the generation-time warning said — which is the point. The
     * previous expression called a factory the interface does not declare, so the request died on
     * `Error: Call to undefined method X::fromValidated()`: a PHP-level accident naming an internal
     * artefact, for a document-level limitation the generator already knew about and had reported.
     */
    private function laravelUnhydratableUnionThrow(string $unionClass, string $wireName): string
    {
        return sprintf(
            'throw new \RuntimeException(%s)',
            $this->emission->phpStringLiteral(sprintf(
                'Property "%s" is typed as %s, a union with no discriminator: the document does not say '
                    . 'which member a payload is, so it cannot be hydrated. Add a discriminator to %s, or '
                    . 'type the property as one member.',
                $wireName,
                PhpEmission::shortClassName($unionClass),
                PhpEmission::shortClassName($unionClass),
            )),
        );
    }

    /**
     * How a nested DTO value is built.
     *
     * A discriminated union is an INTERFACE here, so there is no `fromValidated()` to call: the payload
     * decides which member it is, exactly as the runtime deserializer and Symfony's `#[DiscriminatorMap]`
     * do. Without this the property came out empty and the data was silently lost — the normalization
     * parity suite caught it.
     */
    private function laravelNestedDtoExpression(string $dtoClass, string $rawAccess, string $wireName): string
    {
        // A union COMPONENT of `$ref` classes (or of unions of them) with no discriminator — a list item,
        // a map value — is built as the first member whose own schema the value matches, as a property of
        // that type is; the validator has already decided one does. It used to throw below, a 500 for every valid item.
        $members = $this->unions->laravelUnionComponentMembers($dtoClass);
        if ($members !== []) {
            $lastMember = array_pop($members);
            $arms = [];
            foreach ($members as $memberClass) {
                $arms[] = sprintf(
                    '%s => %s::fromValidated(%s)',
                    $this->laravelRules->laravelUnionMemberMatchCondition($memberClass, $rawAccess),
                    PhpEmission::shortClassName($memberClass),
                    $rawAccess,
                );
            }
            // A branch of assertions alone names no class: a value only it takes is refused by name rather than
            // built into the last member, a TypeError (5.3.4).
            if ($this->unions->laravelUnionComponentHasClasslessBranch($dtoClass)) {
                $arms[] = sprintf(
                    '%s => %s::fromValidated(%s)',
                    $this->laravelRules->laravelUnionMemberMatchCondition($lastMember, $rawAccess),
                    PhpEmission::shortClassName($lastMember),
                    $rawAccess,
                );
                $arms[] = sprintf(
                    'default => throw new \RuntimeException(%s)',
                    $this->emission->phpStringLiteral(sprintf(
                        'Property "%s" holds a value only a branch of %s that names no class takes (a branch of '
                            . 'assertions alone): there is no class to build it as. Give that branch properties, or '
                            . 'type the property as one member.',
                        $wireName,
                        PhpEmission::shortClassName($dtoClass),
                    )),
                );
            } else {
                $arms[] = sprintf('default => %s::fromValidated(%s)', PhpEmission::shortClassName($lastMember), $rawAccess);
            }

            return sprintf('match (true) { %s }', implode(', ', $arms));
        }

        // A union of objects with no discriminator has no member to choose, so there is nothing to call.
        // Emitting `Interface::fromValidated()` anyway is what produced `Error: Call to undefined method`
        // at request time, for a payload the document allows and the generator had already warned about.
        if ($this->unions->isUnhydratableUnionClass($dtoClass)) {
            return $this->laravelUnhydratableUnionThrow($dtoClass, $wireName);
        }

        // A plain `type: object` base with a discriminator is a class of its own and hydrates itself;
        // only a union base has no `fromValidated()` to call.
        if (
            !array_key_exists($dtoClass, $this->view->discriminatorSchemas())
            || !$this->laravelRules->laravelDiscriminatorBaseIsInterface($dtoClass)
        ) {
            return sprintf('%s::fromValidated(%s)', PhpEmission::shortClassName($dtoClass), $rawAccess);
        }

        $discriminator = $this->view->discriminatorSchemas()[$dtoClass];
        $mapping = $discriminator['mapping'];
        if ($mapping === []) {
            return sprintf('%s::fromValidated(%s)', PhpEmission::shortClassName($dtoClass), $rawAccess);
        }

        return $this->laravelDiscriminatorMatch($rawAccess, $discriminator['propertyName'], $mapping);
    }

    /**
     * The discriminator of a union of classes the constraints kept as `oneOf` / `anyOf`, because its map
     * leaves a member out (`anyOf: [$ref Cat, $ref Dog]` mapping only `c: Cat`) — or null.
     *
     * The wire judge refuses a tag the map does not name, so a validated value is the member its tag
     * names. A union component one of whose members another union maps too is spelled inline like this
     * (`inlineSharedMemberUnionRef()`), and the value reached the constructor typed `Cat|Dog` as the
     * array it arrived as: a TypeError on every valid payload.
     *
     * @param SchemaProperty $property
     * @return array{propertyName: string, mapping: array<array-key, string>}|null
     */
    private function laravelDiscriminatorBesideKeptUnion(array $property): ?array
    {
        $constraints = $property['constraints'] ?? [];
        $propertyName = $constraints['x-discriminator-property'] ?? null;
        $mapping = $constraints['x-discriminator-map'] ?? null;
        if (
            !is_string($propertyName)
            || !is_array($mapping)
            || $mapping === []
            || (!array_key_exists('oneOf', $constraints) && !array_key_exists('anyOf', $constraints))
        ) {
            return null;
        }
        // Classes only: beside a scalar or a free-form member the tag cannot be read off every value.
        $classes = $this->unions->unionClassMembers($property['type']);
        if ($classes === [] || count($classes) !== count($this->unions->unionMembersBesideNull($property['type']))) {
            return null;
        }
        $classMap = [];
        foreach ($mapping as $tagValue => $class) {
            if (!is_string($class) || !in_array($class, $classes, true)) {
                return null;
            }
            $classMap[$tagValue] = $class;
        }

        return ['propertyName' => $propertyName, 'mapping' => $classMap];
    }

    /**
     * The variant a payload's discriminator names, built from that payload.
     *
     * @param array<array-key, string> $mapping discriminator value => class; a numeric value is an int key
     * @param bool $keepsUnknownTag whether a tag the mapping does not name leaves the payload as sent, not thrown on
     */
    private function laravelDiscriminatorMatch(string $rawAccess, string $propertyName, array $mapping, bool $keepsUnknownTag = false): string
    {
        $arms = [];
        foreach ($mapping as $discriminatorValue => $targetClass) {
            $built = sprintf('%s::fromValidated(%s)', PhpEmission::shortClassName($targetClass), $rawAccess);
            // Beside a map the validator may have accepted the object as the map's while the member its tag names
            // refuses it (`{"kind": "Kitten", "meow": "x"}`): built only where the member's schema accepts it, else
            // held as sent. Built anyway, the constructor threw a TypeError on a valid body.
            if ($keepsUnknownTag) {
                $built = sprintf(
                    '(%s ? %s : %s)',
                    $this->laravelRules->laravelUnionMemberMatchCondition($targetClass, $rawAccess),
                    $built,
                    $rawAccess,
                );
            }
            $arms[] = sprintf('%s => %s', $this->emission->phpStringLiteral((string)$discriminatorValue), $built);
        }

        if ($keepsUnknownTag) {
            return sprintf(
                'match (%s[%s] ?? null) { %s, default => %s }',
                $rawAccess,
                $this->emission->phpStringLiteral($propertyName),
                implode(', ', $arms),
                $rawAccess,
            );
        }

        return sprintf(
            'match (%s[%s] ?? null) { %s, default => throw new \InvalidArgumentException(sprintf(\'Unknown %s "%%s".\', (string)(%s[%s] ?? \'\'))) }',
            $rawAccess,
            $this->emission->phpStringLiteral($propertyName),
            implode(', ', $arms),
            // Inside the single-quoted sprintf format: quote-escaped, and `%` doubled so a name like
            // `rate%` stays text instead of becoming a conversion sprintf has no argument for.
            str_replace('%', '%%', PhpEmission::escapeSingleQuoted($propertyName)),
            $rawAccess,
            $this->emission->phpStringLiteral($propertyName),
        );
    }

    /**
     * Whether a declared type can hold an int, and therefore may receive a JSON `42.0` that the spec
     * counts as an integer. A `float` type needs no coercion — it accepts the value as it is.
     */
    private function laravelPropertyAcceptsInt(string $declaredType): bool
    {
        $members = explode('|', str_replace('?', '', $declaredType));

        return in_array('int', $members, true) && !in_array('float', $members, true);
    }

    /**
     * The one scalar a declared type holds besides null — `int`, `float` or `bool` — or null for
     * anything else, a union included.
     */
    private function laravelScalarCoercion(string $declaredType): ?string
    {
        $members = array_values(array_diff(explode('|', str_replace('?', '', $declaredType)), ['null']));

        return count($members) === 1 && in_array($members[0], ['int', 'float', 'bool'], true) ? $members[0] : null;
    }

    /**
     * The same answer for the ITEMS of a one-level list or map of one scalar type — `array<int>`,
     * `array<string, ?bool>` — or null for anything else.
     */
    private function laravelItemScalarCoercion(string $phpType): ?string
    {
        if (preg_match('/^\??array<(?:(?:int|string),\s*)?(\??[a-z]+)>$/', $phpType, $match) !== 1) {
            return null;
        }

        return $this->laravelScalarCoercion($match[1]);
    }

    /**
     * The scalar coercion helpers the class's hydrator calls.
     *
     * @param array<int, array<string, mixed>> $params
     * @return array<int, string>
     */
    private function laravelScalarCoercionHelpers(array $params): array
    {
        $kinds = [];
        foreach ($params as $param) {
            foreach ([$param['scalarCoercion'] ?? null, $param['itemScalarCoercion'] ?? null] as $kind) {
                if (is_string($kind) && !in_array($kind, $kinds, true)) {
                    $kinds[] = $kind;
                }
            }
        }

        return $kinds;
    }

    /**
     * Whether any property of the class can receive a JSON integer, and therefore needs the coercion
     * helper emitted.
     *
     * @param array<int, array<string, mixed>> $params
     */
    private function laravelNeedsIntCoercionHelper(array $params): bool
    {
        foreach ($params as $param) {
            if (($param['needsIntCoercion'] ?? null) === true) {
                return true;
            }
        }

        return false;
    }

    /**
     * How one item of a temporal container is built: a calendar day as the day sent in any process zone
     * (`openApiDate()`), a date-time by PHP's parser.
     *
     * @param SchemaProperty $property
     */
    private function laravelTemporalItem(array $property): string
    {
        return ($property['itemsTemporalFormat'] ?? null) === 'Y-m-d' ? 'self::openApiDate($item)' : 'new DateTimeImmutable($item)';
    }

    /**
     * The wire-format trait of this mode, one copy per namespace — see `renderGeneratedTraitFile()`.
     */
    private function renderLaravelWireFormatTrait(string $namespace): string
    {
        return $this->interpreter->renderGeneratedTraitFile(
            namespace: $namespace,
            traitName: $this->interpreter->wireFormatTraitName(),
            purpose: ' * How the Laravel-mode DTOs read a validated value and write themselves to JSON: the scalar'
                . "\n * coercions `fromValidated()` applies, the JSON-object writers `toArray()` uses, and"
                . "\n * `jsonSerialize()`; and the blank-string rule every rule list is wrapped in, with the raw-body"
                . "\n * checks `withValidator()` runs.",
            body: rtrim($this->emission->renderTwig('trait.laravel.shared-helpers.php.twig', ['buildsFromArrays' => true])) . "\n\n" . rtrim($this->emission->renderTwig('trait.laravel.wire-format.php.twig', [])),
        );
    }
}
