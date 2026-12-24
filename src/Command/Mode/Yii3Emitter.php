<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Command\Mode;

use LogicException;
use OpenapiPhpDtoGenerator\Command\Emit\DtoParts;
use OpenapiPhpDtoGenerator\Command\Emit\InlineBranchFolds;
use OpenapiPhpDtoGenerator\Command\Emit\InterpreterConstraintFilter;
use OpenapiPhpDtoGenerator\Command\Emit\PhpEmission;
use OpenapiPhpDtoGenerator\Command\Emit\SchemaInterpreterRenderer;
use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Command\Generation\RenderedClass;
use OpenapiPhpDtoGenerator\Command\Generation\SchemaRegistryView;
use OpenapiPhpDtoGenerator\Command\Schema\ConstraintExtractor;
use OpenapiPhpDtoGenerator\Command\Schema\InheritanceModel;
use OpenapiPhpDtoGenerator\Command\Schema\NestedContainerValidation;
use OpenapiPhpDtoGenerator\Command\Schema\PropertyDetails;
use OpenapiPhpDtoGenerator\Command\Schema\ReservedMemberNames;
use OpenapiPhpDtoGenerator\Command\Schema\SchemaPlacement;
use OpenapiPhpDtoGenerator\Command\Schema\SchemaRegistryReads;
use OpenapiPhpDtoGenerator\Command\Schema\SchemaShapes;
use OpenapiPhpDtoGenerator\Command\Schema\TypeResolver;
use OpenapiPhpDtoGenerator\Command\Schema\UnionModel;
use OpenapiPhpDtoGenerator\Command\Schema\WireSchema;
use OpenapiPhpDtoGenerator\Schema\SchemaClassifier;

/**
 * yii3-mode emitter: one `yiisoft/input-http` input class per schema, decorated with
 * `yiisoft/validator` attributes and hydrated by `yiisoft/hydrator`.
 *
 *     final class UpdatePostInput extends AbstractInput { … }   // action type-hints it; it is populated
 *     $input->getValidationResult();                            // …and the ACTION reads the verdict
 *
 * The second line is the honest difference from every other framework mode. Symfony, Laravel and
 * laravel-data all turn a failed validation into a 422 before the action body runs; Yii3 hydrates
 * automatically but reports through `ValidatedInputInterface::getValidationResult()`, so turning a
 * failure into a response stays application code. The emitted class cannot close that gap.
 *
 * Four facts were measured against the real packages before any of this was written, and each one
 * decided a shape rather than a detail:
 *
 * - `#[Callback]` is `TARGET_CLASS` and fires ONCE per object with the DTO itself as its value, so the
 *   interpreter uses the SYMFONY packaging (one entry point per object, paths set by the callback)
 *   rather than the Laravel one. `Result::addError($message, $parameters, $valuePath)` sets nested
 *   paths, which is the `atPath()` equivalent.
 * - a bare `#[Nested]` cascades into the nested class's own attributes, so recursive schemas need no
 *   repeated rule set — the single most expensive thing in Laravel mode does not exist here.
 * - the hydrator reports NOTHING about which keys the payload carried (`hydrate`/`create` is its whole
 *   public API), so presence tracking is emitted bookkeeping, the Laravel way, not laravel-data's
 *   `Optional`.
 * - `#[FromBody]`/`#[FromQuery]` are class-level only, there is no `#[FromRoute]`, and per-property
 *   sources are `#[Body]`, `#[Query]`, `#[Request]` (request attributes — where routers put path
 *   parameters) and `#[UploadedFiles]`. There is no header or cookie attribute at all, which is why
 *   those two OpenAPI sources are unsupported in this mode.
 *
 * Made per run with the run's config, state and services (`DtoGenerator::beginRun()`).
 *
 * Its private helpers sit beside it and are made in its constructor, each asked by this emitter (and the
 * helpers after it) only: `Yii3FileScope` (how the file being rendered spells framework classes),
 * `Yii3HeldTypes` (what a property's PHP type holds), `Yii3Traits` (the two generated traits),
 * `Yii3NativeRules` (the native validator attributes, and what they leave to the interpreter) and
 * `Yii3InterpreterSchema` (the constraints the interpreter callback is handed).
 *
 * @phpstan-import-type SchemaProperty from GenerateDtoCommand
 *
 * @internal
 */
final class Yii3Emitter implements ModeEmitter
{
    /** Base class every emitted input extends; carries `ValidatedInputTrait`. */
    private const string YII3_ABSTRACT_INPUT = 'Yiisoft\Input\Http\AbstractInput';

    /**
     * What a free-form (`mixed`) property is spelled as.
     *
     * `mixed` itself cannot be used: `yiisoft/hydrator` leaves such a property uninitialised and drops
     * the value. The union is the same set written out, and it hydrates.
     */
    private const string YII3_FREE_FORM_UNION = 'string|int|float|bool|array|null';

    /** How the file being rendered spells framework classes; shared with the helpers below. */
    private readonly Yii3FileScope $scope;

    private readonly Yii3HeldTypes $heldTypes;

    private readonly Yii3Traits $traits;

    private readonly Yii3NativeRules $nativeRules;

    private readonly Yii3InterpreterSchema $interpreterSchema;

    private readonly InlineBranchFolds $branchFolds;

    public function __construct(
        private readonly SchemaRegistryView $view,
        private readonly SchemaPlacement $placement,
        private readonly PhpEmission $emission,
        private readonly SchemaShapes $shapes,
        SchemaRegistryReads $registry,
        private readonly InheritanceModel $inheritance,
        private readonly UnionModel $unions,
        NestedContainerValidation $nested,
        private readonly ConstraintExtractor $constraints,
        private readonly PropertyDetails $details,
        TypeResolver $types,
        SchemaClassifier $schemaClassifier,
        private readonly SchemaInterpreterRenderer $interpreter,
        private readonly InterpreterConstraintFilter $constraintFilter,
        private readonly WireSchema $wire,
        private readonly DtoParts $parts,
    ) {
        $this->scope = new Yii3FileScope(emission: $emission);
        $this->heldTypes = new Yii3HeldTypes(view: $view, inheritance: $inheritance, unions: $unions, parts: $parts);
        $this->traits = new Yii3Traits(emission: $emission, interpreter: $interpreter, scope: $this->scope);
        $this->nativeRules = new Yii3NativeRules(
            view: $view,
            emission: $emission,
            shapes: $shapes,
            references: $registry,
            unions: $unions,
            nested: $nested,
            types: $types,
            schemaClassifier: $schemaClassifier,
            interpreter: $interpreter,
            constraintFilter: $constraintFilter,
            parts: $parts,
            scope: $this->scope,
            heldTypes: $this->heldTypes,
        );
        $this->branchFolds = new InlineBranchFolds(view: $view);
        $this->interpreterSchema = new Yii3InterpreterSchema(
            view: $view,
            shapes: $shapes,
            registry: $registry,
            unions: $unions,
            nested: $nested,
            constraints: $constraints,
            schemaClassifier: $schemaClassifier,
            constraintFilter: $constraintFilter,
            parts: $parts,
            heldTypes: $this->heldTypes,
            nativeRules: $this->nativeRules,
        );
    }

    /** The model's own answer: the interpreter reads the branch as the model spells it. */
    public function unionRefBranchChecks(string $ref, string $qualifiedBranchClass, ?array $definition): ?array
    {
        return null;
    }

    public function beginRendering(): void
    {
    }

    public function renderDto(string $namespace, string $className, array $schemaMetadata): RenderedClass
    {
        // Flattened for the same reason as Symfony: the hydrator populates ONE constructor, so an
        // inherited property that never reaches it would never be hydrated.
        $properties = $this->parts->flattenedProperties($className, $schemaMetadata['properties']);
        $rendered = $this->interpreter->recordingTraitUses(fn(): string => $this->renderYii3DtoClass(
            namespace: $namespace,
            className: $className,
            properties: $properties,
            unionTypes: $schemaMetadata['unionTypes'],
            discriminator: $schemaMetadata['discriminator'] ?? null,
            extends: $schemaMetadata['extends'],
            isAbstract: $schemaMetadata['abstract'] ?? false,
        ));

        return new RenderedClass(
            code: $rendered['code'],
            traits: $rendered['traits'],
            warnings: $this->yii3GetterRenameWarnings(className: $className, properties: $properties),
        );
    }

    public function companions(string $namespace, string $className): array
    {
        return [];
    }

    public function renderTrait(string $traitName, string $namespace): string
    {
        return match ($traitName) {
            $this->interpreter->wireFormatTraitName() => $this->traits->renderWireFormatTrait($namespace),
            SchemaInterpreterRenderer::WIRE_VALIDATOR_NAME => $this->interpreter->renderWireValidatorFile($namespace),
            default => $this->traits->renderValidationTrait(namespace: $namespace, traitName: $traitName),
        };
    }

    public function endRendering(): array
    {
        return $this->interpreter->wireRecipeWarnings(
            keywordsByClass: $this->wire->keyKeywordsOfJsonBodies(),
            buildsFirst: 'the hydrator',
            recipe: 'README.yii3.md, "Judging the body as the client sent it"',
        );
    }

