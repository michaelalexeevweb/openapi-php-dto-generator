<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Parity;

use OpenapiPhpDtoGenerator\Tests\GenerationMode;
use OpenapiPhpDtoGenerator\Tests\LaravelData\LaravelDataContainer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A cycle of schemas no class carries — a list alias of itself, a union that holds a list of itself, two
 * aliases that name each other — is judged at every level of the data, however deep, by every judge of a
 * wire schema: the runtime deserializer, the Laravel modes' `openApiJudgeWire()`, the `validateOpenApiBody()`
 * recipe of symfony and yii3. The wire schema used to write the cycle as `true` at its second turn, so
 * `[[[1]]]` passed where `[1]` was refused.
 */
final class RecursiveSchemaWithoutClassParityTest extends TestCase
{
    use RunsPayloadsThroughModes;

    protected function setUp(): void
    {
        $this->outputDirectory = __DIR__ . '/output-recursive-schema-without-class';
        if (!is_dir($this->outputDirectory)) {
            mkdir($this->outputDirectory, 0o755, true);
        }
    }

    protected function tearDown(): void
    {
        $this->deleteRecursively($this->outputDirectory);
    }

    /**
     * @param array<string, mixed> $schemas the components beside `Probe`, whose `tree` names `Tree`
     * @param array<string, bool> $payloads JSON bodies, each with whether it is valid
     */
    #[DataProvider('cycles')]
    public function testEveryLevelOfTheCycleIsJudged(string $mode, string $cycle, array $schemas, array $payloads): void
    {
        $generationMode = GenerationMode::from($mode);
        $fqcn = $this->generate(
            spec: [
                'openapi' => '3.1.0',
                'info' => ['title' => 'T', 'version' => '1.0.0'],
                'paths' => ['/probes' => ['post' => [
                    'operationId' => 'plantProbe',
                    'requestBody' => ['required' => true, 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Probe']]]],
                    'responses' => ['204' => ['description' => 'planted']],
                ]]],
                'components' => ['schemas' => [
                    'Probe' => [
                        'type' => 'object',
                        'required' => ['tree'],
                        'properties' => ['tree' => ['$ref' => '#/components/schemas/Tree']],
                    ],
                    ...$schemas,
                ]],
            ],
            namespace: $this->namespaceFor($generationMode, $cycle),
            mode: $mode,
        );
        if ($generationMode === GenerationMode::LaravelData) {
            LaravelDataContainer::boot();
        }

        $expected = [];
        $actual = [];
        foreach ($payloads as $json => $valid) {
            $expected[$json] = $valid ? PayloadVerdict::Accepted : PayloadVerdict::Refused;
            $actual[$json] = match ($generationMode) {
                // The framework builds the DTO first; the recipe judges the body as sent, before it.
                GenerationMode::Symfony, GenerationMode::Yii3 => [$fqcn, 'validateOpenApiBody']($json) === []
                    ? $this->payloadOutcome($generationMode, $fqcn, $json, self::SYMFONY_REQUEST_PAYLOAD_CONTEXT)->verdict
                    : PayloadVerdict::Refused,
                GenerationMode::Runtime, GenerationMode::Laravel, GenerationMode::LaravelData => $this->payloadOutcome($generationMode, $fqcn, $json)->verdict,
            };
        }
        $this->assertSame(expected: $expected, actual: $actual);
    }

    /**
     * @return iterable<string, array{string, string, array<string, mixed>, array<string, bool>}>
     */
    public static function cycles(): iterable
    {
        $tree = ['$ref' => '#/components/schemas/Tree'];
        $cycles = [
            'a list of itself' => [
                ['Tree' => ['type' => 'array', 'items' => $tree, 'maxItems' => 2]],
                [
                    '{"tree":[]}' => true,
                    '{"tree":[[],[[]]]}' => true,
                    '{"tree":[[[[[]]]]]}' => true,
                    '{"tree":[1]}' => false,
                    '{"tree":[[[1]]]}' => false,
                    '{"tree":[[[[],[],[]]]]}' => false,
                ],
            ],
            'a union holding a list of itself' => [
                ['Tree' => ['oneOf' => [['type' => 'string', 'minLength' => 2], ['type' => 'array', 'items' => $tree]]]],
                [
                    '{"tree":"oak"}' => true,
                    '{"tree":["ash",["elm",["fir"]]]}' => true,
                    '{"tree":[1]}' => false,
                    '{"tree":[["ash",[[7]]]]}' => false,
                    '{"tree":[[["x"]]]}' => false,
                ],
            ],
            'two aliases naming each other' => [
                [
                    'Tree' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Twig']],
                    'Twig' => ['oneOf' => [['type' => 'integer', 'minimum' => 0], $tree]],
                ],
                [
                    '{"tree":[1,[2,[3]]]}' => true,
                    '{"tree":[-1]}' => false,
                    '{"tree":[1,[2,[-3]]]}' => false,
                    '{"tree":[[[["leaf"]]]]}' => false,
                ],
            ],
        ];
        foreach (GenerationMode::cases() as $mode) {
            foreach ($cycles as $cycle => [$schemas, $payloads]) {
                yield $mode->value . ' / ' . $cycle => [$mode->value, $cycle, $schemas, $payloads];
            }
        }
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
            is_dir($path) ? $this->deleteRecursively($path) : @unlink($path);
        }
        @rmdir($directory);
    }
}
