<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Service;

use BackedEnum;
use DateTimeInterface;
use OpenapiPhpDtoGenerator\Contract\GeneratedDtoInterface;
use OpenapiPhpDtoGenerator\Contract\ValidationError;
use ReflectionMethod;
use stdClass;
use Symfony\Component\HttpFoundation\File\File;
use WeakMap;

use function abs;
use function array_intersect_key;
use function array_is_list;
use function array_key_exists;
use function array_keys;
use function array_map;
use function array_push;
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
use function ltrim;
use function method_exists;
use function serialize;
use function sprintf;
use function str_starts_with;

/**
 * One validation's walk of a value through a schema: the entry every level passes through
 * ({@see validateConstraints()}), the reading the validator was asked for (text, the wire, a response), the
 * `type` check, and the hand-off to the keyword families — composition, object, array, string and number.
 * Made per call by {@see DtoValidator}, beside the call's {@see DtoValidationRecord}; the families are
 * stateless and are handed the walk to recurse through.
 *
 * @internal
 */
final class DtoValidationWalk
{
    public const int MAX_VALIDATION_DEPTH = 256;

    /**
     * A stored node is remembered only where its walk reached this many stored nodes below it — see
     * {@see rememberedVerdict()}. The emitted interpreter of the other modes uses the same number.
     */
    public const int REMEMBERED_FROM_WORK = 16;

    /** The values remembered per node key at most — see {@see rememberedVerdict()}; the emitted interpreter's too. */
    public const int REMEMBERED_VALUES_PER_NODE = 8;

    /**
     * What this walk found judging a value by a stored node — a definition (`x-php-def`) or a generated
     * class's wire schema (`x-php-schema-of`) — by subject, reading and node: a flat list of value, union list in
     * force, failures, levels reached below, value, … — see {@see rememberedVerdict()}. A walk is
     * made per call, so it never outlives the value it was asked about.
     *
     * @var array<string, array<string, list<mixed>>>
     */
    private array $verdicts = [];

    /**
     * The discriminator a class declares itself, by class: its tag property and the tags it maps, or null — see
     * {@see tagTheBaseDoesNotMap()}. Per walk, as the verdicts are.
     *
     * @var array<string, array{propertyName: string, mapping: array<array-key, mixed>}|null>
     */
    private array $mappingsDeclared = [];

    /** The stored nodes this walk reached so far, remembered or not — see {@see rememberedVerdict()}. */
    private int $storedNodesReached = 0;

    /**
     * The deepest level of schema nesting the walk of the stored node being judged reached so far, the node's own
     * included — see {@see rememberedVerdict()}: a verdict is reused at another depth only where the levels below
     * it stay clear of {@see MAX_VALIDATION_DEPTH} there too.
     */
    private int $deepestReached = 0;

    /**
     * The non-empty list a union with an `array` member is judging, while its other branches run — see
     * {@see validateUnionBranches()}. Null outside one.
     *
     * @var list<mixed>|null
     */
    private ?array $listOfTheArrayMember = null;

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
     * @param bool $emptyArrayIsJsonArray see {@see DtoValidator::readingEmptyArraysAsJsonArrays()}
     * @param bool $judgesTheWire see {@see DtoValidator::judgingTheWire()}
     * @param bool $judgesAResponse see {@see DtoValidator::judgingAResponse()}
     * @param bool $scalarsFromStrings see {@see DtoValidator::readingScalarsFromStrings()}; off while one
     *     reading of a text value is judged
     * @param list<string>|null $textSubjects see {@see DtoValidator::readingScalarsFromStringsBelow()}
     */
    public function __construct(
        public readonly DtoValidationRecord $record,
        public readonly DtoClassRules $classRules,
        public readonly DtoWireSchemas $wireSchemas,
        public readonly DtoScalarKeywords $scalars,
        private readonly DtoCompositionKeywords $composition,
        private readonly DtoObjectKeywords $objects,
        private readonly DtoArrayKeywords $arrays,
        public readonly bool $emptyArrayIsJsonArray,
        private readonly bool $judgesTheWire,
        public readonly bool $judgesAResponse,
        private bool $scalarsFromStrings,
        private readonly ?array $textSubjects,
        /**
         * The JSON objects a class's wire schema (`x-php-schema-of`) accepted, kept by the validator that judges a body
         * decoded here, across its walks: the reading and the class, and the levels the walk reached below the object.
         * The deserializer asks again about an object the body's walk judged already — which of two members of a
         * union that both hold its keys to build (`DtoUnionTrial::memberTheJudgeTook()`) — at every level of a
         * recursive union, and each asking walked the subtree below anew: depth × width for a valid body. Only an
         * acceptance is kept: it names no subject. Only where the walk below reached {@see REMEMBERED_FROM_WORK} stored
         * nodes, as a verdict is kept. Null for every other reading.
         *
         * @var WeakMap<object, array<string, int>>|null
         */
        private readonly ?WeakMap $acceptedObjects = null,
    ) {
    }

