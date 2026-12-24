<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Parity;

use OpenapiPhpDtoGenerator\Tests\Fuzz\SoakHarness;
use OpenapiPhpDtoGenerator\Tests\GenerationMode;
use OpenapiPhpDtoGenerator\Tests\LaravelData\LaravelDataContainer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A discriminated union with a scalar member — `Top: {oneOf: [$ref: Cat, {type: string}], discriminator: …}`
 * — is a value, not a class: no `Top` is written. Up to 5.4 its member was still written `extends Top` /
 * `implements Top`, and loading `Cat` was a fatal error in all five modes.
 */
final class DiscriminatedValueUnionParityTest extends TestCase
{
    use RunsPayloadsThroughModes;

    /** @var array<string, array{string, PayloadVerdict}> */
    private const array PAYLOADS = [
        'the class member' => ['{"top":{"t":"Cat"},"inline":{"t":"Cat"}}', PayloadVerdict::Accepted],
        'the string member' => ['{"top":"tabby","inline":"tabby"}', PayloadVerdict::Accepted],
        'no value' => ['{}', PayloadVerdict::Accepted],
        'a number' => ['{"top":1}', PayloadVerdict::Refused],
        'an object without the tag' => ['{"top":{}}', PayloadVerdict::Refused],
        'an inline object without the tag' => ['{"inline":{}}', PayloadVerdict::Refused],
        'a list' => ['{"top":["tabby"]}', PayloadVerdict::Refused],
        'a tag no member names' => ['{"top":{"t":"Dog"}}', PayloadVerdict::Refused],
        'an inline tag no member names' => ['{"inline":{"t":"Dog"}}', PayloadVerdict::Refused],
    ];

    protected function setUp(): void
    {
        $this->outputDirectory = __DIR__ . '/output-discriminated-value-union';
        if (!is_dir($this->outputDirectory)) {
            mkdir($this->outputDirectory, 0o755, true);
        }
    }

    protected function tearDown(): void
    {
        SoakHarness::deleteRecursively($this->outputDirectory);
    }

    #[DataProvider('cases')]
    public function testTheMembersLoadAndTheValueIsJudged(string $mode, string $composition): void
    {
        $generationMode = GenerationMode::from($mode);
        $namespace = $this->namespaceFor($generationMode, 'discriminated-value-union-' . $composition);
        $fqcn = $this->generate(spec: self::spec($composition), namespace: $namespace, mode: $mode);
        if ($generationMode === GenerationMode::LaravelData) {
            LaravelDataContainer::boot();
        }
        // Each written class loads: `Cat extends Top` with no Top was a fatal error. symfony writes the classes
        // of the inline union as an interface of their own (`ProbeInline`, 5.4.0), which the tag builds by.
        foreach (glob($this->outputDirectory . '/' . $namespace . '/*.php') ?: [] as $file) {
            $type = $namespace . '\\' . basename($file, '.php');
            $this->assertTrue(class_exists($type) || interface_exists($type), basename($file));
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
     * @return iterable<string, array{string, string}>
     */
    public static function cases(): iterable
    {
        foreach (GenerationMode::cases() as $mode) {
            foreach (['oneOf', 'anyOf'] as $composition) {
                yield $mode->value . ' ' . $composition => [$mode->value, $composition];
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function spec(string $composition): array
    {
        $union = [
            $composition => [['$ref' => '#/components/schemas/Cat'], ['type' => 'string']],
            'discriminator' => ['propertyName' => 't'],
        ];

        return [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => [],
            'components' => ['schemas' => [
                'Cat' => ['type' => 'object', 'required' => ['t'], 'properties' => ['t' => ['type' => 'string']]],
                'Top' => $union,
                'Probe' => [
                    'type' => 'object',
                    'properties' => ['top' => ['$ref' => '#/components/schemas/Top'], 'inline' => $union],
                ],
            ]],
        ];
    }
}
