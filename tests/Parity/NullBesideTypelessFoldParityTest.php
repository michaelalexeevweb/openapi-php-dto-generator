<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Parity;

use OpenapiPhpDtoGenerator\Tests\Fuzz\SoakHarness;
use OpenapiPhpDtoGenerator\Tests\GenerationMode;
use OpenapiPhpDtoGenerator\Tests\LaravelData\LaravelDataContainer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * `null` beside a reference to a class that reaches itself and names no `type`, measured in every mode (5.4.0).
 *
 * yii3's walk, like symfony's, reads `nullable` beside a `type` only, and the fold of such a class (a `oneOf` of
 * an integer and a list of itself, an `allOf` composition) names none: `{"tree": null}`, a null item below
 * and a null `next` were refused, which 5.3.15 accepted. Fixed for symfony first; yii3 kept refusing.
 */
final class NullBesideTypelessFoldParityTest extends TestCase
{
    use RunsPayloadsThroughModes;

    /** @var array<string, array{string, PayloadVerdict}> */
    private const array PAYLOADS = [
        'a union fold, null items at depth' => ['{"tree":[1,null,[2,[null]]]}', PayloadVerdict::Accepted],
        'a union fold, a wrong item' => ['{"tree":[1,"s"]}', PayloadVerdict::Refused],
        'a nullable union fold, null' => ['{"maybeTree":null}', PayloadVerdict::Accepted],
        'a nullable union fold, a null item' => ['{"maybeTree":[null,3]}', PayloadVerdict::Accepted],
        'a nullable union fold, a wrong item' => ['{"maybeTree":[true]}', PayloadVerdict::Refused],
        'a composed fold, a null link' => ['{"chain":{"size":1,"next":{"size":2,"next":null}}}', PayloadVerdict::Accepted],
        'a composed fold, a wrong link' => ['{"chain":{"size":1,"next":5}}', PayloadVerdict::Refused],
        'a composed fold, a wrong field below' => ['{"chain":{"size":1,"next":{"size":"x"}}}', PayloadVerdict::Refused],
        'a nullable composed fold, null' => ['{"maybeChain":null}', PayloadVerdict::Accepted],
    ];

    protected function setUp(): void
    {
        $this->outputDirectory = __DIR__ . '/output-null-beside-typeless-fold';
        if (!is_dir($this->outputDirectory)) {
            mkdir($this->outputDirectory, 0o755, true);
        }
    }

    protected function tearDown(): void
    {
        SoakHarness::deleteRecursively($this->outputDirectory);
    }

    #[DataProvider('modes')]
    public function testNullBesideATypelessFoldIsAccepted(string $mode): void
    {
        $generationMode = GenerationMode::from($mode);
        $namespace = $this->namespaceFor($generationMode, 'null-beside-typeless-fold');
        $this->generate(spec: self::spec(), namespace: $namespace, mode: $mode);
        if ($generationMode === GenerationMode::LaravelData) {
            LaravelDataContainer::boot();
        }

        $verdicts = [];
        $expected = [];
        foreach (self::PAYLOADS as $name => [$json, $verdict]) {
            $outcome = $this->payloadOutcome($generationMode, $namespace . '\Orchard', $json, self::SYMFONY_REQUEST_PAYLOAD_CONTEXT);
            $verdicts[$name] = $outcome->verdict->name . ($outcome->verdict === PayloadVerdict::Accepted ? '' : ': ' . $outcome->detail);
            $expected[$name] = $verdict->name;
        }
        $this->assertSame($expected, array_map(
            callback: static fn(string $verdict): string => explode(':', $verdict, 2)[0],
            array: $verdicts,
        ), print_r($verdicts, true));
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
        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];
        $orNull = static fn(string $name): array => ['oneOf' => [$ref($name), ['type' => 'null']]];

        return [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => [
                '/api/test/orchard' => ['post' => [
                    'operationId' => 'putOrchard',
                    'requestBody' => ['required' => true, 'content' => ['application/json' => ['schema' => $ref('Orchard')]]],
                    'responses' => ['204' => ['description' => 'stored']],
                ]],
            ],
            'components' => ['schemas' => [
                'Branch' => ['oneOf' => [['type' => 'integer'], ['type' => 'array', 'items' => $orNull('Branch')]]],
                'Twig' => ['type' => 'object', 'properties' => ['size' => ['type' => 'integer']]],
                'Link' => ['allOf' => [$ref('Twig'), ['properties' => ['next' => $orNull('Link')]]]],
                'Orchard' => [
                    'type' => 'object',
                    'properties' => [
                        'tree' => $ref('Branch'),
                        'maybeTree' => $orNull('Branch'),
                        'chain' => $ref('Link'),
                        'maybeChain' => $orNull('Link'),
                    ],
                ],
            ]],
        ];
    }
}
