<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Parity;

use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Command\Schema\ReservedMemberNames;
use OpenapiPhpDtoGenerator\Service\DtoNormalizer;
use OpenapiPhpDtoGenerator\Tests\GenerationMode;
use OpenapiPhpDtoGenerator\Tests\LaravelData\LaravelDataContainer;
use OpenapiPhpDtoGenerator\Tests\Yii3\Yii3Container;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Symfony\Component\PropertyInfo\Extractor\PhpDocExtractor;
use Symfony\Component\PropertyInfo\Extractor\ReflectionExtractor;
use Symfony\Component\PropertyInfo\PropertyInfoExtractor;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactory;
use Symfony\Component\Serializer\Mapping\Loader\AttributeLoader;
use Symfony\Component\Serializer\NameConverter\MetadataAwareNameConverter;
use Symfony\Component\Serializer\Normalizer\DateTimeNormalizer;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;

/**
 * A property spelled like a member the generated class declares for itself. `constraints` gave runtime
 * the getter `getConstraints()` beside the class's own static `getConstraints()`; `openApiListsAreArrays`
 * gave every framework mode a property beside the interpreter's static flag of that name; a Laravel
 * `stampAsDateTime` beside a date `stamp` a second `getStampAsDateTime()`: "Cannot redeclare", and the file
 * did not even parse.
 *
 * Every name of `ReservedMemberNames` for the mode is a property here — the members, PHP's own methods
 * and the names whose accessor is one of the methods — so a name added to the inventory is tested
 * with it. Each file must lint, and the class must take its wire keys through the mode's real
 * framework: bound, refused by `minLength`, written back under the document's names.
 */
final class ReservedMemberNameParityTest extends TestCase
{
    use RunsPayloadsThroughModes;

    private const string DATE_TIME = '2024-01-02T03:04:05+00:00';

    protected function setUp(): void
    {
        $this->outputDirectory = __DIR__ . '/output-reserved-member-names';
        if (!is_dir($this->outputDirectory)) {
            mkdir($this->outputDirectory, 0o755, true);
        }
    }

    protected function tearDown(): void
    {
        $this->deleteRecursively($this->outputDirectory);
    }

    #[DataProvider('modes')]
    public function testPropertiesNamedLikeGeneratedMembersBindValidateAndSerialize(string $mode): void
    {
        $generationMode = GenerationMode::from($mode);
        $names = self::reservedPropertyNames($mode);
        $spec = self::spec($names);

        $warnings = $this->generateLintAndLoad(spec: $spec, mode: $generationMode, suffix: '');
        $this->assertContains(self::expectedWarning($generationMode), self::warningSubjects($warnings));

        $namespace = $this->namespaceFor($generationMode, 'reserved-member-names');
        $fqcn = $this->generate(spec: $spec, namespace: $namespace, mode: $mode);
        if ($generationMode === GenerationMode::LaravelData) {
            LaravelDataContainer::boot();
        }
        $this->assertAccessorShapedMethodsAreInventoried(mode: $mode, fqcn: $fqcn);

        $payload = ['constraints' => 'x', 'stamp' => self::DATE_TIME];
        foreach ($names as $name) {
            $payload[$name] ??= 'v-' . $name;
        }
        $json = (string)json_encode($payload);

        $accepted = $this->payloadOutcome($generationMode, $fqcn, $json, self::SYMFONY_REQUEST_PAYLOAD_CONTEXT);
        $this->assertSame(PayloadVerdict::Accepted, $accepted->verdict, $accepted->detail);
        foreach (['{"constraints":""}', '{"stamp":"' . self::DATE_TIME . '"}'] as $refused) {
            $outcome = $this->payloadOutcome($generationMode, $fqcn, $refused, self::SYMFONY_REQUEST_PAYLOAD_CONTEXT);
            $this->assertSame(PayloadVerdict::Refused, $outcome->verdict, $refused . ': ' . $outcome->detail);
        }
        if ($generationMode === GenerationMode::Laravel) {
            $formRequest = $this->laravelFormRequestOutcome($fqcn . 'FormRequest', $json);
            $this->assertSame(PayloadVerdict::Accepted, $formRequest->verdict, $formRequest->detail);
            $tooShort = $this->laravelFormRequestOutcome($fqcn . 'FormRequest', '{"constraints":""}');
            $this->assertSame(PayloadVerdict::Refused, $tooShort->verdict, $tooShort->detail);
        }

        $written = json_decode($this->writtenBack(mode: $generationMode, fqcn: $fqcn, json: $json, outcome: $accepted), true);
        $this->assertIsArray($written);
        foreach ($payload as $name => $value) {
            $this->assertArrayHasKey($name, $written, $name);
            if ($name !== 'stamp') {
                $this->assertSame($value, $written[$name], $name);
            }
        }
    }

