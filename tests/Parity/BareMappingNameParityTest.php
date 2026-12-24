<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Parity;

use OpenapiPhpDtoGenerator\Tests\Fuzz\SoakHarness;
use OpenapiPhpDtoGenerator\Tests\GenerationMode;
use OpenapiPhpDtoGenerator\Tests\LaravelData\LaravelDataContainer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A discriminator mapping may name its target by the component's bare name (`mapping: {d: Dog}`, OAS 3.1)
 * as well as by a reference. Up to 5.4 the run stopped at it: "Discriminator mapping value for "d" must
 * reference #/components/schemas/*".
 */
final class BareMappingNameParityTest extends TestCase
{
    use RunsPayloadsThroughModes;

    /** @var array<string, array{string, PayloadVerdict}> */
    private const array PAYLOADS = [
        'the member a bare name maps' => ['{"pet":{"t":"d","b":1}}', PayloadVerdict::Accepted],
        'the member a reference maps' => ['{"pet":{"t":"c","m":true}}', PayloadVerdict::Accepted],
        'a tag no mapping names' => ['{"pet":{"t":"Dog","b":1}}', PayloadVerdict::Refused],
        'the mapped member, wrong' => ['{"pet":{"t":"d","b":"x"}}', PayloadVerdict::Refused],
    ];

    protected function setUp(): void
    {
        $this->outputDirectory = __DIR__ . '/output-bare-mapping-name';
        if (!is_dir($this->outputDirectory)) {
            mkdir($this->outputDirectory, 0o755, true);
        }
    }

    protected function tearDown(): void
    {
        SoakHarness::deleteRecursively($this->outputDirectory);
    }

    #[DataProvider('modes')]
    public function testABareNameMapsItsComponent(string $mode): void
    {
        $generationMode = GenerationMode::from($mode);
        $namespace = $this->namespaceFor($generationMode, 'bare-mapping-name');
        $fqcn = $this->generate(spec: self::spec(), namespace: $namespace, mode: $mode);
        if ($generationMode === GenerationMode::LaravelData) {
            LaravelDataContainer::boot();
        }

        $verdicts = [];
        $expected = [];
        foreach (self::PAYLOADS as $name => [$json, $verdict]) {
            $outcome = $this->payloadOutcome($generationMode, $fqcn, $json, self::SYMFONY_REQUEST_PAYLOAD_CONTEXT);
            $verdicts[$name] = $outcome->verdict->name . ($outcome->verdict === PayloadVerdict::Crashed ? ': ' . $outcome->detail : '');
            $expected[$name] = $verdict->name;
        }
        $this->assertSame($expected, $verdicts);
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
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => [],
            'components' => ['schemas' => [
                'Cat' => ['type' => 'object', 'required' => ['t'], 'properties' => ['t' => ['type' => 'string'], 'm' => ['type' => 'boolean']]],
                'Dog' => ['type' => 'object', 'required' => ['t'], 'properties' => ['t' => ['type' => 'string'], 'b' => ['type' => 'integer']]],
                'Pet' => [
                    'oneOf' => [['$ref' => '#/components/schemas/Cat'], ['$ref' => '#/components/schemas/Dog']],
                    'discriminator' => ['propertyName' => 't', 'mapping' => ['d' => 'Dog', 'c' => '#/components/schemas/Cat']],
                ],
                'Probe' => ['type' => 'object', 'properties' => ['pet' => ['$ref' => '#/components/schemas/Pet']]],
            ]],
        ];
    }
}
