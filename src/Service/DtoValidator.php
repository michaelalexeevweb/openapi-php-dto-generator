<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Service;

use OpenapiPhpDtoGenerator\Contract\DtoValidatorInterface;
use OpenapiPhpDtoGenerator\Contract\ValidationMessageTemplatesInterface;
use OpenapiPhpDtoGenerator\Contract\Violation;
use WeakMap;

use function array_map;
use function array_values;
use function count;

/**
 * Judges a value by a schema — a generated DTO's constraints, or a raw JSON Schema / OpenAPI schema — and
 * reports each failure as a sentence and as a {@see Violation}. The façade of the runtime validation: it holds
 * the reading it was asked for and the class-keyed caches, and hands every call to a fresh
 * {@see DtoValidationWalk} with a fresh {@see DtoValidationRecord}, so nothing one call finds outlives it.
 */
final class DtoValidator implements DtoValidatorInterface
{
    /** What a generated class says about a value, read once per class — see {@see DtoClassRules}. */
    private readonly DtoClassRules $classRules;

    /** The wire schemas and definitions a wire schema names, read once per class — see {@see DtoWireSchemas}. */
    private readonly DtoWireSchemas $wireSchemas;

    /** The number and string keywords, with the document patterns translated once — see {@see DtoScalarKeywords}. */
    private readonly DtoScalarKeywords $scalars;

    private readonly DtoCompositionKeywords $composition;

    private readonly DtoObjectKeywords $objects;

    private readonly DtoArrayKeywords $arrays;

    /**
     * @param ValidationMessageTemplatesInterface|null $templates the words failures are reported with; the
     *     default ones (`ValidationError::template()`) without it
     */
    public function __construct(
        private readonly ?ValidationMessageTemplatesInterface $templates = null,
    ) {
        $this->classRules = new DtoClassRules();
        $this->wireSchemas = new DtoWireSchemas();
        $this->scalars = new DtoScalarKeywords();
        $this->composition = new DtoCompositionKeywords();
        $evaluated = new DtoEvaluatedLocations();
        $this->objects = new DtoObjectKeywords(evaluated: $evaluated);
        $this->arrays = new DtoArrayKeywords(evaluated: $evaluated);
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
     * The JSON objects of bodies decoded here that a class's wire schema accepted, by object, then reading and
     * class, with the levels the walk reached below them — see {@see DtoValidationWalk::$acceptedObjects}. Kept by
     * the reading that judges the wire only, for one outermost validation: the caller may change an object
     * between two calls, and an acceptance kept then answered for a value no walk judged — save where
     * {@see keepingAcceptancesAcrossCalls()} asks for longer. A reading made from this one starts its own.
     *
     * @var WeakMap<object, array<string, int>>|null
     */
    private ?WeakMap $acceptedObjects = null;

    /** Whether {@see $acceptedObjects} outlives the call that made it — see {@see keepingAcceptancesAcrossCalls()}. */
    private bool $acceptancesOutliveACall = false;

    /** The validations of this reading running now, one inside another: the outermost one ends the acceptances. */
    private int $openCalls = 0;

    public function __clone()
    {
        $this->acceptedObjects = null;
        $this->openCalls = 0;
    }

    /**
     * This reading, its acceptances kept across calls for the objects alive. Only for objects nobody changes
     * between two calls: {@see DtoWireJudge} asks it for the bodies the deserializer decoded itself, which a
     * union's tie-break asks about again after the body's walk.
     *
     * @internal
     */
    public function keepingAcceptancesAcrossCalls(): self
    {
        $reading = clone $this;
        $reading->acceptancesOutliveACall = true;

        return $reading;
    }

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
        // A record of its own for every call: a validation that runs inside another one leaves the outer
        // one's record as it found it.
        $record = new DtoValidationRecord();
        ++$this->openCalls;
        try {
            $errors = array_values($this->walk($record)->validateConstraints($subject, $value, $constraints, 0));
        } finally {
            --$this->openCalls;
            if ($this->openCalls === 0 && !$this->acceptancesOutliveACall) {
                $this->acceptedObjects = null;
            }
        }
        if ($errors === []) {
            // Nothing found, nothing given up on (a give-up is always among the errors): nothing to finalise.
            return ['errors' => [], 'engineGaveUp' => false, 'violations' => []];
        }
        // The engine's verdict is asked of everything found, the report cut afterwards.
        $engineGaveUp = $record->engineGaveUp($errors);
        if (count($errors) > DtoValidationRecord::MAX_REPORTED_ERRORS) {
            $errors = array_slice($errors, 0, DtoValidationRecord::MAX_REPORTED_ERRORS);
        }
        $violations = [];
        foreach ($errors as $error) {
            $violations[] = $record->recordedViolation($error) ?? DtoServiceSupport::violationReadOff($error);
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
     * The walk of one call, in the reading this validator was asked for.
     */
    private function walk(DtoValidationRecord $record): DtoValidationWalk
    {
        return new DtoValidationWalk(
            record: $record,
            classRules: $this->classRules,
            wireSchemas: $this->wireSchemas,
            scalars: $this->scalars,
            composition: $this->composition,
            objects: $this->objects,
            arrays: $this->arrays,
            emptyArrayIsJsonArray: $this->emptyArrayIsJsonArray,
            judgesTheWire: $this->judgesTheWire,
            judgesAResponse: $this->judgesAResponse,
            scalarsFromStrings: $this->scalarsFromStrings,
            textSubjects: $this->textSubjects,
            acceptedObjects: $this->judgesTheWire ? ($this->acceptedObjects ??= new WeakMap()) : null,
        );
    }
}
