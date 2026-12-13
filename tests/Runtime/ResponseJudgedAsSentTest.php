<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Runtime;

use BackedEnum;
use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Contract\GeneratedDtoInterface;
use OpenapiPhpDtoGenerator\Service\DtoDeserializer;
use OpenapiPhpDtoGenerator\Service\DtoNormalizer;
use OpenapiPhpDtoGenerator\Service\DtoValidator;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpFoundation\Request;

/**
 * 5.0: the normalizer judges a response as it is sent — the JSON it writes, by the class's wire schema —
 * whatever the object went through before. An object the deserializer built passed as a REQUEST; what it
 * writes as a response is judged again, and so is every copy made of it.
 */
final class ResponseJudgedAsSentTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/opg-response-' . bin2hex(random_bytes(8));
        mkdir($this->root);
    }

    protected function tearDown(): void
    {
        $this->remove($this->root);
    }

    public function testARequiredReadOnlyFieldTheRequestLeftOutIsRefusedInTheResponse(): void
    {
        $class = $this->generate() . '\Pebble';
        $dto = (new DtoDeserializer())->deserialize(request: self::jsonRequest('{"colour":"teal"}'), dtoClass: $class);
        $normalizer = new DtoNormalizer();

        $this->assertSame(['field "id" must be of type integer.'], $normalizer->validate(dto: $dto));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('field "id" must be of type integer');
        $normalizer->validateAndNormalizeToJson(dto: $dto);
    }

    public function testARequiredReadOnlyKeyIsAskedOfAResponseAndNotOfARequest(): void
    {
        $class = $this->generate() . '\Pebble';
        $wire = $class::getOpenApiSchema();
        $this->assertIsArray($wire);
        $this->assertSame(['id', 'colour'], $wire['required']);
        $validator = new DtoValidator();

        // A response leaves nothing out that is required: `id` is the server's to send.
        $this->assertSame(
            expected: ['body.id is required.'],
            actual: $validator->judgingAResponse()->validate('body', json_decode('{"colour":"teal"}'), ['x-php-schema-of' => $class]),
        );
        $this->assertSame([], $validator->judgingAResponse()->validate('body', json_decode('{"id":3,"colour":"teal"}'), ['x-php-schema-of' => $class]));
        // A request does not send it.
        $this->assertSame([], $validator->judgingTheWire()->validate('body', json_decode('{"colour":"teal"}'), ['x-php-schema-of' => $class]));
        $this->assertInstanceOf($class, (new DtoDeserializer())->deserialize(request: self::jsonRequest('{"colour":"teal"}'), dtoClass: $class));
    }

    public function testAnUndeclaredValueAddedAfterDeserializingIsRefused(): void
    {
        $class = $this->generate() . '\Shell';
        $dto = (new DtoDeserializer())->deserialize(request: self::jsonRequest('{"colour":"teal","spots":2}'), dtoClass: $class);
        $normalizer = new DtoNormalizer();

        // What the request sent is a valid response too.
        $this->assertSame('{"colour":"teal","spots":2}', $normalizer->validateAndNormalizeToJson(dto: $dto));
        $this->assertSame('{"colour":"teal","spots":2}', $normalizer->validateAndNormalizeToJson(dto: clone $dto));

        $changed = $dto->withUndeclaredProperties(['stripe' => 'wide']);
        $this->assertSame(['field "stripe" must be of type integer.'], $normalizer->validate(dto: $changed));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('field "stripe" must be of type integer');
        $normalizer->validateAndNormalizeToJson(dto: $changed);
    }

    public function testAParameterClassIsJudgedByItsRequestSchema(): void
    {
        $namespace = $this->generate();
        $files = glob($this->root . '/' . $namespace . '/*Params.php');
        $this->assertIsArray($files);
        $this->assertCount(1, $files);
        /** @var class-string<GeneratedDtoInterface> $class */
        $class = $namespace . '\\' . basename($files[0], '.php');
        $this->assertFalse(method_exists($class, 'getOpenApiSchema'));
        $normalizer = new DtoNormalizer();

        $this->assertSame([], $normalizer->validate(dto: new $class(width: 5)));
        /** @var class-string<BackedEnum> $shade */
        $shade = $class . 'Shade';
        $this->assertSame([], $normalizer->validate(dto: new $class(width: 5, shade: $shade::from('olive'), xCount: 2)));
        $this->assertSame('{}', $normalizer->validateAndNormalizeToJson(dto: new $class(width: 5)));

        // Refused as the deserializer refuses the request, without a false "regenerate".
        $this->assertSame(
            expected: [
                'param "width" must be greater than or equal to 1.',
                'param "X-Count" must be less than or equal to 5.',
            ],
            actual: $normalizer->validate(dto: new $class(width: 0, shade: $shade::from('amber'), xCount: 9)),
        );

        // A class read from a request passes as it was read.
        $read = (new DtoDeserializer())->deserialize(
            request: self::parameterRequest(uri: '/fences/3?shade=amber', width: '3'),
            dtoClass: $class,
        );
        $this->assertSame([], $normalizer->validate(dto: $read));
    }

    public function testAFieldIsNamedExactlyAsTheDocumentSpellsIt(): void
    {
        $class = $this->generate() . '\Oddity';
        $dto = (new DtoDeserializer())->deserialize(request: self::jsonRequest('{}'), dtoClass: $class);
        $normalizer = new DtoNormalizer();

        $this->assertSame(
            expected: [
                'field "first name" must be of type string.',
                'field "a.b" must be of type integer.',
                'field "q\'x" must be of type string.',
                'field "big stripe" must be of type integer.',
            ],
            actual: $normalizer->validate(dto: $dto->withUndeclaredProperties(['big stripe' => 'wide'])),
        );
    }

    private function generate(): string
    {
        $namespace = 'Response' . bin2hex(random_bytes(6));
        $directory = $this->root . '/' . $namespace;
        (new GenerateDtoCommand())->generateFromArray(
            openApi: [
                'openapi' => '3.0.3',
                'info' => ['title' => 'T', 'version' => '1.0.0'],
                'paths' => [
                    '/fences/{width}' => ['get' => [
                        'operationId' => 'paintFence',
                        'parameters' => [
                            ['name' => 'width', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer', 'minimum' => 1]],
                            ['name' => 'shade', 'in' => 'query', 'schema' => ['type' => 'string', 'enum' => ['olive', 'amber']]],
                            ['name' => 'X-Count', 'in' => 'header', 'schema' => ['type' => 'integer', 'maximum' => 5]],
                        ],
                        'responses' => ['200' => ['description' => 'ok']],
                    ]],
                ],
                'components' => ['schemas' => [
                    'Pebble' => [
                        'type' => 'object',
                        'required' => ['id', 'colour'],
                        'properties' => [
                            'id' => ['type' => 'integer', 'readOnly' => true],
                            'colour' => ['type' => 'string'],
                        ],
                        'additionalProperties' => ['type' => 'integer'],
                    ],
                    'Shell' => [
                        'type' => 'object',
                        'required' => ['colour'],
                        'properties' => ['colour' => ['type' => 'string']],
                        'additionalProperties' => ['type' => 'integer'],
                    ],
                    'Oddity' => [
                        'type' => 'object',
                        'required' => ['first name', 'a.b', "q'x"],
                        'properties' => [
                            'first name' => ['type' => 'string', 'readOnly' => true],
                            'a.b' => ['type' => 'integer', 'readOnly' => true],
                            "q'x" => ['type' => 'string', 'readOnly' => true],
                        ],
                        'additionalProperties' => ['type' => 'integer'],
                    ],
                ]],
            ],
            outputDirectory: $directory,
            namespace: $namespace,
        );
        spl_autoload_register(static function (string $class) use ($namespace, $directory): void {
            if (str_starts_with($class, $namespace . '\\')) {
                require_once $directory . '/' . substr($class, strlen($namespace) + 1) . '.php';
            }
        });

        return $namespace;
    }

    private static function jsonRequest(string $body): Request
    {
        return Request::create(uri: '/', method: 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: $body);
    }

    private static function parameterRequest(string $uri, string $width): Request
    {
        $request = Request::create(uri: $uri, method: 'GET');
        $request->attributes->set('width', $width);

        return $request;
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
