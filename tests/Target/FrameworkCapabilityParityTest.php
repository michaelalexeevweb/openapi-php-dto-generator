<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Target;

use Composer\InstalledVersions;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory;
use OpenapiPhpDtoGenerator\Command\Target\Target;
use OpenapiPhpDtoGenerator\Command\Target\Version;
use OpenapiPhpDtoGenerator\Tests\GenerationMode;
use OpenapiPhpDtoGenerator\Tests\LaravelData\LaravelDataContainer;
use OpenapiPhpDtoGenerator\Tests\Parity\PayloadVerdict;
use OpenapiPhpDtoGenerator\Tests\Parity\RunsPayloadsThroughModes;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Serializer\Exception\NotNormalizableValueException;
use Symfony\Component\Serializer\Exception\PartialDenormalizationException;

/**
 * The framework capabilities of the maximum profile, run through the real frameworks against the minimum
 * profile and runtime mode with the same payloads.
 *
 * - symfony ≥ 8.2: a list or map of a discriminated union beside a scalar is typed `array<Animal|string>`
 *   and the serializer builds the members. The verdict of every payload is the minimum profile's; only
 *   what the getter hands out changes. Run where symfony/serializer 8.2 is installed (the ci-sf8 job).
 * - laravel: no capability. Laravel 12.21's `boolean:strict` / `numeric:strict` are not written: a class
 *   another document `--ref`s is written by both runs, and a static rule cannot know which wire it reads —
 *   strict was wrong for a form body. Both profiles of both modes read the JSON types from the raw body in
 *   `withValidator()` and answer each body as runtime does; a parameter or a form field keeps Laravel's
 *   lenient rules.
 */
final class FrameworkCapabilityParityTest extends TestCase
{
    use RunsPayloadsThroughModes;

    /**
     * Each payload's verdict in the minimum profile, the maximum one and runtime mode: all the same.
     *
     * @var array<string, bool>
     */
    private const array UNION_COLLECTION_PAYLOADS = [
        '{"zoo":[{"kind":"lion","mane":3},{"kind":"otter","whiskers":"ab"},"cub"]}' => true,
        '{"zoo":[]}' => true,
        '{"zoo":[{"kind":"tiger","mane":3}]}' => false,
        '{"zoo":[{"kind":"otter","mane":3}]}' => false,
        '{"zoo":[{"kind":"lion","whiskers":"ab"}]}' => false,
        '{"zoo":[{"mane":3}]}' => false,
        '{"zoo":[{"kind":"lion","mane":-1}]}' => false,
        '{"zoo":["toolong"]}' => false,
        '{"zoo":[5]}' => false,
        '{"zoo":[null]}' => false,
        '{"zoo":[["cub"]]}' => false,
        '{"zoo":[{"kind":"lion","mane":3}],"zooByName":{"a":{"kind":"otter","whiskers":"ab"},"b":true}}' => true,
        '{"zoo":[],"zooByName":{"a":{"kind":"tiger"}}}' => false,
        '{"zoo":[],"zooByName":{"a":{"kind":"otter","whiskers":"a"}}}' => false,
        '{"zoo":[],"zooByName":{"a":"cub"}}' => false,
        '{"zoo":[],"herds":[[{"kind":"lion","mane":3},"cub"]]}' => true,
        '{"zoo":[],"herds":[[{"kind":"tiger","mane":3}]]}' => false,
    ];

    /**
     * JSON body payloads: what runtime mode answers, which the maximum profile of both Laravel modes must
     * answer too.
     *
     * @var array<string, bool>
     */
    private const array SCALAR_PAYLOADS = [
        '{"flag":true,"weight":1.5,"flags":[false],"knob":{"on":true,"ratio":2}}' => true,
        '{"flag":false,"weight":5}' => true,
        '{"flag":true,"weight":42.0}' => true,
        '{"flag":true,"weight":-0.5,"knob":{"ratio":0}}' => true,
        '{"flag":"1"}' => false,
        '{"flag":"true"}' => false,
        '{"flag":1}' => false,
        '{"flag":"0"}' => false,
        '{"flag":true,"weight":"5"}' => false,
        '{"flag":true,"weight":"1.5"}' => false,
        '{"flag":true,"flags":["true"]}' => false,
        '{"flag":true,"flags":[0]}' => false,
        '{"flag":true,"knob":{"on":"1"}}' => false,
        '{"flag":true,"knob":{"ratio":"2"}}' => false,
        '{"flag":true,"weight":true}' => false,
    ];