    /**
     * Renders one schema as a Yii3 input class.
     *
     * @param array<int, SchemaProperty> $properties
     * @param array<string> $unionTypes
     * @param array{propertyName: string, mapping: array<array-key, string>}|null $discriminator
     */
    private function renderYii3DtoClass(
        string $namespace,
        string $className,
        array $properties,
        array $unionTypes,
        ?array $discriminator = null,
        ?string $extends = null,
        bool $isAbstract = false,
    ): string {
        $this->scope->enterClass(namespace: $namespace, owner: $className);

        // Same reasoning as the other attribute modes: a oneOf/anyOf schema is a TYPE, not a data
        // class, so it becomes an interface its members implement.
        // The allOf pattern too: a variant `allOf`s the base, and flattened it cannot extend it. As a class
        // of its own the base was unrelated to every variant, so a property typed by it could hold none.
        if ($unionTypes !== [] || ($isAbstract && $discriminator !== null) || $this->parts->isAllOfDiscriminatorBase($className)) {
            if ($this->constraints->holdsItsOwnFold($className)) {
                throw new LogicException(sprintf('Union branches point at the fold of %s, which is written as an interface and holds none.', $className));
            }

            return $this->renderYii3UnionInterface(
                namespace: $namespace,
                className: $className,
                unionTypes: $unionTypes,
                discriminator: $discriminator,
            );
        }

        // Declared in the order the schema lists them, which is the order `getData()` writes the keys
        // in. They arrived required-first, and `{success, message, payload}` came out
        // `{success, payload, message}`, where every other mode keeps the schema's order.
        $properties = $this->parts->inSchemaOrder($className, $properties);

        $useStatements = [self::YII3_ABSTRACT_INPUT];
        $ruleImports = [];
        $sourceImports = [];

        $parameters = [];
        foreach ($properties as $property) {
            $parameters[] = $this->renderYii3Parameter(
                property: $property,
                namespace: $namespace,
                ruleImports: $ruleImports,
                sourceImports: $sourceImports,
                useStatements: $useStatements,
            );
        }

        $renamedGetters = $this->yii3GettersRenamedOffClassMethods(array_column($parameters, 'getter'));
        foreach ($parameters as $index => $parameter) {
            $parameters[$index]['getter'] = $renamedGetters[$index] ?? $parameter['getter'];
        }

        $interpreter = $this->renderYii3InterpreterBlock(
            className: $className,
            constraints: $this->interpreterSchema->pruneReadOnlyFromRequired(
                constraints: $this->parts->withUnevaluatedPropertiesEvaluated(
                    constraints: $this->interpreterSchema->interpreterConstraintsOf($className, $properties),
                    className: $className,
                ),
                properties: $properties,
            ),
        );

        // ALWAYS emitted: the payload view the interpreter reads, `getData()` writes from and an enclosing
        // DTO's callback reads a nested one through. A class of no properties as well: `getData()` called
        // it all the same, and an object composed of nothing the class could hold died on the undefined
        // method — a 500.
        $payloadReads = $this->renderYii3PayloadReadsConstant($parameters)
            . $this->renderYii3ReceivedUndeclared(className: $className, parameters: $parameters, ruleImports: $ruleImports);

        $classAttributes = $this->yii3ClassAttributes(
            className: $className,
            properties: $properties,
            sourceImports: $sourceImports,
            entersInterpreter: $interpreter['entered'],
            entryMethod: $interpreter['entry'],
        );

        $implements = $this->yii3ImplementedInterfaces(
            namespace: $namespace,
            className: $className,
            extends: $extends,
            useStatements: $useStatements,
        );
        // `new stdClass()` is the "not passed" marker of a constructor argument that may be null.
        foreach ($parameters as $parameter) {
            if ($parameter['constructorMarkerType'] !== null || $parameter['createMarker']) {
                $useStatements[] = 'stdClass';
                break;
            }
        }

        // Every DECISION is above this line; what follows is the shape of the file, and the shape
        // lives in the template — the same border the other four modes draw. It was the odd one out
        // for a while, and a `$lines[]` builder hides in a diff what a template shows: both
        // container-plus-type bugs in Laravel mode were found by READING a golden snapshot, and the
        // one that sat in this mode (a dead `#[ToDateTime]` on a container) was not.
        ['temporalParams' => $temporalParams, 'shapedParams' => $shapedParams] = $this->yii3TemplateParameterGroups($parameters);

        $listShapeBlock = $this->yii3ListShapeMethod($parameters, $ruleImports);

        return $this->emission->renderPhpTemplate(templateName: 'dto.yii3.php.twig', context: [
            'namespace' => $namespace,
            'className' => $className,
            'classDeprecated' => $this->view->deprecatedByClass()[$className] ?? false,
            'sourceEndpoint' => $this->view->endpointByClass()[$className] ?? null,
            'parameterSummary' => $this->view->parameterSummaryByClass()[$className] ?? null,
            'sourceSpecLink' => $this->placement->resolveSpecLink($className),
            'sourceRelated' => $this->view->relatedByClass()[$className] ?? null,
            'imports' => $this->yii3SortedImports($useStatements, $ruleImports, $sourceImports),
            'classAttributes' => $classAttributes,
            'libAbstractInput' => $this->scope->lib('AbstractInput'),
            'implements' => $implements,
            'redeclaresUnionMemberList' => $this->parts->redeclaresUnionMemberList($className),
            'params' => $parameters,
            'temporalParams' => $temporalParams,
            'shapedParams' => $shapedParams,
            'interpreterTraitUse' => $this->interpreter->generatedTraitUses(interpreterConstants: $interpreter['consts'], usesWireFormat: true),
            'interpreterConstsBlock' => $interpreter['entered'] ? rtrim($interpreter['consts'], "\n") : '',
            'wireValidationBlock' => $this->wire->judgesTheJsonBodyOf($className)
                ? $this->interpreter->wireValidationMembers(wireSchema: $this->wire->of($className), isRequestBody: $this->wire->isJsonRequestBody($className))
                : '',
            'payloadReadsBlock' => $payloadReads,
            'listShapeBlock' => $listShapeBlock,
            'libStdClass' => $this->scope->lib('stdClass', 'stdClass'),
            // Only the class branch of the template; the interface branch is entered above.
            'unionMembers' => null,
            'discriminatorProperty' => null,
        ]);
    }

    /**
     * The getters whose name a method of the class already has, by position, under the name they take.
     *
     * @param array<int, string> $getters
     * @return array<int, string>
     */
    private function yii3GettersRenamedOffClassMethods(array $getters): array
    {
        // A getter named like a method the class already has is a fatal at load time: a property `data`
        // gave `getData(): ?string` beside `DataSetInterface::getData()`, and the whole class failed with
        // "Cannot redeclare". Such a getter takes a `Value` suffix, repeated until the name is free.
        // PHP method names ignore case: `propertyvalue` gives `getPropertyvalue()`, which IS
        // `getPropertyValue()`, so every name is compared lower-cased.
        $classMethods = array_map(strtolower(...), self::yii3ClassMethodGetters());
        $takenGetters = $classMethods;
        foreach ($getters as $getter) {
            $takenGetters[] = strtolower($getter);
        }
        $renamed = [];
        foreach ($getters as $index => $getter) {
            if (!in_array(strtolower($getter), $classMethods, true)) {
                continue;
            }
            while (in_array(strtolower($getter), $takenGetters, true)) {
                $getter .= 'Value';
            }
            $takenGetters[] = strtolower($getter);
            $renamed[$index] = $getter;
        }

        return $renamed;
    }

    /**
     * The methods of the class a property's getter can be spelled like (`getData()` for `data`).
     *
     * @return list<string>
     */
    private static function yii3ClassMethodGetters(): array
    {
        return array_values(array_filter(
            array: ReservedMemberNames::METHODS[GenerateDtoCommand::ATTRIBUTE_MODE_YII3],
            callback: static fn(string $method): bool => str_starts_with($method, 'get'),
        ));
    }

    /**
     * One warning per getter `yii3GettersRenamedOffClassMethods()` renames: the public property keeps its
     * name, the getter does not.
     *
     * @param array<int, SchemaProperty> $properties
     * @return list<string>
     */
    private function yii3GetterRenameWarnings(string $className, array $properties): array
    {
        $warnings = [];
        $getters = array_map(static fn(array $property): string => 'get' . ucfirst($property['name']), $properties);
        foreach ($this->yii3GettersRenamedOffClassMethods($getters) as $index => $getter) {
            $warnings[] = sprintf(
                '%s: the getter of property "%s" is generated as %s(): %s() is a method of the class. '
                . 'The property $%s and the wire name keep the document\'s name.',
                $className,
                $properties[$index]['openApiName'],
                $getter,
                $getters[$index],
                $properties[$index]['name'],
            );
        }

        return $warnings;
    }

    /**
     * The interfaces an input class implements, importing each.
     *
     * @param array<int, string> $useStatements
     * @return array<int, string>
     */
    private function yii3ImplementedInterfaces(string $namespace, string $className, ?string $extends, array &$useStatements): array
    {
        // Computed BEFORE the imports are written: without this the union interface is emitted and
        // nothing implements it, so a property typed by the union could never hold a branch.
        $implements = [];
        foreach ($this->parts->implementedUnionInterfaces($className, $extends) as $unionInterface) {
            $this->emission->appendImportForClass($useStatements, $unionInterface, $namespace, $className);
            $implements[] = $this->emission->formatClassNameForNamespace($unionInterface, $namespace);
        }

        // The framework's own contracts, and they are what make presence idiomatic: `hasProperty()`
        // feeds the validator's `$isPropertyMissing` and `getPropertyValue()` answers null for a key
        // the payload never carried, so the framework's own empty conditions work and no invented
        // one is needed. `RulesProviderInterface` is REQUIRED alongside it — measured: with a
        // data set provided, `ObjectDataSet::getRules()` returns early and attribute parsing is
        // "skipped intentionally", so a class implementing only `DataSetInterface` validates NOTHING
        // (a missing required property was accepted). `getRules()` re-exposes the attributes, so the
        // class still reads as attribute-driven.
        // The data-set methods themselves are the wire-format trait's (`renderWireFormatTrait()`).
        $useStatements[] = 'Yiisoft\Validator\DataSetInterface';
        $useStatements[] = 'Yiisoft\Validator\RulesProviderInterface';
        $implements[] = $this->scope->lib('DataSetInterface');
        $implements[] = $this->scope->lib('RulesProviderInterface');
        // `json_encode()` of a list holding these wrote the PHP objects — a date as
        // `{"date": …, "timezone_type": 3}`, an enum as `{}` — where every other mode writes the wire form.
        $useStatements[] = 'JsonSerializable';
        $implements[] = $this->scope->lib('JsonSerializable');

        return $implements;
    }

    /**
     * The parameters the template writes a date conversion for, and those it writes an empty object for.
     *
     * @param array<int, array{temporalFormat: string|null, propertyType: string, wireShape: string|null}> $parameters
     * @return array{temporalParams: array<int, array<string, mixed>>, shapedParams: array<int, array<string, mixed>>}
     */
    private function yii3TemplateParameterGroups(array $parameters): array
    {
        $temporalParams = [];
        $shapedParams = [];
        foreach ($parameters as $parameter) {
            if ($parameter['temporalFormat'] !== null) {
                $temporalParams[] = $parameter;
            }
            // A property held as a generated class writes `{}` for itself already (`openApiWireValue()`).
            $heldAsClass = $this->heldTypes->isGeneratedDtoType(ltrim($parameter['propertyType'], '?'));
            if ($parameter['wireShape'] !== null && !$heldAsClass) {
                $shapedParams[] = $parameter;
            }
        }

        return ['temporalParams' => $temporalParams, 'shapedParams' => $shapedParams];
    }

    /**
     * The checks behind the raw `Callback` rules — of a list of objects, and of a numeric union
     * member's `multipleOf` — or an empty string when no property calls one. Public and static: the
     * hydrator runs the rule outside the object, so the callback is the class method itself.
     *
     * @param array<int, array{attributes: array<int, string>}> $parameters
     * @param array<int, string> $ruleImports
     */
    private function yii3ListShapeMethod(array $parameters, array &$ruleImports): string
    {
        // The fixed checks — list shape, object item, JSON number, integer range, parameter list — and
        // the exact-multiple helper are the wire-format trait's; only a divisor's own check is the class's.
        $divisors = [];
        foreach ($parameters as $parameter) {
            foreach ($parameter['attributes'] as $attribute) {
                preg_match_all("/'" . Yii3Traits::MULTIPLE_OF_METHOD . "([0-9A-Za-z]+)'/", $attribute, $matches);
                // A list, not a map by name: the name `5` would become an integer key.
                foreach ($matches[1] as $spelledDivisor) {
                    if (!in_array($spelledDivisor, $divisors, true)) {
                        $divisors[] = $spelledDivisor;
                    }
                }
            }
        }
        if ($divisors === []) {
            return '';
        }
        $ruleImports[] = 'Yiisoft\Validator\Result';
        $ruleImports[] = 'Yiisoft\Validator\ValidationContext';
        $blocks = [];
        foreach ($divisors as $spelledDivisor) {
            $blocks[] = $this->traits->multipleOfMethodBody(
                spelledDivisor: $spelledDivisor,
                divisor: strtr($spelledDivisor, array_flip(Yii3Traits::MULTIPLE_OF_NAME_SPELLING)),
            );
        }

        return implode("\n\n", $blocks);
    }

