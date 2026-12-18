<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Parity;

use Closure;
use OpenapiPhpDtoGenerator\Command\Emit\SchemaInterpreterRenderer;
use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Service\DtoSchemaKeywords;
use OpenapiPhpDtoGenerator\Service\DtoServiceSupport;
use OpenapiPhpDtoGenerator\Service\DtoValidator;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Throwable;

/**
 * The differential oracle: the runtime `DtoValidator` and the interpreter trait each framework mode emits
 * are two hand-written interpreters of the same schema data, so the SAME schema node and value go to
 * both, directly — no framework, no hydration — and the verdict AND the messages must agree.
 *
 * The corpus is {@see InterpreterOracleCorpus}: the JSON-Schema-Test-Suite groups that need no `$ref`
 * resolver, every keyword of the semantics matrix against a pool of boundary values, every format
 * against strings picked for it, and seeded random nestings. It runs twice:
 *
 *   decoded associatively   — every trait, against the default validator (an empty array is `{}`);
 *   decoded with `stdClass` — the Laravel trait of a DTO that reads the raw body
 *                             (`$openApiJsonShapesKnown`), against
 *                             {@see DtoValidator::readingEmptyArraysAsJsonArrays()}.
 *
 * The comparison canonicalises only what each side spells its own way on purpose (the boolean-schema
 * spelling aside, see {@see interpreterInput()}):
 * the trait's first-level subject `field "a"` is the runtime caller's `payload.a` (see
 * `openApiChildPath()`), a list index is `[1]` in the trait and `.1` at runtime, and the full stop
 * and capital the runtime adds at its single exit (`DtoServiceSupport::finalizeMessages()`) are added
 * to the trait's messages too, as each framework reporter does. Anything else that differs is a
 * divergence: either a defect, or one of the deliberate differences declared in {@see DECLARED} with
 * its reason — a declared entry that stops diverging fails as loudly, so the list only shrinks on
 * purpose.
 *
 * Each trait is generated and compiled once per class, as the parity suites do; the whole corpus then
 * runs in a few seconds.
 */
final class InterpreterOracleTest extends TestCase
{
    private const string OUTPUT_DIRECTORY = __DIR__ . '/output-interpreter-oracle';

    /** The trait each framework mode emits, by mode. laravel-data shares Laravel's trait, in its own namespace. */
    private const array TRAITS = [
        'symfony' => 'OpenApiSymfonyValidation',
        'yii3' => 'OpenApiYii3Validation',
        'laravel' => 'OpenApiLaravelValidation',
        'laravel-data' => 'OpenApiLaravelValidation',
    ];

    /**
     * Deliberate differences, by name: the modes they hold for and why the two interpreters answer
     * otherwise. Which cases each one covers is {@see isDeclared()}, written out per name — nothing outside
     * this list may differ, and an entry that matches no divergence fails the run.
     *
     * @var array<string, array{modes: list<string>, reason: string}>
     */
    private const array DECLARED = [
        'lowercaseDateTimeSeparator' => [
            'modes' => ['yii3', 'laravel', 'laravel-data', 'laravel-raw'],
            'reason' => 'README.support-matrix "RFC 3339 spellings of a `format: date-time` property": the strict '
                . 'interpreter (every mode but symfony) refuses a lowercase `t` separator, as the native yii3 / '
                . 'Laravel date-time rules beside it do; runtime reads `t` and `z` in either case. One answer per '
                . 'mode at every depth is what the matrix pins, so the interpreter follows its mode.',
        ],
        'ambiguousPhpArray' => [
            'modes' => ['symfony', 'yii3', 'laravel', 'laravel-data'],
            'reason' => 'Decoded associatively, `[]` is both `{}` and `[]`, and a list is both a JSON array and '
                . 'an object keyed 0..n-1. Each interpreter guesses where the wire shape is gone, and they guess '
                . 'apart: runtime reads a list as a map wherever `type` pins `object` (in-place subschemas '
                . 'included) and lets `[]` match an object and an array branch at once; the interpreter reads a '
                . 'list as the array branch of a union beside an object one. In production neither sees such a '
                . 'value unannotated: the deserializer refuses a JSON array for a `type: object` property and '
                . 'notes the JSON objects it holds as lists (README.support-matrix rows on `{}` vs `[]`).',
        ],
        'hydratedMapUnderObjectType' => [
            'modes' => ['laravel-raw'],
            'reason' => 'Where `type` pins `object`, runtime takes a PHP list for the hydrated map the '
                . 'deserializer built (it refused a JSON array for that property on the way in); the Laravel '
                . 'interpreter reads the raw body, where a PHP array IS a JSON array and no object.',
        ],
    ];

