<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Command\Target\Emission;

/**
 * Slot (runtime, laravel, yii3): what a generated method that returns a changed COPY of the DTO
 * (`withProvided()`, `withoutProperty()`, `withUndeclaredProperties()`) is marked with. The object it is
 * called on never changes, so a call whose result is dropped is always a bug.
 */
interface CopyResult extends EmissionStrategy
{
    /**
     * The attribute line written above such a method (`#[\NoDiscard]`), or `''` for none. Written fully
     * qualified; the import pass turns it into `use NoDiscard;` and `#[NoDiscard]`.
     */
    public function attribute(): string;
}
