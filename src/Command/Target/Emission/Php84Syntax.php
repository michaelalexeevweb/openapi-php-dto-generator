<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Command\Target\Emission;

use InvalidArgumentException;
use OpenapiPhpDtoGenerator\Command\Target\Capabilities;

/**
 * PHP 8.4: `new` without its wrapping parentheses and the `array_any()` / `array_all()` predicates. The
 * code reads shorter and behaves exactly as the portable spelling does.
 */
final class Php84Syntax implements Syntax
{
    public function supports(Capabilities $capabilities): bool
    {
        return $capabilities->has(Capabilities::PHP84_SYNTAX);
    }

    public function priority(): int
    {
        return 10;
    }

    public function uses(string $feature): bool
    {
        if (!in_array($feature, self::FEATURES, true)) {
            throw new InvalidArgumentException(sprintf('Unknown syntax feature "%s".', $feature));
        }

        return in_array($feature, self::PHP84_FEATURES, true);
    }
}
