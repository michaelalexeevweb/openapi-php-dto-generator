<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Service;

use BackedEnum;
use DateTimeImmutable;
use DateTimeInterface;
use JsonException;
use LogicException;
use OpenapiPhpDtoGenerator\Contract\DtoValidatorInterface;
use OpenapiPhpDtoGenerator\Contract\GeneratedDtoInterface;
use OpenapiPhpDtoGenerator\Contract\UnsetValue;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionType;
use ReflectionUnionType;
use stdClass;
use Symfony\Component\HttpFoundation\File\File;
use TypeError;

use function abs;
use function array_diff_key;
use function array_filter;
use function array_flip;
use function array_intersect_key;
use function array_is_list;
use function array_key_exists;
use function array_keys;
use function array_map;
use function array_pop;
use function array_push;
use function array_unique;
use function array_values;
use function base64_decode;
use function base64_encode;
use function bin2hex;
use function class_exists;
use function count;
use function ctype_xdigit;
use function explode;
use function filter_var;
use function floor;
use function fmod;
use function function_exists;
use function get_object_vars;
use function gettype;
use function hex2bin;
use function idn_to_ascii;
use function implode;
use function in_array;
use function is_array;
use function is_bool;
use function is_finite;
use function is_float;
use function is_infinite;
use function is_int;
use function is_nan;
use function is_numeric;
use function is_object;
use function is_string;
use function is_subclass_of;
use function json_decode;
use function json_encode;
use function ksort;
use function ltrim;
use function mb_strlen;
use function pack;
use function preg_last_error;
use function preg_match;
use function preg_replace;
use function quoted_printable_decode;
use function restore_error_handler;
use function round;
use function rtrim;
use function serialize;
use function set_error_handler;
use function sprintf;
use function str_contains;
use function str_ends_with;
use function str_repeat;
use function str_replace;
use function str_split;
use function strlen;
use function strrpos;
use function strtolower;
use function substr;
use function trim;
use function var_export;

final class DtoValidator implements DtoValidatorInterface
{
    private const int MAX_VALIDATION_DEPTH = 256;

    /**
     * How a check that `preg_match()` could not finish reads: the subject exhausted the backtrack limit,
     * the recursion limit or the JIT stack. Not a mismatch — the engine gave no answer — so every
     * keyword that turns "has errors" into "did not match" must treat it as unfinished, and a container
     * stops checking its other members once one has hit it: each further item would burn the whole
     * limit again.
     */
    private const string PATTERN_GAVE_UP = 'the regex engine gave up on pattern';

    /** The `preg_last_error()` codes that mean "out of resources", not "bad pattern" or "bad input". */
    private const array PREG_RESOURCE_ERRORS = [PREG_BACKTRACK_LIMIT_ERROR, PREG_RECURSION_LIMIT_ERROR, PREG_JIT_STACKLIMIT_ERROR];

    /**
     * Delimited schema patterns, by pattern. Only patterns the DOCUMENT wrote come through here —
     * a finite set per process — never a value being validated, so the cache cannot grow with traffic.
     *
     * @var array<string, string>
     */
    private static array $schemaRegexCache = [];

    /**
     * Every check of the running validation that could not be finished, by the message that reports
     * it — mapped to whether the regex engine gave up (the other kinds: the depth limit, an equality
     * walk past its limits, invalid UTF-8 the match never ran on). Recorded where the check fails, and
     * the only thing {@see incompleteVerdict()} and {@see engineGaveUp()} consult: they used to search
     * the message TEXT for the phrase, and a message carries the member names the request chose, so a
     * map key spelling the phrase turned an ordinary mismatch into a give-up and stopped an `anyOf`
     * before the sibling that matched. A request cannot write into this map.
     *
     * @var array<string, bool>
     */
    private array $unfinishedChecks = [];

    /**
     * Whether an empty PHP array is the JSON array `[]` — see {@see readingEmptyArraysAsJsonArrays()}.
     */
    private bool $emptyArrayIsJsonArray = false;

    /**
     * The non-empty list a union with an `array` member is judging, while its other branches run — see
     * {@see validateUnionBranches()}. Null outside one.
     *
     * @var list<mixed>|null
     */
    private ?array $listOfTheArrayMember = null;

    /**
     * @var array<string, array{required: list<string>, nullable: list<string>, properties: array<string, array<string, mixed>>, object: array<string, mixed>, classes: array<string, array{class: class-string, container: string|null}>}|null>
     */
    private array $rawObjectRulesCache = [];

    /**
     * The rules each generated class holds for its own properties, by wire name — see
     * {@see ownPropertyRulesOf()}.
     *
     * @var array<string, array<string, array<string, mixed>>>
     */
    private array $ownPropertyRulesCache = [];

    /**
     * This validator for values whose JSON objects are still `stdClass`, so that an empty PHP array
     * can only have been `[]`: it no longer satisfies `type: object`, and an object keyword
     * (`required`, `minProperties`, …) leaves it alone, as JSON Schema says of any array. Where `type`
     * pins `object` it is still the empty object a hydrated map holds.
     *
     * The default reads an empty array as `{}`, because a caller that decoded the payload
     * associatively hands `{}` over exactly that way. {@see DtoDeserializer} asks for this reading
     * only for a body it decoded itself.
     */
    public function readingEmptyArraysAsJsonArrays(): self
    {
        $reading = clone $this;
        $reading->emptyArrayIsJsonArray = true;

        return $reading;
    }

    /**
     * @param array<string, mixed> $constraints
     * @return array<string>
     */
    public function validate(string $subject, mixed $value, array $constraints): array
    {
        return $this->validateReportingEngine(subject: $subject, value: $value, constraints: $constraints)['errors'];
    }

    /**
     * {@see validate()}, and whether the regex engine gave up on a check that is among the errors.
     * {@see DtoDeserializer} stops a list walk on that, as a container here does: the request is
     * refused either way, and each further member would burn the whole backtrack limit again. A flag
     * rather than the message, because the message carries the member names the request chose.
     *
     * @param array<string, mixed> $constraints
     * @return array{errors: array<string>, engineGaveUp: bool}
     */
    public function validateReportingEngine(string $subject, mixed $value, array $constraints): array
    {
        // Saved and restored, not cleared: a validation that runs inside another one must leave the
        // outer one's record as it found it.
        $outerChecks = $this->unfinishedChecks;
        $this->unfinishedChecks = [];
        try {
            $errors = $this->validateConstraints($subject, $value, $constraints, 0);
            $engineGaveUp = $this->engineGaveUp($errors);
        } finally {
            $this->unfinishedChecks = $outerChecks;
        }

        // The one exit: every message this class writes is finalised here rather than at the eighty
        // places that build one. `$subject` is passed on so a message that OPENS with it keeps the
        // name as its owner spelled it — see `finalizeMessages()`.
        return [
            'errors' => DtoServiceSupport::finalizeMessages(messages: $errors, subject: $subject),
            'engineGaveUp' => $engineGaveUp,
        ];
    }

    /**
     * {@see delimitPattern()} for a `pattern` the document wrote, translated once per process.
     */
    private static function schemaRegex(string $pattern): string
    {
        return self::$schemaRegexCache[$pattern] ??= DtoServiceSupport::delimitPattern($pattern);
    }

    /**
     * Keywords whose meaning depends on a neighbour in the same schema: one is never judged without
     * the others (see `withoutRulesHeldBy()`).
     */
    private const array INTERDEPENDENT_KEYWORDS = [
        ['items', 'prefixItems', 'additionalItems'],
        ['contains', 'minContains', 'maxContains'],
        ['if', 'then', 'else'],
        ['properties', 'additionalProperties', 'patternProperties'],
        ['minimum', 'exclusiveMinimum'],
        ['maximum', 'exclusiveMaximum'],
        ['contentEncoding', 'contentMediaType', 'contentSchema'],
    ];

    /**
     * Keys whose value is a SUBSCHEMA, and may therefore be the boolean form of one — mapped to
     * whether that value is ONE subschema (false) or a map or list of them (true).
     *
     * JSON Schema lets `true` and `false` stand where an object schema stands: `true` accepts every
     * value, `false` accepts none. `additionalProperties` and `unevaluated*` already read the boolean
     * directly — for them it is the ordinary spelling — so they are deliberately absent here.
     *
     * One map rather than three lists because it is probed on every level of every validation: a
     * single `array_intersect_key()` against it tells an ordinary leaf schema — `type` plus a bound or
     * two — that there is nothing to rewrite, where fifteen key probes used to.
     */
    private const array SUBSCHEMA_KEYS_HOLDING_A_GROUP = [
        'items' => false,
        'contains' => false,
        'not' => false,
        'propertyNames' => false,
        'if' => false,
        'then' => false,
        'else' => false,
        'contentSchema' => false,
        'properties' => true,
        'patternProperties' => true,
        'dependentSchemas' => true,
        'allOf' => true,
        'anyOf' => true,
        'oneOf' => true,
        'prefixItems' => true,
    ];

    /**
     * Rewrites boolean subschemas into the object schemas they are shorthand for.
     *
     * `true` is the empty schema — it constrains nothing — and `false` is its opposite, which nothing
     * satisfies. That second one has no direct spelling as an array, but `not` of the empty schema is
     * exactly it: the inner schema accepts the value, so `not` rejects it, whatever the value is.
     *
     * Doing it here, at the one entry every level passes through, is what keeps this from becoming
     * ten separate fixes: the boolean was previously dropped by every reader that tested
     * `is_array()` first, so `items: false` did not close a `prefixItems` tuple, `properties: {x:
     * false}` did not forbid `x`, and `anyOf: [false, true]` refused a value the `true` branch
     * accepts. One rewrite, and every reader below sees a shape it already understands.
     *
     * The scan is shallow — recursion brings each nested level back through here — and it rebuilds
     * nothing when the schema holds no boolean subschema, which is the ordinary case.
     *
     * @param array<string, mixed> $constraints
     * @return array<string, mixed>
     */
    private static function expandBooleanSubschemas(array $constraints): array
    {
        foreach (array_intersect_key($constraints, self::SUBSCHEMA_KEYS_HOLDING_A_GROUP) as $key => $subschema) {
            if (!self::SUBSCHEMA_KEYS_HOLDING_A_GROUP[$key]) {
                if (is_bool($subschema)) {
                    $constraints[$key] = self::booleanSchemaAsArray($subschema);
                }
                continue;
            }

            if (!is_array($subschema)) {
                continue;
            }

            foreach ($subschema as $name => $member) {
                if (is_bool($member)) {
                    $constraints[$key][$name] = self::booleanSchemaAsArray($member);
                }
            }
        }

        return $constraints;
    }

    /**
     * @return array<string, mixed>
     */
    private static function booleanSchemaAsArray(bool $schema): array
    {
        return $schema ? [] : ['not' => []];
    }

    /**
     * Whether a subschema asserts nothing but "is that class": `x-php-instanceof` branches, the
     * `oneOf` / `anyOf` / `allOf` the generator spells a union component with, and null branches
     * beside them. A null admitted by `nullable` skips such a subschema, which only judges objects.
     *
     * @param array<array-key, mixed> $constraints
     */
    private function checksOnlyClasses(array $constraints, int $depth = 0): bool
    {
        if ($depth >= self::MAX_VALIDATION_DEPTH) {
            return false;
        }
        $judgesAClass = false;
        foreach ($constraints as $keyword => $value) {
            if ($keyword === 'x-php-instanceof') {
                $judgesAClass = true;
            } elseif (in_array($keyword, ['allOf', 'oneOf', 'anyOf'], true) && is_array($value)) {
                foreach ($value as $branch) {
                    if (!is_array($branch)) {
                        return false;
                    }
                    if ($this->isNullOnlyBranch($branch)) {
                        continue;
                    }
                    if (!$this->checksOnlyClasses($branch, $depth + 1)) {
                        return false;
                    }
                    $judgesAClass = true;
                }
            } elseif (!in_array($keyword, ['nullable', 'x-php-union-members', 'x-php-one-of-members', 'required'], true)) {
                return false;
            }
        }

        return $judgesAClass;
    }

    /**
     * Whether a union branch admits null and nothing else: `{type: "null"}`, `{type: ["null"]}`.
     *
     * @param array<array-key, mixed> $branch
     */
    private function isNullOnlyBranch(array $branch): bool
    {
        return array_keys($branch) === ['type'] && in_array($branch['type'], ['null', ['null']], true);
    }

    /**
     * Whether a `type` admits an object and no array — the one case where a PHP list must be a map.
     */
    private function typePinsObject(mixed $type): bool
    {
        $types = is_string($type) ? [$type] : (is_array($type) ? $type : []);

        return in_array('object', $types, true) && !in_array('array', $types, true);
    }

