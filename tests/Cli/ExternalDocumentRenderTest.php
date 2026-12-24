<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Cli;

use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Tests\Fuzz\SoakHarness;
use OpenapiPhpDtoGenerator\Tests\Yii3\Yii3Container;
use ParseError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Symfony\Component\Console\Tester\CommandTester;
use Throwable;

/**
 * Rendering reads the registry analysis completed, and nothing else: no document is read once the first
 * class renders (5.4.0). A schema inlined out of another document carried that document's relative
 * references into the extraction of a class of the root document, and yii3, pointing a reference a bound
 * left at the fold of its class, resolved it beside the root document: "Referenced OpenAPI file not found",
 * or — a file of that name there too — another document read while the classes rendered, which the frozen
 * registry refused.
 *
 * The soaks generate single documents; this runs documents that `$ref` one another in every mode.
 */
final class ExternalDocumentRenderTest extends TestCase
{
    private const array MODES = [
        GenerateDtoCommand::ATTRIBUTE_MODE_RUNTIME,
        GenerateDtoCommand::ATTRIBUTE_MODE_SYMFONY,
        GenerateDtoCommand::ATTRIBUTE_MODE_LARAVEL,
        GenerateDtoCommand::ATTRIBUTE_MODE_LARAVEL_DATA,
        GenerateDtoCommand::ATTRIBUTE_MODE_YII3,
    ];

    /** The multi-document fixtures of the repository, each by its root documents. */
    private const array FIXTURES = [
        'external-ref' => ['root.yaml', 'root-nested.yaml'],
        'external-ref-allof' => ['root.yaml'],
        'external-ref-discriminator' => ['root.yaml'],
        'external-ref-samefile' => ['root.yaml'],
        'external-ref-selective' => ['root.yaml'],
        'external-ref-temporal' => ['root.yml'],
        'scalar-alias-ref' => ['root.yaml'],
    ];

    private string $root = '';

    protected function setUp(): void
    {
        $this->root = (string)realpath(sys_get_temp_dir()) . '/opg-external-render-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/split/common', 0o775, true);
        mkdir($this->root . '/single', 0o775, true);

        foreach (self::schemas() as $file => $declared) {
            file_put_contents($this->root . '/split/' . $file . '.json', (string)json_encode(self::document($declared)));
        }
        // Beside the root document, a file of the name the shared documents reach beside themselves: a reference
        // resolved against the wrong document reads it.
        file_put_contents($this->root . '/split/place.json', (string)json_encode(self::document([
            'Spot' => ['type' => 'object', 'properties' => ['label' => ['type' => 'integer']]],
        ])));

