<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Command\Generation;

/**
 * One file a generation plan writes: where, its bytes, what it declares and whose it is.
 *
 * @internal
 */
final readonly class PlannedFile
{
    /** The owner of every runtime service copy: this package, not a DTO of the document. */
    public const string PACKAGE_OWNER = 'michaelalexeevweb/openapi-php-dto-generator';

    /**
     * @param string|null $fqcn the class, interface, enum or trait the file declares; null for unclassified bytes
     * @param string|null $sourceDocument the document the declaration comes from; null for a document given
     *        as an array, a trait and a service copy, which no one document declares
     * @param string|null $owner a companion's DTO (fully qualified), {@see PACKAGE_OWNER} for a service copy
     * @param list<string> $traits the generated traits the class uses, by name
     * @param OwnershipProof $replaces what an existing file at the path must prove to be replaced
     */
    public function __construct(
        public string $path,
        public string $content,
        public PlannedFileKind $kind,
        public ?string $fqcn,
        public ?string $sourceDocument = null,
        public ?string $owner = null,
        public array $traits = [],
        public OwnershipProof $replaces = OwnershipProof::GeneratedNote,
    ) {
    }

    public function withContent(string $content): self
    {
        return new self(
            path: $this->path,
            content: $content,
            kind: $this->kind,
            fqcn: $this->fqcn,
            sourceDocument: $this->sourceDocument,
            owner: $this->owner,
            traits: $this->traits,
            replaces: $this->replaces,
        );
    }

    public function withPath(string $path): self
    {
        return new self(
            path: $path,
            content: $this->content,
            kind: $this->kind,
            fqcn: $this->fqcn,
            sourceDocument: $this->sourceDocument,
            owner: $this->owner,
            traits: $this->traits,
            replaces: $this->replaces,
        );
    }

    /** The namespace the declaration sits in; empty for the global one or unclassified bytes. */
    public function namespace(): string
    {
        if ($this->fqcn === null) {
            return '';
        }
        $separator = strrpos($this->fqcn, '\\');

        return $separator === false ? '' : substr($this->fqcn, 0, $separator);
    }
}
