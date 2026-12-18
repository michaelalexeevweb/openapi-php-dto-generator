<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Fuzz;

use OpenapiPhpDtoGenerator\Service\DtoValidator;
use OpenapiPhpDtoGenerator\Tests\GenerationMode;
use OpenapiPhpDtoGenerator\Tests\LaravelData\LaravelDataContainer;
use OpenapiPhpDtoGenerator\Tests\Parity\PayloadVerdict;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * A class that reaches itself — `Tree` through its own properties, `Hoop -> Coil -> Loop -> Hoop` around three
 * classes — is FOLDED in every mode (5.3.12): written once, in the schema its mode re-enters, and pointed at
 * wherever it recurs. Until then runtime wrote the class out again at every level down to a bound and judged
 * the levels past it by their type alone, and the Laravel modes wrote each class of a cycle out under every
 * other one.
 *
 * A schema no class is written for — a list alias that holds itself, a union with a list of itself — is judged
 * at every level as well: symfony read such a list three levels down as "is that class" and refused it.
 *
 * Each shape that holds the cycle is a probe, as a property (`Probe<i>.f`) and as a list item
 * (`ProbeItem<i>.f[]`); each is judged through the mode's own request entry, six levels down — deeper than the
 * bound was — with a valid payload and with one that breaks a rule at the last level.
 */
#[RunTestsInSeparateProcesses]
final class CycleFoldTest extends TestCase
{
    use JudgesEveryModeAsRuntimeDoes;

    /** Deeper than the two levels a class that reaches itself was unrolled to. */
    private const int DEPTH = 6;

    private const array HELPERS = [
        'Tree' => [
            'type' => 'object',
            'required' => ['size'],
            'properties' => [
                'size' => ['type' => 'integer', 'minimum' => 0],
                'child' => ['$ref' => self::REF_PREFIX . 'Tree'],
                'twigs' => ['type' => 'array', 'items' => ['$ref' => self::REF_PREFIX . 'Tree']],
                'grid' => ['type' => 'array', 'items' => ['type' => 'array', 'items' => ['$ref' => self::REF_PREFIX . 'Tree']]],
                'byName' => ['type' => 'object', 'additionalProperties' => ['$ref' => self::REF_PREFIX . 'Tree']],
            ],
        ],
        // No class is written for either: a list alias that holds itself, and a union with a list of itself.
        'Matrix' => ['type' => 'array', 'items' => ['oneOf' => [['type' => 'integer', 'maximum' => 5], ['$ref' => self::REF_PREFIX . 'Matrix']]]],
        'Shape' => ['oneOf' => [['$ref' => self::REF_PREFIX . 'Disc'], ['type' => 'array', 'items' => ['$ref' => self::REF_PREFIX . 'Shape']]]],
        'Disc' => ['type' => 'object', 'required' => ['radius'], 'properties' => ['radius' => ['type' => 'number', 'minimum' => 1]]],
        'Hoop' => ['type' => 'object', 'properties' => ['hue' => ['type' => 'string', 'maxLength' => 4], 'coil' => ['$ref' => self::REF_PREFIX . 'Coil']]],
        'Coil' => ['type' => 'object', 'properties' => ['turns' => ['type' => 'integer', 'maximum' => 9], 'loops' => ['type' => 'array', 'items' => ['$ref' => self::REF_PREFIX . 'Loop']]]],
        'Loop' => ['type' => 'object', 'properties' => ['width' => ['type' => 'number', 'exclusiveMinimum' => 0], 'hoop' => ['$ref' => self::REF_PREFIX . 'Hoop']]],
    ];

