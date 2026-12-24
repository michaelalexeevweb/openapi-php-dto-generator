<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Command\Emit;

/**
 * What one rendering of the interpreter was asked, and what follows from it: read by each region of
 * `InterpreterWalkRenderer::render()`. One value per rendering.
 *
 * @internal
 */
final readonly class InterpreterWalkOptions
{
    /**
     * @param bool $needsGeneratedDtoSkip a nested value can be a DTO that validates itself
     * @param bool $needsNestedDtoApplicators the union around such a DTO is judged here
     * @param bool $judgesAroundNestedDtos the keywords beside a built class's reference are judged here
     * @param string $mismatchValue the expression a union nothing matched describes the value by
     * @param bool $readsListsBothWays a non-empty list is read as a map, then as a JSON array
     * @param bool $readsTwice the walk is entered once per reading of the value
     * @param bool $rendersWireTrait the wire validator of symfony and yii3 is being rendered
     * @param bool $readsWireSchemas the walk reads a wire schema (`x-php-schema-of`): the two Laravel modes'
     *                               validation trait, and the wire validator of symfony and yii3
     */
    public function __construct(
        public bool $payloadIsHydratedObject,
        public bool $resolvesRecursiveRefs,
        public bool $readsDateTimeLeniently,
        public bool $readsRawJsonShapes,
        public bool $canHoldEnum,
        public bool $canHoldTemporal,
        public bool $needsGeneratedDtoSkip,
        public bool $needsNestedDtoApplicators,
        public bool $judgesAroundNestedDtos,
        public string $mismatchValue,
        public bool $readsListsBothWays,
        public bool $readsTwice,
        public bool $rendersWireTrait,
        public bool $readsWireSchemas,
        public bool $readsFoldsOfOtherClasses = false,
    ) {
    }
}