    /**
     * A level of schema nesting a keyword judged without a walk of its own — see {@see $deepestReached}.
     */
    public function reachedDepth(int $depth): void
    {
        if ($depth > $this->deepestReached) {
            $this->deepestReached = $depth;
        }
    }

    /**
     * The non-empty list a union with an `array` member is judging — see {@see $listOfTheArrayMember}.
     *
     * @return list<mixed>|null
     */
    public function listOfTheArrayMember(): ?array
    {
        return $this->listOfTheArrayMember;
    }

    /**
     * Recursion depth is threaded as a parameter (not stored on the instance) so a single
     * shared validator is safe under concurrency (Swoole/RoadRunner/FrankenPHP coroutines).
     *
     * @param array<string, mixed> $constraints
     * @return array<string>
     */
    public function validateConstraints(
        string $subject,
        mixed $value,
        array $constraints,
        int $depth,
        ?bool $hasComposition = null,
        bool $propertyRulesOwnedByDto = true,
    ): array {
        if ($depth > $this->deepestReached) {
            $this->deepestReached = $depth;
        }
        // Guard against pathologically nested schemas exhausting the stack.
        if ($depth >= self::MAX_VALIDATION_DEPTH) {
            // Subject first, then the verb, as every other refusal: `%s:` put the colon inside the quoted name
            // (`param "kind:" schema nesting exceeds …`, 5.3.7).
            return [$this->record->unfinished(sprintf('%s exceeds %d levels of schema nesting', $subject, self::MAX_VALIDATION_DEPTH))];
        }

        if ($constraints === []) {
            return [];
        }

        if (array_key_exists('x-php-def', $constraints)) {
            return $this->definitionVerdict(subject: $subject, value: $value, constraints: $constraints, depth: $depth, propertyRulesOwnedByDto: $propertyRulesOwnedByDto);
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
            ? $this->composition->validateComposition(
                walk: $this,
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
            if (!$this->classRules->isInstanceOfBranchClass(value: $value, className: $constraints['x-php-instanceof'])) {
                $errors[] = $this->record->violation(ValidationError::ClassBranch, $subject, [$this->classRules->describeBranchClass($constraints['x-php-instanceof'])]);
            }
        }

        // type: value must match the declared OpenAPI type.
        if (array_key_exists('type', $constraints) && !$nullAdmitted) {
            $typeConstraint = $constraints['type'];
            // OpenAPI 3.1: type: [string, null] — value must match at least one listed type
            if (is_string($typeConstraint) ? !$this->matchesOpenApiType(value: $value, type: $typeConstraint) : $this->typeRefuses(value: $value, constraints: $constraints)) {
                // An associative array for `array`, an integer past PHP's range, a number past the
                // float range: each named as what it is, not as a bare type failure.
                $errors[] = $this->record->sharedCheckError(DtoSchemaKeywords::typeError($subject, $value, $typeConstraint), $subject);
            }
        }

        if ($isNumeric) {
            // Shared-check sentences: recorded with their subject, so a name that spells a template is
            // not read back as part of the sentence.
            $numberErrors = $this->scalars->validateNumber($subject, $scalar, $constraints);
            // Nothing to record for a number that passes, the common case.
            if ($numberErrors !== []) {
                array_push($errors, ...$this->record->sharedCheckErrors(messages: $numberErrors, subject: $subject));
            }
        }

        if (
            $isString && (array_key_exists('minLength', $constraints)
                || array_key_exists('maxLength', $constraints)
                || array_key_exists('pattern', $constraints)
                || array_key_exists('format', $constraints))
        ) {
            $errors = [...$errors, ...$this->scalars->validateString(record: $this->record, subject: $subject, value: $scalar, constraints: $constraints)];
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
            $errors[] = $this->record->violation(ValidationError::Binary, $subject, [$this->typeToOpenApi($value)]);
        }

        return $errors;
    }

    /**
     * A node naming a definition (`x-php-def`): the definition joins as an `allOf` member — composition,
     * whatever the caller worked out — judged once per value at its subject in this walk (5.4.0).
     *
     * @param array<string, mixed> $constraints
     * @return array<string>
     */
    private function definitionVerdict(string $subject, mixed $value, array $constraints, int $depth, bool $propertyRulesOwnedByDto): array
    {
        // A bare reference — the definition and its owner, nothing beside — is keyed by the two names, and judged as
        // the definition itself, in its place (`depthOfReferenced()`): wrapped in an `allOf`, every level of a
        // recursive body walked a node holding nothing but that member.
        $bare = count($constraints) === 1 || (count($constraints) === 2 && is_string($constraints['x-php-def-of'] ?? null));
        $key = null;
        if (array_key_exists($subject, $this->verdicts)) {
            $key = $this->rememberedKey(propertyRulesOwnedByDto: $propertyRulesOwnedByDto, node: $this->definitionNode(constraints: $constraints, bare: $bare));
            $recalled = $this->rememberedVerdict(subject: $subject, key: $key, value: $value, depth: $depth);
            if ($recalled !== null) {
                return $recalled;
            }
        }
        $reachedBefore = $this->storedNodesReached;
        $deepestOutside = $this->deepestReached;
        $this->deepestReached = $depth;
        $inPlace = $this->wireSchemas->withDefinitionInPlace($constraints);
        $failures = $bare && is_array($inPlace['allOf'][0] ?? null)
            ? $this->validateConstraints($subject, $value, $inPlace['allOf'][0], $this->depthOfReferenced($inPlace['allOf'][0], $depth), propertyRulesOwnedByDto: $propertyRulesOwnedByDto)
            : $this->validateConstraints(
                subject: $subject,
                value: $value,
                constraints: $inPlace,
                depth: $depth,
                hasComposition: true,
                propertyRulesOwnedByDto: $propertyRulesOwnedByDto,
            );
        $reach = $this->deepestBelow(depth: $depth, deepestOutside: $deepestOutside);
        if ($this->worthRemembering(subject: $subject, reachedBefore: $reachedBefore)) {
            $key ??= $this->rememberedKey(propertyRulesOwnedByDto: $propertyRulesOwnedByDto, node: $this->definitionNode(constraints: $constraints, bare: $bare));
            $this->remember(subject: $subject, key: $key, value: $value, failures: $failures, depth: $depth, reach: $reach);
        }

        return $failures;
    }

    /**
     * The depth a schema a bare reference names is judged at — a class's wire schema (`x-php-schema-of`), a
     * definition (`x-php-def`): the reference's own, as the interpreter of the other modes reads a fold in place. A
     * level of the reference cost a level of nesting the class validation of symfony and yii3 never counted, and a
     * body 62 levels deep was refused here and accepted there (5.4.0). A schema that is a bare reference again counts
     * a level, so a chain of them ends.
     *
     * @param array<array-key, mixed> $referenced
     */
    private function depthOfReferenced(array $referenced, int $depth): int
    {
        $chained = count($referenced) === 1 && is_string($referenced['x-php-schema-of'] ?? null)
            || count($referenced) === 2 && is_string($referenced['x-php-def'] ?? null) && is_string($referenced['x-php-def-of'] ?? null);

        return $chained ? $depth + 1 : $depth;
    }

    /**
     * A node naming a definition, as the part of its verdict's key that says which node: a bare reference by its
     * names, anything else serialized.
     *
     * @param array<string, mixed> $constraints
     */
    private function definitionNode(array $constraints, bool $bare): string
    {
        return $bare ? 'x-php-def' . "\x1E" . (string)$constraints['x-php-def'] . "\x1E" . (string)($constraints['x-php-def-of'] ?? '') : serialize($constraints);
    }

    /**
     * The key a stored node's verdict is remembered by at its subject: the reading in force and the node. No depth:
     * a union whose member reaches the same node one composition level deeper (`anyOf: [Node, {allOf: [Node, …]}]`)
     * asked about each subtree at a new depth on every level, and a key holding the depth judged it anew each time —
     * depth × width (5.4.0). The depth is compared instead, see {@see rememberedVerdict()}. The emitted interpreter
     * of the other modes keys its own the same way (path, then reading flags, node).
     */
    private function rememberedKey(bool $propertyRulesOwnedByDto, string $node): string
    {
        return ($propertyRulesOwnedByDto ? '1' : '0') . ($this->scalarsFromStrings ? '1' : '0') . "\x1F" . $node;
    }

    /**
     * How many levels below `$depth` the walk of the stored node judged there reached — {@see $deepestReached} was
     * set to `$depth` when it began — and the deepest level reached outside it restored, this walk's included.
     */
    private function deepestBelow(int $depth, int $deepestOutside): int
    {
        $reach = $this->deepestReached - $depth;
        $this->deepestReached = max($deepestOutside, $this->deepestReached);

        return $reach;
    }

    /**
     * What this walk found judging `$value` by the stored node of `$key` at `$subject`, or null when it has not
     * judged it there (5.4.0). A union of overlapping members that each hold the same recursive node below —
     * `anyOf` of maps of it — walked the value below once per member at every level: N members, depth D, N^D
     * walks, and an invalid body of a few hundred bytes held a worker for minutes. The verdict is the same every
     * time: the walk reads nothing but the value, the constraints, the subject, the depth and the reading in
     * force, all in the key or compared. A value is the one judged when it is identical (`===`) and the union
     * list in force is too. Kept by subject first: most subjects are walked once, and a node at a subject nothing
     * was kept for asks for no key at all (the callers look before they build one).
     *
     * The depth reads only the {@see MAX_VALIDATION_DEPTH} guard: a verdict judged at one depth is the verdict at
     * another where the walk below stays clear of the guard there too — its deepest level, so many levels below the
     * node, is kept with it. One that met the guard is kept under its depth, and reused at that depth only.
     *
     * @return array<string>|null
     */
    private function rememberedVerdict(string $subject, string $key, mixed $value, int $depth): ?array
    {
        foreach ([$key, $depth . "\x1D" . $key] as $atAnyDepth => $kept) {
            $known = $this->verdicts[$subject][$kept] ?? [];
            $knownCount = count($known);
            for ($index = 0; $index < $knownCount; $index += 4) {
                $reach = $known[$index + 3];
                if (
                    $known[$index] === $value && $known[$index + 1] === $this->listOfTheArrayMember
                    && ($atAnyDepth === 1 || $depth + $reach < self::MAX_VALIDATION_DEPTH)
                ) {
                    // Reached all the same: the nodes above count it, and its depth, as they did when it was walked.
                    ++$this->storedNodesReached;
                    $this->deepestReached = max($this->deepestReached, $depth + $reach);

                    /** @var array<string> */
                    return $known[$index + 2];
                }
            }
        }

        return null;
    }

    /**
     * Whether a stored node's walk, begun when {@see $storedNodesReached} stood at `$reachedBefore`, reached
     * {@see REMEMBERED_FROM_WORK} stored nodes below: only then is its verdict kept. A node judged anew costs no
     * more than the nodes below it that were not kept, each fewer than that many: the walk stays linear in the
     * body. Keeping every node held an entry per value of a valid body walked once — 100 MB for 1 MB of JSON.
     * Kept the second time its subject is walked: the first only marks the subject. A valid body walks each
     * subject once and keeps nothing; a union whose members walk the same subtree walks it twice at most, its
     * children kept by then. Counts the node as reached.
     */
    private function worthRemembering(string $subject, int $reachedBefore): bool
    {
        ++$this->storedNodesReached;
        if ($this->storedNodesReached - $reachedBefore <= self::REMEMBERED_FROM_WORK) {
            return false;
        }
        if (!array_key_exists($subject, $this->verdicts)) {
            $this->verdicts[$subject] = [];

            return false;
        }

        return true;
    }

    /**
     * Keeps a stored node's verdict, judged at `$depth` and reaching `$reach` levels below it, for
     * {@see REMEMBERED_VALUES_PER_NODE} values per key at most (the value and a view of it).
     *
     * @param array<string> $failures
     */
    private function remember(string $subject, string $key, mixed $value, array $failures, int $depth, int $reach): void
    {
        // Met the guard: kept under its depth (see rememberedVerdict()).
        $key = $depth + $reach >= self::MAX_VALIDATION_DEPTH ? $depth . "\x1D" . $key : $key;
        if (count($this->verdicts[$subject][$key] ?? []) >= 4 * self::REMEMBERED_VALUES_PER_NODE) {
            return;
        }
        $this->verdicts[$subject][$key][] = $value;
        $this->verdicts[$subject][$key][] = $this->listOfTheArrayMember;
        $this->verdicts[$subject][$key][] = $failures;
        $this->verdicts[$subject][$key][] = $reach;
    }

    /**
     * A string that arrived as text, judged as each value it can be read as — see
     * {@see DtoValidator::readingScalarsFromStrings()}. The candidates are the string itself and its reading as every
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
            $subschemas[] = $this->wireSchemas->wireSchemaOf($schemaOf);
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
     * Whether a string at `$subject` is read as text — see {@see DtoValidator::readingScalarsFromStringsBelow()}.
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
     * A string as the scalar `$type` asks for, where it spells one — see {@see DtoValidator::readingScalarsFromStrings()}.
     */
    private static function scalarFromString(string $value, mixed $type): mixed
    {
        return DtoServiceSupport::scalarFromString($value, $type);
    }

    /**
     * A `$ref` to a generated class in a WIRE schema: the raw value against that class's own wire schema.
     *
     * @return array<string>
     */
    private function validateAgainstWireSchemaOf(string $subject, mixed $value, string $schemaOf, int $depth): array
    {
        // Judged once per value at its subject, as a definition is: a recursive union asks every branch
        // about the same subtree, and each branch asking again doubled the work at every level.
        $key = $this->rememberedKey(propertyRulesOwnedByDto: false, node: 'x-php-schema-of' . "\x1E" . $schemaOf);
        $accepted = $value instanceof stdClass && $this->acceptedObjects !== null && $this->listOfTheArrayMember === null ? $this->acceptedObjects : null;
        $acceptedReach = $accepted === null ? null : ($accepted[$value] ?? [])[$key] ?? null;
        if ($acceptedReach !== null && $depth + $acceptedReach < self::MAX_VALIDATION_DEPTH) {
            ++$this->storedNodesReached;
            $this->deepestReached = max($this->deepestReached, $depth + $acceptedReach);

            return [];
        }
        if (array_key_exists($subject, $this->verdicts)) {
            $recalled = $this->rememberedVerdict(subject: $subject, key: $key, value: $value, depth: $depth);
            if ($recalled !== null) {
                return $recalled;
            }
        }
        $reachedBefore = $this->storedNodesReached;
        $deepestOutside = $this->deepestReached;
        $this->deepestReached = $depth;
        $wire = $this->wireSchemas->wireSchemaOf($schemaOf);
        $wireErrors = match (true) {
            $wire === false => [$this->record->violation(ValidationError::FalseSchema, $subject)],
            is_array($wire) => [
                ...$this->tagTheBaseDoesNotMap(subject: $subject, value: $value, schemaOf: $schemaOf),
                ...$this->validateConstraints($subject, $value, $wire, $this->depthOfReferenced($wire, $depth), propertyRulesOwnedByDto: false),
            ],
            default => [],
        };
        $reach = $this->deepestBelow(depth: $depth, deepestOutside: $deepestOutside);
        if ($accepted !== null && $wireErrors === [] && $this->storedNodesReached - $reachedBefore >= self::REMEMBERED_FROM_WORK) {
            $accepted[$value] = [...$accepted[$value] ?? [], $key => $reach];
        }
        if ($this->worthRemembering(subject: $subject, reachedBefore: $reachedBefore)) {
            $this->remember(subject: $subject, key: $key, value: $value, failures: $wireErrors, depth: $depth, reach: $reach);
        }

        return $wireErrors;
    }

    /**
     * The refusal of an object whose tag the discriminator base it is read as does not map — the class declares
     * the mapping itself, so the deserializer picks the member by it and refuses a tag it lacks ("invalid
     * discriminator value"), whatever branch of the class's union the object holds by: `validate()` passed
     * `{"t": "ab"}` for `allOf: [$ref Cat, {anyOf: [{required: [t]}], discriminator: {mapping: {c: Cat}}}]` (5.4.0).
     * Nothing for a member that only inherits the mapping, for a value that is no object or has no tag.
     *
     * @return list<string>
     */
    private function tagTheBaseDoesNotMap(string $subject, mixed $value, string $schemaOf): array
    {
        if (!array_key_exists($schemaOf, $this->mappingsDeclared)) {
            $declared = null;
            if (
                class_exists($schemaOf) && method_exists($schemaOf, 'getDiscriminatorMapping') && method_exists($schemaOf, 'getDiscriminatorPropertyName')
                && (new ReflectionMethod($schemaOf, 'getDiscriminatorMapping'))->getDeclaringClass()->getName() === ltrim($schemaOf, '\\')
            ) {
                $property = $schemaOf::getDiscriminatorPropertyName();
                $mapping = $schemaOf::getDiscriminatorMapping();
                $declared = is_string($property) && is_array($mapping) && $mapping !== [] ? ['propertyName' => $property, 'mapping' => $mapping] : null;
            }
            $this->mappingsDeclared[$schemaOf] = $declared;
        }

        return $this->mappingsDeclared[$schemaOf] === null ? [] : $this->tagTheMappingLacks(subject: $subject, value: $value, discriminator: $this->mappingsDeclared[$schemaOf]);
    }

    /**
     * The refusal of an object whose tag a discriminator's `mapping` does not hold — a string or an integer no
     * key names, or a tag of another type — or nothing: no mapping, no object, no tag.
     *
     * @internal read by the composition keywords as well
     * @param array<array-key, mixed> $discriminator
     * @return list<string>
     */
    public function tagTheMappingLacks(string $subject, mixed $value, array $discriminator): array
    {
        $property = $discriminator['propertyName'] ?? null;
        $mapping = $discriminator['mapping'] ?? null;
        $fields = match (true) {
            $value instanceof GeneratedDtoInterface => $this->classRules->objectPayloadForConstraints($value),
            $value instanceof stdClass => get_object_vars($value),
            is_array($value) && !array_is_list($value) => $value,
            default => null,
        };
        if (!is_string($property) || !is_array($mapping) || $mapping === [] || !is_array($fields) || !array_key_exists($property, $fields)) {
            return [];
        }
        $tag = $fields[$property];
        if ($tag instanceof BackedEnum) {
            $tag = $tag->value;
        }

        return (is_string($tag) || is_int($tag)) && array_key_exists((string)$tag, $mapping)
            ? []
            : [$this->record->violation(ValidationError::DiscriminatorValue, $subject, [$property, implode(', ', array_map('strval', array_keys($mapping)))])];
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
            $errors = [...$errors, ...$this->arrays->validateArray(
                walk: $this,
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
            $objectValue = $this->classRules->objectPayloadForConstraints($value);
            if ($objectValue !== null) {
                $errors = [...$errors, ...$this->objects->validateObjectConstraints(
                    walk: $this,
                    subject: $subject,
                    value: $isGeneratedDto ? $this->classRules->withUndeclaredKeysSent(payload: $objectValue, dto: $value) : $objectValue,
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
                        ? $this->classRules->withObjectRulesOwnedByTheDto(dto: $value, constraints: $this->classRules->withPropertyRulesOwnedByTheDto(dto: $value, constraints: $constraints))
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
            return $this->record->sharedCheckErrors(messages: $content['errors'], subject: $subject);
        }

        return [
            ...$this->record->sharedCheckErrors(
                messages: DtoSchemaKeywords::contentShapeErrors(subject: $subject, value: $content['document'], schema: $constraints['contentSchema'], depth: $depth + 1),
                subject: $subject,
            ),
            ...$this->validateConstraints($subject, $content['document'], $constraints['contentSchema'], $depth + 1),
        ];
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
    public function validateUnionBranches(string $subject, mixed $value, array $branches, bool $isOneOf, int $depth): array
    {
        // A non-empty list beside an `array` member is that member's: no other branch reads it as an
        // object keyed 0..n-1 (see validateConstraints()) — not even an object-only one's type gate, which
        // took `[1, 2]` for a map and made `oneOf: [{type: object}, {type: array}]` refuse it twice over.
        if (!$this->classRules->isNonEmptyList($value) || !$this->unionHasListMember($branches)) {
            return $this->composition->validateUnionBranchesOf(walk: $this, subject: $subject, value: $value, branches: $branches, isOneOf: $isOneOf, depth: $depth);
        }
        $listBefore = $this->listOfTheArrayMember;
        /** @var list<mixed> $value */
        $this->listOfTheArrayMember = $value;
        try {
            return $this->composition->validateUnionBranchesOf(walk: $this, subject: $subject, value: $value, branches: $branches, isOneOf: $isOneOf, depth: $depth);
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

    public function matchesOpenApiType(mixed $value, mixed $type): bool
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
     * Whether the `type` of this level refuses the value — the check below, asked ahead of `enum` and
     * `const` so that a value of the wrong type is not refused twice. Null where `nullable: true`
     * admits it passes, as there.
     *
     * @param array<string, mixed> $constraints
     */
    public function typeRefuses(mixed $value, array $constraints): bool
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
     * Whether a `type` admits an object and no array — the one case where a PHP list must be a map.
     */
    public function typePinsObject(mixed $type): bool
    {
        $types = is_string($type) ? [$type] : (is_array($type) ? $type : []);

        return in_array('object', $types, true) && !in_array('array', $types, true);
    }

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
    public static function expandBooleanSubschemas(array $constraints): array
    {
        foreach (array_intersect_key($constraints, self::SUBSCHEMA_KEYS_HOLDING_A_GROUP) as $key => $subschema) {
            if (!self::SUBSCHEMA_KEYS_HOLDING_A_GROUP[$key]) {
                if (is_bool($subschema)) {
                    $constraints[$key] = self::booleanSchemaAsArray($subschema);
                }
                continue;
            }

            // Probed in C first: a group of object schemas — every `properties` of every object — holds no
            // boolean, and walking its members in PHP was most of what this rewrite cost.
            if (!is_array($subschema) || (!in_array(true, $subschema, true) && !in_array(false, $subschema, true))) {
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
     * The count keywords of a raw schema in their canonical form ({@see DtoSchemaKeywords::withCanonicalNumbers()}),
     * the one spelling the shared checks read; untouched when every one of them is an integer already, as a
     * generated DTO always writes them.
     *
     * @param array<string, mixed> $constraints
     * @param list<string> $keywords
     * @return array<array-key, mixed>
     */
    public static function withCanonicalCounts(array $constraints, array $keywords): array
    {
        foreach ($keywords as $keyword) {
            $count = $constraints[$keyword] ?? null;
            if ($count !== null && !is_int($count)) {
                return DtoSchemaKeywords::withCanonicalNumbers($constraints, $keywords);
            }
        }

        return $constraints;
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
}
