<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Contract;

use Stringable;

/**
 * One way a value failed its schema: the code ({@see ValidationError}), where (the subject a message opens
 * with: `param "f".0.name`, `body`), and the values the sentence names (the expected type, the bound, the
 * key) — what an application maps to its own codes or words without reading the sentence.
 *
 * A string where a string is asked for: the sentence in the default words. The words an application
 * chose are {@see message()}.
 */
final readonly class Violation implements Stringable
{
    /**
     * @param list<string> $params the values the template names after the subject, in its order
     */
    public function __construct(
        public ValidationError $error,
        public string $subject,
        public array $params = [],
    ) {
    }

    /**
     * The sentence in the words `$templates` give this failure — the default ones without it.
     */
    public function message(?ValidationMessageTemplatesInterface $templates = null): string
    {
        return sprintf($templates?->template($this->error) ?? $this->error->template(), $this->subject, ...$this->params);
    }

    public function __toString(): string
    {
        return $this->message();
    }
}
