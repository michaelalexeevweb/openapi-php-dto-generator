<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Command\Target\Emission;

use OpenapiPhpDtoGenerator\Command\Target\Capabilities;

/**
 * PHP 8.3, the package's floor: no attribute — a dropped copy goes unnoticed.
 */
final class DiscardableCopyResult implements CopyResult
{
    public function supports(Capabilities $capabilities): bool
    {
        return true;
    }

    public function priority(): int
    {
        return 0;
    }

    public function attribute(): string
    {
        return '';
    }
}
