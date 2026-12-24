<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Command\Mode;

use OpenapiPhpDtoGenerator\Command\Emit\DtoParts;
use OpenapiPhpDtoGenerator\Command\Emit\LaravelPropertyRules;
use OpenapiPhpDtoGenerator\Command\Emit\LaravelValidationRules;
use OpenapiPhpDtoGenerator\Command\Emit\PhpEmission;
use OpenapiPhpDtoGenerator\Command\Emit\SchemaInterpreterRenderer;
use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Command\Generation\RenderedClass;
use OpenapiPhpDtoGenerator\Command\Generation\SchemaRegistryView;
use OpenapiPhpDtoGenerator\Command\Schema\InheritanceModel;
use OpenapiPhpDtoGenerator\Command\Schema\PropertyDetails;
use OpenapiPhpDtoGenerator\Command\Schema\SchemaPlacement;
use OpenapiPhpDtoGenerator\Command\Schema\SchemaShapes;
use OpenapiPhpDtoGenerator\Command\Schema\TypeResolver;
use OpenapiPhpDtoGenerator\Command\Schema\UnionModel;
use OpenapiPhpDtoGenerator\Command\Schema\WireSchema;
use RuntimeException;

/**
 * laravel-data-mode emitter: ONE `spatie/laravel-data` class per schema, instead of the FormRequest +
 * DTO pair the first-party Laravel mode emits.
 *
 *     $dto = UserPostRequestData::from($request);   // validates AND hydrates
 *
 * This is the only mode whose output needs a third-party package installed, which is why it is opt-in.
 * What it buys is presence tracking as a language-level fact rather than emitted bookkeeping: an
 * optional property is `string|Optional`, an unprovided one IS an `Optional` instance, and laravel-data
 * omits it from `toArray()` on its own. No flag array, no `fromValidated()` factory, no hydration code
 * of ours — its `from()` pipeline does the casting and the nesting.
 *
 * Two facts about the package shape everything below, both measured in `LaravelDataSemanticsTest`:
 *
 * - `rules()` OVERRIDES laravel-data's own rule inferrers for every property it mentions, so the class
 *   carries NO `#[MergeValidationRules]`. With that attribute the inferred rules are merged in — the
 *   same duplicate messages and the same spurious `nullable` that were real bugs in Laravel mode.
 * - `withValidator()` runs on the ROOT object only and receives the validator alone. Laravel mode gets
 *   the raw body as a second argument; here it has to be fetched from the request, which is also the
 *   only place the wire shape (`type: object` versus `type: array`) still exists.
 *
 * The rule translator and the interpreter are NOT reimplemented: `laravelRulesForProperty()`,
 * `laravelNestedRules()`, `laravelItemRulesForProperty()` and `renderLaravelInterpreterBlock()` come
 * from `LaravelValidationRules` and produce exactly the same rule array and the same messages, which is what
 * lets the parity suites hold both modes to one expectation.
 *
 * Made per run with the run's config, state and services (`DtoGenerator::beginRun()`).
 *
 * @phpstan-import-type SchemaProperty from GenerateDtoCommand
 * @phpstan-type LaravelDataParam array{declaredType: string, propertyType: string, parameterType: string, assignment: ?string,
 *     docType: ?string, name: string, required: bool, openApiName: string, readOnly: bool, docDescription: ?string,
 *     attributes: array<int, string>, attributeImports: array<int, string>, tracksPresence: bool, nullableWithDefault: bool,
 *     defaultExpression: ?string, absentAsOptional: bool, schemaDefaulted: bool, promoted: bool}
 *
 * @internal
 */
final class LaravelDataEmitter implements ModeEmitter
{
    /**
     * The classes a discriminated union can be reached from, see `laravelDataMorphReach()`; null until
     * asked. This emitter's alone, and new with every run.
     *
     * @var array<string, true>|null
     */
    private ?array $laravelDataMorphReachCache = null;

    /** The wire-format trait's helpers a class may call; one called means the class `use`s the trait. */
    private const array LARAVEL_DATA_WIRE_FORMAT_TRAIT_HELPERS = ['openApiEmptyObjects', 'openApiRawRequestBody', 'openApiDataNodesAt', 'openApiTransformStrayItems'];

    /**
     * `mixed` cannot take part in a union type, so a free-form property has no room for `|Optional` and
     * its presence is not observable. The alternative — narrowing the property to something `Optional`
     * fits into — would refuse payloads the schema allows, which is worse.
     */
    private const string LARAVEL_DATA_UNTYPED = 'mixed';

