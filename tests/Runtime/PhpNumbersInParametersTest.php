<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Runtime;

use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Contract\ValidationFailedException;
use OpenapiPhpDtoGenerator\Service\DtoDeserializer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * A number PHP put into a request — `Request::create(parameters: ['flag' => 0])` in a test, a sub-request —
 * is read as the text HTTP would have carried. 5.0 judged it as the PHP value: `0` was refused for a
 * `boolean` (while `"0"` passed) and `7` for a `string`.
 */
final class PhpNumbersInParametersTest extends TestCase
{
    private static string $namespace = '';

    public static function setUpBeforeClass(): void
    {
        self::$namespace = 'PhpNumbers' . bin2hex(random_bytes(4));
        $directory = sys_get_temp_dir() . '/' . self::$namespace;
        mkdir($directory);
        try {
            ob_start();
            (new GenerateDtoCommand())->generateFromArray(
                openApi: [
                    'openapi' => '3.1.0',
                    'info' => ['title' => 'T', 'version' => '1.0.0'],
                    'paths' => ['/api/test/widgets' => ['get' => [
                        'parameters' => [
                            ['name' => 'flag', 'in' => 'query', 'schema' => ['type' => 'boolean']],
                            ['name' => 'limit', 'in' => 'query', 'schema' => ['type' => 'integer', 'maximum' => 10]],
                            ['name' => 'ratio', 'in' => 'query', 'schema' => ['type' => 'number']],
                            ['name' => 'label', 'in' => 'query', 'schema' => ['type' => 'string']],
                            ['name' => 'ids', 'in' => 'query', 'schema' => ['type' => 'array', 'items' => ['type' => 'string']]],
                        ],
                        'responses' => ['204' => ['description' => 'none']],
                    ]]],
                ],
                outputDirectory: $directory,
                namespace: self::$namespace,
            );
            foreach (glob($directory . '/*.php') ?: [] as $file) {
                require_once $file;
            }
        } finally {
            ob_end_clean();
            array_map(unlink(...), glob($directory . '/*') ?: []);
            rmdir($directory);
        }
    }

    #[DataProvider('accepted')]
    public function testANumberIsReadAsItsText(string $name, mixed $value, mixed $expected): void
    {
        $dto = (new DtoDeserializer())->deserialize(
            request: Request::create(uri: '/api/test/widgets', parameters: [$name => $value]),
            dtoClass: self::$namespace . '\ApiTestWidgetsGetQueryParams',
        );

        $this->assertSame($expected, $dto->{'get' . ucfirst($name)}());
    }

    /**
     * @return iterable<string, array{string, mixed, mixed}>
     */
    public static function accepted(): iterable
    {
        yield '0 for a boolean, as "0"' => ['flag', 0, false];
        yield '1 for a boolean, as "1"' => ['flag', 1, true];
        yield 'false for a boolean' => ['flag', false, false];
        yield '7 for a string, as "7"' => ['label', 7, '7'];
        yield 'an integer' => ['limit', 2, 2];
        yield 'a float for a number' => ['ratio', 1.5, 1.5];
        yield 'numbers in a list of strings' => ['ids', [1, 2], ['1', '2']];
    }

    #[DataProvider('refused')]
    public function testANumberHttpCouldNotSendIsRefusedAsItsTextWouldBe(string $name, mixed $value, string $message): void
    {
        $this->expectException(ValidationFailedException::class);
        $this->expectExceptionMessage($message);

        (new DtoDeserializer())->deserialize(
            request: Request::create(uri: '/api/test/widgets', parameters: [$name => $value]),
            dtoClass: self::$namespace . '\ApiTestWidgetsGetQueryParams',
        );
    }

    /**
     * @return iterable<string, array{string, mixed, string}>
     */
    public static function refused(): iterable
    {
        yield '2 for a boolean, as "2"' => ['flag', 2, 'param "flag" must be of type boolean.'];
        yield '11 past the maximum' => ['limit', 11, 'param "limit" must be less than or equal to 10.'];
        yield '1.5 for an integer' => ['limit', 1.5, 'param "limit" must be of type integer.'];
    }
}
