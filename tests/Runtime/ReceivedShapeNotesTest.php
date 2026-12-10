<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Runtime;

use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Service\DtoDeserializer;
use OpenapiPhpDtoGenerator\Service\DtoNormalizer;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpFoundation\Request;

/**
 * What the deserializer learns about a body that the built DTO cannot hold in its typed fields: a `{}`
 * a list-or-object union field holds as `[]`, and the keys sent beside the declared ones. Since 3.0
 * both live in the DTO itself, so a copy of the DTO — `clone`, or the copy that keeps the undeclared
 * properties of an `additionalProperties` class — carries them along.
 */
final class ReceivedShapeNotesTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/opg-received-' . bin2hex(random_bytes(8));
        mkdir($this->root);
    }

    protected function tearDown(): void
    {
        $this->remove($this->root);
    }

    public function testAnEmptyObjectSurvivesTheCopyThatKeepsUndeclaredProperties(): void
    {
        $class = $this->generate() . '\Basket';
        $dto = (new DtoDeserializer())->deserialize(request: self::jsonRequest('{"fruit":{},"extra":1}'), dtoClass: $class);

        $this->assertSame('{"fruit":{},"extra":1}', json_encode($dto->toArray()));
        $this->assertSame('{"fruit":{},"extra":1}', (new DtoNormalizer())->toJson(dto: $dto));
    }

    public function testAnEmptyObjectSurvivesAClone(): void
    {
        $class = $this->generate() . '\Crate';
        $dto = (new DtoDeserializer())->deserialize(request: self::jsonRequest('{"fruit":{}}'), dtoClass: $class);
        $copy = clone $dto;

        $this->assertSame('{"fruit":{}}', json_encode($copy->toArray()));
        $this->assertSame('{"fruit":{}}', (new DtoNormalizer())->toJson(dto: $copy));
        // A list stays a list.
        $list = (new DtoDeserializer())->deserialize(request: self::jsonRequest('{"fruit":[]}'), dtoClass: $class);
        $this->assertSame('{"fruit":[]}', json_encode((clone $list)->toArray()));
    }

    public function testTheParentsFieldKeepsItsEmptyObjectInASubclass(): void
    {
        // The parent's `toArray()` reads the note the deserializer wrote on the subclass: one slot.
        $class = $this->generate() . '\Barrow';
        $dto = (new DtoDeserializer())->deserialize(request: self::jsonRequest('{"fruit":{},"wheel":"x"}'), dtoClass: $class);

        $this->assertSame('{"fruit":{},"wheel":"x"}', json_encode($dto->toArray()));
        $this->assertSame('{"fruit":{},"wheel":"x"}', (new DtoNormalizer())->toJson(dto: $dto));
    }

    public function testAnUndeclaredRequiredKeySurvivesAClone(): void
    {
        $namespace = $this->generate();
        $class = $namespace . '\Box';
        $dto = (new DtoDeserializer())->deserialize(request: self::jsonRequest('{"lid":{"tail":"a","ear":1}}'), dtoClass: $class);
        $normalizer = new DtoNormalizer();

        // 5.0: a response is judged as it is sent, and the lid cannot hold `ear`: what it writes lacks it. The
        // box passed as a request; as a response it is judged again, and refused like any other.
        $this->assertSame(['field "lid".ear is required.'], $normalizer->validate(dto: $dto));
        try {
            $normalizer->validateAndNormalizeToJson(dto: $dto);
            $this->fail('A response missing a required key must be refused.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('field "lid".ear is required', $exception->getMessage());
        }
        // The box rebuilt around a copy of the lid it was sent is a response of its own.
        $this->assertSame(['field "lid".ear is required.'], $normalizer->validate(dto: new $class(lid: clone $dto->getLid())));
        // A lid built by hand was never sent the key: refused as before.
        $lidClass = $namespace . '\Lid';
        $this->assertNotSame([], $normalizer->validate(dto: new $class(lid: new $lidClass(tail: 'a'))));
    }

    private function generate(): string
    {
        $namespace = 'Received' . bin2hex(random_bytes(6));
        $directory = $this->root . '/' . $namespace;
        $listOrObject = ['anyOf' => [['type' => 'array', 'items' => ['type' => 'string']], ['type' => 'object']]];
        (new GenerateDtoCommand())->generateFromArray(
            openApi: [
                'openapi' => '3.0.3',
                'info' => ['title' => 'T', 'version' => '1.0.0'],
                'paths' => [],
                'components' => ['schemas' => [
                    'Basket' => [
                        'type' => 'object',
                        'properties' => ['fruit' => $listOrObject],
                        'additionalProperties' => ['type' => 'integer'],
                    ],
                    'Crate' => [
                        'type' => 'object',
                        'properties' => ['fruit' => $listOrObject],
                    ],
                    'Barrow' => [
                        'allOf' => [
                            ['$ref' => '#/components/schemas/Crate'],
                            ['type' => 'object', 'properties' => ['wheel' => ['type' => 'string']]],
                        ],
                    ],
                    'Lid' => [
                        'type' => 'object',
                        'properties' => ['tail' => ['type' => 'string']],
                    ],
                    'Box' => [
                        'type' => 'object',
                        'properties' => ['lid' => ['allOf' => [['$ref' => '#/components/schemas/Lid']], 'required' => ['ear']]],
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
