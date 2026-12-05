<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Command\Target\Emission;

use LogicException;
use OpenapiPhpDtoGenerator\Command\Target\Capabilities;
use OpenapiPhpDtoGenerator\Command\Target\Target;

/**
 * The composition root of the emission slots: per slot, the supporting strategy with the highest
 * priority. A new PHP or framework feature is one strategy in one slot plus one capability line.
 */
final class EmitterProfileFactory
{
    public static function create(Capabilities $capabilities): EmitterProfile
    {
        return new EmitterProfile(
            unionCollectionItems: self::pick(
                slot: UnionCollectionItems::class,
                candidates: [new DecodedUnionCollectionItems(), new BuiltUnionCollectionItems()],
                capabilities: $capabilities,
            ),
            syntax: self::pick(
                slot: Syntax::class,
                candidates: [new PortableSyntax(), new Php84Syntax(), new Php85Syntax()],
                capabilities: $capabilities,
            ),
            copyResult: self::pick(
                slot: CopyResult::class,
                candidates: [new DiscardableCopyResult(), new NoDiscardCopyResult()],
                capabilities: $capabilities,
            ),
        );
    }

    public static function forTarget(Target $target): EmitterProfile
    {
        return self::create(Capabilities::of($target));
    }

    /**
     * @template T of EmissionStrategy
     * @param class-string<T> $slot
     * @param list<T> $candidates
     * @return T
     */
    private static function pick(string $slot, array $candidates, Capabilities $capabilities): EmissionStrategy
    {
        $chosen = null;
        foreach ($candidates as $candidate) {
            if ($candidate->supports($capabilities) && ($chosen === null || $candidate->priority() > $chosen->priority())) {
                $chosen = $candidate;
            }
        }
        if ($chosen === null) {
            throw new LogicException(sprintf('No strategy of slot %s supports this target.', $slot));
        }

        return $chosen;
    }
}