    /** What holds the cycle, by name: the schema of `f`, and the JSON of `f` around a `%s` that is one value of the class named last. */
    private const array SHAPES = [
        'a reference' => [['$ref' => self::REF_PREFIX . 'Tree'], '%s', 'Tree'],
        'a list' => [['type' => 'array', 'items' => ['$ref' => self::REF_PREFIX . 'Tree']], '[%s]', 'Tree'],
        'a list of lists' => [['type' => 'array', 'items' => ['type' => 'array', 'items' => ['$ref' => self::REF_PREFIX . 'Tree']]], '[[%s]]', 'Tree'],
        'a map' => [['type' => 'object', 'additionalProperties' => ['$ref' => self::REF_PREFIX . 'Tree']], '{"oak":%s}', 'Tree'],
        'a map of maps' => [['type' => 'object', 'additionalProperties' => ['type' => 'object', 'additionalProperties' => ['$ref' => self::REF_PREFIX . 'Tree']]], '{"oak":{"elm":%s}}', 'Tree'],
        'a oneOf branch' => [['oneOf' => [['$ref' => self::REF_PREFIX . 'Tree'], ['type' => 'string']]], '%s', 'Tree'],
        'an anyOf branch' => [['anyOf' => [['$ref' => self::REF_PREFIX . 'Tree'], ['type' => 'integer']]], '%s', 'Tree'],
        'an allOf member' => [['allOf' => [['$ref' => self::REF_PREFIX . 'Tree'], ['type' => 'object', 'properties' => ['tag' => ['type' => 'string', 'maxLength' => 3]]]]], '%s', 'Tree'],
        'a tuple position' => [['type' => 'array', 'prefixItems' => [['$ref' => self::REF_PREFIX . 'Tree'], ['type' => 'string']]], '[%s,"ash"]', 'Tree'],
        'a union under a list' => [['type' => 'array', 'items' => ['type' => 'array', 'items' => ['oneOf' => [['$ref' => self::REF_PREFIX . 'Tree'], ['type' => 'string', 'minLength' => 2]]]]], '[["ash",%s]]', 'Tree'],
        'a cycle of three' => [['$ref' => self::REF_PREFIX . 'Hoop'], '%s', 'Hoop'],
        'a cycle of three under lists' => [['type' => 'array', 'items' => ['type' => 'array', 'items' => ['$ref' => self::REF_PREFIX . 'Hoop']]], '[[%s]]', 'Hoop'],
        'a list alias that holds itself' => [['$ref' => self::REF_PREFIX . 'Matrix'], '%s', 'Matrix'],
        'a list of such aliases' => [['type' => 'array', 'items' => ['$ref' => self::REF_PREFIX . 'Matrix']], '[%s]', 'Matrix'],
        'a union with a list of itself' => [['$ref' => self::REF_PREFIX . 'Shape'], '%s', 'Shape'],
        'such a union under lists' => [['type' => 'array', 'items' => ['type' => 'array', 'items' => ['$ref' => self::REF_PREFIX . 'Shape']]], '[[%s]]', 'Shape'],
    ];

    protected function setUp(): void
    {
        $this->outputDirectory = __DIR__ . '/output-cycle-fold';
        if (!is_dir($this->outputDirectory)) {
            mkdir($this->outputDirectory, 0o755, true);
        }
    }

    protected function tearDown(): void
    {
        SoakHarness::deleteRecursively($this->outputDirectory);
    }

    /**
     * A payload valid six levels down is accepted, one that breaks a rule at the sixth level is refused — in
     * the mode's own request entry, for every shape, as a property and as a list item.
     */
    #[DataProvider('modes')]
    public function testEveryLevelOfACycleIsJudged(GenerationMode $mode): void
    {
        $namespace = $this->generateProbes($mode);

        $unexpected = [];
        foreach (array_keys(self::SHAPES) as $index => $shape) {
            [, $around, $class] = self::SHAPES[$shape];
            foreach (self::chains($class) as $chain => [$valid, $broken]) {
                foreach (['Probe' => '{"f":%s}', 'ProbeItem' => '{"f":[%s]}'] as $probe => $body) {
                    $fqcn = $namespace . '\\' . $probe . $index;
                    $accepted = $this->verdict(mode: $mode, class: $fqcn, json: sprintf($body, sprintf($around, $valid)));
                    if ($accepted !== PayloadVerdict::Accepted->name) {
                        $unexpected[] = sprintf('%s, %s through %s, %s: a valid payload — %s', $shape, $class, $chain, $probe, $accepted);
                    }
                    $refused = $this->verdict(mode: $mode, class: $fqcn, json: sprintf($body, sprintf($around, $broken)));
                    if (!str_starts_with($refused, PayloadVerdict::Refused->name)) {
                        $unexpected[] = sprintf('%s, %s through %s, %s: a broken payload — %s', $shape, $class, $chain, $probe, $refused);
                    }
                }
            }
        }

        $this->assertSame([], $unexpected);
    }

