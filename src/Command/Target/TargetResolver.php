<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Command\Target;

use InvalidArgumentException;

/**
 * Builds the run's `Target` from the CLI alone.
 *
 * Only an explicit version (`--mode=symfony:8.2`, `--php=8.4`) turns a feature on. Without one, the target
 * is the minimum profile: PHP 8.3 and the oldest framework each mode supports. Nothing is read from the
 * machine the generator runs on, so the same command writes the same code everywhere.
 */
final class TargetResolver
{
    /**
     * @param list<string> $modes the modes `--mode` accepts
     */
    public function __construct(
        private readonly array $modes,
    ) {
    }

    /**
     * @param string      $modeOption `--mode`: `<mode>` or `<mode>:<version>`
     * @param string|null $phpOption  `--php`, null when not given
     */
    public function resolve(string $modeOption, ?string $phpOption): Target
    {
        [$mode, $frameworkVersion] = $this->parseMode($modeOption);

        return new Target(
            mode: $mode,
            php: $this->parseVersion(option: '--php', value: $phpOption ?? Target::MINIMUM_PHP),
            framework: $frameworkVersion,
        );
    }

    /**
     * @return array{0: string, 1: Version|null}
     */
    private function parseMode(string $modeOption): array
    {
        $parts = explode(':', $modeOption, 2);
        $mode = $parts[0];
        if (!in_array($mode, $this->modes, true)) {
            throw new InvalidArgumentException(sprintf(
                'Option --mode must be one of: %s, optionally with a framework version ("symfony:8.2").',
                implode(', ', array_map(static fn(string $known): string => '"' . $known . '"', $this->modes)),
            ));
        }
        if (count($parts) === 1) {
            return [$mode, null];
        }
        if ($mode === 'runtime') {
            throw new InvalidArgumentException('Option --mode=runtime takes no version: runtime DTOs depend on no framework. Use --php for the PHP version.');
        }

        return [$mode, $this->parseVersion(option: '--mode=' . $mode, value: $parts[1])];
    }

    private function parseVersion(string $option, string $value): Version
    {
        try {
            return Version::fromString($value);
        } catch (InvalidArgumentException $exception) {
            throw new InvalidArgumentException(
                message: sprintf('Option %s: %s', $option, $exception->getMessage()),
                previous: $exception,
            );
        }
    }
}
