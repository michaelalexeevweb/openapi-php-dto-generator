<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Runtime;

use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Contract\ValidationFailedException;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

/**
 * `opcache.save_comments=0` drops every doc comment, and the item type of a list or map lived in the
 * `@var` docblock alone: a generated `Shelf { items: array of Widget }` hydrated a valid body with
 * `stdClass` items instead of `Widget`s, a list of enums stayed strings, dates stayed text. A generated
 * runtime DTO now carries the item type as data (`getNormalizationMap()`), so it hydrates and judges
 * alike with comments or without — checked here in a subprocess per setting, across every item shape.
 * A hand-written DTO, which has only its docblock, is refused with a message instead of read as untyped.
 */
final class DocCommentsStrippedTest extends TestCase
{
    private const string NAMESPACE = 'Sc\Stripped';
    private const string HAND_NAMESPACE = 'Sc\Handmade';

    private string $root;

    protected function setUp(): void
    {
        $this->root = (string)realpath(sys_get_temp_dir()) . '/opg-stripped-' . bin2hex(random_bytes(8));
        mkdir($this->root, 0o775, true);
    }

    protected function tearDown(): void
    {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->root, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $entry) {
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($this->root);
    }

    public function testAGeneratedDtoHydratesAndJudgesAlikeWithoutDocComments(): void
    {
        $command = new GenerateDtoCommand();
        $command->generateFromArray(openApi: self::document(), outputDirectory: $this->root . '/out', namespace: self::NAMESPACE);
        $requests = $this->requests();

        $kept = $this->hydrate(directory: $this->root . '/out', namespace: self::NAMESPACE, requests: $requests, saveComments: true);
        $stripped = $this->hydrate(directory: $this->root . '/out', namespace: self::NAMESPACE, requests: $requests, saveComments: false);

        $this->assertTrue($kept['commentsKept']);
        $this->assertSame($kept['outcomes'], $stripped['outcomes'], 'doc comments decided what a request became');

        // And what both say is right: every shape built into its classes, every bad item refused.
        $shelf = $stripped['outcomes']['shelfFull'];
        $this->assertSame('built', $shelf['verdict'], json_encode($shelf, JSON_THROW_ON_ERROR));
        $fields = $shelf['value']['fields'];
        $widget = ['class' => self::NAMESPACE . '\Widget', 'fields' => ['hue' => 'ok']];
        $this->assertSame([$widget], $fields['items']);
        $this->assertSame([[$widget]], $fields['grid']);
        $this->assertSame(['k' => $widget], $fields['tags']);
        $this->assertSame([null, $widget], $fields['gaps']);
        $this->assertSame(
            [self::NAMESPACE . '\Cat', self::NAMESPACE . '\Dog'],
            array_column($fields['pets'], 'class'),
        );
        $this->assertSame([self::NAMESPACE . '\Color::azure'], $fields['colors']);
        $this->assertSame(['DateTimeImmutable@2026-01-02T03:04:05+00:00'], $fields['stamps']);
        $this->assertSame(['DateTimeImmutable@2026-01-02T00:00:00+00:00'], $fields['days']);
        $this->assertSame('DateTimeImmutable@2026-01-02T00:00:00+00:00', $fields['day']);
        $this->assertSame(self::NAMESPACE . '\Node', $fields['tree']['fields']['children'][0]['fields']['children'][0]['class']);

        $wide = $stripped['outcomes']['wideFull']['value']['fields'] ?? [];
        $this->assertSame([$widget], $wide['items'] ?? null, 'an inherited list');
        $this->assertSame([$widget], $wide['extras'] ?? null);

        $palette = $stripped['outcomes']['paletteOk']['value']['fields'] ?? [];
        $this->assertSame([self::NAMESPACE . '\Color::azure', self::NAMESPACE . '\Color::crimson'], $palette['colors'] ?? null);
        $this->assertSame([1, 2], $palette['sizes'] ?? null);

        foreach ($stripped['outcomes'] as $name => $outcome) {
            if (str_contains($name, 'Bad')) {
                $this->assertSame('refused', $outcome['verdict'], $name);
                $this->assertSame(ValidationFailedException::class, $outcome['exception'], $name);
            }
        }
    }

