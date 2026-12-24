<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Parity;

use LogicException;
use OpenapiPhpDtoGenerator\Tests\Fuzz\SoakHarness;
use OpenapiPhpDtoGenerator\Tests\GenerationMode;
use OpenapiPhpDtoGenerator\Tests\LaravelData\LaravelDataContainer;
use OpenapiPhpDtoGenerator\Tests\Yii3\Yii3Container;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * A chain of classes, each naming the next by a `$ref` union branch (5.4.0): yii3 points a branch at the
 * fold the next class holds (`x-openapi-fold-of`) instead of spelling the tail out in each class — all but the
 * small tail, written out where it is named — and
 * every mode still judges the rules at the end of the chain. A marker naming a class that is no generated
 * DTO, or one without that fold, is refused when the payload is judged, never passed unchecked.
 */
final class RefUnionChainParityTest extends TestCase
{
    use RunsPayloadsThroughModes;

    private const int LENGTH = 12;

    protected function setUp(): void
    {
        LaravelDataContainer::boot();
        $this->outputDirectory = __DIR__ . '/output-ref-union-chain';
        if (!is_dir($this->outputDirectory)) {
            mkdir($this->outputDirectory, 0o755, true);
        }
    }

    protected function tearDown(): void
    {
        SoakHarness::deleteRecursively($this->outputDirectory);
    }

    public function testEveryModeJudgesTheWholeChain(): void
    {
        $generated = [];
        foreach (GenerationMode::cases() as $mode) {
            $generated[$mode->value] = $this->generate(spec: self::spec(), namespace: 'RefUnionChain' . $mode->tag(), mode: $mode->value);
        }
        $cases = [
            'the end in bounds' => [self::nested(self::LENGTH - 1, 5), true],
            'the end below its minimum' => [self::nested(self::LENGTH - 1, 1), false],
            'the end a string' => [self::nested(self::LENGTH - 1, 'x'), true],
            'a string halfway' => [self::nested(5, 'x'), true],
            'a number halfway' => [self::nested(5, 7), false],
            'an empty object halfway' => [self::nested(5, []), true],
            'a map value in bounds' => [['loose' => ['a' => self::nested(self::LENGTH - 2, 5)]], true],
            'a map value below its minimum' => [['loose' => ['a' => self::nested(self::LENGTH - 2, 1)]], false],
            'a map value a number halfway' => [['loose' => ['a' => self::nested(4, 7)]], false],
            'beside an array branch in bounds' => [['raw' => self::nested(self::LENGTH - 2, 5)], true],
            'beside an array branch below its minimum' => [['raw' => self::nested(self::LENGTH - 2, 1)], false],
            'beside an array branch a number' => [['raw' => ['p' => 7]], false],
            'beside an array branch a list' => [['raw' => ['a', 'b']], true],
        ];
        foreach ($cases as $case => [$payload, $accepted]) {
            $json = (string)json_encode($payload);
            foreach (GenerationMode::cases() as $mode) {
                $outcome = $this->payloadOutcome($mode, $generated[$mode->value], $json, self::SYMFONY_REQUEST_PAYLOAD_CONTEXT);
                $this->assertSame($accepted, $outcome->isAccepted(), sprintf('%s, %s: %s', $mode->value, $case, $outcome->detail));
            }
        }
    }

