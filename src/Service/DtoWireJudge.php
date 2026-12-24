<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Service;

use Closure;
use OpenapiPhpDtoGenerator\Contract\DtoValidatorInterface;
use OpenapiPhpDtoGenerator\Contract\ValidationError;
use OpenapiPhpDtoGenerator\Contract\ValidationFailedException;
use OpenapiPhpDtoGenerator\Contract\Violation;
use RuntimeException;
use stdClass;
use Symfony\Component\HttpFoundation\Request;

use function array_diff_key;
use function array_is_list;
use function array_key_exists;
use function array_map;
use function array_values;
use function class_exists;
use function explode;
use function is_array;
use function is_callable;
use function ltrim;
use function method_exists;
use function preg_match;
use function preg_replace_callback;
use function rtrim;
use function sprintf;
use function str_starts_with;
use function strlen;
use function strpos;
use function substr;
use function trim;

/**
 * Judges what a request carries by the class's wire schema before anything is built, and turns the
 * validator's verdict into the deserializer's refusal: the body alone (`getOpenApiSchema()`), every source
 * together (`getOpenApiRequestSchema()`), one value of a union or a collection — each subject renamed to the
 * field it names, a value no style could decode refused in the request's own words.
 *
 * Holds the two readings of the configured validator it judges with, built on first use and shared by
 * every call of the deserializer it serves.
 *
 * @phpstan-import-type ParamMeta from DtoClassMetadata
 *
 * @internal
 */
final class DtoWireJudge
{
    /** The validator a request's values are judged with: the configured one, reading parameter text as scalars. */
    private ?DtoValidatorInterface $requestValidator = null;

    /** The validator a wire schema judges the decoded body with: the decoded-body reading of the configured one. */
    private ?DtoValidatorInterface $wireValidator = null;

    public function __construct(
        private readonly DtoValidatorInterface $constraintValidator,
        private readonly DtoClassMetadata $metadata,
    ) {
    }

    /**
     * Builds both readings now, so every copy of the deserializer that shares this judge shares them, and
     * the rule caches they keep.
     */
    public function prepareReadings(): void
    {
        $this->wireValidator ??= $this->wireReading();
        $this->requestValidator ??= $this->constraintValidator->readingScalarsFromStrings();
    }

    /**
     * The configured validator's wire reading, its acceptances kept across the calls of one deserialization where
     * it offers that (`keepingAcceptancesAcrossCalls()`): the values it judges are the deserializer's own
     * decoding, changed by nobody, and a union's tie-break asks again about an object the body's walk accepted.
     */
    private function wireReading(): DtoValidatorInterface
    {
        $reading = $this->constraintValidator->judgingTheWire();
        if (!method_exists($reading, 'keepingAcceptancesAcrossCalls')) {
            return $reading;
        }
        $kept = $reading->keepingAcceptancesAcrossCalls();

        return $kept instanceof DtoValidatorInterface ? $kept : $reading;
    }

    /**
     * A wire schema's refusal, its subject named as every other message names a field: a property is
     * `param "name"`, what lies below it follows the name; the body as a whole stays `body`. The words are
     * the validator's own — the one source of messages, whichever spelling of the schema refused.
     *
     * The validator writes a name holding a dot, a bracket or a space in quotes
     * (`DtoSchemaKeywords::memberSubject()`), so the property is read off the path, never guessed: before
     * 5.3 the longest name the body knew won, and `{"pc": {"comment": 1}}` beside a property named
     * `pc.comment` was refused as `param "pc.comment"`.
     */
    public function namedAsAField(string $error): string
    {
        if (!str_starts_with($error, 'body.')) {
            return $error;
        }
        $rest = substr($error, strlen('body.'));
        $member = DtoServiceSupport::firstMemberOf($rest);
        if ($member === null) {
            return $error;
        }

        return 'param ' . DtoServiceSupport::quotedName($member['name']) . substr($rest, strlen($member['spelled']));
    }

