<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Runtime;

use DateTimeImmutable;
use OpenapiPhpDtoGenerator\Contract\GeneratedDtoInterface;
use OpenapiPhpDtoGenerator\Contract\UnsetValue;
use OpenapiPhpDtoGenerator\Service\DtoDeserializer;
use OpenapiPhpDtoGenerator\Service\DtoNormalizer;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;

/**
 * Comprehensive test suite for DtoDeserializer covering:
 *   1. Numeric constraints
 *   2. String constraints
 *   3. Format constraints
 *   4. Array constraints
 *   5. Parameter sources (query, path, body, mixed)
 *   6. Date deserialization
 *   7. File uploads
 */
final class DtoFeaturesTest extends TestCase
{
    private DtoDeserializer $deserializer;

    protected function setUp(): void
    {
        $this->deserializer = new DtoDeserializer();
    }

    // =========================================================================
    // 1. Numeric constraints
    // =========================================================================

    public function testMinimumConstraintRejectsValueBelowMinimum(): void
    {
        $request = $this->jsonRequest(['amount' => 9]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('must be greater than or equal to 10');

        $this->deserializer->deserialize($request, NumericConstraintsDto::class);
    }

    public function testMinimumConstraintAcceptsExactMinimum(): void
    {
        $dto = $this->deserializer->deserialize(
            request: $this->jsonRequest(['amount' => 10, 'multiplier' => 3]),
            dtoClass: NumericConstraintsDto::class,
        );

        $this->assertSame(10, $dto->amount);
    }

    public function testExclusiveMinimumConstraintRejectsEqualValue(): void
    {
        $request = $this->jsonRequest(['amount' => 10, 'multiplier' => 3, 'score' => 5]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('must be greater than 5');

        $this->deserializer->deserialize($request, NumericConstraintsDto::class);
    }

    public function testExclusiveMinimumConstraintAcceptsAbove(): void
    {
        $dto = $this->deserializer->deserialize(
            request: $this->jsonRequest(['amount' => 10, 'multiplier' => 3, 'score' => 6]),
            dtoClass: NumericConstraintsDto::class,
        );

        $this->assertSame(6, $dto->score);
    }

    public function testMaximumConstraintRejectsValueAboveMaximum(): void
    {
        $request = $this->jsonRequest(['amount' => 10, 'multiplier' => 3, 'score' => 6, 'limit' => 101]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('must be less than or equal to 100');

        $this->deserializer->deserialize($request, NumericConstraintsDto::class);
    }

    public function testMaximumConstraintAcceptsExactMaximum(): void
    {
        $dto = $this->deserializer->deserialize(
            request: $this->jsonRequest(['amount' => 10, 'multiplier' => 3, 'score' => 6, 'limit' => 100]),
            dtoClass: NumericConstraintsDto::class,
        );

        $this->assertSame(100, $dto->limit);
    }

    public function testMultipleOfConstraintRejectsNonMultiple(): void
    {
        $request = $this->jsonRequest(['amount' => 10, 'multiplier' => 7]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('must be a multiple of 3');

        $this->deserializer->deserialize($request, NumericConstraintsDto::class);
    }

    public function testMultipleOfConstraintAcceptsMultiple(): void
    {
        $dto = $this->deserializer->deserialize(
            request: $this->jsonRequest(['amount' => 12, 'multiplier' => 9]),
            dtoClass: NumericConstraintsDto::class,
        );

        $this->assertSame(9, $dto->multiplier);
    }

    // =========================================================================
    // 2. String constraints
    // =========================================================================

    public function testMinLengthConstraintRejectsShortString(): void
    {
        $request = $this->jsonRequest(['username' => 'hi', 'code' => 'abc123']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('length must be at least 5 characters');

        $this->deserializer->deserialize($request, StringConstraintsDto::class);
    }

    public function testMinLengthConstraintAcceptsExactLength(): void
    {
        $dto = $this->deserializer->deserialize(
            request: $this->jsonRequest(['username' => 'hello', 'code' => '123456']),
            dtoClass: StringConstraintsDto::class,
        );

        $this->assertSame('hello', $dto->username);
    }

    public function testMaxLengthConstraintRejectsTooLong(): void
    {
        $request = $this->jsonRequest(['username' => 'hello', 'code' => 'toolongvalue']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('length must be at most 6 characters');

        $this->deserializer->deserialize($request, StringConstraintsDto::class);
    }

    public function testPatternConstraintRejectsNonMatchingString(): void
    {
        $request = $this->jsonRequest(['username' => 'hello', 'code' => 'abc']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('must match pattern');

        $this->deserializer->deserialize($request, StringConstraintsDto::class);
    }

    public function testPatternConstraintAcceptsMatchingString(): void
    {
        $dto = $this->deserializer->deserialize(
            request: $this->jsonRequest(['username' => 'hello', 'code' => '123456']),
            dtoClass: StringConstraintsDto::class,
        );

        $this->assertSame('123456', $dto->code);
    }

    // =========================================================================
    // 3. Format constraints
    // =========================================================================

    public function testFormatEmailRejectsInvalidEmail(): void
    {
        $request = $this->jsonRequest(['email' => 'not-an-email']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('must match format email');

        $this->deserializer->deserialize($request, EmailFormatDto::class);
    }

    public function testFormatEmailAcceptsValidEmail(): void
    {
        $dto = $this->deserializer->deserialize(
            request: $this->jsonRequest(['email' => 'user@example.com']),
            dtoClass: EmailFormatDto::class,
        );

        $this->assertSame('user@example.com', $dto->email);
    }

    public function testFormatUuidRejectsInvalidUuid(): void
    {
        $request = $this->jsonRequest(['uuid' => 'not-a-uuid']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('must match format uuid');

        $this->deserializer->deserialize($request, UuidFormatDto::class);
    }

    public function testFormatUuidAcceptsValidUuid(): void
    {
        $dto = $this->deserializer->deserialize(
            request: $this->jsonRequest(['uuid' => '550e8400-e29b-41d4-a716-446655440000']),
            dtoClass: UuidFormatDto::class,
        );

        $this->assertSame('550e8400-e29b-41d4-a716-446655440000', $dto->uuid);
    }

    public function testFormatDateRejectsInvalidDate(): void
    {
        // 2024-13-01 is invalid (month 13)
        $request = $this->jsonRequest(['dateStr' => '2024-13-01']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('must match format date');

        $this->deserializer->deserialize($request, DateFormatDto::class);
    }

    public function testFormatDateAcceptsValidDate(): void
    {
        $dto = $this->deserializer->deserialize(
            request: $this->jsonRequest(['dateStr' => '2024-06-15']),
            dtoClass: DateFormatDto::class,
        );

        $this->assertSame('2024-06-15', $dto->dateStr);
    }

    public function testFormatDateTimeRejectsInvalidDateTime(): void
    {
        $request = $this->jsonRequest(['dateTimeStr' => 'not-a-datetime']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('must match format date-time');

        $this->deserializer->deserialize($request, DateTimeFormatDto::class);
    }

    public function testFormatDateTimeAcceptsValidDateTime(): void
    {
        $dto = $this->deserializer->deserialize(
            request: $this->jsonRequest(['dateTimeStr' => '2024-01-15T10:30:00+00:00']),
            dtoClass: DateTimeFormatDto::class,
        );

        $this->assertSame('2024-01-15T10:30:00+00:00', $dto->dateTimeStr);
    }

    // =========================================================================
    // 4. Array constraints
    // =========================================================================

    public function testMinItemsConstraintRejectsTooFewItems(): void
    {
        $request = $this->jsonRequest(['tags' => ['a']]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('must contain at least 2 items');

        $this->deserializer->deserialize($request, ArrayConstraintsDto::class);
    }

    public function testMinItemsConstraintAcceptsEnoughItems(): void
    {
        $dto = $this->deserializer->deserialize(
            request: $this->jsonRequest(['tags' => ['a', 'b']]),
            dtoClass: ArrayConstraintsDto::class,
        );

        $this->assertCount(2, $dto->tags);
    }

    public function testMaxItemsConstraintRejectsTooManyItems(): void
    {
        $request = $this->jsonRequest(['tags' => ['a', 'b', 'c', 'd', 'e', 'f']]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('must contain at most 5 items');

        $this->deserializer->deserialize($request, ArrayConstraintsDto::class);
    }

    public function testUniqueItemsConstraintRejectsDuplicates(): void
    {
        $request = $this->jsonRequest(['tags' => ['a', 'a']]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('must contain unique items');

        $this->deserializer->deserialize($request, ArrayConstraintsDto::class);
    }

    public function testUniqueItemsConstraintAcceptsUnique(): void
    {
        $dto = $this->deserializer->deserialize(
            request: $this->jsonRequest(['tags' => ['a', 'b']]),
            dtoClass: ArrayConstraintsDto::class,
        );

        $this->assertSame(['a', 'b'], $dto->tags);
    }

    // =========================================================================
    // 5. Parameter sources
    // =========================================================================

    public function testGetRequestReadsFromQueryString(): void
    {
        $request = new Request(['search' => 'hello', 'page' => '3'], [], [], [], [], []);

        $dto = $this->deserializer->deserialize($request, QuerySourceDto::class);

        $this->assertSame('hello', $dto->search);
        $this->assertSame(3, $dto->page);
    }

    public function testQueryArrayParameterDeserializesWithoutNonScalarError(): void
    {
        $request = new Request(['itemIds' => ['1']], [], [], [], [], []);

        $dto = $this->deserializer->deserialize($request, QueryArrayDto::class);

        $this->assertSame(['1'], $dto->itemIds);
    }

    public function testQueryIntArrayCastsNumericStringsToInts(): void
    {
        $request = new Request(['itemIds' => ['1', '2', '3']], [], [], [], [], []);

        $dto = $this->deserializer->deserialize($request, QueryIntArrayDto::class);

        $this->assertSame([1, 2, 3], $dto->getItemIds());
    }

    public function testQueryIntArrayThrowsOnInvalidItem(): void
    {
        $request = new Request(['itemIds' => ['x']], [], [], [], [], []);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('param "itemIds.0" expects int, got string');

        $this->deserializer->deserialize($request, QueryIntArrayDto::class);
    }

    public function testQueryFloatArrayCastsNumericStringsToFloats(): void
    {
        $request = new Request(['scores' => ['1', '2.5']], [], [], [], [], []);

        $dto = $this->deserializer->deserialize($request, QueryFloatArrayDto::class);

        $this->assertSame([1.0, 2.5], $dto->getScores());
    }

    public function testQueryFloatArrayThrowsOnInvalidItem(): void
    {
        $request = new Request(['scores' => ['bad']], [], [], [], [], []);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('param "scores.0" expects float, got string');

        $this->deserializer->deserialize($request, QueryFloatArrayDto::class);
    }

    public function testQueryStringArrayCastsValuesToStrings(): void
    {
        $request = new Request(['labels' => ['a', 2]], [], [], [], [], []);

        $dto = $this->deserializer->deserialize($request, QueryStringArrayDto::class);

        $this->assertSame(['a', '2'], $dto->getLabels());
    }

    public function testQueryBoolArrayCastsCommonBooleanStrings(): void
    {
        $request = new Request(['flags' => ['1', '0']], [], [], [], [], []);

        $dto = $this->deserializer->deserialize($request, QueryBoolArrayDto::class);

        $this->assertSame([true, false], $dto->getFlags());
    }

    public function testQueryEnumArrayCastsValuesToEnumCases(): void
    {
        $request = new Request(['modes' => ['basic', 'advanced']], [], [], [], [], []);

        $dto = $this->deserializer->deserialize($request, QueryEnumArrayDto::class);

        $this->assertSame([QueryModeEnum::BASIC, QueryModeEnum::ADVANCED], $dto->getModes());
    }

    public function testQueryEnumArrayThrowsOnInvalidItem(): void
    {
        $request = new Request(['modes' => ['unknown']], [], [], [], [], []);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('param "modes.0" must be one of: ');

        $this->deserializer->deserialize($request, QueryEnumArrayDto::class);
    }

    public function testQueryOptionalEnumArrayThrowsOnInvalidItemWithoutArrayToStringWarning(): void
    {
        $request = new Request(['levels' => ['unknown']], [], [], [], [], []);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('param "levels.0" must be one of: ');

        $this->deserializer->deserialize($request, QueryOptionalEnumArrayDto::class);
    }

    public function testQueryStringArrayValidatesUuidItemFormatFromConstraints(): void
    {
        $request = new Request(['tokens' => ['bad-uuid']], [], [], [], [], []);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('param "tokens".0 must match format uuid');

        $this->deserializer->deserialize($request, QueryUuidArrayDto::class);
    }

    public function testPathParametersReadFromAttributes(): void
    {
        $request = new Request([], [], ['userId' => '42', 'slug' => 'my-post'], [], [], []);

        $dto = $this->deserializer->deserialize($request, PathSourceDto::class);

        $this->assertSame(42, $dto->userId);
        $this->assertSame('my-post', $dto->slug);
    }

    public function testPostRequestReadsFromJsonBody(): void
    {
        $request = $this->jsonRequest(['title' => 'My Post', 'body' => 'Some content']);

        $dto = $this->deserializer->deserialize($request, JsonBodyDto::class);

        $this->assertSame('My Post', $dto->title);
        $this->assertSame('Some content', $dto->body);
    }

    public function testMixedRequestPathPlusBody(): void
    {
        // Simulates PATCH /users/{id} — id comes from path, name from JSON body
        $request = new Request([], [], ['id' => '99'], [], [], [], json_encode(['name' => 'Alice']));
        $request->headers->set('Content-Type', 'application/json');

        $dto = $this->deserializer->deserialize($request, MixedSourceDto::class);

        $this->assertSame(99, $dto->id);
        $this->assertSame('Alice', $dto->name);
    }

    public function testProvidedTrackingTracksProvidedFields(): void
    {
        // Only provide 'id' and 'name', leave 'description' absent
        $request = $this->jsonRequest(['id' => 7, 'name' => 'Bob']);

        $dto = $this->deserializer->deserialize($request, TrackableBodyDto::class);

        $this->assertTrue($dto->isIdProvided());
        $this->assertTrue($dto->isNameProvided());
        $this->assertFalse($dto->isDescriptionProvided());
    }

    public function testMissingNullableFieldWithDefaultUsesPhpDefaultAndNotMarkedAsProvided(): void
    {
        $dto = $this->deserializer->deserialize(
            request: $this->jsonRequest([]),
            dtoClass: TrackableDefaultNullableDto::class,
        );

        $this->assertSame('default-message', $dto->message);
        $this->assertFalse($dto->isMessageProvided());
    }

    public function testPathParameterProvidedTracking(): void
    {
        $request = new Request([], [], ['resourceId' => '55'], [], [], []);

        $dto = $this->deserializer->deserialize($request, TrackablePathDto::class);

        $this->assertSame(55, $dto->resourceId);
        $this->assertTrue($dto->isResourceIdProvided());
    }

    public function testQueryParameterProvidedTracking(): void
    {
        $request = new Request(['filter' => 'active'], [], [], [], [], []);

        $dto = $this->deserializer->deserialize($request, TrackableQueryDto::class);

        $this->assertSame('active', $dto->filter);
        $this->assertTrue($dto->isFilterProvided());
    }

    // =========================================================================
    // 6. Date deserialization
    // =========================================================================

    public function testDeserializeDateParsesYmd(): void
    {
        // openApiFormat = 'date' makes the deserializer use Y-m-d temporal format
        $request = $this->jsonRequest(['dateField' => '2024-03-15']);

        $dto = $this->deserializer->deserialize($request, DateDeserializeDto::class);

        $this->assertInstanceOf(DateTimeImmutable::class, $dto->dateField);
        $this->assertSame('2024-03-15', $dto->dateField->format('Y-m-d'));
    }

    public function testDeserializeDateTimeParsesIso8601(): void
    {
        $request = $this->jsonRequest(['createdAt' => '2024-01-15T10:30:00+00:00']);

        $dto = $this->deserializer->deserialize($request, DateTimeDeserializeDto::class);

        $this->assertInstanceOf(DateTimeImmutable::class, $dto->createdAt);
        $this->assertSame('2024-01-15', $dto->createdAt->format('Y-m-d'));
        $this->assertSame('10:30:00', $dto->createdAt->format('H:i:s'));
    }

    public function testDeserializeDateThrowsForInvalidDate(): void
    {
        $request = $this->jsonRequest(['dateField' => 'not-a-date']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('"dateField"');

        $this->deserializer->deserialize($request, DateDeserializeDto::class);
    }

    public function testDeserializeDateThrowsForEmptyString(): void
    {
        $request = $this->jsonRequest(['dateField' => '']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('param "dateField" must match format date.');

        $this->deserializer->deserialize($request, DateDeserializeDto::class);
    }

    // =========================================================================
    // 7. File upload
    // =========================================================================

    public function testFileUploadDeserializesUploadedFile(): void
    {
        $tmpPath = tempnam(sys_get_temp_dir(), 'test');
        file_put_contents($tmpPath, 'fake file content');

        $uploadedFile = new UploadedFile(
            path: $tmpPath,
            originalName: 'document.txt',
            mimeType: 'text/plain',
            error: null,
            test: true, // test mode
        );

        // Multipart form upload: files in $request->files
        $request = new Request([], [], [], [], ['document' => $uploadedFile], []);

        $dto = $this->deserializer->deserialize($request, FileUploadDto::class);

        $this->assertInstanceOf(UploadedFile::class, $dto->document);
        $this->assertSame('document.txt', $dto->document->getClientOriginalName());

        @unlink($tmpPath);
    }

    public function testFileUploadThrowsForMissingFile(): void
    {
        // No file provided, field is required
        $request = new Request([], [], [], [], [], []);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('"document"');

        $this->deserializer->deserialize($request, FileUploadDto::class);
    }

    public function testManualDtoOmittedOptionalFieldIsExcludedDuringNormalization(): void
    {
        $normalizer = new DtoNormalizer();
        $dto = new ManualPresenceDto('alpha');

        $payload = $normalizer->toArray($dto);

        $this->assertSame(['primary' => 'alpha'], $payload);
    }

    public function testManualDtoExplicitNullOptionalFieldIsIncludedDuringNormalization(): void
    {
        $normalizer = new DtoNormalizer();
        $dto = new ManualPresenceDto('alpha', null);

        $payload = $normalizer->toArray($dto);

        $this->assertSame(['primary' => 'alpha', 'secondary' => null], $payload);
    }

    // =========================================================================
    // Helpers
    // =========================================================================

    private function jsonRequest(array $data): Request
    {
        $request = new Request([], [], [], [], [], [], json_encode($data ?: new stdClass()));
        $request->headers->set('Content-Type', 'application/json');
        return $request;
    }
}

// =============================================================================
// Test DTOs — all defined inline
// =============================================================================

// --- 1. Numeric constraints --------------------------------------------------

/**
 * DTO covering minimum, exclusiveMinimum (numeric form), maximum, and multipleOf.
 *
 * Fields:
 *   amount    — minimum: 10
 *   multiplier — multipleOf: 3
 *   score     — exclusiveMinimum: 5 (numeric form)
 *   limit     — maximum: 100
 */
final class NumericConstraintsDto
{
    use JudgedByItsOwnRules;

    public function __construct(
        public int $amount,
        public int $multiplier,
        public ?int $score = null,
        public ?int $limit = null,
    ) {
    }

    /** @return array<string, array<string, mixed>> */
    public static function getConstraints(): array
    {
        return [
            'amount' => [
                'minimum' => 10,
            ],
            'multiplier' => [
                'multipleOf' => 3,
            ],
            'score' => [
                // Numeric exclusiveMinimum (OpenAPI 3.1 style): value itself is the exclusive lower bound
                'exclusiveMinimum' => 5,
            ],
            'limit' => [
                'maximum' => 100,
            ],
        ];
    }
}

// --- 2. String constraints ---------------------------------------------------

/**
 * DTO covering minLength, maxLength, and pattern constraints.
 *
 * Fields:
 *   username — minLength: 5
 *   code     — maxLength: 6, pattern: ^\d+$
 */
final class StringConstraintsDto
{
    use JudgedByItsOwnRules;

    public function __construct(
        public string $username,
        public string $code,
    ) {
    }

    /** @return array<string, array<string, mixed>> */
    public static function getConstraints(): array
    {
        return [
            'username' => [
                'minLength' => 5,
            ],
            'code' => [
                'maxLength' => 6,
                'pattern' => '^\d+$',
            ],
        ];
    }
}

// --- 3. Format constraints ---------------------------------------------------

final class EmailFormatDto
{
    use JudgedByItsOwnRules;

    public function __construct(
        public string $email,
    ) {
    }

    /** @return array<string, array<string, mixed>> */
    public static function getConstraints(): array
    {
        return [
            'email' => ['format' => 'email'],
        ];
    }
}

final class UuidFormatDto
{
    use JudgedByItsOwnRules;

    public function __construct(
        public string $uuid,
    ) {
    }

    /** @return array<string, array<string, mixed>> */
    public static function getConstraints(): array
    {
        return [
            'uuid' => ['format' => 'uuid'],
        ];
    }
}

final class DateFormatDto
{
    use JudgedByItsOwnRules;

    public function __construct(
        public string $dateStr,
    ) {
    }

    /** @return array<string, array<string, mixed>> */
    public static function getConstraints(): array
    {
        return [
            'dateStr' => ['format' => 'date'],
        ];
    }
}

final class DateTimeFormatDto
{
    use JudgedByItsOwnRules;

    public function __construct(
        public string $dateTimeStr,
    ) {
    }

    /** @return array<string, array<string, mixed>> */
    public static function getConstraints(): array
    {
        return [
            'dateTimeStr' => ['format' => 'date-time'],
        ];
    }
}

// --- 4. Array constraints ----------------------------------------------------

/**
 * DTO covering minItems, maxItems, and uniqueItems.
 */
final class ArrayConstraintsDto
{
    use JudgedByItsOwnRules;

    /** @param array<string> $tags */
    public function __construct(
        public array $tags,
    ) {
    }

    /** @return array<string, array<string, mixed>> */
    public static function getConstraints(): array
    {
        return [
            'tags' => [
                'minItems' => 2,
                'maxItems' => 5,
                'uniqueItems' => true,
            ],
        ];
    }
}

// --- 5. Parameter sources ----------------------------------------------------

final class QuerySourceDto
{
    public function __construct(
        public string $search,
        public int $page,
    ) {
    }
}

final class QueryArrayDto
{
    /** @param array<string> $itemIds */
    public function __construct(
        public array $itemIds,
    ) {
    }
}

final class QueryIntArrayDto
{
    /** @var array<int> */
    private array $itemIds;

    /** @param array<int> $itemIds */
    public function __construct(
        array $itemIds,
    ) {
        $this->itemIds = $itemIds;
    }

    /** @return array<int> */
    public function getItemIds(): array
    {
        return $this->itemIds;
    }
}

final class QueryFloatArrayDto
{
    /** @var array<float> */
    private array $scores;

    /** @param array<float> $scores */
    public function __construct(
        array $scores,
    ) {
        $this->scores = $scores;
    }

    /** @return array<float> */
    public function getScores(): array
    {
        return $this->scores;
    }
}

final class QueryStringArrayDto
{
    /** @var array<string> */
    private array $labels;

    /** @param array<string> $labels */
    public function __construct(
        array $labels,
    ) {
        $this->labels = $labels;
    }

    /** @return array<string> */
    public function getLabels(): array
    {
        return $this->labels;
    }
}

final class QueryBoolArrayDto
{
    /** @var array<bool> */
    private array $flags;

    /** @param array<bool> $flags */
    public function __construct(
        array $flags,
    ) {
        $this->flags = $flags;
    }

    /** @return array<bool> */
    public function getFlags(): array
    {
        return $this->flags;
    }
}

enum QueryModeEnum: string
{
    case BASIC = 'basic';
    case ADVANCED = 'advanced';
}

final class QueryEnumArrayDto
{
    /** @var array<QueryModeEnum> */
    private array $modes;

    /** @param array<QueryModeEnum> $modes */
    public function __construct(
        array $modes,
    ) {
        $this->modes = $modes;
    }

    /** @return array<QueryModeEnum> */
    public function getModes(): array
    {
        return $this->modes;
    }
}

final class QueryUuidArrayDto
{
    use JudgedByItsOwnRules;

    /** @var array<string> */
    private array $tokens;

    /** @param array<string> $tokens */
    public function __construct(
        array $tokens,
    ) {
        $this->tokens = $tokens;
    }

    /** @return array<string> */
    public function getTokens(): array
    {
        return $this->tokens;
    }

    /** @return array<string, array<string, mixed>> */
    public static function getConstraints(): array
    {
        return [
            'tokens' => [
                'type' => 'array',
                'items' => [
                    'type' => 'string',
                    'format' => 'uuid',
                ],
            ],
        ];
    }
}

final class PathSourceDto
{
    public function __construct(
        public int $userId,
        public string $slug,
    ) {
    }
}

final class JsonBodyDto
{
    public function __construct(
        public string $title,
        public string $body,
    ) {
    }
}

final class MixedSourceDto
{
    public function __construct(
        public int $id,
        public string $name,
    ) {
    }
}

final class TrackableBodyDto
{
    private bool $idProvided = false;
    private bool $nameProvided = false;
    private bool $descriptionProvided = false;

    public function __construct(
        public int $id,
        public string $name,
        public ?string $description,
    ) {
    }

    public function isIdProvided(): bool
    {
        return $this->idProvided;
    }

    public function isNameProvided(): bool
    {
        return $this->nameProvided;
    }

    public function isDescriptionProvided(): bool
    {
        return $this->descriptionProvided;
    }

    /** @return array<string, array{metadata: array<string, mixed>}> */
    public static function getNormalizationMap(): array
    {
        return [
            'description' => ['metadata' => ['required' => false]],
        ];
    }
}

final class TrackableDefaultNullableDto
{
    private bool $messageProvided = false;

    public function __construct(
        public ?string $message = 'default-message',
    ) {
    }

    public function isMessageProvided(): bool
    {
        return $this->messageProvided;
    }
}

final class TrackablePathDto
{
    private bool $resourceIdProvided = false;

    public function __construct(
        public int $resourceId,
    ) {
    }

    public function isResourceIdProvided(): bool
    {
        return $this->resourceIdProvided;
    }
}

final class TrackableQueryDto
{
    private bool $filterProvided = false;

    public function __construct(
        public string $filter,
    ) {
    }

    public function isFilterProvided(): bool
    {
        return $this->filterProvided;
    }
}

// --- 6. Date deserialization -------------------------------------------------

/**
 * DTO for date deserialization tests.
 *
 * The deserializer uses openApiFormat='date' to apply Y-m-d temporal format.
 * We communicate this via getConstraints() → format: 'date'.
 */
final class DateDeserializeDto
{
    use JudgedByItsOwnRules;

    public function __construct(
        public DateTimeImmutable $dateField,
    ) {
    }

    /** @return array<string, array<string, mixed>> */
    public static function getConstraints(): array
    {
        return [
            'dateField' => ['format' => 'date'],
        ];
    }
}

/**
 * DTO for datetime deserialization tests (ISO 8601).
 *
 * The deserializer uses openApiFormat='date-time' to apply ISO8601 temporal format.
 */
final class DateTimeDeserializeDto
{
    use JudgedByItsOwnRules;

    public function __construct(
        public DateTimeImmutable $createdAt,
    ) {
    }

    /** @return array<string, array<string, mixed>> */
    public static function getConstraints(): array
    {
        return [
            'createdAt' => ['format' => 'date-time'],
        ];
    }
}

// --- 7. File upload ----------------------------------------------------------

final class FileUploadDto
{
    public function __construct(
        public UploadedFile $document,
    ) {
    }
}

final class ManualPresenceDto implements GeneratedDtoInterface
{
    use JudgedByItsOwnRules;

    private bool $primaryProvided = false;
    private bool $secondaryProvided = false;

    public function __construct(
        private readonly string $primary,
        private readonly ?string $secondary = null,
    ) {
        $providedArgCount = func_num_args();
        $this->primaryProvided = $providedArgCount >= 1;
        $this->secondaryProvided = $providedArgCount >= 2;
    }

    public function getPrimary(): string
    {
        return $this->primary;
    }

    public function getSecondary(): ?string
    {
        return $this->secondary;
    }

    public function isPrimaryProvided(): bool
    {
        return $this->primaryProvided;
    }

    public function isSecondaryProvided(): bool
    {
        return $this->secondaryProvided;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $result = [
            'primary' => $this->getPrimary(),
        ];

        if ($this->secondaryProvided) {
            $result['secondary'] = $this->getSecondary();
        }

        return $result;
    }

    public function jsonSerialize(): mixed
    {
        return $this->toArray();
    }

    public function toJson(): string
    {
        return json_encode($this->toArray(), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /** @return array<string, array{getter: string, type: string, nullable: bool, metadata: array<string, mixed>}> */
    public static function getNormalizationMap(): array
    {
        return [
            'primary' => [
                'getter' => 'getPrimary',
                'type' => 'string',
                'nullable' => false,
                'metadata' => ['openApiName' => 'primary', 'providedGetter' => 'isPrimaryProvided'],
            ],
            'secondary' => [
                'getter' => 'getSecondary',
                'type' => 'string',
                'nullable' => true,
                'metadata' => ['openApiName' => 'secondary', 'providedGetter' => 'isSecondaryProvided'],
            ],
        ];
    }

    /** @return array<string, string> */
    public static function getAliases(): array
    {
        return [];
    }

    /** @return array<string, array<string, mixed>> */
    public static function getConstraints(): array
    {
        return [];
    }
}

// --- 8. Optional query array DTOs with UnsetValue ----------------------------

enum QueryLevelEnum: string
{
    case LOW = 'low';
    case HIGH = 'high';
}

final class QueryOptionalEnumArrayDto
{
    /** @var array<QueryLevelEnum>|null */
    private ?array $levels;

    /** @param array<QueryLevelEnum>|null|UnsetValue $levels */
    public function __construct(
        array|UnsetValue|null $levels = UnsetValue::UNSET,
    ) {
        $this->levels = is_array($levels) ? $levels : null;
    }

    /** @return array<QueryLevelEnum>|null */
    public function getLevels(): ?array
    {
        return $this->levels;
    }
}
