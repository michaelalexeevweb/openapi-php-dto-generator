<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Command\Schema;

use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Service\DtoServiceSupport;

/**
 * What a generated class of each mode declares besides the document's properties, and the accessors it
 * writes for each property: the inventory a property's PHP name must clear. A property spelled like one
 * of them generated a class PHP refused to compile — `constraints` gave the getter `getConstraints()`
 * beside runtime's own static `getConstraints()`, `openApiListsAreArrays` a property beside the
 * interpreter's static flag of that name: "Cannot redeclare".
 *
 * A member added to a template, a trait or an emitter goes here. `ReservedMemberNameParityTest` names a
 * property after every entry and runs each mode through its real framework, and reflects the generated
 * classes for an accessor-shaped method this list misses.
 *
 * @internal
 */
final class ReservedMemberNames
{
    /**
     * The members each property brings, `%s` its PHP name with the first letter raised. Runtime also
     * writes `is<Name>In<Location>()` for a parameter named in several locations; that one is cleared
     * by the location suffix itself. laravel-data and yii3 declare the property `public`: its name is
     * the accessor, so only the methods listed here can collide.
     */
    public const array ACCESSORS = [
        GenerateDtoCommand::ATTRIBUTE_MODE_RUNTIME => ['get%s', 'is%sProvided', 'addItemTo%s', 'wireFormOf%s'],
        GenerateDtoCommand::ATTRIBUTE_MODE_SYMFONY => ['get%s', 'set%s', 'is%sProvided'],
        GenerateDtoCommand::ATTRIBUTE_MODE_LARAVEL => ['get%s', 'get%sAsDateTime', 'is%sProvided'],
        GenerateDtoCommand::ATTRIBUTE_MODE_LARAVEL_DATA => ['is%sProvided'],
        GenerateDtoCommand::ATTRIBUTE_MODE_YII3 => ['get%s', 'is%sProvided'],
    ];

    /**
     * The methods a class declares or inherits besides the accessors: its runtime contract or framework
     * hooks, the generated traits' entry points and the framework base class. Only an accessor-shaped
     * one (`get…`, `set…`, `is…Provided`) can meet a property's accessor; the rest are listed so a
     * property named after them is tested too. The traits' `openApi*` helpers carry `OpenApi` and fit
     * no accessor shape.
     *
     * yii3 does not rename the PROPERTY for one of its methods — the property is public and stays the
     * document's name; `Yii3Emitter` gives the getter a `Value` suffix instead.
     */
    public const array METHODS = [
        GenerateDtoCommand::ATTRIBUTE_MODE_RUNTIME => [
            // GeneratedDtoInterface
            'toArray', 'jsonSerialize', 'toJson', 'getNormalizationMap', 'getConstraints',
            // read by the runtime services
            'getObjectConstraints', 'getOpenApiSchema', 'getOpenApiRequestSchema', 'getRequestBodyMediaTypes',
            'getParameterStyles', 'getParameterAllowReserved', 'getParameterAllowEmptyValue',
            'getDiscriminatorPropertyName', 'getDiscriminatorMapping', 'hydrateFast',
            'undeclaredProperties', 'withUndeclaredProperties',
        ],
        GenerateDtoCommand::ATTRIBUTE_MODE_SYMFONY => ['create', 'validateOpenApiBody', 'toOpenApiValidationPayload'],
        GenerateDtoCommand::ATTRIBUTE_MODE_LARAVEL => [
            'create', 'rules', 'withValidator', 'fromValidated', 'withProvided', 'toArray', 'jsonSerialize',
            'normalizeOpenApiParameters', 'openApiNestedValidation', 'rawNodesAt', 'addOpenApiFieldError',
            // The FormRequest beside it (`rules`, `withValidator`, `validationData`, `toDto`) and what it
            // inherits (`validated`, `authorize`, `messages`, `attributes`, `all`, `input`, …) declare no
            // member per property: a property cannot meet them.
        ],
        GenerateDtoCommand::ATTRIBUTE_MODE_LARAVEL_DATA => [
            'from', 'rules', 'withValidator', 'validate', 'validateAndCreate', 'pipeline', 'prepareForPipeline',
            'transform', 'morph', 'toJson', 'toResponse', 'toArray', 'only', 'except', 'include', 'exclude',
            'additional', 'wrap', 'collect', 'with',
            // Spatie\LaravelData\Data
            'getAdditionalData', 'getDataContext', 'getPartialsContainer', 'getValidationRules', 'getWrap',
            'setDataContext', 'withResponseStatus',
        ],
        GenerateDtoCommand::ATTRIBUTE_MODE_YII3 => [
            // DataSetInterface, RulesProviderInterface, ValidatedInputInterface (AbstractInput)
            'getData', 'getRules', 'getPropertyValue', 'getValidationResult',
            'hasProperty', 'processValidationResult', 'withProvided', 'withoutProperty', 'jsonSerialize',
            'create', 'validateOpenApiBody', 'toOpenApiValidationPayload',
        ],
    ];

