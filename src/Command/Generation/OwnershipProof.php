<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Command\Generation;

/**
 * What proves that a file already on disk is this package's, so a plan may replace or delete it. A file
 * nothing proves ours is the application's: it is refused, or it stays and the run names it.
 *
 * @internal
 */
enum OwnershipProof: string
{
    /**
     * The file carries the note every generated DTO, enum, interface, trait and FormRequest carries
     * ({@see GenerationPlanCheck::GENERATED_NOTE}) — or it is already the bytes the plan writes.
     */
    case GeneratedNote = 'generated-note';

    /** The file is a runtime service copy this package wrote ({@see RuntimeServiceCopies::isPackageCopy()}). */
    case PackageCopy = 'package-copy';
}
