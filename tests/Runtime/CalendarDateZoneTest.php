<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Runtime;

use DateTimeImmutable;
use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Service\DtoDeserializer;
use OpenapiPhpDtoGenerator\Service\DtoSchemaKeywords;
use OpenapiPhpDtoGenerator\Service\DtoServiceSupport;
use OpenapiPhpDtoGenerator\Service\DtoValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Symfony\Component\HttpFoundation\Request;

/**
 * A `format: date` is a calendar day, and a calendar day has no zone (5.3.15). It was read as midnight in
 * the process zone, so `2011-12-30` — a day Pacific/Apia skipped as a whole when the island moved across
 * the date line — rolled into the 31st and was refused there alone, by the validator and the deserializer.
 *
 * The check is now made in UTC, which skips no day. The object is still midnight in the process zone, as
 * it always was; only a day that zone has no midnight for is built at midnight UTC, so `format('Y-m-d')`
 * gives back the day that was sent in every zone.
 */
final class CalendarDateZoneTest extends TestCase
{
    private static ?string $probe = null;

    private string $previousZone;

    protected function setUp(): void
    {
        $this->previousZone = date_default_timezone_get();
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->previousZone);
    }

    #[DataProvider('zones')]
    public function testADayIsJudgedAndBuiltAlikeInEveryZone(string $zone): void
    {
        date_default_timezone_set($zone);

        foreach (['2011-12-30' => true, '2011-12-31' => true, '2024-02-29' => true, '2011-02-30' => false, '2011-1-2' => false] as $day => $valid) {
            $this->assertSame($valid, DtoSchemaKeywords::isValidDateFormat($day), $day);
            $this->assertSame($valid, (new DtoValidator())->validate('day', $day, ['type' => 'string', 'format' => 'date']) === [], $day);
            $this->assertSame($valid, DtoServiceSupport::parseDate($day) !== null, $day);
        }

        $dto = (new DtoDeserializer())->deserialize(request: Request::create(
            uri: '/',
            method: 'POST',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: '{"day":"2011-12-30","days":["2011-12-30"]}',
        ), dtoClass: self::probeClass());
        $day = (new ReflectionProperty($dto, 'day'))->getValue($dto);
        $this->assertInstanceOf(DateTimeImmutable::class, $day);
        $this->assertSame('2011-12-30', $day->format('Y-m-d'));
        $days = (new ReflectionProperty($dto, 'days'))->getValue($dto);
        $this->assertIsArray($days);
        $this->assertInstanceOf(DateTimeImmutable::class, $days[0]);
        $this->assertSame('2011-12-30', $days[0]->format('Y-m-d'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function zones(): iterable
    {
        foreach (['UTC', 'Pacific/Apia', 'Europe/Belgrade', 'Asia/Tokyo'] as $zone) {
            yield $zone => [$zone];
        }
    }

    /**
     * Midnight in the process zone stays what a day is built as; UTC only where that zone has no midnight
     * on the day.
     */
    public function testTheObjectKeepsTheProcessZoneWhereTheDayExists(): void
    {
        date_default_timezone_set('Europe/Belgrade');
        $this->assertSame('2026-03-29T00:00:00+01:00', DtoServiceSupport::parseDate('2026-03-29')?->format(DATE_ATOM));

        date_default_timezone_set('Pacific/Apia');
        $this->assertSame('2011-12-29T00:00:00-10:00', DtoServiceSupport::parseDate('2011-12-29')?->format(DATE_ATOM));
        $this->assertSame('2011-12-30T00:00:00+00:00', DtoServiceSupport::parseDate('2011-12-30')?->format(DATE_ATOM));
        $this->assertSame('2011-12-31T00:00:00+14:00', DtoServiceSupport::parseDate('2011-12-31')?->format(DATE_ATOM));
    }

    /**
     * A fraction of any length is read, cut — not rounded — to the six digits PHP keeps.
     */
    public function testALongFractionIsCutToTheMicrosecond(): void
    {
        $this->assertSame('2026-02-10T12:00:00.999999+00:00', DtoServiceSupport::parseDateTime('2026-02-10T12:00:00.9999999Z')?->format('Y-m-d\TH:i:s.uP'));
        $this->assertSame('2026-02-10T12:00:00.123456+02:00', DtoServiceSupport::parseDateTime('2026-02-10T12:00:00.123456789012+02:00')?->format('Y-m-d\TH:i:s.uP'));
    }

    /**
     * A date-time without an offset (accepted beyond RFC 3339, README.runtime) is read in the process zone,
     * and a local time that zone skipped moves forward by the gap, as PHP moves it. Pinned: a client that
     * needs the instant sends an offset.
     */
    public function testAnOffsetLessTimeInAGapMovesForward(): void
    {
        date_default_timezone_set('Europe/Belgrade');
        $this->assertSame('2026-03-29T03:30:00+02:00', DtoServiceSupport::parseDateTime('2026-03-29T02:30:00')?->format(DATE_ATOM));
        $this->assertSame('2026-03-29T02:30:00+01:00', DtoServiceSupport::parseDateTime('2026-03-29T02:30:00+01:00')?->format(DATE_ATOM));
    }

    private static function probeClass(): string
    {
        if (self::$probe !== null) {
            return self::$probe;
        }
        $directory = sys_get_temp_dir() . '/opg-calendar-date-zone-' . getmypid();
        if (!is_dir($directory)) {
            mkdir($directory, 0o755, true);
        }
        (new GenerateDtoCommand())->generateFromArray(
            openApi: [
                'openapi' => '3.1.0',
                'info' => ['title' => 'T', 'version' => '1.0.0'],
                'components' => ['schemas' => [
                    'Probe' => ['type' => 'object', 'properties' => [
                        'day' => ['type' => 'string', 'format' => 'date'],
                        'days' => ['type' => 'array', 'items' => ['type' => 'string', 'format' => 'date']],
                    ]],
                ]],
            ],
            outputDirectory: $directory,
            namespace: 'CalendarDateZone',
        );
        require_once $directory . '/Probe.php';

        return self::$probe = 'CalendarDateZone\Probe';
    }
}
