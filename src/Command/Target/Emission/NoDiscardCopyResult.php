<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Command\Target\Emission;

use OpenapiPhpDtoGenerator\Command\Target\Capabilities;

/**
 * PHP 8.5: `#[\NoDiscard]`, so `$dto->withProvided('name');` on its own line warns that its result is
 * unused. A call that uses the copy behaves exactly as before.
 */
final class NoDiscardCopyResult implements CopyResult
{
    public function supports(Capabilities $capabilities): bool
    {
        return $capabilities->has(Capabilities::NO_DISCARD);
    }

    public function priority(): int
    {
        return 10;
    }

    public function attribute(): string
    {
        return '#[\NoDiscard]';
    }
}