    /**
     * Judges the body by the class's wire schema (`getOpenApiSchema()`) before anything is built, and
     * refuses it there. True when the class has one, the body passed and every property is read from it: the
     * building that follows only holds the value. False for a class without one, which is judged as it is
     * built, as before.
     *
     * A property may be read from another source — a request attribute first, the query string, an upload
     * or a form field where the JSON body leaves it out — and the wire schema describes the JSON body alone.
     * Whatever a property is filled from is judged by the same schema, so such a request is judged again
     * as it is built, over the values each source gave ({@see refuseUnlessWireSchemaAccepts()}): alone,
     * where a source supplies a property the body lacks — the body by itself may then miss a `required`
     * name — and after the body's own verdict, where an attribute stands in for a key the body carries.
     * There the body's own values are still read as JSON, the others as text ({@see judgeRequestByWireSchema()}).
     * 5.3.12 and before did so only for a class without `getRequestBodyMediaTypes()` and only for the
     * query and the form: a class declaring JSON beside a form media type built a query or form value
     * unjudged, and every class a request attribute.
     *
     * @param array<string, mixed> $bodyData
     * @param array{attributes?: array<array-key, mixed>, fallbacks?: array<array-key, mixed>} $otherSources
     *        the values the request carries for the class's properties outside the body —
     *        {@see valuesBesideTheBody()}
     */
    public function judgeByWireSchema(string $dtoClass, array $bodyData, array $otherSources = []): bool
    {
        if (!is_callable([$dtoClass, 'getOpenApiSchema'])) {
            return false;
        }
        /** @var array<string, mixed>|bool $wire */
        $wire = $dtoClass::getOpenApiSchema();
        $attributes = $otherSources['attributes'] ?? [];
        // A property another source fills where the body leaves it out: the body alone may miss a `required`
        // name, an `anyOf` of them, `minProperties`, a discriminator's tag — it is judged with every source.
        if (array_diff_key($attributes + ($otherSources['fallbacks'] ?? []), $bodyData) !== []) {
            return false;
        }
        // The body as the object it was sent as: keyed by names, an empty one `{}`.
        $body = (object)$bodyData;
        // The reading of a body decoded here and not built yet.
        $wireValidator = $this->wireValidator ??= $this->wireReading();
        // Null while the body is accepted, the common case: no verdict is made for it.
        $verdict = null;
        if ($wire === false) {
            $violation = new Violation(error: ValidationError::FalseSchema, subject: 'body');
            $verdict = DtoVerdict::ofJudge(refusals: [['message' => (string)$violation, 'violation' => $violation]], engineGaveUp: false);
        } elseif ($wire !== true) {
            // The engine's verdict counts here as everywhere: a pattern it gave up on is a refusal.
            $judged = $wireValidator->validateReportingViolations(subject: 'body', value: $body, constraints: $wire);
            // Nothing to rename on an accepted body, the common case.
            if ($judged['errors'] !== [] || $judged['engineGaveUp']) {
                $verdict = DtoVerdict::ofJudge(refusals: self::renamedRefusals(
                    messages: $judged['errors'],
                    violations: $judged['violations'],
                    rename: fn(string $subject): string => $this->namedAsAField(error: $subject),
                ), engineGaveUp: $judged['engineGaveUp']);
            }
        }
        if ($verdict !== null && $verdict->refuses()) {
            throw $verdict->exception();
        }

        // An attribute stands in for a key of the body just accepted: the values are judged once more, as built.
        return $attributes === [];
    }

    /**
     * A judge's refusals, each subject renamed by `$rename` — in the violation and in its sentence alike, so a
     * template of the application's that does not open with the subject names the field as the violation
     * does. A sentence no violation was recorded for is {@see unreadable()}.
     *
     * @param array<string> $messages the sentences, in the application's words where it gave its own
     * @param list<Violation> $violations one per sentence, in the same order, where they were recorded
     * @param Closure(string): string $rename
     * @return list<array{message: string, violation: Violation}>
     */
    public static function renamedRefusals(array $messages, array $violations, Closure $rename): array
    {
        $refusals = [];
        foreach (array_values($messages) as $index => $message) {
            $violation = $violations[$index] ?? self::unreadable($message)[0]['violation'];
            $subject = $rename($violation->subject);
            $at = $violation->subject === '' ? false : strpos($message, $violation->subject);
            $refusals[] = [
                'message' => $at === false ? $rename($message) : substr_replace($message, $subject, $at, strlen($violation->subject)),
                'violation' => new Violation(error: $violation->error, subject: $subject, params: $violation->params),
            ];
        }

        return $refusals;
    }

