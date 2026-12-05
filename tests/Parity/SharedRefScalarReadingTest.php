<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Parity;

use Illuminate\Container\Container;
use Illuminate\Http\Request as LaravelRequest;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory;
use Illuminate\Validation\ValidationException;
use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Tests\GenerationMode;
use OpenapiPhpDtoGenerator\Tests\LaravelData\LaravelDataContainer;
use OpenapiPhpDtoGenerator\Tests\Yii3\Yii3Container;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * A class of a document another one `--ref`s is written by two runs: the run of its own document and the
 * run of the document that references it. Whether its scalars read as JSON (`true`, `5`) or as text
 * (`"1"`, `"5"`) was decided by the operations each run saw, so the runs wrote two files and the last one
 * won — yii3's raw `#[Validate]` strict in one and lenient in the other, Laravel 12.21's `boolean:strict`
 * in one and `boolean` in the other.
 *
 * Here `Toy` is sent as JSON by its own document and as a form field by the referring one, and `Mat` the
 * other way round. Both runs now write the same files. The Laravel modes read the JSON types at runtime,
 * from the raw body, so a JSON body refuses `"1"` and `"5"` and a form body takes them, whichever document
 * the class is of. yii3's raw rule cannot ask where its value came from, so a class reads as its own
 * document's operations send it — README.yii3, the JSON class boundary.
 */
final class SharedRefScalarReadingTest extends TestCase
{
    use RunsPayloadsThroughModes;

    private const array SCALARS = [
        'flag' => ['type' => 'boolean'],
        'size' => ['type' => 'integer'],
        'weight' => ['type' => 'number'],
    ];

    protected function setUp(): void
    {
        $this->outputDirectory = __DIR__ . '/output-shared-ref-scalars';
        if (!is_dir($this->outputDirectory)) {
            mkdir($this->outputDirectory, 0o755, true);
        }
    }

    protected function tearDown(): void
    {
        $this->deleteRecursively($this->outputDirectory);
    }

    public function testBothRunsWriteTheSameSharedFiles(): void
    {
        foreach (['yii3', 'laravel', 'laravel:12.21', 'laravel-data', 'laravel-data:4.23'] as $profile) {
            $namespace = 'SharedScalars' . substr(md5('files ' . $profile), 0, 10);
            $root = $this->documents($namespace);

            foreach (['main first' => ['main', 'ext'], 'ext first' => ['ext', 'main']] as $order => $runs) {
                $directory = $root . '/' . str_replace(' ', '-', $order);
                foreach ($runs as $document) {
                    $this->runDocument(root: $root, document: $document, directory: $directory, namespace: $namespace, mode: $profile);
                }
            }
            foreach (['Toy.php', 'Mat.php'] as $shared) {
                $byMainFirst = (string)file_get_contents($root . '/main-first/Ext/' . $shared);
                $byExtFirst = (string)file_get_contents($root . '/ext-first/Ext/' . $shared);
                $this->assertNotSame('', $byMainFirst, $profile . ' ' . $shared);
                $this->assertSame($byMainFirst, $byExtFirst, $profile . ' ' . $shared . ': the last run decides the file');
            }
            $this->assertStringNotContainsString(':strict', (string)file_get_contents($root . '/main-first/Ext/Toy.php'), $profile);
        }
    }

