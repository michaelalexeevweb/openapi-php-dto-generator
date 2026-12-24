<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Fuzz;

use BackedEnum;
use DateTimeImmutable;
use DateTimeInterface;
use JsonException;
use JsonSerializable;
use LogicException;
use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Contract\GeneratedDtoInterface;
use OpenapiPhpDtoGenerator\Contract\UnsetValue;
use OpenapiPhpDtoGenerator\Service\DtoNormalizer;
use OpenapiPhpDtoGenerator\Tests\LaravelData\LaravelDataContainer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionType;
use ReflectionUnionType;
use RuntimeException;
use Spatie\LaravelData\Contracts\BaseData;
use stdClass;
use Throwable;
use UnexpectedValueException;
use UnitEnum;

/**
 * The RESPONSE side, which no other soak reaches: a generated runtime DTO built by hand — its constructor called
 * with whatever its PHP types permit, not with what a request would have held: a list of objects holding ints, a
 * map holding lists, `null` where the schema has no null, an empty array for an object, the largest and smallest
 * integers, infinite and not-a-number floats, strings that are no UTF-8, dates far out, other classes of the
 * document where an interface stands. The schemas are {@see KeywordSoakTest}'s and {@see OddSchemaGrammar}'s.
 *
 * Writing such a DTO (`DtoNormalizer::toArray()`, `toJson()`) and judging it (`validate()`,
 * `validateAndNormalizeToJson()`) throw nothing but what they document — a `RuntimeException`, a
 * `LogicException`, a `JsonException` — never a `TypeError` or another `Error`; `validate()` throws nothing at
 * all. And the verdict is the wire's: a DTO `validate()` passes is written as JSON the deserializer accepts as a
 * request of the same class, and one it refuses as JSON the deserializer refuses.
 *
 * The laravel and laravel-data DTOs of the same schemas, built by hand the same way, are written by their own
 * `toArray()`, `jsonSerialize()` and `json_encode()` (laravel-data: `toJson()` too) without a `TypeError` or another
 * `Error`: an item that is not what the type promises goes out as it is, for the application's validation to name.
 * Up to 5.4 a list of DTOs holding an int threw from the item closure. Their constructors are not judged here —
 * laravel-data's builds the cases and classes the payload names, as `from()` does, and refuses what is none.
 *
 *     SOAK_SCHEMAS=400 SOAK_SEED=7 vendor/bin/phpunit tests/Fuzz/ResponseSoakTest.php
 *
 * `SOAK_BATCH` schemas share one generated document (default 40), each batch in a process of its own;
 * `SOAK_INSTANCES` objects are built per class (default 12); `SOAK_REPORT` names a file every finding is
 * appended to.
 */
#[Group('fuzz')]
#[RunTestsInSeparateProcesses]
final class ResponseSoakTest extends TestCase
{
    private const int DEFAULT_SCHEMAS = 80;
    private const int DEFAULT_BATCH = 40;
    private const int DEFAULT_INSTANCES = 12;
    private const int MAX_DEPTH = 3;

    private string $outputDirectory = '';

    private FuzzRandom $random;

    /** @var array<string, list<class-string>> interface => the generated classes that implement it */
    private array $implementations = [];

    /** What every generated DTO of the mode under test implements. */
    private string $dtoContract = GeneratedDtoInterface::class;

    protected function setUp(): void
    {
        $this->outputDirectory = __DIR__ . '/output-response-soak-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        SoakHarness::deleteRecursively($this->outputDirectory);
    }

