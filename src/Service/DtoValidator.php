<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Service;

use BackedEnum;
use DateTimeInterface;
use LogicException;
use OpenapiPhpDtoGenerator\Contract\DtoValidatorInterface;
use OpenapiPhpDtoGenerator\Contract\GeneratedDtoInterface;
use OpenapiPhpDtoGenerator\Contract\UnsetValue;
use OpenapiPhpDtoGenerator\Contract\ValidationError;
use OpenapiPhpDtoGenerator\Contract\ValidationMessageTemplatesInterface;
use OpenapiPhpDtoGenerator\Contract\Violation;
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
use function array_push;
use function array_unique;
use function array_values;
use function class_exists;
use function count;
use function floor;
use function get_object_vars;
use function gettype;
use function implode;
use function in_array;
use function is_array;
use function is_bool;
use function is_finite;
use function is_float;
use function is_int;
use function is_object;
use function is_string;
use function is_subclass_of;
use function ltrim;
use function mb_strlen;
use function method_exists;
use function preg_last_error;
use function preg_match;
use function restore_error_handler;
use function set_error_handler;
use function sprintf;
use function str_contains;
use function str_ends_with;
use function str_starts_with;
use function strrpos;
use function substr;

final class DtoValidator implements DtoValidatorInterface
{
    private const int MAX_VALIDATION_DEPTH = 256;

    /**
     * How many failures one validation reports. A container stops walking its members once it holds
     * this many, and the list a validation returns is cut to it: the value is refused either way, and
     * a request of a hundred thousand wrong members would otherwise pay a message, a path and a
     * violation for each — seconds of work bought with a megabyte (5.3.14). Below it nothing changes:
     * every failure is reported, in the order it always was.
     */
    private const int MAX_REPORTED_ERRORS = 100;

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
     * What one call of {@see validateReportingEngine()} found judging a decoded JSON object by a generated
     * class's wire schema, by class, object and subject — see the `x-php-schema-of` check. Saved and
     * restored around every call, as `$unfinishedChecks` is: it never outlives the value it was asked about.
     *
     * @var array<string, array<string>>
     */
    private array $wireVerdicts = [];

    /**
     * Each failure one call of {@see validateReportingEngine()} reported, by the sentence it was reported with
     * in the default words — see {@see violation()}. Saved and restored around every call.
     *
     * @var array<string, Violation>
     */
    private array $violationsByMessage = [];

    /**
     * The subject of each sentence a shared check (`DtoSchemaKeywords`) wrote in the running validation,
     * by sentence — see {@see sharedCheckError()}. Its violation is read off only for a sentence that is
     * reported in the end; read off where it was written, every wrong member of a list cost a regex per
     * message template. Saved and restored around every call, as `$violationsByMessage` is.
     *
     * @var array<string, string>
     */
    private array $sharedCheckSubjects = [];

    /**
     * @param ValidationMessageTemplatesInterface|null $templates the words failures are reported with; the
     *     default ones (`ValidationError::template()`) without it
     */
    public function __construct(
        private readonly ?ValidationMessageTemplatesInterface $templates = null,
    ) {
    }

    /**
     * Whether an empty PHP array is the JSON array `[]` — see {@see readingEmptyArraysAsJsonArrays()}.
     */
    private bool $emptyArrayIsJsonArray = false;

    /**
     * Whether the value is the body `DtoDeserializer` decoded itself and nothing has been built from yet —
     * see {@see judgingTheWire()}.
     */
    private bool $judgesTheWire = false;

    /**
     * Whether the value is a response on its way out — see {@see judgingAResponse()}.
     */
    private bool $judgesAResponse = false;

    /**
     * Whether a string is read as the scalar the schema asks for — see {@see readingScalarsFromStrings()}.
     */
    private bool $scalarsFromStrings = false;

    /**
     * The subjects whose values alone are read as text, all others as JSON — see
     * {@see readingScalarsFromStringsBelow()}. Null: every string is, where {@see $scalarsFromStrings} says so.
     *
     * @var list<string>|null
     */
    private ?array $textSubjects = null;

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
     * Each class's wire schema (`getOpenApiSchema()`), read once: a recursive schema reaches the same class
     * at every level, and the method builds its literal anew on each call. Class-keyed, no request data.
     *
     * @var array<string, array<string, mixed>|bool>
     */
    private array $wireSchemaCache = [];

    /**
     * The definitions (`$defs`) of each wire schema a `x-php-def-of` names, by class, read once — see
     * {@see withDefinitionInPlace()}. Class-keyed, no request data.
     *
     * @var array<string, array<array-key, mixed>>
     */
    private array $wireDefinitionsCache = [];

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
     * This validator for a body as `json_decode()` made it, judged by a wire schema (`getOpenApiSchema()`)
     * before anything is built: {@see readingEmptyArraysAsJsonArrays()}, and a list is a JSON array even
     * where `type` pins `object` — save the `[]` a PHP client sends for an empty map. The reading above still
     * takes a list there for a map the deserializer built, keyed 0, 1, …; here nothing was built.
     */
    public function judgingTheWire(): self
    {
        $reading = $this->readingEmptyArraysAsJsonArrays();
        $reading->judgesTheWire = true;

        return $reading;
    }

    /**
     * This validator for values that arrive as text — a query, path, header or cookie parameter, a form
     * field: where a schema's `type` asks for an integer, a number or a boolean, a string that spells one is
     * judged as that value, read as `DtoDeserializer` builds it (`42`, `-1.5e3`; `true`/`false`, `1`/`0`,
     * `yes`/`no`, `on`/`off`, the empty string false). Any other string stays a string, and `type` refuses it.
     */
    public function readingScalarsFromStrings(): self
    {
        $reading = clone $this;
        $reading->scalarsFromStrings = true;

        return $reading;
    }

    /**
     * {@see readingScalarsFromStrings()} for the values at and below the named members of `$subject` only,
     * every other string read as JSON sent it — a JSON body judged beside values from the query, the form or
     * a request attribute, by a schema over all of them: a root `anyOf`, `oneOf`, `not` or `if`/`then`/`else`
     * judges each value as it was sent. Read as text, the body's `"12345"` was the integer 12345 to a branch's
     * `type: [string, integer], maxLength: 3` beside `?slug=ok`.
     *
     * @internal for {@see DtoDeserializer}, which looks for it by name: not part of {@see DtoValidatorInterface},
     *           and a validator of the caller's own need not have it
     * @param list<string|int> $members
     */
    public function readingScalarsFromStringsBelow(string $subject, array $members): self
    {
        $reading = $this->readingScalarsFromStrings();
        $reading->textSubjects = array_map(
            callback: static fn(string|int $member): string => DtoSchemaKeywords::memberSubject($subject, $member),
            array: $members,
        );

        return $reading;
    }

    /**
     * Whether a string at `$subject` is read as text — see {@see readingScalarsFromStringsBelow()}.
     */
    private function readsAsText(string $subject): bool
    {
        if ($this->textSubjects === null) {
            return true;
        }
        foreach ($this->textSubjects as $textSubject) {
            if ($subject === $textSubject || str_starts_with($subject, $textSubject . '.') || str_starts_with($subject, $textSubject . '[')) {
                return true;
            }
        }

        return false;
    }

