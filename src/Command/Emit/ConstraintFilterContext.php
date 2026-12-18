<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Command\Emit;

/**
 * Where a schema stands while `InterpreterConstraintFilter` filters it: what the caller asked of the
 * filter, read by each keyword's handler. One value per call; a nested schema is filtered with its own.
 *
 * @internal
 */
final readonly class ConstraintFilterContext
{
    /**
     * @param array<string, true> $forceScalarOnProperties properties whose scalar keywords stay
     * @param array<string, true> $unmaterializedProperties properties typed `mixed`
     * @param array<string, true> $aroundNestedDtoProperties properties held as a built class with keywords beside its reference
     * @param array<string, list<string>> $requiredCheckedOnInput property name => required names checked on the raw input
     */
    public function __construct(
        public bool $allowScalarKeywords,
        public array $forceScalarOnProperties,
        public bool $isPropertySchema,
        public bool $belowContainer,
        public array $unmaterializedProperties,
        public array $aroundNestedDtoProperties,
        public array $requiredCheckedOnInput,
        public bool $insideApplicator,
    ) {
    }
}
