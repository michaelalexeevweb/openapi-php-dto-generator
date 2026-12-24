<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Service;

use Closure;
use DateTimeImmutable;
use ReflectionClass;
use RuntimeException;
use stdClass;
use WeakMap;

use function array_filter;
use function array_is_list;
use function array_key_exists;
use function array_map;
use function array_pop;
use function array_unique;
use function array_values;
use function class_exists;
use function count;
use function get_object_vars;
use function implode;
use function in_array;
use function is_array;
use function is_object;
use function is_string;
use function ltrim;
use function max;
use function method_exists;

/**
 * A union with no discriminator, resolved by trying its members in turn: the first that builds, the one
 * `oneOf` takes alone, the one the wire schema's verdict took — and the memory that keeps a recursive union
 * linear, each nested object hydrated once per class however many branches above ask for it.
 *
 * Holds the state of the trials one call has open, so it is made for each call of the deserializer and
 * never shared; casting a member is the deserializer's `castValue()`, handed in as `$castValue` (`CastValue`).
 *
 * @phpstan-type CastValue Closure(
 *   mixed $value,
 *   string $paramName,
 *   string $typeName,
 *   bool $allowsNull,
 *   string $source,
 *   bool $judged,
 *   ?string $arrayItemType=,
 *   ?string $paramPath=,
 *   bool $schemaAllowsNull=,
 *   ?string $temporalFormat=,
 *   ?string $openApiFormat=,
 *   bool $allowsAssociativeArray=,
 *   bool $arrayItemsNullable=,
 *   ?string $arrayItemTemporalFormat=,
 *   ?string $nestedArrayItemType=,
 *   bool $nestedArrayItemsNullable=,
 *   bool $alsoAllowsJsonList=,
 *   array<array-key, mixed> $constraints=,
 * ): mixed
 *
 * @internal
 */
final class DtoUnionTrial
{
    /**
     * How many union trials are open on the stack — see `castUnionValue()`.
     */
    private int $unionTrialDepth = 0;

    /**
     * What each JSON object came to when hydrated as a given class, while a union trial is open.
     *
     * A union with no discriminator is resolved by trying its branches in turn, and a branch that
     * fails still hydrates everything below it — errors are collected, not raised on the first one.
     * In a recursive union (`A.c` and `B.c` both `A|B`) every level therefore hydrated its subtree
     * once per branch of every level above it: 2^depth, a 300-byte body tying a worker up for
     * minutes. The answer for one object as one class does not depend on which outer branch asked,
     * so it is kept and reused, and each (object, class) is hydrated once — linear again, and the
     * branch chosen is the one chosen before, because every answer is the one it would have been.
     *
     * Keyed by the decoded `stdClass` itself, in a WeakMap: an object id can be reused once the
     * object is gone, an object key cannot. Dropped when the outermost trial ends, so nothing is
     * carried from one value — or one request — to the next.
     *
     * @var WeakMap<stdClass, array<string, object>>|null
     */
    private ?WeakMap $unionTrialResults = null;

    /**
     * The same memory for an object that arrived as a PHP array — form fields, a `deepObject` query
     * parameter, a pre-decoded body — where PHP nests a name up to 64 levels and a recursive union
     * cost 2^depth all the same.
     *
     * An array has no identity to key by, and two sibling values with the same content must still
     * become two DTOs, so the key is where the object sits: the path of nested objects opened since
     * the outermost trial began (`$unionTrialPath`), its own path, the class. Paths are joined with
     * dots, and a map key the client chose may hold a dot itself, so the remembered input is
     * compared as well: an answer is reused only for the very content it was given — which is
     * also why reuse cannot change an answer.
     *
     * @var array<string, array{data: array<string, mixed>, outcome: object}>
     */
    private array $unionTrialArrayResults = [];

    /**
     * The paths of the nested objects being hydrated inside the open union trials, outermost first.
     *
     * @var list<string>
     */
    private array $unionTrialPath = [];

    public function __construct(
        private readonly DtoClassMetadata $metadata,
        private readonly DtoScalarCasting $scalars,
        private readonly DtoUnionSchema $unions,
        private readonly DtoWireJudge $judge,
    ) {
    }

