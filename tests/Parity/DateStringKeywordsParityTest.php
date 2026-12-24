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
 * A `format: date` / `date-time` string with a string keyword beside it — `minLength`, `maxLength`, `pattern`.
 * yii3 put `#[Length]` / `#[Regex]` on the property, which the hydrator holds as a `DateTimeImmutable`, so
 * every date was refused ("A must be a string. DateTimeImmutable given."). They judge the string as sent now,
 * in the raw check beside the date's own (5.4.0), and every mode answers alike — symfony and yii3 with the
 * recipe that judges the body as sent (`validateOpenApiBody()`).
 */
final class DateStringKeywordsParityTest extends TestCase
{
    use RunsPayloadsThroughModes;

    /** @var array<string, array{string, PayloadVerdict}> */
    private const array PAYLOADS = [
        'a date beside minLength' => ['{"day":"2024-02-29"}', PayloadVerdict::Accepted],
        'an empty string beside minLength' => ['{"day":""}', PayloadVerdict::Refused],
        'no date beside minLength' => ['{"day":"soon"}', PayloadVerdict::Refused],
        'a nullable date' => ['{"maybe":"1999-12-31"}', PayloadVerdict::Accepted],
        'a null date' => ['{"maybe":null}', PayloadVerdict::Accepted],
        'a date the pattern takes' => ['{"since":"2024-02-29"}', PayloadVerdict::Accepted],
        'a date the pattern refuses' => ['{"since":"1999-01-01"}', PayloadVerdict::Refused],
        'a date-time within maxLength' => ['{"at":"2024-02-29T10:00:00Z"}', PayloadVerdict::Accepted],
        'a date-time past maxLength' => ['{"at":"2024-02-29T10:00:00.123456789012345678901Z"}', PayloadVerdict::Refused],
    ];

    protected function setUp(): void
    {
        $this->outputDirectory = __DIR__ . '/output-date-string-keywords';
        if (!is_dir($this->outputDirectory)) {
            mkdir($this->outputDirectory, 0o755, true);
        }
    }

    protected function tearDown(): void
    {
        SoakHarness::deleteRecursively($this->outputDirectory);
    }