    public function testTheLaravelModesReadTheWireAtRuntime(): void
    {
        foreach ([GenerationMode::Laravel, GenerationMode::LaravelData] as $mode) {
            $namespace = 'SharedScalars' . substr(md5('verdicts ' . $mode->value), 0, 10);
            $root = $this->documents($namespace);
            $directory = $root . '/out';
            $this->runDocument(root: $root, document: 'ext', directory: $directory, namespace: $namespace, mode: $mode->value);
            $this->runDocument(root: $root, document: 'main', directory: $directory, namespace: $namespace, mode: $mode->value);
            $this->registerGeneratedAutoloader(namespace: $namespace . '\Main', target: $directory . '/Main');
            $this->registerGeneratedAutoloader(namespace: $namespace . '\Ext', target: $directory . '/Ext');
            if ($mode === GenerationMode::LaravelData) {
                LaravelDataContainer::boot();
            }

            foreach (['toy', 'mat'] as $holder) {
                $json = fn(array $fields): bool => $this->payloadOutcome($mode, $namespace . '\Main\Holder', (string)json_encode([$holder => $fields]))->isAccepted();
                $form = fn(array $fields): bool => $this->formAccepted($mode, $namespace . '\Main\Probe', [$holder => $fields]);

                $this->assertTrue($json(['flag' => true, 'size' => 5, 'weight' => 1.5]), $mode->value . ' ' . $holder);
                $this->assertTrue($form(['flag' => '1', 'size' => '5', 'weight' => '1.5']), $mode->value . ' form ' . $holder);
                foreach (['flag' => ['1', 1, '0'], 'size' => ['5'], 'weight' => ['5', '1.5']] as $name => $values) {
                    foreach ($values as $value) {
                        $this->assertFalse($json([$name => $value]), $mode->value . ' json ' . $holder . '.' . $name . ' ' . json_encode($value));
                    }
                }
            }
        }
    }

    /**
     * The boundary README.yii3 states: `Toy` reads JSON, as its own document sends it, and so refuses
     * `"5"` from the referring document's form too; `Mat` reads text, as its own document's form sends it,
     * and so takes `"5"` from the referring document's JSON body too. Each document's own wire is right.
     */
    public function testYii3ReadsAClassAsItsOwnDocumentSendsIt(): void
    {
        $namespace = 'SharedScalars' . substr(md5('verdicts yii3'), 0, 10);
        $root = $this->documents($namespace);
        $directory = $root . '/out';
        $this->runDocument(root: $root, document: 'main', directory: $directory, namespace: $namespace, mode: 'yii3');
        $this->runDocument(root: $root, document: 'ext', directory: $directory, namespace: $namespace, mode: 'yii3');
        $this->registerGeneratedAutoloader(namespace: $namespace . '\Main', target: $directory . '/Main');
        $this->registerGeneratedAutoloader(namespace: $namespace . '\Ext', target: $directory . '/Ext');

        $json = fn(string $class, array $payload): bool => (new Yii3Container())->hydrateValidated($namespace . '\\' . $class, $payload)->isValid();
        $form = fn(string $class, array $payload): bool => (new Yii3Container())->hydrateValidatedInput(class: $namespace . '\\' . $class, payload: $payload)->getValidationResult()?->isValid() === true;
        $text = ['flag' => '1', 'size' => '5', 'weight' => '1.5'];
        $typed = ['flag' => true, 'size' => 5, 'weight' => 1.5];

        // Each document's own wire.
        $this->assertTrue($json('Ext\Dog', ['toy' => $typed]));
        $this->assertFalse($json('Ext\Dog', ['toy' => ['size' => '5']]));
        $this->assertFalse($json('Ext\Dog', ['toy' => ['flag' => '1']]));
        $this->assertTrue($form('Ext\Kennel', ['mat' => $text]));
        // The referring document's: as the class's own document reads it.
        $this->assertTrue($json('Main\Holder', ['toy' => $typed, 'mat' => $typed]));
        $this->assertFalse($json('Main\Holder', ['toy' => ['size' => '5']]));
        $this->assertTrue($json('Main\Holder', ['mat' => ['size' => '5']]));
        $this->assertTrue($form('Main\Probe', ['mat' => $text]));
        $this->assertFalse($form('Main\Probe', ['toy' => $text]));
    }

