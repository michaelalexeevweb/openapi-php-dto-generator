<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Command\Target;

/**
 * What the generated code is allowed to rely on: the generation mode, the lowest PHP it must run on and
 * the lowest version of the mode's framework. Built once per run from `--mode=<mode>[:<version>]` and
 * `--php` alone, and read only by `Capabilities`.
 */
final readonly class Target
{
    /** This package's own PHP floor: the version the minimum profile is written for. */
    public const string MINIMUM_PHP = '8.3';

    /**
     * @param Version|null $framework null when `--mode` names none: the mode's oldest supported version
     *                                (symfony 7.4, laravel 11.1, laravel-data 4.23, yii3's oldest), so
     *                                no framework capability is on
     */
    public function __construct(
        public string $mode,
        public Version $php,
        public ?Version $framework,
    ) {
    }

    /** The default profile: PHP 8.3, the oldest framework. */
    public static function minimum(string $mode): self
    {
        return new self(mode: $mode, php: Version::fromString(self::MINIMUM_PHP), framework: null);
    }

    /**
     * The lowest version of a platform's framework: the mode's own for its own platform, null for any
     * other platform or where `--mode` names none.
     */
    public function frameworkVersion(string $platform): ?Version
    {
        return $platform === $this->mode ? $this->framework : null;
    }
}
