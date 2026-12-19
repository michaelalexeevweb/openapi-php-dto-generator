<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Parity;

use DateTimeInterface;
use OpenapiPhpDtoGenerator\Tests\Fuzz\SoakHarness;
use OpenapiPhpDtoGenerator\Tests\GenerationMode;
use OpenapiPhpDtoGenerator\Tests\LaravelData\LaravelDataContainer;
use OpenapiPhpDtoGenerator\Tests\Yii3\Yii3Container;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * Two readings of a temporal string every mode must share, whatever zone the process runs in (5.3.15):
 *
 * - **a `format: date` is a calendar day, and a calendar day has no zone.** `2011-12-30` was skipped in
 *   Pacific/Apia (the island moved across the date line), so a date read as local midnight there rolled into
 *   the 31st: the check refused a valid date, and a reader that does not compare back built the wrong day;
 * - **a `format: date-time` fraction has no length limit** (RFC 3339 §5.6). PHP's `u` reads six digits at
 *   most, so `.1234567Z` was refused; it is now read, cut to the microsecond PHP keeps.
 */
final class CalendarDateAndFractionParityTest extends TestCase
{
    use RunsPayloadsThroughModes;

    /** @var array<string, array{string, PayloadVerdict}> */
    private const array PAYLOADS = [
        'a day the zone skipped' => ['{"day":"2011-12-30"}', PayloadVerdict::Accepted],
        'the day after it' => ['{"day":"2011-12-31"}', PayloadVerdict::Accepted],
        'a skipped day in a list' => ['{"days":["2011-12-30"]}', PayloadVerdict::Accepted],
        'a day that does not exist' => ['{"day":"2011-02-30"}', PayloadVerdict::Refused],
        'seven fraction digits' => ['{"at":"2026-02-10T12:00:00.1234567Z"}', PayloadVerdict::Accepted],
        'nine fraction digits, offset' => ['{"at":"2026-02-10T12:00:00.123456789+02:00"}', PayloadVerdict::Accepted],
        'seven digits in a list' => ['{"ats":["2026-02-10T12:00:00.1234567Z"]}', PayloadVerdict::Accepted],
        'a long fraction, bad offset' => ['{"at":"2026-02-10T12:00:00.1234567+25:00"}', PayloadVerdict::Refused],
        'an empty fraction' => ['{"at":"2026-02-10T12:00:00.Z"}', PayloadVerdict::Refused],
    ];

    private string $previousZone;

