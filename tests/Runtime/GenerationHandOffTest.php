<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Runtime;

use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Command\Generation\DtoGenerator;
use OpenapiPhpDtoGenerator\Command\Generation\GenerationRun;
use OpenapiPhpDtoGenerator\Command\Generation\RenderedClass;
use OpenapiPhpDtoGenerator\Command\Mode\ModeEmitter;
use OpenapiPhpDtoGenerator\Command\Schema\TypeResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * What one part of a run hands to another is handed explicitly, and nothing one class or one reporter
 * hands over can replace what another did.
 *
 * The generated traits a class uses were read back from a property the interpreter filled while the
 * class rendered, and warnings were appended to an array anyone could write. A class's traits are now
 * returned with its code (`RenderedClass`), and a warning can only be added to the run.
 */
final class GenerationHandOffTest extends TestCase
{
    private const array SPEC = [
        'openapi' => '3.0.3',
        'info' => ['title' => 'Hand-off', 'version' => '1'],
        'paths' => [],
        'components' => ['schemas' => [
            // No rule the interpreter checks: only the wire-format trait.
            'Widget' => ['type' => 'object', 'properties' => ['name' => ['type' => 'string']]],
            // A scalar union with bounds: the validation trait too.
            'Gadget' => ['type' => 'object', 'properties' => ['shape' => ['oneOf' => [
                ['type' => 'string', 'minLength' => 2],
                ['type' => 'integer', 'minimum' => 3],
            ]]]],
        ]],
    ];

    private string $outputDirectory = '';

    protected function tearDown(): void
    {
        if ($this->outputDirectory !== '') {
            $this->deleteRecursively($this->outputDirectory);
        }
    }

    #[DataProvider('frameworkModeProvider')]
    public function testEachRenderedClassCarriesOnlyItsOwnTraits(string $mode, int $widgetTraits, int $gadgetTraits): void
    {
        $this->outputDirectory = sys_get_temp_dir() . '/opg-hand-off-' . bin2hex(random_bytes(6));
        $command = new GenerateDtoCommand();
        $command->generateFromArray(openApi: self::SPEC, outputDirectory: $this->outputDirectory, namespace: 'HandOff', mode: $mode);

        $widgetFirst = $this->render(command: $command, className: 'Widget');
        $gadget = $this->render(command: $command, className: 'Gadget');
        $widgetAfterGadget = $this->render(command: $command, className: 'Widget');

        self::assertSame($widgetFirst->traits, $widgetAfterGadget->traits, 'a class rendered after another took over its traits');
        self::assertSame($widgetFirst->code, $widgetAfterGadget->code);
        self::assertSame($widgetFirst->warnings, $widgetAfterGadget->warnings);
        self::assertCount($widgetTraits, $widgetFirst->traits);
        self::assertCount($gadgetTraits, $gadget->traits);
        foreach ([$widgetAfterGadget, $gadget] as $rendered) {
            self::assertSame($this->traitsUsedIn($rendered->code), $this->sorted($rendered->traits));
        }
    }

    /**
     * The mode, and how many generated helpers `Widget` and `Gadget` need: yii3 enters its validation trait for every class,
     * and a symfony or yii3 class an operation takes as its JSON body calls the wire validator (none here).
     *
     * @return array<string, array{string, int, int}>
     */
    public static function frameworkModeProvider(): array
    {
        return ['symfony' => ['symfony', 1, 2], 'laravel' => ['laravel', 2, 2], 'laravel-data' => ['laravel-data', 2, 2], 'yii3' => ['yii3', 2, 2]];
    }

    public function testWarningsAccumulateAndNoneIsReplaced(): void
    {
        $run = new GenerationRun();
        $run->warn('first');
        $run->warnOnce('second');
        $run->warnOnce('first');
        $run->warn('second');

        self::assertSame(['first', 'second', 'second'], $run->warnings());
    }

    private function render(GenerateDtoCommand $command, string $className): RenderedClass
    {
        // The run's services live on the generator of the command's last run.
        $generator = (new ReflectionProperty($command, 'generator'))->getValue($command);
        self::assertInstanceOf(DtoGenerator::class, $generator);
        $types = (new ReflectionProperty($generator, 'types'))->getValue($generator);
        self::assertInstanceOf(TypeResolver::class, $types);
        $schemaMetadata = $types->analyzeSchema(className: $className, schemaDefinition: $generator->run()->dtoSchemas[$className]);
        $emitter = (new ReflectionProperty($generator, 'modeEmitter'))->getValue($generator);
        self::assertInstanceOf(ModeEmitter::class, $emitter);

        return $emitter->renderDto(namespace: 'HandOff', className: $className, schemaMetadata: $schemaMetadata);
    }

    /**
     * @return list<string>
     */
    private function traitsUsedIn(string $code): array
    {
        preg_match_all('/^    use (OpenApi\w+);$/m', $code, $matches);
        // The wire validator is a class the DTO calls, not a trait it uses: written beside it all the same.
        $calls = preg_match('/\bOpenApiWireValidator::validate\(/', $code) === 1 ? ['OpenApiWireValidator'] : [];

        return $this->sorted([...$matches[1], ...$calls]);
    }

    /**
     * @param list<string> $names
     * @return list<string>
     */
    private function sorted(array $names): array
    {
        sort($names);

        return $names;
    }

    private function deleteRecursively(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }
        foreach (scandir($directory) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $directory . DIRECTORY_SEPARATOR . $entry;
            if (is_dir($path)) {
                $this->deleteRecursively($path);
                continue;
            }
            @unlink($path);
        }
        @rmdir($directory);
    }
}
