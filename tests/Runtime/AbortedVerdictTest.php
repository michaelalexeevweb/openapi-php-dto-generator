<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Runtime;

use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Contract\ValidationFailedException;
use OpenapiPhpDtoGenerator\Service\DtoDeserializer;
use OpenapiPhpDtoGenerator\Service\DtoVerdict;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpFoundation\Request;

/**
 * A check the regex engine gave up on is a refusal on every path a value takes into the deserializer — the
 * JSON body, the request judged over its sources, one value, a collection, a stream, a union body — and
 * never an acceptance; and a refusal lists at most {@see DtoVerdict::MAX_REPORTED_FAILURES} failures, cut in
 * the middle of an element's own.
 */
final class AbortedVerdictTest extends TestCase
{
    private const string GAVE_UP = 'the regex engine gave up on pattern';

    /** A long run of letters and one character the "words" pattern does not admit: it backtracks without end. */
    private const string BURNING = 'aaaaaaaaaaaaaaaaaaaaaaaaaa!';

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/opg-aborted-' . bin2hex(random_bytes(8));
        mkdir($this->root);
    }

    protected function tearDown(): void
    {
        $this->remove($this->root);
    }

    public function testAJsonBodyTheEngineGaveUpOnIsRefused(): void
    {
        $class = $this->generate() . '\Widget';

        $message = $this->refusalOf(fn(): mixed => (new DtoDeserializer())->deserialize($this->jsonRequest('{"name":"' . self::BURNING . '"}'), $class));

        $this->assertStringContainsString(self::GAVE_UP, $message);
    }

    /**
     * The parameters of an operation: judged whole, over every source, by the class's request schema.
     */
    public function testParametersTheEngineGaveUpOnAreRefused(): void
    {
        $class = $this->generate() . '\WidgetsPostQueryParams';

        $message = $this->refusalOf(fn(): mixed => (new DtoDeserializer())->deserialize(
            $this->jsonRequest(body: '', query: '?tag=' . self::BURNING),
            $class,
        ));

        $this->assertStringContainsString(self::GAVE_UP, $message);
    }

    /**
     * A request attribute fills the property the body leaves out: the body is judged with it, over the values
     * each source gave.
     */
    public function testABodyJudgedWithARequestAttributeIsRefusedWhenTheEngineGaveUp(): void
    {
        $class = $this->generate() . '\Widget';
        $request = $this->jsonRequest('{"kind":"widget"}');
        $request->attributes->set('name', self::BURNING);

        $message = $this->refusalOf(static fn(): mixed => (new DtoDeserializer())->deserialize($request, $class));

        $this->assertStringContainsString(self::GAVE_UP, $message);
    }

    public function testAFormBodyTheEngineGaveUpOnIsRefused(): void
    {
        $class = $this->generate() . '\Gadget';

        $message = $this->refusalOf(fn(): mixed => (new DtoDeserializer())->deserialize(
            Request::create(
                uri: '/gadgets',
                method: 'POST',
                parameters: ['name' => self::BURNING],
                server: ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'],
                content: 'name=' . self::BURNING,
            ),
            $class,
        ));

        $this->assertStringContainsString(self::GAVE_UP, $message);
    }

    public function testOneValueTheEngineGaveUpOnIsRefused(): void
    {
        $class = $this->generate() . '\Widget';

        $message = $this->refusalOf(static fn(): mixed => (new DtoDeserializer())->deserializeValue(
            data: (object)['name' => self::BURNING],
            type: $class,
        ));

        $this->assertStringContainsString(self::GAVE_UP, $message);
    }

    public function testACollectionStopsAtTheFirstElementTheEngineGaveUpOn(): void
    {
        $class = $this->generate() . '\Widget';
        $burning = (string)json_encode(['name' => self::BURNING]);

        $message = $this->refusalOf(fn(): mixed => (new DtoDeserializer())->deserializeCollection(
            request: $this->jsonRequest('[{"name":"alpha"},' . $burning . ',' . $burning . ']'),
            itemType: $class,
        ));

        $this->assertStringContainsString('Element 1:', $message);
        $this->assertStringNotContainsString('Element 2:', $message);
        $this->assertSame(1, substr_count($message, self::GAVE_UP));
    }

    public function testAStreamStopsAtTheRecordTheEngineGaveUpOn(): void
    {
        $class = $this->generate() . '\Widget';
        $burning = (string)json_encode(['name' => self::BURNING]);
        $read = [];

        $message = $this->refusalOf(static function () use ($class, $burning, &$read): void {
            $stream = (new DtoDeserializer())->deserializeStream(
                request: Request::create(uri: '/', method: 'POST', server: ['CONTENT_TYPE' => 'application/x-ndjson'], content: "{\"name\":\"alpha\"}\n{$burning}\n{\"name\":\"beta\"}\n"),
                itemType: $class,
            );
            foreach ($stream as $position => $item) {
                $read[] = $position;
            }
        });

        $this->assertSame([1], $read);
        $this->assertStringContainsString('Line 2:', $message);
        $this->assertStringContainsString(self::GAVE_UP, $message);
    }

    public function testAUnionBodyTheEngineGaveUpOnIsRefused(): void
    {
        $interface = $this->generate() . '\Either';

        $message = $this->refusalOf(fn(): mixed => (new DtoDeserializer())->deserialize(
            $this->jsonRequest('{"kind":"widget","name":"' . self::BURNING . '"}'),
            $interface,
        ));

        $this->assertStringContainsString(self::GAVE_UP, $message);
    }

    /**
     * Three failures an element, forty elements: the hundredth failure is the first of the thirty-fourth
     * element, and the report ends there — on the JSON body alone and on the request judged over its sources.
     */
    public function testTheReportIsCutInTheMiddleOfAnElement(): void
    {
        $namespace = $this->generate();
        $item = '{"a":"x","b":"x","c":"x"}';
        $body = '{"items":[' . implode(',', array_fill(0, 40, $item)) . ']}';

        $besideTheBody = $this->jsonRequest('{"label":"alpha"}');
        $besideTheBody->attributes->set('items', array_fill(0, 40, ['a' => 'x', 'b' => 'x', 'c' => 'x']));
        foreach ([
            'body' => fn(): mixed => (new DtoDeserializer())->deserialize($this->jsonRequest($body), $namespace . '\Crate'),
            'request' => static fn(): mixed => (new DtoDeserializer())->deserialize($besideTheBody, $namespace . '\Crate'),
        ] as $path => $call) {
            $lines = explode("\n", $this->refusalOf($call));

            $this->assertCount(DtoVerdict::MAX_REPORTED_FAILURES, $lines, $path);
            $this->assertStringContainsString('"items".33.a', $lines[99], $path);
            $this->assertStringNotContainsString('"items".33.b', implode("\n", $lines), $path);
        }
    }

    /**
     * A collection or a stream refused by its items' schema says so as data too: a violation per line of the
     * message, the record's own refusal kept as the previous exception of a stream's.
     */
    public function testACollectionAndAStreamRefusalCarryTheirViolations(): void
    {
        $class = $this->generate() . '\Widget';
        $deserializer = new DtoDeserializer();

        try {
            $deserializer->deserializeCollection(request: $this->jsonRequest('[{"name":"alpha"},{},{"name":7}]'), itemType: $class);
            $this->fail('The collection must be refused.');
        } catch (ValidationFailedException $refused) {
            $this->assertCount(count(explode("\n", $refused->getMessage())), $refused->violations());
            $this->assertStringStartsWith('Element 1:', $refused->getMessage());
        }

        try {
            iterator_to_array($deserializer->deserializeStream(
                request: Request::create(uri: '/', method: 'POST', server: ['CONTENT_TYPE' => 'application/x-ndjson'], content: "{\"name\":\"alpha\"}\n{}\n"),
                itemType: $class,
            ));
            $this->fail('The stream must be refused.');
        } catch (ValidationFailedException $refused) {
            $this->assertCount(count(explode("\n", $refused->getMessage())), $refused->violations());
            $this->assertStringStartsWith('Line 2:', $refused->getMessage());
            $this->assertInstanceOf(RuntimeException::class, $refused->getPrevious());
        }
    }

    private function jsonRequest(string $body, string $query = ''): Request
    {
        return Request::create(
            uri: '/' . $query,
            method: 'POST',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: $body,
        );
    }

    private function generate(): string
    {
        $words = ['type' => 'string', 'maxLength' => 64, 'pattern' => '^([a-zA-Z0-9]+\s?)*$'];
        $widget = ['type' => 'object', 'required' => ['name'], 'properties' => ['kind' => ['type' => 'string', 'enum' => ['widget']], 'name' => $words]];
        $integer = ['type' => 'integer'];
        $namespace = 'Aborted' . bin2hex(random_bytes(8));
        $directory = $this->root . '/' . $namespace;
        // A backtracking pattern is the case here; generation allows it.
        (new GenerateDtoCommand())->withBacktrackingPatternsAllowed()->generateFromArray(
            openApi: [
                'openapi' => '3.1.0',
                'info' => ['title' => 'Aborted', 'version' => '1.0.0'],
                'paths' => [
                    '/widgets' => ['post' => [
                        'parameters' => [['name' => 'tag', 'in' => 'query', 'schema' => $words]],
                        'requestBody' => ['content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Widget']]]],
                        'responses' => ['200' => ['description' => 'ok']],
                    ]],
                    '/crates' => ['post' => [
                        'requestBody' => ['content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Crate']]]],
                        'responses' => ['200' => ['description' => 'ok']],
                    ]],
                    '/gadgets' => ['post' => [
                        'requestBody' => ['content' => ['application/x-www-form-urlencoded' => ['schema' => ['$ref' => '#/components/schemas/Gadget']]]],
                        'responses' => ['200' => ['description' => 'ok']],
                    ]],
                ],
                'components' => ['schemas' => [
                    'Widget' => $widget,
                    'Gadget' => ['type' => 'object', 'required' => ['name'], 'properties' => ['name' => $words]],
                    'Either' => ['oneOf' => [['$ref' => '#/components/schemas/Widget'], ['$ref' => '#/components/schemas/Sprocket']]],
                    'Sprocket' => ['type' => 'object', 'required' => ['teeth'], 'properties' => ['teeth' => $integer]],
                    'Crate' => ['type' => 'object', 'required' => ['items'], 'properties' => ['label' => ['type' => 'string'], 'items' => [
                        'type' => 'array',
                        'items' => ['type' => 'object', 'properties' => ['a' => $integer, 'b' => $integer, 'c' => $integer]],
                    ]]],
                ]],
            ],
            outputDirectory: $directory,
            namespace: $namespace,
        );
        spl_autoload_register(static function (string $class) use ($namespace, $directory): void {
            $file = $directory . '/' . substr($class, strlen($namespace) + 1) . '.php';
            if (str_starts_with($class, $namespace . '\\') && is_file($file)) {
                require_once $file;
            }
        });

        return $namespace;
    }

    private function refusalOf(callable $call): string
    {
        try {
            $call();
        } catch (RuntimeException $exception) {
            return $exception->getMessage();
        }
        $this->fail('The payload must be refused.');
    }

    private function remove(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            unlink($path);
        } elseif (is_dir($path)) {
            foreach ((array)scandir($path) as $entry) {
                if ($entry !== '.' && $entry !== '..') {
                    $this->remove($path . '/' . $entry);
                }
            }
            rmdir($path);
        }
    }
}
