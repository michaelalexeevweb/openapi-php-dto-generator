<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Golden;

use LogicException;
use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Command\Generation\DtoGenerator;
use OpenapiPhpDtoGenerator\Command\Generation\GenerationRun;
use OpenapiPhpDtoGenerator\Command\Generation\SchemaRegistryView;
use OpenapiPhpDtoGenerator\Tests\Fuzz\SoakHarness;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * Once every class is analysed the registry takes no write (5.4.0): rendering reads the snapshot taken then
 * (`FrozenRegistry`, through `SchemaRegistryView`), and a write that would change the registry throws. Analysis
 * met again while a class renders may record what it recorded then — that changes nothing.
 */
final class RegistryFrozenAfterAnalysisTest extends TestCase
{
    public function testAWriteAfterCompletionThrows(): void
    {
        $run = self::completedRun();

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('GenerationRun::registerDto() after every class was analysed');
        $run->registerDto(className: 'Late', schema: ['type' => 'object'], sourceFile: null, namespace: 'N', outputDirectory: '/tmp');
    }

    public function testAChangedRecordAfterCompletionThrows(): void
    {
        $run = self::completedRun();

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('GenerationRun::recordRelated() after every class was analysed');
        $run->recordRelated(className: 'Pet', origin: 'Owner.other');
    }

    public function testTheSameRecordAfterCompletionChangesNothing(): void
    {
        $run = self::completedRun();
        $before = $run->registrySnapshot();

        $run->recordRelated(className: 'Pet', origin: 'Owner.pet');
        $run->recordRawSchema(className: 'Pet', schema: ['type' => 'object']);

        self::assertEquals($before, $run->registrySnapshot());
    }

    public function testTheViewReadsTheRegistryFrozenAtCompletion(): void
    {
        $run = new GenerationRun();
        $view = new SchemaRegistryView($run);
        $run->registerDto(className: 'Pet', schema: ['type' => 'object'], sourceFile: null, namespace: 'N', outputDirectory: '/tmp');
        self::assertNull($run->frozenRegistry());
        self::assertSame(['Pet' => ['type' => 'object']], $view->dtoSchemas(), 'live before completion');

        $run->completeRegistry();

        self::assertNotNull($run->frozenRegistry());
        self::assertSame($run->frozenRegistry()->dtoSchemas, $view->dtoSchemas());
        self::assertSame(['Pet' => ['type' => 'object']], $view->dtoSchemas());
        self::assertSame(['Pet' => 'N'], $view->schemaNamespaces());
    }

    public function testAWholeRunRendersWithoutAWriteAfterCompletion(): void
    {
        $specFile = realpath(__DIR__ . '/../../OpenApiExamples/example-3.1.yaml');
        self::assertIsString($specFile);
        $outputDirectory = sys_get_temp_dir() . '/openapi-dto-registry-frozen-' . getmypid();
        foreach (['runtime', 'symfony', 'laravel', 'laravel-data', 'yii3'] as $mode) {
            $command = new GenerateDtoCommand();
            self::assertGreaterThan(0, $command->generateFromFile(filePath: $specFile, outputDirectory: $outputDirectory . '/' . $mode, namespace: 'RegistryFrozen', mode: $mode));
            $generator = (new ReflectionProperty($command, 'generator'))->getValue($command);
            self::assertInstanceOf(DtoGenerator::class, $generator);
            self::assertTrue($generator->run()->registryComplete(), $mode);
            self::assertNotNull($generator->run()->frozenRegistry(), $mode);
        }
        SoakHarness::deleteRecursively($outputDirectory);
    }

    private static function completedRun(): GenerationRun
    {
        $run = new GenerationRun();
        $run->registerDto(className: 'Pet', schema: ['type' => 'object'], sourceFile: null, namespace: 'N', outputDirectory: '/tmp');
        $run->recordRawSchema(className: 'Pet', schema: ['type' => 'object']);
        $run->recordRelated(className: 'Pet', origin: 'Owner.pet');
        $run->completeRegistry();

        return $run;
    }
}
