<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Parity;

use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Tests\Fuzz\SoakHarness;
use OpenapiPhpDtoGenerator\Tests\GenerationMode;
use OpenapiPhpDtoGenerator\Tests\LaravelData\LaravelDataContainer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A `const` beside `format: date` / `date-time` on a property held as a `DateTimeImmutable`. symfony and yii3
 * compared the built date with the string — the date written as a timestamp — and refused every value, the one
 * the `const` names included, with and without the recipe (5.4.0). yii3 judges it on the raw string now; symfony
 * judges a `date` as its one spelling, `Y-m-d`, and leaves a `date-time` to the recipe, as its spelling keywords.
 */
final class DateConstParityTest extends TestCase
{
    use RunsPayloadsThroughModes;

    /** @var array<string, array{string, PayloadVerdict}> */
    private const array PAYLOADS = [
        'the date the const names' => ['{"day":"2024-01-01"}', PayloadVerdict::Accepted],
        'another date' => ['{"day":"2024-01-02"}', PayloadVerdict::Refused],
        'the date-time the const names' => ['{"at":"2024-01-01T00:00:00Z"}', PayloadVerdict::Accepted],
        'the same instant spelled otherwise' => ['{"at":"2024-01-01T00:00:00+00:00"}', PayloadVerdict::Refused],
        'another date-time' => ['{"at":"2024-01-01T00:00:01Z"}', PayloadVerdict::Refused],
        'the date beside null' => ['{"maybe":"2024-01-01"}', PayloadVerdict::Accepted],
        'another date beside null' => ['{"maybe":"2024-01-02"}', PayloadVerdict::Refused],
        'null the const does not name' => ['{"maybe":null}', PayloadVerdict::Refused],
        'a list item the const names' => ['{"days":["2024-01-01"]}', PayloadVerdict::Accepted],
        'a list item it does not' => ['{"days":["2024-01-02"]}', PayloadVerdict::Refused],
        'a map value the const names' => ['{"byKey":{"a":"2024-01-01"}}', PayloadVerdict::Accepted],
        'a map value it does not' => ['{"byKey":{"a":"2024-01-02"}}', PayloadVerdict::Refused],
        'a date-time enum member' => ['{"slot":"2024-01-01T00:00:00Z"}', PayloadVerdict::Accepted],
        'a date-time enum member spelled otherwise' => ['{"slot":"2024-01-01T00:00:00+00:00"}', PayloadVerdict::Refused],
    ];

    protected function setUp(): void
    {
        $this->outputDirectory = __DIR__ . '/output-date-const';
        if (!is_dir($this->outputDirectory)) {
            mkdir($this->outputDirectory, 0o755, true);
        }
    }

    protected function tearDown(): void
    {
        SoakHarness::deleteRecursively($this->outputDirectory);
    }

