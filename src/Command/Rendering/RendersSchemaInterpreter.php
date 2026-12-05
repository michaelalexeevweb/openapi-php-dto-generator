<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Command\Rendering;

use OpenapiPhpDtoGenerator\Command\Target\Emission\Syntax;
use OpenapiPhpDtoGenerator\Service\DtoServiceSupport;

/**
 * The schema INTERPRETER: the walker four of the five modes carry inside the class they emit.
 *
 * Laravel's rule vocabulary and Symfony's constraint attributes each cover part of what a schema can
 * say, and neither covers `contains`, `not`, `if`/`then`, `propertyNames`, `dependentSchemas`,
 * `unevaluated*` or a boolean subschema. What is left over is checked by a walker over the schema
 * LITERAL emitted next to it — and that walker is one piece of code, written once here.
 *
 * It is ordinary PHP. Nothing in what this trait emits references Symfony, Laravel or Yii; only the
 * ENTRY POINT differs, and each mode supplies its own:
 *
 *     symfony        #[Assert\Callback]        $context->buildViolation(...)->atPath(...)
 *     laravel        withValidator()           $validator->errors()->add($property, ...)
 *     laravel-data   the Laravel packaging, reached through RendersLaravelValidation
 *     yii3           #[Callback]               $result->addErrorWithoutPostProcessing($message, valuePath: ...)
 *
 * Why one copy rather than four: the walk is ~1500 emitted lines, and the parity suites exist to
 * prove the modes agree about a schema. Sharing the walker makes that agreement true BY
 * CONSTRUCTION, and leaves the suites to check the edges. Four copies would make it a hope.
 *
 * This lived in `RendersSymfonyDto` until it was extracted here, which is why its methods used to
 * be named after that one mode. The one place the sharing is visible from the outside is
 * `RendersYii3Dto::yii3RepackageInterpreterEntry()`, which string-replaces the Symfony entry with its
 * own and throws if the needle stops matching.
 *
 * @phpstan-import-type SchemaProperty from \OpenapiPhpDtoGenerator\Command\GenerateDtoCommand
 * @phpstan-import-type SchemaMetadata from \OpenapiPhpDtoGenerator\Command\GenerateDtoCommand
 *
 * @phpstan-ignore trait.unused
 */
trait RendersSchemaInterpreter
{
    /**
     * The property types of each class, for `interpreterValueKinds()`; reset with every generation.
     *
     * @var array<string, list<string>>
     */
    private array $interpreterPropertyTypes = [];

    /**
     * The RFC 3339 shape of a `format: date-time` string, as the interpreter checks it before its
     * patterns: an offset (`Z`, `z`, `+HH:MM` of a time of day) after an optional fraction, or one of
     * the two offset-less spellings every mode agrees on (`T` without a fraction, a space). yii3 also
     * checks a plain property's raw string against it.
     */
    private const string RFC3339_DATE_TIME_PATTERN = '/^\d{4}-\d{2}-\d{2}(T\d{2}:\d{2}:\d{2}((\.\d+)?(Z|z|[+-]([01]\d|2[0-3]):[0-5]\d))?| \d{2}:\d{2}:\d{2})$/D';

    /**
     * Every `format` the emitted interpreter can actually check, as the match arm that checks it and
     * the helpers that arm needs. A format absent from this map — or present with a `true` arm — is
     * one no mode enforces, which is what `openApiInterpreterChecksFormat()` reports.
     *
     * @var array<string, array{0: string, 1: array<int, string>}>
     */
    private const array OPENAPI_FORMAT_ARMS = [
        'date' => ['$this->isValidOpenApiDateFormat($value)', ['date']],
        'date-time' => ['$this->isValidOpenApiDateTimeFormat($value)', ['date-time']],
        'datetime' => ['$this->isValidOpenApiDateTimeFormat($value)', ['date-time']],
        'time' => ['$this->isValidOpenApiTimeFormat($value)', ['time']],
        'email' => ['filter_var($value, FILTER_VALIDATE_EMAIL) !== false', []],
        // The filter validates the domain as ASCII, so `a@пример.рф` — what idn-email is for — failed.
        'idn-email' => ['$this->isValidOpenApiIdnEmail($value)', ['idn-email', 'idn-hostname']],
        'uuid' => ['$this->isValidOpenApiUuid($value)', ['uuid']],
        // `uri` and `iri` are ABSOLUTE — only the `*-reference` forms allow a relative value, and the
        // runtime validator has always drawn that line. Mapping all four to the reference check made the
        // emitted interpreter accept `/rel/path` for `format: uri` in both framework modes.
        // The URL filter knows authority URIs only; `urn:isbn:0451450523` is a URI as well.
        'uri' => ['$this->isValidOpenApiUri($value)', ['uri']],
        'iri' => ['$this->isValidOpenApiIri($value)', ['iri']],
        'uri-reference' => ['$this->isValidOpenApiUriReference($value)', ['uri-reference']],
        'iri-reference' => ['$this->isValidOpenApiUriReference($value)', ['uri-reference']],
        'uri-template' => ['$this->isValidOpenApiUriTemplate($value)', ['uri-reference', 'uri-template']],
        'duration' => ['$this->isValidOpenApiDuration($value)', ['duration']],
        'json-pointer' => ['$this->isValidOpenApiJsonPointer($value)', ['json-pointer']],
        'relative-json-pointer' => ['$this->isValidOpenApiRelativeJsonPointer($value)', ['relative-json-pointer']],
        'regex' => ['$this->isValidOpenApiRegexFormat($value)', ['regex']],
        'hostname' => ['filter_var($value, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false', []],
        'idn-hostname' => ['$this->isValidOpenApiIdnHostname($value)', ['idn-hostname']],
        'ipv4' => ['filter_var($value, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false', []],
        'ipv6' => ['filter_var($value, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false', []],
        'byte' => ['$this->isValidOpenApiBase64($value)', ['base64']],
        'password' => ['true', []],
        'binary' => ['true', []],
    ];

    /**
     * The numeric formats, checked by their own emitted bounds block rather than by a `match` arm in
     * `isValidOpenApiStringFormat()`.
     *
     * @var array<int, string>
     */
    private const array OPENAPI_NUMERIC_FORMATS = ['int32', 'int64', 'uint32', 'uint64'];

    /**
     * Marks a subschema written AROUND a built class rather than by it — the keywords beside
     * `allOf: [$ref Coral]` on a property held as Coral, and everything below them. Coral never heard
     * of those, so the interpreter judges them against its payload view instead of skipping the value
     * as "a nested DTO that checks itself".
     */
    private const string AROUND_NESTED_DTO_MARKER = 'x-php-around-dto';

    /**
     * The lines of a payload view that add the keys a hydrated DTO kept beside its properties — the
     * names a schema using the class requires and the class does not declare
     * (`hood: {allOf: [$ref Hood], required: [fin]}`). Without them the enclosing class's callback reads
     * Hood's view, finds no `fin` and refuses the payload that sent it.
     */
    private function receivedUndeclaredKeysIntoPayload(string $property): string
    {
        return <<<PHP
        // The keys a schema using this class requires and none of its properties declares, as received.
        foreach (\$this->{$property} as \$openApiName => \$value) {
            \$payload[\$openApiName] = \$value;
        }

PHP;
    }

    /**
     * @param array<string, mixed> $constraints
     * @param array<string, string> $phpToOpenApiNameMap PHP name -> OpenAPI name mapping
     * @param array<string, string> $providedGetters PHP name -> presence getter (`isXProvided`), optional properties only
     * @param array{enum: bool, temporal: bool} $valueKinds non-scalar value kinds the callback can meet
     * @param bool $payloadIsHydratedObject whether the interpreter runs over THIS object once it is built,
     *                                      as in Symfony mode. False for a mode that enters the interpreter
     *                                      its own way and feeds it the raw decoded payload, where neither
     *                                      the `#[Assert\Callback]` entry point, the object-payload view it
     *                                      needs, nor any nested-DTO handling can apply — see
     *                                      `RendersLaravelValidation::renderLaravelInterpreterBlock()`.
     * @param array<string, mixed> $recursiveSchemas folded schemas a `x-openapi-recurse` marker points
     *                                               back into, keyed by class name. A recursive schema
     *                                               cannot be written out inline — the literal would be
     *                                               infinite — so it is emitted once and re-entered.
     * @param bool $ownsPayloadView whether the CALLER writes its own `toOpenApiValidationPayload()` and
     *                              replaces the one emitted here. Yii3 mode does: presence there is an
     *                              uninitialised property, not a boolean flag. Its two constants are read
     *                              by nothing once that swap happens, so they are not emitted either.
     * @param bool $judgesUnionsAroundNestedDtos whether a nested DTO's skip still judges the `oneOf` /
     *                                           `anyOf` around it against its payload view. Symfony
     *                                           needs it: nothing else counts those branches.
     *                                           Yii3 does not — a union of classes is held as the decoded
     *                                           array there, and its native rules read the keys the payload
     *                                           view does not hold (a `required` name no property declares).
     * @param bool $readsRawJsonShapes whether the caller can hand the interpreter its payload with every
     *                                 JSON object of the raw body a `\stdClass`. Laravel can, when the raw
     *                                 body arrives: a PHP array is then the JSON array it was, and no
     *                                 `type: object`. The caller says per run, through
     *                                 `self::$openApiJsonShapesKnown`, whether it did.
     * @param string|null $receivedUndeclaredKeysProperty the property of a Symfony DTO that holds, by wire
     *                                                    name, the keys a schema using the class requires
     *                                                    and no property declares; the payload view shows
     *                                                    them after the declared ones
     * @return array{consts: string, methods: string}
     */
    private function renderInterpreterBlock(
        array $constraints,
        array $phpToOpenApiNameMap,
        array $providedGetters,
        array $valueKinds,
        bool $payloadIsHydratedObject = true,
        array $recursiveSchemas = [],
        bool $ownsPayloadView = false,
        bool $judgesUnionsAroundNestedDtos = true,
        bool $readsRawJsonShapes = false,
        ?string $receivedUndeclaredKeysProperty = null,
    ): array {
        if ($constraints === []) {
            return ['consts' => '', 'methods' => ''];
        }

        // Before ANYTHING reads the schema: the emitted constant below and the keyword flags that
        // decide which branches to emit are both derived from this array, and a boolean left in it
        // would be invisible to both.
        $constraints = $this->expandBooleanSubschemasForInterpreter($constraints);

        $constraintsLiteral = $this->renderPhpArrayLiteral($constraints, 1);
        $nameMapLiteral = $this->renderPhpArrayLiteral($phpToOpenApiNameMap, 1);
        $providedGettersLiteral = $this->renderPhpArrayLiteral($providedGetters, 1);
        // Which keyword blocks to emit is decided over the folded schemas as well: a `not` that appears
        // ONLY inside a recursive fold still has to have its block emitted, or the re-entered schema
        // would reference logic that is not there.
        $keywordSource = $constraints;
        foreach ($recursiveSchemas as $foldedClass => $fold) {
            $keywordSource['x-openapi-fold-' . $foldedClass] = $fold;
        }

        $methods = $this->renderInterpreterMethods(
            constraints: $keywordSource,
            valueKinds: $valueKinds,
            payloadIsHydratedObject: $payloadIsHydratedObject,
            resolvesRecursiveRefs: $recursiveSchemas !== [],
            judgesUnionsAroundNestedDtos: $judgesUnionsAroundNestedDtos,
            // Symfony is the one mode that runs over its hydrated object with its own payload view. Its
            // serializer reads every `DateTimeImmutable` property with PHP's free-form parser, so a
            // date-time the interpreter meets as a string — a list of lists, a union held as decoded —
            // is judged as leniently as that parser judges the property next to it.
            readsDateTimeLeniently: $payloadIsHydratedObject && !$ownsPayloadView,
            readsRawJsonShapes: $readsRawJsonShapes,
            receivedUndeclaredKeysProperty: $receivedUndeclaredKeysProperty,
        );

        // The emitted helpers name every class they use in full — `\BackedEnum`, `\stdClass` — and the
        // rendered file imports each one only where no class of the document owns that short name. They
        // were imported unconditionally from here, and a schema named `BackedEnum` was a fatal in Symfony
        // mode and a silently retargeted `instanceof` in yii3.
        // The name map and the presence flags exist only for `toOpenApiValidationPayload()`, which
        // turns THIS object into a payload. A mode validating a raw array never calls it, and the
        // two constants would be emitted empty and read by nobody.
        $payloadViewConsts = $payloadIsHydratedObject && !$ownsPayloadView
            ? <<<PHP

    private const array OPENAPI_PHP_TO_NAME_MAP = {$nameMapLiteral};

    private const array OPENAPI_PROVIDED_GETTERS = {$providedGettersLiteral};

PHP
            : '';

        $recursiveSchemaConsts = '';
        if ($recursiveSchemas !== []) {
            $recursiveLiteral = $this->renderPhpArrayLiteral($recursiveSchemas, 1);
            $recursiveSchemaConsts = <<<PHP

    /**
     * The schemas a `x-openapi-recurse` marker re-enters, keyed by the class they came from. A
     * self-referential schema has no finite inline form, so it is written once and followed at runtime;
     * `OPENAPI_MAX_VALIDATION_DEPTH` is what bounds the walk.
     *
     * @var array<string, mixed>
     */
    private const array OPENAPI_RECURSIVE_SCHEMAS = {$recursiveLiteral};

PHP;
        }

        return [
            'consts' => <<<PHP
    private const array OPENAPI_VALIDATION_CONSTRAINTS = {$constraintsLiteral};
{$payloadViewConsts}{$recursiveSchemaConsts}
    private const int OPENAPI_MAX_VALIDATION_DEPTH = 256;
PHP,
            'methods' => $methods,
        ];
    }