    /**
     * Refusals for values a parameter style or an encoding could not decode — the request's own sentences, not a
     * schema's: one per line, each `ValidationError::Unreadable` with the sentence whole, its subject the
     * parameter it names (`body` where it names none).
     *
     * @return list<array{message: string, violation: Violation}>
     */
    private static function unreadable(string ...$messages): array
    {
        $refusals = [];
        foreach ($messages as $message) {
            foreach (explode("\n", $message) as $line) {
                if (trim($line) === '') {
                    continue;
                }
                // The name as quoted, escapes and all (`param "q\"x"`): read to the quote that ends it.
                $subject = preg_match('/^(?:param|parameter) ("(?:[^"\\\]|\\\.)*")/i', $line, $named) === 1 ? 'param ' . $named[1] : 'body';
                $refusals[] = [
                    'message' => $line,
                    'violation' => new Violation(error: ValidationError::Unreadable, subject: $subject, params: [rtrim($line)]),
                ];
            }
        }

        return $refusals;
    }

    /**
     * The verdict of a value's wire schema, given before it is built: the class's (`getOpenApiSchema()`) or
     * the union's (`OPENAPI_UNION_WIRE_SCHEMA`). Not applied where the type has none — a scalar, a class
     * generated without one, a null the caller allows — and the value is judged as it is built, as before.
     *
     * @param bool $decodedHere whether this service decoded the value itself, its objects `\stdClass`
     */
    public function wireVerdictOf(mixed $value, string $type, string $subject, bool $nullable, bool $decodedHere): DtoVerdict
    {
        if ($nullable && $value === null) {
            return DtoVerdict::notApplied();
        }
        $wire = match (true) {
            interface_exists($type) => defined($type . '::OPENAPI_UNION_WIRE_SCHEMA') ? constant($type . '::OPENAPI_UNION_WIRE_SCHEMA') : null,
            class_exists($type) && is_callable([$type, 'getOpenApiSchema']) => ['x-php-schema-of' => ltrim($type, '\\')],
            default => null,
        };
        if ($wire === null || $wire === true) {
            return $wire === null ? DtoVerdict::notApplied() : DtoVerdict::accepted();
        }
        if (!is_array($wire)) {
            $violation = new Violation(error: ValidationError::FalseSchema, subject: $subject);

            return DtoVerdict::ofJudge(refusals: [['message' => (string)$violation, 'violation' => $violation]], engineGaveUp: false);
        }
        $validator = $decodedHere
            ? ($this->wireValidator ??= $this->wireReading())
            : $this->constraintValidator;
        /** @var array<string, mixed> $wire */
        $verdict = $validator->validateReportingViolations(subject: $subject, value: $value, constraints: $wire);

        return DtoVerdict::ofJudge(
            refusals: self::renamedRefusals(messages: $verdict['errors'], violations: $verdict['violations'], rename: static fn(string $named): string => $named),
            engineGaveUp: $verdict['engineGaveUp'],
        );
    }

    /**
     * Refuses a request its class's wire schema does not accept, or one a value of which could not be
     * decoded, before anything is built. See {@see judgeRequestByWireSchema()}.
     *
     * @param list<ParamMeta> $params
     * @param list<array{rawValue: mixed, rawWasProvided: bool, rawSource: string, castSource: string}|null> $decodedParams
     * @param DtoVerdict $decoding the values a style could not decode, listed before the schema's own
     * @param array<string, mixed> $bodyData
     * @param array<string, mixed> $queryData
     * @param array<string, mixed> $formData
     * @param bool $bodyIsJson whether `$bodyData` is a request's JSON body
     */
    public function refuseUnlessWireSchemaAccepts(
        string $dtoClass,
        array $params,
        array $decodedParams,
        bool $keyedByPhpName,
        DtoVerdict $decoding,
        array $bodyData,
        array $queryData,
        array $formData,
        ?Request $request,
        bool $bodyIsJson,
    ): void {
        $wireVerdict = $this->judgeRequestByWireSchema(
            dtoClass: $dtoClass,
            params: $params,
            decodedParams: $decodedParams,
            keyedByPhpName: $keyedByPhpName,
            // The body's own keys, those the class declares none for among them: `additionalProperties`,
            // `maxProperties` and the like judge them too. A query key is no part of the body.
            bodyFields: $bodyData !== [] ? $bodyData : $formData,
            bodyIsJson: $bodyIsJson,
        );
        if ($wireVerdict->refuses() || $decoding->refuses()) {
            // Refused before anything is built — by the schema, or by a value its style could not
            // decode: building the rest would only judge it again, the old way. A give-up of the engine
            // is one of the schema's refusals: never accepted.
            throw $this->withUnreadableBodyHint(
                exception: DtoVerdict::exceptionOf([
                    ...self::unreadable(...$decoding->messages()),
                    ...$wireVerdict->refusals(),
                ]),
                request: $request,
                bodyData: $bodyData,
                queryData: $queryData,
                formData: $formData,
            );
        }
    }

