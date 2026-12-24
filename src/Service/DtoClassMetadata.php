<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Service;

use DateTimeImmutable;
use LogicException;
use PhpToken;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionProperty;
use ReflectionUnionType;
use RuntimeException;
use Symfony\Component\HttpFoundation\File\UploadedFile;

use function array_filter;
use function array_key_exists;
use function array_key_first;
use function array_map;
use function array_unique;
use function array_values;
use function call_user_func;
use function class_exists;
use function count;
use function ctype_space;
use function end;
use function enum_exists;
use function explode;
use function file_get_contents;
use function implode;
use function in_array;
use function is_array;
use function is_bool;
use function is_callable;
use function is_numeric;
use function is_string;
use function lcfirst;
use function ltrim;
use function max;
use function method_exists;
use function ord;
use function preg_match;
use function preg_match_all;
use function preg_split;
use function rtrim;
use function sprintf;
use function str_contains;
use function str_ends_with;
use function str_starts_with;
use function strlen;
use function strpos;
use function strrpos;
use function strtolower;
use function strtoupper;
use function substr;
use function trim;
use function ucfirst;

/**
 * What the deserializer reads off a DTO class once: its constructor parameters and where each is read from,
 * the emitted constraint, normalization and parameter-style metadata, the item types its normalization map
 * names (a hand-written class: its docblocks) and the temporal formats of its fields. Derived from the class alone and cached per process, never from a
 * request — the static caches below are the deserializer's only shared state.
 *
 * @phpstan-type ParamMeta array{
 *   name: string,
 *   requestFieldName: string,
 *   typeNames: list<string>,
 *   allowsNull: bool,
 *   isRequired: bool,
 *   hasDefaultValue: bool,
 *   defaultValue: mixed,
 *   schemaAllowsNull: bool,
 *   arrayItemType: string|null,
 *   untypedListItems: array<string, mixed>|null,
 *   nestedArrayItemType: string|null,
 *   openApiFormat: string|null,
 *   allowsAssociativeArray: bool,
 *   alsoAllowsJsonList: bool,
 *   temporalFormat: string|null,
 *   arrayItemTemporalFormat: string|null,
 *   fieldConstraints: array<string,mixed>|null,
 *   readOnly: bool,
 *   sourceConstraint: string|null,
 *   arrayDelimiter: non-empty-string|null,
 *   parameterStyle: string|null,
 *   parameterExplode: bool|null,
 *   allowReserved: bool,
 *   allowEmptyValue: bool|null,
 *   contentJson: bool,
 *   formEncodedString: bool,
 *   arrayItemsNullable: bool,
 *   nestedArrayItemsNullable: bool,
 * }
 * @phpstan-type DtoMeta array{
 *   reflection: ReflectionClass<object>,
 *   hasConstructor: bool,
 *   declaresRules: bool,
 *   plainBodyOnly: bool,
 *   jsonOnlyBody: bool,
 *   readsBody: bool,
 *   params: list<ParamMeta>,
 *   providedProperties: array<string, ReflectionProperty|null>,
 *   requestFieldNames: array<string, true>,
 *   fastCast: array{byName: array<string, mixed>}|null,
 * }
 *
 * @internal
 */
final class DtoClassMetadata
{
    // A union whose branches are `format: date` and `format: date-time` — one getter, two wire shapes.
    // Not an OpenAPI format: it only ever travels from resolveOpenApiFormat() to the temporal parser.
    public const string FORMAT_DATE_OR_DATE_TIME = 'date|date-time';

    // How deep the union readers follow a branch into its own `allOf`/`oneOf`/`anyOf`: far
    // beyond any document written by hand, and a bound on a schema that nests without end.
    public const int MAX_UNION_BRANCH_DEPTH = 16;

    /**
     * The type names of a docblock that are no class: a union of item types naming one of them is not a
     * union of classes ({@see itemTypeFromDocComment()}).
     */
    private const array BUILTIN_DOC_TYPES = ['int', 'float', 'string', 'bool', 'array', 'list', 'mixed', 'object', 'iterable', 'callable', 'true', 'false', 'null', 'void', 'never', 'self', 'static'];

    // -----------------------------------------------------------------------
    // Static per-class reflection caches (populated once, shared across all
    // instances and requests within the same PHP worker process).
    //
    // Safe under a long-running runtime (Swoole / RoadRunner / FrankenPHP), and the
    // reason is idempotence rather than locking: every entry is derived from the
    // CLASS alone — reflection, the emitted metadata constants, the schema literals —
    // so two coroutines racing on the first request for the same class compute the
    // same value and write the same value. There is no read-modify-write anywhere in
    // here, so a lost update cannot lose anything. What must NOT move into this block
    // is anything derived from a REQUEST; decoded payloads are local to each call.
    // -----------------------------------------------------------------------

    /** @var array<class-string, ReflectionClass<object>> */
    private static array $reflectionCache = [];

    /**
     * Comprehensive per-class DTO metadata: constructor params + inRequest flag properties.
     *
     * @var array<class-string, DtoMeta>
     */
    private static array $dtoMetaCache = [];

    /** @var array<class-string, array<string, array<string, mixed>>> */
    private static array $constraintsCache = [];

    /** @var array<class-string, array<string, array<array-key, mixed>>> */
    private static array $normalizationMetadataCache = [];

    /** @var array<class-string, array<string, mixed>> Schema-level keywords, per class. */
    private static array $objectConstraintsCache = [];

    /** @var array<class-string, array<string, string>> */
    private static array $aliasesCache = [];

    /** @var array<string, array<string, true>> JSON names each generated class declares, see `declaredWireNamesOf()` */
    private static array $declaredWireNamesCache = [];

    /**
     * Maps a declared type name to its cast "kind", computed once per type name per
     * process. Avoids enum_exists()/class_exists() calls on every cast value/element.
     *
     * @var array<string, string>
     */
    private static array $typeKindCache = [];

    /**
     * Cache of `use` imports parsed from each DTO source file, keyed by absolute filename.
     *
     * @var array<string, array<string, string>>
     */
    private static array $fileImportsCache = [];

    /**
     * @template T of object
     * @param class-string<T> $class
     * @return ReflectionClass<T>
     */
    public function reflectionOf(string $class): ReflectionClass
    {
        /** @var ReflectionClass<T> $reflection */
        $reflection = self::$reflectionCache[$class] ??= new ReflectionClass($class);

        return $reflection;
    }

    /**
     * The class's metadata, built once per process.
     *
     * @param ReflectionClass<object> $reflection
     * @param class-string $dtoClass
     * @return DtoMeta
     */
    public function dtoMetaOf(ReflectionClass $reflection, string $dtoClass): array
    {
        return self::$dtoMetaCache[$dtoClass] ??= $this->buildDtoMeta(reflection: $reflection, dtoClass: $dtoClass);
    }

    /**
     * {@see dtoMetaOf()} by the class name alone — its reflection is in it: one lookup per object built.
     *
     * @param class-string $dtoClass
     * @return DtoMeta
     */
    public function metaOf(string $dtoClass): array
    {
        return self::$dtoMetaCache[$dtoClass] ??= $this->buildDtoMeta(reflection: $this->reflectionOf($dtoClass), dtoClass: $dtoClass);
    }

    /**
     * The JSON names a generated class declares a property for, read once per class.
     *
     * @return array<string, true>
     */
    public function declaredWireNamesOf(string $class): array
    {
        return self::$declaredWireNamesCache[$class] ??= $this->declaredWireNames($class);
    }

    /**
     * Whether a `Content-Type` names a JSON document.
     *
     * `application/json` and every structured-suffix type built on it: `application/merge-patch+json`
     * (RFC 7396, which is what a PATCH endpoint usually sends), `application/hal+json`,
     * `application/vnd.acme.v1+json`. Until 2.15.18 the check was `str_contains(…, 'application/json')`,
     * so all of those read as "not JSON": the body was never decoded and every required property came
     * back "not found in request" — a whole endpoint dead for a header the document never forbade.
     * `DtoValidator` already had this rule for `contentMediaType`; this is the same rule, not a second
     * one.
     */
    public function isJsonMediaType(string $contentType): bool
    {
        $normalized = strtolower(trim(explode(';', $contentType)[0]));

        return $normalized === 'application/json' || str_ends_with($normalized, '+json');
    }

