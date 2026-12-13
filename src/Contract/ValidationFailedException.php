<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Contract;

use RuntimeException;

/**
 * A payload refused by its schema: the message is every sentence on a line of its own, as the refusal always
 * read, and {@see violations()} is each failure as data — the code, the subject and the values it names —
 * for an application that answers with codes of its own or in its own words.
 *
 * A `RuntimeException`, as every refusal of this package was, so a `catch (RuntimeException)` written for
 * an earlier version still catches it.
 */
final class ValidationFailedException extends RuntimeException
{
    /**
     * @param list<Violation> $violations
     */
    public function __construct(
        string $message,
        private readonly array $violations,
    ) {
        parent::__construct($message);
    }

    /**
     * @return list<Violation>
     */
    public function violations(): array
    {
        return $this->violations;
    }
}