    /**
     * Casts a pre-resolved raw value to one of the given union types.
     *
     * @param array<int, string> $typeNames
     * @param ReflectionClass<object>|null $dtoReflection null for the members of a union interface,
     *     which are classes and need no temporal format read off the owner
     * @param array<array-key, mixed> $unionConstraints the union's own constraints, whose class branches
     *     may list `required` names the class does not declare
     * @param CastValue $castValue
     */
    public function castUnionValue(
        Closure $castValue,
        string $paramName,
        array $typeNames,
        mixed $rawValue,
        bool $rawWasProvided,
        string $rawSource,
        bool $judged,
        ?string $arrayItemType,
        bool $schemaAllowsNull,
        ?ReflectionClass $dtoReflection,
        ?string $openApiFormat,
        bool $allowsAssociativeArray,
        bool $alsoAllowsJsonList = false,
        bool $arrayItemsNullable = false,
        ?string $arrayItemTemporalFormat = null,
        ?string $nestedArrayItemType = null,
        bool $nestedArrayItemsNullable = false,
        bool $exactlyOne = false,
        array $unionConstraints = [],
    ): mixed {
        // A missing value here always belongs to a required parameter: optional
        // missing params are short-circuited in deserialize() before this call,
        // so nullability must not suppress the error (required + nullable means
        // the key must be present, its value may be null).
        if (!$rawWasProvided) {
            throw new RuntimeException(
                message: "Required parameter \"{$paramName}\" not found in request.",
            );
        }

        // Opens a trial: nested objects hydrated from here down are remembered, see
        // `$unionTrialResults`. Closed in `finally`, so a branch that throws still closes it.
        $this->unionTrialDepth++;
        try {
            return $this->castFirstMatchingUnionBranch(
                paramName: $paramName,
                typeNames: $typeNames,
                rawValue: $rawValue,
                rawSource: $rawSource,
                judged: $judged,
                arrayItemType: $arrayItemType,
                schemaAllowsNull: $schemaAllowsNull,
                dtoReflection: $dtoReflection,
                openApiFormat: $openApiFormat,
                allowsAssociativeArray: $allowsAssociativeArray,
                alsoAllowsJsonList: $alsoAllowsJsonList,
                arrayItemsNullable: $arrayItemsNullable,
                arrayItemTemporalFormat: $arrayItemTemporalFormat,
                nestedArrayItemType: $nestedArrayItemType,
                nestedArrayItemsNullable: $nestedArrayItemsNullable,
                exactlyOne: $exactlyOne,
                unionConstraints: $unionConstraints,
                castValue: $castValue,
            );
        } finally {
            $this->unionTrialDepth--;
            if ($this->unionTrialDepth === 0) {
                $this->unionTrialResults = null;
                $this->unionTrialArrayResults = [];
            }
        }
    }

