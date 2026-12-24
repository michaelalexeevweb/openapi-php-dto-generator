<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Parity;

use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Tests\Fuzz\SoakHarness;
use OpenapiPhpDtoGenerator\Tests\GenerationMode;
use OpenapiPhpDtoGenerator\Tests\LaravelData\LaravelDataContainer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * A discriminated union of one `--ref` document (`common/pets.json#/…/Pet`) whose members live in another
 * (`common/animals.json`), named from the root by a reference into that document. A shared class is written
 * as its own document reads it (5.4.0), so Cat and Dog extend nothing and implement nothing of `Pet`, and a
 * property typed `Pet` could hold neither: runtime threw "Discriminator mapping class Dog must extend or
 * implement Pet", laravel and laravel-data a `TypeError`, symfony refused every member. Only a reference
 * written `#/components/schemas/Pet` was spelled as the union of its members; one into another document now
 * is too, wherever the property holds it. The shared files do not change: they are the same bytes whichever
 * root document's run writes them.
 */
final class SharedUnionOfAThirdDocumentParityTest extends TestCase
{
    use RunsPayloadsThroughModes;

    private const string PET = 'common/pets.json#/components/schemas/Pet';

    /** @var array<string, bool> */
    private const array PAYLOADS = [
        '{"pet":{"kind":"dog","bark":1}}' => true,
        '{"pet":{"kind":"cat","meow":2}}' => true,
        '{"pet":{"kind":"bird"}}' => false,
        '{"pet":{"kind":"dog","bark":"loud"}}' => false,
        '{"maybe":null}' => true,
        '{"maybe":{"kind":"cat"}}' => true,
        '{"pets":[{"kind":"cat"},{"kind":"dog","bark":3}]}' => true,
        '{"pets":[{"kind":"fox"}]}' => false,
        '{"byName":{"rex":{"kind":"dog"}}}' => true,
        '{"byName":{"rex":{"kind":"wolf"}}}' => false,
        '{"either":{"kind":"dog"}}' => true,
        '{"either":3}' => true,
        '{"either":"three"}' => false,
    ];

    private string $baseDirectory = '';

    protected function setUp(): void
    {
        $this->baseDirectory = __DIR__ . '/output-shared-union-third-document-' . bin2hex(random_bytes(4));
        $this->outputDirectory = $this->baseDirectory;
        $animal = static fn(string $sound): array => [
            'type' => 'object',
            'required' => ['kind'],
            'properties' => ['kind' => ['type' => 'string'], $sound => ['type' => 'integer']],
        ];
        $this->writeDocument('common/animals.json', ['Cat' => $animal('meow'), 'Dog' => $animal('bark')]);
        $this->writeDocument('common/pets.json', ['Pet' => [
            'oneOf' => [['$ref' => 'animals.json#/components/schemas/Cat'], ['$ref' => 'animals.json#/components/schemas/Dog']],
            'discriminator' => [
                'propertyName' => 'kind',
                'mapping' => ['cat' => 'animals.json#/components/schemas/Cat', 'dog' => 'animals.json#/components/schemas/Dog'],
            ],
        ]]);
        $this->writeDocument('holder.json', ['Holder' => [
            'type' => 'object',
            'properties' => [
                'pet' => ['$ref' => self::PET],
                'maybe' => ['allOf' => [['$ref' => self::PET]], 'nullable' => true],
                'pets' => ['type' => 'array', 'items' => ['$ref' => self::PET]],
                'byName' => ['type' => 'object', 'additionalProperties' => ['$ref' => self::PET]],
                'either' => ['oneOf' => [['$ref' => self::PET], ['type' => 'integer']]],
            ],
        ]]);
        // Another root that reaches the union only through a list: its run writes the same shared files.
        $this->writeDocument('kennel.json', ['Kennel' => [
            'type' => 'object',
            'properties' => ['residents' => ['type' => 'array', 'items' => ['$ref' => self::PET]]],
        ]]);
    }

    protected function tearDown(): void
    {
        SoakHarness::deleteRecursively($this->baseDirectory);
    }

