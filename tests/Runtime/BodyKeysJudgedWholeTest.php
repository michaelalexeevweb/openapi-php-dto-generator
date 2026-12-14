<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Runtime;

use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Service\DtoDeserializer;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpFoundation\Request;

/**
 * 5.0 judges a body whole, by its wire schema, before anything is built. Two places where the judging once
 * saw less than the body, or named the wrong field:
 *
 *   a body some of whose properties the query string supplies, and a form body, were judged over the
 *   declared values only, so `additionalProperties` and `maxProperties` never saw an undeclared key;
 *   a property named with a space, a dot or a quote was cut at it in the message (`param "first" name`).
 */
final class BodyKeysJudgedWholeTest extends TestCase
{
    private const string FORM = 'application/x-www-form-urlencoded';

    private static string $namespace = '';

    private static string $directory = '';

    public static function setUpBeforeClass(): void
    {
        self::$namespace = 'BodyKeysWhole' . bin2hex(random_bytes(4));
        self::$directory = sys_get_temp_dir() . '/opg-body-keys-' . bin2hex(random_bytes(6));
        (new GenerateDtoCommand())->generateFromArray(
            openApi: [
                'openapi' => '3.0.3',
                'info' => ['title' => 'T', 'version' => '1'],
                'paths' => [
                    '/pets' => ['post' => [
                        'operationId' => 'createPet',
                        'requestBody' => ['required' => true, 'content' => [
                            'application/json' => ['schema' => ['$ref' => '#/components/schemas/Pet']],
                            self::FORM => ['schema' => ['$ref' => '#/components/schemas/Pet']],
                        ]],
                        'responses' => ['200' => ['description' => 'ok']],
                    ]],
                    '/badges' => ['get' => [
                        'operationId' => 'listBadges',
                        'responses' => ['200' => ['description' => 'ok', 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Badge']]]]],
                    ]],
                ],
                'components' => ['schemas' => [
                    'Pet' => [
                        'type' => 'object',
                        'required' => ['name'],
                        'maxProperties' => 2,
                        'additionalProperties' => false,
                        'properties' => ['name' => ['type' => 'string', 'minLength' => 2], 'age' => ['type' => 'integer']],
                    ],
                    // A component only a response names: read from a request, a property the JSON body leaves
                    // out is looked for in the query string.
                    'Badge' => [
                        'type' => 'object',
                        'properties' => ['label' => ['type' => 'string']],
                        'additionalProperties' => ['type' => 'integer'],
                    ],
                    'Oddity' => [
                        'type' => 'object',
                        'properties' => [
                            'first name' => ['type' => 'string', 'minLength' => 2],
                            'a.b' => ['type' => 'integer'],
                            'x"y' => ['type' => 'string', 'enum' => ['red', 'blue']],
                        ],
                    ],
                ]],
            ],
            outputDirectory: self::$directory,
            namespace: self::$namespace,
            mode: 'runtime',
        );
        spl_autoload_register(static function (string $class): void {
            if (str_starts_with($class, self::$namespace . '\\')) {
                $file = self::$directory . '/' . substr($class, strlen(self::$namespace) + 1) . '.php';
                if (is_file($file)) {
                    require_once $file;
                }
            }
        });
    }

    public static function tearDownAfterClass(): void
    {
        foreach (glob(self::$directory . '/*.php') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir(self::$directory);
    }

    public function testAnUndeclaredJsonKeyIsJudgedWhenTheQueryFillsAProperty(): void
    {
        $this->assertRefused(
            request: Request::create(uri: '/badges?label=gold', method: 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: '{"stars":"many"}'),
            class: 'Badge',
            message: 'param "stars" must be of type integer.',
        );
        $badge = (new DtoDeserializer())->deserialize(
            request: Request::create(uri: '/badges?label=gold', method: 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: '{"stars":3}'),
            dtoClass: self::$namespace . '\Badge',
        );
        $this->assertSame('gold', $badge->getLabel());
    }

    public function testAFormBodyIsJudgedWithTheKeysTheClassDoesNotDeclare(): void
    {
        $this->assertRefused(
            request: Request::create(uri: '/pets', method: 'POST', parameters: ['name' => 'Rex', 'colour' => 'red'], server: ['CONTENT_TYPE' => self::FORM]),
            class: 'Pet',
            message: 'has additional property "colour" which is not allowed',
        );
        $this->assertRefused(
            request: Request::create(uri: '/pets', method: 'POST', parameters: ['name' => 'Rex', 'age' => '3', 'colour' => 'red'], server: ['CONTENT_TYPE' => self::FORM]),
            class: 'Pet',
            message: 'must have at most 2 properties',
        );
        $pet = (new DtoDeserializer())->deserialize(
            request: Request::create(uri: '/pets', method: 'POST', parameters: ['name' => 'Rex', 'age' => '3'], server: ['CONTENT_TYPE' => self::FORM]),
            dtoClass: self::$namespace . '\Pet',
        );
        $this->assertSame(3, $pet->getAge());
    }

    public function testAPropertyNameWithASpaceADotOrAQuoteIsNamedWhole(): void
    {
        foreach ([
            '{"first name":"a"}' => 'param "first name" length must be at least 2 characters.',
            '{"a.b":"s"}' => 'param "a.b" must be of type integer.',
            // A quote in the name is escaped (5.3.1): `param "x"y"` read as the name `x`.
            '{"x\"y":"green"}' => 'param "x\"y" must be one of: "red", "blue".',
        ] as $body => $message) {
            $this->assertRefused(
                request: Request::create(uri: '/', method: 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: $body),
                class: 'Oddity',
                message: $message,
            );
        }
    }

    private function assertRefused(Request $request, string $class, string $message): void
    {
        try {
            (new DtoDeserializer())->deserialize($request, self::$namespace . '\\' . $class);
        } catch (RuntimeException $refusal) {
            $this->assertStringContainsString($message, $refusal->getMessage());

            return;
        }
        $this->fail('accepted, expected: ' . $message);
    }
}
