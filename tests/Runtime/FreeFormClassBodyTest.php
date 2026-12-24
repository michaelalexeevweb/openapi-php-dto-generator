<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Runtime;

use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Service\DtoDeserializer;
use OpenapiPhpDtoGenerator\Tests\Fuzz\SoakHarness;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpFoundation\Request;

/**
 * A class of no property — `{type: object, minProperties: 1}` — is judged on the body it is handed. Through
 * 5.3.15 `deserialize()` read such a class as one of parameters only, which reads nothing from the body, unless
 * an operation named it as its request body: the wire schema judged `{}`, so `{"z": 1}` was refused by
 * `minProperties: 1`, and `maxProperties`, `propertyNames`, `dependentSchemas` and an object `const` never saw a
 * key. As a property value, a list item or a map value the object is held as a map and was judged as sent.
 */
final class FreeFormClassBodyTest extends TestCase
{
    private static string $namespace = '';

    private static string $directory = '';

    public static function setUpBeforeClass(): void
    {
        self::$namespace = 'FreeFormBody' . bin2hex(random_bytes(4));
        self::$directory = sys_get_temp_dir() . '/' . self::$namespace;
        $named = static fn(string $class): array => ['$ref' => '#/components/schemas/' . $class];
        ob_start();
        try {
            (new GenerateDtoCommand())->generateFromArray(
                openApi: [
                    'openapi' => '3.1.0',
                    'info' => ['title' => 'T', 'version' => '1.0.0'],
                    'paths' => ['/api/test/gadgets' => ['post' => [
                        'requestBody' => ['content' => ['application/json' => ['schema' => $named('Gadget')]]],
                        'responses' => ['204' => ['description' => 'ok']],
                    ]]],
                    'components' => ['schemas' => [
                        'Counted' => ['type' => 'object', 'minProperties' => 1],
                        'Bounded' => ['type' => 'object', 'maxProperties' => 1],
                        'Named' => ['type' => 'object', 'propertyNames' => ['maxLength' => 1]],
                        'Dependent' => ['type' => 'object', 'dependentSchemas' => ['z' => ['required' => ['y']]]],
                        'Pinned' => ['type' => 'object', 'const' => ['z' => 1]],
                        // The same shape as an operation's request body, which was read already.
                        'Gadget' => ['type' => 'object', 'minProperties' => 1],
                        'Holder' => ['type' => 'object', 'properties' => [
                            'one' => $named('Counted'),
                            'many' => ['type' => 'array', 'items' => $named('Counted')],
                            'byKey' => ['type' => 'object', 'additionalProperties' => $named('Counted')],
                        ]],
                    ]],
                ],
                outputDirectory: self::$directory,
                namespace: self::$namespace,
                mode: 'runtime',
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

    #[DataProvider('bodies')]
    public function testTheBodyIsJudgedAsSent(string $class, string $valid, string $invalid, string $refusal): void
    {
        $this->assertIsObject($this->deserialize(class: $class, json: $valid));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($refusal);
        $this->deserialize(class: $class, json: $invalid);
    }

    /**
     * @return iterable<string, array{string, string, string, string}>
     */
    public static function bodies(): iterable
    {
        yield 'minProperties' => ['Counted', '{"z":1}', '{}', 'at least 1 property'];
        yield 'maxProperties' => ['Bounded', '{"z":1}', '{"y":1,"z":2}', 'at most 1 property'];
        yield 'propertyNames' => ['Named', '{"z":1}', '{"zz":1}', 'length must be at most 1'];
        yield 'dependentSchemas' => ['Dependent', '{"z":1,"y":2}', '{"z":1}', '"y"'];
        yield 'object const' => ['Pinned', '{"z":1}', '{"z":2}', 'must equal'];
        yield 'a request body' => ['Gadget', '{"z":1}', '{}', 'at least 1 property'];
        yield 'a property value' => ['Holder', '{"one":{"z":1}}', '{"one":{}}', 'at least 1 property'];
        yield 'a list item' => ['Holder', '{"many":[{"z":1}]}', '{"many":[{}]}', 'at least 1 property'];
        yield 'a map value' => ['Holder', '{"byKey":{"k":{"z":1}}}', '{"byKey":{"k":{}}}', 'at least 1 property'];
    }

    public function testAJsonListIsNoObject(): void
    {
        $this->expectException(RuntimeException::class);
        $this->deserialize(class: 'Counted', json: '[1]');
    }

    private function deserialize(string $class, string $json): object
    {
        return (new DtoDeserializer())->deserialize(
            request: Request::create(uri: '/', method: 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: $json),
            dtoClass: self::$namespace . '\\' . $class,
        );
    }
}
