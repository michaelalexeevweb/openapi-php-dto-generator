<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Runtime;

use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Tests\OutputDirectory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

final class GenerateDtoCommandCoverageTest extends TestCase
{
    private GenerateDtoCommand $generator;
    private string $outputDirectory;

    protected function setUp(): void
    {
        $this->generator = new GenerateDtoCommand();
        $this->outputDirectory = OutputDirectory::of(__DIR__ . '/output-gencov');

        if (!is_dir($this->outputDirectory)) {
            mkdir($this->outputDirectory, 0o755, true);
        }
    }

    protected function tearDown(): void
    {
        if (is_dir($this->outputDirectory)) {
            $this->deleteDirectory($this->outputDirectory);
        }
    }

    private function deleteDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $entries = scandir($dir);
        if ($entries === false) {
            return;
        }

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $path = $dir . DIRECTORY_SEPARATOR . $entry;

            if (is_dir($path)) {
                $this->deleteDirectory($path);
            } else {
                unlink($path);
            }
        }

        rmdir($dir);
    }

    private function buildTester(): CommandTester
    {
        $application = new Application();
        $command = new GenerateDtoCommand();
        $application->addCommand($command);

        return new CommandTester($command);
    }

    private function writeSpec(string $contents): string
    {
        $path = $this->outputDirectory . '/spec_' . uniqid('', false) . '.yaml';
        file_put_contents($path, $contents);

        return $path;
    }

    public function testExecuteFailsWhenFileOptionMissing(): void
    {
        $tester = $this->buildTester();
        $exitCode = $tester->execute(['--directory' => 'generated/test']);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('Option --file is required', $tester->getDisplay());
    }

    public function testExecuteFailsWhenDirectoryOptionMissing(): void
    {
        $tester = $this->buildTester();
        $exitCode = $tester->execute(['--file' => 'something.yaml']);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('Option --directory is required', $tester->getDisplay());
    }

    public function testExecuteFailsWhenNamespaceProvidedButEmpty(): void
    {
        $tester = $this->buildTester();
        $exitCode = $tester->execute([
            '--file' => 'something.yaml',
            '--directory' => 'generated/test',
            '--namespace' => '   ',
        ]);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('Option --namespace cannot be empty', $tester->getDisplay());
    }

    public function testExecuteFailsWhenFileNotFound(): void
    {
        $tester = $this->buildTester();
        $exitCode = $tester->execute([
            '--file' => $this->outputDirectory . '/does-not-exist.yaml',
            '--directory' => 'generated/test',
        ]);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('File not found', $tester->getDisplay());
    }

    public function testExecuteReportsRuntimeExceptionAsFailure(): void
    {
        // Discriminator with empty propertyName triggers a RuntimeException inside generation.
        $spec = $this->writeSpec(
            contents: <<<'YAML'
                openapi: 3.0.0
                info:
                  title: Bad discriminator
                  version: 1.0.0
                paths: { }
                components:
                  schemas:
                    Animal:
                      type: object
                      discriminator:
                        propertyName: ''
                        mapping:
                          dog: '#/components/schemas/Animal'
                      properties:
                        kind:
                          type: string
                YAML,
        );

        $tester = $this->buildTester();
        $exitCode = $tester->execute([
            '--file' => $spec,
            '--directory' => $this->outputDirectory . '/cli-out',
        ]);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('propertyName must be a non-empty string', $tester->getDisplay());
    }

    public function testExecuteSucceedsWithExplicitNamespaceAndGeneratorDirectory(): void
    {
        $spec = $this->writeSpec(
            contents: <<<'YAML'
                openapi: 3.0.0
                info:
                  title: CLI success
                  version: 1.0.0
                paths: { }
                components:
                  schemas:
                    CliModel:
                      type: object
                      required:
                        - name
                      properties:
                        name:
                          type: string
                YAML,
        );

        $outDir = $this->outputDirectory . '/cli-generated';
        $generatorDir = $this->outputDirectory . '/cli-common';

        $tester = $this->buildTester();
        $exitCode = $tester->execute([
            '--file' => $spec,
            '--directory' => $outDir,
            '--namespace' => 'Cli\Generated',
            '--runtime-services-directory' => $generatorDir,
            '--runtime-services-namespace' => 'Cli\Common',
        ]);

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('Generated', $tester->getDisplay());
        $this->assertFileExists($outDir . '/CliModel.php');
        $this->assertFileExists($generatorDir . '/UnsetValue.php');

        $content = (string)file_get_contents($outDir . '/CliModel.php');
        $this->assertStringContainsString('namespace Cli\Generated;', $content);
    }

    /**
     * A list-or-object union's `toArray()` reads whether its `[]` arrived as `{}` from the DTO's own
     * note, so the DTO names no service class, vendored or packaged — and a class without such a
     * union does not declare the note.
     */
    public function testAListOrObjectUnionKeepsTheEmptyObjectNoteInTheDto(): void
    {
        $spec = $this->writeSpec(
            contents: <<<'YAML'
                openapi: 3.0.3
                info:
                  title: CLI list or object
                  version: 1.0.0
                paths: { }
                components:
                  schemas:
                    Kennel:
                      type: object
                      properties:
                        fox:
                          anyOf:
                            - {type: array, items: {type: integer}}
                            - {type: object}
                        hen: {type: object}
                    Perch:
                      type: object
                      properties:
                        wren: {type: string}
                YAML,
        );

        $vendored = $this->outputDirectory . '/cli-list-or-object';
        $exitCode = $this->buildTester()->execute([
            '--file' => $spec,
            '--directory' => $vendored,
            '--namespace' => 'Cli\Kennels',
            '--runtime-services-directory' => $this->outputDirectory . '/cli-list-or-object-common',
            '--runtime-services-namespace' => 'Cli\KennelCommon',
        ]);
        $this->assertSame(0, $exitCode);
        $kennel = (string)file_get_contents($vendored . '/Kennel.php');
        $this->assertStringNotContainsString('DtoServiceSupport', $kennel);
        $this->assertStringContainsString('private array $receivedJsonObjects = [];', $kennel);
        $this->assertStringContainsString("array_key_exists('fox', \$this->receivedJsonObjects)", $kennel);
        $this->assertStringNotContainsString('receivedJsonObjects', (string)file_get_contents($vendored . '/Perch.php'));

        $packaged = $this->outputDirectory . '/cli-list-or-object-packaged';
        $exitCode = $this->buildTester()->execute([
            '--file' => $spec,
            '--directory' => $packaged,
            '--namespace' => 'Cli\PackagedKennels',
        ]);
        $this->assertSame(0, $exitCode);
        $this->assertStringNotContainsString('DtoServiceSupport', (string)file_get_contents($packaged . '/Kennel.php'));
    }

    /**
     * A named `--runtime-services-directory` is shared with the consumer, so each service replaces only
     * itself — and a service this run does not copy goes only when the file there is provably this
     * package's copy for that namespace: the copy of an earlier release of `DtoDeserializerPsr7` (copied by
     * a run with `--with-psr7`) goes. A file that only looks like one — the namespace and the class, nothing
     * of the package's text — stays and is named, as do the files of a service no version copies any more,
     * which there is nothing to compare with. The consumer's own files, and another namespace's, stay.
     */
    public function testANamedServicesDirectoryLosesTheServicesThisVersionNoLongerCopies(): void
    {
        $spec = $this->writeSpec(
            contents: <<<'YAML'
                openapi: 3.0.3
                info:
                  title: CLI retired services
                  version: 1.0.0
                paths: { }
                components:
                  schemas:
                    Perch:
                      type: object
                      properties:
                        wren: {type: string}
                YAML,
        );
        $common = $this->outputDirectory . '/cli-retired-common';
        mkdir($common, 0777, true);
        $vendored = static fn(string $kind, string $name): string => "<?php\n\nnamespace Cli\\PerchCommon;\n\n" . $kind . ' ' . $name . "\n{\n}\n";
        file_put_contents($common . '/EmptyJsonObjectFields.php', $vendored('final class', 'EmptyJsonObjectFields'));
        file_put_contents($common . '/JsonShapeAwareValidatorInterface.php', $vendored('interface', 'JsonShapeAwareValidatorInterface'));
        file_put_contents($common . '/DtoDeserializerPsr7.php', str_replace(
            search: 'namespace OpenapiPhpDtoGenerator\Service;',
            replace: 'namespace Cli\PerchCommon;',
            subject: (string)file_get_contents(dirname(__DIR__, 2) . '/src/Service/DtoDeserializerPsr7.php'),
        ));
        file_put_contents($common . '/Tool.php', $vendored('final class', 'Tool'));
        $foreign = $this->outputDirectory . '/cli-retired-foreign';

        $tester = $this->buildTester();
        $exitCode = $tester->execute([
            '--file' => $spec,
            '--directory' => $this->outputDirectory . '/cli-retired',
            '--namespace' => 'Cli\Perches',
            '--runtime-services-directory' => $common,
            '--runtime-services-namespace' => 'Cli\PerchCommon',
        ]);
        $this->assertSame(0, $exitCode);

        $listed = scandir($common);
        $this->assertIsArray($listed);
        $this->assertNotContains('DtoDeserializerPsr7.php', $listed, 'copied by a run with --with-psr7, not by this one');
        $this->assertSame($vendored('final class', 'EmptyJsonObjectFields'), file_get_contents($common . '/EmptyJsonObjectFields.php'));
        $this->assertSame($vendored('interface', 'JsonShapeAwareValidatorInterface'), file_get_contents($common . '/JsonShapeAwareValidatorInterface.php'));
        // The console wraps a long path inside a word at its width: compared without whitespace.
        $display = (string)preg_replace('/\s+/', '', $tester->getDisplay());
        $this->assertStringContainsString('EmptyJsonObjectFields.phpstays', $display);
        $this->assertContains('Tool.php', $listed);
        $this->assertContains('DtoValidator.php', $listed);

        // Another namespace's file of that name is not this generator's copy.
        mkdir($foreign, 0777, true);
        file_put_contents($foreign . '/EmptyJsonObjectFields.php', $vendored('final class', 'EmptyJsonObjectFields'));
        $exitCode = $this->buildTester()->execute([
            '--file' => $spec,
            '--directory' => $this->outputDirectory . '/cli-retired-two',
            '--namespace' => 'Cli\OtherPerches',
            '--runtime-services-directory' => $foreign,
            '--runtime-services-namespace' => 'Cli\OtherCommon',
        ]);
        $this->assertSame(0, $exitCode);
        $this->assertFileExists($foreign . '/EmptyJsonObjectFields.php');
    }

    public function testExecuteDerivesGeneratorNamespaceFromCustomDirectory(): void
    {
        $spec = $this->writeSpec(
            contents: <<<'YAML'
                openapi: 3.0.0
                info:
                  title: CLI derived namespace
                  version: 1.0.0
                paths: { }
                components:
                  schemas:
                    DerivedModel:
                      type: object
                      required:
                        - id
                      properties:
                        id:
                          type: integer
                YAML,
        );

        $outDir = $this->outputDirectory . '/cli-derived';
        $generatorDir = $this->outputDirectory . '/cli-derived-common';

        $tester = $this->buildTester();
        $exitCode = $tester->execute([
            '--file' => $spec,
            '--directory' => $outDir,
            '--runtime-services-directory' => $generatorDir,
        ]);

        $this->assertSame(0, $exitCode);
        $this->assertFileExists($outDir . '/DerivedModel.php');
        $this->assertFileExists($generatorDir . '/GeneratedDtoInterface.php');
    }

    public function testGenerateFromFileThrowsWhenFileMissing(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('File not found');

        $this->generator->generateFromFile(
            filePath: $this->outputDirectory . '/missing.yaml',
            outputDirectory: $this->outputDirectory,
            namespace: 'TestNamespace',
        );
    }

    public function testGenerateFromFileThrowsWhenRootIsNotArray(): void
    {
        $spec = $this->writeSpec('"just a scalar string"');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('OpenAPI root must be an object/array.');

        $this->generator->generateFromFile($spec, $this->outputDirectory, 'TestNamespace');
    }

    public function testDiscriminatorPropertyNameMustBeNonEmptyString(): void
    {
        $openApi = [
            'openapi' => '3.0.0',
            'info' => ['title' => 't', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'DiscBase' => [
                        'type' => 'object',
                        'discriminator' => [
                            'propertyName' => 123,
                            'mapping' => ['dog' => '#/components/schemas/DiscBase'],
                        ],
                        'properties' => ['kind' => ['type' => 'string']],
                    ],
                ],
            ],
        ];

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('propertyName must be a non-empty string');

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'NsDiscA');
    }

    public function testDiscriminatorMappingMustBeNonEmptyMap(): void
    {
        $openApi = [
            'openapi' => '3.0.0',
            'info' => ['title' => 't', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'DiscBase' => [
                        'type' => 'object',
                        'discriminator' => [
                            'propertyName' => 'kind',
                            'mapping' => [],
                        ],
                        'properties' => ['kind' => ['type' => 'string']],
                    ],
                ],
            ],
        ];

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('mapping must be a non-empty map');

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'NsDiscB');
    }

    public function testDiscriminatorMappingValueMustBeRefString(): void
    {
        $openApi = [
            'openapi' => '3.0.0',
            'info' => ['title' => 't', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'DiscBase' => [
                        'type' => 'object',
                        'discriminator' => [
                            'propertyName' => 'kind',
                            'mapping' => ['dog' => ['not' => 'a string']],
                        ],
                        'properties' => ['kind' => ['type' => 'string']],
                    ],
                ],
            ],
        ];

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('must be a schema $ref string');

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'NsDiscC');
    }

    public function testDiscriminatorMappingValueMustReferenceComponentsSchemas(): void
    {
        $openApi = [
            'openapi' => '3.0.0',
            'info' => ['title' => 't', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'DiscBase' => [
                        'type' => 'object',
                        'discriminator' => [
                            'propertyName' => 'kind',
                            'mapping' => ['dog' => '#/components/responses/Foo'],
                        ],
                        'properties' => ['kind' => ['type' => 'string']],
                    ],
                ],
            ],
        ];

        // A mapping that names no schema stops generation. Since 2.15.143 a pointer outside
        // `components.schemas` may name a schema, so the refusal comes from the reference itself.
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unresolvable reference "#/components/responses/Foo"');

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'NsDiscD');
    }

    public function testTemporalAndBinaryRefTypesResolveToPhpTypes(): void
    {
        $openApi = [
            'openapi' => '3.0.0',
            'info' => ['title' => 'temporal', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'DateString' => ['type' => 'string', 'format' => 'date-time'],
                    'BinaryString' => ['type' => 'string', 'format' => 'binary'],
                    'TemporalHolder' => [
                        'type' => 'object',
                        'required' => ['createdAt', 'upload', 'inlineDate', 'history', 'uploads'],
                        'properties' => [
                            'createdAt' => ['$ref' => '#/components/schemas/DateString'],
                            'upload' => ['$ref' => '#/components/schemas/BinaryString'],
                            'inlineDate' => ['type' => 'string', 'format' => 'date'],
                            'history' => [
                                'type' => 'array',
                                'items' => ['$ref' => '#/components/schemas/DateString'],
                            ],
                            'uploads' => [
                                'type' => 'array',
                                'items' => ['$ref' => '#/components/schemas/BinaryString'],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'NsTemporal');

        $file = $this->outputDirectory . '/TemporalHolder.php';
        $this->assertFileExists($file);
        $content = (string)file_get_contents($file);

        $this->assertStringContainsString('DateTimeImmutable $createdAt', $content);
        $this->assertStringContainsString('UploadedFile $upload', $content);
        $this->assertStringContainsString('DateTimeImmutable $inlineDate', $content);
        $this->assertStringContainsString('@var array<DateTimeImmutable>', $content);
        $this->assertStringContainsString('@var array<UploadedFile>', $content);
    }

    public function testTemporalRefInsideSingleAllOf(): void
    {
        $openApi = [
            'openapi' => '3.0.0',
            'info' => ['title' => 'temporal allof', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'DateString' => ['type' => 'string', 'format' => 'date'],
                    'AllOfTemporal' => [
                        'type' => 'object',
                        'required' => ['when'],
                        'properties' => [
                            'when' => [
                                'allOf' => [
                                    ['$ref' => '#/components/schemas/DateString'],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'NsAllOfTemporal');

        $file = $this->outputDirectory . '/AllOfTemporal.php';
        $this->assertFileExists($file);
        $content = (string)file_get_contents($file);

        $this->assertStringContainsString('DateTimeImmutable $when', $content);
    }

    public function testMultiTypeUnionAndNullableMultiType(): void
    {
        $openApi = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'multi-type', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'MultiTypeModel' => [
                        'type' => 'object',
                        'required' => ['value'],
                        'properties' => [
                            'value' => ['type' => ['string', 'integer']],
                            'nullableValue' => ['type' => ['number', 'boolean', 'null']],
                        ],
                    ],
                ],
            ],
        ];

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'NsMulti');

        $file = $this->outputDirectory . '/MultiTypeModel.php';
        $this->assertFileExists($file);
        $content = (string)file_get_contents($file);

        $this->assertStringContainsString('string|int $value', $content);
        $this->assertStringContainsString('float|bool', $content);
    }

    public function testAdditionalPropertiesMapTypes(): void
    {
        $openApi = [
            'openapi' => '3.0.0',
            'info' => ['title' => 'maps', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'MapModel' => [
                        'type' => 'object',
                        'required' => ['stringMap', 'freeMap'],
                        'properties' => [
                            'stringMap' => [
                                'type' => 'object',
                                'additionalProperties' => ['type' => 'string'],
                            ],
                            'freeMap' => [
                                'type' => 'object',
                                'additionalProperties' => true,
                            ],
                            'unionMap' => [
                                'type' => 'object',
                                'additionalProperties' => ['type' => ['string', 'integer']],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'NsMaps');

        $file = $this->outputDirectory . '/MapModel.php';
        $this->assertFileExists($file);
        $content = (string)file_get_contents($file);

        // additionalProperties maps are string-keyed value types, not lists.
        $this->assertStringContainsString('@var array<string, string>', $content);
        $this->assertStringContainsString('@var array<string, mixed>', $content);
    }

    public function testComposedUnionPropertyWithNullVariant(): void
    {
        $openApi = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'composed union', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Pet' => [
                        'type' => 'object',
                        'required' => ['name'],
                        'properties' => ['name' => ['type' => 'string']],
                    ],
                    'ComposedModel' => [
                        'type' => 'object',
                        'required' => ['id'],
                        'properties' => [
                            'id' => ['type' => 'integer'],
                            'pet' => [
                                'oneOf' => [
                                    ['$ref' => '#/components/schemas/Pet'],
                                    ['type' => 'null'],
                                ],
                            ],
                            'mixedField' => [
                                'anyOf' => [
                                    ['type' => 'string'],
                                    ['type' => 'integer'],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'NsComposed');

        $file = $this->outputDirectory . '/ComposedModel.php';
        $this->assertFileExists($file);
        $content = (string)file_get_contents($file);

        $this->assertStringContainsString('Pet', $content);
        $this->assertStringContainsString('string|int', $content);
    }

    public function testDtoSchemaNameCollisionThrows(): void
    {
        $openApi = [
            'openapi' => '3.0.0',
            'info' => ['title' => 'collision', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Sample_Model' => [
                        'type' => 'object',
                        'required' => ['a'],
                        'properties' => ['a' => ['type' => 'string']],
                    ],
                    'SampleModel' => [
                        'type' => 'object',
                        'required' => ['b'],
                        'properties' => ['b' => ['type' => 'integer']],
                    ],
                ],
            ],
        ];

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('DTO schema name collision');

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'NsCollide');
    }

    public function testEnumNameCollisionThrows(): void
    {
        $openApi = [
            'openapi' => '3.0.0',
            'info' => ['title' => 'enum collision', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Status_Enum' => [
                        'type' => 'string',
                        'enum' => ['a', 'b'],
                    ],
                    'StatusEnum' => [
                        'type' => 'string',
                        'enum' => ['c', 'd'],
                    ],
                ],
            ],
        ];

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Enum schema name collision');

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'NsEnumCollide');
    }

    public function testPropertyOverrideConflictIsGeneratedInEveryMode(): void
    {
        $openApi = [
            'openapi' => '3.0.0',
            'info' => ['title' => 'override conflict', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'OverrideBase' => [
                        'type' => 'object',
                        'required' => ['field'],
                        'properties' => ['field' => ['type' => 'string']],
                    ],
                    'OverrideChild' => [
                        'allOf' => [
                            ['$ref' => '#/components/schemas/OverrideBase'],
                            [
                                'type' => 'object',
                                'required' => ['field'],
                                'properties' => ['field' => ['type' => 'integer']],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        // Since 5.0 runtime generates it: the child keeps the parent's slot, and the wire schema, which holds
        // both declarations, refuses every body that sends the field. Since 5.3.4 every mode does, the field a
        // `mixed` slot judged by both declarations — laravel refused the document ("Property merge conflict").
        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'NsOverride');
        $this->assertFileExists($this->outputDirectory . '/OverrideChild.php');

        ob_start();
        try {
            (new GenerateDtoCommand())->generateFromArray($openApi, $this->outputDirectory . '/laravel', 'NsOverrideLaravel', 'laravel');
        } finally {
            ob_end_clean();
        }
        $this->assertStringContainsString('mixed $field', (string)file_get_contents($this->outputDirectory . '/laravel/OverrideChild.php'));
    }

    /**
     * The fall-through this used to pin was worse than a refusal: a `type: integer` schema with a
     * string member became a DTO class with no properties, generation reported success, and every
     * request carrying the field then failed with `Cannot deserialize nested DTO … from non-array
     * value` — an error naming neither the schema nor the value. It refuses at generation time again.
     */
    public function testEnumMemberContradictingItsDeclaredTypeIsRefused(): void
    {
        $openApi = [
            'openapi' => '3.0.0',
            'info' => ['title' => 'bad int enum', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'BadIntEnum' => [
                        'type' => 'integer',
                        'enum' => [1, 'two'],
                    ],
                ],
            ],
        ];

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('"enum" at #/components/schemas/BadIntEnum/enum/1 is "two", which is not of the schema\'s type integer.');

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'NsBadEnum');
    }

    /**
     * The float variant of the same contradiction, plus the two members that ARE representable in an
     * integer enum, so the guard is not simply "reject anything unusual".
     */
    public function testIntegerEnumRejectsAFloatMemberAndAcceptsIntegers(): void
    {
        $spec = static fn(array $enum): array => [
            'openapi' => '3.0.3',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => ['Level' => ['type' => 'integer', 'enum' => $enum]]],
        ];

        $this->generator->generateFromArray($spec([1, 2]), $this->outputDirectory, 'NsIntEnumOk');
        $this->assertFileExists($this->outputDirectory . '/Level.php');
        $this->assertStringContainsString(
            needle: 'enum Level: int',
            haystack: (string)file_get_contents($this->outputDirectory . '/Level.php'),
        );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('"enum" at #/components/schemas/Level/enum/1 is 2.5, which is not of the schema\'s type integer.');

        $this->generator->generateFromArray($spec([1, 2.5]), $this->outputDirectory, 'NsIntEnumBad');
    }

    /**
     * `null` is only tolerated as a member of a NULLABLE enum. Without `nullable` the document says
     * "a string, and one of these values", and `null` is neither — the same contradiction as a bool.
     */
    public function testNullMemberWithoutNullableIsRefused(): void
    {
        $openApi = [
            'openapi' => '3.0.3',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => ['Choice' => ['type' => 'string', 'enum' => ['a', null]]]],
        ];

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('"enum" at #/components/schemas/Choice/enum/1 is null, which is not of the schema\'s type string.');

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'NsNullNotNullable');
    }

    /**
     * The same rule for a string-typed enum, and the case it must NOT reject: `null` inside a
     * `nullable` enum is how an optional enum is spelled.
     */
    public function testStringEnumRejectsABooleanMemberButKeepsNullableNull(): void
    {
        $spec = static fn(array $enum, bool $nullable): array => [
            'openapi' => '3.0.3',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Choice' => ['type' => 'string', 'nullable' => $nullable, 'enum' => $enum],
                ],
            ],
        ];

        // A nullable enum is accepted, and is an enum class of its other members: the null belongs to
        // the nullability, and a property naming it is `?Choice`.
        $this->generator->generateFromArray($spec(['a', null], true), $this->outputDirectory, 'NsNullEnum');
        $this->assertFileExists($this->outputDirectory . '/Choice.php');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('"enum" at #/components/schemas/Choice/enum/1 is true, which is not of the schema\'s type string.');

        $this->generator->generateFromArray($spec(['a', true], false), $this->outputDirectory, 'NsBoolEnum');
    }

    public function testEnumDefaultValueRendersEnumCase(): void
    {
        $openApi = [
            'openapi' => '3.0.0',
            'info' => ['title' => 'enum default', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'PriorityEnum' => [
                        'type' => 'integer',
                        'enum' => [1, 2, 3],
                    ],
                    'EnumDefaultModel' => [
                        'type' => 'object',
                        'required' => ['name'],
                        'properties' => [
                            'name' => ['type' => 'string'],
                            'priority' => [
                                '$ref' => '#/components/schemas/PriorityEnum',
                                'default' => 2,
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'NsEnumDefault');

        $file = $this->outputDirectory . '/EnumDefaultModel.php';
        $this->assertFileExists($file);
        $content = (string)file_get_contents($file);

        $this->assertStringContainsString('PriorityEnum::', $content);
    }

    public function testEnumVarnamesAndDescriptionsDriveCaseNames(): void
    {
        $openApi = [
            'openapi' => '3.0.0',
            'info' => ['title' => 'enum varnames', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Status' => [
                        'type' => 'integer',
                        'enum' => [0, 1, 2],
                        'x-enum-varnames' => ['Inactive', 'Active', 'Banned'],
                        'x-enum-descriptions' => ['Not active.', 'Currently active', 'Banned by admin.'],
                    ],
                ],
            ],
        ];

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'NsEnumVarnames');

        $content = (string)file_get_contents($this->outputDirectory . '/Status.php');
        // x-enum-varnames map positionally onto the values.
        $this->assertStringContainsString('case Inactive = 0;', $content);
        $this->assertStringContainsString('case Active = 1;', $content);
        $this->assertStringContainsString('case Banned = 2;', $content);
        // x-enum-descriptions render as a docblock above the case.
        $this->assertStringContainsString('Currently active', $content);
        $this->assertMatchesRegularExpression('/Banned by admin\.\s+\*\/\s+case Banned/s', $content);
    }

    public function testEnumVarnamesLengthMismatchFallsBackToValueNames(): void
    {
        $openApi = [
            'openapi' => '3.0.0',
            'info' => ['title' => 'enum mismatch', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Mismatch' => [
                        'type' => 'integer',
                        'enum' => [1, 2, 3],
                        'x-enum-varnames' => ['One', 'Two'],
                    ],
                ],
            ],
        ];

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'NsEnumMismatch');

        $content = (string)file_get_contents($this->outputDirectory . '/Mismatch.php');
        // Wrong-length x-enum-varnames is ignored; case names fall back to value-derived ones.
        $this->assertStringContainsString('case VALUE_1 = 1;', $content);
        $this->assertStringNotContainsString('case One', $content);
    }

    public function testEnumDefaultUsesVarnameCase(): void
    {
        $openApi = [
            'openapi' => '3.0.0',
            'info' => ['title' => 'enum default varname', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Status' => [
                        'type' => 'integer',
                        'enum' => [0, 1, 2],
                        'x-enum-varnames' => ['Inactive', 'Active', 'Banned'],
                    ],
                    'Holder' => [
                        'type' => 'object',
                        'required' => ['name'],
                        'properties' => [
                            'name' => ['type' => 'string'],
                            'status' => ['$ref' => '#/components/schemas/Status', 'default' => 1],
                        ],
                    ],
                ],
            ],
        ];

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'NsEnumDefaultVarname');

        $content = (string)file_get_contents($this->outputDirectory . '/Holder.php');
        // The default must reference the varname-derived case, not a value-derived one.
        $this->assertStringContainsString('Status::Active', $content);
        $this->assertStringNotContainsString('Status::VALUE_1', $content);
    }

    public function testScalarDefaultValuesRenderForAllTypes(): void
    {
        $openApi = [
            'openapi' => '3.0.0',
            'info' => ['title' => 'scalar defaults', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'ScalarDefaults' => [
                        'type' => 'object',
                        'required' => ['anchor'],
                        'properties' => [
                            'anchor' => ['type' => 'string'],
                            'count' => ['type' => 'integer', 'default' => 5],
                            'ratio' => ['type' => 'number', 'default' => 1.5],
                            'enabled' => ['type' => 'boolean', 'default' => false],
                            'label' => ['type' => 'string', 'default' => "it's here"],
                            'items' => ['type' => 'array', 'items' => ['type' => 'string'], 'default' => []],
                        ],
                    ],
                ],
            ],
        ];

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'NsScalarDefaults');

        $file = $this->outputDirectory . '/ScalarDefaults.php';
        $this->assertFileExists($file);
        $content = (string)file_get_contents($file);

        $this->assertStringContainsString('= 5', $content);
        $this->assertStringContainsString('= 1.5', $content);
        $this->assertStringContainsString('= false', $content);
        $this->assertStringContainsString("\\'s here", $content);
    }

    public function testValidationConstraintsForUnionAllOfNotAndReadOnly(): void
    {
        $openApi = [
            'openapi' => '3.0.0',
            'info' => ['title' => 'constraints matrix', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'ConstraintMatrix' => [
                        'type' => 'object',
                        'required' => ['choice'],
                        'properties' => [
                            'choice' => [
                                'oneOf' => [
                                    ['type' => 'string', 'minLength' => 2],
                                    ['type' => 'integer', 'minimum' => 1],
                                ],
                            ],
                            'combined' => [
                                'type' => 'string',
                                'allOf' => [
                                    ['minLength' => 2],
                                    ['maxLength' => 5],
                                ],
                            ],
                            'excluded' => [
                                'type' => 'string',
                                'not' => ['pattern' => '^x'],
                            ],
                            'readonlyField' => [
                                'type' => 'string',
                                'readOnly' => true,
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'NsConstraintMatrix');

        $file = $this->outputDirectory . '/ConstraintMatrix.php';
        $this->assertFileExists($file);
        $content = (string)file_get_contents($file);

        $this->assertStringContainsString('getConstraints', $content);
        $this->assertStringContainsString('oneOf', $content);
        $this->assertStringContainsString('readOnly', $content);
    }

    public function testParameterRefAndHttpMethodFilteringInQueryParams(): void
    {
        $openApi = [
            'openapi' => '3.0.0',
            'info' => ['title' => 'param refs', 'version' => '1.0.0'],
            'paths' => [
                '/widgets/{id}/actions' => [
                    'get' => [
                        'parameters' => [
                            ['$ref' => '#/components/parameters/IdParam'],
                            [
                                'name' => 'verbose',
                                'in' => 'query',
                                'required' => 'true',
                                'schema' => ['type' => 'boolean'],
                            ],
                            [
                                'name' => 'ignoredHeader',
                                'in' => 'header',
                                'schema' => ['type' => 'string'],
                            ],
                        ],
                        'responses' => ['200' => ['description' => 'OK']],
                    ],
                ],
            ],
            'components' => [
                'parameters' => [
                    'IdParam' => [
                        'name' => 'id',
                        'in' => 'path',
                        'required' => true,
                        'schema' => ['type' => 'string'],
                    ],
                ],
                'schemas' => [],
            ],
        ];

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'NsParamRefs');

        $file = $this->outputDirectory . '/WidgetsActionsGetQueryParams.php';
        $this->assertFileExists($file);
        $content = (string)file_get_contents($file);

        $this->assertStringContainsString('private readonly string $id', $content);
        $this->assertStringContainsString('$verbose', $content);
        // Header parameters are now supported and bound to the 'header' source.
        $this->assertStringContainsString('$ignoredHeader', $content);
        $this->assertStringContainsString('public function isIgnoredHeaderProvided(): bool', $content);
        foreach (['IgnoredHeader' => 'header', 'Id' => 'path', 'Verbose' => 'query'] as $suffix => $location) {
            $this->assertStringContainsString("'in' => '{$location}',\n                'providedGetter' => 'is{$suffix}Provided',", $content);
        }
    }

    public function testCollidingPathParameterEndpointsGenerateDistinctQueryParams(): void
    {
        // Two endpoints whose stripped (parameter-less) names collide must each get
        // their own QueryParams DTO. The first keeps the plain name; the later one is
        // disambiguated with a `By<Param...>` segment built from its path parameters.
        $openApi = [
            'openapi' => '3.0.0',
            'info' => ['title' => 'collision', 'version' => '1.0.0'],
            'paths' => [
                '/parent/{parentId}/child/{childId}' => [
                    'post' => [
                        'parameters' => [
                            ['name' => 'parentId', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']],
                            ['name' => 'childId', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']],
                        ],
                        'responses' => ['200' => ['description' => 'OK']],
                    ],
                ],
                '/parent/{parentId}/child' => [
                    'post' => [
                        'parameters' => [
                            ['name' => 'parentId', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']],
                        ],
                        'responses' => ['200' => ['description' => 'OK']],
                    ],
                ],
            ],
            'components' => ['schemas' => []],
        ];

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'NsCollision');

        $withChild = $this->outputDirectory . '/ParentChildPostQueryParams.php';
        $withoutChild = $this->outputDirectory . '/ParentChildByParentIdPostQueryParams.php';

        $this->assertFileExists($withChild);
        $this->assertFileExists($withoutChild);

        $withChildContent = (string)file_get_contents($withChild);
        $withoutChildContent = (string)file_get_contents($withoutChild);

        // The first-registered endpoint (with {childId}) keeps the plain name and both params.
        $this->assertStringContainsString('private readonly int $parentId', $withChildContent);
        $this->assertStringContainsString('private readonly int $childId', $withChildContent);
        $this->assertStringContainsString(
            needle: 'Route: POST /parent/{parentId}/child/{childId}',
            haystack: $withChildContent,
        );

        // The colliding endpoint is disambiguated and only carries {parentId}.
        $this->assertStringContainsString('private readonly int $parentId', $withoutChildContent);
        $this->assertStringNotContainsString('$childId', $withoutChildContent);
        $this->assertStringContainsString(
            needle: 'Route: POST /parent/{parentId}/child',
            haystack: $withoutChildContent,
        );
    }

    public function testCollidingPathParameterEndpointsGenerateDistinctInlineBodies(): void
    {
        // Same collision root as query params, but for inline request/response bodies:
        // two endpoints differing only by a trailing path parameter must each get their
        // own Request and response DTOs instead of silently overwriting one another.
        $withChildBody = ['type' => 'object', 'properties' => ['withChildBody' => ['type' => 'string']]];
        $withChildResp = ['type' => 'object', 'properties' => ['withChildResp' => ['type' => 'string']]];
        $plainBody = ['type' => 'object', 'properties' => ['plainBody' => ['type' => 'integer']]];
        $plainResp = ['type' => 'object', 'properties' => ['plainResp' => ['type' => 'integer']]];

        $openApi = [
            'openapi' => '3.0.0',
            'info' => ['title' => 'inline collision', 'version' => '1.0.0'],
            'paths' => [
                '/parent/{parentId}/child/{childId}' => [
                    'post' => [
                        'requestBody' => ['content' => ['application/json' => ['schema' => $withChildBody]]],
                        'responses' => [
                            '200' => ['description' => 'OK', 'content' => ['application/json' => ['schema' => $withChildResp]]],
                        ],
                    ],
                ],
                '/parent/{parentId}/child' => [
                    'post' => [
                        'requestBody' => ['content' => ['application/json' => ['schema' => $plainBody]]],
                        'responses' => [
                            '200' => ['description' => 'OK', 'content' => ['application/json' => ['schema' => $plainResp]]],
                        ],
                    ],
                ],
            ],
            'components' => ['schemas' => []],
        ];

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'NsInlineCollision');

        // First-registered endpoint (with {childId}) keeps the plain names.
        $childRequest = (string)file_get_contents($this->outputDirectory . '/ParentChildPostRequest.php');
        $childResponse = (string)file_get_contents($this->outputDirectory . '/ParentChild200.php');
        $this->assertStringContainsString('$withChildBody', $childRequest);
        $this->assertStringContainsString('$withChildResp', $childResponse);

        // Colliding endpoint is disambiguated with a By<Param...> segment.
        $plainRequest = (string)file_get_contents($this->outputDirectory . '/ParentChildByParentIdPostRequest.php');
        $plainResponse = (string)file_get_contents($this->outputDirectory . '/ParentChildByParentId200.php');
        $this->assertStringContainsString('$plainBody', $plainRequest);
        $this->assertStringContainsString('$plainResp', $plainResponse);
        $this->assertStringNotContainsString('$withChildBody', $plainRequest);
        $this->assertStringNotContainsString('$withChildResp', $plainResponse);
    }

    public function testMultipleResponseMediaTypesReuseSingleInlineDto(): void
    {
        // Several media types under one response are the same DTO, not a collision:
        // the owner-aware naming must reuse the plain name, not spawn a numbered clone.
        $schema = ['type' => 'object', 'properties' => ['a' => ['type' => 'string']]];
        $openApi = [
            'openapi' => '3.0.0',
            'info' => ['title' => 'media types', 'version' => '1.0.0'],
            'paths' => [
                '/widgets' => [
                    'get' => [
                        'responses' => [
                            '200' => [
                                'description' => 'OK',
                                'content' => [
                                    'application/json' => ['schema' => $schema],
                                    'application/xml' => ['schema' => $schema],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
            'components' => ['schemas' => []],
        ];

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'NsMediaTypes');

        $this->assertFileExists($this->outputDirectory . '/Widgets200.php');
        $this->assertFileDoesNotExist($this->outputDirectory . '/Widgets2002.php');
    }

    public function testQueryParamsDocBlockReferencesSourceEndpoint(): void
    {
        // A path/query parameter DTO gets a `Route: METHOD /path` doc line so the endpoint it
        // belongs to is discoverable; a plain component schema (not derived from a path) must not.
        $openApi = [
            'openapi' => '3.0.3',
            'info' => ['title' => 'source endpoint', 'version' => '1.0.0'],
            'paths' => [
                '/widgets/{id}/actions' => [
                    'get' => [
                        'parameters' => [
                            [
                                'name' => 'id',
                                'in' => 'path',
                                'required' => true,
                                'schema' => ['type' => 'string'],
                            ],
                        ],
                        'responses' => ['200' => ['description' => 'OK']],
                    ],
                ],
            ],
            'components' => [
                'schemas' => [
                    'Widget' => [
                        'type' => 'object',
                        'required' => ['id'],
                        'properties' => ['id' => ['type' => 'string']],
                    ],
                ],
            ],
        ];

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'NsSourceEndpoint');

        $queryParams = (string)file_get_contents($this->outputDirectory . '/WidgetsActionsGetQueryParams.php');
        $this->assertStringContainsString(' * Route: GET /widgets/{id}/actions', $queryParams);

        // The `Route:` line sits inside the auto-generated notice block, above the class. Generating
        // from an in-memory array (no spec file) carries no `Spec:` line.
        $this->assertMatchesRegularExpression(
            pattern: '~Do not edit this file manually\.\n \* Generated by \S+ \S+\.\n \*\n \* Route: GET /widgets/\{id}/actions\n \* All parameters of `GET /widgets/\{id}/actions`: path\.\n \*/~',
            string: $queryParams,
        );
        $this->assertStringNotContainsString('Spec:', $queryParams);

        // A plain schema DTO is neither endpoint-derived nor synthesised, so no Route/From lines.
        $widget = (string)file_get_contents($this->outputDirectory . '/Widget.php');
        $this->assertStringNotContainsString('Route:', $widget);
        $this->assertStringNotContainsString('From:', $widget);
    }

    public function testGeneratedQueryParamsPassesProjectCodeStyle(): void
    {
        // The `@see` doc line must not break generated code style: the file has to be a fixed point
        // of the project's php-cs-fixer ruleset (dry-run reports nothing to fix).
        $openApi = [
            'openapi' => '3.0.3',
            'info' => ['title' => 'style', 'version' => '1.0.0'],
            'paths' => [
                '/orders/shipment-report/{date}' => [
                    'get' => [
                        'parameters' => [
                            [
                                'name' => 'date',
                                'in' => 'path',
                                'required' => true,
                                'schema' => ['type' => 'string'],
                            ],
                            [
                                'name' => 'limit',
                                'in' => 'query',
                                'schema' => ['type' => 'integer'],
                            ],
                        ],
                        'responses' => ['200' => ['description' => 'OK']],
                    ],
                ],
            ],
            'components' => ['schemas' => []],
        ];

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'NsStyle');

        $file = $this->outputDirectory
            . '/OrdersShipmentReportGetQueryParams.php';
        $this->assertFileExists($file);
        $this->assertStringContainsString(
            needle: ' * Route: GET /orders/shipment-report/{date}',
            haystack: (string)file_get_contents($file),
        );

        $this->assertPassesProjectCodeStyle($file);
    }

    public function testQueryParamsDocBlockReferencesSpecFile(): void
    {
        // When generated from a file, a DTO records the spec it came from as a `Spec:` line whose
        // path is a PhpStorm-navigable @see relative to the generated file, so Ctrl+B opens the
        // source yaml. The path geometry is machine-independent. The doc line must stay style-clean.
        $specDir = $this->outputDirectory . '/spec-src';
        mkdir($specDir, 0o755, true);
        $spec = $specDir . '/orders.yaml';
        file_put_contents(filename: $spec, data: <<<'YAML'
            openapi: 3.0.3
            info:
              title: orders
              version: 1.0.0
            paths:
              /orders/shipment-report/{date}:
                get:
                  parameters:
                    - name: date
                      in: path
                      required: true
                      schema:
                        type: string
                  responses:
                    '200':
                      description: OK
            components:
              schemas:
                Widget:
                  type: object
                  required:
                    - id
                  properties:
                    id:
                      type: string
            YAML);

        $tester = $this->buildTester();
        $out = $this->outputDirectory . '/spec-out';
        $exitCode = $tester->execute([
            '--file' => $spec,
            '--directory' => $out,
            '--namespace' => 'NsSpecFile',
        ]);

        $this->assertSame(0, $exitCode, $tester->getDisplay());

        $file = $out . '/OrdersShipmentReportGetQueryParams.php';
        $this->assertFileExists($file);
        $content = (string)file_get_contents($file);

        // Route reference followed by the spec as a PhpStorm-navigable @see path, relative to this
        // generated file's directory (spec-out/ -> ../spec-src/orders.yaml).
        $this->assertMatchesRegularExpression(
            pattern: '~ \* Route: GET /orders/shipment-report/\{date}\n \* All parameters of `GET /orders/shipment-report/\{date}`: path\.\n \* Spec: @see \.\./spec-src/orders\.yaml\n~',
            string: $content,
        );

        // The `Spec:` line is emitted for every DTO with a known source file, not only param DTOs.
        $widget = (string)file_get_contents($out . '/Widget.php');
        $this->assertStringContainsString(' * Spec: @see ../spec-src/orders.yaml', $widget);
        $this->assertStringNotContainsString('Route:', $widget);

        $this->assertPassesProjectCodeStyle($file);
    }

    public function testYii3ClassCarriesTheGeneratedNoticeAndItsSource(): void
    {
        // yii3 emitted the notice only on a union interface: a class had no docblock at all, so neither
        // "do not edit" nor the route and spec it came from — every other mode writes both.
        $specDir = $this->outputDirectory . '/yii3-src';
        mkdir($specDir, 0o755, true);
        $spec = $specDir . '/widgets.yaml';
        file_put_contents(filename: $spec, data: <<<'YAML'
            openapi: 3.0.3
            info:
              title: widgets
              version: 1.0.0
            paths:
              /widgets/{id}:
                get:
                  parameters:
                    - name: id
                      in: path
                      required: true
                      schema:
                        type: string
                  responses:
                    '200':
                      description: OK
            components:
              schemas:
                Widget:
                  type: object
                  required:
                    - id
                  properties:
                    id:
                      type: string
            YAML);

        $out = $this->outputDirectory . '/yii3-out';
        $tester = $this->buildTester();
        $exitCode = $tester->execute([
            '--file' => $spec,
            '--directory' => $out,
            '--namespace' => 'NsYii3Doc',
            '--mode' => 'yii3',
        ]);
        $this->assertSame(0, $exitCode, $tester->getDisplay());

        $params = (string)file_get_contents($out . '/WidgetsGetQueryParams.php');
        $this->assertMatchesRegularExpression(
            pattern: '~/\*\*\n \* NOTE: This DTO is auto-generated from an OpenAPI schema\.\n \* Do not edit this file manually\.\n \* Generated by \S+ \S+\.\n \*\n \* Route: GET /widgets/\{id}\n \* All parameters of `GET /widgets/\{id}`: path\.\n \* Spec: @see \.\./yii3-src/widgets\.yaml\n \*/\n~',
            string: $params,
        );

        $widget = (string)file_get_contents($out . '/Widget.php');
        $this->assertStringContainsString(' * NOTE: This DTO is auto-generated from an OpenAPI schema.', $widget);
        $this->assertStringContainsString(' * Spec: @see ../yii3-src/widgets.yaml', $widget);
    }

    public function testDocBlockMetadataAcrossDtoKinds(): void
    {
        // Route (request/response bodies), From (synthesised inline nested object / array-item), and
        // the absence of both on a plain schema. Uses generateFromArray, so no `Spec:` line appears.
        $openApi = [
            'openapi' => '3.0.3',
            'info' => ['title' => 'kinds', 'version' => '1.0.0'],
            'paths' => [
                '/orders' => [
                    'post' => [
                        'requestBody' => [
                            'content' => [
                                'application/json' => [
                                    'schema' => [
                                        'type' => 'object',
                                        'properties' => ['note' => ['type' => 'string']],
                                    ],
                                ],
                            ],
                        ],
                        'responses' => [
                            '200' => [
                                'description' => 'OK',
                                'content' => [
                                    'application/json' => [
                                        'schema' => [
                                            'type' => 'object',
                                            'properties' => ['ok' => ['type' => 'boolean']],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
            'components' => [
                'schemas' => [
                    'Order' => [
                        'type' => 'object',
                        'properties' => [
                            'address' => [
                                'type' => 'object',
                                'properties' => ['city' => ['type' => 'string']],
                            ],
                            'tags' => [
                                'type' => 'array',
                                'items' => [
                                    'type' => 'object',
                                    'properties' => ['label' => ['type' => 'string']],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'NsKinds');

        $request = (string)file_get_contents($this->outputDirectory . '/OrdersPostRequest.php');
        $this->assertStringContainsString(' * Route: POST /orders', $request);

        $response = (string)file_get_contents($this->outputDirectory . '/Orders200.php');
        $this->assertStringContainsString(' * Route: POST /orders', $response);

        // Inline nested object → From: Owner.property; inline array-of-objects item → …property[].
        $address = (string)file_get_contents($this->outputDirectory . '/OrderAddress.php');
        $this->assertStringContainsString(' * From: Order.address', $address);
        $this->assertStringNotContainsString('Route:', $address);

        $tagsItem = (string)file_get_contents($this->outputDirectory . '/OrderTagsItem.php');
        $this->assertStringContainsString(' * From: Order.tags[]', $tagsItem);

        // The plain parent schema carries neither.
        $order = (string)file_get_contents($this->outputDirectory . '/Order.php');
        $this->assertStringNotContainsString('Route:', $order);
        $this->assertStringNotContainsString('From:', $order);
    }

    public function testDocBlockMetadataForEnums(): void
    {
        // Enums get the same doc metadata as DTOs: `Spec:` for every enum with a source file, and
        // `From:` for enums synthesised from an inline (property / array-item) schema. Generated
        // from a file so the navigable `Spec:` @see path is present and must stay style-clean.
        $specDir = $this->outputDirectory . '/enum-src';
        mkdir($specDir, 0o755, true);
        $spec = $specDir . '/enums.yaml';
        file_put_contents(filename: $spec, data: <<<'YAML'
            openapi: 3.0.3
            info:
              title: enums
              version: 1.0.0
            paths: {}
            components:
              schemas:
                Color:
                  type: string
                  enum: [red, green, blue]
                Order:
                  type: object
                  properties:
                    status:
                      type: string
                      enum: [new, paid, shipped]
                    labels:
                      type: array
                      items:
                        type: string
                        enum: [a, b, c]
            YAML);

        $tester = $this->buildTester();
        $out = $this->outputDirectory . '/enum-out';
        $exitCode = $tester->execute(['--file' => $spec, '--directory' => $out, '--namespace' => 'NsEnums']);
        $this->assertSame(0, $exitCode, $tester->getDisplay());

        // Top-level component enum: Spec only, no From.
        $colorFile = $out . '/Color.php';
        $color = (string)file_get_contents($colorFile);
        $this->assertStringContainsString(' * Spec: @see ../enum-src/enums.yaml', $color);
        $this->assertStringNotContainsString('From:', $color);

        // Inline property enum → From: Owner.property (+ Spec).
        $status = (string)file_get_contents($out . '/OrderStatus.php');
        $this->assertStringContainsString(' * From: Order.status', $status);
        $this->assertStringContainsString(' * Spec: @see ../enum-src/enums.yaml', $status);

        // Inline array-item enum → From: Owner.property[].
        $labelsItem = (string)file_get_contents($out . '/OrderLabelsItem.php');
        $this->assertStringContainsString(' * From: Order.labels[]', $labelsItem);

        $this->assertPassesProjectCodeStyle($colorFile);
    }

    public function testSynthesizedDtoInheritsOwnerRoute(): void
    {
        // A DTO/enum synthesised from an endpoint-derived owner (params, request/response body)
        // inherits that owner's `Route:` line — even across several nesting levels — so the endpoint
        // is visible without hopping through the `From:` chain.
        $openApi = [
            'openapi' => '3.0.3',
            'info' => ['title' => 'route propagation', 'version' => '1.0.0'],
            'paths' => [
                '/api/catalog/widgets' => [
                    'get' => [
                        'parameters' => [
                            [
                                'name' => 'scope',
                                'in' => 'query',
                                'schema' => ['type' => 'string', 'enum' => ['top', 'all']],
                            ],
                        ],
                        'responses' => ['200' => ['description' => 'OK']],
                    ],
                    'post' => [
                        'requestBody' => [
                            'content' => [
                                'application/json' => [
                                    'schema' => [
                                        'type' => 'object',
                                        'properties' => [
                                            'filter' => [
                                                'type' => 'object',
                                                'properties' => [
                                                    'kind' => ['type' => 'string', 'enum' => ['a', 'b']],
                                                ],
                                            ],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                        'responses' => ['200' => ['description' => 'OK']],
                    ],
                ],
            ],
            'components' => ['schemas' => []],
        ];

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'NsRoute');

        // Inline enum off a query parameter → owner's GET route.
        $scope = (string)file_get_contents($this->outputDirectory . '/ApiCatalogWidgetsGetQueryParamsScope.php');
        $this->assertStringContainsString(' * Route: GET /api/catalog/widgets', $scope);
        $this->assertStringContainsString(' * From: ApiCatalogWidgetsGetQueryParams.scope', $scope);

        // Same inheritance for a nested object DTO (not just enums).
        $filter = (string)file_get_contents($this->outputDirectory . '/ApiCatalogWidgetsPostRequestFilter.php');
        $this->assertStringContainsString(' * Route: POST /api/catalog/widgets', $filter);
        $this->assertStringContainsString(' * From: ApiCatalogWidgetsPostRequest.filter', $filter);

        // Enum nested two levels under a request body still inherits the POST route (transitive).
        $kind = (string)file_get_contents($this->outputDirectory . '/ApiCatalogWidgetsPostRequestFilterKind.php');
        $this->assertStringContainsString(' * Route: POST /api/catalog/widgets', $kind);
        $this->assertStringContainsString(' * From: ApiCatalogWidgetsPostRequestFilter.kind', $kind);
    }

    /**
     * Asserts a generated file is a fixed point of the project's php-cs-fixer ruleset (a dry-run
     * finds nothing to fix). Skips when the fixer binary is not installed.
     */
    private function assertPassesProjectCodeStyle(string $file): void
    {
        $projectRoot = dirname(__DIR__, 2);
        $binary = $projectRoot . '/vendor/bin/php-cs-fixer';
        if (!is_file($binary)) {
            $this->markTestSkipped('php-cs-fixer binary not installed.');
        }

        $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($binary)
            . ' fix ' . escapeshellarg($file)
            . ' --dry-run --path-mode=override --using-cache=no'
            . ' --config=' . escapeshellarg($projectRoot . '/.php-cs-fixer.php')
            . ' 2>&1';

        $output = [];
        $exitCode = 0;
        exec($command, $output, $exitCode);

        $this->assertSame(0, $exitCode, implode("\n", $output));
    }

    /**
     * @param array<string, mixed> $propertySchema
     */
    private function resolveUnion(array $propertySchema, string $keyword): mixed
    {
        // The property model is a service of the command's DtoGenerator (3.1).
        $generator = (new ReflectionProperty($this->generator, 'generator'))->getValue($this->generator);
        $this->assertIsObject($generator);
        $types = (new ReflectionProperty($generator, 'types'))->getValue($generator);
        $this->assertIsObject($types);
        $method = new ReflectionMethod($types, 'resolveComposedUnionPropertyType');

        return $method->invoke($types, $propertySchema, $keyword, 'Owner', 'prop');
    }

    public function testResolveComposedUnionPropertyTypeBranches(): void
    {
        // Non-array variants → mixed (nullability preserved from the schema).
        $this->assertSame(['mixed', false], $this->resolveUnion(['oneOf' => 'nope'], 'oneOf'));
        $this->assertSame(['mixed', true], $this->resolveUnion(['oneOf' => 'nope', 'nullable' => true], 'oneOf'));

        // A non-array branch is skipped; the scalar branch still resolves.
        $this->assertSame(['string', false], $this->resolveUnion(['oneOf' => [null, ['type' => 'string']]], 'oneOf'));

        // A `type: null` branch adds null and contributes no type → union collapses to mixed|null.
        $this->assertSame(['mixed', true], $this->resolveUnion(['oneOf' => [['type' => 'null']]], 'oneOf'));

        // A nullable branch flips the whole union nullable.
        $this->assertSame(
            expected: ['string|int', true],
            actual: $this->resolveUnion(['oneOf' => [['type' => 'string', 'nullable' => true], ['type' => 'integer']]], 'oneOf'),
        );

        // A branch that takes every value collapses the whole union to mixed — null among them (5.3.4).
        $this->assertSame(['mixed', true], $this->resolveUnion(['oneOf' => [[], ['type' => 'string']]], 'oneOf'));

        // An array-typed branch is flattened to the bare `array` type in the union.
        $this->assertSame(
            expected: ['array|int', false],
            actual: $this->resolveUnion(
                propertySchema: ['oneOf' => [['type' => 'array', 'items' => ['type' => 'string']], ['type' => 'integer']]],
                keyword: 'oneOf',
            ),
        );
    }

    public function testExecuteDefaultsToRuntimeModeAndSucceeds(): void
    {
        // No --mode → mode defaults to runtime; a valid spec generates successfully.
        $tester = $this->buildTester();
        $exitCode = $tester->execute([
            '--file' => __DIR__ . '/../fixtures/additional-properties.yaml',
            '--directory' => $this->outputDirectory . '/cli-runtime',
        ]);

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('Generated', $tester->getDisplay());
    }

    public function testExecuteDtoGeneratorDirectoryDefaultsToCommon(): void
    {
        // --runtime-services-directory present without a value → defaults to "Common" and copies
        // the runtime services there.
        $tester = $this->buildTester();
        $exitCode = $tester->execute([
            '--file' => __DIR__ . '/../fixtures/additional-properties.yaml',
            '--directory' => $this->outputDirectory . '/cli-common',
            '--runtime-services-directory' => null,
        ]);

        $this->assertSame(0, $exitCode);
        $this->assertFileExists($this->outputDirectory . '/cli-common/Common/DtoDeserializer.php');
    }

    public function testExecuteWithPsr7PrintsBridgeNote(): void
    {
        $tester = $this->buildTester();
        $exitCode = $tester->execute([
            '--file' => __DIR__ . '/../fixtures/additional-properties.yaml',
            '--directory' => $this->outputDirectory . '/cli-psr7',
            '--runtime-services-directory' => null,
            '--with-psr7' => true,
        ]);

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('symfony/psr-http-message-bridge', $tester->getDisplay());
        $this->assertFileExists($this->outputDirectory . '/cli-psr7/Common/DtoDeserializerPsr7.php');
    }

    public function testExecuteWithPsr7WithoutAServicesDirectoryWarnsInsteadOfClaimingACopy(): void
    {
        $tester = $this->buildTester();
        $exitCode = $tester->execute([
            '--file' => __DIR__ . '/../fixtures/additional-properties.yaml',
            '--directory' => $this->outputDirectory . '/cli-psr7-vendor',
            '--with-psr7' => true,
        ]);

        $display = (string)preg_replace('/\s+/', ' ', $tester->getDisplay());
        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('--with-psr7 is ignored without --runtime-services-directory', $display);
        $this->assertStringNotContainsString('PSR-7 deserializer copied', $display);
        $this->assertFileDoesNotExist($this->outputDirectory . '/cli-psr7-vendor/Common/DtoDeserializerPsr7.php');
    }

    /**
     * @param array<string, mixed> $options
     */
    #[DataProvider('ignoredOptionProvider')]
    public function testAnOptionTheModeIgnoresIsReported(array $options, string $warning): void
    {
        $tester = $this->buildTester();
        $exitCode = $tester->execute([
            '--file' => __DIR__ . '/../fixtures/additional-properties.yaml',
            '--directory' => $this->outputDirectory . '/cli-ignored',
            ...$options,
        ]);

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString($warning, (string)preg_replace('/\s+/', ' ', $tester->getDisplay()));
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function ignoredOptionProvider(): iterable
    {
        yield 'symfony path params in runtime mode' => [['--symfony-path-params' => true], 'Option --symfony-path-params is ignored with --mode=runtime'];
        yield 'no form request in symfony mode' => [['--mode' => 'symfony', '--no-laravel-form-request' => true], 'Option --no-laravel-form-request is ignored with --mode=symfony'];
        yield 'services directory in symfony mode' => [['--mode' => 'symfony', '--runtime-services-directory' => null], 'Options --runtime-services-directory and --runtime-services-namespace are ignored with --mode=symfony'];
        yield 'services namespace in laravel mode' => [['--mode' => 'laravel', '--runtime-services-namespace' => 'Cli\Common'], 'Options --runtime-services-directory and --runtime-services-namespace are ignored with --mode=laravel'];
        yield 'traits directory in runtime mode' => [['--traits-directory' => 'cli-ignored-traits'], 'Options --traits-directory and --traits-namespace are ignored with --mode=runtime'];
        yield 'traits namespace in runtime mode' => [['--traits-namespace' => 'Cli\Traits'], 'Options --traits-directory and --traits-namespace are ignored with --mode=runtime'];
        yield 'traits namespace without a directory' => [['--mode' => 'symfony', '--traits-namespace' => 'Cli\Traits'], 'Option --traits-namespace is ignored without --traits-directory'];
    }

    #[DataProvider('wrongKindNodeProvider')]
    public function testANodeOfTheWrongKindStopsGeneration(string $yaml, string $path): void
    {
        $tester = $this->buildTester();
        $exitCode = $tester->execute([
            '--file' => $this->writeSpec("openapi: 3.0.3\ninfo: {title: t, version: '1'}\n" . $yaml),
            '--directory' => $this->outputDirectory . '/cli-wrong-kind',
        ]);

        $display = (string)preg_replace('/\s+/', ' ', $tester->getDisplay());
        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString(sprintf('declares `%s` as', $path), $display);
    }

    /**
     * @return iterable<string, array{0: string, 1: string}>
     */
    public static function wrongKindNodeProvider(): iterable
    {
        yield 'components.schemas' => ["components:\n  schemas: widgets\n", 'components.schemas'];
        yield 'paths' => ["paths: widgets\n", 'paths'];
        yield 'properties' => ["components:\n  schemas:\n    Widget:\n      type: object\n      properties: colors\n", 'Widget.properties'];
    }

    public function testExecuteExtractsInlineResponseRequestAndParameterSchemas(): void
    {
        // A spec with inline request/response object schemas and path/query parameters exercises
        // registerDocumentSchemas' inline block plus extractInline{Response,Request,Parameter}Schemas
        // and the parameter resolution helpers.
        $tester = $this->buildTester();
        $out = $this->outputDirectory . '/cli-inline';
        $exitCode = $tester->execute([
            '--file' => __DIR__ . '/../fixtures/inline-schemas.yaml',
            '--directory' => $out,
        ]);

        $this->assertSame(0, $exitCode, $tester->getDisplay());
        // Inline request body object → its own DTO (named from path + method).
        $this->assertFileExists($out . '/WidgetsPostRequest.php');
        // Inline response object → its own DTO (named from path + status code).
        $this->assertFileExists($out . '/Widgets200.php');
        // Path/query parameters → a params DTO.
        $this->assertFileExists($out . '/WidgetsGetQueryParams.php');
    }
}
