<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Parity;

use Composer\InstalledVersions;
use Illuminate\Http\Request as LaravelRequest;
use OpenapiPhpDtoGenerator\Service\DtoDeserializer;
use OpenapiPhpDtoGenerator\Service\DtoNormalizer;
use OpenapiPhpDtoGenerator\Tests\GenerationMode;
use OpenapiPhpDtoGenerator\Tests\LaravelData\LaravelDataContainer;
use OpenapiPhpDtoGenerator\Tests\Recipe\ReadmeRecipe;
use OpenapiPhpDtoGenerator\Tests\Yii3\Yii3Container;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\PropertyInfo\Extractor\PhpDocExtractor;
use Symfony\Component\PropertyInfo\Extractor\ReflectionExtractor;
use Symfony\Component\PropertyInfo\PropertyInfoExtractor;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactory;
use Symfony\Component\Serializer\Mapping\Loader\AttributeLoader;
use Symfony\Component\Serializer\NameConverter\MetadataAwareNameConverter;
use Symfony\Component\Serializer\Normalizer\ArrayDenormalizer;
use Symfony\Component\Serializer\Normalizer\BackedEnumNormalizer;
use Symfony\Component\Serializer\Normalizer\DateTimeNormalizer;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;
use Throwable;

/**
 * A property whose name reads as an integer (`'7'`) is a key PHP turns into an int in every array the
 * name keys. Where generated code handed such a key on as a string — yii3's `hasProperty(string)`, the
 * Laravel path walkers' `explode()` — `strict_types` turned every payload into a `TypeError`; where it
 * compared it strictly, or spread the array, the name stopped matching: the interpreter refused every
 * declared property as additional, a Laravel DTO forgot which optionals it was given, the generator
 * dropped the property from the constraints it emits.
 *
 * The oracle is the same schema with word names: every mode must answer the numeric spelling exactly as
 * it answers the word spelling, on the request side (verdicts) and on the response side (the JSON written
 * back), with the keys renamed. A third spelling, snake_case wire names, is a PHP name that differs from
 * the wire name WITHOUT being numeric: laravel-data copies such a key to the property name before it
 * validates, and that copy made it skip every raw-body check of the DTO.
 */
final class NumericPropertyNameParityTest extends TestCase
{
    use RunsPayloadsThroughModes;

    /** numeric name => word name: the root's own properties first, in schema order */
    private const array NAMES = [
        '7' => 'seven',
        '8' => 'eight',
        '9' => 'nine',
        '10' => 'ten',
        '11' => 'eleven',
        '12' => 'twelve',
        '13' => 'thirteen',
        '14' => 'fourteen',
        '1' => 'one',
        '2' => 'two',
        '3' => 'three',
        '4' => 'four',
        '5' => 'five',
        '6' => 'six',
    ];

    /** @var array<string, string> payload name => numeric-spelling JSON */
    private const array PAYLOADS = [
        'full' => '{"7":"north","8":"secret","9":"x","10":null}',
        'minimal' => '{"7":"north"}',
        'filledOptional' => '{"7":"north","10":3}',
        'unknownEnumCase' => '{"7":"south"}',
        'requiredMissing' => '{"9":"x"}',
        'undeclaredKey' => '{"7":"north","11":"x"}',
        'wrongType' => '{"7":"north","9":5}',
        'tooLong' => '{"7":"north","9":"xxxx"}',
        'nested' => '{"7":"north","12":{"1":5,"2":{"3":true},"4":"2024-01-02"},"13":[{"1":6,"2":{}}],"14":{"5":1,"6":{"5":2}}}',
        'nestedWrongType' => '{"7":"north","12":{"1":"x"}}',
        'nestedBooleanAsNumber' => '{"7":"north","12":{"1":1,"2":{"3":1}}}',
        'nestedRequiredMissing' => '{"7":"north","13":[{"2":{}}]}',
        'nestedObjectAsList' => '{"7":"north","12":{"1":1,"2":[1]}}',
        'recursiveWrongType' => '{"7":"north","14":{"6":{"6":{"5":"x"}}}}',
    ];

    protected function setUp(): void
    {
        $this->outputDirectory = __DIR__ . '/output-numeric-property-names';
        if (!is_dir($this->outputDirectory)) {
            mkdir($this->outputDirectory, 0o755, true);
        }
    }

    protected function tearDown(): void
    {
        $this->deleteRecursively($this->outputDirectory);
    }

