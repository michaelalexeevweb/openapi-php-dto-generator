<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Command\Target\Emission;

/**
 * The strategy chosen for every slot, handed to the renderers. A renderer asks its slot what to write;
 * it never sees a version.
 */
final readonly class EmitterProfile
{
    public function __construct(
        public UnionCollectionItems $unionCollectionItems,
        public Syntax $syntax,
        public CopyResult $copyResult,
    ) {
    }
}