    /** Hostnames for the run without intl: valid, invalid, and the edges the two readings once split on. */
    private const array IDN_STRINGS = [
        '', 'example.com', 'пример.рф', 'xn--e1afmkfd.xn--p1ai', 'bücher.example', '-lead.com', 'trail-.com',
        'a..b', 'a b.com', "\u{0301}a.com", 'ex_ample.com', 'localhost', '日本.jp',
        'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa.com',
    ];

    /** @var array<string, object> */
    private static array $walkers = [];

    private static ?SchemaInterpreterRenderer $renderer = null;

    public static function tearDownAfterClass(): void
    {
        self::deleteRecursively(self::OUTPUT_DIRECTORY);
        self::$walkers = [];
    }

    public function testEveryTraitAgreesWithTheRuntimeValidatorOnDecodedArrays(): void
    {
        $validator = new DtoValidator();
        $this->assertNoUndeclaredDivergence(
            pass: 'assoc',
            modes: array_keys(self::TRAITS),
            runtime: static fn(mixed $value, array $schema): array => $validator->validate('payload', $value, $schema),
            decode: static fn(string $json): mixed => json_decode($json, true),
        );
    }

    /**
     * The traits copy the kernel's format checks, so they failed open with it: on bytes that are not
     * UTF-8 the `/u` pattern of uri-reference and iri made `preg_match()` answer false, read as "no
     * whitespace", and a form or query value `/a\xFF\r\nX: y` passed the trait as it passed runtime.
     * Agreement with runtime would not catch that — both were wrong — so every trait is asked for the
     * refusal itself, and for the plain value it still accepts.
     */
    public function testEveryTraitRefusesAFormatValueThatIsNotUtf8(): void
    {
        $refusals = [];
        foreach (array_keys(self::TRAITS) as $mode) {
            $walker = self::walker($mode);
            foreach (['uri-reference' => '/a?b#c', 'iri-reference' => '/a?b#c', 'iri' => 'http://пример.рф/', 'hostname' => 'ex-ample.com'] as $format => $valid) {
                $schema = ['type' => 'string', 'format' => $format];
                $this->assertSame(expected: [], actual: $walker->walk($valid, $schema), message: "{$mode}: {$format} refuses {$valid}");
                foreach (["/a\xFF\r\nX: y", "http://a.example/\xFF\r\n", "a\xE9.com"] as $value) {
                    if ($walker->walk($value, $schema) === []) {
                        $refusals[] = sprintf('%s: %s accepted %s', $mode, $format, bin2hex($value));
                    }
                }
            }
        }
        $this->assertSame(expected: [], actual: $refusals, message: implode("\n", $refusals));
    }