    /**
     * PHP method names ignore case, so `propertyvalue` gives `getPropertyvalue()`, the very method yii3's
     * `DataSetInterface::getPropertyValue()` declares. Every reserved name lower-cased, alone in its class
     * (beside its camelCase spelling the property itself would be renumbered first), must still compile
     * and load.
     */
    #[DataProvider('modes')]
    public function testLowerCasedNamesOfGeneratedMembersLoad(string $mode): void
    {
        $names = array_values(array_unique(array_map(strtolower(...), self::reservedPropertyNames($mode))));
        $this->generateLintAndLoad(spec: self::spec($names), mode: GenerationMode::from($mode), suffix: 'Lower');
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
     * Generates the spec and lints and loads every class in a process of its own: a class PHP refuses to
     * compile or to link with its traits ("Cannot redeclare") is a fatal no test survives.
     *
     * @param array<string, mixed> $spec
     * @return array<int, string> the generation's warnings
     */
    private function generateLintAndLoad(array $spec, GenerationMode $mode, string $suffix): array
    {
        $lintDirectory = $this->outputDirectory . '/lint-' . $mode->value . $suffix;
        $lintNamespace = 'ReservedLint' . $suffix . $mode->tag();
        $generator = (new GenerateDtoCommand())->withWireValidation();
        $generator->generateFromArray($spec, $lintDirectory, $lintNamespace, $mode->value);
        foreach (glob($lintDirectory . '/*.php') ?: [] as $file) {
            $output = [];
            exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($file) . ' 2>&1', $output, $exitCode);
            $this->assertSame(0, $exitCode, implode("\n", $output));
        }
        $output = [];
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/fixtures/load-generated-classes.php') . ' ' . escapeshellarg($lintDirectory) . ' ' . escapeshellarg($lintNamespace) . ' 2>&1', $output, $exitCode);
        $this->assertSame(0, $exitCode, implode("\n", $output));

        return $generator->getGenerationWarnings();
    }

    /**
     * Every name the inventory holds for the mode, and the property names whose accessor is one of its
     * methods (`constraints` for `getConstraints`), spelled as the method spells them.
     *
     * @return list<string>
     */
    private static function reservedPropertyNames(string $mode): array
    {
        $names = ['constraints', 'stamp', 'stampAsDateTime'];
        foreach ([...ReservedMemberNames::METHODS[$mode], ...ReservedMemberNames::MAGIC_METHODS, ...ReservedMemberNames::PROPERTIES[$mode]] as $name) {
            $names[] = $name;
        }
        foreach (ReservedMemberNames::METHODS[$mode] as $method) {
            foreach (ReservedMemberNames::ACCESSORS[$mode] as $accessor) {
                [$prefix, $suffix] = explode('%s', $accessor);
                $length = strlen($method) - strlen($prefix) - strlen($suffix);
                if ($length > 0 && str_starts_with($method, $prefix) && str_ends_with($method, $suffix)) {
                    $names[] = lcfirst(substr($method, strlen($prefix), $length));
                }
            }
        }

        return array_values(array_unique($names));
    }