    /**
     * `string|float` widened to `string|int|float`. `PhpNativeTypeCaster` keeps a value only where a
     * member is its exact type, and otherwise casts it to the FIRST member that takes it — and PHP lists
     * `string` before `float`. A JSON integer is no float, so `5` became `"5"`: a `oneOf` of
     * `{type: string, minLength: 3}` and `{type: number}` refused it as a short string, and
     * `anyOf: [{type: number, enum: [5]}, {type: string}]` accepted `6` as the string `"6"`. With `int`
     * declared the integer is kept as it came.
     */
    private function yii3IntegerKeptBesideFloatAndString(string $type): string
    {
        $members = explode('|', $type);
        if (!in_array('float', $members, true) || !in_array('string', $members, true) || in_array('int', $members, true)) {
            return $type;
        }

        $widened = [];
        foreach ($members as $member) {
            if ($member === 'float') {
                $widened[] = 'int';
            }
            $widened[] = $member;
        }

        return implode('|', $widened);
    }

    /**
     * One constructor parameter: its source attribute, its validation attributes and its declaration.
     *
     * @param SchemaProperty $property
     * @param array<int, string> $ruleImports
     * @param array<int, string> $sourceImports
     * @param array<int, string> $useStatements
     * @return array{attributes: array<int, string>, declaration: string, docType: string|null,
     *     tracksPresence: bool, propertyType: string, name: string, openApiName: string,
     *     getter: string, getterType: string, payloadRead: string|null, getterValue: string,
     *     getterDocType: string|null, default: string|null, createType: string, createValue: string,
     *     createDocType: string|null, createMarker: bool, createMarkerType: string|null,
     *     constructorMarkerType: string|null,
     *     providedGetter: string, writeOnly: bool, temporalFormat: string|null, wireShape: string|null}
     */
    private function renderYii3Parameter(
        array $property,
        string $namespace,
        array &$ruleImports,
        array &$sourceImports,
        array &$useStatements,
    ): array {
        $property['type'] = $this->yii3IntegerKeptBesideFloatAndString($property['type']);
        $attributes = $this->yii3ParameterAttributes($property, $ruleImports, $sourceImports);
        $types = $this->yii3ParameterTypes(
            property: $property,
            namespace: $namespace,
            attributes: $attributes,
            sourceImports: $sourceImports,
            useStatements: $useStatements,
        );
        $wireBoolean = $types['wireBoolean'];
        $propertyType = $types['propertyType'];
        $accessors = $this->yii3ParameterAccessors(property: $property, namespace: $namespace, types: $types);
        $getterValue = $accessors['getterValue'];

        $payloadRead = $this->yii3PayloadReadName($property, $wireBoolean, $accessors['itemRead']);

        $createType = $wireBoolean ? ($types['nullable'] ? '?bool' : 'bool') : $accessors['enumPropertyType'];
        $markers = $this->yii3AbsenceMarkers($property, $createType, $accessors['schemaNullable'], $useStatements);

        // A body integer is also declared `float`, so the native caster keeps a JSON float as it came.
        // Cast to `int` it was `(int)1e20`, which PHP 8.5 warns about ("not representable as an int"):
        // an application promoting warnings answered `{"count": 1e20}` with a 500, though the raw
        // `#[Validate]` had refused it — a failed raw rule does not stop the cast. The validation payload
        // hands out the int; a float past the range stays a float there, for the interpreter to refuse.
        // The getter must never throw, and a float out of a method declared `int` is a TypeError, so a
        // float no int holds reads as `null` where the getter may answer null (or a default follows),
        // and otherwise saturates to PHP_INT_MAX / PHP_INT_MIN: the type stays `int` for every valid
        // object, and only a value validation has already refused is ever replaced.
        $declaredType = $propertyType;
        $heldIntegerFloat = $this->yii3HeldIntegerFloatType($property, $propertyType);
        if ($heldIntegerFloat !== null) {
            $declaredType = $heldIntegerFloat;
            $getterValue = $this->yii3GetterValueOfHeldIntegerFloat(
                name: $property['name'],
                getterType: $accessors['getterType'],
                getterValue: $getterValue,
                default: $accessors['default'],
            );
            $payloadRead ??= 'int';
        }

        return [
            'attributes' => $attributes,
            'declaration' => 'public readonly ' . $declaredType . ' $' . $property['name'] . ';',
            'docType' => $accessors['docType'],
            'tracksPresence' => !$this->unions->propertyIsRequiredOnInput($property),
            'propertyType' => $propertyType,
            'name' => $property['name'],
            'openApiName' => $property['openApiName'],
            'getter' => 'get' . ucfirst($property['name']),
            'getterType' => $accessors['getterType'],
            'payloadRead' => $payloadRead,
            'getterValue' => $getterValue,
            'getterDocType' => $accessors['getterDocType'],
            // What an absent key reads as: the schema `default`, as every other mode gives it.
            'default' => $accessors['default'],
            // `create()` takes what the getter hands out, and stores what the property holds.
            'createType' => $createType,
            // Set wherever the getter's docblock is: a container, a union, a list of enum members.
            'createDocType' => $markers['createMarker'] ? ($accessors['createDocType'] ?? $createType) : $accessors['createDocType'],
            'createValue' => $accessors['createValue'],
            'createMarker' => $markers['createMarker'],
            'createMarkerType' => $markers['createMarkerType'],
            'constructorMarkerType' => $markers['constructorMarkerType'],
            'providedGetter' => 'is' . ucfirst($property['name']) . 'Provided',
            'writeOnly' => ($property['writeOnly'] ?? false) === true || ($property['readOnly'] ?? false) === true,
            'readOnly' => ($property['readOnly'] ?? false) === true,
            'emptyNotSent' => ltrim($property['type'], '?') === 'string' && DtoParts::emptyQueryValueIsNotSent($property),
            'temporalFormat' => $this->yii3TemporalFormat($property, $propertyType),
            'wireShape' => $this->parts->emptyObjectWireShape(type: $property['type'], constraints: $property['constraints'] ?? []),
        ];
    }

    /**
     * The source attribute of a parameter, the key it is read from and its validation attributes.
     *
     * @param SchemaProperty $property
     * @param array<int, string> $ruleImports
     * @param array<int, string> $sourceImports
     * @return array<int, string>
     */
    private function yii3ParameterAttributes(array $property, array &$ruleImports, array &$sourceImports): array
    {
        $attributes = [];

        $source = $this->yii3SourceAttribute($property, $sourceImports);
        if ($source !== null) {
            $attributes[] = $source;
            foreach ($this->yii3ParameterListReader($property, $sourceImports) as $listReader) {
                $attributes[] = $listReader;
            }
        }

        // The hydrator fills by PHP PROPERTY NAME. A schema whose name differs (`first_name`,
        // `x-trace-id`) therefore bound nothing at all — every such property came back empty.
        // `#[Data]` names the key to read, which is the question `#[SerializedName]` answers in
        // Symfony mode. A per-property SOURCE attribute already carries the wire name itself.
        // The key is a PATH to it: `ArrayData` splits on `.`, so `priority.note` read `['priority']['note']`
        // and the literal key was never found. `parsePath()` takes `\` as its escape character.
        if ($source === null && $property['openApiName'] !== $property['name']) {
            $ruleImports[] = 'Yiisoft\Hydrator\Attribute\Parameter\Data';
            $attributes[] = '#[' . $this->scope->lib('Data')
                . '(' . $this->emission->phpStringLiteral(addcslashes($property['openApiName'], '\.')) . ')]';
        }

        // `?id=` for a uuid filter — a string whose schema refuses `""` — is a parameter not sent (5.3.3): its
        // rules step aside for the empty string as for null, and `hasProperty()` reads it as absent
        // (`OPENAPI_EMPTY_NOT_SENT`). The hydrator keeps a string as the string it is, so this one it can follow.
        $emptyStringNotSent = ltrim($property['type'], '?') === 'string' && DtoParts::emptyQueryValueIsNotSent($property);
        foreach ($this->nativeRules->validationAttributes($property, $ruleImports) as $attribute) {
            if ($emptyStringNotSent && str_contains($attribute, 'new ' . $this->scope->lib('WhenNull') . '()')) {
                $ruleImports[] = Yii3FileScope::LIBRARY_CLASSES['WhenEmpty'];
                $attribute = str_replace('new ' . $this->scope->lib('WhenNull') . '()', 'new ' . $this->scope->lib('WhenEmpty') . '()', $attribute);
            }
            $attributes[] = $attribute;
        }
        return $attributes;
    }

    /**
     * The types one parameter is declared with, importing what they name.
     *
     * @param SchemaProperty $property
     * @param array<int, string> $attributes
     * @param array<int, string> $sourceImports
     * @param array<int, string> $useStatements
     * @return array{type: string, docType: string|null, createDocType: string|null,
     *     heldEnumType: string|null, wireBoolean: bool, nullable: bool, propertyType: string}
     */
    private function yii3ParameterTypes(
        array $property,
        string $namespace,
        array &$attributes,
        array &$sourceImports,
        array &$useStatements,
    ): array {
        ['type' => $type, 'docType' => $docType, 'createDocType' => $createDocType, 'heldEnumType' => $heldEnumType] = $this->yii3HeldParameterType($property, $namespace);
        $wireBoolean = $this->heldTypes->isWireBoolean($property);
        if ($wireBoolean) {
            // `array` as well (5.3.6): beside `bool` alone the caster made `?flag[]=false` true.
            $type = 'bool|string|array';
        }

        // A union names it too (`DateTimeImmutable|int`); the import used to arrive with the
        // interpreter's whatever the class needed.
        if (in_array('DateTimeImmutable', explode('|', ltrim($type, '?')), true) && !in_array('DateTimeImmutable', $useStatements, true)) {
            $useStatements[] = 'DateTimeImmutable';
        }

        // A binary property is PSR-7 here, not Symfony's `UploadedFile`: this mode's output may not
        // depend on symfony/http-foundation, and `input-http` binds uploads with `#[UploadedFiles]`
        // onto exactly that interface. Emitting the bare name was also a straight bug — with no
        // import it resolved inside the DTO's own namespace and the file could not even load.
        if ($type === 'UploadedFile') {
            $type = $this->scope->lib('UploadedFileInterface');
            $useStatements[] = 'Psr\Http\Message\UploadedFileInterface';
            $sourceImports[] = 'Yiisoft\Input\Http\Attribute\Parameter\UploadedFiles';
            $attributes[] = '#[' . $this->scope->lib('UploadedFiles')
                . '(' . $this->emission->phpStringLiteral($property['openApiName']) . ')]';
        }
        $this->yii3ImportGeneratedClassesOf($property, $namespace, $useStatements);

        // `mixed` is refused by the hydrator — measured: a `mixed` property, readonly or not, is left
        // UNINITIALISED and the value is dropped, while an explicit union of the same members is
        // filled. A free-form property therefore spells the union out; it also keeps the property
        // typed, which is what makes `isInitialized()` a presence answer at all.
        if ($type === 'mixed') {
            $type = self::YII3_FREE_FORM_UNION;
        }

        // An OPTIONAL property is nullable in PHP even when the schema forbids null, and the schema
        // still wins — the interpreter carries `nullable` and rejects a null the document does not
        // allow. Typing it non-nullable instead looked stricter and was the opposite: the hydrator
        // could not cast null into `string`, left the property uninitialised, and an explicit null
        // then read as "absent" and passed silently.
        //
        // `?` cannot be combined with a union: `?int|string` is a parse error, which a nullable
        // oneOf produced. A union takes an explicit `|null` instead.
        $nullable = $property['nullable'] || !$this->unions->propertyIsRequiredOnInput($property);
        // A union that already admits null takes nothing: `string|int|null` plus `|null` is
        // "Duplicate type null is redundant", a fatal at load time — which the free-form union hit
        // the moment it was introduced.
        $alreadyNullable = preg_match('/(^|\|)null(\||$)/', $type) === 1;
        $propertyType = match (true) {
            !$nullable, $alreadyNullable => $type,
            str_contains($type, '|') => $type . '|null',
            default => '?' . $type,
        };
        if ($createDocType !== null && $nullable && !str_contains($type, '<') && !str_starts_with($createDocType, '?')) {
            $createDocType = '?' . $createDocType;
        }
        return [
            'type' => $type,
            'docType' => $docType,
            'createDocType' => $createDocType,
            'heldEnumType' => $heldEnumType,
            'wireBoolean' => $wireBoolean,
            'nullable' => $nullable,
            'propertyType' => $propertyType,
        ];
    }