    public function testAHandWrittenDtoWhoseItemTypeIsOnlyADocCommentIsRefusedWhenCommentsAreGone(): void
    {
        $directory = $this->root . '/hand';
        mkdir($directory);
        file_put_contents($directory . '/Gear.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace Sc\Handmade;

            final class Gear
            {
                public function __construct(public string $hue)
                {
                }
            }
            PHP);
        file_put_contents($directory . '/Rack.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace Sc\Handmade;

            final class Rack
            {
                /** @var array<Gear> */
                public array $gears;

                /** @param array<Gear> $gears */
                public function __construct(array $gears)
                {
                    $this->gears = $gears;
                }
            }
            PHP);
        $requests = [
            'rack' => ['class' => self::HAND_NAMESPACE . '\Rack', 'uri' => '/', 'method' => 'POST', 'body' => '{"gears":[{"hue":"ok"}]}'],
        ];

        $kept = $this->hydrate(directory: $directory, namespace: self::HAND_NAMESPACE, requests: $requests, saveComments: true);
        $stripped = $this->hydrate(directory: $directory, namespace: self::HAND_NAMESPACE, requests: $requests, saveComments: false);

        $this->assertSame('built', $kept['outcomes']['rack']['verdict']);
        $this->assertSame([['class' => self::HAND_NAMESPACE . '\Gear', 'fields' => ['hue' => 'ok']]], $kept['outcomes']['rack']['value']['fields']['gears']);

        $refusal = $stripped['outcomes']['rack'];
        $this->assertSame('refused', $refusal['verdict'], 'an untyped item was built instead of refused');
        $this->assertSame('LogicException', $refusal['exception']);
        $this->assertStringContainsString(self::HAND_NAMESPACE . '\Rack::$gears', $refusal['message']);
        $this->assertStringContainsString('opcache.save_comments', $refusal['message']);
        $this->assertStringContainsString('Regenerate', $refusal['message']);
    }

    /**
     * @param array<string, array{class: string, uri: string, method: string, body: string|null}> $requests
     * @return array{commentsKept: bool, outcomes: array<string, array<string, mixed>>}
     */
    private function hydrate(string $directory, string $namespace, array $requests, bool $saveComments): array
    {
        $requestsFile = $this->root . '/requests-' . bin2hex(random_bytes(4)) . '.json';
        file_put_contents($requestsFile, json_encode($requests, JSON_THROW_ON_ERROR));
        $command = [
            PHP_BINARY,
            '-d', 'opcache.enable_cli=1',
            '-d', 'opcache.save_comments=' . ($saveComments ? '1' : '0'),
            // OPcache leaves a file younger than this many seconds uncached — and so with its comments.
            '-d', 'opcache.file_update_protection=0',
            __DIR__ . '/SaveComments/hydrate.php',
            $directory,
            $namespace,
            $requestsFile,
        ];
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if ($process === false) {
            throw new RuntimeException('Cannot start PHP.');
        }
        $output = (string)stream_get_contents($pipes[1]);
        $errors = (string)stream_get_contents($pipes[2]);
        $exitCode = proc_close($process);
        $this->assertSame(0, $exitCode, $errors . $output);

        /** @var array{commentsKept: bool, outcomes: array<string, array<string, mixed>>} $result */
        $result = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        if (!$saveComments && $result['commentsKept']) {
            $this->markTestSkipped('This PHP keeps doc comments with opcache.save_comments=0 (no OPcache).');
        }

        return $result;
    }

    /**
     * @return array<string, array{class: string, uri: string, method: string, body: string|null}>
     */
    private function requests(): array
    {
        $full = [
            'items' => [['hue' => 'ok']],
            'grid' => [[['hue' => 'ok']]],
            'tags' => ['k' => ['hue' => 'ok']],
            'gaps' => [null, ['hue' => 'ok']],
            'pets' => [['kind' => 'cat', 'meow' => 1], ['kind' => 'dog', 'bark' => true]],
            'colors' => ['azure'],
            'stamps' => ['2026-01-02T03:04:05+00:00'],
            'days' => ['2026-01-02'],
            'day' => '2026-01-02',
            'tree' => ['label' => 'a', 'children' => [['label' => 'b', 'children' => [['label' => 'c']]]]],
        ];
        $bad = [
            'items' => [['hue' => 'x']],
            'grid' => [[['hue' => 'x']]],
            'tags' => ['k' => ['hue' => 'x']],
            'gaps' => [5],
            'pets' => [['kind' => 'cat', 'meow' => 'no']],
            'colors' => ['green'],
            'stamps' => ['nope'],
            'days' => ['2026-01-02T03:04:05Z'],
            'day' => '2026-01-02T03:04:05Z',
            'tree' => ['label' => 'a', 'children' => [['label' => 5]]],
        ];
        $body = static fn(string $class, string $uri, array $payload): array => [
            'class' => self::NAMESPACE . '\\' . $class,
            'uri' => $uri,
            'method' => 'POST',
            'body' => json_encode($payload, JSON_THROW_ON_ERROR),
        ];
        $query = static fn(string $uri): array => [
            'class' => self::NAMESPACE . '\ApiTestPaletteGetQueryParams',
            'uri' => $uri,
            'method' => 'GET',
            'body' => null,
        ];

        $requests = ['shelfFull' => $body('Shelf', '/api/test/shelf', $full)];
        foreach ($bad as $name => $value) {
            $requests['shelfBad' . ucfirst($name)] = $body('Shelf', '/api/test/shelf', ['items' => [], $name => $value]);
        }
        $requests['wideFull'] = $body('WideShelf', '/api/test/wide-shelf', [...$full, 'extras' => [['hue' => 'ok']]]);
        $requests['wideBadExtras'] = $body('WideShelf', '/api/test/wide-shelf', ['items' => [], 'extras' => [['hue' => 'x']]]);
        $requests['wideBadItems'] = $body('WideShelf', '/api/test/wide-shelf', ['items' => [['hue' => 'x']]]);
        $requests['paletteOk'] = $query('/api/test/palette?colors=azure&colors=crimson&sizes=1,2');
        $requests['paletteBadColor'] = $query('/api/test/palette?colors=green');
        $requests['paletteBadSize'] = $query('/api/test/palette?colors=azure&sizes=0');

        return $requests;
    }

