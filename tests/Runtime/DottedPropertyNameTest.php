<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Runtime;

use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Contract\ValidationFailedException;
use OpenapiPhpDtoGenerator\Service\DtoDeserializer;
use OpenapiPhpDtoGenerator\Tests\Fuzz\SoakHarness;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * A property whose name holds a dot (`pc.comment`) beside one whose member it spells (`pc` with `comment`).
 * Before 5.3 the validator joined a path with dots and the deserializer guessed the property back, the
 * longest name the body knew winning: `{"pc": {"comment": 1}}` was refused as `param "pc.comment"`, and with
 * both wrong one sentence was lost. A name holding a dot is quoted now, `."a.b"`, and read, not guessed.
 */
final class DottedPropertyNameTest extends TestCase
{
    private static string $namespace = '';

    private static string $directory = '';

    public static function setUpBeforeClass(): void
    {
        self::$namespace = 'Dotted' . bin2hex(random_bytes(4));
        self::$directory = sys_get_temp_dir() . '/' . self::$namespace;
        mkdir(self::$directory);
        ob_start();
        try {
            (new GenerateDtoCommand())->generateFromArray(
                openApi: [
                    'openapi' => '3.1.0',
                    'info' => ['title' => 'T', 'version' => '1.0.0'],
                    'paths' => ['/api/test/widgets' => ['post' => [
                        'requestBody' => ['content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Widget']]]],
                        'responses' => ['204' => ['description' => 'none']],
                    ]]],
                    'components' => ['schemas' => ['Widget' => [
                        'type' => 'object',
                        'properties' => [
                            'pc' => ['type' => 'object', 'properties' => ['comment' => ['type' => 'string']]],
                            'pc.comment' => ['type' => 'string'],
                            'q"x' => ['type' => 'integer'],
                            'b\s' => ['type' => 'integer'],
                            'outer' => ['type' => 'object', 'properties' => [
                                'a' => ['type' => 'object', 'properties' => ['b' => ['type' => 'string']]],
                                'a.b' => ['type' => 'string'],
                                'q"y' => ['type' => 'integer'],
                            ]],
                        ],
                    ]]],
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

    /**
     * @param list<string> $expected
     */
    #[DataProvider('payloads')]
    public function testTheRefusalNamesTheFieldThatWasWrong(string $json, array $expected): void
    {
        try {
            (new DtoDeserializer())->deserialize(
                request: Request::create(uri: '/api/test/widgets', method: 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: $json),
                dtoClass: self::$namespace . '\Widget',
            );
            $this->fail('refused expected');
        } catch (ValidationFailedException $refused) {
            $messages = explode("\n", $refused->getMessage());
            sort($messages);
            sort($expected);
            $this->assertSame($expected, $messages);
        }
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function payloads(): iterable
    {
        yield 'the member of pc' => ['{"pc":{"comment":1}}', ['param "pc".comment must be of type string.']];
        yield 'the dotted property' => ['{"pc.comment":2}', ['param "pc.comment" must be of type string.']];
        yield 'both, two sentences' => ['{"pc":{"comment":1},"pc.comment":2}', [
            'param "pc".comment must be of type string.',
            'param "pc.comment" must be of type string.',
        ]];
        yield 'a member below' => ['{"outer":{"a":{"b":1}}}', ['param "outer".a.b must be of type string.']];
        yield 'a dotted member below' => ['{"outer":{"a.b":1}}', ['param "outer"."a.b" must be of type string.']];
        // A quote or a backslash in a name is escaped at the top as below it (5.3.1): `param "q"x"` read as `q`.
        yield 'a quote at the top' => ['{"q\"x":"x"}', ['param "q\"x" must be of type integer.']];
        yield 'a backslash at the top' => ['{"b\\\s":"x"}', ['param "b\\\s" must be of type integer.']];
        yield 'a quote below' => ['{"outer":{"q\"y":"x"}}', ['param "outer"."q\"y" must be of type integer.']];
    }
}
