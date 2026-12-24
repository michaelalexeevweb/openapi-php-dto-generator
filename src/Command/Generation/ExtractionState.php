<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Command\Generation;

/**
 * Where the constraint extraction under way stands: the document a `$ref` resolves against, how deep the
 * extraction is and what its budgets have spent. It is the walk's cursor, not the registry: every extraction
 * moves it, while the classes are analysed and while they render, and the registry stays as analysis left it
 * (`GenerationRun::completeRegistry()`). One per run (`GenerationRun::$extraction`); rendering reaches it through
 * {@see SchemaRegistryView::extraction()}.
 *
 * @internal
 */
final class ExtractionState
{
    /**
     * The file whose property constraints are being extracted, so a `$ref` in them resolves against
     * the document that wrote it. Null outside that extraction — the root document.
     */
    public ?string $constraintSourceFile = null;

    /**
     * How many `extractValidationConstraints()` frames are on the stack — see the note there. Zero
     * means the next call is the outermost one and owns the `$ref` inlining.
     */
    public int $constraintExtractionDepth = 0;

    /**
     * How many union branches naming a class the current outermost constraint extraction spelled out
     * (5.3.5), see `ConstraintExtractor::SPELLED_OUT_BRANCHES_PER_EXTRACTION`.
     */
    public int $spelledOutBranches = 0;

    /**
     * How many constraint extractions are under way, however nested (5.3.5). Unlike
     * `constraintExtractionDepth`, which a property read mid-extraction restarts at zero to be the root
     * of its own, this is never reset: the budgets of one extraction cover everything it set off.
     */
    public int $extractionsUnderway = 0;

    /**
     * Whether the property whose constraints are being extracted is typed `mixed` — nothing is
     * materialized below it, so the outermost extraction inlines every `$ref` it can resolve there.
     */
    public bool $constraintRootUnmaterialized = false;
}
