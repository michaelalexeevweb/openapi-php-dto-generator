<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Contract;

/**
 * What the runtime deserializer and normalizer ask of a validator: the errors of a value against its
 * constraints, the same check telling whether the regex engine gave up, and a copy that reads an empty
 * PHP array as the JSON array it was decoded from.
 *
 * A validator of your own that has no regex-engine or JSON-shape notion implements the last two
 * trivially: `validateReportingEngine()` returns `['errors' => $this->validate(...), 'engineGaveUp' => false]`
 * and `readingEmptyArraysAsJsonArrays()` returns `$this`.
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
}
