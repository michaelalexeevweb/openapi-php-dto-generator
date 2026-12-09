<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Service;

use BackedEnum;
use DateTimeInterface;
use Error;
use JsonException;
use JsonSerializable;
use LogicException;
use OpenapiPhpDtoGenerator\Contract\DtoNormalizerInterface;
use OpenapiPhpDtoGenerator\Contract\DtoValidatorInterface;
use OpenapiPhpDtoGenerator\Contract\GeneratedDtoInterface;
use ReflectionMethod;
use RuntimeException;
use stdClass;
use Symfony\Component\HttpFoundation\File\File;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Throwable;
use UnitEnum;

use function array_diff_key;
use function array_filter;
use function array_is_list;
use function array_key_exists;
use function array_map;
use function array_push;
use function array_unique;
use function array_values;
use function call_user_func;
use function class_exists;
use function ctype_alnum;
use function end;
use function enum_exists;
use function explode;
use function get_class;
use function get_class_methods;
use function get_debug_type;
use function gettype;
use function implode;
use function in_array;
use function interface_exists;
use function is_array;
use function is_bool;
use function is_callable;
use function is_float;
use function is_int;
use function is_object;
use function is_string;
use function json_encode;
use function lcfirst;
use function ltrim;
use function method_exists;
use function preg_match_all;
use function spl_object_id;
use function sprintf;
use function str_contains;
use function str_starts_with;
use function strlen;
use function strpos;
use function strrpos;
use function strtolower;
use function substr;
use function trim;

final class DtoNormalizer implements DtoNormalizerInterface
{
    /** @var array<string, bool> */
    private const array INTERNAL_GETTERS = [
        'getModelName' => true,
        'getAliases' => true,
        'getConstraints' => true,
        'getNormalizationMap' => true,
        'getDiscriminatorPropertyName' => true,
        'getDiscriminatorMapping' => true,
        'getParameterSources' => true,
        'getParameterStyles' => true,
    ];

    /** @var array<string, bool> */
    private const array INTERNAL_OUTPUT_FIELDS = [
        'modelName' => true,
    ];

    private DtoValidatorInterface $constraintValidator;

    /**
     * The validator a FIELD is checked with: an empty array there is written as the JSON array `[]`,
     * so it is judged as one — no object, and no object keyword applies to it. A JSON object a field
     * holds untyped is the `stdClass` the deserializer kept, and a typed map's empty array is still an
     * object where `type` pins it. Built on first use; another validator than this package's is used
     * as it is.
     */
    private ?DtoValidatorInterface $fieldValidator = null;

    /**
     * @var array<class-string, array{
     *   getters: list<array{
     *     methodName: string,
     *     propertyName: string,
     *     outputName: string,
     *     allowsNull: bool,
     *     typeNames: list<string>,
     *     nonNullTypeNames: list<string>,
     *     arrayItemTypeNames: list<string>,
     *     writeOnly: bool,
     *     isParameter: bool,
     *     isMap: bool,
     *     required: bool,
     *     providedGetter: string|null
     *   }>,
     *   hasExcludedFromOutput: bool,
     *   aliasesByProperty: array<string, string>,
     *   constraintsByField: array<string, array<string, mixed>>
     * }>
     */
    private static array $classMetaCache = [];

    /**
     * `getObjectConstraints()` is a literal array per class; asked once per DTO INSTANCE validated,
     * a list of nested DTOs used to rebuild it for every item.
     *
     * @var array<class-string, array<string, mixed>>
     */
    private static array $objectConstraintsCache = [];

    /** The validator a response is judged with: the configured one, reading the JSON as it will be sent. */
    private ?DtoValidatorInterface $responseValidator = null;

    public function __construct(
        ?DtoValidatorInterface $constraintValidator = null,
    ) {
        $this->constraintValidator = $constraintValidator ?? new DtoValidator();
    }