    protected function setUp(): void
    {
        $this->outputDirectory = __DIR__ . '/output-capability-parity';
        if (!is_dir($this->outputDirectory)) {
            mkdir($this->outputDirectory, 0o755, true);
        }
    }

    protected function tearDown(): void
    {
        $this->deleteRecursively($this->outputDirectory);
    }

    /**
     * The minimum profile holds the union items decoded on every Symfony version — on the 7.4 the main
     * suite installs too — and agrees with runtime mode on every payload.
     */
    public function testTheMinimumSymfonyProfileJudgesUnionCollectionsLikeRuntime(): void
    {
        $runtime = $this->generate(spec: self::unionCollectionSpec(), namespace: 'CapabilityUnionRuntime', mode: 'runtime');
        $minimum = $this->generate(spec: self::unionCollectionSpec(), namespace: 'CapabilityUnionMin', mode: 'symfony');

        foreach (self::UNION_COLLECTION_PAYLOADS as $json => $accepted) {
            $this->assertSame($accepted, $this->runtimeOutcome($runtime, $json)->isAccepted(), 'runtime ' . $json);
            $this->assertSame($accepted, $this->symfonyAccepts($minimum, $json), 'symfony minimum ' . $json);
        }
        $outcome = $this->symfonyOutcome($minimum, '{"zoo":[{"kind":"lion","mane":3},"cub"]}', self::SYMFONY_REQUEST_PAYLOAD_CONTEXT);
        $this->assertNotNull($outcome->dto);
        $this->assertSame([['kind' => 'lion', 'mane' => 3], 'cub'], $outcome->dto->getZoo());
    }

    /**
     * symfony/serializer 8.2: typed `array<Animal|string>`, the members are built through `Animal`'s
     * `#[DiscriminatorMap]` — a list one container deep and a map value; a list of lists stays decoded,
     * which 8.2 does not build. Every verdict is the minimum profile's, and a tag the map does not name or
     * a member's missing field is refused at the item's path.
     */
    public function testTheMaximumSymfonyProfileBuildsUnionCollectionItemsWithTheSameVerdicts(): void
    {
        if (!self::serializerBuildsUnionCollections()) {
            self::markTestSkipped('symfony/serializer 8.2 builds the items of a union collection; this one is ' . InstalledVersions::getVersion('symfony/serializer') . ' (the ci-sf8 job runs it).');
        }
        $minimum = $this->generate(spec: self::unionCollectionSpec(), namespace: 'CapabilityUnionMinB', mode: 'symfony');
        $maximum = $this->generate(
            spec: self::unionCollectionSpec(),
            namespace: 'CapabilityUnionMax',
            mode: 'symfony',
            profileTarget: self::target(mode: 'symfony', framework: '8.2'),
        );

        foreach (self::UNION_COLLECTION_PAYLOADS as $json => $accepted) {
            $this->assertSame($accepted, $this->symfonyAccepts($minimum, $json), 'symfony minimum ' . $json);
            $this->assertSame($accepted, $this->symfonyAccepts($maximum, $json), 'symfony maximum ' . $json);
        }

        $outcome = $this->symfonyOutcome(
            $maximum,
            '{"zoo":[{"kind":"lion","mane":3},"cub"],"zooByName":{"a":{"kind":"otter","whiskers":"ab"}},"herds":[["cub"]]}',
            self::SYMFONY_REQUEST_PAYLOAD_CONTEXT,
        );
        $this->assertNotNull($outcome->dto, $outcome->detail);
        $zoo = $outcome->dto->getZoo();
        $this->assertInstanceOf('CapabilityUnionMax\Lion', $zoo[0]);
        $this->assertSame('cub', $zoo[1]);
        $this->assertInstanceOf('CapabilityUnionMax\Otter', $outcome->dto->getZooByName()['a']);
        $this->assertSame([['cub']], $outcome->dto->getHerds());

        // A tag the map does not name, and a member's missing field, are the serializer's to refuse now — at
        // the item's path; a member's own constraint is still the validator's.
        $this->assertSame(['zoo[1]'], $this->denormalizationPaths($maximum, '{"zoo":["cub",{"kind":"tiger","mane":3}]}'));
        $this->assertSame(['zoo[0].whiskers'], $this->denormalizationPaths($maximum, '{"zoo":[{"kind":"otter","mane":3}]}'));
        $this->assertSame(['zooByName[a]'], $this->denormalizationPaths($maximum, '{"zoo":[],"zooByName":{"a":{"kind":"tiger"}}}'));
        $member = $this->symfonyOutcome($maximum, '{"zoo":[{"kind":"lion","mane":-1}]}', self::SYMFONY_REQUEST_PAYLOAD_CONTEXT);
        $this->assertSame(PayloadVerdict::Refused, $member->verdict);
        $this->assertStringStartsWith('zoo[0].mane: ', $member->detail);
    }

