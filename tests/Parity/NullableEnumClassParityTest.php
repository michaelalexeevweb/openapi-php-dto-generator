<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Parity;

use OpenapiPhpDtoGenerator\Tests\GenerationMode;
use OpenapiPhpDtoGenerator\Tests\LaravelData\LaravelDataContainer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * A nullable enum is an enum class and null, in every spelling and every mode.
 *
 * The canonical spelling lists null among the members — the normalizer adds it beside a 3.0
 * `nullable: true`, and 3.1 writes it there itself — and a backed enum carries no null, so 3.0
 * generated no class at all: `color: {type: string, nullable: true, enum: [red, green]}` came out
 * `?string` in all five modes (yii3 lost its `In` rule with it), where 2.15.169 wrote `?ProbeF`. The
 * interpreter still refused `"blue"`, so only the type showed it. The 3.1 spellings, and a 3.0 enum
 * that lists null itself, had no class even in 2.15: they read the same now.
 */
final class NullableEnumClassParityTest extends TestCase
{
    use RunsPayloadsThroughModes;

    protected function setUp(): void
    {
        $this->outputDirectory = __DIR__ . '/output-nullable-enum-parity';
        if (!is_dir($this->outputDirectory)) {
            mkdir($this->outputDirectory, 0o755, true);
        }
    }

    protected function tearDown(): void
    {
        $this->deleteRecursively($this->outputDirectory);
    }

    /**
     * @param array<string, mixed> $spec
     */
    #[DataProvider('propertySpellings')]
    public function testANullablePropertyEnumIsAClassAndNull(string $mode, string $spelling, array $spec, string $enumClass): void
    {
        $generationMode = GenerationMode::from($mode);
        $namespace = $this->namespaceFor($generationMode, 'property-' . $spelling);
        $fqcn = $this->generate(spec: $spec, namespace: $namespace, mode: $mode);
        $this->bootMode($generationMode);

        $listed = scandir($this->outputDirectory . '/' . $namespace);
        $this->assertIsArray($listed);
        $this->assertContains($enumClass . '.php', $listed);
        $this->assertTrue(enum_exists($namespace . '\\' . $enumClass), $enumClass);

        $type = (new ReflectionClass($fqcn))->getProperty('f')->getType();
        $this->assertNotNull($type);
        $this->assertTrue($type->allowsNull(), (string)$type);
        $this->assertStringContainsString($enumClass, (string)$type);

        $this->assertSame(
            // Symfony through the context `#[MapRequestPayload]` deserializes with: an unknown member is a 422.
            expected: ['red' => PayloadVerdict::Accepted, 'blue' => PayloadVerdict::Refused, 'null' => PayloadVerdict::Accepted],
            actual: [
                'red' => $this->payloadOutcome($generationMode, $fqcn, '{"f":"red"}', self::SYMFONY_REQUEST_PAYLOAD_CONTEXT)->verdict,
                'blue' => $this->payloadOutcome($generationMode, $fqcn, '{"f":"blue"}', self::SYMFONY_REQUEST_PAYLOAD_CONTEXT)->verdict,
                'null' => $this->payloadOutcome($generationMode, $fqcn, '{"f":null}', self::SYMFONY_REQUEST_PAYLOAD_CONTEXT)->verdict,
            ],
        );
    }

    /**
     * @return iterable<string, array{string, string, array<string, mixed>, string}>
     */
    public static function propertySpellings(): iterable
    {
        $shade = ['type' => 'string', 'enum' => ['red', 'green']];
        $spellings = [
            '30-nullable' => [self::spec('3.0.3', ['type' => 'string', 'nullable' => true, 'enum' => ['red', 'green']]), 'ProbeF'],
            '30-nullable-listing-null' => [self::spec('3.0.3', ['type' => 'string', 'nullable' => true, 'enum' => ['red', 'green', null]]), 'ProbeF'],
            '31-type-list' => [self::spec('3.1.0', ['type' => ['string', 'null'], 'enum' => ['red', 'green', null]]), 'ProbeF'],
            '31-one-of-null' => [self::spec('3.1.0', ['oneOf' => [$shade, ['type' => 'null']]]), 'ProbeF'],
            '30-component' => [self::spec('3.0.3', ['$ref' => '#/components/schemas/Shade'], ['Shade' => $shade + ['nullable' => true]]), 'Shade'],
            '31-component' => [
                self::spec('3.1.0', ['$ref' => '#/components/schemas/Shade'], ['Shade' => ['type' => ['string', 'null'], 'enum' => ['red', 'green', null]]]),
                'Shade',
            ],
        ];
        foreach (GenerationMode::cases() as $mode) {
            foreach ($spellings as $spelling => [$spec, $enumClass]) {
                yield $mode->value . ' ' . $spelling => [$mode->value, $spelling, $spec, $enumClass];
            }
        }
    }

