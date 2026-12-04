<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Command\Target\Emission;

/**
 * Slot (symfony): what a list or map holds whose item is a `oneOf` / `anyOf` of ONE discriminated union
 * component beside scalar members (`items: {oneOf: [$ref Shape, {type: string}]}`). Either way the
 * emitted callback judges every item against the schema; this slot decides whether the serializer
 * builds the union's member first.
 */
interface UnionCollectionItems extends EmissionStrategy
{
    /**
     * Whether the container is typed with the union (`array<Shape|string>`) and cascaded into, so the
     * serializer builds each object item through the union's `#[DiscriminatorMap]`. False: typed a bare
     * `array`, each item stays the decoded JSON.
     */
    public function buildsDiscriminatedUnionItems(): bool;
}
