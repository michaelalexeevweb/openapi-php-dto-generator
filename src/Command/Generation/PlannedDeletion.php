<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Command\Generation;

/**
 * A file a generation plan removes: a copy an earlier run wrote that this one no longer writes. Removed
 * only with the proof that it is this package's, checked again before anything on disk changes, and
 * inside the same transaction as the writes.
 *
 * @internal
 */
final readonly class PlannedDeletion
{
    /**
     * @param string $reason why the file goes, in words
     * @param string $namespace the namespace the file must declare its class in for the proof to hold
     */
    public function __construct(
        public string $path,
        public string $reason,
        public OwnershipProof $proof,
        public string $namespace,
    ) {
    }

    public function withPath(string $path): self
    {
        return new self(path: $path, reason: $this->reason, proof: $this->proof, namespace: $this->namespace);
    }
}