    /**
     * Builds and returns the complete per-class metadata array used by deserialize().
     * Called exactly once per DTO class per PHP process; result is stored in $dtoMetaCache.
     *
     * @param ReflectionClass<object> $reflection
     * @return DtoMeta
     */
    private function buildDtoMeta(ReflectionClass $reflection, string $dtoClass): array
    {
        $constructor = $reflection->getConstructor();
        if ($constructor === null) {
            return [
                'reflection' => $reflection,
                'hasConstructor' => false,
                // Never asked: a class without a constructor is refused before its rules are.
                'declaresRules' => false,
                'plainBodyOnly' => true,
                'jsonOnlyBody' => false,
                'readsBody' => true,
                'params' => [],
                'providedProperties' => [],
                'requestFieldNames' => [],
                'fastCast' => null,
            ];
        }

        $aliases = $this->resolveOpenApiPropertyAliases($reflection);
        $constraints = $this->resolveOpenApiConstraints($reflection);
        // Per-property OpenAPI source binding (path/query/header/cookie). Properties
        // absent from the map — request-body and plain component-schema fields — keep
        // the permissive waterfall. Null when the DTO predates this metadata.
        $parameterSources = $this->resolveParameterSources($reflection);
        // Per-property OpenAPI serialization style/explode — drives delimited-array
        // splitting for query/header/cookie params. Empty for legacy DTOs.
        $parameterStyles = $this->resolveParameterStyles($reflection);
        $parameterAllowReserved = $this->resolveParameterAllowReserved($reflection);
        $parameterAllowEmptyValue = $this->resolveParameterAllowEmptyValue($reflection);

        $params = [];
        $providedProperties = [];

        foreach ($constructor->getParameters() as $param) {
            $paramName = $param->getName();
            $params[] = $this->buildParamMeta(
                reflection: $reflection,
                param: $param,
                dtoClass: $dtoClass,
                requestFieldName: $aliases[$paramName] ?? $paramName,
                fieldConstraints: $constraints[$paramName] ?? null,
                sourceConstraint: $parameterSources[$paramName] ?? null,
                styleEntry: $parameterStyles[$paramName] ?? null,
                allowReserved: ($parameterAllowReserved[$paramName] ?? false) === true,
                allowEmptyValue: $parameterAllowEmptyValue[$paramName] ?? null,
            );

            $providedProperties[$paramName] = $this->resolveReflectionProperty(
                reflection: $reflection,
                propName: $this->resolveTrackingFlagPropertyName(reflection: $reflection, paramName: $paramName, suffixes: ['Provided']),
            );
        }

        // A class whose every declared request-body media type is JSON, and which reads no parameter
        // from a bound source. Such a body has exactly one place to come from — see
        // `declaresJsonOnlyBody()` and its use in `deserializeInternal()`.
        $jsonOnlyBody = $this->declaresJsonOnlyBody($reflection);
        foreach ($params as $param) {
            if ($param['sourceConstraint'] !== null) {
                $jsonOnlyBody = false;
                break;
            }
        }

        // Whether anything of this class comes from the body: a property no OpenAPI parameter binds,
        // or a request body the class declares. A class of path, query, header and cookie parameters
        // only — the one the generator emits for an operation's parameters — reads none, and its
        // request may carry a body of any shape: a JSON list beside them is read with
        // `deserializeCollection()`, and refusing it here ("JSON body must be an object") stopped the
        // parameters from being read at all.
        // A class of no property at all — a free-form object, `{type: object, minProperties: 1}` — is no
        // class of parameters: what it is judged on is the body. Read as none, it was judged as `{}` when
        // handed to `deserialize()` without a request body of its own: `{"z": 1}` was refused by
        // `minProperties: 1`, and `maxProperties` / `propertyNames` never saw a key.
        $readsBody = $params === [] || $this->requestBodyMediaTypes($reflection) !== null;
        foreach ($params as $param) {
            if ($param['sourceConstraint'] === null) {
                $readsBody = true;
                break;
            }
        }

        $requestFieldNames = [];
        foreach ($params as $param) {
            $requestFieldNames[$param['requestFieldName']] = true;
        }

        $meta = [
            'reflection' => $reflection,
            'hasConstructor' => true,
            // Whether the class states any rule, of a field or of the object — see
            // `DtoWireJudge::assertJudgedByAWireSchema()`, asked for every object built.
            'declaresRules' => $constraints !== [] || $this->resolveOpenApiObjectConstraints($reflection) !== [],
            'plainBodyOnly' => $this->isPlainBodyOnly($params),
            'jsonOnlyBody' => $jsonOnlyBody,
            'readsBody' => $readsBody,
            'params' => $params,
            'providedProperties' => $providedProperties,
            'requestFieldNames' => $requestFieldNames,
            'fastCast' => null,
        ];
        // What the fast path works out once per class: whether the class has its own hydrator, and the
        // parameter metadata keyed by request field name. Deliberately not the casting closure — that one
        // is bound to a DtoDeserializer, and a process-wide cache handed the second instance's work to the
        // first instance's validator.
        $meta['fastCast'] = self::resolveFastCastMeta($reflection, $meta);

        return $meta;
    }

    /**
     * The metadata of one constructor parameter: its types, its item types and how the request
     * carries it.
     *
     * @param ReflectionClass<object> $reflection
     * @param array<string, mixed>|null $fieldConstraints
     * @param array{style: string, explode: bool}|null $styleEntry
     * @return ParamMeta
     */
    private function buildParamMeta(
        ReflectionClass $reflection,
        ReflectionParameter $param,
        string $dtoClass,
        string $requestFieldName,
        ?array $fieldConstraints,
        ?string $sourceConstraint,
        ?array $styleEntry,
        bool $allowReserved,
        ?bool $allowEmptyValue,
    ): array {
        $paramName = $param->getName();
        $hasDefaultValue = $param->isDefaultValueAvailable();
        $allowsAssociativeArray = $this->allowsAssociativeArray($fieldConstraints);
        $alsoAllowsJsonList = $allowsAssociativeArray && is_array($fieldConstraints) && !DtoServiceSupport::admitsObjectContainerOnly($fieldConstraints);
        $openApiFormat = $this->resolveOpenApiFormat($fieldConstraints);
        $allowsNull = $param->getType()?->allowsNull() ?? false;
        $isRequired = $this->resolveParameterRequiredFlag(
            reflection: $reflection,
            paramName: $paramName,
            allowsNull: $allowsNull,
            hasDefaultValue: $hasDefaultValue,
        );
        $schemaAllowsNull = $this->resolveSchemaAllowsNull(
            reflection: $reflection,
            paramName: $paramName,
            phpAllowsNull: $allowsNull,
        );

        $typeNames = $this->declaredTypeNames(param: $param, dtoClass: $dtoClass);

        // A schema with no `type` admits every JSON value, null included: optionality has no say.
        // What else it asserts — `enum`, `const`, `not` — the constraint check still runs on null.
        if (
            $typeNames === ['mixed']
            && !array_key_exists('type', $fieldConstraints ?? [])
            && !array_key_exists('nullable', $fieldConstraints ?? [])
        ) {
            $schemaAllowsNull = true;
        }

        $items = $this->arrayItemMeta(
            reflection: $reflection,
            paramName: $paramName,
            typeNames: $typeNames,
            fieldConstraints: $fieldConstraints,
        );
        $arrayItemType = $items['arrayItemType'];

        // Pre-compute temporal format for DateTimeImmutable fields.
        $temporalFormat = in_array(DateTimeImmutable::class, $typeNames, true)
            ? $this->resolveTemporalFormat(
                reflection: $reflection,
                paramName: $paramName,
                openApiFormat: $openApiFormat,
            )
            : null;

        // A list whose item has no PHP type of its own — a union of scalars (`items: {oneOf: [integer, …]}`)
        // — is still a list on the wire: read like any other, its text items read as the item schema says.
        $untypedListItems = $arrayItemType === null && $typeNames === ['array'] && !$allowsAssociativeArray
            ? $items['itemsConstraints']
            : null;
        $arrayDelimiter = ($arrayItemType !== null || $untypedListItems !== null) && $styleEntry !== null
            ? $this->resolveStyleDelimiter($styleEntry['style'], $styleEntry['explode'])
            : null;

        return [
            'name' => $paramName,
            'requestFieldName' => $requestFieldName,
            'typeNames' => $typeNames,
            'allowsNull' => $allowsNull,
            'isRequired' => $isRequired,
            'hasDefaultValue' => $hasDefaultValue,
            'defaultValue' => $hasDefaultValue ? $param->getDefaultValue() : null,
            'schemaAllowsNull' => $schemaAllowsNull,
            'arrayItemType' => $arrayItemType,
            'untypedListItems' => $untypedListItems,
            'nestedArrayItemType' => $items['nestedArrayItemType'],
            'openApiFormat' => $openApiFormat,
            'allowsAssociativeArray' => $allowsAssociativeArray,
            'alsoAllowsJsonList' => $alsoAllowsJsonList,
            'temporalFormat' => $temporalFormat,
            'arrayItemTemporalFormat' => $items['arrayItemTemporalFormat'],
            'fieldConstraints' => $fieldConstraints,
            'readOnly' => ($fieldConstraints['readOnly'] ?? false) === true,
            'sourceConstraint' => $sourceConstraint,
            'arrayDelimiter' => $arrayDelimiter,
            'parameterStyle' => $styleEntry['style'] ?? null,
            'parameterExplode' => $styleEntry['explode'] ?? null,
            'allowReserved' => $allowReserved,
            'allowEmptyValue' => $allowEmptyValue,
            // A content:application/json parameter carries the 'json' style sentinel: its raw
            // string value is JSON-decoded before casting (see the deserialize() loop).
            'contentJson' => ($styleEntry['style'] ?? null) === 'json',
            // OAS 3.2 `in: querystring` with a form media type: the raw string is form-decoded.
            'formEncodedString' => ($styleEntry['style'] ?? null) === 'querystring',
            'arrayItemsNullable' => $items['arrayItemsNullable'],
            'nestedArrayItemsNullable' => $items['nestedArrayItemsNullable'],
        ];
    }

