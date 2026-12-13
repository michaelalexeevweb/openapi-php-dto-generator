<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Parity;

use Composer\InstalledVersions;
use ErrorException;
use Illuminate\Foundation\Http\FormRequest;
use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Tests\GenerationMode;
use OpenapiPhpDtoGenerator\Tests\LaravelData\LaravelDataContainer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Component\Validator\Validation;
use Throwable;

/**
 * One schema, however it is written, is judged the same.
 *
 * Each schema S is written eight ways in one document — inline on a property, a component named by
 * `$ref`, wrapped in `allOf`, one object deeper, as the items of a list, a `$ref` as those items, a
 * `$ref` one object deeper, a component of another document — and every payload goes through every
 * spelling in every mode. The inline spelling is the baseline: any other spelling that answers
 * differently is a place where the WAY a schema is written decides the verdict, which is the class of
 * defect 4.0.4 fixed one case of (a pass that ran over the components before the nested classes
 * existed, so one schema had two spellings and two answers).
 *
 * This test needs no oracle: it does not ask whether a verdict is right (`JsonSchemaTestSuiteTest` and
 * the parity suites do), only whether the spellings agree. Two corpora:
 *
 *   the JSON-Schema-Test-Suite groups that need no reference resolution, with their data;
 *   seeded compositions of `allOf` / `anyOf` / `oneOf` over two object components and a few inline
 *   objects, against one pool of payloads — the shapes where the generator rewrites most.
 *
 * What does not agree YET is listed in `tests/fixtures/spelling-equivalence/expectations.php`, as in
 * the suite test: an entry that starts to agree fails as loudly as a new one, so the list only shrinks
 * on purpose. Re-record with `SPELLING_RECORD=1`.
 *
 * Each corpus runs in a process of its own: thousands of generated classes stay loaded once required,
 * and in the suite's process they took it past its memory limit.
 */
#[RunTestsInSeparateProcesses]
final class SpellingEquivalenceTest extends TestCase
{
    use RunsPayloadsThroughModes;

    private const string SUITE_DIRECTORY = __DIR__ . '/../fixtures/json-schema-test-suite';
    private const string EXPECTATIONS_FILE = __DIR__ . '/../fixtures/spelling-equivalence/expectations.php';
    private const string DIALECT = 'https://json-schema.org/draft/2020-12/schema';
    private const string COMPOSITIONS = 'compositions';
    private const string BASELINE = 'inline';
    private const string OTHER_DOCUMENT = 'other.json';

    /**
     * Entries Symfony 7's serializer alone produces: it refuses `1.0` for an `int` item, Symfony 8 takes it
     * as the integer it is — the spellings then agree, and the entry is left out of what is expected.
     */
    private const array SYMFONY_7_ONLY = [
        'integer type matches integers | item | a float with zero fractional part is an integer | symfony',
        'integer type matches integers | component item | a float with zero fractional part is an integer | symfony',
    ];

    /** Keywords that need a resolver or a base URI: wrapped in another place, they would mean something else. */
    private const array UNMOVABLE_KEYWORDS = ['$ref', '$dynamicRef', '$id', '$anchor', '$dynamicAnchor', '$schema', '$defs', '$vocabulary'];

    /** The probe class of each spelling, and where the payload's value goes: `%s` is the value. */
    private const array SPELLINGS = [
        self::BASELINE => ['class' => 'PInline', 'body' => '{"f":%s}'],
        'component' => ['class' => 'PComponent', 'body' => '{"f":%s}'],
        'allOf' => ['class' => 'PAllOf', 'body' => '{"f":%s}'],
        'nested' => ['class' => 'PNested', 'body' => '{"f":{"g":%s}}'],
        'item' => ['class' => 'PItem', 'body' => '{"f":[%s]}'],
        'component item' => ['class' => 'PComponentItem', 'body' => '{"f":[%s]}'],
        'nested component' => ['class' => 'PNestedComponent', 'body' => '{"f":{"g":%s}}'],
        'external' => ['class' => 'PExternal', 'body' => '{"f":%s}'],
    ];