    /**
     * @param array<string, mixed> $constraints
     * @param array{enum: bool, temporal: bool} $valueKinds
     * @param string|null $receivedUndeclaredKeysProperty see `renderInterpreterBlock()`
     */
    private function renderInterpreterMethods(
        array $constraints,
        array $valueKinds,
        bool $payloadIsHydratedObject = true,
        bool $resolvesRecursiveRefs = false,
        bool $judgesUnionsAroundNestedDtos = true,
        bool $readsDateTimeLeniently = false,
        bool $readsRawJsonShapes = false,
        ?string $receivedUndeclaredKeysProperty = null,
    ): string {
        $hasConst = $this->schemaUsesKeyword($constraints, 'const');
        $hasType = $this->schemaUsesKeyword($constraints, 'type');
        $hasEnum = $this->schemaUsesKeyword($constraints, 'enum');
        $hasMinLength = $this->schemaUsesKeyword($constraints, 'minLength');
        $hasMaxLength = $this->schemaUsesKeyword($constraints, 'maxLength');
        $hasPattern = $this->schemaUsesKeyword($constraints, 'pattern');
        $hasFormat = $this->schemaUsesKeyword($constraints, 'format');
        $hasMinimum = $this->schemaUsesKeyword($constraints, 'minimum');
        $hasMaximum = $this->schemaUsesKeyword($constraints, 'maximum');
        $hasExclusiveMinimum = $this->schemaUsesKeyword($constraints, 'exclusiveMinimum');
        $hasExclusiveMaximum = $this->schemaUsesKeyword($constraints, 'exclusiveMaximum');
        $hasMultipleOf = $this->schemaUsesKeyword($constraints, 'multipleOf');
        $hasMinItems = $this->schemaUsesKeyword($constraints, 'minItems');
        $hasMaxItems = $this->schemaUsesKeyword($constraints, 'maxItems');
        $hasUniqueItems = $this->schemaUsesKeyword($constraints, 'uniqueItems');
        // Nullable modifies only the type check; independent assertions still inspect null.
        $hasNullable = $this->schemaUsesKeyword($constraints, 'nullable');
        $hasMinProperties = $this->schemaUsesKeyword($constraints, 'minProperties');
        $hasMaxProperties = $this->schemaUsesKeyword($constraints, 'maxProperties');
        $hasRequired = $this->schemaUsesKeyword($constraints, 'required');
        $hasProperties = $this->schemaUsesKeyword($constraints, 'properties');
        $hasPatternProperties = $this->schemaUsesKeyword($constraints, 'patternProperties');
        $hasPropertyNames = $this->schemaUsesKeyword($constraints, 'propertyNames');
        $hasDependentRequired = $this->schemaUsesKeyword($constraints, 'dependentRequired');
        $hasDependentSchemas = $this->schemaUsesKeyword($constraints, 'dependentSchemas');
        $hasOneOf = $this->schemaUsesKeyword($constraints, 'oneOf');
        $hasAnyOf = $this->schemaUsesKeyword($constraints, 'anyOf');
        $hasAllOf = $this->schemaUsesKeyword($constraints, 'allOf');
        $hasNot = $this->schemaUsesKeyword($constraints, 'not');
        $hasIf = $this->schemaUsesKeyword($constraints, 'if');
        $hasPrefixItems = $this->schemaUsesKeyword($constraints, 'prefixItems');
        $hasItems = $this->schemaUsesKeyword($constraints, 'items');
        $hasContains = $this->schemaUsesKeyword($constraints, 'contains');
        $hasUnevaluatedItems = $this->schemaUsesKeyword($constraints, 'unevaluatedItems');
        $hasAdditionalProperties = $this->schemaUsesKeyword($constraints, 'additionalProperties');
        $hasUnevaluatedProperties = $this->schemaUsesKeyword($constraints, 'unevaluatedProperties');
        $hasContentEncoding = $this->schemaUsesKeyword($constraints, 'contentEncoding');
        $hasContentMediaType = $this->schemaUsesKeyword($constraints, 'contentMediaType');
        $hasContentSchema = $this->schemaUsesKeyword($constraints, 'contentSchema');

        $needsListLogic = $hasPrefixItems || $hasItems || $hasContains || $hasUnevaluatedItems;
        // The defined/pattern-matched property sets and the evaluated item indices exist only to
        // feed the additionalProperties / unevaluatedProperties / unevaluatedItems checks — without
        // those keywords they would be written but never read, so do not emit them at all.
        $needsObjectTracking = $hasAdditionalProperties || $hasUnevaluatedProperties;
        $needsItemIndexTracking = $hasUnevaluatedItems;
        // An in-place applicator's branch evaluates positions too — `allOf: [{items: …}]` covers every
        // item for an `unevaluatedItems` beside it. Only worth walking when both halves exist.
        $hasApplicators = $hasAllOf || $hasAnyOf || $hasOneOf || $hasIf || $hasDependentSchemas;
        $needsApplicatorItems = $hasUnevaluatedItems && $hasApplicators;
        $needsApplicatorProperties = $hasUnevaluatedProperties && $hasApplicators;
        // prefixItems consumes the leading positions; `items` only needs the offset when both are
        // present in the same schema.
        $needsPrefixOffset = $hasPrefixItems && $hasItems;
        $needsMatcher = $hasContains || $hasNot || $hasIf || $hasOneOf || $hasAnyOf;
        $needsTypeMatcher = $hasType;
        $needsStringValidation = $hasMinLength || $hasMaxLength || $hasPattern || $hasFormat;
        $needsNumericValidation = $hasMinimum || $hasMaximum || $hasExclusiveMinimum || $hasExclusiveMaximum || $hasMultipleOf;

        // The emitted validator interprets this DTO's own constant, so the keyword *values* are
        // known here as well: only the branches those values can reach are worth emitting.
        $usedTypes = $this->collectSchemaKeywordStrings($constraints, 'type');
        $hasUnionType = $this->schemaKeywordHasListValue($constraints, 'type');
        // A union with a list member and an object member: a PHP list there is read as the JSON array it
        // almost always was, not also as an object keyed 0..n-1 — see openApiListBelongsToArrayBranch().
        $needsListBranchGate = $needsTypeMatcher
            && ($hasOneOf || $hasAnyOf)
            && in_array('array', $usedTypes, true)
            && in_array('object', $usedTypes, true);
        $usedFormats = $this->collectSchemaKeywordStrings($constraints, 'format');
        $usedContentEncodings = array_map('strtolower', $this->collectSchemaKeywordStrings($constraints, 'contentEncoding'));
        $usedNumericFormats = array_values(array_intersect($usedFormats, self::OPENAPI_NUMERIC_FORMATS));
        $needsNumericFormatValidation = $usedNumericFormats !== [];
        $hasMinContains = $this->schemaUsesKeyword($constraints, 'minContains');
        $hasMaxContains = $this->schemaUsesKeyword($constraints, 'maxContains');
        $needsCollectionCountValidation = $hasMinItems || $hasMaxItems || $hasUniqueItems || $hasMinProperties || $hasMaxProperties;
        $needsValueNormalization = $hasConst
            || $hasEnum
            || $hasType
            || $needsNumericValidation
            || $needsNumericFormatValidation
            || $needsStringValidation;
        $canHoldEnum = $valueKinds['enum'];
        $canHoldTemporal = $valueKinds['temporal'];
        $needsStructuralNormalization = $hasConst || $hasEnum || $hasRequired
            || $hasProperties
            || $hasPatternProperties
            || $hasPropertyNames
            || $hasDependentRequired
            || $hasDependentSchemas
            || $hasAdditionalProperties
            || $hasUnevaluatedProperties
            // These read a nested DTO's state, which is private: they need the payload view.
            // uniqueItems compares items by the payload they report; the property count and the
            // discriminator check read it the same way.
            || $hasUniqueItems
            || $needsCollectionCountValidation
            || $hasOneOf;
        // Skipping a nested DTO — it validates its own schema through its own callback — is a question
        // only a hydrated payload can raise. Over a raw decoded payload every value is an array or a
        // scalar, so the helper would be emitted to answer `false` at four call sites.
        $needsGeneratedDtoSkip = $payloadIsHydratedObject
            && ($hasProperties || $hasPrefixItems || $hasItems || $hasAdditionalProperties);
        // What the nested DTO cannot see is the union AROUND it: a member class checks its own object
        // keywords, never the `oneOf` / `anyOf` it is one branch of — only the enclosing schema can count
        // which branches the value matches. Skipped together with the rest, an overlapping `oneOf` whose
        // matched member had an interpreter of its own accepted `{}` as matching once. A `not` or an
        // `allOf` beside the properties is not around the class but part of it — the class checks it
        // itself, and judging it here too reported every violation twice.
        $needsNestedDtoApplicators = $judgesUnionsAroundNestedDtos && $needsGeneratedDtoSkip && ($hasOneOf || $hasAnyOf);
        // A subschema written AROUND the built class — the keywords beside `allOf: [$ref Coral]` — is no
        // part of the class's own check: the value is judged against it like any other, through its
        // payload view. Skipped, `required`, `minProperties`, `not`, `if` and every union beside the
        // reference went unchecked wherever the class carried an interpreter of its own.
        $judgesAroundNestedDtos = $needsGeneratedDtoSkip && $this->schemaUsesKeyword($constraints, self::AROUND_NESTED_DTO_MARKER);
        // The guard at each of the four places a nested value is walked into, emitted only when such a
        // value can be a DTO at all.
        $skipNestedDto = static function (
            string $accessor,
            string $schemaAccessor,
            string $pathExpression,
            string $indent = '                ',
            string $extraBeforeContinue = '',
        ) use (
            $needsGeneratedDtoSkip,
            $needsNestedDtoApplicators,
            $judgesAroundNestedDtos,
        ): string {
            if (!$needsGeneratedDtoSkip) {
                return '';
            }
            $notAround = $judgesAroundNestedDtos
                ? sprintf(
                    " && !(is_array(%s) && array_key_exists('%s', %s))",
                    $schemaAccessor,
                    self::AROUND_NESTED_DTO_MARKER,
                    $schemaAccessor,
                )
                : '';
            $applicators = $needsNestedDtoApplicators
                ? sprintf(
                    "%s    \$errors = [...\$errors, ...\$this->validateOpenApiApplicatorsAroundDto(%s, %s, %s, \$depth + 1)];\n",
                    $indent,
                    $accessor,
                    $schemaAccessor,
                    $pathExpression,
                )
                : '';

            return sprintf(
                "%sif (\$this->isGeneratedOpenApiDtoObject(%s)%s) {\n%s%s%s    continue;\n%s}\n",
                $indent,
                $accessor,
                $notAround,
                $applicators,
                $extraBeforeContinue,
                $indent,
                $indent,
            );
        };

        $sections = [];
        // The Symfony entry point and the object-payload view it feeds the interpreter. A mode that
        // enters the interpreter differently and hands it a raw array (Laravel) must not carry them:
        // the attribute would reference constraint classes the DTO does not import, and the payload
        // view reads instance properties that the static packaging cannot reach.
        if ($payloadIsHydratedObject) {
            $sections[] = <<<'PHP'
    #[Assert\Callback]
    public function validateOpenApiConstraints(\Symfony\Component\Validator\Context\ExecutionContextInterface $context): void
    {
        foreach ($this->validateOpenApiNode($this->toOpenApiValidationPayload(), self::OPENAPI_VALIDATION_CONSTRAINTS, 'payload', 0) as $error) {
            $violation = $context->buildViolation(str_ends_with($error, '.') ? $error : $error . '.');
            $path = self::openApiViolationPath($error);
            if ($path !== null) {
                $violation->atPath($path);
            }
            $violation->addViolation();
        }
    }

    /**
     * This DTO as an OpenAPI-named payload — machinery for the generated validation, not an API to
     * call. It is public only because an enclosing DTO is a different class and needs this view of
     * a nested one. For output, use the Symfony serializer.
     *
     * @internal
     *
     * @return array<string, mixed>
     */
    public function toOpenApiValidationPayload(): array
    {
        $payload = [];
        foreach (self::OPENAPI_PHP_TO_NAME_MAP as $phpName => $openApiName) {
            // A required property always exists. An optional one belongs in the payload only when
            // it was actually provided — its presence getter says so, whichever normalizer filled
            // it; iterating the object's properties would put the presence flags in as well and trip
            // `additionalProperties: false`.
            $providedGetter = self::OPENAPI_PROVIDED_GETTERS[$phpName] ?? null;
            if ($providedGetter !== null && $this->{$providedGetter}() !== true) {
                continue;
            }
            $payload[$openApiName] = $this->{$phpName};
        }

        return $payload;
    }

PHP;
            if ($receivedUndeclaredKeysProperty !== null) {
                $sections[array_key_last($sections)] = str_replace(
                    search: "\n        return \$payload;\n",
                    replace: "\n" . $this->receivedUndeclaredKeysIntoPayload($receivedUndeclaredKeysProperty) . "\n        return \$payload;\n",
                    subject: $sections[array_key_last($sections)],
                );
            }
        }

        // A self-referential schema is stored once and pointed at. Resolved here, at the single entry
        // point of the walk, so every position that can hold one — a property, an item, a branch — gets
        // it for free. The local keywords win over the stored ones: `nullable` is added at the marker.
        $resolveRecursiveRef = $resolvesRecursiveRefs
            ? <<<'PHP'

        $recursiveRef = $schema['x-openapi-recurse'] ?? null;
        if (is_string($recursiveRef) && array_key_exists($recursiveRef, self::OPENAPI_RECURSIVE_SCHEMAS)) {
            /** @var array<string, mixed> $resolved */
            $resolved = self::OPENAPI_RECURSIVE_SCHEMAS[$recursiveRef];
            $schema = [...$resolved, ...array_diff_key($schema, ['x-openapi-recurse' => true])];
        }
PHP
            : '';

        $sections[] = <<<PHP
    /**
     * @param array<string, mixed> \$schema
     * @return array<int, string>
     */
    private function validateOpenApiNode(mixed \$value, array \$schema, string \$path, int \$depth): array
    {
        if (\$depth > 0) {
            return \$this->validateOpenApiNodeUnchecked(\$value, \$schema, \$path, \$depth);
        }
        try {
            return \$this->validateOpenApiNodeUnchecked(\$value, \$schema, \$path, \$depth);
        } catch (\\OverflowException \$error) {
            return [\$error->getMessage()];
        }
    }

    /**
     * @param array<string, mixed> \$schema
     * @return array<int, string>
     */
    private function validateOpenApiNodeUnchecked(mixed \$value, array \$schema, string \$path, int \$depth): array
    {
        // An incomplete check is not a branch mismatch: not/if/anyOf must not invert or swallow it.
        if (\$depth >= self::OPENAPI_MAX_VALIDATION_DEPTH) {
            throw new \\OverflowException(\$path . ' exceeds maximum validation depth.');
        }
{$resolveRecursiveRef}
        \$errors = [];
PHP;

        // The local setup lines belong to the same statement group as `$errors = []`, so they are
        // appended to that section instead of becoming blank-line separated sections of their own.
        $prologue = [];
        if ($needsValueNormalization) {
            // With neither enums nor dates in play there is nothing to normalize, so skip the hop.
            $prologue[] = $canHoldEnum || $canHoldTemporal
                ? '        $normalizedValue = $this->normalizeOpenApiCallbackValue($value, $schema);'
                : '        $normalizedValue = $value;';
        }

        if ($needsStructuralNormalization) {
            $prologue[] = '        $structuredValue = $this->normalizeOpenApiStructuralValue($value);';
            // A non-empty LIST is a JSON array, and the object keywords ignore an array: `required`,
            // `properties`, `dependentRequired` refused `[1, 2, 3]` as an object missing its keys. Only
            // where `type` pins `object` is a list a map keyed 0..n-1. The empty array stays an object
            // — decoded, `[]` and `{}` are one value, and `json_encode([])` is how a PHP client sends
            // the empty object. A list that survives is that object, so every key below is a NAME:
            // `{"0": 1, "1": 2}` skipped `additionalProperties` as list indexes and passed unchecked.
            $prologue[] = <<<'PHP'
        if (
            is_array($structuredValue)
            && $structuredValue !== []
            && array_is_list($structuredValue)
            && (!in_array('object', (array)($schema['type'] ?? []), true) || in_array('array', (array)($schema['type'] ?? []), true))
        ) {
            $structuredValue = null;
        }
PHP;
        }

        if ($prologue !== []) {
            $sections[array_key_last($sections)] .= "\n" . implode("\n", $prologue);
        }

        if ($hasConst) {
            $sections[] = <<<'PHP'
        if (array_key_exists('const', $schema)) {
            $fingerprint = $this->jsonValueFingerprint($normalizedValue);
            if ($fingerprint === null) {
                $errors[] = sprintf('%s: JSON equality traversal exceeds its limits', $path);
            } elseif ($fingerprint !== $this->jsonValueFingerprint($schema['const'])) {
                $expected = json_encode($schema['const']);
                $errors[] = sprintf('%s must equal %s', $path, $expected !== false ? $expected : var_export($schema['const'], true));
            }
        }
PHP;
        }

        if ($hasEnum) {
            $enumMatch = $this->emitterProfile->syntax->uses(Syntax::ARRAY_PREDICATES)
                ? <<<'PHP'
            $matches = $fingerprint !== null && array_any($schema['enum'], fn(mixed $candidate): bool => $fingerprint === $this->jsonValueFingerprint($candidate));

PHP
                : <<<'PHP'
            $matches = false;
            if ($fingerprint !== null) {
                foreach ($schema['enum'] as $candidate) {
                    if ($fingerprint === $this->jsonValueFingerprint($candidate)) {
                        $matches = true;
                        break;
                    }
                }
            }

PHP;
            $sections[] = <<<'PHP'
        if (is_array($schema['enum'] ?? null)) {
            $fingerprint = $this->jsonValueFingerprint($normalizedValue);

PHP . $enumMatch . <<<'PHP'
            if ($fingerprint === null) {
                $errors[] = sprintf('%s: JSON equality traversal exceeds its limits', $path);
            } elseif (!$matches) {
                $allowed = implode(', ', array_map(
                    static function (mixed $allowedValue): string {
                        $json = json_encode($allowedValue);
                        return $json !== false ? $json : var_export($allowedValue, true);
                    },
                    $schema['enum'],
                ));
                $errors[] = sprintf('%s must be one of: %s', $path, $allowed);
            }
        }
PHP;
        }

        // A member held as the decoded value — an inline union nested in an outer one, whose classes
        // nothing builds — has no class to ask: the tag is read from its keys, a missing or unknown one
        // is refused, and the member it names must be the branch that matched (`x-discriminator-branches`,
        // the branch index per tag). Under `anyOf` that branch is judged on its own.
        $decodedDiscriminatorCheck = $this->schemaUsesKeyword($constraints, 'x-discriminator-map')
            ? <<<'PHP'
 elseif (
                    $discriminatorProperty !== null
                    && $discriminatorMap !== null
                    && ((is_array($value) && !array_is_list($value)) || $value instanceof \stdClass)
                ) {
                    $discriminatorCarrier = (array)$value;
                    if (!array_key_exists($discriminatorProperty, $discriminatorCarrier)) {
                        $errors[] = sprintf('%s discriminator property %s is required', $path, $discriminatorProperty);
                    } else {
                        $discriminatorValue = $discriminatorCarrier[$discriminatorProperty];
                        $mapKey = is_scalar($discriminatorValue) ? (string)$discriminatorValue : null;
                        $memberBranch = $mapKey !== null && is_array($schema['x-discriminator-branches'] ?? null)
                            ? ($schema['x-discriminator-branches'][$mapKey] ?? null)
                            : null;
                        if ($mapKey === null || !array_key_exists($mapKey, $discriminatorMap)) {
                            $errors[] = sprintf(
                                '%s discriminator %s must be one of: %s',
                                $path,
                                $discriminatorProperty,
                                implode(', ', array_keys($discriminatorMap)),
                            );
                        } elseif (is_int($memberBranch)) {
                            $memberSchema = $schema['anyOf'][$memberBranch] ?? null;
                            $memberMatched = $matchedBranchIndex !== null
                                ? $matchedBranchIndex === $memberBranch
                                : !is_array($memberSchema) || $this->validateOpenApiNode($value, $memberSchema, $path, $depth + 1) === [];
                            if (!$memberMatched) {
                                $errors[] = sprintf('%s discriminator %s must match concrete class', $path, $discriminatorProperty);
                            }
                        }
                    }
                }
PHP
            : '';

        // The discriminator picks the variant, whichever keyword lists them: a value of one variant
        // carrying another's tag — or a tag the mapping does not name — is refused. Under `oneOf` once
        // the union itself has matched; under `anyOf` on its own, since the branches of a property-level
        // one may live elsewhere (Symfony's `Assert\AtLeastOneOf`) and only the mapping stays here.
        $discriminatorCheck = <<<'PHP'
                $discriminatorProperty = is_string($schema['x-discriminator-property'] ?? null)
                    ? $schema['x-discriminator-property']
                    : null;
                $discriminatorPhpProperty = is_string($schema['x-discriminator-php-property'] ?? null)
                    ? $schema['x-discriminator-php-property']
                    : null;
                $discriminatorMap = is_array($schema['x-discriminator-map'] ?? null)
                    ? $schema['x-discriminator-map']
                    : null;

                if ($discriminatorProperty !== null && $discriminatorMap !== null && is_object($value)__DECODED_OBJECT_GUARD__) {
                    $phpProperty = $discriminatorPhpProperty ?? $discriminatorProperty;
                    // The DTO keeps its state private: read the discriminator from the payload it
                    // reports, keyed by the OpenAPI name, and fall back to a public property for a
                    // hand-written object. get_object_vars() lists only what this scope may read:
                    // property_exists() also answers for a private property of another DTO, and
                    // reading that one is an Error.
                    $discriminatorPayload = $this->normalizeOpenApiStructuralValue($value);
                    $discriminatorCarrier = is_array($discriminatorPayload) ? $discriminatorPayload : [];
                    $readableProperties = get_object_vars($value);
                    if (!array_key_exists($discriminatorProperty, $discriminatorCarrier) && !array_key_exists($phpProperty, $readableProperties)) {
                        $errors[] = sprintf('%s discriminator property %s is required', $path, $discriminatorProperty);
                    } else {
                        $discriminatorValue = $discriminatorCarrier[$discriminatorProperty]
                            ?? $readableProperties[$phpProperty] ?? null;
                        // A variant whose discriminator is a one-value `enum` holds it as its enum case.
                        if ($discriminatorValue instanceof \BackedEnum) {
                            $discriminatorValue = $discriminatorValue->value;
                        }
                        $mapKey = is_scalar($discriminatorValue) ? (string)$discriminatorValue : null;
                        if ($mapKey === null || !array_key_exists($mapKey, $discriminatorMap)) {
                            $errors[] = sprintf(
                                '%s discriminator %s must be one of: %s',
                                $path,
                                $discriminatorProperty,
                                implode(', ', array_keys($discriminatorMap)),
                            );
                        } elseif (is_string($expectedClass = $discriminatorMap[$mapKey]) && $expectedClass !== '') {
                            $expectedFqcn = str_contains($expectedClass, '\\') ? ltrim($expectedClass, '\\') : __NAMESPACE__ . '\\' . $expectedClass;
                            if (!$value instanceof $expectedFqcn) {
                                $errors[] = sprintf('%s discriminator %s must match concrete class', $path, $discriminatorProperty);
                            }
                        }
                    }
                }
PHP . $decodedDiscriminatorCheck;
        // A decoded object (`stdClass`) has no class either: it goes to the decoded check, not `instanceof`.
        $discriminatorCheck = str_replace(
            search: '__DECODED_OBJECT_GUARD__',
            replace: $decodedDiscriminatorCheck !== '' ? ' && !$value instanceof \stdClass' : '',
            subject: $discriminatorCheck,
        );

        if ($hasOneOf) {
            // Mirror the runtime validator: a branch whose declared type cannot match is skipped
            // instead of contributing a misleading "must be of type ..." reason.
            $oneOfTypeGate = $needsTypeMatcher
                ? <<<'PHP'
                // `nullable: true` says "or null": it admits null, and never makes null match twice.
                if ($normalizedValue === null && ($branch['nullable'] ?? false) === true) {
                    $nullableBranchAdmitsNull = true;
                    continue;
                }
                if (array_key_exists('type', $branch) && !$this->matchesOpenApiCallbackType($normalizedValue, $branch['type'])) {
                    continue;
                }

PHP
                : '';
            $oneOfTypeGate .= $needsListBranchGate
                ? <<<'PHP'
                if ($this->openApiListBelongsToArrayBranch($normalizedValue, $schema['oneOf'], $branch)) {
                    continue;
                }

PHP
                : '';
            $nullableInit = $needsTypeMatcher ? "\n            \$nullableBranchAdmitsNull = false;" : '';
            $nullableFold = $needsTypeMatcher
                ? "\n\n            if (\$matchingBranches === 0 && \$nullableBranchAdmitsNull) {\n                \$matchingBranches = 1;\n            }"
                : '';
            // A hydrated date has lost its wire shape, and each branch renders it in that branch's own
            // format — so `format: date` and `format: date-time` both matched it. On the wire the two
            // never overlap, so among the temporal branches one match is all a date can have.
            $temporalMatchCount = $canHoldTemporal
                ? <<<'PHP'
                    if ($value instanceof \DateTimeInterface && in_array($branch['format'] ?? null, ['date', 'date-time'], true)) {
                        $temporalBranchMatched = true;
                        continue;
                    }

PHP
                : '';
            $temporalMatchInit = $canHoldTemporal ? "\n            \$temporalBranchMatched = false;" : '';
            $temporalMatchFold = $canHoldTemporal
                ? "\n\n            if (\$temporalBranchMatched) {\n                \$matchingBranches++;\n            }"
                : '';
            // A branch a generated class checks, which the interpreter cannot judge: a value of its
            // type may be it. Counted apart, it neither fails the union nor makes a second match.
            $usesCheckedByClass = $this->schemaUsesKeyword($constraints, 'x-php-checked-by-class');
            $oneOfCheckedByClass = $usesCheckedByClass
                ? <<<'PHP'
                if (($branch['x-php-checked-by-class'] ?? false) === true) {
                    if ($this->openApiValueFitsCheckedByClassBranch($value, $branch, $path, $depth)) {
                        $undecidedBranches++;
                    }
                    continue;
                }


PHP
                : '';
            $undecidedInit = $usesCheckedByClass ? "\n            \$undecidedBranches = 0;" : '';
            // The decoded-value discriminator check asks WHICH branch matched, not only how many.
            $tracksMatchedBranch = $decodedDiscriminatorCheck !== '';
            $matchedBranchInit = $tracksMatchedBranch ? "\n            \$matchedBranchIndex = null;" : '';
            $branchLoopKey = $tracksMatchedBranch ? '$branchIndex => ' : '';
            $recordMatchedBranch = $tracksMatchedBranch ? "\n                        \$matchedBranchIndex = \$branchIndex;" : '';
            $recordMatchedBranchInNodePath = $tracksMatchedBranch ? "\n                    \$matchedBranchIndex = \$branchIndex;" : '';
            // A decoded object whose tag names a member branch is judged against THAT member only: members
            // that overlap apart from the tag both fit it, and counting both refused every valid payload
            // as matching more than one branch, where the discriminated union is one match.
            $decodedRouteInit = $tracksMatchedBranch
                ? <<<'PHP'

            $routedBranchIndex = null;
            if (
                is_array($schema['x-discriminator-branches'] ?? null)
                && is_string($schema['x-discriminator-property'] ?? null)
                && ((is_array($value) && !array_is_list($value)) || $value instanceof \stdClass)
            ) {
                $routedTag = ((array)$value)[$schema['x-discriminator-property']] ?? null;
                $routedBranchIndex = is_scalar($routedTag) ? ($schema['x-discriminator-branches'][(string)$routedTag] ?? null) : null;
            }
PHP
                : '';
            $decodedRouteSkip = $tracksMatchedBranch
                ? <<<'PHP'
                if (
                    is_int($routedBranchIndex)
                    && $branchIndex !== $routedBranchIndex
                    && in_array($branchIndex, $schema['x-discriminator-branches'], true)
                ) {
                    continue;
                }

PHP
                : '';
            // Symfony: a class branch carrying its schema written out (`x-php-raw-object`) judges the raw
            // object the serializer left it against that schema, as `anyOf` does — "is that class"
            // refused every decoded object, the valid ones included. A built object is still judged by
            // its class alone.
            $oneOfRawObject = $this->schemaUsesKeyword($constraints, 'x-php-raw-object')
                ? <<<'PHP'
 elseif (
                        is_array($branch['x-php-raw-object'] ?? null)
                        && ((is_array($value) && ($value === [] || !array_is_list($value))) || $value instanceof \stdClass)
                    ) {
                        $errorsForBranch = $this->validateOpenApiNode($value, $branch['x-php-raw-object'], $path, $depth + 1);
                        if ($errorsForBranch === []) {
                            $matchingBranches++;
PHP
                . $recordMatchedBranch
                . <<<'PHP'

                        } else {
                            $branchErrors = [...$branchErrors, ...$errorsForBranch];
                        }
                    }
PHP
                : '';
            $noMatchCondition = $usesCheckedByClass ? '$matchingBranches === 0 && $undecidedBranches === 0' : '$matchingBranches === 0';
            $sections[] = <<<PHP
        if (is_array(\$schema['oneOf'] ?? null)) {
            \$matchingBranches = 0;{$temporalMatchInit}{$nullableInit}{$undecidedInit}{$matchedBranchInit}{$decodedRouteInit}
            \$branchErrors = [];
            foreach (\$schema['oneOf'] as {$branchLoopKey}\$branch) {
                if (!is_array(\$branch)) {
                    continue;
                }

{$decodedRouteSkip}{$oneOfCheckedByClass}                if (is_string(\$branchClass = \$branch['x-php-instanceof'] ?? null) && \$branchClass !== '') {
                    \$branchFqcn = str_contains(\$branchClass, '\\\\') ? ltrim(\$branchClass, '\\\\') : __NAMESPACE__ . '\\\\' . \$branchClass;
                    // `{\$ref: X, nullable: true}`: X or null.
                    if ((is_object(\$value) && \$value instanceof \$branchFqcn) || (\$value === null && (\$branch['nullable'] ?? false) === true)) {
                        \$matchingBranches++;{$recordMatchedBranch}
                    }{$oneOfRawObject}
                    continue;
                }

{$oneOfTypeGate}                // Keep why each branch failed: with no match at all those reasons are far more
                // useful than "does not match any oneOf branch".
                \$errorsForBranch = \$this->validateOpenApiNode(\$value, \$branch, \$path, \$depth + 1);
                if (\$errorsForBranch === []) {
{$temporalMatchCount}                    \$matchingBranches++;{$recordMatchedBranchInNodePath}
                    continue;
                }

                \$branchErrors = [...\$branchErrors, ...\$errorsForBranch];
            }{$temporalMatchFold}{$nullableFold}

            if (\$matchingBranches > 1) {
                \$errors[] = sprintf('%s matches more than one allowed oneOf branch', \$path);
            } elseif ({$noMatchCondition}) {
                \$errors = \$branchErrors === []
                    ? [...\$errors, \$this->describeOpenApiUnionMismatch(\$path, 'oneOf', \$schema['oneOf'], \$value)]
                    : [...\$errors, ...array_values(array_unique(\$branchErrors))];
            }

            if (\$matchingBranches === 1) {
{$discriminatorCheck}
            }
        }
PHP;
        }

        if ($hasType) {
            $unionTypeBranch = match (true) {
                !$hasUnionType => '',
                $this->emitterProfile->syntax->uses(Syntax::ARRAY_PREDICATES) => <<<'PHP'
            } elseif (is_array($typeConstraint)) {
                if (!array_any($typeConstraint, fn(mixed $candidateType): bool => is_string($candidateType) && $this->matchesOpenApiCallbackType($normalizedValue, $candidateType))) {
                    $errors[] = sprintf('%s must be of type %s', $path, implode('|', array_filter($typeConstraint, 'is_string')));
                }

PHP,
                default => <<<'PHP'
            } elseif (is_array($typeConstraint)) {
                $typeMatched = false;
                foreach ($typeConstraint as $candidateType) {
                    if (is_string($candidateType) && $this->matchesOpenApiCallbackType($normalizedValue, $candidateType)) {
                        $typeMatched = true;
                        break;
                    }
                }
                if (!$typeMatched) {
                    $errors[] = sprintf('%s must be of type %s', $path, implode('|', array_filter($typeConstraint, 'is_string')));
                }

PHP,
            };
            $listTypeMessage = in_array('array', $usedTypes, true)
                ? <<<'PHP'
                    $errors[] = $typeConstraint === 'array' && is_array($normalizedValue)
                        ? sprintf('%s must be a JSON array (list with sequential keys), got an associative array', $path)
                        : sprintf('%s must be of type %s', $path, $typeConstraint);
PHP
                : <<<'PHP'
                    $errors[] = sprintf('%s must be of type %s', $path, $typeConstraint);
PHP;
            $nullableTypeGuard = $hasNullable
                ? " && !(\$value === null && (\$schema['nullable'] ?? false) === true)"
                : '';
            $sections[] = <<<PHP
        if (array_key_exists('type', \$schema){$nullableTypeGuard}) {
            \$typeConstraint = \$schema['type'];
            if (is_string(\$typeConstraint)) {
                if (!\$this->matchesOpenApiCallbackType(\$normalizedValue, \$typeConstraint)) {
{$listTypeMessage}
                }
{$unionTypeBranch}            }
        }
PHP;
        }

        if ($needsNumericValidation) {
            // Per keyword, like the string block below. One shared gate emitted all five checks for
            // a schema carrying one of them, so a `minimum: 10` property was also asked about
            // `exclusiveMinimum`, `exclusiveMaximum` and `multipleOf` — keywords the document never
            // wrote. The verdict was the same; the generated method was 40 lines longer than the spec.
            $numericKeywords = array_values(array_filter(
                array: ['minimum', 'maximum', 'exclusiveMinimum', 'exclusiveMaximum', 'multipleOf'],
                callback: fn(string $keyword): bool => $this->schemaUsesKeyword($constraints, $keyword),
            ));
            $numericKeywordList = "'" . implode("', '", $numericKeywords) . "'";

            // Three shapes per bound, because `exclusiveMinimum` has two spellings: a NUMBER
            // (JSON Schema 2020-12) and a boolean modifier on `minimum` (OpenAPI 3.0). Only the
            // spellings this document actually wrote are emitted — a schema saying `minimum: 10`
            // has no runtime way to grow an `exclusiveMinimum`, so those branches would be dead.
            $bound = static function (
                bool $hasInclusive,
                bool $hasExclusive,
                string $inclusiveKey,
                string $exclusiveKey,
                string $reader,
                string $comparison,
                string $exclusiveMessage,
                string $inclusiveMessage,
            ): string {
                if ($hasInclusive && $hasExclusive) {
                    return <<<PHP
            \${$exclusiveKey} = \$schema['{$exclusiveKey}'] ?? null;
            if (is_numeric(\${$exclusiveKey})) {
                \$bound = is_int(\${$exclusiveKey}) ? \${$exclusiveKey} : (float)\${$exclusiveKey};
                if (!(\$normalizedValue {$comparison} \$bound)) {
                    \$errors[] = sprintf('%s {$exclusiveMessage} %s', \$path, \$this->stringifyOpenApiNumber(\$bound));
                }
            }
            if (\${$reader} !== null) {
                if ((\$schema['{$exclusiveKey}'] ?? null) === true) {
                    if (!(\$normalizedValue {$comparison} \${$reader})) {
                        \$errors[] = sprintf('%s {$exclusiveMessage} %s', \$path, \$this->stringifyOpenApiNumber(\${$reader}));
                    }
                } elseif (!(\$normalizedValue {$comparison}= \${$reader})) {
                    \$errors[] = sprintf('%s {$inclusiveMessage} %s', \$path, \$this->stringifyOpenApiNumber(\${$reader}));
                }
            }

PHP;
                }

                if ($hasExclusive) {
                    return <<<PHP
            \${$exclusiveKey} = \$schema['{$exclusiveKey}'] ?? null;
            if (is_numeric(\${$exclusiveKey})) {
                \$bound = is_int(\${$exclusiveKey}) ? \${$exclusiveKey} : (float)\${$exclusiveKey};
                if (!(\$normalizedValue {$comparison} \$bound)) {
                    \$errors[] = sprintf('%s {$exclusiveMessage} %s', \$path, \$this->stringifyOpenApiNumber(\$bound));
                }
            }

PHP;
                }

                if ($hasInclusive) {
                    return <<<PHP
            \${$reader} = \$this->toNumericConstraint(\$schema['{$inclusiveKey}'] ?? null);
            if (\${$reader} !== null && !(\$normalizedValue {$comparison}= \${$reader})) {
                \$errors[] = sprintf('%s {$inclusiveMessage} %s', \$path, \$this->stringifyOpenApiNumber(\${$reader}));
            }

PHP;
                }

                return '';
            };

            // The bound reader is shared by both branches of the two-spelling shape, so it is hoisted
            // there and inlined in the single-spelling one.
            $numericChecks = '';
            if ($hasMinimum && $hasExclusiveMinimum) {
                $numericChecks .= "            \$minimum = \$this->toNumericConstraint(\$schema['minimum'] ?? null);\n\n";
            }
            $numericChecks .= $bound($hasMinimum, $hasExclusiveMinimum, 'minimum', 'exclusiveMinimum', 'minimum', '>', 'must be greater than', 'must be greater than or equal to');

            if ($hasMaximum && $hasExclusiveMaximum) {
                $numericChecks .= "            \$maximum = \$this->toNumericConstraint(\$schema['maximum'] ?? null);\n\n";
            }
            $numericChecks .= $bound($hasMaximum, $hasExclusiveMaximum, 'maximum', 'exclusiveMaximum', 'maximum', '<', 'must be less than', 'must be less than or equal to');

            if ($hasMultipleOf) {
                $numericChecks .= <<<'PHP'
            $multipleOf = $this->toNumericConstraint($schema['multipleOf'] ?? null);
            if (is_int($normalizedValue) && is_int($multipleOf) && $multipleOf > 0) {
                // Two integers: exact, never through a float ratio.
                if ($normalizedValue % $multipleOf !== 0) {
                    $errors[] = sprintf('%s must be a multiple of %s', $path, $multipleOf);
                }
            } elseif ($multipleOf !== null && $multipleOf > 0.0 && !$this->isDecimalOpenApiMultiple($normalizedValue, $multipleOf)) {
                // A float computed in PHP is off by an ulp: a whole, NON-ZERO ratio within 1e-9 counts.
                // Only for a value that looks computed (16+ significant digits): a JSON number is
                // spelled as sent, and `1.0000000001` is no multiple of 1.
                $ratio = $normalizedValue / $multipleOf;
                $mantissa = (string)preg_replace('/[eE].*$/', '', ltrim(var_export((float)$normalizedValue, true), '-'));
                if (
                    round($ratio) === 0.0
                    || abs($ratio - round($ratio)) > 1e-9
                    || abs($ratio) >= 2 ** 53
                    || strlen(rtrim(ltrim(str_replace('.', '', $mantissa), '0'), '0')) < 16
                ) {
                    $errors[] = sprintf('%s must be a multiple of %s', $path, $this->stringifyOpenApiNumber($multipleOf));
                }
            }

PHP;
            }

            $sections[] = sprintf(
                "        if ((is_int(\$normalizedValue) || is_float(\$normalizedValue)) && \$this->schemaHasAnyOpenApiKey(\$schema, [%s])) {\n%s        }",
                $numericKeywordList,
                rtrim($numericChecks, "\n") . "\n",
            );
        }

        if ($needsNumericFormatValidation) {
            $sections[] = <<<'PHP'
        if ((is_int($normalizedValue) || is_float($normalizedValue)) && is_string($format = $schema['format'] ?? null)) {
            $errors = [...$errors, ...$this->validateOpenApiNumericFormat($path, $normalizedValue, $format)];
        }
PHP;
        }

        if ($needsStringValidation) {
            // Only the string keywords this schema actually uses get a check (and only then does
            // the block need the length reader at all).
            $stringKeywords = array_values(array_filter(
                array: ['minLength', 'maxLength', 'pattern', 'format'],
                callback: fn(string $keyword): bool => $this->schemaUsesKeyword($constraints, $keyword),
            ));
            $stringKeywordList = "'" . implode("', '", $stringKeywords) . "'";

            $lengthChecks = '';
            if ($hasMinLength || $hasMaxLength) {
                $lengthChecks .= "            \$length = mb_strlen(\$normalizedValue);\n";
            }
            if ($hasMinLength) {
                $lengthChecks .= <<<'PHP'
            $minLength = $this->toIntConstraint($schema['minLength'] ?? null);
            if ($minLength !== null && $length < $minLength) {
                $errors[] = sprintf('%s length must be at least %d characters', $path, $minLength);
            }

PHP;
            }
            if ($hasMaxLength) {
                $lengthChecks .= <<<'PHP'
            $maxLength = $this->toIntConstraint($schema['maxLength'] ?? null);
            if ($maxLength !== null && $length > $maxLength) {
                $errors[] = sprintf('%s length must be at most %d characters', $path, $maxLength);
            }

PHP;
            }

            // A value already too long is refused, and the length was the cheap question: running the
            // pattern over it as well let a long value buy a full backtrack-limit burn.
            $withinMaxLength = $hasMaxLength ? '($maxLength === null || $length <= $maxLength) && ' : '';
            // A pattern `preg_match()` could not RUN has no verdict, so it is thrown like the depth
            // limit: `not`, `if` and `contains` read errors as "did not match" and passed a value the
            // engine gave up on, and the throw also ends the walk — the next item of a long list would
            // burn the whole backtrack limit again. Invalid UTF-8 in the value is thrown with it.
            // A pattern PCRE cannot COMPILE (`PREG_INTERNAL_ERROR`: valid ECMA-262 such as an
            // unbounded lookbehind) is a fact about the document, not an unfinished check: it stays
            // an ordinary error, so a branch carrying it fails and a sibling still decides, as it did
            // before run-time failures refused — the runtime validator draws the same line.
            $patternCheck = $hasPattern ? <<<PHP
            if ({$withinMaxLength}is_string(\$pattern = \$schema['pattern'] ?? null) && \$pattern !== '') {
                \$regex = \$this->delimitOpenApiPattern(\$pattern);
                set_error_handler(static fn(): bool => true);
                try {
                    \$match = preg_match(\$regex, \$normalizedValue);
                } finally {
                    restore_error_handler();
                }

                if (\$match === false && preg_last_error() === PREG_INTERNAL_ERROR) {
                    \$errors[] = sprintf('%s has invalid regex pattern in schema: %s', \$path, \$pattern);
                } elseif (\$match === false) {
                    throw new \\OverflowException(preg_last_error() === PREG_BAD_UTF8_ERROR
                        ? sprintf('%s contains invalid UTF-8 characters', \$path)
                        : sprintf('%s could not be checked: the regex engine gave up on pattern %s', \$path, \$pattern));
                } elseif (\$match !== 1) {
                    \$errors[] = sprintf('%s must match pattern %s', \$path, \$pattern);
                }
            }

PHP : '';

            // Only a STRING format has an arm, and only then is `isValidOpenApiStringFormat()` emitted
            // (below). `format: int64` alone wrote the call without the method, so a wrong-typed value
            // ended in "Call to undefined method" instead of a violation.
            $hasStringFormatArm = array_intersect($usedFormats, array_keys(self::OPENAPI_FORMAT_ARMS)) !== [];
            $formatCheck = $hasFormat && $hasStringFormatArm ? <<<'PHP'
            if (is_string($format = $schema['format'] ?? null) && !$this->isValidOpenApiStringFormat($normalizedValue, $format)) {
                $errors[] = sprintf('%s must match format %s', $path, $format);
            }

PHP : '';

            $stringBody = rtrim($lengthChecks . $patternCheck . $formatCheck, "\n");
            $sections[] = <<<PHP
        if (is_string(\$normalizedValue) && \$this->schemaHasAnyOpenApiKey(\$schema, [{$stringKeywordList}])) {
{$stringBody}
        }
PHP;
        }

        if ($hasContentEncoding || $hasContentMediaType || $hasContentSchema) {
            $sections[] = <<<'PHP'
        if (is_string($value) && $this->schemaHasAnyOpenApiKey($schema, ['contentEncoding', 'contentMediaType', 'contentSchema'])) {
            $decoded = $value;
            if (is_string($encoding = $schema['contentEncoding'] ?? null)) {
                $decodedValue = $this->decodeOpenApiContent($value, $encoding);
                if ($decodedValue === null) {
                    $errors[] = sprintf('%s is not valid %s-encoded content', $path, $encoding);
                    return $errors;
                }
                $decoded = $decodedValue;
            }

            $mediaType = $schema['contentMediaType'] ?? null;
            if (is_string($mediaType) && $this->isOpenApiJsonMediaType($mediaType)) {
                // Objects stay stdClass: decoded to arrays, `[]` passed `type: object`.
                $parsed = json_decode($decoded);
                if (json_last_error() !== JSON_ERROR_NONE) {
                    $errors[] = sprintf('%s is not valid %s content', $path, $mediaType);
                } elseif (is_array($schema['contentSchema'] ?? null)) {
                    $errors = [
                        ...$errors,
                        ...$this->openApiContentShapeErrors($parsed, $schema['contentSchema'], $path, $depth + 1),
                        ...$this->validateOpenApiNode($parsed, $schema['contentSchema'], $path, $depth + 1),
                    ];
                }
            }
        }
PHP;
        }

        if ($needsCollectionCountValidation) {
            $sections[] = <<<'PHP'
        if (is_array($value) || is_object($value)) {
            $structural = is_array($value) ? $value : $this->normalizeOpenApiStructuralValue($value);
            // Presence belongs to the payload view. Null remains a real list item/object value.
            $valueArray = is_array($structural) ? $structural : [];
            $count = count($valueArray);
            // The item keywords speak about a LIST. A JSON object reaches this point as an array with
            // its member names for keys, and `minItems` beside no `type` counted those members as
            // items — refusing an object the keyword says nothing about.
            $isList = is_array($value) && array_is_list($value);
            $minItems = $this->toIntConstraint($schema['minItems'] ?? null);
            if ($minItems !== null && $isList && $count < $minItems) {
                $errors[] = sprintf('%s must contain at least %d items', $path, $minItems);
            }

            $maxItems = $this->toIntConstraint($schema['maxItems'] ?? null);
            if ($maxItems !== null && $isList && $count > $maxItems) {
                $errors[] = sprintf('%s must contain at most %d items', $path, $maxItems);
            }

            // A non-empty list has no properties to count, unless `type` pins `object` — see
            // `$structuredValue`.
            $countsProperties = !$isList
                || $valueArray === []
                || (in_array('object', (array)($schema['type'] ?? []), true) && !in_array('array', (array)($schema['type'] ?? []), true));
            $minProperties = $this->toIntConstraint($schema['minProperties'] ?? null);
            if ($minProperties !== null && $countsProperties && $count < $minProperties) {
                $errors[] = sprintf('%s must have at least %d %s', $path, $minProperties, $minProperties === 1 ? 'property' : 'properties');
            }

            $maxProperties = $this->toIntConstraint($schema['maxProperties'] ?? null);
            if ($maxProperties !== null && $countsProperties && $count > $maxProperties) {
                $errors[] = sprintf('%s must have at most %d %s', $path, $maxProperties, $maxProperties === 1 ? 'property' : 'properties');
            }

            if ($isList && ($schema['uniqueItems'] ?? false) === true) {
                $seen = [];
                foreach ($valueArray as $item) {
                    $fingerprint = $this->jsonValueFingerprint($item);
                    if ($fingerprint === null) {
                        $errors[] = sprintf('%s: JSON equality traversal exceeds its limits', $path);
                        break;
                    }
                    if (array_key_exists($fingerprint, $seen)) {
                        $errors[] = sprintf('%s must contain unique items', $path);
                        break;
                    }
                    $seen[$fingerprint] = true;
                }
            }
        }
PHP;
        }

        if ($hasRequired) {
            $sections[] = <<<'PHP'
        if (is_array($structuredValue) && is_array($schema['required'] ?? null)) {
            foreach ($schema['required'] as $requiredProp) {
                if (is_string($requiredProp) && !array_key_exists($requiredProp, $structuredValue)) {
                    $errors[] = sprintf('%s is required', $this->openApiChildPath($path, $requiredProp));
                }
            }
        }
PHP;
        }

        if ($needsObjectTracking) {
            $sections[] = <<<'PHP'
        $definedProperties = [];
        $patternMatchedProperties = [];
PHP;
        }

        if ($hasProperties) {
            $trackDefined = $needsObjectTracking
                ? "                \$definedProperties[\$propertyName] = true;\n"
                : '';
            $skipNestedDtoProperty = $skipNestedDto(
                accessor: '$structuredValue[$propertyName]',
                schemaAccessor: '$propertySchema',
                pathExpression: '$this->openApiChildPath($path, $propertyName)',
            );
            $sections[] = <<<PHP
        if (is_array(\$schema['properties'] ?? null) && is_array(\$structuredValue)) {
            foreach (\$schema['properties'] as \$propertyName => \$propertySchema) {
                // A property named by digits arrives as an int key; it is still a name.
                \$propertyName = (string)\$propertyName;
                if (!is_array(\$propertySchema)) {
                    continue;
                }
{$trackDefined}                if (!array_key_exists(\$propertyName, \$structuredValue)) {
                    continue;
                }
{$skipNestedDtoProperty}                \$errors = [
                    ...\$errors,
                    ...\$this->validateOpenApiNode(\$structuredValue[\$propertyName], \$propertySchema, \$this->openApiChildPath(\$path, \$propertyName), \$depth + 1),
                ];
            }
        }
PHP;
        }

        if ($hasPatternProperties) {
            $trackPatternMatched = $needsObjectTracking
                ? "                    \$patternMatchedProperties[\$propertyName] = true;\n"
                : '';
            $sections[] = <<<PHP
        if (is_array(\$schema['patternProperties'] ?? null) && is_array(\$structuredValue)) {
            foreach (\$schema['patternProperties'] as \$pattern => \$propertySchema) {
                if (!is_string(\$pattern) || !is_array(\$propertySchema)) {
                    continue;
                }
                \$regex = \$this->delimitOpenApiPattern(\$pattern);
                // A pattern PCRE cannot compile matches no key. Asked once, under a handler that takes
                // the warning: `@` on every match did not stop an application handler that raises each
                // warning regardless, and every request carrying such an object was a 500.
                set_error_handler(static fn(): bool => true);
                try {
                    \$compiles = preg_match(\$regex, '') !== false;
                } finally {
                    restore_error_handler();
                }
                if (!\$compiles) {
                    continue;
                }
                foreach (\$structuredValue as \$propertyName => \$propertyValue) {
                    \$propertyName = (string)\$propertyName;
                    \$matched = preg_match(\$regex, \$propertyName);
                    // A key the engine ran out of resources on is undecided, not unmatched: its value
                    // skipped the very schema the pattern guards. Thrown, so no further key burns too.
                    if (\$matched === false && preg_last_error() !== PREG_INTERNAL_ERROR && preg_last_error() !== PREG_BAD_UTF8_ERROR) {
                        throw new \\OverflowException(sprintf('%s key "%s" could not be checked: the regex engine gave up on pattern %s', \$path, \$propertyName, \$pattern));
                    }
                    if (\$matched !== 1) {
                        continue;
                    }
{$trackPatternMatched}                    \$errors = [
                        ...\$errors,
                        ...\$this->validateOpenApiNode(\$propertyValue, \$propertySchema, \$this->openApiChildPath(\$path, \$propertyName), \$depth + 1),
                    ];
                }
            }
        }
PHP;
        }

        if ($hasPropertyNames) {
            $sections[] = <<<'PHP'
        if (is_array($schema['propertyNames'] ?? null) && is_array($structuredValue)) {
            foreach (array_keys($structuredValue) as $propertyName) {
                $propertyName = (string)$propertyName;
                $errors = [
                    ...$errors,
                    ...$this->validateOpenApiNode($propertyName, $schema['propertyNames'], sprintf('%s key "%s"', $path, $propertyName), $depth + 1),
                ];
            }
        }
PHP;
        }

        if ($hasDependentRequired) {
            $sections[] = <<<'PHP'
        if (is_array($schema['dependentRequired'] ?? null) && is_array($structuredValue)) {
            foreach ($schema['dependentRequired'] as $propertyName => $deps) {
                $propertyName = (string)$propertyName;
                if (!is_array($deps) || !array_key_exists($propertyName, $structuredValue)) {
                    continue;
                }
                foreach ($deps as $depProperty) {
                    if (is_string($depProperty) && !array_key_exists($depProperty, $structuredValue)) {
                        $errors[] = sprintf('%s is required when %s is present', $this->openApiChildPath($path, $depProperty), $propertyName);
                    }
                }
            }
        }
PHP;
        }

        if ($hasDependentSchemas) {
            $sections[] = <<<'PHP'
        if (is_array($schema['dependentSchemas'] ?? null) && is_array($structuredValue)) {
            foreach ($schema['dependentSchemas'] as $propertyName => $depSchema) {
                $propertyName = (string)$propertyName;
                if (!is_array($depSchema) || !array_key_exists($propertyName, $structuredValue)) {
                    continue;
                }
                $errors = [...$errors, ...$this->validateOpenApiNode($structuredValue, $depSchema, $path, $depth + 1)];
            }
        }
PHP;
        }

        if ($hasNot) {
            $sections[] = <<<'PHP'
        if (is_array($schema['not'] ?? null) && $this->matchesOpenApiNode($value, $schema['not'], $path, $depth + 1)) {
            // `not: {}` is how the generator spells the schema `false`, and a document that wrote `false`
            // never mentioned `not` — the same sentence the runtime validator writes for it.
            $errors[] = $schema['not'] === []
                ? sprintf('%s is not allowed by the schema', $path)
                : sprintf('%s must not match the \'not\' schema', $path);
        }
PHP;
        }

        if ($hasIf) {
            $sections[] = <<<'PHP'
        if (is_array($schema['if'] ?? null)) {
            if ($this->matchesOpenApiNode($value, $schema['if'], $path, $depth + 1)) {
                if (is_array($schema['then'] ?? null)) {
                    $errors = [...$errors, ...$this->validateOpenApiNode($value, $schema['then'], $path, $depth + 1)];
                }
            } elseif (is_array($schema['else'] ?? null)) {
                $errors = [...$errors, ...$this->validateOpenApiNode($value, $schema['else'], $path, $depth + 1)];
            }
        }
PHP;
        }

        if ($needsListLogic) {
            $listDeclarations = ['        $listValue = is_array($value) && array_is_list($value);'];
            if ($needsItemIndexTracking) {
                $listDeclarations[] = '        $evaluatedItemIndices = [];';
            }
            if ($needsPrefixOffset) {
                $listDeclarations[] = '        $prefixCount = 0;';
            }
            $sections[] = implode("\n", $listDeclarations);
        }

        if ($hasPrefixItems) {
            $prefixOffsetAssignment = $needsPrefixOffset
                ? "            \$prefixCount = count(\$schema['prefixItems']);\n"
                : '';
            $trackPrefixIndex = $needsItemIndexTracking
                ? "                \$evaluatedItemIndices[\$index] = true;\n"
                : '';
            $skipNestedDtoPrefixItem = $skipNestedDto(
                accessor: '$value[$index]',
                schemaAccessor: '$itemSchema',
                pathExpression: "\$path . '[' . \$index . ']'",
            );
            $sections[] = <<<PHP
        if (\$listValue && is_array(\$schema['prefixItems'] ?? null)) {
{$prefixOffsetAssignment}            foreach (\$schema['prefixItems'] as \$index => \$itemSchema) {
                if (!is_array(\$itemSchema) || !array_key_exists(\$index, \$value)) {
                    continue;
                }
{$trackPrefixIndex}{$skipNestedDtoPrefixItem}                \$errors = [
                    ...\$errors,
                    ...\$this->validateOpenApiNode(\$value[\$index], \$itemSchema, \$path . '[' . \$index . ']', \$depth + 1),
                ];
            }
        }
PHP;
        }

        if ($hasItems) {
            $skipPrefixItems = $needsPrefixOffset
                ? "                if (\$index < \$prefixCount) {\n                    continue;\n                }\n"
                : '';
            $trackItemIndex = $needsItemIndexTracking
                ? "                \$evaluatedItemIndices[\$index] = true;\n"
                : '';
            $skipNestedDtoItem = $skipNestedDto(
                accessor: '$itemValue',
                schemaAccessor: "\$schema['items']",
                pathExpression: "\$path . '[' . \$index . ']'",
            );
            // `items: false` is the BOOLEAN spelling, and it is what closes a tuple: `prefixItems`
            // names the members, `items: false` says there are no others. Only the schema spelling was
            // read here, so a closed tuple accepted any tail — and the constants did not even carry the
            // keyword until the filter learned to keep a boolean. Two modes went with it: yii3 emits
            // this same interpreter. Measured against runtime, which refused the identical payload.
            $sections[] = <<<PHP
        if (\$listValue && (\$schema['items'] ?? null) === false) {
            foreach (array_keys(\$value) as \$index) {
{$skipPrefixItems}                \$errors[] = sprintf('%s[%s] is not allowed by the schema', \$path, \$index);
            }
        }
PHP;
            $sections[] = <<<PHP
        if (\$listValue && is_array(\$schema['items'] ?? null)) {
            foreach (\$value as \$index => \$itemValue) {
{$skipPrefixItems}{$trackItemIndex}{$skipNestedDtoItem}                \$errors = [
                    ...\$errors,
                    ...\$this->validateOpenApiNode(\$itemValue, \$schema['items'], \$path . '[' . \$index . ']', \$depth + 1),
                ];
            }
        }
PHP;
        }

        if ($hasContains) {
            $trackContainsIndex = $needsItemIndexTracking
                ? "                    \$evaluatedItemIndices[\$index] = true;\n"
                : '';
            // `contains` defaults to "at least one match"; the bounds only need reading when the
            // schema actually carries them. An integral float is the integer it spells — `2.0` read as
            // "not an int" fell back to the default and the bound was gone.
            $minContainsExpression = $hasMinContains
                ? "is_int(\$schema['minContains'] ?? null) || (is_float(\$schema['minContains'] ?? null) && floor(\$schema['minContains']) === \$schema['minContains']) ? (int)\$schema['minContains'] : 1"
                : '1';
            $maxContainsCheck = $hasMaxContains
                ? <<<'PHP'
            $maxContains = is_int($schema['maxContains'] ?? null) || (is_float($schema['maxContains'] ?? null) && floor($schema['maxContains']) === $schema['maxContains'])
                ? (int)$schema['maxContains']
                : null;
            if ($maxContains !== null && $matchCount > $maxContains) {
                $errors[] = sprintf('%s must contain at most %d item(s) matching the \'contains\' schema', $path, $maxContains);
            }

PHP
                : '';
            $sections[] = <<<PHP
        if (\$listValue && is_array(\$schema['contains'] ?? null)) {
            \$matchCount = 0;
            foreach (\$value as \$index => \$itemValue) {
                if (\$this->matchesOpenApiNode(\$itemValue, \$schema['contains'], \$path . '[' . \$index . ']', \$depth + 1)) {
                    \$matchCount++;
{$trackContainsIndex}                }
            }

            \$minContains = {$minContainsExpression};
{$maxContainsCheck}            if (\$matchCount < \$minContains) {
                \$errors[] = sprintf('%s must contain at least %d item(s) matching the \\'contains\\' schema', \$path, \$minContains);
            }
        }
PHP;
        }

        if ($hasAllOf) {
            // Every branch must pass, so there is no matching to do and no branch to skip on type:
            // each one is validated and its errors are all kept, exactly as the runtime validator
            // does it. Only a NESTED allOf gets here — see the filter — because a property-level one
            // is already covered by attributes or by the class it became.
            $sections[] = <<<'PHP'
        if (is_array($schema['allOf'] ?? null)) {
            foreach ($schema['allOf'] as $branch) {
                if (!is_array($branch)) {
                    continue;
                }

                $errors = [...$errors, ...$this->validateOpenApiNode($value, $branch, $path, $depth + 1)];
            }
        }
PHP;
        }

        if ($hasAnyOf) {
            // Property-level anyOf becomes #[Assert\AtLeastOneOf]; only a nested one reaches the
            // constant, and then it is on the callback to check it — same shape as oneOf, except
            // one matching branch is enough.
            $anyOfTypeGate = $needsTypeMatcher
                ? <<<'PHP'
                if (
                    array_key_exists('type', $branch)
                    && !($normalizedValue === null && ($branch['nullable'] ?? false) === true)
                    && !$this->matchesOpenApiCallbackType($normalizedValue, $branch['type'])
                ) {
                    continue;
                }

PHP
                : '';
            $anyOfTypeGate .= $needsListBranchGate
                ? <<<'PHP'
                if ($this->openApiListBelongsToArrayBranch($normalizedValue, $schema['anyOf'], $branch)) {
                    continue;
                }

PHP
                : '';
            // A branch naming a generated class (Symfony mode only) is "is that class": the class checked
            // itself. Without this arm the branch had no keyword to fail and matched every value, so it
            // took the scalar branches beside it along. A raw object nothing turned into an object
            // class cannot be told from it and is not judged — the runtime validator's rule. No array
            // is an enum case, and a non-empty list is no object: `[""]` matched `anyOf: [$ref
            // EnumClass, {type: array, items: {minLength: 1}}]` through the class branch.
            // Symfony: a class held beside `array` (`array|Pet`) carries its schema written out
            // (`x-php-raw-object`): the serializer falls back to the array when it cannot build the class,
            // and such a raw object is judged against that schema instead of passed.
            $anyOfClassBranch = $this->schemaUsesKeyword($constraints, 'x-php-raw-object')
                ? <<<'PHP'
                if (is_string($branchClass = $branch['x-php-instanceof'] ?? null) && $branchClass !== '') {
                    $branchFqcn = str_contains($branchClass, '\\') ? ltrim($branchClass, '\\') : __NAMESPACE__ . '\\' . $branchClass;
                    $rawObject = (is_array($value) && ($value === [] || !array_is_list($value))) || $value instanceof \stdClass;
                    $nullBranch = $value === null && ($branch['nullable'] ?? false) === true;
                    if ((is_object($value) && $value instanceof $branchFqcn) || $nullBranch) {
                        $anyOfMatched = true;
                        break;
                    }
                    if ($rawObject && !enum_exists($branchFqcn)) {
                        if (!is_array($branch['x-php-raw-object'] ?? null)) {
                            $anyOfMatched = true;
                            break;
                        }
                        $errorsForBranch = $this->validateOpenApiNode($value, $branch['x-php-raw-object'], $path, $depth + 1);
                        if ($errorsForBranch === []) {
                            $anyOfMatched = true;
                            break;
                        }
                        $anyOfErrors = [...$anyOfErrors, ...$errorsForBranch];
                    }
                    continue;
                }

PHP
                : '';
            $anyOfClassBranch = $anyOfClassBranch !== '' || !$this->schemaUsesKeyword($constraints, 'x-php-instanceof')
                ? $anyOfClassBranch
                : <<<'PHP'
                if (is_string($branchClass = $branch['x-php-instanceof'] ?? null) && $branchClass !== '') {
                    $branchFqcn = str_contains($branchClass, '\\') ? ltrim($branchClass, '\\') : __NAMESPACE__ . '\\' . $branchClass;
                    $rawObject = (is_array($value) && ($value === [] || !array_is_list($value))) || $value instanceof \stdClass;
                    $nullBranch = $value === null && ($branch['nullable'] ?? false) === true;
                    if ((is_object($value) && $value instanceof $branchFqcn) || ($rawObject && !enum_exists($branchFqcn)) || $nullBranch) {
                        $anyOfMatched = true;
                        break;
                    }
                    continue;
                }

PHP;
            $anyOfCheckedByClass = $this->schemaUsesKeyword($constraints, 'x-php-checked-by-class')
                ? <<<'PHP'
                if (($branch['x-php-checked-by-class'] ?? false) === true) {
                    if ($this->openApiValueFitsCheckedByClassBranch($value, $branch, $path, $depth)) {
                        $anyOfMatched = true;
                        break;
                    }
                    continue;
                }


PHP
                : '';
            $sections[] = <<<PHP
        if (is_array(\$schema['anyOf'] ?? null)) {
            \$anyOfMatched = false;
            \$anyOfErrors = [];
            foreach (\$schema['anyOf'] as \$branch) {
                if (!is_array(\$branch)) {
                    continue;
                }

{$anyOfCheckedByClass}{$anyOfClassBranch}{$anyOfTypeGate}                \$errorsForBranch = \$this->validateOpenApiNode(\$value, \$branch, \$path, \$depth + 1);
                if (\$errorsForBranch === []) {
                    \$anyOfMatched = true;
                    break;
                }

                \$anyOfErrors = [...\$anyOfErrors, ...\$errorsForBranch];
            }

            if (!\$anyOfMatched) {
                \$errors = \$anyOfErrors === []
                    ? [...\$errors, \$this->describeOpenApiUnionMismatch(\$path, 'anyOf', \$schema['anyOf'], \$value)]
                    : [...\$errors, ...array_values(array_unique(\$anyOfErrors))];
            }
        }
PHP;
        }

        if ($this->discriminatorStandsWithoutOneOf($constraints)) {
            $standaloneDiscriminatorCheck = (string)preg_replace('/^    /m', '', $discriminatorCheck);
            // No `oneOf` here, so no branch is known to have matched: the decoded check judges the member itself.
            $standaloneMatchedBranchInit = $decodedDiscriminatorCheck !== '' ? "\n            \$matchedBranchIndex = null;" : '';
            $sections[] = <<<PHP
        if (!is_array(\$schema['oneOf'] ?? null)) {{$standaloneMatchedBranchInit}
{$standaloneDiscriminatorCheck}
        }
PHP;
        }

        if ($hasUnevaluatedItems) {
            // TWO spellings, and only the first was emitted until 2.15.14. `unevaluatedItems: false`
            // forbids an item the other keywords did not reach; `unevaluatedItems: {schema}` requires
            // such an item to MATCH that schema, which is the form a document uses to type the tail
            // after `prefixItems`. The runtime validator has always read both; here the schema form was
            // carried in the constants and read by nothing, so every item past the prefix was accepted
            // whatever it held — measured against runtime, which refused the same payload.
            $sections[] = sprintf(
                <<<'PHP'
        if ($listValue && array_key_exists('unevaluatedItems', $schema)) {
            $unevaluatedItemsSchema = $schema['unevaluatedItems'];
%s            foreach ($value as $index => $itemValue) {
                if (array_key_exists($index, $evaluatedItemIndices)) {
                    continue;
                }

                if ($unevaluatedItemsSchema === false) {
                    $errors[] = sprintf('%%s has an unevaluated item at index %%s which is not allowed', $path, $index);

                    continue;
                }

                if (!is_array($unevaluatedItemsSchema)) {
                    continue;
                }

%s                $errors = [
                    ...$errors,
                    ...$this->validateOpenApiNode($itemValue, $unevaluatedItemsSchema, $path . '[' . $index . ']', $depth + 1),
                ];
            }
        }
PHP,
                $needsApplicatorItems ? "            \$evaluatedItemIndices += \$this->collectOpenApiApplicatorItems(\$value, \$schema, \$depth);\n" : '',
                $skipNestedDto(
                    accessor: '$itemValue',
                    schemaAccessor: '$unevaluatedItemsSchema',
                    pathExpression: "\$path . '[' . \$index . ']'",
                ),
            );
        }

        if ($hasAdditionalProperties || $hasUnevaluatedProperties) {
            $sections[] = <<<'PHP'
        if (is_array($structuredValue)) {
            $extraPropertySchema = $schema['additionalProperties'] ?? null;
            $unevaluatedProperties = $schema['unevaluatedProperties'] ?? null;
            $evaluatedProperties = [...$definedProperties, ...$patternMatchedProperties];
PHP;
            if ($needsApplicatorProperties) {
                $sections[] = '            $evaluatedProperties += $this->collectOpenApiApplicatorProperties($value, $structuredValue, $schema, $depth);';
            }

            if ($hasAdditionalProperties) {
                $skipNestedDtoExtra = $skipNestedDto(
                    accessor: '$propertyValue',
                    schemaAccessor: '$extraPropertySchema',
                    pathExpression: '$this->openApiChildPath($path, $propertyName)',
                    indent: '                    ',
                    extraBeforeContinue: "                        \$evaluatedProperties[\$propertyName] = true;\n",
                );
                $sections[] = <<<PHP
            if (\$extraPropertySchema === false || is_array(\$extraPropertySchema)) {
                foreach (\$structuredValue as \$propertyName => \$propertyValue) {
                    if (array_key_exists(\$propertyName, \$evaluatedProperties)) {
                        continue;
                    }
                    \$propertyName = (string)\$propertyName;
                    if (\$extraPropertySchema === false) {
                        \$errors[] = sprintf('%s has additional property "%s" which is not allowed', \$path, \$propertyName);
                        continue;
                    }
{$skipNestedDtoExtra}                    \$errors = [
                        ...\$errors,
                        ...\$this->validateOpenApiNode(\$propertyValue, \$extraPropertySchema, \$this->openApiChildPath(\$path, \$propertyName), \$depth + 1),
                    ];
                    \$evaluatedProperties[\$propertyName] = true;
                }
            }
PHP;
            }

            if ($hasUnevaluatedProperties) {
                // The SCHEMA form as well: `unevaluatedProperties: {…}` requires each leftover value to
                // match. Only `false` was read, so the schema form accepted anything.
                $sections[] = sprintf(
                    <<<'PHP'
            if ($unevaluatedProperties === false) {
                foreach ($structuredValue as $propertyName => $_propertyValue) {
                    if (array_key_exists($propertyName, $evaluatedProperties)) {
                        continue;
                    }
                    $propertyName = (string)$propertyName;
                    if ($extraPropertySchema !== false) {
                        $errors[] = sprintf('%%s has unevaluated property "%%s" which is not allowed', $path, $propertyName);
                    }
                }
            } elseif (is_array($unevaluatedProperties)) {
                foreach ($structuredValue as $propertyName => $propertyValue) {
                    if (array_key_exists($propertyName, $evaluatedProperties)) {
                        continue;
                    }
                    $propertyName = (string)$propertyName;
%s                    $errors = [
                        ...$errors,
                        ...$this->validateOpenApiNode($propertyValue, $unevaluatedProperties, $path . '.' . $propertyName, $depth + 1),
                    ];
                }
            }
PHP,
                    $skipNestedDto(
                        accessor: '$propertyValue',
                        schemaAccessor: '$unevaluatedProperties',
                        pathExpression: "\$path . '.' . \$propertyName",
                        indent: '                    ',
                    ),
                );
            }

            // Appended to the PREVIOUS section rather than pushed as its own: the sections are joined
            // with a blank line between them, and a section that is nothing but a closing brace put
            // that blank line INSIDE the block it closes — `Blank line found at end of control
            // structure`, in every mode that carries this interpreter. Measured with PSR-12 over the
            // emitted corpus, which is the only thing that reads this code's style.
            $sections[array_key_last($sections)] .= "\n        }";
        }

        $sections[] = <<<'PHP'
        return $errors;
    }
PHP;

        if ($needsMatcher) {
            $sections[] = <<<'PHP'

    /**
     * Whether a subschema matches; its errors are thrown away. The path is not: an unfinished check —
     * the depth limit, a pattern the engine gave up on — is thrown out of here with it, and is the
     * refusal the caller ends up reporting, so it has to name the value it could not finish.
     *
     * @param array<string, mixed> $schema
     */
    private function matchesOpenApiNode(mixed $value, array $schema, string $path, int $depth): bool
    {
        return $this->validateOpenApiNode($value, $schema, $path, $depth) === [];
    }
PHP;
        }

        if ($hasOneOf || $hasAnyOf) {
            $enumUnwrapInDescription = $canHoldEnum
                ? <<<'PHP'
        if ($value instanceof \BackedEnum) {
            $value = $value->value;
        }

PHP
                : '';
            $sections[] = <<<PHP

    /**
     * Every branch was gated out by its declared type, so no branch has a reason to report. Naming the
     * types the union does accept turns an unactionable sentence into one the caller can act on. Same
     * wording as the runtime validator, so a payload reads the same whichever mode answered it.
     *
     * @param array<int, mixed> \$branches
     */
    private function describeOpenApiUnionMismatch(string \$path, string \$kind, array \$branches, mixed \$value): string
    {
        \$types = [];
        foreach (\$branches as \$branch) {
            if (!is_array(\$branch)) {
                continue;
            }

            \$declared = is_array(\$branch['type'] ?? null) ? \$branch['type'] : [\$branch['type'] ?? null];
            foreach (\$declared as \$type) {
                if (is_string(\$type) && \$type !== '' && !in_array(\$type, \$types, true)) {
                    \$types[] = \$type;
                }
            }
        }

        if (\$types === []) {
            return sprintf('%s does not match any %s branch', \$path, \$kind);
        }

        \$last = array_pop(\$types);
        \$expected = \$types === [] ? \$last : implode(', ', \$types) . ' or ' . \$last;
{$enumUnwrapInDescription}
        return sprintf(
            '%s does not match any %s branch (expected %s, got %s)',
            \$path,
            \$kind,
            \$expected,
            match (true) {
                \$value === null => 'null',
                is_bool(\$value) => 'boolean',
                is_int(\$value) => 'integer',
                is_float(\$value) => 'number',
                is_string(\$value) => 'string',
                is_array(\$value) => array_is_list(\$value) ? 'array' : 'object',
                default => 'object',
            },
        );
    }
PHP;
        }

        if ($readsRawJsonShapes) {
            // Emitted whenever the caller asked for it, so the caller can set it without knowing which
            // keyword blocks the schema needed.
            $sections[] = <<<'PHP'

    /**
     * Whether the payload being judged holds every JSON object of the raw body as a `\stdClass`: a PHP
     * array is then a JSON array, and no `type: object`. Set by `withValidator()` on every run.
     */
    private static bool $openApiJsonShapesKnown = false;
PHP;
        }

        if ($needsTypeMatcher) {
            $typeTests = [
                // A JSON `42.0` is an integer per JSON Schema 2020-12 §6.1.1 — a number with a zero
                // fractional part — and PHP decodes it to a float. One past PHP's int range decodes to a
                // float too, and no int holds it: `[1e20]` was taken for a list of integers. `PHP_INT_MAX`
                // compares as the float 2^63, the first magnitude out of range.
                'integer' => 'is_int($value) || (is_float($value) && is_finite($value) && floor($value) === $value && abs($value) < PHP_INT_MAX)',
                // A number past the float range decodes to INF, which no JSON encoder writes back.
                'number' => 'is_int($value) || (is_float($value) && is_finite($value))',
                'string' => 'is_string($value)',
                'boolean' => 'is_bool($value)',
                'array' => 'is_array($value) && array_is_list($value)',
                // A map is a PHP array by the time a constraint runs, and a dense-integer-key map is
                // indistinguishable from a list, so any array satisfies `object` here. Only the runtime
                // deserializer sees the raw JSON and can refuse an array for a `type: object` property —
                // and Laravel, once it has put every JSON object of the raw body back as a `\stdClass`.
                // There `[]` still counts: it is how PHP encodes an empty array, `json_encode([])`, so it
                // is what every PHP client sends for `{}`. A non-empty list is no object.
                'object' => $readsRawJsonShapes
                    ? 'is_object($value) || (is_array($value) && ($value === [] || !self::$openApiJsonShapesKnown))'
                    : 'is_array($value) || is_object($value)',
                'null' => '$value === null',
            ];
            $typeArms = '';
            foreach ($typeTests as $typeName => $test) {
                if (in_array($typeName, $usedTypes, true)) {
                    $typeArms .= sprintf("            '%s' => %s,\n", $typeName, $test);
                }
            }
            $enumUnwrapInMatcher = $canHoldEnum
                ? <<<'PHP'
        if ($value instanceof \BackedEnum) {
            $value = $value->value;
        }

PHP
                : '';
            $listTypeRecursion = match (true) {
                !$hasUnionType => '',
                $this->emitterProfile->syntax->uses(Syntax::ARRAY_PREDICATES) => <<<'PHP'
        if (is_array($type)) {
            return $type === [] || array_any($type, fn(mixed $candidate): bool => is_string($candidate) && $candidate !== '' && $this->matchesOpenApiCallbackType($value, $candidate));
        }

PHP,
                default => <<<'PHP'
        if (is_array($type)) {
            if ($type === []) {
                return true;
            }
            foreach ($type as $candidate) {
                if (is_string($candidate) && $candidate !== '' && $this->matchesOpenApiCallbackType($value, $candidate)) {
                    return true;
                }
            }

            return false;
        }

PHP,
            };
            $sections[] = <<<PHP

    private function matchesOpenApiCallbackType(mixed \$value, mixed \$type): bool
    {
{$listTypeRecursion}        if (!is_string(\$type) || \$type === '') {
            return true;
        }

{$enumUnwrapInMatcher}        return match (\$type) {
{$typeArms}            default => true,
        };
    }
PHP;
        }

        if ($needsListBranchGate) {
            // Any PHP array satisfies `object` (a dense-key map is a list), so a union of a map and a list
            // let `[7]` through as a map of numbers, and counted `["ab"]` twice under `oneOf`. Beside a
            // branch that admits a list, a list is that list: an object-only branch is skipped for it.
            $siblingAdmitsList = $this->emitterProfile->syntax->uses(Syntax::ARRAY_PREDICATES)
                ? <<<'PHP'
        return array_any($branches, fn(mixed $sibling): bool => in_array('array', self::openApiAssertedTypes($sibling), true));
PHP
                : <<<'PHP'
        foreach ($branches as $sibling) {
            if (in_array('array', self::openApiAssertedTypes($sibling), true)) {
                return true;
            }
        }

        return false;
PHP;
            $sections[] = <<<'PHP'

    /**
     * @param array<array-key, mixed> $branches
     * @param array<array-key, mixed> $branch
     */
    private function openApiListBelongsToArrayBranch(mixed $value, array $branches, array $branch): bool
    {
        $branchTypes = self::openApiAssertedTypes($branch);
        if (!is_array($value) || !array_is_list($value) || !in_array('object', $branchTypes, true) || in_array('array', $branchTypes, true)) {
            return false;
        }


PHP . $siblingAdmitsList . <<<'PHP'

    }

    /**
     * The types a schema admits through its own `type`, every `allOf` member's, and a nested `oneOf` /
     * `anyOf` whose members all say: an object branch spelled `allOf: [{type: object}]` or
     * `oneOf: [{type: object, required: [a]}, {type: object}]` is one as much as `type: object` is.
     * Empty when nothing says.
     *
     * @return array<array-key, mixed>
     */
    private static function openApiAssertedTypes(mixed $schema): array
    {
        if (!is_array($schema)) {
            return [];
        }
        $types = is_string($schema['type'] ?? null) ? [$schema['type']] : (is_array($schema['type'] ?? null) ? $schema['type'] : null);
        $asserted = [];
        foreach (is_array($schema['allOf'] ?? null) ? $schema['allOf'] : [] as $member) {
            $asserted[] = self::openApiAssertedTypes($member);
        }
        foreach (['oneOf', 'anyOf'] as $keyword) {
            if (!is_array($schema[$keyword] ?? null) || $schema[$keyword] === []) {
                continue;
            }
            // A union admits what any member does — and says nothing once one member says nothing.
            $unionTypes = [];
            foreach ($schema[$keyword] as $member) {
                $memberTypes = self::openApiAssertedTypes($member);
                if ($memberTypes === []) {
                    $unionTypes = [];

                    break;
                }
                $unionTypes = [...$unionTypes, ...$memberTypes];
            }
            $asserted[] = array_values(array_unique($unionTypes));
        }
        foreach ($asserted as $memberTypes) {
            if ($memberTypes !== []) {
                $types = $types === null ? $memberTypes : array_values(array_intersect($types, $memberTypes));
            }
        }

        return $types ?? [];
    }
PHP;
        }

        if ($this->schemaUsesKeyword($constraints, 'x-php-checked-by-class')) {
            // A union branch a generated class checks: the interpreter can only ask whether the value
            // is of the branch's type. A non-empty list is an array and nothing else.
            $sections[] = <<<'PHP'

    /**
     * @param array<array-key, mixed> $branch
     */
    private function openApiValueFitsCheckedByClassBranch(mixed $value, array $branch, string $path, int $depth): bool
    {
        if (!array_key_exists('type', $branch)) {
            return true;
        }
        $types = is_array($branch['type']) ? $branch['type'] : [$branch['type']];
        if (is_array($value) && $value !== [] && array_is_list($value) && !in_array('array', $types, true)) {
            return false;
        }

        return $this->validateOpenApiNode($value, ['type' => $branch['type']], $path, $depth + 1) === [];
    }
PHP;
        }

        if ($needsValueNormalization && ($canHoldEnum || $canHoldTemporal)) {
            $enumUnwrap = $canHoldEnum
                ? <<<'PHP'
        if ($value instanceof \BackedEnum) {
            $value = $value->value;
        }

PHP
                : '';
            $temporalUnwrap = $canHoldTemporal
                ? <<<'PHP'
        if (!$value instanceof \DateTimeInterface) {
            return $value;
        }

        $format = $schema['format'] ?? null;
        if (!is_string($format)) {
            return $value->format(\DateTimeInterface::ATOM);
        }

        return match ($format) {
            'date' => $value->format('Y-m-d'),
            default => $value->format(\DateTimeInterface::ATOM),
        };
PHP
                : '        return $value;';
            $schemaParameter = $canHoldTemporal ? 'array $schema' : 'array $_schema';
            $sections[] = <<<PHP

    private function normalizeOpenApiCallbackValue(mixed \$value, {$schemaParameter}): mixed
    {
{$enumUnwrap}{$temporalUnwrap}
    }
PHP;
        }

        if ($needsStructuralNormalization) {
            // The DTO branch belongs to the mode whose payload IS a DTO. Where the interpreter reads a
            // raw decoded payload, no value has a `toOpenApiValidationPayload()` to call — the method
            // is not even emitted there.
            $dtoPayloadView = $payloadIsHydratedObject
                ? <<<'PHP'

        // Generated DTOs expose their OpenAPI-named payload themselves.
        if (method_exists($value, 'toOpenApiValidationPayload')) {
            return $value->toOpenApiValidationPayload();
        }
PHP
                : '';
            $sections[] = <<<PHP

    private function normalizeOpenApiStructuralValue(mixed \$value): mixed
    {
        if (is_array(\$value) || !is_object(\$value)) {
            return \$value;
        }
{$dtoPayloadView}
        // Any other object: only its public state is visible, under PHP property names.
        return get_object_vars(\$value);
    }
PHP;
        }

        if ($hasConst || $hasEnum || $hasUniqueItems) {
            $equalityEnumUnwrap = $canHoldEnum
                ? <<<'PHP'
        if ($value instanceof \BackedEnum) {
            $value = $value->value;
        }
PHP
                : '';
            // A hydrated date has no public state: through get_object_vars() every date was `{}`, so two
            // distinct dates were equal under uniqueItems.
            $equalityTemporalView = $canHoldTemporal
                ? <<<'PHP'
        if ($value instanceof \DateTimeInterface) {
            return 'date-time:' . $value->format('Y-m-d\TH:i:s.uP');
        }

PHP
                : '';
            $sections[] = <<<PHP

    /**
     * JSON equality: numeric value, unordered object keys, ordered lists, no scalar coercion.
     * A missing fingerprint means traversal could not finish; callers must reject it.
     */
    private function jsonValueFingerprint(mixed \$value, int \$depth = 0): ?string
    {
        if (\$depth >= 256) {
            return null;
        }
{$equalityEnumUnwrap}
        if (is_float(\$value)) {
            if (!is_finite(\$value)) {
                return serialize(\$value);
            }
            // The upper bound is exclusive: (float)PHP_INT_MAX is already 2^63.
            if (\$value >= PHP_INT_MIN && \$value < -(float)PHP_INT_MIN && floor(\$value) === \$value) {
                \$value = (int)\$value;
            } else {
                // Binary representation stays exact even when serialize_precision is overridden.
                return 'float:' . bin2hex(pack('E', \$value));
            }
        }
{$equalityTemporalView}        \$isObject = is_object(\$value) || (is_array(\$value) && !array_is_list(\$value));
        if (is_object(\$value)) {
            \$value = \$this->normalizeOpenApiStructuralValue(\$value);
        }
        if (!is_array(\$value)) {
            return serialize(\$value);
        }
        if (\$isObject) {
            ksort(\$value, SORT_STRING);
        }
        \$members = [];
        foreach (\$value as \$key => \$item) {
            \$fingerprint = \$this->jsonValueFingerprint(\$item, \$depth + 1);
            if (\$fingerprint === null) {
                return null;
            }
            \$members[\$key] = \$fingerprint;
        }

        return (\$isObject ? 'object:' : 'array:') . serialize(\$members);
    }
PHP;
        }

        if ($needsGeneratedDtoSkip) {
            $sections[] = <<<'PHP'

    private function isGeneratedOpenApiDtoObject(mixed $value): bool
    {
        // Such a DTO validates its own schema through its own #[Assert\Callback], reached by the
        // #[Assert\Valid] cascade — the enclosing DTO must not report the same errors again.
        return is_object($value)
            && method_exists($value, 'validateOpenApiConstraints')
            && method_exists($value, 'toOpenApiValidationPayload');
    }
PHP;
        }

        if ($needsNestedDtoApplicators) {
            $sections[] = <<<'PHP'

    /**
     * The union a nested DTO is one branch of: the DTO checks its own keywords — a `not` or `allOf`
     * beside them included — the enclosing schema judges which of its branches the value matches.
     *
     * @param array<string, mixed> $schema
     * @return array<int, string>
     */
    private function validateOpenApiApplicatorsAroundDto(mixed $value, array $schema, string $path, int $depth): array
    {
        $applicators = [];
        foreach (['oneOf', 'anyOf', 'x-discriminator-property', 'x-discriminator-php-property', 'x-discriminator-map', 'x-discriminator-branches'] as $keyword) {
            if (array_key_exists($keyword, $schema)) {
                $applicators[$keyword] = $schema[$keyword];
            }
        }

        return $applicators === [] ? [] : $this->validateOpenApiNode($value, $applicators, $path, $depth);
    }
PHP;
        }

        // Gated exactly the way the ENTRY that calls it is gated, and for a reason worth saying: an
        // earlier version asked for properties as well, and a schema carrying only object-level
        // keywords (`minProperties`, `dependentRequired`, a nested `required`) then emitted the call
        // without the method — `Call to undefined method`, on the eight cases that have exactly that
        // shape.
        //
        // Only the two modes whose interpreter is entered once per OBJECT need to read a property name
        // back out of a message: laravel enters it once per PROPERTY and passes the name to
        // `errors()->add()` at the call site, so there is nothing to recover there.
        if ($payloadIsHydratedObject) {
            $sections[] = <<<'PHP'

    /**
     * The property a message is about, as a value path, or null when it is about the payload itself.
     *
     * The interpreter bakes the subject INTO the sentence — `field "tags" must …`, and one level down
     * `field "tags".id must …` — because the wording has to match the runtime validator's word for
     * word. Reading it back here is what lets the violation carry the FIELD as well as the sentence:
     * an error response groups by property, and every keyword this interpreter owns was landing at
     * the root instead, where a per-field renderer never shows it.
     */
    private static function openApiViolationPath(string $error): ?string
    {
        if (!str_starts_with($error, 'field "')) {
            return null;
        }

        $closing = strpos($error, '"', 7);
        if ($closing === false) {
            return null;
        }

        $property = substr($error, 7, $closing - 7);
        if ($property === '') {
            return null;
        }

        // Anything after the closing quote up to the first space is the rest of the path, so
        // `field "tags".id must …` answers `tags.id` rather than just `tags`, and an item,
        // `field "ids"[0] must …`, answers `ids[0]` — the index Symfony's own constraints put there.
        $rest = substr($error, $closing + 1);
        $deeper = '';
        if (str_starts_with($rest, '.') || str_starts_with($rest, '[')) {
            $space = strpos($rest, ' ');
            $deeper = $space === false ? $rest : substr($rest, 0, $space);
        }

        return $property . $deeper;
    }
PHP;
        }

        if ($hasProperties || $hasPatternProperties || $hasAdditionalProperties || $hasRequired || $hasDependentRequired) {
            $sections[] = <<<'PHP'

    private function openApiChildPath(string $path, string $propertyName): string
    {
        // The first level names the field the way the runtime validator's caller does, so both
        // modes report the same subject: `field "tags" must ...`.
        return $path === 'payload'
            ? sprintf('field "%s"', $propertyName)
            : $path . '.' . $propertyName;
    }
PHP;
        }

        if (
            $needsStringValidation
            || $needsNumericValidation
            || $needsCollectionCountValidation
            || $hasContentEncoding
            || $hasContentMediaType
            || $hasContentSchema
        ) {
            $sections[] = $this->emitterProfile->syntax->uses(Syntax::ARRAY_PREDICATES)
                ? <<<'PHP'

    /**
     * @param array<int, string> $keys
     */
    private function schemaHasAnyOpenApiKey(array $schema, array $keys): bool
    {
        return array_any($keys, fn(string $key): bool => array_key_exists($key, $schema));
    }
PHP
                : <<<'PHP'

    /**
     * @param array<int, string> $keys
     */
    private function schemaHasAnyOpenApiKey(array $schema, array $keys): bool
    {
        foreach ($keys as $key) {
            if (array_key_exists($key, $schema)) {
                return true;
            }
        }

        return false;
    }
PHP;
        }

        if ($hasPattern || $hasPatternProperties || in_array('regex', $usedFormats, true)) {
            // `DtoServiceSupport::delimitPattern()` spells an ECMA-262 Unicode property name the way PCRE
            // reads it (`\p{Letter}` → `\p{L}`), and so does this copy — but the name table is only
            // worth emitting where a document pattern names a property at all.
            $namesUnicodeProperties = $this->schemaPatternsNameUnicodeProperties($constraints);
            $unicodePropertyArm = $namesUnicodeProperties ? <<<'PHP'
                // ECMA-262 `\p{…}` under the `u` flag names a property as PCRE does not: see
                // `openApiUnicodePropertyName()`. Without the flag it is a plain `p`.
                if ($unicode && ($next === 'p' || $next === 'P') && preg_match('/\G\{([A-Za-z0-9_]+(?:=[A-Za-z0-9_]+)?)\}/', $pattern, $property, 0, $i + 2) === 1) {
                    $delimited .= '\\' . $next . '{' . $this->openApiUnicodePropertyName($property[1]) . '}';
                    $i += 1 + strlen($property[0]);
                    continue;
                }

PHP : '';
            $delimitMethod = <<<'PHP'

    private function delimitOpenApiPattern(string $pattern, bool $unicode = true): string
    {
        $delimited = '#';
        $length = strlen($pattern);
        $inClass = false;
        $classOpenedAt = -1;
        for ($i = 0; $i < $length; $i++) {
            $character = $pattern[$i];
            if ($character === '\\' && $i + 1 < $length) {
                $next = $pattern[$i + 1];
                // ECMA-262 `\uXXXX` and `\u{X…}` are PCRE's `\x{…}`; PCRE has no `\u` at all.
                if ($next === 'u' && preg_match('/\G(?:\{([0-9A-Fa-f]{1,6})\}|([0-9A-Fa-f]{4}))/', $pattern, $hex, 0, $i + 2) === 1) {
                    $delimited .= '\\x{' . ($hex[1] !== '' ? $hex[1] : $hex[2]) . '}';
                    $i += 1 + strlen($hex[0]);
                    continue;
                }
%unicodePropertyArm%
                $i++;
                // ECMA-262 `\v` is the one vertical TAB; PCRE's is a class that also holds `\n` and `\r`.
                if ($next === 'v') {
                    $delimited .= '\\x{B}';
                    continue;
                }
                // ECMA-262 `\d` `\w` `\b` are ASCII, even under its `u` flag. PHP's `u` also turns on
                // Unicode properties, where `\d` matches `٣` and `\w` matches `ж`: spell them out.
                $ascii = !$unicode ? null : ($inClass ? match ($next) {
                    'd' => '0-9',
                    'D' => '\x{0}-\x{2F}\x{3A}-\x{10FFFF}',
                    'w' => 'A-Za-z0-9_',
                    'W' => '\x{0}-\x{2F}\x{3A}-\x{40}\x{5B}-\x{5E}\x{60}\x{7B}-\x{10FFFF}',
                    default => null,
                } : match ($next) {
                    'd' => '[0-9]',
                    'D' => '[^0-9]',
                    'w' => '[A-Za-z0-9_]',
                    'W' => '[^A-Za-z0-9_]',
                    'b' => '(?:(?<=[A-Za-z0-9_])(?![A-Za-z0-9_])|(?<![A-Za-z0-9_])(?=[A-Za-z0-9_]))',
                    'B' => '(?:(?<=[A-Za-z0-9_])(?=[A-Za-z0-9_])|(?<![A-Za-z0-9_])(?![A-Za-z0-9_]))',
                    default => null,
                });
                $delimited .= $ascii ?? '\\' . $next;
                continue;
            }
            if ($inClass && $character === '[' && ($pattern[$i + 1] ?? '') === ':') {
                // A POSIX class carries its own `]`; copied whole, it cannot close the outer class.
                $end = strpos($pattern, ':]', $i + 2);
                if ($end !== false) {
                    $delimited .= substr($pattern, $i, $end + 2 - $i);
                    $i = $end + 1;
                    continue;
                }
            }
            // ECMA-262 `[^]` is any character and `[]` none; PCRE reads the `]` as a member and the
            // class never closes, so every value failed as "invalid regex".
            if (!$inClass && $character === '[' && substr($pattern, $i, 3) === '[^]') {
                $delimited .= '[\\s\\S]';
                $i += 2;
                continue;
            }
            if (!$inClass && $character === '[' && ($pattern[$i + 1] ?? '') === ']') {
                $delimited .= '(?!)';
                $i++;
                continue;
            }
            // ECMA-262 `.` stops at every line terminator; PCRE's stops at `\\n` alone.
            if (!$inClass && $character === '.') {
                $delimited .= $unicode ? '[^\\n\\r\\x{2028}\\x{2029}]' : '[^\\n\\r]';
                continue;
            }
            if (!$inClass && $character === '[') {
                $inClass = true;
                $classOpenedAt = ($pattern[$i + 1] ?? '') === '^' ? $i + 1 : $i;
            } elseif ($inClass && $character === ']' && $i > $classOpenedAt + 1) {
                // PCRE reads a `]` right after `[` or `[^` as a literal member, not as the end.
                $inClass = false;
            }
            $delimited .= $character === '#' ? '\\#' : $character;
        }

        // `D`: ECMA-262 `$` is the very end. PCRE's also matches before a final `\\n`, and
        // `^[a-z]+$` let "abc\\n" through to a log line or a header.
        return $delimited . ($unicode ? '#uD' : '#D');
    }
PHP;
            $sections[] = str_replace('%unicodePropertyArm%' . "\n", $unicodePropertyArm, $delimitMethod);
            if ($namesUnicodeProperties) {
                $sections[] = $this->renderOpenApiUnicodePropertyNameMethod();
            }
        }

        // Read helpers follow their own keywords: lengths/counts need the int reader, the numeric
        // bounds need the float one.
        if ($hasMinLength || $hasMaxLength || $needsCollectionCountValidation) {
            $sections[] = <<<'PHP'

    private function toIntConstraint(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_float($value) && floor($value) === $value) {
            return (int)$value;
        }

        return null;
    }
PHP;
        }

        if ($needsNumericValidation) {
            $sections[] = <<<'PHP'

    private function toNumericConstraint(mixed $value): int|float|null
    {
        return is_int($value) || is_float($value) ? $value : null;
    }
PHP;
        }

        if ($hasMultipleOf) {
            // Exact decimal `multipleOf` — see `DtoValidator::isDecimalMultiple()`.
            $sections[] = <<<'PHP'

    private function isDecimalOpenApiMultiple(int|float $value, int|float $of): bool
    {
        if (!is_finite((float)$value) || !is_finite((float)$of) || $of <= 0) {
            return false;
        }
        [$valueDigits, $valueExponent] = $this->openApiDecimalParts($value);
        [$ofDigits, $ofExponent] = $this->openApiDecimalParts($of);
        if ($valueDigits === '0') {
            return true;
        }
        $shift = $valueExponent - $ofExponent;
        if ($shift < 0) {
            // Scaling the value down must not cut off a non-zero digit.
            if (strlen($valueDigits) <= -$shift || substr($valueDigits, $shift) !== str_repeat('0', -$shift)) {
                return false;
            }
            $valueDigits = substr($valueDigits, 0, $shift);
        } else {
            $valueDigits .= str_repeat('0', $shift);
        }
        // Seventeen digits at most, so `$remainder * 10` cannot overflow; only an integer divisor
        // can be longer, and next to a float value that is past exactness anyway.
        if (strlen($ofDigits) > 17) {
            return fmod((float)$value, (float)$of) === 0.0;
        }
        $divisor = (int)$ofDigits;
        $remainder = 0;
        foreach (str_split($valueDigits) as $digit) {
            $remainder = ($remainder * 10 + (int)$digit) % $divisor;
        }

        return $remainder === 0;
    }

    /**
     * @return array{0: string, 1: int} significant digits and the power of ten they are scaled by
     */
    private function openApiDecimalParts(int|float $number): array
    {
        if (is_int($number)) {
            return [ltrim((string)$number, '-'), 0];
        }
        $number = abs($number);
        $rendered = sprintf('%.16e', $number);
        for ($precision = 0; $precision < 17; $precision++) {
            $candidate = sprintf('%.' . $precision . 'e', $number);
            if ((float)$candidate === $number) {
                $rendered = $candidate;
                break;
            }
        }
        [$mantissa, $exponent] = explode('e', $rendered);
        $fraction = strlen(explode('.', $mantissa . '.')[1]);
        $digits = ltrim(str_replace('.', '', $mantissa), '0');

        return [$digits === '' ? '0' : $digits, (int)$exponent - $fraction];
    }
PHP;
        }

        if ($needsNumericValidation) {
            $sections[] = <<<'PHP'

    private function stringifyOpenApiNumber(int|float $value): string
    {
        $rendered = json_encode($value);
        return is_string($rendered) ? $rendered : (string)$value;
    }
PHP;
        }

        if ($usedFormats !== [] || $usedContentEncodings !== []) {
            $formatArms = self::OPENAPI_FORMAT_ARMS;

            $arms = '';
            $neededHelpers = [];
            foreach ($usedFormats as $usedFormat) {
                if (!array_key_exists($usedFormat, $formatArms)) {
                    continue;
                }
                [$expression, $helpers] = $formatArms[$usedFormat];
                $arms .= sprintf("            '%s' => %s,\n", $usedFormat, $expression);
                foreach ($helpers as $helper) {
                    $neededHelpers[$helper] = true;
                }
            }

            // Content decoding validates base64 payloads through the same helper.
            if (in_array('base64', $usedContentEncodings, true)) {
                $neededHelpers['base64'] = true;
            }

            if ($arms !== '') {
                $sections[] = <<<PHP

    private function isValidOpenApiStringFormat(string \$value, string \$format): bool
    {
        return match (\$format) {
{$arms}            default => true,
        };
    }
PHP;
            }

            foreach ($this->openApiFormatHelperSnippets(readsDateTimeLeniently: $readsDateTimeLeniently) as $helper => $snippet) {
                if (array_key_exists($helper, $neededHelpers)) {
                    $sections[] = $snippet;
                }
            }
        }

        if ($needsNumericFormatValidation) {
            $numericBounds = [
                'int32' => '-2147483648, 2147483647',
                'int64' => 'PHP_INT_MIN, PHP_INT_MAX',
                'uint32' => '0, 4294967295',
                'uint64' => '0, 18446744073709551615.0',
            ];
            $numericFormatArms = '';
            foreach ($numericBounds as $numericFormat => $bounds) {
                if (in_array($numericFormat, $usedNumericFormats, true)) {
                    $numericFormatArms .= sprintf(
                        "            '%s' => \$this->validateOpenApiIntegerFormat(\$path, \$value, %s, '%s'),\n",
                        $numericFormat,
                        $bounds,
                        $numericFormat,
                    );
                }
            }
            $sections[] = <<<PHP

    /**
     * @return array<int, string>
     */
    private function validateOpenApiNumericFormat(string \$path, int|float \$value, string \$format): array
    {
        return match (\$format) {
{$numericFormatArms}            default => [],
        };
    }

    /**
     * @return array<int, string>
     */
    private function validateOpenApiIntegerFormat(string \$path, int|float \$value, int \$min, int|float \$max, string \$format): array
    {
        \$maxLabel = \$format === 'uint64' ? '18446744073709551615' : (string)\$max;

        if (is_float(\$value) && (is_nan(\$value) || is_infinite(\$value) || floor(\$value) !== \$value)) {
            return [sprintf('%s must be an integer (%s)', \$path, \$format)];
        }

        if (is_float(\$value)) {
            if (\$format === 'int64' && \$value >= 9223372036854775808.0) {
                return [sprintf('%s must be within %s range (%s to %s)', \$path, \$format, \$min, \$maxLabel)];
            }
            if (\$value < \$min || \$value > \$max) {
                return [sprintf('%s must be within %s range (%s to %s)', \$path, \$format, \$min, \$maxLabel)];
            }

            return [];
        }

        if (\$value < \$min) {
            return [sprintf('%s must be within %s range (%s to %s)', \$path, \$format, \$min, \$maxLabel)];
        }
        if (is_int(\$max) && \$value > \$max) {
            return [sprintf('%s must be within %s range (%s to %s)', \$path, \$format, \$min, \$maxLabel)];
        }

        return [];
    }
PHP;
        }

        if ($needsApplicatorItems || $needsApplicatorProperties) {
            // The annotation half of the applicators — the same walk `DtoValidator` makes in
            // `collectEvaluatedItems()` / `collectEvaluatedProperties()`: every `allOf` branch, the
            // passing `anyOf` / `oneOf` branches, the arm of `if` that applied, the triggered
            // `dependentSchemas`. A branch carrying its own `unevaluated*` has evaluated everything.
            $patternArm = $hasPatternProperties
                ? <<<'PHP'
        if (is_array($branch['patternProperties'] ?? null)) {
            foreach (array_keys($branch['patternProperties']) as $pattern) {
                if (!is_string($pattern)) {
                    continue;
                }
                $regex = $this->delimitOpenApiPattern($pattern);
                // Matches no key when PCRE cannot compile it — asked once, without a warning, as the
                // validation walk asks it.
                set_error_handler(static fn(): bool => true);
                try {
                    $compiles = preg_match($regex, '') !== false;
                } finally {
                    restore_error_handler();
                }
                if (!$compiles) {
                    continue;
                }
                foreach (array_keys($object) as $key) {
                    $matched = preg_match($regex, (string)$key);
                    // Undecided marks nothing — an unevaluated key is the closed answer — and stops:
                    // the validation walk refuses this object on the same key.
                    if ($matched === false && preg_last_error() !== PREG_INTERNAL_ERROR && preg_last_error() !== PREG_BAD_UTF8_ERROR) {
                        break 2;
                    }
                    if ($matched === 1) {
                        $evaluated[(string)$key] = true;
                    }
                }
            }
        }

PHP
                : '';
            $sections[] = <<<'PHP'

    /**
     * @param array<string, mixed> $schema
     * @return array<int, array<string, mixed>>
     */
    private function openApiAppliedBranches(mixed $value, mixed $object, array $schema, int $depth): array
    {
        $branches = [];
        foreach (is_array($schema['allOf'] ?? null) ? $schema['allOf'] : [] as $branch) {
            if (is_array($branch)) {
                $branches[] = $branch;
            }
        }
        foreach (['anyOf', 'oneOf'] as $unionKey) {
            foreach (is_array($schema[$unionKey] ?? null) ? $schema[$unionKey] : [] as $branch) {
                if (is_array($branch) && $this->validateOpenApiNode($value, $branch, '', $depth + 1) === []) {
                    $branches[] = $branch;
                }
            }
        }
        if (is_array($schema['if'] ?? null)) {
            if ($this->validateOpenApiNode($value, $schema['if'], '', $depth + 1) === []) {
                $branches[] = $schema['if'];
                if (is_array($schema['then'] ?? null)) {
                    $branches[] = $schema['then'];
                }
            } elseif (is_array($schema['else'] ?? null)) {
                $branches[] = $schema['else'];
            }
        }
        if (is_array($object) && is_array($schema['dependentSchemas'] ?? null)) {
            foreach ($schema['dependentSchemas'] as $trigger => $branch) {
                if (is_string($trigger) && array_key_exists($trigger, $object) && is_array($branch)) {
                    $branches[] = $branch;
                }
            }
        }

        return $branches;
    }
PHP;
            if ($needsApplicatorItems) {
                $sections[] = <<<'PHP'

    /**
     * @param array<int, mixed> $value
     * @param array<string, mixed> $schema
     * @return array<int, true>
     */
    private function collectOpenApiApplicatorItems(array $value, array $schema, int $depth): array
    {
        if ($depth >= self::OPENAPI_MAX_VALIDATION_DEPTH) {
            return [];
        }
        $evaluated = [];
        foreach ($this->openApiAppliedBranches($value, null, $schema, $depth) as $branch) {
            $prefixCount = is_array($branch['prefixItems'] ?? null) ? count($branch['prefixItems']) : 0;
            $coversAll = array_key_exists('unevaluatedItems', $branch) && $branch['unevaluatedItems'] !== false;
            foreach ($value as $index => $itemValue) {
                if (
                    $coversAll
                    || $index < $prefixCount
                    || (is_array($branch['items'] ?? null) && $index >= $prefixCount)
                    || (is_array($branch['contains'] ?? null) && $this->validateOpenApiNode($itemValue, $branch['contains'], '', $depth + 1) === [])
                ) {
                    $evaluated[$index] = true;
                }
            }
            $evaluated += $this->collectOpenApiApplicatorItems($value, $branch, $depth + 1);
        }

        return $evaluated;
    }
PHP;
            }
            if ($needsApplicatorProperties) {
                $sections[] = sprintf(<<<'PHP'

    /**
     * @param array<string, mixed> $schema
     * @return array<string, true>
     */
    private function collectOpenApiApplicatorProperties(mixed $value, mixed $object, array $schema, int $depth): array
    {
        if (!is_array($object) || $depth >= self::OPENAPI_MAX_VALIDATION_DEPTH) {
            return [];
        }
        $evaluated = [];
        foreach ($this->openApiAppliedBranches($value, $object, $schema, $depth) as $branch) {
            $coversAll = (array_key_exists('unevaluatedProperties', $branch) && $branch['unevaluatedProperties'] !== false)
                || (array_key_exists('additionalProperties', $branch) && $branch['additionalProperties'] !== false);
            foreach (array_keys($object) as $key) {
                if ($coversAll || (is_array($branch['properties'] ?? null) && array_key_exists($key, $branch['properties']))) {
                    $evaluated[(string)$key] = true;
                }
            }
%s            $evaluated += $this->collectOpenApiApplicatorProperties($value, $object, $branch, $depth + 1);
        }

        return $evaluated;
    }
PHP, preg_replace('/^(?=.)/m', '    ', $patternArm) ?? $patternArm);
            }
        }

        if ($hasContentSchema) {
            // The one wire-shape question the type check cannot answer — a JSON array where only
            // `object` is allowed — can be answered for an embedded document, decoded with its
            // objects as stdClass. Same walk as `DtoValidator::contentShapeErrors()`.
            $sections[] = <<<'PHP'

    /**
     * @return array<int, string>
     */
    private function openApiContentShapeErrors(mixed $value, mixed $schema, string $path, int $depth): array
    {
        if (!is_array($schema) || $depth >= self::OPENAPI_MAX_VALIDATION_DEPTH) {
            return [];
        }

        $type = $schema['type'] ?? null;
        $types = is_string($type) ? [$type] : (is_array($type) ? $type : []);
        if (is_array($value) && in_array('object', $types, true) && !in_array('array', $types, true)) {
            return [sprintf('%s must be of type %s', $path, implode('|', array_filter($types, 'is_string')))];
        }

        $errors = [];
        foreach (is_array($schema['allOf'] ?? null) ? $schema['allOf'] : [] as $branch) {
            $errors = [...$errors, ...$this->openApiContentShapeErrors($value, $branch, $path, $depth + 1)];
        }

        if ($value instanceof \stdClass) {
            $properties = is_array($schema['properties'] ?? null) ? $schema['properties'] : [];
            $extra = is_array($schema['patternProperties'] ?? null) ? null : ($schema['additionalProperties'] ?? null);
            foreach (get_object_vars($value) as $name => $member) {
                $errors = [
                    ...$errors,
                    ...$this->openApiContentShapeErrors($member, $properties[$name] ?? $extra, $path . '.' . $name, $depth + 1),
                ];
            }
        } elseif (is_array($value)) {
            $prefix = is_array($schema['prefixItems'] ?? null) ? $schema['prefixItems'] : [];
            foreach ($value as $index => $member) {
                $errors = [
                    ...$errors,
                    ...$this->openApiContentShapeErrors($member, $prefix[$index] ?? $schema['items'] ?? null, $path . '[' . $index . ']', $depth + 1),
                ];
            }
        }

        return $errors;
    }
PHP;
        }

        if ($hasContentEncoding) {
            // Identity codecs (7bit/8bit/binary) and unknown ones share the permissive default, so
            // only the transforming codecs the constant mentions need an arm.
            $decodeArms = [
                'base64' => <<<'PHP'
            'base64' => $this->isValidOpenApiBase64($value)
                ? (base64_decode($value, true) === false ? null : base64_decode($value, true))
                : null,
PHP,
                'base16' => <<<'PHP'
            'base16' => $value === ''
                ? ''
                : ((strlen($value) % 2 !== 0 || !ctype_xdigit($value))
                    ? null
                    : (hex2bin($value) === false ? null : hex2bin($value))),
PHP,
                'quoted-printable' => "            'quoted-printable' => quoted_printable_decode(\$value),",
            ];
            $emittedArms = '';
            foreach ($decodeArms as $encoding => $arm) {
                if (in_array($encoding, $usedContentEncodings, true)) {
                    $emittedArms .= $arm . "\n";
                }
            }
            $sections[] = <<<PHP

    private function decodeOpenApiContent(string \$value, string \$encoding): ?string
    {
        return match (strtolower(\$encoding)) {
{$emittedArms}            default => \$value,
        };
    }
PHP;
        }

        if ($hasContentMediaType) {
            $sections[] = <<<'PHP'

    private function isOpenApiJsonMediaType(string $mediaType): bool
    {
        $normalized = strtolower(trim(explode(';', $mediaType)[0]));

        return $normalized === 'application/json' || str_ends_with($normalized, '+json');
    }
PHP;
        }

        // Sections are separated by exactly one blank line: some carry their own leading newline
        // (whole methods), so joining alone would double it up.
        $body = implode("\n\n", $sections);

        return preg_replace("/\n{3,}/", "\n\n", $body) ?? $body;
    }

