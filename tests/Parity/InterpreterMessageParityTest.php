<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Parity;

use Illuminate\Http\Request as LaravelRequest;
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
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\PropertyInfo\Extractor\PhpDocExtractor;
use Symfony\Component\PropertyInfo\Extractor\ReflectionExtractor;
use Symfony\Component\PropertyInfo\PropertyInfoExtractor;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactory;
use Symfony\Component\Serializer\Mapping\Loader\AttributeLoader;
use Symfony\Component\Serializer\NameConverter\MetadataAwareNameConverter;
use Symfony\Component\Serializer\Normalizer\ArrayDenormalizer;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;
use Symfony\Component\Validator\Validation;
use Throwable;
use Yiisoft\Translator\CategorySource;
use Yiisoft\Translator\IdMessageReader;
use Yiisoft\Translator\IntlMessageFormatter;
use Yiisoft\Translator\MessageFormatterInterface;
use Yiisoft\Translator\SimpleMessageFormatter;
use Yiisoft\Translator\Translator as Yii3Translator;
use Yiisoft\Validator\Validator as Yii3Validator;

/**
 * The parity suites compare VERDICTS. This one compares the SENTENCE.
 *
 * Keywords Laravel and Symfony have no rule for are enforced by the same interpreter in all three
 * modes, so their message is written by this package — and must therefore read identically wherever
 * it comes from. Only the subject differs, by design and per mode:
 *
 *     runtime   param "f" must contain unique items
 *     symfony   field "f" must contain unique items
 *     laravel   f must contain unique items
 *
 * Laravel keys its error bag by path, so the message carries a bare path; the other two carry the
 * subject inside the sentence because they surface as a single exception / violation message.
 *
 * Keywords a framework DOES have a rule for are deliberately absent here: `exclusiveMinimum` reads
 * "This value should be greater than 3." in Symfony mode and `multipleOf` reads `validation.multiple_of`
 * in Laravel mode, because those are the framework's own constraints — a user's translations apply, and
 * overriding them would be worse than the divergence.
 */
final class InterpreterMessageParityTest extends TestCase
{
    use ComparesModes;

    private string $outputDirectory;

    protected function setUp(): void
    {
        $this->outputDirectory = __DIR__ . '/output-message-parity';
        if (!is_dir($this->outputDirectory)) {
            mkdir($this->outputDirectory, 0o755, true);
        }
    }