    /** The components every composition can name, in both documents. */
    private const array HELPERS = [
        'One' => ['type' => 'object', 'properties' => ['a' => ['type' => 'integer']]],
        'Two' => ['type' => 'object', 'required' => ['x'], 'properties' => ['x' => ['type' => 'integer']]],
    ];

    /**
     * The payloads every composition is judged against. Objects only: a composition of object schemas is
     * an object wherever it becomes a class — the documented reading of a schema with `properties` and
     * no `type` (README.support-matrix) — and the inline spelling, held as a union, reads it literally, so
     * a non-object would measure only that declared divergence.
     */
    private const array COMPOSITION_PAYLOADS = [
        '{}', '{"a":1}', '{"a":"s"}', '{"x":1}', '{"x":"s"}', '{"a":1,"x":1}', '{"y":1}', '{"a":1,"y":1}',
        '{"b":1}', '{"b":"s"}', '{"a":1,"b":1,"y":1}', '{"a":1,"x":1,"y":1}', '{"a":1,"b":1,"x":1,"y":1}',
        '{"z":1}', '{"a":1,"z":1}',
    ];

    private const string STATUS_GENERATION_FAILS = 'generation-fails';
    private const string STATUS_LOAD_FAILS = 'load-fails';

    protected function setUp(): void
    {
        $this->outputDirectory = __DIR__ . '/output-spelling';
        $this->traitsBesideTheDtos = true;
        if (!is_dir($this->outputDirectory)) {
            mkdir($this->outputDirectory, 0o755, true);
        }
    }

    protected function tearDown(): void
    {
        $this->deleteRecursively($this->outputDirectory);
    }

    /**
     * Writes one corpus's observations into the expectations file, the others kept as they are. Each
     * corpus runs in a process of its own, so the file is the only place the runs meet.
     *
     * @param array<string, array<string, array<string, array<string, string>>>> $observed
     */
    private static function record(string $corpus, array $observed): void
    {
        $merged = [$corpus => $observed] + self::expectations();
        $ordered = [];
        foreach (self::corpusNames() as $name) {
            if (($merged[$name] ?? []) !== []) {
                $ordered[$name] = $merged[$name];
            }
        }
        if (!is_dir(dirname(self::EXPECTATIONS_FILE))) {
            mkdir(dirname(self::EXPECTATIONS_FILE), 0o755, true);
        }
        file_put_contents(
            filename: self::EXPECTATIONS_FILE,
            data: "<?php\n\ndeclare(strict_types=1);\n\n"
            . "// Spellings that do not answer as the inline one YET: corpus => group => spelling => payload => mode\n"
            . "// => 'inline answer -> this spelling's answer'. Re-record with SPELLING_RECORD=1; see SpellingEquivalenceTest.\n\n"
            . 'return ' . self::exported(value: $ordered, indent: '') . ";\n",
        );
    }

    /**
     * A nested array of strings as PHP source in the repository's style: short syntax, four spaces.
     *
     * @param array<array-key, mixed> $value
     */
    private static function exported(array $value, string $indent): string
    {
        $lines = ['['];
        foreach ($value as $key => $item) {
            $lines[] = $indent . '    ' . var_export($key, true) . ' => '
                . (is_array($item) ? self::exported(value: $item, indent: $indent . '    ') : var_export($item, true)) . ',';
        }
        $lines[] = $indent . ']';

        return implode("\n", $lines);
    }