    /**
     * The class of the request body, every name a string but `constraints` (required, `minLength: 1`)
     * and `stamp` (a date-time).
     *
     * @param list<string> $names
     * @return array<string, mixed>
     */
    private static function spec(array $names): array
    {
        $properties = [];
        foreach ($names as $name) {
            $properties[$name] = ['type' => 'string'];
        }
        $properties['constraints'] = ['type' => 'string', 'minLength' => 1];
        $properties['stamp'] = ['type' => 'string', 'format' => 'date-time'];
        // A list of objects and a free-form object: the interpreter and its static flags come with them.
        $properties['shelf'] = ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['hue' => ['type' => 'string']]]];
        $properties['loose'] = ['type' => 'object'];
        $body = ['content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Probe']]], 'required' => true];

        return [
            'openapi' => '3.0.3',
            'info' => ['title' => 'Reserved', 'version' => '1.0.0'],
            'paths' => ['/api/test/frames' => ['post' => [
                'operationId' => 'createFrame',
                'requestBody' => $body,
                'responses' => ['200' => ['description' => 'ok']],
            ]]],
            'components' => ['schemas' => ['Probe' => ['type' => 'object', 'required' => ['constraints'], 'properties' => $properties]]],
        ];
    }

    /** The rename each mode must report: the accessor the property is read through. */
    private static function expectedWarning(GenerationMode $mode): string
    {
        return match ($mode) {
            GenerationMode::Runtime => 'Probe: "constraints" getConstraints2()',
            GenerationMode::Symfony => 'Probe: "openApiListsAreArrays" getOpenApiListsAreArrays2()',
            GenerationMode::Laravel => 'Probe: "stampAsDateTime" getStampAsDateTime2()',
            GenerationMode::LaravelData => 'Probe: "openApiListsAreArrays" $openApiListsAreArrays2',
            GenerationMode::Yii3 => 'Probe: "data" getDataValue()',
        };
    }

    /**
     * Each warning reduced to its class, the property's wire name and the accessor it names.
     *
     * @param array<int, string> $warnings
     * @return list<string>
     */
    private static function warningSubjects(array $warnings): array
    {
        $subjects = [];
        foreach ($warnings as $warning) {
            if (preg_match('/^(\w+): (?:the getter of )?property ("[^"]+") is generated as (?:\$\w+, read through )?(\S+?)[:.]? /', $warning, $match) === 1) {
                $subjects[] = $match[1] . ': ' . $match[2] . ' ' . $match[3];
            }
        }

        return $subjects;
    }

    /**
     * A method of the class spelled like an accessor of one of the mode's patterns is either a property's
     * accessor — the class has the property — or a member the inventory lists: a template, a trait or
     * a framework base class that gains one is caught here before a document's property meets it. So is
     * a static property the inventory misses.
     *
     * @param class-string $fqcn
     */
    private function assertAccessorShapedMethodsAreInventoried(string $mode, string $fqcn): void
    {
        $class = new ReflectionClass($fqcn);
        $properties = [];
        $inventoried = array_flip(array_map('strtolower', ReservedMemberNames::PROPERTIES[$mode]));
        foreach ($class->getProperties() as $property) {
            $properties[strtolower($property->getName())] = true;
            // No document property is static: every static one is the class's own, and must be listed.
            if ($property->isStatic()) {
                $this->assertArrayHasKey(
                    strtolower($property->getName()),
                    $inventoried,
                    sprintf('%s::$%s is not in ReservedMemberNames::PROPERTIES[%s]', $fqcn, $property->getName(), $mode),
                );
            }
        }
        $listed = array_flip(array_map('strtolower', ReservedMemberNames::METHODS[$mode]));
        foreach ($class->getMethods() as $method) {
            $name = $method->getName();
            $stems = ReservedMemberNames::propertiesWhoseAccessorIs(mode: $mode, method: $name);
            if ($stems === [] || array_key_exists(strtolower($name), $listed)) {
                continue;
            }
            $owned = false;
            foreach ($stems as $stem) {
                // yii3 keeps the property and suffixes its getter (`data` is read through `getDataValue()`).
                while (!$owned && $stem !== '') {
                    $owned = array_key_exists($stem, $properties);
                    $stem = $mode === GenerateDtoCommand::ATTRIBUTE_MODE_YII3 && str_ends_with($stem, 'value') ? substr($stem, 0, -5) : '';
                }
            }
            $this->assertTrue($owned, sprintf('%s::%s() is shaped like an accessor and is not in ReservedMemberNames::METHODS[%s]', $fqcn, $name, $mode));
        }
    }

    /**
     * The accepted payload written back as an application writes the DTO.
     *
     * @param class-string $fqcn
     */
    private function writtenBack(GenerationMode $mode, string $fqcn, string $json, PayloadOutcome $outcome): string
    {
        return match ($mode) {
            GenerationMode::Runtime => (new DtoNormalizer())->toJson($outcome->dto ?? $this->fail('no DTO')),
            GenerationMode::Symfony => self::symfonySerializer()->serialize($outcome->dto, 'json'),
            GenerationMode::Laravel, GenerationMode::LaravelData => (string)$outcome->encoded,
            GenerationMode::Yii3 => (string)json_encode((new Yii3Container())->hydrate($fqcn, (array)json_decode($json, true))),
        };
    }

    private static function symfonySerializer(): Serializer
    {
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());

        return new Serializer(
            normalizers: [
                new DateTimeNormalizer(),
                new ObjectNormalizer(
                    classMetadataFactory: $classMetadataFactory,
                    nameConverter: new MetadataAwareNameConverter($classMetadataFactory),
                    propertyTypeExtractor: new PropertyInfoExtractor([], [new PhpDocExtractor(), new ReflectionExtractor()]),
                ),
            ],
            encoders: [new JsonEncoder()],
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
