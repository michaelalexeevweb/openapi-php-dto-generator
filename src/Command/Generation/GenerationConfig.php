<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Command\Generation;

use Closure;
use OpenapiPhpDtoGenerator\Command\Target\Emission\EmitterProfile;
use OpenapiPhpDtoGenerator\Contract\ValidationMessageTemplatesInterface;

/**
 * What one generation run is asked to do, fixed when the run starts.
 *
 * The command keeps its public settings (`attributeMode`, `symfonyPathParams`, `useTarget()`, …) and
 * copies them into one of these at the start of every `generateFrom*()` call, so a setting changed after
 * construction — as a test or a caller may — is the one the run reads, and nothing changes it mid-run.
 *
 * Output publication (`deferOutputPublication`) and the target's `Capabilities` are not here: they say
 * how the output is published and checked, not what is generated, and `DtoGenerator` takes them beside
 * the config.
 *
 * @internal
 */
final readonly class GenerationConfig
{
    /**
     * @param string $mode the generation mode, one of `GenerateDtoCommand::ATTRIBUTE_MODES`
     * @param array<string, string> $refOutputDirectoryMap `--ref` output directory per canonical ref file
     * @param array<string, string> $refNamespaceMap `--ref` namespace per canonical ref file
     * @param bool $wireValidation `--wire-validation`: symfony and yii3 write `validateOpenApiBody()` for JSON bodies
     * @param array{directory: string, namespace: string}|null $traitsPlacement `--traits-directory`, null: a copy per namespace
     * @param list<string> $extraOutputRoots directories the user chose besides `--directory` and the `--ref` targets
     * @param Closure(string): bool $classExists whether a class or interface is loadable where the output runs
     * @param ValidationMessageTemplatesInterface|null $messageTemplates `--messages-class`: the words the framework
     *                                                                  modes' validation trait reports failures with
     * @param GeneratorVersion|null $generatorVersion the version every generated file's header names; null with
     *                                                `--no-generator-version`: no such line
     * @param bool $allowBacktrackingPatterns `--allow-backtracking-patterns`: a `pattern` with nested repetition
     *                                        is a warning, not an error
     */
    public function __construct(
        public string $mode,
        public EmitterProfile $emitterProfile,
        public array $refOutputDirectoryMap,
        public array $refNamespaceMap,
        public bool $symfonyPathParams,
        public bool $wireValidation,
        public bool $laravelFormRequest,
        public ?array $traitsPlacement,
        public array $extraOutputRoots,
        public string $generatedDtoInterfaceImportFqcn,
        public string $unsetValueImportFqcn,
        public Closure $classExists,
        public ?ValidationMessageTemplatesInterface $messageTemplates = null,
        public ?GeneratorVersion $generatorVersion = null,
        public bool $allowBacktrackingPatterns = false,
    ) {
    }
}