    /**
     * A decoded parameter or form value in the shape `json_decode()` gives a body: a keyed array — a
     * `deepObject`, a bracketed form name — is the object it spells, a list stays a list, at every depth.
     * The validator then reads it as it reads a body, its verdicts on one object remembered as there.
     */
    private static function asJsonShape(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        $shaped = array_map(self::asJsonShape(...), $value);

        return $shaped === [] || array_is_list($shaped) ? $shaped : (object)$shaped;
    }

    /**
     * 5.0 judges a class's values by its wire schema before building, and building checks nothing. A class
     * that declares rules (`getConstraints()`, `getObjectConstraints()`) but no wire schema was generated by
     * an earlier version or written by hand: building it would check none of them, so it is refused. A plain
     * class with no rules is built as before — there is nothing to check.
     */
    public static function assertJudgedByAWireSchema(string $dtoClass, bool $judged, bool $declaresRules): void
    {
        if ($judged || !$declaresRules || is_callable([$dtoClass, 'getOpenApiSchema']) || is_callable([$dtoClass, 'getOpenApiRequestSchema'])) {
            return;
        }

        throw new RuntimeException(sprintf(
            'DTO %s declares validation rules but no wire schema (getOpenApiSchema()): it was generated before 5.0 or written by hand. Regenerate the DTOs with openapi-php-dto-generator 5.0 (see UPGRADE-5.0.md).',
            $dtoClass,
        ));
    }