    #[DataProvider('modes')]
    public function testNumericNamesReadAndWriteLikeWordNames(string $mode): void
    {
        $generationMode = GenerationMode::from($mode);
        $words = $this->report($generationMode, 'words');

        $this->assertSame(PayloadVerdict::Accepted->name, $words['nested']['verdict'], json_encode($words, JSON_PRETTY_PRINT) ?: '');
        // `nestedObjectAsList` is left out: symfony and yii3 accept a JSON list for an object
        // (README.support-matrix, "a JSON array for a `type: object` property"); the spellings still compare.
        foreach (['unknownEnumCase', 'requiredMissing', 'tooLong', 'nestedWrongType', 'nestedBooleanAsNumber', 'recursiveWrongType'] as $refused) {
            $this->assertSame(PayloadVerdict::Refused->name, $words[$refused]['verdict'], $refused);
        }
        foreach (['numeric', 'snake'] as $spelling) {
            if ($spelling === 'numeric' && self::laravelRenumbersIntegerRuleKeys($generationMode)) {
                // Laravel 11 merges the rules with `array_merge_recursive()`: the rules of `7` land on `0`,
                // `validated()` comes without the key, and the DTO cannot be built from it (README.laravel).
                // Pinned, so the day it passes this goes.
                // The key it lacks is read first: the "Undefined array key" warning is part of the same failure.
                set_error_handler(static fn(int $level, string $message): bool => str_starts_with($message, 'Undefined array key'), E_WARNING);
                try {
                    $verdict = $this->report($generationMode, $spelling)['minimal']['verdict'];
                } finally {
                    restore_error_handler();
                }
                $this->assertSame(PayloadVerdict::Crashed->name, $verdict);

                continue;
            }
            $this->assertSame(
                expected: $words,
                actual: self::renamed(report: $this->report($generationMode, $spelling), from: $spelling),
                message: $spelling,
            );
        }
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

    private static function laravelRenumbersIntegerRuleKeys(GenerationMode $mode): bool
    {
        $version = InstalledVersions::getVersion('illuminate/validation');

        // laravel-data is not on the list: since 5.0 it reads such a name on Laravel 11 as on 12.
        return $mode === GenerationMode::Laravel
            && $version !== null
            && version_compare($version, '12.0.0', '<');
    }

    /**
     * Every payload through the mode, and what the accepted ones are written back as.
     *
     * @return array<string, array<string, string|null>>
     */
    private function report(GenerationMode $mode, string $spelling): array
    {
        $namespace = $this->namespaceFor($mode, 'numeric-names-' . $spelling);
        $fqcn = $this->generate(spec: self::spec($spelling), namespace: $namespace, mode: $mode->value);
        if ($mode === GenerationMode::LaravelData) {
            LaravelDataContainer::boot();
        }

        $report = [];
        foreach (self::PAYLOADS as $name => $json) {
            $json = (string)preg_replace_callback(
                '/"(\d+)":/',
                static fn(array $match): string => '"' . self::spelled($match[1], $spelling) . '":',
                $json,
            );
            $outcome = $this->payloadOutcome($mode, $fqcn, $json, self::SYMFONY_REQUEST_PAYLOAD_CONTEXT);
            $entry = ['verdict' => $outcome->verdict->name, 'detail' => $outcome->verdict === PayloadVerdict::Crashed ? $outcome->detail : null];
            if ($outcome->verdict === PayloadVerdict::Accepted) {
                $entry += $this->writtenBack(mode: $mode, spelling: $spelling, namespace: $namespace, fqcn: $fqcn, json: $json, outcome: $outcome);
            }
            $report[$name] = $entry;
        }

        return $report;
    }

    /**
     * The response side of each mode, as an application writes the DTO: yii3 also through the copies
     * `withoutProperty()` / `withProvided()` make.
     *
     * @param class-string $fqcn
     * @return array<string, string|null>
     */
    private function writtenBack(GenerationMode $mode, string $spelling, string $namespace, string $fqcn, string $json, PayloadOutcome $outcome): array
    {
        try {
            return match ($mode) {
                GenerationMode::Runtime => ['written' => (new DtoNormalizer())->toJson($this->runtimeDto($fqcn, $json))],
                GenerationMode::Symfony => ['written' => $this->symfonySerializer($namespace)->serialize(
                    data: $this->symfonySerializer($namespace)->deserialize($json, $fqcn, 'json'),
                    format: 'json',
                )],
                GenerationMode::Laravel => ['written' => $outcome->encoded, 'array' => json_encode($outcome->dto?->toArray())],
                GenerationMode::LaravelData => ['written' => $outcome->encoded, 'array' => $this->laravelDataArray($fqcn, $json)],
                GenerationMode::Yii3 => $this->yii3WrittenBack($fqcn, $json, self::spelled('9', $spelling)),
            };
        } catch (Throwable $crash) {
            return ['written' => 'crashed: ' . $crash::class . ': ' . $crash->getMessage()];
        }
    }

    /**
     * @param class-string $fqcn
     */
    private function runtimeDto(string $fqcn, string $json): object
    {
        return (new DtoDeserializer())->deserialize(
            request: Request::create(
                uri: '/',
                method: 'POST',
                server: ['CONTENT_TYPE' => 'application/json'],
                content: $json,
            ),
            dtoClass: $fqcn,
        );
    }

    /**
     * @param class-string $fqcn
     */
    private function laravelDataArray(string $fqcn, string $json): string
    {
        $encoded = LaravelDataContainer::withRequest(
            json: $json,
            work: static fn(LaravelRequest $request): string => (string)json_encode($fqcn::from($request)->toArray()),
        );
        assert(is_string($encoded));

        return $encoded;
    }

    /**
     * @param class-string $fqcn
     * @return array<string, string|null>
     */
    private function yii3WrittenBack(string $fqcn, string $json, string $optional): array
    {
        $payload = json_decode($json, true);
        assert(is_array($payload));
        $dto = (new Yii3Container())->hydrate($fqcn, $payload);

        return [
            'written' => json_encode($dto),
            'validationPayload' => json_encode($dto->toOpenApiValidationPayload()),
            'withoutOptional' => json_encode($dto->withoutProperty($optional)),
            'withProvidedOptional' => json_encode($dto->withProvided($optional)),
        ];
    }

    private function symfonySerializer(string $namespace): Serializer
    {
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());
        $omitUnsetFields = ReadmeRecipe::load(
            readme: 'README.symfony.md',
            heading: '## Absent optional fields in the response',
            className: 'OmitUnsetFieldsNormalizer',
        );

        return new Serializer(
            normalizers: [
                new $omitUnsetFields($namespace . '\\'),
                new BackedEnumNormalizer(),
                new DateTimeNormalizer(),
                new ObjectNormalizer(
                    classMetadataFactory: $classMetadataFactory,
                    nameConverter: new MetadataAwareNameConverter($classMetadataFactory),
                    propertyAccessor: null,
                    propertyTypeExtractor: new PropertyInfoExtractor([], [new PhpDocExtractor(), new ReflectionExtractor()]),
                ),
                new ArrayDenormalizer(),
            ],
            encoders: [new JsonEncoder()],
        );
    }

