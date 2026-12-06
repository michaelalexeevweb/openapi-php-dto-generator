<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Command\Generation;

/**
 * One generated DTO class as its emitter rendered it: the code, the generated traits the class `use`s,
 * so its namespace gets a copy of each, and the warnings rendering it raised.
 *
 * Returned per class and merged by the generator, rather than read back from a property the emitter
 * left behind or written into the run by the emitter: a class's traits and warnings are that class's
 * own answer, and one class's result cannot replace another's. The generator adds the warnings to the
 * run in the order the classes render.
 *
 * @internal
 */
final readonly class RenderedClass
{
    /**
     * @param list<string> $traits the generated traits the class uses, in the order first used
     * @param list<string> $warnings the warnings rendering the class raised, in the order raised
     */
    public function __construct(
        public string $code,
        public array $traits,
        public array $warnings,
    ) {
    }
}
