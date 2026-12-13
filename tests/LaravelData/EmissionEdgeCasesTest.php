<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\LaravelData;

use DateTimeImmutable;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Spatie\LaravelData\Optional;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * The corners of the laravel-data emitter that the parity suites and the golden corpus do not reach —
 * each one a branch that decides whether the generated file even LOADS.
 */
final class EmissionEdgeCasesTest extends TestCase
{
    private string $outputDirectory = '';

    protected function setUp(): void
    {
        LaravelDataContainer::boot();
    }

    protected function tearDown(): void
    {
        if ($this->outputDirectory === '') {
            return;
        }

        $this->deleteRecursively($this->outputDirectory);
        $this->outputDirectory = '';
    }

    /**
     * A property with no type at all — an empty schema, or one carrying only a description or an
     * extension keyword — resolves to `mixed`, and `mixed` CANNOT take part in a union type: PHP refuses
     * `mixed|Optional` at compile time. So this is the one property shape that gets no `|Optional`, which
     * makes the emitted type the difference between a file that loads and a parse error.
     *
     * @param array<string, mixed> $propertySchema
     */
    #[DataProvider('untypedSchemaProvider')]
    public function testAnUntypedPropertyIsPlainMixedWithNoOptionalMember(array $propertySchema): void
    {
        $namespace = $this->generate([
            'Probe' => [
                'type' => 'object',
                'required' => ['keep'],
                'properties' => ['keep' => ['type' => 'string'], 'any' => $propertySchema],
            ],
        ]);

        $parameters = (new ReflectionClass($namespace . '\Probe'))->getConstructor()?->getParameters() ?? [];
        $this->assertSame('any', $parameters[1]->getName());
        $this->assertSame(
            expected: 'mixed',
            actual: (string)$parameters[1]->getType(),
            message: 'a union with mixed in it is a compile-time error, so this must stay standalone',
        );
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function untypedSchemaProvider(): array
    {
        return [
            'an empty schema' => [[]],
            'a description and nothing else' => [['description' => 'anything goes']],
            'an extension keyword only' => [['x-anything' => 1]],
        ];
    }

    /**
     * An untyped optional property is `mixed`, which has no `|Optional` in its type but takes the
     * instance all the same: absent, it is `Optional` and left out of `toArray()`, as every typed
     * optional property is (since 2.15.168 — laravel-data filled the missing key with `null`, and an
     * unprovided one was echoed as `null`). Sent as `null` it is `null`, and a provided value survives
     * intact.
     */
    public function testAnUntypedPropertyTracksPresence(): void
    {
        $namespace = $this->generate([
            'Probe' => [
                'type' => 'object',
                'required' => ['keep'],
                'properties' => ['keep' => ['type' => 'string'], 'any' => ['description' => 'anything']],
            ],
        ]);
        /** @var class-string $fqcn */
        $fqcn = $namespace . '\Probe';

        $absent = LaravelDataContainer::withRequest(
            json: '{"keep":"x"}',
            work: static fn(Request $request): object => $fqcn::from($request),
        );
        $this->assertInstanceOf(Optional::class, $absent->any);
        $this->assertSame(['keep' => 'x'], $absent->toArray());

        $sentNull = LaravelDataContainer::withRequest(
            json: '{"keep":"x","any":null}',
            work: static fn(Request $request): object => $fqcn::from($request),
        );
        $this->assertNull($sentNull->any);
        $this->assertSame(['keep' => 'x', 'any' => null], $sentNull->toArray());

        $provided = LaravelDataContainer::withRequest(
            json: '{"keep":"x","any":{"k":[1,2]}}',
            work: static fn(Request $request): object => $fqcn::from($request),
        );
        // The body's own JSON: an object stays the `stdClass` it was sent as, so `{}` is written back `{}`.
        $this->assertEquals((object)['k' => [1, 2]], $provided->any);
        $this->assertSame('{"keep":"x","any":{"k":[1,2]}}', json_encode($provided->toArray()));
    }

    /**
     * A 3.0 nullable reference ITEM naming a list or a map is that container or null, typed as such
     * whether the component it names is declared before the class or after it. laravel-data holds a
     * nullable reference item to a DTO wrapped (no `#[DataCollectionOf]` has a null case); a component
     * declared after the class is not known yet when the class is registered, so the item is held and
     * released once it turns out a container — left held, the list lost its item type.
     */
    #[DataProvider('nullableContainerItemOrders')]
    public function testANullableReferenceItemToAContainerIsTypedAsThatContainer(bool $aliasFirst): void
    {
        $probe = ['type' => 'object', 'properties' => [
            'fox' => ['type' => 'array', 'items' => ['allOf' => [['$ref' => '#/components/schemas/Teal']], 'nullable' => true]],
            'owl' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Lagoon', 'nullable' => true]],
        ]];
        $containers = [
            'Teal' => ['type' => 'array', 'items' => ['type' => 'integer'], 'maxItems' => 2],
            'Lagoon' => ['type' => 'object', 'additionalProperties' => ['type' => 'integer']],
        ];
        $namespace = $this->generate(schemas: $aliasFirst ? $containers + ['Probe' => $probe] : ['Probe' => $probe] + $containers, openApi: '3.0.3');

        $docblock = (string)(new ReflectionClass($namespace . '\Probe'))->getConstructor()?->getDocComment();
        $this->assertStringContainsString('@param array<?array<int>>|Optional $fox', $docblock);
        $this->assertStringContainsString('@param array<?array<string, mixed>>|Optional $owl', $docblock);
    }

    /**
     * @return iterable<string, array{0: bool}>
     */
    public static function nullableContainerItemOrders(): iterable
    {
        yield 'the container declared after the class' => [false];
        yield 'the container declared before the class' => [true];
    }

    /**
     * A temporal CONTAINER declares `array<string>`, because that is what it holds.
     *
     * `#[WithCast]` casts the PROPERTY, never the items — see
     * `LaravelDataSemanticsTest::testACastOnAnArrayPropertyDoesNotReachItsItems()`, which measures it
     * against the real package. So the emitter has two honest moves and picked the cheap one: declare
     * the strings. Converting would mean emitting a `Cast` class of ours, and the generated code in
     * this mode depends on nothing of this package — a property the import test next door enforces.
     *
     * Runtime, Symfony and Laravel modes DO hold objects here; the divergence is in the support matrix.
     */
    public function testATemporalContainerDeclaresTheStringsItHolds(): void
    {
        $namespace = $this->generate([
            'Report' => [
                'type' => 'object',
                'required' => ['dates'],
                'properties' => [
                    'dates' => ['type' => 'array', 'items' => ['type' => 'string', 'format' => 'date']],
                    'byDay' => [
                        'type' => 'object',
                        'additionalProperties' => ['type' => 'string', 'format' => 'date'],
                    ],
                    'at' => ['type' => 'string', 'format' => 'date'],
                ],
            ],
        ]);
        /** @var class-string $fqcn */
        $fqcn = $namespace . '\Report';

        $docblock = (string)(new ReflectionClass($fqcn))->getConstructor()?->getDocComment();
        $this->assertStringContainsString('@param array<string> $dates', $docblock);
        $this->assertStringContainsString('@param array<string, string>|Optional $byDay', $docblock);

        $dto = LaravelDataContainer::withRequest(
            json: '{"dates":["2026-01-15"],"byDay":{"mon":"2026-01-19"},"at":"2026-02-20"}',
            work: static fn(Request $request): object => $fqcn::from($request),
        );

        // What the declaration now says, driven rather than read: strings in the containers…
        $this->assertSame(['2026-01-15'], $dto->dates);
        $this->assertSame(['mon' => '2026-01-19'], $dto->byDay);
        // …and an object in the SCALAR, where the cast does reach the value.
        $this->assertInstanceOf(DateTimeImmutable::class, $dto->at);
    }

    /**
     * An OPTIONAL uploaded file: `UploadedFile|Optional`, with `file` behind `sometimes`. The binary
     * parity suite only covers a REQUIRED one, and the two differ in exactly the place this mode is about.
     */
    public function testAnOptionalUploadedFileKeepsBothItsTypeAndItsRule(): void
    {
        $namespace = $this->generate([
            'Probe' => [
                'type' => 'object',
                'required' => ['note'],
                'properties' => [
                    'note' => ['type' => 'string'],
                    'doc' => ['type' => 'string', 'format' => 'binary'],
                ],
            ],
        ]);
        /** @var class-string $fqcn */
        $fqcn = $namespace . '\Probe';

        $parameters = (new ReflectionClass($fqcn))->getConstructor()?->getParameters() ?? [];
        $type = (string)$parameters[1]->getType();
        $this->assertStringContainsString(UploadedFile::class, $type);
        $this->assertStringContainsString(Optional::class, $type);

        /** @var array<string, mixed> $rules */
        $rules = $fqcn::rules();
        $this->assertSame(['sometimes', 'file'], array_slice($rules['doc'], 0, 2));
        $this->assertInstanceOf(\Illuminate\Contracts\Validation\ValidationRule::class, $rules['doc'][2]);
    }

    /**
     * A schema NAMED like a class this mode imports — `Data`, `Optional`, `Request`, `Validator`,
     * `Container`. The document is entitled to those names, and every generated class in this mode
     * carries imports with exactly them, which PHP resolves in two incompatible ways:
     *
     *     the file DECLARING it     Fatal error: Cannot redeclare X\Data
     *                               (previously declared as local import) — the file never loads
     *     any SIBLING file          the `use` wins over the same-namespace class, so `Holder::$it` was
     *                               typed Illuminate's Request and the payload hydrating it a TypeError
     *
     * Driven end to end rather than asserted on the source, because both failures are invisible to a
     * source assertion: the first is a parse error, the second a type that reads perfectly fine.
     */
    #[DataProvider('collidingSchemaNameProvider')]
    public function testASchemaNamedLikeAnImportedClassStillLoadsAndHydrates(string $schemaName): void
    {
        $namespace = $this->generate([
            'Holder' => [
                'type' => 'object',
                'required' => ['it', 'maps'],
                'properties' => [
                    'it' => ['$ref' => '#/components/schemas/' . $schemaName],
                    // Forces the raw-body check, which is what pulls in Container/Request/stdClass.
                    'maps' => ['type' => 'object', 'additionalProperties' => ['type' => 'integer']],
                ],
            ],
            $schemaName => [
                'type' => 'object',
                'required' => ['n'],
                // An optional property is what pulls in Optional.
                'properties' => ['n' => ['type' => 'integer'], 'opt' => ['type' => 'string']],
            ],
        ]);
        /** @var class-string $holder */
        $holder = $namespace . '\Holder';

        $dto = LaravelDataContainer::withRequest(
            json: '{"it":{"n":1},"maps":{"a":2}}',
            work: static fn(Request $request): object => $holder::from($request),
        );

        $this->assertInstanceOf($namespace . '\\' . $schemaName, $dto->it);
        $this->assertSame(['it' => ['n' => 1], 'maps' => ['a' => 2]], $dto->toArray());
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function collidingSchemaNameProvider(): array
    {
        return [
            'Data — the base class every emitted class extends' => ['Data'],
            'Optional — the presence sentinel in every optional type' => ['Optional'],
            'Request — read for the raw body' => ['Request'],
            'Validator — the withValidator() parameter' => ['Validator'],
            'Container — where the request is looked up' => ['Container'],
        ];
    }

    /**
     * Nothing is imported that the file does not use.
     *
     * The import list is assembled from the LARAVEL-mode helpers, and that mode imports for code this one
     * never emits: `InvalidArgumentException` belongs to the `match` in its own hydrator, which throws on
     * an unmapped discriminator value — here laravel-data resolves the morph and there is no hydrator of
     * ours at all. An unused `use` is not a syntax error, which is exactly why nothing else would catch it.
     */
    public function testNothingIsImportedThatTheEmittedFileDoesNotUse(): void
    {
        $namespace = $this->generate([
            'Holder' => [
                'type' => 'object',
                'required' => ['shape'],
                'properties' => [
                    'shape' => ['$ref' => '#/components/schemas/Shape'],
                    'at' => ['type' => 'string', 'format' => 'date-time'],
                ],
            ],
            'Shape' => [
                'oneOf' => [['$ref' => '#/components/schemas/Circle'], ['$ref' => '#/components/schemas/Square']],
                'discriminator' => [
                    'propertyName' => 'kind',
                    'mapping' => [
                        'circle' => '#/components/schemas/Circle',
                        'square' => '#/components/schemas/Square',
                    ],
                ],
            ],
            'Circle' => [
                'type' => 'object',
                'required' => ['kind', 'r'],
                'properties' => ['kind' => ['type' => 'string'], 'r' => ['type' => 'integer']],
            ],
            'Square' => [
                'type' => 'object',
                'required' => ['kind', 'a'],
                'properties' => ['kind' => ['type' => 'string'], 'a' => ['type' => 'integer']],
            ],
        ]);

        foreach (glob($this->outputDirectory . '/*.php') ?: [] as $file) {
            $source = (string)file_get_contents($file);
            $body = substr($source, (int)strrpos($source, "\nuse ") + 1);

            preg_match_all('/^use ([^;]+);$/m', $source, $matches);
            foreach ($matches[1] as $import) {
                // `use function array_shift;` names a function, not a class: taking the segment after
                // the last backslash would look for the literal "function array_shift" in the body.
                $import = (string)preg_replace('/^function /', '', $import);
                // `use A\B as C;` is used as `C`.
                $shortName = str_contains($import, ' as ')
                    ? substr($import, (int)strrpos($import, ' as ') + 4)
                    : substr((string)strrchr('\\' . $import, '\\'), 1);
                $this->assertStringContainsString(
                    needle: $shortName,
                    haystack: $body,
                    message: sprintf('%s imports %s and never uses it', basename($file), $import),
                );
            }
        }
    }

    /**
     * No FormRequest. laravel mode emits one beside the DTO for every request payload, because validation
     * and the typed object are two artefacts there; here they are one class, and an extra file would be a
     * FormRequest nothing resolves.
     *
     * Asserted against laravel mode on the SAME document, so it cannot pass because the probe happens to
     * describe no request payload.
     */
    public function testNoFormRequestIsEmittedWhereLaravelModeEmitsOne(): void
    {
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => [
                '/things' => [
                    'post' => [
                        'requestBody' => [
                            'required' => true,
                            'content' => ['application/json' => ['schema' => [
                                'type' => 'object',
                                'required' => ['s'],
                                'properties' => ['s' => ['type' => 'string']],
                            ]]],
                        ],
                        'responses' => ['200' => ['description' => 'ok']],
                    ],
                ],
            ],
        ];

        $laravel = $this->emittedFileNames($spec, GenerateDtoCommand::ATTRIBUTE_MODE_LARAVEL, 'FrLv');
        $laravelData = $this->emittedFileNames($spec, GenerateDtoCommand::ATTRIBUTE_MODE_LARAVEL_DATA, 'FrLd');

        $this->assertContains('ThingsPostRequestFormRequest.php', $laravel, 'laravel mode must still emit one');
        $this->assertContains('ThingsPostRequest.php', $laravelData);
        $this->assertSame(
            expected: [],
            actual: array_values(array_filter($laravelData, static fn(string $file): bool => str_contains($file, 'FormRequest'))),
            message: 'laravel-data mode must emit no FormRequest',
        );
    }

    /**
     * A map key with a `.` in it is ONE key on the wire. Laravel's `getData()` holds such a key with a
     * random `__dot__…` placeholder in place of the dot, and the interpreter read the payload without
     * undoing it — so once member patterns moved into the interpreter (2.15.129) a failure under
     * `{"x.y": …}` was reported at `m.x__dot__1V1aqZ8ic9lpMPPTy`, different on every request. Laravel mode
     * undoes the placeholders before the interpreter runs; this mode must as well. A dotted key cannot
     * be told from a deeper path in an error key, so that failure is filed under the property with the
     * real path in its message — where Laravel mode files it too.
     *
     * The neighbours: a key without a dot, a dotted key that passes, a map of `$ref` objects keyed the
     * same way, and the verdicts themselves, which were right all along.
     *
     * @param array<string, array<int, string>>|null $expected null when the payload is accepted
     */
    #[DataProvider('dottedMapKeyProvider')]
    public function testAMemberFailureUnderADottedMapKeyIsReportedAtTheRealKey(string $json, ?array $expected): void
    {
        $namespace = $this->generate([
            'Shape' => [
                'type' => 'object',
                'required' => ['name'],
                'properties' => ['name' => ['type' => 'string', 'pattern' => '^[a-z]+$']],
            ],
            'Probe' => [
                'type' => 'object',
                'properties' => [
                    'm' => ['type' => 'object', 'additionalProperties' => ['type' => 'string', 'pattern' => '^[a-z]+$']],
                    'w' => ['type' => 'object', 'additionalProperties' => ['$ref' => '#/components/schemas/Shape']],
                ],
            ],
        ]);
        /** @var class-string $fqcn */
        $fqcn = $namespace . '\Probe';

        $errors = LaravelDataContainer::withRequest(
            json: $json,
            work: static function (Request $request) use ($fqcn): ?array {
                try {
                    $fqcn::from($request);

                    return null;
                } catch (ValidationException $exception) {
                    return $exception->errors();
                }
            },
        );

        $this->assertSame(expected: $expected, actual: $errors);
    }

    /**
     * @return array<string, array{0: string, 1: array<string, array<int, string>>|null}>
     */
    public static function dottedMapKeyProvider(): array
    {
        return [
            'a dotted key fails its pattern' => [
                '{"m":{"a.b":"ok","x.y":"BAD"}}',
                // quoted below the first level (5.3): the key `x.y`, not `x` with a `y`
                ['m."x.y"' => ['field "m"."x.y" must match pattern ^[a-z]+$.']],
            ],
            'a plain key fails its pattern' => [
                '{"m":{"a.b":"ok","xy":"BAD"}}',
                ['m.xy' => ['field "m".xy must match pattern ^[a-z]+$.']],
            ],
            'a dotted key passes' => ['{"m":{"a.b":"ok","x.y":"good"}}', null],
            'a dotted key of a $ref map fails a property pattern' => [
                '{"w":{"r.s":{"name":"BAD"}}}',
                ['w."r.s".name' => ['field "w"."r.s".name must match pattern ^[a-z]+$.']],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $spec
     * @return array<int, string>
     */
    private function emittedFileNames(array $spec, string $mode, string $tag): array
    {
        $directory = sys_get_temp_dir() . '/ld-emit-' . strtolower($tag) . '-' . getmypid();
        $this->deleteRecursively($directory);
        mkdir($directory, 0o755, true);

        (new GenerateDtoCommand())->generateFromArray($spec, $directory, 'Emit' . $tag, $mode);
        $files = array_map('basename', glob($directory . '/*.php') ?: []);
        $this->deleteRecursively($directory);

        return $files;
    }

    /**
     * @param array<string, array<string, mixed>> $schemas
     */
    private function generate(array $schemas, string $openApi = '3.1.0'): string
    {
        $namespace = 'Emission' . substr(md5((string)$this->name() . $openApi . serialize($schemas)), 0, 8);
        $this->outputDirectory = sys_get_temp_dir() . '/ld-emission-' . strtolower($namespace);
        if (!is_dir($this->outputDirectory)) {
            mkdir($this->outputDirectory, 0o755, true);
        }

        (new GenerateDtoCommand())->generateFromArray(
            openApi: ['openapi' => $openApi, 'info' => ['title' => 'T', 'version' => '1.0.0'], 'components' => ['schemas' => $schemas]],
            outputDirectory: $this->outputDirectory,
            namespace: $namespace,
            mode: GenerateDtoCommand::ATTRIBUTE_MODE_LARAVEL_DATA,
        );

        $target = $this->outputDirectory;
        spl_autoload_register(static function (string $class) use ($target, $namespace): void {
            if (!str_starts_with($class, $namespace . '\\')) {
                return;
            }
            $file = $target . '/' . substr($class, strlen($namespace) + 1) . '.php';
            if (is_file($file)) {
                require_once $file;
            }
        });

        return $namespace;
    }

    private function deleteRecursively(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }
        foreach (scandir($directory) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $directory . DIRECTORY_SEPARATOR . $entry;
            is_dir($path) ? $this->deleteRecursively($path) : @unlink($path);
        }
        @rmdir($directory);
    }
}