    /**
     * Recursion depth is threaded as a parameter (not stored on the instance) so a single
     * shared validator is safe under concurrency (Swoole/RoadRunner/FrankenPHP coroutines).
     *
     * @param array<string, mixed> $constraints
     * @return array<string>
     */
    private function validateConstraints(
        string $subject,
        mixed $value,
        array $constraints,
        int $depth,
        ?bool $hasComposition = null,
        bool $propertyRulesOwnedByDto = true,
    ): array {
        // Guard against pathologically nested schemas exhausting the stack.
        if ($depth >= self::MAX_VALIDATION_DEPTH) {
            return [$this->unfinished(sprintf('%s: schema nesting exceeds %d levels', $subject, self::MAX_VALIDATION_DEPTH))];
        }

        if ($constraints === []) {
            return [];
        }

        $constraints = self::expandBooleanSubschemas($constraints);

        // Guard inlined: the helper returns the value untouched for anything that is not a date,
        // and paying a method call per value to learn that is the common case.
        if ($value instanceof DateTimeInterface) {
            $value = $this->normalizeTemporalValueForValidation($value, $constraints);
        }

        $errors = [];

        // `[]` and `{}`, `[1]` and `{"0": 1}` are one PHP array once decoded, and which one a value
        // was can only be said where the wire shape survived. It does where nothing hydrated the
        // value: a JSON object stays the `stdClass` `json_decode()` made of it, so a non-empty PHP
        // LIST there is a JSON array — and the object keywords ignore an array (`maxProperties: 2`
        // accepts `[1, 2, 3]`, `required: [a]` accepts `[1]`). The EMPTY array stays an object: a
        // caller validating an associatively decoded payload hands `{}` over exactly that way, as the
        // emitted interpreter of the other modes reads it too. Where `type` pins `object`, the value is a
        // hydrated map instead — the deserializer refused a non-empty JSON array for it on the way in,
        // and lets `[]` stand for the empty object `json_encode([])` sends — so a list there is an
        // object keyed 0..n-1 and is read as one, by every branch below.
        //
        // Not the list a union kept for its `array` member: the deserializer refused nothing there, so
        // `{type: object}` inside an `allOf` of the other branch read `["zzq"]` as an object and the
        // union accepted what its list member refuses.
        if (
            is_array($value)
            && array_is_list($value)
            && $this->typePinsObject($constraints['type'] ?? null)
            && ($value === [] || $value !== $this->listOfTheArrayMember)
        ) {
            $value = (object)$value;
        }

        // A backed enum case is its value to every string and number keyword, as it already is to
        // `type`: a case passed the string branch of `oneOf: [$ref Tint, {string, pattern}]` as a
        // string, skipped the branch's `pattern`, and matched two branches.
        $scalar = $value instanceof BackedEnum ? $value->value : $value;

        // Computed once: the sections below ask these four times between them.
        $isNumeric = is_int($scalar) || is_float($scalar);
        $isString = is_string($scalar);
        $isArray = is_array($value);

        // Composition keywords, behind one gate. `$hasComposition` lets a caller that already knows
        // the answer skip seven key probes — `validateArray()` computes it ONCE for an item schema
        // it is about to apply N times. Null means "work it out", which is what every other caller
        // passes, so the default path is unchanged.
        $hasComposition ??= array_key_exists('allOf', $constraints)
            || array_key_exists('oneOf', $constraints)
            || array_key_exists('anyOf', $constraints)
            || array_key_exists('enum', $constraints)
            || array_key_exists('const', $constraints)
            || array_key_exists('not', $constraints)
            || array_key_exists('if', $constraints);

        // A null where `nullable: true` admits it is no object a class branch could judge. The 3.0
        // `{allOf: [$ref Shape], nullable: true}` is typed `?Shape`, but its `allOf` branch — Shape's
        // "is Circle" / "is Square" — was handed the null and refused it: the `nullable` beside it lets
        // null past the class and type checks of its own level only.
        $nullAdmitted = $value === null && ($constraints['nullable'] ?? false) === true;

        if ($hasComposition) {
            // allOf: every branch must pass; errors from all failing branches are collected.
            if (array_key_exists('allOf', $constraints) && is_array($constraints['allOf'])) {
                foreach ($constraints['allOf'] as $branch) {
                    if (!is_array($branch) || ($nullAdmitted && $this->checksOnlyClasses($branch))) {
                        continue;
                    }
                    array_push($errors, ...$this->validateConstraints($subject, $value, $branch, $depth + 1, propertyRulesOwnedByDto: $propertyRulesOwnedByDto));
                }
            }

            if (
                array_key_exists('oneOf', $constraints)
                && is_array($constraints['oneOf'])
                && !($nullAdmitted && $this->checksOnlyClasses(['oneOf' => $constraints['oneOf']]))
            ) {
                $errors = [...$errors, ...$this->validateUnionBranches(
                    subject: $subject,
                    value: $value,
                    branches: $constraints['oneOf'],
                    isOneOf: true,
                    depth: $depth,
                )];
            }

            if (
                array_key_exists('anyOf', $constraints)
                && is_array($constraints['anyOf'])
                && !($nullAdmitted && $this->checksOnlyClasses(['anyOf' => $constraints['anyOf']]))
            ) {
                $errors = [...$errors, ...$this->validateUnionBranches(
                    subject: $subject,
                    value: $value,
                    branches: $constraints['anyOf'],
                    isOneOf: false,
                    depth: $depth,
                )];
            }

            // The discriminator picks the variant: a value built as one member while its tag names
            // another — or names none — matched a branch all the same, and passed.
            $discriminatorMap = $constraints['x-discriminator-map'] ?? null;
            $discriminatorProperty = $constraints['x-discriminator-property'] ?? null;
            if (is_array($discriminatorMap) && is_string($discriminatorProperty) && $value instanceof GeneratedDtoInterface) {
                array_push($errors, ...$this->validateDiscriminatorChoice(
                    subject: $subject,
                    value: $value,
                    propertyName: $discriminatorProperty,
                    map: $discriminatorMap,
                ));
            }

            // enum: compare JSON values without coercing strings or booleans.
            if (array_key_exists('enum', $constraints) && is_array($constraints['enum'])) {
                // A backed enum getter returns the enum object; the schema's enum list holds raw
                // scalars. Compare by ->value so a matching backed enum is not falsely rejected.
                $fingerprint = $this->jsonValueFingerprint($value);
                $matches = false;
                if ($fingerprint !== null) {
                    foreach ($constraints['enum'] as $candidate) {
                        if ($fingerprint === $this->jsonValueFingerprint($candidate)) {
                            $matches = true;
                            break;
                        }
                    }
                }
                if ($fingerprint === null) {
                    $errors[] = $this->unfinished("{$subject}: JSON equality traversal exceeds its limits");
                } elseif (!$matches) {
                    $allowed = implode(', ', array_map(
                        callback: static function (mixed $v): string {
                            $json = json_encode($v);
                            return $json !== false ? $json : var_export($v, true);
                        },
                        array: $constraints['enum'],
                    ));
                    $errors[] = "{$subject} must be one of: {$allowed}";
                }
            }

            // const: compare the complete JSON value, including nested containers.
            if (array_key_exists('const', $constraints)) {
                $fingerprint = $this->jsonValueFingerprint($value);
                if ($fingerprint === null) {
                    $errors[] = $this->unfinished("{$subject}: JSON equality traversal exceeds its limits");
                } elseif ($fingerprint !== $this->jsonValueFingerprint($constraints['const'])) {
                    $constJson = json_encode($constraints['const']);
                    $errors[] = sprintf(
                        '%s must equal %s',
                        $subject,
                        $constJson !== false ? $constJson : var_export($constraints['const'], true),
                    );
                }
            }

            // not: value must NOT satisfy the given schema.
            if (array_key_exists('not', $constraints) && is_array($constraints['not'])) {
                // Asked of the DTO's values too, as `if` is below: with its property rules left to the
                // DTO, the emptied `not: {properties: …}` matched every object and refused them all.
                $notErrors = $this->validateConstraints($subject, $value, $constraints['not'], $depth + 1, propertyRulesOwnedByDto: false);
                // A branch that could not be checked to the end did not "fail to match": fail closed.
                $errors = [...$errors, ...$this->incompleteVerdict($notErrors)];
                if ($notErrors === []) {
                    // `not: {}` is how {@see booleanSchemaAsArray()} spells the schema `false`, and a
                    // document that wrote `false` never mentioned `not` — so the sentence must not
                    // either. It reads as the refusal it is: nothing is allowed here.
                    $errors[] = $constraints['not'] === []
                        ? "{$subject} is not allowed by the schema"
                        : "{$subject} must not match the 'not' schema";
                }
            }

            // if/then/else: conditional schema application.
            if (array_key_exists('if', $constraints) && is_array($constraints['if'])) {
                // The condition is asked of the DTO's values as well: with its property rules left to
                // the DTO, `if: {properties: {kind: {const: cat}}}` held for every member, and a
                // discriminated union's `then` of each member applied to all of them.
                $ifErrors = $this->validateConstraints($subject, $value, $constraints['if'], $depth + 1, propertyRulesOwnedByDto: false);
                $incompleteIf = $this->incompleteVerdict($ifErrors);
                if ($incompleteIf !== []) {
                    $errors = [...$errors, ...$incompleteIf];
                } elseif ($ifErrors === []) {
                    if (array_key_exists('then', $constraints) && is_array($constraints['then'])) {
                        $errors = [...$errors, ...$this->validateConstraints($subject, $value, $constraints['then'], $depth + 1, propertyRulesOwnedByDto: false)];
                    }
                } else {
                    if (array_key_exists('else', $constraints) && is_array($constraints['else'])) {
                        $errors = [...$errors, ...$this->validateConstraints($subject, $value, $constraints['else'], $depth + 1, propertyRulesOwnedByDto: false)];
                    }
                }
            }
        }

        // The union branch a `$ref` to a generated class stands for: the value is that class, which
        // checked itself while it was hydrated. A scalar can never be one — that is what keeps the
        // scalar branches beside it honest. `nullable: true` beside it — a nullable `$ref` — lets null
        // in, as it does beside `type`.
        if (
            array_key_exists('x-php-instanceof', $constraints)
            && is_string($constraints['x-php-instanceof'])
            && !($value === null && ($constraints['nullable'] ?? false) === true)
        ) {
            if (!$this->isInstanceOfBranchClass(value: $value, className: $constraints['x-php-instanceof'])) {
                $errors[] = sprintf('%s must be %s', $subject, $this->describeBranchClass($constraints['x-php-instanceof']));
            }
        }

        // type: value must match the declared OpenAPI type.
        if (array_key_exists('type', $constraints) && !($value === null && ($constraints['nullable'] ?? false) === true)) {
            $typeConstraint = $constraints['type'];
            if (is_string($typeConstraint)) {
                if (!$this->matchesOpenApiType(value: $value, type: $typeConstraint)) {
                    // Clarify the common confusion: an associative PHP array is a JSON object,
                    // not a JSON array (list), even though is_array() is true for both.
                    $errors[] = $typeConstraint === 'array' && is_array($value)
                        ? "{$subject} must be a JSON array (list with sequential keys), got an associative array"
                        : "{$subject} must be of type {$typeConstraint}";
                }
            } elseif (is_array($typeConstraint)) {
                // OpenAPI 3.1: type: [string, null] — value must match at least one listed type
                $typeMatched = false;
                foreach ($typeConstraint as $t) {
                    if (is_string($t) && $this->matchesOpenApiType(value: $value, type: $t)) {
                        $typeMatched = true;
                        break;
                    }
                }
                if (!$typeMatched) {
                    $errors[] = sprintf(
                        '%s must be of type %s',
                        $subject,
                        implode('|', array_filter($typeConstraint, 'is_string')),
                    );
                }
            }
        }

        if (
            $isNumeric && (array_key_exists('minimum', $constraints)
                || array_key_exists('maximum', $constraints)
                || array_key_exists('exclusiveMinimum', $constraints)
                || array_key_exists('exclusiveMaximum', $constraints)
                || array_key_exists('multipleOf', $constraints))
        ) {
            // Passed WITHOUT a float cast: an integer beyond 2^53 loses its identity as a float, so
            // `maximum: 9007199254740992` accepted `9007199254740993` — the two are one float. The
            // comparisons below stay exact while both sides are integers.
            $errors = [...$errors, ...$this->validateNumeric(
                subject: $subject,
                value: $scalar,
                constraints: $constraints,
            )];
        }

        if ($isNumeric && is_string($constraints['format'] ?? null)) {
            $errors = [...$errors, ...$this->validateNumericFormat(subject: $subject, value: $scalar, format: $constraints['format'])];
        }

        if (
            $isString && (array_key_exists('minLength', $constraints)
                || array_key_exists('maxLength', $constraints)
                || array_key_exists('pattern', $constraints)
                || array_key_exists('format', $constraints))
        ) {
            $errors = [...$errors, ...$this->validateString(subject: $subject, value: $scalar, constraints: $constraints)];
        }

        if (
            $isString && (array_key_exists('contentEncoding', $constraints)
                || array_key_exists('contentMediaType', $constraints)
                || array_key_exists('contentSchema', $constraints))
        ) {
            $errors = [...$errors, ...$this->validateContent(subject: $subject, value: $scalar, constraints: $constraints, depth: $depth)];
        }

        // A JSON ARRAY only: the array keywords say nothing about an object (JSON Schema 2020-12 §10.3.1),
        // and a PHP array with keys other than 0..n-1 is one — `items` read `{"a": "x"}` as a list of one
        // item and refused it, where the emitted interpreter (and the specification) accept it.
        if (
            $isArray && array_is_list($value) && (array_key_exists('minItems', $constraints)
                || array_key_exists('maxItems', $constraints)
                || array_key_exists('uniqueItems', $constraints)
                || array_key_exists('items', $constraints)
                || array_key_exists('contains', $constraints)
                || array_key_exists('minContains', $constraints)
                || array_key_exists('maxContains', $constraints)
                || array_key_exists('prefixItems', $constraints)
                || array_key_exists('unevaluatedItems', $constraints))
        ) {
            $errors = [...$errors, ...$this->validateArray(
                subject: $subject,
                value: $value,
                constraints: $constraints,
                depth: $depth,
                propertyRulesOwnedByDto: $propertyRulesOwnedByDto,
            )];
        }

        // The value gate comes FIRST, unlike the keyword probe it guards: the section can only do
        // something for an array or a generated DTO (`generatedDtoPayload()` returns null for
        // anything else), so a scalar paid ten key lookups and a method call to learn nothing.
        if (
            (($isArray && (($value === [] && !$this->emptyArrayIsJsonArray) || !array_is_list($value))) || is_object($value))
                && (array_key_exists('minProperties', $constraints)
                || array_key_exists('maxProperties', $constraints)
                || array_key_exists('properties', $constraints)
                || array_key_exists('additionalProperties', $constraints)
                || array_key_exists('required', $constraints)
                || array_key_exists('dependentRequired', $constraints)
                || array_key_exists('dependentSchemas', $constraints)
                || array_key_exists('patternProperties', $constraints)
                || array_key_exists('propertyNames', $constraints)
                || array_key_exists('unevaluatedProperties', $constraints))
        ) {
            // A generated DTO carries object data too, so cross-field keywords (dependentRequired,
            // dependentSchemas, propertyNames, …) must see its payload instead of being skipped
            // because the value happens to be an object rather than an array.
            $isGeneratedDto = $value instanceof GeneratedDtoInterface && !$value instanceof BackedEnum;
            $objectValue = $this->objectPayloadForConstraints($value);
            if ($objectValue !== null) {
                $errors = [...$errors, ...$this->validateObjectConstraints(
                    subject: $subject,
                    value: $isGeneratedDto ? $this->withUndeclaredKeysNamedBy(payload: $objectValue, dto: $value, constraints: $constraints) : $objectValue,
                    // `properties` is owned by the DTO itself: it validates its own fields against
                    // its own constraints, so re-checking them here would duplicate every message —
                    // but the declared NAMES must stay visible, see the helper. A PLAIN object owns
                    // nothing: it is the `stdClass` `json_decode()` produced two containers down,
                    // where no class was generated, so its `properties` are checked right here or
                    // nowhere at all.
                    // …but only for the constraints the DTO's own schema HOLDS. A conditional branch is
                    // not among them: `then`, `else` and a matching `dependentSchemas` entry are rules the
                    // parent schema applies ON TOP of the class, and the class has never heard of them, so
                    // stripping them here checked nothing at all. Measured: `then: {properties: {code:
                    // {minLength: 7}}}` accepted `"short"` — while `then: {required: [code]}`, which this
                    // helper leaves alone, was enforced all along.
                    constraints: $isGeneratedDto && $propertyRulesOwnedByDto
                        ? $this->withObjectRulesOwnedByTheDto(dto: $value, constraints: $this->withPropertyRulesOwnedByTheDto(dto: $value, constraints: $constraints))
                        : $constraints,
                    depth: $depth,
                    // The keys the DTO was sent but has no property for: a `required` name it does
                    // not declare is met by them, see `DtoServiceSupport::rememberUndeclaredKeysSent()`.
                    undeclaredKeysSent: $isGeneratedDto ? DtoServiceSupport::undeclaredKeysSentTo($value) : [],
                    // A rule a union branch or a conditional lays on a NESTED DTO's property is no rule
                    // that DTO owns either: stripped one level down as "the DTO's own", `oneOf: [{properties:
                    // {walrus: {properties: {crane: {minimum: 5}}}}}]` checked nothing below `walrus`.
                    propertyRulesOwnedByDto: $propertyRulesOwnedByDto,
                )];
            }
        }

        if (
            array_key_exists('format', $constraints) && $constraints['format'] === 'binary' && !is_string(
                value: $value,
            ) && !$value instanceof File
        ) {
            $errors[] = "{$subject} expects binary data, got {$this->typeToOpenApi($value)}";
        }

        return $errors;
    }

    /**
     * @param array<string, mixed> $constraints
     */
    private function normalizeTemporalValueForValidation(mixed $value, array $constraints): mixed
    {
        if (!$value instanceof DateTimeInterface) {
            return $value;
        }

        $format = $constraints['format'] ?? null;
        if (!is_string($format)) {
            // A union carries the format on its branches. A date written as ATOM matched no `date`
            // branch, so `oneOf: [{format: date}, {type: 'null'}]` refused every date — and an
            // `allOf: [{format: date}]` refused it the same way.
            // `oneOf: [{allOf: [{format: date}]}]` too: the format may sit any number of levels down.
            $branchFormats = $this->nestedBranchFormats($constraints);

            return array_key_exists('date', $branchFormats) && !array_key_exists('date-time', $branchFormats)
                ? $value->format('Y-m-d')
                : $value->format(DateTimeInterface::ATOM);
        }

        return match ($format) {
            'date' => $value->format('Y-m-d'),
            default => $value->format(DateTimeInterface::ATOM),
        };
    }

    /**
     * Every `format` the `allOf` / `oneOf` / `anyOf` members of a schema carry, at any depth.
     *
     * @param array<mixed> $constraints
     * @return array<string, true>
     */
    private function nestedBranchFormats(array $constraints, int $depth = 0): array
    {
        $formats = [];
        if ($depth > 16) {
            return $formats;
        }
        foreach (['allOf', 'oneOf', 'anyOf'] as $keyword) {
            foreach (is_array($constraints[$keyword] ?? null) ? $constraints[$keyword] : [] as $branch) {
                if (!is_array($branch)) {
                    continue;
                }
                if (is_string($branch['format'] ?? null)) {
                    $formats[$branch['format']] = true;
                }
                $formats += $this->nestedBranchFormats($branch, $depth + 1);
            }
        }

        return $formats;
    }

