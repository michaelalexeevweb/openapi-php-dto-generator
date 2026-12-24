<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Parity;

use OpenapiPhpDtoGenerator\Tests\Fuzz\SoakHarness;
use OpenapiPhpDtoGenerator\Tests\GenerationMode;
use OpenapiPhpDtoGenerator\Tests\LaravelData\LaravelDataContainer;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * A property literally named `a.b` beside a nested object `a`. Laravel mode writes the dot as `\.` and judges `a.b`
 * as one key and `a` as the object it is. laravel-data refuses to generate it, and says why: it reads a mapped name
 * as a nested path wherever it reads one — `ValidationPath::property()` splits it on the dots, so its inferred rules
 * judged `{"a": {"b": "xy"}}` and refused a valid body ("a.b": numeric), and `removeUnmappedPropertyNames()` drops
 * the value of the literal key when no nested path exists. The `\.` never reaches either (5.4.0).
 */
final class DottedPropertyNameParityTest extends TestCase
{
    use RunsPayloadsThroughModes;

    protected function setUp(): void
    {
        LaravelDataContainer::boot();
        $this->outputDirectory = __DIR__ . '/output-dotted-property-name';
        if (!is_dir($this->outputDirectory)) {
            mkdir($this->outputDirectory, 0o755, true);
        }
    }

    protected function tearDown(): void
    {
        SoakHarness::deleteRecursively($this->outputDirectory);
    }

    public function testLaravelJudgesTheDottedNameAsOneKey(): void
    {
        $mode = GenerationMode::Laravel;
        $generated = $this->generate(spec: self::spec(), namespace: 'DottedName' . $mode->tag(), mode: $mode->value);
        $cases = [
            'both valid' => ['{"a.b": 5, "a": {"b": "xy"}}', true, 5],
            'dotted key alone' => ['{"a.b": 5}', true, 5],
            'dotted key too small' => ['{"a.b": 0, "a": {"b": "xy"}}', false, null],
            'dotted key not an integer' => ['{"a.b": "x"}', false, null],
            'dotted key missing, nested path given' => ['{"a": {"b": "xy"}}', false, null],
            'nested b too long' => ['{"a.b": 5, "a": {"b": "long"}}', false, null],
            'nested b missing' => ['{"a.b": 5, "a": {}}', false, null],
        ];
        foreach ($cases as $case => [$json, $accepted, $dottedValue]) {
            $outcome = $this->payloadOutcome($mode, $generated, $json);
            $this->assertSame($accepted, $outcome->isAccepted(), sprintf('%s: %s', $case, $outcome->detail));
            if ($accepted && $outcome->dto !== null) {
                // The value the DTO holds is the dotted key's, not the nested `a.b` path's.
                $payload = json_decode(self::dtoJson($outcome), true, flags: JSON_THROW_ON_ERROR);
                $this->assertIsArray($payload);
                $this->assertSame($dottedValue, $payload['a.b'] ?? null, sprintf('%s: %s', $case, self::dtoJson($outcome)));
            }
        }
    }

    public function testLaravelDataRefusesTheDottedNameAndSaysWhy(): void
    {
        try {
            $this->generate(spec: self::spec(), namespace: 'DottedName' . GenerationMode::LaravelData->tag(), mode: GenerationMode::LaravelData->value);
            $this->fail('laravel-data generated a property named "a.b"');
        } catch (RuntimeException $refusal) {
            $this->assertStringContainsString('cannot safely represent property name "a.b"', $refusal->getMessage());
            $this->assertStringContainsString('reads a dot in a property name as a nested path', $refusal->getMessage());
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
            'paths' => [
                '/api/test/dotted' => [
                    'post' => [
                        'requestBody' => ['required' => true, 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Probe']]]],
                        'responses' => ['204' => ['description' => 'ok']],
                    ],
                ],
            ],
            'components' => ['schemas' => ['Probe' => [
                'type' => 'object',
                'required' => ['a.b'],
                'properties' => [
                    'a.b' => ['type' => 'integer', 'minimum' => 1],
                    'a' => ['type' => 'object', 'required' => ['b'], 'properties' => ['b' => ['type' => 'string', 'maxLength' => 3]]],
                ],
            ]]],
        ];
    }

    private static function dtoJson(PayloadOutcome $outcome): string
    {
        if ($outcome->encoded !== null) {
            return $outcome->encoded;
        }
        $dto = $outcome->dto;
        if ($dto !== null && method_exists($dto, 'toArray')) {
            return (string)json_encode($dto->toArray());
        }

        return (string)json_encode($dto);
    }
}
