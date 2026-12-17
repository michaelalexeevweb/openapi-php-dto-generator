<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Fuzz;

use BackedEnum;
use Closure;
use DateTimeInterface;
use Illuminate\Container\Container;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Request as LaravelRequest;
use Illuminate\Routing\Route;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory;
use Illuminate\Validation\ValidationException;
use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Service\DtoDeserializer;
use OpenapiPhpDtoGenerator\Service\DtoNormalizer;
use OpenapiPhpDtoGenerator\Tests\GenerationMode;
use OpenapiPhpDtoGenerator\Tests\LaravelData\LaravelDataContainer;
use OpenapiPhpDtoGenerator\Tests\Yii3\Yii3Container;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver\RequestPayloadValueResolver;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;
use Symfony\Component\HttpKernel\Event\ControllerArgumentsEvent;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\PropertyInfo\Extractor\PhpDocExtractor;
use Symfony\Component\PropertyInfo\Extractor\ReflectionExtractor;
use Symfony\Component\PropertyInfo\PropertyInfoExtractor;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactory;
use Symfony\Component\Serializer\Mapping\Loader\AttributeLoader;
use Symfony\Component\Serializer\NameConverter\MetadataAwareNameConverter;
use Symfony\Component\Serializer\Normalizer\ArrayDenormalizer;
use Symfony\Component\Serializer\Normalizer\BackedEnumNormalizer;
use Symfony\Component\Serializer\Normalizer\DateTimeNormalizer;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;
use Symfony\Component\Validator\Validation;
use Throwable;

/**
 * Query, path, header and cookie parameters through every mode's own request entry, runtime the reference: a random set of optional
 * and required parameters — numbers, booleans, enums, dates, strings with a `format`, a `pattern` or a
 * `minLength`, lists in their `style`, a `default`, a `description`, an `allowEmptyValue` — and random query
 * strings for it: absent, empty, valid, invalid. Every mode must accept what runtime accepts, refuse what it
 * refuses, and hold the same values — but where a framework step that runs before any generated code reads
 * the value its own way, as README.support-matrix documents ({@see excused()}).
 *
 * The parameters a form sends were found one report at a time — an empty enum filter, a defaulted one, a
 * uuid one (5.3.2, 5.3.3); this finds them before a release does.
 *
 *     SOAK_SCHEMAS=500 SOAK_SEED=7 vendor/bin/phpunit tests/Fuzz/ParameterSoakTest.php
 */
#[Group('fuzz')]
#[RunTestsInSeparateProcesses]
final class ParameterSoakTest extends TestCase
{
    private const int DEFAULT_SCHEMAS = 24;
    private const int DEFAULT_BATCH = 8;
    private const int REQUESTS = 16;

    private const string UUID = '3f2504e0-4f89-41d3-9a0c-0305e82c3301';

    private string $outputDirectory;

    protected function setUp(): void
    {
        $this->outputDirectory = __DIR__ . '/output-parameter-soak';
    }

    protected function tearDown(): void
    {
        SoakHarness::deleteRecursively($this->outputDirectory);
    }