    /**
     * @param class-string $fqcn
     * @return list<string> the paths of the denormalization errors `#[MapRequestPayload]` collects
     */
    private function denormalizationPaths(string $fqcn, string $json): array
    {
        $outcome = $this->symfonyOutcome($fqcn, $json, self::SYMFONY_REQUEST_PAYLOAD_CONTEXT);
        $this->assertSame(PayloadVerdict::Refused, $outcome->verdict, $json);
        $this->assertInstanceOf(PartialDenormalizationException::class, $outcome->throwable, $outcome->detail);

        return array_map(
            callback: static fn(NotNormalizableValueException $error): string => (string)$error->getPath(),
            array: $outcome->throwable->getErrors(),
        );
    }

    /**
     * Both Laravel modes answer each JSON body as runtime does, in the minimum profile and on a Laravel 12.21
     * target alike, through the raw-body check of `withValidator()` (laravel-data's took `"1"` for a boolean
     * and `"5"` for a number until 3.0).
     */
    public function testTheMaximumLaravelProfilesJudgeJsonScalarsLikeRuntime(): void
    {
        $runtime = $this->generate(spec: self::scalarSpec(), namespace: 'CapabilityScalarRuntime', mode: 'runtime');
        $laravelMin = $this->generate(spec: self::scalarSpec(), namespace: 'CapabilityScalarLaravelMin', mode: 'laravel');
        $laravelMax = $this->generate(
            spec: self::scalarSpec(),
            namespace: 'CapabilityScalarLaravelMax',
            mode: 'laravel',
            profileTarget: self::target(mode: 'laravel', framework: '12.21'),
        );
        $dataMin = $this->generate(spec: self::scalarSpec(), namespace: 'CapabilityScalarDataMin', mode: 'laravel-data');
        $dataMax = $this->generate(
            spec: self::scalarSpec(),
            namespace: 'CapabilityScalarDataMax',
            mode: 'laravel-data',
            profileTarget: self::target(mode: 'laravel-data', framework: '4.11'),
        );
        LaravelDataContainer::boot();

        foreach (self::SCALAR_PAYLOADS as $json => $accepted) {
            $this->assertSame($accepted, $this->runtimeOutcome($runtime, $json)->isAccepted(), 'runtime ' . $json);
            $this->assertSame($accepted, $this->payloadOutcome(GenerationMode::Laravel, $laravelMin, $json)->isAccepted(), 'laravel minimum ' . $json);
            $this->assertSame($accepted, $this->payloadOutcome(GenerationMode::Laravel, $laravelMax, $json)->isAccepted(), 'laravel maximum ' . $json);
            $this->assertSame($accepted, $this->payloadOutcome(GenerationMode::LaravelData, $dataMin, $json)->isAccepted(), 'laravel-data minimum ' . $json);
            $this->assertSame($accepted, $this->payloadOutcome(GenerationMode::LaravelData, $dataMax, $json)->isAccepted(), 'laravel-data maximum ' . $json);
        }

        // The minimum profile refuses them through the raw JSON body, in a scalar path of its own, of a
        // nested class and of a list item alike, under the path that carries them.
        $refusal = $this->payloadOutcome(GenerationMode::LaravelData, $dataMin, '{"flag":true,"flags":[true,"1"],"knob":{"ratio":"2"}}');
        $this->assertFalse($refusal->isAccepted());
        $this->assertStringContainsString('"flags.1"', $refusal->detail);
        $this->assertStringContainsString('"knob.ratio"', $refusal->detail);
    }