    /**
     * @param array<string, mixed> $spec
     */
    #[DataProvider('containerSpellings')]
    public function testANullableItemOrValueEnumIsAClass(string $mode, string $spelling, array $spec, string $enumClass, string $redJson, string $blueJson): void
    {
        $generationMode = GenerationMode::from($mode);
        $namespace = $this->namespaceFor($generationMode, 'container-' . $spelling);
        $fqcn = $this->generate(spec: $spec, namespace: $namespace, mode: $mode);
        $this->bootMode($generationMode);

        $listed = scandir($this->outputDirectory . '/' . $namespace);
        $this->assertIsArray($listed);
        $this->assertContains($enumClass . '.php', $listed);

        $this->assertSame(
            expected: ['red' => PayloadVerdict::Accepted, 'blue' => PayloadVerdict::Refused],
            actual: [
                'red' => $this->payloadOutcome($generationMode, $fqcn, $redJson, self::SYMFONY_REQUEST_PAYLOAD_CONTEXT)->verdict,
                'blue' => $this->payloadOutcome($generationMode, $fqcn, $blueJson, self::SYMFONY_REQUEST_PAYLOAD_CONTEXT)->verdict,
            ],
        );
    }

    /**
     * @return iterable<string, array{string, string, array<string, mixed>, string, string, string}>
     */
    public static function containerSpellings(): iterable
    {
        $spellings = [
            '30-item' => [
                self::spec('3.0.3', ['type' => 'array', 'items' => ['type' => 'string', 'nullable' => true, 'enum' => ['red', 'green']]]),
                'ProbeFItem',
                '{"f":["red"]}',
                '{"f":["blue"]}',
            ],
            '31-item' => [
                self::spec('3.1.0', ['type' => 'array', 'items' => ['type' => ['string', 'null'], 'enum' => ['red', 'green', null]]]),
                'ProbeFItem',
                '{"f":["red"]}',
                '{"f":["blue"]}',
            ],
            '30-map-value' => [
                self::spec('3.0.3', ['type' => 'object', 'additionalProperties' => ['type' => 'string', 'nullable' => true, 'enum' => ['red', 'green']]]),
                'ProbeFValue',
                '{"f":{"k":"red"}}',
                '{"f":{"k":"blue"}}',
            ],
            '31-map-value' => [
                self::spec('3.1.0', ['type' => 'object', 'additionalProperties' => ['type' => ['string', 'null'], 'enum' => ['red', 'green', null]]]),
                'ProbeFValue',
                '{"f":{"k":"red"}}',
                '{"f":{"k":"blue"}}',
            ],
        ];
        foreach (GenerationMode::cases() as $mode) {
            foreach ($spellings as $spelling => [$spec, $enumClass, $redJson, $blueJson]) {
                yield $mode->value . ' ' . $spelling => [$mode->value, $spelling, $spec, $enumClass, $redJson, $blueJson];
            }
        }
    }

    /**
     * @param array<string, mixed> $propertySchema
     * @param array<string, mixed> $components
     * @return array<string, mixed>
     */
    private static function spec(string $version, array $propertySchema, array $components = []): array
    {
        return [
            'openapi' => $version,
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => [],
            'components' => [
                'schemas' => [
                    'Probe' => [
                        'type' => 'object',
                        'required' => ['f'],
                        'properties' => ['f' => $propertySchema],
                    ],
                ] + $components,
            ],
        ];
    }

    private function bootMode(GenerationMode $mode): void
    {
        if ($mode === GenerationMode::LaravelData) {
            LaravelDataContainer::boot();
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