    /** @param array<string, mixed> $constraints */
    private function enumRequiresJsonEquality(array $constraints): bool
    {
        foreach ($constraints['enum'] ?? [] as $value) {
            if (is_int($value) || is_float($value) || is_array($value) || is_object($value)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Fold only compatible fragments. Different values for the same keyword remain independent
     * assertions; nullable stays scoped to its own branch instead of granting every branch null.
     *
     * @param array<string, mixed> $constraints
     * @return array<string, mixed>
     */
    private function foldScalarAllOfConstraints(array $constraints): array
    {
        return $this->allOfFragmentsMerged(schema: $constraints, depth: 0) ?? $constraints;
    }

    /**
     * An `allOf` of plain value fragments merged into the one flat schema it spells: `{allOf: [{type:
     * integer}, {maximum: 15}]}` is `{type: integer, maximum: 15}`. A
     * fragment that is an `allOf` of its own is its fragments — `allOf` nests associatively — so a split
     * alias inlined as one member of a wider `allOf` merges too. A `nullable` — the node's own or a
     * branch's — is never merged: it would grant null to fragments whose `type` refuses it. `null` when
     * the `allOf` does not merge:
     * a keyword two fragments give different values, an applicator, a 3.0 boolean exclusive bound apart
     * from the bound it qualifies.
     *
     * @param array<mixed> $schema
     * @return array<string, mixed>|null
     */
    private function allOfFragmentsMerged(array $schema, int $depth): ?array
    {
        $branches = $schema['allOf'] ?? null;
        if (!is_array($branches) || $branches === [] || $depth >= 8) {
            return null;
        }
        $merged = [];
        foreach ($schema as $key => $value) {
            if ($key !== 'allOf') {
                $merged[(string)$key] = $value;
            }
        }
        // The node's own 3.0 `nullable` relaxes its own `type`, not the fragments': merged in, it would
        // admit the `null` each fragment's `type` refuses (README.validation, `allOf` keeps each branch).
        if (array_key_exists('nullable', $merged) || !$this->exclusiveBoundsBesideTheirBounds($merged)) {
            return null;
        }
        foreach ($branches as $branch) {
            if (!is_array($branch) || array_key_exists('nullable', $branch)) {
                return null;
            }
            if (array_key_exists('allOf', $branch)) {
                $branch = $this->allOfFragmentsMerged(schema: $branch, depth: $depth + 1);
                if ($branch === null || array_key_exists('nullable', $branch)) {
                    return null;
                }
            }
            if (!$this->exclusiveBoundsBesideTheirBounds($branch)) {
                return null;
            }
            foreach ($branch as $key => $value) {
                // An annotation asserts nothing; a generator marker (`x-php-…`, `x-discriminator-…`) does,
                // except the inline-enum one, which the merged `enum` earns again.
                $annotation = in_array($key, ['description', 'title', 'example', 'examples', '$comment', 'x-php-inline-enum'], true)
                    || (str_starts_with((string)$key, 'x-') && !str_starts_with((string)$key, 'x-php-') && !str_starts_with((string)$key, 'x-discriminator'));
                if ($annotation) {
                    continue;
                }
                // Applicators can interact with siblings (if/then, contains/minContains, items).
                // Only independent value assertions can move out of their branch.
                if (
                    !in_array(
                        needle: $key,
                        haystack: [
                            'type', 'enum', 'const', 'minLength', 'maxLength', 'pattern', 'format',
                            'minimum', 'maximum', 'exclusiveMinimum', 'exclusiveMaximum', 'multipleOf',
                            'minItems', 'maxItems', 'uniqueItems', 'minProperties', 'maxProperties',
                        ],
                        strict: true,
                    )
                ) {
                    return null;
                }
                if (array_key_exists($key, $merged) && $merged[$key] !== $value) {
                    return null;
                }
                $merged[$key] = $value;
            }
        }

        return $merged;
    }

    /**
     * A 3.0 boolean `exclusiveMinimum` / `exclusiveMaximum` qualifies the bound in ITS fragment; moved
     * beside a bound from another fragment it would make that one exclusive.
     *
     * @param array<mixed> $fragment
     */
    private function exclusiveBoundsBesideTheirBounds(array $fragment): bool
    {
        foreach (['exclusiveMinimum' => 'minimum', 'exclusiveMaximum' => 'maximum'] as $exclusive => $bound) {
            if (is_bool($fragment[$exclusive] ?? null) && !array_key_exists($bound, $fragment)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether every branch is a plain fragment — a value assertion, no reference, object or union —
     * counting a branch that is an `allOf` of plain fragments as the fragments it nests.
     *
     * @param array<mixed> $branches
     */
    private function allOfHasPlainBranches(array $branches, int $depth = 0): bool
    {
        foreach ($branches as $branch) {
            if (!is_array($branch)) {
                return false;
            }
            $nested = $branch['allOf'] ?? null;
            if (is_array($nested) && $nested !== [] && $depth < 8) {
                $beside = [];
                foreach ($branch as $key => $value) {
                    if ($key !== 'allOf') {
                        $beside[(string)$key] = $value;
                    }
                }
                if (!$this->canFlattenAllOfPropertyItem($beside) || !$this->allOfHasPlainBranches($nested, $depth + 1)) {
                    return false;
                }

                continue;
            }
            if (!$this->canFlattenAllOfPropertyItem($branch)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Which non-scalar PHP values this DTO's callback can actually meet: generated backed enums and
     * `DateTimeImmutable`. Nested generated DTOs are followed because a structural subschema is
     * checked against their payload, whose values may be enums or dates in turn.
     *
     * @param array<int, array{name: string, declaredType: string, docType: string|null}> $params
     * @return array{enum: bool, temporal: bool}
     */
    private function interpreterValueKinds(string $className, array $params): array
    {
        $types = [];
        foreach ($params as $param) {
            $types[] = $param['declaredType'];
            if ($param['docType'] !== null) {
                $types[] = $param['docType'];
            }
        }

        $kinds = ['enum' => false, 'temporal' => false];
        $visited = [$className => true];
        $queue = $types;

        while ($queue !== []) {
            $type = array_pop($queue);
            preg_match_all('/[A-Za-z_][A-Za-z0-9_\\\]*/', $type, $matches);
            foreach ($matches[0] as $referenced) {
                $short = $this->shortClassName($referenced);
                if ($short === 'DateTimeImmutable') {
                    $kinds['temporal'] = true;
                    continue;
                }
                if (array_key_exists($short, $this->enumSchemas)) {
                    $kinds['enum'] = true;
                    continue;
                }
                if (!array_key_exists($short, $this->dtoSchemas) || array_key_exists($short, $visited)) {
                    continue;
                }
                $visited[$short] = true;
                // Cached: every class walks everything it reaches, and building a class's properties
                // is not cheap — 600 schemas took 39 s in symfony mode, 80% of it right here.
                $this->interpreterPropertyTypes[$short] ??= array_column($this->getSchemaProperties($short), 'type');
                foreach ($this->interpreterPropertyTypes[$short] as $nestedType) {
                    $queue[] = $nestedType;
                }
                // A discriminated class or interface arrives as whichever member its map names — the
                // serializer builds the member, even one that does not extend it (a member of another
                // document). Symfony 8.2 builds it inside a union collection too, `array<array|Teal|null>`,
                // where 8.1 left the item an array: the member's enums then reached this callback.
                foreach ($this->discriminatorSchemas[$short]['mapping'] ?? [] as $memberClass) {
                    $queue[] = $memberClass;
                }
            }
            if ($kinds['enum'] && $kinds['temporal']) {
                break;
            }
        }

        return $kinds;
    }

    /**
     * Emittable format-check helpers, keyed by the token the format arms request. Only the ones a
     * DTO's own formats need end up in its generated code.
     *
     * @param bool $readsDateTimeLeniently whether the mode's own parser reads a `DateTimeImmutable`
     *                                     property loosely (Symfony), so a string date-time is judged by the
     *                                     shared patterns alone, with `t` and `z` in either case
     * @return array<string, string>
     */
    private function openApiFormatHelperSnippets(bool $readsDateTimeLeniently = false): array
    {
        return [
            'date' => <<<'PHP'

    private function isValidOpenApiDateFormat(string $value): bool
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value)) {
            return false;
        }
        $date = \DateTimeImmutable::createFromFormat('Y-m-d', $value);
        return $date !== false && $date->format('Y-m-d') === $value;
    }
PHP,
            'date-time' => $readsDateTimeLeniently ? <<<'PHP'

    private function isValidOpenApiDateTimeFormat(string $value): bool
    {
        // This mode's serializer reads a date-time property with PHP's free-form parser, and RFC 3339
        // allows `t` and `z` in lower case: a value the interpreter meets as a string is held to the
        // shared patterns only, in either case, as loosely as the property beside it.
        $value = strtoupper($value);
        foreach (['Y-m-d\TH:i:sp', 'Y-m-d\TH:i:s.up', 'Y-m-d H:i:s', 'Y-m-d\TH:i:s'] as $format) {
            if (\DateTimeImmutable::createFromFormat($format, $value) === false) {
                continue;
            }
            $errors = \DateTimeImmutable::getLastErrors();
            if ($errors === false) {
                return true;
            }
            if ((int)($errors['warning_count'] ?? 0) === 0 && (int)($errors['error_count'] ?? 0) === 0) {
                return true;
            }
        }

        return false;
    }
PHP : <<<'PHP'

    private function isValidOpenApiDateTimeFormat(string $value): bool
    {
        // The shape first: PHP's `p` reads `+0200`, `+02`, `+25:00` and a zone name (`EST`) as offsets,
        // and the patterns below alone let all four through. An RFC 3339 offset (`Z`, `z`, `+HH:MM` of a
        // time of day) after an optional fraction, or one of the two offset-less spellings every mode
        // agrees on (`T` without a fraction, a space).
        if (preg_match(
PHP . $this->phpStringLiteral(self::RFC3339_DATE_TIME_PATTERN) . <<<'PHP'
, $value) !== 1) {
            return false;
        }
        // The four shapes every mode agrees on, and a WARNING check per shape. `createFromFormat()`
        // alone is not a validator: it overflows silently, so `2026-13-45T99:99:99+00:00` parsed
        // clean and a payload the schema forbids was accepted.
        foreach (['Y-m-d\TH:i:sp', 'Y-m-d\TH:i:s.up', 'Y-m-d H:i:s', 'Y-m-d\TH:i:s'] as $format) {
            if (\DateTimeImmutable::createFromFormat($format, $value) === false) {
                continue;
            }
            $errors = \DateTimeImmutable::getLastErrors();
            if ($errors === false) {
                return true;
            }
            if ((int)($errors['warning_count'] ?? 0) === 0 && (int)($errors['error_count'] ?? 0) === 0) {
                return true;
            }
        }

        return false;
    }
PHP,
            'time' => <<<'PHP'

    private function isValidOpenApiTimeFormat(string $value): bool
    {
        return preg_match('/^([01]\d|2[0-3]):[0-5]\d:[0-5]\d(\.\d+)?(Z|[+-]([01]\d|2[0-3]):[0-5]\d)$/D', $value) === 1;
    }
PHP,
            'uuid' => <<<'PHP'

    private function isValidOpenApiUuid(string $value): bool
    {
        // The shape only, as JSON Schema's `uuid` asks: version and variant nibbles are not looked at.
        return preg_match('/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/D', $value) === 1;
    }
PHP,
            'uri' => <<<'PHP'

    private function isValidOpenApiUri(string $value): bool
    {
        if (filter_var($value, FILTER_VALIDATE_URL) !== false) {
            return true;
        }

        // The scheme-only shapes — `urn:`, `mailto:`, `tel:` — the URL filter has no notion of.
        return preg_match('/^[A-Za-z][A-Za-z0-9+.\-]*:(?!\/\/)[^\s]+$/D', $value) === 1;
    }
PHP,
            'idn-email' => <<<'PHP'

    private function isValidOpenApiIdnEmail(string $value): bool
    {
        if (filter_var($value, FILTER_VALIDATE_EMAIL, FILTER_FLAG_EMAIL_UNICODE) !== false) {
            return true;
        }

        // The filter checks the domain as ASCII: the local part is re-checked against a placeholder
        // domain, and the domain goes to the internationalized hostname check.
        $at = strrpos($value, '@');
        if ($at === false || $at === 0 || $at === strlen($value) - 1) {
            return false;
        }

        return filter_var(substr($value, 0, $at) . '@example.com', FILTER_VALIDATE_EMAIL, FILTER_FLAG_EMAIL_UNICODE) !== false
            && $this->isValidOpenApiIdnHostname(substr($value, $at + 1));
    }
PHP,
            'uri-reference' => <<<'PHP'

    private function isValidOpenApiUriReference(string $value): bool
    {
        return preg_match('/[\s\x00-\x1F\x7F]/u', $value) !== 1;
    }
PHP,
            'uri-template' => <<<'PHP'

    private function isValidOpenApiUriTemplate(string $value): bool
    {
        // RFC 6570: a URI-reference that may embed {expression} blocks. Every brace has to belong to a
        // well-formed expression — an optional operator followed by a comma-separated list of varspecs,
        // each a varname with an optional ":" prefix-length or "*" explode modifier. Strip the valid
        // expressions; a surviving brace means the template is malformed.
        if (!$this->isValidOpenApiUriReference($value)) {
            return false;
        }

        if (!str_contains($value, '{')) {
            return !str_contains($value, '}');
        }

        $expression = '\{[+#./;?&=,!@|]?(?:[\p{L}\p{N}_%]+(?::[1-9][0-9]{0,3}|\*)?)'
            . '(?:,[\p{L}\p{N}_%]+(?::[1-9][0-9]{0,3}|\*)?)*\}';
        $stripped = preg_replace('~' . $expression . '~u', '', $value);

        return $stripped !== null && !str_contains($stripped, '{') && !str_contains($stripped, '}');
    }
PHP,
            'iri' => <<<'PHP'

    private function isValidOpenApiIri(string $value): bool
    {
        // RFC 3987 ABSOLUTE IRI: a scheme is required, and a scheme alone ("a:") is not usable.
        // `FILTER_VALIDATE_URL` cannot stand in — it rejects non-ASCII.
        if ($value === '' || preg_match('/[\s\x00-\x1F\x7F]/u', $value) === 1) {
            return false;
        }

        return preg_match('/^[a-zA-Z][a-zA-Z0-9+.\-]*:.+/', $value) === 1;
    }
PHP,
            'duration' => <<<'PHP'

    private function isValidOpenApiDuration(string $value): bool
    {
        return preg_match('/^P(?:\d+W|(?=\d|T)(\d+Y)?(\d+M)?(\d+D)?(T(?=\d)(\d+H)?(\d+M)?(\d+(\.\d+)?S)?)?)$/D', $value) === 1;
    }
PHP,
            'json-pointer' => <<<'PHP'

    private function isValidOpenApiJsonPointer(string $value): bool
    {
        return preg_match('#^(/(?:[^/~]|~[01])*)*$#uD', $value) === 1;
    }
PHP,
            'relative-json-pointer' => <<<'PHP'

    private function isValidOpenApiRelativeJsonPointer(string $value): bool
    {
        return preg_match('!^(0|[1-9][0-9]*)(?:#|(?:/(?:[^/~]|~[01])*)*)$!uD', $value) === 1;
    }
PHP,
            'regex' => <<<'PHP'

    private function isValidOpenApiRegexFormat(string $value): bool
    {
        $regex = $this->delimitOpenApiPattern($value, unicode: false);
        set_error_handler(static fn(): bool => true);
        try {
            return preg_match($regex, '') !== false;
        } finally {
            restore_error_handler();
        }
    }
PHP,
            'idn-hostname' => <<<'PHP'

    private function isValidOpenApiIdnHostname(string $value): bool
    {
        // RFC 5891: a label must not begin with a combining mark — checked here, because an older
        // symfony/polyfill-intl-idn converts such a label without complaint.
        if (preg_match('/(?:^|[.\x{3002}\x{FF0E}\x{FF61}])\p{M}/u', $value) === 1) {
            return false;
        }
        $ascii = function_exists('idn_to_ascii') ? idn_to_ascii($value, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46) : false;
        return is_string($ascii) && filter_var($ascii, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false;
    }
PHP,
            'base64' => <<<'PHP'

    private function isValidOpenApiBase64(string $value): bool
    {
        if ($value === '') {
            return true;
        }

        $trimmed = preg_replace('/\s+/', '', $value);
        if (!is_string($trimmed) || $trimmed === '' || strlen($trimmed) % 4 !== 0) {
            return false;
        }
        if (preg_match('/[^A-Za-z0-9+\/=]/', $trimmed) === 1) {
            return false;
        }
        $decoded = base64_decode($trimmed, true);
        if ($decoded === false) {
            return false;
        }

        return rtrim(base64_encode($decoded), '=') === rtrim($trimmed, '=');
    }
PHP,
        ];
    }

    /**
     * Every distinct string value a keyword takes anywhere in the constraint tree (list values are
     * flattened, so `type: [string, null]` contributes both). Used to emit only the branches the
     * baked-in constant can actually reach.
     *
     * @param array<string, mixed> $constraints
     * @return array<int, string>
     */
    private function collectSchemaKeywordStrings(array $constraints, string $keyword): array
    {
        $values = [];

        foreach ($constraints as $key => $value) {
            if ($key === $keyword) {
                foreach (is_array($value) ? $value : [$value] as $candidate) {
                    if (is_string($candidate) && $candidate !== '') {
                        $values[$candidate] = true;
                    }
                }
                continue;
            }
            if (is_array($value)) {
                foreach ($this->collectSchemaKeywordStrings($value, $keyword) as $nested) {
                    $values[$nested] = true;
                }
            }
        }

        return array_keys($values);
    }

    /**
     * Whether the keyword ever holds a list — `type: [string, null]` needs the multi-type branch,
     * a plain `type: string` does not.
     *
     * @param array<string, mixed> $constraints
     */
    private function schemaKeywordHasListValue(array $constraints, string $keyword): bool
    {
        foreach ($constraints as $key => $value) {
            if ($key === $keyword && is_array($value)) {
                return true;
            }
            if ($key !== $keyword && is_array($value) && $this->schemaKeywordHasListValue($value, $keyword)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Keys whose value may be a boolean subschema the emitted interpreter has no branch for.
     *
     * `items`, `additionalProperties`, `unevaluatedItems` and `unevaluatedProperties` are deliberately
     * absent: a boolean is their ORDINARY spelling and the interpreter reads it directly. They are
     * recursed into all the same, because a position further down may still hold one.
     */
    private const array INTERPRETER_BOOLEAN_KEYS = [
        'contains',
        'not',
        'propertyNames',
        'if',
        'then',
        'else',
        'contentSchema',
    ];

    /** Recursed into; of their own booleans only `true` is rewritten — see the expansion below. */
    private const array INTERPRETER_RECURSE_ONLY_KEYS = [
        'items',
        'additionalProperties',
        'unevaluatedItems',
        'unevaluatedProperties',
    ];

    /** Keys holding a MAP of subschemas, any of which may be boolean. */
    private const array INTERPRETER_BOOLEAN_MAP_KEYS = [
        'properties',
        'patternProperties',
        'dependentSchemas',
    ];

    /** Keys holding a LIST of subschemas, any of which may be boolean. */
    private const array INTERPRETER_BOOLEAN_LIST_KEYS = [
        'allOf',
        'anyOf',
        'oneOf',
        'prefixItems',
    ];

    /**
     * Rewrites a boolean subschema into the object schema it is shorthand for, for the two modes that
     * read their schema through the interpreter emitted INTO the generated class.
     *
     * The interpreter gates every one of those keys on `is_array()`, so a boolean reaching it did
     * nothing — and until 2.15.38 the constraint filter dropped one before it could even get there.
     * Fixing only the filter changed no verdict at all: the value arrived and the branch still would
     * not look at it. That is the second layer, and it is why this is written here rather than as
     * seven more `elseif (is_bool(...))` arms inside the emitted code — one rewrite at the single
     * point both the emitted CONSTANT and the section flags are derived from.
     *
     * `true` is the empty schema. `false` has no direct spelling as an array, and `not` of the empty
     * schema is exactly it: the inner schema matches the value, so `not` rejects it, whatever it is.
     * The same identity `DtoValidator::expandBooleanSubschemas()` uses.
     *
     * Recursion is by KEY, never over every array: `enum: [true, false]` is a list of VALUES, and a
     * walker that could not tell the difference would rewrite a document's enum members into schemas.
     *
     * @param array<string, mixed> $constraints
     * @return array<string, mixed>
     */
    private function expandBooleanSubschemasForInterpreter(array $constraints): array
    {
        foreach (self::INTERPRETER_BOOLEAN_KEYS as $key) {
            if (!array_key_exists($key, $constraints)) {
                continue;
            }
            $value = $constraints[$key];
            if (is_bool($value)) {
                $constraints[$key] = $value ? [] : ['not' => []];
            } elseif (is_array($value)) {
                $constraints[$key] = $this->expandBooleanSubschemasForInterpreter($value);
            }
        }

        foreach (self::INTERPRETER_RECURSE_ONLY_KEYS as $key) {
            // `false` is read as it is. `true` is not "absent": it EVALUATES every item or extra key,
            // which `unevaluatedItems` / `unevaluatedProperties` read — and only the array arm tracks it.
            if (($constraints[$key] ?? null) === true) {
                $constraints[$key] = [];
            } elseif (is_array($constraints[$key] ?? null)) {
                $constraints[$key] = $this->expandBooleanSubschemasForInterpreter($constraints[$key]);
            }
        }

        foreach ([...self::INTERPRETER_BOOLEAN_MAP_KEYS, ...self::INTERPRETER_BOOLEAN_LIST_KEYS] as $key) {
            if (!is_array($constraints[$key] ?? null)) {
                continue;
            }
            foreach ($constraints[$key] as $name => $subSchema) {
                if (is_bool($subSchema)) {
                    $constraints[$key][$name] = $subSchema ? [] : ['not' => []];
                } elseif (is_array($subSchema)) {
                    $constraints[$key][$name] = $this->expandBooleanSubschemasForInterpreter($subSchema);
                }
            }
        }

        return $constraints;
    }

    /**
     * Whether some schema in the tree carries a discriminator mapping with no `oneOf` beside it — an
     * `anyOf` one, or one whose branches went to a framework attribute — so the check runs on its own.
     * Laravel's dispatched union, an `allOf` of the variants, needs none.
     *
     * @param array<mixed> $constraints
     */
    private function discriminatorStandsWithoutOneOf(array $constraints): bool
    {
        // Laravel's dispatched union (`allOf` of `if`/`then` per value) already says what the mapping does.
        if (
            array_key_exists('x-discriminator-map', $constraints)
            && !array_key_exists('oneOf', $constraints)
            && !array_key_exists('allOf', $constraints)
        ) {
            return true;
        }
        foreach ($constraints as $value) {
            if (is_array($value) && $this->discriminatorStandsWithoutOneOf($value)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $constraints
     */
    private function schemaUsesKeyword(array $constraints, string $keyword): bool
    {
        foreach ($constraints as $key => $value) {
            if ($key === $keyword) {
                return true;
            }
            if (is_array($value) && $this->schemaUsesKeyword($value, $keyword)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<mixed> $value
     */
    private function renderPhpArrayLiteral(array $value, int $indentLevel): string
    {
        if ($value === []) {
            return '[]';
        }

        $indent = str_repeat('    ', $indentLevel);
        $nestedIndent = str_repeat('    ', $indentLevel + 1);
        $isList = array_is_list($value);
        $lines = [];

        foreach ($value as $key => $item) {
            $renderedItem = is_array($item)
                ? $this->renderPhpArrayLiteral($item, $indentLevel + 1)
                : var_export($item, true);

            if ($isList) {
                $lines[] = $nestedIndent . $renderedItem . ',';
                continue;
            }

            $renderedKey = is_int($key) ? (string)$key : var_export($key, true);
            $lines[] = $nestedIndent . $renderedKey . ' => ' . $renderedItem . ',';
        }

        return "[\n" . implode("\n", $lines) . "\n" . $indent . ']';
    }

    /**
     * Whether a `pattern` or a `patternProperties` key anywhere in the constraints names a Unicode
     * property — `\p{…}` or `\P{…}` — and so needs the emitted name table. A literal `\\p{` matches
     * too; that costs one unused method, never a missed translation.
     *
     * @param array<mixed> $constraints
     */
    private function schemaPatternsNameUnicodeProperties(array $constraints): bool
    {
        foreach ($constraints as $keyword => $value) {
            if ($keyword === 'pattern' && is_string($value) && preg_match('/\\\[pP]\{/', $value) === 1) {
                return true;
            }
            if ($keyword === 'patternProperties' && is_array($value)) {
                foreach (array_keys($value) as $key) {
                    if (preg_match('/\\\[pP]\{/', (string)$key) === 1) {
                        return true;
                    }
                }
            }
            if (is_array($value) && $this->schemaPatternsNameUnicodeProperties($value)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The emitted twin of `DtoValidator::unicodePropertyName()`, its General_Category table written
     * out from `DtoServiceSupport::UNICODE_GENERAL_CATEGORIES` so the two cannot drift apart. The generated
     * DTO depends on nothing of this package, hence a copy rather than a call.
     */
    private function renderOpenApiUnicodePropertyNameMethod(): string
    {
        $namesByShortName = [];
        foreach (DtoServiceSupport::UNICODE_GENERAL_CATEGORIES as $name => $shortName) {
            $namesByShortName[$shortName][] = var_export($name, true);
        }
        $arms = '';
        foreach ($namesByShortName as $shortName => $names) {
            $arms .= '            ' . implode(', ', $names) . ' => ' . var_export($shortName, true) . ",\n";
        }

        return <<<PHP

    private function openApiUnicodePropertyName(string \$name): string
    {
        // A General_Category value, alone or after `General_Category=` / `gc=`, by its short name; a
        // script after `Script=` / `sc=` by its bare name, which is how PCRE reads one; anything else
        // as written.
        \$parts = explode('=', \$name, 2);
        if (count(\$parts) === 2 && in_array(\$parts[0], ['Script', 'sc'], true)) {
            return \$parts[1];
        }
        if (count(\$parts) === 2 && !in_array(\$parts[0], ['General_Category', 'gc'], true)) {
            return \$name;
        }
        \$category = \$parts[count(\$parts) - 1];

        return match (\$category) {
{$arms}            default => \$category,
        };
    }
PHP;
    }

    /**
     * Whether PCRE compiles the schema pattern. A native rule is only emitted for one that does: one
     * that does not raised a `preg_match()` warning at validation time — an ErrorException, a 500, in
     * Laravel — so it is left to the interpreter, which reports it as a validation error instead.
     */
    private function patternCompiles(string $pattern): bool
    {
        $regex = DtoServiceSupport::delimitPattern($pattern);

        set_error_handler(static fn(): bool => true);
        try {
            return preg_match($regex, '') !== false;
        } finally {
            restore_error_handler();
        }
    }

    /**
     * What an `allOf` branch EVALUATES, with nothing it asserts: each position it addresses maps to
     * `true`. `additionalProperties: false` and the like are left out — they are assertions.
     */
    private function evaluationShadow(mixed $branch): mixed
    {
        if (!is_array($branch)) {
            return true;
        }

        $shadow = [];
        foreach (['properties', 'patternProperties'] as $mapKey) {
            if (is_array($branch[$mapKey] ?? null)) {
                $shadow[$mapKey] = array_map(static fn(mixed $_schema): bool => true, $branch[$mapKey]);
            }
        }
        foreach (['additionalProperties', 'unevaluatedProperties', 'items', 'unevaluatedItems'] as $singleKey) {
            if (array_key_exists($singleKey, $branch) && $branch[$singleKey] !== false) {
                $shadow[$singleKey] = true;
            }
        }
        if (is_array($branch['prefixItems'] ?? null)) {
            $shadow['prefixItems'] = array_map(static fn(mixed $_schema): bool => true, $branch['prefixItems']);
        }
        if (is_array($branch['allOf'] ?? null)) {
            $shadow['allOf'] = array_map($this->evaluationShadow(...), $branch['allOf']);
        }

        return $shadow === [] ? true : $shadow;
    }

    /**
     * The JSON type a union branch admits, read from the branch as the document wrote it: its own
     * `type`, the first typed `allOf` member, every member of a nested `oneOf`/`anyOf`, or `object`
     * for a branch made of object keywords. Null when nothing says.
     *
     * @param array<mixed> $branch
     * @return string|list<string>|null
     */
    private function interpreterShadowType(array $branch): string|array|null
    {
        $type = $branch['type'] ?? null;
        if (is_string($type)) {
            return $type;
        }
        if (is_array($type)) {
            $typeNames = array_values(array_filter($type, is_string(...)));
            if ($typeNames !== []) {
                return $typeNames;
            }
        }
        foreach (is_array($branch['allOf'] ?? null) ? $branch['allOf'] : [] as $member) {
            $memberType = is_array($member) ? $this->interpreterShadowType($member) : null;
            if ($memberType !== null) {
                return $memberType;
            }
        }
        foreach (['oneOf', 'anyOf'] as $keyword) {
            if (!is_array($branch[$keyword] ?? null) || $branch[$keyword] === []) {
                continue;
            }
            $types = [];
            foreach ($branch[$keyword] as $member) {
                $memberType = is_array($member) ? $this->interpreterShadowType($member) : null;
                if ($memberType === null) {
                    return null;
                }
                $types = [...$types, ...(array)$memberType];
            }

            return array_values(array_unique($types));
        }
        foreach (['properties', 'required', 'additionalProperties', 'patternProperties', 'propertyNames'] as $objectKeyword) {
            if (array_key_exists($objectKeyword, $branch)) {
                return 'object';
            }
        }

        return null;
    }

    /**
     * Whether a `type` names `object` and nothing else beside `null`.
     */
    private function declaresObjectOnly(mixed $type): bool
    {
        $types = is_array($type) ? array_values(array_diff($type, ['null'])) : [$type];

        return $types === ['object'];
    }

    /**
     * Keeps only the Symfony-mode keywords that need the callback path. Supported scalar / count /
     * regex constraints are intentionally removed here so the callback does not duplicate
     * attribute-based violations.
     *
     * `$unmaterializedProperties` names the class properties typed `mixed`: nothing materializes
     * under them, so an `allOf` there has no nested DTO to check it and is the callback's, exactly as
     * it is below a container.
     *
     * `$aroundNestedDtoProperties` names the class properties held as a built class whose schema
     * references that class with keywords beside the reference (`propertiesBesideTheirReferencedClass()`):
     * no attribute and no class checks those, so they are kept whole and marked for the interpreter.
     * `$requiredCheckedOnInput` names, per such property, the `required` names the mode checks on the
     * raw input already (yii3's `yii3UndeclaredRequiredRule()`): the interpreter leaves them out
     * (`withoutRequiredNames()`).
     *
     * @param array<string, mixed> $constraints
     * @param array<string, true> $forceScalarOnProperties
     * @param array<string, true> $unmaterializedProperties
     * @param array<string, true> $aroundNestedDtoProperties
     * @param array<string, list<string>> $requiredCheckedOnInput property name => required names
     * @return array<string, mixed>
     */
    private function filterInterpreterConstraints(
        array $constraints,
        bool $allowScalarKeywords = false,
        array $forceScalarOnProperties = [],
        bool $isPropertySchema = false,
        bool $belowContainer = false,
        array $unmaterializedProperties = [],
        array $aroundNestedDtoProperties = [],
        array $requiredCheckedOnInput = [],
    ): array {
        $constraints = $this->foldScalarAllOfConstraints($constraints);
        $filtered = [];

        foreach ($constraints as $key => $value) {
            switch ($key) {
                case 'properties':
                    if (!is_array($value)) {
                        break;
                    }
                    $filtered[$key] = [];
                    foreach ($value as $name => $schema) {
                        // A BOOLEAN entry is that property's entire schema: `false` admits no value,
                        // `true` constrains nothing. Only the array arm existed, so `false` was
                        // dropped and the property went unchecked.
                        if (is_bool($schema) && is_string($name)) {
                            $filtered[$key][$name] = $schema;

                            continue;
                        }
                        if (is_string($name) && is_array($schema) && array_key_exists($name, $aroundNestedDtoProperties)) {
                            $aroundSchema = $this->filterInterpreterConstraints(
                                constraints: $schema,
                                allowScalarKeywords: true,
                                isPropertySchema: true,
                            );
                            $filtered[$key][$name] = $this->markedAroundANestedDto($this->withoutRequiredNames(
                                schema: $aroundSchema,
                                names: $requiredCheckedOnInput[$name] ?? [],
                            ));

                            continue;
                        }
                        if (is_string($name) && is_array($schema)) {
                            $filtered[$key][$name] = $this->filterInterpreterConstraints(
                                constraints: $schema,
                                allowScalarKeywords: $allowScalarKeywords || array_key_exists($name, $forceScalarOnProperties),
                                isPropertySchema: true,
                                belowContainer: $belowContainer || array_key_exists($name, $unmaterializedProperties),
                            );
                        }
                    }
                    break;
                case 'prefixItems':
                    if (!is_array($value)) {
                        break;
                    }
                    $filtered[$key] = [];
                    foreach ($value as $schema) {
                        // `[]` is the EMPTY schema — the one that accepts everything — so collapsing a
                        // `false` member into it opened the very position the document closed. `true`
                        // really is the empty schema, which is why only `false` needs saying.
                        if (is_bool($schema)) {
                            $filtered[$key][] = $schema === false ? false : [];

                            continue;
                        }
                        $filtered[$key][] = is_array($schema)
                            ? $this->filterInterpreterConstraints(
                                constraints: $schema,
                                allowScalarKeywords: true,
                                belowContainer: true,
                            )
                            : [];
                    }
                    break;
                case 'items':
                    if (is_array($value)) {
                        // Every keyword of an item is the callback's: Symfony mode emits no
                        // `Assert\All` with a bound in it — the callback owns a scalar item's `type`,
                        // and a bound beside it would ask a value of the wrong type about it as well.
                        $nested = $this->filterInterpreterConstraints(
                            constraints: $value,
                            allowScalarKeywords: true,
                            belowContainer: true,
                        );
                        if ($nested !== []) {
                            $filtered[$key] = $nested;
                        }
                    } elseif (is_bool($value)) {
                        // A BOOLEAN subschema, which is what closes a tuple: `prefixItems` names the
                        // members and `items: false` says there are no others. Only the array arm
                        // existed, so `false` fell through and was dropped — the emitted constraints
                        // carried `prefixItems` and nothing else, and both modes that read this filter
                        // accepted a tuple with extra elements while runtime mode rejected it. The
                        // three keys below have had this arm all along, for the same reason.
                        $filtered[$key] = $value;
                    }
                    break;
                case 'additionalProperties':
                case 'unevaluatedProperties':
                case 'unevaluatedItems':
                    if (is_array($value)) {
                        $nested = $this->filterInterpreterConstraints(
                            constraints: $value,
                            allowScalarKeywords: true,
                            belowContainer: true,
                        );
                        if ($nested !== []) {
                            $filtered[$key] = $nested;
                        }
                    } elseif (is_bool($value)) {
                        $filtered[$key] = $value;
                    }
                    break;
                case 'not':
                case 'if':
                case 'then':
                case 'else':
                case 'contains':
                case 'propertyNames':
                case 'contentSchema':
                    if (is_array($value)) {
                        // `belowContainer: true`, and for the same reason the container keys pass it:
                        // nothing materializes under any of these, so an `allOf` here has no class to
                        // check it and must reach the interpreter. Without it the flag was lost at the
                        // first hop and Symfony emitted `{}` for a branch carrying `required` and bounds
                        // — measured against runtime, which kept them, on all four keys.
                        $nested = $this->filterInterpreterConstraints(
                            constraints: $value,
                            allowScalarKeywords: true,
                            belowContainer: true,
                        );
                        if ($nested !== []) {
                            $filtered[$key] = $nested;
                        }
                    } elseif (is_bool($value)) {
                        // The seven keys above are the direct siblings of `items`, which got this arm
                        // in 2.15.36 while they were left behind. A boolean is a legal subschema in
                        // every one of them — `not: true` forbids every value, `then: false` makes a
                        // matched condition fatal — and dropping it left the keyword doing nothing.
                        $filtered[$key] = $value;
                    }
                    break;
                case 'oneOf':
                case 'anyOf':
                case 'allOf':
                    // Property-level anyOf uses AtLeastOneOf; object allOf uses the nested DTO
                    // cascade. Plain allOf fragments that could not be folded retain independent
                    // assertions here. Below a container no attribute or child DTO covers them.
                    // …unless an `unevaluated*` beside it has to know which branches MATCHED: what a
                    // matching branch evaluates counts, and only the interpreter can tell which did.
                    // `AtLeastOneOf` answers the keyword itself, so the branches travel whole for that.
                    if (
                        $key === 'anyOf'
                        && !$allowScalarKeywords
                        && !array_key_exists('unevaluatedProperties', $constraints)
                        && !array_key_exists('unevaluatedItems', $constraints)
                    ) {
                        break;
                    }
                    // A `false` branch is not something a nested DTO can check: it makes the whole `allOf`
                    // unsatisfiable, and the class it would cascade into does not exist — `allOf: [true,
                    // false]` types the property `mixed`. Left to the cascade, the branch was checked by
                    // nothing and every value passed; it goes to the interpreter below like a plain one.
                    $holdsFalse = is_array($value) && in_array(false, $value, true);
                    if ($key === 'allOf' && !$belowContainer && !$holdsFalse && (!is_array($value) || !$this->allOfHasPlainBranches($value))) {
                        // The nested DTO checks these branches, but an `unevaluated*` beside them still
                        // needs what they EVALUATED: keep that shadow, every subschema `true`.
                        if (
                            is_array($value)
                            && (array_key_exists('unevaluatedProperties', $constraints) || array_key_exists('unevaluatedItems', $constraints))
                        ) {
                            $filtered[$key] = array_map($this->evaluationShadow(...), $value);
                        }
                        break;
                    }
                    if (!is_array($value)) {
                        break;
                    }
                    $branches = [];
                    $checkedByClassBranches = [];
                    foreach ($value as $branch) {
                        // A boolean branch is not noise. `oneOf: [true, {type: string}]` refuses every
                        // string — `true` matches it as well, so TWO branches match and `oneOf` wants
                        // exactly one — and dropping the `true` reversed that verdict. In `allOf` a
                        // `false` branch makes the whole keyword unsatisfiable.
                        if (is_bool($branch)) {
                            $branches[] = $branch;

                            continue;
                        }
                        if (!is_array($branch)) {
                            continue;
                        }
                        $nested = $this->filterInterpreterConstraints(
                            constraints: $branch,
                            allowScalarKeywords: true,
                            belowContainer: $belowContainer,
                        );
                        // Symfony: an object branch whose `allOf` was left to the class it hydrates into is
                        // that class's to judge as a whole: `{type: object, allOf: [{required: [hyena]}]}`
                        // kept only `type: object`, matched every object, and a `oneOf` refused each value of
                        // the other branch as matching twice. Judged like the same branch without the `type`.
                        // A scalar branch has no class: its `allOf` is judged where it is kept.
                        $allOfLeftToClass = $key !== 'allOf'
                            && $this->attributeMode === self::ATTRIBUTE_MODE_SYMFONY
                            && ($branch['type'] ?? null) === 'object'
                            && is_array($branch['allOf'] ?? null)
                            && $branch['allOf'] !== []
                            && !array_key_exists('allOf', $nested);
                        if ($nested !== [] && !$allOfLeftToClass) {
                            $branches[] = $nested;
                        } elseif ($key !== 'allOf') {
                            // Filtered to nothing, a `oneOf`/`anyOf` branch is still an alternative: the
                            // class it hydrates into checks it. Dropped, the union shrank to its other
                            // branches and refused the very object this one admits — `oneOf: [{type:
                            // string}, {allOf: [object, object]}]` refused every object. It stays as a
                            // branch nobody here can judge, typed where its type is known.
                            $checkedByClassBranches[] = count($branches);
                            $shadowType = $this->interpreterShadowType($branch);
                            $branches[] = ['x-php-checked-by-class' => true, ...($shadowType === null ? [] : ['type' => $shadowType])];
                        }
                    }
                    // Only a union with a branch the interpreter judges is emitted at all: one made of
                    // undecidable branches alone says nothing, as before.
                    if ($branches !== [] && count($checkedByClassBranches) < count($branches)) {
                        $filtered[$key] = $branches;
                    }
                    break;
                case 'patternProperties':
                case 'dependentSchemas':
                    if (!is_array($value)) {
                        break;
                    }
                    $filtered[$key] = [];
                    foreach ($value as $name => $schema) {
                        // `dependentSchemas: {a: false}` says an object carrying `a` is invalid — the
                        // boolean IS the dependent schema, and skipping it said nothing at all.
                        if (is_bool($schema) && is_string($name)) {
                            $filtered[$key][$name] = $schema;

                            continue;
                        }
                        if (is_string($name) && is_array($schema)) {
                            $nested = $this->filterInterpreterConstraints($schema, allowScalarKeywords: true);
                            if ($nested !== []) {
                                $filtered[$key][$name] = $nested;
                            }
                        }
                    }
                    if ($filtered[$key] === []) {
                        $filtered = array_diff_key($filtered, [$key => true]);
                    }
                    break;
                case 'dependentRequired':
                    $filtered[$key] = $value;
                    break;
                case 'required':
                    // At the CLASS level the constructor enforces it: a required property is a
                    // parameter without a default, so repeating it in the callback would only
                    // double-report. Inside a property's schema nothing does when that schema stayed a
                    // map — an object constraining only its keys never becomes a DTO. Where it did
                    // become one, the emitted `isGeneratedOpenApiDtoObject()` guard skips the value
                    // here and lets the nested class report for itself.
                    if (is_array($value) && ($allowScalarKeywords || $isPropertySchema)) {
                        $filtered[$key] = $value;
                    }
                    break;
                case 'const':
                    $filtered[$key] = $value;
                    break;
                case 'enum':
                    if ($allowScalarKeywords || $this->schemaClassifier->declaresNull($constraints) || $this->enumRequiresJsonEquality($constraints)) {
                        $filtered[$key] = $value;
                    }
                    break;
                case 'type':
                case 'minLength':
                case 'maxLength':
                case 'pattern':
                case 'format':
                case 'contentEncoding':
                case 'contentMediaType':
                case 'minimum':
                case 'maximum':
                case 'exclusiveMinimum':
                case 'exclusiveMaximum':
                case 'multipleOf':
                case 'minItems':
                case 'maxItems':
                    if ($allowScalarKeywords) {
                        $filtered[$key] = $value;
                    }
                    break;
                case 'uniqueItems':
                    $filtered[$key] = $value;
                    break;
                case 'minProperties':
                case 'maxProperties':
                    // On a PROPERTY these two become `#[Assert\Count]`, so the callback must not repeat
                    // them. On the CLASS ITSELF there is no attribute that counts an object's own keys —
                    // `Assert\Count` measures an array-typed value, not the DTO — so dropping them left
                    // the keyword enforced by nothing. Measured 2026-08-31: Symfony was the one mode
                    // accepting an object with too few properties once the other four refused it.
                    if ($allowScalarKeywords || (!$isPropertySchema && !$belowContainer)) {
                        $filtered[$key] = $value;
                    }
                    break;
                case 'nullable':
                    // Not an assertion — permission. Dropping it did not relax anything, it made the
                    // callback REJECT a null the document allows: `items: {nullable: true}` and its
                    // map twin both came back "must be of type string". It belongs with the other
                    // annotations, which survive whatever `allowScalarKeywords` says.
                    $filtered[$key] = $value;
                    break;
                case 'x-php-instanceof':
                case 'x-php-raw-object':
                case 'x-php-checked-by-class':
                case 'x-discriminator-property':
                case 'x-discriminator-php-property':
                case 'x-discriminator-map':
                case 'x-discriminator-branches':
                    $filtered[$key] = $value;
                    break;
            }
        }

        // The key keywords read a value as an OBJECT only where `type` says so: a decoded `{"0": 1}` is
        // the PHP list `[1]`, and without the type the interpreter took it for a JSON array and skipped
        // `additionalProperties` altogether. The attribute that checks the type does not tell it.
        if (!array_key_exists('type', $filtered) && $this->declaresObjectOnly($constraints['type'] ?? null)) {
            foreach (['additionalProperties', 'unevaluatedProperties', 'patternProperties', 'propertyNames'] as $keyKeyword) {
                if (array_key_exists($keyKeyword, $filtered)) {
                    $filtered['type'] = $constraints['type'];

                    break;
                }
            }
        }

        // minContains / maxContains are modifiers of `contains` — the runtime callback reads them
        // but they carry no meaning on their own, so they only survive next to a kept `contains`.
        if (array_key_exists('contains', $filtered)) {
            foreach (['minContains', 'maxContains'] as $containsModifier) {
                // `2.0` is the integer 2 to JSON Schema; dropped as "not an int", the modifier was gone
                // and `contains` fell back to its default of one match.
                $modifier = $constraints[$containsModifier] ?? null;
                if (is_int($modifier) || (is_float($modifier) && floor($modifier) === $modifier)) {
                    $filtered[$containsModifier] = $constraints[$containsModifier];
                }
            }
        }

        if (is_array($filtered['properties'] ?? null)) {
            $hasAdditionalOrUnevaluated = array_key_exists('additionalProperties', $filtered)
                || array_key_exists('unevaluatedProperties', $filtered);
            if (!$hasAdditionalOrUnevaluated) {
                $hasMeaningfulPropertyConstraints = false;
                foreach ($filtered['properties'] as $schema) {
                    if ($schema !== []) {
                        $hasMeaningfulPropertyConstraints = true;
                        break;
                    }
                }
                if (!$hasMeaningfulPropertyConstraints) {
                    $filtered = array_diff_key($filtered, ['properties' => true]);
                }
            }
        }

        // `nullable` rides along, it never keeps a subschema alive on its own: it grants permission,
        // it asserts nothing, and a schema holding only permissions has nothing for the callback to
        // do. Without this the callback was emitted for classes that needed none — measured, the
        // symfony corpus grew five hundred lines of interpreter that would never report anything.
        if ($filtered !== [] && array_diff(array_keys($filtered), self::SYMFONY_ANNOTATION_KEYWORDS) === []) {
            return [];
        }

        return $filtered;
    }

    /**
     * The properties held as a built class whose schema REFERENCES that very class and says more beside
     * the reference: `{allOf: [$ref Coral], required: [bee]}` or `{$ref: Coral, not: {…}}`, typed Coral.
     * What stands beside the reference is the use site's — Coral checks its own schema and never heard
     * of it — so the interpreter judges it against Coral's payload view. A property whose class was
     * written FROM its schema (an inline object, an `allOf` with an inline part) is not one: that class
     * owns every keyword there. Nor is a reference to a union, whose branches are its own.
     *
     * @param array<string, mixed> $classSchema the class schema the constraints are extracted from
     * @param array<int, SchemaProperty> $properties the class's properties, typed as rendered
     * @return array<string, true>
     */
    private function propertiesBesideTheirReferencedClass(array $classSchema, array $properties, string $className): array
    {
        $rawProperties = is_array($classSchema['properties'] ?? null) ? $classSchema['properties'] : [];
        $around = [];
        foreach ($properties as $property) {
            $rawSchema = $rawProperties[$property['openApiName']] ?? null;
            $ref = is_array($rawSchema) ? $this->referenceOrSingleRefAllOf($rawSchema) : null;
            if ($ref === null) {
                continue;
            }
            $referenced = $this->schemaRefToClassName(ref: $ref, currentSourceFile: $this->getSchemaSourceFile($className));
            // A union is no built class: its member is, and the union's own branches are what the
            // enclosing schema judges it by already (`validateOpenApiApplicatorsAroundDto()`).
            if (
                array_key_exists($referenced, $this->dtoSchemas)
                && !$this->rendersAsUnionInterface($referenced)
                && $this->shortClassName(ltrim($property['type'], '?')) === $referenced
            ) {
                $around[$property['openApiName']] = true;
            }
        }

        return $around;
    }

    /**
     * The use-site schema around a built class without the `required` names the mode checks on the
     * raw input already. Those are the names the class does not declare: its payload view
     * (`toOpenApiValidationPayload()`) holds only declared properties, so such a name always looked
     * absent there — `{allOf: [$ref Shape], required: [paw]}`, Shape without `paw`, refused every
     * payload that sent it.
     *
     * @param array<string, mixed> $schema
     * @param list<string> $names
     * @return array<string, mixed>
     */
    private function withoutRequiredNames(array $schema, array $names): array
    {
        if ($names === [] || !is_array($schema['required'] ?? null)) {
            return $schema;
        }
        $required = array_values(array_filter(
            $schema['required'],
            static fn(mixed $name): bool => !in_array($name, $names, true),
        ));
        $kept = [];
        foreach ($schema as $keyword => $value) {
            if ($keyword !== 'required') {
                $kept[$keyword] = $value;
            }
        }

        return $required === [] ? $kept : [...$kept, 'required' => $required];
    }

    /**
     * A use-site schema marked, with every subschema below it, as written around a built class (see
     * `AROUND_NESTED_DTO_MARKER`): a branch that reaches into a nested class — `oneOf: [{properties:
     * {walrus: {properties: {crane: {minimum: 5}}}}}]`, `walrus` a built Fox — is the use site's too, and
     * Fox's own check knows nothing of `crane`'s bound there. A use-site schema holding nothing but its
     * `type` says nothing the built object can fail, so it stays as it was.
     *
     * @param array<mixed> $schema
     * @return array<mixed>
     */
    private function markedAroundANestedDto(array $schema, int $depth = 0): array
    {
        if ($schema === [] || $depth >= 64 || ($depth === 0 && array_diff(array_keys($schema), ['type', 'nullable']) === [])) {
            return $schema;
        }
        $marked = [];
        foreach ($schema as $keyword => $value) {
            if (!is_array($value)) {
                $marked[$keyword] = $value;

                continue;
            }
            $marked[$keyword] = match (true) {
                in_array($keyword, ['properties', 'patternProperties', 'dependentSchemas', 'prefixItems', 'oneOf', 'anyOf', 'allOf'], true) => array_map(
                    fn(mixed $child): mixed => is_array($child) ? $this->markedAroundANestedDto(schema: $child, depth: $depth + 1) : $child,
                    $value,
                ),
                in_array($keyword, ['items', 'additionalProperties', 'unevaluatedProperties', 'unevaluatedItems', 'contains', 'not', 'if', 'then', 'else'], true) => $this->markedAroundANestedDto(
                    schema: $value,
                    depth: $depth + 1,
                ),
                default => $value,
            };
        }

        return [...$marked, self::AROUND_NESTED_DTO_MARKER => true];
    }

    /**
     * Whether the emitted interpreter enforces this `format` at all. A custom or unlisted one
     * (`uppercase`, `slug`, …) falls through to the permissive default, exactly as the runtime
     * validator does — so putting it in a constraint map buys nothing but an emitted interpreter.
     */
    private function openApiInterpreterChecksFormat(string $format): bool
    {
        if (in_array($format, self::OPENAPI_NUMERIC_FORMATS, true)) {
            return true;
        }

        $arm = self::OPENAPI_FORMAT_ARMS[$format] ?? null;

        return $arm !== null && $arm[0] !== 'true';
    }
}
