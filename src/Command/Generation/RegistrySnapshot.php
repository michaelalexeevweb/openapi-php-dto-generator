<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Command\Generation;

/**
 * The registry of a run at one moment: every class, where it goes, what it is and how it relates to the
 * others. The run keeps the one taken when analysis ended ({@see GenerationRun::completeRegistry()}), so
 * rendering can be proven to have changed nothing registered — compare it with {@see GenerationRun::registrySnapshot()}
 * once the run is rendered.
 *
 * @internal
 */
final readonly class RegistrySnapshot
{
    /**
     * @param array<string, array<string, mixed>> $classes class name => what is registered for it, section => value
     */
    public function __construct(
        public array $classes,
    ) {
    }

    /**
     * Every registered class with each fact the registry holds about it, by fact.
     *
     * @param array<string, array<array-key, mixed>> $sections fact => class name => value
     */
    public static function of(array $sections): self
    {
        $classes = [];
        foreach ($sections as $section => $byClass) {
            foreach ($byClass as $className => $value) {
                $classes[(string)$className][$section] = $value;
            }
        }
        ksort($classes, SORT_STRING);

        return new self($classes);
    }
}
