<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Parity;

use OpenapiPhpDtoGenerator\Tests\Fuzz\SoakHarness;
use OpenapiPhpDtoGenerator\Tests\GenerationMode;
use OpenapiPhpDtoGenerator\Tests\LaravelData\LaravelDataContainer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A discriminated base whose subtypes reach it through a schema between them: `Cat: allOf [Pet]`,
 * `Pet: allOf [Animal, {name}]`, Animal mapping `cat` to Cat. Pet's `allOf` member Animal is a parent as
 * much as a direct subtype's is, but it was judged with the dispatch its tag makes: Animal led to Cat, Cat
 * to Pet, Pet to Animal, and every payload — a valid one too — was refused with "exceeds 256 levels of
 * schema nesting" (5.3.7).
 */
final class SubtypeThroughAnIntermediateParityTest extends TestCase
{
    use RunsPayloadsThroughModes;

    /** @var array<string, array{string, PayloadVerdict}> */
    private const array PAYLOADS = [
        'the subtype its tag names' => ['{"animal":{"kind":"cat","name":"Tom"}}', PayloadVerdict::Accepted],
        'a list of them' => ['{"animals":[{"kind":"dog","name":"Rex"},{"kind":"cat","name":"Tom"}]}', PayloadVerdict::Accepted],
        'without the key the intermediate requires' => ['{"animal":{"kind":"cat"}}', PayloadVerdict::Refused],
        'a value no mapping names' => ['{"animal":{"kind":"fox","name":"Tod"}}', PayloadVerdict::Refused],
        'the intermediate key of the wrong type' => ['{"animal":{"kind":"cat","name":5}}', PayloadVerdict::Refused],
    ];

    protected function setUp(): void
    {
        $this->outputDirectory = __DIR__ . '/output-subtype-through-an-intermediate';
        if (!is_dir($this->outputDirectory)) {
            mkdir($this->outputDirectory, 0o755, true);
        }
    }

    protected function tearDown(): void
    {
        SoakHarness::deleteRecursively($this->outputDirectory);
    }

    #[DataProvider('modes')]
    public function testASubtypeReachingItsBaseThroughAnotherSchemaIsJudged(string $mode): void
    {
        $generationMode = GenerationMode::from($mode);
        $namespace = $this->namespaceFor($generationMode, 'subtype-through-an-intermediate');
        $fqcn = $this->generate(spec: self::spec(), namespace: $namespace, mode: $mode);
        if ($generationMode === GenerationMode::LaravelData) {
            LaravelDataContainer::boot();
        }

        $verdicts = [];
        $expected = [];
        foreach (self::PAYLOADS as $name => [$json, $verdict]) {
            $outcome = $this->payloadOutcome($generationMode, $fqcn, $json, self::SYMFONY_REQUEST_PAYLOAD_CONTEXT);
            $verdicts[$name] = $outcome->verdict->name . ($outcome->verdict === PayloadVerdict::Accepted ? '' : ': ' . $outcome->detail);
            $expected[$name] = $verdict->name;
        }
        $this->assertSame($expected, array_map(
            callback: static fn(string $verdict): string => explode(':', $verdict, 2)[0],
            array: $verdicts,
        ), print_r($verdicts, true));
        foreach ($verdicts as $name => $verdict) {
            $this->assertStringNotContainsString('levels of schema nesting', $verdict, $name);
        }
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

    /**
     * @return array<string, mixed>
     */
    private static function spec(): array
    {
        return [
            'openapi' => '3.0.3',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => [],
            'components' => ['schemas' => [
                'Animal' => [
                    'type' => 'object',
                    'required' => ['kind'],
                    'properties' => ['kind' => ['type' => 'string', 'enum' => ['cat', 'dog']]],
                    'discriminator' => ['propertyName' => 'kind', 'mapping' => [
                        'cat' => '#/components/schemas/Cat',
                        'dog' => '#/components/schemas/Dog',
                    ]],
                ],
                'Cat' => ['allOf' => [['$ref' => '#/components/schemas/Pet']]],
                'Dog' => ['allOf' => [['$ref' => '#/components/schemas/Pet']]],
                'Pet' => ['allOf' => [
                    ['$ref' => '#/components/schemas/Animal'],
                    ['type' => 'object', 'required' => ['name'], 'properties' => ['name' => ['type' => 'string']]],
                ]],
                'Probe' => [
                    'type' => 'object',
                    'properties' => [
                        'animal' => ['$ref' => '#/components/schemas/Animal'],
                        'animals' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Animal']],
                    ],
                ],
            ]],
        ];
    }
}