    /**
     * PHP's own method names. No accessor can be spelled like one — a property's PHP name holds no
     * underscore — and a laravel-data or yii3 property may share a method's name; listed for the test.
     */
    public const array MAGIC_METHODS = [
        '__construct', '__destruct', '__call', '__callStatic', '__get', '__set', '__isset', '__unset',
        '__sleep', '__wakeup', '__serialize', '__unserialize', '__toString', '__invoke', '__set_state',
        '__clone', '__debugInfo',
    ];

    /** The interpreter's static flags, in the validation trait or the class, and their wire-validation twins. */
    private const array INTERPRETER_PROPERTIES = [
        'openApiJsonShapesKnown', 'openApiListsAreArrays', 'openApiScalarsFromStrings', 'openApiRootClass',
        'openApiWireJsonShapesKnown', 'openApiWireListsAreArrays', 'openApiWireScalarsFromStrings', 'openApiWireRootClass',
        // The verdicts of one walk (5.4.0), in the class and in the wire validation trait.
        'openApiWalkVerdicts', 'openApiWireWalkVerdicts',
    ];

    /**
     * The properties a class declares besides the document's, static ones and its traits' included.
     * Symfony's kept-keys arrays (`receivedUndeclaredKeys`, `unreadQueryValues`) pick a free name
     * themselves; the `<property>Provided` flags are per property (`PropertyDetails::generatedMemberNames()`).
     */
    public const array PROPERTIES = [
        GenerateDtoCommand::ATTRIBUTE_MODE_RUNTIME => [
            'undeclaredProperties', DtoServiceSupport::RECEIVED_UNDECLARED_KEYS, DtoServiceSupport::RECEIVED_JSON_OBJECTS,
        ],
        GenerateDtoCommand::ATTRIBUTE_MODE_SYMFONY => self::INTERPRETER_PROPERTIES,
        GenerateDtoCommand::ATTRIBUTE_MODE_LARAVEL => [
            'providedOpenApiKeys', 'omitsUnsetNulls', 'receivedJsonObjectKeys', ...self::INTERPRETER_PROPERTIES,
        ],
        GenerateDtoCommand::ATTRIBUTE_MODE_LARAVEL_DATA => [
            'openApiAbsentDefaults', 'openApiJsonObjects', ...self::INTERPRETER_PROPERTIES,
        ],
        GenerateDtoCommand::ATTRIBUTE_MODE_YII3 => ['openApiValidationMemo', ...self::INTERPRETER_PROPERTIES],
    ];

    /**
     * The PHP property names, lower-cased, a property of this mode cannot take: the members above, and
     * the names whose accessor would be spelled like one of the class's methods (`constraints` for
     * runtime's `getConstraints()`). Not yii3's methods: there the getter takes the suffix.
     *
     * @return array<string, true>
     */
    public static function propertyNames(string $mode): array
    {
        $names = [];
        foreach (self::PROPERTIES[$mode] ?? [] as $property) {
            $names[strtolower($property)] = true;
        }
        if ($mode === GenerateDtoCommand::ATTRIBUTE_MODE_YII3) {
            return $names;
        }
        foreach (self::METHODS[$mode] ?? [] as $method) {
            foreach (self::propertiesWhoseAccessorIs(mode: $mode, method: $method) as $property) {
                $names[$property] = true;
            }
        }

        return $names;
    }

    /**
     * The property names, lower-cased, one of whose accessors is spelled `$method`.
     *
     * @return list<string>
     */
    public static function propertiesWhoseAccessorIs(string $mode, string $method): array
    {
        $method = strtolower($method);
        $properties = [];
        foreach (self::ACCESSORS[$mode] ?? [] as $accessor) {
            [$prefix, $suffix] = array_map('strtolower', explode('%s', $accessor));
            $length = strlen($method) - strlen($prefix) - strlen($suffix);
            if ($length > 0 && str_starts_with($method, $prefix) && str_ends_with($method, $suffix)) {
                $properties[] = substr($method, strlen($prefix), $length);
            }
        }

        return $properties;
    }

    /**
     * The accessor a reader of the class calls for the property: its getter, or the public property.
     */
    public static function accessorOf(string $mode, string $propertyName): string
    {
        return in_array('get%s', self::ACCESSORS[$mode] ?? [], true)
            ? 'get' . ucfirst($propertyName) . '()'
            : '$' . $propertyName;
    }
}