    #[DataProvider('modes')]
    public function testAPropertyHoldsTheMembersOfAUnionOfAnotherDocument(string $mode): void
    {
        $generationMode = GenerationMode::from($mode);
        $namespace = 'ThirdDocument' . $generationMode->tag() . bin2hex(random_bytes(4));
        $this->generateWithSharedDocuments(document: 'holder', mode: $mode, namespace: $namespace, out: 'out');
        if ($generationMode === GenerationMode::LaravelData) {
            LaravelDataContainer::boot();
        }

        $verdicts = [];
        $expected = [];
        foreach (self::PAYLOADS as $json => $accepted) {
            $outcome = $this->payloadOutcome($generationMode, $namespace . '\Dto\Holder', $json, self::SYMFONY_REQUEST_PAYLOAD_CONTEXT);
            $verdicts[$json] = $outcome->verdict->name . ($outcome->verdict === PayloadVerdict::Accepted ? '' : ': ' . $outcome->detail);
            $expected[$json] = $accepted ? PayloadVerdict::Accepted->name : PayloadVerdict::Refused->name;
        }
        $this->assertSame($expected, array_map(
            callback: static fn(string $verdict): string => explode(':', $verdict, 2)[0],
            array: $verdicts,
        ), print_r($verdicts, true));
    }

    /** The shared classes are their own documents' answer: the run of either root writes the same bytes. */
    #[DataProvider('modes')]
    public function testTheSharedFilesAreTheSameWhicheverRootWritesThem(string $mode): void
    {
        $namespace = 'ThirdDocumentStable' . bin2hex(random_bytes(4));
        $this->generateWithSharedDocuments(document: 'holder', mode: $mode, namespace: $namespace, out: 'from-holder');
        $this->generateWithSharedDocuments(document: 'kennel', mode: $mode, namespace: $namespace, out: 'from-kennel');

        $fromHolder = $this->sharedFiles('from-holder');
        $this->assertNotSame([], $fromHolder);
        $this->assertSame($fromHolder, $this->sharedFiles('from-kennel'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function modes(): iterable
    {
        foreach (GenerationMode::cases() as $mode) {
            yield $mode->value => [$mode->value];
        }
    }

    private function generateWithSharedDocuments(string $document, string $mode, string $namespace, string $out): void
    {
        $generator = new GenerateDtoCommand();
        $generator->setExternalRefMappings(
            refDirectoryPairs: [$this->baseDirectory . '/common=' . $this->baseDirectory . '/' . $out . '/Shared'],
            refNamespacePairs: [$this->baseDirectory . '/common=' . $namespace . '\Shared'],
        );
        ob_start();
        try {
            $generator->generateFromFile(
                filePath: $this->baseDirectory . '/' . $document . '.json',
                outputDirectory: $this->baseDirectory . '/' . $out . '/Dto',
                namespace: $namespace . '\Dto',
                mode: $mode,
            );
        } finally {
            ob_end_clean();
        }
        $this->registerGeneratedAutoloader(namespace: $namespace . '\Dto', target: $this->baseDirectory . '/' . $out . '/Dto');
        $this->registerGeneratedAutoloader(namespace: $namespace . '\Shared', target: $this->baseDirectory . '/' . $out . '/Shared');
    }

    /**
     * @return array<string, string>
     */
    private function sharedFiles(string $out): array
    {
        $files = [];
        foreach (glob($this->baseDirectory . '/' . $out . '/Shared/*.php') ?: [] as $file) {
            $files[basename($file)] = (string)file_get_contents($file);
        }
        ksort($files);

        return $files;
    }

    /**
     * @param array<string, mixed> $schemas
     */
    private function writeDocument(string $relativePath, array $schemas): void
    {
        $path = $this->baseDirectory . '/' . $relativePath;
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0o755, true);
        }
        file_put_contents($path, json_encode(
            value: [
                'openapi' => '3.0.3',
                'info' => ['title' => 'T', 'version' => '1.0.0'],
                'paths' => new stdClass(),
                'components' => ['schemas' => $schemas],
            ],
            flags: JSON_THROW_ON_ERROR,
        ));
    }
}