    /**
     * The response as it will be sent — the JSON {@see toJson()} writes — judged by the class's wire schema
     * (`getOpenApiSchema()`), the one schema a request of the class is judged by too. Null for a class without
     * one, or a DTO that cannot be written (a cycle, a required field never set): those are judged as before,
     * which names what stops them.
     *
     * @return list<string>|null
     */
    private function wireVerdictOf(GeneratedDtoInterface $dto): ?array
    {
        if (!is_callable([$dto::class, 'getOpenApiSchema'])) {
            return null;
        }
        try {
            $sent = json_decode($this->toJson($dto), false, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            // Whatever stops the writing — a cycle, an unset required field — the judgement below names.
            return null;
        }
        $this->responseValidator ??= $this->constraintValidator->judgingAResponse();
        $errors = [];
        foreach ($this->responseValidator->validate('body', $sent, ['x-php-schema-of' => $dto::class]) as $error) {
            // Each field named as every other message of this class names one: `field "name"`.
            $named = (string)preg_replace('/^body\.([^.\[\s]+)/', 'field "$1"', $error);
            $errors[] = str_starts_with($named, 'field "')
                ? DtoServiceSupport::finalizeMessage($named, 'field "')
                : DtoServiceSupport::finalizeMessage($named);
        }

        return $errors;
    }

    private function fieldValidator(): DtoValidatorInterface
    {
        return $this->fieldValidator ??= $this->constraintValidator->readingEmptyArraysAsJsonArrays();
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(GeneratedDtoInterface $dto): array
    {
        $fast = $this->tryFastArray($dto);
        if ($fast !== null) {
            return $fast;
        }

        return $this->dtoToArray($dto);
    }

    /**
     * @return array<string, mixed>
     * @throws RuntimeException if validation fails
     */
    public function validateAndNormalizeToArray(GeneratedDtoInterface $dto): array
    {
        $this->validateOrThrow($dto);

        return $this->toArray($dto);
    }

    /**
     * The DTO as a JSON string, with slashes left alone: `https://example.com`, not `https:\/\/…`.
     *
     * `json_encode()` escapes them by default, which is valid JSON that every parser reads back the
     * same — but it made this the ONE place in the package that wrote a URL that way. `DtoValidator`
     * and the generated doc examples all pass `JSON_UNESCAPED_SLASHES` already, so the escaping here
     * was an inconsistency rather than a decision. A consumer comparing the encoded STRING sees the
     * change; the decoded value is identical either way.
     *
     * @throws JsonException
     */
    public function toJson(GeneratedDtoInterface $dto): string
    {
        return $this->encode($this->toArray($dto));
    }

    /**
     * @throws RuntimeException if validation fails
     * @throws JsonException
     */
    public function validateAndNormalizeToJson(GeneratedDtoInterface $dto): string
    {
        $this->validateOrThrow($dto);

        return $this->encode($this->toArray($dto));
    }

    /**
     * The one encoder, and the one place that knows a DTO is a `type: object`: an object with no
     * value to write is `{}`, never `[]`.
     *
     * `toArray()` keeps the honest PHP view and stays an `array`, so a DTO whose every property is
     * optional and absent comes back as the empty array — which `json_encode()` writes as `[]`, an
     * ARRAY where the schema promised an object. The emitted `jsonSerialize()` has cast that case
     * since it was written; this path did not, so the same DTO encoded to `{}` through
     * `$dto->toJson()` and to `[]` through the normalizer — the route decided the wire form. The cast
     * belongs here rather than in `toArray()`: the array view is not wrong, the ENCODING of an empty
     * one is.
     *
     * @param array<string, mixed> $payload
     * @throws JsonException
     */
    private function encode(array $payload): string
    {
        return json_encode(
            // A list here is a DTO whose only keys are `additionalProperties` ones spelled as digits.
            value: self::isListShaped($payload) ? (object)$payload : $payload,
            flags: JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        );
    }

    /**
     * The payload is typed by its declared names, but a key `additionalProperties` admitted arrives
     * as an int when it is spelled as one, and an object holding only such keys is a list to PHP.
     *
     * @param array<array-key, mixed> $payload
     */
    private static function isListShaped(array $payload): bool
    {
        return array_is_list($payload);
    }

    /**
     * @throws RuntimeException if validation fails
     */
    private function validateOrThrow(GeneratedDtoInterface $dto): void
    {
        if (DtoServiceSupport::wasJudgedByWireSchema($dto)) {
            return;
        }
        $errors = $this->validate($dto);
        if ($errors !== []) {
            throw new RuntimeException('DTO validation failed: ' . implode(', ', $errors));
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function tryFastArray(GeneratedDtoInterface $dto): ?array
    {
        try {
            $result = $dto->toArray();
        } catch (LogicException $e) {
            if (!str_contains($e->getMessage(), GeneratedDtoInterface::FIELD_NOT_PROVIDED_MESSAGE)) {
                throw $e;
            }
            return null;
        }

        try {
            // Seed the cycle guard with this root so a self-reference in its own payload is caught.
            return $this->withJsonObjectsRestored(
                dto: $dto,
                normalized: $this->applyOutputExclusions($dto, $this->normalizeArrayPayload($result, [spl_object_id($dto) => true])),
            );
        } catch (LogicException | RuntimeException) {
            // Fast-path is opportunistic; on an EXPECTED normalization failure (a not-provided
            // field, an unnormalizable value, or a circular reference) fall back to the
            // reflection-based dtoToArray() — which is more robust (e.g. the UploadedFile
            // fallback). A genuine Error (TypeError etc.) is NOT caught: it propagates, matching
            // dtoToArray()'s behaviour instead of silently masking a bug behind the slow path.
            return null;
        }
    }

    /**
     * A JSON object the deserializer put into an `array`-typed union field (`anyOf: [{type: array},
     * {type: object}]`) as a PHP list — `{}` as `[]`, `{"0": 1}` as `[1]` — which `json_encode()` writes as
     * a JSON array: the deserializer noted it in {@see DtoServiceSupport::rememberJsonObjects()}, and it is
     * written as the object it arrived as.
     *
     * @param array<array-key, mixed> $normalized
     * @return array<array-key, mixed>
     */
    private function withJsonObjectsRestored(object $dto, array $normalized): array
    {
        $fields = DtoServiceSupport::jsonObjectsOf($dto);
        if ($fields === []) {
            return $normalized;
        }
        foreach ($this->getClassMeta($dto)['getters'] as $getter) {
            $value = $normalized[$getter['outputName']] ?? null;
            if (array_key_exists($getter['propertyName'], $fields) && is_array($value) && array_is_list($value)) {
                $normalized[$getter['outputName']] = (object)$value;
            }
        }

        return $normalized;
    }

    /**
     * @param array<string, mixed> $normalized
     * @return array<string, mixed>
     */
    private function applyOutputExclusions(object $dto, array $normalized): array
    {
        $meta = $this->getClassMeta($dto);
        if (!$meta['hasExcludedFromOutput']) {
            return $normalized;
        }

        foreach ($meta['getters'] as $getter) {
            // writeOnly fields and OpenAPI parameter-bound fields (path/query/header/
            // cookie) are request-only — never part of the serialized response payload.
            if ($getter['writeOnly'] || $getter['isParameter']) {
                $normalized = array_diff_key($normalized, [$getter['outputName'] => true]);
            }
        }
        return $normalized;
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<int, true> $visited
     * @return array<string, mixed>
     */
    private function normalizeArrayPayload(array $payload, array $visited = []): array
    {
        $result = [];
        foreach ($payload as $key => $value) {
            $result[$key] = $this->normalizeValue($value, $visited);
        }

        return $result;
    }

    /**
     * Returns a list of validation error messages (empty array = valid).
     *
     * @return array<string>
     */
    public function validate(GeneratedDtoInterface $dto): array
    {
        $verdict = $this->wireVerdictOf($dto);
        if ($verdict !== null) {
            return $verdict;
        }
        $visited = [];

        // Finalised HERE, at the one exit, rather than at the dozen places that build a message.
        // A message this class writes either opens with `field "…"` — the subject label, a name the
        // document owns — or with an English word; `DtoServiceSupport::finalizeMessage()` capitalises only the second
        // kind, and ends both with a full stop. Anything the constraint validator already finalised
        // passes through unchanged, because the operation is idempotent.
        return array_map(
            callback: static fn(string $message): string => str_starts_with($message, 'field "')
                ? DtoServiceSupport::finalizeMessage($message, 'field "')
                : DtoServiceSupport::finalizeMessage($message),
            array: $this->validateDtoRecursive(
                dto: $dto,
                pathPrefix: '',
                visited: $visited,
            ),
        );
    }

    /**
     * Returns a list of validation error messages (empty array = valid).
     *
     * @param array<int, true> $visited
     * @return array<string>
     */
    private function validateDtoRecursive(GeneratedDtoInterface $dto, string $pathPrefix, array &$visited): array
    {
        $dtoId = spl_object_id($dto);
        if (array_key_exists($dtoId, $visited)) {
            // Re-visiting an ancestor = a true cycle. $visited is shared by reference and
            // backtracked (unset on ascent, see end of method), so siblings/DAG reuse still
            // start clean — only genuine ancestors remain marked during a descent. Report it
            // so validate() and serialization stay aligned: both fail on circular references
            // instead of producing partial/corrupted output.
            $subject = $pathPrefix === '' ? 'root' : $pathPrefix;
            return ["{$subject} contains a circular reference"];
        }
        $visited[$dtoId] = true;

        $errors = [];
        $meta = $this->getClassMeta($dto);

        // What the document says about the OBJECT rather than about one property — `minProperties`,
        // `dependentRequired`, `not`, a top-level conditional. The deserializer asks the same question
        // of the RAW body; a DTO built by hand never passed through it, so it is asked again here of
        // the payload the object reports. `properties` and `required` are not in this set by
        // construction, so nothing is reported twice. The one `required` the set does carry names keys
        // the class does not declare: the object cannot hold them, so only the raw body the
        // deserializer read can answer, and a DTO built by hand is not asked.
        $objectConstraints = array_filter(
            array: $this->resolveOpenApiObjectConstraintsByClass($dto::class),
            callback: static fn(string|int $keyword): bool => !in_array($keyword, ['additionalProperties', 'required'], true),
            mode: ARRAY_FILTER_USE_KEY,
        );
        if ($objectConstraints !== []) {
            // Named for the same reason the deserializer names it: an empty subject leaves the
            // message starting with its own separator. At the root there is no property name to use,
            // so `body` stands in — the same word on the way out as on the way in.
            $subject = $pathPrefix === '' ? 'body' : $pathPrefix;
            foreach ($this->constraintValidator->validate($subject, $this->toArray($dto), $objectConstraints) as $objectError) {
                $errors[] = $objectError;
            }
        }

        foreach ($meta['getters'] as $getterMeta) {
            $methodName = $getterMeta['methodName'];
            $propertyName = $getterMeta['propertyName'];
            $fieldName = $getterMeta['outputName'];
            $scopedFieldName = $pathPrefix === '' ? $fieldName : $pathPrefix . '.' . $fieldName;

            // Skip optional fields that were never provided in the request. Their getter
            // returns null (sentinel → null), which would otherwise be checked against a
            // non-nullable type constraint and produce a false "must be of type X" error.
            // Required fields are always validated so genuinely missing data is reported.
            if (!$getterMeta['required'] && !$this->fieldWasProvided($dto, $getterMeta)) {
                continue;
            }

            try {
                $value = $this->invokeGetter($dto, $methodName);
                $value = $this->coerceEmptyStringToNull($value, $getterMeta, $meta);

                $error = $this->validateValueAgainstTypes(
                    value: $value,
                    nonNullTypes: $getterMeta['nonNullTypeNames'],
                    allowsNull: $getterMeta['allowsNull'],
                    methodName: $methodName,
                );
                if ($error !== null) {
                    $errors[] = $error;
                }

                if (is_array($value) && $getterMeta['arrayItemTypeNames'] !== []) {
                    array_push(
                        $errors,
                        ...$this->validateArrayItemsAgainstTypes(
                            value: $value,
                            fieldName: $scopedFieldName,
                            expectedItemTypes: $getterMeta['arrayItemTypeNames'],
                        ),
                    );
                }

                // Enum instances are structurally valid by construction (the type check above
                // already confirmed the right enum class); recursing into their name/value
                // getters only re-checks always-true invariants. Skip it — cuts validation
                // cost on enum-heavy DTOs roughly in half.
                if ($value instanceof GeneratedDtoInterface && !$value instanceof UnitEnum) {
                    array_push(
                        $errors,
                        ...$this->validateDtoRecursive(
                            dto: $value,
                            pathPrefix: $scopedFieldName,
                            visited: $visited,
                        ),
                    );
                } elseif (is_array($value)) {
                    foreach ($value as $index => $itemValue) {
                        // Same enum short-circuit as the scalar branch. Invalid (non-enum) array
                        // items are already reported by validateArrayItemsAgainstTypes above.
                        if (!$itemValue instanceof GeneratedDtoInterface || $itemValue instanceof UnitEnum) {
                            continue;
                        }

                        array_push(
                            $errors,
                            ...$this->validateDtoRecursive(
                                dto: $itemValue,
                                pathPrefix: $scopedFieldName . '.' . (string)$index,
                                visited: $visited,
                            ),
                        );
                    }
                }

                $constraints = $meta['constraintsByField'][$propertyName] ?? null;
                if (is_array($constraints) && $constraints !== []) {
                    // A union whose only container is an object goes out as one (see the emitted
                    // `toArray()`), so its `[]` is judged as the `{}` it will be written as.
                    if (
                        is_array($value)
                        && array_is_list($value)
                        && !array_key_exists('type', $constraints)
                        && DtoServiceSupport::admitsObjectContainerOnly($constraints)
                    ) {
                        $value = (object)$value;
                    }
                    // A JSON object the deserializer put into an `array`-typed union field as a list is
                    // judged as the object it arrived as and is written back as (see
                    // withJsonObjectsRestored()), not as the list an `array` member with `minItems`
                    // would refuse.
                    if (is_array($value) && array_is_list($value) && array_key_exists($propertyName, DtoServiceSupport::jsonObjectsOf($dto))) {
                        $value = (object)$value;
                    }
                    array_push(
                        $errors,
                        ...$this->fieldValidator()->validate(
                            subject: sprintf('field "%s"', $scopedFieldName),
                            value: $value,
                            constraints: $constraints,
                        ),
                    );
                }
            } catch (LogicException $exception) {
                if (str_contains($exception->getMessage(), GeneratedDtoInterface::FIELD_NOT_PROVIDED_MESSAGE)) {
                    continue;
                }
                $errors[] = "Failed to call {$methodName}(): " . $exception->getMessage();
            } catch (Error $error) {
                // A genuine programming error (TypeError, undefined method, etc.) — most
                // likely a broken hand-written getter. Let it bubble instead of disguising
                // it as a corrupt output, which would hide the real fault.
                throw $error;
            } catch (Throwable $exception) {
                // Infrastructure exceptions must propagate instead of being converted into
                // validation messages, otherwise runtime failures are silently masked.
                throw new RuntimeException(
                    message: sprintf('Getter %s() threw infrastructure exception: %s', $methodName, $exception::class),
                    previous: $exception,
                );
            }
        }

        // Backtrack: this node is no longer an ancestor once its subtree is done, so a
        // sibling reusing the same DTO instance (DAG) is not misreported as a cycle.
        $visited = array_diff_key($visited, [$dtoId => true]);

        return $errors;
    }

    /**
     * Reads a presence-tracking flag getter name from normalization-map metadata.
     *
     * @param array<string, mixed> $metadata
     */
    private function flagGetterName(array $metadata, string $key): ?string
    {
        $name = $metadata[$key] ?? null;

        return is_string($name) && $name !== '' ? $name : null;
    }

    /**
     * Whether the field backing this getter was provided, by its generated `is<Name>Provided()`.
     * With no usable accessor (e.g. the public-getter fallback path) the field is treated as provided
     * so it is still validated.
     *
     * @param array{providedGetter: string|null, ...} $getterMeta
     */
    private function fieldWasProvided(object $dto, array $getterMeta): bool
    {
        $callable = $getterMeta['providedGetter'] !== null ? [$dto, $getterMeta['providedGetter']] : null;
        if ($callable === null || !is_callable($callable)) {
            return true;
        }

        try {
            return call_user_func($callable) === true;
        } catch (Throwable) {
            // Can't determine provenance → don't skip, let validation run.
            return true;
        }
    }

    /**
     * @param array<int, true> $visited object ids already being serialized (cycle guard)
     * @return array<string, mixed>
     */
    private function dtoToArray(object $dto, array $visited = []): array
    {
        // Mark $dto so a self-reference deeper in the graph is caught (parity with
        // validateDtoRecursive, which marks its root). Cycle DETECTION lives in
        // normalizeValue — dtoToArray must only MARK, never early-return here, or it would
        // short-circuit the legitimate first expansion when normalizeValue already marked $dto.
        $visited[spl_object_id($dto)] = true;

        $result = [];
        $meta = $this->getClassMeta($dto);

        foreach ($meta['getters'] as $getterMeta) {
            if ($this->isInternalOutputField($getterMeta['outputName'])) {
                continue;
            }

            if ($getterMeta['writeOnly'] || $getterMeta['isParameter']) {
                continue;
            }

            // An optional field that was never provided must be omitted, not emitted as
            // null. Generated getters return null (not a LogicException) for unset optional
            // values, so the provenance flags are the authoritative signal — same guard as
            // validateDtoRecursive and the DTO's own inRequest-gated toArray().
            if (!$getterMeta['required'] && !$this->fieldWasProvided($dto, $getterMeta)) {
                continue;
            }

            try {
                $rawValue = $this->invokeGetter($dto, $getterMeta['methodName']);
            } catch (LogicException $exception) {
                if (!str_contains($exception->getMessage(), GeneratedDtoInterface::FIELD_NOT_PROVIDED_MESSAGE)) {
                    throw $exception;
                }
                continue;
            } catch (Error $error) {
                // A genuine programming error (TypeError, undefined method, etc.) — most
                // likely a broken hand-written getter. Let it bubble instead of disguising
                // it as a corrupt output, which would hide the real fault.
                throw $error;
            } catch (Throwable $exception) {
                // Infrastructure exceptions (PDOException, FileNotFoundException, etc.)
                // should not be caught here — they indicate a genuine runtime problem
                // that should propagate and fail the operation, not silently skip the field.
                throw new RuntimeException(
                    message: sprintf('Getter %s() threw infrastructure exception: %s', $getterMeta['methodName'], $exception::class),
                    previous: $exception,
                );
            }

            $value = $this->coerceEmptyStringToNull($rawValue, $getterMeta, $meta);

            try {
                $normalized = $this->normalizeValue($value, $visited);
                // A map field must serialize as a JSON object; a plain array would become a JSON
                // list when its keys are dense integers.
                if ($getterMeta['isMap'] && is_array($normalized)) {
                    $normalized = $this->mapAsObject(
                        value: $normalized,
                        schema: $meta['constraintsByField'][$getterMeta['propertyName']] ?? [],
                    );
                }
                // A JSON object the deserializer put into an `array`-typed union field as a list: see
                // withJsonObjectsRestored().
                if (is_array($normalized) && array_is_list($normalized) && array_key_exists($getterMeta['propertyName'], DtoServiceSupport::jsonObjectsOf($dto))) {
                    $normalized = (object)$normalized;
                }
                $result[$getterMeta['outputName']] = $normalized;
            } catch (Throwable $e) {
                if (!$rawValue instanceof File) {
                    throw $e;
                }
                $result[$getterMeta['outputName']] = $this->normalizeValueFallback($rawValue);
            }
        }

        // The keys `additionalProperties` admitted beside the declared ones, after them.
        if (method_exists($dto, 'undeclaredProperties')) {
            $undeclared = $dto->undeclaredProperties();
            if (is_array($undeclared)) {
                $result += $this->normalizeArrayPayload($undeclared, $visited);
            }
        }

        return $result;
    }

    /**
     * A map as a JSON object at every level its schema says is a map. Only the outer level was cast,
     * so the inner maps of `additionalProperties: {additionalProperties: …}` went out as lists — `{}`
     * as `[]`, `{"0":1}` as `[1]` — and the deserializer refused its own output.
     *
     * @param array<array-key, mixed> $value
     * @param array<string, mixed> $schema
     */
    private function mapAsObject(array $value, array $schema): object
    {
        $valueSchema = is_array($schema['additionalProperties'] ?? null) ? $schema['additionalProperties'] : [];
        $isMap = is_array($valueSchema['additionalProperties'] ?? null) || ($valueSchema['type'] ?? null) === 'object'
            && !is_array($valueSchema['properties'] ?? null);
        if ($isMap) {
            foreach ($value as $key => $item) {
                if (is_array($item)) {
                    $value[$key] = $this->mapAsObject(value: $item, schema: $valueSchema);
                }
            }
        }

        return (object)$value;
    }

    /**
     * @throws LogicException
     * @throws Throwable
     */
    private function invokeGetter(object $dto, string $methodName): mixed
    {
        $callable = [$dto, $methodName];
        if (!is_callable($callable)) {
            throw new LogicException(sprintf('Getter %s::%s() is not callable.', $dto::class, $methodName));
        }

        return call_user_func($callable);
    }

    /**
     * @param array{propertyName: string, allowsNull: bool} $getterMeta
     * @param array{constraintsByField: array<string, array<string, mixed>>} $meta
     */
    private function coerceEmptyStringToNull(mixed $value, array $getterMeta, array $meta): mixed
    {
        if ($value !== '') {
            return $value;
        }

        if (!$getterMeta['allowsNull']) {
            return $value;
        }

        $constraints = $meta['constraintsByField'][$getterMeta['propertyName']] ?? [];
        $format = $constraints['format'] ?? null;

        if (!is_string($format)) {
            return $value;
        }

        if (!in_array($format, ['date', 'date-time', 'datetime'], true)) {
            return $value;
        }

        return null;
    }

    private function isInternalOutputField(string $outputName): bool
    {
        return array_key_exists($outputName, self::INTERNAL_OUTPUT_FIELDS);
    }

    /**
     * @param array<int, true> $visited object ids already being serialized (cycle guard)
     */
    private function normalizeValue(mixed $value, array $visited = []): mixed
    {
        if ($value === null) {
            return null;
        }

        if (is_array($value)) {
            $result = [];
            foreach ($value as $key => $item) {
                $result[$key] = $this->normalizeValue($item, $visited);
            }
            return $result;
        }

        if ($value instanceof BackedEnum) {
            return $value->value;
        }

        if ($value instanceof UnitEnum) {
            return $value->name;
        }

        if ($value instanceof File) {
            return $this->normalizeFileValue($value);
        }

        if ($value instanceof DateTimeInterface) {
            // Preserve sub-second precision when the value carries it; otherwise emit plain
            // RFC 3339 ('c'). The deserializer accepts both, so the round-trip is lossless.
            return $value->format('u') === '000000'
                ? $value->format('c')
                : $value->format('Y-m-d\TH:i:s.uP');
        }

        // Cycle guard for expandable objects (mirrors validateDtoRecursive's $visited):
        // a DTO graph with mutual references (built via array adders) would otherwise
        // recurse until the call stack is exhausted.
        if (is_object($value)) {
            $objectId = spl_object_id($value);
            if (array_key_exists($objectId, $visited)) {
                throw new RuntimeException(
                    message: sprintf('Circular reference detected for object of class %s', get_class($value)),
                );
            }
            $visited[$objectId] = true;
        }

        // A map field serialized as an object (via the DTO's toArray()). Keep it an object so dense
        // integer-like keys survive JSON encoding; normalize the values recursively.
        if ($value instanceof stdClass) {
            $object = new stdClass();
            foreach ((array)$value as $key => $item) {
                $object->{$key} = $this->normalizeValue($item, $visited);
            }
            return $object;
        }

        $toArrayUnavailable = false;
        if (is_object($value) && method_exists($value, 'toArray')) {
            try {
                $arrayValue = $value->toArray();
                if (is_array($arrayValue)) {
                    // Strip write-only fields of the nested DTO too (mirrors the root path in
                    // tryFastArray). Generated toArray() already omits them, so this is a
                    // belt-and-suspenders guard against an inconsistent hand-written toArray().
                    $normalized = $this->withJsonObjectsRestored(
                        dto: $value,
                        normalized: $this->applyOutputExclusions($value, $this->normalizeArrayPayload($arrayValue, $visited)),
                    );

                    // An object with nothing to write is `{}`, not `[]`. PHP spells both as the empty
                    // array, and the only place that still knows the schema said `type: object` is
                    // here — a generated DTO IS one. Without the cast a nested object with no value
                    // set left as `[]`, contradicting the document it was generated from, in every
                    // position: on its own, inside a list and inside a map. Restricted to a generated
                    // DTO on purpose: a hand-written `toArray()` makes no such promise.
                    // `{"0":"a"}` kept by `additionalProperties` is a list to PHP as well.
                    return self::isListShaped($normalized) && $value instanceof GeneratedDtoInterface
                        ? (object)$normalized
                        : $normalized;
                }
            } catch (LogicException $e) {
                if (!str_contains($e->getMessage(), GeneratedDtoInterface::FIELD_NOT_PROVIDED_MESSAGE)) {
                    throw $e;
                }
                // toArray() unusable for this value — skip JsonSerializable (jsonSerialize() in
                // generated DTOs delegates to toArray() and would re-throw). Fall through to the
                // reflection-based dtoToArray() path below, which skips not-provided fields.
                $toArrayUnavailable = true;
            }
        }

        if (!$toArrayUnavailable && $value instanceof JsonSerializable) {
            return $this->normalizeValue($value->jsonSerialize(), $visited);
        }

        if (is_object($value)) {
            $meta = $this->getClassMeta($value);
            if ($meta['getters'] !== []) {
                return $this->dtoToArray($value, $visited);
            }

            if (method_exists($value, '__toString')) {
                return (string)$value;
            }

            throw new LogicException(sprintf(
                'Cannot normalize object of class %s: no getters, no __toString.',
                get_class($value),
            ));
        }

        return $value;
    }

    private function normalizeValueFallback(mixed $value): mixed
    {
        if ($value instanceof UploadedFile) {
            return [
                'originalName' => $value->getClientOriginalName(),
                'clientMimeType' => $value->getClientMimeType(),
            ];
        }

        if ($value instanceof File) {
            return ['filename' => $value->getFilename()];
        }

        return null;
    }

    /**
     * @return array<string, bool|int|string|null>
     */
    private function normalizeFileValue(File $file): array
    {
        $mimeType = null;
        $size = null;

        try {
            $mimeType = $file->getMimeType();
        } catch (Throwable) {
        }

        try {
            $size = $file->getSize();
        } catch (Throwable) {
        }

        $result = [
            'filename' => $file->getFilename(),
            'mimeType' => $mimeType,
            'size' => $size,
        ];

        if ($file instanceof UploadedFile) {
            $result['originalName'] = $file->getClientOriginalName();
            $result['clientMimeType'] = $file->getClientMimeType();
        }

        return $result;
    }

    /**
     * @param list<string> $nonNullTypes type names with 'null' already stripped by the caller
     */
    private function validateValueAgainstTypes(
        mixed $value,
        array $nonNullTypes,
        bool $allowsNull,
        string $methodName,
    ): ?string {
        if ($value === null) {
            if ($allowsNull) {
                return null;
            }

            return sprintf(
                'Method %s() returned null but type is non-nullable %s.',
                $methodName,
                implode('|', $nonNullTypes),
            );
        }

        if ($nonNullTypes === []) {
            return null;
        }

        $errors = [];
        foreach ($nonNullTypes as $type) {
            $error = $this->validateValue($value, $type, $methodName);
            if ($error === null) {
                return null;
            }
            $errors[] = $error;
        }

        return implode(' | ', $errors);
    }

    private function validateValue(mixed $value, string $expectedType, string $methodName): ?string
    {
        return match ($expectedType) {
            'int' => is_int($value) ? null : "Method {$methodName}() must return int, got " . gettype($value),
            'float' => (is_float($value) || is_int(
                value: $value,
            )) ? null : "Method {$methodName}() must return float, got " . gettype($value),
            'string' => is_string($value) ? null : "Method {$methodName}() must return string, got " . gettype($value),
            'bool' => is_bool($value) ? null : "Method {$methodName}() must return bool, got " . gettype($value),
            'array' => is_array($value) ? null : "Method {$methodName}() must return array, got " . gettype($value),
            'mixed' => null,
            default => $this->validateObject($value, $expectedType, $methodName),
        };
    }

    /**
     * @param array<array-key, mixed> $value
     * @param list<string> $expectedItemTypes
     * @return list<string>
     */
    private function validateArrayItemsAgainstTypes(array $value, string $fieldName, array $expectedItemTypes): array
    {
        $errors = [];
        $allowsNull = in_array('null', $expectedItemTypes, true);
        // Strip 'null' once, not per item.
        $nonNullItemTypes = array_values(array_filter($expectedItemTypes, static fn(string $t): bool => $t !== 'null'));

        foreach ($value as $index => $itemValue) {
            // The item's name only appears in a message, so it is spelled out only when there is one:
            // a `sprintf()` per element of a list that passes was most of what this loop cost.
            if ($this->validateValueAgainstTypes($itemValue, $nonNullItemTypes, $allowsNull, $fieldName) === null) {
                continue;
            }

            $error = $this->validateValueAgainstTypes(
                value: $itemValue,
                nonNullTypes: $nonNullItemTypes,
                allowsNull: $allowsNull,
                methodName: sprintf('%s.%s', $fieldName, (string)$index),
            );

            if ($error !== null) {
                $errors[] = sprintf('field "%s".%s %s', $fieldName, (string)$index, $this->normalizeItemTypeError($error));
            }
        }

        return $errors;
    }

    private function normalizeItemTypeError(string $error): string
    {
        $mustPos = strpos($error, ' must ');
        if ($mustPos !== false) {
            return substr($error, $mustPos + 1);
        }

        $returnedPos = strpos($error, ' returned ');
        if ($returnedPos !== false) {
            return substr($error, $returnedPos + 1);
        }

        return $error;
    }

    private function validateObject(mixed $value, string $expectedType, string $methodName): ?string
    {
        if ($value instanceof $expectedType) {
            return null;
        }

        if (!class_exists($expectedType) && !enum_exists($expectedType)) {
            return null;
        }

        // A list item of a discriminated union may be a member two such unions share, which extends
        // neither base (see `DtoDeserializer::resolveDiscriminatorTargetClass()`): the mapping names it.
        if (is_object($value) && $this->isMappedMemberOf($value, $expectedType)) {
            return null;
        }

        if (enum_exists($expectedType)) {
            return "Method {$methodName}() must return enum {$expectedType}, got " . get_debug_type($value);
        }

        return "Method {$methodName}() must return instance of {$expectedType}, got " . get_debug_type($value);
    }

    /**
     * Whether `$baseClass` is a discriminated union whose own mapping names the class of `$value`.
     */
    private function isMappedMemberOf(object $value, string $baseClass): bool
    {
        $mapping = method_exists($baseClass, 'getDiscriminatorMapping') ? $baseClass::getDiscriminatorMapping() : null;

        return is_array($mapping) && in_array($value::class, $mapping, true);
    }

    private function isSerializableGetterName(string $name): bool
    {
        if (!str_starts_with($name, 'get') || $name === 'get') {
            return false;
        }

        return !array_key_exists($name, self::INTERNAL_GETTERS);
    }

    private function resolvePropertyNameFromGetterName(string $methodName): string
    {
        $suffix = substr($methodName, 3);

        return $suffix === '' ? '' : lcfirst($suffix);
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
     * @return array<string, string>
     */
    private function resolveOpenApiPropertyAliasesByClass(string $className): array
    {
        $method = $this->resolveMetadataMethod($className, ['getAliases']);
        if ($method === null) {
            return [];
        }

        $aliases = call_user_func($method);
        if (!is_array($aliases)) {
            return [];
        }

        $result = [];
        foreach ($aliases as $propertyName => $openApiName) {
            if (!is_string($propertyName) || !is_string($openApiName)) {
                continue;
            }

            $result[$propertyName] = $openApiName;
        }

        return $result;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function resolveOpenApiConstraintsByClass(string $className): array
    {
        $method = $this->resolveMetadataMethod($className, ['getConstraints']);
        if ($method === null) {
            return [];
        }

        $constraints = call_user_func($method);
        return is_array($constraints) ? $constraints : [];
    }

    /**
     * The schema-LEVEL constraints a generated class carries, or none.
     *
     * Emitted by the runtime renderer only when the document states something about the object as a
     * whole; an absent method means exactly that there is nothing to enforce.
     *
     * @param class-string $className
     * @return array<string, mixed>
     */
    private function resolveOpenApiObjectConstraintsByClass(string $className): array
    {
        if (array_key_exists($className, self::$objectConstraintsCache)) {
            return self::$objectConstraintsCache[$className];
        }

        $method = $this->resolveMetadataMethod($className, ['getObjectConstraints']);
        $constraints = $method === null ? [] : call_user_func($method);

        return self::$objectConstraintsCache[$className] = is_array($constraints) ? $constraints : [];
    }

    /**
     * @return array{
     *   getters: list<array{
     *     methodName: string,
     *     propertyName: string,
     *     outputName: string,
     *     allowsNull: bool,
     *     typeNames: list<string>,
     *     nonNullTypeNames: list<string>,
     *     arrayItemTypeNames: list<string>,
     *     writeOnly: bool,
     *     isParameter: bool,
     *     isMap: bool,
     *     required: bool,
     *     providedGetter: string|null
     *   }>,
     *   hasExcludedFromOutput: bool,
     *   aliasesByProperty: array<string, string>,
     *   constraintsByField: array<string, array<string, mixed>>
     * }
     */
    private function getClassMeta(object $dto): array
    {
        $className = $dto::class;
        if (array_key_exists($className, self::$classMetaCache)) {
            return self::$classMetaCache[$className];
        }

        $mapMeta = $this->buildClassMetaFromNormalizationMap($className);
        if ($mapMeta !== null) {
            return self::$classMetaCache[$className] = $mapMeta;
        }

        return self::$classMetaCache[$className] = $this->buildClassMetaFromPublicGetters($className);
    }

    /**
     * @return array{
     *   getters: list<array{
     *     methodName: string,
     *     propertyName: string,
     *     outputName: string,
     *     allowsNull: bool,
     *     typeNames: list<string>,
     *     nonNullTypeNames: list<string>,
     *     arrayItemTypeNames: list<string>,
     *     writeOnly: bool,
     *     isParameter: bool,
     *     isMap: bool,
     *     required: bool,
     *     providedGetter: string|null
     *   }>,
     *   hasExcludedFromOutput: bool,
     *   aliasesByProperty: array<string, string>,
     *   constraintsByField: array<string, array<string, mixed>>
     * }|null
     */
    private function buildClassMetaFromNormalizationMap(string $className): ?array
    {
        $mapCallable = [$className, 'getNormalizationMap'];
        if (!is_callable($mapCallable)) {
            return null;
        }

        $rawMap = call_user_func($mapCallable);
        if (!is_array($rawMap) || $rawMap === []) {
            return null;
        }

        $aliasesByProperty = $this->resolveOpenApiPropertyAliasesByClass($className);
        $constraintsByField = $this->resolveOpenApiConstraintsByClass($className);
        $getters = [];

        foreach ($rawMap as $propertyName => $row) {
            if (!is_string($propertyName) || !is_array($row)) {
                continue;
            }

            $methodName = $row['getter'] ?? null;
            if (!is_string($methodName) || $methodName === '' || !method_exists($className, $methodName)) {
                continue;
            }

            $type = $row['type'] ?? 'mixed';
            $typeNames = $this->normalizeTypeNamesFromMapType(
                className: $className,
                type: is_string($type) ? $type : 'mixed',
            );
            $allowsNull = ($row['nullable'] ?? false) === true;
            $metadata = $row['metadata'] ?? [];
            $outputName = $aliasesByProperty[$propertyName] ?? $propertyName;

            if (is_array($metadata) && is_string($metadata['openApiName'] ?? null) && $metadata['openApiName'] !== '') {
                $outputName = $metadata['openApiName'];
            }

            $metadataArr = is_array($metadata) ? $metadata : [];
            $writeOnly = ($metadataArr['writeOnly'] ?? false) === true;
            // Request transport, not payload: a field bound to a path/query/header/cookie parameter.
            $isParameter = in_array($metadataArr['in'] ?? null, DtoServiceSupport::PARAMETER_LOCATIONS, true);

            // The array item type is carried by the normalization map (reflection-free) for any
            // DTO generated by this version — presence of the key means the map is authoritative.
            // Reflection on the getter docblock is a fallback only for DTOs generated before the
            // key existed (and the hand-written / public-getter path).
            $arrayItemTypeNames = array_key_exists('arrayItemType', $metadataArr) && is_string($metadataArr['arrayItemType'])
                ? $this->extractArrayItemTypeNames($className, $metadataArr['arrayItemType'])
                : $this->resolveArrayItemTypeNames($className, $methodName);

            $getters[] = [
                'methodName' => $methodName,
                'propertyName' => $propertyName,
                'outputName' => $outputName,
                'allowsNull' => $allowsNull,
                'typeNames' => $typeNames,
                'nonNullTypeNames' => array_values(array_filter($typeNames, static fn(string $t): bool => $t !== 'null')),
                'arrayItemTypeNames' => $arrayItemTypeNames,
                'writeOnly' => $writeOnly,
                'isParameter' => $isParameter,
                // `object` normalization type marks a map (or free-form object): it must serialize
                // as a JSON object even when its keys are dense integers.
                'isMap' => is_string($type) && $type === 'object',
                'required' => ($metadataArr['required'] ?? false) === true,
                'providedGetter' => $this->flagGetterName($metadataArr, 'providedGetter'),
            ];
        }

        if ($getters === []) {
            return null;
        }

        $hasExcludedFromOutput = false;
        foreach ($getters as $getter) {
            if ($getter['writeOnly'] || $getter['isParameter']) {
                $hasExcludedFromOutput = true;
                break;
            }
        }

        return [
            'getters' => $getters,
            'hasExcludedFromOutput' => $hasExcludedFromOutput,
            'aliasesByProperty' => $aliasesByProperty,
            'constraintsByField' => $constraintsByField,
        ];
    }

    /**
     * @return array{
     *   getters: list<array{
     *     methodName: string,
     *     propertyName: string,
     *     outputName: string,
     *     allowsNull: bool,
     *     typeNames: list<string>,
     *     nonNullTypeNames: list<string>,
     *     arrayItemTypeNames: list<string>,
     *     writeOnly: bool,
     *     isParameter: bool,
     *     isMap: bool,
     *     required: bool,
     *     providedGetter: string|null
     *   }>,
     *   hasExcludedFromOutput: bool,
     *   aliasesByProperty: array<string, string>,
     *   constraintsByField: array<string, array<string, mixed>>
     * }
     */
    private function buildClassMetaFromPublicGetters(string $className): array
    {
        $aliasesByProperty = $this->resolveOpenApiPropertyAliasesByClass($className);
        $constraintsByField = $this->resolveOpenApiConstraintsByClass($className);
        $methods = get_class_methods($className);
        $getters = [];

        foreach ($methods as $methodName) {
            if (!$this->isSerializableGetterName($methodName)) {
                continue;
            }

            $propertyName = $this->resolvePropertyNameFromGetterName($methodName);
            if ($propertyName === '') {
                continue;
            }

            $getters[] = [
                'methodName' => $methodName,
                'propertyName' => $propertyName,
                'outputName' => $aliasesByProperty[$propertyName] ?? $propertyName,
                'allowsNull' => true,
                'typeNames' => ['mixed'],
                'nonNullTypeNames' => ['mixed'],
                'arrayItemTypeNames' => $this->resolveArrayItemTypeNames($className, $methodName),
                'writeOnly' => false,
                'isParameter' => false,
                'isMap' => false,
                // No normalization map → no provenance metadata. Treat every getter as
                // required so validation never silently skips a field on this fallback path.
                'required' => true,
                'providedGetter' => null,
            ];
        }

        return [
            'getters' => $getters,
            // Public-getter fallback never marks writeOnly, so the filter is always a no-op.
            'hasExcludedFromOutput' => false,
            'aliasesByProperty' => $aliasesByProperty,
            'constraintsByField' => $constraintsByField,
        ];
    }

    /**
     * @return list<string>
     */
    private function normalizeTypeNamesFromMapType(string $className, string $type): array
    {
        $parts = explode('|', $type);
        $result = [];

        foreach ($parts as $part) {
            $normalized = trim($part);
            if ($normalized === '') {
                continue;
            }

            $resolved = $this->normalizeDocTypeNameInClassContext($className, $normalized);
            if ($resolved === '') {
                continue;
            }

            $result[] = $resolved;
        }

        return $result === [] ? ['mixed'] : array_values(array_unique($result));
    }

    /**
     * Reflection fallback: reads the getter's @return docblock. Used only when the
     * normalization map does not carry the array item type (older generated DTOs, or the
     * public-getter path). Reflection-free callers pass the type string to
     * extractArrayItemTypeNames() directly.
     *
     * @return list<string>
     */
    private function resolveArrayItemTypeNames(string $className, string $methodName): array
    {
        if (!method_exists($className, $methodName)) {
            return [];
        }

        $reflection = new ReflectionMethod($className, $methodName);
        $docComment = $reflection->getDocComment();
        if (!is_string($docComment) || $docComment === '') {
            return [];
        }

        // The tag itself, the last one: the getter's docblock opens with the document's description,
        // and a "@return" in that text is not the type.
        if (preg_match_all('~^[ \t]*(?:/\*\*|\*)?[ \t]*@return[ \t]+([^\n\r*]+)~m', $docComment, $matches) < 1) {
            return [];
        }

        return $this->extractArrayItemTypeNames($className, trim((string)end($matches[1])));
    }

    /**
     * Parses an array/list generic type string (e.g. "array<Access>" or "array<string, Foo>")
     * into resolved item type names. Reflection-free — the type string comes either from the
     * normalization map (preferred) or from a getter docblock.
     *
     * @return list<string>
     */
    private function extractArrayItemTypeNames(string $className, string $typeString): array
    {
        if ($typeString === '') {
            return [];
        }

        $result = [];
        foreach ($this->topLevelGenericValueTypes($typeString) as $valueTypePart) {
            foreach (explode('|', $valueTypePart) as $rawTypeName) {
                $rawTypeName = trim($rawTypeName);
                // `?X` is `X|null` written short, and the generator writes it short: an item schema
                // marked `nullable` emits `array<?string>`. Read as one name it resolved to nothing
                // known, so the permission was lost and the null the document allows came back as
                // `returned null but type is non-nullable string`.
                if (str_starts_with($rawTypeName, '?')) {
                    $rawTypeName = substr($rawTypeName, 1);
                    $result[] = 'null';
                }
                $normalizedTypeName = $this->normalizeDocTypeNameInClassContext($className, $rawTypeName);
                if ($normalizedTypeName === '' || $normalizedTypeName === 'mixed') {
                    continue;
                }
                $result[] = $normalizedTypeName;
            }
        }

        return array_values(array_unique($result));
    }

    /**
     * The item type of every TOP-LEVEL `array<…>` / `list<…>` in a docblock type.
     *
     * Nesting is the whole point. A regex whose class cannot cross a `>` matches the INNER
     * generic of `array<array<string, DateTimeImmutable>>` and reports `DateTimeImmutable` as the
     * OUTER array's item type — so every item, itself a map, was reported as the wrong type and a
     * valid payload came back with an error for each element. The items of a nested generic are
     * arrays, which is what this says.
     *
     * @return list<string>
     */
    private function topLevelGenericValueTypes(string $typeString): array
    {
        $valueTypes = [];
        $length = strlen($typeString);

        for ($position = 0; $position < $length; $position++) {
            if ($typeString[$position] !== '<') {
                continue;
            }

            $inner = $this->balancedGenericContent($typeString, $position);
            if ($inner === null) {
                // Unbalanced: nothing after this point can be read with any confidence.
                break;
            }

            $genericName = $this->genericNameBefore($typeString, $position);
            if ($genericName === 'array' || $genericName === 'list') {
                $valueTypes[] = $this->genericValueType($inner);
            }

            // Step over the whole generic: what sits inside it is not a top-level item type.
            $position += strlen($inner) + 1;
        }

        return $valueTypes;
    }

    /**
     * The generic name written immediately before the `<` at $anglePosition, lowercased.
     */
    private function genericNameBefore(string $typeString, int $anglePosition): string
    {
        $end = $anglePosition;
        while ($end > 0 && ($typeString[$end - 1] === ' ' || $typeString[$end - 1] === "\t")) {
            $end--;
        }

        $start = $end;
        while ($start > 0) {
            $character = $typeString[$start - 1];
            if (!ctype_alnum($character) && $character !== '_') {
                break;
            }
            $start--;
        }

        return strtolower(substr($typeString, $start, $end - $start));
    }

    /**
     * What sits between the `<` at $anglePosition and its MATCHING `>`, or null when unbalanced.
     */
    private function balancedGenericContent(string $typeString, int $anglePosition): ?string
    {
        $depth = 0;
        $length = strlen($typeString);

        for ($position = $anglePosition; $position < $length; $position++) {
            $character = $typeString[$position];
            if ($character === '<') {
                $depth++;
                continue;
            }
            if ($character !== '>') {
                continue;
            }

            $depth--;
            if ($depth === 0) {
                return substr($typeString, $anglePosition + 1, $position - $anglePosition - 1);
            }
        }

        return null;
    }

    /**
     * The VALUE half of one generic's content: everything after its last depth-0 comma, so
     * `string, Foo` gives `Foo` and `Foo` gives `Foo`. A value that is itself generic is reported
     * as `array`, because that is what the item is at runtime — `?array` when it is nullable: a map
     * of nullable lists, `array<string, ?array<string>>`, lost the `?` and refused its own null.
     */
    private function genericValueType(string $inner): string
    {
        $depth = 0;
        $valueStart = 0;
        $length = strlen($inner);

        for ($position = 0; $position < $length; $position++) {
            $character = $inner[$position];
            if ($character === '<') {
                $depth++;
                continue;
            }
            if ($character === '>') {
                $depth--;
                continue;
            }
            if ($character === ',' && $depth === 0) {
                $valueStart = $position + 1;
            }
        }

        $valueType = trim(substr($inner, $valueStart));
        if (!str_contains($valueType, '<')) {
            return $valueType;
        }

        return str_starts_with($valueType, '?') ? '?array' : 'array';
    }

    private function normalizeDocTypeNameInClassContext(string $className, string $typeName): string
    {
        $typeName = trim($typeName, " \t\n\r\0\x0B()");
        if ($typeName === '') {
            return '';
        }

        if (str_starts_with($typeName, '?')) {
            $typeName = substr($typeName, 1);
        }

        $lower = strtolower($typeName);
        $builtinMap = [
            'integer' => 'int',
            'boolean' => 'bool',
            'double' => 'float',
            'real' => 'float',
            'null' => 'null',
            'int' => 'int',
            'float' => 'float',
            'string' => 'string',
            'bool' => 'bool',
            'array' => 'array',
            'mixed' => 'mixed',
        ];

        if (array_key_exists($lower, $builtinMap)) {
            return $builtinMap[$lower];
        }

        if (in_array($lower, ['self', 'static', '$this'], true)) {
            return $className;
        }

        $trimmed = ltrim($typeName, '\\');
        if ($trimmed === '') {
            return '';
        }

        if (class_exists($trimmed) || enum_exists($trimmed) || interface_exists($trimmed)) {
            return $trimmed;
        }

        $namespace = '';
        $lastSlashPos = strrpos($className, '\\');
        if ($lastSlashPos !== false) {
            $namespace = substr($className, 0, $lastSlashPos);
        }

        if ($namespace !== '') {
            $candidate = $namespace . '\\' . $trimmed;
            if (class_exists($candidate) || enum_exists($candidate) || interface_exists($candidate)) {
                return $candidate;
            }
        }

        return $trimmed;
    }
}
