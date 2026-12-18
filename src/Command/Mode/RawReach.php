<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Command\Mode;

/**
 * What a symfony constraint tree is applied to, as `SymfonyRawBranches::attached()` reads it: the object the
 * serializer built, or the decoded array it left.
 *
 * @internal
 */
enum RawReach
{
    /**
     * A class's own constraints. Its `oneOf` / `anyOf` / `allOf` chain judges the class's payload view, an
     * array; a property it holds beside `array` holds the decoded array; anything else holds what was built.
     */
    case OwnView;

    /** A built object: only a class that reaches itself is folded, and its branch points at the fold. */
    case Built;

    /** The decoded array, all of it: a recursive fold re-entered below a raw container, a class-level union. */
    case RawView;
}