    /**
     * No class of a cycle is written out twice in one schema: its rule — `minimum: 0` of `Tree.size`, `maximum: 9`
     * of `Coil.turns` — stands once in each schema that holds it, and what recurs is a marker. A schema is a
     * class's constraints, its folds taken together, and in runtime what `getConstraints()` returns. The output
     * keeps the rules of {@see GeneratedOutputInvariants} too: every marker names a fold that is there.
     *
     * The Laravel modes keep one fold beside a class's own (`<Class>@rules`): what the dotted rules of the first
     * turn around the cycle leave to the interpreter, which is no second copy of the class.
     */
    #[DataProvider('modes')]
    public function testNoClassOfACycleIsWrittenOutTwice(GenerationMode $mode): void
    {
        $namespace = $this->generateProbes($mode);

        $this->assertSame([], GeneratedOutputInvariants::violations(directory: $this->outputDirectory . '/' . $namespace, namespace: $namespace, mode: $mode->value));

        $repeated = [];
        $marked = 0;
        foreach (glob($this->outputDirectory . '/' . $namespace . '/*.php') ?: [] as $file) {
            $class = $namespace . '\\' . basename($file, '.php');
            if (!class_exists($class)) {
                continue;
            }
            foreach (self::schemasOf($class) as $name => $schema) {
                $json = (string)json_encode($schema);
                $marked += substr_count($json, '"x-openapi-recurse":') + substr_count($json, '"x-php-schema-of":');
                foreach (['"minimum":0' => 'Tree', '"maximum":9' => 'Coil', '"exclusiveMinimum":0' => 'Loop'] as $rule => $written) {
                    $copies = preg_match_all('/' . preg_quote($rule, '/') . '(?![0-9.])/', $json);
                    if ($copies > 1) {
                        $repeated[] = sprintf('%s: %s is written out %d times in %s', basename($file), $written, $copies, $name);
                    }
                }
            }
        }

        $this->assertSame([], $repeated);
        $this->assertGreaterThan(0, $marked, 'what recurs is a marker');
    }

    /**
     * @return iterable<string, array{GenerationMode}>
     */
    public static function modes(): iterable
    {
        foreach (GenerationMode::cases() as $mode) {
            yield $mode->value => [$mode];
        }
    }

    /**
     * The schemas a generated class judges by, each on its own: its constraints, its folds, and in runtime
     * the constraints of its properties and of the object.
     *
     * @param class-string $class
     * @return array<string, mixed>
     */
    private static function schemasOf(string $class): array
    {
        $reflection = new ReflectionClass($class);
        $schemas = [];
        if ($reflection->hasConstant('OPENAPI_VALIDATION_CONSTRAINTS')) {
            $schemas['OPENAPI_VALIDATION_CONSTRAINTS'] = $reflection->getConstant('OPENAPI_VALIDATION_CONSTRAINTS');
        }
        // The folds of the classes together: a class written out inside another one's fold is a second copy.
        $folds = $reflection->hasConstant('OPENAPI_RECURSIVE_SCHEMAS') ? $reflection->getConstant('OPENAPI_RECURSIVE_SCHEMAS') : [];
        foreach (is_array($folds) ? $folds : [] as $fold => $schema) {
            if (str_ends_with((string)$fold, '@rules')) {
                $schemas['OPENAPI_RECURSIVE_SCHEMAS[' . $fold . ']'] = $schema;
            } else {
                $schemas['OPENAPI_RECURSIVE_SCHEMAS'][$fold] = $schema;
            }
        }
        foreach (['getConstraints', 'getObjectConstraints'] as $method) {
            if ($reflection->hasMethod($method) && !$reflection->isAbstract() && !$reflection->isInterface()) {
                $schemas[$method . '()'] = [$class, $method]();
            }
        }

        return $schemas;
    }

    /**
     * Runtime's per-property constraints name the class by its wire schema, which the validator re-enters at
     * every level: unrolled, the sixth level was judged by its type alone, and `size: -1` there passed.
     */
    public function testRuntimeConstraintsJudgeEveryLevel(): void
    {
        $namespace = $this->generateProbes(GenerationMode::Runtime);
        $validator = new DtoValidator();

        foreach (['a list of lists' => 2, 'a map of maps' => 4, 'a tuple position' => 8] as $shape => $index) {
            $this->assertSame($shape, array_keys(self::SHAPES)[$index]);
            [, $around] = self::SHAPES[$shape];
            /** @var array<string, array<string, mixed>> $constraints */
            $constraints = [$namespace . '\Probe' . $index, 'getConstraints']();
            $this->assertStringContainsString('x-php-schema-of', (string)json_encode($constraints['f']), $shape);
            foreach (self::chains('Tree') as $chain => [$valid, $broken]) {
                $this->assertSame([], $validator->validate('f', json_decode(sprintf($around, $valid)), $constraints['f']), $shape . ', ' . $chain);
                $this->assertStringContainsString(
                    'size must be greater than or equal to 0',
                    implode("\n", $validator->validate('f', json_decode(sprintf($around, $broken)), $constraints['f'])),
                    $shape . ', ' . $chain,
                );
            }
        }
    }