    /**
     * `idn-hostname` converts through `idn_to_ascii()`, which ext-intl or symfony/polyfill-intl-idn
     * provides — and a consumer may have neither. Both interpreters must then read a hostname the same
     * way: runtime falls back to a per-label check, and the emitted trait refused every value. The suite
     * process has the function, so the comparison runs in a PHP started without ini (`-n`: no intl) and
     * without Composer's autoloader (no polyfill), loading only `src/` and the generated traits.
     */
    public function testWithoutIntlBothInterpretersReadAnIdnHostnameAlike(): void
    {
        foreach (array_keys(self::TRAITS) as $mode) {
            self::walker($mode);
        }
        $php = self::phpWithoutIntl();
        if ($php === null) {
            $this->markTestSkipped('this PHP cannot start without ini and still load mbstring');
        }

        $cases = [];
        foreach (['idn-hostname', 'idn-email'] as $format) {
            $long = [implode('.', array_fill(0, 4, str_repeat('a', 63))), implode('.', array_fill(0, 3, str_repeat('п', 60)))];
            foreach ([...self::IDN_STRINGS, ...$long] as $string) {
                $value = $format === 'idn-email' ? 'box@' . $string : $string;
                $cases[] = ['schema' => ['type' => 'string', 'format' => $format], 'value' => $value];
            }
        }
        $walkers = [];
        foreach (array_keys(self::TRAITS) as $mode) {
            $namespace = 'InterpreterOracle' . str_replace(' ', '', ucwords(str_replace('-', ' ', $mode)));
            $walkers[$mode] = [
                // The validation trait's two parts before it: a trait's own `use` is resolved when it is declared.
                'files' => [
                    ...array_map(
                        callback: static fn(string $trait): string => self::OUTPUT_DIRECTORY . '/' . $mode . '/' . $trait . '.php',
                        array: self::withItsParts(self::TRAITS[$mode]),
                    ),
                    self::OUTPUT_DIRECTORY . '/' . $mode . '/OracleWalker.php',
                ],
                'class' => $namespace . '\OracleWalker',
            ];
        }
        $input = self::OUTPUT_DIRECTORY . '/without-intl.json';
        file_put_contents($input, (string)json_encode(['source' => dirname(__DIR__, 2) . '/src', 'walkers' => $walkers, 'cases' => $cases]));

        $output = [];
        exec($php . ' ' . escapeshellarg(__DIR__ . '/fixtures/interpreter-oracle-without-intl.php') . ' ' . escapeshellarg($input) . ' 2>&1', $output, $status);
        $this->assertSame(0, $status, implode("\n", $output));
        $result = json_decode(implode("\n", $output), true);
        $this->assertIsArray($result, implode("\n", $output));
        $this->assertFalse($result['idnToAscii'], 'the child process still has idn_to_ascii()');

        $divergences = [];
        $acceptedSomething = false;
        foreach ($result['outcomes'] as $index => $outcome) {
            $expected = self::outcome(static fn(): array => $outcome['runtime'], canonical: false);
            $acceptedSomething = $acceptedSomething || $expected['valid'];
            foreach ($outcome['traits'] as $mode => $messages) {
                $actual = self::outcome(static fn(): array => $messages, canonical: true);
                if ($actual !== $expected) {
                    $divergences[] = sprintf('[%s] %s <- %s: runtime %s, trait %s', $mode, $cases[$index]['schema']['format'], InterpreterOracleCorpus::encode($cases[$index]['value']), InterpreterOracleCorpus::encode($expected), InterpreterOracleCorpus::encode($actual));
                }
            }
        }
        $this->assertTrue($acceptedSomething, 'the fallback refuses every hostname');
        $this->assertSame([], $divergences, implode("\n", $divergences));
    }

    public function testTheRawShapeTraitAgreesWithTheRawShapeValidator(): void
    {
        $validator = (new DtoValidator())->readingEmptyArraysAsJsonArrays();
        $this->assertNoUndeclaredDivergence(
            pass: 'raw',
            modes: ['laravel-raw'],
            runtime: static fn(mixed $value, array $schema): array => $validator->validate('payload', $value, $schema),
            decode: static fn(string $json): mixed => json_decode($json, false),
        );
    }

    /**
     * The wire-validation trait of symfony and yii3 (`validateOpenApiBody()`) and runtime's wire judge are ONE
     * judge of a body as sent: objects as `\stdClass`, `[]` the JSON array it was.
     */
    public function testTheWireTraitAgreesWithTheRuntimeWireJudge(): void
    {
        $validator = (new DtoValidator())->judgingTheWire();
        $this->assertNoUndeclaredDivergence(
            pass: 'wire',
            modes: ['wire'],
            runtime: static fn(mixed $value, array $schema): array => $validator->validate('payload', $value, $schema),
            decode: static fn(string $json): mixed => json_decode($json, false),
        );
    }