    /**
     * laravel-data's minimum profile without a JSON body — a form post of the JSON body class, which
     * arrives as strings — keeps Laravel's lenient reading, as the string wires do; so does
     * `validateAndCreate()` of an array, which has no body to read the JSON types from.
     */
    public function testTheMinimumLaravelDataProfileIsLenientWithoutAJsonBody(): void
    {
        $dataMin = $this->generate(spec: self::scalarSpec(), namespace: 'CapabilityScalarDataMinForm', mode: 'laravel-data');
        LaravelDataContainer::boot();

        $dto = call_user_func([$dataMin, 'validateAndCreate'], ['flag' => '1', 'weight' => '2.5', 'knob' => ['on' => '0']]);
        $this->assertTrue($dto->flag);
        $this->assertSame(2.5, $dto->weight);
    }

    /**
     * `rules()` are Laravel's lenient ones on a 12.21 target too, for every class: the query, path and
     * header parameters, a form body together with the class it nests — `"1"` there is a boolean — and the
     * JSON body classes, whose JSON types `withValidator()` reads from the raw body.
     */
    public function testRulesStayLenientOnEveryWire(): void
    {
        foreach (['laravel' => self::target(mode: 'laravel', framework: '12.21'), 'laravel-data' => self::target(mode: 'laravel-data', framework: '4.11')] as $mode => $target) {
            $namespace = 'CapabilityWires' . str_replace('-', '', ucwords($mode, '-'));
            $this->generate(spec: self::scalarSpec(), namespace: $namespace, mode: $mode, profileTarget: $target);
            $directory = $this->outputDirectory . '/' . $namespace;
            $listed = scandir($directory);
            $this->assertIsArray($listed);

            foreach (['ApiTestWidgetsPostQueryParams.php', 'Gadget.php', 'Dial.php', 'Probe.php', 'Knob.php'] as $lenientFile) {
                $this->assertContains($lenientFile, $listed, $mode);
                $source = (string)file_get_contents($directory . '/' . $lenientFile);
                $this->assertStringNotContainsString(':strict', $source, $mode . ' ' . $lenientFile);
            }

            /** @var class-string $gadget */
            $gadget = $namespace . '\Gadget';
            $this->assertSame([], $this->rulesErrors($gadget, '{"flag":"1","weight":"2.5","dial":{"on":"0"}}'), $mode);
            /** @var class-string $params */
            $params = $namespace . '\ApiTestWidgetsPostQueryParams';
            $this->assertSame([], $this->rulesErrors($params, '{"size":"2.5","shiny":"1"}'), $mode);
        }
    }

    /**
     * @param class-string $fqcn
     * @return list<string> the paths `rules()` alone refuses
     */
    private function rulesErrors(string $fqcn, string $json): array
    {
        /** @var array<string, mixed> $payload */
        $payload = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        /** @var array<string, mixed> $rules */
        $rules = call_user_func([$fqcn, 'rules']);
        $validator = (new Factory(new Translator(new ArrayLoader(), 'en')))->make($payload, $rules);
        $validator->passes();

        return array_keys($validator->errors()->toArray());
    }

    /**
     * @param class-string $fqcn
     */
    private function symfonyAccepts(string $fqcn, string $json): bool
    {
        return $this->symfonyOutcome($fqcn, $json, self::SYMFONY_REQUEST_PAYLOAD_CONTEXT)->isAccepted();
    }

    private static function serializerBuildsUnionCollections(): bool
    {
        return version_compare((string)InstalledVersions::getVersion('symfony/serializer'), '8.2.0', '>=');
    }

