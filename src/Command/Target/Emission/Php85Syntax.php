<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Command\Target\Emission;

use InvalidArgumentException;
use OpenapiPhpDtoGenerator\Command\Target\Capabilities;

/**
 * PHP 8.5: everything 8.4 has, plus `clone($this, [...])` and `array_last()`. The code reads shorter and
 * behaves exactly as the portable spelling does.
 */
final class Php85Syntax implements Syntax
{
    public function supports(Capabilities $capabilities): bool
    {
        return $capabilities->has(Capabilities::PHP85_SYNTAX);
    }

    public function priority(): int
    {
        return 20;
    }

    public function uses(string $feature): bool
    {
        if (!in_array($feature, self::FEATURES, true)) {
            throw new InvalidArgumentException(sprintf('Unknown syntax feature "%s".', $feature));
        }

        return true;
    }
}