        // The same schemas in one document, every reference local.
        $single = [];
        foreach (self::schemas() as $declared) {
            $single = [...$single, ...self::localized($declared)];
        }
        file_put_contents($this->root . '/single/api.json', (string)json_encode(self::document($single)));
    }

    /**
     * @param array<array-key, mixed> $schema
     * @return array<array-key, mixed>
     */
    private static function localized(array $schema): array
    {
        $local = [];
        foreach ($schema as $key => $value) {
            $local[$key] = match (true) {
                $key === '$ref' && is_string($value) => (string)preg_replace('/^[^#]+#/', '#', $value),
                is_array($value) => self::localized($value),
                default => $value,
            };
        }

        return $local;
    }

    protected function tearDown(): void
    {
        SoakHarness::deleteRecursively($this->root);
    }

    #[DataProvider('fixturesInEveryMode')]
    public function testEveryMultiDocumentFixtureGeneratesInEveryMode(string $rootDocument, string $mode): void
    {
        $this->generate(file: __DIR__ . '/../fixtures/' . $rootDocument, target: $this->root . '/Fixture/Dto', namespace: 'RenderFixture\Dto', mode: $mode, traitsRoot: 'Fixture');
        $this->assertParses($this->root . '/Fixture');
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function fixturesInEveryMode(): iterable
    {
        foreach (self::FIXTURES as $fixture => $roots) {
            foreach ($roots as $rootDocument) {
                foreach (self::MODES as $mode) {
                    yield $fixture . '/' . $rootDocument . ' ' . $mode => [$fixture . '/' . $rootDocument, $mode];
                }
            }
        }
    }

    #[DataProvider('modes')]
    public function testDocumentsThatReferenceEachOtherGenerateInEveryMode(string $mode): void
    {
        $this->generateSplit(variant: 'Split', mode: $mode);
        $this->assertParses($this->root . '/Split');

        $listed = scandir($this->root . '/Split/Shared');
        $this->assertIsArray($listed);
        foreach (['Holder.php', 'Info.php', 'Spot.php', 'Cat.php', 'Dog.php', 'Shape.php'] as $class) {
            $this->assertContains($class, $listed, $mode);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function modes(): iterable
    {
        foreach (self::MODES as $mode) {
            yield $mode => [$mode];
        }
    }

    /** yii3 judges a body as it does when every schema sits in one document. */
    public function testYii3JudgesTheDocumentsAsTheSingleDocument(): void
    {
        $this->generateSplit(variant: 'Split', mode: GenerateDtoCommand::ATTRIBUTE_MODE_YII3);
        $this->generate(file: $this->root . '/single/api.json', target: $this->root . '/Single/Api', namespace: 'RenderSingle\Api', mode: GenerateDtoCommand::ATTRIBUTE_MODE_YII3, traitsRoot: 'Single');
        $this->registerAutoloader(namespace: 'RenderSplit\\', directory: $this->root . '/Split');
        $this->registerAutoloader(namespace: 'RenderSingle\\', directory: $this->root . '/Single');

        $split = [];
        $single = [];
        foreach (self::payloads() as $case => $payload) {
            $split[$case] = self::verdict(class: 'RenderSplit\Api\Probe', payload: $payload);
            $single[$case] = self::verdict(class: 'RenderSingle\Api\Probe', payload: $payload);
        }

        $this->assertSame($single, $split);
        $this->assertSame('valid', $split['a holder']);
        $this->assertSame('valid', $split['a nested spot']);
        $this->assertNotSame('valid', $split['a short spot label']);
        $this->assertNotSame('valid', $split['a short label two spots down']);
        $this->assertSame('valid', $split['a cat in the holder']);
        $this->assertNotSame('valid', $split['a short meow in the holder']);
        $this->assertNotSame('valid', $split['a cat at a short spot']);
        $this->assertSame('valid', $split['a chosen member']);
        $this->assertNotSame('valid', $split['a member with a short meow']);
        $this->assertNotSame('valid', $split['a map with a short spot']);
        $this->assertSame('valid', $split['a circle']);
        $this->assertNotSame('valid', $split['a small circle']);
        foreach ($split as $case => $verdict) {
            $this->assertStringStartsNotWith('crash', $verdict, $case);
        }
    }

    /**
     * An inline `allOf` over a schema of another document that is itself composed of a third: its members'
     * references are relative to ITS document. Merged into a class of the root — as items, a property, a map
     * value, a union branch, a component, a discriminated member — they were looked up beside the root
     * document: "Referenced OpenAPI file not found", or the file of that name there was read instead (5.4.0).
     * The decoys beside the root are no documents, so reading one refuses the run; and a schema of the root
     * merged into a class of a referenced document resolves from the root as well.
     */
    #[DataProvider('modes')]
    public function testAComposedSchemaOfAnotherDocumentKeepsItsReferences(string $mode): void
    {
        mkdir($this->root . '/composed/common', 0o775, true);
        foreach (self::composedDocuments() as $file => $schemas) {
            file_put_contents($this->root . '/composed/' . $file . '.json', (string)json_encode(self::document($schemas)));
        }
        foreach (['place', 'shared'] as $decoy) {
            file_put_contents($this->root . '/composed/' . $decoy . '.json', (string)json_encode(['decoy' => 'never read']));
        }

        $this->generate(
            file: $this->root . '/composed/api.json',
            target: $this->root . '/Composed/Api',
            namespace: 'RenderComposed\Api',
            mode: $mode,
            traitsRoot: 'Composed',
            refs: [$this->root . '/composed/common=' . $this->root . '/Composed/Shared=RenderComposed\Shared'],
        );
        $this->assertParses($this->root . '/Composed');
        /** @var SplFileInfo $file */
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->root . '/Composed', RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            $this->assertStringNotContainsString($this->root . '/composed', (string)file_get_contents($file->getPathname()), $file->getPathname());
        }
        $listed = scandir($this->root . '/Composed/Shared');
        $this->assertIsArray($listed);
        foreach (['Zeta.php', 'Pluk.php', 'Vornak.php', 'Kid.php'] as $class) {
            $this->assertContains($class, $listed, $mode);
        }
        if ($mode !== GenerateDtoCommand::ATTRIBUTE_MODE_YII3) {
            return;
        }

        $this->registerAutoloader(namespace: 'RenderComposed\\', directory: $this->root . '/Composed');
        $pluk = static fn(string $label): array => ['common' => 'abc', 'back' => ['a' => $label]];
        $verdicts = [];
        foreach (['list', 'one', 'map'] as $property) {
            $value = $property === 'list' ? [$pluk('ab') + ['q' => 1]] : ($property === 'map' ? ['k' => $pluk('ab')] : $pluk('ab'));
            $short = $property === 'list' ? [$pluk('a') + ['q' => 1]] : ($property === 'map' ? ['k' => $pluk('a')] : $pluk('a'));
            $verdicts[$property] = [
                self::verdict(class: 'RenderComposed\Api\Probe', payload: [$property => $value]),
                self::verdict(class: 'RenderComposed\Api\Probe', payload: [$property => $short]) !== 'valid',
            ];
        }
        $this->assertSame(['list' => ['valid', true], 'one' => ['valid', true], 'map' => ['valid', true]], $verdicts);
    }

    /**
     * The documents of {@see testAComposedSchemaOfAnotherDocumentKeepsItsReferences()}, by file.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function composedDocuments(): array
    {
        $zeta = ['$ref' => 'common/shared.json#/components/schemas/Zeta'];
        $withQ = static fn(array $schema): array => ['allOf' => [$schema, ['type' => 'object', 'properties' => ['q' => ['type' => 'integer']]]]];

        return [
            'api' => [
                'Probe' => ['type' => 'object', 'properties' => [
                    'list' => ['type' => 'array', 'items' => $withQ($zeta)],
                    'one' => $withQ($zeta),
                    'map' => ['type' => 'object', 'additionalProperties' => $withQ($zeta)],
                    'either' => ['oneOf' => [$withQ($zeta), ['type' => 'string']]],
                    'any' => ['anyOf' => [$withQ($zeta), ['type' => 'integer']]],
                    'tagged' => [
                        'oneOf' => [
                            ['allOf' => [$zeta, ['type' => 'object', 'required' => ['kind'], 'properties' => ['kind' => ['const' => 'one']]]]],
                            ['type' => 'object', 'required' => ['kind'], 'properties' => ['kind' => ['const' => 'two']]],
                        ],
                        'discriminator' => ['propertyName' => 'kind'],
                    ],
                    'kid' => $withQ(['$ref' => 'common/kid.json#/components/schemas/Kid']),
                ]],
                'Whole' => $withQ($zeta),
                'Base' => ['type' => 'object', 'properties' => ['v' => ['$ref' => 'common/shared.json#/components/schemas/Vornak']]],
            ],
            'common/shared' => [
                'Vornak' => ['type' => 'object', 'required' => ['a'], 'properties' => ['a' => ['type' => 'string', 'minLength' => 2]]],
                'Zeta' => ['allOf' => [
                    ['$ref' => 'place.json#/components/schemas/Pluk'],
                    ['type' => 'object', 'properties' => ['zz' => ['type' => 'integer']]],
                ]],
            ],
            'common/place' => [
                'Pluk' => ['type' => 'object', 'required' => ['back'], 'properties' => [
                    'common' => ['type' => 'string'],
                    'back' => ['$ref' => 'shared.json#/components/schemas/Vornak'],
                    'many' => ['type' => 'array', 'items' => ['$ref' => 'shared.json#/components/schemas/Vornak']],
                ]],
            ],
            'common/kid' => [
                'Kid' => ['allOf' => [
                    ['$ref' => '../api.json#/components/schemas/Base'],
                    ['type' => 'object', 'properties' => ['k' => ['type' => 'string']]],
                ]],
            ],
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private static function payloads(): array
    {
        $info = ['spot' => null];

        return [
            'a holder' => ['holder' => ['info' => $info]],
            'a nested spot' => ['holder' => ['info' => ['spot' => ['label' => 'ab', 'parent' => ['label' => 'cd']]]]],
            'a short spot label' => ['holder' => ['info' => ['spot' => ['label' => 'a']]]],
            'a short label two spots down' => ['holder' => ['info' => ['spot' => ['label' => 'ab', 'parent' => ['label' => 'abc', 'parent' => ['label' => 'x']]]]]],
            'a numeric spot label' => ['holder' => ['info' => ['spot' => ['label' => 7]]]],
            'a cat in the holder' => ['holder' => ['info' => ['pet' => ['meow' => 'ab']]]],
            'a short meow in the holder' => ['holder' => ['info' => ['pet' => ['meow' => 'a']]]],
            'a dog in the holder' => ['holder' => ['info' => ['pet' => ['bark' => 4]]]],
            'a cat at a short spot' => ['pet' => ['meow' => 'ab', 'home' => ['label' => 'a']]],
            'a cat at home' => ['pet' => ['meow' => 'ab', 'home' => ['label' => 'ab']]],
            'a low bark' => ['pet' => ['bark' => 1]],
            'a teal dog' => ['pet' => ['bark' => 5, 'colour' => 'teal']],
            'an odd colour' => ['pet' => ['bark' => 5, 'colour' => 'pink']],
            'a circle' => ['shape' => ['kind' => 'circle', 'radius' => 3]],
            'a small circle' => ['shape' => ['kind' => 'circle', 'radius' => 0]],
            'a square' => ['shape' => ['kind' => 'square', 'side' => 2]],
            'an unknown shape' => ['shape' => ['kind' => 'blob']],
            'a chosen member' => ['holder' => ['info' => $info, 'members' => [['meow' => 'ab', 'chosen' => true]]]],
            'a member with a short meow' => ['holder' => ['info' => $info, 'members' => [['meow' => 'a', 'chosen' => true]]]],
            'a member at a short spot' => ['holder' => ['info' => $info, 'members' => [['meow' => 'ab', 'home' => ['label' => 'a']]]]],
            'a map of spots' => ['holder' => ['info' => $info, 'spots' => ['north' => ['label' => 'ab'], 'south' => null]]],
            'a map with a short spot' => ['holder' => ['info' => $info, 'spots' => ['north' => ['label' => 'a']]]],
            'either a spot or a dog' => ['holder' => ['info' => $info, 'either' => [['label' => 'ab'], ['bark' => 4]]]],
            'either a low bark' => ['holder' => ['info' => $info, 'either' => [['bark' => 1]]]],
            'holders' => ['holders' => [['info' => $info], ['info' => ['spot' => ['label' => 'a']]]]],
        ];
    }

    /**
     * The schemas by the file that declares them; references as the split documents write them.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function schemas(): array
    {
        $traits = [
            'colour' => ['type' => 'string', 'enum' => ['amber', 'slate', 'teal']],
            'weight' => ['type' => 'number', 'minimum' => 0.5, 'maximum' => 90],
            'nickname' => ['type' => 'string', 'maxLength' => 12, 'pattern' => '^[a-z]+$'],
        ];
        $nullableRef = static fn(string $ref): array => ['nullable' => true, 'allOf' => [['$ref' => $ref]]];

        return [
            'api' => [
                'Probe' => ['type' => 'object', 'properties' => [
                    'holder' => ['$ref' => 'common/holder.json#/components/schemas/Holder'],
                    'holders' => ['type' => 'array', 'items' => ['$ref' => 'common/holder.json#/components/schemas/Holder']],
                    'pet' => ['oneOf' => [['$ref' => 'common/animals.json#/components/schemas/Cat'], ['$ref' => 'common/animals.json#/components/schemas/Dog']]],
                    'shape' => ['$ref' => 'common/shapes.json#/components/schemas/Shape'],
                ]],
            ],
            'common/holder' => [
                'Holder' => ['type' => 'object', 'required' => ['info'], 'properties' => [
                    'info' => ['$ref' => '#/components/schemas/Info'],
                    'members' => ['type' => 'array', 'items' => ['allOf' => [
                        ['$ref' => 'animals.json#/components/schemas/Cat'],
                        ['type' => 'object', 'properties' => ['chosen' => ['type' => 'boolean']]],
                    ]]],
                    'spots' => ['type' => 'object', 'additionalProperties' => $nullableRef('place.json#/components/schemas/Spot')],
                    'either' => ['type' => 'array', 'items' => ['anyOf' => [['$ref' => 'place.json#/components/schemas/Spot'], ['$ref' => 'animals.json#/components/schemas/Dog']]]],
                ]],
                'Info' => ['type' => 'object', 'properties' => [
                    'spot' => $nullableRef('place.json#/components/schemas/Spot'),
                    'pet' => ['oneOf' => [['$ref' => 'animals.json#/components/schemas/Cat'], ['$ref' => 'animals.json#/components/schemas/Dog']]],
                ]],
            ],
            'common/place' => [
                'Spot' => ['type' => 'object', 'properties' => [
                    'label' => ['type' => 'string', 'minLength' => 2],
                    'parent' => $nullableRef('#/components/schemas/Spot'),
                ]],
            ],
            'common/animals' => [
                'Cat' => ['type' => 'object', 'required' => ['meow'], 'properties' => [
                    'meow' => ['type' => 'string', 'minLength' => 2],
                    'home' => $nullableRef('place.json#/components/schemas/Spot'),
                    ...$traits,
                ]],
                'Dog' => ['type' => 'object', 'required' => ['bark'], 'properties' => ['bark' => ['type' => 'integer', 'minimum' => 3], ...$traits]],
            ],
            'common/shapes' => [
                'Shape' => [
                    'type' => 'object',
                    'required' => ['kind'],
                    'properties' => ['kind' => ['type' => 'string']],
                    'discriminator' => ['propertyName' => 'kind', 'mapping' => [
                        'circle' => '#/components/schemas/Circle',
                        'square' => '#/components/schemas/Square',
                    ]],
                ],
                'Circle' => ['allOf' => [
                    ['$ref' => '#/components/schemas/Shape'],
                    ['type' => 'object', 'required' => ['radius'], 'properties' => ['radius' => ['type' => 'integer', 'minimum' => 1]]],
                ]],
                'Square' => ['allOf' => [
                    ['$ref' => '#/components/schemas/Shape'],
                    ['type' => 'object', 'required' => ['side'], 'properties' => ['side' => ['type' => 'integer', 'minimum' => 1]]],
                ]],
            ],
        ];
    }

    private function generateSplit(string $variant, string $mode): void
    {
        $this->generate(
            file: $this->root . '/split/api.json',
            target: $this->root . '/' . $variant . '/Api',
            namespace: 'Render' . $variant . '\Api',
            mode: $mode,
            traitsRoot: $variant,
            refs: [$this->root . '/split/common=' . $this->root . '/' . $variant . '/Shared=Render' . $variant . '\Shared'],
        );
    }

    /**
     * @param list<string> $refs
     */
    private function generate(string $file, string $target, string $namespace, string $mode, string $traitsRoot, array $refs = []): void
    {
        $options = [
            '--file' => $file,
            '--directory' => $target,
            '--namespace' => $namespace,
            '--mode' => $mode,
            '--ref' => $refs,
        ];
        if ($mode === GenerateDtoCommand::ATTRIBUTE_MODE_RUNTIME) {
            $options['--runtime-services-directory'] = $this->root . '/' . $traitsRoot . '/Runtime';
            $options['--runtime-services-namespace'] = 'Render' . $traitsRoot . '\Runtime';
        } else {
            $options['--traits-directory'] = $this->root . '/' . $traitsRoot . '/Traits';
            $options['--traits-namespace'] = 'Render' . $traitsRoot . '\Traits';
        }
        $tester = new CommandTester(new GenerateDtoCommand());
        $tester->execute($options);
        $this->assertSame(0, $tester->getStatusCode(), basename($file) . ' ' . $mode . ': ' . $tester->getDisplay());
    }

    private function assertParses(string $directory): void
    {
        $files = 0;
        /** @var SplFileInfo $file */
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $files++;
            try {
                token_get_all((string)file_get_contents($file->getPathname()), TOKEN_PARSE);
            } catch (ParseError $error) {
                $this->fail($file->getPathname() . ': ' . $error->getMessage());
            }
        }
        $this->assertGreaterThan(0, $files);
    }

    private function registerAutoloader(string $namespace, string $directory): void
    {
        spl_autoload_register(static function (string $class) use ($namespace, $directory): void {
            if (str_starts_with($class, $namespace)) {
                $file = $directory . '/' . str_replace('\\', '/', substr($class, strlen($namespace))) . '.php';
                if (is_file($file)) {
                    require_once $file;
                }
            }
        });
    }

    /**
     * @param array<string, mixed> $payload
     */
    private static function verdict(string $class, array $payload): string
    {
        try {
            $result = (new Yii3Container())->hydrateValidatedInput(class: $class, payload: $payload)->getValidationResult();
        } catch (Throwable $crash) {
            return 'crash ' . $crash::class . ': ' . $crash->getMessage();
        }
        if ($result === null) {
            return 'no verdict';
        }

        return $result->isValid() ? 'valid' : (string)preg_replace('/Render\w+\\\/', 'Render\\', (string)json_encode($result->getErrorMessagesIndexedByPath()));
    }

    /**
     * @param array<string, mixed> $schemas
     * @return array<string, mixed>
     */
    private static function document(array $schemas): array
    {
        return [
            'openapi' => '3.0.3',
            'info' => ['title' => 'External render', 'version' => '1.0.0'],
            'paths' => [],
            'components' => ['schemas' => $schemas],
        ];
    }
}