    /**
     * @param array<int, mixed> $branches
     * @return array<string>
     */
    private function validateUnionBranches(string $subject, mixed $value, array $branches, bool $isOneOf, int $depth): array
    {
        // A non-empty list beside an `array` member is that member's: no other branch reads it as an
        // object keyed 0..n-1 (see validateConstraints()) — not even an object-only one's type gate, which
        // took `[1, 2]` for a map and made `oneOf: [{type: object}, {type: array}]` refuse it twice over.
        if (!$this->isNonEmptyList($value) || !$this->unionHasListMember($branches)) {
            return $this->validateUnionBranchesOf(subject: $subject, value: $value, branches: $branches, isOneOf: $isOneOf, depth: $depth);
        }
        $listBefore = $this->listOfTheArrayMember;
        /** @var list<mixed> $value */
        $this->listOfTheArrayMember = $value;
        try {
            return $this->validateUnionBranchesOf(subject: $subject, value: $value, branches: $branches, isOneOf: $isOneOf, depth: $depth);
        } finally {
            $this->listOfTheArrayMember = $listBefore;
        }
    }

    /**
     * Whether a union branch declares `type: array` — the member a list belongs to.
     *
     * @param array<int, mixed> $branches
     */
    private function unionHasListMember(array $branches): bool
    {
        foreach ($branches as $branch) {
            $type = is_array($branch) ? ($branch['type'] ?? null) : null;
            if ($type === 'array' || (is_array($type) && in_array('array', $type, true))) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<int, mixed> $branches
     * @return array<string>
     */
    private function validateUnionBranchesOf(string $subject, mixed $value, array $branches, bool $isOneOf, int $depth): array
    {
        $validBranches = 0;
        // A class branch is judged on the hydrated value. A payload still raw here — an object-shaped
        // array or a `stdClass` nothing turned into a generated object class — cannot be told from
        // that class, so the branch neither matches nor fails: it is undecided. Every other branch is
        // judged as usual. The whole union used to be skipped instead, so `oneOf: [$ref EnumClass,
        // {type: object, additionalProperties: {type: string}}]` let `{"k": 1}` through.
        $undecidedBranches = 0;
        $nullableBranchAdmitsNull = false;
        $errors = [];
        // Read the way `DtoDeserializer` reads, `[]` is the empty JSON ARRAY: the deserializer builds
        // `{}` into the class and leaves `[]` a list, so a class branch is not undecided about it.
        // Counted as a raw object, `anyOf: [{type: array, minItems: 1}, $ref Circle]` accepted the `[]`
        // its list member refuses. A caller validating an associatively decoded payload keeps the
        // default reading, where `[]` may still be `{}`.
        $emptyListIsNoObject = $value === [] && $this->emptyArrayIsJsonArray;

        foreach ($branches as $branch) {
            if (!is_array($branch)) {
                continue;
            }

            $branchClass = $branch['x-php-instanceof'] ?? null;
            if ($emptyListIsNoObject && is_string($branchClass) && !enum_exists($branchClass)) {
                $errors[] = sprintf('%s must be %s', $subject, $this->describeBranchClass($branchClass));

                continue;
            }

            // OpenAPI 3.0 `nullable: true` lets null into a branch its `type` alone would keep it out
            // of. It says "or null", not "this branch is null", so it never makes null match twice:
            // `nullable` on the property AND on a branch is a common way to write one thing.
            if ($value === null && ($branch['nullable'] ?? false) === true) {
                $nullableBranchAdmitsNull = true;

                continue;
            }

            // Type-gate: a branch whose declared type can't match the value would fail its
            // own type check anyway, so skip it. Branches without a type are always evaluated. The list
            // of the union's `array` member is no object (see validateUnionBranches()).
            if (
                !$this->matchesOpenApiType(value: $value, type: $branch['type'] ?? null)
                || ($this->listOfTheArrayMember === $value && $this->typePinsObject($branch['type'] ?? null))
            ) {
                continue;
            }

            if ($this->rawValueLeavesClassBranchUndecided(value: $value, branch: $branch)) {
                // Undecided only while the class's own rules have nothing against the raw object. A
                // missing `required` name or a property value its rule refuses rules the class out —
                // counted undecided instead, `oneOf: [{required: [hyena]}, $ref Umber]` accepted
                // `{"vole": 7}` against `Umber.vole: string` with no branch matched.
                $classRefusals = $this->rawObjectRefusalsOfClass(
                    subject: $subject,
                    value: $value,
                    className: (string)$branch['x-php-instanceof'],
                    depth: $depth,
                );
                if ($classRefusals === []) {
                    $undecidedBranches++;

                    continue;
                }
                array_push($errors, ...$classRefusals);

                continue;
            }

            // A spelled-out branch judging a built DTO keeps its property rules: the DTO may be the class
            // of a SIBLING branch, and its own validation never heard of this branch's rules. Stripped,
            // `required: [walrus]` alone was left of `{walrus: $ref Coral}`, so a built `{walrus: 7,
            // crane: "c"}` of the other member matched it too and `oneOf` refused a valid payload. The
            // key-counting rules the DTO's class owns stay dropped, as everywhere: the class counted
            // them against the raw body, the built object holds its declared keys alone — unless the
            // body sent keys the class declares none for: then the branch is asked of the object that
            // was SENT, the built one's values with the undeclared ones beside them, and nothing is
            // dropped. Judged on the declared keys alone, `{"lemur": "x"}` built as an open `Amber`
            // matched the integer map beside it too, and `oneOf` refused it twice. A branch naming a
            // class for the value itself is asked of the built object still: the sent one is raw, and
            // a raw object leaves every class undecided.
            $sentObject = $this->namesAClassForTheValue($branch) ? null : $this->sentObjectOf($value);
            if ($sentObject !== null) {
                $branchErrors = $this->validateConstraints(
                    subject: $subject,
                    value: $sentObject,
                    constraints: $branch,
                    depth: $depth + 1,
                    propertyRulesOwnedByDto: false,
                );
            } elseif ($value instanceof GeneratedDtoInterface && !$value instanceof BackedEnum) {
                $branchErrors = $this->validateConstraints(
                    subject: $subject,
                    value: $value,
                    constraints: $this->withObjectRulesOwnedByTheDto(dto: $value, constraints: $branch),
                    depth: $depth + 1,
                    propertyRulesOwnedByDto: false,
                );
            } else {
                $branchErrors = $this->validateConstraints($subject, $value, $branch, $depth + 1);
            }
            // `oneOf` counts matches, and a branch that could not be finished may have been one.
            if ($isOneOf && $this->incompleteVerdict($branchErrors) !== []) {
                return $this->incompleteVerdict($branchErrors);
            }
            // `anyOf` stops at its first match, so a branch that could not be finished is only an
            // answer when no sibling matches — and dropping it there hid the failure from the list
            // walk, which then paid the whole backtrack limit again on every item of a request it
            // went on to accept. A branch the engine gave up on refuses the value, as it does under
            // `oneOf`, `not`, `if` and `contains`, and as the emitted interpreter's throw does. A
            // sibling listed EARLIER that matches still ends the `anyOf` before the pattern runs.
            if (!$isOneOf && $this->engineGaveUp($branchErrors)) {
                return array_values(array: array_filter(
                    array: $branchErrors,
                    callback: fn(string $error): bool => $this->unfinishedChecks[$error] ?? false,
                ));
            }
            if ($branchErrors === []) {
                $validBranches++;
                if (!$isOneOf) {
                    return [];
                }
                continue;
            }

            array_push($errors, ...$branchErrors);
        }

        if ($validBranches === 0 && $nullableBranchAdmitsNull) {
            return [];
        }

        // Only a branch nobody can judge is left: the value may be that class, as it always could.
        // Beside exactly one match it is not counted against `oneOf` either — it may not be one.
        if ($undecidedBranches > 0 && $validBranches <= 1) {
            return [];
        }

        if ($isOneOf) {
            if ($validBranches === 1) {
                return [];
            }

            if ($validBranches > 1) {
                return [
                    "{$subject} matches more than one allowed oneOf branch",
                ];
            }
        }

        if ($errors !== []) {
            return array_values(array_unique($errors));
        }

        $kind = $isOneOf ? 'oneOf' : 'anyOf';

        // Every branch was gated out by its type, so there is no branch reason to report. Naming the
        // types the union does accept turns an unactionable sentence into one the caller can act on.
        $expected = $this->describeUnionBranchTypes($branches);

        return [
            $expected === null
                ? "{$subject} does not match any {$kind} branch"
                : sprintf(
                    '%s does not match any %s branch (expected %s, got %s)',
                    $subject,
                    $kind,
                    $expected,
                    $this->describeOpenApiTypeOfValue($value),
                ),
        ];
    }

    /**
     * The member a discriminated union's value was built as, against the one its tag names. The map
     * holds class names as the generator wrote them, relative to the DTO's own namespace.
     *
     * @param array<mixed> $map discriminator value => class name
     * @return list<string>
     */
    private function validateDiscriminatorChoice(string $subject, GeneratedDtoInterface $value, string $propertyName, array $map): array
    {
        $payload = $this->objectPayloadForConstraints($value) ?? [];
        $tag = $payload[$propertyName] ?? null;
        if ($tag instanceof BackedEnum) {
            $tag = $tag->value;
        }
        $mapped = is_string($tag) || is_int($tag) ? ($map[$tag] ?? null) : null;
        if (!is_string($mapped) || $mapped === '') {
            return [sprintf(
                '%s discriminator %s must be one of: %s',
                $subject,
                $propertyName,
                implode(', ', array_map('strval', array_keys($map))),
            )];
        }

        return str_ends_with('\\' . $value::class, '\\' . ltrim($mapped, '\\'))
            ? []
            : [sprintf('%s discriminator %s must match concrete class', $subject, $propertyName)];
    }

    private function isNonEmptyList(mixed $value): bool
    {
        return is_array($value) && $value !== [] && array_is_list($value);
    }

    /**
     * Whether a schema names a generated class for the value it is applied to: at its root, or in a
     * subschema applied to the same value (`allOf`, `anyOf`, `oneOf`, `not`, `if`, `then`, `else`).
     *
     * @param array<array-key, mixed> $schema
     */
    private function namesAClassForTheValue(array $schema, int $depth = 0): bool
    {
        if (array_key_exists('x-php-instanceof', $schema)) {
            return true;
        }
        if ($depth >= self::MAX_VALIDATION_DEPTH) {
            return true;
        }
        foreach (['allOf', 'anyOf', 'oneOf'] as $keyword) {
            foreach (is_array($schema[$keyword] ?? null) ? $schema[$keyword] : [] as $subschema) {
                if (is_array($subschema) && $this->namesAClassForTheValue(schema: $subschema, depth: $depth + 1)) {
                    return true;
                }
            }
        }
        foreach (['not', 'if', 'then', 'else'] as $keyword) {
            $subschema = $schema[$keyword] ?? null;
            if (is_array($subschema) && $this->namesAClassForTheValue(schema: $subschema, depth: $depth + 1)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A generated DTO's payload, plus the keys it was sent but declares no property for that the
     * use-site `properties` name — with their raw values. The class could not hold them, so a rule
     * the use site lays on such a key (`allOf: [$ref: Coral], properties: {zeta: {minimum: 9}}`)
     * had no value to judge and passed whatever was sent.
     *
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $constraints
     * @return array<string, mixed>
     */
    private function withUndeclaredKeysNamedBy(array $payload, object $dto, array $constraints): array
    {
        $named = $constraints['properties'] ?? null;
        if (!is_array($named)) {
            return $payload;
        }
        foreach (DtoServiceSupport::undeclaredKeysSentTo($dto) as $key => $member) {
            $key = (string)$key;
            if (array_key_exists($key, $named) && !array_key_exists($key, $payload)) {
                $payload[$key] = $member;
            }
        }

        return $payload;
    }

    /**
     * A built DTO that was sent keys it declares no property for, as the object the body sent: its
     * payload with those keys and their raw values beside it. Null for any other value, and for a DTO
     * that kept every key it was sent.
     */
    private function sentObjectOf(mixed $value): ?stdClass
    {
        if (!$value instanceof GeneratedDtoInterface || $value instanceof BackedEnum) {
            return null;
        }
        $undeclared = DtoServiceSupport::undeclaredKeysSentTo($value);
        $payload = $undeclared === [] ? null : $this->generatedDtoPayload($value);
        if ($payload === null) {
            return null;
        }
        // Two loops, not a spread: a spread renumbers the integer keys a JSON object may carry.
        $sent = new stdClass();
        foreach ($payload as $key => $member) {
            $sent->{$key} = $member;
        }
        foreach ($undeclared as $key => $member) {
            $sent->{$key} = $member;
        }

        return $sent;
    }

    /**
     * Whether the branch names a generated object class and the value is a raw object nothing hydrated
     * into it: an object-shaped array or a `stdClass`. A backed enum is never undecided — no array is
     * one of its cases — and neither is a non-empty JSON list, which is no object.
     *
     * @param array<mixed> $branch
     */
    private function rawValueLeavesClassBranchUndecided(mixed $value, array $branch): bool
    {
        $className = $branch['x-php-instanceof'] ?? null;

        return is_string($className)
            && $this->isRawObjectFor(value: $value, className: $className);
    }

    /**
     * What a generated class's own rules say against a raw object it was not built from: a `required`
     * name the object lacks, a key its schema-level keywords refuse (`additionalProperties: false`), or a
     * property whose value its rule refuses. Empty when nothing refutes it, which leaves the branch
     * undecided — and always for a class that cannot be judged this way: an abstract one (a variant
     * decides), one with no metadata, or a check that could not be finished.
     *
     * Only what the class states for certain is asked. A `required` property is missing only when its
     * constructor has no default to fill it and it is neither `readOnly` nor `writeOnly`. A `null` value
     * is refused where the property does not admit null — read as the deserializer reads it: the
     * constraints' `nullable` or `null` type when they say, else a required property whose PHP type
     * admits null — and is otherwise passed without its rules, which judge the non-null value. Left to
     * the class, `{"puffin": null}` against a `puffin: string` it requires was no refusal, and a union
     * holding the raw object took it.
     *
     * A property whose PHP type is a generated class — alone, as the items of a list or the values of a
     * map — is judged the same way, one level down: the constraints say nothing about it, its class does.
     *
     * @return list<string>
     */
    private function rawObjectRefusalsOfClass(string $subject, mixed $value, string $className, int $depth): array
    {
        if ($depth >= self::MAX_VALIDATION_DEPTH) {
            return [];
        }
        $payload = $this->objectPayloadForConstraints($value);
        $rules = $this->rawObjectRulesOf($className);
        if ($payload === null || $rules === null) {
            return [];
        }

        $properties = [];
        $nullRefusals = [];
        foreach ($rules['properties'] as $wireName => $propertyRules) {
            $properties[$wireName] = ($payload[$wireName] ?? null) === null ? [] : $propertyRules;
            if (
                array_key_exists($wireName, $payload)
                && $payload[$wireName] === null
                && !in_array($wireName, $rules['nullable'], true)
            ) {
                $nullRefusals[] = sprintf('%s.%s must not be null', $subject, $wireName);
            }
        }
        $refusals = [...$nullRefusals, ...$this->validateConstraints(
            subject: $subject,
            value: $value,
            constraints: [...$rules['object'], 'required' => $rules['required'], 'properties' => $properties],
            depth: $depth + 1,
        )];
        foreach ($rules['classes'] as $wireName => $typed) {
            $member = $payload[$wireName] ?? null;
            if ($member === null) {
                continue;
            }
            $memberSubject = sprintf('%s.%s', $subject, $wireName);
            if ($typed['container'] === null) {
                $members = [$memberSubject => $member];
            } elseif (
                ($typed['container'] === 'items' && is_array($member) && array_is_list($member))
                || ($typed['container'] === 'additionalProperties' && (is_array($member) || $member instanceof stdClass))
            ) {
                // Any other shape is the constraints' `type` to refuse.
                $members = [];
                foreach ((array)$member as $key => $item) {
                    $members[sprintf('%s[%s]', $memberSubject, $key)] = $item;
                }
            } else {
                continue;
            }
            foreach ($members as $itemSubject => $item) {
                $refusals = [...$refusals, ...$this->rawMemberRefusals(
                    subject: $itemSubject,
                    value: $item,
                    className: $typed['class'],
                    depth: $depth + 1,
                )];
            }
        }

        return $this->incompleteVerdict($refusals) === [] ? array_values(array_unique($refusals)) : [];
    }

    /**
     * A value a property typed with a generated class holds raw: an object that class's rules refuse, or
     * no object at all. Null is left to the property's own nullability, and a class that cannot be judged
     * from its metadata refuses nothing.
     *
     * @param class-string $className
     * @return list<string>
     */
    private function rawMemberRefusals(string $subject, mixed $value, string $className, int $depth): array
    {
        if ($value === null || $this->rawObjectRulesOf($className) === null) {
            return [];
        }
        if (!$this->isRawObjectFor(value: $value, className: $className)) {
            return [sprintf('%s must be an object', $subject)];
        }

        return $this->rawObjectRefusalsOfClass(subject: $subject, value: $value, className: $className, depth: $depth);
    }

    /**
     * The `required` wire names, the wire names that admit null and the per-property rules of a generated
     * class, read off its static metadata, or null when the class cannot be judged from them. See
     * {@see rawObjectRefusalsOfClass()}.
     *
     * @return array{required: list<string>, nullable: list<string>, properties: array<string, array<string, mixed>>, object: array<string, mixed>, classes: array<string, array{class: class-string, container: string|null}>}|null
     */
    private function rawObjectRulesOf(string $className): ?array
    {
        if (array_key_exists($className, $this->rawObjectRulesCache)) {
            return $this->rawObjectRulesCache[$className];
        }
        if (!class_exists($className) || !is_subclass_of($className, GeneratedDtoInterface::class)) {
            return $this->rawObjectRulesCache[$className] = null;
        }
        $reflection = new ReflectionClass($className);
        if ($reflection->isAbstract()) {
            return $this->rawObjectRulesCache[$className] = null;
        }

        $defaults = [];
        $phpAllowsNull = [];
        $phpClasses = [];
        foreach ($reflection->getConstructor()?->getParameters() ?? [] as $parameter) {
            $defaults[$parameter->getName()] = $parameter->isDefaultValueAvailable();
            $phpAllowsNull[$parameter->getName()] = $parameter->getType()?->allowsNull() ?? true;
            $phpClasses[$parameter->getName()] = $this->soleTypeOf($parameter->getType());
        }

        $required = [];
        $nullable = [];
        $properties = [];
        $classes = [];
        foreach ($className::getNormalizationMap() as $propertyName => $entry) {
            $metadata = $entry['metadata'];
            $wireName = $metadata['openApiName'] ?? null;
            if (!is_string($wireName) || in_array($metadata['in'] ?? null, DtoServiceSupport::PARAMETER_LOCATIONS, true)) {
                continue;
            }
            $constraints = $metadata['constraints'] ?? [];
            $properties[$wireName] = is_array($constraints) ? $constraints : [];
            // The rules the property's TYPE owns, which its constraints leave out: an `enum` moved into
            // a backed enum, a nested class, a list or map of either. Left out, a raw object breaking
            // them still "matched" the class, and a union beside it took the object or refused it twice.
            [$typeName, $container] = $this->typeOwningRulesOf(
                soleType: $phpClasses[$propertyName] ?? null,
                arrayItemType: $metadata['arrayItemType'] ?? null,
                declaringClass: $reflection,
            );
            if ($typeName !== null && is_subclass_of($typeName, BackedEnum::class)) {
                $properties[$wireName] = $this->withEnumOf(rules: $properties[$wireName], enumClass: $typeName, container: $container);
            } elseif ($typeName !== null && is_subclass_of($typeName, GeneratedDtoInterface::class)) {
                $classes[$wireName] = ['class' => $typeName, 'container' => $container];
            }
            // As the deserializer reads it: the constraints when they say, else a required property
            // whose PHP type admits null (the map's `nullable` where no constructor parameter is it).
            // A `readOnly` one is not the request's to send, and its null is left alone, as its absence is.
            $typeAllowsNull = $phpAllowsNull[$propertyName] ?? $entry['nullable'];
            if (
                ($metadata['readOnly'] ?? false) === true
                || ($typeAllowsNull && (DtoServiceSupport::constraintsAdmitNull($properties[$wireName]) ?? (($metadata['required'] ?? true) !== false)))
            ) {
                $nullable[] = $wireName;
            }
            if (
                ($metadata['required'] ?? false) === true
                && ($metadata['readOnly'] ?? false) !== true
                && ($metadata['writeOnly'] ?? false) !== true
                && ($defaults[$propertyName] ?? true) === false
            ) {
                $required[] = $wireName;
            }
        }

        // The names the class requires without declaring them (`getObjectConstraints()`): the raw
        // object is the one place such a name can be.
        $objectMethod = [$className, 'getObjectConstraints'];
        $objectConstraints = is_callable($objectMethod) ? $objectMethod() : [];
        $undeclared = is_array($objectConstraints) ? ($objectConstraints['required'] ?? []) : [];
        foreach (is_array($undeclared) ? $undeclared : [] as $name) {
            if (is_string($name)) {
                $required[] = $name;
            }
        }
        // And the rest of its schema-level keywords — `additionalProperties: false` above all: a raw
        // object carrying a key the closed class refuses is not that class. Left out, `oneOf: [$ref
        // Closed, {required: [llama]}]` took `{"stray": "x"}` as the undecided class branch and let it in.
        $object = [];
        foreach (is_array($objectConstraints) ? $objectConstraints : [] as $keyword => $rule) {
            if (is_string($keyword) && !in_array($keyword, ['required', 'properties'], true)) {
                $object[$keyword] = $rule;
            }
        }

        return $this->rawObjectRulesCache[$className] = [
            'required' => $required,
            'nullable' => $nullable,
            'properties' => $properties,
            'object' => $object,
            'classes' => $classes,
        ];
    }

    /**
     * The one class or `array` a constructor parameter's type names beside the `UnsetValue` sentinel and
     * null, or null when it names none or more than one.
     */
    private function soleTypeOf(?ReflectionType $type): ?string
    {
        $named = match (true) {
            $type instanceof ReflectionNamedType => [$type],
            $type instanceof ReflectionUnionType => $type->getTypes(),
            default => [],
        };
        $names = [];
        foreach ($named as $member) {
            $name = $member instanceof ReflectionNamedType ? $member->getName() : null;
            if ($name === null || in_array($name, ['null', UnsetValue::class], true)) {
                continue;
            }
            $names[] = $name;
        }

        return count($names) === 1 && ($names[0] === 'array' || class_exists($names[0])) ? $names[0] : null;
    }

    /**
     * The class whose rules a property's type owns, and where it sits: `null` for the property itself,
     * `items` for a list, `additionalProperties` for a map. A container's item class is read off the
     * map's `arrayItemType` (`?array<Teal>`, `array<string, Teal>`), a short name resolved in the
     * namespace of the class that declares it.
     *
     * @param ReflectionClass<object> $declaringClass
     * @return array{class-string|null, string|null}
     */
    private function typeOwningRulesOf(?string $soleType, mixed $arrayItemType, ReflectionClass $declaringClass): array
    {
        if ($soleType !== 'array') {
            return [$soleType !== null && class_exists($soleType) ? $soleType : null, null];
        }
        if (
            !is_string($arrayItemType)
            || preg_match('/^\??(?:array|list)<(?:(string|int)\s*,\s*)?(\\\?[A-Za-z_][A-Za-z0-9_\\\]*)>$/', $arrayItemType, $match) !== 1
        ) {
            return [null, null];
        }
        // A short name is the declaring file's own namespace; one it imported from elsewhere is not found
        // there, and is left unjudged.
        $itemType = str_contains($match[2], '\\') ? ltrim($match[2], '\\') : $declaringClass->getNamespaceName() . '\\' . $match[2];
        if (!class_exists($itemType)) {
            return [null, null];
        }

        return [$itemType, $match[1] === '' ? 'items' : 'additionalProperties'];
    }

    /**
     * The rules with the cases of a backed enum as their `enum`: on the value itself, or on the items or
     * values of the container the property is. A rule the document already gave is kept.
     *
     * @param array<string, mixed> $rules
     * @param class-string<BackedEnum> $enumClass
     * @return array<string, mixed>
     */
    private function withEnumOf(array $rules, string $enumClass, ?string $container): array
    {
        $cases = array_map(static fn(BackedEnum $case): int|string => $case->value, $enumClass::cases());
        if ($container === null) {
            return array_key_exists('enum', $rules) ? $rules : [...$rules, 'enum' => $cases];
        }
        $itemRules = $rules[$container] ?? [];
        if (!is_array($itemRules) || array_key_exists('enum', $itemRules)) {
            return $rules;
        }

        return [...$rules, $container => [...$itemRules, 'enum' => $cases]];
    }

    private function isRawObjectFor(mixed $value, string $className): bool
    {
        if (!is_array($value) && !$value instanceof stdClass) {
            return false;
        }
        if ($this->isNonEmptyList($value) || is_subclass_of($className, BackedEnum::class)) {
            return false;
        }

        return !enum_exists($className);
    }

    /**
     * A raw object is not judged: see {@see validateUnionBranches()}. A backed enum is also met as its
     * wire value where nothing hydrated it, and that value is one of its cases or not.
     */
    private function isInstanceOfBranchClass(mixed $value, string $className): bool
    {
        // A non-empty JSON list is never an object nor an enum case, whatever class the branch names:
        // taken for one, a list of lists matched `oneOf: [{$ref: Shape}, {type: array, items: …}]`.
        // Nor is any array an enum case: `[""]` matched `anyOf: [$ref EnumClass, …]`.
        if ($value instanceof $className || $this->isRawObjectFor(value: $value, className: $className)) {
            return true;
        }

        if ((is_int($value) || is_string($value)) && is_subclass_of($className, BackedEnum::class)) {
            try {
                return $className::tryFrom($value) !== null;
            } catch (TypeError) {
                // An int-backed enum asked about a string, or the reverse: not one of its cases.
                return false;
            }
        }

        return false;
    }

    private function describeBranchClass(string $className): string
    {
        $separator = strrpos($className, '\\');

        return $separator === false ? $className : substr($className, $separator + 1);
    }

    /**
     * The types a union declares, in document order and without repeats — `integer or string`. Null when
     * no branch declares one, in which case there is nothing to name.
     *
     * @param array<int, mixed> $branches
     */
    private function describeUnionBranchTypes(array $branches): ?string
    {
        $types = [];
        foreach ($branches as $branch) {
            if (!is_array($branch)) {
                continue;
            }

            /** @var array<int, mixed> $declared */
            $declared = is_array($branch['type'] ?? null) ? $branch['type'] : [$branch['type'] ?? null];
            foreach ($declared as $type) {
                if (is_string($type) && $type !== '' && !in_array($type, $types, true)) {
                    $types[] = $type;
                }
            }
        }

        if ($types === []) {
            return null;
        }

        if (count($types) === 1) {
            return $types[0];
        }

        $last = array_pop($types);

        return implode(', ', $types) . ' or ' . $last;
    }

    /**
     * The value's type as OpenAPI names it, so both halves of the message speak one vocabulary.
     */
    private function describeOpenApiTypeOfValue(mixed $value): string
    {
        return match (true) {
            $value === null => 'null',
            is_bool($value) => 'boolean',
            is_int($value) => 'integer',
            is_float($value) => 'number',
            is_string($value) => 'string',
            is_array($value) => array_is_list($value) ? 'array' : 'object',
            default => 'object',
        };
    }

    private function matchesOpenApiType(mixed $value, mixed $type): bool
    {
        // OpenAPI 3.1: type may be a list (e.g. [string, null]) — match any listed type.
        // An empty list / non-string places no type constraint.
        if (is_array($type)) {
            if ($type === []) {
                return true;
            }

            foreach ($type as $candidate) {
                if (is_string($candidate) && $candidate !== '' && $this->matchesOpenApiType($value, $candidate)) {
                    return true;
                }
            }

            return false;
        }

        if (!is_string($type) || $type === '') {
            return true;
        }

        return match ($type) {
            // JSON Schema 2020-12 §6.1.1: "integer" matches any NUMBER with a zero fractional part, so
            // `42.0` in a payload is an integer. PHP decodes it to a float, which is why the naive
            // `is_int()` rejected a value the spec calls valid.
            // One past PHP's int range is a float as well, and no int holds it — the same reading the
            // generated interpreter makes. `PHP_INT_MAX` compares as the float 2^63.
            'integer' => is_int($value)
                || (is_float($value) && is_finite($value) && floor($value) === $value && abs($value) < PHP_INT_MAX)
                || ($value instanceof BackedEnum && is_int($value->value)),
            // A number past the float range decodes to INF, which no JSON encoder writes back: a
            // property's own check refuses it (DtoDeserializer), a branch or item of a union reaches only here.
            'number' => is_int($value) || (is_float($value) && is_finite($value)) || ($value instanceof BackedEnum && is_int($value->value)),
            'string' => is_string($value) || ($value instanceof BackedEnum && is_string($value->value)),
            'boolean' => is_bool($value),
            'array' => is_array($value) && array_is_list($value),
            // A map (type: object + additionalProperties) is held as a PHP array. When its keys are
            // dense integers (0, 1, 2, …) the array is a list, yet it still represents a JSON object
            // — PHP cannot tell the two apart — so any array satisfies `object`. The wire shape IS
            // checked, where it is still knowable: DtoDeserializer refuses a JSON array for a
            // `type: object` property before it ever becomes a PHP value.
            // An empty array is `[]` and no object where the JSON objects kept their `stdClass`.
            // An enum case or a date the hydrator built from a scalar member is that scalar, not an
            // object: `oneOf: [{type: integer, enum: [-6]}, {type: object}]` must not match `-6` twice.
            // Where the JSON objects kept their `stdClass`, a non-empty LIST is a JSON array as well
            // (see validateConstraints()): `[7]` is no map of numbers beside a list branch.
            'object' => (is_array($value) && !($this->emptyArrayIsJsonArray && array_is_list($value)))
                || (is_object($value) && !$value instanceof BackedEnum && !$value instanceof DateTimeInterface),
            'null' => $value === null,
            default => true,
        };
    }

    /**
     * @param array<string, mixed> $constraints
     * @return array<string>
     */
    private function validateNumeric(string $subject, int|float $value, array $constraints): array
    {
        $errors = [];

        // The RAW bound is kept beside the float one: when it and the value are both integers the
        // comparison is done on integers, which is the only way `9007199254740993` can be told from
        // `9007199254740992`. Error messages preserve integer bounds too.
        $rawMinimum = $constraints['minimum'] ?? null;
        $rawMaximum = $constraints['maximum'] ?? null;
        $minimum = is_int($rawMinimum) ? $rawMinimum : $this->toFloatOrNull($rawMinimum);
        $maximum = is_int($rawMaximum) ? $rawMaximum : $this->toFloatOrNull($rawMaximum);
        $exclusiveMinimum = $constraints['exclusiveMinimum'] ?? null;
        if (is_numeric($exclusiveMinimum)) {
            $minExclusive = is_int($exclusiveMinimum) ? $exclusiveMinimum : (float)$exclusiveMinimum;
            if (!self::isAbove($value, is_int($exclusiveMinimum) ? $exclusiveMinimum : $minExclusive)) {
                $errors[] = "{$subject} must be greater than {$this->stringifyNumber($minExclusive)}";
            }
        }
        if ($minimum !== null) {
            if (($constraints['exclusiveMinimum'] ?? null) === true) {
                if (!self::isAbove($value, is_int($rawMinimum) ? $rawMinimum : $minimum)) {
                    $errors[] = "{$subject} must be greater than {$this->stringifyNumber($minimum)}";
                }
            } elseif (!self::isAtLeast($value, is_int($rawMinimum) ? $rawMinimum : $minimum)) {
                $errors[] = "{$subject} must be greater than or equal to {$this->stringifyNumber($minimum)}";
            }
        }

        $exclusiveMaximum = $constraints['exclusiveMaximum'] ?? null;
        if (is_numeric($exclusiveMaximum)) {
            $maxExclusive = is_int($exclusiveMaximum) ? $exclusiveMaximum : (float)$exclusiveMaximum;
            if (!self::isBelow($value, is_int($exclusiveMaximum) ? $exclusiveMaximum : $maxExclusive)) {
                $errors[] = "{$subject} must be less than {$this->stringifyNumber($maxExclusive)}";
            }
        }
        if ($maximum !== null) {
            if (($constraints['exclusiveMaximum'] ?? null) === true) {
                if (!self::isBelow($value, is_int($rawMaximum) ? $rawMaximum : $maximum)) {
                    $errors[] = "{$subject} must be less than {$this->stringifyNumber($maximum)}";
                }
            } elseif (!self::isAtMost($value, is_int($rawMaximum) ? $rawMaximum : $maximum)) {
                $errors[] = "{$subject} must be less than or equal to {$this->stringifyNumber($maximum)}";
            }
        }

        $rawMultipleOf = $constraints['multipleOf'] ?? null;
        $multipleOf = $this->toFloatOrNull($rawMultipleOf);
        if (is_int($value) && is_int($rawMultipleOf) && $rawMultipleOf > 0) {
            // Two integers: exact. Through floats 9007199254740993 was "not a multiple of 3".
            if ($value % $rawMultipleOf !== 0) {
                $errors[] = "{$subject} must be a multiple of {$rawMultipleOf}";
            }
        } elseif ($multipleOf !== null && $multipleOf > 0.0 && !self::isDecimalMultiple($value, is_int($rawMultipleOf) ? $rawMultipleOf : $multipleOf)) {
            // Not a decimal multiple — but a float COMPUTED in PHP (`3 * 1e-8`) is off by one ulp,
            // so a whole ratio within 1e-9 still counts. Only a NON-ZERO one: a tolerance around zero
            // is what said `1e-12` is a multiple of `0.1`.
            // Only a value that LOOKS computed: 16 or more significant digits in its shortest spelling
            // (`3.0000000000000004E-8`). A JSON number is spelled the way it was sent, and the
            // tolerance accepted `1.0000000001` as a multiple of 1; past 2^53 every ratio is whole.
            $ratio = $value / $multipleOf;
            if (
                round($ratio) === 0.0
                || abs($ratio - round($ratio)) > 1e-9
                || abs($ratio) >= 2 ** 53
                || self::significantDigits((float)$value) < 16
            ) {
                $errors[] = "{$subject} must be a multiple of {$this->stringifyNumber($multipleOf)}";
            }
        }

        return $errors;
    }

    /**
     * Bound comparisons for `validateNumeric()`. Two integers compare as integers — through floats
     * `9007199254740993` equals `9007199254740992` — anything else as floats. Static methods rather
     * than closures: the closures were built four times over for every number validated.
     */
    private static function isAtLeast(int|float $value, int|float $bound): bool
    {
        return is_int($value) && is_int($bound) ? $value >= $bound : (float)$value >= (float)$bound;
    }

    private static function isAtMost(int|float $value, int|float $bound): bool
    {
        return is_int($value) && is_int($bound) ? $value <= $bound : (float)$value <= (float)$bound;
    }

    private static function isAbove(int|float $value, int|float $bound): bool
    {
        return is_int($value) && is_int($bound) ? $value > $bound : (float)$value > (float)$bound;
    }

    private static function isBelow(int|float $value, int|float $bound): bool
    {
        return is_int($value) && is_int($bound) ? $value < $bound : (float)$value < (float)$bound;
    }

    /**
     * Enforces the integer range implied by OpenAPI numeric formats. `int32`/`int64`
     * must hold whole numbers inside their respective signed ranges; a value that
     * overflows int32 (or is fractional) is rejected. `float`/`double` map to PHP's
     * native double and carry no extra bound, so they are accepted as-is.
     *
     * @return array<string>
     */
    private function validateNumericFormat(string $subject, int|float $value, string $format): array
    {
        return match ($format) {
            'int32' => $this->validateIntegerFormat($subject, $value, -2147483648, 2147483647, 'int32'),
            'int64' => $this->validateIntegerFormat($subject, $value, PHP_INT_MIN, PHP_INT_MAX, 'int64'),
            'uint32' => $this->validateIntegerFormat($subject, $value, 0, 4294967295, 'uint32'),
            // 2^64-1 exceeds PHP_INT_MAX, so the upper bound can only be expressed as a float.
            'uint64' => $this->validateIntegerFormat($subject, $value, 0, 18446744073709551615.0, 'uint64'),
            default => [],
        };
    }

    /**
     * @return array<string>
     */
    private function validateIntegerFormat(string $subject, int|float $value, int $min, int|float $max, string $format): array
    {
        $maxLabel = $format === 'uint64' ? '18446744073709551615' : (string)$max;

        if (is_float($value) && (is_nan($value) || is_infinite($value) || floor($value) !== $value)) {
            return ["{$subject} must be an integer ({$format})"];
        }

        // A float can't represent the int64 boundary: (float)PHP_INT_MAX rounds up to 2^63,
        // so `$value > $max` misses an overflowing float. Reject any float at/beyond 2^63.
        if (is_float($value) && $format === 'int64' && $value >= 9223372036854775808.0) {
            return ["{$subject} must be within {$format} range ({$min} to {$maxLabel})"];
        }

        // `uint64` gets no such guard, and that is measured rather than forgotten: its legal maximum
        // `18446744073709551615` and the first illegal value `18446744073709551616` are THE SAME float
        // once `json_decode()` is done, so a guard that refuses the boundary refuses a legal value and
        // one that accepts it lets 2^64 through. Tried both; the boundary float is accepted, because a
        // false rejection of the documented maximum costs live requests while the other direction costs
        // one impossible-in-practice value. A document needing exact 64-bit unsigned range should carry
        // it as `type: string` with a `pattern`, where nothing is rounded.

        if ($value < $min) {
            return ["{$subject} must be within {$format} range ({$min} to {$maxLabel})"];
        }
        if ($value > $max) {
            return ["{$subject} must be within {$format} range ({$min} to {$maxLabel})"];
        }

        return [];
    }

    /**
     * @param array<string, mixed> $constraints
     * @return array<string>
     */
    private function validateString(string $subject, string $value, array $constraints): array
    {
        $errors = [];
        $length = mb_strlen($value);

        if (($minLength = $this->toIntOrNull($constraints['minLength'] ?? null)) !== null && $length < $minLength) {
            $errors[] = "{$subject} length must be at least {$minLength} characters";
        }

        if (($maxLength = $this->toIntOrNull($constraints['maxLength'] ?? null)) !== null && $length > $maxLength) {
            $errors[] = "{$subject} length must be at most {$maxLength} characters";
        }

        // A value already too long is refused, and the length was the cheap question: running a
        // document pattern over it as well let a long value buy a full backtrack-limit burn.
        $tooLong = $maxLength !== null && $length > $maxLength;
        if (!$tooLong && is_string($pattern = $constraints['pattern'] ?? null) && $pattern !== '') {
            $match = $this->matchPattern(pattern: $pattern, subject: $value);

            if ($match === null) {
                // preg_match() fails for a broken schema pattern, for invalid UTF-8 in the subject
                // (the `u` modifier) and for a subject the engine ran out of resources on — blame
                // the right side.
                $errors[] = match (true) {
                    preg_last_error() === PREG_BAD_UTF8_ERROR => $this->unfinished("{$subject} contains invalid UTF-8 characters"),
                    in_array(preg_last_error(), self::PREG_RESOURCE_ERRORS, true) => $this->unfinished(
                        message: sprintf('%s could not be checked: %s %s', $subject, self::PATTERN_GAVE_UP, $pattern),
                        engineGaveUp: true,
                    ),
                    default => "{$subject} has invalid regex pattern in schema: {$pattern}",
                };
            } elseif (!$match) {
                $errors[] = "{$subject} must match pattern {$pattern}";
            }
        }

        $format = $constraints['format'] ?? null;
        if (is_string($format) && !$this->isValidStringFormat(value: $value, format: $format)) {
            $errors[] = "{$subject} must match format {$format}";
        }

        return $errors;
    }

    /**
     * contentEncoding / contentMediaType / contentSchema (JSON Schema 2019-09/2020-12, OpenAPI 3.1).
     * Enforced as assertions on string values: the string must decode under contentEncoding, the
     * decoded bytes must parse as contentMediaType (for JSON media types), and the parsed document
     * must satisfy contentSchema. An unknown encoding / non-JSON media type is accepted leniently
     * (the spec treats these as annotations we cannot assert without a codec/parser).
     *
     * @param array<string, mixed> $constraints
     * @return array<string>
     */
    private function validateContent(string $subject, string $value, array $constraints, int $depth): array
    {
        $decoded = $value;

        $encoding = $constraints['contentEncoding'] ?? null;
        if (is_string($encoding)) {
            $result = $this->decodeContent($value, $encoding);
            if ($result === null) {
                // Bad encoding: cannot proceed to media-type / schema checks.
                return ["{$subject} is not valid {$encoding}-encoded content"];
            }
            $decoded = $result;
        }

        $mediaType = $constraints['contentMediaType'] ?? null;
        if (!is_string($mediaType) || !$this->isJsonMediaType($mediaType)) {
            // No JSON media type to parse against → nothing further to assert.
            return [];
        }

        try {
            // Objects stay stdClass: decoded to arrays, `[]` passed `type: object` and `{}` failed `array`.
            $parsed = json_decode($decoded, false, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return ["{$subject} is not valid {$mediaType} content"];
        }

        $contentSchema = $constraints['contentSchema'] ?? null;
        if (is_array($contentSchema) && $contentSchema !== []) {
            return [
                ...$this->contentShapeErrors(subject: $subject, value: $parsed, schema: $contentSchema, depth: $depth + 1),
                ...$this->validateConstraints($subject, $parsed, $contentSchema, $depth + 1),
            ];
        }

        return [];
    }

    /** How many significant digits the shortest round-trip spelling of a float has. */
    private static function significantDigits(float $value): int
    {
        $mantissa = (string)preg_replace('/[eE].*$/', '', ltrim(var_export($value, true), '-'));

        return strlen(rtrim(ltrim(str_replace('.', '', $mantissa), '0'), '0'));
    }

    /**
     * `multipleOf` as JSON means it: the quotient is a whole number in DECIMAL. A float ratio with a
     * tolerance said `1e-12` is a multiple of `0.1`. Both numbers are read at the shortest decimal
     * spelling that round-trips, scaled to one exponent, and divided as a digit string.
     */
    private static function isDecimalMultiple(int|float $value, int|float $of): bool
    {
        if (!is_finite((float)$value) || !is_finite((float)$of) || $of <= 0) {
            return false;
        }
        [$valueDigits, $valueExponent] = self::decimalParts($value);
        [$ofDigits, $ofExponent] = self::decimalParts($of);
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
    private static function decimalParts(int|float $number): array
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

    /**
     * The errors that say a subschema was NOT checked to the end — the depth limit, an equality walk
     * that could not finish, a pattern PCRE could not run on the value. Where a keyword turns "has errors" into "did not match" (`not`, `if`, a
     * `oneOf` count, `contains`), these must not: an unfinished check is not a verdict.
     *
     * @param array<string> $errors
     * @return array<string>
     */
    private function incompleteVerdict(array $errors): array
    {
        // A pattern that could not run has no verdict either: `not: {pattern}` passed a value the
        // engine gave up on, and `if: {pattern}` sent it to `else`. Invalid UTF-8 in the value is the
        // same kind of failure — the match never ran on it. A pattern PCRE cannot COMPILE is
        // deliberately NOT recorded: that is the document's, the same for every value, and it stays a
        // failed branch (a sibling decides, `not` holds, `if` takes `else`), as it was before run-time
        // failures refused and as the emitted interpreter treats it.
        return array_values(array_filter(
            array: $errors,
            callback: fn(string $error): bool => array_key_exists($error, $this->unfinishedChecks),
        ));
    }

    /**
     * Records `$message` as a check that could not be finished — see {@see $unfinishedChecks} — and
     * returns it, to be reported like any other error.
     */
    private function unfinished(string $message, bool $engineGaveUp = false): string
    {
        // A message already recorded as a give-up stays one.
        $this->unfinishedChecks[$message] = $engineGaveUp || ($this->unfinishedChecks[$message] ?? false);

        return $message;
    }

    /**
     * The one wire-shape question the type check cannot answer: a JSON array where only `object` is
     * allowed. `type: object` accepts any PHP array, because a hydrated map `{}` IS `[]` — but an
     * embedded document is decoded here with its objects as stdClass, so every array in it is a JSON
     * array. Walked along the keywords that address a position; a union branch cannot be decided
     * alone and is left to the ordinary check.
     *
     * @return array<string>
     */
    private function contentShapeErrors(string $subject, mixed $value, mixed $schema, int $depth): array
    {
        if (!is_array($schema) || $depth >= self::MAX_VALIDATION_DEPTH) {
            return [];
        }

        $type = $schema['type'] ?? null;
        $types = is_string($type) ? [$type] : (is_array($type) ? $type : []);
        if (is_array($value) && in_array('object', $types, true) && !in_array('array', $types, true)) {
            return ["{$subject} must be of type " . implode('|', array_filter($types, 'is_string'))];
        }

        $errors = [];
        foreach (is_array($schema['allOf'] ?? null) ? $schema['allOf'] : [] as $branch) {
            $errors = [...$errors, ...$this->contentShapeErrors(subject: $subject, value: $value, schema: $branch, depth: $depth + 1)];
        }

        if ($value instanceof stdClass) {
            $properties = is_array($schema['properties'] ?? null) ? $schema['properties'] : [];
            $extra = is_array($schema['patternProperties'] ?? null) ? null : ($schema['additionalProperties'] ?? null);
            foreach (get_object_vars($value) as $name => $member) {
                $memberSchema = $properties[$name] ?? $extra;
                $errors = [...$errors, ...$this->contentShapeErrors(
                    subject: "{$subject}.{$name}",
                    value: $member,
                    schema: $memberSchema,
                    depth: $depth + 1,
                )];
            }
        } elseif (is_array($value)) {
            $prefix = is_array($schema['prefixItems'] ?? null) ? $schema['prefixItems'] : [];
            foreach ($value as $index => $member) {
                $errors = [...$errors, ...$this->contentShapeErrors(
                    subject: "{$subject}[{$index}]",
                    value: $member,
                    schema: $prefix[$index] ?? $schema['items'] ?? null,
                    depth: $depth + 1,
                )];
            }
        }

        return $errors;
    }

    private function decodeContent(string $value, string $encoding): ?string
    {
        switch (strtolower($encoding)) {
            case 'base64':
                if (!$this->isValidBase64($value)) {
                    return null;
                }
                $decoded = base64_decode($value, true);
                return $decoded === false ? null : $decoded;
            case 'base16':
                if ($value === '') {
                    return '';
                }
                if (strlen($value) % 2 !== 0 || !ctype_xdigit($value)) {
                    return null;
                }
                $decoded = hex2bin($value);
                return $decoded === false ? null : $decoded;
            case 'quoted-printable':
                return quoted_printable_decode($value);
            case '7bit':
            case '8bit':
            case 'binary':
                // Identity transfer encodings: the string is already the content.
                return $value;
            default:
                // Unknown codec (e.g. base32): accept leniently, no decode applied.
                return $value;
        }
    }

    private function isJsonMediaType(string $mediaType): bool
    {
        // application/json and any structured-suffix +json type (application/ld+json, …).
        $normalized = strtolower(trim(explode(';', $mediaType)[0]));
        return $normalized === 'application/json' || str_ends_with($normalized, '+json');
    }

    /**
     * JSON equality: numeric value, unordered object keys, ordered lists, no scalar coercion.
     * A missing fingerprint means traversal could not finish; callers must reject it.
     */
    private function jsonValueFingerprint(mixed $value, int $depth = 0): ?string
    {
        if ($depth >= self::MAX_VALIDATION_DEPTH) {
            return null;
        }
        if ($value instanceof BackedEnum) {
            $value = $value->value;
        }
        if (is_float($value)) {
            if (!is_finite($value)) {
                return serialize($value);
            }
            // The upper bound is exclusive: (float)PHP_INT_MAX is already 2^63.
            if ($value >= PHP_INT_MIN && $value < -(float)PHP_INT_MIN && floor($value) === $value) {
                $value = (int)$value;
            } else {
                // Binary representation stays exact even when serialize_precision is overridden.
                return 'float:' . bin2hex(pack('E', $value));
            }
        }
        // A hydrated date has no public state: through get_object_vars() every date was `{}`, so two
        // distinct dates were equal under uniqueItems.
        if ($value instanceof DateTimeInterface) {
            return 'date-time:' . $value->format('Y-m-d\TH:i:s.uP');
        }
        $isObject = is_object($value) || (is_array($value) && !array_is_list($value));
        if (is_object($value)) {
            $value = $this->generatedDtoPayload($value) ?? get_object_vars($value);
        }
        if (!is_array($value)) {
            return serialize($value);
        }
        if ($isObject) {
            ksort($value, SORT_STRING);
        }
        $members = [];
        foreach ($value as $key => $item) {
            $fingerprint = $this->jsonValueFingerprint($item, $depth + 1);
            if ($fingerprint === null) {
                return null;
            }
            $members[$key] = $fingerprint;
        }

        return ($isObject ? 'object:' : 'array:') . serialize($members);
    }

    /**
     * @param array<array-key, mixed> $value
     * @param array<string, mixed> $constraints
     * @param array<array-key, mixed> $undeclaredKeysSent keys a generated DTO was sent beside its properties
     * @return array<string>
     */
    private function validateObjectConstraints(
        string $subject,
        array $value,
        array $constraints,
        int $depth,
        array $undeclaredKeysSent = [],
        bool $propertyRulesOwnedByDto = true,
    ): array {
        $errors = [];
        // A DTO's undeclared keys were in the body as well: counted on what the object holds alone, a
        // union member built from `{"other": 1}` had no key, and `minProperties: 1` beside the union
        // refused the body that met it.
        $count = count($value) + count(array_diff_key($undeclaredKeysSent, $value));

        if (($minProperties = $this->toIntOrNull($constraints['minProperties'] ?? null)) !== null && $count < $minProperties) {
            $errors[] = "{$subject} must have at least {$minProperties} " . ($minProperties === 1 ? 'property' : 'properties');
        }

        if (($maxProperties = $this->toIntOrNull($constraints['maxProperties'] ?? null)) !== null && $count > $maxProperties) {
            $errors[] = "{$subject} must have at most {$maxProperties} " . ($maxProperties === 1 ? 'property' : 'properties');
        }

        $definedPropertyNames = null;
        if (is_array($constraints['properties'] ?? null)) {
            $definedPropertyNames = [];
            foreach ($constraints['properties'] as $propName => $propSchema) {
                // A name that reads as an integer (`7`) is an int key of the map.
                $propName = (string)$propName;
                if (!is_array($propSchema)) {
                    continue;
                }
                $definedPropertyNames[] = $propName;
                if (!array_key_exists($propName, $value)) {
                    continue;
                }
                array_push(
                    $errors,
                    ...$this->validateConstraints(
                        subject: sprintf('%s.%s', $subject, $propName),
                        value: $value[$propName],
                        constraints: $propSchema,
                        depth: $depth + 1,
                        propertyRulesOwnedByDto: $propertyRulesOwnedByDto,
                    ),
                );
            }
        }

        if (is_array($constraints['required'] ?? null)) {
            foreach ($constraints['required'] as $requiredProp) {
                if (!is_string($requiredProp)) {
                    continue;
                }
                if (!array_key_exists($requiredProp, $value) && !array_key_exists($requiredProp, $undeclaredKeysSent)) {
                    $errors[] = sprintf('%s.%s is required', $subject, $requiredProp);
                }
            }
        }

        // patternProperties: every key matching a pattern is validated against its schema. The keys
        // that matched are remembered, so `additionalProperties` below does not run every pattern over
        // every key a second time.
        $patternMatchedKeys = [];
        if (is_array($constraints['patternProperties'] ?? null)) {
            foreach ($constraints['patternProperties'] as $pattern => $schema) {
                // A name that reads as an integer (`7`) is an int key of the map.
                $pattern = (string)$pattern;
                if (!is_array($schema)) {
                    continue;
                }
                foreach ($value as $key => $itemValue) {
                    $matches = $this->keyMatchesPattern((string)$key, $pattern);
                    if ($matches === null) {
                        // Undecided is not "unmatched": the value would skip the schema the pattern
                        // guards. Refused here, and no further key is tried — each one could cost
                        // the same burn.
                        $errors[] = $this->unfinished(
                            message: sprintf('%s key "%s" could not be checked: %s %s', $subject, (string)$key, self::PATTERN_GAVE_UP, $pattern),
                            engineGaveUp: true,
                        );

                        return $errors;
                    }
                    if (!$matches) {
                        continue;
                    }
                    $patternMatchedKeys[(string)$key] = true;
                    $keyErrors = $this->validateConstraints(
                        subject: sprintf('%s.%s', $subject, (string)$key),
                        value: $itemValue,
                        constraints: $schema,
                        depth: $depth + 1,
                        propertyRulesOwnedByDto: $propertyRulesOwnedByDto,
                    );
                    array_push($errors, ...$keyErrors);
                    if ($this->engineGaveUp($keyErrors)) {
                        return $errors;
                    }
                }
            }
        }

        // propertyNames: every key (as a string) must validate against the schema.
        if (is_array($constraints['propertyNames'] ?? null)) {
            foreach (array_keys($value) as $key) {
                $keyErrors = $this->validateConstraints(
                    subject: sprintf('%s key "%s"', $subject, (string)$key),
                    value: (string)$key,
                    constraints: $constraints['propertyNames'],
                    depth: $depth + 1,
                    propertyRulesOwnedByDto: $propertyRulesOwnedByDto,
                );
                array_push($errors, ...$keyErrors);
                if ($this->engineGaveUp($keyErrors)) {
                    return $errors;
                }
            }
        }

        $additionalProperties = $constraints['additionalProperties'] ?? null;
        // A key is "additional" only if it is neither a declared property nor matched by
        // any patternProperties entry (JSON Schema semantics).
        $isKnownKey = static fn(string $key): bool => array_key_exists($key, $patternMatchedKeys)
            || ($definedPropertyNames !== null && in_array($key, $definedPropertyNames, true));

        if ($additionalProperties === false) {
            // No guard on $definedPropertyNames: a schema with only patternProperties (or
            // a bare additionalProperties:false) must still reject unknown keys.
            foreach (array_keys($value) as $key) {
                if (!$isKnownKey((string)$key)) {
                    $errors[] = "{$subject} has additional property \"{$key}\" which is not allowed";
                }
            }
        } elseif (is_array($additionalProperties)) {
            foreach ($value as $key => $itemValue) {
                if ($isKnownKey((string)$key)) {
                    continue;
                }
                $keyErrors = $this->validateConstraints(
                    subject: sprintf('%s.%s', $subject, (string)$key),
                    value: $itemValue,
                    constraints: $additionalProperties,
                    depth: $depth + 1,
                    propertyRulesOwnedByDto: $propertyRulesOwnedByDto,
                );
                array_push($errors, ...$keyErrors);
                if ($this->engineGaveUp($keyErrors)) {
                    return $errors;
                }
            }
        }

        if (array_key_exists('dependentRequired', $constraints) && is_array($constraints['dependentRequired'])) {
            foreach ($constraints['dependentRequired'] as $ifProp => $deps) {
                // A name that reads as an integer (`7`) is an int key of the map.
                $ifProp = (string)$ifProp;
                if (!is_array($deps) || (!array_key_exists($ifProp, $value) && !array_key_exists($ifProp, $undeclaredKeysSent))) {
                    continue;
                }
                foreach ($deps as $dep) {
                    if (is_string($dep) && !array_key_exists($dep, $value) && !array_key_exists($dep, $undeclaredKeysSent)) {
                        $errors[] = sprintf('%s.%s is required when %s is present', $subject, $dep, $ifProp);
                    }
                }
            }
        }

        if (array_key_exists('dependentSchemas', $constraints) && is_array($constraints['dependentSchemas'])) {
            foreach ($constraints['dependentSchemas'] as $ifProp => $schema) {
                // A name that reads as an integer (`7`) is an int key of the map.
                $ifProp = (string)$ifProp;
                if (!is_array($schema) || !array_key_exists($ifProp, $value)) {
                    continue;
                }
                array_push($errors, ...$this->validateConstraints($subject, $value, $schema, $depth + 1, propertyRulesOwnedByDto: $propertyRulesOwnedByDto));
            }
        }

        // unevaluatedProperties (JSON Schema 2019-09/2020-12): applies to keys not already
        // "evaluated" by this schema's own properties/patternProperties/additionalProperties
        // NOR by any in-place applicator (allOf, passing anyOf/oneOf branches, the applicable
        // if/then/else, matching dependentSchemas). `true` places no constraint.
        if (array_key_exists('unevaluatedProperties', $constraints) && $constraints['unevaluatedProperties'] !== true) {
            $unevaluated = $constraints['unevaluatedProperties'];
            $evaluatedKeys = $this->collectEvaluatedProperties($value, $constraints, $depth);
            foreach ($value as $key => $itemValue) {
                $keyStr = (string)$key;
                if (array_key_exists($keyStr, $evaluatedKeys)) {
                    continue;
                }
                if ($unevaluated === false) {
                    $errors[] = "{$subject} has unevaluated property \"{$keyStr}\" which is not allowed";
                } elseif (is_array($unevaluated) && $unevaluated !== []) {
                    $keyErrors = $this->validateConstraints(
                        subject: sprintf('%s.%s', $subject, $keyStr),
                        value: $itemValue,
                        constraints: $unevaluated,
                        depth: $depth + 1,
                        propertyRulesOwnedByDto: $propertyRulesOwnedByDto,
                    );
                    array_push($errors, ...$keyErrors);
                    if ($this->engineGaveUp($keyErrors)) {
                        return $errors;
                    }
                }
            }
        }

        return $errors;
    }

    /**
     * @param array<mixed> $value
     * @param array<string, mixed> $constraints
     * @return array<string>
     */
    private function validateArray(string $subject, array $value, array $constraints, int $depth, bool $propertyRulesOwnedByDto = true): array
    {
        $errors = [];
        $count = count($value);

        if (($minItems = $this->toIntOrNull($constraints['minItems'] ?? null)) !== null && $count < $minItems) {
            $errors[] = "{$subject} must contain at least {$minItems} items";
        }

        if (($maxItems = $this->toIntOrNull($constraints['maxItems'] ?? null)) !== null && $count > $maxItems) {
            // The array is refused already, and counting was the cheap question: walking every item
            // too let a request ten thousand items long pay a document pattern ten thousand times.
            return ["{$subject} must contain at most {$maxItems} items"];
        }

        if (($constraints['uniqueItems'] ?? false) === true) {
            $seen = [];
            foreach ($value as $item) {
                $fingerprint = $this->jsonValueFingerprint($item);
                if ($fingerprint === null) {
                    $errors[] = $this->unfinished("{$subject}: JSON equality traversal exceeds its limits");
                    break;
                }

                if (array_key_exists($fingerprint, $seen)) {
                    $errors[] = "{$subject} must contain unique items";
                    break;
                }

                $seen[$fingerprint] = true;
            }
        }

        $itemConstraints = $constraints['items'] ?? null;
        // `!== []` is deliberately absent: `{}` decodes to an empty PHP array, and an EMPTY SCHEMA is
        // not an absent one — it matches every value. Treating the two alike meant `items: {}` marked
        // nothing as evaluated, so `unevaluatedItems: false` cut a valid array; `contains: {}` found no
        // match, so `minContains` could not be satisfied; and `additionalProperties: {}` left extra keys
        // unevaluated for `unevaluatedProperties: false` to reject. Measured on all three.
        if (is_array($itemConstraints)) {
            // Per JSON Schema 2020-12, `items` is a suffix validator: when `prefixItems` is
            // also present it applies only to indices ≥ count(prefixItems). The prefix
            // positions are validated by their own `prefixItems` schemas below.
            $prefixCount = (array_key_exists('prefixItems', $constraints) && is_array($constraints['prefixItems']))
                ? count($constraints['prefixItems'])
                : 0;

            // One item schema, applied to every element: whether it uses a composition keyword is a
            // property of the SCHEMA, so it is answered once here instead of on each element. Worth
            // ~18% of a long list, measured; the elements themselves are unchanged.
            $itemsHaveComposition = array_key_exists('allOf', $itemConstraints)
                || array_key_exists('oneOf', $itemConstraints)
                || array_key_exists('anyOf', $itemConstraints)
                || array_key_exists('enum', $itemConstraints)
                || array_key_exists('const', $itemConstraints)
                || array_key_exists('not', $itemConstraints)
                || array_key_exists('if', $itemConstraints);

            // An item schema that says nothing but `type` — a list of ids, a list of names — is the
            // common case, and the full walk paid a dozen key probes and a `sprintf()` per element to
            // learn "is it an integer". An element that passes the type test is done; one that fails,
            // or is an object (a date the walk normalises before testing), still takes the full walk,
            // so the verdict and its wording stay the walk's own.
            $onlyItemType = count($itemConstraints) === 1
                && is_string($itemConstraints['type'] ?? null)
                && $depth + 1 < self::MAX_VALIDATION_DEPTH
                    ? $itemConstraints['type']
                    : null;

            foreach ($value as $index => $itemValue) {
                if (is_int($index) && $index < $prefixCount) {
                    continue;
                }

                if (
                    $onlyItemType !== null
                    && !is_object($itemValue)
                    && $this->matchesOpenApiType(value: $itemValue, type: $onlyItemType)
                ) {
                    continue;
                }

                $itemErrors = $this->validateConstraints(
                    subject: sprintf('%s.%s', $subject, (string)$index),
                    value: $itemValue,
                    constraints: $itemConstraints,
                    depth: $depth + 1,
                    hasComposition: $itemsHaveComposition,
                    propertyRulesOwnedByDto: $propertyRulesOwnedByDto,
                );
                array_push($errors, ...$itemErrors);
                if ($this->engineGaveUp($itemErrors)) {
                    return $errors;
                }
            }
        }

        $containsSchema = $constraints['contains'] ?? null;
        if (is_array($containsSchema)) {
            // Same reasoning as `items` above: one schema, every element, so the question is asked
            // once rather than per element.
            $containsHasComposition = array_key_exists('allOf', $containsSchema)
                || array_key_exists('oneOf', $containsSchema)
                || array_key_exists('anyOf', $containsSchema)
                || array_key_exists('enum', $containsSchema)
                || array_key_exists('const', $containsSchema)
                || array_key_exists('not', $containsSchema)
                || array_key_exists('if', $containsSchema);
            $matchCount = 0;
            $incompleteMatch = [];
            foreach ($value as $index => $itemValue) {
                // Only an unfinished check of these errors is ever reported, and it must say which
                // member it could not finish — `items` names it the same way.
                $itemErrors = $this->validateConstraints(
                    subject: sprintf('%s.%s', $subject, (string)$index),
                    value: $itemValue,
                    constraints: $containsSchema,
                    depth: $depth + 1,
                    hasComposition: $containsHasComposition,
                    propertyRulesOwnedByDto: $propertyRulesOwnedByDto,
                );
                if ($itemErrors === []) {
                    $matchCount++;
                }
                $incompleteMatch = [...$incompleteMatch, ...$this->incompleteVerdict($itemErrors)];
                if ($this->engineGaveUp($itemErrors)) {
                    return [...$errors, ...$incompleteMatch];
                }
            }
            // An item whose match could not be decided makes the count unknown.
            if ($incompleteMatch !== []) {
                $errors = [...$errors, ...array_values(array_unique($incompleteMatch))];
            }

            $minContains = $this->toIntOrNull($constraints['minContains'] ?? null) ?? 1;
            $maxContains = $this->toIntOrNull($constraints['maxContains'] ?? null);

            if ($matchCount < $minContains) {
                $errors[] = "{$subject} must contain at least {$minContains} item(s) matching the 'contains' schema";
            }

            if ($maxContains !== null && $matchCount > $maxContains) {
                $errors[] = "{$subject} must contain at most {$maxContains} item(s) matching the 'contains' schema";
            }
        }

        if (array_key_exists('prefixItems', $constraints) && is_array($constraints['prefixItems'])) {
            foreach ($constraints['prefixItems'] as $index => $itemSchema) {
                if (!is_array($itemSchema) || !array_key_exists($index, $value)) {
                    break;
                }
                array_push(
                    $errors,
                    ...$this->validateConstraints(
                        subject: sprintf('%s.%s', $subject, (string)$index),
                        value: $value[$index],
                        constraints: $itemSchema,
                        depth: $depth + 1,
                        propertyRulesOwnedByDto: $propertyRulesOwnedByDto,
                    ),
                );
            }
        }

        // unevaluatedItems (JSON Schema 2019-09/2020-12): applies to list positions not
        // already "evaluated" by prefixItems/items/contains NOR by an in-place applicator.
        // Only meaningful for JSON arrays (lists); `true` places no constraint.
        if (
            array_key_exists('unevaluatedItems', $constraints)
            && $constraints['unevaluatedItems'] !== true
            && array_is_list($value)
        ) {
            $unevaluated = $constraints['unevaluatedItems'];
            $evaluatedIndices = $this->collectEvaluatedItems($value, $constraints, $depth);
            foreach ($value as $index => $itemValue) {
                if (array_key_exists($index, $evaluatedIndices)) {
                    continue;
                }
                if ($unevaluated === false) {
                    $errors[] = sprintf('%s has an unevaluated item at index %s which is not allowed', $subject, (string)$index);
                } elseif (is_array($unevaluated) && $unevaluated !== []) {
                    $itemErrors = $this->validateConstraints(
                        subject: sprintf('%s.%s', $subject, (string)$index),
                        value: $itemValue,
                        constraints: $unevaluated,
                        depth: $depth + 1,
                        propertyRulesOwnedByDto: $propertyRulesOwnedByDto,
                    );
                    array_push($errors, ...$itemErrors);
                    if ($this->engineGaveUp($itemErrors)) {
                        return $errors;
                    }
                }
            }
        }

        return $errors;
    }

    /**
     * Collects the object keys considered "evaluated" at this schema location — by its own
     * properties/patternProperties/additionalProperties and by every in-place applicator
     * (allOf, passing anyOf/oneOf branches, the applicable if/then/else, matching
     * dependentSchemas) that applies to the same object. Backs `unevaluatedProperties`,
     * which only inspects keys left over after all of these.
     *
     * A branch contributes annotations only when it actually applies (a failing anyOf/oneOf
     * branch, or the non-taken if/then/else arm, is discarded) — mirroring the JSON Schema
     * rule that annotations from unsuccessful subschemas are dropped.
     *
     * @param array<string, mixed> $constraints
     * @return array<string, true>
     */
    private function collectEvaluatedProperties(mixed $value, array $constraints, int $depth, bool $asSubschema = false): array
    {
        if (!is_array($value) || $depth >= self::MAX_VALIDATION_DEPTH) {
            return [];
        }

        // An in-place subschema carrying its own `unevaluatedProperties` (anything but `false`) has evaluated
        // every position that reached it — the ones it did not, it just did. Its annotation belongs to
        // the location above, which read none of it: `allOf: [{unevaluatedProperties: {…}}], unevaluatedProperties: false`
        // refused what the branch had already checked. Not for the location's OWN keyword, which is
        // the one asking.
        if ($asSubschema && array_key_exists('unevaluatedProperties', $constraints) && $constraints['unevaluatedProperties'] !== false) {
            $all = [];
            foreach (array_keys($value) as $key) {
                $all[(string)$key] = true;
            }

            return $all;
        }

        // The annotation walk reads the same subschema keys the validation walk reads, so it needs
        // the same rewrite: `items: true` marks every index evaluated, `false` marks none.
        $constraints = self::expandBooleanSubschemas($constraints);

        $evaluated = [];

        if (is_array($constraints['properties'] ?? null)) {
            foreach (array_keys($constraints['properties']) as $propName) {
                if (is_string($propName) && array_key_exists($propName, $value)) {
                    $evaluated[$propName] = true;
                }
            }
        }

        if (is_array($constraints['patternProperties'] ?? null)) {
            foreach (array_keys($constraints['patternProperties']) as $pattern) {
                if (!is_string($pattern)) {
                    continue;
                }
                foreach (array_keys($value) as $key) {
                    $matches = $this->keyMatchesPattern((string)$key, $pattern);
                    // Undecided marks nothing — an unevaluated key is the closed answer — and stops:
                    // the validation walk has refused this object already.
                    if ($matches === null) {
                        break 2;
                    }
                    if ($matches) {
                        $evaluated[(string)$key] = true;
                    }
                }
            }
        }

        // additionalProperties as a schema (or `true`) evaluates every remaining key.
        $additional = $constraints['additionalProperties'] ?? null;
        if ($additional === true || is_array($additional)) {
            foreach (array_keys($value) as $key) {
                $evaluated[(string)$key] = true;
            }
        }

        if (is_array($constraints['allOf'] ?? null)) {
            foreach ($constraints['allOf'] as $branch) {
                if (is_array($branch)) {
                    $evaluated += $this->collectEvaluatedProperties($value, $branch, $depth + 1, asSubschema: true);
                }
            }
        }

        foreach (['anyOf', 'oneOf'] as $unionKey) {
            if (!is_array($constraints[$unionKey] ?? null)) {
                continue;
            }
            foreach ($constraints[$unionKey] as $branch) {
                if (
                    is_array($branch)
                    && $this->matchesOpenApiType($value, $branch['type'] ?? null)
                    && $this->validateConstraints('', $value, $branch, $depth + 1) === []
                ) {
                    $evaluated += $this->collectEvaluatedProperties($value, $branch, $depth + 1, asSubschema: true);
                }
            }
        }

        if (is_array($constraints['if'] ?? null)) {
            $ifApplies = $this->validateConstraints('', $value, $constraints['if'], $depth + 1) === [];
            if ($ifApplies) {
                $evaluated += $this->collectEvaluatedProperties($value, $constraints['if'], $depth + 1, asSubschema: true);
                if (is_array($constraints['then'] ?? null)) {
                    $evaluated += $this->collectEvaluatedProperties($value, $constraints['then'], $depth + 1, asSubschema: true);
                }
            } elseif (is_array($constraints['else'] ?? null)) {
                $evaluated += $this->collectEvaluatedProperties($value, $constraints['else'], $depth + 1, asSubschema: true);
            }
        }

        if (is_array($constraints['dependentSchemas'] ?? null)) {
            foreach ($constraints['dependentSchemas'] as $ifProp => $schema) {
                // A name that reads as an integer (`7`) is an int key of the map.
                $ifProp = (string)$ifProp;
                if (array_key_exists($ifProp, $value) && is_array($schema)) {
                    $evaluated += $this->collectEvaluatedProperties($value, $schema, $depth + 1, asSubschema: true);
                }
            }
        }

        return $evaluated;
    }

    /**
     * Array counterpart of {@see collectEvaluatedProperties}: collects the list indices
     * considered "evaluated" by prefixItems/items/contains and by in-place applicators.
     * Backs `unevaluatedItems`.
     *
     * @param array<string, mixed> $constraints
     * @return array<int, true>
     */
    private function collectEvaluatedItems(mixed $value, array $constraints, int $depth, bool $asSubschema = false): array
    {
        if (!is_array($value) || $depth >= self::MAX_VALIDATION_DEPTH) {
            return [];
        }

        // An in-place subschema carrying its own `unevaluatedItems` (anything but `false`) has evaluated
        // every position that reached it — the ones it did not, it just did. Its annotation belongs to
        // the location above, which read none of it: `allOf: [{unevaluatedItems: {…}}], unevaluatedItems: false`
        // refused what the branch had already checked. Not for the location's OWN keyword, which is
        // the one asking.
        if ($asSubschema && array_key_exists('unevaluatedItems', $constraints) && $constraints['unevaluatedItems'] !== false) {
            $all = [];
            foreach (array_keys($value) as $key) {
                $all[$key] = true;
            }

            return $all;
        }

        // The annotation walk reads the same subschema keys the validation walk reads, so it needs
        // the same rewrite: `items: true` marks every index evaluated, `false` marks none.
        $constraints = self::expandBooleanSubschemas($constraints);

        $evaluated = [];

        $prefixCount = 0;
        if (is_array($constraints['prefixItems'] ?? null)) {
            $prefixCount = count($constraints['prefixItems']);
            foreach (array_keys($value) as $key) {
                if (is_int($key) && $key < $prefixCount) {
                    $evaluated[$key] = true;
                }
            }
        }

        // `items` (a schema, not `false`) is a suffix validator covering every index at or
        // beyond the prefix length → all such positions are evaluated.
        $items = $constraints['items'] ?? null;
        if (is_array($items)) {
            foreach (array_keys($value) as $key) {
                if (is_int($key) && $key >= $prefixCount) {
                    $evaluated[$key] = true;
                }
            }
        }

        // `contains` evaluates each index whose item matches the contains schema.
        $contains = $constraints['contains'] ?? null;
        if (is_array($contains)) {
            foreach ($value as $key => $itemValue) {
                if (is_int($key) && $this->validateConstraints('', $itemValue, $contains, $depth + 1) === []) {
                    $evaluated[$key] = true;
                }
            }
        }

        if (is_array($constraints['allOf'] ?? null)) {
            foreach ($constraints['allOf'] as $branch) {
                if (is_array($branch)) {
                    $evaluated += $this->collectEvaluatedItems($value, $branch, $depth + 1, asSubschema: true);
                }
            }
        }

        foreach (['anyOf', 'oneOf'] as $unionKey) {
            if (!is_array($constraints[$unionKey] ?? null)) {
                continue;
            }
            foreach ($constraints[$unionKey] as $branch) {
                if (
                    is_array($branch)
                    && $this->matchesOpenApiType($value, $branch['type'] ?? null)
                    && $this->validateConstraints('', $value, $branch, $depth + 1) === []
                ) {
                    $evaluated += $this->collectEvaluatedItems($value, $branch, $depth + 1, asSubschema: true);
                }
            }
        }

        if (is_array($constraints['if'] ?? null)) {
            $ifApplies = $this->validateConstraints('', $value, $constraints['if'], $depth + 1) === [];
            if ($ifApplies) {
                $evaluated += $this->collectEvaluatedItems($value, $constraints['if'], $depth + 1, asSubschema: true);
                if (is_array($constraints['then'] ?? null)) {
                    $evaluated += $this->collectEvaluatedItems($value, $constraints['then'], $depth + 1, asSubschema: true);
                }
            } elseif (is_array($constraints['else'] ?? null)) {
                $evaluated += $this->collectEvaluatedItems($value, $constraints['else'], $depth + 1, asSubschema: true);
            }
        }

        return $evaluated;
    }

    private function isValidStringFormat(string $value, string $format): bool
    {
        return match ($format) {
            'date' => $this->isValidDateFormat(value: $value),
            'date-time', 'datetime' => $this->isValidDateTimeFormat(value: $value),
            'time' => $this->isValidTimeFormat(value: $value),
            'email' => filter_var($value, FILTER_VALIDATE_EMAIL) !== false,
            'idn-email' => $this->isValidIdnEmail(value: $value),
            'uuid' => $this->isValidUuid(value: $value),
            'uri' => $this->isValidUri(value: $value),
            'iri' => $this->isValidIri(value: $value),
            'uri-reference', 'iri-reference' => $this->isValidUriReference(value: $value),
            'uri-template' => $this->isValidUriTemplate(value: $value),
            'duration' => $this->isValidDuration(value: $value),
            'json-pointer' => $this->isValidJsonPointer(value: $value),
            'relative-json-pointer' => $this->isValidRelativeJsonPointer(value: $value),
            'regex' => $this->isValidRegexFormat(value: $value),
            'hostname' => filter_var($value, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false,
            'idn-hostname' => $this->isValidIdnHostname(value: $value),
            'ipv4' => filter_var($value, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false,
            'ipv6' => filter_var($value, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false,
            'byte' => $this->isValidBase64(value: $value),
            'password' => true,
            'binary' => true,
            default => true,
        };
    }

    private function keyMatchesPattern(string $key, string $pattern): ?bool
    {
        $match = $this->matchPattern(pattern: $pattern, subject: $key);
        // A pattern PCRE cannot compile matches no key, as it always has; only a key the engine ran
        // out of resources on is left undecided. That one used to read as "no match" too, so its value
        // skipped the very schema the pattern guarded.
        if ($match === null && !in_array(preg_last_error(), self::PREG_RESOURCE_ERRORS, true)) {
            return false;
        }

        return $match;
    }

    /**
     * A document pattern against one subject: true or false, or null when `preg_match()` failed —
     * `preg_last_error()` then says why. The warning an uncompilable pattern raises is swallowed;
     * the caller reports it.
     */
    private function matchPattern(string $pattern, string $subject): ?bool
    {
        $regex = self::schemaRegex($pattern);
        set_error_handler(static fn(): bool => true);
        try {
            $match = preg_match($regex, $subject);
        } finally {
            restore_error_handler();
        }

        return $match === false ? null : $match === 1;
    }

    /**
     * Whether a member's errors say the regex engine gave up on it. A container stops at that member:
     * the request is refused either way, and the next member would cost the same burn again.
     *
     * @param array<string> $errors
     */
    private function engineGaveUp(array $errors): bool
    {
        foreach ($errors as $error) {
            if ($this->unfinishedChecks[$error] ?? false) {
                return true;
            }
        }

        return false;
    }

    /**
     * An absolute URI, which is not the same thing as a URL.
     *
     * `FILTER_VALIDATE_URL` only knows the authority-based shapes — `http://`, `ftp://` and friends —
     * so it refused `urn:isbn:0451450523` and `urn:uuid:…`, both perfectly valid URIs under RFC 3986
     * and both things a real document uses as an identifier. A URI needs a scheme and something after
     * the colon; whether that something starts with `//` is the difference between a URL and a URN, not
     * between valid and invalid. The URL filter still answers for the authority-based forms, so nothing
     * that passed before stops passing.
     */
    private function isValidUri(string $value): bool
    {
        if (filter_var($value, FILTER_VALIDATE_URL) !== false) {
            return true;
        }

        // scheme ":" then a non-empty, space-free remainder, and NOT starting with `//`: an
        // authority-based URI is exactly what the URL filter above already judged, and letting it in
        // here would accept `http://[` — a malformed host — as valid. This branch is for the
        // scheme-only shapes: `urn:`, `mailto:`, `tel:`.
        return preg_match('/^[A-Za-z][A-Za-z0-9+.\-]*:(?!\/\/)[^\s]+$/D', $value) === 1;
    }

    private function isValidTimeFormat(string $value): bool
    {
        // RFC 3339 full-time: HH:MM:SS[.frac] with required Z or numeric offset.
        return preg_match(
            pattern: '/^([01]\d|2[0-3]):[0-5]\d:[0-5]\d(\.\d+)?(Z|[+-]([01]\d|2[0-3]):[0-5]\d)$/D',
            subject: $value,
        ) === 1;
    }

    private function isValidIri(string $value): bool
    {
        // RFC 3987 absolute IRI: a scheme is required and no whitespace/control chars are
        // allowed. FILTER_VALIDATE_URL rejects non-ASCII, so it cannot be reused for IRIs;
        // stricter structural validation of the Unicode path is impractical here.
        if ($value === '' || preg_match('/[\s\x00-\x1F\x7F]/u', $value) === 1) {
            return false;
        }

        // A scheme alone ("a:") is not a usable IRI — require at least one char after it.
        return preg_match('/^[a-zA-Z][a-zA-Z0-9+.\-]*:.+/', $value) === 1;
    }

    private function isValidDuration(string $value): bool
    {
        // ISO 8601 / RFC 3339 duration. The week form (PnW) is mutually exclusive with the
        // Y/M/D/T components, so it is a separate alternative; otherwise at least one date
        // or time component is required, and a "T" must be followed by a time component.
        return preg_match(
            pattern: '/^P(?:\d+W|(?=\d|T)(\d+Y)?(\d+M)?(\d+D)?(T(?=\d)(\d+H)?(\d+M)?(\d+(\.\d+)?S)?)?)$/D',
            subject: $value,
        ) === 1;
    }

    private function isValidJsonPointer(string $value): bool
    {
        // RFC 6901: the empty string (whole document) or one-or-more "/"-prefixed tokens.
        // Inside a token "~" is an escape and must be followed by "0" or "1".
        return preg_match('#^(/(?:[^/~]|~[01])*)*$#uD', $value) === 1;
    }

    private function isValidRelativeJsonPointer(string $value): bool
    {
        // RFC draft: a non-negative integer (no leading zeros) optionally followed by either
        // "#" (the key/index) or a JSON Pointer. Examples: "0", "1/foo", "2#".
        return preg_match('!^(0|[1-9][0-9]*)(?:#|(?:/(?:[^/~]|~[01])*)*)$!uD', $value) === 1;
    }

    private function isValidUriReference(string $value): bool
    {
        // RFC 3986 URI-reference: absolute URI OR a relative reference. The empty string is a
        // valid same-document reference. Structural full-grammar validation is impractical, so
        // apply the sound, cheap invariant: no whitespace or control characters. (Unicode is
        // permitted, which also covers iri-reference.)
        return preg_match('/[\s\x00-\x1F\x7F]/u', $value) !== 1;
    }

    private function isValidUriTemplate(string $value): bool
    {
        // RFC 6570: a URI-reference that may embed {expression} blocks. Reject whitespace/control
        // first, then require every brace to belong to a well-formed expression: an optional
        // operator (+#./;?&=,!@|) followed by a comma-separated list of varspecs, each a varname
        // with optional ":" prefix-length or "*" explode modifier. Stray/unbalanced braces fail.
        if (preg_match('/[\s\x00-\x1F\x7F]/u', $value) === 1) {
            return false;
        }
        if (str_contains($value, '{')) {
            $expression = '\{[+#./;?&=,!@|]?(?:[\p{L}\p{N}_%]+(?::[1-9][0-9]{0,3}|\*)?)'
                . '(?:,[\p{L}\p{N}_%]+(?::[1-9][0-9]{0,3}|\*)?)*\}';
            // Remove every valid expression; if any brace survives (in the leftover), the
            // template is malformed.
            $stripped = preg_replace('~' . $expression . '~u', '', $value);

            return $stripped !== null && !str_contains($stripped, '{') && !str_contains($stripped, '}');
        }

        // No expressions at all: a stray closing brace is malformed.
        return !str_contains($value, '}');
    }

    private function isValidIdnEmail(string $value): bool
    {
        // `idn-email` (RFC 6531) is an address whose local part may be Unicode AND whose domain may
        // be an internationalized name. PHP's filter covers only the first half:
        // `FILTER_FLAG_EMAIL_UNICODE` permits Unicode before the `@` and then validates what follows
        // as an ASCII host, so `a@пример.рф` — the very thing this format exists for — was refused
        // while `ф@example.com` passed. Measured both ways before this was written.
        //
        // Anything the filter accepts is still accepted, unchanged and first: that keeps the address
        // forms it knows and this method does not model — a bracketed IP domain (`a@[192.168.0.1]`),
        // a quoted local part — exactly as valid as they were. Only the internationalized-domain
        // case is ADDED, so no address that validated before can stop validating.
        if (filter_var($value, FILTER_VALIDATE_EMAIL, FILTER_FLAG_EMAIL_UNICODE) !== false) {
            return true;
        }

        // Split at the LAST `@`: a quoted local part may legally contain one.
        $at = strrpos($value, '@');
        if ($at === false || $at === 0 || $at === strlen($value) - 1) {
            return false;
        }

        // The local part is re-checked against an ASCII placeholder domain so the filter's own rules
        // for it still apply, and the domain goes to the internationalized hostname check that
        // already exists — which handles intl being absent, as it is on some CLI builds.
        return filter_var(
            value: substr($value, 0, $at) . '@example.com',
            filter: FILTER_VALIDATE_EMAIL,
            options: FILTER_FLAG_EMAIL_UNICODE,
        ) !== false
            && $this->isValidIdnHostname(value: substr($value, $at + 1));
    }

    private function isValidIdnHostname(string $value): bool
    {
        // Internationalized hostname (RFC 5890). Prefer the intl extension: convert Unicode
        // labels to ASCII (punycode) and validate the result as a plain hostname. Without intl,
        // fall back to a pragmatic Unicode-aware label check (1-63 chars/label, no leading or
        // trailing hyphen, total ≤ 253, no whitespace/control/dots-in-label).
        if ($value === '' || strlen($value) > 253) {
            return false;
        }

        // RFC 5891 §4.2.3.2: a label must not begin with a combining mark. ext-intl and a current
        // symfony/polyfill-intl-idn refuse one inside idn_to_ascii(), but polyfill 1.15 — still
        // allowed by the dependency ranges — converts it, and the fallback below allowed it too. So
        // the rule is checked here, and the answer no longer depends on which converter is installed.
        // The separators are the four UTS #46 maps to a dot.
        if (preg_match('/(?:^|[.\x{3002}\x{FF0E}\x{FF61}])\p{M}/u', $value) === 1) {
            return false;
        }

        if (function_exists('idn_to_ascii')) {
            $ascii = idn_to_ascii($value, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
            return is_string($ascii)
                && filter_var($ascii, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false;
        }

        foreach (explode('.', $value) as $label) {
            if (
                preg_match('/^(?!-)[\p{L}\p{N}\p{M}-]{1,63}(?<!-)$/uD', $label) !== 1
            ) {
                return false;
            }
        }

        return true;
    }

    private function isValidRegexFormat(string $value): bool
    {
        // The value itself must be a compilable regular expression. preg_match returns
        // false (not 0) when the pattern fails to compile. No `u` modifier: `format: regex`
        // only asks whether the pattern compiles, and forcing UTF-8 would reject otherwise
        // valid byte-oriented patterns.
        $regex = DtoServiceSupport::delimitPattern($value, unicode: false);
        set_error_handler(static fn(): bool => true);
        try {
            return preg_match($regex, '') !== false;
        } finally {
            restore_error_handler();
        }
    }

    private function isValidUuid(string $value): bool
    {
        // The shape only, as JSON Schema's `uuid` asks and as Laravel's and yiisoft's rules check it:
        // version and variant nibbles are not looked at. Pinning them refused the nil and max UUIDs,
        // version-0 identifiers and the Microsoft/COM variant GUIDs .NET writes — all of them data a
        // document calling the field a `uuid` sends.
        return preg_match(
            pattern: '/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/D',
            subject: $value,
        ) === 1;
    }

    private function isValidDateFormat(string $value): bool
    {
        if ($value === '') {
            return false;
        }

        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if (!$date instanceof DateTimeImmutable) {
            return false;
        }

        return $date->format('Y-m-d') === $value;
    }

    private function isValidDateTimeFormat(string $value): bool
    {
        // The deserializer's reader too, so a value held as decoded data is judged as a typed property is.
        return DtoServiceSupport::parseDateTime($value) !== null;
    }

    private function isValidBase64(string $value): bool
    {
        if ($value === '') {
            return true;
        }

        if (preg_match('/[^A-Za-z0-9\/+\r\n=]/', $value) === 1) {
            return false;
        }

        // Padded to whole quanta, and canonical (RFC 4648 §3.2, §3.5): PHP's strict decoder also takes
        // `YQ` without its `==` and `QR==` with stray bits, which the emitted interpreter refuses.
        $trimmed = str_replace(["\r", "\n"], '', $value);
        if ($trimmed === '' || strlen($trimmed) % 4 !== 0) {
            return false;
        }
        $decoded = base64_decode($trimmed, true);

        return $decoded !== false && rtrim(base64_encode($decoded), '=') === rtrim($trimmed, '=');
    }

    private function toFloatOrNull(mixed $value): ?float
    {
        if (!is_numeric($value)) {
            return null;
        }

        return (float)$value;
    }

    private function toIntOrNull(mixed $value): ?int
    {
        if (!is_numeric($value)) {
            return null;
        }

        $asFloat = (float)$value;
        if ($asFloat !== (float)(int)$asFloat) {
            return null;
        }

        return (int)$value;
    }

    private function stringifyNumber(int|float $value): string
    {
        $rendered = json_encode($value);

        return is_string($rendered) ? $rendered : (string)$value;
    }

    private function typeToOpenApi(mixed $value): string
    {
        return match (gettype($value)) {
            'integer' => 'int',
            'double' => 'float',
            'boolean' => 'bool',
            'array' => 'array',
            'object' => 'object',
            'NULL' => 'null',
            default => gettype($value),
        };
    }

    /**
     * The array view the object keywords need, or null when there is none.
     *
     * The plain-object arm is the one that was missing. `generatedDtoPayload()` answers for a generated
     * DTO and null for everything else, so a `stdClass` — which is exactly what a `$ref` two containers
     * deep decodes to — took the null branch and every object keyword was skipped: a missing `required`
     * property and a value below its `minimum` were both accepted in silence.
     *
     * `get_object_vars()` is the same view the emitted interpreter takes
     * (`normalizeOpenApiStructuralValue()`), which is what keeps runtime mode and the four
     * interpreter-driven modes answering alike.
     *
     * @return array<string, mixed>|null
     */
    private function objectPayloadForConstraints(mixed $value): ?array
    {
        if (is_array($value)) {
            return $value;
        }

        if (!is_object($value)) {
            return null;
        }

        $dtoPayload = $this->generatedDtoPayload($value);
        if ($dtoPayload !== null) {
            return $dtoPayload;
        }

        // A BackedEnum is an object with a `value` property and no object shape to check; a generated
        // DTO that could not produce its payload said so by returning null and must not be re-read
        // through reflection.
        if ($value instanceof GeneratedDtoInterface || $value instanceof BackedEnum) {
            return null;
        }

        return get_object_vars($value);
    }

    /**
     * A generated DTO as an OpenAPI-named payload, or null when the value is not one (or cannot be
     * rendered because a required field was never provided — that is reported elsewhere).
     *
     * @return array<string, mixed>|null
     */
    private function generatedDtoPayload(mixed $value): ?array
    {
        if (!$value instanceof GeneratedDtoInterface || $value instanceof BackedEnum) {
            return null;
        }

        try {
            return $value->toArray();
        } catch (LogicException $e) {
            // The ONE expected failure: a required field was never provided, which the deserializer
            // reports itself — skipping the object keywords here avoids a second, vaguer message.
            // Anything else is a defect in the generated code and must surface: catching Throwable
            // hid a `TypeError` from the map-item cast, so a broken response looked like a payload
            // that simply had no object rules. Same narrow catch as `DtoNormalizer::tryFastArray()`.
            if (!str_contains($e->getMessage(), GeneratedDtoInterface::FIELD_NOT_PROVIDED_MESSAGE)) {
                throw $e;
            }

            return null;
        }
    }

    /**
     * @param array<string, mixed> $constraints
     * @return array<string, mixed>
     */
    private function withoutKeyword(array $constraints, string $keyword): array
    {
        return array_diff_key($constraints, [$keyword => true]);
    }

    /**
     * The key-counting keywords a generated DTO's class carries itself, dropped from the schema the
     * value is checked against where they say the same thing. The class judged them already — the
     * deserializer against the RAW body, the normalizer against what the object holds — and asked
     * here of the hydrated object they counted the declared keys alone: an undeclared key the payload
     * carried was gone, and `{"a": 1, "z": 2}` failed `minProperties: 2`, which the body met.
     *
     * @param array<string, mixed> $constraints
     * @return array<string, mixed>
     */
    private function withObjectRulesOwnedByTheDto(object $dto, array $constraints): array
    {
        $method = [$dto::class, 'getObjectConstraints'];
        if (!is_callable($method)) {
            return $constraints;
        }
        $own = $method();
        if (!is_array($own) || $own === []) {
            return $constraints;
        }

        $kept = [];
        foreach ($constraints as $keyword => $value) {
            if (in_array($keyword, ['minProperties', 'maxProperties', 'propertyNames'], true) && array_key_exists($keyword, $own) && $own[$keyword] === $value) {
                continue;
            }
            $kept[$keyword] = $value;
        }

        return $kept;
    }

    /**
     * A generated DTO validates its own fields against its own constraints, so re-checking the
     * `properties` subschemas here would report every message twice. Dropping the keyword outright
     * was too much, though: `unevaluatedProperties` and `additionalProperties` are defined in terms
     * of WHICH keys `properties` declares, so without it a declared, perfectly valid key counted as
     * unevaluated — `{"known":"a"}` against `properties: {known}, unevaluatedProperties: false` was
     * rejected with `has unevaluated property "known"`.
     *
     * Each declared property therefore keeps its key and loses the rules the CLASS holds for it: the
     * bookkeeping keywords still see the name, and what the class judged already is not judged twice.
     * A rule the class does not hold is a use-site rule and stays: `allOf: [$ref: Coral], properties:
     * {bee: {minimum: 9}}` narrows Coral's `bee` where it is used, Coral has never heard of the bound,
     * and stripping it as "the DTO's own" accepted `{"bee": 1}`. The same for a name the class does
     * not declare at all.
     *
     * @param array<string, mixed> $constraints
     * @return array<string, mixed>
     */
    private function withPropertyRulesOwnedByTheDto(object $dto, array $constraints): array
    {
        $properties = $constraints['properties'] ?? null;
        if (!is_array($properties)) {
            return $this->withoutKeyword($constraints, 'properties');
        }

        $own = $this->ownPropertyRulesOf($dto::class);
        $kept = [];
        foreach ($properties as $propertyName => $rules) {
            $propertyName = (string)$propertyName;
            $kept[$propertyName] = is_array($rules) ? $this->withoutRulesHeldBy(rules: $rules, own: $own[$propertyName] ?? null) : [];
        }
        $constraints['properties'] = $kept;

        return $constraints;
    }

    /**
     * The keywords of a use-site property schema the class does not hold itself with the same value.
     * A class that does not declare the property holds nothing for it, so the whole schema stays.
     *
     * @param array<mixed> $rules
     * @param array<string, mixed>|null $own
     * @return array<mixed>
     */
    private function withoutRulesHeldBy(array $rules, ?array $own): array
    {
        if ($own === null) {
            return $rules;
        }

        $kept = [];
        foreach ($rules as $keyword => $value) {
            // `type` is the PHP type's to judge, which the class declared; the `$ref`-resolved copy
            // a union branch carries repeats it and adds nothing the hydrated value could break.
            if ($keyword === 'type' || (array_key_exists((string)$keyword, $own) && $own[(string)$keyword] === $value)) {
                continue;
            }
            $kept[$keyword] = $value;
        }

        // A kept keyword whose meaning depends on a neighbour keeps the neighbour too, even one the
        // class holds alike: `items` beside `prefixItems` judges only the positions past the tuple,
        // so a use-site `items` kept alone was laid on EVERY element and the tuple's own leading
        // string was refused as no number. The same for `then` without its `if`, a 3.0 boolean
        // `exclusiveMinimum` without its `minimum`, `additionalProperties` without `properties`.
        foreach (self::INTERDEPENDENT_KEYWORDS as $group) {
            if (array_intersect_key($kept, array_flip($group)) === []) {
                continue;
            }
            foreach ($group as $keyword) {
                if (array_key_exists($keyword, $rules)) {
                    $kept[$keyword] = $rules[$keyword];
                }
            }
        }

        return $kept;
    }

    /**
     * The constraints a generated class holds for each of its body properties, keyed by wire name.
     *
     * @return array<string, array<string, mixed>>
     */
    private function ownPropertyRulesOf(string $className): array
    {
        if (array_key_exists($className, $this->ownPropertyRulesCache)) {
            return $this->ownPropertyRulesCache[$className];
        }
        $own = [];
        if (is_subclass_of($className, GeneratedDtoInterface::class)) {
            foreach ($className::getNormalizationMap() as $entry) {
                $metadata = $entry['metadata'];
                $wireName = $metadata['openApiName'] ?? null;
                if (!is_string($wireName)) {
                    continue;
                }
                $constraints = $metadata['constraints'] ?? [];
                $own[$wireName] = is_array($constraints) ? $constraints : [];
            }
        }

        return $this->ownPropertyRulesCache[$className] = $own;
    }
}
