<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Command\Target\Emission;

use OpenapiPhpDtoGenerator\Command\Target\Capabilities;

/**
 * One way of emitting one slot of the generated code. `EmitterProfileFactory` gives each slot the
 * supporting strategy with the highest priority; the portable strategy of a slot supports everything and
 * has the lowest priority, so the minimum profile always has one.
 */
interface EmissionStrategy
{
    public function supports(Capabilities $capabilities): bool;

    public function priority(): int;
}