    #[DataProvider('modes')]
    public function testAConstBesideADateJudgesTheStringAsSent(string $mode): void
    {
        $generationMode = GenerationMode::from($mode);
        $namespace = $this->namespaceFor($generationMode, 'date-const');
        $this->generate(spec: self::spec(), namespace: $namespace, mode: $mode);
        if ($generationMode === GenerationMode::LaravelData) {
            LaravelDataContainer::boot();
        }

        $verdicts = [];
        $expected = [];
        foreach (self::PAYLOADS as $name => [$json, $verdict]) {
            $fqcn = $namespace . '\Almanac';
            $wireErrors = in_array($generationMode, [GenerationMode::Symfony, GenerationMode::Yii3], true) ? [$fqcn, 'validateOpenApiBody']($json) : [];
            $outcome = $this->payloadOutcome($generationMode, $fqcn, $json, self::SYMFONY_REQUEST_PAYLOAD_CONTEXT);
            $verdicts[$name] = $wireErrors !== []
                ? 'Refused: ' . json_encode($wireErrors)
                : $outcome->verdict->name . ($outcome->verdict === PayloadVerdict::Accepted ? '' : ': ' . $outcome->detail);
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
     * Without the recipe: yii3 judges the raw string in its own rules, so its answers do not change. symfony
     * judges a `date` as `Y-m-d`; a `date-time` const is left unjudged, and the run says so. A `date-time`
     * enum is a backed enum class, which takes the values as spelled.
     */
    #[DataProvider('frameworkModes')]
    public function testWithoutTheRecipeADateConstStillTakesTheDateItNames(string $mode): void
    {
        $generationMode = GenerationMode::from($mode);
        $namespace = 'DateConstNoWire' . ucfirst($mode) . $this->namespaceSuffix('no-wire-' . $mode);
        $target = $this->outputDirectory . '/' . $namespace;
        $generator = new GenerateDtoCommand();
        ob_start();
        try {
            $generator->generateFromArray(openApi: self::spec(), outputDirectory: $target, namespace: $namespace, mode: $mode);
        } finally {
            ob_end_clean();
        }
        $this->registerGeneratedAutoloader(namespace: $namespace, target: $target);
        $fqcn = $namespace . '\Almanac';

        $payloads = [
            '{"day":"2024-01-01"}' => PayloadVerdict::Accepted,
            '{"day":"2024-01-02"}' => PayloadVerdict::Refused,
            '{"maybe":"2024-01-01"}' => PayloadVerdict::Accepted,
            '{"maybe":"2024-01-02"}' => PayloadVerdict::Refused,
            '{"at":"2024-01-01T00:00:00Z"}' => PayloadVerdict::Accepted,
            // An `enum` beside `date-time` is a backed enum class in both modes, compared as spelled: enforced
            // without the recipe, so the warning does not name it.
            '{"slot":"2024-01-01T00:00:00Z"}' => PayloadVerdict::Accepted,
            '{"slot":"2024-01-01T00:00:00+00:00"}' => PayloadVerdict::Refused,
        ];
        if ($generationMode === GenerationMode::Yii3) {
            $payloads['{"at":"2024-01-01T00:00:00+00:00"}'] = PayloadVerdict::Refused;
            $payloads['{"maybe":null}'] = PayloadVerdict::Refused;
        }
        foreach ($payloads as $json => $verdict) {
            $outcome = $this->payloadOutcome($generationMode, $fqcn, $json, self::SYMFONY_REQUEST_PAYLOAD_CONTEXT);
            $this->assertSame($verdict, $outcome->verdict, $mode . ' ' . $json . ': ' . $outcome->detail);
        }
        if ($generationMode === GenerationMode::Symfony) {
            $warned = array_values(array_filter(
                array: $generator->getGenerationWarnings(),
                callback: static fn(string $warning): bool => str_contains($warning, 'beside format: date-time'),
            ));
            $this->assertCount(1, $warned, print_r($generator->getGenerationWarnings(), true));
            $this->assertStringStartsWith('Almanac: minLength, maxLength, pattern, const or enum beside format: date-time (at) judge', $warned[0]);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function frameworkModes(): iterable
    {
        yield 'symfony' => ['symfony'];
        yield 'yii3' => ['yii3'];
    }

    /**
     * @return array<string, mixed>
     */
    private static function spec(): array
    {
        $day = ['type' => 'string', 'format' => 'date', 'const' => '2024-01-01'];

        return [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => ['/api/test/almanac' => ['post' => [
                'operationId' => 'putAlmanac',
                'requestBody' => ['required' => true, 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Almanac']]]],
                'responses' => ['204' => ['description' => 'stored']],
            ]]],
            'components' => ['schemas' => [
                'Almanac' => [
                    'type' => 'object',
                    'properties' => [
                        'day' => $day,
                        'at' => ['type' => 'string', 'format' => 'date-time', 'const' => '2024-01-01T00:00:00Z'],
                        'maybe' => [...$day, 'type' => ['string', 'null']],
                        'days' => ['type' => 'array', 'items' => $day],
                        'byKey' => ['type' => 'object', 'additionalProperties' => $day],
                        'slot' => ['type' => 'string', 'format' => 'date-time', 'enum' => ['2024-01-01T00:00:00Z']],
                    ],
                ],
            ]],
        ];
    }
}