    /**
     * @return array<string, mixed>
     */
    private static function spec(string $spelling): array
    {
        $name = static fn(string $number): string => self::spelled($number, $spelling);

        return [
            'openapi' => '3.0.3',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => [],
            'components' => [
                'schemas' => [
                    'Probe' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'required' => [$name('7')],
                        'properties' => [
                            $name('7') => ['type' => 'string', 'enum' => ['north', 'east']],
                            $name('8') => ['type' => 'string', 'writeOnly' => true],
                            $name('9') => ['type' => 'string', 'maxLength' => 3],
                            $name('10') => ['type' => 'integer', 'nullable' => true],
                            $name('12') => ['$ref' => '#/components/schemas/Inner'],
                            $name('13') => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Inner']],
                            $name('14') => ['$ref' => '#/components/schemas/Node'],
                        ],
                    ],
                    'Inner' => [
                        'type' => 'object',
                        'required' => [$name('1')],
                        'properties' => [
                            $name('1') => ['type' => 'integer'],
                            $name('2') => ['type' => 'object', 'properties' => [$name('3') => ['type' => 'boolean']]],
                            $name('4') => ['type' => 'string', 'format' => 'date'],
                        ],
                    ],
                    'Node' => [
                        'type' => 'object',
                        'properties' => [
                            $name('5') => ['type' => 'integer'],
                            $name('6') => ['$ref' => '#/components/schemas/Node'],
                        ],
                    ],
                ],
            ],
        ];
    }

    /**
     * One property name in a spelling: the number itself, its word, or a snake_case wire name whose PHP
     * name differs from it.
     */
    private static function spelled(string $number, string $spelling): string
    {
        return match ($spelling) {
            'numeric' => $number,
            'words' => self::NAMES[$number],
            'snake' => 'shade_' . self::NAMES[$number],
        };
    }

    /**
     * A report with its quoted names spelled as words, to compare with the word spelling's own.
     *
     * @param array<string, array<string, string|null>> $report
     * @return array<string, array<string, string|null>>
     */
    private static function renamed(array $report, string $from): array
    {
        $search = [];
        $replace = [];
        foreach (array_keys(self::NAMES) as $number) {
            $search[] = '"' . self::spelled((string)$number, $from) . '"';
            $replace[] = '"' . self::NAMES[$number] . '"';
        }

        return array_map(
            callback: static fn(array $entry): array => array_map(
                callback: static fn(?string $value): ?string => $value === null ? null : str_replace($search, $replace, $value),
                array: $entry,
            ),
            array: $report,
        );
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
