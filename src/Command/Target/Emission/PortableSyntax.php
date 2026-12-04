<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Command\Target\Emission;

use InvalidArgumentException;
use OpenapiPhpDtoGenerator\Command\Target\Capabilities;

/**
 * PHP 8.3, the package's floor: every feature is spelled the long way.
 */
final class PortableSyntax implements Syntax
{
    public function supports(Capabilities $capabilities): bool
    {
        return true;
    }

    public function priority(): int
    {
        return 0;
    }

    public function uses(string $feature): bool
    {
        if (!in_array($feature, self::FEATURES, true)) {
            throw new InvalidArgumentException(sprintf('Unknown syntax feature "%s".', $feature));
        }

        return false;
    }
}
