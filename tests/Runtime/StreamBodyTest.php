<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Runtime;

use Nyholm\Psr7\ServerRequest;
use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Service\DtoDeserializer;
use OpenapiPhpDtoGenerator\Service\DtoDeserializerPsr7;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpFoundation\Request;

/**
 * A body that is a stream of JSON values described by OpenAPI 3.2's `itemSchema` — JSON lines
 * (`application/x-ndjson`, `application/jsonl`), a JSON text sequence (`application/json-seq`) — and
 * a JSON list whose items are written in place: each gets a class for one item, and the runtime reads
 * them with `deserializeStream()` and `deserializeCollection()`.
 */
final class StreamBodyTest extends TestCase
{
    private static string $root;

    private static string $namespace;

    public static function setUpBeforeClass(): void
    {
        self::$root = sys_get_temp_dir() . '/opg-lines-' . bin2hex(random_bytes(8));
        self::$namespace = 'Lines' . bin2hex(random_bytes(8));
        $directory = self::$root . '/' . self::$namespace;
        (new GenerateDtoCommand())->generateFromArray(self::spec(), $directory, self::$namespace, 'runtime');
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

    public function testTheGeneratorNamesOneClassPerItemWrittenInPlace(): void
    {
        $files = scandir(self::$root . '/' . self::$namespace);
        self::assertIsArray($files);
        $classes = array_values(array_filter(array: array_map(
            callback: static fn(string $file): string => basename($file, '.php'),
            array: $files,
        ), callback: static fn(string $name): bool => $name !== '.' && $name !== '..'));
        sort($classes);

        self::assertSame(expected: [
            'Note',
            'RunsEventsPostQueryParams',
            'RunsEventsPostRequestRecord',
            'RunsNotesPostQueryParams',
            'RunsStepsPostQueryParams',
            'RunsStepsPostRequestLine',
            'StepsPostRequestItem',
        ], actual: $classes);
    }

    public function testLinesAreReadOneByOneKeyedByTheirNumber(): void
    {
        $lines = (new DtoDeserializer())->deserializeStream(
            request: $this->request("{\"step\":1,\"text\":\"a\"}\r\n\n  \n{\"step\":2}\n"),
            itemType: $this->class('RunsStepsPostRequestLine'),
        );

        $read = [];
        foreach ($lines as $number => $line) {
            $read[$number] = [$line->getStep(), $line->getText()];
        }

        self::assertSame([1 => [1, 'a'], 4 => [2, null]], $read);
    }

    public function testALineThatDoesNotFitStopsTheReadAfterTheLinesBeforeIt(): void
    {
        $lines = (new DtoDeserializer())->deserializeStream(
            request: $this->request("{\"step\":1}\n{\"step\":2}\n{\"text\":\"no step\"}\n{\"step\":4}\n"),
            itemType: $this->class('RunsStepsPostRequestLine'),
        );

        $read = [];
        try {
            foreach ($lines as $number => $line) {
                $read[] = $number;
            }
            self::fail('The third line must be refused.');
        } catch (RuntimeException $e) {
            self::assertStringStartsWith('Line 3: ', $e->getMessage());
            self::assertStringContainsString('step', $e->getMessage());
        }
        self::assertSame([1, 2], $read);
    }

    public function testALineThatIsNotJsonIsNamed(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Line 2 is not valid JSON');
        iterator_to_array((new DtoDeserializer())->deserializeStream(
            request: $this->request("{\"step\":1}\n{\"step\":\n"),
            itemType: $this->class('RunsStepsPostRequestLine'),
        ));
    }

    public function testAnotherContentTypeIsRefused(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('application/x-ndjson, application/jsonl or application/json-seq');
        iterator_to_array((new DtoDeserializer())->deserializeStream(
            request: $this->request("{\"step\":1}\n", 'application/json'),
            itemType: $this->class('RunsStepsPostRequestLine'),
        ));
    }

    public function testAnEmptyBodyYieldsNothing(): void
    {
        self::assertSame(expected: [], actual: iterator_to_array((new DtoDeserializer())->deserializeStream(
            request: $this->request(''),
            itemType: $this->class('RunsStepsPostRequestLine'),
        )));
    }

    public function testAReferencedLineIsReadAsItsComponent(): void
    {
        $notes = iterator_to_array((new DtoDeserializer())->deserializeStream(
            request: $this->request("{\"body\":\"first\"}\n{\"body\":\"second\"}", 'application/jsonl; charset=utf-8'),
            itemType: $this->class('Note'),
        ));

        self::assertSame('second', $notes[2]->getBody());
    }

    public function testThePathParameterBesideTheLinesIsRead(): void
    {
        $request = $this->request("{\"step\":1}\n");
        $request->attributes->set('runId', 'r-1');

        self::assertSame('r-1', (new DtoDeserializer())->deserialize($request, $this->class('RunsStepsPostQueryParams'))->getRunId());
    }

    public function testAPsr7RequestIsReadTheSameWay(): void
    {
        $request = new ServerRequest(
            method: 'POST',
            uri: '/runs/r-1/steps',
            headers: ['Content-Type' => 'application/x-ndjson'],
            body: "{\"step\":7}\n{\"step\":8}\n",
        );

        $steps = [];
        foreach ((new DtoDeserializerPsr7())->deserializeStreamPsr7($request, $this->class('RunsStepsPostRequestLine')) as $number => $line) {
            $steps[$number] = $line->getStep();
        }

        self::assertSame([1 => 7, 2 => 8], $steps);
    }

    public function testARecordSequenceIsReadOneRecordAtATime(): void
    {
        $stream = (new DtoDeserializer())->deserializeStream(
            request: $this->request("\x1E{\"step\":1}\n\x1E\n\x1E{\"step\":2,\n\"text\":\"two lines\"}\n", 'application/json-seq'),
            itemType: $this->class('RunsEventsPostRequestRecord'),
        );
        $events = [];
        foreach ($stream as $number => $event) {
            $events[$number] = [$event->getStep(), $event->getText()];
        }

        self::assertSame([1 => [1, null], 2 => [2, 'two lines']], $events);
    }

    public function testARecordThatDoesNotFitIsNamedByItsNumber(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Record 2: ');
        iterator_to_array((new DtoDeserializer())->deserializeStream(
            request: $this->request("\x1E{\"step\":1}\n\x1E{\"text\":\"no step\"}\n", 'application/json-seq'),
            itemType: $this->class('RunsEventsPostRequestRecord'),
        ));
    }

    public function testABodyLongerThanOneBlockIsSplitAcrossBlocks(): void
    {
        $body = '';
        for ($i = 1; $i <= 5000; $i++) {
            $body .= json_encode(['step' => $i, 'text' => str_repeat('x', 40)]) . "\n";
        }

        $last = null;
        $count = 0;
        foreach ((new DtoDeserializer())->deserializeStream($this->request($body), $this->class('RunsStepsPostRequestLine')) as $number => $line) {
            $count++;
            $last = [$number, $line->getStep()];
        }

        self::assertSame(5000, $count);
        self::assertSame([5000, 5000], $last);
    }

    public function testAJsonListOfItemsWrittenInPlaceIsReadIntoItsItemClass(): void
    {
        $request = $this->request('[{"step":1},{"step":2,"text":"b"}]', 'application/json');

        $steps = (new DtoDeserializer())->deserializeCollection($request, $this->class('StepsPostRequestItem'));

        self::assertCount(2, $steps);
        self::assertSame('b', $steps[1]->getText());
    }

    /**
     * @return array<string, mixed>
     */
    private static function spec(): array
    {
        $step = [
            'type' => 'object',
            'required' => ['step'],
            'properties' => ['step' => ['type' => 'integer'], 'text' => ['type' => 'string']],
        ];

        return [
            'openapi' => '3.2.0',
            'info' => ['title' => 'Runs', 'version' => '1'],
            'paths' => [
                '/runs/{runId}/steps' => [
                    'post' => [
                        'parameters' => [['name' => 'runId', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']]],
                        'requestBody' => ['content' => ['application/x-ndjson' => ['itemSchema' => $step]]],
                        'responses' => ['204' => ['description' => 'Kept']],
                    ],
                ],
                '/runs/{runId}/notes' => [
                    'post' => [
                        'parameters' => [['name' => 'runId', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']]],
                        'requestBody' => ['content' => ['application/jsonl' => ['itemSchema' => ['$ref' => '#/components/schemas/Note']]]],
                        'responses' => ['204' => ['description' => 'Kept']],
                    ],
                ],
                '/runs/{runId}/events' => [
                    'post' => [
                        'parameters' => [['name' => 'runId', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']]],
                        'requestBody' => ['content' => ['application/json-seq' => ['itemSchema' => $step]]],
                        'responses' => ['204' => ['description' => 'Kept']],
                    ],
                ],
                '/steps' => [
                    'post' => [
                        'requestBody' => ['content' => ['application/json' => ['schema' => ['type' => 'array', 'items' => $step]]]],
                        'responses' => ['204' => ['description' => 'Kept']],
                    ],
                ],
            ],
            'components' => ['schemas' => [
                'Note' => ['type' => 'object', 'required' => ['body'], 'properties' => ['body' => ['type' => 'string']]],
            ]],
        ];
    }

    private function request(string $body, string $contentType = 'application/x-ndjson'): Request
    {
        $request = new Request([], [], [], [], [], [], $body);
        $request->headers->set('Content-Type', $contentType);

        return $request;
    }

    /**
     * @return class-string
     */
    private function class(string $name): string
    {
        /** @var class-string */
        return self::$namespace . '\\' . $name;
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
