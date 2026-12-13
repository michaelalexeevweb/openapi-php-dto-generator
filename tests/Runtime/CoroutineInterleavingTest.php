<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Runtime;

use Fiber;
use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Service\DtoDeserializer;
use OpenapiPhpDtoGenerator\Service\DtoNormalizer;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Throwable;

/**
 * Swoole runs the requests of one process as coroutines and switches between them at I/O — with its file
 * hooks on, at a `file_get_contents()` too. The deserializer does one such read: the first time it meets
 * a class whose docblocks name an item class, it reads the class's source for its `use` imports.
 *
 * A container hands every coroutine the same `DtoDeserializer`, and one call keeps state on it while it
 * runs — whether the body was decoded by itself (an empty `[]` is then a JSON array), the open union
 * trials. A second request starting while the first one waited on that read, and itself waiting on
 * another, outlived the first one's call: the first one put the state back as it found it, and the
 * second one went on with someone else's — `[]` for an object went through.
 *
 * Each public call now runs on its own copy of the service. Fibers stand in for coroutines here: the
 * class files are read through a stream wrapper that suspends the fiber reading them.
 */
final class CoroutineInterleavingTest extends TestCase
{
    private const string SCHEME = 'opgcoroutine';

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/opg-coroutine-' . bin2hex(random_bytes(6));
        if (!in_array(self::SCHEME, stream_get_wrappers(), true)) {
            stream_wrapper_register(self::SCHEME, SuspendingFileStream::class);
        }
    }

    protected function tearDown(): void
    {
        foreach (glob($this->root . '/*.php') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->root);
        SuspendingFileStream::$suspendOn = [];
    }

    public function testARequestThatOutlivesAnotherOnTheSameServiceKeepsItsOwnState(): void
    {
        $namespace = 'Coroutine' . bin2hex(random_bytes(6));
        $tag = ['type' => 'object', 'required' => ['name'], 'properties' => ['name' => ['type' => 'string']]];
        $listOfTags = ['type' => 'object', 'properties' => [
            'tags' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Tag']],
        ]];
        (new GenerateDtoCommand())->generateFromArray(
            openApi: [
                'openapi' => '3.0.3',
                'info' => ['title' => 'T', 'version' => '1.0.0'],
                'paths' => [],
                'components' => ['schemas' => [
                    'Tag' => $tag,
                    // A nested class is first met while the body is being cast, its docblock names `Tag`.
                    'AlphaInner' => $listOfTags,
                    'BetaInner' => $listOfTags,
                    'Alpha' => ['type' => 'object', 'properties' => ['inner' => ['$ref' => '#/components/schemas/AlphaInner']]],
                    'Beta' => ['type' => 'object', 'properties' => [
                        'inner' => ['$ref' => '#/components/schemas/BetaInner'],
                        'tagsByName' => ['type' => 'object', 'additionalProperties' => ['$ref' => '#/components/schemas/Tag']],
                    ]],
                ]],
            ],
            outputDirectory: $this->root,
            namespace: $namespace,
        );
        // Loaded through the wrapper, so the deserializer reads the source back through it too.
        foreach (['Tag', 'AlphaInner', 'BetaInner', 'Alpha', 'Beta'] as $class) {
            require self::SCHEME . '://' . $this->root . '/' . $class . '.php';
        }
        $alpha = $namespace . '\Alpha';
        $beta = $namespace . '\Beta';
        // 5.0: a `[]` for the map is refused by the wire schema before anything is built, so the state a
        // request keeps while it builds is watched on what it writes back: the empty map `{}` as an object.
        $betaBody = '{"inner":{"tags":[{"name":"ab"}]},"tagsByName":{}}';

        $deserializer = new DtoDeserializer();
        $outcome = static function (string $class, string $json) use ($deserializer): string {
            $request = Request::create(uri: '/', method: 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: $json);
            try {
                $dto = $deserializer->deserialize(request: $request, dtoClass: $class);

                return 'built ' . (new DtoNormalizer())->toJson($dto);
            } catch (Throwable $e) {
                return $e->getMessage();
            }
        };

        SuspendingFileStream::$suspendOn = [$this->root . '/AlphaInner.php', $this->root . '/BetaInner.php'];
        $first = new Fiber(static fn(): string => $outcome($alpha, '{"inner":{"tags":[{"name":"ab"}]}}'));
        $second = new Fiber(static fn(): string => $outcome($beta, $betaBody));

        // The first request waits on its read; the second starts, and waits on its own; the first ends.
        $first->start();
        $this->assertTrue($first->isSuspended(), 'the first request waits on the class source');
        $second->start();
        $this->assertTrue($second->isSuspended(), 'the second request waits on the class source');
        $first->resume();
        $this->assertSame('built {"inner":{"tags":[{"name":"ab"}]}}', $first->getReturn());
        $second->resume();

        $this->assertSame('built ' . $betaBody, $second->getReturn());
        // What the same request gets alone.
        $this->assertSame('built ' . $betaBody, $outcome($beta, $betaBody));
    }
}

/**
 * A plain file stream that suspends the running fiber when it opens one of the listed files — the point
 * where a coroutine runtime with file hooks may switch.
 */
final class SuspendingFileStream
{
    /** @var list<string> */
    public static array $suspendOn = [];

    /** @var resource|null */
    public $context;

    /** @var resource|null */
    private $handle;

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        $file = substr($path, strlen('opgcoroutine://'));
        $handle = fopen($file, $mode);
        if ($handle === false) {
            return false;
        }
        $this->handle = $handle;
        // The classes are included before any fiber runs: only the deserializer's read suspends.
        if (in_array($file, self::$suspendOn, true) && Fiber::getCurrent() !== null) {
            self::$suspendOn = array_values(array_diff(self::$suspendOn, [$file]));
            Fiber::suspend();
        }

        return true;
    }

    public function stream_read(int $count): string|false
    {
        return $this->handle === null ? false : fread($this->handle, max(1, $count));
    }

    public function stream_eof(): bool
    {
        return $this->handle === null || feof($this->handle);
    }

    /**
     * @return array<int|string, int>|false
     */
    public function stream_stat(): array|false
    {
        return $this->handle === null ? false : fstat($this->handle);
    }

    /**
     * @return array<int|string, int>|false
     */
    public function url_stat(string $path, int $flags): array|false
    {
        $file = substr($path, strlen('opgcoroutine://'));

        return is_file($file) ? stat($file) : false;
    }

    public function stream_set_option(int $option, int $arg1, ?int $arg2): bool
    {
        return false;
    }

    public function stream_close(): void
    {
        if ($this->handle !== null) {
            fclose($this->handle);
        }
    }
}