    /**
     * The PHP type a property is held as, with the docblock types of a container or a union.
     *
     * @param SchemaProperty $property
     * @return array{type: string, docType: string|null, createDocType: string|null, heldEnumType: string|null}
     */
    private function yii3HeldParameterType(array $property, string $namespace): array
    {
        // A generic (`array<Tag>`) is not a PHP type. It declares `array` and keeps the item type in a
        // docblock, exactly as the other attribute modes do — emitting the generic verbatim produced
        // `?array<Tag> $tags`, which does not parse.
        $type = $property['type'];
        $docType = null;
        $createDocType = null;
        $heldEnumType = null;
        if (str_contains($type, '<')) {
            // The ITEMS of a temporal container stay strings in this mode — `#[ToDateTime]` cannot
            // convert them (see the attribute emitter), so promising `DateTimeImmutable` here would
            // be a docblock the object never honours.
            $docType = $this->emission->formatDocblockTypeForNamespace($this->yii3HeldDocType($type), $namespace);
            $createDocType = $this->emission->formatDocblockTypeForNamespace($this->yii3HeldDocType($type, asBuilt: true), $namespace);
            $type = 'array';
        } else {
            $type = $this->emission->formatPhpTypeForNamespace($type, $namespace);
            // A union interface cannot be built by the hydrator: a property typed by one stayed unfilled
            // and a request carrying it was refused as missing it. It holds the decoded array instead —
            // the interpreter picks the branch and checks it — or the member `create()` was given.
            // So can a union of two generated classes with nothing to tell them apart (`Olive|Teal`):
            // the hydrator built the FIRST one from any object, a Teal payload became an Olive with
            // its `dog` dropped, and neither class was checked. Held as the decoded array, the
            // interpreter judges it against the union, the way it does a union component.
            // So can a union interface beside other members (`Shape|string`): only the WHOLE type was
            // looked at, the hydrator could not build `Shape`, and the property was left unset —
            // `{"swan": {"radius": "a"}}` passed, a valid object was dropped.
            if (
                $this->heldTypes->isUnionInterface($property['type'])
                || $this->heldTypes->isUnionOfClasses($property['type'])
                || $this->yii3HasUnionInterfaceMember($property['type'])
            ) {
                $docType = $type . '|array<string, mixed>';
                $createDocType = $type;
                $type = $this->yii3WithArrayMember($type);
            }
            // An enum beside a scalar keeps the value AS SENT: with `Scope|int` the hydrator, finding no
            // builtin member for `"all"`, fell back to casting it — `"all"` and `"nope"` both became 0, and
            // passed. With `string` and `int` both declared the value is kept, the interpreter checks it
            // against the union, and the getter turns a listed one into the case.
            if ($this->heldTypes->unionEnumMember($property['type']) !== null) {
                foreach (['string', 'int'] as $scalar) {
                    if (!in_array($scalar, explode('|', $type), true)) {
                        $type .= '|' . $scalar;
                    }
                }
            }
            // An enum also admits the decoded array: handed `{"f": {...}}`, `HydratorTypeCaster` asked the
            // hydrator to BUILD the enum class from it, and `new` on an enum is an `Error` — a 500 where
            // every other mode refuses. With `array` in the type the native caster keeps the array, the
            // checks refuse it, and a member still becomes its case. The getter and `create()` keep the
            // type without it. Not beside a generated class, which is what an array is built into.
            // So does a NULLABLE enum beside a date (`ProbeOkapi|DateTimeImmutable|null`): where it cannot
            // be null `#[ToString]` empties the array before the hydrator sees it, but `ToString` makes
            // null `""` and is left off here, so `{"okapi": [2]}` failed `#[ToDateTime]` and was handed
            // to the enum — `Cannot instantiate enum`, a 500 where the rule refuses it.
            if (
                $this->yii3HoldsArrayForEnum($property['type'])
                || (
                    ($property['schemaNullable'] ?? $property['nullable'])
                    && $this->yii3HoldsArrayForEnum($property['type'], besideDate: true)
                )
            ) {
                $heldEnumType = $type;
                $type = $this->yii3WithArrayMember($type);
            }
            $type = $this->yii3WithUnionClassFirst(type: $type, phpType: $property['type']);
            // Beside a `bool` member the class is never built: the native caster runs first and makes
            // any array `true`, so `{"owl": {"egret": 5}}` was held — and validated — as `true`. With
            // `array` declared the array is kept as sent, and the interpreter judges it against the
            // class's branch.
            if ($this->heldTypes->unionClassBesideBool($property['type'])) {
                $type = $this->yii3WithArrayMember($type);
            }
        }

        return ['type' => $type, 'docType' => $docType, 'createDocType' => $createDocType, 'heldEnumType' => $heldEnumType];
    }

    /**
     * Imports the generated classes a property's type names.
     *
     * @param SchemaProperty $property
     * @param array<int, string> $useStatements
     */
    private function yii3ImportGeneratedClassesOf(array $property, string $namespace, array &$useStatements): void
    {
        // A generated class from ANOTHER namespace has to be imported, or the emitted file names a
        // class that does not exist there. Measured on the demo spec: `TestPostRequest` referenced
        // `Test`, which lives in the `Common` namespace, and every hydration failed with
        // "Argument #5 ($test) not passed" because the type could not resolve. Both the property type
        // and a list's item type need it.
        foreach ([$property['type'], $this->heldTypes->arrayItemType($property) ?? ''] as $referenced) {
            $referenced = ltrim(preg_replace('/^\??(?:array|list)<|>$/', '', $referenced) ?? '', '\?');
            if (
                $referenced === ''
                || (!array_key_exists($referenced, $this->view->dtoSchemas()) && !array_key_exists($referenced, $this->view->enumSchemas()))
            ) {
                continue;
            }
            $this->emission->appendImportForClass($useStatements, $referenced, $namespace, $property['name']);
        }
        // The value class of a map of maps sits deeper than the item-type strip above reaches.
        foreach ($this->emission->generatedClassesNamedByType($property['type']) as $nested) {
            $this->emission->appendImportForClass($useStatements, $nested, $namespace, $property['name']);
        }
    }

    /**
     * What the getter and `create()` of one parameter read, write and are typed as.
     *
     * @param SchemaProperty $property
     * @param array{type: string, docType: string|null, createDocType: string|null,
     *     heldEnumType: string|null, wireBoolean: bool, nullable: bool, propertyType: string} $types
     * @return array{docType: string|null, getterValue: string, getterDocType: string|null, getterType: string,
     *     createValue: string, createDocType: string|null, default: string|null, enumPropertyType: string,
     *     schemaNullable: bool, itemRead: string|null}
     */
    private function yii3ParameterAccessors(array $property, string $namespace, array $types): array
    {
        $type = $types['type'];
        $docType = $types['docType'];
        $createDocType = $types['createDocType'];
        $heldEnumType = $types['heldEnumType'];
        $wireBoolean = $types['wireBoolean'];
        $nullable = $types['nullable'];
        $propertyType = $types['propertyType'];

        // A DECLARED, uninitialised typed property — no promotion, no constructor, no sentinel of ours.
        //
        // PHP itself answers the PATCH question: with no constructor the hydrator fills properties
        // directly, so a key the payload did not carry leaves its property UNINITIALISED, and
        // `ReflectionProperty::isInitialized()` reports exactly that. An explicit null initialises it.
        // That is the whole "absent vs sent-as-null" distinction, in the language, with nothing added.
        //
        // Two earlier shapes are recorded in the todo and were both measured: a sentinel enum of our
        // own (worked, but put a type no Yii3 user has ever seen into every optional property), and
        // promoted constructor parameters (the hydrator stops filling a constructor the moment the
        // class declares properties of its own).
        $getterValue = $wireBoolean
            // As runtime reads a boolean parameter: `yes`/`on` true too (5.3.3).
            ? sprintf("\$this->%1\$s === true || (is_string(\$this->%1\$s) && in_array(strtolower(\$this->%1\$s), ['true', '1', 'yes', 'on'], true))", $property['name'])
            : '$this->' . $property['name'];
        $getterDocType = $docType;
        $createValue = '$' . $property['name'];

        // A list in a query string, a path or a header holds TEXT: `?ids[]=11` is `"11"`, and the strict
        // check refused it as not an integer, where a lone `?id=11` is cast by the hydrator. Nothing casts
        // the items, so they are held as sent and read as the schema types them — the getter and the
        // interpreter alike; an item that does not read as one stays as it came, for the check to refuse.
        $itemCast = $this->yii3WireItemCast($property);
        $wireItems = null;
        if ($itemCast !== null) {
            $wireItems = sprintf('array_map(%s, $this->%s)', $itemCast['cast'], $property['name']);
            if (str_starts_with($propertyType, '?')) {
                $wireItems = sprintf('($this->%s === null ? null : %s)', $property['name'], $wireItems);
            }
            $getterValue = $wireItems;
            $docType = 'array<' . $itemCast['held'] . '>';
        }

        // A union of an enum and a scalar (`oneOf: [{enum: [all, team]}, {type: integer}]`): the hydrator
        // casts to the first builtin member the value matches, so `"all"` stayed the STRING and code
        // comparing against the case took the other branch. The getter hands out the case — a value the
        // enum does not list stays as it came. Every other mode gives the case.
        $unionEnum = $this->heldTypes->unionEnumMember($property['type']);
        if ($unionEnum !== null && !$wireBoolean) {
            $enumClass = $this->emission->formatPhpTypeForNamespace($unionEnum, $namespace);
            $getterValue = sprintf(
                '(is_%1$s($this->%2$s) ? (%3$s::tryFrom($this->%2$s) ?? $this->%2$s) : $this->%2$s)',
                $this->view->enumSchemas()[$unionEnum]['type'] === 'int' ? 'int' : 'string',
                $property['name'],
                $enumClass,
            );
        }
        $default = $this->yii3DefaultExpression($property, $heldEnumType ?? $type, $docType);
        // The enum's own type, as the getter hands it out: an array is held only for the rule to refuse.
        $enumPropertyType = $heldEnumType === null ? $propertyType : str_replace('|array', '', $propertyType);
        $getterType = $wireBoolean ? ($nullable ? '?bool' : 'bool') : $enumPropertyType;

        // A default the schema does not let be null makes the getter total: it answers either what was
        // sent or the default, so its type says so and the caller needs no `?? …` of its own. A null the
        // schema forbids is refused by the interpreter; the getter still answers the default for it.
        $schemaNullable = $property['schemaNullable'] ?? $property['nullable'];
        if ($default !== null && !$schemaNullable) {
            $getterType = $wireBoolean ? 'bool' : (string)preg_replace('/^\?|\|null$/', '', $getterType);
            if (!$wireBoolean) {
                $getterValue .= ' ?? ' . $default;
            }
        }
        $enumAccessors = $this->yii3EnumContainerAccessors(
            property: $property,
            namespace: $namespace,
            propertyType: $propertyType,
            default: $default,
            schemaNullable: $schemaNullable,
        );
        if ($enumAccessors !== null) {
            $getterDocType = $enumAccessors['getterDocType'];
            $createDocType = $getterDocType;
            $getterValue = $enumAccessors['getterValue'];
            $createValue = $enumAccessors['createValue'];
        }

        return [
            'docType' => $docType,
            'getterValue' => $getterValue,
            'getterDocType' => $getterDocType,
            'getterType' => $getterType,
            'createValue' => $createValue,
            'createDocType' => $createDocType,
            'default' => $default,
            'enumPropertyType' => $enumPropertyType,
            'schemaNullable' => $schemaNullable,
            'itemRead' => $itemCast['read'] ?? null,
        ];
    }