    /**
     * The branch loop of `castUnionValue()`: the first type the value casts to wins, in declaration
     * order; when none does, every branch's complaint is reported.
     *
     * Under `oneOf` (`$exactlyOne`) a CLASS that accepted the value does not end the loop: every later
     * class member is tried on the same raw value, and a second one that accepts it refuses the value.
     * Building the first and stopping let `{"cat": 1, "dog": 2}` through `oneOf: [$ref Olive, $ref Teal]`
     * as an Olive, `dog` dropped — the validator judges a class branch by the object it is handed and
     * never saw the raw value Teal would also have taken. A scalar member keeps first-match: a query
     * string casts to more than one of them, and the validator counts those on the JSON value.
     *
     * @param array<int, string> $typeNames
     * @param ReflectionClass<object>|null $dtoReflection
     * @param array<array-key, mixed> $unionConstraints
     * @param CastValue $castValue
     */
    private function castFirstMatchingUnionBranch(
        Closure $castValue,
        string $paramName,
        array $typeNames,
        mixed $rawValue,
        string $rawSource,
        bool $judged,
        ?string $arrayItemType,
        bool $schemaAllowsNull,
        ?ReflectionClass $dtoReflection,
        ?string $openApiFormat,
        bool $allowsAssociativeArray,
        bool $alsoAllowsJsonList,
        bool $arrayItemsNullable,
        ?string $arrayItemTemporalFormat,
        ?string $nestedArrayItemType,
        bool $nestedArrayItemsNullable,
        bool $exactlyOne = false,
        array $unionConstraints = [],
        bool $passesOver = true,
    ): mixed {
        $givenConstraints = $unionConstraints;
        $wrapped = $this->unions->nullWrappedOneOf($unionConstraints);
        $unionConstraints = is_array($wrapped) ? $wrapped : $unionConstraints;
        $errors = [];
        $matched = false;
        $match = null;
        $matchedBranch = null;
        $candidates = [];
        $textFallback = null;
        $attempt = $this->unionMemberAttempt(
            rawValue: $rawValue,
            paramName: $paramName,
            rawSource: $rawSource,
            judged: $judged,
            arrayItemType: $arrayItemType,
            schemaAllowsNull: $schemaAllowsNull,
            dtoReflection: $dtoReflection,
            openApiFormat: $openApiFormat,
            allowsAssociativeArray: $allowsAssociativeArray,
            alsoAllowsJsonList: $alsoAllowsJsonList,
            arrayItemsNullable: $arrayItemsNullable,
            arrayItemTemporalFormat: $arrayItemTemporalFormat,
            nestedArrayItemType: $nestedArrayItemType,
            nestedArrayItemsNullable: $nestedArrayItemsNullable,
            unionConstraints: $unionConstraints,
            castValue: $castValue,
        );
        // Under `anyOf`, a branch that is a `oneOf` of classes still takes exactly one of them.
        $oneOfGroups = $exactlyOne ? [] : $this->unions->nestedOneOfGroups($unionConstraints);
        $failedGroups = [];
        // A judged value passes over a member it cannot be built as (see `surelyRefuses()`): its refusal is
        // only ever read when no member is taken, and then the loop runs again, every member attempted.
        $passesOver = $passesOver && $judged;
        $passedOver = false;
        foreach ($typeNames as $typeName) {
            if ($matched && !$this->unions->isObjectUnionMember($typeName)) {
                continue;
            }
            // A member of the same `oneOf` branch as the one already matched — the nested `anyOf` it
            // and that one came from — can add no second match.
            $branch = $this->unions->oneOfBranchOfMember(typeName: $typeName, unionConstraints: $unionConstraints);
            if ($matched && $branch === $matchedBranch) {
                continue;
            }
            $group = $this->unions->nestedOneOfGroupOf(typeName: $typeName, groups: $oneOfGroups);
            if ($group !== null && in_array($group, $failedGroups, true)) {
                continue;
            }
            if ($passesOver && $this->surelyRefuses(typeName: $typeName, rawValue: $rawValue, rawSource: $rawSource)) {
                $passedOver = true;

                continue;
            }
            $built = $attempt($typeName);
            if ($built['error'] !== null) {
                if (!$matched) {
                    $errors[] = $built['error'];
                }

                continue;
            }
            $cast = $built['cast'];
            // The wire schema judged the body already: which members match is its question, answered.
            // Building only needs a member that HOLDS the value: of the classes that build, the one that
            // declares the most keys the value sent, the first such in order. The first that built lost what
            // it does not declare — `{"y": 1}` built as `One`, which has no `y`, was written back as `{}`.
            if ($judged) {
                // A text value (query, path, header, cookie, form) was judged as the scalar it spells where a
                // branch takes that scalar (`DtoValidator::validateTextScalar()`): `"7"` for `oneOf: [integer,
                // string]` is the integer. The string member is the last resort, after every member that reads it.
                if (is_string($cast) && is_string($rawValue) && $rawSource !== 'json' && $textFallback === null && $this->unions->unionReadsTextAsScalar($typeNames)) {
                    $textFallback = [$cast];

                    continue;
                }
                if (!is_object($cast) || !$this->unions->isObjectUnionMember($typeName)) {
                    return $cast;
                }
                $held = $this->keysHeldBy(dto: $cast, rawValue: $rawValue);
                if ($held === null) {
                    return $cast;
                }
                $candidates[] = ['cast' => $cast, 'held' => $held, 'type' => $typeName];

                continue;
            }
            if ($matched) {
                throw new RuntimeException(
                    message: $this->scalars->finalizeParamMessage("param \"{$paramName}\" matches more than one allowed oneOf branch"),
                );
            }
            // A null, where the schema allows one, is no member at all: every class "accepts" it.
            if (!$exactlyOne || !is_object($cast) || !$this->unions->isObjectUnionMember($typeName)) {
                // The `oneOf` branch this class came from fails when another of its classes accepts the
                // value too: read as the `anyOf` alone, the first one built was taken and `{"size": 0}`,
                // which two members of `anyOf: [{oneOf: [{…}, $ref Plate]}, {type: boolean}]` accept, passed.
                if ($group !== null && is_object($cast) && $this->anotherGroupMemberBuilds(groupMembers: $oneOfGroups[$group], typeName: $typeName, typeNames: $typeNames, attempt: $attempt)) {
                    $failedGroups[] = $group;
                    $errors[] = "param \"{$paramName}\" matches more than one allowed oneOf branch";

                    continue;
                }

                return $cast;
            }
            $matched = true;
            $match = $cast;
            $matchedBranch = $branch;
        }
        if ($matched) {
            return $match;
        }
        if ($passedOver && $candidates === [] && $textFallback === null) {
            // Nothing taken: the refusal lists every member's complaint, the ones passed over included.
            return $this->castFirstMatchingUnionBranch(
                castValue: $castValue,
                paramName: $paramName,
                typeNames: $typeNames,
                rawValue: $rawValue,
                rawSource: $rawSource,
                judged: $judged,
                arrayItemType: $arrayItemType,
                schemaAllowsNull: $schemaAllowsNull,
                dtoReflection: $dtoReflection,
                openApiFormat: $openApiFormat,
                allowsAssociativeArray: $allowsAssociativeArray,
                alsoAllowsJsonList: $alsoAllowsJsonList,
                arrayItemsNullable: $arrayItemsNullable,
                arrayItemTemporalFormat: $arrayItemTemporalFormat,
                nestedArrayItemType: $nestedArrayItemType,
                nestedArrayItemsNullable: $nestedArrayItemsNullable,
                exactlyOne: $exactlyOne,
                unionConstraints: $givenConstraints,
                passesOver: false,
            );
        }

        return $this->unionCastWithoutAMatch(candidates: $candidates, textFallback: $textFallback, errors: $errors, rawValue: $rawValue, rawSource: $rawSource);
    }

