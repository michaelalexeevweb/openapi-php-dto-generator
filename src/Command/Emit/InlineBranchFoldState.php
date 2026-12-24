<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Command\Emit;

/**
 * The entries one class file's inline class branches are written to (`InlineBranchFolds`), by key: the class's
 * name and `@branch`, numbered on where another entry of the same class holds something else.
 *
 * @internal
 */
final class InlineBranchFoldState
{
    /**
     * @param array<string, mixed> $entries
     */
    public function __construct(
        public array $entries,
    ) {
    }

    /**
     * The key `$entry` is written under: the one that holds it already, or the first free one.
     *
     * @param array<string, mixed> $entry
     */
    public function keyFor(string $className, array $entry): string
    {
        for ($ordinal = 1;; $ordinal++) {
            $key = $className . '@branch' . ($ordinal === 1 ? '' : (string)$ordinal);
            if (!array_key_exists($key, $this->entries)) {
                $this->entries[$key] = $entry;

                return $key;
            }
            if ($this->entries[$key] === $entry) {
                return $key;
            }
        }
    }
}