    private static function target(string $mode, string $framework): Target
    {
        return new Target(
            mode: $mode,
            php: Version::fromString(Target::MINIMUM_PHP),
            framework: Version::fromString($framework),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private static function unionCollectionSpec(): array
    {
        $animal = ['$ref' => '#/components/schemas/Animal'];

        return [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => self::jsonBodyPath('/api/test/zoo', 'Probe'),
            'components' => [
                'schemas' => [
                    'Probe' => [
                        'type' => 'object',
                        'required' => ['zoo'],
                        'properties' => [
                            'zoo' => ['type' => 'array', 'items' => ['oneOf' => [$animal, ['type' => 'string', 'maxLength' => 3]]]],
                            'zooByName' => ['type' => 'object', 'additionalProperties' => ['anyOf' => [$animal, ['type' => 'boolean']]]],
                            'herds' => ['type' => 'array', 'items' => ['type' => 'array', 'items' => ['oneOf' => [$animal, ['type' => 'string']]]]],
                        ],
                    ],
                    'Animal' => [
                        'oneOf' => [['$ref' => '#/components/schemas/Lion'], ['$ref' => '#/components/schemas/Otter']],
                        'discriminator' => [
                            'propertyName' => 'kind',
                            'mapping' => ['lion' => '#/components/schemas/Lion', 'otter' => '#/components/schemas/Otter'],
                        ],
                    ],
                    'Lion' => [
                        'type' => 'object',
                        'required' => ['kind', 'mane'],
                        'properties' => ['kind' => ['type' => 'string'], 'mane' => ['type' => 'integer', 'minimum' => 0]],
                    ],
                    'Otter' => [
                        'type' => 'object',
                        'required' => ['kind', 'whiskers'],
                        'properties' => ['kind' => ['type' => 'string'], 'whiskers' => ['type' => 'string', 'minLength' => 2]],
                    ],
                ],
            ],
        ];
    }

    /**
     * `Probe` is a JSON body, with `Knob` nested; `Gadget` is a form body, with `Dial` nested; the
     * operation's parameters make `ApiTestWidgetsPostQueryParams`.
     *
     * @return array<string, mixed>
     */
    private static function scalarSpec(): array
    {
        $scalars = ['flag' => ['type' => 'boolean'], 'weight' => ['type' => 'number']];

        return [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => [
                '/api/test/widgets/{size}' => [
                    'post' => [
                        'operationId' => 'postWidget',
                        'parameters' => [
                            ['name' => 'size', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'number']],
                            ['name' => 'shiny', 'in' => 'query', 'schema' => ['type' => 'boolean']],
                        ],
                        'requestBody' => [
                            'required' => true,
                            'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Probe']]],
                        ],
                        'responses' => ['204' => ['description' => 'ok']],
                    ],
                ],
                '/api/test/gadgets' => [
                    'post' => [
                        'requestBody' => [
                            'required' => true,
                            'content' => ['application/x-www-form-urlencoded' => ['schema' => ['$ref' => '#/components/schemas/Gadget']]],
                        ],
                        'responses' => ['204' => ['description' => 'ok']],
                    ],
                ],
            ],
            'components' => [
                'schemas' => [
                    'Probe' => [
                        'type' => 'object',
                        'required' => ['flag'],
                        'properties' => $scalars + [
                            'flags' => ['type' => 'array', 'items' => ['type' => 'boolean']],
                            'knob' => ['$ref' => '#/components/schemas/Knob'],
                        ],
                    ],
                    'Knob' => [
                        'type' => 'object',
                        'properties' => ['on' => ['type' => 'boolean'], 'ratio' => ['type' => 'number']],
                    ],
                    'Gadget' => [
                        'type' => 'object',
                        'properties' => $scalars + ['dial' => ['$ref' => '#/components/schemas/Dial']],
                    ],
                    'Dial' => [
                        'type' => 'object',
                        'properties' => ['on' => ['type' => 'boolean']],
                    ],
                ],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function jsonBodyPath(string $path, string $schema): array
    {
        return [
            $path => [
                'post' => [
                    'requestBody' => [
                        'required' => true,
                        'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/' . $schema]]],
                    ],
                    'responses' => ['204' => ['description' => 'ok']],
                ],
            ],
        ];
    }

    private function deleteRecursively(string $path): void
    {
        if (!file_exists($path)) {
            return;
        }
        if (is_file($path) || is_link($path)) {
            unlink($path);

            return;
        }
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                $this->deleteRecursively($path . '/' . $entry);
            }
        }
        rmdir($path);
    }
}