    /**
     * Judges the values of a request by the class's wire schema (`getOpenApiRequestSchema()`) before anything
     * is built: each property under the name the request carries it by, as its source delivered it with its
     * serialization style undone — a parameter's text read as the scalar its schema asks for, a JSON body
     * field as decoded. A value that could not be decoded (a style it breaks, JSON it is not) is refused
     * already, so what the schema says of that name is left unsaid.
     *
     * @param list<array<string, mixed>> $params the class's parameter metadata, in constructor order
     * @param list<array{rawValue: mixed, rawWasProvided: bool, rawSource: string, castSource: string}|null> $decodedParams
     * @param array<array-key, mixed> $bodyFields the body as sent (JSON or form fields): a key no parameter reads is
     *                                            judged as the body carried it, for a body-only class
     * @param bool $bodyIsJson whether the body is JSON: what is said below a value it holds — or any value
     *        decoded as JSON — is the verdict of the JSON reading, the one a body without another source gets
     *        ({@see judgeByWireSchema()}). Read as text, the JSON string `"12345"` was the integer to `type:
     *        [string, integer], maxLength: 3`, and `"999"` the number 999 to `maximum: 5`.
     * @return DtoVerdict the refusals in the validator's words — aborted where the engine gave up on a check of
     *         the reading that counts — or accepted when the request passed
     */
    private function judgeRequestByWireSchema(string $dtoClass, array $params, array $decodedParams, bool $keyedByPhpName, array $bodyFields = [], bool $bodyIsJson = false): DtoVerdict
    {
        /** @var array<string, mixed>|bool $wire */
        $wire = $keyedByPhpName ? $dtoClass::getOpenApiRequestSchema() : $dtoClass::getOpenApiSchema();
        if ($wire === true) {
            return DtoVerdict::accepted();
        }
        // Keyed by PHP name, as the schema is (`WireSchema::ofRequest()`); refusals name the wire name.
        $values = new stdClass();
        $wireNames = [];
        $undecoded = [];
        // The wire names whose values are JSON, judged as such, and the keys of those read as text.
        $jsonKeys = [];
        $textKeys = [];
        foreach ($params as $index => $paramMeta) {
            $name = (string)$paramMeta['requestFieldName'];
            $decoded = $decodedParams[$index] ?? null;
            if ($decoded === null) {
                $undecoded[] = 'param ' . DtoServiceSupport::quotedName($name);
                continue;
            }
            $key = $keyedByPhpName ? (string)$paramMeta['name'] : $name;
            $wireNames[$key] = $name;
            if ($decoded['rawWasProvided'] && $paramMeta['readOnly'] !== true) {
                $values->{$key} = self::asJsonShape($decoded['rawValue']);
                if ($bodyIsJson && $decoded['castSource'] === 'json') {
                    $jsonKeys[$name] = true;
                } else {
                    $textKeys[] = $key;
                }
            }
        }
        if (!$keyedByPhpName) {
            foreach ($bodyFields as $field => $value) {
                $field = (string)$field;
                if (!array_key_exists($field, $wireNames)) {
                    $values->{$field} = self::asJsonShape($value);
                    if ($bodyIsJson) {
                        $jsonKeys[$field] = true;
                    }
                }
            }
        }
        if ($wire === false) {
            $violation = new Violation(error: ValidationError::FalseSchema, subject: 'body');

            return DtoVerdict::ofJudge(refusals: [['message' => (string)$violation, 'violation' => $violation]], engineGaveUp: false);
        }

        $rename = fn(string $subject): string => $keyedByPhpName
            ? (string)preg_replace_callback(
                pattern: '/^body\.([A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*)/',
                callback: static fn(array $match): string => 'param ' . DtoServiceSupport::quotedName($wireNames[$match[1]] ?? $match[1]),
                subject: $subject,
            )
            : $this->namedAsAField(error: $subject);
        $mixedReading = $jsonKeys === [] ? null : $this->mixedReading(textKeys: $textKeys);
        if ($mixedReading !== null) {
            // One reading, each value as it was sent: a refusal of the body as a whole — a root `anyOf`, `oneOf`,
            // `not`, `if`/`then`/`else` over a JSON value and a text one — belongs to neither source alone.
            $verdict = $this->verdictOf(validator: $mixedReading, values: $values, wire: $wire, rename: $rename);
        } else {
            $verdict = $this->verdictReadTwice(values: $values, wire: $wire, rename: $rename, jsonKeys: $jsonKeys);
        }

        // A value that could not be decoded is refused already: what the schema says below it is left unsaid.
        return $verdict->keeping(static function (array $refusal) use ($undecoded): bool {
            foreach ($undecoded as $subject) {
                if (str_starts_with($refusal['violation']->subject, $subject)) {
                    return false;
                }
            }

            return true;
        });
    }

    /**
     * The validator's wire reading with the values below `$textKeys` alone read as text — what the default
     * validator offers beyond {@see DtoValidatorInterface} (`readingScalarsFromStringsBelow()`). Null for a
     * validator of the caller's own that does not: its request is read twice, by property
     * ({@see verdictReadTwice()}).
     *
     * @param list<string> $textKeys
     */
    private function mixedReading(array $textKeys): ?DtoValidatorInterface
    {
        $this->wireValidator ??= $this->wireReading();
        if (!method_exists($this->wireValidator, 'readingScalarsFromStringsBelow')) {
            return null;
        }
        $reading = $this->wireValidator->readingScalarsFromStringsBelow('body', $textKeys);

        return $reading instanceof DtoValidatorInterface ? $reading : null;
    }