    /**
     * The type names a constructor parameter declares, without `null` and the internal "unset" marker;
     * `mixed` where it names none.
     *
     * @return non-empty-list<string>
     */
    private function declaredTypeNames(ReflectionParameter $param, string $dtoClass): array
    {
        $paramType = $param->getType();
        $typeNames = [];
        if ($paramType instanceof ReflectionNamedType) {
            if (!$this->isInternalUnsetValueType($paramType->getName())) {
                $typeNames[] = $paramType->getName();
            }
        } elseif ($paramType instanceof ReflectionUnionType) {
            foreach ($paramType->getTypes() as $unionType) {
                if (!$unionType instanceof ReflectionNamedType) {
                    continue;
                }
                if ($unionType->getName() === 'null' || $this->isInternalUnsetValueType($unionType->getName())) {
                    continue;
                }
                $typeNames[] = $unionType->getName();
            }
        } else {
            // Unsupported intersection / no-type-hint param – surface the error immediately.
            throw new RuntimeException(
                message: "Parameter \${$param->getName()} in {$dtoClass} has unsupported type.",
            );
        }

        return $typeNames === [] ? ['mixed'] : $typeNames;
    }

    /**
     * What an array parameter's items are: their type, the type one level further, whether null can
     * reach either, the format of a date item and the item schema itself.
     *
     * @param ReflectionClass<object> $reflection
     * @param list<string> $typeNames
     * @param array<string, mixed>|null $fieldConstraints
     * @return array{
     *   arrayItemType: string|null,
     *   nestedArrayItemType: string|null,
     *   arrayItemsNullable: bool,
     *   nestedArrayItemsNullable: bool,
     *   arrayItemTemporalFormat: string|null,
     *   itemsConstraints: array<string, mixed>|null,
     * }
     */
    private function arrayItemMeta(
        ReflectionClass $reflection,
        string $paramName,
        array $typeNames,
        ?array $fieldConstraints,
    ): array {
        $arrayItemType = in_array('array', $typeNames, true)
            ? $this->resolveArrayItemType(reflection: $reflection, paramName: $paramName)
            : null;
        $nestedArrayItemType = in_array($arrayItemType, ['array', 'list', 'container'], true)
            ? $this->resolveNestedArrayItemType(reflection: $reflection, paramName: $paramName)
            : null;
        // The declared item type answers as well as the schema: the generator types an item `?X` when
        // null can reach it, however the schema spells that (`allOf: [{items: {type: [array, "null"]}}, …]`
        // carries no `items` at its top, and null was refused after the body was judged valid).
        $arrayItemsNullable = $this->resolveArrayItemsNullable($fieldConstraints)
            || ($arrayItemType !== null && $this->declaredItemAdmitsNull(reflection: $reflection, paramName: $paramName));
        // One hop further: the `?Node` of `array<array<?Node>>`. Without it the inner null was cast
        // as an object and refused before the constraints, which allow it, were ever read.
        $itemSchema = $this->itemSchemaOf($fieldConstraints);
        // An item the schema lets be EITHER container — `anyOf: [{type: array}, {type: object}]` — is
        // read as either, whichever form the declaration spelled: `array<mixed>` refused the object.
        if (
            in_array($arrayItemType, ['array', 'list'], true)
            && is_array($itemSchema)
            && $this->allowsAssociativeArray($itemSchema)
            && !DtoServiceSupport::admitsObjectContainerOnly($itemSchema)
        ) {
            $arrayItemType = 'container';
        }
        $nestedArrayItemsNullable = is_array($itemSchema) && $this->resolveArrayItemsNullable($itemSchema);

        // Pre-compute temporal format for DateTimeImmutable[] array items and map values.
        // The items schema (fieldConstraints['items']) or the value schema of a map
        // (fieldConstraints['additionalProperties']) may carry format: date, which must be
        // propagated so date-only strings are accepted without a time component. Read from the
        // getter's docblock alone, a map value `anyOf: [{format: date}, {type: 'null'}]` — which
        // carries none — was parsed as a date-time: every date refused, every date-time accepted.
        $itemsConstraints = is_array($itemSchema) ? $itemSchema : null;
        $arrayItemTemporalFormat = ($arrayItemType === DateTimeImmutable::class)
            ? $this->resolveTemporalFormat(
                reflection: $reflection,
                paramName: $paramName,
                openApiFormat: $this->resolveOpenApiFormat($itemsConstraints) ?? $this->patternValueFormat($fieldConstraints),
            )
            : null;

        return [
            'arrayItemType' => $arrayItemType,
            'nestedArrayItemType' => $nestedArrayItemType,
            'arrayItemsNullable' => $arrayItemsNullable,
            'nestedArrayItemsNullable' => $nestedArrayItemsNullable,
            'arrayItemTemporalFormat' => $arrayItemTemporalFormat,
            'itemsConstraints' => $itemsConstraints,
        ];
    }