    /**
     * How a list or map of enum members is handed out and taken, or null for any other property.
     *
     * @param SchemaProperty $property
     * @return array{getterDocType: string, getterValue: string, createValue: string}|null
     */
    private function yii3EnumContainerAccessors(
        array $property,
        string $namespace,
        string $propertyType,
        ?string $default,
        bool $schemaNullable,
    ): ?array {
        // A list or map of enum members HOLDS the backing values — `#[Collection]` would drop a member
        // the enum lacks before any rule could report it — so the getter is where they become cases,
        // and `create()` takes cases and stores their values. Every other mode hands out cases.
        $enumItem = $this->yii3EnumContainerItem($property['type']);
        if ($enumItem === null) {
            return null;
        }
        $enumClass = $this->emission->formatPhpTypeForNamespace($enumItem['enum'], $namespace);
        $backing = $this->view->enumSchemas()[$enumItem['enum']]['type'];
        $getterDocType = $this->emission->formatDocblockTypeForNamespace(ltrim($property['type'], '?'), $namespace);
        $getterValue = $enumItem['nullableItem']
            ? sprintf('array_map(static fn(?%2$s $item): ?%3$s => $item === null ? null : %3$s::from($item), $this->%1$s)', $property['name'], $backing, $enumClass)
            : sprintf('array_map(static fn(%2$s $item): %3$s => %3$s::from($item), $this->%1$s)', $property['name'], $backing, $enumClass);
        $createValue = $enumItem['nullableItem']
            ? sprintf('array_map(static fn(?%2$s $item): ?%3$s => $item?->value, $%1$s)', $property['name'], $enumClass, $backing)
            : sprintf('array_map(static fn(%2$s $item): %3$s => $item->value, $%1$s)', $property['name'], $enumClass, $backing);
        // In parentheses: the getter puts this inside a ternary of its own, and PHP refuses to nest
        // one unparenthesised. `create()` needs no guard — it stores an optional argument only when
        // it is not null.
        if (str_starts_with($propertyType, '?')) {
            $getterValue = sprintf(
                '($this->%s === null ? %s : %s)',
                $property['name'],
                $default !== null && !$schemaNullable ? $default : 'null',
                $getterValue,
            );
        }

        return ['getterDocType' => $getterDocType, 'getterValue' => $getterValue, 'createValue' => $createValue];
    }

    /**
     * The name of the way the interpreter reads a property's payload, or null when it reads it as held.
     *
     * @param SchemaProperty $property
     */
    private function yii3PayloadReadName(array $property, bool $wireBoolean, ?string $itemRead): ?string
    {
        // The payload the interpreter reads. A map of objects holds decoded arrays after the hydrator but
        // objects after `create()`, and the interpreter skips a generated object — elsewhere it validates
        // itself through a cascade, which a map does not have here. Its wire form is what the hydrated
        // array is too, so both are checked alike. A wire boolean reads as the boolean its string names;
        // anything else stays as it came, for the interpreter to refuse.
        // How it reads is named, not written out: the wire-format trait's `openApiPayloadValue()` does it.
        $payloadRead = $wireBoolean ? 'bool' : $itemRead;
        $held = $this->yii3HoldsUnbuiltObjects($property['type'])
            ?? ($this->yii3CountsKeysOfABuiltUnionMember($property) ? 'value' : null);
        if ($held === 'value') {
            $payloadRead = 'data';
        } elseif ($held === 'items') {
            $payloadRead = 'dataItems';
        }

        return $payloadRead;
    }

    /**
     * The "not passed" marker types of `create()` and of the constructor.
     *
     * @param SchemaProperty $property
     * @param array<int, string> $useStatements
     * @return array{createMarker: bool, createMarkerType: string|null, constructorMarkerType: string|null}
     */
    private function yii3AbsenceMarkers(array $property, string $createType, bool $schemaNullable, array &$useStatements): array
    {
        // An optional property the SCHEMA lets be null has two things to say a `null` default cannot tell
        // apart: `"photo": null` (code written for runtime mode passes `photo: null` meaning exactly that)
        // and no key at all (`create(success: true)` with no `message`, which runtime mode never wrote).
        // Its default is therefore a fresh `stdClass` — a value no such property can hold, and no class of
        // ours: left out, the key stays absent; `null` is written. The docblock keeps the real type.
        $createMarker = $schemaNullable && !$this->unions->propertyIsRequiredOnInput($property);
        $createMarkerType = null;
        if ($createMarker) {
            $useStatements[] = 'stdClass';
            $createMarkerType = (str_starts_with($createType, '?') ? substr($createType, 1) . '|null' : $createType)
                . '|' . $this->scope->lib('stdClass', 'stdClass');
        }
        // The constructor takes every argument as optional — the hydrator calls it with none and fills the
        // properties itself — so a REQUIRED property needs the same marker: null may be a value it holds,
        // and left out it must stay absent for the validator to report, as a payload without the key.
        $constructorMarkerType = $createMarkerType;
        if (!$createMarker && $this->unions->propertyIsRequiredOnInput($property)) {
            $constructorMarkerType = match (true) {
                $createType === 'mixed' => 'mixed',
                str_starts_with($createType, '?') => substr($createType, 1) . '|null',
                default => $createType,
            };
            if ($createType !== 'mixed') {
                $constructorMarkerType .= '|' . $this->scope->lib('stdClass', 'stdClass');
            }
        }

        return [
            'createMarker' => $createMarker,
            'createMarkerType' => $createMarkerType,
            'constructorMarkerType' => $constructorMarkerType,
        ];
    }

    /**
     * The getter expression of a body integer held beside `float`: an int, whatever float was sent.
     */
    private function yii3GetterValueOfHeldIntegerFloat(string $name, string $getterType, string $getterValue, ?string $default): string
    {
        $getterMembers = explode('|', ltrim($getterType, '?'));
        $getterAnswersNull = str_starts_with($getterType, '?')
            || in_array('null', $getterMembers, true)
            || ($default !== null && str_ends_with($getterValue, ' ?? ' . $default));
        // The upper bound is exclusive: (float)PHP_INT_MAX is already 2^63.
        $getterHeldValue = sprintf(
            '(is_float($this->%1$s) ? ($this->%1$s >= PHP_INT_MIN && $this->%1$s < -(float)PHP_INT_MIN ? (int)$this->%1$s : %2$s) : $this->%1$s)',
            $name,
            $getterAnswersNull ? 'null' : sprintf('($this->%s > 0 ? PHP_INT_MAX : PHP_INT_MIN)', $name),
        );
        return (string)preg_replace(
            pattern: '/\$this->' . preg_quote($name, '/') . '(?![A-Za-z0-9_])/',
            replacement: addcslashes($getterHeldValue, '\$'),
            subject: $getterValue,
        );
    }

    /**
     * The OpenAPI `format` of a temporal property, or null when the property is not one.
     *
     * `getData()` needs it: `format: date` writes `2026-03-10`, not a whole timestamp, and writing the
     * same ISO-8601 string for every temporal was measured as a normalization divergence from every
     * other mode.
     *
     * @param SchemaProperty $property
     */
    private function yii3TemporalFormat(array $property, string $propertyType): ?string
    {
        // The declared PHP type of an array property is just `array` — the item type lives in the
        // generator's own type string, which is where an `array<DateTimeImmutable>` says so.
        if (!str_contains($propertyType, 'DateTimeImmutable') && !str_contains($property['type'], 'DateTimeImmutable')) {
            return null;
        }

        $constraints = $property['constraints'] ?? [];
        $format = $constraints['format'] ?? null;
        if (!is_string($format)) {
            // An ARRAY or MAP of temporal values carries the format one level down. `getData()`
            // hands the same format to every item it walks, so naming it here is all the wire form
            // needs — without it a `date` array is written back as a list of date-times.
            $items = $constraints['items'] ?? $constraints['additionalProperties'] ?? null;
            $format = is_array($items) ? ($items['format'] ?? null) : null;
            if (!is_string($format) && is_array($items)) {
                // …and an item behind a composition names it in ITS branches — `items: {oneOf:
                // [{format: date}]}` — not in the property's: read there, a date item was written
                // back as a date-time, while the plain `items: {format: date}` kept its date.
                $branchFormats = $this->nativeRules->temporalFormats($items);
                $format = count($branchFormats) === 1 ? $branchFormats[0] : null;
            }
        }
        if (!is_string($format)) {
            // A union names it in its branches — `oneOf: [{format: date}, {type: null}]` — and a date
            // was written back as a date-time. Only one format can say how to write the value; a
            // `date` beside a `date-time` keeps the full timestamp, as before.
            $branchFormats = $this->nativeRules->temporalFormats($constraints);
            $format = count($branchFormats) === 1 ? $branchFormats[0] : null;
        }

        return is_string($format) && array_key_exists($format, Yii3NativeRules::TEMPORAL_WIRE_FORMATS)
            ? $format
            : null;
    }

