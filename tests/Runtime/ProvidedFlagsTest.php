<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Runtime;

use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Service\DtoDeserializer;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpFoundation\Request;

/**
 * One presence accessor per runtime field, `isXProvided()`, whatever carries the field: a path, query,
 * header or cookie parameter, or a body key. `isXIn<Location>()` exists only for a name the document
 * declares in several locations, and `required` is read from `getNormalizationMap()`.
 */
final class ProvidedFlagsTest extends TestCase
{
    private string $root;

    private string $namespace;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/opg-provided-' . bin2hex(random_bytes(8));
        mkdir($this->root);
        $this->namespace = 'Provided' . bin2hex(random_bytes(6));
        $directory = $this->root . '/' . $this->namespace;
        $namespace = $this->namespace;
        (new GenerateDtoCommand())->generateFromArray(self::spec(), $directory, $namespace);
        spl_autoload_register(static function (string $class) use ($namespace, $directory): void {
            if (str_starts_with($class, $namespace . '\\')) {
                require_once $directory . '/' . substr($class, strlen($namespace) + 1) . '.php';
            }
        });
    }

    protected function tearDown(): void
    {
        $this->remove($this->root);
    }

    public function testEveryParameterLocationAnswersProvided(): void
    {
        $dto = (new DtoDeserializer())->deserialize(
            request: $this->parameterRequest(
                query: ['shade' => 'teal', 'size' => 'large'],
                headers: ['X-Trace' => 'abc'],
                cookies: ['lens' => 'wide'],
            ),
            dtoClass: $this->queryParamsClass(),
        );

        self::assertTrue($dto->isIdProvided());
        self::assertTrue($dto->isShadeProvided());
        self::assertTrue($dto->isXTraceProvided());
        self::assertTrue($dto->isLensProvided());
        self::assertSame('teal', $dto->getShade());
        self::assertSame('abc', $dto->getXTrace());
        self::assertSame('wide', $dto->getLens());
    }

    public function testAnAbsentParameterIsNotProvided(): void
    {
        $dto = (new DtoDeserializer())->deserialize(
            request: $this->parameterRequest(query: ['size' => 'large']),
            dtoClass: $this->queryParamsClass(),
        );

        self::assertTrue($dto->isIdProvided(), 'a path parameter is always there');
        self::assertFalse($dto->isShadeProvided());
        self::assertFalse($dto->isXTraceProvided());
        self::assertFalse($dto->isLensProvided());
        self::assertFalse($dto->isIdCookieProvided());
    }

    public function testABodyFieldAnswersProvided(): void
    {
        $class = $this->namespace . '\WidgetsPostRequest';
        $deserializer = new DtoDeserializer();

        $sent = $deserializer->deserialize(request: self::jsonRequest('{"name":"cog","note":null}'), dtoClass: $class);
        self::assertTrue($sent->isNameProvided());
        self::assertTrue($sent->isNoteProvided(), 'null sent on purpose is provided');

        $absent = $deserializer->deserialize(request: self::jsonRequest('{"name":"cog"}'), dtoClass: $class);
        self::assertFalse($absent->isNoteProvided());
    }

    public function testOnlyANameDeclaredInSeveralLocationsGetsLocationMethods(): void
    {
        $class = $this->queryParamsClass();
        $locationMethods = array_values(array_filter(
            array: get_class_methods($class),
            callback: static fn(string $method): bool => preg_match('/^is\w+In(Path|Query|Header|Cookie|Request)$/', $method) === 1,
        ));
        sort($locationMethods);

        self::assertSame(['isIdInCookie', 'isIdInPath'], $locationMethods);
        self::assertFalse(method_exists($class, 'isIdRequired'));
    }

    public function testTheDuplicateNameTellsWhichLocationCarriedIt(): void
    {
        $deserializer = new DtoDeserializer();

        $both = $deserializer->deserialize(
            request: $this->parameterRequest(query: ['size' => 'large'], cookies: ['id' => 'crumb']),
            dtoClass: $this->queryParamsClass(),
        );
        self::assertSame(7, $both->getId());
        self::assertSame('crumb', $both->getIdCookie());
        self::assertTrue($both->isIdInPath());
        self::assertTrue($both->isIdInCookie());

        $pathOnly = $deserializer->deserialize(
            request: $this->parameterRequest(query: ['size' => 'large', 'id' => 'ignored']),
            dtoClass: $this->queryParamsClass(),
        );
        self::assertTrue($pathOnly->isIdInPath());
        self::assertFalse($pathOnly->isIdInCookie(), 'a query `id` is not the cookie one');
        self::assertNull($pathOnly->getIdCookie());
    }

    public function testARequiredNullableParameterIsRequiredByTheMap(): void
    {
        $class = $this->queryParamsClass();
        $row = $class::getNormalizationMap()['size'];
        self::assertTrue($row['metadata']['required']);
        self::assertSame('query', $row['metadata']['in']);
        self::assertTrue($row['nullable']);

        // The PHP signature alone (`?string`, no default) would read as optional: the map decides.
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Required parameter "size" not found in request');

        (new DtoDeserializer())->deserialize(request: $this->parameterRequest(), dtoClass: $class);
    }

    /**
     * @return array<string, mixed>
     */
    private static function spec(): array
    {
        return [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => ['/widgets/{id}' => [
                'get' => [
                    'parameters' => [
                        ['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']],
                        ['name' => 'shade', 'in' => 'query', 'schema' => ['type' => 'string']],
                        ['name' => 'size', 'in' => 'query', 'required' => true, 'schema' => ['type' => ['string', 'null']]],
                        ['name' => 'X-Trace', 'in' => 'header', 'schema' => ['type' => 'string']],
                        ['name' => 'lens', 'in' => 'cookie', 'schema' => ['type' => 'string']],
                        ['name' => 'id', 'in' => 'cookie', 'schema' => ['type' => 'string']],
                    ],
                    'responses' => ['200' => ['description' => 'OK']],
                ],
                'post' => [
                    'requestBody' => ['required' => true, 'content' => ['application/json' => ['schema' => [
                        'type' => 'object',
                        'required' => ['name'],
                        'properties' => [
                            'name' => ['type' => 'string'],
                            'note' => ['type' => ['string', 'null']],
                        ],
                    ]]]],
                    'responses' => ['204' => ['description' => 'Done']],
                ],
            ]],
        ];
    }

    /**
     * @return class-string
     */
    private function queryParamsClass(): string
    {
        $files = glob($this->root . '/' . $this->namespace . '/*GetQueryParams.php') ?: [];
        self::assertCount(1, $files);

        /** @var class-string $class */
        $class = $this->namespace . '\\' . basename($files[0], '.php');

        return $class;
    }

    /**
     * @param array<string, string> $query
     * @param array<string, string> $headers
     * @param array<string, string> $cookies
     */
    private function parameterRequest(array $query = [], array $headers = [], array $cookies = []): Request
    {
        $server = [];
        foreach ($headers as $name => $value) {
            $server['HTTP_' . strtoupper(str_replace('-', '_', $name))] = $value;
        }
        $request = Request::create(
            uri: '/widgets/7?' . http_build_query($query),
            cookies: $cookies,
            server: $server,
        );
        $request->attributes->set('id', '7');

        return $request;
    }

    private static function jsonRequest(string $body): Request
    {
        return Request::create(uri: '/widgets/7', method: 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: $body);
    }

    private function remove(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            unlink($path);

            return;
        }
        if (is_dir($path)) {
            foreach (scandir($path) ?: [] as $entry) {
                if ($entry !== '.' && $entry !== '..') {
                    $this->remove($path . '/' . $entry);
                }
            }
            rmdir($path);
        }
    }
}