    protected function tearDown(): void
    {
        $this->deleteRecursively($this->outputDirectory);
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

    /**
     * @param array<string, mixed> $propertySchema
     */
    #[DataProvider('interpreterOwnedProvider')]
    public function testTheSentenceIsTheSameInEveryMode(
        string $key,
        array $propertySchema,
        string $invalidJson,
        string $expectedSentence,
    ): void {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Probe' => [
                        'type' => 'object',
                        'required' => ['f'],
                        'properties' => ['f' => $propertySchema],
                    ],
                ],
            ],
        ];

        foreach (GenerationMode::cases() as $mode) {
            $reported = $this->messages($mode, $spec, $key, $invalidJson);
            $this->assertNotSame([], $reported, sprintf('%s mode reported nothing for %s', $mode->value, $key));

            $sentences = array_map(
                callback: fn(string $message): string => $this->withoutSubject($message, $mode),
                array: $reported,
            );
            $this->assertContains(
                needle: $expectedSentence,
                haystack: $sentences,
                message: sprintf(
                    "%s mode words %s differently\n expected: %s\n reported: %s",
                    $mode->value,
                    $key,
                    $expectedSentence,
                    implode(' | ', $reported),
                ),
            );
        }
    }

    /**
     * @return array<string, array{0: string, 1: array<string, mixed>, 2: string, 3: string}>
     */
    public static function interpreterOwnedProvider(): array
    {
        $cases = [
            'contains' => [
                [
                    'type' => 'array',
                    'items' => ['type' => 'integer'],
                    'contains' => ['type' => 'integer', 'minimum' => 5],
                ],
                '{"f":[1,2]}',
                "must contain at least 1 item(s) matching the 'contains' schema.",
            ],
            'minContains' => [
                [
                    'type' => 'array',
                    'items' => ['type' => 'integer'],
                    'contains' => ['type' => 'integer', 'minimum' => 5],
                    'minContains' => 2,
                ],
                '{"f":[5,1]}',
                "must contain at least 2 item(s) matching the 'contains' schema.",
            ],
            'maxContains' => [
                [
                    'type' => 'array',
                    'items' => ['type' => 'integer'],
                    'contains' => ['type' => 'integer', 'minimum' => 5],
                    'maxContains' => 1,
                ],
                '{"f":[5,6]}',
                "must contain at most 1 item(s) matching the 'contains' schema.",
            ],
            'not' => [
                ['not' => ['type' => 'string', 'pattern' => '^a']],
                '{"f":"ab"}',
                "must not match the 'not' schema.",
            ],
            'uniqueItems over objects' => [
                [
                    'type' => 'array',
                    'items' => ['type' => 'object', 'properties' => ['a' => ['type' => 'integer']]],
                    'uniqueItems' => true,
                ],
                '{"f":[{"a":1},{"a":1}]}',
                'must contain unique items.',
            ],
            'propertyNames' => [
                [
                    'type' => 'object',
                    'additionalProperties' => ['type' => 'integer'],
                    'propertyNames' => ['pattern' => '^x'],
                ],
                '{"f":{"y":1}}',
                'key "y" must match pattern ^x.',
            ],
            // A quote or a backslash in the key is escaped, as in a member's name: `key "y"z"` read as the key `y` (5.4).
            'propertyNames, a quote in the key' => [
                [
                    'type' => 'object',
                    'additionalProperties' => ['type' => 'integer'],
                    'propertyNames' => ['pattern' => '^x'],
                ],
                '{"f":{"y\"z\\\":1}}',
                'key "y\"z\\\" must match pattern ^x.',
            ],
        ];

        $withKey = [];
        foreach ($cases as $key => [$schema, $json, $sentence]) {
            $withKey[$key] = [$key, $schema, $json, $sentence];
        }

        return $withKey;
    }

    /**
     * The schema `false` refuses with "is not allowed by the schema" in every mode.
     *
     * The generator spells `false` as `not: {}`, and the emitted interpreter used to say so: laravel,
     * laravel-data and yii3 answered `must not match the 'not' schema` for a document that never wrote
     * `not`, and `items: false` read `has an item at index 0 which the schema does not allow`, while
     * runtime said "is not allowed by the schema" for all three. The subject is named per mode — an item
     * is `"f".0` in runtime and `f[0]` in the interpreter — so only the sentence after it is compared.
     *
     * @param array<string, mixed>|false $propertySchema
     */
    #[DataProvider('falseSchemaProvider')]
    public function testAFalseSchemaReadsAsNotAllowedInEveryMode(array|false $propertySchema, string $invalidJson): void
    {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Nothing' => false,
                    'Probe' => [
                        'type' => 'object',
                        'properties' => ['f' => $propertySchema],
                    ],
                ],
            ],
        ];

        foreach (GenerationMode::cases() as $mode) {
            $reported = $this->messages($mode, $spec, 'false schema', $invalidJson);
            $joined = implode(' | ', $reported);

            $this->assertNotSame([], $reported, sprintf('%s mode accepted %s', $mode->value, $invalidJson));
            $this->assertStringContainsString(
                needle: 'is not allowed by the schema',
                haystack: $joined,
                message: sprintf('%s mode words a false schema differently', $mode->value),
            );
            $this->assertStringNotContainsString("'not' schema", $joined, $mode->value . ' mode names a keyword the document never wrote');
            $this->assertStringNotContainsString('does not allow', $joined, $mode->value . ' mode words items: false differently');
        }
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>|false, 1: string}>
     */
    public static function falseSchemaProvider(): iterable
    {
        yield 'a property that is false' => [false, '{"f":1}'];
        yield 'a $ref to a false component' => [['$ref' => '#/components/schemas/Nothing'], '{"f":1}'];
        yield 'items: false' => [['type' => 'array', 'items' => false], '{"f":[1]}'];
    }

    /**
     * A nested `required` is the one place the subject itself differs beyond the prefix: runtime reports
     * `param "f".b`, Laravel `f.b`, and Symfony just `field "b"` — its constraint sits on the nested
     * DTO's own class, so the parent path is carried by the violation's `getPropertyPath()` rather than
     * by the sentence. The claim is the same in all three; where it hangs is not.
     */
    public function testANestedRequiredNamesTheMissingKeyInEveryMode(): void
    {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Probe' => [
                        'type' => 'object',
                        'required' => ['f'],
                        'properties' => [
                            'f' => [
                                'type' => 'object',
                                'properties' => [
                                    'a' => ['type' => 'integer'],
                                    'b' => ['type' => 'integer'],
                                ],
                                'dependentRequired' => ['a' => ['b']],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $key = 'nested dependentRequired';
        $json = '{"f":{"a":1}}';

        foreach (GenerationMode::cases() as $mode) {
            $messages = $this->messages($mode, $spec, $key, $json);

            $matching = array_filter(
                array: $messages,
                callback: static fn(string $message): bool => str_ends_with($message, 'b is required when a is present.')
                    || str_ends_with($message, '"b" is required when a is present.'),
            );
            $this->assertNotSame(
                expected: [],
                actual: $matching,
                message: sprintf('%s mode worded it differently: %s', $mode->value, implode(' | ', $messages)),
            );
        }
    }

    /**
     * A union that gates every branch out by type has no branch reason to report, and the bare
     * "does not match any oneOf branch" left the caller guessing. Naming the accepted types and the one
     * received is the same sentence in the runtime validator and in the emitted interpreter.
     */
    public function testAUnionMismatchNamesTheAcceptedTypes(): void
    {
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Probe' => [
                        'type' => 'object',
                        'required' => ['f'],
                        'properties' => [
                            'f' => [
                                'oneOf' => [
                                    ['type' => 'object', 'properties' => ['a' => ['type' => 'integer']]],
                                    ['type' => 'integer'],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        // Only Laravel mode reaches the interpreter here: the other two bind the payload into typed PHP
        // first, and a bool is refused by the property type before any constraint runs.
        $laravel = $this->messages(GenerationMode::Laravel, $spec, 'union mismatch', '{"f":true}');
        $this->assertContains(
            needle: 'field "f" does not match any oneOf branch (expected object or integer, got boolean).',
            haystack: $laravel,
        );

        // The runtime validator writes the same sentence when it is handed the value directly — asserted
        // against its own API in DtoValidatorTest, which is where that entry point is covered.
    }

    /**
     * ONE violation, ONE message — in every mode.
     *
     * The suite's other tests ask whether a sentence is PRESENT, which cannot see a second copy of it. Two
     * modes have already shipped a duplicate: Laravel mode reported a rule-expressible keyword twice (the
     * framework's message plus the interpreter's, fixed by `laravelPruneRuleCoveredKeywords()`), and
     * laravel-data mode reported a missing nested key twice — `{"tags.0.id": ["validation.present"]}` from
     * the nested rule resolution it injects on top of the emitted `rules()`, plus `tags[0].id is required`
     * from the interpreter. Neither was visible to a verdict comparison: both modes correctly REJECTED the
     * payload, just twice over.
     *
     * A nested `required` is the probe because it is the one keyword every mode enforces from a different
     * layer, which is exactly where two layers can both speak up.
     */
    public function testOneViolationIsReportedOnceInEveryMode(): void
    {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Probe' => [
                        'type' => 'object',
                        'required' => ['tags'],
                        'properties' => [
                            'tags' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Tag']],
                        ],
                    ],
                    'Tag' => [
                        'type' => 'object',
                        'required' => ['id'],
                        'properties' => ['id' => ['type' => 'integer']],
                    ],
                ],
            ],
        ];

        foreach (GenerationMode::cases() as $mode) {
            $messages = $this->messages($mode, $spec, 'one violation one message', '{"tags":[{}]}');

            $this->assertCount(
                expectedCount: 1,
                haystack: $messages,
                message: sprintf(
                    "%s mode reports one missing nested key %d times:\n %s",
                    $mode->value,
                    count($messages),
                    implode("\n ", $messages),
                ),
            );
        }
    }

    /**
     * A value of the wrong type for an `enum` or a `const` is refused once. `{"f": "nonsense"}` for
     * `{type: integer, enum: [0, 1]}` came back from runtime as "must be one of: 0, 1." AND "must be of
     * type integer." (5.3.6): the `type` refuses the value already, and the second sentence was noise.
     *
     * @param array<string, mixed> $propertySchema
     */
    #[DataProvider('wrongTypeForAnEnumProvider')]
    public function testAWrongTypeForAnEnumIsReportedOnceInEveryMode(array $propertySchema, string $json): void
    {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Probe' => [
                        'type' => 'object',
                        'properties' => ['f' => $propertySchema],
                    ],
                ],
            ],
        ];

        foreach (GenerationMode::cases() as $mode) {
            // yii3 through `ValidatingHydrator`, the setup README.yii3 requires: a plain `hydrate()` throws
            // on `ProbeF::from('nonsense')`, and the suite's reader turns that into no message at all.
            $messages = $mode === GenerationMode::Yii3
                ? $this->yii3ValidatedMessages($spec, 'wrong type for an enum', $json)
                : $this->messages($mode, $spec, 'wrong type for an enum', $json);

            $this->assertCount(
                expectedCount: 1,
                haystack: $messages,
                message: sprintf(
                    "%s mode reports one wrong type %d times:\n %s",
                    $mode->value,
                    count($messages),
                    implode("\n ", $messages),
                ),
            );
        }
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function wrongTypeForAnEnumProvider(): array
    {
        return [
            'text for an integer enum' => [['type' => 'integer', 'enum' => [0, 1]], '{"f":"nonsense"}'],
            'a number for a string enum' => [['type' => 'string', 'enum' => ['alpha', 'beta']], '{"f":5}'],
            'text for an integer const' => [['type' => 'integer', 'const' => 1], '{"f":"nonsense"}'],
            'an object for a string enum' => [['type' => 'string', 'enum' => ['alpha']], '{"f":{"a":1}}'],
        ];
    }

    /**
     * @param array<string, mixed> $spec
     * @return array<int, string>
     */
    private function yii3ValidatedMessages(array $spec, string $key, string $json): array
    {
        $fqcn = $this->generate($spec, $this->namespaceFor(GenerationMode::Yii3, $key), 'yii3');
        $payload = json_decode($json, true);
        $this->assertIsArray($payload);
        $result = (new Yii3Container())->hydrateValidatedInput(class: $fqcn, payload: $payload)->getValidationResult();
        $this->assertNotNull($result);

        return array_map(
            callback: static fn(object $error): string => $error->getMessage(),
            array: $result->getErrors(),
        );
    }

    /**
     * A keyword a native constraint checks is not checked by the interpreter too. A property whose
     * `format` only the interpreter can judge (`int64`, `uuid`) handed it every keyword it had in Symfony
     * mode, the bound `Assert\Range` already enforces included: `{"mane": -1}` came back twice, once in
     * Symfony's words and once in the interpreter's.
     *
     * @param array<string, mixed> $propertySchema
     */
    #[DataProvider('keywordBesideAnInterpreterFormatProvider')]
    public function testAKeywordBesideAnInterpreterFormatIsReportedOnceInEveryMode(array $propertySchema, string $json): void
    {
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => ['Probe' => [
                'type' => 'object',
                'required' => ['mane'],
                'properties' => ['mane' => $propertySchema],
            ]]],
        ];

        foreach (GenerationMode::cases() as $mode) {
            $messages = $this->messages($mode, $spec, 'beside a format ' . md5((string)json_encode($propertySchema)), $json);

            $this->assertCount(
                expectedCount: 1,
                haystack: $messages,
                message: sprintf("%s mode:\n %s", $mode->value, implode("\n ", $messages)),
            );
        }
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function keywordBesideAnInterpreterFormatProvider(): iterable
    {
        yield 'minimum beside int64' => [['type' => 'integer', 'format' => 'int64', 'minimum' => 0], '{"mane": -1}'];
        yield 'maximum beside int64' => [['type' => 'integer', 'format' => 'int64', 'maximum' => 5], '{"mane": 6}'];
        yield 'minLength beside uuid' => [
            ['type' => 'string', 'format' => 'uuid', 'minLength' => 40],
            '{"mane": "123e4567-e89b-12d3-a456-426614174000"}',
        ];
        yield 'pattern beside uuid' => [
            ['type' => 'string', 'format' => 'uuid', 'pattern' => '^0'],
            '{"mane": "123e4567-e89b-12d3-a456-426614174000"}',
        ];
    }

    /**
     * A member's pattern mismatch is reported ONCE, in every mode, whichever path reaches the member.
     *
     * In the Laravel modes these patterns moved from the native `regex:` rule on the wildcard path to
     * the interpreter (a native rule cannot stop at the first member the regex engine gives up on).
     * Moving a keyword is exactly where both halves can end up owning it — the rule still emitted, the
     * prune no longer dropping it — so each wildcard spelling is counted here.
     *
     * @param array<string, mixed> $spec
     */
    #[DataProvider('memberPatternProvider')]
    public function testAMemberPatternMismatchIsReportedOnceInEveryMode(array $spec, string $json): void
    {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        $key = 'member pattern ' . md5((string)json_encode([$spec, $json]));
        foreach (GenerationMode::cases() as $mode) {
            $messages = $this->messages($mode, $spec, $key, $json);

            $this->assertCount(
                expectedCount: 1,
                haystack: $messages,
                message: sprintf(
                    "%s mode reports one member pattern mismatch %d times:\n %s",
                    $mode->value,
                    count($messages),
                    implode("\n ", $messages),
                ),
            );
        }
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function memberPatternProvider(): iterable
    {
        $letters = ['type' => 'string', 'pattern' => '^[a-z]+$'];
        $probe = static fn(array $propertySchema, array $more = []): array => [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Probe' => [
                        'type' => 'object',
                        'required' => ['f'],
                        'properties' => ['f' => $propertySchema],
                    ],
                    ...$more,
                ],
            ],
        ];
        $widget = ['Widget' => ['type' => 'object', 'properties' => ['name' => $letters]]];

        yield 'property' => [$probe($letters), '{"f":"alpha1"}'];
        yield 'list items' => [$probe(['type' => 'array', 'items' => $letters]), '{"f":["alpha","beta1"]}'];
        // Laravel skips most rules for an empty string; the pattern still has to refuse it.
        yield 'list items: an empty member' => [$probe(['type' => 'array', 'items' => $letters]), '{"f":["alpha",""]}'];
        yield 'items of items' => [
            $probe(['type' => 'array', 'items' => ['type' => 'array', 'items' => $letters]]),
            '{"f":[["alpha"],["beta1"]]}',
        ];
        yield 'map values' => [
            $probe(['type' => 'object', 'additionalProperties' => $letters]),
            '{"f":{"red":"alpha","blue":"beta1"}}',
        ];
        yield '$ref property' => [$probe(['$ref' => '#/components/schemas/Widget'], $widget), '{"f":{"name":"beta1"}}'];
        yield '$ref items' => [
            $probe(['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Widget']], $widget),
            '{"f":[{"name":"alpha"},{"name":"beta1"}]}',
        ];
    }

    /**
     * The engine giving up inside `not`, `if` or `contains` names the member it gave up on. `not`, `if`
     * and `contains` ask the interpreter "does this match?" and had no path to pass down, so the failure
     * carried the placeholder `payload` up to the refusal: `payload could not be checked: …` named
     * neither `f` nor its index, where a direct `pattern` on the same member says `f[0]`. The refusal
     * itself was right; the sentence pointed nowhere.
     *
     * Every mode must name the member — each in its own spelling of a path — and no mode may say
     * `payload`. The direct-pattern neighbour pins the wording the others are measured against.
     *
     * @param array<string, mixed> $propertySchema
     */
    #[DataProvider('engineFailureInAMatchProvider')]
    public function testAnEngineFailureInsideAMatchNamesTheMember(array $propertySchema, string $json, string $member): void
    {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Probe' => ['type' => 'object', 'required' => ['f'], 'properties' => ['f' => $propertySchema]],
                ],
            ],
        ];
        $key = 'engine failure path ' . md5((string)json_encode([$propertySchema, $json]));

        foreach (GenerationMode::cases() as $mode) {
            $messages = $this->messages($mode, $spec, $key, $json);
            $gaveUp = array_values(array: array_filter(
                array: $messages,
                callback: static fn(string $message): bool => str_contains($message, 'the regex engine gave up on pattern'),
            ));

            $this->assertCount(
                expectedCount: 1,
                haystack: $gaveUp,
                message: sprintf("%s mode:\n %s", $mode->value, implode("\n ", $messages)),
            );
            $this->assertStringNotContainsString(needle: 'payload', haystack: $gaveUp[0], message: $mode->value);
            $this->assertMatchesRegularExpression(
                pattern: $member,
                string: $gaveUp[0],
                message: sprintf('%s mode must name the member it gave up on', $mode->value),
            );
        }
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string, string}>
     */
    public static function engineFailureInAMatchProvider(): iterable
    {
        $words = '^([a-zA-Z0-9]+\s?)*$';
        $burning = str_repeat('a', 26) . '!';
        $list = (string)json_encode(['f' => [$burning, $burning]]);
        // `f[0]` (interpreter), `"f".0` (runtime): the first member, whichever way the mode spells it.
        $firstMember = '/\bf"?(\[0\]|\.0)(?![0-9])/';
        // The property itself, not one of its members.
        $property = '/(^|[ "])f"? could not be checked/';

        yield 'items: direct pattern' => [
            ['type' => 'array', 'items' => ['type' => 'string', 'pattern' => $words]],
            $list,
            $firstMember,
        ];
        yield 'items: not pattern' => [
            ['type' => 'array', 'items' => ['type' => 'string', 'not' => ['pattern' => $words]]],
            $list,
            $firstMember,
        ];
        yield 'items: if pattern' => [
            ['type' => 'array', 'items' => ['type' => 'string', 'if' => ['pattern' => $words], 'then' => ['maxLength' => 0]]],
            $list,
            $firstMember,
        ];
        yield 'contains pattern' => [
            ['type' => 'array', 'contains' => ['type' => 'string', 'pattern' => $words]],
            $list,
            $firstMember,
        ];
        yield 'property: not pattern' => [
            ['type' => 'string', 'not' => ['pattern' => $words]],
            (string)json_encode(['f' => $burning]),
            $property,
        ];
    }

    /**
     * A property-level `allOf` reports each violation ONCE, in every mode.
     *
     * 2.15.11 taught the emitted interpreter the keyword — it had none, so an `allOf` that could not be
     * folded into attributes was carried in the constants and checked by nothing. The risk of teaching
     * it is the opposite failure: where a mode's own rules already cover a keyword, the interpreter
     * would say the same thing a second time. Laravel is the case to watch — its rule map already
     * spells `pet.test` as `['string']` — so both a missing key and a wrong type are asserted here.
     *
     * yii3 was the last mode to answer, and it took a second fix (2.15.12): the class synthesized for
     * an `allOf` property was emitted with the properties merged and the CONSTRAINTS dropped, so
     * nothing asserted the `required` at all. It reported zero messages, which this test pinned as zero
     * on purpose — so that the day it changed was a failing test rather than silence. It changed.
     */
    public function testAPropertyLevelAllOfReportsEachViolationOnceInEveryMode(): void
    {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Probe' => [
                        'type' => 'object',
                        'required' => ['bag'],
                        'properties' => [
                            'bag' => ['allOf' => [
                                [
                                    'type' => 'object',
                                    'required' => ['test'],
                                    'properties' => ['test' => ['type' => 'string']],
                                ],
                            ]],
                        ],
                    ],
                ],
            ],
        ];

        foreach ([
            'missing key' => '{"bag":{}}',
            'wrong type' => '{"bag":{"test":5}}',
        ] as $case => $json) {
            foreach (GenerationMode::cases() as $mode) {
                $messages = $this->messages($mode, $spec, 'allOf once ' . $case, $json);

                // A WRONG TYPE never reaches a rule in yii3: `PhpNativeTypeCaster` turns 5 into "5"
                // while hydrating, so the value the validator sees is valid. That is the framework's
                // own behaviour, declared for every scalar case in
                // `ValidationParityTest::declaredDivergences()`, and it is not what this test is
                // about — a MISSING key, which no cast can invent, is answered by all five.
                $expected = ($case === 'wrong type' && $mode === GenerationMode::Yii3) ? 0 : 1;

                $this->assertCount(
                    expectedCount: $expected,
                    haystack: $messages,
                    message: sprintf(
                        "%s mode reports a %s violation %d times, expected %d:\n %s",
                        $mode->value,
                        $case,
                        count($messages),
                        $expected,
                        implode("\n ", $messages),
                    ),
                );
            }
        }
    }

    /**
     * How each mode names the subject of the sentence. Stripping it is what lets the CLAIM be compared
     * across modes whose surfaces differ by design (a single exception message, a violation, an error
     * bag keyed by path).
     */
    private function withoutSubject(string $message, GenerationMode $mode): string
    {
        $prefix = match ($mode) {
            GenerationMode::Runtime => 'param "f" ',
            GenerationMode::Symfony => 'field "f" ',
            // The body is judged whole against its wire schema (5.0), so the first level is named as the
            // runtime validator's caller and Symfony name it; the error bag stays keyed by the dotted path.
            GenerationMode::Laravel => 'field "f" ',
            GenerationMode::LaravelData => 'field "f" ',
            // The interpreter is entered from a class-level #[Callback] with the OBJECT payload — the
            // same view Symfony mode feeds it — so the sentence names the field the same way.
            GenerationMode::Yii3 => 'field "f" ',
        };

        return str_starts_with($message, $prefix) ? substr($message, strlen($prefix)) : $message;
    }

    /**
     * A brace in a message is TEXT, whoever put it there, in every mode.
     *
     * The interpreter's sentences quote the schema (`must equal {"tint":"red"}`, `must match pattern
     * ^a{2}$`) and the payload (a key the client chose names the path). yiisoft/validator runs every
     * message it is handed through its translator, and both of its formatters read `{…}` as a
     * placeholder: `SimpleMessageFormatter` — the default whenever ext-intl is absent — threw
     * `""tint":"red"" parameter's value is missing.` from inside validation, a 500 for a payload the
     * client could pick, and `IntlMessageFormatter` swallows the pattern or substitutes a name it knows.
     * So yii3 is driven once with the validator it builds by default and once per formatter, pinned —
     * the suite must hold on a runner with intl AND on one without.
     *
     * @param array<string, mixed> $propertySchema
     * @param array<string, array{expected: mixed, reason: string}> $diverges
     */
    #[DataProvider('bracedMessageProvider')]
    public function testABraceInAMessageReadsLiterallyInEveryMode(
        string $key,
        array $propertySchema,
        string $invalidJson,
        string $literal,
        array $diverges,
    ): void {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Probe' => [
                        'type' => 'object',
                        'required' => ['f'],
                        'properties' => ['f' => $propertySchema],
                    ],
                ],
            ],
        ];

        $quoting = static fn(array $messages): array => array_values(array: array_filter(
            array: $messages,
            callback: static fn(string $message): bool => str_contains($message, $literal),
        ));

        $this->assertEveryModeYields(
            expected: true,
            observe: fn(GenerationMode $mode): bool => $quoting($this->messages($mode, $spec, $key, $invalidJson)) !== [],
            diverges: $diverges,
            context: $key,
        );

        $formatters = ['simple' => new SimpleMessageFormatter()];
        if (extension_loaded('intl')) {
            $formatters['intl'] = new IntlMessageFormatter();
        }
        foreach ($formatters as $name => $formatter) {
            $reported = $this->yii3Messages(
                spec: $spec,
                key: $key,
                json: $invalidJson,
                container: new Yii3Container(validator: $this->yii3ValidatorFormattingWith($formatter)),
            );
            $this->assertNotSame(
                expected: [],
                actual: $quoting($reported),
                message: sprintf(
                    "yii3 mode with the %s formatter lost the literal %s in %s\n reported: %s",
                    $name,
                    $literal,
                    $key,
                    implode(' | ', $reported),
                ),
            );
        }
    }

    /**
     * @return array<string, array{0: string, 1: array<string, mixed>, 2: string, 3: string, 4: array<string, array{expected: mixed, reason: string}>}>
     */
    public static function bracedMessageProvider(): array
    {
        $cases = [
            'const object' => [
                ['type' => 'object', 'const' => ['tint' => 'red']],
                '{"f":{"tint":"blue"}}',
                '{"tint":"red"}',
            ],
            'enum with an object member' => [
                ['enum' => [['tint' => 'green'], 7]],
                '{"f":{"tint":"blue"}}',
                '{"tint":"green"}',
            ],
            'pattern with a quantifier' => [
                ['type' => 'array', 'items' => ['type' => 'string', 'pattern' => '^a{2}$']],
                '{"f":["a"]}',
                '^a{2}$',
            ],
            'payload key that reads as a placeholder' => [
                [
                    'type' => 'object',
                    'additionalProperties' => ['type' => 'integer'],
                    'propertyNames' => ['pattern' => '^[a-z]+$'],
                ],
                '{"f":{"{property}":1}}',
                '{property}',
            ],
        ];

        $withKey = [];
        foreach ($cases as $key => [$schema, $json, $literal]) {
            $withKey[$key] = [$key, $schema, $json, $literal, []];
        }

        return $withKey;
    }

    /**
     * The validator yiisoft/validator builds when given none, with the formatter chosen by the test
     * instead of by `extension_loaded('intl')`.
     */
    private function yii3ValidatorFormattingWith(MessageFormatterInterface $formatter): Yii3Validator
    {
        $translator = new Yii3Translator();
        $translator->addCategorySources(new CategorySource(
            name: Yii3Validator::DEFAULT_TRANSLATION_CATEGORY,
            reader: new IdMessageReader(),
            formatter: $formatter,
        ));

        return new Yii3Validator(translator: $translator);
    }

    /**
     * @return array<int, string>
     */
    private function messages(GenerationMode $mode, array $spec, string $key, string $json): array
    {
        return match ($mode) {
            GenerationMode::Runtime => $this->runtimeMessages($spec, $key, $json),
            GenerationMode::Symfony => $this->symfonyMessages($spec, $key, $json),
            GenerationMode::Laravel => $this->laravelMessages($spec, $key, $json),
            GenerationMode::LaravelData => $this->laravelDataMessages($spec, $key, $json),
            GenerationMode::Yii3 => $this->yii3Messages($spec, $key, $json),
        };
    }

    /**
     * @param array<string, mixed> $spec
     * @return array<int, string>
     */
    private function runtimeMessages(array $spec, string $key, string $json): array
    {
        $fqcn = $this->generate($spec, $this->namespaceFor(GenerationMode::Runtime, $key), 'runtime');
        $request = Request::create('/', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], $json);

        try {
            (new DtoNormalizer())->validateAndNormalizeToArray(
                dto: (new DtoDeserializer())->deserialize($request, $fqcn),
            );
        } catch (Throwable $exception) {
            // The runtime validator joins its errors into one exception message, one per line.
            return array_values(array_filter(array_map('trim', explode("\n", $exception->getMessage()))));
        }

        return [];
    }

    /**
     * A violation this interpreter raises names the FIELD, not just the sentence.
     *
     * Symfony groups an error response by `propertyPath` — that is what every renderer, API Platform
     * included, keys on. Attribute-produced violations carry it because the attribute sits on the
     * property; the ones this package raises come out of a class-level `#[Assert\Callback]`, which has
     * no property to sit on, so every keyword the interpreter owns was landing at the ROOT. The
     * sentence still named the field, so a human reading the body saw it and a per-field renderer
     * showed nothing.
     *
     * The trait docblock had said "paths set by the callback" since the mode was written; it was the
     * one part of that sentence the code never did.
     *
     * `contains` is the probe because Symfony has no constraint for it — an attribute would answer
     * this test instead of the interpreter.
     */
    public function testAnInterpreterViolationCarriesThePropertyPath(): void
    {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Probe' => [
                        'type' => 'object',
                        'required' => ['tags'],
                        'properties' => [
                            'tags' => [
                                'type' => 'array',
                                'items' => ['type' => 'string'],
                                'contains' => ['const' => 'hit'],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $fqcn = $this->generate($spec, $this->namespaceFor(GenerationMode::Symfony, 'violation path'), 'symfony');

        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());
        $typeExtractor = new PropertyInfoExtractor([], [new PhpDocExtractor(), new ReflectionExtractor()]);
        $serializer = new Serializer(
            normalizers: [
                new ObjectNormalizer(
                    classMetadataFactory: $classMetadataFactory,
                    nameConverter: new MetadataAwareNameConverter($classMetadataFactory),
                    propertyAccessor: null,
                    propertyTypeExtractor: $typeExtractor,
                ),
                new ArrayDenormalizer(),
            ],
            encoders: [new JsonEncoder()],
        );

        $dto = $serializer->deserialize('{"tags":["miss"]}', $fqcn, 'json');
        $violations = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator()->validate($dto);

        $this->assertCount(1, $violations, 'the payload violates exactly one keyword');

        $violation = $violations->get(0);
        $this->assertSame('tags', $violation->getPropertyPath(), 'the violation names the field');
        $this->assertStringContainsString(
            needle: 'field "tags"',
            haystack: (string)$violation->getMessage(),
            message: 'and the sentence is unchanged — the path is carried BESIDE it, not instead of it',
        );
    }

    /**
     * @param array<string, mixed> $spec
     * @return array<int, string>
     */
    private function symfonyMessages(array $spec, string $key, string $json): array
    {
        $fqcn = $this->generate($spec, $this->namespaceFor(GenerationMode::Symfony, $key), 'symfony');

        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());
        $typeExtractor = new PropertyInfoExtractor([], [new PhpDocExtractor(), new ReflectionExtractor()]);
        $serializer = new Serializer(
            normalizers: [
                new ObjectNormalizer(
                    classMetadataFactory: $classMetadataFactory,
                    nameConverter: new MetadataAwareNameConverter($classMetadataFactory),
                    propertyAccessor: null,
                    propertyTypeExtractor: $typeExtractor,
                ),
                new ArrayDenormalizer(),
            ],
            encoders: [new JsonEncoder()],
        );
        $validator = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator();

        try {
            $dto = $serializer->deserialize($json, $fqcn, 'json');
        } catch (Throwable $exception) {
            return [$exception->getMessage()];
        }

        $messages = [];
        foreach ($validator->validate($dto) as $violation) {
            $messages[] = (string)$violation->getMessage();
        }

        return $messages;
    }

    /**
     * @param array<string, mixed> $spec
     * @return array<int, string>
     */
    private function laravelMessages(array $spec, string $key, string $json): array
    {
        $fqcn = $this->generate($spec, $this->namespaceFor(GenerationMode::Laravel, $key), 'laravel');

        /** @var array<string, mixed>|null $payload */
        $payload = json_decode($json, true);
        if (!is_array($payload)) {
            return [];
        }

        /** @var array<string, mixed> $rules */
        $rules = call_user_func([$fqcn, 'rules']);
        $validator = (new Factory(new Translator(new ArrayLoader(), 'en')))->make($payload, $rules);
        if (method_exists($fqcn, 'withValidator')) {
            call_user_func([$fqcn, 'withValidator'], $validator, $json);
        }

        /** @var array<int, string> $all */
        $all = $validator->errors()->all();

        return $all;
    }

    /**
     * The messages the emitted interpreter produces in yii3 mode.
     *
     * Only the interpreter's own are compared: a native `yiisoft/validator` rule speaks Yii's language
     * (and your translations), exactly as the other framework modes speak theirs, so those are not
     * parity material. The interpreter's sentences ARE ours in every mode and must match.
     *
     * @param array<string, mixed> $spec
     * @return array<int, string>
     */
    private function yii3Messages(array $spec, string $key, string $json, ?Yii3Container $container = null): array
    {
        $fqcn = $this->generate($spec, $this->namespaceFor(GenerationMode::Yii3, $key), 'yii3');
        $payload = json_decode($json, true);
        if (!is_array($payload)) {
            return [];
        }

        $container ??= new Yii3Container();

        try {
            $result = $container->validate($container->hydrate($fqcn, $payload));
        } catch (Throwable) {
            return [];
        }

        $messages = [];
        foreach ($result->getErrors() as $error) {
            $messages[] = $error->getMessage();
        }

        return $messages;
    }

    /**
     * The same interpreter as Laravel mode, reached through laravel-data's own validation. The messages
     * must read identically — that is the claim this suite exists to hold — and the only reason a
     * separate implementation is needed is the entry point: a request, because
     * `validation_strategy` is `OnlyRequests`, and because the interpreter reads the raw body from it.
     *
     * @param array<string, mixed> $spec
     * @return array<int, string>
     */
    private function laravelDataMessages(array $spec, string $key, string $json): array
    {
        $fqcn = $this->generate($spec, $this->namespaceFor(GenerationMode::LaravelData, $key), 'laravel-data');
        LaravelDataContainer::boot();

        /** @var array<int, string> $messages */
        $messages = LaravelDataContainer::withRequest(json: $json, work: static function (LaravelRequest $request) use ($fqcn): array {
            try {
                $fqcn::from($request);
            } catch (ValidationException $exception) {
                $flattened = [];
                foreach ($exception->errors() as $perPath) {
                    foreach ($perPath as $message) {
                        $flattened[] = $message;
                    }
                }

                return $flattened;
            }

            return [];
        });

        return $messages;
    }

    /**
     * @param array<string, mixed> $spec
     * @return class-string
     */
    private function generate(array $spec, string $namespace, string $mode): string
    {
        $target = $this->outputDirectory . '/' . $namespace;
        if (!is_dir($target)) {
            mkdir($target, 0o755, true);
        }

        // Some cases make the regex engine give up on purpose; a backtracking pattern stops generation by default.
        (new GenerateDtoCommand())->withBacktrackingPatternsAllowed()->generateFromArray($spec, $target, $namespace, $mode);
        foreach (glob($target . '/*.php') ?: [] as $file) {
            require_once $file;
        }

        /** @var class-string $fqcn */
        $fqcn = $namespace . '\Probe';

        return $fqcn;
    }

    private function namespaceFor(GenerationMode $mode, string $key): string
    {
        return 'Msg' . $mode->tag() . $this->namespaceSuffix($key);
    }

    private function namespaceSuffix(string $key): string
    {
        return substr(md5($key), 0, 10);
    }
}
