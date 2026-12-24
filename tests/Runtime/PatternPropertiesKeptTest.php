<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Runtime;

use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Service\DtoDeserializer;
use OpenapiPhpDtoGenerator\Service\DtoNormalizer;
use OpenapiPhpDtoGenerator\Tests\Fuzz\SoakHarness;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * A key `patternProperties` names is kept and written back, as one `additionalProperties: {schema}`
 * admits. Through 5.1.1 runtime dropped it: written back, the object could stop matching what it had
 * matched — here `minProperties: 2` of the second `anyOf` branch — and read back as the first branch,
 * which has no slot for `b`, so `{"a":{"b":""},"x1":1}` became `{"a":{}}` (keyword soak, seed 8408).
 */
final class PatternPropertiesKeptTest extends TestCase
{
    private static string $namespace = '';

    private static string $directory = '';

    public static function setUpBeforeClass(): void
    {
        self::$namespace = 'PatternKept' . bin2hex(random_bytes(4));
        self::$directory = sys_get_temp_dir() . '/' . self::$namespace;
        mkdir(self::$directory);
        ob_start();
        try {
            (new GenerateDtoCommand())->generateFromArray(
                openApi: [
                    'openapi' => '3.1.0',
                    'info' => ['title' => 'T', 'version' => '1.0.0'],
                    'paths' => [],
                    'components' => ['schemas' => [
                        'Tagged' => [
                            'type' => 'object',
                            'properties' => ['name' => ['type' => 'string']],
                            'patternProperties' => ['^x-' => true, '^n-' => ['type' => 'integer']],
                            'additionalProperties' => false,
                        ],
                        // A pattern that reads as an integer is an int key once decoded: still a pattern.
                        'DigitTagged' => [
                            'type' => 'object',
                            'properties' => ['name' => ['type' => 'string']],
                            'patternProperties' => ['1' => ['type' => 'integer']],
                            'additionalProperties' => false,
                        ],
                        'Holder' => [
                            'type' => 'object',
                            'properties' => ['f' => [
                                'anyOf' => [
                                    [
                                        'type' => 'object',
                                        'properties' => ['a' => ['type' => 'object', 'properties' => ['c' => ['type' => 'string']]]],
                                    ],
                                    [
                                        'type' => 'object',
                                        'properties' => ['a' => ['type' => 'object', 'properties' => ['b' => ['type' => 'string']]]],
                                        'required' => ['a'],
                                        'patternProperties' => ['^x' => true],
                                        'minProperties' => 2,
                                    ],
                                ],
                            ]],
                        ],
                    ]],
                ],
                outputDirectory: self::$directory,
                namespace: self::$namespace,
            );
        } finally {
            ob_end_clean();
        }
        foreach (glob(self::$directory . '/*.php') ?: [] as $file) {
            require_once $file;
        }
    }

    public static function tearDownAfterClass(): void
    {
        SoakHarness::deleteRecursively(self::$directory);
    }

    #[DataProvider('payloads')]
    public function testAKeyAPatternNamesIsWrittenBackAsSent(string $class, string $json): void
    {
        $written = $json;
        for ($pass = 0; $pass < 2; $pass++) {
            $dto = (new DtoDeserializer())->deserialize(
                request: Request::create(uri: '/', method: 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: $written),
                dtoClass: self::$namespace . '\\' . $class,
            );
            $written = (new DtoNormalizer())->toJson($dto);
            $this->assertSame($json, $written, 'pass ' . $pass);
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function payloads(): iterable
    {
        yield 'pattern keys of every shape' => ['Tagged', '{"name":"q","x-empty":{},"x-list":[],"x-deep":{"k":[{}]},"n-count":3}'];
        yield 'a key a pattern of digits names' => ['DigitTagged', '{"name":"q","a1":3,"21":4}'];
        yield 'a key a union branch needed' => ['Holder', '{"f":{"a":{"b":""},"x1":1}}'];
    }

    public function testAPatternKeyStillHasItsValueJudged(): void
    {
        $this->expectExceptionMessage('must be of type integer');

        (new DtoDeserializer())->deserialize(
            request: Request::create(uri: '/', method: 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: '{"name":"q","n-count":"three"}'),
            dtoClass: self::$namespace . '\Tagged',
        );
    }
}