    /**
     * Whether every property is a PLAIN BODY field: no bound source, no serialization style, no
     * delimiter, no content/form decoding, no empty-value rule. `deserializeInternal()` uses it
     * to skip a branch group those flags gate — provably dead for such a class. Computed once
     * per class, with the rest of the metadata.
     *
     * @param list<ParamMeta> $params
     */
    private function isPlainBodyOnly(array $params): bool
    {
        // Belt and braces, deliberately. Every OpenAPI parameter carries a source (`in:` is
        // mandatory), so the first clause already excludes each property the others describe —
        // mutation testing showed the remaining six can be dropped one at a time without any test
        // noticing, which is a property of the DATA, not a gap in coverage. They stay because they
        // state what makes a class ineligible, and because the first clause resting alone would make
        // "a parameter always has a source" an invariant nothing checks.
        foreach ($params as $param) {
            if (
                $param['sourceConstraint'] !== null
                || $param['allowReserved']
                || $param['allowEmptyValue'] === false
                || $param['formEncodedString']
                || $param['contentJson']
                || $param['parameterStyle'] !== null
                || $param['arrayDelimiter'] !== null
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether the class says it arrives as a request body in JSON media types only.
     *
     * Read from `getRequestBodyMediaTypes()`, which runtime mode emits on the class an operation names
     * as its body — and only where the class declares it itself: a subclass inherits the method
     * without being anyone's body. A class with no such method (a nested or response component, a
     * hand-written DTO, one generated before the method existed) says nothing, and keeps the
     * permissive lookup. So does one also declared under a form or multipart type, whose fields ARE
     * form fields.
     *
     * @param ReflectionClass<object> $reflection
     */
    private function declaresJsonOnlyBody(ReflectionClass $reflection): bool
    {
        $mediaTypes = $this->requestBodyMediaTypes($reflection);
        if ($mediaTypes === null) {
            return false;
        }

        foreach ($mediaTypes as $mediaType) {
            if (!is_string($mediaType) || !$this->isJsonMediaType($mediaType)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The request-body media types the class itself declares (`getRequestBodyMediaTypes()`), or null
     * when it declares none.
     *
     * @param ReflectionClass<object> $reflection
     * @return non-empty-array<array-key, mixed>|null
     */
    private function requestBodyMediaTypes(ReflectionClass $reflection): ?array
    {
        if (!$reflection->hasMethod('getRequestBodyMediaTypes')) {
            return null;
        }

        $method = $reflection->getMethod('getRequestBodyMediaTypes');
        if (!$method->isStatic() || $method->getDeclaringClass()->getName() !== $reflection->getName()) {
            return null;
        }

        $mediaTypes = $method->invoke(null);

        return is_array($mediaTypes) && $mediaTypes !== [] ? $mediaTypes : null;
    }

    /**
     * The properties bound to one OpenAPI request source (path/query/header/cookie/querystring), read
     * off the `in` of each `getNormalizationMap()` row. A body field — `in: body` — and every property
     * of a class with no map (hand-written, nested component) keeps the permissive waterfall.
     *
     * @param ReflectionClass<object> $reflection
     * @return array<string, string>
     */
    private function resolveParameterSources(ReflectionClass $reflection): array
    {
        $result = [];
        foreach ($this->resolveNormalizationMetadata($reflection) as $propertyName => $metadata) {
            $location = $metadata['in'] ?? null;
            if (is_string($location) && $location !== 'body') {
                $result[$propertyName] = $location;
            }
        }

        return $result;
    }

    /**
     * The `metadata` of each `getNormalizationMap()` row, by property name; empty for a class with no
     * map. Where the generated class says what the document says — `required`, `in` — the
     * deserializer reads it here instead of guessing it from the PHP signature.
     *
     * @param ReflectionClass<object> $reflection
     * @return array<string, array<array-key, mixed>>
     */
    private function resolveNormalizationMetadata(ReflectionClass $reflection): array
    {
        $className = $reflection->getName();
        if (array_key_exists($className, self::$normalizationMetadataCache)) {
            return self::$normalizationMetadataCache[$className];
        }

        $method = $this->resolveMetadataMethod(className: $className, candidateMethods: ['getNormalizationMap']);
        $map = $method !== null ? call_user_func($method) : null;
        $result = [];
        foreach (is_array($map) ? $map : [] as $propertyName => $row) {
            if (is_string($propertyName) && is_array($row) && is_array($row['metadata'] ?? null)) {
                $result[$propertyName] = $row['metadata'];
            }
        }

        return self::$normalizationMetadataCache[$className] = $result;
    }

    /**
     * Reads the optional getParameterStyles() metadata describing each parameter's
     * OpenAPI serialization style/explode. Returns an empty map when the DTO does not
     * declare it (legacy / hand-written DTOs) so no array splitting is attempted.
     *
     * @param ReflectionClass<object> $reflection
     * @return array<string, array{style: string, explode: bool}>
     */
    private function resolveParameterStyles(ReflectionClass $reflection): array
    {
        $method = $this->resolveMetadataMethod(
            className: $reflection->getName(),
            candidateMethods: ['getParameterStyles'],
        );
        if ($method === null) {
            return [];
        }

        $styles = call_user_func($method);
        if (!is_array($styles)) {
            return [];
        }

        $result = [];
        foreach ($styles as $propertyName => $entry) {
            if (!is_string($propertyName) || !is_array($entry)) {
                continue;
            }
            $style = $entry['style'] ?? null;
            $explode = $entry['explode'] ?? null;
            if (is_string($style) && is_bool($explode)) {
                $result[$propertyName] = ['style' => $style, 'explode' => $explode];
            }
        }

        return $result;
    }

    /**
     * Reads the optional getParameterAllowReserved() metadata that marks query params
     * whose raw value should preserve literal plus signs.
     *
     * @param ReflectionClass<object> $reflection
     * @return array<string, bool>
     */
    private function resolveParameterAllowReserved(ReflectionClass $reflection): array
    {
        $method = $this->resolveMetadataMethod(
            className: $reflection->getName(),
            candidateMethods: ['getParameterAllowReserved'],
        );
        if ($method === null) {
            return [];
        }

        $allowReserved = call_user_func($method);
        if (!is_array($allowReserved)) {
            return [];
        }

        $result = [];
        foreach ($allowReserved as $propertyName => $enabled) {
            if (is_string($propertyName) && $enabled === true) {
                $result[$propertyName] = true;
            }
        }

        return $result;
    }

    /**
     * Reads the optional getParameterAllowEmptyValue() metadata that marks query params
     * whose empty string value is explicitly allowed by the spec.
     *
     * @param ReflectionClass<object> $reflection
     * @return array<string, bool>
     */
    private function resolveParameterAllowEmptyValue(ReflectionClass $reflection): array
    {
        $method = $this->resolveMetadataMethod(
            className: $reflection->getName(),
            candidateMethods: ['getParameterAllowEmptyValue'],
        );
        if ($method === null) {
            return [];
        }

        $allowEmptyValue = call_user_func($method);
        if (!is_array($allowEmptyValue)) {
            return [];
        }

        $result = [];
        foreach ($allowEmptyValue as $propertyName => $enabled) {
            // Both states are meaningful here: `false` is an explicit prohibition, not a default.
            if (is_string($propertyName) && is_bool($enabled)) {
                $result[$propertyName] = $enabled;
            }
        }

        return $result;
    }

    /**
     * Resolves the delimiter used to split a single string into array elements for the
     * given OpenAPI style/explode, or null when no splitting applies (the value is
     * already an array from Symfony query parsing, or the style is object-shaped).
     *
     * @return non-empty-string|null
     */
    private function resolveStyleDelimiter(?string $style, ?bool $explode): ?string
    {
        return match ($style) {
            // simple (header default): comma-separated regardless of explode.
            'simple' => ',',
            'spaceDelimited' => ' ',
            'pipeDelimited' => '|',
            // form with explode=true arrives as repeated keys (Symfony already
            // arrayifies); only the non-exploded form uses comma separation. OAS 3.2 `cookie` is
            // form spelled as a `Cookie` header, so it splits the same way.
            'form', 'cookie' => $explode === true ? null : ',',
            // deepObject and unknown styles: no scalar splitting.
            default => null,
        };
    }

    /**
     * Whether the document lists the property in `required`: the `required` of its
     * `getNormalizationMap()` row. Only a class with no such row — hand-written, or not generated by
     * runtime mode — falls back to the PHP signature, where a non-null argument without a default is
     * the closest guess. A required NULLABLE field is the case the guess gets wrong, so it never
     * decides for a generated class.
     *
     * @param ReflectionClass<object> $reflection
     */
    private function resolveParameterRequiredFlag(
        ReflectionClass $reflection,
        string $paramName,
        bool $allowsNull,
        bool $hasDefaultValue,
    ): bool {
        return $this->requiredFromMap($reflection, $paramName) ?? (!$allowsNull && !$hasDefaultValue);
    }

    /**
     * @param ReflectionClass<object> $reflection
     */
    private function requiredFromMap(ReflectionClass $reflection, string $paramName): ?bool
    {
        $required = $this->resolveNormalizationMetadata($reflection)[$paramName]['required'] ?? null;

        return is_bool($required) ? $required : null;
    }

    /**
     * The JSON names a generated class declares a property for.
     *
     * @return array<string, true>
     */
    private function declaredWireNames(string $class): array
    {
        if (!method_exists($class, 'getNormalizationMap')) {
            return [];
        }
        $names = [];
        $map = $class::getNormalizationMap();
        foreach (is_array($map) ? $map : [] as $phpName => $entry) {
            $openApiName = is_array($entry) && is_array($entry['metadata'] ?? null) ? ($entry['metadata']['openApiName'] ?? null) : null;
            $names[is_string($openApiName) ? $openApiName : (string)$phpName] = true;
        }

        return $names;
    }

    /**
     * @param ReflectionClass<object> $reflection
     */
    private function resolveReflectionProperty(ReflectionClass $reflection, ?string $propName): ?ReflectionProperty
    {
        return $propName !== null ? $this->findPropertyInHierarchy($reflection, $propName) : null;
    }

    /**
     * A property of the class OR of any class it extends.
     *
     * `ReflectionClass::hasProperty()` and `::getProperty()` do not see a PRIVATE property of a
     * parent, and every generated property is private — so on an `allOf` child, which extends the
     * base class the composition resolved to, the base's properties were invisible: the item type
     * read off their docblock came back null and the elements of an array were handed to the
     * constructor exactly as `json_decode()` produced them (a string where the DTO declares an enum,
     * a `stdClass` where it declares a nested DTO). The tracking flags went the same way: the
     * `…Provided` property could not be found, so it was never reset and `isXProvided()` answered
     * true for a field the payload never carried.
     *
     * A `ReflectionProperty` obtained from the DECLARING class reads and writes the value on an
     * instance of the child perfectly well; it is only the lookup that stops at the class itself.
     *
     * @param ReflectionClass<object> $reflection
     */
    private function findPropertyInHierarchy(ReflectionClass $reflection, string $name): ?ReflectionProperty
    {
        for ($class = $reflection; $class !== false; $class = $class->getParentClass()) {
            if ($class->hasProperty($name)) {
                return $class->getProperty($name);
            }
        }

        return null;
    }

    /**
     * @param ReflectionClass<object> $reflection
     * @param list<string> $suffixes
     */
    private function resolveTrackingFlagPropertyName(
        ReflectionClass $reflection,
        string $paramName,
        array $suffixes,
    ): ?string {
        $candidates = [];
        foreach ($suffixes as $suffix) {
            $candidates[] = $this->normalizeTrackingFlagName(propertyName: $paramName, suffix: $suffix);
            $candidates[] = $paramName . $suffix;
        }

        foreach ($candidates as $candidate) {
            if ($this->findPropertyInHierarchy($reflection, $candidate) !== null) {
                return $candidate;
            }
        }

        return null;
    }

    private function normalizeTrackingFlagName(string $propertyName, string $suffix): string
    {
        $split = preg_split('/[^A-Za-z0-9]+/', $propertyName);
        $parts = $split !== false ? $split : [];
        $parts = array_values(array_filter($parts, static fn(string $part): bool => $part !== ''));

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
            $camel = '_' . $camel;
        }

        return $camel . $suffix;
    }

    /**
     * Resolves (and memoizes) the cast "kind" for a declared type name.
     * One of: int, float, string, bool, array, mixed, datetime, file, enum, dto, unknown.
     */
    public function resolveTypeKind(string $typeName): string
    {
        return self::$typeKindCache[$typeName] ??= match ($typeName) {
            'int' => 'int',
            'float' => 'float',
            'string' => 'string',
            'bool' => 'bool',
            'array' => 'array',
            // The LIST form of a nested container. Same cast as `array`, different wire shape: its
            // items must arrive as JSON arrays, not objects.
            'list' => 'list',
            // A bare `array` item: either container, as the declaration says nothing more.
            'container' => 'container',
            'mixed' => 'mixed',
            DateTimeImmutable::class => 'datetime',
            UploadedFile::class => 'file',
            // A DTO is a class of the application, never one of PHP's own. A type name is read from
            // the DTO's source, and a built-in class named there would be constructed with values
            // straight from the request.
            default => enum_exists($typeName)
                ? 'enum'
                : (class_exists($typeName) && !(new ReflectionClass($typeName))->isInternal() ? 'dto' : 'unknown'),
        };
    }

    /**
     * Reads the temporal format for a DateTimeImmutable field from the getter docblock.
     * Looks for "Expected format: ..." comment generated by the DTO generator.
     *
     * @param ReflectionClass<object> $reflection
     */
    public function resolveTemporalFormat(
        ReflectionClass $reflection,
        string $paramName,
        ?string $openApiFormat = null,
    ): ?string {
        if ($openApiFormat === 'date') {
            return 'Y-m-d';
        }

        if ($openApiFormat === 'date-time' || $openApiFormat === 'datetime') {
            return null;
        }

        if ($openApiFormat === self::FORMAT_DATE_OR_DATE_TIME) {
            return self::FORMAT_DATE_OR_DATE_TIME;
        }

        $getterName = 'get' . ucfirst($paramName);
        if (!$reflection->hasMethod($getterName)) {
            return null;
        }

        $docComment = $reflection->getMethod($getterName)->getDocComment();
        if ($docComment === false) {
            return null;
        }

        // The last line wins: the generator writes it after the getter's description, which may say
        // "Expected format:" itself.
        if (preg_match_all('/^[ \t]*\*[ \t]*Expected format:[ \t]*(\S.*)$/miD', $docComment, $matches) < 1) {
            return null;
        }

        return trim((string)end($matches[1]));
    }

    /**
     * @param array<string, mixed>|null $constraints
     */
    private function resolveOpenApiFormat(?array $constraints): ?string
    {
        $format = $constraints['format'] ?? null;
        if (is_string($format) && $format !== '') {
            return $format;
        }

        return $this->resolveTemporalUnionFormat($constraints['oneOf'] ?? $constraints['anyOf'] ?? $constraints['allOf'] ?? null);
    }

    /**
     * The schema an item of the container answers to: `items`, a map value's `additionalProperties`, or —
     * a map whose other keys are closed or free — what its `patternProperties` admit, any of them. Read
     * from `additionalProperties: false` alone, a pattern value's null item was cast as an object and
     * refused.
     *
     * @param array<string, mixed>|null $constraints
     */
    private function itemSchemaOf(?array $constraints): mixed
    {
        $itemSchema = $constraints['items'] ?? $constraints['additionalProperties'] ?? null;
        if (is_array($itemSchema)) {
            return $itemSchema;
        }
        $patterns = array_values(array_filter(is_array($constraints['patternProperties'] ?? null) ? $constraints['patternProperties'] : [], 'is_array'));

        return match (count($patterns)) {
            0 => $itemSchema,
            1 => $patterns[0],
            default => ['anyOf' => $patterns],
        };
    }

    /**
     * The format every `patternProperties` value schema of a map agrees on — a map whose values are typed by
     * their patterns alone (`additionalProperties: false`) carries no value schema of its own, and its
     * `format: date` values were parsed as date-times.
     *
     * @param array<array-key, mixed>|null $constraints
     */
    private function patternValueFormat(?array $constraints): ?string
    {
        $patterns = $constraints['patternProperties'] ?? null;
        if (!is_array($patterns) || $patterns === []) {
            return null;
        }
        $formats = [];
        foreach ($patterns as $valueSchema) {
            $formats[] = is_array($valueSchema) ? $this->resolveOpenApiFormat($valueSchema) : null;
        }
        $formats = array_values(array_unique($formats));

        return count($formats) === 1 ? $formats[0] : null;
    }

    /**
     * The `date` / `date-time` format a union branch carries, itself or through the members of an
     * `allOf`, `oneOf` or `anyOf` inside it: `oneOf: [{allOf: [{type: string, format: date}]}]` is a
     * date, and read one level deep it was parsed as a date-time and every date refused.
     *
     * @param array<mixed> $branch
     * @return array<string, true>
     */
    private function temporalBranchFormats(array $branch, int $depth = 0): array
    {
        if (($branch['type'] ?? 'string') !== 'string') {
            return [];
        }
        $branchFormat = $branch['format'] ?? null;
        if (in_array($branchFormat, ['date', 'date-time'], true)) {
            return [$branchFormat => true];
        }
        if ($depth >= self::MAX_UNION_BRANCH_DEPTH) {
            return [];
        }
        $formats = [];
        foreach (['allOf', 'oneOf', 'anyOf'] as $keyword) {
            foreach (is_array($branch[$keyword] ?? null) ? $branch[$keyword] : [] as $member) {
                if (is_array($member)) {
                    $formats += $this->temporalBranchFormats($member, $depth + 1);
                }
            }
        }

        return $formats;
    }

    /**
     * The format of a `oneOf`/`anyOf` whose every non-null branch is a `format: date` or `format: date-time`
     * string — the shape that hydrates into a single DateTimeImmutable. Any other branch means the union is
     * not purely temporal, and the answer is null, as before.
     */
    private function resolveTemporalUnionFormat(mixed $branches): ?string
    {
        if (!is_array($branches) || $branches === []) {
            return null;
        }

        $formats = [];
        foreach ($branches as $branch) {
            // A `false` branch admits nothing and says nothing about the format.
            if ($branch === false) {
                continue;
            }
            if (!is_array($branch)) {
                return null;
            }
            if (($branch['type'] ?? null) === 'null') {
                continue;
            }
            // A branch of another kind — `integer`, `boolean` — is tried by the union cast on its own;
            // it used to make the whole union "not temporal", and a date was then parsed as date-time.
            $formats += $this->temporalBranchFormats($branch);
        }

        if (count($formats) === 2) {
            return self::FORMAT_DATE_OR_DATE_TIME;
        }

        return array_key_first($formats);
    }

    /**
     * @param ReflectionClass<object> $reflection
     */
    private function resolveSchemaAllowsNull(ReflectionClass $reflection, string $paramName, bool $phpAllowsNull): bool
    {
        if (!$phpAllowsNull) {
            return false;
        }

        $constraints = $this->resolveOpenApiConstraints($reflection);
        $fieldConstraints = $constraints[$paramName] ?? null;
        // `nullable`, a `null` type (OpenAPI 3.1 `type: [string, null]`), or a `oneOf` / `anyOf` member
        // that admits null — `{type: number, nullable: true}`, `{type: null}`. An OPTIONAL property was
        // read as "just optional" and its explicit null refused as `expects string, got null`, where the
        // same union on a required one took it.
        $constraintsVerdict = is_array($fieldConstraints) ? DtoSchemaKeywords::constraintsAdmitNull($fieldConstraints) : null;
        if ($constraintsVerdict !== null) {
            return $constraintsVerdict;
        }

        // required + PHP-nullable → schema nullable:true → null is valid in JSON.
        // not required + PHP-nullable → just optional → null is NOT valid in JSON.
        return $this->requiredFromMap($reflection, $paramName) ?? $phpAllowsNull;
    }

    /**
     * Whether the array's items schema permits null elements (`items: {nullable: true}`, an OpenAPI
     * 3.1 type array containing "null", or a composition whose members admit it).
     *
     * @param array<string, mixed>|null $fieldConstraints
     */
    private function resolveArrayItemsNullable(?array $fieldConstraints): bool
    {
        // `additionalProperties` as well as `items`: a map's VALUE schema is spelled the other way,
        // and reading only one of them made the two spellings of one schema disagree — a nullable
        // ITEM was accepted, a nullable map VALUE died in the cast with `expects string, got null`.
        $itemSchema = $this->itemSchemaOf($fieldConstraints);
        if (!is_array($itemSchema)) {
            return false;
        }

        // Read as a property's null is read, through `allOf` / `oneOf` / `anyOf` members.
        return DtoSchemaKeywords::constraintsAdmitNull($itemSchema) === true;
    }

    /**
     * Whether the item (or map value) type the property's docblock declares admits null: `?X`, `X|null`.
     *
     * @param ReflectionClass<object> $reflection
     */
    private function declaredItemAdmitsNull(ReflectionClass $reflection, string $paramName): bool
    {
        $varType = $this->declaredContainerType($reflection, $paramName)['type'] ?? null;
        $inner = $varType === null ? null : $this->genericValuePart($varType);
        if ($inner === null) {
            return false;
        }
        if (str_starts_with($inner, '?')) {
            return true;
        }
        $depth = 0;
        $member = '';
        foreach (str_split($inner . '|') as $character) {
            $depth += match ($character) {
                '<' => 1,
                '>' => -1,
                default => 0,
            };
            if ($character === '|' && $depth === 0) {
                if (strtolower(trim($member)) === 'null') {
                    return true;
                }
                $member = '';
                continue;
            }
            $member .= $character;
        }

        return false;
    }

    /**
     * The container type an `array` property declares — `?array<Widget>`, `array<string, ?Tag>` — and the
     * class whose file its short names are written in.
     *
     * Read from what the generator emits as DATA first: the `arrayItemType` of the `getNormalizationMap()`
     * row the DECLARING class writes for the property (an inherited property's row is written in the
     * parent's file, as its docblock is). A doc comment is no data a PHP runtime promises to keep:
     * `opcache.save_comments=0` drops every one, and reading the item type from the `@var` alone left a
     * valid list of `Widget` items as `stdClass`es. The docblock is the fallback for a class with no such
     * row — written by hand — and there, when the comments are gone, the property is refused with a
     * `LogicException` instead of read as untyped: an untyped item is neither built nor validated.
     *
     * @param ReflectionClass<object> $reflection
     * @return array{type: string|null, declaringClass: ReflectionClass<object>}|null null: no such property
     */
    private function declaredContainerType(ReflectionClass $reflection, string $paramName): ?array
    {
        $property = $this->findPropertyInHierarchy($reflection, $paramName);
        if ($property === null) {
            return null;
        }
        $declaringClass = $property->getDeclaringClass();

        $row = $this->resolveNormalizationMetadata($declaringClass)[$paramName] ?? null;
        if (is_array($row) && is_string($row['arrayItemType'] ?? null)) {
            // `''`: the generator declared no generic for it — an `array` of anything.
            return [
                'type' => $row['arrayItemType'] === '' ? null : $row['arrayItemType'],
                'declaringClass' => $declaringClass,
            ];
        }

        $docComment = $property->getDocComment();
        if ($docComment === false && $this->docCommentsStripped()) {
            throw new LogicException(sprintf(
                'The item type of %s::$%s cannot be read: it is declared only in a doc comment, and this '
                . 'PHP runtime discards doc comments (opcache.save_comments=0). Regenerate the DTO with '
                . 'this version of the generator, which writes the item type into getNormalizationMap(), '
                . 'or enable opcache.save_comments.',
                $declaringClass->getName(),
                $paramName,
            ));
        }

        return [
            'type' => $docComment === false ? null : $this->docVarType($docComment),
            'declaringClass' => $declaringClass,
        ];
    }

    /**
     * Whether this runtime keeps no doc comments at all: this class has one in its source, so reflection
     * answering none means they were discarded (`opcache.save_comments=0`), for every file alike.
     */
    private function docCommentsStripped(): bool
    {
        return (new ReflectionClass(self::class))->getDocComment() === false;
    }

    /**
     * @param ReflectionClass<object> $reflection
     */
    private function resolveArrayItemType(ReflectionClass $reflection, string $paramName): ?string
    {
        $declared = $this->declaredContainerType($reflection, $paramName);
        $varType = $declared['type'] ?? null;
        $rawType = $varType === null ? null : $this->itemTypeFromDocComment($varType);
        if ($declared === null || $rawType === null) {
            return null;
        }

        // Qualified against the class that DECLARES the property, not the one being deserialized: a
        // short name in the docblock is resolved through the imports of the file it was written in,
        // and an inherited docblock was written in the parent's file. The two are the same file until
        // the base lives in another namespace (`--ref` output), and then the child's imports answer
        // for a name it never imported.
        return $this->qualifyDocTypeName($declared['declaringClass'], $rawType);
    }

    /**
     * The item type of a NESTED container — the `Tag` of `array<array<Tag>>`, and of the three other
     * ways to spell two containers deep.
     *
     * One hop only. `resolveArrayItemType()` above collapses the nested generic to the SHAPE it is,
     * because that is what decides the wire form the item must arrive in; the type it was holding is
     * dropped there, and this puts it back so the elements below can be hydrated instead of left as
     * the `stdClass` `json_decode()` produced. Below this hop nothing is cast and the declaration
     * says `mixed`, which stays true.
     *
     * @param ReflectionClass<object> $reflection
     */
    private function resolveNestedArrayItemType(ReflectionClass $reflection, string $paramName): ?string
    {
        $declared = $this->declaredContainerType($reflection, $paramName);
        $itemType = $declared === null || $declared['type'] === null ? null : $this->genericValuePart($declared['type']);
        if ($declared === null || $itemType === null || preg_match('/^\??(?:array|list)</i', $itemType) !== 1) {
            return null;
        }

        $nested = $this->genericValuePart($itemType);
        if ($nested === null || preg_match('/^\??([A-Za-z_\\\][A-Za-z0-9_\\\]*)$/D', $nested, $matches) !== 1) {
            return null;
        }

        $nestedType = $this->qualifyDocTypeName($declared['declaringClass'], $matches[1]);

        // A DTO and nothing else. What this hop adds is HYDRATION — turning the `stdClass`
        // `json_decode()` produced into the class the declaration names — and only a generated DTO has
        // one to be turned into. A nested scalar is already the value it claims to be and is already
        // checked, by `DtoValidator`, in the message shape three releases of consumers have; casting
        // it here would move the report to another layer and reword it for no gain. `mixed` is the
        // declaration for a depth where nothing is cast at all, and casting to it is not even a no-op:
        // the `stdClass` would come back an array, a shape the consumer never had.
        return $this->resolveTypeKind($nestedType) === 'dto' ? $nestedType : null;
    }

    /**
     * A doc-comment type name as the emitted file means it: a built-in stays itself, a short class
     * name is resolved through the file's `use` imports and then its namespace.
     *
     * @param ReflectionClass<object> $reflection
     */
    private function qualifyDocTypeName(ReflectionClass $reflection, string $rawType): string
    {
        if (str_contains($rawType, '|')) {
            return implode(separator: '|', array: array_map(
                callback: fn(string $member): string => $this->qualifyDocTypeName($reflection, $member),
                array: explode('|', $rawType),
            ));
        }
        if (in_array($rawType, ['int', 'float', 'string', 'bool', 'array', 'list', 'container', 'mixed'], true)) {
            return $rawType;
        }

        if (str_contains($rawType, '\\')) {
            return $rawType;
        }

        // Resolve via file-level use imports (e.g. short name imported at top of file)
        $fileImports = $this->resolveFileImports($reflection);
        if (array_key_exists($rawType, $fileImports)) {
            return $fileImports[$rawType];
        }

        return $reflection->getNamespaceName() !== ''
            ? $reflection->getNamespaceName() . '\\' . $rawType
            : $rawType;
    }

    /**
     * The VALUE part of the first `array<…>` / `list<…>` in a string: `array<V>` and the map form
     * `array<string, V>` both yield `V`, with the key prefix dropped. Returns the part raw — a nested
     * generic comes back whole, which is what lets a caller descend into it.
     *
     * Bracket-aware on purpose. A flat regex matches the INNERMOST generic, so a list of maps,
     * `array<array<string, int>>`, used to report `int` as its item type and every item then failed
     * to cast with "expects int, got object" — the whole payload was undeserializable.
     */
    private function genericValuePart(string $type): ?string
    {
        if (preg_match('/\b(?:array|list)</i', $type, $match, PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }

        $inner = '';
        $depth = 1;
        $length = strlen($type);
        for ($i = $match[0][1] + strlen($match[0][0]); $i < $length; $i++) {
            $character = $type[$i];
            if ($character === '<') {
                $depth++;
            } elseif ($character === '>') {
                $depth--;
                if ($depth === 0) {
                    break;
                }
            }
            $inner .= $character;
        }

        if ($depth !== 0 || $inner === '') {
            return null;
        }

        // Split key from value at depth 0 only: the comma inside `array<string, int>` is not ours.
        $depth = 0;
        $length = strlen($inner);
        for ($i = 0; $i < $length; $i++) {
            $character = $inner[$i];
            if ($character === '<') {
                $depth++;
            } elseif ($character === '>') {
                $depth--;
            } elseif ($character === ',' && $depth === 0) {
                $inner = substr($inner, $i + 1);
                break;
            }
        }

        return trim($inner);
    }

    /**
     * The type of a docblock's `@var` tag — `?array<Gear>` — and nothing of the text around it. The
     * docblock opens with the document's own description, and a description that happened to say
     * `array<Plain>` used to decide what the items were. The last tag wins: the generator writes it
     * after the description, so a description line that begins with `@var` comes before it. The type
     * ends at the first blank outside `<>`, `()`, `{}` and `[]`.
     */
    private function docVarType(string $docComment): ?string
    {
        if (preg_match_all('~^[ \t]*(?:/\*\*|\*)?[ \t]*@var[ \t]+(\S.*)$~mD', $docComment, $matches) < 1) {
            return null;
        }
        $tag = (string)end($matches[1]);

        $depth = 0;
        $length = strlen($tag);
        for ($index = 0; $index < $length; $index++) {
            $character = $tag[$index];
            if (str_contains('<({[', $character)) {
                $depth++;
            } elseif (str_contains('>)}]', $character)) {
                $depth = max(0, $depth - 1);
            } elseif ($depth === 0 && ctype_space($character)) {
                return substr($tag, 0, $index);
            }
        }

        return rtrim($tag, " \t*/");
    }

    /**
     * The item type a doc comment declares, as a name the cast can use: a nested generic collapses to
     * the SHAPE it is, a plain name comes back as itself.
     */
    private function itemTypeFromDocComment(string $docComment): ?string
    {
        $inner = $this->genericValuePart($docComment);
        if ($inner === null) {
            return null;
        }

        // A generic item is a container as far as casting goes, but WHICH container decides the wire
        // shape the item must have: `array<array<string, V>>` items are JSON objects,
        // `array<array<int>>` items are JSON arrays. Collapsing both to `array` made the map form the
        // only one, so a matrix `[[1,2]]` was rejected with "expects object, got array".
        if (preg_match('/^\??(?:array|list)</i', $inner) === 1) {
            return $this->nestedContainerItemTypeName($inner);
        }
        if (strtolower(ltrim($inner, '?')) === 'array') {
            return 'container';
        }

        if (preg_match('/^\??([A-Za-z_\\\][A-Za-z0-9_\\\]*)$/D', $inner, $matches) === 1) {
            return $matches[1];
        }

        // A union of classes — `array<Cat|Dog>`, the members of a discriminated union one of which does
        // not extend it — comes back whole; the cast picks the member by the tag the item's constraints
        // carry. A union naming a builtin is no item type the cast builds, and stays null.
        // A `null` among them is the item's nullability, which the items schema states as well.
        $members = array_values(array: array_filter(
            array: explode('|', $inner),
            callback: static fn(string $member): bool => strtolower($member) !== 'null',
        ));
        if (count($members) < 2) {
            return null;
        }
        foreach ($members as $member) {
            if (preg_match('/^[A-Za-z_\\\][A-Za-z0-9_\\\]*$/D', $member) !== 1 || in_array(strtolower($member), self::BUILTIN_DOC_TYPES, true)) {
                return null;
            }
        }

        return implode('|', $members);
    }

    /**
     * Which container a nested generic is: `array` for the MAP form (`array<string, V>`), `list` for
     * the LIST form (`array<V>`, `list<V>`).
     *
     * Only the shape matters here — the item's own items are not cast at this depth, which is why the
     * generator stops naming types down there (`resolveNestedContainerDocType()`), and why
     * `DtoNormalizer::validate()` is the one that checks them.
     */
    private function nestedContainerItemTypeName(string $nestedType): string
    {
        $nestedType = ltrim($nestedType, '?');

        if (preg_match('/^list</i', $nestedType) === 1) {
            return 'list';
        }

        $open = strpos($nestedType, '<');
        if ($open === false) {
            return 'array';
        }

        // A comma at depth 0 of the generic's own content is the key/value separator, and a key is
        // what makes it a map.
        $depth = 0;
        $length = strlen($nestedType);
        for ($i = $open + 1; $i < $length; $i++) {
            $character = $nestedType[$i];
            if ($character === '<') {
                $depth++;
            } elseif ($character === '>') {
                if ($depth === 0) {
                    break;
                }
                $depth--;
            } elseif ($character === ',' && $depth === 0) {
                // `array<int, V>` is keyed by position: the list form, as `array<V>` is.
                return strtolower(trim(substr($nestedType, $open + 1, $i - $open - 1))) === 'int' ? 'list' : 'array';
            }
        }

        return 'list';
    }

    private function isInternalUnsetValueType(string $typeName): bool
    {
        return $typeName === 'UnsetValue' || str_ends_with($typeName, '\UnsetValue');
    }

    /**
     * @param ReflectionClass<object> $reflection
     * @return array<string, array<string, mixed>>
     */
    public function resolveOpenApiConstraints(ReflectionClass $reflection): array
    {
        $className = $reflection->getName();
        if (array_key_exists($className, self::$constraintsCache)) {
            return self::$constraintsCache[$className];
        }

        $method = $this->resolveMetadataMethod(className: $className, candidateMethods: ['getConstraints']);
        if ($method === null) {
            return self::$constraintsCache[$className] = [];
        }

        $constraints = call_user_func($method);
        return self::$constraintsCache[$className] = is_array($constraints) ? $constraints : [];
    }

    /**
     * The per-class half of the fast path: null when the class has no usable generated hydrator,
     * otherwise the parameter metadata keyed by the name the request uses. Nothing here depends on a
     * DtoDeserializer instance, which is what makes it safe to cache for the whole process.
     *
     * @param ReflectionClass<object> $reflection
     * @param array<string, mixed> $classMeta
     * @return array{byName: array<string, mixed>}|null
     */
    private static function resolveFastCastMeta(ReflectionClass $reflection, array $classMeta): ?array
    {
        // Declared ON this class, not inherited. A subclass inherits its parent's `hydrateFast()`,
        // whose `new self(...)` builds the PARENT — a silently wrong object type, caught by
        // `testCaseOnlySiblingOfAnInheritedPropertyGetsItsOwnAccessor`.
        if (
            !$reflection->hasMethod('hydrateFast')
            || $reflection->getMethod('hydrateFast')->getDeclaringClass()->getName() !== $reflection->getName()
        ) {
            return null;
        }

        $byName = [];
        foreach ($classMeta['params'] as $paramMeta) {
            $byName[$paramMeta['requestFieldName']] = $paramMeta;
        }

        return ['byName' => $byName];
    }

    /**
     * Schema-LEVEL keywords of a generated DTO, or `[]` when the class predates them.
     *
     * @param ReflectionClass<object> $reflection
     * @return array<string, mixed>
     */
    public function resolveOpenApiObjectConstraints(ReflectionClass $reflection): array
    {
        $className = $reflection->getName();
        if (array_key_exists($className, self::$objectConstraintsCache)) {
            return self::$objectConstraintsCache[$className];
        }

        $method = $this->resolveMetadataMethod(
            className: $className,
            candidateMethods: ['getObjectConstraints'],
        );
        if ($method === null) {
            return self::$objectConstraintsCache[$className] = [];
        }

        $constraints = call_user_func($method);

        return self::$objectConstraintsCache[$className] = is_array($constraints) ? $constraints : [];
    }

    /**
     * @param ReflectionClass<object> $reflection
     * @return array<string, string>
     */
    private function resolveOpenApiPropertyAliases(ReflectionClass $reflection): array
    {
        $className = $reflection->getName();
        if (array_key_exists($className, self::$aliasesCache)) {
            return self::$aliasesCache[$className];
        }

        return self::$aliasesCache[$className] = DtoServiceSupport::aliasesOf($className);
    }

    /**
     * @param array<string, mixed>|null $constraints
     */
    private function allowsAssociativeArray(?array $constraints): bool
    {
        if (!is_array($constraints)) {
            return false;
        }

        $type = $constraints['type'] ?? null;
        if ($type === 'object' || (is_array($type) && in_array('object', $type, true))) {
            return true;
        }

        // A property-level `anyOf`/`oneOf` with an object branch — `[map, null]`, `[{type: object},
        // string]` — is declared `array` too, and a body decoded here holds that object as a
        // `stdClass`: with only `type` read, every JSON object was refused as "expects array, got
        // object" while the other four modes took it.
        foreach ($this->unionBranchTypes($constraints) as $branchTypes) {
            if (in_array('object', $branchTypes, true)) {
                return true;
            }
        }
        // A `true` (or `{}`) branch takes any value, an object among them: `anyOf: [{type: string}, true]`.
        if ($this->hasAFreeBranch($constraints, 0)) {
            return true;
        }

        // An untyped property spelled `allOf: [{type: object}]` is declared `array` as well, and every
        // JSON object was refused as "expects array, got object". Every member constrains, so it takes
        // an object only when some member names `object` and none names a type without it: beside a
        // `string` member the value is still refused, by the type check.
        if ($type === null && is_array($constraints['allOf'] ?? null)) {
            $namesObject = false;
            foreach ($constraints['allOf'] as $member) {
                $memberTypes = is_array($member) ? $this->declaredBranchTypes($member) : [];
                if ($memberTypes === []) {
                    continue;
                }
                if (!in_array('object', $memberTypes, true)) {
                    return false;
                }
                $namesObject = true;
            }

            return $namesObject;
        }

        return false;
    }

    /**
     * Whether an `anyOf` / `oneOf` branch, here or in a union nested in one, is `true` or `{}`: a schema
     * that admits every value.
     *
     * @param array<array-key, mixed> $constraints
     */
    private function hasAFreeBranch(array $constraints, int $depth): bool
    {
        foreach (['anyOf', 'oneOf'] as $keyword) {
            foreach (is_array($constraints[$keyword] ?? null) ? $constraints[$keyword] : [] as $branch) {
                if ($branch === true || $branch === []) {
                    return true;
                }
                if (is_array($branch) && $depth < self::MAX_UNION_BRANCH_DEPTH && $this->declaredBranchTypes($branch) === [] && $this->hasAFreeBranch($branch, $depth + 1)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The types each `anyOf`/`oneOf` branch names, an empty list for a branch that names none; a
     * `type: null` branch is left out, it admits neither container.
     *
     * A branch that is a union itself — `oneOf: [{anyOf: [integer, object]}]` — stands for ITS branches,
     * and an untyped branch takes the type of its first typed `allOf` member: read one level deep, the
     * object member was never seen and a JSON object was refused as "expects array, got object". A
     * branch naming a generated object class is `class`, which admits no PHP array.
     *
     * @param array<string, mixed> $constraints
     * @return list<list<string>>
     */
    private function unionBranchTypes(array $constraints, int $depth = 0): array
    {
        $branchTypes = [];
        foreach (['anyOf', 'oneOf'] as $keyword) {
            $branches = $constraints[$keyword] ?? null;
            if (!is_array($branches)) {
                continue;
            }
            foreach ($branches as $branch) {
                if (!is_array($branch)) {
                    continue;
                }
                $types = $this->declaredBranchTypes($branch);
                if ($types === [] && $depth < self::MAX_UNION_BRANCH_DEPTH) {
                    /** @var array<string, mixed> $branch */
                    $nested = $this->unionBranchTypes($branch, $depth + 1);
                    if ($nested !== []) {
                        $branchTypes = [...$branchTypes, ...$nested];

                        continue;
                    }
                }
                if ($types === ['null']) {
                    continue;
                }
                $branchTypes[] = $types;
            }
        }

        return $branchTypes;
    }

    /**
     * The types a schema names itself, through its `allOf` members or as the generated class it is.
     *
     * @param array<mixed> $schema
     * @return list<string>
     */
    private function declaredBranchTypes(array $schema, int $depth = 0): array
    {
        $type = $schema['type'] ?? null;
        $types = is_string($type) ? [$type] : (is_array($type) ? array_values(array_filter($type, is_string(...))) : []);
        if ($types !== []) {
            return $types;
        }
        // A generated class is its own branch, not an `object` one: the class takes a JSON object
        // itself, and counted as an object it let an `array` member beside it read that object as a
        // map, so the class's rules were never checked.
        $className = $schema['x-php-instanceof'] ?? null;
        if (is_string($className) && class_exists($className) && !enum_exists($className)) {
            return ['class'];
        }
        if ($depth < self::MAX_UNION_BRANCH_DEPTH) {
            foreach (is_array($schema['allOf'] ?? null) ? $schema['allOf'] : [] as $member) {
                $memberTypes = is_array($member) ? $this->declaredBranchTypes($member, $depth + 1) : [];
                if ($memberTypes !== []) {
                    return $memberTypes;
                }
            }
            // A schema that is a union itself names what its branches name, the class of a `$ref`
            // branch included. Read as naming nothing, `allOf: [{oneOf: [{type: object}, {type:
            // integer}]}]` never saw its object member. A branch naming no type admits anything, so
            // the union then names nothing either.
            $unionTypes = [];
            foreach (['oneOf', 'anyOf'] as $keyword) {
                foreach (is_array($schema[$keyword] ?? null) ? $schema[$keyword] : [] as $branch) {
                    $branchTypes = is_array($branch) ? $this->declaredBranchTypes($branch, $depth + 1) : [];
                    if ($branchTypes === []) {
                        return [];
                    }
                    $unionTypes = [...$unionTypes, ...$branchTypes];
                }
            }
            if ($unionTypes !== []) {
                return array_values(array_unique($unionTypes));
            }
        }

        return [];
    }

    /**
     * @param array<int, string> $candidateMethods
     */
    private function resolveMetadataMethod(string $className, array $candidateMethods): ?callable
    {
        foreach ($candidateMethods as $methodName) {
            $callable = [$className, $methodName];
            if (is_callable($callable)) {
                return $callable;
            }
        }

        return null;
    }

    /**
     * Parses file-level `use` imports so short class names in docblocks can be resolved
     * without relying on the class namespace alone.
     *
     * @param ReflectionClass<object> $reflection
     * @return array<string, string> map of short name → FQCN
     */
    private function resolveFileImports(ReflectionClass $reflection): array
    {
        $filename = $reflection->getFileName();
        if ($filename === false) {
            return [];
        }

        // Cache parsed imports per file (like reflection/meta caches) — the DTO source never
        // changes within a process, so the file_get_contents + preg_match_all runs once.
        if (array_key_exists($filename, self::$fileImportsCache)) {
            return self::$fileImportsCache[$filename];
        }

        $content = file_get_contents($filename);
        if ($content === false) {
            return self::$fileImportsCache[$filename] = [];
        }

        // Read as PHP tokens, not as lines: a string literal of the DTO holds document text — a
        // default, a pattern — and a line of it reading `use Other as Gear;` was taken for an
        // import, so the request's items were constructed as `Other`. Only the class imports before
        // the class itself count; `use function` / `use const` name no class.
        $imports = [];
        $tokens = PhpToken::tokenize($content);
        $count = count($tokens);
        for ($index = 0; $index < $count; $index++) {
            $token = $tokens[$index];
            if ($token->is([T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM])) {
                break;
            }
            if (!$token->is(T_USE)) {
                continue;
            }
            $statement = [];
            for ($index++; $index < $count && $tokens[$index]->text !== ';'; $index++) {
                if (!$tokens[$index]->isIgnorable()) {
                    $statement[] = $tokens[$index];
                }
            }
            if ($statement === [] || $statement[0]->is([T_FUNCTION, T_CONST])) {
                continue;
            }
            foreach ($this->importClauses($statement) as $alias => $fqcn) {
                $imports[$alias] = $fqcn;
            }
        }

        return self::$fileImportsCache[$filename] = $imports;
    }

    /**
     * The clauses of one `use` statement — `A\B`, `A\B as C`, several separated by commas — as
     * alias → FQCN.
     *
     * @param list<PhpToken> $statement
     * @return array<string, string>
     */
    private function importClauses(array $statement): array
    {
        $imports = [];
        $name = null;
        $alias = null;
        $expectAlias = false;
        foreach ([...$statement, new PhpToken(ord(','), ',')] as $token) {
            if ($token->text === ',') {
                if ($name !== null) {
                    $fqcn = ltrim($name, '\\');
                    $backslashPos = strrpos($fqcn, '\\');
                    $imports[$alias ?? ($backslashPos === false ? $fqcn : substr($fqcn, $backslashPos + 1))] = $fqcn;
                }
                $name = null;
                $alias = null;
                $expectAlias = false;
            } elseif ($token->is(T_AS)) {
                $expectAlias = true;
            } elseif ($token->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED])) {
                if ($expectAlias) {
                    $alias = $token->text;
                } else {
                    $name = $token->text;
                }
            }
        }

        return $imports;
    }
}