    /**
     * A form post of the referring document's body: the fields arrive as strings, and the raw body is no
     * JSON.
     *
     * @param array<string, mixed> $payload
     */
    private function formAccepted(GenerationMode $mode, string $fqcn, array $payload): bool
    {
        if ($mode === GenerationMode::Laravel) {
            /** @var array<string, mixed> $rules */
            $rules = call_user_func([$fqcn, 'rules']);
            $validator = (new Factory(new Translator(new ArrayLoader(), 'en')))->make($payload, $rules);
            call_user_func([$fqcn, 'withValidator'], $validator, http_build_query($payload));

            return $validator->passes();
        }

        $request = LaravelRequest::create(
            uri: '/',
            method: 'POST',
            parameters: $payload,
            server: ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'],
        );
        Container::getInstance()->instance('request', $request);
        try {
            $fqcn::from($request);
        } catch (ValidationException) {
            return false;
        } finally {
            Container::getInstance()->forgetInstance('request');
        }

        return true;
    }

    /**
     * `ext.json` sends `Toy` as JSON and `Mat` as a form field; `main.json`, which `--ref`s it, the other
     * way round. Returns the directory they are written in.
     */
    private function documents(string $namespace): string
    {
        $root = $this->outputDirectory . '/' . $namespace;
        mkdir($root . '/documents', 0o755, true);
        $body = static fn(string $mediaType, string $ref): array => ['post' => [
            'requestBody' => ['required' => true, 'content' => [$mediaType => ['schema' => ['$ref' => $ref]]]],
            'responses' => ['204' => ['description' => 'OK']],
        ]];
        $document = static fn(array $paths, array $schemas): array => [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1'],
            'paths' => $paths,
            'components' => ['schemas' => $schemas],
        ];
        $holder = ['type' => 'object', 'properties' => [
            'toy' => ['$ref' => 'ext.json#/components/schemas/Toy'],
            'mat' => ['$ref' => 'ext.json#/components/schemas/Mat'],
        ]];
        $documents = [
            'ext.json' => $document(
                paths: [
                    '/api/test/dogs' => $body('application/json', '#/components/schemas/Dog'),
                    '/api/test/kennels' => $body('application/x-www-form-urlencoded', '#/components/schemas/Kennel'),
                ],
                schemas: [
                    'Dog' => ['type' => 'object', 'properties' => ['toy' => ['$ref' => '#/components/schemas/Toy']]],
                    'Kennel' => ['type' => 'object', 'properties' => ['mat' => ['$ref' => '#/components/schemas/Mat']]],
                    'Toy' => ['type' => 'object', 'properties' => self::SCALARS],
                    'Mat' => ['type' => 'object', 'properties' => self::SCALARS],
                ],
            ),
            'main.json' => $document(
                paths: [
                    '/api/test/probes' => $body('application/x-www-form-urlencoded', '#/components/schemas/Probe'),
                    '/api/test/holders' => $body('application/json', '#/components/schemas/Holder'),
                ],
                schemas: ['Probe' => $holder, 'Holder' => $holder],
            ),
        ];
        foreach ($documents as $fileName => $contents) {
            file_put_contents($root . '/documents/' . $fileName, json_encode($contents, JSON_THROW_ON_ERROR));
        }

        return $root;
    }

    private function runDocument(string $root, string $document, string $directory, string $namespace, string $mode): void
    {
        $options = [
            '--file' => $root . '/documents/' . $document . '.json',
            '--directory' => $directory . '/' . ucfirst($document),
            '--namespace' => $namespace . '\\' . ucfirst($document),
            '--mode' => $mode,
        ];
        if ($document === 'main') {
            $options['--ref'] = [$root . '/documents/ext.json=' . $directory . '/Ext=' . $namespace . '\Ext'];
        }
        $tester = new CommandTester(new GenerateDtoCommand());
        $tester->execute($options);
        $this->assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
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
            $path = $directory . '/' . $entry;
            is_dir($path) ? $this->deleteRecursively($path) : @unlink($path);
        }
        @rmdir($directory);
    }
}
