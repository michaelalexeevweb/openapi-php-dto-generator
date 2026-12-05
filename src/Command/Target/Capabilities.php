<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Command\Target;

/**
 * The features a `Target` lets the generated code use. This is the ONLY place a version is compared:
 * every emission decision downstream asks `has()`, never a version.
 *
 * A capability lists the modes whose emitted code it changes, so a mode that has nowhere to use it does
 * not count it as on.
 */
final readonly class Capabilities
{
    /**
     * symfony/serializer 8.2 denormalizes the items of a union collection (`array<Shape|string>`), and
     * builds a discriminated union interface among them through its `#[DiscriminatorMap]`; 8.1 left
     * every such item the decoded array.
     */
    public const string SYMFONY_UNION_COLLECTIONS = 'symfonyUnionCollections';

    /**
     * PHP 8.4 syntax in the emitted method bodies: `new Foo()->bar()`, `array_any()` / `array_all()`.
     * A shorter spelling of the same code; runtime DTOs carry none of it.
     */
    public const string PHP84_SYNTAX = 'php84Syntax';

    /**
     * PHP 8.5 syntax in the emitted method bodies: `clone($this, [...])`, `array_last()`. A shorter
     * spelling of the same code.
     */
    public const string PHP85_SYNTAX = 'php85Syntax';

    /**
     * PHP 8.5's `#[\NoDiscard]` on a generated method that returns a changed copy (`withProvided()`), so a
     * call whose result is dropped — a no-op that looks like a mutation — warns.
     */
    public const string NO_DISCARD = 'noDiscard';

    /**
     * The capabilities that write SYNTAX an older parser refuses (`new Foo()->bar()`, `clone($x, [...])`),
     * as opposed to a call or an attribute any PHP parses.
     */
    private const array NEW_SYNTAX = [self::PHP84_SYNTAX, self::PHP85_SYNTAX];

    /** Platform name used for a PHP threshold; any other platform is a generation mode's framework. */
    private const string PLATFORM_PHP = 'php';

    /** @var array<string, array{platform: string, since: string, modes: list<string>}> */
    private const array THRESHOLDS = [
        self::SYMFONY_UNION_COLLECTIONS => [
            'platform' => 'symfony',
            'since' => '8.2',
            'modes' => ['symfony'],
        ],
        self::PHP84_SYNTAX => [
            'platform' => self::PLATFORM_PHP,
            'since' => '8.4',
            'modes' => ['symfony', 'laravel', 'laravel-data', 'yii3'],
        ],
        self::PHP85_SYNTAX => [
            'platform' => self::PLATFORM_PHP,
            'since' => '8.5',
            'modes' => ['runtime', 'laravel', 'laravel-data'],
        ],
        self::NO_DISCARD => [
            'platform' => self::PLATFORM_PHP,
            'since' => '8.5',
            'modes' => ['runtime', 'laravel', 'yii3'],
        ],
    ];

    /**
     * @param array<string, true> $enabled
     */
    private function __construct(
        private array $enabled,
    ) {
    }

    public static function of(Target $target): self
    {
        $enabled = [];
        foreach (self::thresholds() as $capability => $threshold) {
            if (!in_array($target->mode, $threshold['modes'], true)) {
                continue;
            }
            $version = $threshold['platform'] === self::PLATFORM_PHP
                ? $target->php
                : $target->frameworkVersion($threshold['platform']);
            if ($version !== null && $version->isAtLeast(Version::fromString($threshold['since']))) {
                $enabled[$capability] = true;
            }
        }

        return new self($enabled);
    }

    /**
     * Per capability: the platform it depends on (`php`, or a mode for that mode's framework), the first
     * version that has it and the modes whose output it changes. Read through this method so that the
     * comparisons stay general as the table grows.
     *
     * @return array<string, array{platform: string, since: string, modes: list<string>}>
     */
    private static function thresholds(): array
    {
        return self::THRESHOLDS;
    }

    public function has(string $capability): bool
    {
        return array_key_exists($capability, $this->enabled);
    }

    /**
     * Whether a parser of PHP `$running` reads every syntax this target turned on. A generator on 8.3
     * writes `--php=8.5` output it cannot parse itself; it writes the same files as one on 8.5 does, and
     * only its own `php -l` of them is impossible.
     */
    public function parsesOn(Version $running): bool
    {
        foreach (self::thresholds() as $capability => $threshold) {
            if (
                in_array($capability, self::NEW_SYNTAX, true)
                && $this->has($capability)
                && !$running->isAtLeast(Version::fromString($threshold['since']))
            ) {
                return false;
            }
        }

        return true;
    }
}
