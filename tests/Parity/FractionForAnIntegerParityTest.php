<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Parity;

use ErrorException;
use OpenapiPhpDtoGenerator\Tests\Fuzz\SoakHarness;
use OpenapiPhpDtoGenerator\Tests\GenerationMode;
use OpenapiPhpDtoGenerator\Tests\LaravelData\LaravelDataContainer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A fraction where the schema asks for an integer — `{"f": 2.5}` for `type: integer`, for an integer in a
 * union (`string|int`, `bool|int`), nested, in a list, in a map, for the discriminator of a union below
 * the body — is refused in every mode, with no deprecation or notice on the way: the test runs under
 * `error_reporting(E_ALL)` and a handler that turns any of them into a failure.
 *
 * Two raised one. laravel-data 4.24 resolves the union below the body while it builds its rules, before
 * any generated check, and its `DataMorphClassResolver` cut the `2.5` tag to an `int` — a `TypeError`
 * under such a handler; the class holding the union now refuses that tag in `prepareForPipeline()`
 * (5.4.0). Symfony's serializer, collecting its errors, refuses the fraction and still hands it to the
 * constructor, where PHP cuts it with a deprecation: no generated code runs in between, so symfony is
 * driven through the recipe (`validateOpenApiBody()`, as is yii3) and the serializer alone is pinned
 * as the row README.symfony documents.
 */
final class FractionForAnIntegerParityTest extends TestCase
{
    use RunsPayloadsThroughModes;

    /** @var array<string, array{string, PayloadVerdict}> */
    private const array PAYLOADS = [
        'integers' => ['{"f":1,"u":2,"b":3,"n":{"g":4},"l":[5],"m":{"k":6},"p":{"kind":"circle","r":1}}', PayloadVerdict::Accepted],
        'a string and a boolean' => ['{"f":1,"u":"s","b":true,"n":{"g":4},"l":[5],"m":{"k":6},"p":{"kind":"circle","r":1}}', PayloadVerdict::Accepted],
        'a fraction for an integer' => ['{"f":2.5,"u":2,"b":3,"n":{"g":4},"l":[5],"m":{"k":6},"p":{"kind":"circle","r":1}}', PayloadVerdict::Refused],
        'a fraction for a string or an integer' => ['{"f":1,"u":2.5,"b":3,"n":{"g":4},"l":[5],"m":{"k":6},"p":{"kind":"circle","r":1}}', PayloadVerdict::Refused],
        'a fraction for a boolean or an integer' => ['{"f":1,"u":2,"b":2.5,"n":{"g":4},"l":[5],"m":{"k":6},"p":{"kind":"circle","r":1}}', PayloadVerdict::Refused],
        'a fraction for a nested integer' => ['{"f":1,"u":2,"b":3,"n":{"g":2.5},"l":[5],"m":{"k":6},"p":{"kind":"circle","r":1}}', PayloadVerdict::Refused],
        'a fraction for an integer item' => ['{"f":1,"u":2,"b":3,"n":{"g":4},"l":[2.5],"m":{"k":6},"p":{"kind":"circle","r":1}}', PayloadVerdict::Refused],
        'a fraction for an integer value of a map' => ['{"f":1,"u":2,"b":3,"n":{"g":4},"l":[5],"m":{"k":2.5},"p":{"kind":"circle","r":1}}', PayloadVerdict::Refused],
        'a fraction for a tag' => ['{"f":1,"u":2,"b":3,"n":{"g":4},"l":[5],"m":{"k":6},"p":{"kind":2.5,"r":1}}', PayloadVerdict::Refused],
        'a boolean for a tag' => ['{"f":1,"u":2,"b":3,"n":{"g":4},"l":[5],"m":{"k":6},"p":{"kind":true,"r":1}}', PayloadVerdict::Refused],
        'a whole fraction for a tag' => ['{"f":1,"u":2,"b":3,"n":{"g":4},"l":[5],"m":{"k":6},"p":{"kind":2.0,"r":1}}', PayloadVerdict::Refused],
        'a fraction for a radius' => ['{"f":1,"u":2,"b":3,"n":{"g":4},"l":[5],"m":{"k":6},"p":{"kind":"circle","r":2.5}}', PayloadVerdict::Refused],
    ];

