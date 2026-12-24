<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Fuzz;

use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Service\DtoDeserializer;
use OpenapiPhpDtoGenerator\Service\DtoNormalizer;
use RuntimeException;
use stdClass;
use Symfony\Component\HttpFoundation\Request;
use Throwable;

/**
 * What the 5.0 soaks share: generating many probe classes in one runtime document (bisecting down to the
 * schema that does not generate), and asking a generated class for its verdict on a JSON body together
 * with the two invariants of 5.0 beside it — a body the wire schema accepts is BUILT (building checks
 * nothing, so it cannot refuse or crash), and what the DTO holds survives a round trip: written as JSON,
 * read back and written again, it is written the same.
 *
 * A key the class does not declare is not held, so the JSON it writes may lack what `required`,
 * `minProperties` or a branch counted on — refused when read back (owner's decision for 5.0). Only what it
 * does hold must come back.
 */
final class SoakHarness
{
    public const string REF_PREFIX = '#/components/schemas/';

    /** Where each spelling puts the value: `%s` is the payload. */
    public const array SPELLINGS = [
        'inline' => '{"f":%s}',
        'component' => '{"f":%s}',
        'nested' => '{"f":{"g":%s}}',
        'item' => '{"f":[%s]}',
    ];

    public function __construct(
        private readonly string $outputDirectory,
    ) {
        if (!is_dir($outputDirectory)) {
            mkdir($outputDirectory, 0o755, true);
        }
    }

    /**
     * The four probe components of one schema, keyed by component name; the schema itself is the
     * component `Sx<index>` the `component` spelling names.
     *
     * @param array<string, mixed>|bool $schema
     * @return array<string, mixed>
     */
    public static function probes(array|bool $schema, int $index): array
    {
        return [
            'Sx' . $index => $schema,
            self::probeName('inline', $index) => self::probe($schema),
            self::probeName('component', $index) => self::probe(['$ref' => self::REF_PREFIX . 'Sx' . $index]),
            self::probeName('nested', $index) => self::probe(['type' => 'object', 'required' => ['g'], 'properties' => ['g' => $schema]]),
            self::probeName('item', $index) => self::probe(['type' => 'array', 'items' => $schema]),
        ];
    }

    public static function probeName(string $spelling, int $index): string
    {
        return 'P' . ucfirst($spelling) . 'N' . $index;
    }

    /**
     * Generates the components of every schema in one document; where that fails, in halves, down to the
     * one schema that cannot be generated — a finding of its own.
     *
     * @param array<int, array<string, mixed>> $componentsBySchema schema index => its components
     * @param array<string, mixed> $shared components every schema may name
     * @param list<int> $indexes
     * @param list<string> $findings
     * @param array<int, array<string, mixed>|bool> $schemas what a finding names
     * @return array<int, string> schema index => the namespace its probes were generated in
     */
    public function generateBisecting(
        array $componentsBySchema,
        array $shared,
        array $indexes,
        string $prefix,
        string $openApiVersion,
        array &$findings,
        array $schemas,
        string $mode = GenerateDtoCommand::ATTRIBUTE_MODE_RUNTIME,
    ): array {
        $namespace = $prefix . 'B' . $indexes[0] . 'N' . count($indexes);
        $components = $shared;
        foreach ($indexes as $index) {
            $components += $componentsBySchema[$index];
        }
        try {
            $this->generate(components: $components, namespace: $namespace, openApiVersion: $openApiVersion, mode: $mode);

            return array_fill_keys($indexes, $namespace);
        } catch (Throwable $throwable) {
            if (count($indexes) === 1) {
                $findings[] = sprintf('generation fails (%s) — %s', $throwable->getMessage(), json_encode($schemas[$indexes[0]] ?? null, JSON_UNESCAPED_SLASHES));

                return [];
            }
            $half = intdiv(count($indexes), 2);

            return $this->generateBisecting(
                componentsBySchema: $componentsBySchema,
                shared: $shared,
                indexes: array_slice($indexes, 0, $half),
                prefix: $prefix,
                openApiVersion: $openApiVersion,
                findings: $findings,
                schemas: $schemas,
                mode: $mode,
            ) + $this->generateBisecting(
                componentsBySchema: $componentsBySchema,
                shared: $shared,
                indexes: array_slice($indexes, $half),
                prefix: $prefix,
                openApiVersion: $openApiVersion,
                findings: $findings,
                schemas: $schemas,
                mode: $mode,
            );
        }
    }

    /**
     * Generates one document of these components — runtime unless `$mode` names another — and makes its
     * classes loadable.
     *
     * @param array<string, mixed> $components
     */
    public function generate(array $components, string $namespace, string $openApiVersion = '3.1.0', string $mode = GenerateDtoCommand::ATTRIBUTE_MODE_RUNTIME): void
    {
        $document = ['openapi' => $openApiVersion, 'info' => ['title' => 'T', 'version' => '1.0.0'], 'paths' => new stdClass(), 'components' => ['schemas' => $components]];
        $target = $this->outputDirectory . '/' . $namespace;
        if (!is_dir($target)) {
            mkdir($target, 0o755, true);
        }
        ob_start();
        try {
            (new GenerateDtoCommand())->generateFromArray(json_decode((string)json_encode($document, JSON_PRESERVE_ZERO_FRACTION), true), $target, $namespace, $mode);
        } finally {
            ob_end_clean();
        }
        self::assertLoadable($target);
        self::autoload(namespace: $namespace, target: $target);
    }