    /**
     * The per-property source attribute, or null when the property comes from the class-level source.
     *
     * `in: header` and `in: cookie` have no attribute in `yiisoft/input-http`, so a property declaring
     * either is emitted WITHOUT a source rather than with a wrong one — the application binds it.
     *
     * @param SchemaProperty $property
     * @param array<int, string> $sourceImports
     */
    private function yii3SourceAttribute(array $property, array &$sourceImports): ?string
    {
        if (($property['inPath'] ?? false) === true) {
            $sourceImports[] = 'Yiisoft\Input\Http\Attribute\Parameter\Request';
            return '#[' . $this->scope->lib('Request') . '(' . $this->emission->phpStringLiteral($property['openApiName']) . ')]';
        }

        if (($property['inQuery'] ?? false) === true) {
            $sourceImports[] = 'Yiisoft\Input\Http\Attribute\Parameter\Query';
            return '#[' . $this->scope->lib('Query') . '(' . $this->emission->phpStringLiteral($property['openApiName']) . ')]';
        }

        return null;
    }

    /**
     * How a query or path list arrives as text, read into the list it spells — or null for any other
     * property. The hydrator cannot cast a string to `array`, so it skipped the property: `?ids=3`, the
     * `form` spelling of `[3]`, read as "not sent", and `?ids=abc` passed the same way. `ToArrayOfStrings`
     * wraps a lone value of an exploded list and splits a delimited one on the delimiter its `style`
     * names; PHP's own `ids[]=3` arrives as a list and is kept. The items stay text, read as their type
     * by the getter and checked by the interpreter, as before.
     *
     * Two attributes, in this order. First a raw `#[Validate]` of what the source read: `ToArrayOfStrings`
     * turns an item that is no scalar into `''` — `?labels[0][]=x` was the list `['']`, accepted — so the
     * nested item is refused before it is flattened (`validateOpenApiParameterList()`). Then the reader.
     * An exploded list drops an empty value: `?ids=` is no item, as the runtime reads it — `[]`, not
     * `['']`. A delimited one keeps it (`removeEmpty` would drop the empty items of `?ids=1,,2` too, which
     * the runtime keeps), the boundary README.support-matrix states.
     *
     * @param SchemaProperty $property
     * @param array<int, string> $sourceImports
     * @return list<string>
     */
    private function yii3ParameterListReader(array $property, array &$sourceImports): array
    {
        $item = $this->heldTypes->listItemTypeOf($property['type']);
        if ($item === null || $this->unions->isMapType(ltrim($property['type'], '?'))) {
            return [];
        }
        $item = ltrim($item, '?');
        if (!in_array($item, ['int', 'float', 'bool', 'string'], true) && !array_key_exists($item, $this->view->enumSchemas())) {
            return [];
        }

        $inPath = ($property['inPath'] ?? false) === true;
        $style = $property['parameterStyle'] ?? ($inPath ? 'simple' : 'form');
        $explode = $property['parameterExplode'] ?? $style === 'form';
        // The separator is a regular expression to the resolver.
        $separator = match (true) {
            $style === 'form' && $explode => null,
            $style === 'form', $style === 'simple' => ',',
            $style === 'spaceDelimited' => ' ',
            $style === 'pipeDelimited' => '\|',
            default => false,
        };
        if ($separator === false) {
            return [];
        }

        $sourceImports[] = Yii3FileScope::LIBRARY_CLASSES['ToArrayOfStrings'];
        $sourceImports[] = Yii3FileScope::LIBRARY_CLASSES['Validate'];
        $sourceImports[] = Yii3FileScope::LIBRARY_CLASSES['Callback'];
        $sourceImports[] = Yii3FileScope::LIBRARY_CLASSES['WhenNull'];
        $arguments = $separator === null
            ? 'splitResolvedValue: false, removeEmpty: true'
            : 'separator: ' . $this->emission->phpStringLiteral($separator);

        // `removeEmpty` drops an empty item unseen: where the item cannot be empty the raw check refuses it
        // first, as runtime does (5.3.6). A string or boolean item keeps the boundary README.support-matrix states.
        $itemConstraints = is_array($property['constraints']['items'] ?? null) ? $property['constraints']['items'] : [];
        $itemRefusesEmpty = in_array($item, ['int', 'float'], true)
            || array_key_exists($item, $this->view->enumSchemas())
            || ($item === 'string' && array_intersect(['format', 'pattern', 'enum', 'const'], array_keys($itemConstraints)) !== [])
            || ($item === 'string' && is_int($itemConstraints['minLength'] ?? null) && $itemConstraints['minLength'] > 0);
        $listMethod = $separator === null && $itemRefusesEmpty ? Yii3Traits::PARAMETER_LIST_FILLED_METHOD : Yii3Traits::PARAMETER_LIST_METHOD;

        return [
            sprintf(
                "#[%s(new %s(callback: [self::class, '%s'], skipOnEmpty: new %s()))]",
                $this->scope->lib('Validate'),
                $this->scope->lib('Callback'),
                $listMethod,
                $this->scope->lib('WhenNull'),
            ),
            sprintf('#[%s(%s)]', $this->scope->lib('ToArrayOfStrings'), $arguments),
        ];
    }

    /**
     * The PHP type with `array` among its members — once: a union of classes beside a list member
     * (`oneOf: [{type: object}, {type: object}, {type: array}]`) already declares one, and a second
     * `array` is a compile error, `Duplicate type array is redundant`, that kept the class from loading.
     */
    private function yii3WithArrayMember(string $type): string
    {
        if (in_array('array', explode('|', ltrim($type, '?')), true)) {
            return $type;
        }

        return str_starts_with($type, '?') ? substr($type, 1) . '|array|null' : $type . '|array';
    }

    /**
     * Class-level attributes: the request source and the interpreter entry point.
     *
     * `#[FromQuery]` only when EVERY property is a query parameter — the attribute is class-wide, so a
     * mixed operation keeps `#[FromBody]` and lets the per-property attributes place the rest.
     *
     * @param array<int, SchemaProperty> $properties
     * @param array<int, string> $sourceImports
     * @return array<int, string>
     */
    private function yii3ClassAttributes(
        string $className,
        array $properties,
        array &$sourceImports,
        bool $entersInterpreter,
        string $entryMethod,
    ): array {
        $allQuery = $properties !== [] && array_reduce(
            array: $properties,
            callback: static fn(bool $carry, array $property): bool => $carry && ($property['inQuery'] ?? false) === true,
            initial: true,
        );

        $attributes = [];

        // ONLY on a class that IS a request payload. Putting it on every schema was a real bug: a
        // nested `Tag` carrying `#[FromBody]` re-read the WHOLE request body instead of the nested
        // value it was being hydrated from, so its constructor was never satisfied and the enclosing
        // object failed with "cannot be instantiated because it has 2 required parameters".
        if (array_key_exists($className, $this->view->requestPayloadClasses())) {
            $attribute = $allQuery ? 'FromQuery' : 'FromBody';
            $sourceImports[] = 'Yiisoft\Input\Http\Attribute\Data\\' . $attribute;
            $attributes[] = '#[' . $attribute . ']';
        }

        // Class-level, so the interpreter is entered ONCE with the whole object — measured, and the
        // reason this mode takes the Symfony packaging rather than the Laravel one.
        if ($entersInterpreter) {
            $sourceImports[] = 'Yiisoft\Validator\Rule\Callback';
            // A class whose schema points at the fold another class holds (`x-openapi-fold-of`, 5.4.0) names the
            // entry only a trait that reads those markers has. A trait copy older than them, left in a shared
            // traits directory, judged such a branch by its `type` alone — `anyOf` let invalid bodies through —
            // and now the validator refuses the class outright: the method does not exist.
            $attributes[] = '#[' . $this->scope->lib('Callback') . "(method: '" . $entryMethod . "')]";
        }

        return $attributes;
    }

    /**
     * A oneOf/anyOf schema as an interface its members implement.
     *
     * NOT `renderSymfonyUnionInterface()`, which is what this mode called at first: that one carries
     * `#[DiscriminatorMap]` and imports `Symfony\Component\Serializer\Attribute\DiscriminatorMap`, so
     * a yii3-mode file ended up depending on symfony/serializer — the one thing a framework mode's
     * output must never do. Yii3 has no discriminator-mapping attribute at all; picking the branch is
     * the interpreter's job, exactly as it is in Laravel mode.
     *
     * @param array<string> $unionTypes
     * @param array{propertyName: string, mapping: array<array-key, string>}|null $discriminator
     */
    private function renderYii3UnionInterface(
        string $namespace,
        string $className,
        array $unionTypes,
        ?array $discriminator,
    ): string {
        $members = $unionTypes !== [] ? $unionTypes : array_values($discriminator['mapping'] ?? []);

        // What a caller needs to pick the member for a payload itself — the hydrator cannot build an
        // interface, so a body that IS a union had nothing to go by. Emitted only where every member
        // implements this one union interface: a class inheriting the same constant from two interfaces
        // is a fatal error at load time.
        $imports = [];
        $mapping = [];
        $soleUnion = $members !== [];
        foreach ($members as $member) {
            if (count($this->parts->implementedUnionInterfaces($member, $this->inheritance->discriminatorBaseForMember($member))) !== 1) {
                $soleUnion = false;
            }
        }
        if ($soleUnion) {
            foreach ($discriminator['mapping'] ?? [] as $value => $member) {
                $this->emission->appendImportForClass($imports, $member, $namespace, $className);
                $mapping[$value] = PhpEmission::shortClassName($member);
            }
        }
        // An undiscriminated union names its members instead, for the same caller to try them in turn; a
        // member of two such unions redeclares the constant (`redeclaresUnionMemberList()`).
        $memberList = $discriminator === null ? $this->parts->undiscriminatedUnionMemberList($className, $unionTypes) : null;
        foreach ($memberList['members'] ?? [] as $member) {
            $this->emission->appendImportForClass($imports, $member, $namespace, $className);
        }
        // Every member is a data set, a rules provider and JSON-serializable, so the interface says so: code taking "any
        // generated object" by `DataSetInterface` refused a union-typed response, which is one of them.
        $extends = [];
        foreach (['DataSetInterface' => 'Yiisoft\Validator\DataSetInterface', 'RulesProviderInterface' => 'Yiisoft\Validator\RulesProviderInterface', 'JsonSerializable' => 'JsonSerializable'] as $short => $fqcn) {
            $extends[] = $this->scope->lib($short);
            if (!$this->emission->namespaceDeclaresClass($short, $this->scope->renderNamespace())) {
                $imports[] = $fqcn;
            }
        }
        $interfaceGetters = $this->yii3SharedGetters(
            members: array_values(array_unique([...$members, ...$this->heldTypes->classesImplementing($className)])),
            namespace: $namespace,
            imports: $imports,
        );
        sort($imports);

        return $this->emission->renderPhpTemplate(templateName: 'dto.yii3.php.twig', context: [
            'imports' => array_values(array_unique($imports)),
            'interfaceExtends' => $extends,
            'interfaceGetters' => $interfaceGetters,
            'discriminatorMapping' => $mapping,
            'unionMemberList' => $memberList === null ? null : [
                'keyword' => $memberList['keyword'],
                'members' => array_map(
                    callback: fn(string $member): string => PhpEmission::shortClassName($member),
                    array: $memberList['members'],
                ),
            ],
            'namespace' => $namespace,
            'className' => $className,
            'classDeprecated' => $this->view->deprecatedByClass()[$className] ?? false,
            'sourceEndpoint' => $this->view->endpointByClass()[$className] ?? null,
            'parameterSummary' => $this->view->parameterSummaryByClass()[$className] ?? null,
            'sourceSpecLink' => $this->placement->resolveSpecLink($className),
            'sourceRelated' => $this->view->relatedByClass()[$className] ?? null,
            // A non-null `unionMembers` is what selects the interface branch of the template — the
            // same switch `dto.symfony.php.twig` uses, so the two modes read alike.
            'unionMembers' => array_map(
                callback: fn(string $member): string => PhpEmission::shortClassName($member),
                array: $members,
            ),
            'discriminatorProperty' => $discriminator === null ? null : $discriminator['propertyName'],
        ]);
    }