    #[DataProvider('batches')]
    public function testEveryHandBuiltDtoIsWrittenAndJudgedAsTheWireJudgesIt(int $seed, int $count): void
    {
        $harness = new SoakHarness($this->outputDirectory);
        $this->soak(
            seed: $seed,
            count: $count,
            mode: GenerateDtoCommand::ATTRIBUTE_MODE_RUNTIME,
            problems: fn(object $dto, string $schemaJson): array => $dto instanceof GeneratedDtoInterface
                // A `readOnly` property is no request's and a `writeOnly` one no response's: there the verdicts part by design.
                ? $this->problems(dto: $dto, harness: $harness, compareWithTheWire: preg_match('/"(?:readOnly|writeOnly)":true/', $schemaJson) !== 1)
                : [],
            harness: $harness,
        );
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
            yield sprintf('seed %d, schemas %d-%d', $seed, $first, min($total, $first + $size) - 1) => [$seed * 1_000_003 + $first, min($size, $total - $first)];
        }
    }

    #[DataProvider('frameworkBatches')]
    public function testEveryHandBuiltFrameworkDtoIsWrittenWithoutAnError(string $mode, int $seed, int $count): void
    {
        if ($mode === GenerateDtoCommand::ATTRIBUTE_MODE_LARAVEL_DATA) {
            LaravelDataContainer::boot();
        }
        $this->dtoContract = $mode === GenerateDtoCommand::ATTRIBUTE_MODE_LARAVEL ? JsonSerializable::class : BaseData::class;
        $this->soak(
            seed: $seed,
            count: $count,
            mode: $mode,
            problems: self::frameworkProblems(...),
            harness: new SoakHarness($this->outputDirectory),
        );
    }

    /**
     * The batches of {@see batches()}, once per framework mode that writes its DTOs itself.
     *
     * @return iterable<string, array{string, int, int}>
     */
    public static function frameworkBatches(): iterable
    {
        foreach ([GenerateDtoCommand::ATTRIBUTE_MODE_LARAVEL, GenerateDtoCommand::ATTRIBUTE_MODE_LARAVEL_DATA] as $mode) {
            foreach (self::batches() as $name => [$seed, $count]) {
                yield $mode . ', ' . $name => [$mode, $seed, $count];
            }
        }
    }

    /**
     * Generates the batch's schemas in `$mode`, builds each probe class by hand and collects what `$problems`
     * finds wrong with each object.
     *
     * @param callable(object, string): list<string> $problems the object and its schema as JSON
     */
    private function soak(int $seed, int $count, string $mode, callable $problems, SoakHarness $harness): void
    {
        $this->random = new FuzzRandom($seed);
        $grammar = new OddSchemaGrammar(new FuzzRandom($seed + 1));
        mt_srand($seed);
        $schemas = [];
        for ($index = 0; $index < $count; $index++) {
            $schema = $index % 2 === 0 ? KeywordSoakTest::schema(depth: 0) : $grammar->schema();
            // A probe wraps an object schema; a boolean or empty one is spelled inside an `allOf`.
            $schemas[$index] = is_array($schema) ? $schema : ['allOf' => [$schema]];
        }
        mt_srand();

        $findings = [];
        $componentsBySchema = [];
        foreach ($schemas as $index => $schema) {
            $componentsBySchema[$index] = SoakHarness::probes(schema: $schema, index: $index);
        }
        $namespaces = $harness->generateBisecting(
            componentsBySchema: $componentsBySchema,
            shared: OddSchemaGrammar::helperComponents(),
            indexes: array_keys($schemas),
            prefix: 'Rsp' . substr(md5($mode . $seed), 0, 10),
            openApiVersion: '3.1.0',
            findings: $findings,
            schemas: $schemas,
            mode: $mode,
        );
        // A schema the generator refuses is no finding here: the response side is judged of what it wrote.
        $findings = [];

        $classes = $this->loadedClasses(array_unique($namespaces));
        $instances = (int)(getenv('SOAK_INSTANCES') ?: self::DEFAULT_INSTANCES);
        $built = 0;
        foreach ($namespaces as $index => $namespace) {
            foreach (array_keys(SoakHarness::SPELLINGS) as $spelling) {
                $class = $namespace . '\\' . SoakHarness::probeName($spelling, $index);
                if (!in_array(strtolower($class), array_map(strtolower(...), $classes), true)) {
                    continue;
                }
                for ($attempt = 0; $attempt < $instances; $attempt++) {
                    try {
                        $dto = $this->build(class: $class, depth: 0);
                    } catch (UnexpectedValueException) {
                        // A class nothing of the document can stand in for (an interface no class implements).
                        continue;
                    } catch (Throwable $throwable) {
                        if ($mode === GenerateDtoCommand::ATTRIBUTE_MODE_RUNTIME) {
                            $findings[] = sprintf('%s: built by hand, its constructor threw (%s: %s) — %s', $spelling, $throwable::class, $throwable->getMessage(), self::encode($schemas[$index]));
                        }
                        continue;
                    }
                    if (!$dto instanceof $this->dtoContract) {
                        continue;
                    }
                    ++$built;
                    foreach ($problems($dto, self::encode($schemas[$index])) as $problem) {
                        $findings[] = sprintf('%s%s: %s — %s', $mode === GenerateDtoCommand::ATTRIBUTE_MODE_RUNTIME ? '' : $mode . ' ', $spelling, $problem, self::encode($schemas[$index]));
                    }
                }
            }
        }

        $report = getenv('SOAK_REPORT');
        if (is_string($report) && $report !== '' && $findings !== []) {
            file_put_contents($report, implode("\n", array_map(static fn(string $finding): string => str_replace("\n", ' ', $finding), array_unique($findings))) . "\n", FILE_APPEND);
        }
        $this->assertGreaterThan(0, $built, 'no DTO was built');
        $this->assertSame([], array_values(array_unique($findings)));
    }

    /**
     * What is wrong with writing one hand-built laravel or laravel-data DTO: anything thrown but the
     * `JsonException` of a value JSON has no spelling for (`INF`, a string that is no UTF-8).
     *
     * @return list<string>
     */
    private static function frameworkProblems(object $dto): array
    {
        $writers = [
            'toArray()' => static fn(): mixed => method_exists($dto, 'toArray') ? $dto->toArray() : null,
            'jsonSerialize()' => static fn(): mixed => $dto instanceof JsonSerializable ? $dto->jsonSerialize() : null,
            'json_encode()' => static fn(): mixed => json_encode($dto, JSON_THROW_ON_ERROR),
            'toJson()' => static fn(): mixed => method_exists($dto, 'toJson') ? $dto->toJson() : null,
        ];
        $problems = [];
        foreach ($writers as $writer => $write) {
            try {
                $write();
            } catch (JsonException) {
                // Documented: a value JSON cannot write.
            } catch (Throwable $throwable) {
                $problems[] = sprintf('%s threw %s: %s @ %s:%d', $writer, $throwable::class, $throwable->getMessage(), basename($throwable->getFile()), $throwable->getLine());
            }
        }

        return $problems;
    }

    /**
     * What is wrong with writing and judging one hand-built DTO.
     *
     * @return list<string>
     */
    private function problems(GeneratedDtoInterface $dto, SoakHarness $harness, bool $compareWithTheWire): array
    {
        $normalizer = new DtoNormalizer();
        $problems = [];
        foreach (['toArray', 'toJson', 'validateAndNormalizeToJson', 'validateAndNormalizeToArray'] as $method) {
            try {
                $normalizer->{$method}($dto);
            } catch (RuntimeException | LogicException | JsonException) {
                // Documented: a value that cannot be written, a refusal.
            } catch (Throwable $throwable) {
                $problems[] = sprintf('%s() threw %s: %s @ %s:%d', $method, $throwable::class, $throwable->getMessage(), basename($throwable->getFile()), $throwable->getLine());
            }
        }
        try {
            $errors = $normalizer->validate($dto);
        } catch (Throwable $throwable) {
            return [...$problems, sprintf('validate() threw %s: %s @ %s:%d', $throwable::class, $throwable->getMessage(), basename($throwable->getFile()), $throwable->getLine())];
        }
        try {
            $json = $normalizer->toJson($dto);
        } catch (Throwable) {
            // Nothing written, so no wire to compare with: validate() says what stops it.
            if ($errors === []) {
                $problems[] = 'validate() passes a DTO toJson() cannot write';
            }

            return $problems;
        }
        if (!$compareWithTheWire) {
            return $problems;
        }
        try {
            $harness->deserialize(class: $dto::class, json: $json);
            $refusal = null;
        } catch (RuntimeException $refused) {
            $refusal = $refused->getMessage();
        } catch (Throwable $throwable) {
            return [...$problems, sprintf('the deserializer crashed on what toJson() wrote (%s: %s): %s', $throwable::class, $throwable->getMessage(), mb_substr($json, 0, 300))];
        }
        $accepted = $refusal === null;
        if ($accepted !== ($errors === [])) {
            $problems[] = $accepted
                ? sprintf('validate() refuses (%s) what the deserializer accepts: %s', mb_substr(implode('; ', $errors), 0, 200), mb_substr($json, 0, 300))
                : sprintf('validate() passes what the deserializer refuses (%s): %s', mb_substr($refusal, 0, 200), mb_substr($json, 0, 300));
        }

        return $problems;
    }

    /**
     * An object of the class, its constructor given random values its parameter types permit.
     */
    private function build(string $class, int $depth): ?object
    {
        if (enum_exists($class)) {
            /** @var class-string<UnitEnum> $class */
            $cases = $class::cases();

            return $cases === [] ? null : $this->random->pick($cases);
        }
        if (interface_exists($class)) {
            $implementations = $this->implementations[strtolower($class)] ?? [];

            return $implementations === [] ? null : $this->build(class: $this->random->pick($implementations), depth: $depth);
        }
        if (!class_exists($class)) {
            return null;
        }
        $reflection = new ReflectionClass($class);
        if ($reflection->isAbstract()) {
            return null;
        }
        $constructor = $reflection->getConstructor();
        if ($constructor === null) {
            return $reflection->newInstance();
        }
        $arguments = [];
        foreach ($constructor->getParameters() as $parameter) {
            $arguments[$parameter->getName()] = $this->argument(parameter: $parameter, depth: $depth);
        }

        return $reflection->newInstanceArgs($arguments);
    }

    private function argument(ReflectionParameter $parameter, int $depth): mixed
    {
        // Left out now and then, where the constructor allows it.
        if ($parameter->isDefaultValueAvailable() && $this->random->chance(0.25)) {
            return $parameter->getDefaultValue();
        }

        return $this->valueOf(type: $parameter->getType(), depth: $depth);
    }

    private function valueOf(?ReflectionType $type, int $depth): mixed
    {
        $names = match (true) {
            $type instanceof ReflectionNamedType => [$type->getName()],
            $type instanceof ReflectionUnionType => array_map(static fn(ReflectionType $member): string => $member instanceof ReflectionNamedType ? $member->getName() : 'mixed', $type->getTypes()),
            default => ['mixed'],
        };
        if ($type !== null && $type->allowsNull()) {
            $names[] = 'null';
        }
        for ($attempt = 0; $attempt < 4; $attempt++) {
            $value = $this->valueOfName(name: $this->random->pick($names), depth: $depth);
            if ($value !== null || in_array('null', $names, true) || in_array('mixed', $names, true)) {
                return $value;
            }
        }

        // A class that cannot be built (no implementation of an interface): the first scalar the type takes.
        foreach (['array', 'string', 'int', 'float', 'bool'] as $scalar) {
            if (in_array($scalar, $names, true)) {
                return $this->valueOfName(name: $scalar, depth: $depth);
            }
        }

        throw new UnexpectedValueException('no value of ' . implode('|', $names) . ' could be built');
    }

    private function valueOfName(string $name, int $depth): mixed
    {
        return match ($name) {
            'null' => null,
            'int' => $this->random->pick([0, 1, -1, 3, 42, 1000, PHP_INT_MAX, PHP_INT_MIN]),
            'float' => $this->random->pick([0.0, -0.0, 1.5, -2.25, 1e308, -1e308, 1e-320, INF, -INF, NAN, 3.0]),
            'string' => $this->random->pick(['', 'a', 'abc', 'ab', '1', "\xFF\xFE", 'é', "a\nb", '2024-02-29', 'ann@example.com', str_repeat('x', 300), 'c', ' ']),
            'bool', 'false', 'true' => $name === 'bool' ? $this->random->chance(0.5) : $name === 'true',
            'array', 'iterable' => $this->arrayValue($depth),
            'mixed' => $this->mixedValue($depth),
            'object', stdClass::class => $this->random->pick([new stdClass(), (object)['a' => 1], (object)['f' => [1]]]),
            UnsetValue::class => UnsetValue::UNSET,
            DateTimeImmutable::class, DateTimeInterface::class => new DateTimeImmutable($this->random->pick(['2024-02-29T10:00:00+02:00', '1970-01-01T00:00:00Z', '9999-12-31T23:59:59.999999Z', '0001-01-01T00:00:00Z', '-0044-03-15T12:00:00Z'])),
            default => $this->objectValue(class: $name, depth: $depth),
        };
    }

    private function objectValue(string $class, int $depth): mixed
    {
        if (enum_exists($class)) {
            /** @var class-string<UnitEnum> $class */
            $cases = $class::cases();

            return $cases === [] ? null : $this->random->pick($cases);
        }
        // Deeper than the other values: a class a constructor requires has to be built to build the object at all.
        if ($depth >= self::MAX_DEPTH * 2) {
            return null;
        }

        return $this->build(class: $class, depth: $depth + 1);
    }

    /**
     * An array of any shape a PHP `array` property takes: a list or a map, of scalars, lists, maps, `null`, a DTO,
     * an enum case, a date, a plain object.
     *
     * @return array<array-key, mixed>
     */
    private function arrayValue(int $depth): array
    {
        $element = fn(): mixed => $depth >= self::MAX_DEPTH ? $this->random->pick([1, 'a', null]) : $this->mixedValue($depth + 1);

        return match ($this->random->int(0, 7)) {
            0 => [],
            1 => [$element(), $element()],
            2 => ['k' => $element()],
            3 => [3 => $element()],
            4 => array_map(fn(): mixed => $element(), range(1, $this->random->int(1, 4))),
            5 => [$this->dtoValue($depth)],
            6 => ['a' => $element(), 'b' => [$element()]],
            default => [$element(), 'x' => $element()],
        };
    }

    private function mixedValue(int $depth): mixed
    {
        return match ($this->random->int(0, 9)) {
            0 => null,
            1 => $this->valueOfName(name: 'int', depth: $depth),
            2 => $this->valueOfName(name: 'float', depth: $depth),
            3 => $this->valueOfName(name: 'string', depth: $depth),
            4 => $this->random->chance(0.5),
            5 => $depth >= self::MAX_DEPTH ? [] : $this->arrayValue($depth + 1),
            6 => $this->dtoValue($depth),
            7 => new stdClass(),
            8 => new DateTimeImmutable('2024-02-29T10:00:00Z'),
            default => $this->enumValue(),
        };
    }

    /** Some generated DTO of the document, or null where none can be built at this depth. */
    private function dtoValue(int $depth): ?object
    {
        $classes = $this->implementations[$this->dtoContract] ?? [];
        if ($classes === [] || $depth >= self::MAX_DEPTH) {
            return null;
        }

        return $this->build(class: $this->random->pick($classes), depth: $depth + 1);
    }

    private function enumValue(): mixed
    {
        $enums = $this->implementations[BackedEnum::class] ?? [];
        if ($enums === []) {
            return 'a';
        }
        /** @var class-string<BackedEnum> $enum */
        $enum = $this->random->pick($enums);
        $cases = $enum::cases();

        return $cases === [] ? null : $this->random->pick($cases);
    }

    /**
     * Loads every class, interface and enum of the namespaces and notes, for each interface, what implements it.
     *
     * @param array<int, string> $namespaces
     * @return list<string>
     */
    private function loadedClasses(array $namespaces): array
    {
        $loaded = [];
        foreach ($namespaces as $namespace) {
            foreach (glob($this->outputDirectory . '/' . $namespace . '/*.php') ?: [] as $file) {
                if (preg_match('/^(?:final |abstract |readonly )*(?:class|interface|trait|enum) (\w+)/m', (string)file_get_contents($file), $declared) !== 1) {
                    continue;
                }
                $name = $namespace . '\\' . $declared[1];
                if (class_exists($name) || interface_exists($name) || enum_exists($name)) {
                    $loaded[] = $name;
                }
            }
        }
        foreach ($loaded as $name) {
            if (!class_exists($name) && !enum_exists($name)) {
                continue;
            }
            foreach (class_implements($name) ?: [] as $interface) {
                $this->implementations[strtolower($interface)][] = $name;
                if ($interface === $this->dtoContract || $interface === BackedEnum::class) {
                    $this->implementations[$interface][] = $name;
                }
            }
        }

        return $loaded;
    }

    private static function encode(mixed $schema): string
    {
        return (string)json_encode($schema, JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    }
}
