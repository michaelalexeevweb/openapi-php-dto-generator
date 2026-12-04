<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Command\Target\Emission;

use OpenapiPhpDtoGenerator\Command\Target\Capabilities;

/**
 * The portable reading: the container is a bare `array` and each item the decoded JSON. Before 8.2,
 * symfony/serializer does not denormalize the items of a union collection at all.
 */
final class DecodedUnionCollectionItems implements UnionCollectionItems
{
    public function supports(Capabilities $capabilities): bool
    {
        return true;
    }

    public function priority(): int
    {
        return 0;
    }

    public function buildsDiscriminatedUnionItems(): bool
    {
        return false;
    }
}
