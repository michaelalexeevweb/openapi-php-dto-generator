<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Command\Target;

use InvalidArgumentException;

/**
 * A PHP or framework version as the generator reasons about it: major and minor, nothing finer. `8` is
 * 8.0. Any number is accepted — what a version turns on is decided by `Capabilities` comparing it with
 * per-feature thresholds, so a version this package has never heard of is just a bigger number.
 */
final readonly class Version
{
    public function __construct(
        public int $major,
        public int $minor,
    ) {
    }

    /**
     * `8` or `8.2`. A patch level is refused: no capability depends on one, and accepting it would
     * suggest it is read.
     */
    public static function fromString(string $version): self
    {
        if (preg_match('/^(\d{1,4})(?:\.(\d{1,4}))?$/D', $version, $matches) !== 1) {
            throw new InvalidArgumentException(sprintf(
                'Version "%s" is not a major or major.minor number (e.g. "8" or "8.2").',
                $version,
            ));
        }

        return new self(major: (int)$matches[1], minor: (int)($matches[2] ?? 0));
    }

    public function isAtLeast(self $other): bool
    {
        return $this->major > $other->major
            || ($this->major === $other->major && $this->minor >= $other->minor);
    }

    public function isAbove(self $other): bool
    {
        return !$other->isAtLeast($this);
    }

    public function toString(): string
    {
        return $this->major . '.' . $this->minor;
    }
}
