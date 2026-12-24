<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Parity;

use OpenapiPhpDtoGenerator\Tests\Fuzz\SoakHarness;
use OpenapiPhpDtoGenerator\Tests\Fuzz\ViolationShape;
use OpenapiPhpDtoGenerator\Tests\GenerationMode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The soak oracle ({@see ViolationShape::holdsFalse()}) allows a `not_allowed` only where the schema holds a
 * `false`. It knew `false`, `not: {}` and `not: []` but not `not: true` — the same refusal, which the runtime
 * reports as `not_allowed` — and the keyword soak went red on it (seed 4420917). Each spelling here is judged
 * by the runtime, and the oracle must say "holds false" exactly where the runtime says `not_allowed`.
 */
final class FalseSchemaOracleTest extends TestCase
{
    use RunsPayloadsThroughModes;

    private const string NOT_ALLOWED = 'is not allowed by the schema';

    protected function setUp(): void
    {
        $this->outputDirectory = __DIR__ . '/output-false-schema-oracle';
        if (!is_dir($this->outputDirectory)) {
            mkdir($this->outputDirectory, 0o755, true);
        }
    }

    protected function tearDown(): void
    {
        SoakHarness::deleteRecursively($this->outputDirectory);
    }

    #[DataProvider('spellings')]
    public function testTheOracleKnowsEverySpellingTheRuntimeReportsAsNotAllowed(mixed $schema, bool $notAllowed): void
    {
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => [],
            'components' => ['schemas' => ['Probe' => ['type' => 'object', 'properties' => ['f' => $schema]]]],
        ];
        $fqcn = $this->generate(spec: $spec, namespace: 'FalseOracle' . substr(md5((string)json_encode($schema)), 0, 8), mode: GenerationMode::Runtime->value);
        $outcome = $this->payloadOutcome(GenerationMode::Runtime, $fqcn, '{"f":1}');

        $this->assertFalse($outcome->isAccepted(), $outcome->detail);
        $this->assertSame($notAllowed, str_contains($outcome->detail, self::NOT_ALLOWED), $outcome->detail);
        $this->assertSame($notAllowed, ViolationShape::holdsFalse($spec['components']['schemas']['Probe']), (string)json_encode($schema));
    }

    /**
     * @return iterable<string, array{mixed, bool}>
     */
    public static function spellings(): iterable
    {
        yield 'false' => [false, true];
        yield 'not {}' => [['not' => []], true];
        yield 'not true' => [['not' => true], true];
        yield 'allOf [false]' => [['allOf' => [false]], true];
        yield 'not integer' => [['not' => ['type' => 'integer']], false];
        yield 'not of an annotation' => [['not' => ['title' => 'x']], false];
    }
}
