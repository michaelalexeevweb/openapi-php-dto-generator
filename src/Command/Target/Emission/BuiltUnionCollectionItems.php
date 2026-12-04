<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Command\Target\Emission;

use OpenapiPhpDtoGenerator\Command\Target\Capabilities;

/**
 * symfony/serializer 8.2: the container is typed `array<Shape|string>`, the serializer builds an object
 * item through `Shape`'s `#[DiscriminatorMap]` (a tag it does not map, or a member's missing field, is a
 * denormalization error at the item's path), and `#[Assert\Valid]` cascades into it. A getter hands out
 * the member objects instead of decoded arrays.
 */
final class BuiltUnionCollectionItems implements UnionCollectionItems
{
    public function supports(Capabilities $capabilities): bool
    {
        return $capabilities->has(Capabilities::SYMFONY_UNION_COLLECTIONS);
    }

    public function priority(): int
    {
        return 10;
    }

    public function buildsDiscriminatedUnionItems(): bool
    {
        return true;
    }
}