    /**
     * The getters every member of a union declares alike — same name, same return type, same docblock —
     * so code typed by the interface can read `$event->getUuid()` instead of `getPropertyValue('uuid')`.
     *
     * Worked out from the MEMBERS, each rendered the way its own class is: an interface method whose
     * signature differs from the member's is a fatal at load time, so a getter is declared only where
     * all of them agree. A member that is itself a union declares no getters, and then neither does this.
     * "Members" are every class implementing the interface: a discriminator base is implemented by an
     * `allOf` child the mapping never names too, and a getter it declares otherwise was a fatal there.
     *
     * @param array<int, string> $members
     * @param array<int, string> $imports
     * @return array<int, array{getter: string, getterType: string, docType: string|null}>
     */
    private function yii3SharedGetters(array $members, string $namespace, array &$imports): array
    {
        $shared = null;
        $sharedImports = [];
        foreach ($members as $member) {
            if (!array_key_exists($member, $this->view->dtoSchemas()) || $this->heldTypes->isUnionInterface($member)) {
                return [];
            }

            $getters = [];
            foreach ($this->parts->flattenedProperties($member, []) as $property) {
                $ruleImports = [];
                $sourceImports = [];
                $useStatements = [];
                $parameter = $this->renderYii3Parameter(
                    property: $property,
                    namespace: $namespace,
                    ruleImports: $ruleImports,
                    sourceImports: $sourceImports,
                    useStatements: $useStatements,
                );
                // A getter renamed for a clash with a method of the class takes a suffix there; left out.
                if (in_array($parameter['getter'], self::yii3ClassMethodGetters(), true)) {
                    continue;
                }
                $docType = $parameter['getterDocType'] === null
                    ? null
                    : (str_starts_with($parameter['getterType'], '?') && !str_starts_with($parameter['getterDocType'], '?') ? '?' : '')
                        . $parameter['getterDocType'];
                $getters[$parameter['getter']] = [
                    'getter' => $parameter['getter'],
                    'getterType' => $parameter['getterType'],
                    'docType' => $docType,
                ];
                $sharedImports[$parameter['getter']] = array_values(array_filter(
                    array: $useStatements,
                    callback: static fn(string $import): bool => $import !== 'stdClass',
                ));
            }

            $shared = $shared === null
                ? $getters
                : array_filter(
                    array: $shared,
                    callback: static fn(array $getter, string $name): bool => ($getters[$name] ?? null) === $getter,
                    mode: ARRAY_FILTER_USE_BOTH,
                );
        }

        foreach (array_keys($shared ?? []) as $name) {
            foreach ($sharedImports[$name] ?? [] as $import) {
                $imports[] = $import;
            }
        }

        return array_values($shared ?? []);
    }

    /**
     * The interpreter, packaged for Yii3: this class's schema constant and the entry the class-level
     * `#[Callback(method:)]` calls. The walker is the shared trait ({@see renderValidationTrait()}),
     * which reports through `Result::addErrorWithoutPostProcessing()`:
     *
     *     Symfony   #[Assert\Callback]      $context->buildViolation($error)->addViolation()
     *     Laravel   withValidator(), static $validator->errors()->add(...)
     *     Yii3      #[Callback(method:)]    $result->addErrorWithoutPostProcessing($error)
     *
     * @param array<string, mixed> $constraints
     * @return array{consts: string, methods: string, entered: bool, entry: string}
     */
    private function renderYii3InterpreterBlock(string $className, array $constraints): array
    {
        // The class's own fold, where union branches of other classes point at it (`x-openapi-fold-of`, 5.4.0):
        // written once here, not again in every class above it. Its markers name this class: the trait reads
        // them off it from whichever class enters the fold.
        $qualifiedClassName = ltrim(($this->view->schemaNamespaces()[$className] ?? $this->view->baseNamespace()) . '\\' . $className, '\\');
        $recursiveSchemas = array_map(
            $this->constraintFilter->interpreterRecursiveFold(...),
            [
                ...$this->constraints->recursiveFoldsReachedFrom($constraints),
                ...$this->constraints->foldsHeldForOthers(className: $className, qualifiedClassName: $qualifiedClassName),
            ],
        );
        ksort($recursiveSchemas);
        // Each inline class branch written once and pointed at, where the tail below it was spelled out again (5.4.0).
        if (is_array($constraints['properties'] ?? null)) {
            $factored = $this->branchFolds->factored(ownerClass: $className, properties: $constraints['properties'], entries: $recursiveSchemas);
            $constraints['properties'] = $factored['properties'];
            $recursiveSchemas += $factored['entries'];
            ksort($recursiveSchemas);
        }
        $consts = $this->interpreter->renderInterpreterConstants(
            constraints: $constraints,
            recursiveSchemas: $recursiveSchemas,
            qualifiedClassName: $qualifiedClassName,
        );
        if ($consts === '') {
            return ['consts' => '', 'methods' => '', 'entered' => false, 'entry' => 'validateOpenApiConstraints'];
        }

        // The entry the class-level `#[Callback(method:)]` names, `validateOpenApiConstraints()`, is the
        // validation trait's, like the walker it enters.
        return [
            'consts' => $consts,
            'methods' => '',
            'entered' => true,
            // Known once every class has rendered: a fold this class spelled out may be held by another by then.
            'entry' => $this->interpreter->foldReadingChoice(
                qualifiedClassName: $qualifiedClassName,
                reading: Yii3Traits::FOLD_READING_ENTRY,
                plain: 'validateOpenApiConstraints',
            ),
        ];
    }

    /**
     * @param array<int, string> $useStatements
     * @param array<int, string> $ruleImports
     * @param array<int, string> $sourceImports
     * @return array<int, string>
     */
    private function yii3SortedImports(array $useStatements, array $ruleImports, array $sourceImports): array
    {
        $imports = array_values(array_unique([...$useStatements, ...$sourceImports, ...$ruleImports]));

        // An import whose short name the document also declares is dropped, and {@see lib()} has
        // already spelled that class out in the body. Both ask `namespaceDeclaresClass()`, so the list
        // and the code cannot disagree about which names are the document's.
        $imports = array_values(array_filter(
            array: $imports,
            callback: fn(string $import): bool => !$this->emission->namespaceDeclaresClass(
                shortName: PhpEmission::shortClassName($import),
                namespace: $this->scope->renderNamespace(),
            ),
        ));
        sort($imports);

        return $imports;
    }

    /**
     * The payload view's data: OpenAPI name => how its held value is read (see the wire-format trait's
     * `openApiPayloadValue()`), for the properties read other than as held. The loop is the trait's
     * `toOpenApiValidationPayload()`, over `OPENAPI_PROPERTY_NAMES`.
     *
     * @param array<int, array{openApiName: string, payloadRead: string|null}> $parameters
     */
    private function renderYii3PayloadReadsConstant(array $parameters): string
    {
        $lines = [];
        foreach ($parameters as $parameter) {
            if ($parameter['payloadRead'] !== null) {
                $lines[] = sprintf('        %s => %s,', $this->emission->phpStringLiteral($parameter['openApiName']), $this->emission->phpStringLiteral($parameter['payloadRead']));
            }
        }
        $comment = "    /** OpenAPI name => how the validation payload reads a value it holds otherwise. */\n";

        return $lines === []
            ? $comment . '    private const array OPENAPI_PAYLOAD_READS = [];'
            : $comment . "    private const array OPENAPI_PAYLOAD_READS = [\n" . implode("\n", $lines) . "\n    ];";
    }

    /**
     * The keys the class's own conditions read and it declares no property for
     * (`DtoParts::undeclaredNamesReadByOwnConditions()`): each kept in a private property the hydrator fills
     * through `#[Data]`, listed in `OPENAPI_RECEIVED_UNDECLARED` for the payload view to read — the check sees
     * what the body sent, and `getData()` writes none of them. `then: {required: [k]}` on a class with no `k`
     * refused every body, `k` sent or not. Empty for a class that keeps none.
     *
     * @param array<int, array{name: string, getter: string}> $parameters
     * @param array<int, string> $ruleImports
     */
    private function renderYii3ReceivedUndeclared(string $className, array $parameters, array &$ruleImports): string
    {
        $names = $this->parts->undeclaredNamesReadByOwnConditions($className);
        if ($names === []) {
            return '';
        }
        $taken = [];
        foreach ($parameters as $parameter) {
            $taken[strtolower($parameter['name'])] = true;
        }
        $ruleImports[] = 'Yiisoft\Hydrator\Attribute\Parameter\Data';
        $entries = [];
        $properties = [];
        foreach ($names as $name) {
            $candidate = 'received' . ucfirst($this->shapes->normalizePropertyName($name));
            $property = $candidate;
            for ($suffix = 2; array_key_exists(strtolower($property), $taken); $suffix++) {
                $property = $candidate . $suffix;
            }
            $taken[strtolower($property)] = true;
            $entries[] = sprintf('        %s => %s,', $this->emission->phpStringLiteral($name), $this->emission->phpStringLiteral($property));
            $properties[] = sprintf(
                "    #[%s(%s)]\n    private array|string|int|float|bool|null \$%s;",
                $this->scope->lib('Data'),
                $this->emission->phpStringLiteral(addcslashes($name, '\.')),
                $property,
            );
        }

        return "\n\n    /** OpenAPI name => the property a key the class's own conditions read is kept in; never written out. */\n"
            . "    private const array OPENAPI_RECEIVED_UNDECLARED = [\n" . implode("\n", $entries) . "\n    ];\n\n"
            . implode("\n\n", $properties);
    }

    /**
     * The type a body property holding an `int` is DECLARED with: the same plus `float`, or null when
     * the hydrator never casts a float to `int` for it. A parameter arrives as text, which the cast
     * reads without a warning; a body is JSON, where `1e20`, `9223372036854775808` and `1e400` decode
     * to floats no `int` can hold.
     *
     * @param SchemaProperty $property
     */
    private function yii3HeldIntegerFloatType(array $property, string $propertyType): ?string
    {
        if (
            ($property['inQuery'] ?? false) === true
            || ($property['inPath'] ?? false) === true
            || ($property['inHeader'] ?? false) === true
            || ($property['inCookie'] ?? false) === true
        ) {
            return null;
        }
        $members = explode('|', ltrim($propertyType, '?'));
        // A `string` member takes the float first and casts it without a warning; a `float` member
        // keeps it already.
        if (!in_array('int', $members, true) || in_array('float', $members, true) || in_array('string', $members, true)) {
            return null;
        }
        $widened = [];
        foreach ($members as $member) {
            $widened[] = $member;
            if ($member === 'int') {
                $widened[] = 'float';
            }
        }
        if (str_starts_with($propertyType, '?')) {
            $widened[] = 'null';
        }

        return implode('|', $widened);
    }

