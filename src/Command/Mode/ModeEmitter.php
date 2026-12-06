<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Command\Mode;

use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Command\Generation\RenderedClass;

/**
 * One generation mode: what it writes for a class and for a namespace, and the one question the schema
 * model asks it instead of answering itself. Each mode has its own emitter, made per run after the
 * run's services (`DtoGenerator::beginRun()`); an emitter calls the shared services, never
 * another mode's emitter.
 *
 * The generator drives it in this order: `beginRendering()` once every class is analysed,
 * `renderDto()` and `companions()` per class, `renderTrait()` per trait and namespace the classes
 * use, `endRendering()` last.
 *
 * @phpstan-import-type SchemaMetadata from GenerateDtoCommand
 *
 * @internal
 */
interface ModeEmitter
{
    /**
     * The checks a union branch that names `$ref` carries in this mode, or null to leave the branch to
     * the model (`ConstraintExtractor::unionRefTargetChecks()`).
     *
     * @param string $qualifiedBranchClass the branch's class, namespace included
     * @param array<string, mixed>|null $definition the registered schema of that class, if it has one
     * @return array<string, mixed>|null
     */
    public function unionRefBranchChecks(string $ref, string $qualifiedBranchClass, ?array $definition): ?array;

    /** Called once every class is analysed and before the first renders: the registry is complete. */
    public function beginRendering(): void;

    /**
     * One DTO class: its code, the generated traits it uses and the warnings rendering it raised.
     *
     * @param SchemaMetadata $schemaMetadata
     */
    public function renderDto(string $namespace, string $className, array $schemaMetadata): RenderedClass;

    /**
     * The classes the mode writes beside a DTO (Laravel's FormRequest), by class name.
     *
     * @return array<string, string> class name => code
     */
    public function companions(string $namespace, string $className): array;

    /** One of the mode's generated traits (validation or wire format) for one namespace. */
    public function renderTrait(string $traitName, string $namespace): string;

    /**
     * Called after the last file is rendered.
     *
     * @return list<string> the warnings about the run as a whole
     */
    public function endRendering(): array;
}
