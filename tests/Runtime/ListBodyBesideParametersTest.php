<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Runtime;

use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Service\DtoDeserializer;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpFoundation\Request;

/**
 * An operation with a path parameter and a body that is a JSON list: the parameters are read with
 * `deserialize()` into their own class, the list with `deserializeCollection()`. The parameters class
 * reads nothing from the body, so the list must not stop it — it used to, with "JSON body must be an
 * object, got array", before a single parameter was looked at.
 */
final class ListBodyBesideParametersTest extends TestCase
{
    private static string $root;

    private static string $namespace;

    public static function setUpBeforeClass(): void
    {
        self::$root = sys_get_temp_dir() . '/opg-list-body-' . bin2hex(random_bytes(8));
        self::$namespace = 'ListBody' . bin2hex(random_bytes(8));
        $directory = self::$root . '/' . self::$namespace;
        (new GenerateDtoCommand())->generateFromArray(
            openApi: self::spec(),
            outputDirectory: $directory,
            namespace: self::$namespace,
            mode: 'runtime',
        );
        $namespace = self::$namespace;
        spl_autoload_register(static function (string $class) use ($namespace, $directory): void {
            if (str_starts_with($class, $namespace . '\\')) {
                require_once $directory . '/' . substr($class, strlen($namespace) + 1) . '.php';
            }
        });
    }

    public static function tearDownAfterClass(): void
    {
        self::remove(self::$root);
    }

    public function testParametersAreReadBesideAListBody(): void
    {
        $request = $this->request('[{"id":1,"subject":"First"},{"id":2,"subject":"Second"}]');

        $parameters = (new DtoDeserializer())->deserialize($request, $this->parametersClass());
        $letters = (new DtoDeserializer())->deserializeCollection($request, $this->letterClass());

        self::assertSame(7, $parameters->getBatchId());
        self::assertCount(2, $letters);
        self::assertSame('Second', $letters[1]->getSubject());
    }

    public function testParametersAreReadWithoutABody(): void
    {
        $parameters = (new DtoDeserializer())->deserialize($this->request(''), $this->parametersClass());

        self::assertSame(7, $parameters->getBatchId());
    }

    public function testParametersAreReadBesideAnObjectBody(): void
    {
        $parameters = (new DtoDeserializer())->deserialize($this->request('{"note":"x"}'), $this->parametersClass());

        self::assertSame(7, $parameters->getBatchId());
    }

    public function testAMissingPathParameterIsStillRefusedBesideAListBody(): void
    {
        $request = new Request([], [], [], [], [], [], '[{"id":1}]');
        $request->headers->set('Content-Type', 'application/json');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('batchId');
        (new DtoDeserializer())->deserialize($request, $this->parametersClass());
    }

    public function testAClassBuiltFromTheBodyStillRefusesAList(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('JSON body must be an object, got array');
        (new DtoDeserializer())->deserialize($this->request('[{"id":1}]'), $this->letterClass());
    }

    public function testAnItemOfTheListIsStillCheckedByItsClass(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('id');
        (new DtoDeserializer())->deserializeCollection($this->request('[{"subject":"no id"}]'), $this->letterClass());
    }

    /**
     * @return array<string, mixed>
     */
    private static function spec(): array
    {
        return [
            'openapi' => '3.1.0',
            'info' => ['title' => 'Batches', 'version' => '1'],
            'paths' => [
                '/batches/{batchId}/approve' => [
                    'post' => [
                        'operationId' => 'approveBatch',
                        'parameters' => [
                            ['name' => 'batchId', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']],
                        ],
                        'requestBody' => [
                            'required' => false,
                            'content' => ['application/json' => ['schema' => [
                                'type' => 'array',
                                'items' => ['$ref' => '#/components/schemas/Letter'],
                            ]]],
                        ],
                        'responses' => ['204' => ['description' => 'Approved']],
                    ],
                ],
            ],
            'components' => ['schemas' => [
                'Letter' => [
                    'type' => 'object',
                    'required' => ['id'],
                    'properties' => ['id' => ['type' => 'integer'], 'subject' => ['type' => 'string']],
                ],
            ]],
        ];
    }

    private function request(string $body): Request
    {
        $request = new Request([], [], ['batchId' => '7'], [], [], [], $body);
        $request->headers->set('Content-Type', 'application/json');

        return $request;
    }

    /**
     * @return class-string
     */
    private function parametersClass(): string
    {
        /** @var class-string */
        return self::$namespace . '\BatchesApprovePostQueryParams';
    }

    /**
     * @return class-string
     */
    private function letterClass(): string
    {
        /** @var class-string */
        return self::$namespace . '\Letter';
    }

    private static function remove(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            unlink($path);
        } elseif (is_dir($path)) {
            foreach ((array)scandir($path) as $entry) {
                if ($entry !== '.' && $entry !== '..') {
                    self::remove($path . '/' . $entry);
                }
            }
            rmdir($path);
        }
    }
}