    /**
     * Every item shape the deserializer types: a list, a list of lists, a map, nullable items, a union of
     * classes, enums, date-times and dates (and a date of its own), a recursive list, an inherited list and a query list of enums.
     *
     * @return array<string, mixed>
     */
    private static function document(): array
    {
        $widgetRef = ['$ref' => '#/components/schemas/Widget'];
        $body = static fn(string $schema): array => [
            'post' => [
                'requestBody' => ['required' => true, 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/' . $schema]]]],
                'responses' => ['200' => ['description' => 'ok']],
            ],
        ];

        return [
            'openapi' => '3.1.0',
            'info' => ['title' => 'stripped', 'version' => '1'],
            'paths' => [
                '/api/test/shelf' => $body('Shelf'),
                '/api/test/wide-shelf' => $body('WideShelf'),
                '/api/test/palette' => [
                    'get' => [
                        'parameters' => [
                            ['name' => 'colors', 'in' => 'query', 'required' => true, 'schema' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Color']]],
                            ['name' => 'sizes', 'in' => 'query', 'style' => 'form', 'explode' => false, 'schema' => ['type' => 'array', 'items' => ['type' => 'integer', 'minimum' => 1]]],
                        ],
                        'responses' => ['200' => ['description' => 'ok']],
                    ],
                ],
            ],
            'components' => [
                'schemas' => [
                    'Widget' => ['type' => 'object', 'required' => ['hue'], 'properties' => ['hue' => ['type' => 'string', 'minLength' => 2]]],
                    'Color' => ['type' => 'string', 'enum' => ['crimson', 'azure']],
                    'Cat' => ['type' => 'object', 'required' => ['kind', 'meow'], 'properties' => ['kind' => ['type' => 'string', 'const' => 'cat'], 'meow' => ['type' => 'integer']]],
                    'Dog' => ['type' => 'object', 'required' => ['kind', 'bark'], 'properties' => ['kind' => ['type' => 'string', 'const' => 'dog'], 'bark' => ['type' => 'boolean']]],
                    'Pet' => [
                        'oneOf' => [['$ref' => '#/components/schemas/Cat'], ['$ref' => '#/components/schemas/Dog']],
                        'discriminator' => ['propertyName' => 'kind', 'mapping' => ['cat' => '#/components/schemas/Cat', 'dog' => '#/components/schemas/Dog']],
                    ],
                    'Node' => [
                        'type' => 'object',
                        'required' => ['label'],
                        'properties' => ['label' => ['type' => 'string'], 'children' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Node']]],
                    ],
                    'Shelf' => [
                        'type' => 'object',
                        'required' => ['items'],
                        'properties' => [
                            'items' => ['type' => 'array', 'items' => $widgetRef],
                            'grid' => ['type' => 'array', 'items' => ['type' => 'array', 'items' => $widgetRef]],
                            'tags' => ['type' => 'object', 'additionalProperties' => $widgetRef],
                            'gaps' => ['type' => 'array', 'items' => ['oneOf' => [$widgetRef, ['type' => 'null']]]],
                            'pets' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Pet']],
                            'colors' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Color']],
                            'stamps' => ['type' => 'array', 'items' => ['type' => 'string', 'format' => 'date-time']],
                            'days' => ['type' => 'array', 'items' => ['type' => 'string', 'format' => 'date']],
                            'day' => ['type' => 'string', 'format' => 'date'],
                            'tree' => ['$ref' => '#/components/schemas/Node'],
                        ],
                    ],
                    'WideShelf' => [
                        'allOf' => [
                            ['$ref' => '#/components/schemas/Shelf'],
                            ['type' => 'object', 'properties' => ['extras' => ['type' => 'array', 'items' => $widgetRef]]],
                        ],
                    ],
                ],
            ],
        ];
    }
}
