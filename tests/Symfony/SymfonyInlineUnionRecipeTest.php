<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Symfony;

use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Tests\Recipe\ReadmeRecipe;
use PHPUnit\Framework\TestCase;
use Symfony\Component\PropertyInfo\Extractor\PhpDocExtractor;
use Symfony\Component\PropertyInfo\Extractor\ReflectionExtractor;
use Symfony\Component\PropertyInfo\PropertyInfoExtractor;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Exception\PartialDenormalizationException;
use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactory;
use Symfony\Component\Serializer\Mapping\Loader\AttributeLoader;
use Symfony\Component\Serializer\NameConverter\MetadataAwareNameConverter;
use Symfony\Component\Serializer\Normalizer\ArrayDenormalizer;
use Symfony\Component\Serializer\Normalizer\BackedEnumNormalizer;
use Symfony\Component\Serializer\Normalizer\DateTimeNormalizer;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;
use Symfony\Component\Validator\Validation;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * README.symfony's `UnionMemberDenormalizer` ("An inline union without a discriminator"), read out of
 * the README and driven through the real serializer as `#[MapRequestPayload]` runs it — errors collected.
 * The serializer tries `Zebra|Ant` as `Ant` first (class names sorted) and, without the recipe, refuses a
 * payload only `Zebra` takes; with it the payload is built as `Zebra`, and one neither takes is refused.
 */
final class SymfonyInlineUnionRecipeTest extends TestCase
{
    private const string NAMESPACE = 'SymfonyInlineUnionRecipe';

    private string $outputDirectory;

    protected function setUp(): void
    {
        $this->outputDirectory = __DIR__ . '/output-inline-union-recipe';
        if (!class_exists(self::NAMESPACE . '\Pen')) {
            $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];
            (new GenerateDtoCommand())->generateFromArray(
                openApi: [
                    'openapi' => '3.1.0',
                    'info' => ['title' => 'T', 'version' => '1.0.0'],
                    'components' => ['schemas' => [
                        'Zebra' => ['type' => 'object', 'required' => ['stripe'], 'properties' => ['stripe' => ['type' => 'integer']]],
                        'Ant' => ['type' => 'object', 'required' => ['leg'], 'properties' => ['leg' => ['type' => 'integer']]],
                        'Pen' => ['type' => 'object', 'required' => ['pet'], 'properties' => ['pet' => ['oneOf' => [$ref('Zebra'), $ref('Ant')]]]],
                    ]],
                ],
                outputDirectory: $this->outputDirectory,
                namespace: self::NAMESPACE,
                mode: 'symfony',
            );
            foreach (['Zebra', 'Ant', 'Pen'] as $class) {
                require_once $this->outputDirectory . '/' . $class . '.php';
            }
        }
    }

    protected function tearDown(): void
    {
        foreach (glob($this->outputDirectory . '/*.php') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->outputDirectory);
    }

    public function testTheRecipeTriesTheNextMemberWhereTheStockSerializerGivesUp(): void
    {
        $validator = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator();

        $this->assertNull($this->petClass(serializer: $this->serializer(null), json: '{"pet":{"stripe":1}}'), 'the stock serializer stops at Ant');

        $recipe = $this->serializer($validator);
        $this->assertSame(self::NAMESPACE . '\Zebra', $this->petClass(serializer: $recipe, json: '{"pet":{"stripe":1}}'));
        $this->assertSame(self::NAMESPACE . '\Ant', $this->petClass(serializer: $recipe, json: '{"pet":{"leg":2}}'));
        $this->assertNull($this->petClass(serializer: $recipe, json: '{"pet":{"nose":3}}'), 'a payload no member takes');
    }

    /**
     * The class the payload's `pet` is built as, or null when the serializer refuses the payload.
     */
    private function petClass(Serializer $serializer, string $json): ?string
    {
        try {
            $pen = $serializer->deserialize($json, self::NAMESPACE . '\Pen', 'json', [DenormalizerInterface::COLLECT_DENORMALIZATION_ERRORS => true]);
        } catch (PartialDenormalizationException) {
            return null;
        }
        $this->assertIsObject($pen);
        $this->assertCount(0, Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator()->validate($pen));

        return $pen->getPet()::class;
    }

    private function serializer(?ValidatorInterface $validator): Serializer
    {
        $recipe = [];
        if ($validator !== null) {
            $class = ReadmeRecipe::load(
                readme: 'README.symfony.md',
                heading: '## An inline union without a discriminator',
                className: 'UnionMemberDenormalizer',
            );
            $recipe[] = new $class($validator, [self::NAMESPACE . '\Zebra', self::NAMESPACE . '\Ant']);
        }
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());

        return new Serializer(
            normalizers: [
                ...$recipe,
                new BackedEnumNormalizer(),
                new DateTimeNormalizer(),
                new ObjectNormalizer(
                    classMetadataFactory: $classMetadataFactory,
                    nameConverter: new MetadataAwareNameConverter($classMetadataFactory),
                    propertyTypeExtractor: new PropertyInfoExtractor([], [new PhpDocExtractor(), new ReflectionExtractor()]),
                ),
                new ArrayDenormalizer(),
            ],
            encoders: [new JsonEncoder()],
        );
    }
}