    /**
     * This validator for a response as it will be sent — the JSON `DtoNormalizer` writes, judged by the
     * class's wire schema: {@see judgingTheWire()}, and a `writeOnly` property is not required, since a
     * response leaves it out, while a required `readOnly` one is. Every other reading judges a request,
     * which does not send a `readOnly` property: it is not required there.
     */
    public function judgingAResponse(): self
    {
        $reading = $this->judgingTheWire();
        $reading->judgesAResponse = true;

        return $reading;
    }

    /**
     * A string as the scalar `$type` asks for, where it spells one — see {@see readingScalarsFromStrings()}.
     */
    private static function scalarFromString(string $value, mixed $type): mixed
    {
        return DtoServiceSupport::scalarFromString($value, $type);
    }

    /**
     * A string that arrived as text, judged as each value it can be read as — see
     * {@see readingScalarsFromStrings()}. The candidates are the string itself and its reading as every
     * scalar type the schema names for this value (`type` at this level, in a union branch, an `allOf`
     * member, `if`/`then`/`else`, `not`, a referenced class's wire schema). The value passes when ONE
     * candidate passes the whole schema: `?u=7` is the integer 7 to `oneOf: [{type: integer}, {type:
     * string, enum: [auto]}]`, and still a single match to `oneOf: [{type: integer}, {type: string}]` —
     * read in every branch at once, the string "7" and the integer 7 matched both.
     *
     * Each candidate is judged with the reading off: it is one value, and a branch reading the string
     * again would bring the other candidates back in. Refused, the reading's reasons are given where
     * there is one (`must be less than or equal to 5` for `9`), the string's otherwise.
     *
     * @param array<string, mixed> $constraints
     * @return array<string>
     */
    private function validateTextScalar(
        string $subject,
        string $value,
        array $constraints,
        int $depth,
        ?bool $hasComposition,
        bool $propertyRulesOwnedByDto,
    ): array {
        $readings = [];
        foreach (array_keys($this->textReadableTypesOf(constraints: $constraints, depth: 0)) as $type) {
            $reading = self::scalarFromString($value, $type);
            if (!is_string($reading) && !in_array($reading, $readings, true)) {
                $readings[] = $reading;
            }
        }

        $this->scalarsFromStrings = false;
        try {
            $refusals = [];
            // The readings first: text sent for a number is one far more often than not, and the string,
            // tried first, was refused (and its refusal written) for nearly every query value.
            foreach ([...$readings, $value] as $index => $candidate) {
                $errors = $this->validateConstraints(
                    subject: $subject,
                    value: $candidate,
                    constraints: $constraints,
                    depth: $depth,
                    hasComposition: $hasComposition,
                    propertyRulesOwnedByDto: $propertyRulesOwnedByDto,
                );
                if ($errors === []) {
                    return [];
                }
                // The first reading's reasons, the string's where there is none: text that spells a number
                // most likely is one.
                if ($index === 0) {
                    $refusals = $errors;
                }
            }

            return $refusals;
        } finally {
            $this->scalarsFromStrings = true;
        }
    }

    /**
     * The scalar types a string sent as text can be read as for this value: `integer`, `number` and
     * `boolean`, wherever the schema names them for the same value — see {@see validateTextScalar()}.
     *
     * @param array<string, mixed> $constraints
     * @return array<string, true>
     */
    private function textReadableTypesOf(array $constraints, int $depth): array
    {
        if ($depth >= self::MAX_VALIDATION_DEPTH) {
            return [];
        }
        $types = [];
        $declared = $constraints['type'] ?? null;
        foreach (is_array($declared) ? $declared : [$declared] as $type) {
            if (in_array($type, ['integer', 'number', 'boolean'], true)) {
                $types[$type] = true;
            }
        }
        $subschemas = [];
        foreach (['allOf', 'anyOf', 'oneOf'] as $keyword) {
            if (is_array($constraints[$keyword] ?? null)) {
                array_push($subschemas, ...array_values($constraints[$keyword]));
            }
        }
        foreach (['not', 'if', 'then', 'else'] as $keyword) {
            $subschemas[] = $constraints[$keyword] ?? null;
        }
        $schemaOf = $constraints['x-php-schema-of'] ?? null;
        if (is_string($schemaOf) && is_callable([$schemaOf, 'getOpenApiSchema'])) {
            $subschemas[] = $this->wireSchemaOf($schemaOf);
        }
        foreach ($subschemas as $subschema) {
            if (is_array($subschema)) {
                /** @var array<string, mixed> $subschema */
                $types = [...$types, ...$this->textReadableTypesOf(constraints: $subschema, depth: $depth + 1)];
            }
        }

        return $types;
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
        $verdict = $this->validateReportingViolations(subject: $subject, value: $value, constraints: $constraints);

        return ['errors' => $verdict['errors'], 'engineGaveUp' => $verdict['engineGaveUp']];
    }

    /**
     * {@see validateReportingEngine()}, and each failure as data: the code, the subject and the values the
     * sentence names ({@see Violation}), one per message, in the same order.
     *
     * @param array<string, mixed> $constraints
     * @return array{errors: array<string>, engineGaveUp: bool, violations: list<Violation>}
     */
    public function validateReportingViolations(string $subject, mixed $value, array $constraints): array
    {
        // Saved and restored, not cleared: a validation that runs inside another one must leave the
        // outer one's record as it found it.
        $outerChecks = $this->unfinishedChecks;
        $outerVerdicts = $this->wireVerdicts;
        $outerViolations = $this->violationsByMessage;
        $outerSubjects = $this->sharedCheckSubjects;
        $this->unfinishedChecks = [];
        $this->wireVerdicts = [];
        $this->violationsByMessage = [];
        $this->sharedCheckSubjects = [];
        try {
            $errors = array_values($this->validateConstraints($subject, $value, $constraints, 0));
            // The engine's verdict is asked of everything found, the report cut afterwards.
            $engineGaveUp = $this->engineGaveUp($errors);
            if (count($errors) > self::MAX_REPORTED_ERRORS) {
                $errors = array_slice($errors, 0, self::MAX_REPORTED_ERRORS);
            }
            $violations = [];
            foreach ($errors as $error) {
                $violations[] = $this->recordedViolation($error) ?? DtoServiceSupport::violationReadOff($error);
            }
        } finally {
            $this->unfinishedChecks = $outerChecks;
            $this->wireVerdicts = $outerVerdicts;
            $this->violationsByMessage = $outerViolations;
            $this->sharedCheckSubjects = $outerSubjects;
        }
        // In the application's words where it gave its own.
        $messages = $this->templates === null
            ? $errors
            : array_map(fn(Violation $violation): string => $violation->message($this->templates), $violations);

        // The one exit: every message this class writes is finalised here rather than at the eighty
        // places that build one. `$subject` is passed on so a message that OPENS with it keeps the
        // name as its owner spelled it — see `finalizeMessages()`.
        return [
            'errors' => DtoServiceSupport::finalizeMessages(messages: $messages, subject: $subject),
            'engineGaveUp' => $engineGaveUp,
            'violations' => $violations,
        ];
    }