    /**
     * @param list<string> $modes
     * @param callable(mixed, array<string, mixed>): array<int, string> $runtime
     * @param callable(string): mixed $decode
     */
    private function assertNoUndeclaredDivergence(string $pass, array $modes, callable $runtime, callable $decode): void
    {
        $divergences = [];
        $declaredLines = [];
        $declaredSeen = [];
        $count = 0;
        foreach (InterpreterOracleCorpus::cases() as $key => $case) {
            $count++;
            $schema = is_bool($case['schema']) ? ['allOf' => [$case['schema']]] : $case['schema'];
            $expected = self::outcome(static fn(): array => $runtime($decode($case['json']), $schema), canonical: false);
            $traitSchema = self::interpreterInput($schema);
            foreach ($modes as $mode) {
                $walker = self::walker($mode);
                $actual = self::outcome(static fn(): array => $walker->walk($decode($case['json']), $traitSchema), canonical: true);
                if ($actual === $expected) {
                    continue;
                }
                $declared = self::declaredFor($mode, $key, $schema, $decode($case['json']));
                $line = sprintf(
                    "[%s %s] %s\n    schema:  %s\n    runtime: %s\n    trait:   %s",
                    $pass,
                    $mode,
                    $key,
                    InterpreterOracleCorpus::encode($schema),
                    InterpreterOracleCorpus::encode($expected),
                    InterpreterOracleCorpus::encode($actual),
                );
                if ($declared !== null) {
                    $declaredSeen[$declared] = ($declaredSeen[$declared] ?? 0) + 1;
                    $declaredLines[] = $declared . ' ' . $line;
                    continue;
                }
                $divergences[] = $line;
            }
        }

        $report = getenv('ORACLE_REPORT');
        if (is_string($report) && $report !== '') {
            file_put_contents($report . '.' . $pass, implode("\n", $divergences) . "\n");
            file_put_contents($report . '.' . $pass . '.declared', implode("\n", $declaredLines) . "\n");
        }

        $this->assertGreaterThan(5000, $count, 'the corpus shrank');
        $this->assertSame([], $divergences, sprintf("%d undeclared divergence(s):\n%s", count($divergences), implode("\n", array_slice($divergences, 0, 40))));
        foreach (self::DECLARED as $name => $declaration) {
            if (array_intersect($declaration['modes'], $modes) === []) {
                continue;
            }
            $this->assertArrayHasKey($name, $declaredSeen, sprintf('declared divergence "%s" no longer diverges: remove it', $name));
        }
    }

    /**
     * The node as the generator hands it to the trait. Its two rewrites change no meaning: the numeric
     * keywords in their canonical form (`DtoSchemaKeywords::withCanonicalNumbers()`, which `SchemaNormalizer`
     * applies to every schema of a document — a 3.0 boolean `exclusiveMinimum` is the numeric one), and a
     * boolean subschema spelled `[]` / `['not' => []]` (`expandBooleanSubschemasForInterpreter()`), which
     * every mode applies before the constant is written — the trait never meets a bare `false`. The method
     * reads no state, so the renderer is made without its collaborators.
     *
     * @param array<string, mixed> $schema
     * @return array<string, mixed>
     */
    private static function interpreterInput(array $schema): array
    {
        self::$renderer ??= (new ReflectionClass(SchemaInterpreterRenderer::class))->newInstanceWithoutConstructor();

        return self::$renderer->expandBooleanSubschemasForInterpreter(self::canonicalNumbers($schema));
    }

    /**
     * @param array<array-key, mixed> $schema
     * @return array<array-key, mixed>
     */
    private static function canonicalNumbers(array $schema, bool $namesSchemas = false): array
    {
        $canonical = [];
        foreach ($namesSchemas ? $schema : DtoSchemaKeywords::withCanonicalNumbers($schema) as $keyword => $value) {
            // A data value is no schema: `enum`, `const`, `default` and the examples are kept as written.
            // A map of names (`properties`, …) is no schema either; its values are.
            $isData = !$namesSchemas && in_array($keyword, ['enum', 'const', 'default', 'example', 'examples', 'required', 'dependentRequired'], true);
            $isMap = !$namesSchemas && in_array($keyword, ['properties', 'patternProperties', 'dependentSchemas', '$defs', 'definitions'], true);
            $canonical[$keyword] = is_array($value) && !$isData ? self::canonicalNumbers($value, namesSchemas: $isMap) : $value;
        }

        return $canonical;
    }

    /**
     * @param callable(): array<int, string> $run
     * @return array{valid: bool, messages: list<string>}
     */
    private static function outcome(callable $run, bool $canonical): array
    {
        try {
            $messages = $run();
        } catch (Throwable $error) {
            return ['valid' => false, 'messages' => ['THROWS ' . $error::class . ': ' . $error->getMessage()]];
        }
        if ($canonical) {
            $messages = array_map(self::canonicalTraitMessage(...), $messages);
        }
        $messages = array_values($messages);
        sort($messages);

        return ['valid' => $messages === [], 'messages' => $messages];
    }