    public function __construct(
        private readonly SchemaRegistryView $view,
        private readonly SchemaPlacement $placement,
        private readonly PhpEmission $emission,
        private readonly SchemaShapes $shapes,
        private readonly InheritanceModel $inheritance,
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

    /** The interpreter spells the branch out, as laravel mode does (`LaravelValidationRules`). */
    public function unionRefBranchChecks(string $ref, string $qualifiedBranchClass, ?array $definition): array
    {
        return $this->laravelRules->laravelSpelledOutRefBranch($ref);
    }

    /** A fold recorded while the classes were analysed is not one of theirs. */
    public function beginRendering(): void
    {
        $this->laravelRules->forgetLaravelRecursiveFolds();
    }

    public function renderDto(string $namespace, string $className, array $schemaMetadata): RenderedClass
    {
        // Flattened as in laravel mode, and for one more reason: laravel-data reads the CONSTRUCTOR to
        // learn a class's properties, so an inherited property that never reaches this constructor would
        // not be hydrated at all.
        $this->propertyRules->assertLaravelPathTreeFits($className);
        $rendered = $this->interpreter->recordingTraitUses(fn(): string => $this->renderLaravelDataDtoClass(
            namespace: $namespace,
            className: $className,
            properties: $this->unions->laravelWithClasslessObjectUnionsHeld($this->parts->flattenedProperties($className, $schemaMetadata['properties'])),
            unionTypes: $schemaMetadata['unionTypes'],
            discriminator: $schemaMetadata['discriminator'] ?? null,
            isAbstract: $schemaMetadata['abstract'] ?? false,
        ));

        return new RenderedClass(code: $rendered['code'], traits: $rendered['traits'], warnings: []);
    }

    public function companions(string $namespace, string $className): array
    {
        return [];
    }

    public function renderTrait(string $traitName, string $namespace): string
    {
        return $traitName === $this->interpreter->wireFormatTraitName()
            ? $this->renderLaravelDataWireFormatTrait($namespace)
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
    private function renderLaravelDataDtoClass(
        string $namespace,
        string $className,
        array $properties,
        array $unionTypes,
        ?array $discriminator,
        bool $isAbstract = false,
    ): string {
        // A DISCRIMINATED union is the one place this mode does NOT follow the others. They emit an
        // interface, and laravel-data cannot hydrate one — it has a first-class mechanism instead: an
        // abstract `Data` base implementing `PropertyMorphableData`, whose `morph()` picks the member
        // class from the discriminator value. So the base is an abstract class here and the members
        // `extends` it.
        if (($isAbstract && is_array($discriminator)) || $this->propertyRules->laravelIsAllOfDiscriminatorBase($className)) {
            return $this->renderLaravelDataMorphBase($namespace, $className);
        }

        // A union WITHOUT a discriminator has nothing to switch on, so it stays the interface the other
        // modes emit. Nothing hydrates such a property automatically in any mode.
        if ($unionTypes !== []) {
            return $this->renderLaravelDataUnionInterface($namespace, $className, $unionTypes, $discriminator);
        }

        // A member of a discriminated union extends its abstract base, which already declares the
        // discriminator property. Redeclaring a readonly property in a child is a fatal, so the member
        // takes it as a plain constructor parameter and forwards it.
        // Unless the base is an `allOf` one that declares its properties for the members to redeclare —
        // see `laravelDataMorphBaseProperties()`.
        $morphBase = $this->laravelDataMorphBaseFor($className);
        $morphDiscriminator = $morphBase === null || $this->laravelDataMorphBaseProperties($morphBase, $namespace) !== null
            ? null
            : ($this->view->discriminatorSchemas()[$morphBase]['propertyName'] ?? null);

        $useStatements = [];
        $dataBase = $morphBase === null
            ? $this->emission->libraryClassRef('Spatie\LaravelData\Data', $namespace, $useStatements)
            : null;
        $collected = $this->laravelDataCollectProperties(
            className: $className,
            properties: $properties,
            namespace: $namespace,
            morphBase: $morphBase,
            morphDiscriminator: $morphDiscriminator,
            useStatements: $useStatements,
        );
        $params = $collected['params'];
        $transform = $this->laravelDataTransformParts(
            className: $className,
            properties: $properties,
            params: $params,
            morphBase: $morphBase,
            morphDiscriminator: $morphDiscriminator,
            namespace: $namespace,
            useStatements: $useStatements,
        );
        $pipeline = $this->laravelDataPipelineParts(
            className: $className,
            properties: $properties,
            params: $params,
            morphBase: $morphBase,
            jsonObjectsLiteral: $transform['jsonObjectsLiteral'],
            namespace: $namespace,
            useStatements: $useStatements,
        );
        $nestedVars = $collected['nestedVars'];
        $validation = $this->laravelDataValidationParts(
            className: $className,
            properties: $properties,
            checksPaths: $nestedVars['checksObjectPaths'] || $nestedVars['checksScalarPaths'],
            // The check `validate()` runs first is run by `withValidator()` too: see `laravelDataMorphGuard()`.
            guardsMorphs: array_key_exists($className, $this->laravelDataMorphReach()),
            namespace: $namespace,
            useStatements: $useStatements,
        );
        $implementedInterfaces = $this->laravelDataImplementedInterfaces($className, $morphBase, $namespace, $useStatements);

        $extends = null;
        if ($morphBase !== null) {
            $this->emission->appendImportForClass($useStatements, $morphBase, $namespace, $className);
            $extends = $this->emission->formatClassNameForNamespace($morphBase, $namespace);
        }
        $morphGuard = $this->laravelDataMorphGuard($className, $namespace, $useStatements);

        $useStatements = array_values(array_unique($useStatements));
        sort($useStatements);

        return $this->interpreter->withGeneratedTraitUses(
            php: $this->emission->renderPhpTemplate(templateName: 'dto.laravel-data.php.twig', context: [
                'namespace' => $namespace,
                'imports' => $useStatements,
                'className' => $className,
                'extends' => $extends ?? $dataBase,
                'parentArguments' => $collected['parentArguments'],
                'declaresProperties' => $this->laravelDataDeclaresProperties($className, $params),
                'declaredParams' => $this->parts->inSchemaOrder($className, $params),
                ...$transform,
                'tracksJsonObjects' => $transform['jsonObjectsLiteral'] !== null,
                ...$pipeline,
                'rulesKeyType' => $this->laravelRules->laravelRulesKeyType(array_column($collected['rules'], 'path')),
                'morphBase' => null,
                'implementedInterfaces' => $implementedInterfaces,
                'inputAliasesLiteral' => $collected['inputAliases'] === []
                    ? null
                    : $this->interpreter->renderPhpArrayLiteral($collected['inputAliases'], 3),
                'interpreterTraitUse' => SchemaInterpreterRenderer::GENERATED_TRAIT_USES_PLACEHOLDER,
                ...$this->laravelDataSourceContext($className),
                ...$this->laravelDataWireContext($properties),
                'params' => $params,
                'rules' => $collected['rules'],
                'objectShapePaths' => $collected['objectShapePaths'],
                'scalarTypePaths' => $collected['scalarTypePaths'],
                'morphGuard' => $morphGuard,
                ...$nestedVars,
                ...$validation,
                'unionMembers' => null,
                'interfaceExtends' => [],
                'discriminatorProperty' => null,
            ]),
            usesValidation: $validation['usesInterpreter'],
            // `toJson()` and `toResponse()`, which write an empty object as `{}`.
            usesWireFormat: $transform['emptyObjectWrite']['rootMayBeEmpty'],
            validationHelpers: [],
            wireHelpers: [...LaravelValidationRules::LARAVEL_SHARED_TRAIT_HELPERS, ...self::LARAVEL_DATA_WIRE_FORMAT_TRAIT_HELPERS],
        );
    }

    /**
     * The constructor parameters and the rules beside them, one property at a time, with what the
     * nested checks of `withValidator()` need; the imports go to `$useStatements`.
     *
     * @param array<int, SchemaProperty> $properties
     * @param string|null $morphDiscriminator the tag the morph base declares for this member, if it does
     * @param array<int, string> $useStatements
     * @return array{
     *   params: list<LaravelDataParam>,
     *   rules: list<array{path: array-key, rules: string}>,
     *   objectShapePaths: list<string>,
     *   scalarTypePaths: array<string, string>,
     *   parentArguments: list<string>,
     *   inputAliases: array<string, string>,
     *   nestedVars: array{
     *     nestedChildren: list<array{ref: string, suffix: string}>,
     *     nestedValidation: array<string, mixed>|null,
     *     checksObjectPaths: bool,
     *     checksScalarPaths: bool,
     *     objectPathsExpression: string,
     *     scalarPathsExpression: string,
     *     nestedPathsEscapeDots: bool,
     *     rawPathsSelectMembers: bool,
     *     selfReachable: bool,
     *     reachesRecursion: bool,
     *   },
     * }
     */
    private function laravelDataCollectProperties(
        string $className,
        array $properties,
        string $namespace,
        ?string $morphBase,
        ?string $morphDiscriminator,
        array &$useStatements,
    ): array {
        $params = [];
        $rules = [];
        $objectShapePaths = [];
        $scalarTypePaths = [];
        $nestedChildren = [];
        $parentArguments = [];
        $inputAliases = [];
        // A parameter class is read from a query string or a route, where nothing is a JSON boolean.
        $checksScalarPaths = !array_key_exists($className, $this->view->parameterPayloadClasses());

        foreach ($properties as $property) {
            $param = $this->resolveLaravelDataParam($property, $namespace);
            if ($property['openApiName'] !== $property['name']) {
                $inputAliases[$property['openApiName']] = $property['name'];
            }
            if ($morphBase !== null && $morphDiscriminator !== null && $property['openApiName'] === $morphDiscriminator) {
                $param = $this->laravelDataMorphMemberTagParam($param, $morphBase, $namespace, $useStatements);
                $parentArguments[] = $param['name'];
            }
            $params[] = $param;

            $rules[] = [
                'path' => $property['openApiName'],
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
            $scalarCandidates = $checksScalarPaths ? $this->propertyRules->laravelScalarTypePaths($property, '', [$className], recurse: $child === null) : [];
            foreach ($scalarCandidates as $scalarPath => $scalarType) {
                $scalarTypePaths[$scalarPath] = $scalarType;
            }

            foreach ($this->laravelRules->laravelImportsForProperty($property, $namespace, $className) as $import) {
                // Laravel mode imports it for the `match` in its own hydrator, which throws on an
                // unmapped discriminator value. This mode emits no hydrator — laravel-data resolves the
                // morph — so the same import would sit in the file unused.
                if ($import === 'InvalidArgumentException') {
                    continue;
                }

                $useStatements[] = $import;
            }
            foreach ($param['attributeImports'] as $attributeImport) {
                $useStatements[] = $attributeImport;
            }
        }

        $objectShapePaths = array_values(array_unique($objectShapePaths));
        // The integer, number and boolean paths are checked against the raw JSON body, as Laravel mode
        // checks them: Laravel's `boolean` takes `"1"`, `1` and `"0"`, and `numeric` a numeric string, which
        // a JSON body does not send for those types. Without a JSON body — a form post, a query string,
        // `validateAndCreate($array)` — only a JSON boolean on a number path is refused, from the
        // validator's data, so the string wires keep Laravel's reading.
        $nestedVars = $this->propertyRules->laravelNestedTemplateVars(
            className: $className,
            nestedChildren: $nestedChildren,
            objectPaths: $objectShapePaths,
            scalarPaths: $scalarTypePaths,
            checksScalarPaths: $checksScalarPaths,
        );

        return [
            'params' => $params,
            'rules' => $rules,
            'objectShapePaths' => $objectShapePaths,
            'scalarTypePaths' => $scalarTypePaths,
            'parentArguments' => $parentArguments,
            'inputAliases' => $inputAliases,
            'nestedVars' => $nestedVars,
        ];
    }

    /**
     * The discriminator of a morph member as a plain constructor parameter forwarded to the base, which
     * declares the property.
     *
     * @param LaravelDataParam $param
     * @param array<int, string> $useStatements
     * @return LaravelDataParam
     */
    private function laravelDataMorphMemberTagParam(array $param, string $morphBase, string $namespace, array &$useStatements): array
    {
        $param['promoted'] = false;
        // laravel-data fills the property the BASE declares, so it hands this parameter the
        // base's type: a member typing its one-value `enum` tag as its own enum got the raw
        // string from the payload and died in the constructor, a 500 on every valid payload.
        // Its rule still holds the value to the member's tag.
        $param['declaredType'] = $this->laravelDataMorphDiscriminatorType(
            baseClass: $morphBase,
            namespace: $namespace,
            useStatements: $useStatements,
        );
        $param['parameterType'] = $param['declaredType'];
        // The default follows the type: an untyped tag (`kind: {}`) the member does not require
        // defaulted to `null`, which its own `mixed` takes and the base's `string|Optional`
        // does not — a deprecation on every load and a TypeError on `new Circle(radius: 3)`.
        // The base declares the property, so an untyped tag is not this class's to make `Optional`.
        if ($param['absentAsOptional']) {
            $param['absentAsOptional'] = false;
            $param['defaultExpression'] = 'null';
        }
        if ($param['defaultExpression'] === 'null' && $param['declaredType'] !== self::LARAVEL_DATA_UNTYPED) {
            // Already imported by the type above wherever it names `Optional`.
            $optionalRef = $this->emission->libraryClassRef('Spatie\LaravelData\Optional', $namespace, $useStatements);
            if (in_array($optionalRef, explode('|', $param['declaredType']), true)) {
                $param['defaultExpression'] = sprintf('new %s()', $optionalRef);
            }
        }

        return $param;
    }

    /**
     * What the class's own `transform()` puts back after laravel-data has written the array.
     *
     * @param array<int, SchemaProperty> $properties
     * @param list<LaravelDataParam> $params
     * @param array<int, string> $useStatements
     * @return array{
     *   wireNameRestore: array{namesLiteral: ?string, contextRef: string, contextFactoryRef: string, optionalRef: ?string, reflectionRef: ?string, propertyRef: ?string}|null,
     *   emptyObjectWrite: array{writesNested: bool, nestedLiteral: string|null, itemsLiteral: string|null, shapesLiteral: string|null, rootMayBeEmpty: bool, stdClassRef: string, dataRef: string},
     *   temporalWrite: array{datesLiteral: string|null, momentsLiteral: string|null, dateRef: string}|null,
     *   schemaKeyOrderLiteral: ?string,
     *   jsonObjectsLiteral: ?string,
     *   strayItemsLiteral: ?string,
     *   outputKeysLiteral: ?string,
     * }
     */
    private function laravelDataTransformParts(
        string $className,
        array $properties,
        array $params,
        ?string $morphBase,
        ?string $morphDiscriminator,
        string $namespace,
        array &$useStatements,
    ): array {
        $wireNameRestore = $this->laravelDataIntegerWireNameRestore($properties, $namespace, $useStatements);

        // An EMPTY object goes out as `[]`: laravel-data transforms a `Data` into a PHP array, and an
        // empty one cannot say it was an object — `{"owl":{}}` came back `{"owl":[]}`, and a root with
        // nothing set as `[]`. The class puts a `\stdClass` back in its own `transform()` where a nested
        // `Data` came out empty, and in `toJson()` / `toResponse()` where it is empty itself; Laravel
        // mode writes `(object)[]` in the same places.
        $emptyObjectWrite = $this->laravelDataEmptyObjectWrite(
            className: $className,
            properties: $properties,
            namespace: $namespace,
            useStatements: $useStatements,
        );
        // A date-time with microseconds went out without them, and a date beside an enum as a date-time:
        // a transformer takes ONE format, and a union has none. The class writes both in `transform()`.
        $temporalWrite = $this->laravelDataTemporalWrite(
            properties: $properties,
            namespace: $namespace,
            useStatements: $useStatements,
        );
        $jsonObjectsLiteral = $this->laravelDataJsonObjectsLiteral($properties, $params, $morphBase);
        $schemaKeyOrderLiteral = $this->laravelDataSchemaKeyOrderLiteral($properties, $morphDiscriminator);
        $strayItemsLiteral = $this->laravelDataStrayItemsLiteral($properties);
        $transforms = $emptyObjectWrite['writesNested'] || $temporalWrite !== null || $jsonObjectsLiteral !== null || $schemaKeyOrderLiteral !== null || $strayItemsLiteral !== null;
        // Asked not to map the property names (`withPropertyNameMapping(false)`), laravel-data writes each
        // value under its PHP name, and every step above looked for it under the wire name: an empty object
        // went out as `[]`, a date-time lost its microseconds. The steps find the value where it was written.
        $outputKeys = [];
        if ($transforms) {
            foreach ($properties as $property) {
                if ($property['openApiName'] !== $property['name'] && ($property['writeOnly'] ?? null) !== true) {
                    $outputKeys[$property['openApiName']] = $property['name'];
                }
            }
        }
        if ($wireNameRestore === null && $transforms) {
            $wireNameRestore = [
                'namesLiteral' => null,
                ...$this->laravelDataTransformContextRefs($namespace, $useStatements),
                'optionalRef' => null,
                'reflectionRef' => null,
                'propertyRef' => null,
            ];
        }

        return [
            'wireNameRestore' => $wireNameRestore,
            'emptyObjectWrite' => $emptyObjectWrite,
            'temporalWrite' => $temporalWrite,
            'schemaKeyOrderLiteral' => $schemaKeyOrderLiteral,
            'jsonObjectsLiteral' => $jsonObjectsLiteral,
            'strayItemsLiteral' => $strayItemsLiteral,
            'outputKeysLiteral' => $outputKeys === [] ? null : $this->interpreter->renderPhpArrayLiteral($outputKeys, 2),
        ];
    }

    /**
     * The lists and maps of a `Data` class (`#[DataCollectionOf]`), as the `name => wire name` literal
     * `transform()` hands `openApiTransformStrayItems()`; null where the class has none.
     *
     * laravel-data transforms every item of such a property as a `Data`, through a closure typed
     * `BaseData $data`: a DTO built by hand with an int, a string or an array there — PHP's `array`
     * lets it — threw a TypeError from `toArray()`, `toJson()` and `json_encode()`. Laravel mode writes
     * such an item as it is, and so does this class, for the application's validation to name.
     *
     * laravel-data reads the collection from the docblock as well: `@param array<Gear> $f` with no
     * attribute (its item class a union of no discriminator, say) is transformed item by item all the
     * same, so such a property is listed too.
     *
     * @param array<int, SchemaProperty> $properties
     */
    private function laravelDataStrayItemsLiteral(array $properties): ?string
    {
        $collections = [];
        foreach ($properties as $property) {
            $itemClass = $this->laravelDataItemClasses($property)[0] ?? $this->unions->laravelDtoItemClass($property);
            if (($property['writeOnly'] ?? null) !== true && $itemClass !== null && !$this->unions->laravelIsEnumClass($itemClass)) {
                $collections[$property['name']] = $property['openApiName'];
            }
        }

        return $collections === [] ? null : $this->interpreter->renderPhpArrayLiteral($collections, 2);
    }

    /**
     * The two classes every `transform()` override names.
     *
     * @param array<int, string> $useStatements
     * @return array{contextRef: string, contextFactoryRef: string}
     */
    private function laravelDataTransformContextRefs(string $namespace, array &$useStatements): array
    {
        return [
            'contextRef' => $this->emission->libraryClassRef(
                fqcn: 'Spatie\LaravelData\Support\Transformation\TransformationContext',
                namespace: $namespace,
                useStatements: $useStatements,
            ),
            'contextFactoryRef' => $this->emission->libraryClassRef(
                fqcn: 'Spatie\LaravelData\Support\Transformation\TransformationContextFactory',
                namespace: $namespace,
                useStatements: $useStatements,
            ),
        ];
    }

    /**
     * The integer-like wire names `transform()` puts back, with the classes it needs to do so.
     *
     * @param array<int, SchemaProperty> $properties
     * @param array<int, string> $useStatements
     * @return array{namesLiteral: string, contextRef: string, contextFactoryRef: string, optionalRef: string, reflectionRef: string, propertyRef: string}|null
     */
    private function laravelDataIntegerWireNameRestore(array $properties, string $namespace, array &$useStatements): ?array
    {
        // A wire name PHP reads as an integer key — `2` — loses itself on the way out: laravel-data
        // `array_merge()`s the transformed array with the additional data, which renumbers integer keys,
        // and `{"2":"view","4":"edit"}` came out `["view","edit"]`. The class puts the names back in its
        // own `transform()`. A `writeOnly` property is `#[Hidden]` and never written, so it takes no slot.
        $integerWireNames = [];
        foreach ($properties as $property) {
            $wireName = $property['openApiName'];
            if ((string)(int)$wireName === $wireName && ($property['writeOnly'] ?? null) !== true) {
                $integerWireNames[$property['name']] = $wireName;
            }
        }
        if ($integerWireNames === []) {
            return null;
        }

        return [
            'namesLiteral' => $this->interpreter->renderPhpArrayLiteral($integerWireNames, 2),
            ...$this->laravelDataTransformContextRefs($namespace, $useStatements),
            'optionalRef' => $this->emission->libraryClassRef('Spatie\LaravelData\Optional', $namespace, $useStatements),
            'reflectionRef' => $this->emission->libraryClassRef('ReflectionObject', $namespace, $useStatements),
            'propertyRef' => $this->emission->libraryClassRef('ReflectionProperty', $namespace, $useStatements),
        ];
    }

    /**
     * The properties holding a JSON object as a PHP list, as the `name => wire name` literal.
     *
     * @param array<int, SchemaProperty> $properties
     * @param list<LaravelDataParam> $params
     */
    private function laravelDataJsonObjectsLiteral(array $properties, array $params, ?string $morphBase): ?string
    {
        // A list-or-map union holds `{}` and `{"0": 1}` as the PHP lists `[]` and `[1]`, and wrote them back
        // as JSON arrays. Built from the request, the pipe notes the properties the body sent an object
        // for, and `transform()` writes those as one. Not on a morph member: its constructor is the base's.
        $jsonObjectProperties = [];
        if ($morphBase === null && !in_array('openApiJsonObjects', array_column($params, 'name'), true)) {
            foreach ($properties as $property) {
                if ($this->parts->holdsJsonObjectAsList($property) && ($property['writeOnly'] ?? null) !== true) {
                    $jsonObjectProperties[] = $this->emission->phpStringLiteral($property['name']) . ' => ' . $this->emission->phpStringLiteral($property['openApiName']);
                }
            }
        }

        return $jsonObjectProperties === [] ? null : '[' . implode(', ', $jsonObjectProperties) . ']';
    }

    /**
     * The wire names in schema order, where a morph member would otherwise write its tag last.
     *
     * @param array<int, SchemaProperty> $properties
     */
    private function laravelDataSchemaKeyOrderLiteral(array $properties, ?string $morphDiscriminator): ?string
    {
        // laravel-data transforms the properties in reflection order — the class's own first, then the
        // ones its base declares — so a member of a discriminated union wrote the tag its base holds
        // LAST, where the schema and every other mode write it in place. The class puts the keys back
        // in schema order in its own `transform()`.
        $schemaKeyOrderLiteral = null;
        if ($morphDiscriminator !== null) {
            $wireOrder = [];
            foreach ($properties as $property) {
                if (($property['writeOnly'] ?? null) !== true) {
                    $wireOrder[] = $property['openApiName'];
                }
            }
            if ($wireOrder !== [] && $wireOrder[array_key_last($wireOrder)] !== $morphDiscriminator) {
                $schemaKeyOrderLiteral = $this->interpreter->renderPhpArrayLiteral($wireOrder, 2);
            }
        }

        return $schemaKeyOrderLiteral;
    }

    /**
     * What the class's own `pipeline()` does before laravel-data casts and fills the properties.
     *
     * @param array<int, SchemaProperty> $properties
     * @param list<LaravelDataParam> $params
     * @param array<int, string> $useStatements
     * @return array{temporalUnionCast: array<string, string|null>|null, untypedAbsence: array<string, mixed>|null, tracksDefaultedPresence: bool}
     */
    private function laravelDataPipelineParts(
        string $className,
        array $properties,
        array $params,
        ?string $morphBase,
        ?string $jsonObjectsLiteral,
        string $namespace,
        array &$useStatements,
    ): array {
        $temporalUnionCast = $this->laravelDataTemporalUnionCast($properties, $namespace, $useStatements);
        // A property with a schema `default` holds that default when its key was not sent, so the value
        // alone cannot say whether it was: the pipe notes the names the payload left out, and
        // `is<Name>Provided()` reads them — as Laravel and yii3 mode answer. A class built in code has
        // every such property provided, as there. Not on a morph member: its constructor is the base's.
        $defaultedNames = $morphBase === null && !in_array('openApiAbsentDefaults', array_column($params, 'name'), true)
            ? array_column(array_filter($params, static fn(array $param): bool => $param['schemaDefaulted']), 'name')
            : [];

        return [
            'temporalUnionCast' => $temporalUnionCast,
            'untypedAbsence' => $this->laravelDataUntypedAbsence(
                className: $className,
                properties: $properties,
                params: $params,
                defaultedNames: $defaultedNames,
                jsonObjectsLiteral: $jsonObjectsLiteral,
                namespace: $namespace,
                useStatements: $useStatements,
            ),
            'tracksDefaultedPresence' => $defaultedNames !== [],
        ];
    }

    /**
     * The unions laravel-data's cast pipe must be kept away from, in part or altogether.
     *
     * @param array<int, SchemaProperty> $properties
     * @param array<int, string> $useStatements
     * @return array<string, string|null>|null
     */
    private function laravelDataTemporalUnionCast(array $properties, string $namespace, array &$useStatements): ?array
    {
        // A date beside a non-string scalar is cast only when a string arrives — see the template.
        // A date beside a string enum (`BoxA|DateTimeImmutable`) is cast only when a string arrives
        // that is no case of the enum: the constructor turns the case into the enum, and the date
        // cast threw `CannotCastDate` on `red` — and, without the formats, on every date too.
        $temporalUnionNames = [];
        $enumBesideDateEntries = [];
        foreach ($properties as $property) {
            $enumsBesideDate = $this->laravelRules->laravelStringEnumsBesideDate($property['type']);
            if ($this->parts->isTemporalScalarUnion($property['type']) || $enumsBesideDate !== []) {
                $temporalUnionNames[] = $property['name'];
            }
            if ($enumsBesideDate !== []) {
                $enumBesideDateEntries[] = sprintf(
                    '%s => [%s]',
                    $this->emission->phpStringLiteral($property['name']),
                    implode(', ', array_map(static fn(string $enum): string => $enum . '::class', $enumsBesideDate)),
                );
            }
        }
        // A union of classes (`Circle|Oval`) is built by the constructor, as the member the value
        // matches. laravel-data's cast pipe otherwise builds the FIRST class from every value, and a
        // member's own enum cast threw `CannotCastEnum` on the other member's tag — a 500.
        // Beside a date (`DateTimeImmutable|Olive|Teal`) the date list above already keeps every
        // non-string away from the cast, and the string a date arrives as still needs it: left out
        // of the cast altogether, the raw string reached the constructor, a `TypeError` 500.
        // ONE class beside a plain `array` (`array|Heron`) is built by the constructor too, and only
        // from the object the class accepts: the pipe built Heron from every object, so `{"yak": 1,
        // "egret": "x"}` the free-form member takes died on Heron's `int $egret`, and `{"yak": 1,
        // "llama": 3}` came back as Heron's `{"llama": "3"}`.
        $uncastUnionNames = [];
        foreach ($properties as $property) {
            if (in_array($property['name'], $temporalUnionNames, true)) {
                continue;
            }
            if (
                $this->unions->laravelUndiscriminatedUnionClasses($property) !== []
                || $this->laravelRules->laravelInlineDiscriminator($property) !== null
                || $this->unions->laravelDiscriminatedBranchBesideValues($property) !== null
                || ($this->parts->unionHasArrayMember($property['type']) && $this->laravelDataUnionClassToBuild($property['type']) !== null)
            ) {
                $uncastUnionNames[] = $property['name'];
            }
        }
        if ($temporalUnionNames === [] && $uncastUnionNames === []) {
            return null;
        }

        return [
            'namesLiteral' => $temporalUnionNames === []
                ? null
                : '[' . implode(', ', array_map($this->emission->phpStringLiteral(...), $temporalUnionNames)) . ']',
            'uncastLiteral' => $uncastUnionNames === []
                ? null
                : '[' . implode(', ', array_map($this->emission->phpStringLiteral(...), $uncastUnionNames)) . ']',
            'enumsLiteral' => $enumBesideDateEntries === [] ? null : '[' . implode(', ', $enumBesideDateEntries) . ']',
            'pipelineRef' => $this->emission->libraryClassRef('Spatie\LaravelData\DataPipeline', $namespace, $useStatements),
            'castPipeRef' => $this->emission->libraryClassRef(
                fqcn: 'Spatie\LaravelData\DataPipes\CastPropertiesDataPipe',
                namespace: $namespace,
                useStatements: $useStatements,
            ),
            'containerRef' => $this->emission->libraryClassRef('Illuminate\Container\Container', $namespace, $useStatements),
            'configRef' => $this->emission->libraryClassRef('Spatie\LaravelData\Support\DataConfig', $namespace, $useStatements),
            'propertyRef' => $this->emission->libraryClassRef('Spatie\LaravelData\Support\DataProperty', $namespace, $useStatements),
        ];
    }

    /**
     * What `pipeline()` needs to tell an absent key from a sent one, and to keep a free-form value as
     * the body sent it.
     *
     * @param array<int, SchemaProperty> $properties
     * @param list<LaravelDataParam> $params
     * @param list<string> $defaultedNames the properties whose presence is tracked beside a schema default
     * @param array<int, string> $useStatements
     * @return array<string, mixed>|null
     */
    private function laravelDataUntypedAbsence(
        string $className,
        array $properties,
        array $params,
        array $defaultedNames,
        ?string $jsonObjectsLiteral,
        string $namespace,
        array &$useStatements,
    ): ?array {
        // laravel-data fills a missing key of a `mixed` property with null before the constructor sees it
        // — `mixed` admits null, and its `Optional` default is not a default to it — so the absent
        // untyped optional is put back to `Optional` first, which `toArray()` then leaves out.
        $untypedAbsentNames = array_column(
            array: array_filter($params, static fn(array $param): bool => $param['absentAsOptional']),
            column_key: 'name',
        );
        $rawUntyped = $this->laravelDataRawUntypedEntries($className, $properties);
        $heldRaw = $this->laravelDataHeldRawEntries($className, $properties);
        if ($untypedAbsentNames === [] && $defaultedNames === [] && $rawUntyped === [] && $jsonObjectsLiteral === null && $heldRaw === []) {
            return null;
        }

        $readsBody = $rawUntyped !== [] || $jsonObjectsLiteral !== null || $heldRaw !== [];

        return [
            'rawLiteral' => $rawUntyped === [] ? null : '[' . implode(', ', $rawUntyped) . ']',
            'heldRawLiteral' => $heldRaw === [] ? null : '[' . implode(', ', $heldRaw) . ']',
            'jsonObjectsLiteral' => $jsonObjectsLiteral,
            'requestRef' => $readsBody ? $this->emission->libraryClassRef('Illuminate\Http\Request', $namespace, $useStatements) : 'Request',
            'stdClassRef' => $readsBody ? $this->emission->libraryClassRef('stdClass', $namespace, $useStatements) : 'stdClass',
            'namesLiteral' => $untypedAbsentNames === []
                ? null
                : '[' . implode(', ', array_map($this->emission->phpStringLiteral(...), $untypedAbsentNames)) . ']',
            'defaultedLiteral' => $defaultedNames === []
                ? null
                : '[' . implode(', ', array_map($this->emission->phpStringLiteral(...), $defaultedNames)) . ']',
            'defaultedProperties' => array_map(
                callback: static fn(string $name): array => ['name' => $name, 'method' => 'is' . ucfirst($name) . 'Provided'],
                array: $defaultedNames,
            ),
            'pipelineRef' => $this->emission->libraryClassRef('Spatie\LaravelData\DataPipeline', $namespace, $useStatements),
            'defaultsPipeRef' => $this->emission->libraryClassRef(
                fqcn: 'Spatie\LaravelData\DataPipes\DefaultValuesDataPipe',
                namespace: $namespace,
                useStatements: $useStatements,
            ),
            'classRef' => $this->emission->libraryClassRef('Spatie\LaravelData\Support\DataClass', $namespace, $useStatements),
            'contextRef' => $this->emission->libraryClassRef(
                fqcn: 'Spatie\LaravelData\Support\Creation\CreationContext',
                namespace: $namespace,
                useStatements: $useStatements,
            ),
            'optionalRef' => $this->emission->libraryClassRef('Spatie\LaravelData\Optional', $namespace, $useStatements),
        ];
    }

    /**
     * The free-form properties read from the raw body, as `name => [wire name, members only]` entries.
     *
     * @param array<int, SchemaProperty> $properties
     * @return array<string, string>
     */
    private function laravelDataRawUntypedEntries(string $className, array $properties): array
    {
        // A free-form value — a property with no type, the members of a `type: object` that names none,
        // the items of a `type: array` that names none — holds what the body decoded to, and decoded,
        // `{}` is the `[]` a list is: it went out as `[]`, at any depth. Read from the request body, each
        // object in it stays a `\stdClass`, as Laravel mode keeps it, and `toArray()` writes it as sent.
        // `true` where the members are free-form, not the value itself: the property stays an array.
        $rawUntyped = [];
        foreach ($properties as $property) {
            $segment = $this->propertyRules->laravelPathSegment($property['openApiName']);
            foreach ($this->propertyRules->laravelFreeFormPaths(property: $property, prefix: '', visitedClasses: [$className], depth: 0) as $freeFormPath) {
                if ($freeFormPath === $segment || $freeFormPath === $segment . '.*') {
                    $rawUntyped[$property['name']] = sprintf(
                        '%s => [%s, %s]',
                        $this->emission->phpStringLiteral($property['name']),
                        $this->emission->phpStringLiteral($property['openApiName']),
                        $freeFormPath === $segment ? 'false' : 'true',
                    );
                }
            }
        }

        return $rawUntyped;
    }

    /**
     * The properties that may hold, at any depth, a JSON object the wire schema leaves open — a free-form
     * value, an object-or-list, below a class or a union branch — as `name => wire name` entries
     * (`WireSchema::openObjectKeys()`, decided here, at generation: a class whose properties hold none walks
     * nothing). `pipeline()` puts each such object of the request body back as a `\stdClass`; decoded, `{}`
     * was the `[]` a list is, and went out as `[]`.
     *
     * @param array<int, SchemaProperty> $properties
     * @return list<string>
     */
    private function laravelDataHeldRawEntries(string $className, array $properties): array
    {
        if (!$this->wire->judgesTheBodyOf($className)) {
            return [];
        }
        $openKeys = $this->wire->openObjectKeys($className);
        $entries = [];
        foreach ($properties as $property) {
            if (($property['readOnly'] ?? null) !== true && in_array($property['openApiName'], $openKeys, true)) {
                $entries[] = $this->emission->phpStringLiteral($property['name']) . ' => ' . $this->emission->phpStringLiteral($property['openApiName']);
            }
        }

        return $entries;
    }

    /**
     * Whether the properties are declared above the constructor instead of promoted in it.
     *
     * @param list<LaravelDataParam> $params
     */
    private function laravelDataDeclaresProperties(string $className, array $params): bool
    {
        // laravel-data writes `toArray()` in the order the PROPERTIES are declared, and a promoted property
        // is declared where its parameter is — required ones first, as PHP needs. Where that differs from
        // the schema's order, the properties are declared above the constructor in the schema's order
        // instead: `{success, payload, message}` came out for a schema declaring `success, message,
        // payload`, where the other modes keep the schema's order.
        $schemaOrder = array_column($this->parts->inSchemaOrder($className, $params), 'name');
        $constructorOrder = [
            ...array_column(array_filter($params, static fn(array $param): bool => $param['required']), 'name'),
            ...array_column(array_filter($params, static fn(array $param): bool => !$param['required']), 'name'),
        ];
        // A property whose constructor picks its enum case is declared apart from the constructor whatever
        // the order; a nullable one with a schema default then stays promoted — see `nullableWithDefault`.
        return array_filter($params, static fn(array $param): bool => $param['assignment'] !== null) !== []
            || ($schemaOrder !== $constructorOrder
                && array_filter($params, static fn(array $param): bool => $param['nullableWithDefault']) === []);
    }

    /**
     * What `withValidator()` judges the payload with, as the template names it.
     *
     * @param array<int, SchemaProperty> $properties
     * @param bool $checksPaths whether the class checks object or scalar paths against the raw body
     * @param bool $guardsMorphs whether the class walks its payload before laravel-data validates it
     * @param array<int, string> $useStatements
     * @return array{
     *   validatorRef: ?string,
     *   stdClassRef: ?string,
     *   interpreterConstsBlock: string,
     *   hasObjectConstraints: bool,
     *   usesInterpreter: bool,
     *   judgesWire: bool,
     *   rootIsObject: bool,
     *   readsEmptyContainers: bool,
     *   readsRawJsonShapes: bool,
     * }
     */
    private function laravelDataValidationParts(
        string $className,
        array $properties,
        bool $checksPaths,
        bool $guardsMorphs,
        string $namespace,
        array &$useStatements,
    ): array {
        $interpreterConstraints = $this->laravelRules->laravelInterpreterConstraints($properties, $className);
        $recursiveSchemas = $this->laravelRules->laravelRecursiveSchemas();
        $readsEmptyContainers = $this->laravelRules->laravelReadsEmptyContainers(
            className: $className,
            interpreterConstraints: $interpreterConstraints,
            recursiveSchemas: $recursiveSchemas,
        );
        $interpreter = $this->laravelRules->renderLaravelInterpreterBlock(
            className: $className,
            constraints: $interpreterConstraints,
            recursiveSchemas: $recursiveSchemas,
            readsRawBody: $readsEmptyContainers,
        );
        // The schema the body is judged by, whole, before anything is built (5.0): one judge for the
        // payload, the interpreter trait's `openApiJudgeWire()`, as in Laravel mode.
        $wireSchema = $this->wire->judgesTheBodyOf($className) ? $this->wire->of($className) : null;
        if ($wireSchema !== null) {
            $interpreter['consts'] .= $this->laravelRules->renderLaravelWireSchemaMembers(
                wireSchema: $wireSchema,
                declaresShapesFlag: $interpreter['readsRawJsonShapes'],
                openObjectKeys: $this->parts->openObjectKeyFlags($properties, $this->wire->openObjectKeys($className)),
                asSentDefinitions: $this->wire->asSentDefinitions($className, $wireSchema),
            );
        }
        // A request body is an object, and only the raw body still says whether `[]` was sent for it.
        $rootIsObject = array_key_exists($className, $this->view->requestPayloadClasses())
            && !array_key_exists($className, $this->view->parameterPayloadClasses());
        $hasWithValidator = $interpreter['consts'] !== ''
            || $checksPaths
            || $rootIsObject
            || $readsEmptyContainers
            || $guardsMorphs;

        $validatorRef = $hasWithValidator
            ? $this->emission->libraryClassRef('Illuminate\Validation\Validator', $namespace, $useStatements)
            : null;
        // The raw request body is read by the wire-format trait (`openApiRawRequestBody()`), which names
        // the container and the request itself.
        $stdClassRef = null;
        // A judged class has no shape checks of its own: the wire schema owns them.
        if ($wireSchema === null && $checksPaths) {
            $stdClassRef = $this->emission->libraryClassRef('stdClass', $namespace, $useStatements);
        }

        return [
            'validatorRef' => $validatorRef,
            'stdClassRef' => $stdClassRef,
            'interpreterConstsBlock' => $interpreter['consts'],
            'hasObjectConstraints' => $interpreterConstraints['object'] !== [],
            'usesInterpreter' => $interpreter['consts'] !== '',
            'foldsReadableGuard' => $interpreter['foldsReadableGuard'],
            'judgesWire' => $wireSchema !== null,
            'rootIsObject' => $rootIsObject,
            'readsEmptyContainers' => $readsEmptyContainers,
            'readsRawJsonShapes' => $interpreter['readsRawJsonShapes'],
        ];
    }

    /**
     * The union interfaces the class implements, imported and spelled for the namespace.
     *
     * @param array<int, string> $useStatements
     * @return list<string>
     */
    private function laravelDataImplementedInterfaces(string $className, ?string $morphBase, string $namespace, array &$useStatements): array
    {
        $implementedInterfaces = [];
        foreach ($this->laravelRules->laravelImplementedUnionInterfaces($className) as $unionInterface) {
            // The discriminated base is `extends`, not `implements` — it is a class in this mode.
            if ($unionInterface === $morphBase) {
                continue;
            }
            $this->emission->appendImportForClass($useStatements, $unionInterface, $namespace, $className);
            $implementedInterfaces[] = $this->emission->formatClassNameForNamespace($unionInterface, $namespace);
        }

        return $implementedInterfaces;
    }

    /**
     * Where the class comes from in the document, for its docblock.
     *
     * @return array<string, mixed>
     */
    private function laravelDataSourceContext(string $className): array
    {
        return [
            'classDeprecated' => $this->view->deprecatedByClass()[$className] ?? false,
            'redeclaresUnionMemberList' => $this->parts->redeclaresUnionMemberList($className),
            'sourceEndpoint' => $this->view->endpointByClass()[$className] ?? null,
            'parameterSummary' => $this->view->parameterSummaryByClass()[$className] ?? null,
            'sourceSpecLink' => $this->placement->resolveSpecLink($className),
            'sourceRelated' => $this->view->relatedByClass()[$className] ?? null,
        ];
    }

    /**
     * The wire names the class reads its input by: parameters, route segments, the judge's rule keys.
     *
     * @param array<int, SchemaProperty> $properties
     * @return array<string, mixed>
     */
    private function laravelDataWireContext(array $properties): array
    {
        return [
            'parameterReads' => $this->laravelRules->laravelParameterReads($properties),
            'routeParameters' => array_values(array_map(
                static fn(array $property): string => $property['openApiName'],
                array_filter($properties, static fn(array $property): bool => ($property['inPath'] ?? null) === true),
            )),
            // One judge (5.0): a rule only carries its key to the payload laravel-data builds from, and
            // takes the key away from laravel-data's rule inferrers.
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
     * The abstract base of a discriminated union: `PropertyMorphableData::morph()` maps the discriminator
     * value to a member class, and `#[PropertyForMorph]` tells laravel-data which property to read before
     * it has an object to read it from.
     *
     * This is the mechanism the other modes have no equivalent of — runtime mode switches inside its own
     * generated hydrator, Symfony mode uses the serializer's discriminator map — so it is also the one
     * place where the emitted class SHAPE differs between modes rather than just its attributes.
     */
    private function renderLaravelDataMorphBase(string $namespace, string $className): string
    {
        // Both halves are guaranteed by the time this runs, so there is no fallback branch here: the
        // caller only reaches it for an abstract schema WITH a discriminator, and a discriminator that
        // names no mapping is refused when the schema is registered ("Discriminator mapping must be a
        // non-empty map in X"). A defensive `if` for either would be unreachable code pretending to be a
        // safety net.
        $discriminator = $this->view->discriminatorSchemas()[$className];
        $propertyName = $discriminator['propertyName'];
        $mapping = $discriminator['mapping'];

        $useStatements = [];
        $morphForRef = $this->emission->libraryClassRef(
            fqcn: 'Spatie\LaravelData\Attributes\PropertyForMorph',
            namespace: $namespace,
            useStatements: $useStatements,
        );
        $morphableRef = $this->emission->libraryClassRef(
            fqcn: 'Spatie\LaravelData\Contracts\PropertyMorphableData',
            namespace: $namespace,
            useStatements: $useStatements,
        );
        $dataBase = $this->emission->libraryClassRef('Spatie\LaravelData\Data', $namespace, $useStatements);

        // No parameter may be called `$this`: the members name such a property `$this2`
        // (`PropertyDetails::generatedMemberNames()`), and so does the base they pass it up to.
        $property = $this->shapes->normalizePropertyName($propertyName);
        $property = strtolower($property) === 'this' ? $property . '2' : $property;
        $attributes = $this->laravelDataMorphDiscriminatorAttributes(
            propertyName: $propertyName,
            property: $property,
            morphForRef: $morphForRef,
            namespace: $namespace,
            useStatements: $useStatements,
        );

        $propertyType = $this->laravelDataMorphDiscriminatorType(
            baseClass: $className,
            namespace: $namespace,
            useStatements: $useStatements,
        );
        $enumTyped = $this->laravelDataMorphDiscriminatorIsEnum(
            className: $className,
            propertyName: $propertyName,
            namespace: $namespace,
            useStatements: $useStatements,
        );

        // An `allOf` base declares what its schema declares, so code typed with the base reads the common
        // properties too. The discriminator carries `#[PropertyForMorph]` on its declaration.
        $declaredProperties = $this->laravelDataMorphDeclaredProperties(
            className: $className,
            namespace: $namespace,
            propertyName: $propertyName,
            morphForRef: $morphForRef,
            useStatements: $useStatements,
        );

        // `DataMorphClassResolver` casts an enum-typed discriminator to its case before `morph()` sees
        // it, so the match has to read the value back out.
        $enumRef = $enumTyped ? $this->emission->libraryClassRef('BackedEnum', $namespace, $useStatements) : null;

        // laravel-data resolves the member class BEFORE it validates anything, so a root payload with an
        // unknown discriminator never reached a rule: `CannotCreateAbstractClass`, a 500. The base checks
        // the discriminator with the framework's validator first.
        $guard = $this->laravelDataMorphBaseGuard(
            className: $className,
            namespace: $namespace,
            propertyName: $propertyName,
            mapping: $mapping,
            useStatements: $useStatements,
        );
        $morphMembers = $this->laravelDataMorphMembers(
            className: $className,
            namespace: $namespace,
            mapping: $mapping,
            useStatements: $useStatements,
        );

        $useStatements = array_values(array_unique($useStatements));
        sort($useStatements);

        return $this->emission->renderPhpTemplate(templateName: 'dto.laravel-data.php.twig', context: [
            'namespace' => $namespace,
            'imports' => $useStatements,
            'className' => $className,
            'classDeprecated' => $this->view->deprecatedByClass()[$className] ?? false,
            'extends' => null,
            'validatorRef' => null,
            'stdClassRef' => null,
            'parentArguments' => [],
            'morphBase' => [
                'propertyName' => $propertyName,
                'property' => $property,
                // laravel-data reads the discriminator by both names, so the guard looks under both.
                'discriminatorKeys' => array_values(array_unique([$propertyName, $property])),
                'propertyType' => $propertyType,
                'enumRef' => $enumRef,
                'guard' => $guard,
                'attributes' => $attributes,
                'declaredProperties' => $declaredProperties,
                'members' => $morphMembers['members'],
                // Only these carry `openApiMorphNodeErrors()` of their own; asked of any other member,
                // the base's static method would resolve back to itself.
                'reachingMembers' => $morphMembers['reachingMembers'],
                'dataBase' => $dataBase,
                'morphable' => $morphableRef,
            ],
            'implementedInterfaces' => [],
            'interpreterConstsBlock' => '',
            'hasObjectConstraints' => false,
            'sourceEndpoint' => $this->view->endpointByClass()[$className] ?? null,
            'parameterSummary' => $this->view->parameterSummaryByClass()[$className] ?? null,
            'sourceSpecLink' => $this->placement->resolveSpecLink($className),
            'sourceRelated' => $this->view->relatedByClass()[$className] ?? null,
            'params' => [],
            'rules' => [],
            'objectShapePaths' => [],
            'nestedChildren' => [],
            'nestedValidation' => null,
            'selfReachable' => false,
            'reachesRecursion' => false,
            'rawPathsSelectMembers' => false,
            'checksObjectPaths' => false,
            'unionMembers' => null,
            'interfaceExtends' => [],
            'discriminatorProperty' => $propertyName,
        ]);
    }

    /**
     * The attributes on the discriminator of a morph base: `#[PropertyForMorph]`, and its wire name where
     * that differs from the PHP one.
     *
     * @param array<int, string> $useStatements
     * @return list<string>
     */
    private function laravelDataMorphDiscriminatorAttributes(
        string $propertyName,
        string $property,
        string $morphForRef,
        string $namespace,
        array &$useStatements,
    ): array {
        // The discriminator needs its wire name here as much as any other property, and for one more
        // reason: `DataMorphClassResolver` looks the value up by the property's name and by its INPUT
        // MAPPED name, so without the attribute a `pet_type` payload reaches neither. It then finds no
        // value at all, `morph()` is never asked, and a payload every other mode hydrates comes back as
        // `validation.required` on a property name the document never used.
        $attributes = [sprintf('#[%s]', $morphForRef)];
        if ($property !== $propertyName) {
            $attributes[] = sprintf(
                '#[%s(%s)]',
                $this->emission->libraryClassRef('Spatie\LaravelData\Attributes\MapName', $namespace, $useStatements),
                $this->emission->phpStringLiteral($propertyName),
            );
        }

        return $attributes;
    }

    /**
     * Whether the base types its discriminator as an enum; the enum is imported on the way.
     *
     * @param array<int, string> $useStatements
     */
    private function laravelDataMorphDiscriminatorIsEnum(string $className, string $propertyName, string $namespace, array &$useStatements): bool
    {
        $enumTyped = false;
        foreach ($this->types->getSchemaProperties($className) as $baseProperty) {
            if ($baseProperty['openApiName'] !== $propertyName) {
                continue;
            }
            $enumClass = $this->propertyRules->laravelEnumClass($baseProperty);
            if ($enumClass !== null) {
                $this->emission->appendImportForClass($useStatements, $enumClass, $namespace, $className);
                $enumTyped = true;
            }
        }

        return $enumTyped;
    }

    /**
     * The properties a morph base declares, null for a base that declares none — with their imports
     * collected and `#[PropertyForMorph]` put on the discriminator.
     *
     * @param array<int, string> $useStatements
     * @return array<int, LaravelDataParam>|null
     */
    private function laravelDataMorphDeclaredProperties(
        string $className,
        string $namespace,
        string $propertyName,
        string $morphForRef,
        array &$useStatements,
    ): ?array {
        $declaredProperties = $this->laravelDataMorphBaseProperties($className, $namespace);
        if ($declaredProperties !== null) {
            foreach ($this->types->getSchemaProperties($className) as $baseProperty) {
                foreach ($this->laravelRules->laravelImportsForProperty($baseProperty, $namespace, $className) as $import) {
                    if ($import !== 'InvalidArgumentException') {
                        $useStatements[] = $import;
                    }
                }
            }
            foreach ($declaredProperties as $index => $declared) {
                foreach ($declared['attributeImports'] as $attributeImport) {
                    $useStatements[] = $attributeImport;
                }
                if ($declared['openApiName'] === $propertyName) {
                    $declaredProperties[$index]['attributes'] = [sprintf('#[%s]', $morphForRef), ...$declared['attributes']];
                }
            }
        }

        return $declaredProperties;
    }

    /**
     * What the guard of a morph base is rendered from: the class references it uses and the
     * discriminator values it admits.
     *
     * @param array<array-key, string> $mapping
     * @param array<int, string> $useStatements
     * @return array{arrayableRef: string, requestRef: string, ruleRef: string, validatorRef: string, exceptionRef: string, values: string}
     */
    private function laravelDataMorphBaseGuard(string $className, string $namespace, string $propertyName, array $mapping, array &$useStatements): array
    {
        return [
            'arrayableRef' => $this->emission->libraryClassRef('Illuminate\Contracts\Support\Arrayable', $namespace, $useStatements),
            'requestRef' => $this->emission->libraryClassRef('Illuminate\Http\Request', $namespace, $useStatements),
            'ruleRef' => $this->emission->libraryClassRef('Illuminate\Validation\Rule', $namespace, $useStatements),
            'validatorRef' => $this->emission->libraryClassRef('Illuminate\Support\Facades\Validator', $namespace, $useStatements),
            'exceptionRef' => $this->emission->libraryClassRef('Illuminate\Validation\ValidationException', $namespace, $useStatements),
            // `strval`: a numeric discriminator value is an INT key once PHP has the mapping.
            'values' => '[' . implode(separator: ', ', array: array_map(
                callback: $this->emission->phpStringLiteral(...),
                array: $this->unions->discriminatorValuesOf(className: $className, tag: $propertyName, mapping: $mapping),
            )) . ']',
        ];
    }

    /**
     * The members of a morph base, in mapping order, and those among them that reach a morph node.
     *
     * @param array<array-key, string> $mapping
     * @param array<int, string> $useStatements
     * @return array{members: list<array{value: string, class: string}>, reachingMembers: list<string>}
     */
    private function laravelDataMorphMembers(string $className, string $namespace, array $mapping, array &$useStatements): array
    {
        $members = [];
        $reachingMembers = [];
        foreach ($mapping as $discriminatorValue => $memberClass) {
            $this->emission->appendImportForClass($useStatements, $memberClass, $namespace, $className);
            $memberRef = $this->emission->formatClassNameForNamespace($memberClass, $namespace);
            $members[] = [
                'value' => $this->emission->phpStringLiteral((string)$discriminatorValue),
                'class' => $memberRef,
            ];
            if (array_key_exists($memberClass, $this->laravelDataMorphReach())) {
                $reachingMembers[$memberRef] = true;
            }
        }

        return ['members' => $members, 'reachingMembers' => array_keys($reachingMembers)];
    }

    /**
     * The type a morph base declares its discriminator with: the base's own schema type when it declares
     * the property — a discriminator the base types as an enum is that enum in every member, and
     * `parent::__construct()` handing it to a `string` was a TypeError — and `string` for a union base,
     * which declares no properties of its own.
     *
     * `|Optional` beside it where a member does not require the discriminator: the member is a class of
     * its own too, and used on its own (`wolf: {$ref: Kit}`, or as the root class) it may come without
     * the tag. Its constructor takes `string|Optional $kind = new Optional()` and forwards it, and a
     * plain `string` in the base was a TypeError — a 500 for a payload the member's own schema accepts.
     * Through the base the tag is still required: `from()` checks it before a member is chosen.
     *
     * @param array<int, string> $useStatements
     */
    private function laravelDataMorphDiscriminatorType(string $baseClass, string $namespace, array &$useStatements): string
    {
        $propertyName = $this->view->discriminatorSchemas()[$baseClass]['propertyName'] ?? null;
        $type = 'string';
        foreach ($this->types->getSchemaProperties($baseClass) as $baseProperty) {
            if ($baseProperty['openApiName'] === $propertyName) {
                $param = $this->resolveLaravelDataParam($baseProperty, $namespace);
                if ($param['tracksPresence']) {
                    // Already `…|Optional`, and imported with the base's own properties.
                    return $param['declaredType'];
                }
                $type = $param['declaredType'];
                break;
            }
        }
        if ($type === self::LARAVEL_DATA_UNTYPED || !$this->laravelDataMorphMemberMayOmitDiscriminator($baseClass)) {
            return $type;
        }

        return $type . '|' . $this->emission->libraryClassRef('Spatie\LaravelData\Optional', $namespace, $useStatements);
    }

    /**
     * Whether a member of the morph base declares the discriminator without requiring it.
     */
    private function laravelDataMorphMemberMayOmitDiscriminator(string $baseClass): bool
    {
        $propertyName = $this->view->discriminatorSchemas()[$baseClass]['propertyName'] ?? null;
        foreach (array_unique(array_values($this->view->discriminatorSchemas()[$baseClass]['mapping'] ?? [])) as $memberClass) {
            foreach ($this->types->getSchemaProperties($memberClass) as $memberProperty) {
                if ($memberProperty['openApiName'] === $propertyName && !$this->unions->propertyIsRequiredOnInput($memberProperty)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The properties an `allOf` discriminator base declares itself, or null when it keeps the constructor
     * that takes the discriminator alone.
     *
     * Declared, not promoted, and every member redeclares them in the schema's order with its own
     * constructor. A property the base only inherited down was missing from code typed with the base —
     * `$event->uuid` on the abstract class — and PHP lists a subclass's own properties before the
     * inherited ones, so `toArray()` wrote the discriminator last. Redeclaring needs the SAME type in every
     * member, so a property some member types differently stays the members' alone; a discriminator typed
     * differently keeps the old layout for the whole union.
     *
     * @return array<int, LaravelDataParam>|null
     */
    private function laravelDataMorphBaseProperties(string $baseClass, string $namespace): ?array
    {
        if (!$this->propertyRules->laravelIsAllOfDiscriminatorBase($baseClass)) {
            return null;
        }

        $memberTypes = [];
        foreach (array_unique(array_values($this->view->discriminatorSchemas()[$baseClass]['mapping'])) as $memberClass) {
            $memberTypes[$memberClass] = [];
            foreach ($this->types->getSchemaProperties($memberClass) as $memberProperty) {
                $memberTypes[$memberClass][$memberProperty['openApiName']] = $this->resolveLaravelDataParam(
                    property: $memberProperty,
                    namespace: $namespace,
                )['declaredType'];
            }
        }

        $declared = [];
        foreach ($this->types->getSchemaProperties($baseClass) as $baseProperty) {
            $param = $this->resolveLaravelDataParam($baseProperty, $namespace);
            $shared = array_filter(
                array: $memberTypes,
                callback: static fn(array $types): bool => ($types[$baseProperty['openApiName']] ?? null) !== $param['declaredType'],
            ) === [];
            if ($shared) {
                $declared[] = $param;
                continue;
            }
            if ($baseProperty['openApiName'] === $this->view->discriminatorSchemas()[$baseClass]['propertyName']) {
                return null;
            }
        }

        return $declared;
    }

    /**
     * Whether this class is emitted as an abstract morph base — the shape `renderLaravelDataMorphBase()`
     * writes.
     */
    private function laravelDataIsMorphBase(string $className): bool
    {
        return array_key_exists($className, $this->view->discriminatorSchemas())
            && $this->laravelRules->laravelDiscriminatorBaseIsInterface($className);
    }

    /**
     * Every concrete class a discriminated union can be reached from through its properties — directly,
     * as list or map items, through another such class, or through a member of a union. A fixpoint
     * rather than a recursion with a visited list: an answer cut short by a cycle would be cached as
     * "no" for a class whose only route runs through the class still being asked.
     *
     * @return array<string, true>
     */
    private function laravelDataMorphReach(): array
    {
        if ($this->laravelDataMorphReachCache !== null) {
            return $this->laravelDataMorphReachCache;
        }

        $reach = [];
        do {
            $grown = false;
            foreach (array_keys($this->view->dtoSchemas()) as $className) {
                if (array_key_exists($className, $reach) || $this->laravelDataIsMorphBase($className)) {
                    continue;
                }
                foreach ($this->types->getSchemaProperties($className) as $property) {
                    $target = $this->laravelDataMorphStepTarget($property)['class'] ?? null;
                    if ($this->laravelDataRefusesNullItems($property) || ($target !== null && ($this->laravelDataIsMorphBase($target) || array_key_exists($target, $reach)))) {
                        $reach[$className] = true;
                        $grown = true;

                        break;
                    }
                }
            }
        } while ($grown);

        return $this->laravelDataMorphReachCache = $reach;
    }

    /**
     * The generated class a property holds — itself, or as the items of a list or map — when that class
     * is a union base or a concrete class; null for an enum or a scalar.
     *
     * A morph base counts as reaching a union when one of its members does, which is why the members of
     * a base are asked here too.
     *
     * @param SchemaProperty $property
     * @return array{class: string, many: bool}|null
     */
    private function laravelDataMorphStepTarget(array $property): ?array
    {
        $nestedClass = $this->unions->laravelDtoClass($property);
        if ($nestedClass !== null && !$this->unions->laravelIsEnumClass($nestedClass)) {
            return ['class' => $nestedClass, 'many' => false];
        }
        $itemClass = $this->unions->laravelDtoItemClass($property);
        if ($itemClass !== null && !$this->unions->laravelIsEnumClass($itemClass)) {
            return ['class' => $itemClass, 'many' => true];
        }

        // A union of classes written on the property (`Cat|Dog`): laravel-data takes the FIRST data
        // class of the type as the property's class (`DataTypeFactory`, `$dataClass ??=`) and resolves
        // its rules against whatever object arrived — a `Dog` payload included. A discriminated union
        // inside that first member then read its discriminator out of the dog's string `toy`: a
        // `TypeError` in `DataMorphClassResolver`, a 500. Walking the first member refuses that value
        // first. A first member that is itself a union base is left alone: its own check would refuse
        // the other members' payloads outright. It holds where an inline `discriminator` names the
        // member as well: the constructor builds that one, but laravel-data's messages-and-attributes
        // resolver still walks the first data class of the type, whatever the tag says.
        foreach ($this->unions->unionMembersBesideNull($this->laravelDataMorphBasesLast($property['type'])) as $member) {
            $memberClass = PhpEmission::shortClassName($member);
            if (!array_key_exists($memberClass, $this->view->dtoSchemas()) || $this->unions->laravelIsEnumClass($memberClass)) {
                continue;
            }

            return $this->laravelDataIsMorphBase($memberClass) ? null : ['class' => $memberClass, 'many' => false];
        }

        return null;
    }

    /**
     * A union type with its morph bases after the other generated classes: laravel-data's messages-and-
     * attributes resolver walks the FIRST data class of a property's type whatever arrived, and a morph
     * base there reads its discriminator out of the value — `array_key_exists()` on the `3` sent for
     * `Shape|Plain`, a `TypeError` and a 500. A concrete class first is walked as a plain class, and the
     * constructor still builds the member the payload matches, in the document's order. Members keep their
     * order otherwise; a type that is no union of classes is returned as given.
     */
    private function laravelDataMorphBasesLast(string $phpType): string
    {
        $members = $this->unions->unionMembersBesideNull($phpType);
        if (str_contains($phpType, '<') || count($members) < 2) {
            return $phpType;
        }
        $first = [];
        $last = [];
        foreach ($members as $member) {
            $memberClass = PhpEmission::shortClassName($member);
            if (array_key_exists($memberClass, $this->view->dtoSchemas()) && $this->laravelDataIsMorphBase($memberClass)) {
                $last[] = $member;
            } else {
                $first[] = $member;
            }
        }
        if ($last === [] || $first === [] || $first[0] === $members[0]) {
            return $phpType;
        }
        $nullable = str_starts_with(trim($phpType), '?') || in_array('null', array_map(trim(...), explode('|', $phpType)), true);

        return implode('|', [...$first, ...$last, ...($nullable ? ['null'] : [])]);
    }

    /**
     * Whether this property is a list or map of a CONCRETE class whose items admit null
     * (`items: {oneOf: [$ref Fox, null]}`, a `nullable: true` item object). laravel-data's
     * `#[DataCollectionOf(Fox::class)]` builds a `Fox` out of every element and has no null case: a
     * null item was `CannotCreateData` (a 500) when the class requires a property, and an empty `Fox`
     * — accepted, written back as `{}` — when it requires none. The guard refuses the null item before
     * that, as it refuses one of a discriminated union.
     *
     * The items of an undiscriminated union (`items: {$ref: Shade}`, Shade a `oneOf` with a null
     * member) have no `#[DataCollectionOf]`: they stay the decoded arrays, checked by the interpreter,
     * so nothing builds an object out of a null item and the document's null is accepted.
     *
     * @param SchemaProperty $property
     */
    private function laravelDataRefusesNullItems(array $property): bool
    {
        $target = $this->laravelDataMorphStepTarget($property);

        return $target !== null
            && $target['many']
            && !$this->laravelDataIsMorphBase($target['class'])
            && !$this->laravelDataIsUnionInterface($target['class'])
            && $this->propertyRules->laravelItemsNullable($property);
    }

    /**
     * The properties of a concrete class through which a union is reached, or that hold a null item the
     * container cannot build (`laravelDataRefusesNullItems()`), for its `openApiMorphNodeErrors()` walk,
     * and the imports that walk needs. Null when neither is reached.
     *
     * @param array<int, string> $useStatements
     * @return array{steps: list<array{wireName: string, class: string, many: bool, union: bool, recurse: bool, nullItems: bool}>, arrayableRef: string, exceptionRef: string}|null
     */
    private function laravelDataMorphGuard(string $className, string $namespace, array &$useStatements): ?array
    {
        if (!array_key_exists($className, $this->laravelDataMorphReach())) {
            return null;
        }

        $steps = [];
        foreach ($this->types->getSchemaProperties($className) as $property) {
            $target = $this->laravelDataMorphStepTarget($property);
            if ($target === null) {
                continue;
            }
            $union = $this->laravelDataIsMorphBase($target['class']);
            $recurse = !$union && array_key_exists($target['class'], $this->laravelDataMorphReach());
            $nullItems = $this->laravelDataRefusesNullItems($property);
            if (!$union && !$recurse && !$nullItems) {
                continue;
            }
            if ($union || $recurse) {
                $this->emission->appendImportForClass($useStatements, $target['class'], $namespace, $className);
            }
            $steps[] = [
                'wireName' => $property['openApiName'],
                'class' => $this->emission->formatClassNameForNamespace($target['class'], $namespace),
                'many' => $target['many'],
                'union' => $union,
                'recurse' => $recurse,
                'nullItems' => $nullItems,
            ];
        }

        return [
            'steps' => $steps,
            'arrayableRef' => $this->emission->libraryClassRef('Illuminate\Contracts\Support\Arrayable', $namespace, $useStatements),
            'exceptionRef' => $this->emission->libraryClassRef('Illuminate\Validation\ValidationException', $namespace, $useStatements),
        ];
    }

    /**
     * The discriminated union base this class is a member of, or null.
     */
    private function laravelDataMorphBaseFor(string $className): ?string
    {
        $bases = [];
        foreach ($this->view->discriminatorSchemas() as $baseClass => $discriminator) {
            if (!$this->laravelRules->laravelDiscriminatorBaseIsInterface($baseClass)) {
                // A discriminator on a plain object schema already uses ordinary inheritance.
                continue;
            }
            // A member another document's own run writes names no union of this one.
            if (in_array($className, array_values($discriminator['mapping']), true) && !$this->inheritance->memberIsWrittenByItsOwnDocument($className, $baseClass)) {
                $bases[] = $baseClass;
            }
        }
        if (count($bases) > 1) {
            throw new RuntimeException(
                message: 'Laravel-data member ' . $className . ' belongs to multiple morph bases: '
                . implode(', ', $bases) . '. PHP cannot extend multiple classes; use a separate member schema for each union.',
            );
        }

        return $bases[0] ?? null;
    }

    /**
     * @param array<int, string> $unionTypes
     * @param array<string, mixed>|null $discriminator
     */
    private function renderLaravelDataUnionInterface(
        string $namespace,
        string $className,
        array $unionTypes,
        ?array $discriminator,
    ): string {
        $interfaceExtends = [];
        foreach ($this->parts->implementedUnionInterfaces($className, null) as $unionInterface) {
            $interfaceExtends[] = $this->emission->formatClassNameForNamespace($unionInterface, $namespace);
        }

        return $this->emission->renderPhpTemplate(templateName: 'dto.laravel-data.php.twig', context: [
            'namespace' => $namespace,
            'imports' => [],
            'className' => $className,
            'classDeprecated' => $this->view->deprecatedByClass()[$className] ?? false,
            'extends' => null,
            'validatorRef' => null,
            'stdClassRef' => null,
            'parentArguments' => [],
            'morphBase' => null,
            'implementedInterfaces' => [],
            'interpreterConstsBlock' => '',
            'sourceEndpoint' => $this->view->endpointByClass()[$className] ?? null,
            'parameterSummary' => $this->view->parameterSummaryByClass()[$className] ?? null,
            'sourceSpecLink' => $this->placement->resolveSpecLink($className),
            'sourceRelated' => $this->view->relatedByClass()[$className] ?? null,
            'params' => [],
            'rules' => [],
            'objectShapePaths' => [],
            'nestedChildren' => [],
            'nestedValidation' => null,
            'selfReachable' => false,
            'reachesRecursion' => false,
            'rawPathsSelectMembers' => false,
            'checksObjectPaths' => false,
            // What an application tries a body that IS this union against (README.laravel-data, "A body that is a
            // union without a discriminator"); a member of two such unions redeclares the constant.
            'unionMemberList' => $this->parts->unionMemberListFor($className, $unionTypes, $discriminator, $namespace),
            'unionMembers' => $unionTypes,
            'interfaceExtends' => $interfaceExtends,
            'discriminatorProperty' => is_array($discriminator) && is_string($discriminator['propertyName'] ?? null)
                ? $discriminator['propertyName']
                : null,
        ]);
    }

    /**
     * The doc type with every class two containers deep or further also admitting the decoded object:
     * `array<array<Tag|array<string, mixed>>>`.
     *
     * laravel-data builds the items of a list or a map of `Data` one container down
     * (`#[DataCollectionOf]`) and nothing below: the `Tag` of `array<array<Tag>>`, and the member of a
     * union interface there, is the array the payload decoded to — measured. Declared `array<array<Tag>>`,
     * `$dto->rows[0][0]->label` passed PHPStan and failed at runtime. A `Tag` passed to the constructor is
     * still transformed as one, so it stays beside the array.
     */
    private function laravelDataHeldTwoContainersDeep(string $docType): string
    {
        $depth = 0;
        $held = '';
        $length = strlen($docType);
        for ($i = 0; $i < $length;) {
            if (preg_match('/\G\\\?[A-Z][A-Za-z0-9_\\\]*/', $docType, $match, 0, $i) !== 1) {
                $depth += $docType[$i] === '<' ? 1 : ($docType[$i] === '>' ? -1 : 0);
                $held .= $docType[$i];
                $i++;
                continue;
            }
            $i += strlen($match[0]);
            $short = PhpEmission::shortClassName(ltrim($match[0], '\\'));
            if ($depth < 2 || !array_key_exists($short, $this->view->dtoSchemas()) || array_key_exists($short, $this->view->enumSchemas())) {
                $held .= $match[0];
                continue;
            }
            // `?Tag` cannot stand in a union: its null is spelled out after the array.
            $nullable = str_ends_with($held, '?');
            $held = ($nullable ? substr($held, 0, -1) : $held) . $match[0] . '|array<string, mixed>' . ($nullable ? '|null' : '');
        }

        return $held;
    }

    /**
     * A promoted `public readonly` parameter, plus the attributes laravel-data needs to hydrate and
     * normalize it.
     *
     * @param SchemaProperty $property
     * @return LaravelDataParam
     */
    private function resolveLaravelDataParam(array $property, string $namespace): array
    {
        [$phpType, $docType] = $this->laravelDataParamTypes($property, $namespace);
        [$itemClass, $enumItemClass] = $this->laravelDataItemClasses($property);
        $attributeImports = [];
        $attributes = $this->laravelDataParamAttributes($property, $itemClass, $namespace, $attributeImports);

        // `$property['nullable']` is the PHP type's nullability, which the walker sets for every
        // optional property — see `laravelSchemaDeclaresNullable()`. Here `null` and `Optional` are
        // separate union members, so only the document's answer will do.
        $nullable = $this->propertyRules->laravelSchemaDeclaresNullable($property);

        // A readOnly property is required of a RESPONSE only, so on the way IN it is `Optional` like
        // any other absent key — the `Optional` union member is this mode's answer to what runtime
        // mode spells `UnsetValue`.
        $requiredOnInput = $this->unions->propertyIsRequiredOnInput($property);

        $schemaDefault = $this->laravelDataSchemaDefault($property, $phpType, $requiredOnInput);
        $typedAsRequired = $requiredOnInput || $schemaDefault !== null;

        // Resolved before the type is composed: `Optional` is spelled INTO the union, so a document with
        // a schema of that name has to get the fully qualified spelling in the type itself.
        $optionalRef = $typedAsRequired
            ? 'Optional'
            : $this->emission->libraryClassRef('Spatie\LaravelData\Optional', $namespace, $attributeImports);

        // An optional property with no type is `mixed`, which takes an `Optional` instance as it is: absent
        // is that instance, as for every typed optional, so `toArray()` leaves the key out. It defaulted to
        // `null`, and an unsent key went out as `"x": null`. laravel-data itself fills a missing `mixed`
        // key with null, which `pipeline()` turns back into `Optional` — see `untypedAbsence`.
        $absentAsOptional = !$requiredOnInput && $phpType === self::LARAVEL_DATA_UNTYPED;

        [$declaredType, $tracksPresence] = $this->laravelDataDeclaredType(
            phpType: $phpType,
            required: $typedAsRequired,
            nullable: $nullable,
            optionalRef: $optionalRef,
        );

        $variable = '$' . $property['name'];
        $cast = $this->laravelDataConstructorCast(
            property: $property,
            variable: $variable,
            enumItemClass: $enumItemClass,
            namespace: $namespace,
            attributeImports: $attributeImports,
        );
        [$propertyType, $parameterType] = $this->laravelDataCastTypes(
            declaredType: $declaredType,
            casts: $cast['expression'] !== $variable,
            enumItemClass: $enumItemClass,
            unionDataClass: $cast['unionDataClass'],
            morphBase: $cast['morphBase'],
            namespace: $namespace,
            attributeImports: $attributeImports,
        );

        return [
            'declaredType' => $declaredType,
            'propertyType' => $propertyType,
            'parameterType' => $parameterType,
            'assignment' => $cast['expression'] === $variable ? null : $cast['expression'],
            'docType' => $docType === null
                ? null
                : $this->laravelDataDeclaredType($docType, $typedAsRequired, $nullable, $optionalRef)[0],
            'name' => $property['name'],
            'required' => $requiredOnInput,
            'openApiName' => $property['openApiName'],
            'readOnly' => ($property['readOnly'] ?? false) === true,
            'docDescription' => $this->parts->resolveDocDescription($property),
            'attributes' => $attributes,
            'attributeImports' => $attributeImports,
            'tracksPresence' => $tracksPresence,
            // An optional argument is optional in PHP too: without a default, `new X(success: true)` was an
            // ArgumentCountError for every optional field left out. Absent is `Optional`, as when
            // laravel-data hydrates a payload without the key.
            // An untyped one has no `Optional` member; laravel-data hands it `null` when absent, so that is
            // its default — and it keeps a defaulted argument from preceding one without a default.
            // A nullable property with a schema default cannot be declared apart from the constructor:
            // laravel-data reads a declared property's default from the declaration, which a readonly
            // property cannot have, and fills an absent nullable one with null instead.
            'nullableWithDefault' => $schemaDefault !== null && $nullable,
            'defaultExpression' => match (true) {
                $schemaDefault !== null => $schemaDefault,
                $tracksPresence, $absentAsOptional => sprintf('new %s()', $optionalRef),
                !$requiredOnInput => 'null',
                default => null,
            },
            'absentAsOptional' => $absentAsOptional,
            'schemaDefaulted' => $schemaDefault !== null,
            // A promoted property unless the class inherits it from a morph base, where redeclaring a
            // readonly property would be a fatal.
            'promoted' => true,
        ];
    }

    /**
     * The PHP type the parameter is declared with and, for a container, the docblock type beside it.
     *
     * @param SchemaProperty $property
     * @return array{0: string, 1: ?string}
     */
    private function laravelDataParamTypes(array $property, string $namespace): array
    {
        $phpType = $this->laravelDataMorphBasesLast($property['type']);
        $docType = null;

        if (str_contains($phpType, '<')) {
            $docType = $this->emission->formatDocblockTypeForNamespace($phpType, $namespace);
            $phpType = 'array';
        } else {
            $phpType = $this->emission->formatPhpTypeForNamespace($phpType, $namespace);
        }

        // What the ITEMS of a temporal container really are here: strings.
        //
        // `#[WithCast]` casts the PROPERTY, not the items — measured, not assumed: with the attribute on
        // an `array` property, `['2020-01-01']` arrives as `['2020-01-01']`. laravel-data has no built-in
        // per-item date cast (`#[DataCollectionOf]` wants a `Data` class), so converting would mean
        // emitting a `Cast` class of ours into a mode whose generated code currently depends on NOTHING
        // of this package. The declaration is made honest instead, and the divergence from runtime,
        // Symfony and Laravel modes is stated in the support matrix.
        if ($docType !== null && $this->parts->propertyHasTemporalItems($property)) {
            $docType = str_replace('DateTimeImmutable', 'string', $docType);
        }
        // A date beside a plain `string` (`anyOf: [{type: string}, {format: date}]`) is that string: the string
        // member already takes every date, and laravel-data casts EVERY value of a union naming a date —
        // `-0.5` beside `float` died in `CannotCastDate`, `"ab"` too (5.3.4).
        $phpMembers = explode('|', $phpType);
        if (in_array('string', $phpMembers, true) && in_array('DateTimeImmutable', array_map(PhpEmission::shortClassName(...), $phpMembers), true)) {
            $phpType = implode('|', array_values(array_filter($phpMembers, static fn(string $member): bool => PhpEmission::shortClassName($member) !== 'DateTimeImmutable')));
        }
        if ($docType !== null) {
            $docType = $this->laravelDataHeldTwoContainersDeep($docType);
        }

        return [$phpType, $docType];
    }

    /**
     * The class the items of a container are built as — a `Data` class first, an enum second.
     *
     * @param SchemaProperty $property
     * @return array{0: ?string, 1: ?string}
     */
    private function laravelDataItemClasses(array $property): array
    {
        // An ENUM item is not a `Data` class, and `#[DataCollectionOf]` on one fails at hydration with
        // "does not implement BaseData::class". laravel-data casts a backed enum through its own
        // EnumCast from the docblock item type, so the attribute is only for nested DTOs.
        $itemClass = $this->unions->laravelDtoItemClass($property);
        $enumItemClass = null;
        if ($itemClass !== null && $this->unions->laravelIsEnumClass($itemClass)) {
            $enumItemClass = $itemClass;
            $itemClass = null;
        }
        // Nor is a union with no discriminator, which stays an interface: spatie resolves the attribute
        // while it builds the class's config, so every request to the holder was a `CannotFindDataClass`
        // 500, `{}` included. The items stay the decoded arrays, checked by the emitted interpreter.
        if ($itemClass !== null && $this->laravelDataIsUnionInterface($itemClass)) {
            $itemClass = null;
        }

        return [$itemClass, $enumItemClass];
    }

    /**
     * The attributes laravel-data reads off the parameter, in the order they are written.
     *
     * @param SchemaProperty $property
     * @param array<int, string> $attributeImports
     * @return list<string>
     */
    private function laravelDataParamAttributes(array $property, ?string $itemClass, string $namespace, array &$attributeImports): array
    {
        $attributes = [];

        // The wire name in both directions from one attribute: MapName defaults its output to its input.
        if ($property['openApiName'] !== $property['name']) {
            $attributes[] = sprintf(
                '#[%s(%s)]',
                $this->emission->libraryClassRef('Spatie\LaravelData\Attributes\MapName', $namespace, $attributeImports),
                $this->emission->phpStringLiteral($property['openApiName']),
            );
        }

        // `writeOnly` means the value goes IN and never comes back out, which is exactly what
        // `#[Hidden]` says: hydrated from the payload, excluded from `toArray()`. Runtime mode drops it
        // unconditionally too; Symfony mode can only do it through serialization groups.
        if (($property['writeOnly'] ?? null) === true) {
            $attributes[] = sprintf(
                '#[%s]',
                $this->emission->libraryClassRef('Spatie\LaravelData\Attributes\Hidden', $namespace, $attributeImports),
            );
        }

        if ($this->laravelDataSuppressesInferredNestedRules($property, $itemClass)) {
            $attributes[] = sprintf(
                '#[%s]',
                $this->emission->libraryClassRef(
                    fqcn: 'Spatie\LaravelData\Attributes\WithoutValidation',
                    namespace: $namespace,
                    useStatements: $attributeImports,
                ),
            );
        }

        if ($itemClass !== null) {
            $attributes[] = sprintf(
                '#[%s(%s::class)]',
                $this->emission->libraryClassRef(
                    fqcn: 'Spatie\LaravelData\Attributes\DataCollectionOf',
                    namespace: $namespace,
                    useStatements: $attributeImports,
                ),
                $this->emission->formatClassNameForNamespace($itemClass, $namespace),
            );
        }

        // A path parameter is not in `$request->all()`, which is all `Data::from($request)` reads.
        // `prepareForPipeline()` brings it in from the route and reads it as the query is read: laravel-data's
        // own `#[FromRouteParameter]` handed the route's string over after that, unread — `/items/true` was
        // refused for a boolean, `/items/1,2` for a list, and `/items/11` passed a `maximum: 10` (5.3.3).

        foreach ($this->laravelDataTemporalAttributes($property, $namespace) as $temporal) {
            $attributes[] = $temporal['source'];
            foreach ($temporal['imports'] as $temporalImport) {
                $attributeImports[] = $temporalImport;
            }
        }

        return $attributes;
    }

    /**
     * The schema `default` as the constructor's default expression, where the parameter takes one.
     *
     * @param SchemaProperty $property
     */
    private function laravelDataSchemaDefault(array $property, string $phpType, bool $requiredOnInput): ?string
    {
        // A schema default is the constructor's default, and laravel-data takes that for an absent key —
        // as runtime, Symfony and Laravel mode do. The property then always holds a value, so it is not
        // `Optional`: absent was reported as `Optional` and the default had to be applied by hand.
        $schemaDefault = null;
        $default = $property['default'] ?? null;
        if (!$requiredOnInput && $default !== null && $phpType !== self::LARAVEL_DATA_UNTYPED) {
            $literal = $this->details->renderDefaultValue($default, ltrim($phpType, '?'), $property['type']);
            $schemaDefault = $literal === '' ? null : substr($literal, strlen(' = '));
        }

        return $schemaDefault;
    }

    /**
     * What the constructor assigns to the property: `$variable` itself where laravel-data's own cast
     * will do, else the expression that picks the enum case or builds the `Data` class the value is.
     *
     * @param SchemaProperty $property
     * @param array<int, string> $attributeImports
     * @return array{expression: string, unionDataClass: ?string, morphBase: ?string}
     */
    private function laravelDataConstructorCast(
        array $property,
        string $variable,
        ?string $enumItemClass,
        string $namespace,
        array &$attributeImports,
    ): array {
        // A scalar union with an enum member — `Tone|string|int` — is the enum case when the value is one
        // of its members and the scalar otherwise, as in Laravel mode. laravel-data's own EnumCast reads
        // the PROPERTY type and takes every scalar for the enum: `"8812"` died in `Tone::from()`, a 500.
        // Spelled `UnitEnum` on the property, the type is no `BackedEnum` to that cast, and the
        // constructor picks the case itself; `@var` keeps the real union, and the parameter takes the
        // backing value the payload carries as well.
        $enumCast = $this->laravelRules->laravelWithUnionEnumCast($property['type'], $variable, $variable);

        // The items of a list or map of enum values, likewise: laravel-data casts container items only
        // behind `data.features.cast_and_transform_iterables`, which ships off, so `["warm"]` stayed a
        // list of strings under an `array<Tone>` docblock. A value already a case — the flag on, or a
        // caller's own — passes through.
        if ($enumItemClass !== null) {
            $enumCast = sprintf(
                'is_array(%1$s) ? array_map(static fn(mixed $item): mixed => %2$s($item) ? %3$s::from($item) : $item, %1$s) : %1$s',
                $variable,
                $this->view->enumSchemas()[$enumItemClass]['type'] === 'int' ? 'is_int' : 'is_string',
                $enumItemClass,
            );
        }
        // A `Data` class beside an enum, a date or a list — `Level|Shade`, `DateTimeImmutable|Shade`,
        // `array|Shade` — is a union laravel-data does not cast: the payload array reached the
        // constructor as it came, a TypeError on every valid object. It is built here from the array
        // that only the class can be (beside a list: the array with keys), as the enum gets its case.
        $unionDataClass = $enumItemClass === null ? $this->laravelDataUnionClassToBuild($property['type']) : null;
        if ($unionDataClass !== null) {
            // Beside a free-form object member, only the object the class accepts is the class.
            $classMatch = $this->laravelRules->laravelClassMatchCondition($property, $variable);
            $enumCast = sprintf(
                '%s ? %s : (%s)',
                $this->parts->unionHasArrayMember($property['type'])
                    ? sprintf('is_array(%1$s) && !array_is_list(%1$s)', $variable) . ($classMatch === null ? '' : ' && ' . $classMatch)
                    : sprintf('is_array(%s)', $variable),
                $this->laravelDataBuildExpression(className: $unionDataClass, variable: $variable),
                $enumCast,
            );
        }
        // `Olive|Teal`: laravel-data casts such a union to ONE of its classes whatever the payload says,
        // so `{"dog": 1}` was refused for Olive's `cat`. The member is built here instead, as the first
        // class whose own schema the value matches — the validator has already decided one does.
        // `Kitten|Hound|string` of a discriminated union beside a value: an object is the member its tag names.
        // Tried member by member, `{"kind": "Hound", "bark": 1}` was built as the Kitten that does not close its
        // object, `bark` lost.
        $taggedBesideValues = $enumItemClass === null && $unionDataClass === null ? $this->unions->laravelDiscriminatedBranchBesideValues($property) : null;
        if ($taggedBesideValues !== null) {
            [$enumCast, $unionDataClass] = $this->laravelDataInlineDiscriminatorCast(
                inlineDiscriminator: $taggedBesideValues,
                phpType: $property['type'],
                variable: $variable,
                fallback: $enumCast,
                namespace: $namespace,
                attributeImports: $attributeImports,
            );
        }
        $unionDataClasses = $enumItemClass === null && $unionDataClass === null ? $this->unions->laravelUndiscriminatedUnionClasses($property) : [];
        if ($unionDataClasses !== []) {
            $enumCast = $this->laravelDataUnionMatchCast($property, $variable, $unionDataClasses, $enumCast);
            $unionDataClass = $unionDataClasses[array_key_last($unionDataClasses)];
        }
        // `Cat|Dog` with an inline `discriminator`: the tag names the member — the mapping's, else each
        // member's own name. Built by the first member that validates instead, `{"kind": "Dog", "bark":
        // 5}` came out a `Cat` — members that overlap apart from the tag both accept it — and `bark` was
        // dropped. A tag the mapping does not name is refused by the validator first; built without
        // one, it throws as Laravel mode's hydrator does.
        $inlineDiscriminator = $enumItemClass === null && $unionDataClass === null ? $this->laravelRules->laravelInlineDiscriminator($property) : null;
        if ($inlineDiscriminator !== null) {
            [$enumCast, $unionDataClass] = $this->laravelDataInlineDiscriminatorCast(
                inlineDiscriminator: $inlineDiscriminator,
                phpType: $property['type'],
                variable: $variable,
                fallback: $enumCast,
                namespace: $namespace,
                attributeImports: $attributeImports,
            );
        }
        // `Pet|string`, `Pet` the abstract morph base: laravel-data resolves the morph of such a property
        // for its messages whatever `#[WithoutValidation]` says, and `DataMorphClassResolver` died on the
        // string — a TypeError 500 on a valid `"s"`. Spelled `PropertyMorphableData` on the property, it
        // is no `Data` to that walk; the constructor builds the morph from an object, the interpreter has
        // judged it, and `@var` keeps the real union.
        $morphBase = $enumItemClass === null ? $this->laravelDataMorphBesideScalars($property) : null;
        if ($morphBase !== null && $unionDataClass === null) {
            $enumCast = sprintf('is_array(%1$s) ? %2$s::from(%1$s) : (%3$s)', $variable, $morphBase, $enumCast);
            $unionDataClass = $morphBase;
        }

        return ['expression' => $enumCast, 'unionDataClass' => $unionDataClass, 'morphBase' => $morphBase];
    }

    /**
     * The member of a union of `Data` classes with no discriminator, built as the first class whose own
     * schema the value matches.
     *
     * @param SchemaProperty $property
     * @param non-empty-list<string> $unionDataClasses
     * @param string $fallback what a value that is no object of the union is assigned as
     */
    private function laravelDataUnionMatchCast(array $property, string $variable, array $unionDataClasses, string $fallback): string
    {
        $arms = [];
        foreach ($this->laravelRules->laravelTaggedMemberConditions(property: $property, classNames: $unionDataClasses, valueAccess: $variable) as $memberClass => $condition) {
            $arms[] = sprintf('%s => %s', $condition, $this->laravelDataBuildExpression(className: $memberClass, variable: $variable));
        }
        $lastDataClass = array_pop($unionDataClasses);
        // A union interface among them (`Shape|Disc`) is chosen as a whole, then built as its member.
        foreach ($unionDataClasses as $memberClass) {
            $arms[] = sprintf(
                '%s => %s',
                $this->laravelRules->laravelUnionMemberMatchCondition($memberClass, $variable),
                $this->laravelDataBuildExpression(className: $memberClass, variable: $variable),
            );
        }
        // Beside a free-form object branch (`ProbeOlive|array|ProbeTeal`), an object no member takes is held as
        // sent: built as the last member, `{"a": "a"}` lacked its required key (5.3.4).
        if (in_array('array', explode('|', ltrim($property['type'], '?')), true)) {
            $arms[] = sprintf(
                '%s => %s',
                $this->laravelRules->laravelUnionMemberMatchCondition($lastDataClass, $variable),
                $this->laravelDataBuildExpression(className: $lastDataClass, variable: $variable),
            );
            $arms[] = 'default => ' . $variable;
        } else {
            $arms[] = 'default => ' . $this->laravelDataBuildExpression(className: $lastDataClass, variable: $variable);
        }
        return sprintf(
            '%s ? match (true) { %s } : (%s)',
            $this->laravelRules->laravelUnionClassesObjectCondition(phpType: $property['type'], valueAccess: $variable),
            implode(', ', $arms),
            $fallback,
        );
    }

    /**
     * The member of a union with an inline `discriminator`, built as the class its tag names.
     *
     * @param array{propertyName: string, mapping: array<array-key, string>} $inlineDiscriminator
     * @param string $phpType the property's type: beside an `array` member a list is that member's, not an object
     * @param string $fallback what a value that is no object is assigned as
     * @param array<int, string> $attributeImports
     * @return array{0: string, 1: ?string} the expression, and a member class where the mapping names one
     */
    private function laravelDataInlineDiscriminatorCast(
        array $inlineDiscriminator,
        string $phpType,
        string $variable,
        string $fallback,
        string $namespace,
        array &$attributeImports,
    ): array {
        $unionDataClass = null;
        $tagAccess = sprintf('%s[%s]', $variable, $this->emission->phpStringLiteral($inlineDiscriminator['propertyName']));
        $arms = [];
        $besideMap = $this->parts->unionHasArrayMember($phpType);
        foreach ($inlineDiscriminator['mapping'] as $tagValue => $taggedClass) {
            $built = sprintf('%s::from(%s)', PhpEmission::shortClassName($taggedClass), $variable);
            // Beside a map the validator may have accepted the object as the map's while the member its tag names
            // refuses it (`{"kind": "Kitten", "meow": "x"}`): built only where the member's schema accepts it, else
            // held as sent. Built anyway, the constructor threw a TypeError on a valid body.
            if ($besideMap) {
                $built = sprintf('(%s ? %s : %s)', $this->laravelRules->laravelUnionMemberMatchCondition($taggedClass, $variable), $built, $variable);
            }
            $arms[] = sprintf('%s => %s', $this->emission->phpStringLiteral((string)$tagValue), $built);
            // Any member: what matters below is that the parameter takes the payload array.
            $unionDataClass = PhpEmission::shortClassName($taggedClass);
        }
        // Beside a map (`anyOf: [$ref PetOrText, $ref Tags]`, typed `Kitten|Hound|string|array`) an object whose tag
        // names no member is the map's, held as sent: thrown on, `{"a": 1}` was a 500 the validator had accepted.
        $arms[] = $besideMap
            ? sprintf('default => %s', $variable)
            : sprintf(
                'default => throw new %s(sprintf(\'Unknown %s "%%s".\', (string)(%s ?? \'\')))',
                $this->emission->libraryClassRef('InvalidArgumentException', $namespace, $attributeImports),
                str_replace('%', '%%', PhpEmission::escapeSingleQuoted($inlineDiscriminator['propertyName'])),
                $tagAccess,
            );
        $expression = sprintf(
            '%1$s ? match (%2$s ?? null) { %3$s } : (%4$s)',
            $this->laravelRules->laravelUnionClassesObjectCondition(phpType: $phpType, valueAccess: $variable),
            $tagAccess,
            implode(', ', $arms),
            $fallback,
        );

        return [$expression, $unionDataClass];
    }

    /**
     * The types a property the constructor assigns is declared and taken with: the property spelled so
     * laravel-data's own casts leave it alone, the parameter widened to what the payload carries.
     *
     * @param bool $casts whether the constructor assigns anything but the parameter itself
     * @param array<int, string> $attributeImports
     * @return array{0: string, 1: string} the property type, then the parameter type
     */
    private function laravelDataCastTypes(
        string $declaredType,
        bool $casts,
        ?string $enumItemClass,
        ?string $unionDataClass,
        ?string $morphBase,
        string $namespace,
        array &$attributeImports,
    ): array {
        $propertyType = $declaredType;
        $parameterType = $declaredType;
        if ($casts) {
            $unitEnumRef = $this->emission->libraryClassRef('UnitEnum', $namespace, $attributeImports);
            $morphableRef = $morphBase === null
                ? null
                : $this->emission->libraryClassRef('Spatie\LaravelData\Contracts\PropertyMorphableData', $namespace, $attributeImports);
            $propertyType = implode(separator: '|', array: array_unique(array_map(
                callback: fn(string $member): string => match (true) {
                    array_key_exists(PhpEmission::shortClassName($member), $this->view->enumSchemas()) => $unitEnumRef,
                    $morphableRef !== null && PhpEmission::shortClassName($member) === $morphBase => $morphableRef,
                    default => $member,
                },
                array: explode('|', $declaredType),
            )));
        }
        if ($casts && $enumItemClass === null) {
            $parameterType = $this->laravelDataWithEnumBackingTypes($declaredType);
        }
        // `mixed` already takes the array, and stands alone: `mixed|array` is a fatal error the moment PHP loads the
        // class — a discriminator over a union whose only member is `null` (5.4).
        if ($unionDataClass !== null && $parameterType !== 'mixed' && !in_array('array', explode('|', $parameterType), true)) {
            $parameterType .= '|array';
        }

        return [$propertyType, $parameterType];
    }

    /**
     * What the class needs to write an empty object as `{}`: the properties whose value is a nested
     * `Data` (`owl` => wire name), and those whose ITEMS are one (`array<Shape>`), for `transform()`;
     * and, where no property is always written, the refs for its own `toJson()` and `toResponse()`.
     *
     * @param array<int, SchemaProperty> $properties
     * @param array<int, string> $useStatements
     * @return array{writesNested: bool, nestedLiteral: string|null, itemsLiteral: string|null, shapesLiteral: string|null, rootMayBeEmpty: bool, stdClassRef: string, dataRef: string}
     */
    private function laravelDataEmptyObjectWrite(string $className, array $properties, string $namespace, array &$useStatements): array
    {
        $nested = [];
        $items = [];
        $shapes = [];
        $rootMayBeEmpty = true;
        foreach ($properties as $property) {
            if (($property['writeOnly'] ?? null) === true) {
                continue;
            }
            if ($this->unions->propertyIsRequiredOnInput($property)) {
                $rootMayBeEmpty = false;
            }
            $nestedClass = $this->unions->laravelDtoClass($property);
            $itemClass = $this->unions->laravelDtoItemClass($property);
            $heldShape = $this->laravelDataHeldValueShape(property: $property, className: $className);
            if (
                ($nestedClass !== null && !$this->unions->laravelIsEnumClass($nestedClass))
                || $this->unions->unionClassMembers($property['type']) !== []
                || $this->parts->unionClassBesideScalars($property['type']) !== null
            ) {
                $nested[$property['name']] = $property['openApiName'];
                // A union of a class and an object of no class (`A|array`): the value of that other branch is
                // the array it decoded to, whose own empty objects only the wire schema names.
                if ($heldShape !== null) {
                    $shapes[$property['openApiName']] = $heldShape;
                }

                continue;
            }
            if ($itemClass !== null && !$this->unions->laravelIsEnumClass($itemClass)) {
                $items[$property['name']] = $property['openApiName'];
            }
            // A map is held as a PHP array and transformed as one, so an empty map left as `[]`. A list of
            // `Data` is the items loop's already.
            $shape = $heldShape
                ?? $this->parts->emptyObjectWireShape(type: $property['type'], constraints: $property['constraints'] ?? []);
            if ($shape !== null && !($shape === 'list<object>' && array_key_exists($property['name'], $items))) {
                $shapes[$property['openApiName']] = $shape;
            }
        }

        // The empty-object writer and `toJson()` / `toResponse()` are the wire-format trait's.
        $anyEmpty = $nested !== [] || $items !== [];

        return [
            'writesNested' => $nested !== [] || $items !== [] || $shapes !== [],
            'nestedLiteral' => $nested === [] ? null : $this->interpreter->renderPhpArrayLiteral($nested, 2),
            'itemsLiteral' => $items === [] ? null : $this->interpreter->renderPhpArrayLiteral($items, 2),
            'shapesLiteral' => $shapes === [] ? null : $this->interpreter->renderPhpArrayLiteral($shapes, 2),
            'rootMayBeEmpty' => $rootMayBeEmpty,
            'stdClassRef' => $anyEmpty ? $this->emission->libraryClassRef('stdClass', $namespace, $useStatements) : 'stdClass',
            'dataRef' => $nested !== [] || $items !== []
                ? $this->emission->libraryClassRef('Spatie\LaravelData\Contracts\BaseData', $namespace, $useStatements)
                : 'BaseData',
        ];
    }

    /**
     * `@` and the wire name, for a property that may hold a container laravel-data built no `Data` for
     * (`DtoParts::holdsUntypedContainers()`) where the class carries its wire schema; null otherwise. The value is
     * written by that schema (`openApiEmptyObjects()`): each empty container `{}` where it says object, `[]`
     * where it says list, at any depth. The shape the PHP type spells guessed below what it names: a class
     * held two containers deep as the array it decoded to (`{"rows":[[{"tags":{}}]]}`), the value of a union
     * branch of no class, a `prefixItems` position, a `patternProperties` value — each went out `[]` for `{}`,
     * or the other way round. Only where the wire schema says something below the property
     * (`WireSchema::describesBelow()`): a free-form value is held as sent, and there is nothing to walk.
     *
     * @param SchemaProperty $property
     */
    private function laravelDataHeldValueShape(array $property, string $className): ?string
    {
        if (!$this->parts->holdsUntypedContainers($property['type']) || !$this->wire->describesBelow($className, $property['openApiName'])) {
            return null;
        }

        return '@' . $property['openApiName'];
    }

    /**
     * The properties `transform()` writes the date of itself, property name => wire name: `dates`, a
     * `format: date` beside an enum or another scalar, which has no transformer — it would be handed the
     * enum's case too — and went out as a date-time; `moments`, a `format: date-time`, whose transformer
     * format (ATOM) has no fraction, so `.123456` was dropped. Null when there is neither.
     *
     * @param array<int, SchemaProperty> $properties
     * @param array<int, string> $useStatements
     * @return array{datesLiteral: string|null, momentsLiteral: string|null, dateRef: string}|null
     */
    private function laravelDataTemporalWrite(array $properties, string $namespace, array &$useStatements): ?array
    {
        $dates = [];
        $moments = [];
        foreach ($properties as $property) {
            if (($property['writeOnly'] ?? null) === true) {
                continue;
            }
            $kind = $this->laravelDataTemporalWriteKind($property);
            if ($kind === 'date') {
                $dates[$property['name']] = $property['openApiName'];
            } elseif ($kind === 'date-time') {
                $moments[$property['name']] = $property['openApiName'];
            }
        }
        if ($dates === [] && $moments === []) {
            return null;
        }

        return [
            'datesLiteral' => $dates === [] ? null : $this->interpreter->renderPhpArrayLiteral($dates, 2),
            'momentsLiteral' => $moments === [] ? null : $this->interpreter->renderPhpArrayLiteral($moments, 2),
            'dateRef' => $this->emission->libraryClassRef('DateTimeInterface', $namespace, $useStatements),
        ];
    }

    /**
     * `date` for a date property its own transformer does not write (a union), `date-time` for every
     * date-time one; null for anything else — a plain date has its `Y-m-d` transformer already, and a
     * `oneOf` of a date and a date-time cannot tell which one it held.
     *
     * @param SchemaProperty $property
     */
    private function laravelDataTemporalWriteKind(array $property): ?string
    {
        $unionFormats = $property['unionTemporalFormats'] ?? [];
        $temporalUnion = $this->parts->isTemporalScalarUnion($property['type']) || $this->laravelRules->laravelStringEnumsBesideDate($property['type']) !== [];
        if ($temporalUnion) {
            return match ($unionFormats) {
                ['date'] => 'date',
                [], ['date-time'] => 'date-time',
                default => null,
            };
        }
        if (PhpEmission::shortClassName(ltrim($property['type'], '?')) !== 'DateTimeImmutable') {
            return null;
        }
        $temporalFormat = $property['temporalFormat'] ?? null;
        if (is_string($temporalFormat)) {
            return $temporalFormat === 'Y-m-d' ? null : 'date-time';
        }

        return $unionFormats === ['date-time'] ? 'date-time' : null;
    }

    /**
     * The constructor's half of a scalar union with an enum member: the type it declares, widened by the
     * enum's backing type where the union does not already carry it.
     *
     * laravel-data hands the constructor the payload value as it came, and the assignment picks the case
     * from it. `Hue|int` refused `"red"` before that could happen — a TypeError on a valid payload, a 500
     * — while `Hue|string|int` worked only because the document happened to list a string branch too.
     */
    private function laravelDataWithEnumBackingTypes(string $declaredType): string
    {
        $members = explode('|', $declaredType);
        $widened = [];
        foreach ($members as $member) {
            $widened[] = $member;
            $enumName = PhpEmission::shortClassName(ltrim($member, '?'));
            if (!array_key_exists($enumName, $this->view->enumSchemas())) {
                continue;
            }
            $backingType = $this->view->enumSchemas()[$enumName]['type'] === 'int' ? 'int' : 'string';
            if (!in_array($backingType, $members, true)) {
                $widened[] = $backingType;
            }
        }

        return implode('|', array_unique($widened));
    }

    /**
     * Whether a generated class is emitted as an INTERFACE in this mode: a `oneOf` / `anyOf` component
     * with no discriminator. A discriminated one is the abstract morph base `renderLaravelDataMorphBase()`
     * writes, a `Data` class like any other.
     */
    private function laravelDataIsUnionInterface(string $className): bool
    {
        $schema = $this->view->dtoSchemas()[$className] ?? null;

        return is_array($schema)
            && (array_key_exists('oneOf', $schema) || array_key_exists('anyOf', $schema))
            && !array_key_exists($className, $this->view->discriminatorSchemas())
            && !$this->propertyRules->laravelIsAllOfDiscriminatorBase($className);
    }

    /**
     * The one `Data` class of a union laravel-data leaves uncast: beside it another class (an enum, a
     * `DateTimeImmutable`) or a plain `array`. Beside scalars alone (`Shade|string`) laravel-data casts
     * the class member itself, and null is returned — unless that member is a union INTERFACE
     * (`Shape|string`, `Shape: {anyOf: [$ref Circle, $ref Square]}`), which it cannot cast: the payload
     * array reached the constructor as it came, a TypeError on every valid object.
     */
    private function laravelDataUnionClassToBuild(string $phpType): ?string
    {
        $dataClass = $this->parts->unionClassBesideScalars($phpType);
        if ($dataClass === null) {
            return null;
        }
        if ($this->laravelDataIsUnionInterface($dataClass) && $this->unions->laravelUnionComponentMembers($dataClass) !== []) {
            return $dataClass;
        }
        foreach ($this->unions->unionMembersBesideNull($phpType) as $member) {
            if (!in_array($member, ['string', 'int', 'float', 'bool'], true) && PhpEmission::shortClassName($member) !== $dataClass) {
                return $dataClass;
            }
        }

        return null;
    }

    /**
     * The discriminated morph base of a union beside members that are no `Data` (`Pet|string`,
     * `Pet|Hue`); null for anything else, a bare `Pet` included — there laravel-data's own morph walk
     * is what refuses an unmapped tag.
     *
     * @param SchemaProperty $property
     */
    private function laravelDataMorphBesideScalars(array $property): ?string
    {
        $target = $this->parts->unionClassBesideScalars($property['type']);

        return $target !== null && $this->unions->laravelDtoClass($property) === null && $this->laravelDataIsMorphBase($target)
            ? $target
            : null;
    }

    /**
     * The expression that builds `$className` from the array `$variable`: `from()` on a `Data` class, and
     * on a union interface — which has no `from()` — the first of its members whose own schema the value
     * matches, as the bare `$ref` to it is built. `Shape|Disc` called `Shape::from()`, an `Error` 500 on
     * every Shape the validator had accepted.
     */
    private function laravelDataBuildExpression(string $className, string $variable): string
    {
        $members = $this->laravelDataIsUnionInterface($className) ? $this->unions->laravelUnionComponentMembers($className) : [];
        if ($members === []) {
            return sprintf('%s::from(%s)', $className, $variable);
        }
        $lastMember = array_pop($members);
        $arms = [];
        foreach ($members as $member) {
            $arms[] = sprintf('%s => %s::from(%s)', $this->laravelRules->laravelUnionMemberMatchCondition($member, $variable), $member, $variable);
        }
        $arms[] = sprintf('default => %s::from(%s)', $lastMember, $variable);

        return sprintf('match (true) { %s }', implode(', ', $arms));
    }

    /**
     * Whether to take a nested-`Data` property away from laravel-data's OWN rule resolution.
     *
     * Emitting `rules()` stops its inferrers from guessing rules for a property, but it does not stop it
     * from treating a nested `Data` object or collection as one: it injects a `Closure` on `tags.*` that
     * resolves the nested class's rules again. Measured on a generated class, one missing nested key then
     * produced TWO messages for one mistake:
     *
     *     {"tags.0.id": ["validation.present"]}   <- laravel-data's injected nested resolution
     *     {"tags":      ["tags[0].id is required"]}   <- the emitted interpreter
     *
     * Same bug shape as the duplicate messages fixed in Laravel mode by
     * `laravelPruneRuleCoveredKeywords()`, arriving from the other side. `#[WithoutValidation]` is the
     * package's own escape hatch (`DataValidationRulesResolver` skips a property whose `validate` is
     * false), and it removes ONLY the injected resolution: the paths this generator emits are applied
     * afterwards as overwritten rules, so the verdict does not change — measured, and the parity suites
     * hold it.
     *
     * NOT applied when the target is a discriminated-union base. There the nested walk is also what adds
     * `EnsurePropertyMorphable`, which is why an unmapped discriminator value comes back as a 422 instead
     * of dying in the morph resolver — see `MorphDiscriminatorTest`. Except beside a scalar member
     * (`Pet|string`), where that walk is what dies: the interpreter judges the morph there.
     *
     * @param SchemaProperty $property
     */
    private function laravelDataSuppressesInferredNestedRules(array $property, ?string $itemClass): bool
    {
        // `Shade|string` as well: laravel-data takes the union for its class member and resolved the
        // class's rules on every value, so a valid string was refused for the object's `required`.
        $target = $itemClass ?? $this->unions->laravelDtoClass($property) ?? $this->parts->unionClassBesideScalars($property['type']);
        // `Olive|Teal` as well: laravel-data resolved the FIRST class's rules on every value, so a valid
        // Teal was refused for Olive's `required`. The emitted union interpreter judges the members.
        if (
            $target === null
            && (
                $this->unions->laravelUndiscriminatedUnionClasses($property) !== []
                || $this->laravelRules->laravelInlineDiscriminator($property) !== null
                || $this->unions->laravelDiscriminatedBranchBesideValues($property) !== null
            )
        ) {
            return true;
        }
        if ($target === null) {
            return false;
        }
        // `Pet|string`: beside a member that is no `Data`, laravel-data's walk resolved the morph on
        // every value, and `DataMorphClassResolver` died on the string — a TypeError 500 on a valid
        // `"s"` and on an invalid `5` alike. The emitted interpreter checks the morph there instead,
        // the discriminator included.
        if ($itemClass === null && $this->laravelDataMorphBesideScalars($property) !== null) {
            return true;
        }

        return !array_key_exists($target, $this->view->discriminatorSchemas())
            || !$this->laravelRules->laravelDiscriminatorBaseIsInterface($target);
    }

    /**
     * The property type, with `null` and `Optional` as INDEPENDENT facts.
     *
     * This is the whole reason the mode is attractive. In every other mode an optional property has to
     * be declared nullable, because "absent" needs some inhabitable value — and Laravel mode then
     * emitted a `nullable` rule to match, which accepted an explicit null the schema never allowed
     * (fixed 2026-08-11). Here absence has its own type, so `nullable` follows the schema alone.
     *
     * Returns the type and whether presence is observable, which is not the same as "optional": a
     * free-form `mixed` property cannot join a union at all.
     *
     * @return array{0: string, 1: bool}
     */
    private function laravelDataDeclaredType(
        string $phpType,
        bool $required,
        bool $nullable,
        string $optionalRef = 'Optional',
    ): array {
        // `?T` cannot appear in a union, so nullability is always spelled out as a member. The `?` is
        // stripped and DISCARDED: upstream marks every optional property's type nullable because the
        // other modes need somewhere to put "absent", and reading it back here would put `null` on
        // properties the schema never allowed it on. `$nullable` — which follows the document — is the
        // only source, and it is the same one the rule builder reads for its `nullable` rule.
        $base = ltrim($phpType, '?');

        if ($base === self::LARAVEL_DATA_UNTYPED) {
            return [self::LARAVEL_DATA_UNTYPED, false];
        }

        // The base may already be a union (a scalar `oneOf`), and may already carry `null`.
        $members = explode('|', $base);
        if ($nullable && !in_array('null', $members, true)) {
            $members[] = 'null';
        }
        if (!$required) {
            $members[] = $optionalRef;
        }

        return [implode('|', $members), !$required];
    }

    /**
     * A temporal property needs its schema's format on BOTH sides: the cast parses the incoming string,
     * the transformer writes the outgoing one. Without the cast a `format: date` payload fails to parse
     * at all — laravel-data's default is `config('data.date_format')`, which is `DATE_ATOM`.
     *
     * Only `date` is pinned. A `date-time` keeps laravel-data's ATOM default, which is what the other
     * modes emit too for a value with no sub-second part; where the payload carries microseconds the
     * modes diverge, and that is declared in the normalization parity suite rather than papered over
     * here — a single format string cannot express "keep the precision the payload had".
     *
     * Each entry carries EVERY import its source needs — the attribute class as well as the class named
     * in its argument. Missing the attribute's own import is not a syntax error and not a crash: PHP
     * resolves `#[WithCast]` against the DTO's namespace, and laravel-data skips an attribute whose class
     * does not exist (`if (! class_exists(...)) continue`). The property then silently fell back to the
     * global ATOM cast, and only driving a generated class through the real package showed it.
     *
     * @param SchemaProperty $property
     * @return array<int, array{source: string, imports: array<int, string>}>
     */
    private function laravelDataTemporalAttributes(array $property, string $namespace): array
    {
        // A date beside a non-string scalar — `int|DateTimeImmutable` — is cast only when a string
        // arrives (see `pipeline()`), and then with the formats its branches name: the global ATOM cast
        // refused a `format: date` branch's `2018-06-18` after the rule had accepted it.
        $temporalUnion = $this->parts->isTemporalScalarUnion($property['type']) || $this->laravelRules->laravelStringEnumsBesideDate($property['type']) !== [];
        if (PhpEmission::shortClassName(ltrim($property['type'], '?')) !== 'DateTimeImmutable' && !$temporalUnion) {
            return [];
        }

        // `!` zeroes what the format does not name: without it `createFromFormat()` fills in the CURRENT time
        // of day, and `2022-01-01` became 2022-01-01T13:43:14 where every other mode reads midnight — an
        // interval filter then dropped the rows dated exactly on its bound. The cast formats a mutable
        // `DateTime` value with the same pattern before parsing it, which `!` cannot round-trip, so the plain
        // pattern stays behind it for that path alone.
        $dateCastFormats = ["'!Y-m-d'", "'Y-m-d'"];
        // The same patterns every other mode accepts (`GeneratedDtoInterface::DATE_TIME_FORMATS`, and the
        // `date_format:` rule this same schema emits). laravel-data's default is the single
        // `config('data.date_format')`, which cannot parse a value carrying microseconds — a payload its own
        // rule had just accepted then died in the cast with `CannotCastDate`.
        //
        // Both offset letters, to stay identical to the rule beside it. The cast only PARSES, where `P`
        // already reads `Z`, so this half was never wrong on its own — but a cast list and a rule list that
        // disagree is exactly how the `Z` refusal survived unnoticed.
        $dateTimeCastFormats = [
            "'Y-m-d\\TH:i:sP'",
            "'Y-m-d\\TH:i:s.uP'",
            "'Y-m-d\\TH:i:sp'",
            "'Y-m-d\\TH:i:s.up'",
            "'Y-m-d H:i:s'",
            "'Y-m-d\\TH:i:s'",
        ];

        $temporalFormat = $property['temporalFormat'] ?? null;
        if ($temporalUnion) {
            $unionFormats = $property['unionTemporalFormats'] ?? [];
            $castFormats = [
                ...(in_array('date', $unionFormats, true) ? $dateCastFormats : []),
                ...($unionFormats === [] || in_array('date-time', $unionFormats, true) ? $dateTimeCastFormats : []),
            ];
            // The transformer below writes any value it is handed as a date, a `true` included.
            $temporalFormat = null;
        } elseif (count($property['unionTemporalFormats'] ?? []) > 1) {
            // Branches naming both formats, one of them inside an `allOf` the property took its own format
            // from: cast with the date-time patterns alone, a valid `1999-12-31` crashed in `CannotCastDate`
            // (5.3.4). The cast takes the first pattern that parses, and a date never parses as a date-time.
            $castFormats = [...$dateCastFormats, ...$dateTimeCastFormats];
        } elseif (is_string($temporalFormat)) {
            $castFormats = $temporalFormat === 'Y-m-d' ? $dateCastFormats : $dateTimeCastFormats;
        } elseif (($property['unionTemporalFormats'] ?? []) === ['date']) {
            // `anyOf: [{format: date}]`, or the 3.1 nullable spelling `anyOf: [{format: date}, {type: null}]`:
            // the global ATOM cast refused `2018-06-18` after the rule had accepted it — a 500. Written back
            // as a date too, as the other modes write it.
            $castFormats = $dateCastFormats;
            $temporalFormat = 'Y-m-d';
        } elseif (($property['unionTemporalFormats'] ?? []) === ['date-time']) {
            // `anyOf: [{format: date-time}]` and its 3.1 nullable spelling: the global ATOM cast took it, and
            // a fraction, a space separator or no offset — all accepted by the rule — crashed the cast with
            // `CannotCastDate`. Cast as the plain date-time property is; written back as ATOM like it.
            $castFormats = $dateTimeCastFormats;
        } elseif ($this->parts->isDateOrDateTimeUnion($property['constraints'] ?? [])) {
            // A `oneOf` of a `format: date` and a `format: date-time` string: both shapes are this one
            // property, and the global ATOM cast refused `2026-12-01` after its own rule had accepted it.
            // The cast takes the first pattern that parses, and a date never parses as a date-time.
            $castFormats = [...$dateCastFormats, ...$dateTimeCastFormats];
        } else {
            return [];
        }

        $castImports = [];
        $withCastRef = $this->emission->libraryClassRef('Spatie\LaravelData\Attributes\WithCast', $namespace, $castImports);
        $castRef = $this->emission->libraryClassRef(
            fqcn: 'Spatie\LaravelData\Casts\DateTimeInterfaceCast',
            namespace: $namespace,
            useStatements: $castImports,
        );

        $attributes = [
            [
                'source' => sprintf(
                    '#[%s(%s::class, format: [%s])]',
                    $withCastRef,
                    $castRef,
                    implode(', ', $castFormats),
                ),
                'imports' => $castImports,
            ],
        ];

        // Output format: a date is pinned, a date-time keeps laravel-data's ATOM default. A single format
        // string cannot say "keep the sub-second precision the payload carried", which is what the other
        // modes do — the difference is declared in the normalization parity suite.
        if ($temporalFormat === 'Y-m-d') {
            $transformerImports = [];
            $withTransformerRef = $this->emission->libraryClassRef(
                fqcn: 'Spatie\LaravelData\Attributes\WithTransformer',
                namespace: $namespace,
                useStatements: $transformerImports,
            );
            $transformerRef = $this->emission->libraryClassRef(
                fqcn: 'Spatie\LaravelData\Transformers\DateTimeInterfaceTransformer',
                namespace: $namespace,
                useStatements: $transformerImports,
            );

            $attributes[] = [
                'source' => sprintf(
                    "#[%s(%s::class, format: 'Y-m-d')]",
                    $withTransformerRef,
                    $transformerRef,
                ),
                'imports' => $transformerImports,
            ];
        }

        return $attributes;
    }

    /**
     * The wire-format trait of this mode, one copy per namespace — see `renderGeneratedTraitFile()`.
     */
    private function renderLaravelDataWireFormatTrait(string $namespace): string
    {
        return $this->interpreter->renderGeneratedTraitFile(
            namespace: $namespace,
            traitName: $this->interpreter->wireFormatTraitName(),
            purpose: ' * How the laravel-data DTOs meet the wire: an empty object written as `{}` (`transform()`,'
                . "\n * `toJson()`, `toResponse()`), and the raw request body and decoded data their raw-shape"
                . "\n * checks read; and the blank-string rule every rule list is wrapped in.",
            body: rtrim($this->emission->renderTwig('trait.laravel.shared-helpers.php.twig', [])) . "\n\n" . rtrim($this->emission->renderTwig('trait.laravel-data.wire-format.php.twig', [])),
        );
    }
}
