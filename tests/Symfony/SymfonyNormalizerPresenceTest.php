<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Symfony;

use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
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
use Symfony\Component\Serializer\Normalizer\GetSetMethodNormalizer;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Normalizer\PropertyNormalizer;
use Symfony\Component\Serializer\Serializer;
use Symfony\Component\Validator\Validation;

/**
 * Whether an optional field was provided must not depend on HOW the serializer filled the DTO.
 *
 * `ObjectNormalizer` and `GetSetMethodNormalizer` write an optional field through its setter, which also
 * records the presence. `PropertyNormalizer` writes the private property by reflection and never calls
 * the setter: the field read as absent, `toOpenApiValidationPayload()` left it out, and the generated
 * OpenAPI check (`not` here, which no Symfony constraint covers) passed every value.
 */
final class SymfonyNormalizerPresenceTest extends TestCase
{
    private const string NAMESPACE = 'NormalizerPresence';

    private static string $outputDirectory = '';

    public static function setUpBeforeClass(): void
    {
        self::$outputDirectory = __DIR__ . '/output-normalizer-presence';
        if (!is_dir(self::$outputDirectory)) {
            mkdir(self::$outputDirectory, 0o755, true);
        }
        (new GenerateDtoCommand())->generateFromArray(
            openApi: self::spec(),
            outputDirectory: self::$outputDirectory,
            namespace: self::NAMESPACE,
            mode: 'symfony',
        );
        $directory = self::$outputDirectory;
        spl_autoload_register(static function (string $class) use ($directory): void {
            if (!str_starts_with($class, self::NAMESPACE . '\\')) {
                return;
            }
            $file = $directory . '/' . substr($class, strlen(self::NAMESPACE) + 1) . '.php';
            if (is_file($file)) {
                require_once $file;
            }
        });
    }

    public static function tearDownAfterClass(): void
    {
        foreach (scandir(self::$outputDirectory) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                unlink(self::$outputDirectory . '/' . $entry);
            }
        }
        rmdir(self::$outputDirectory);
    }

    #[DataProvider('normalizerProvider')]
    public function testAProvidedFieldIsProvided(string $normalizer): void
    {
        $widget = $this->deserialize(normalizer: $normalizer, json: '{"name":"cog","size":2,"tint":"blue","since":"2025-02-03"}');

        $this->assertTrue($widget->isSizeProvided());
        $this->assertTrue($widget->isTintProvided());
        $this->assertTrue($widget->isSinceProvided());
        $this->assertSame('2025-02-03', $widget->getSince()->format('Y-m-d'));
        $this->assertSame(2, $widget->getSize());
        $this->assertSame('blue', $widget->getTint());
        $this->assertSame(['name', 'size', 'tint', 'since'], array_keys($widget->toOpenApiValidationPayload()));
        $this->assertSame([], $this->violations($widget));
    }

    #[DataProvider('normalizerProvider')]
    public function testAnAbsentFieldIsAbsent(string $normalizer): void
    {
        $widget = $this->deserialize(normalizer: $normalizer, json: '{"name":"cog"}');

        $this->assertFalse($widget->isSizeProvided());
        $this->assertFalse($widget->isTintProvided());
        $this->assertFalse($widget->isSinceProvided());
        $this->assertNull($widget->getSize());
        $this->assertSame('red', $widget->getTint());
        $this->assertSame(['name' => 'cog'], $widget->toOpenApiValidationPayload());
        $this->assertSame([], $this->violations($widget));
    }

    #[DataProvider('normalizerProvider')]
    public function testAValueTheSchemaRefusesIsRefused(string $normalizer): void
    {
        $this->assertSame(['size'], $this->violations($this->deserialize(normalizer: $normalizer, json: '{"name":"cog","size":13}')));
        $this->assertSame(['tint'], $this->violations($this->deserialize(normalizer: $normalizer, json: '{"name":"cog","tint":"black"}')));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function normalizerProvider(): array
    {
        return [
            'ObjectNormalizer' => ['object'],
            'PropertyNormalizer' => ['property'],
            'GetSetMethodNormalizer' => ['getSet'],
        ];
    }

    /**
     * A nullable field's null is a value: provided, and accepted.
     */
    public function testANullableNullIsProvidedThroughTheSetter(): void
    {
        $widget = $this->deserialize(normalizer: 'object', json: '{"name":"cog","tint":null}');

        $this->assertTrue($widget->isTintProvided());
        $this->assertNull($widget->getTint());
        $this->assertSame(['name' => 'cog', 'tint' => null], $widget->toOpenApiValidationPayload());
    }

    /**
     * @return \NormalizerPresence\Widget
     */
    private function deserialize(string $normalizer, string $json): object
    {
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());
        $nameConverter = new MetadataAwareNameConverter($classMetadataFactory);
        $extractor = new ReflectionExtractor();
        $typeExtractor = new PropertyInfoExtractor(typeExtractors: [new PhpDocExtractor(), $extractor]);
        $objectNormalizer = match ($normalizer) {
            'object' => new ObjectNormalizer(
                classMetadataFactory: $classMetadataFactory,
                nameConverter: $nameConverter,
                propertyTypeExtractor: $typeExtractor,
            ),
            'property' => new PropertyNormalizer(
                classMetadataFactory: $classMetadataFactory,
                nameConverter: $nameConverter,
                propertyTypeExtractor: $typeExtractor,
            ),
            'getSet' => new GetSetMethodNormalizer(
                classMetadataFactory: $classMetadataFactory,
                nameConverter: $nameConverter,
                propertyTypeExtractor: $typeExtractor,
            ),
            default => self::fail('Unknown normalizer ' . $normalizer),
        };
        $serializer = new Serializer(
            normalizers: [new BackedEnumNormalizer(), new DateTimeNormalizer(), new ArrayDenormalizer(), $objectNormalizer],
            encoders: [new JsonEncoder()],
        );
        $widget = $serializer->deserialize($json, self::NAMESPACE . '\Widget', 'json');
        $this->assertInstanceOf(self::NAMESPACE . '\Widget', $widget);

        return $widget;
    }

    /**
     * The property paths the validator reports, in order.
     *
     * @return list<string>
     */
    private function violations(object $widget): array
    {
        $validator = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator();
        $paths = [];
        foreach ($validator->validate($widget) as $violation) {
            $paths[] = $violation->getPropertyPath();
        }

        return $paths;
    }

    /**
     * @return array<string, mixed>
     */
    private static function spec(): array
    {
        return [
            'openapi' => '3.0.3',
            'info' => ['title' => 'Widgets', 'version' => '1.0.0'],
            'paths' => [],
            'components' => ['schemas' => [
                'Widget' => [
                    'type' => 'object',
                    'required' => ['name'],
                    'properties' => [
                        'name' => ['type' => 'string'],
                        // `not` is checked by the generated OpenAPI interpreter alone.
                        'size' => ['type' => 'integer', 'not' => ['enum' => [13]]],
                        'tint' => ['type' => 'string', 'nullable' => true, 'default' => 'red', 'not' => ['enum' => ['black']]],
                        'since' => ['type' => 'string', 'format' => 'date', 'default' => '2024-01-01'],
                    ],
                ],
            ]],
        ];
    }
}