    /**
     * Whether building `$typeName` from a JSON value is sure to fail, so a judged trial need not pay for the
     * attempt — its exception and its message, a stack deep and a refusal long, once per member per value.
     * Only what the build itself refuses first and alone: a scalar member offered an object or an array,
     * and a generated class (no discriminator to route the value elsewhere) offered an object that leaves
     * out a property it requires, has no default for and reads from the body. A nested object is built
     * from that object alone, so the property cannot come from anywhere else.
     */
    private function surelyRefuses(string $typeName, mixed $rawValue, string $rawSource): bool
    {
        if ($rawSource !== 'json' || (!$rawValue instanceof stdClass && !is_array($rawValue))) {
            return false;
        }
        if (in_array($typeName, ['int', 'float', 'string', 'bool'], true)) {
            return true;
        }
        $class = ltrim($typeName, '\\');
        if (!class_exists($class) || $this->metadata->resolveTypeKind($class) !== 'dto' || method_exists($class, 'getDiscriminatorMapping')) {
            return false;
        }
        $fields = $rawValue instanceof stdClass ? get_object_vars($rawValue) : $rawValue;
        foreach ($this->metadata->metaOf($class)['params'] as $param) {
            if (
                $param['isRequired']
                && !$param['hasDefaultValue']
                && !$param['readOnly']
                && $param['sourceConstraint'] === null
                && !array_key_exists($param['requestFieldName'], $fields)
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * What a union is cast to when no member ended the branch loop: the member the judge took, of those
     * that built a judged value; else the text kept as the last resort; else every branch's complaint.
     *
     * @param list<array{cast: object, held: int, type: string}> $candidates
     * @param array{0: string}|null $textFallback
     * @param list<string> $errors
     */
    private function unionCastWithoutAMatch(array $candidates, ?array $textFallback, array $errors, mixed $rawValue, string $rawSource): mixed
    {
        if ($candidates !== []) {
            return $this->memberTheJudgeTook(candidates: $candidates, rawValue: $rawValue, rawSource: $rawSource);
        }
        if ($textFallback !== null) {
            return $textFallback[0];
        }

        throw new RuntimeException(implode("\n", array_values(array_unique(DtoServiceSupport::finalizeMessages($errors, 'param "')))));
    }

    /**
     * Whether another class of the `oneOf` group `$typeName` came from, one the union lists, builds from
     * the raw value as well.
     *
     * @param list<string> $groupMembers
     * @param array<int, string> $typeNames
     * @param Closure(string): array{cast: mixed, error: string|null} $attempt
     */
    private function anotherGroupMemberBuilds(array $groupMembers, string $typeName, array $typeNames, Closure $attempt): bool
    {
        foreach ($groupMembers as $sibling) {
            if ($sibling === ltrim($typeName, '\\') || !in_array($sibling, array_map(static fn(string $name): string => ltrim($name, '\\'), $typeNames), true)) {
                continue;
            }
            if ($attempt($sibling)['error'] === null) {
                return true;
            }
        }

        return false;
    }

    /**
     * Builds one member of a union from the raw value: the member, or the message it was refused with.
     *
     * @param ReflectionClass<object>|null $dtoReflection
     * @param array<array-key, mixed> $unionConstraints
     * @param CastValue $castValue
     * @return Closure(string): array{cast: mixed, error: string|null}
     */
    private function unionMemberAttempt(
        mixed $rawValue,
        string $paramName,
        string $rawSource,
        bool $judged,
        ?string $arrayItemType,
        bool $schemaAllowsNull,
        ?ReflectionClass $dtoReflection,
        ?string $openApiFormat,
        bool $allowsAssociativeArray,
        bool $alsoAllowsJsonList,
        bool $arrayItemsNullable,
        ?string $arrayItemTemporalFormat,
        ?string $nestedArrayItemType,
        bool $nestedArrayItemsNullable,
        array $unionConstraints,
        Closure $castValue,
    ): Closure {
        return function (string $typeName) use (
            $rawValue,
            $paramName,
            $rawSource,
            $judged,
            $arrayItemType,
            $schemaAllowsNull,
            $dtoReflection,
            $openApiFormat,
            $allowsAssociativeArray,
            $alsoAllowsJsonList,
            $arrayItemsNullable,
            $arrayItemTemporalFormat,
            $nestedArrayItemType,
            $nestedArrayItemsNullable,
            $unionConstraints,
            $castValue,
        ): array {
            $temporalFormat = $typeName === DateTimeImmutable::class && $dtoReflection !== null
                ? $this->metadata->resolveTemporalFormat(
                    reflection: $dtoReflection,
                    paramName: $paramName,
                    openApiFormat: $openApiFormat,
                )
                : null;
            try {
                $cast = $castValue(
                    value: $rawValue,
                    paramName: $paramName,
                    typeName: $typeName,
                    allowsNull: false,
                    source: $rawSource,
                    judged: $judged,
                    arrayItemType: $arrayItemType,
                    paramPath: $paramName,
                    schemaAllowsNull: $schemaAllowsNull,
                    temporalFormat: $temporalFormat,
                    openApiFormat: $openApiFormat,
                    allowsAssociativeArray: $allowsAssociativeArray,
                    alsoAllowsJsonList: $alsoAllowsJsonList,
                    arrayItemsNullable: $arrayItemsNullable,
                    arrayItemTemporalFormat: $arrayItemTemporalFormat,
                    nestedArrayItemType: $nestedArrayItemType,
                    nestedArrayItemsNullable: $nestedArrayItemsNullable,
                    constraints: $this->unions->unionInterfaceBranch(typeName: $typeName, unionConstraints: $unionConstraints),
                );
            } catch (RuntimeException $e) {
                return ['cast' => null, 'error' => $e->getMessage()];
            }
            // A class has no slot for a `required` name its branch does not declare: built, it says
            // nothing about that name, and the raw value answers instead.
            $missingName = is_object($cast) ? $this->unions->missingUndeclaredRequiredName($typeName, $unionConstraints, $rawValue) : null;

            return $missingName !== null
                ? ['cast' => null, 'error' => "param \"{$paramName}\".{$missingName} is required"]
                : ['cast' => $cast, 'error' => null];
        };
    }

    /**
     * Of the members that built a judged value, the one to keep: the one that declares the most keys the value
     * sent, and of those, the first whose own wire schema accepts the value — the union passed through it.
     * Keys alone took the first of equals, maybe one that refuses the value: `{"a": [1]}` for `anyOf:
     * [{properties: {b: …}, additionalProperties: {type: object}}, {properties: {a: {type: array}}}]` was built
     * as the first, its map turning `[1]` into `{"0": 1}`. Keys still come first: a member's own schema may
     * be stricter than the union it was flattened from, and one that keeps fewer keys loses what the value sent.
     *
     * @param non-empty-list<array{cast: object, held: int, type: string}> $candidates
     */
    private function memberTheJudgeTook(array $candidates, mixed $rawValue, string $rawSource): object
    {
        $most = max(array_column($candidates, 'held'));
        $equals = array_values(array_filter($candidates, static fn(array $candidate): bool => $candidate['held'] === $most));
        if (count($equals) === 1) {
            return $equals[0]['cast'];
        }
        foreach ($equals as $candidate) {
            if (!$this->judge->wireVerdictOf(value: $rawValue, type: $candidate['type'], subject: 'value', nullable: false, decodedHere: $rawSource === 'json')->refuses()) {
                return $candidate['cast'];
            }
        }

        return $equals[0]['cast'];
    }

    /**
     * How many keys of the raw object `$dto` holds: those its class declares, or every one where it keeps the
     * keys it does not declare (`withUndeclaredProperties()`). Null where the raw value is no object.
     */
    private function keysHeldBy(object $dto, mixed $rawValue): ?int
    {
        $fields = $rawValue instanceof stdClass ? get_object_vars($rawValue) : $rawValue;
        if (!is_array($fields) || ($fields !== [] && array_is_list($fields))) {
            return null;
        }
        if (method_exists($dto, 'withUndeclaredProperties')) {
            return count($fields);
        }
        $declared = $this->metadata->declaredWireNamesOf($dto::class);

        return count(array_intersect_key($fields, $declared));
    }

    /**
     * Whether a union trial is open: nested objects hydrated now are remembered, see {@see hydrateOnce()}.
     */
    public function isOpen(): bool
    {
        return $this->unionTrialDepth > 0;
    }

    /**
     * One nested object hydrated as `$dtoClass` by `$build`, inside an open union trial: the outcome — the
     * DTO, or the refusal — is remembered for the decoded object it came from, or for the position of an
     * array, and reused when another branch above asks the same question; see `$unionTrialResults` and
     * `$unionTrialArrayResults`. The refusal is kept WITHOUT the path, which belongs to the asker.
     *
     * @template T of object
     * @param array<string, mixed> $data
     * @param class-string<T> $dtoClass
     * @param Closure(array<string, mixed> $data, class-string<T> $dtoClass, string $source, bool $judged): T $build the deserializer's
     *        `deserializeFromArray()`
     * @return T
     */
    public function hydrateOnce(
        ?stdClass $decoded,
        array $data,
        string $dtoClass,
        string $source,
        string $paramPath,
        bool $judged,
        Closure $build,
    ): object {
        $resultKey = $dtoClass . '|' . $source;
        $positionKey = implode("\0", [...$this->unionTrialPath, $paramPath, $resultKey]);
        $known = null;
        if ($decoded !== null) {
            $known = $this->unionTrialResults !== null
                ? ($this->unionTrialResults[$decoded] ?? [])[$resultKey] ?? null
                : null;
        } else {
            $remembered = $this->unionTrialArrayResults[$positionKey] ?? null;
            // `===` on two arrays is a pointer compare when both are the one array the parent was
            // given, which is the case every branch above asks about; a full compare only on a
            // dotted-key clash.
            if ($remembered !== null && $remembered['data'] === $data) {
                $known = $remembered['outcome'];
            }
        }
        if ($known instanceof RuntimeException) {
            throw new RuntimeException(
                message: $this->scalars->prependParamPath(message: $known->getMessage(), prefix: $paramPath),
                previous: $known,
            );
        }
        if ($known instanceof $dtoClass) {
            return $known;
        }

        $this->unionTrialPath[] = $paramPath;
        try {
            $outcome = $build(data: $data, dtoClass: $dtoClass, source: $source, judged: $judged);
        } catch (RuntimeException $e) {
            $outcome = $e;
        } finally {
            array_pop($this->unionTrialPath);
        }

        if ($decoded !== null) {
            $results = $this->unionTrialResults ??= new WeakMap();
            $results[$decoded] = [...($results[$decoded] ?? []), $resultKey => $outcome];
        } else {
            $this->unionTrialArrayResults[$positionKey] = ['data' => $data, 'outcome' => $outcome];
        }

        if ($outcome instanceof RuntimeException) {
            throw new RuntimeException(
                message: $this->scalars->prependParamPath(message: $outcome->getMessage(), prefix: $paramPath),
                previous: $outcome,
            );
        }

        return $outcome;
    }
}