    /**
     * A failure, reported in the default words and recorded for {@see validateReportingViolations()}: the
     * sentence is what the walk compares, removes duplicates of and counts, as it always did.
     *
     * @param list<string|int|float> $params the values the sentence names after the subject, in its order
     */
    private function violation(ValidationError $error, string $subject, array $params = []): string
    {
        $violation = new Violation(error: $error, subject: $subject, params: array_map(strval(...), $params));
        $message = (string)$violation;
        // A sentence a shared check wrote first stays the one read off it, as it was recorded then.
        if (!array_key_exists($message, $this->sharedCheckSubjects)) {
            $this->violationsByMessage[$message] ??= $violation;
        }

        return $message;
    }

    private function recordedViolation(string $message): ?Violation
    {
        $recorded = $this->violationsByMessage[$message] ?? null;
        if ($recorded !== null || !array_key_exists($message, $this->sharedCheckSubjects)) {
            return $recorded;
        }

        return $this->violationsByMessage[$message] = DtoServiceSupport::violationReadOff($message, $this->sharedCheckSubjects[$message]);
    }

    /**
     * Whether a container stops walking its members here: the regex engine gave up on the member just
     * checked — each further one would burn the whole limit again — or the container holds as many
     * failures as a validation reports ({@see MAX_REPORTED_ERRORS}).
     *
     * @param array<string> $errors the container's failures so far, the member's among them
     * @param array<string> $memberErrors
     */
    private function stopsTheWalk(array $errors, array $memberErrors): bool
    {
        return count($errors) >= self::MAX_REPORTED_ERRORS || $this->engineGaveUp($memberErrors);
    }

    /**
     * The failures a shared check (`DtoSchemaKeywords`) wrote about `$subject`, each recorded as the
     * violation it reports — read off with the subject known. The equality limit is no verdict: it is
     * recorded as a check that could not be finished, as every other one is.
     *
     * @param array<int, string> $messages
     * @return array<int, string>
     */
    private function sharedCheckErrors(array $messages, string $subject): array
    {
        foreach ($messages as $message) {
            $this->sharedCheckError(message: $message, subject: $subject);
        }

        return $messages;
    }

    private function sharedCheckError(string $message, string $subject): string
    {
        if (!array_key_exists($message, $this->violationsByMessage)) {
            $this->sharedCheckSubjects[$message] ??= $subject;
        }
        // The one sentence that is no verdict, compared as written: no read-off to learn it.
        if ($message === sprintf(ValidationError::EqualityLimit->template(), $subject)) {
            $this->unfinished($message);
        }

        return $message;
    }

    /**
     * The count keywords of a raw schema in their canonical form ({@see DtoSchemaKeywords::withCanonicalNumbers()}),
     * the one spelling the shared checks read; untouched when every one of them is an integer already, as a
     * generated DTO always writes them.
     *
     * @param array<string, mixed> $constraints
     * @param list<string> $keywords
     * @return array<array-key, mixed>
     */
    private static function withCanonicalCounts(array $constraints, array $keywords): array
    {
        foreach ($keywords as $keyword) {
            $count = $constraints[$keyword] ?? null;
            if ($count !== null && !is_int($count)) {
                return DtoSchemaKeywords::withCanonicalNumbers($constraints, $keywords);
            }
        }

        return $constraints;
    }

    /**
     * {@see delimitPattern()} for a `pattern` the document wrote, translated once per process.
     */
    private static function schemaRegex(string $pattern): string
    {
        return self::$schemaRegexCache[$pattern] ??= DtoSchemaKeywords::delimitPattern($pattern);
    }

    /** The keywords `DtoSchemaKeywords::numericErrors()` reads. */
    private const array NUMERIC_BOUND_KEYWORDS = ['minimum', 'maximum', 'exclusiveMinimum', 'exclusiveMaximum', 'multipleOf'];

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
     * Whether the `type` of this level refuses the value — the check below, asked ahead of `enum` and
     * `const` so that a value of the wrong type is not refused twice. Null where `nullable: true`
     * admits it passes, as there.
     *
     * @param array<string, mixed> $constraints
     */
    private function typeRefuses(mixed $value, array $constraints): bool
    {
        $type = $constraints['type'] ?? null;
        if ($type === null || ($value === null && ($constraints['nullable'] ?? false) === true)) {
            return false;
        }
        foreach (is_array($type) ? $type : [$type] as $member) {
            if (is_string($member) && $this->matchesOpenApiType(value: $value, type: $member)) {
                return false;
            }
        }

        return is_string($type) || is_array($type);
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
            // Subject first, then the verb, as every other refusal: `%s:` put the colon inside the quoted name
            // (`param "kind:" schema nesting exceeds …`, 5.3.7).
            return [$this->unfinished(sprintf('%s exceeds %d levels of schema nesting', $subject, self::MAX_VALIDATION_DEPTH))];
        }

        if ($constraints === []) {
            return [];
        }

        if (array_key_exists('x-php-def', $constraints)) {
            // The definition joins as an `allOf` member: composition, whatever the caller worked out.
            $constraints = $this->withDefinitionInPlace($constraints);
            $hasComposition = true;
        }
        $constraints = self::expandBooleanSubschemas($constraints);

        if ($this->scalarsFromStrings && is_string($value) && $this->readsAsText($subject)) {
            return $this->validateTextScalar(
                subject: $subject,
                value: $value,
                constraints: $constraints,
                depth: $depth,
                hasComposition: $hasComposition,
                propertyRulesOwnedByDto: $propertyRulesOwnedByDto,
            );
        }