    /**
     * The container type as the yii3 hydrator actually fills it.
     *
     * It builds objects in ONE place: the items of a list of DTOs, through `#[Collection]`. Everything
     * else in a container stays the decoded JSON — an enum member is its backing string or int, a DTO
     * in a map or two containers deep is an array, a date is a string (`#[ToDateTime]` refuses an
     * array). `#[Collection]` is not used for the rest on purpose: for an enum it drops a member the
     * enum lacks before any rule can report it, and it renumbers a map's keys.
     *
     * Declaring the class there was a promise the object never kept: `getKinds()[0]->value` passed
     * PHPStan and failed at runtime. A DTO there is declared `X|array<string, mixed>`: the hydrator
     * leaves the array, `create()` stores the object it is given. `$asBuilt` is the type `create()`
     * takes — the object alone.
     */
    private function yii3HeldDocType(string $type, bool $asBuilt = false): string
    {
        $builtItem = $this->heldTypes->listItemTypeOf($type);
        $builtItem = $builtItem !== null && $this->heldTypes->isGeneratedDtoType(ltrim($builtItem, '?')) && !$this->heldTypes->isUnionInterface($builtItem)
            ? ltrim($builtItem, '?')
            : null;

        $depth = 0;
        $held = '';
        $length = strlen($type);
        for ($i = 0; $i < $length;) {
            if (preg_match('/\G[A-Za-z_\\\][A-Za-z0-9_\\\]*/', $type, $match, 0, $i) !== 1) {
                $character = $type[$i];
                $depth += $character === '<' ? 1 : ($character === '>' ? -1 : 0);
                $held .= $character;
                $i++;
                continue;
            }

            $name = $match[0];
            $i += strlen($name);
            $short = PhpEmission::shortClassName(ltrim($name, '\\'));
            if ($short === 'DateTimeImmutable') {
                $held .= 'string';
            } elseif (array_key_exists($short, $this->view->enumSchemas())) {
                $held .= $this->view->enumSchemas()[$short]['type'];
            } elseif ($this->heldTypes->isGeneratedDtoType($short) && !($depth === 1 && $short === $builtItem)) {
                // The hydrator leaves it the decoded JSON; `create()` stores the object it is given.
                $held .= $asBuilt ? $name : $name . '|array<string, mixed>';
            } else {
                $held .= $name;
            }
        }

        return $held;
    }

    /**
     * Whether a property holds a BUILT class beside scalars (`ProbeLynx|int`) and a key count or key
     * names stand beside its union — `{anyOf: [{type: object, properties: …}, {type: integer}],
     * maxProperties: 3}`. The class checks its own schema, which has no such keyword, and the interpreter
     * leaves a built object to it, so an object of four keys passed. Its payload is the built object's
     * data then, judged against the whole union.
     *
     * @param SchemaProperty $property
     */
    private function yii3CountsKeysOfABuiltUnionMember(array $property): bool
    {
        $constraints = $property['constraints'] ?? [];
        if (
            $this->parts->unionClassBesideScalars($property['type']) === null
            || (!is_array($constraints['oneOf'] ?? null) && !is_array($constraints['anyOf'] ?? null))
        ) {
            return false;
        }
        foreach (['minProperties', 'maxProperties', 'propertyNames', 'dependentRequired'] as $keyword) {
            if (array_key_exists($keyword, $constraints)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a union names a union interface beside other members — `Shape|string`, `Figure|Circle`.
     * The hydrator cannot build the interface, so the property holds the decoded object instead.
     */
    private function yii3HasUnionInterfaceMember(string $phpType): bool
    {
        $members = $this->unions->unionMembersBesideNull($phpType);
        if (count($members) < 2) {
            return false;
        }
        foreach ($members as $member) {
            if ($this->heldTypes->isUnionInterface($member)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A union's generated class declared FIRST: the hydrator tries the members in order, so with
     * `Level|Shade` it asked to build the enum from the object — `new` on an enum, an `Error` — and
     * with `bool|Shade` the native caster made the object `true`. An array is the class; any other
     * value is not, and falls through to the members after it.
     */
    private function yii3WithUnionClassFirst(string $type, string $phpType): string
    {
        $unionClass = $this->parts->unionClassBesideScalars($phpType);
        if ($unionClass === null || $this->heldTypes->isUnionInterface($unionClass)) {
            return $type;
        }
        $nullable = str_starts_with($type, '?');
        $members = explode('|', ltrim($type, '?'));
        $first = [];
        $rest = [];
        foreach ($members as $member) {
            if (PhpEmission::shortClassName(ltrim($member, '\\')) === $unionClass) {
                $first[] = $member;
            } else {
                $rest[] = $member;
            }
        }
        $reordered = implode('|', [...$first, ...$rest]);

        return $nullable ? '?' . $reordered : $reordered;
    }

    /**
     * Whether the property is an enum, or a union of enums and scalars, with no generated class and no
     * `array` among its members — the shapes an array payload could only be handed to the enum for.
     * `$besideDate` also admits a `DateTimeImmutable` member, whose `#[ToDateTime]` leaves an array as
     * it came.
     */
    private function yii3HoldsArrayForEnum(string $type, bool $besideDate = false): bool
    {
        if (str_contains($type, '<')) {
            return false;
        }
        $hasEnum = false;
        foreach (explode('|', ltrim($type, '?')) as $member) {
            $member = ltrim($member, '\\');
            if (array_key_exists($member, $this->view->enumSchemas())) {
                $hasEnum = true;
            } elseif (
                !in_array($member, ['string', 'int', 'float', 'bool', 'null'], true)
                && !($besideDate && $member === 'DateTimeImmutable')
            ) {
                return false;
            }
        }

        return $hasEnum;
    }

    /**
     * Where a property holds generated objects the hydrator did not build: `value` for the property
     * itself (typed by a union interface), `items` for the values of a list or map one level down,
     * null for neither.
     */
    private function yii3HoldsUnbuiltObjects(string $type): ?string
    {
        if (!str_contains($type, '<')) {
            return $this->heldTypes->isUnionInterface($type) ? 'value' : null;
        }
        if (preg_match('/^\??array<(string,\s*)?\??\\\?([A-Za-z_][A-Za-z0-9_\\\]*)>$/', $type, $match) !== 1) {
            return null;
        }
        $item = PhpEmission::shortClassName($match[2]);
        if (!$this->heldTypes->isGeneratedDtoType($item)) {
            return null;
        }

        // A list of plain classes is built by `#[Collection]`; a map of them, and a container of a union,
        // is not.
        return $match[1] !== '' || $this->heldTypes->isUnionInterface($item) ? 'items' : null;
    }

    /**
     * The enum a list or map holds the members of, one level deep: `array<Kind>`, `array<string, ?Kind>`.
     *
     * @return array{enum: string, nullableItem: bool}|null
     */
    private function yii3EnumContainerItem(string $type): ?array
    {
        if (preg_match('/^\??array<(?:(?:string|int|array-key),\s*)?(\?)?\\\?([A-Za-z_][A-Za-z0-9_\\\]*)>$/', $type, $match) !== 1) {
            return null;
        }
        $enum = PhpEmission::shortClassName($match[2]);

        return array_key_exists($enum, $this->view->enumSchemas())
            ? ['enum' => $enum, 'nullableItem' => $match[1] === '?']
            : null;
    }

    /**
     * The schema `default` of an optional property as a PHP expression, or null when there is none to
     * give. A container's is written as it is held: `[]`, or a list of scalars as listed — a default
     * naming objects, enum members or dates is not, since the property holds those in another form.
     *
     * @param SchemaProperty $property
     */
    private function yii3DefaultExpression(array $property, string $type, ?string $docType): ?string
    {
        if ($property['default'] === null || $this->unions->propertyIsRequiredOnInput($property)) {
            return null;
        }
        if ($docType !== null) {
            return str_contains($property['type'], '<') ? $this->yii3ContainerDefault($property) : null;
        }

        $raw = ltrim($property['type'], '?\\');
        $rendered = $this->details->renderDefaultValue($property['default'], $raw, $property['type']);
        if ($rendered === '') {
            return null;
        }
        $expression = substr($rendered, strlen(' = '));

        // The case is resolved against the enum's short name; the file may have to spell it otherwise.
        return array_key_exists($raw, $this->view->enumSchemas()) && str_starts_with($expression, $raw . '::')
            ? $type . substr($expression, strlen($raw))
            : $expression;
    }

    /**
     * A container default as the property holds it (`PropertyDetails::containerDefaultLiteral()`): `[]`
     * always, a list or a map of plain scalars as written; null for anything held in another form.
     *
     * @param SchemaProperty $property
     */
    private function yii3ContainerDefault(array $property): ?string
    {
        return $this->details->containerDefaultLiteral(default: $property['default'], declaredType: $property['type']);
    }

    /**
     * How one item of a list held as TEXT — in a query string, a path, a header or a cookie — reads as
     * the type its schema gives it, as a closure; `held` is the item type the property really holds.
     * Null for a body, and for items that are text anyway.
     *
     * @param SchemaProperty $property
     * @return array{cast: string, held: string, read: string}|null
     */
    private function yii3WireItemCast(array $property): ?array
    {
        $fromText = ($property['inQuery'] ?? false) === true
            || ($property['inPath'] ?? false) === true
            || ($property['inHeader'] ?? false) === true
            || ($property['inCookie'] ?? false) === true;
        $item = $this->heldTypes->listItemTypeOf($property['type']);
        if (!$fromText || $item === null) {
            return null;
        }

        $nullableItem = str_starts_with($item, '?');
        // A list of an enum holds its backing values: `?levels[]=2` is `"2"`, and the interpreter, which
        // checks the items' `enum`, found no `"2"` among `[1, 2, 3]`. The items read as the backing type;
        // a string-backed enum needs nothing.
        $readAs = ltrim($item, '?');
        if (array_key_exists($readAs, $this->view->enumSchemas())) {
            $readAs = $this->view->enumSchemas()[$readAs]['type'];
        }
        $cast = match ($readAs) {
            // `+ 0` reads digits past the range as a float, which the interpreter refuses; `(int)` made
            // them PHP_INT_MAX.
            'int' => "is_string(\$item) && preg_match('/^-?\\d+$/D', \$item) === 1 && is_int(\$item + 0) ? \$item + 0 : \$item",
            'float' => 'is_string($item) && is_numeric($item) ? (float)$item : $item',
            'bool' => "match (is_string(\$item) ? strtolower(\$item) : \$item) { 'true', '1', 'yes', 'on' => true, 'false', '0', 'no', 'off' => false, default => \$item }",
            default => null,
        };
        if ($cast === null) {
            return null;
        }

        return [
            'cast' => 'static fn(mixed $item): mixed => ' . $cast,
            'held' => $readAs . '|string' . ($nullableItem ? '|null' : ''),
            'read' => $readAs . 'Items',
        ];
    }
}