    protected function setUp(): void
    {
        $this->outputDirectory = __DIR__ . '/output-fraction-for-an-integer';
        if (!is_dir($this->outputDirectory)) {
            mkdir($this->outputDirectory, 0o755, true);
        }
    }

    protected function tearDown(): void
    {
        SoakHarness::deleteRecursively($this->outputDirectory);
    }

    #[DataProvider('modes')]
    public function testAFractionIsRefusedWithoutANotice(string $mode): void
    {
        $generationMode = GenerationMode::from($mode);
        $namespace = $this->namespaceFor($generationMode, 'fraction-for-an-integer');
        $this->generate(spec: self::spec(), namespace: $namespace, mode: $mode);
        if ($generationMode === GenerationMode::LaravelData) {
            LaravelDataContainer::boot();
        }
        $class = $namespace . '\Box';

        $verdicts = [];
        $expected = [];
        set_error_handler(static function (int $level, string $message, string $file, int $line): never {
            throw new ErrorException($message, 0, $level, $file, $line);
        });
        $reporting = error_reporting(E_ALL);
        try {
            foreach (self::PAYLOADS as $name => [$json, $verdict]) {
                $verdicts[$name] = $this->verdict(mode: $generationMode, class: $class, json: $json);
                $expected[$name] = $verdict->name;
            }
        } finally {
            error_reporting($reporting);
            restore_error_handler();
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
     * laravel-data refuses a fractional tag before its own pipeline reads it (`prepareForPipeline()`), and the
     * refusal names every other error of the payload beside it, as `withValidator()` does for any other tag:
     * up to 5.4.0 it named the tag alone. A payload whose only error is the tag names the tag alone.
     */
    public function testLaravelDataNamesEveryErrorBesideAFractionalTag(): void
    {
        $namespace = $this->namespaceFor(GenerationMode::LaravelData, 'fraction-for-an-integer');
        $this->generate(spec: self::spec(), namespace: $namespace, mode: GenerationMode::LaravelData->value);
        LaravelDataContainer::boot();

        set_error_handler(static function (int $level, string $message, string $file, int $line): never {
            throw new ErrorException($message, 0, $level, $file, $line);
        });
        $reporting = error_reporting(E_ALL);
        try {
            $both = $this->payloadOutcome(
                mode: GenerationMode::LaravelData,
                fqcn: $namespace . '\Box',
                json: '{"f":2.5,"u":2,"b":3,"n":{"g":"s"},"l":[5],"m":{"k":6},"p":{"kind":2.5,"r":1}}',
            );
            $tagAlone = $this->payloadOutcome(
                mode: GenerationMode::LaravelData,
                fqcn: $namespace . '\Box',
                json: '{"f":1,"u":2,"b":3,"n":{"g":4},"l":[5],"m":{"k":6},"p":{"kind":2.5,"r":1}}',
            );
        } finally {
            error_reporting($reporting);
            restore_error_handler();
        }

        $this->assertSame(PayloadVerdict::Refused, $both->verdict, $both->detail);
        $errors = json_decode($both->detail, true);
        $this->assertIsArray($errors, $both->detail);
        $this->assertEqualsCanonicalizing(['p.kind', 'f', 'n.g'], array_keys($errors), $both->detail);
        $this->assertSame(PayloadVerdict::Refused, $tagAlone->verdict, $tagAlone->detail);
        $tagErrors = json_decode($tagAlone->detail, true);
        $this->assertIsArray($tagErrors, $tagAlone->detail);
        $this->assertSame(['p.kind'], array_keys($tagErrors), $tagAlone->detail);
    }

    /**
     * The row README.symfony documents: without the recipe the serializer refuses the fraction, and on the
     * way hands it to the constructor anyway, where PHP cuts it to an `int` with a deprecation.
     */
    public function testSymfonysSerializerAloneCutsTheFractionWithADeprecation(): void
    {
        $namespace = $this->namespaceFor(GenerationMode::Symfony, 'fraction-for-an-integer-serializer');
        $this->generate(spec: self::spec(), namespace: $namespace, mode: GenerationMode::Symfony->value);
        $json = '{"f":2.5,"u":2,"b":3,"n":{"g":4},"l":[5],"m":{"k":6},"p":{"kind":"circle","r":1}}';

        $deprecations = [];
        set_error_handler(static function (int $level, string $message) use (&$deprecations): bool {
            $deprecations[] = $message;

            return true;
        }, E_DEPRECATED);
        try {
            $outcome = $this->payloadOutcome(GenerationMode::Symfony, $namespace . '\Box', $json, self::SYMFONY_REQUEST_PAYLOAD_CONTEXT);
        } finally {
            restore_error_handler();
        }

        $this->assertSame(PayloadVerdict::Refused, $outcome->verdict, $outcome->detail);
        $this->assertSame(['Implicit conversion from float 2.5 to int loses precision'], $deprecations);
    }

    private function verdict(GenerationMode $mode, string $class, string $json): string
    {
        if (in_array($mode, [GenerationMode::Symfony, GenerationMode::Yii3], true)) {
            $failures = call_user_func([$class, 'validateOpenApiBody'], $json);
            if ($failures !== []) {
                return 'Refused: ' . json_encode($failures);
            }
        }
        $outcome = $this->payloadOutcome($mode, $class, $json, self::SYMFONY_REQUEST_PAYLOAD_CONTEXT);

        return $outcome->verdict->name . ($outcome->verdict === PayloadVerdict::Accepted ? '' : ': ' . $outcome->detail);
    }

    /**
     * @return array<string, mixed>
     */
    private static function spec(): array
    {
        return [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => ['/api/test/box' => ['post' => [
                'operationId' => 'putBox',
                'requestBody' => ['required' => true, 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Box']]]],
                'responses' => ['204' => ['description' => 'stored']],
            ]]],
            'components' => ['schemas' => [
                'Box' => [
                    'type' => 'object',
                    'required' => ['f', 'u', 'b', 'n', 'l', 'm', 'p'],
                    'properties' => [
                        'f' => ['type' => 'integer', 'minimum' => -1],
                        'u' => ['oneOf' => [['type' => 'string'], ['type' => 'integer']]],
                        'b' => ['oneOf' => [['type' => 'boolean'], ['type' => 'integer']]],
                        'n' => ['type' => 'object', 'required' => ['g'], 'properties' => ['g' => ['type' => 'integer']]],
                        'l' => ['type' => 'array', 'items' => ['type' => 'integer']],
                        'm' => ['type' => 'object', 'additionalProperties' => ['type' => 'integer']],
                        'p' => ['$ref' => '#/components/schemas/Shape'],
                    ],
                ],
                'Shape' => [
                    'oneOf' => [['$ref' => '#/components/schemas/Circle'], ['$ref' => '#/components/schemas/Square']],
                    'discriminator' => ['propertyName' => 'kind', 'mapping' => [
                        'circle' => '#/components/schemas/Circle',
                        'square' => '#/components/schemas/Square',
                    ]],
                ],
                'Circle' => [
                    'type' => 'object',
                    'required' => ['kind', 'r'],
                    'properties' => ['kind' => ['type' => 'string'], 'r' => ['type' => 'integer']],
                ],
                'Square' => [
                    'type' => 'object',
                    'required' => ['kind', 'side'],
                    'properties' => ['kind' => ['type' => 'string'], 'side' => ['type' => 'integer']],
                ],
            ]],
        ];
    }
}