        // Guard inlined: the helper returns the value untouched for anything that is not a date,
        // and paying a method call per value to learn that is the common case.
        if ($value instanceof DateTimeInterface) {
            $value = $this->normalizeTemporalValueForValidation($value, $constraints);
        }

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
            // Read off a body decoded here, every list is a JSON array, `[]` included: a JSON object there is
            // the `stdClass` `json_decode()` made of it, and a list is no object at any depth (5.0 — the
            // building walk no longer looks for one).
            && !$this->judgesTheWire
        ) {
            $value = (object)$value;
        }

        // A backed enum case is its value to every string and number keyword, as it already is to
        // `type`: a case passed the string branch of `oneOf: [$ref Tint, {string, pattern}]` as a
        // string, skipped the branch's `pattern`, and matched two branches.
        $scalar = $value instanceof BackedEnum ? $value->value : $value;

        // Computed once: the sections below ask these more than once between them.
        $isNumeric = is_int($scalar) || is_float($scalar);
        $isString = is_string($scalar);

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

        $errors = $hasComposition
            ? $this->validateComposition(
                subject: $subject,
                value: $value,
                constraints: $constraints,
                depth: $depth,
                nullAdmitted: $nullAdmitted,
                propertyRulesOwnedByDto: $propertyRulesOwnedByDto,
            )
            : [];

        // A `$ref` to a generated class in a WIRE schema (`getOpenApiSchema()`): the raw value is judged
        // by that class's own wire schema, read when the walk gets here — so a recursive schema needs no
        // depth limit, and nothing about how the value will be built takes part.
        // A null the `nullable` beside the reference admits is not the class's to judge: so a class's own
        // constraints name a class that reaches itself (5.3.12), where a wire schema spells null as a type.
        $schemaOf = $constraints['x-php-schema-of'] ?? null;
        if (is_string($schemaOf) && !$nullAdmitted && is_callable([$schemaOf, 'getOpenApiSchema'])) {
            array_push($errors, ...$this->validateAgainstWireSchemaOf($subject, $value, $schemaOf, $depth));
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
                $errors[] = $this->violation(ValidationError::ClassBranch, $subject, [$this->describeBranchClass($constraints['x-php-instanceof'])]);
            }
        }

        // type: value must match the declared OpenAPI type.
        if (array_key_exists('type', $constraints) && !$nullAdmitted) {
            $typeConstraint = $constraints['type'];
            // OpenAPI 3.1: type: [string, null] — value must match at least one listed type
            if (is_string($typeConstraint) ? !$this->matchesOpenApiType(value: $value, type: $typeConstraint) : $this->typeRefuses(value: $value, constraints: $constraints)) {
                // An associative array for `array`, an integer past PHP's range, a number past the
                // float range: each named as what it is, not as a bare type failure.
                $errors[] = $this->sharedCheckError(DtoSchemaKeywords::typeError($subject, $value, $typeConstraint), $subject);
            }
        }

        if ($isNumeric) {
            array_push($errors, ...$this->validateNumber($subject, $scalar, $constraints));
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

        // The array and the object keywords: nothing to ask of a scalar.
        if (is_array($value) || is_object($value)) {
            array_push(
                $errors,
                ...$this->validateContainerKeywords(
                    subject: $subject,
                    value: $value,
                    constraints: $constraints,
                    depth: $depth,
                    propertyRulesOwnedByDto: $propertyRulesOwnedByDto,
                ),
            );
        }

        if (
            array_key_exists('format', $constraints) && $constraints['format'] === 'binary' && !is_string(
                value: $value,
            ) && !$value instanceof File
        ) {
            $errors[] = $this->violation(ValidationError::Binary, $subject, [$this->typeToOpenApi($value)]);
        }

        return $errors;
    }

    /**
     * The composition keywords, in the order their messages are reported: `allOf`, `oneOf`, `anyOf`, the
     * discriminator, `enum`, `const`, then `not` and `if`/`then`/`else`.
     *
     * @param array<string, mixed> $constraints
     * @return array<string>
     */
    private function validateComposition(
        string $subject,
        mixed $value,
        array $constraints,
        int $depth,
        bool $nullAdmitted,
        bool $propertyRulesOwnedByDto,
    ): array {
        $errors = [];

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

        // A value of the wrong type is told so once (5.3.7): `?flag=nonsense` for `{type: integer, enum:
        // [0, 1]}` was "must be one of: 0, 1." AND "must be of type integer." The `type` beside them
        // refuses the value already, so the verdict is the same without the second sentence.
        $typeRefuses = $this->typeRefuses(value: $value, constraints: $constraints);

        // enum: compare JSON values without coercing strings or booleans.
        if (!$typeRefuses && array_key_exists('enum', $constraints) && is_array($constraints['enum'])) {
            // A backed enum getter returns the enum object; the schema's enum list holds raw
            // scalars. The fingerprint compares it by ->value.
            array_push($errors, ...$this->sharedCheckErrors(DtoSchemaKeywords::enumErrors($subject, $value, $constraints['enum']), $subject));
        }

        // const: compare the complete JSON value, including nested containers.
        if (!$typeRefuses && array_key_exists('const', $constraints)) {
            array_push($errors, ...$this->sharedCheckErrors(DtoSchemaKeywords::constErrors($subject, $value, $constraints['const']), $subject));
        }

        if (array_key_exists('not', $constraints) || array_key_exists('if', $constraints)) {
            array_push($errors, ...$this->validateConditionals($subject, $value, $constraints, $depth));
        }

        return $errors;
    }

    /**
     * `not` and `if`/`then`/`else`: both ask a subschema whether it holds, and fail closed where it could not
     * be checked to the end.
     *
     * @param array<string, mixed> $constraints
     * @return array<string>
     */
    private function validateConditionals(string $subject, mixed $value, array $constraints, int $depth): array
    {
        $errors = [];

        // not: value must NOT satisfy the given schema.
        if (array_key_exists('not', $constraints) && is_array($constraints['not'])) {
            // Asked of the DTO's values too, as `if` is below: with its property rules left to the
            // DTO, the emptied `not: {properties: …}` matched every object and refused them all.
            $notErrors = $this->validateConstraints($subject, $value, $constraints['not'], $depth + 1, propertyRulesOwnedByDto: false);
            // A branch that could not be checked to the end did not "fail to match": fail closed.
            $errors = [...$errors, ...$this->incompleteVerdict($notErrors)];
            if ($notErrors === []) {
                // `not: {}` is how {@see booleanSchemaAsArray()} spells the schema `false`.
                $errors[] = $this->sharedCheckError(DtoSchemaKeywords::notError($subject, $constraints['not']), $subject);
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

        return $errors;
    }

    /**
     * A `$ref` to a generated class in a WIRE schema: the raw value against that class's own wire schema.
     *
     * @return array<string>
     */
    private function validateAgainstWireSchemaOf(string $subject, mixed $value, string $schemaOf, int $depth): array
    {
        // Judged once per object: a recursive union asks every branch about the same subtree, and each
        // branch asking again doubled the work at every level — sixteen levels took a second. A decoded
        // JSON object is a `stdClass`, one identity for as long as the call runs.
        $verdictKey = is_object($value) ? $schemaOf . '|' . spl_object_id($value) . '|' . $subject : null;
        if ($verdictKey !== null && array_key_exists($verdictKey, $this->wireVerdicts)) {
            return $this->wireVerdicts[$verdictKey];
        }
        $wire = $this->wireSchemaOf($schemaOf);
        $wireErrors = match (true) {
            $wire === false => [$this->violation(ValidationError::FalseSchema, $subject)],
            is_array($wire) => $this->validateConstraints($subject, $value, $wire, $depth + 1, propertyRulesOwnedByDto: false),
            default => [],
        };
        if ($verdictKey !== null) {
            $this->wireVerdicts[$verdictKey] = $wireErrors;
        }

        return $wireErrors;
    }

    /**
     * The numeric bounds and the numeric `format` of an integer or a float.
     *
     * @param array<string, mixed> $constraints
     * @return array<string>
     */
    private function validateNumber(string $subject, int|float $scalar, array $constraints): array
    {
        $errors = [];
        // One pass over the five bounds: is any there, and are they all canonical already (a generated
        // DTO's always are)? A raw schema handed to `validate()` is read in the canonical form first —
        // a bound written as a string, a 3.0 boolean `exclusiveMinimum` — the one spelling the shared
        // check reads.
        $hasBound = false;
        $canonical = true;
        foreach (self::NUMERIC_BOUND_KEYWORDS as $keyword) {
            $bound = $constraints[$keyword] ?? null;
            if ($bound !== null) {
                $hasBound = true;
                $canonical = $canonical && (is_int($bound) || is_float($bound));
            }
        }
        if ($hasBound) {
            // Passed WITHOUT a float cast: an integer beyond 2^53 loses its identity as a float, so
            // `maximum: 9007199254740992` accepted `9007199254740993` — the two are one float.
            $errors = [...$errors, ...DtoSchemaKeywords::numericErrors(
                subject: $subject,
                value: $scalar,
                schema: $canonical ? $constraints : DtoSchemaKeywords::withCanonicalNumbers($constraints, self::NUMERIC_BOUND_KEYWORDS),
            )];
        }

        if (is_string($constraints['format'] ?? null)) {
            $errors = [...$errors, ...DtoSchemaKeywords::validateNumericFormat(subject: $subject, value: $scalar, format: $constraints['format'])];
        }

        return $errors;
    }

    /**
     * The array keywords of a JSON array and the object keywords of an object, a generated DTO included.
     *
     * @param array<array-key, mixed>|object $value
     * @param array<string, mixed> $constraints
     * @return array<string>
     */
    private function validateContainerKeywords(
        string $subject,
        array|object $value,
        array $constraints,
        int $depth,
        bool $propertyRulesOwnedByDto,
    ): array {
        $errors = [];

        // A JSON ARRAY only: the array keywords say nothing about an object (JSON Schema 2020-12 §10.3.1),
        // and a PHP array with keys other than 0..n-1 is one — `items` read `{"a": "x"}` as a list of one
        // item and refused it, where the emitted interpreter (and the specification) accept it.
        if (
            is_array($value) && array_is_list($value) && (array_key_exists('minItems', $constraints)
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
            ((is_array($value) && (($value === [] && !$this->emptyArrayIsJsonArray) || !array_is_list($value))) || is_object($value))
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
                    value: $isGeneratedDto ? $this->withUndeclaredKeysSent(payload: $objectValue, dto: $value) : $objectValue,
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

            // A wire schema's class branch (`x-php-schema-of`) the same: the `[]` is a list there too.
            $branchClass = $branch['x-php-instanceof'] ?? $branch['x-php-schema-of'] ?? null;
            if ($emptyListIsNoObject && is_string($branchClass) && !enum_exists($branchClass)) {
                $errors[] = $this->violation(ValidationError::ClassBranch, $subject, [$this->describeBranchClass($branchClass)]);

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
                // The list is never null: outside a union with an `array` member the slot is null, and a
                // null value equal to it gated `{type: [object, null]}` out for the very null it admits.
                || ($value !== null && $this->listOfTheArrayMember === $value && $this->typePinsObject($branch['type'] ?? null))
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
                    $this->violation(ValidationError::SeveralOneOfBranches, $subject),
                ];
            }
        }

        if ($errors !== []) {
            return array_values(array_unique($errors));
        }

        // Every branch was gated out by its type, so there is no branch reason to report: the types the
        // union does accept are named instead.
        return [$this->sharedCheckError(
            message: DtoSchemaKeywords::unionMismatchError(subject: $subject, kind: $isOneOf ? 'oneOf' : 'anyOf', branches: $branches, value: $value),
            subject: $subject,
        )];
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
            return [$this->violation(
                error: ValidationError::DiscriminatorValue,
                subject: $subject,
                params: [$propertyName, implode(', ', array_map('strval', array_keys($map)))],
            )];
        }

        return str_ends_with('\\' . $value::class, '\\' . ltrim($mapped, '\\'))
            ? []
            : [$this->violation(ValidationError::DiscriminatorClass, $subject, [$propertyName])];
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
     * A generated DTO's payload, plus the keys it was sent but declares no property for — with their raw
     * values: the object the body sent. The class could not hold them, so a rule the use site lays on
     * such a key (`allOf: [$ref: Coral], properties: {zeta: {minimum: 9}}`) had no value to judge and
     * passed whatever was sent; and a rule the use site lays on the object's KEYS saw the declared ones
     * alone: `anyOf: [$ref One, …], additionalProperties: false` refused `{"a": 1}` and took `{"z": 1}`,
     * the `z` gone into a built `One` before the keyword ran, where the same schema held raw refused both.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function withUndeclaredKeysSent(array $payload, object $dto): array
    {
        foreach (DtoServiceSupport::undeclaredKeysSentTo($dto) as $key => $member) {
            $key = (string)$key;
            if (!array_key_exists($key, $payload)) {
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
        $payload = $undeclared === [] ? null : DtoSchemaKeywords::generatedDtoPayload($value);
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
                $nullRefusals[] = $this->violation(ValidationError::NotNull, DtoSchemaKeywords::memberSubject($subject, $wireName));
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
            $memberSubject = DtoSchemaKeywords::memberSubject($subject, $wireName);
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
            return [$this->violation(ValidationError::NotAnObject, $subject)];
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
        $constraintsByProperty = $className::getConstraints();
        foreach ($className::getNormalizationMap() as $propertyName => $entry) {
            $metadata = $entry['metadata'];
            $wireName = $metadata['openApiName'] ?? null;
            if (!is_string($wireName) || in_array($metadata['in'] ?? null, DtoServiceSupport::PARAMETER_LOCATIONS, true)) {
                continue;
            }
            $properties[$wireName] = $constraintsByProperty[$propertyName] ?? [];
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
                || ($typeAllowsNull && (DtoSchemaKeywords::constraintsAdmitNull($properties[$wireName]) ?? (($metadata['required'] ?? true) !== false)))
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
            // An uploaded file is the string of bytes a multipart part carries (`format: binary`).
            'string' => is_string($value) || $value instanceof File || ($value instanceof BackedEnum && is_string($value->value)),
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
    private function validateString(string $subject, string $value, array $constraints): array
    {
        $length = mb_strlen($value);
        $errors = [];
        $minLength = $constraints['minLength'] ?? null;
        $maxLength = $constraints['maxLength'] ?? null;
        if ($minLength !== null || $maxLength !== null) {
            // Integers, as a generated DTO always writes them, need no canonical step.
            if (!is_int($minLength ?? 0) || !is_int($maxLength ?? 0)) {
                $constraints = DtoSchemaKeywords::withCanonicalNumbers($constraints, ['minLength', 'maxLength']);
                $maxLength = DtoSchemaKeywords::intConstraint($constraints['maxLength'] ?? null);
            }
            $errors = DtoSchemaKeywords::lengthErrors($subject, $length, $constraints);
        }

        // A value already too long is refused, and the length was the cheap question: running a
        // document pattern over it as well let a long value buy a full backtrack-limit burn.
        $tooLong = is_int($maxLength) && $length > $maxLength;
        if (!$tooLong && is_string($pattern = $constraints['pattern'] ?? null) && $pattern !== '') {
            $match = $this->matchPattern(pattern: $pattern, subject: $value);

            if ($match === null) {
                // preg_match() fails for a broken schema pattern, for invalid UTF-8 in the subject
                // (the `u` modifier) and for a subject the engine ran out of resources on — blame
                // the right side.
                $errors[] = match (true) {
                    preg_last_error() === PREG_BAD_UTF8_ERROR => $this->unfinished($this->violation(ValidationError::InvalidUtf8, $subject)),
                    in_array(preg_last_error(), self::PREG_RESOURCE_ERRORS, true) => $this->unfinished(
                        message: $this->violation(ValidationError::NotChecked, $subject, [self::PATTERN_GAVE_UP, $pattern]),
                        engineGaveUp: true,
                    ),
                    default => $this->violation(ValidationError::InvalidPattern, $subject, [$pattern]),
                };
            } elseif (!$match) {
                $errors[] = $this->violation(ValidationError::Pattern, $subject, [$pattern]);
            }
        }

        $format = $constraints['format'] ?? null;
        if (is_string($format) && !DtoSchemaKeywords::isValidStringFormat($value, $format)) {
            $errors[] = $this->violation(ValidationError::Format, $subject, [$format]);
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
        $content = DtoSchemaKeywords::contentDocument(subject: $subject, value: $value, schema: $constraints);
        if (!$content['judge'] || !is_array($constraints['contentSchema'] ?? null)) {
            return $this->sharedCheckErrors(messages: $content['errors'], subject: $subject);
        }

        return [
            ...DtoSchemaKeywords::contentShapeErrors(subject: $subject, value: $content['document'], schema: $constraints['contentSchema'], depth: $depth + 1),
            ...$this->validateConstraints($subject, $content['document'], $constraints['contentSchema'], $depth + 1),
        ];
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

        if (array_key_exists('minProperties', $constraints) || array_key_exists('maxProperties', $constraints)) {
            $errors = $this->sharedCheckErrors(
                messages: DtoSchemaKeywords::propertyCountErrors(
                    subject: $subject,
                    count: $count,
                    schema: self::withCanonicalCounts($constraints, ['minProperties', 'maxProperties']),
                ),
                subject: $subject,
            );
        }

        $definedPropertyNames = null;
        if (is_array($constraints['properties'] ?? null)) {
            $definedPropertyNames = $this->validateDeclaredProperties(
                subject: $subject,
                value: $value,
                properties: $constraints['properties'],
                depth: $depth,
                propertyRulesOwnedByDto: $propertyRulesOwnedByDto,
                errors: $errors,
            );
        }

        if (is_array($constraints['required'] ?? null)) {
            array_push(
                $errors,
                ...$this->requiredErrors(
                    subject: $subject,
                    value: $value,
                    required: $constraints['required'],
                    constraints: $constraints,
                    undeclaredKeysSent: $undeclaredKeysSent,
                ),
            );
        }

        // patternProperties: every key matching a pattern is validated against its schema. The keys
        // that matched are remembered, so `additionalProperties` below does not run every pattern over
        // every key a second time.
        $patternMatchedKeys = [];
        if (
            is_array($constraints['patternProperties'] ?? null)
            && !$this->validatePatternProperties(
                subject: $subject,
                value: $value,
                patternProperties: $constraints['patternProperties'],
                depth: $depth,
                propertyRulesOwnedByDto: $propertyRulesOwnedByDto,
                errors: $errors,
                patternMatchedKeys: $patternMatchedKeys,
            )
        ) {
            return $errors;
        }

        // propertyNames: every key (as a string) must validate against the schema.
        if (
            is_array($constraints['propertyNames'] ?? null)
            && !$this->validatePropertyNames(
                subject: $subject,
                value: $value,
                propertyNames: $constraints['propertyNames'],
                depth: $depth,
                propertyRulesOwnedByDto: $propertyRulesOwnedByDto,
                errors: $errors,
            )
        ) {
            return $errors;
        }

        $additionalProperties = $constraints['additionalProperties'] ?? null;
        if (
            ($additionalProperties === false || is_array($additionalProperties))
            && !$this->validateAdditionalProperties(
                subject: $subject,
                value: $value,
                additionalProperties: $additionalProperties,
                definedPropertyNames: $definedPropertyNames,
                patternMatchedKeys: $patternMatchedKeys,
                depth: $depth,
                propertyRulesOwnedByDto: $propertyRulesOwnedByDto,
                errors: $errors,
            )
        ) {
            return $errors;
        }

        if (array_key_exists('dependentRequired', $constraints) && is_array($constraints['dependentRequired'])) {
            array_push($errors, ...$this->dependentRequiredErrors($subject, $value, $constraints['dependentRequired'], $undeclaredKeysSent));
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
            $this->validateUnevaluatedProperties(
                subject: $subject,
                value: $value,
                constraints: $constraints,
                depth: $depth,
                propertyRulesOwnedByDto: $propertyRulesOwnedByDto,
                errors: $errors,
            );
        }

        return $errors;
    }

    /**
     * `properties`: every declared member the object holds, against its schema. Returns the declared names,
     * which `additionalProperties` asks about afterwards.
     *
     * @param array<array-key, mixed> $value
     * @param array<array-key, mixed> $properties
     * @param array<string> $errors
     * @return list<string>
     */
    private function validateDeclaredProperties(
        string $subject,
        array $value,
        array $properties,
        int $depth,
        bool $propertyRulesOwnedByDto,
        array &$errors,
    ): array {
        $definedPropertyNames = [];
        foreach ($properties as $propName => $propSchema) {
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
                    subject: DtoSchemaKeywords::memberSubject($subject, $propName),
                    value: $value[$propName],
                    constraints: $propSchema,
                    depth: $depth + 1,
                    propertyRulesOwnedByDto: $propertyRulesOwnedByDto,
                ),
            );
        }

        return $definedPropertyNames;
    }

    /**
     * `required`, read for the direction judged: `writeOnly` is not required of a response, `readOnly` not
     * of a request.
     *
     * @param array<array-key, mixed> $value
     * @param array<array-key, mixed> $required
     * @param array<string, mixed> $constraints
     * @param array<array-key, mixed> $undeclaredKeysSent
     * @return array<string>
     */
    private function requiredErrors(string $subject, array $value, array $required, array $constraints, array $undeclaredKeysSent): array
    {
        $errors = [];
        foreach ($required as $requiredProp) {
            if (!is_string($requiredProp)) {
                continue;
            }
            // A response leaves out what is `writeOnly` (OpenAPI: "SHOULD NOT be sent as part of the
            // response"), so it is not required there.
            if ($this->judgesAResponse && (($constraints['properties'][$requiredProp] ?? null)['writeOnly'] ?? false) === true) {
                continue;
            }
            // The mirror: a request does not send what is `readOnly` (OpenAPI: "SHOULD NOT be sent as part
            // of the request"), so it is required of a response only.
            if (!$this->judgesAResponse && (($constraints['properties'][$requiredProp] ?? null)['readOnly'] ?? false) === true) {
                continue;
            }
            if (!array_key_exists($requiredProp, $value) && !array_key_exists($requiredProp, $undeclaredKeysSent)) {
                $errors[] = $this->violation(ValidationError::Required, DtoSchemaKeywords::memberSubject($subject, $requiredProp));
            }
        }

        return $errors;
    }

    /**
     * `patternProperties`. False once a pattern or a member's check gave up: nothing further is tried.
     *
     * @param array<array-key, mixed> $value
     * @param array<array-key, mixed> $patternProperties
     * @param array<string> $errors
     * @param array<string, true> $patternMatchedKeys the keys a pattern matched, added to as they are found
     */
    private function validatePatternProperties(
        string $subject,
        array $value,
        array $patternProperties,
        int $depth,
        bool $propertyRulesOwnedByDto,
        array &$errors,
        array &$patternMatchedKeys,
    ): bool {
        foreach ($patternProperties as $pattern => $schema) {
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
                        message: $this->violation(ValidationError::KeyNotChecked, $subject, [(string)$key, self::PATTERN_GAVE_UP, $pattern]),
                        engineGaveUp: true,
                    );

                    return false;
                }
                if (!$matches) {
                    continue;
                }
                $patternMatchedKeys[(string)$key] = true;
                $keyErrors = $this->validateConstraints(
                    subject: DtoSchemaKeywords::memberSubject($subject, (string)$key),
                    value: $itemValue,
                    constraints: $schema,
                    depth: $depth + 1,
                    propertyRulesOwnedByDto: $propertyRulesOwnedByDto,
                );
                // A member that passed adds nothing and stops nothing: the common case pays one comparison.
                if ($keyErrors !== []) {
                    array_push($errors, ...$keyErrors);
                    if ($this->stopsTheWalk(errors: $errors, memberErrors: $keyErrors)) {
                        return false;
                    }
                }
            }
        }

        return true;
    }

    /**
     * `propertyNames`. False once a key's check gave up.
     *
     * @param array<array-key, mixed> $value
     * @param array<string, mixed> $propertyNames
     * @param array<string> $errors
     */
    private function validatePropertyNames(
        string $subject,
        array $value,
        array $propertyNames,
        int $depth,
        bool $propertyRulesOwnedByDto,
        array &$errors,
    ): bool {
        foreach (array_keys($value) as $key) {
            $keyErrors = $this->validateConstraints(
                subject: sprintf('%s key "%s"', $subject, (string)$key),
                value: (string)$key,
                constraints: $propertyNames,
                depth: $depth + 1,
                propertyRulesOwnedByDto: $propertyRulesOwnedByDto,
            );
            // A member that passed adds nothing and stops nothing: the common case pays one comparison.
            if ($keyErrors !== []) {
                array_push($errors, ...$keyErrors);
                if ($this->stopsTheWalk(errors: $errors, memberErrors: $keyErrors)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * `additionalProperties`, as `false` or as a schema. False once a member's check gave up.
     *
     * @param array<array-key, mixed> $value
     * @param array<string, mixed>|false $additionalProperties
     * @param list<string>|null $definedPropertyNames
     * @param array<string, true> $patternMatchedKeys
     * @param array<string> $errors
     */
    private function validateAdditionalProperties(
        string $subject,
        array $value,
        array|false $additionalProperties,
        ?array $definedPropertyNames,
        array $patternMatchedKeys,
        int $depth,
        bool $propertyRulesOwnedByDto,
        array &$errors,
    ): bool {
        // A key is "additional" only if it is neither a declared property nor matched by
        // any patternProperties entry (JSON Schema semantics).
        $isKnownKey = static fn(string $key): bool => array_key_exists($key, $patternMatchedKeys)
            || ($definedPropertyNames !== null && in_array($key, $definedPropertyNames, true));

        if ($additionalProperties === false) {
            // No guard on $definedPropertyNames: a schema with only patternProperties (or
            // a bare additionalProperties:false) must still reject unknown keys.
            foreach (array_keys($value) as $key) {
                if (!$isKnownKey((string)$key)) {
                    $errors[] = $this->violation(ValidationError::AdditionalProperty, $subject, [(string)$key]);
                    if (count($errors) >= self::MAX_REPORTED_ERRORS) {
                        return false;
                    }
                }
            }

            return true;
        }

        foreach ($value as $key => $itemValue) {
            if ($isKnownKey((string)$key)) {
                continue;
            }
            $keyErrors = $this->validateConstraints(
                subject: DtoSchemaKeywords::memberSubject($subject, (string)$key),
                value: $itemValue,
                constraints: $additionalProperties,
                depth: $depth + 1,
                propertyRulesOwnedByDto: $propertyRulesOwnedByDto,
            );
            // A member that passed adds nothing and stops nothing: the common case pays one comparison.
            if ($keyErrors !== []) {
                array_push($errors, ...$keyErrors);
                if ($this->stopsTheWalk(errors: $errors, memberErrors: $keyErrors)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * @param array<array-key, mixed> $value
     * @param array<array-key, mixed> $dependentRequired
     * @param array<array-key, mixed> $undeclaredKeysSent
     * @return array<string>
     */
    private function dependentRequiredErrors(string $subject, array $value, array $dependentRequired, array $undeclaredKeysSent): array
    {
        $errors = [];
        foreach ($dependentRequired as $ifProp => $deps) {
            // A name that reads as an integer (`7`) is an int key of the map.
            $ifProp = (string)$ifProp;
            if (!is_array($deps) || (!array_key_exists($ifProp, $value) && !array_key_exists($ifProp, $undeclaredKeysSent))) {
                continue;
            }
            foreach ($deps as $dep) {
                if (is_string($dep) && !array_key_exists($dep, $value) && !array_key_exists($dep, $undeclaredKeysSent)) {
                    $errors[] = $this->violation(ValidationError::DependentRequired, DtoSchemaKeywords::memberSubject($subject, $dep), [$ifProp]);
                }
            }
        }

        return $errors;
    }

    /**
     * `unevaluatedProperties`, as `false` or as a schema: asked of the keys nothing else evaluated. Stops at
     * the first member whose check gave up.
     *
     * @param array<array-key, mixed> $value
     * @param array<string, mixed> $constraints
     * @param array<string> $errors
     */
    private function validateUnevaluatedProperties(
        string $subject,
        array $value,
        array $constraints,
        int $depth,
        bool $propertyRulesOwnedByDto,
        array &$errors,
    ): void {
        $unevaluated = $constraints['unevaluatedProperties'] ?? null;
        $evaluatedKeys = $this->collectEvaluatedProperties($value, $constraints, $depth);
        foreach ($value as $key => $itemValue) {
            $keyStr = (string)$key;
            if (array_key_exists($keyStr, $evaluatedKeys)) {
                continue;
            }
            if ($unevaluated === false) {
                $errors[] = $this->violation(ValidationError::UnevaluatedProperty, $subject, [$keyStr]);
                if (count($errors) >= self::MAX_REPORTED_ERRORS) {
                    return;
                }
            } elseif (is_array($unevaluated) && $unevaluated !== []) {
                $keyErrors = $this->validateConstraints(
                    subject: DtoSchemaKeywords::memberSubject($subject, $keyStr),
                    value: $itemValue,
                    constraints: $unevaluated,
                    depth: $depth + 1,
                    propertyRulesOwnedByDto: $propertyRulesOwnedByDto,
                );
                // A member that passed adds nothing and stops nothing: the common case pays one comparison.
                if ($keyErrors !== []) {
                    array_push($errors, ...$keyErrors);
                    if ($this->stopsTheWalk(errors: $errors, memberErrors: $keyErrors)) {
                        return;
                    }
                }
            }
        }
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

        if (array_key_exists('minItems', $constraints) || array_key_exists('maxItems', $constraints)) {
            $countSchema = self::withCanonicalCounts($constraints, ['minItems', 'maxItems']);
            $errors = $this->sharedCheckErrors(
                messages: DtoSchemaKeywords::itemCountErrors(subject: $subject, count: $count, schema: $countSchema),
                subject: $subject,
            );
            $maxItems = DtoSchemaKeywords::intConstraint($countSchema['maxItems'] ?? null);
            if ($maxItems !== null && $count > $maxItems) {
                // The array is refused already, and counting was the cheap question: walking every item
                // too let a request ten thousand items long pay a document pattern ten thousand times.
                // The `maxItems` refusal alone, as it always was: it comes last.
                return array_slice($errors, -1);
            }
        }

        if (($constraints['uniqueItems'] ?? false) === true) {
            array_push($errors, ...$this->sharedCheckErrors(DtoSchemaKeywords::uniqueItemsErrors($subject, $value), $subject));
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
                // A member that passed adds nothing and stops nothing: the common case pays one comparison.
                if ($itemErrors !== []) {
                    array_push($errors, ...$itemErrors);
                    if ($this->stopsTheWalk(errors: $errors, memberErrors: $itemErrors)) {
                        return $errors;
                    }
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

            array_push($errors, ...$this->sharedCheckErrors(
                messages: DtoSchemaKeywords::containsCountErrors(
                    subject: $subject,
                    matchCount: $matchCount,
                    schema: self::withCanonicalCounts($constraints, ['minContains', 'maxContains']),
                ),
                subject: $subject,
            ));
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
                    $errors[] = $this->violation(ValidationError::UnevaluatedItem, $subject, [(string)$index]);
                    if (count($errors) >= self::MAX_REPORTED_ERRORS) {
                        return $errors;
                    }
                } elseif (is_array($unevaluated) && $unevaluated !== []) {
                    $itemErrors = $this->validateConstraints(
                        subject: sprintf('%s.%s', $subject, (string)$index),
                        value: $itemValue,
                        constraints: $unevaluated,
                        depth: $depth + 1,
                        propertyRulesOwnedByDto: $propertyRulesOwnedByDto,
                    );
                    // A member that passed adds nothing and stops nothing: the common case pays one comparison.
                    if ($itemErrors !== []) {
                        array_push($errors, ...$itemErrors);
                        if ($this->stopsTheWalk(errors: $errors, memberErrors: $itemErrors)) {
                            return $errors;
                        }
                    }
                }
            }
        }

        return $errors;
    }

    /**
     * @return array<string, mixed>|bool
     */
    private function wireSchemaOf(string $className): array|bool
    {
        if (!array_key_exists($className, $this->wireSchemaCache)) {
            // Only a class that declares the method is asked (5.3.14): `is_callable()` is true of any class
            // with `__callStatic()` — a facade, a model — and the name came from a generated schema.
            if (!method_exists($className, 'getOpenApiSchema')) {
                throw new LogicException(sprintf('A wire schema names %s, which declares no getOpenApiSchema(): regenerate the classes.', $className));
            }
            /** @var array<string, mixed>|bool $wire */
            $wire = $className::getOpenApiSchema();
            $this->wireSchemaCache[$className] = $wire;
        }

        return $this->wireSchemaCache[$className];
    }

    /**
     * A wire schema's reference to one of its definitions — a cycle of schemas no class carries, written once
     * under the `$defs` of the wire schema of `x-php-def-of` and named by `x-php-def` where it recurs — as the
     * in-place `allOf` member it is: each level of the data is judged by it, and the walk ends where the data
     * does. A definition that is not there is a defect of the generated code, never a silent pass.
     *
     * @param array<string, mixed> $constraints
     * @return array<string, mixed>
     */
    private function withDefinitionInPlace(array $constraints): array
    {
        $name = $constraints['x-php-def'] ?? null;
        $owner = $constraints['x-php-def-of'] ?? null;
        if (!is_string($name) || !is_string($owner)) {
            return $constraints;
        }
        if (!array_key_exists($owner, $this->wireDefinitionsCache)) {
            $root = match (true) {
                interface_exists($owner) && defined($owner . '::OPENAPI_UNION_WIRE_SCHEMA') => constant($owner . '::OPENAPI_UNION_WIRE_SCHEMA'),
                is_callable([$owner, 'getOpenApiSchema']) => $this->wireSchemaOf($owner),
                method_exists($owner, 'getOpenApiRequestSchema') && is_callable([$owner, 'getOpenApiRequestSchema']) => call_user_func([$owner, 'getOpenApiRequestSchema']),
                default => [],
            };
            $this->wireDefinitionsCache[$owner] = is_array($root) && is_array($root['$defs'] ?? null) ? $root['$defs'] : [];
        }
        if (!array_key_exists($name, $this->wireDefinitionsCache[$owner])) {
            // Named and not there: an owner generated by another run, or a generator defect. Never a silent pass.
            throw new LogicException(sprintf('A wire schema names the definition %s of %s, which carries none: regenerate both.', $name, $owner));
        }
        $definition = $this->wireDefinitionsCache[$owner][$name];
        $rest = array_diff_key($constraints, ['x-php-def' => true, 'x-php-def-of' => true]);
        $rest['allOf'] = [...(is_array($rest['allOf'] ?? null) ? $rest['allOf'] : []), $definition];

        return $rest;
    }

    /**
     * A wire schema's reference to a generated class (`x-php-schema-of`) as the in-place `allOf` member it
     * is, for the walks that read what a location evaluated: the keys and items the referenced class's
     * schema evaluates are evaluated here too, so `unevaluated*` beside it does not refuse them.
     *
     * @param array<string, mixed> $constraints
     * @return array<string, mixed>
     */
    private function withReferencedWireSchema(array $constraints): array
    {
        $constraints = $this->withDefinitionInPlace($constraints);
        $schemaOf = $constraints['x-php-schema-of'] ?? null;
        if (!is_string($schemaOf) || !is_callable([$schemaOf, 'getOpenApiSchema'])) {
            return $constraints;
        }
        $wire = $this->wireSchemaOf($schemaOf);
        $rest = array_diff_key($constraints, ['x-php-schema-of' => true]);
        $rest['allOf'] = [...(is_array($rest['allOf'] ?? null) ? $rest['allOf'] : []), $wire];

        return $rest;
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
        $constraints = $this->withReferencedWireSchema($constraints);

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
        $constraints = $this->withReferencedWireSchema($constraints);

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

        $dtoPayload = DtoSchemaKeywords::generatedDtoPayload($value);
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
            $constraintsByProperty = $className::getConstraints();
            foreach ($className::getNormalizationMap() as $propertyName => $entry) {
                $metadata = $entry['metadata'];
                $wireName = $metadata['openApiName'] ?? null;
                if (!is_string($wireName)) {
                    continue;
                }
                $own[$wireName] = $constraintsByProperty[$propertyName] ?? [];
            }
        }

        return $this->ownPropertyRulesCache[$className] = $own;
    }
}