    #[DataProvider('modes')]
    public function testTheStringKeywordsJudgeTheDateAsSent(string $mode): void
    {
        $generationMode = GenerationMode::from($mode);
        $namespace = $this->namespaceFor($generationMode, 'date-string-keywords');
        $this->generate(spec: self::spec(), namespace: $namespace, mode: $mode);
        if ($generationMode === GenerationMode::LaravelData) {
            LaravelDataContainer::boot();
        }

        $verdicts = [];
        $expected = [];
        foreach (self::PAYLOADS as $name => [$json, $verdict]) {
            $fqcn = $namespace . '\Calendar';
            // The framework builds the DTO first; the recipe judges the body as sent, before it.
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
     * The same keywords at every place a date is held — nullable, a list item, a map value, a nested class —
     * and a `pattern` that reads the offset as spelled. symfony judged the built `DateTimeImmutable` in its
     * callback: `2024-01-01T00:00:00Z` as `…+00:00`, refused by `pattern: 'Z$'` although the recipe took it,
     * and a `date` as a timestamp, refused by `maxLength: 10` (5.4.0).
     */
    #[DataProvider('modes')]
    public function testTheStringKeywordsJudgeTheDateAsSentWhereverItIsHeld(string $mode): void
    {
        $generationMode = GenerationMode::from($mode);
        $namespace = $this->namespaceFor($generationMode, 'date-string-keywords-held');
        $this->generate(spec: self::heldSpec(), namespace: $namespace, mode: $mode);
        if ($generationMode === GenerationMode::LaravelData) {
            LaravelDataContainer::boot();
        }

        $payloads = [
            'a Z offset the pattern takes' => ['{"at":"2024-01-01T00:00:00Z"}', PayloadVerdict::Accepted],
            'an offset the pattern refuses' => ['{"at":"2024-01-01T00:00:00+01:00"}', PayloadVerdict::Refused],
            'a null date-time' => ['{"at":null}', PayloadVerdict::Accepted],
            'a date within maxLength' => ['{"day":"2024-01-01"}', PayloadVerdict::Accepted],
            'a date the pattern refuses' => ['{"day":"1024-01-01"}', PayloadVerdict::Refused],
            'list items with a Z offset' => ['{"ats":["2024-01-01T00:00:00Z","2024-01-02T00:00:00Z"]}', PayloadVerdict::Accepted],
            'a list item with an offset' => ['{"ats":["2024-01-01T00:00:00Z","2024-01-02T00:00:00+01:00"]}', PayloadVerdict::Refused],
            'a map value with a Z offset' => ['{"byKey":{"a":"2024-01-01T00:00:00Z"}}', PayloadVerdict::Accepted],
            'a map value with an offset' => ['{"byKey":{"a":"2024-01-01T00:00:00+01:00"}}', PayloadVerdict::Refused],
            'a list of dates within maxLength' => ['{"days":["2024-01-01"]}', PayloadVerdict::Accepted],
            'a nested date-time with a Z offset' => ['{"page":{"at":"2024-01-01T00:00:00Z"}}', PayloadVerdict::Accepted],
            'a nested date-time with an offset' => ['{"page":{"at":"2024-01-01T00:00:00+01:00"}}', PayloadVerdict::Refused],
            'a nested date short of minLength' => ['{"page":{"day":"2024-01-01"}}', PayloadVerdict::Refused],
        ];
        $verdicts = [];
        $expected = [];
        foreach ($payloads as $name => [$json, $verdict]) {
            $fqcn = $namespace . '\Diary';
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
     * symfony without the recipe: its callback is the only check. A `date` is judged as the string it was read
     * from, `Y-m-d`; a `date-time`'s spelling is gone from the built value, so its keywords are left to the
     * recipe, and the run says they go unjudged.
     */
    public function testSymfonyWithoutTheRecipeJudgesADateAsItsOneSpelling(): void
    {
        $namespace = 'DateKeywordsNoWire' . $this->namespaceSuffix('no-wire');
        $target = $this->outputDirectory . '/' . $namespace;
        $generator = new GenerateDtoCommand();
        ob_start();
        try {
            $generator->generateFromArray(openApi: self::heldSpec(), outputDirectory: $target, namespace: $namespace, mode: 'symfony');
        } finally {
            ob_end_clean();
        }
        $this->registerGeneratedAutoloader(namespace: $namespace, target: $target);
        $fqcn = $namespace . '\Diary';

        foreach (
            [
                '{"day":"2024-01-01"}' => PayloadVerdict::Accepted,
                '{"day":"1024-01-01"}' => PayloadVerdict::Refused,
                '{"page":{"day":"2024-01-01"}}' => PayloadVerdict::Refused,
                '{"page":{"day":"2024-01-01"},"at":"2024-01-01T00:00:00Z"}' => PayloadVerdict::Refused,
                '{"at":"2024-01-01T00:00:00Z"}' => PayloadVerdict::Accepted,
                '{"ats":["2024-01-01T00:00:00Z"]}' => PayloadVerdict::Accepted,
            ] as $json => $verdict
        ) {
            $outcome = $this->payloadOutcome(GenerationMode::Symfony, $fqcn, $json, self::SYMFONY_REQUEST_PAYLOAD_CONTEXT);
            $this->assertSame($verdict, $outcome->verdict, $json . ': ' . $outcome->detail);
        }
        $warned = array_values(array_filter(
            array: $generator->getGenerationWarnings(),
            callback: static fn(string $warning): bool => str_contains($warning, 'beside format: date-time'),
        ));
        sort($warned);
        $this->assertCount(2, $warned, print_r($generator->getGenerationWarnings(), true));
        $this->assertStringStartsWith('Diary: minLength, maxLength, pattern, const or enum beside format: date-time (at, ats, byKey) judge the string the client sent', $warned[0]);
        $this->assertStringStartsWith('Page: minLength, maxLength, pattern, const or enum beside format: date-time (at) judge', $warned[1]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function heldSpec(): array
    {
        $dateTime = ['type' => 'string', 'format' => 'date-time', 'pattern' => 'Z$'];

        return [
            'openapi' => '3.0.3',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => ['/api/test/diary' => ['post' => [
                'operationId' => 'putDiary',
                'requestBody' => ['required' => true, 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Diary']]]],
                'responses' => ['204' => ['description' => 'stored']],
            ]]],
            'components' => ['schemas' => [
                'Page' => [
                    'type' => 'object',
                    'properties' => [
                        'at' => $dateTime,
                        'day' => ['type' => 'string', 'format' => 'date', 'minLength' => 11],
                    ],
                ],
                'Diary' => [
                    'type' => 'object',
                    'properties' => [
                        'at' => [...$dateTime, 'nullable' => true],
                        'day' => ['type' => 'string', 'format' => 'date', 'maxLength' => 10, 'pattern' => '^2'],
                        'ats' => ['type' => 'array', 'items' => $dateTime],
                        'byKey' => ['type' => 'object', 'additionalProperties' => $dateTime],
                        'days' => ['type' => 'array', 'items' => ['type' => 'string', 'format' => 'date', 'maxLength' => 10]],
                        'page' => ['$ref' => '#/components/schemas/Page'],
                    ],
                ],
            ]],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function spec(): array
    {
        return [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => ['/api/test/calendar' => ['post' => [
                'operationId' => 'putCalendar',
                'requestBody' => ['required' => true, 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Calendar']]]],
                'responses' => ['204' => ['description' => 'stored']],
            ]]],
            'components' => ['schemas' => [
                'Calendar' => [
                    'type' => 'object',
                    'properties' => [
                        'day' => ['type' => 'string', 'minLength' => 1, 'format' => 'date'],
                        'maybe' => ['type' => ['string', 'null'], 'minLength' => 1, 'format' => 'date'],
                        'since' => ['type' => 'string', 'pattern' => '^2', 'format' => 'date'],
                        'at' => ['type' => 'string', 'maxLength' => 30, 'format' => 'date-time'],
                    ],
                ],
            ]],
        ];
    }
}
