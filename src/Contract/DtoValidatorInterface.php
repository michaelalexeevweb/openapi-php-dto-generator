<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Contract;

/**
 * What the runtime deserializer and normalizer ask of a validator: the errors of a value against its
 * constraints, the same check telling whether the regex engine gave up and reporting each failure as data,
 * and the copies that read a decoded body.
 *
 * A validator of your own that has no regex-engine, JSON-shape or failure-code notion implements the rest
 * trivially: `validateReportingEngine()` returns `['errors' => $this->validate(...), 'engineGaveUp' => false]`,
 * `validateReportingViolations()` the same with `'violations' => []`, and `readingEmptyArraysAsJsonArrays()`
 * and `judgingTheWire()` return `$this`.
 */
interface DtoValidatorInterface
{
    /**
     * @param array<string, mixed> $constraints
     * @return array<string>
     */
    public function validate(string $subject, mixed $value, array $constraints): array;

    /**
     * The errors of a value against its constraints, and whether the regex engine gave up on a check
     * among them.
     *
     * @param array<string, mixed> $constraints
     * @return array{errors: array<string>, engineGaveUp: bool}
     */
    public function validateReportingEngine(string $subject, mixed $value, array $constraints): array;

    /**
     * A copy that reads an empty PHP array as the JSON array it was decoded from, for a body whose JSON
     * shapes are known.
     */
    public function readingEmptyArraysAsJsonArrays(): self;

    /**
     * The errors of a value against its constraints, whether the regex engine gave up on a check among them,
     * and each failure as data ({@see Violation}) — one per error, in the same order, or none where the
     * validator reports no codes. What `DtoDeserializer` hands on in a {@see ValidationFailedException}.
     *
     * @param array<string, mixed> $constraints
     * @return array{errors: array<string>, engineGaveUp: bool, violations: list<Violation>}
     */
    public function validateReportingViolations(string $subject, mixed $value, array $constraints): array;

    /**
     * A copy that judges a body as `json_decode()` made it, before anything is built from it — what a
     * class's wire schema (`getOpenApiSchema()`) is checked with.
     */
    public function judgingTheWire(): self;

    /**
     * A copy that reads a string as the integer, number or boolean the schema asks for where it spells one —
     * what a query, path, header, cookie or form value is judged with: each arrives as text.
     */
    public function readingScalarsFromStrings(): self;

    /**
     * A copy that judges a response as it will be sent — the JSON `DtoNormalizer` writes — by the class's wire
     * schema: as {@see judgingTheWire()} does, a `writeOnly` property not required and a `readOnly` one
     * required where the schema says so. Every other copy reads a request, which a `readOnly` property is not
     * required of.
     */
    public function judgingAResponse(): self;
}