    /**
     * The trait's message in the runtime's spelling — only the differences that are spelled so by design.
     */
    private static function canonicalTraitMessage(string $message): string
    {
        // The name as quoted, a quote or a backslash in it escaped (`field "foo\"bar"`, 5.3.1). The runtime
        // writes the member as every member below the first level, quoted where it must be (5.3).
        $message = (string)preg_replace_callback(
            '/^field "((?:[^"\\\]|\\\.)*)"/s',
            static fn(array $field): string => DtoSchemaKeywords::memberSubject('payload', (string)preg_replace('/\\\(.)/s', '$1', $field[1])),
            $message,
        );
        // A list index in the subject: `payload[1].a[0]` → `payload.1.a.0`. Only the leading subject,
        // not a JSON value quoted later in the sentence.
        $message = (string)preg_replace_callback(
            '/^payload\S*/',
            static fn(array $subject): string => (string)preg_replace('/\[(\d+)\]/', '.$1', $subject[0]),
            $message,
        );

        return DtoServiceSupport::finalizeMessage($message, 'payload');
    }

    /**
     * `php -n` — no ini, so no shared extension such as intl — plus mbstring where this build has it as a
     * shared extension. Null when such a PHP cannot run.
     */
    private static function phpWithoutIntl(): ?string
    {
        foreach (['', ' -d extension=mbstring'] as $extra) {
            $command = escapeshellarg(PHP_BINARY) . ' -n' . $extra;
            $probe = [];
            exec($command . " -r 'echo extension_loaded(\"mbstring\") && !extension_loaded(\"intl\") ? \"ok\" : \"no\";' 2>/dev/null", $probe, $status);
            if ($status === 0 && ($probe[0] ?? '') === 'ok') {
                return $command;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $schema
     */
    private static function declaredFor(string $mode, string $key, array $schema, mixed $value): ?string
    {
        foreach (self::DECLARED as $name => $declaration) {
            if (in_array($mode, $declaration['modes'], true) && self::isDeclared($name, $key, $schema, $value)) {
                return $name;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $schema
     */
    private static function isDeclared(string $name, string $key, array $schema, mixed $value): bool
    {
        return match ($name) {
            'lowercaseDateTimeSeparator' => is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}t/', $value) === 1
                && preg_match('/"format":"(date-time|datetime)"/', InterpreterOracleCorpus::encode($schema)) === 1,
            'ambiguousPhpArray' => self::holdsAmbiguousArray($value, self::namesObjectType($schema)),
            'hydratedMapUnderObjectType' => self::namesObjectType($schema)
                && (self::holdsJsonArray($value) || self::holdsJsonArray(self::decodedContent($value, $schema))),
            default => false,
        };
    }

    /**
     * Whether `$value` holds a PHP array whose JSON shape is a guess: an empty one anywhere, or — when the
     * schema can read a list as a map at all — a list.
     */
    private static function holdsAmbiguousArray(mixed $value, bool $listMayBeMap): bool
    {
        if (!is_array($value)) {
            return false;
        }
        if ($value === [] || ($listMayBeMap && array_is_list($value))) {
            return true;
        }
        foreach ($value as $member) {
            if (self::holdsAmbiguousArray($member, $listMayBeMap)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The JSON document a base64 `contentSchema` string carries, objects as `\stdClass`; null otherwise.
     *
     * @param array<string, mixed> $schema
     */
    private static function decodedContent(mixed $value, array $schema): mixed
    {
        if (!is_string($value) || ($schema['contentEncoding'] ?? null) !== 'base64') {
            return null;
        }

        return json_decode((string)base64_decode($value, true), false);
    }

    /**
     * Whether a raw-decoded value holds a JSON array anywhere (its objects are `\stdClass`).
     */
    private static function holdsJsonArray(mixed $value): bool
    {
        if (is_array($value)) {
            return true;
        }
        if (!is_object($value)) {
            return false;
        }
        foreach (get_object_vars($value) as $member) {
            if (self::holdsJsonArray($member)) {
                return true;
            }
        }

        return false;
    }

    private static function namesObjectType(mixed $schema): bool
    {
        if (!is_array($schema)) {
            return false;
        }
        if (in_array('object', (array)($schema['type'] ?? []), true)) {
            return true;
        }
        foreach ($schema as $keyword => $member) {
            if ($keyword !== 'enum' && $keyword !== 'const' && self::namesObjectType($member)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A validation trait after the two parts it `use`s, in the order they load.
     *
     * @return list<string>
     */
    private static function withItsParts(string $trait): array
    {
        $prefix = substr($trait, 0, -strlen('Validation'));

        return [$prefix . 'FormatChecks', $prefix . 'KeywordChecks', $trait];
    }

    /**
     * A class that uses the mode's trait and nothing else, with `walk()` calling `validateOpenApiNode()`
     * at the root path the reporters use. `laravel-raw` is the Laravel trait in a DTO that reads the raw
     * body, so a JSON object is a `\stdClass` and an array is the JSON array it was.
     */
    private static function walker(string $mode): object
    {
        if (array_key_exists($mode, self::$walkers)) {
            return self::$walkers[$mode];
        }
        $generationMode = match ($mode) {
            'laravel-raw' => 'laravel',
            'wire' => 'symfony',
            default => $mode,
        };
        $trait = $mode === 'wire' ? 'OpenApiWireValidation' : self::TRAITS[$generationMode];
        $namespace = 'InterpreterOracle' . str_replace(' ', '', ucwords(str_replace('-', ' ', $mode)));
        $directory = self::OUTPUT_DIRECTORY . '/' . $mode;
        (new GenerateDtoCommand())->withWireValidation()->generateFromArray(
            openApi: [
                'openapi' => '3.1.0',
                'info' => ['title' => 'T', 'version' => '1'],
                // The wire validator is written for a JSON request body only.
                'paths' => $mode === 'wire'
                    ? ['/toys' => ['post' => [
                        'requestBody' => ['content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Toy']]]],
                        'responses' => ['200' => ['description' => 'ok']],
                    ]]]
                    : [],
                'components' => ['schemas' => [
                    // A union of scalars: no framework spells `oneOf`, so the class needs the trait.
                    'Toy' => ['type' => 'object', 'properties' => ['size' => ['oneOf' => [['type' => 'string'], ['type' => 'integer']]]]],
                ]],
            ],
            outputDirectory: $directory,
            namespace: $namespace,
            mode: $generationMode,
        );
        // The validation trait's two parts first (the wire one has none): a trait's own `use` is resolved
        // when it is declared.
        foreach ($mode === 'wire' ? [$trait] : self::withItsParts($trait) as $file) {
            require_once $directory . '/' . $file . '.php';
        }

        $static = in_array($generationMode, ['laravel', 'laravel-data'], true);
        $call = $static ? 'self::validateOpenApiNode' : '$this->validateOpenApiNode';
        $shapes = $mode === 'laravel-raw' ? "    private static bool \$openApiJsonShapesKnown = true;\n" : '';
        if ($mode === 'wire') {
            // The body class that uses the trait: its walk is private, entered here with the flag
            // `validateOpenApiBody()` raises — every member of the trait named with `Wire` in it. Toy uses the
            // validation trait too, and that one's parts go first.
            foreach (self::withItsParts('OpenApiSymfonyValidation') as $file) {
                require_once $directory . '/' . $file . '.php';
            }
            require_once $directory . '/Toy.php';
            $walk = Closure::bind(
                static function (mixed $value, array $schema): array {
                    self::$openApiWireJsonShapesKnown = true;

                    return self::validateOpenApiWireNode($value, $schema, 'payload', 0);
                },
                null,
                $namespace . '\Toy',
            );

            return self::$walkers[$mode] = new class ($walk) {
                public function __construct(
                    private readonly Closure $walk,
                ) {
                }

                /**
                 * @param array<string, mixed> $schema
                 * @return array<int, string>
                 */
                public function walk(mixed $value, array $schema): array
                {
                    return ($this->walk)($value, $schema);
                }
            };
        }
        file_put_contents(filename: $directory . '/OracleWalker.php', data: <<<PHP
            <?php

            declare(strict_types=1);

            namespace {$namespace};

            final class OracleWalker
            {
                use {$trait};

            {$shapes}
                /** @return array<string, mixed> */
                public function toOpenApiValidationPayload(): array
                {
                    return [];
                }

                /**
                 * @param array<string, mixed> \$schema
                 * @return array<int, string>
                 */
                public function walk(mixed \$value, array \$schema): array
                {
                    return {$call}(\$value, \$schema, 'payload', 0);
                }
            }

            PHP);
        require_once $directory . '/OracleWalker.php';
        $class = $namespace . '\OracleWalker';

        return self::$walkers[$mode] = new $class();
    }

    private static function deleteRecursively(string $directory): void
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
}