    protected function setUp(): void
    {
        $this->previousZone = date_default_timezone_get();
        $this->outputDirectory = __DIR__ . '/output-calendar-date-and-fraction';
        if (!is_dir($this->outputDirectory)) {
            mkdir($this->outputDirectory, 0o755, true);
        }
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->previousZone);
        SoakHarness::deleteRecursively($this->outputDirectory);
    }

    #[DataProvider('modesAndZones')]
    public function testADateIsACalendarDayAndAFractionHasNoLimit(string $mode, string $zone): void
    {
        $generationMode = GenerationMode::from($mode);
        $fqcn = $this->generate(
            spec: self::spec(),
            namespace: $this->namespaceFor($generationMode, 'calendar-date-and-fraction'),
            mode: $mode,
        );
        if ($generationMode === GenerationMode::LaravelData) {
            LaravelDataContainer::boot();
        }
        date_default_timezone_set($zone);

        $verdicts = [];
        $expected = [];
        foreach (self::PAYLOADS as $name => [$json, $verdict]) {
            $verdicts[$name] = $this->verdict(fqcn: $fqcn, mode: $generationMode, json: $json);
            $expected[$name] = $verdict->name;
        }
        $this->assertSame($expected, array_map(
            callback: static fn(string $verdict): string => explode(':', $verdict, 2)[0],
            array: $verdicts,
        ), print_r($verdicts, true));

        // The object built names the day sent. Runtime and laravel build it themselves; symfony, laravel-data
        // and yii3 hand the string to their framework's reader, which reads it at midnight in the process
        // zone and rolls a day that zone skipped into the next (README.support-matrix). Pinned, so the day
        // it builds the right day this goes.
        $ownReader = in_array($generationMode, [GenerationMode::Runtime, GenerationMode::Laravel], true);
        $skipped = $zone === 'Pacific/Apia' && !$ownReader ? '2011-12-31' : '2011-12-30';
        $day = $this->built(fqcn: $fqcn, mode: $generationMode, json: '{"day":"2011-12-30","days":["2011-12-30"]}');
        $this->assertSame($skipped, $this->temporal($day, 'day')->format('Y-m-d'));
        $days = (new ReflectionProperty($day, 'days'))->getValue($day);
        $this->assertIsArray($days);
        // laravel-data and yii3 hold the items of a list of dates as the strings sent (README.support-matrix).
        $item = $days[0] instanceof DateTimeInterface ? $days[0]->format('Y-m-d') : $days[0];
        $this->assertSame(in_array($generationMode, [GenerationMode::Symfony], true) ? $skipped : '2011-12-30', $item);

        $at = $this->built(fqcn: $fqcn, mode: $generationMode, json: '{"at":"2026-02-10T12:00:00.9999999Z"}');
        $this->assertSame('2026-02-10T12:00:00.999999+00:00', $this->temporal($at, 'at')->format('Y-m-d\TH:i:s.uP'));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function modesAndZones(): iterable
    {
        foreach (GenerationMode::cases() as $mode) {
            foreach (['UTC', 'Pacific/Apia', 'Europe/Belgrade'] as $zone) {
                yield $mode->value . ' ' . $zone => [$mode->value, $zone];
            }
        }
    }

    /**
     * The framework's verdict, with README's recipe in front where the mode has one (symfony, yii3): a body
     * `validateOpenApiBody()` refuses never reaches the serializer or the hydrator.
     *
     * @param class-string $fqcn
     */
    private function verdict(string $fqcn, GenerationMode $mode, string $json): string
    {
        if (method_exists($fqcn, 'validateOpenApiBody')) {
            $violations = $fqcn::validateOpenApiBody($json);
            if (is_array($violations) && $violations !== []) {
                return PayloadVerdict::Refused->name . ': recipe';
            }
        }
        $outcome = $this->payloadOutcome($mode, $fqcn, $json, self::SYMFONY_REQUEST_PAYLOAD_CONTEXT);

        return $outcome->verdict->name . ($outcome->verdict === PayloadVerdict::Accepted ? '' : ': ' . $outcome->detail);
    }

    /**
     * The DTO a mode builds from an accepted payload; yii3's outcome does not keep it, so its hydrator is
     * asked directly.
     *
     * @param class-string $fqcn
     */
    private function built(string $fqcn, GenerationMode $mode, string $json): object
    {
        if ($mode === GenerationMode::Yii3) {
            $payload = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
            $this->assertIsArray($payload);

            return (new Yii3Container())->hydrateValidatedInput(class: $fqcn, payload: $payload);
        }
        $dto = $this->payloadOutcome($mode, $fqcn, $json, self::SYMFONY_REQUEST_PAYLOAD_CONTEXT)->dto;
        $this->assertIsObject($dto);

        return $dto;
    }

    private function temporal(object $dto, string $property): DateTimeInterface
    {
        $value = (new ReflectionProperty($dto, $property))->getValue($dto);
        $this->assertInstanceOf(DateTimeInterface::class, $value);

        return $value;
    }

    /**
     * @return array<string, mixed>
     */
    private static function spec(): array
    {
        return [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            // symfony and yii3 give `validateOpenApiBody()` to a class an operation takes as its JSON body.
            'paths' => ['/probe' => ['post' => [
                'requestBody' => ['content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Probe']]]],
                'responses' => ['200' => ['description' => 'ok']],
            ]]],
            'components' => ['schemas' => ['Probe' => [
                'type' => 'object',
                'properties' => [
                    'day' => ['type' => 'string', 'format' => 'date'],
                    'days' => ['type' => 'array', 'items' => ['type' => 'string', 'format' => 'date']],
                    'at' => ['type' => 'string', 'format' => 'date-time'],
                    'ats' => ['type' => 'array', 'items' => ['type' => 'string', 'format' => 'date-time']],
                ],
            ]]],
        ];
    }
}
