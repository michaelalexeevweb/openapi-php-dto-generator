<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Command\Generation;

/**
 * What a planned output file declares. The kind is the generator's word, given when the file is
 * planned — never read back from the file's name.
 *
 * @internal
 */
enum PlannedFileKind: string
{
    case Dto = 'dto';
    case Enum = 'enum';
    /** A union's interface, written where a DTO would be. */
    case Interface = 'interface';
    case Trait = 'trait';
    /** A class a mode writes beside a DTO (Laravel's FormRequest): it belongs to that DTO. */
    case Companion = 'companion';
    /** A runtime service this package copies into the application (`--runtime-services-directory`). */
    case ServiceCopy = 'service-copy';
    /** Bytes handed to the publisher as they are, with nothing known of what they declare. */
    case Unclassified = 'unclassified';
}