    public function testYii3WritesEveryFoldOnce(): void
    {
        $this->generate(spec: self::spec(), namespace: 'RefUnionChainOnce', mode: GenerationMode::Yii3->value);
        $probe = (string)file_get_contents($this->outputDirectory . '/RefUnionChainOnce/Probe.php');
        $this->assertStringContainsString("'x-openapi-fold-of' => 'RefUnionChainOnce\\\\S4'", $probe);
        // A class holds its fold once, or not at all: a fold points at the next class below that holds one
        // instead of writing it out again, so the folds between two holders are small and written out where
        // they are named (`ConstraintExtractor::FOLD_HELD_FROM_BYTES`).
        $holders = [];
        $pointedAt = [];
        foreach (range(1, self::LENGTH - 1) as $index) {
            $class = (string)file_get_contents($this->outputDirectory . '/RefUnionChainOnce/S' . $index . '.php');
            $held = substr_count($class, "'S" . $index . "' => [");
            $this->assertLessThanOrEqual(1, $held, 'S' . $index . ' holds its own fold once');
            if ($held === 1) {
                $holders[] = $index;
            }
            preg_match_all("/'x-openapi-fold-of' => 'RefUnionChainOnce\\\\\\\\S(\\d+)'/", $class, $named);
            $pointedAt = [...$pointedAt, ...array_map('intval', $named[1])];
            $this->assertStringNotContainsString("'S" . ($index + 6) . "' => [", $class, 'S' . $index . ' holds no fold of a class far below it');
        }
        $this->assertSame([4, 8], $holders, 'every fourth class holds its fold');
        $this->assertSame([4, 8], array_values(array_unique($pointedAt)), 'a marker names a class that holds its fold');
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('brokenHolders')]
    public function testYii3RefusesAMarkerNoDtoAnswers(string $search, string $replace): void
    {
        $namespace = 'RefUnionChainBroken' . substr(md5($replace), 0, 8);
        $spec = self::spec();
        $this->generate(spec: $spec, namespace: $namespace, mode: GenerationMode::Yii3->value);
        // A deployment that mixed two generations: the class's copy points at a holder that answers nothing.
        $probeFile = $this->outputDirectory . '/' . $namespace . '/Probe.php';
        $search = str_replace('RefUnionChainBroken', $namespace, $search);
        $probe = (string)file_get_contents($probeFile);
        $this->assertStringContainsString($search, $probe);
        $broken = $this->outputDirectory . '/' . $namespace . '-broken';
        mkdir($broken, 0o755, true);
        $brokenNamespace = $namespace . 'Mixed';
        foreach (glob($this->outputDirectory . '/' . $namespace . '/*.php') ?: [] as $file) {
            $code = str_replace(
                search: ['namespace ' . $namespace . ';', $namespace . '\\\\'],
                replace: ['namespace ' . $brokenNamespace . ';', $brokenNamespace . '\\\\'],
                subject: (string)file_get_contents($file),
            );
            if (basename($file) === 'Probe.php') {
                $code = str_replace(str_replace($namespace, $brokenNamespace, $search), str_replace(['RefUnionChainBroken', $namespace], $brokenNamespace, $replace), $code);
            }
            file_put_contents($broken . '/' . basename($file), $code);
        }
        foreach (glob($broken . '/*.php') ?: [] as $file) {
            require_once $file;
        }

        try {
            // Deep enough to reach the branch that names S4, the first class below Probe that holds its fold.
            (new Yii3Container())->hydrateValidatedInput(class: $brokenNamespace . '\Probe', payload: ['raw' => self::nested(3, 'x')]);
            $this->fail('a marker no generated DTO answers was passed');
        } catch (LogicException $refusal) {
            $this->assertStringContainsString('which is no generated DTO holding it: regenerate the DTOs', $refusal->getMessage());
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function brokenHolders(): iterable
    {
        yield 'a class that does not exist' => ["'RefUnionChainBroken\\\\S4'", "'RefUnionChainBroken\\\\Gone'"];
        yield 'a class that is no generated DTO' => ["'RefUnionChainBroken\\\\S4'", "'ArrayObject'"];
        yield 'a DTO without that fold' => ["'x-openapi-recurse' => 'S4'", "'x-openapi-recurse' => 'S9'"];
    }

    /**
     * @return array<string, mixed>
     */
    private static function spec(): array
    {
        $schemas = [];
        for ($index = 0; $index < self::LENGTH; $index++) {
            $next = $index + 1 < self::LENGTH ? ['$ref' => '#/components/schemas/S' . ($index + 1)] : ['type' => 'integer', 'minimum' => 3];
            $schemas[$index === 0 ? 'Probe' : 'S' . $index] = ['type' => 'object', 'properties' => ['p' => ['oneOf' => [$next, ['type' => 'string']]]]];
        }
        // A map's values, and an object beside an array branch, stay the decoded arrays: yii3 judges them by the
        // fold itself, not by a built class judging itself.
        $schemas['Probe']['properties']['loose'] = ['type' => 'object', 'additionalProperties' => ['oneOf' => [['$ref' => '#/components/schemas/S1'], ['type' => 'string']]]];
        $schemas['Probe']['properties']['raw'] = ['oneOf' => [['type' => 'array', 'items' => ['type' => 'string']], ['$ref' => '#/components/schemas/S1']]];

        return [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => [
                '/api/test/ref-union-chain' => [
                    'post' => [
                        'requestBody' => ['required' => true, 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Probe']]]],
                        'responses' => ['204' => ['description' => 'ok']],
                    ],
                ],
            ],
            'components' => ['schemas' => $schemas],
        ];
    }

    /**
     * `{"p": {"p": … $innermost}}`, `$levels` objects deep.
     *
     * @param array<never>|int|string $innermost
     * @return array<string, mixed>
     */
    private static function nested(int $levels, array|int|string $innermost): array
    {
        $value = $innermost === [] ? new stdClass() : $innermost;
        for ($level = 0; $level < $levels; $level++) {
            $value = ['p' => $value];
        }

        return ['p' => $value];
    }
}