    #[DataProvider('batches')]
    public function testEveryModeReadsAQueryAsRuntimeDoes(int $seed, int $count): void
    {
        $findings = [];
        for ($document = 0; $document < $count; $document++) {
            mt_srand($seed + $document);
            $location = self::location();
            $parameters = self::parameters($location);
            $requests = [];
            for ($request = 0; $request < self::REQUESTS; $request++) {
                $requests[] = self::query(parameters: $parameters, location: $location);
            }
            mt_srand();

            // A header or a cookie reaches a DTO in runtime and laravel only; symfony, laravel-data and yii3 bind none.
            $modes = in_array($location, ['header', 'cookie'], true) ? [GenerationMode::Runtime, GenerationMode::Laravel] : GenerationMode::cases();
            $outcomes = [];
            foreach ($modes as $mode) {
                $class = $this->generate(parameters: $parameters, mode: $mode, key: $seed . '-' . $document, location: $location);
                foreach ($requests as $index => $values) {
                    $outcomes[$mode->value][$index] = $this->outcome(mode: $mode, class: $class, values: $values, parameters: $parameters, location: $location);
                }
            }

            foreach ($requests as $index => $values) {
                $reference = $outcomes[GenerationMode::Runtime->value][$index];
                foreach ($modes as $mode) {
                    $actual = $outcomes[$mode->value][$index];
                    if ($mode === GenerationMode::Runtime || $actual === $reference || self::excused(mode: $mode, query: $values, parameters: $parameters, reference: $reference, actual: $actual)) {
                        continue;
                    }
                    $findings[] = sprintf(
                        "%s %s ?%s\n    runtime: %s\n    %s: %s\n    parameters: %s",
                        $mode->value,
                        $location,
                        self::queryString($values),
                        json_encode($reference),
                        $mode->value,
                        json_encode($actual),
                        json_encode(array_map(static fn(array $parameter): array => $parameter['spec'], $parameters)),
                    );
                }
            }
        }

        $report = getenv('SOAK_REPORT');
        if (is_string($report) && $report !== '' && $findings !== []) {
            file_put_contents($report, implode("\n", $findings) . "\n", FILE_APPEND);
        }
        $this->assertSame([], array_slice($findings, 0, 10), sprintf('%d finding(s)', count($findings)));
    }

    /**
     * @return iterable<string, array{int, int}>
     */
    public static function batches(): iterable
    {
        $total = (int)(getenv('SOAK_SCHEMAS') ?: self::DEFAULT_SCHEMAS);
        $size = max(1, (int)(getenv('SOAK_BATCH') ?: self::DEFAULT_BATCH));
        $seed = (int)(getenv('SOAK_SEED') ?: 1);
        for ($first = 0; $first < $total; $first += $size) {
            yield sprintf('seed %d, documents %d-%d', $seed, $first, min($total, $first + $size) - 1) => [$seed * 1_000_003 + $first, min($size, $total - $first)];
        }
    }

    /**
     * Where a document's parameters are: the query most often, the path, a header. `SOAK_LOCATION` pins one.
     */
    private static function location(): string
    {
        $pinned = getenv('SOAK_LOCATION');
        if (is_string($pinned) && in_array($pinned, ['query', 'path', 'header', 'cookie'], true)) {
            return $pinned;
        }
        $draw = mt_rand(0, 11);

        return $draw <= 5 ? 'query' : ($draw <= 8 ? 'path' : ($draw <= 10 ? 'header' : 'cookie'));
    }