    /**
     * The verdict on a request whose values are read as text — every one, or, by a validator of the caller's
     * own that cannot read some values as text and others as JSON in one pass, all but the JSON body's: a
     * refusal said below one of `$jsonKeys` is then taken from a second, JSON reading. Each reading counts
     * only for what it is kept for: a give-up of the text reading below a JSON key refuses nothing.
     *
     * @param array<string, mixed> $wire
     * @param Closure(string): string $rename
     * @param array<array-key, mixed> $jsonKeys keyed by wire name
     */
    private function verdictReadTwice(stdClass $values, array $wire, Closure $rename, array $jsonKeys): DtoVerdict
    {
        $this->requestValidator ??= $this->constraintValidator->readingScalarsFromStrings();
        // Every source as text first: a JSON key's verdict is then taken from the JSON reading below.
        $asText = $this->verdictOf(validator: $this->requestValidator, values: $values, wire: $wire, rename: $rename)
            ->keeping(static fn(array $refusal): bool => !self::saidBelow(refusal: $refusal, names: $jsonKeys));
        if ($jsonKeys === []) {
            return $asText;
        }
        $this->wireValidator ??= $this->wireReading();

        return $this->verdictOf(validator: $this->wireValidator, values: $values, wire: $wire, rename: $rename)
            ->keeping(static fn(array $refusal): bool => self::saidBelow(refusal: $refusal, names: $jsonKeys))
            ->joinedWith($asText);
    }

    /**
     * The verdict one reading of `$values` gets from `$wire`, the subjects of its refusals renamed by `$rename`.
     *
     * @param array<string, mixed> $wire
     * @param Closure(string): string $rename
     */
    private function verdictOf(DtoValidatorInterface $validator, stdClass $values, array $wire, Closure $rename): DtoVerdict
    {
        $judged = $validator->validateReportingViolations(subject: 'body', value: $values, constraints: $wire);

        return DtoVerdict::ofJudge(
            refusals: self::renamedRefusals(messages: $judged['errors'], violations: $judged['violations'], rename: $rename),
            engineGaveUp: $judged['engineGaveUp'],
        );
    }

    /**
     * Whether a refusal is said below one of `$names` (`param "name"…`).
     *
     * @param array{message: string, violation: Violation} $refusal
     * @param array<array-key, mixed> $names keyed by wire name
     */
    private static function saidBelow(array $refusal, array $names): bool
    {
        if ($names === []) {
            return false;
        }
        $subject = $refusal['violation']->subject;
        $member = str_starts_with($subject, 'param ') ? DtoServiceSupport::firstMemberOf(substr($subject, strlen('param '))) : null;

        return $member !== null && array_key_exists($member['name'], $names);
    }

    /**
     * Adds a line naming the likely cause when the request carried a body nobody could read.
     *
     * `getBodyData()` decodes `application/json` and nothing else; form and multipart values arrive
     * through their own sources. So a client that sends JSON with `text/plain` — or forgets the
     * header entirely, which is the common version — gets every field reported as missing, which
     * blames them for the wrong thing. The hint is only ever ADDED to an exception that was already
     * being thrown: a request that succeeds today still succeeds.
     *
     * @param array<string, mixed> $bodyData
     * @param array<string, mixed> $queryData
     * @param array<string, mixed> $formData
     */
    public function withUnreadableBodyHint(
        RuntimeException $exception,
        ?Request $request,
        array $bodyData,
        array $queryData,
        array $formData,
    ): RuntimeException {
        if (
            $request === null
            // Redundant with the `application/json` check below — `getBodyData()` fills this for no
            // other content type — and kept for the same reason: it states the condition the hint
            // is really about, which is "we read nothing".
            || $bodyData !== []
            || $queryData !== []
            || $formData !== []
            || $request->files->count() > 0
            || $request->getContent() === ''
        ) {
            return $exception;
        }

        $contentType = (string)$request->headers->get('Content-Type', '');
        if ($this->metadata->isJsonMediaType($contentType)) {
            return $exception;
        }

        $message = $exception->getMessage() . "\n" . sprintf(
            'The request body was not read: Content-Type is %s, and only application/json is '
            . 'decoded as a JSON body (form and multipart values are read from their own sources).',
            $contentType === '' ? 'absent' : sprintf('"%s"', $contentType),
        );
        // A refusal stays one, its violations with it: the hint is a line of the message, not a failure.
        if ($exception instanceof ValidationFailedException) {
            return new ValidationFailedException(message: $message, violations: $exception->violations());
        }

        return new RuntimeException(message: $message, code: $exception->getCode(), previous: $exception);
    }
}