    #[DataProvider('corpora')]
    public function testEverySpellingAnswersAsTheInlineOne(string $corpus): void
    {
        if (!class_exists(Validation::class)) {
            $this->markTestSkipped('symfony/validator not installed');
        }

        $observed = $this->observe(self::groupsOf($corpus));
        if (getenv('SPELLING_RECORD') === '1') {
            self::record(corpus: $corpus, observed: $observed);
            $this->addToAssertionCount(1);

            return;
        }

        $this->assertSame(
            expected: self::expectedOn(self::flatten(self::expectations()[$corpus] ?? [])),
            actual: self::flatten($observed),
            message: $corpus . ': the spellings no longer answer as expectations.php lists. An entry that now '
                . 'agrees is progress — delete it; a new one is a schema whose spelling decides its verdict. '
                . 'Re-record with SPELLING_RECORD=1.',
        );
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function corpora(): iterable
    {
        foreach (self::corpusNames() as $corpus) {
            yield $corpus => [$corpus];
        }
    }

    /**
     * @return list<string>
     */
    private static function corpusNames(): array
    {
        $names = [self::COMPOSITIONS];
        foreach (glob(self::SUITE_DIRECTORY . '/*.json') ?: [] as $path) {
            $names[] = basename($path);
        }

        return $names;
    }

    /**
     * The groups of a corpus: a name, the schema, and the payloads by name (a JSON text each).
     *
     * @return list<array{name: string, schema: mixed, payloads: array<string, string>}>
     */
    private static function groupsOf(string $corpus): array
    {
        if ($corpus === self::COMPOSITIONS) {
            $groups = [];
            foreach (self::compositions() as $schema) {
                $groups[] = [
                    'name' => (string)json_encode($schema, JSON_UNESCAPED_SLASHES),
                    'schema' => $schema,
                    'payloads' => array_combine(self::COMPOSITION_PAYLOADS, self::COMPOSITION_PAYLOADS),
                ];
            }

            return $groups;
        }

        $contents = (string)file_get_contents(self::SUITE_DIRECTORY . '/' . $corpus);
        /** @var list<array{description: string, schema: mixed, tests: list<array{description: string}>}> $suiteGroups */
        $suiteGroups = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        // Decoded again as objects: `{}` and `[]` are different payloads.
        /** @var list<stdClass> $rawGroups */
        $rawGroups = json_decode($contents, false, 512, JSON_THROW_ON_ERROR);
        $groups = [];
        foreach ($suiteGroups as $groupIndex => $group) {
            $schema = $group['schema'];
            if (is_array($schema) && ($schema['$schema'] ?? self::DIALECT) === self::DIALECT) {
                $schema = array_filter($schema, static fn(string|int $keyword): bool => $keyword !== '$schema', ARRAY_FILTER_USE_KEY);
            }
            if (self::mentionsUnmovableKeyword($schema)) {
                continue;
            }
            $payloads = [];
            foreach ($group['tests'] as $testIndex => $test) {
                $payloads[$test['description']] = (string)json_encode(
                    value: $rawGroups[$groupIndex]->tests[$testIndex]->data,
                    flags: JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
                );
            }
            $groups[] = ['name' => $group['description'], 'schema' => $schema, 'payloads' => $payloads];
        }

        return $groups;
    }

    private static function mentionsUnmovableKeyword(mixed $node): bool
    {
        if (!is_array($node)) {
            return false;
        }
        foreach ($node as $keyword => $value) {
            if (in_array($keyword, self::UNMOVABLE_KEYWORDS, true) || self::mentionsUnmovableKeyword($value)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Seeded compositions: a fixed seed, so a fixed corpus — the expectations are recorded against it.
     *
     * @return list<array<string, mixed>>
     */
    private static function compositions(): array
    {
        mt_srand(404);
        $schemas = [];
        while (count($schemas) < 80) {
            $schema = self::composition(depth: 0);
            if (!array_key_exists('allOf', $schema) && !array_key_exists('anyOf', $schema) && !array_key_exists('oneOf', $schema)) {
                continue;
            }
            $closing = mt_rand(0, 5);
            if ($closing === 0) {
                $schema['unevaluatedProperties'] = false;
            } elseif ($closing === 1) {
                $schema['additionalProperties'] = false;
            }
            $key = (string)json_encode($schema);
            $schemas[$key] = $schema;
        }
        mt_srand();

        return array_values($schemas);
    }

    /**
     * @return array<string, mixed>
     */
    private static function composition(int $depth): array
    {
        $leaves = [
            ['$ref' => '#/components/schemas/One'],
            ['$ref' => '#/components/schemas/Two'],
            ['required' => ['y'], 'properties' => ['y' => true]],
            ['type' => 'object', 'properties' => ['b' => ['type' => 'integer']]],
            ['properties' => ['a' => ['minimum' => 0]]],
        ];
        if ($depth >= 2 || mt_rand(0, 2) === 0) {
            return $leaves[mt_rand(0, count($leaves) - 1)];
        }
        $keyword = ['allOf', 'anyOf', 'oneOf'][mt_rand(0, 2)];
        // Distinct members: a `oneOf` of two equal branches can match nothing, which no document means.
        $members = [];
        $count = mt_rand(2, 3);
        for ($attempt = 0; count($members) < $count && $attempt < 20; $attempt++) {
            $member = self::composition($depth + 1);
            if (!in_array($member, $members, true)) {
                $members[] = $member;
            }
        }
        $schema = [$keyword => $members];
        // A union beside an allOf, as 4.0.4's case spelled it.
        if ($keyword === 'allOf' && mt_rand(0, 3) === 0) {
            $first = self::composition($depth + 1);
            $second = self::composition($depth + 1);
            if ($first !== $second) {
                $schema['oneOf'] = [$first, $second];
            }
        }

        return $schema;
    }

    /**
     * Every (group, spelling, payload, mode) whose answer is not the inline spelling's.
     *
     * Three passes, as in the suite test: generate every group once per mode with all spellings in one
     * document, load-check what was generated in child processes, and — where a document failed as a
     * whole — generate each spelling alone to find which one does. Then every payload is judged.
     *
     * @param list<array{name: string, schema: mixed, payloads: array<string, string>}> $groups
     * @return array<string, array<string, array<string, array<string, string>>>>
     */
    private function observe(array $groups): array
    {
        $allSpellings = array_keys(self::SPELLINGS);
        /** @var array<int, array<string, array<string, string>>> $classes group => mode => spelling => class or status */
        $classes = [];
        $whole = [];
        foreach ($groups as $groupIndex => $group) {
            foreach (GenerationMode::cases() as $mode) {
                $namespace = 'Spelling' . $mode->tag() . substr(md5($group['name'] . "\0" . $groupIndex), 0, 12);
                $whole[$groupIndex][$mode->value] = $this->generateSpellings(schema: $group['schema'], spellings: $allSpellings, namespace: $namespace, mode: $mode);
            }
        }
        $this->loadCheck($whole);

        $alone = [];
        foreach ($whole as $groupIndex => $byMode) {
            foreach (GenerationMode::cases() as $mode) {
                $result = $byMode[$mode->value];
                if (is_array($result)) {
                    $classes[$groupIndex][$mode->value] = $result;

                    continue;
                }
                foreach ($allSpellings as $index => $spelling) {
                    $namespace = 'Spelling' . $mode->tag() . substr(md5($groups[$groupIndex]['name'] . "\0" . $groupIndex), 0, 12) . 'S' . $index;
                    $alone[$groupIndex][$mode->value . "\0" . $spelling] = $this->generateSpellings(
                        schema: $groups[$groupIndex]['schema'],
                        spellings: [$spelling],
                        namespace: $namespace,
                        mode: $mode,
                    );
                }
            }
        }
        $this->loadCheck($alone);
        foreach ($alone as $groupIndex => $byKey) {
            foreach ($byKey as $key => $result) {
                [$mode, $spelling] = explode("\0", $key, 2);
                $classes[$groupIndex][$mode][$spelling] = is_array($result) ? $result[$spelling] : $result;
            }
        }

        $observed = [];
        foreach ($groups as $groupIndex => $group) {
            foreach (GenerationMode::cases() as $mode) {
                $byClass = $classes[$groupIndex][$mode->value];
                foreach (array_unique(array_filter($byClass, self::isClass(...))) as $class) {
                    $namespace = substr($class, 0, (int)strrpos($class, '\\'));
                    $this->registerGeneratedAutoloader(namespace: $namespace, target: $this->outputDirectory . '/' . $namespace);
                    foreach (glob($this->outputDirectory . '/' . $namespace . '/*.php') ?: [] as $file) {
                        require_once $file;
                    }
                }
                if ($mode === GenerationMode::LaravelData) {
                    LaravelDataContainer::boot();
                }
                foreach ($group['payloads'] as $payloadName => $json) {
                    $answers = [];
                    foreach (self::SPELLINGS as $spelling => $shape) {
                        $class = $byClass[$spelling];
                        $answers[$spelling] = self::isClass($class)
                            ? $this->answer(mode: $mode, fqcn: $class, json: sprintf($shape['body'], $json))
                            : $class;
                    }
                    foreach ($answers as $spelling => $answer) {
                        // A failure names the class it failed in, which differs per spelling: compared by status.
                        if (
                            self::answerStatus($answer) !== self::answerStatus($answers[self::BASELINE])
                            && !self::isDocumentedDivergence(
                                mode: $mode,
                                schema: $group['schema'],
                                json: $json,
                                baseline: self::answerStatus($answers[self::BASELINE]),
                                answer: self::answerStatus($answer),
                            )
                        ) {
                            $observed[$group['name']][$spelling][(string)$payloadName][$mode->value] = $answers[self::BASELINE] . ' -> ' . $answer;
                        }
                    }
                    if (!in_array($mode, [GenerationMode::Symfony, GenerationMode::Yii3], true)) {
                        continue;
                    }
                    // The same mode with README's recipe in front: the body judged by `validateOpenApiBody()`
                    // before the framework builds anything. No closed-DTO exception here — the recipe sees the
                    // keys the class drops.
                    $recipeAnswers = [];
                    foreach (self::SPELLINGS as $spelling => $shape) {
                        $class = $byClass[$spelling];
                        $recipeAnswers[$spelling] = self::isClass($class)
                            ? $this->recipeAnswer(fqcn: $class, json: sprintf($shape['body'], $json), withoutRecipe: $answers[$spelling])
                            : $class;
                    }
                    foreach ($recipeAnswers as $spelling => $answer) {
                        $baseline = self::answerStatus($recipeAnswers[self::BASELINE]);
                        if (
                            self::answerStatus($answer) !== $baseline
                            && !($baseline === 'accepts' && self::answerStatus($answer) === 'refuses' && !str_starts_with($json, '{'))
                        ) {
                            $observed[$group['name']][$spelling][(string)$payloadName][$mode->value . ' with recipe'] = $recipeAnswers[self::BASELINE] . ' -> ' . $answer;
                        }
                    }
                }
            }
        }

        return self::ordered($observed);
    }

    /**
     * Two differences README.support-matrix declares, which a spelling that builds a class meets and the
     * inline one, held as decoded data, does not — left out so the expectations list what is still wrong:
     *
     *   a schema with `properties` and no `type` is an object wherever it becomes a class, so a value that
     *   is no JSON object is refused there and taken by the literal reading;
     *   symfony and yii3 fill a typed object before any check, so a keyword that counts or names the keys
     *   the body sent cannot refuse one the class does not declare (the closed DTO-shaped row).
     */
    private static function isDocumentedDivergence(GenerationMode $mode, mixed $schema, string $json, string $baseline, string $answer): bool
    {
        if ($baseline === 'accepts' && $answer === 'refuses' && !str_starts_with($json, '{')) {
            return true;
        }

        return in_array($mode, [GenerationMode::Symfony, GenerationMode::Yii3], true)
            && $baseline === 'refuses'
            && $answer === 'accepts'
            && str_starts_with($json, '{')
            && preg_match(
                pattern: '/"(additionalProperties|unevaluatedProperties|patternProperties|propertyNames|minProperties|maxProperties|dependentRequired|dependentSchemas)"/',
                subject: (string)json_encode($schema),
            ) === 1;
    }

    /** A generated probe class, as opposed to the status of a spelling that has none. */
    private static function isClass(string $result): bool
    {
        return !str_starts_with($result, self::STATUS_GENERATION_FAILS) && !str_starts_with($result, self::STATUS_LOAD_FAILS);
    }

    private static function answerStatus(string $answer): string
    {
        return explode(':', $answer, 2)[0];
    }

    /**
     * Generates the probe class of each spelling into one namespace; nothing is loaded yet.
     *
     * @param list<string> $spellings
     * @return array<string, string>|string the probe class of each spelling, or why there is none
     */
    private function generateSpellings(mixed $schema, array $spellings, string $namespace, GenerationMode $mode): array|string
    {
        $documents = $this->outputDirectory . '/documents-' . $namespace;
        $target = $this->outputDirectory . '/' . $namespace;
        foreach ([$documents, $target] as $directory) {
            if (!is_dir($directory)) {
                mkdir($directory, 0o755, true);
            }
        }
        [$main, $other] = self::documents(schema: $schema, spellings: $spellings);
        file_put_contents($documents . '/spec.json', json_encode($main, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
        file_put_contents($documents . '/' . self::OTHER_DOCUMENT, json_encode($other, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));

        if ($mode === GenerationMode::Laravel && !class_exists(FormRequest::class)) {
            require_once dirname(__DIR__) . '/Laravel/Stub/form-request.php';
        }
        self::throwOnWarnings();
        ob_start();
        try {
            (new GenerateDtoCommand())->withWireValidation()->generateFromFile($documents . '/spec.json', $target, $namespace, $mode->value);
        } catch (Throwable $throwable) {
            return self::STATUS_GENERATION_FAILS . ': ' . self::describe($throwable);
        } finally {
            ob_end_clean();
            restore_error_handler();
        }
        $classes = [];
        foreach ($spellings as $spelling) {
            $classes[$spelling] = $namespace . '\\' . self::SPELLINGS[$spelling]['class'];
        }

        return $classes;
    }

    /**
     * Loads every generated namespace in child processes first, and replaces the classes of one that
     * does not load with the fatal error: a class that cannot be LINKED is an error no `catch` sees, and
     * would end the whole run here. A fatal ends the child, which restarts after the directory that
     * killed it.
     *
     * @param array<int, array<string, array<string, string>|string>> $results
     */
    private function loadCheck(array &$results): void
    {
        $directories = [];
        foreach ($results as $groupIndex => $byKey) {
            foreach ($byKey as $key => $result) {
                if (is_array($result)) {
                    $class = (string)reset($result);
                    $directories[] = [$groupIndex, $key, $this->outputDirectory . '/' . substr($class, 0, (int)strrpos($class, '\\'))];
                }
            }
        }
        $script = 'require $argv[1];'
            . 'foreach (array_slice($argv, 2) as $directory) {'
            . ' spl_autoload_register(static function (string $class) use ($directory): void {'
            . '  $file = $directory . "/" . substr((string)strrchr("\\\" . $class, "\\\"), 1) . ".php";'
            . '  if (is_file($file)) { require_once $file; }'
            . ' });'
            . ' foreach (glob($directory . "/*.php") ?: [] as $file) { require_once $file; }'
            . ' fwrite(STDOUT, "loaded\n");'
            . '}';
        while ($directories !== []) {
            $command = implode(separator: ' ', array: array_map(callback: escapeshellarg(...), array: [
                PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'log_errors=0', '-d', 'memory_limit=2G', '-r', $script,
                dirname(__DIR__) . '/bootstrap.php', ...array_column($directories, 2),
            ]));
            $process = proc_open(command: $command, descriptor_spec: [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], pipes: $pipes);
            self::assertIsResource($process);
            $output = (string)stream_get_contents($pipes[1]);
            $errors = (string)stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($process);
            $loaded = substr_count($output, "loaded\n");
            if ($loaded >= count($directories)) {
                return;
            }
            [$groupIndex, $key] = $directories[$loaded];
            $message = trim((string)preg_replace('/^(PHP )?Fatal error:\s*/m', '', strtok($errors, "\n") ?: 'the child process died'));
            $results[$groupIndex][$key] = self::STATUS_LOAD_FAILS . ': ' . self::shorten($message);
            $directories = array_slice($directories, $loaded + 1);
        }
    }

    /**
     * The main document — one probe class per spelling — and the other document the external spelling
     * names.
     *
     * @param list<string> $spellings
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    private static function documents(mixed $schema, array $spellings): array
    {
        $component = ['$ref' => '#/components/schemas/Sx'];
        $values = [
            self::BASELINE => $schema,
            'component' => $component,
            'allOf' => ['allOf' => [$schema]],
            'nested' => ['type' => 'object', 'required' => ['g'], 'properties' => ['g' => $schema]],
            'item' => ['type' => 'array', 'items' => $schema],
            'component item' => ['type' => 'array', 'items' => $component],
            'nested component' => ['type' => 'object', 'required' => ['g'], 'properties' => ['g' => $component]],
            'external' => ['$ref' => self::OTHER_DOCUMENT . '#/components/schemas/Ext'],
        ];
        $schemas = self::HELPERS + ['Sx' => $schema];
        foreach ($spellings as $spelling) {
            $schemas[self::SPELLINGS[$spelling]['class']] = [
                'type' => 'object',
                'required' => ['f'],
                'properties' => ['f' => $values[$spelling]],
            ];
        }
        $document = static fn(array $schemas): array => [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => new stdClass(),
            'components' => ['schemas' => $schemas],
        ];

        // The other document's helpers carry names of their own: one registry, one class per name.
        $external = json_decode(
            str_replace('#/components/schemas/', '#/components/schemas/E', (string)json_encode($schema, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_SLASHES)),
            false,
            512,
            JSON_THROW_ON_ERROR,
        );
        $helpers = [];
        foreach (self::HELPERS as $name => $helper) {
            $helpers['E' . $name] = $helper;
        }

        return [$document($schemas), $document($helpers + ['Ext' => $external])];
    }

    /**
     * `accepts`, `refuses` or `crashes`. A PHP warning is a crash, as in production.
     *
     * @param class-string|string $fqcn
     */
    private function answer(GenerationMode $mode, string $fqcn, string $json): string
    {
        self::throwOnWarnings();
        try {
            /** @var class-string $fqcn */
            $outcome = $this->payloadOutcome($mode, $fqcn, $json, self::SYMFONY_REQUEST_PAYLOAD_CONTEXT);
        } catch (Throwable) {
            return 'crashes';
        } finally {
            restore_error_handler();
        }

        return match ($outcome->verdict) {
            PayloadVerdict::Accepted => 'accepts',
            PayloadVerdict::Refused => 'refuses',
            PayloadVerdict::Crashed => 'crashes',
        };
    }

    /**
     * What the application answers with README's recipe in front of the framework: a body
     * `validateOpenApiBody()` refuses never reaches it; one it accepts goes on as without the recipe.
     *
     * @param string $withoutRecipe the mode's own answer to the same body
     */
    private function recipeAnswer(string $fqcn, string $json, string $withoutRecipe): string
    {
        if (!method_exists($fqcn, 'validateOpenApiBody')) {
            return $withoutRecipe;
        }
        self::throwOnWarnings();
        try {
            $violations = $fqcn::validateOpenApiBody($json);
        } catch (Throwable) {
            return 'crashes';
        } finally {
            restore_error_handler();
        }

        return $violations === [] ? $withoutRecipe : 'refuses';
    }

    private static function throwOnWarnings(): void
    {
        set_error_handler(
            callback: static function (int $severity, string $message, string $file, int $line): bool {
                throw new ErrorException($message, 0, $severity, $file, $line);
            },
            error_levels: E_WARNING | E_NOTICE | E_USER_WARNING | E_USER_NOTICE,
        );
    }

    private static function describe(Throwable $throwable): string
    {
        $class = substr((string)strrchr('\\' . $throwable::class, '\\'), 1);

        return self::shorten($class . ': ' . $throwable->getMessage());
    }

    /**
     * Without the per-run namespace and directory, so a re-run records the same text.
     */
    private static function shorten(string $message): string
    {
        $message = (string)preg_replace('/Spelling[A-Za-z]+[0-9a-f]{12}(S\d)?/', 'Spelling…', $message);
        $message = (string)preg_replace('#/\S*/output-spelling/\S*#', '…', $message);
        $message = trim((string)preg_replace('/\s+/', ' ', $message));

        return strlen($message) > 160 ? substr($message, 0, 157) . '...' : $message;
    }

    /**
     * Spellings, payloads and modes in a fixed order, so a re-recorded file diffs by content alone.
     *
     * @param array<string, array<string, array<string, array<string, string>>>> $observed
     * @return array<string, array<string, array<string, array<string, string>>>>
     */
    private static function ordered(array $observed): array
    {
        $ordered = [];
        foreach ($observed as $group => $bySpelling) {
            foreach (array_keys(self::SPELLINGS) as $spelling) {
                foreach ($bySpelling[$spelling] ?? [] as $payload => $byMode) {
                    foreach (GenerationMode::cases() as $mode) {
                        if (array_key_exists($mode->value, $byMode)) {
                            $ordered[$group][$spelling][$payload][$mode->value] = $byMode[$mode->value];
                        }
                    }
                }
            }
        }

        return $ordered;
    }

    /**
     * @param array<string, string> $expected
     * @return array<string, string>
     */
    private static function expectedOn(array $expected): array
    {
        $symfony = InstalledVersions::getVersion('symfony/serializer');
        if ($symfony === null || version_compare($symfony, '8.0.0', '<')) {
            return $expected;
        }

        return array_diff_key($expected, array_flip(self::SYMFONY_7_ONLY));
    }

    /**
     * @param array<string, array<string, array<string, array<string, string>>>> $entries
     * @return array<string, string>
     */
    private static function flatten(array $entries): array
    {
        $flat = [];
        foreach ($entries as $group => $bySpelling) {
            foreach ($bySpelling as $spelling => $byPayload) {
                foreach ($byPayload as $payload => $byMode) {
                    foreach ($byMode as $mode => $answer) {
                        $flat[$group . ' | ' . $spelling . ' | ' . $payload . ' | ' . $mode] = $answer;
                    }
                }
            }
        }

        return $flat;
    }

    /**
     * @return array<string, array<string, array<string, array<string, array<string, string>>>>>
     */
    private static function expectations(): array
    {
        if (!is_file(self::EXPECTATIONS_FILE)) {
            return [];
        }
        /** @var array<string, array<string, array<string, array<string, array<string, string>>>>> $expectations */
        $expectations = require self::EXPECTATIONS_FILE;

        return $expectations;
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
            $path = $directory . '/' . $entry;
            is_dir($path) ? $this->deleteRecursively($path) : @unlink($path);
        }
        @rmdir($directory);
    }
}