    /**
     * A random parameter list: three to six parameters, named `p0`, `p1`, …
     *
     * @return list<array{name: string, kind: string, spec: array<string, mixed>}>
     */
    private static function parameters(string $location): array
    {
        $parameters = [];
        // `SOAK_SINGLE=1`: one parameter a document, so a finding names its one cause.
        $count = getenv('SOAK_SINGLE') === '1' ? 1 : mt_rand(3, 6);
        for ($index = 0; $index < $count; $index++) {
            // A path or a header carries a list joined by commas (`simple`), never one value per key.
            $kinds = $location === 'query'
                ? ['int', 'number', 'boolean', 'enum', 'string', 'uuid', 'date', 'pattern', 'minLength', 'intList', 'delimitedList', 'enumList', 'boolList', 'dateTime', 'email', 'boundedNumber']
                : ['int', 'number', 'boolean', 'enum', 'string', 'uuid', 'date', 'pattern', 'minLength', 'delimitedList', 'dateTime', 'email', 'boundedNumber'];
            $kind = $kinds[mt_rand(0, count($kinds) - 1)];
            $schema = match ($kind) {
                'int' => ['type' => 'integer'] + (mt_rand(0, 1) === 1 ? ['minimum' => 1, 'maximum' => 50] : []),
                'number' => ['type' => 'number'],
                'boolean' => ['type' => 'boolean'],
                'enum' => ['type' => 'string', 'enum' => ['red', 'blue']],
                'string' => ['type' => 'string'],
                'uuid' => ['type' => 'string', 'format' => 'uuid'],
                'date' => ['type' => 'string', 'format' => 'date'],
                'pattern' => ['type' => 'string', 'pattern' => '^[0-9]{3}$'],
                'minLength' => ['type' => 'string', 'minLength' => 3],
                'intList', 'delimitedList' => ['type' => 'array', 'items' => ['type' => 'integer']],
                'enumList' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => ['red', 'blue']]],
                'boolList' => ['type' => 'array', 'items' => ['type' => 'boolean']],
                'dateTime' => ['type' => 'string', 'format' => 'date-time'],
                'email' => ['type' => 'string', 'format' => 'email'],
                'boundedNumber' => ['type' => 'number', 'exclusiveMinimum' => 0, 'maximum' => 10, 'multipleOf' => 0.5],
            };
            $isList = in_array($kind, ['intList', 'delimitedList', 'enumList', 'boolList'], true);
            if (!$isList && mt_rand(0, 4) === 0) {
                $schema['default'] = self::validValue($kind);
                $schema['default'] = match ($kind) {
                    'int' => 7,
                    'number' => 2.5,
                    'boolean' => true,
                    default => $schema['default'],
                };
            }
            if (!$isList && mt_rand(0, 6) === 0) {
                $schema['nullable'] = true;
            }
            $name = 'p' . $index;
            if ($location === 'path') {
                // A path parameter is required by definition, and a default means nothing for it.
                $schema = array_diff_key($schema, ['default' => true]);
            }
            $spec = ['name' => $name, 'in' => $location, 'required' => $location === 'path' || mt_rand(0, 5) === 0, 'schema' => $schema];
            if (mt_rand(0, 1) === 1) {
                $spec['description'] = 'Parameter ' . $index;
            }
            if ($location === 'query' && mt_rand(0, 9) === 0) {
                $spec['allowEmptyValue'] = (bool)mt_rand(0, 1);
            }
            if ($kind === 'delimitedList' && $location === 'query') {
                $spec['style'] = 'form';
                $spec['explode'] = false;
            }
            $parameters[] = ['name' => $name, 'kind' => $kind, 'spec' => $spec];
        }

        return $parameters;
    }

    private static function validValue(string $kind): string
    {
        return match ($kind) {
            'int' => (string)mt_rand(1, 50),
            'number' => ['2.5', '3', '-1.25'][mt_rand(0, 2)],
            'boolean' => ['true', 'false', '1', '0'][mt_rand(0, 3)],
            'enum' => ['red', 'blue'][mt_rand(0, 1)],
            'string' => ['abc', 'x y'][mt_rand(0, 1)],
            'uuid' => self::UUID,
            'date' => '2024-02-29',
            'pattern' => '123',
            'minLength' => 'abcd',
            'intList' => (string)mt_rand(1, 9),
            'delimitedList' => mt_rand(1, 9) . ',' . mt_rand(1, 9),
            'enumList' => ['red', 'blue'][mt_rand(0, 1)],
            'boolList' => ['true', 'false', '1'][mt_rand(0, 2)],
            'dateTime' => ['2024-01-02T03:04:05Z', '2024-01-02T03:04:05+02:00'][mt_rand(0, 1)],
            'email' => 'ann@example.com',
            'boundedNumber' => ['0.5', '10', '2.5'][mt_rand(0, 2)],
            default => 'a',
        };
    }

    private static function invalidValue(string $kind): string
    {
        return match ($kind) {
            'int' => ['x', '1.5', '99'][mt_rand(0, 2)],
            'number' => ['abc', '1e'][mt_rand(0, 1)],
            'boolean' => ['yes', 'x'][mt_rand(0, 1)],
            'enum' => 'green',
            'uuid' => 'nope',
            'date' => ['2024-13-45', 'x'][mt_rand(0, 1)],
            'pattern' => '12a',
            'minLength' => 'ab',
            'intList', 'delimitedList' => 'x',
            'enumList' => 'green',
            'boolList' => 'maybe',
            'dateTime' => ['2024-01-02', 'yesterday'][mt_rand(0, 1)],
            'email' => 'not an email',
            'boundedNumber' => ['0', '10.5', '0.3'][mt_rand(0, 2)],
            default => '',
        };
    }

    /**
     * One request's values: each parameter absent, empty, valid or invalid (a path one valid or invalid). A query
     * value is sometimes in a PHP list form (5.3.6): `p[]=v`, `p[]=` or `p[k]=v`, the shape of a client that
     * sends a list where one value is asked — or of an exploded list, where it is the natural one. yii3 read
     * `?flag[]=false` as `true` and no request of this soak ever had that shape.
     *
     * @param list<array{name: string, kind: string, spec: array<string, mixed>}> $parameters
     * @return array<string, string|array<array-key, string>>
     */
    private static function query(array $parameters, string $location): array
    {
        $query = [];
        foreach ($parameters as $parameter) {
            // A path segment is always there, and never empty: the route would not match.
            $choice = $location === 'path' ? mt_rand(5, 9) : mt_rand(0, 9);
            if ($choice <= 2) {
                continue;
            }
            $value = match (true) {
                $choice <= 4 => '',
                $choice <= 7 => self::validValue($parameter['kind']),
                default => self::invalidValue($parameter['kind']),
            };
            // A path segment is never empty: a string has no other invalid value to send there.
            $query[$parameter['name']] = $location === 'path' && $value === '' ? self::validValue($parameter['kind']) : $value;
            if ($location === 'query' && mt_rand(0, 7) === 0) {
                $query[$parameter['name']] = match (mt_rand(0, 3)) {
                    0 => [$value],
                    1 => [$value, self::validValue($parameter['kind'])],
                    2 => [''],
                    default => ['k' => $value],
                };
            }
        }

        return $query;
    }

    /**
     * @param array<string, string|array<array-key, string>> $query
     */
    private static function queryString(array $query): string
    {
        $pairs = [];
        foreach ($query as $name => $value) {
            if (!is_array($value)) {
                $pairs[] = $name . '=' . rawurlencode($value);

                continue;
            }
            foreach ($value as $key => $item) {
                $pairs[] = $name . (is_int($key) ? '[]' : '[' . $key . ']') . '=' . rawurlencode($item);
            }
        }

        return implode('&', $pairs);
    }

    /**
     * The query as PHP parses the URL — what yii3's request hands the hydrator.
     *
     * @param array<string, string|array<array-key, string>> $query
     * @return array<string, mixed>
     */
    private static function parsedQuery(array $query): array
    {
        parse_str(self::queryString($query), $parsed);

        return $parsed;
    }

    /**
     * The framework steps README.support-matrix documents, which run before any generated code: Symfony's
     * serializer reads an empty query boolean as false; the yii3 hydrator casts an empty number, boolean or
     * date before the rules see it, and refuses it; yii3 splits a delimited list with `preg_split()`.
     *
     * @param array<string, string|array<array-key, string>> $query
     * @param list<array{name: string, kind: string, spec: array<string, mixed>}> $parameters
     * @param array<string, mixed>|string $reference
     * @param array<string, mixed>|string $actual
     */
    private static function excused(GenerationMode $mode, array $query, array $parameters, array|string $reference, array|string $actual): bool
    {
        $excusedNames = [];
        foreach ($parameters as $parameter) {
            $value = $query[$parameter['name']] ?? null;
            $requiredNullable = ($parameter['spec']['required'] ?? false) === true && ($parameter['spec']['schema']['nullable'] ?? false) === true;
            // An optional query parameter without `allowEmptyValue`: its empty value is one not sent, in every mode.
            $emptyIsNotSent = ($parameter['spec']['in'] ?? null) === 'query'
                && ($parameter['spec']['required'] ?? false) !== true
                && !array_key_exists('allowEmptyValue', $parameter['spec']);
            // yii3 drops an empty item of an exploded list whose items may be empty — a boolean one here: runtime
            // reads `?flags[]=` as `[false]` (README.support-matrix). An item that cannot be empty is refused (5.3.6).
            if ($mode === GenerationMode::Yii3 && $parameter['kind'] === 'boolList' && is_array($value) && in_array('', $value, true)) {
                $excusedNames[] = $parameter['name'];

                continue;
            }
            if (is_string($value) && self::documented(mode: $mode, kind: $parameter['kind'], value: $value, requiredNullable: $requiredNullable, emptyIsNotSent: $emptyIsNotSent)) {
                $excusedNames[] = $parameter['name'];
            }
        }
        if ($excusedNames === []) {
            return false;
        }
        // Refused where runtime accepted, or a different value only for the excused names.
        if (is_string($actual) || is_string($reference)) {
            return $actual === 'refused' || $reference === 'refused';
        }
        foreach ($reference as $name => $value) {
            if (($actual[$name] ?? null) !== $value && !in_array($name, $excusedNames, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * A reading README.support-matrix documents for the mode: Symfony's serializer reads an empty query boolean
     * as false where the DTO does not read it itself — a required one, or one with `allowEmptyValue` (5.3.5:
     * an optional one is a string the DTO reads) — and any unreadable value of a required nullable one, and parses an impossible date (`2024-13-45`) into the next valid one; the yii3 hydrator casts an
     * empty number, boolean or date before the rules see it, and refuses it, and splits a delimited list with
     * `preg_split()`.
     */
    private static function documented(GenerationMode $mode, string $kind, string $value, bool $requiredNullable, bool $emptyIsNotSent): bool
    {
        return match ($mode) {
            GenerationMode::Symfony => ($kind === 'boolean' && (($value === '' && !$emptyIsNotSent) || $requiredNullable))
                || ($kind === 'date' && $value !== '' && $value !== '2024-02-29')
                // A loose date-time (`yesterday`, `2024-01-02`): PHP's parser takes it before any constraint.
                || ($kind === 'dateTime' && in_array($value, ['2024-01-02', 'yesterday'], true)),
            // yiisoft reads a list before any rule, so `allowEmptyValue: false` cannot refuse its `?ids=` either.
            GenerationMode::Yii3 => $value === '' && in_array($kind, ['int', 'number', 'boundedNumber', 'boolean', 'date', 'dateTime', 'delimitedList', 'intList', 'enumList', 'boolList'], true),
            default => false,
        };
    }

    /**
     * @param list<array{name: string, kind: string, spec: array<string, mixed>}> $parameters
     * @return class-string
     */
    private function generate(array $parameters, GenerationMode $mode, string $key, string $location): string
    {
        $namespace = 'ParamSoak' . ucfirst(str_replace('-', '', $mode->value)) . substr(md5($key), 0, 10);
        $target = $this->outputDirectory . '/' . $namespace;
        if ($mode === GenerationMode::Laravel && !class_exists(FormRequest::class)) {
            require_once dirname(__DIR__) . '/Laravel/Stub/form-request.php';
        }
        if ($mode === GenerationMode::LaravelData) {
            LaravelDataContainer::boot();
        }
        $generator = new GenerateDtoCommand();
        // Symfony binds no path parameter itself: README.symfony's resolver reads the `<Op>PathParams` DTO.
        $generator->symfonyPathParams = true;
        ob_start();
        try {
            $generator->generateFromArray(
                openApi: [
                    'openapi' => '3.0.3',
                    'info' => ['title' => 'T', 'version' => '1.0.0'],
                    'paths' => [self::pathTemplate($parameters, $location) => ['get' => [
                        'parameters' => array_map(static fn(array $parameter): array => $parameter['spec'], $parameters),
                        'responses' => ['204' => ['description' => 'none']],
                    ]]],
                ],
                outputDirectory: $target,
                namespace: $namespace,
                mode: $mode->value,
            );
        } finally {
            ob_end_clean();
        }
        SoakHarness::autoload(namespace: $namespace, target: $target);
        foreach (glob($target . '/*.php') ?: [] as $file) {
            require_once $file;
        }

        /** @var class-string $class */
        $class = $namespace . ($mode === GenerationMode::Symfony && $location === 'path' ? '\ItemsGetPathParams' : '\ItemsGetQueryParams');

        return $class;
    }

    /**
     * `/items`, or `/items/{p0}/{p1}` for path parameters.
     *
     * @param list<array{name: string, kind: string, spec: array<string, mixed>}> $parameters
     */
    private static function pathTemplate(array $parameters, string $location): string
    {
        if ($location !== 'path') {
            return '/items';
        }

        return '/items/' . implode('/', array_map(static fn(array $parameter): string => '{' . $parameter['name'] . '}', $parameters));
    }

    /**
     * What the mode does with the request: `'refused'`, or each parameter's value as JSON would carry it.
     *
     * @param class-string $class
     * @param array<string, string|array<array-key, string>> $values a path, header or cookie value is a string
     * @param list<array{name: string, kind: string, spec: array<string, mixed>}> $parameters
     * @return array<string, mixed>|string
     */
    private function outcome(GenerationMode $mode, string $class, array $values, array $parameters, string $location): array|string
    {
        $uri = match ($location) {
            'path' => '/items/' . implode('/', array_map(static fn(array $parameter): string => rawurlencode($values[$parameter['name']]), $parameters)),
            'query' => '/items' . ($values === [] ? '' : '?' . self::queryString($values)),
            default => '/items',
        };
        $headers = [];
        if ($location === 'header') {
            foreach ($values as $name => $value) {
                $headers['HTTP_' . strtoupper($name)] = $value;
            }
        }
        $cookies = $location === 'cookie' ? $values : [];
        $route = $location === 'path' ? ltrim(self::pathTemplate($parameters, $location), '/') : 'items';
        try {
            $read = match ($mode) {
                GenerationMode::Runtime => $this->runtimeRead(class: $class, uri: $uri, attributes: $location === 'path' ? $values : [], headers: $headers, cookies: $cookies),
                GenerationMode::Symfony => $location === 'path' ? $this->symfonyPathRead($class, $values) : $this->symfonyRead($class, $uri),
                GenerationMode::Laravel => $this->laravelRead(class: $class, uri: $uri, route: $route, headers: $headers, cookies: $cookies),
                GenerationMode::LaravelData => $this->laravelDataRead(class: $class, uri: $uri, route: $route),
                GenerationMode::Yii3 => $this->yii3Read(class: $class, query: $location === 'query' ? self::parsedQuery($values) : [], attributes: $location === 'path' ? $values : []),
            };
        } catch (Throwable $crash) {
            return 'crashed: ' . $crash::class . ': ' . $crash->getMessage();
        }
        if ($read === null) {
            return 'refused';
        }
        $held = [];
        foreach ($parameters as $parameter) {
            $held[$parameter['name']] = self::plain(value: $read($parameter['name']), kind: $parameter['kind']);
        }

        return $held;
    }

    /**
     * A held value as JSON carries it: an enum by its value, a date as `Y-m-d`, a number as a float.
     */
    private static function plain(mixed $value, string $kind): mixed
    {
        if (is_object($value) && !$value instanceof BackedEnum && !$value instanceof DateTimeInterface) {
            // laravel-data's `Optional`: not sent.
            return null;
        }

        return match (true) {
            $value instanceof BackedEnum => $value->value,
            $value instanceof DateTimeInterface => $value->format($kind === 'dateTime' ? 'Y-m-d\TH:i:sP' : 'Y-m-d'),
            in_array($kind, ['number', 'boundedNumber'], true) && (is_int($value) || is_float($value)) => (float)$value,
            is_array($value) => array_values(array_map(
                static fn(mixed $item): mixed => $item instanceof BackedEnum ? $item->value : (is_string($item) && is_numeric($item) ? (int)$item : $item),
                $value,
            )),
            default => $value,
        };
    }

    /**
     * @param class-string $class
     * @param array<string, string> $attributes the route's parameters
     * @param array<string, string> $headers
     * @param array<string, string> $cookies
     * @return (Closure(string): mixed)|null
     */
    private function runtimeRead(string $class, string $uri, array $attributes, array $headers, array $cookies): ?Closure
    {
        $request = Request::create(uri: $uri, method: 'GET', cookies: $cookies, server: $headers);
        foreach ($attributes as $name => $value) {
            $request->attributes->set($name, $value);
        }
        try {
            $dto = (new DtoDeserializer())->deserialize($request, $class);
            (new DtoNormalizer())->validateAndNormalizeToArray($dto);
        } catch (RuntimeException) {
            return null;
        }

        return static fn(string $name): mixed => $dto->{'get' . ucfirst($name)}();
    }

    /**
     * Through `#[MapQueryString]`, with the type extractors in FrameworkBundle's order: the docblock first.
     *
     * @param class-string $class
     * @return (Closure(string): mixed)|null
     */
    private function symfonyRead(string $class, string $uri): ?Closure
    {
        $metadata = new ClassMetadataFactory(new AttributeLoader());
        $reflection = new ReflectionExtractor();
        $serializer = new Serializer(
            normalizers: [
                new BackedEnumNormalizer(),
                new DateTimeNormalizer(),
                new ObjectNormalizer(
                    classMetadataFactory: $metadata,
                    nameConverter: new MetadataAwareNameConverter($metadata),
                    propertyTypeExtractor: new PropertyInfoExtractor([$reflection], [new PhpDocExtractor(), $reflection], [], [$reflection], [$reflection]),
                ),
                new ArrayDenormalizer(),
            ],
            encoders: [new JsonEncoder()],
        );
        $attribute = new MapQueryString();
        $attribute->metadata = new ArgumentMetadata('query', $class, false, false, null, false, [$attribute]);
        $kernel = new class implements HttpKernelInterface {
            public function handle(Request $request, int $type = self::MAIN_REQUEST, bool $catch = true): Response
            {
                return new Response();
            }
        };
        $event = new ControllerArgumentsEvent(
            kernel: $kernel,
            controller: static fn(): null => null,
            arguments: [$attribute],
            request: Request::create($uri),
            requestType: HttpKernelInterface::MAIN_REQUEST,
        );
        try {
            (new RequestPayloadValueResolver(serializer: $serializer, validator: Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator()))->onKernelControllerArguments($event);
        } catch (HttpException) {
            return null;
        }
        $dto = $event->getArguments()[0];

        return static fn(string $name): mixed => $dto->{'get' . ucfirst($name)}();
    }

    /**
     * Through README.symfony's path parameter resolver, read out of the README as the parity tests read it.
     *
     * @param class-string $class
     * @param array<string, string> $values
     * @return (Closure(string): mixed)|null
     */
    private function symfonyPathRead(string $class, array $values): ?Closure
    {
        $metadata = new ClassMetadataFactory(new AttributeLoader());
        $reflection = new ReflectionExtractor();
        $serializer = new Serializer(
            normalizers: [
                new BackedEnumNormalizer(),
                new DateTimeNormalizer(),
                new ObjectNormalizer(
                    classMetadataFactory: $metadata,
                    nameConverter: new MetadataAwareNameConverter($metadata),
                    propertyTypeExtractor: new PropertyInfoExtractor([$reflection], [new PhpDocExtractor(), $reflection], [], [$reflection], [$reflection]),
                ),
                new ArrayDenormalizer(),
            ],
            encoders: [new JsonEncoder()],
        );
        $validator = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator();
        if (!class_exists('ReadmePathParams\PathParamsValueResolver', false)) {
            $readme = (string)file_get_contents(__DIR__ . '/../../README.symfony.md');
            $section = strstr($readme, '### Path parameters as a DTO');
            if ($section === false || preg_match('/```php\n(namespace App\\\Http;.*?)```/s', $section, $match) !== 1) {
                throw new RuntimeException('README.symfony.md no longer shows the path parameter resolver.');
            }
            eval(str_replace('namespace App\Http;', 'namespace ReadmePathParams;', $match[1]));
        }
        $resolverClass = 'ReadmePathParams\PathParamsValueResolver';
        $attributeClass = 'ReadmePathParams\MapPathParams';
        $resolver = new $resolverClass($serializer, $validator);
        $request = Request::create('/items');
        $request->attributes->set('_route_params', $values);
        try {
            $dto = [...$resolver->resolve($request, new ArgumentMetadata('path', $class, false, false, null, false, [new $attributeClass()]))][0];
        } catch (HttpException) {
            return null;
        }

        return static fn(string $name): mixed => $dto->{'get' . ucfirst($name)}();
    }

    /**
     * The emitted FormRequest's data and the DTO's rules, then `fromValidated()`, the route bound as the
     * router binds it.
     *
     * @param class-string $class
     * @param array<string, string> $headers
     * @param array<string, string> $cookies
     * @return (Closure(string): mixed)|null
     */
    private function laravelRead(string $class, string $uri, string $route, array $headers, array $cookies): ?Closure
    {
        $formRequest = $class . 'FormRequest';
        $request = $formRequest::create(uri: $uri, method: 'GET', cookies: $cookies, server: $headers);
        $bound = new Route(methods: ['GET'], uri: $route, action: []);
        $bound->bind($request);
        $request->setRouteResolver(static fn(): Route => $bound);
        /** @var array<string, mixed> $rules */
        $rules = call_user_func([$class, 'rules']);
        $validator = (new Factory(new Translator(new ArrayLoader(), 'en')))->make($request->validationData(), $rules);
        if (method_exists($class, 'withValidator')) {
            call_user_func([$class, 'withValidator'], $validator, '');
        }
        if ($validator->fails()) {
            return null;
        }
        $dto = call_user_func([$class, 'fromValidated'], $validator->validated());

        return static fn(string $name): mixed => $dto->{'get' . ucfirst($name)}();
    }

    /**
     * @param class-string $class
     * @return (Closure(string): mixed)|null
     */
    private function laravelDataRead(string $class, string $uri, string $route): ?Closure
    {
        $request = LaravelRequest::create(uri: $uri, method: 'GET');
        $bound = new Route(methods: ['GET'], uri: $route, action: []);
        $bound->bind($request);
        $request->setRouteResolver(static fn(): Route => $bound);
        Container::getInstance()->instance('request', $request);
        try {
            $data = $class::from($request);
        } catch (ValidationException) {
            return null;
        } finally {
            Container::getInstance()->forgetInstance('request');
        }

        return static fn(string $name): mixed => $data->{$name};
    }

    /**
     * Through `ValidatingHydrator`, the query parsed as PHP parses it.
     *
     * @param class-string $class
     * @param array<string, mixed> $query
     * @param array<string, string> $attributes the route's parameters
     * @return (Closure(string): mixed)|null
     */
    private function yii3Read(string $class, array $query, array $attributes): ?Closure
    {
        $input = (new Yii3Container())->hydrateValidatedInput(class: $class, payload: [], method: 'GET', uri: '/items', query: $query, attributes: $attributes);
        if ($input->getValidationResult()?->isValid() !== true) {
            return null;
        }

        return static fn(string $name): mixed => $input->{'get' . ucfirst($name)}();
    }
}