    /**
     * Loads the classes of `$target` by name, ignoring case as PHP does: the generator normalizes a schema
     * name (`PInlineN0` is written `PinlineN0.php`), and a path built from the name the harness asked for
     * finds that file only on a filesystem that folds case — on Linux every probe "did not exist".
     */
    public static function autoload(string $namespace, string $target): void
    {
        $files = [];
        foreach (glob($target . '/*.php') ?: [] as $file) {
            $files[strtolower(basename(path: $file, suffix: '.php'))] = $file;
        }
        spl_autoload_register(static function (string $class) use ($namespace, $files): void {
            if (str_starts_with($class, $namespace . '\\')) {
                $file = $files[strtolower(substr($class, strlen($namespace) + 1))] ?? null;
                if ($file !== null) {
                    require_once $file;
                }
            }
        });
    }

    /**
     * A generated class that extends an enum is a fatal error the moment PHP loads it, which no test can
     * catch, and one that extends a class never written fails on first use: refuse the document here
     * instead, so the bisection names the schema that wrote it.
     */
    private static function assertLoadable(string $target): void
    {
        foreach (glob($target . '/*.php') ?: [] as $file) {
            $matched = preg_match('/^(?:final |abstract |readonly )*class (\w+) extends (\w+)/m', (string)file_get_contents($file), $parts);
            if ($matched !== 1) {
                continue;
            }
            $parent = $target . '/' . $parts[2] . '.php';
            // A framework's own base class (laravel-data's `Data`) is imported, never written.
            if (!is_file($parent) && preg_match('/^use [\w\\\]+\\\\' . $parts[2] . ';$/m', (string)file_get_contents($file)) === 1) {
                continue;
            }
            if (!is_file($parent)) {
                throw new RuntimeException(sprintf('generated class %s extends %s, a class never written', $parts[1], $parts[2]));
            }
            if (preg_match('/^enum ' . $parts[2] . '\b/m', (string)file_get_contents($parent)) === 1) {
                throw new RuntimeException(sprintf('generated class %s extends the enum %s', $parts[1], $parts[2]));
            }
        }
    }

    /**
     * True or false, or what went wrong when it was no refusal: a crash while reading, or a round trip
     * that does not come back as it was written.
     */
    public function accepts(string $class, string $json): bool|string
    {
        try {
            $dto = $this->deserialize(class: $class, json: $json);
        } catch (RuntimeException $refusal) {
            // Every refusal met on the way keeps the shape of its violations (`ViolationShape`).
            $problems = ViolationShape::problems(refusal: $refusal, class: $class);

            return $problems === [] ? false : 'violation shape: ' . implode('; ', $problems);
        } catch (Throwable $throwable) {
            return $throwable::class . ': ' . $throwable->getMessage();
        }
        try {
            $written = (new DtoNormalizer())->toJson($dto);
        } catch (Throwable $throwable) {
            return 'round trip: ' . $throwable::class . ': ' . $throwable->getMessage();
        }
        try {
            $readBack = $this->deserialize(class: $class, json: $written);
        } catch (RuntimeException $refusal) {
            $problems = ViolationShape::problems(refusal: $refusal, class: $class);

            return $problems === [] ? true : 'round trip, violation shape: ' . implode('; ', $problems);
        } catch (Throwable $throwable) {
            return 'round trip: ' . $throwable::class . ': ' . $throwable->getMessage();
        }
        try {
            $again = (new DtoNormalizer())->toJson($readBack);
        } catch (Throwable $throwable) {
            return 'round trip: ' . $throwable::class . ': ' . $throwable->getMessage();
        }
        if (!self::sameJson($again, $written)) {
            return sprintf('round trip: written as %s, read back and written as %s', $written, $again);
        }

        return true;
    }

    /**
     * Whether two JSON texts hold the same value: the members of an object in any order (JSON objects are
     * unordered — a value read back as an equivalent member of a union writes its keys in that member's order),
     * a list in its own order, and a number as written.
     */
    public static function sameJson(string $left, string $right): bool
    {
        return $left === $right || self::canonical(json_decode($left, false)) === self::canonical(json_decode($right, false));
    }

    private static function canonical(mixed $value): string
    {
        if ($value instanceof stdClass) {
            $members = get_object_vars($value);
            ksort($members, SORT_STRING);

            return '{' . implode(',', array_map(static fn(string $key, mixed $member): string => json_encode($key) . ':' . self::canonical($member), array_keys($members), $members)) . '}';
        }
        if (is_array($value)) {
            return '[' . implode(',', array_map(self::canonical(...), $value)) . ']';
        }

        return (string)json_encode($value, JSON_PRESERVE_ZERO_FRACTION);
    }

    /**
     * Why the class refuses the body — the message of the refusal — or null when it does not refuse.
     */
    public function refusal(string $class, string $json): ?string
    {
        try {
            $this->deserialize(class: $class, json: $json);
        } catch (RuntimeException $exception) {
            return $exception->getMessage();
        } catch (Throwable) {
            return null;
        }

        return null;
    }

    /**
     * The generated class built from a JSON body by the real runtime deserializer.
     */
    public function deserialize(string $class, string $json): object
    {
        $request = Request::create(uri: '/', method: 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: $json);

        /** @var class-string $class */
        return (new DtoDeserializer())->deserialize($request, $class);
    }

    public static function deleteRecursively(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }
        foreach (scandir($directory) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $directory . '/' . $entry;
            is_dir($path) ? self::deleteRecursively($path) : @unlink($path);
        }
        @rmdir($directory);
    }

    /**
     * @param array<string, mixed> $value
     * @return array<string, mixed>
     */
    private static function probe(array $value): array
    {
        return ['type' => 'object', 'required' => ['f'], 'properties' => ['f' => $value]];
    }
}