    /**
     * A list alias that holds itself is no class: where runtime's constraints stop writing it out they name its
     * type, and a list of any depth passes them — "is that class", of a class nothing writes, refused it.
     */
    public function testRuntimeConstraintsTakeAListAliasOfAnyDepth(): void
    {
        $namespace = $this->generateProbes(GenerationMode::Runtime);
        $index = (int)array_search('a list alias that holds itself', array_keys(self::SHAPES), true);
        /** @var array<string, array<string, mixed>> $constraints */
        $constraints = [$namespace . '\Probe' . $index, 'getConstraints']();

        $this->assertStringNotContainsString('x-php-instanceof', (string)json_encode($constraints['f']));
        [$valid] = self::chains('Matrix')['items'];
        $this->assertSame([], (new DtoValidator())->validate('f', json_decode($valid), $constraints['f']));
        $this->assertNotSame([], (new DtoValidator())->validate('f', json_decode('[1,[9]]'), $constraints['f']));
    }

    /** Every shape as `Probe<i>` and `ProbeItem<i>` in one document; the namespace it is generated in. */
    private function generateProbes(GenerationMode $mode): string
    {
        $namespace = $this->namespaceFor($mode, 'cycle-fold');
        if ($mode === GenerationMode::LaravelData) {
            LaravelDataContainer::boot();
        }
        $this->generate(
            spec: self::document(array_map(static fn(array $shape): array => $shape[0], array_values(self::SHAPES))),
            namespace: $namespace,
            mode: $mode->value,
        );

        return $namespace;
    }

    /**
     * One value of `$class` nested {@see DEPTH} levels through each way it holds itself: valid all the
     * way down, and with the innermost level breaking a rule.
     *
     * @return array<string, array{string, string}> the valid and the broken JSON, by the way down
     */
    private static function chains(string $class): array
    {
        if ($class === 'Matrix') {
            // `[1, [1, [1, … 5]]]`: an integer is at most 5.
            return ['items' => [
                str_repeat('[1,', self::DEPTH) . '5' . str_repeat(']', self::DEPTH),
                str_repeat('[1,', self::DEPTH) . '9' . str_repeat(']', self::DEPTH),
            ]];
        }
        if ($class === 'Shape') {
            // `[[[… {"radius": 1}]]]`: a radius is at least 1.
            return ['items' => [
                str_repeat('[', self::DEPTH) . '{"radius":1}' . str_repeat(']', self::DEPTH),
                str_repeat('[', self::DEPTH) . '{"radius":0}' . str_repeat(']', self::DEPTH),
            ]];
        }
        if ($class === 'Hoop') {
            // Hoop -> Coil -> Loop -> Hoop, twice around: `turns` is at most 9.
            $around = '{"hue":"red","coil":{"turns":1,"loops":[{"width":1.5,"hoop":%s}]}}';

            return ['coil' => [
                sprintf($around, sprintf($around, '{"hue":"blue","coil":{"turns":9}}')),
                sprintf($around, sprintf($around, '{"hue":"blue","coil":{"turns":10}}')),
            ]];
        }

        $chains = [];
        foreach (['child' => '{"size":1,"child":%s}', 'twigs' => '{"size":1,"twigs":[%s]}', 'grid' => '{"size":1,"grid":[[%s]]}', 'byName' => '{"size":1,"byName":{"oak":%s}}'] as $way => $level) {
            $valid = '{"size":0}';
            $broken = '{"size":-1}';
            for ($depth = 1; $depth < self::DEPTH; $depth++) {
                $valid = sprintf($level, $valid);
                $broken = sprintf($level, $broken);
            }
            $chains[$way] = [$valid, $broken];
        }

        return $chains;
    }

    /**
     * @return array<string, mixed>
     */
    private static function helperComponents(): array
    {
        return self::HELPERS;
    }
}
