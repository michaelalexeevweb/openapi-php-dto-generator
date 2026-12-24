<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Runtime;

use PHPUnit\Framework\TestCase;

/**
 * A long-running server (FrankenPHP worker, RoadRunner, Swoole) keeps every static of a request for the
 * next one, and in Swoole two coroutines share them. So static state is allowed in exactly two kinds:
 * METADATA derived from a class or a document pattern — the same for every request, bounded by the number
 * of classes and patterns — and nothing else.
 *
 * This guard reads every source the generated code runs on — the runtime services and contracts, and the
 * generated output of every golden snapshot (both profiles, every corpus, every mode) — and fails on a
 * static property or a function-local `static $x` that the list below does not name. A new entry needs a
 * one-line reason, and a reason that mentions request data is a bug, not an entry.
 * `LongRunningProcessTest` proves the listed ones behave.
 */
final class StaticStateGuardTest extends TestCase
{
    /**
     * `<file>::$<name>` for the runtime sources, `generated::$<name>` for generated code (any class).
     */
    private const array ALLOWED = [
        'src/Service/DtoClassMetadata.php::$reflectionCache' => 'class-keyed ReflectionClass cache, no request data',
        'src/Service/DtoClassMetadata.php::$dtoMetaCache' => 'class-keyed constructor and field metadata, no request data',
        'src/Service/DtoScalarCasting.php::$enumCasesCache' => 'enum-class-keyed list of cases, no request data',
        'src/Service/DtoClassMetadata.php::$constraintsCache' => 'class-keyed copy of the emitted constraint literal, no request data',
        'src/Service/DtoClassMetadata.php::$normalizationMetadataCache' => 'class-keyed copy of the emitted normalization metadata, no request data',
        'src/Service/DtoClassMetadata.php::$objectConstraintsCache' => 'class-keyed copy of the emitted object-level schema, no request data',
        'src/Service/DtoClassMetadata.php::$aliasesCache' => 'class-keyed wire-name map from the emitted metadata, no request data',
        'src/Service/DtoClassMetadata.php::$declaredWireNamesCache' => 'class-keyed JSON names a class declares, read off its emitted normalization map, no request data',
        'src/Service/DtoClassMetadata.php::$typeKindCache' => 'declared-type-name-keyed cast kind, read from DTO metadata, no request data',
        'src/Service/DtoClassMetadata.php::$fileImportsCache' => 'DTO-source-file-keyed `use` imports, no request data',
        'src/Service/DtoNormalizer.php::$classMetaCache' => 'class-keyed getter and field metadata, no request data',
        'src/Service/DtoNormalizer.php::$objectConstraintsCache' => 'class-keyed copy of the emitted object-level schema, no request data',
        'src/Service/DtoVerdict.php::$acceptedVerdict' => 'the one immutable ACCEPTED verdict: no failure, no cause, no request data',
        'src/Service/DtoVerdict.php::$notAppliedVerdict' => 'the one immutable NOT APPLIED verdict: no failure, no cause, no request data',
        'src/Service/DtoServiceSupport.php::$noteProperties' => 'class-and-member-keyed ReflectionProperty of the note slot, no request data',
        'src/Service/DtoServiceSupport.php::$patterns' => 'the ValidationError cases, longest template first, each with the patterns that read its template back: constants of the enum, no request data',
        'generated::$openApiWireRootClass' => 'the wire validation trait\'s DTO being judged, set only inside one pure-CPU block of validateOpenApiBody() and reset in a finally',
        'generated::$openApiWireJsonShapesKnown' => 'wire validation trait flag, up only inside one pure-CPU block of validateOpenApiBody() and lowered in a finally',
        'generated::$openApiJsonShapesKnown' => 'laravel(-data) flag, up only inside one pure-CPU block of withValidator() and lowered in a finally',
        'generated::$openApiScalarsFromStrings' => 'laravel(-data) flag beside it, raised and lowered by openApiJudgeWire() around the same pure-CPU judging, in a finally',
        'generated::$openApiListsAreArrays' => 'the second reading of validateOpenApiNode(): raised around one pure-CPU re-walk of the same value and lowered in a finally',
        'generated::$openApiWireListsAreArrays' => 'the same flag of the wire validator trait\'s DTO, raised and lowered alike',
        'generated::$openApiWalkVerdicts' => 'verdicts of one pure-CPU walk of validateOpenApiNode() (5.4.0, the N^depth bound), filled only while a depth-0 entry runs and emptied in its finally: never outlives the walk',
        'generated::$openApiWireWalkVerdicts' => 'the same verdicts of the wire validator trait\'s walk, kept and emptied alike',
    ];

    /**
     * What generated code and runtime mode run on. The generator itself (`src/Command`, `src/Schema`) runs
     * once per CLI call and is not scanned.
     */
    private const array RUNTIME_SOURCE_GLOBS = ['src/Service/*.php', 'src/Contract/*.php'];

    /**
     * The traits generated per namespace, each scanned out of the snapshots like any generated class.
     */
    private const array GENERATED_TRAIT_FILES = [
        'OpenApiSymfonyValidation.php',
        'OpenApiLaravelValidation.php',
        'OpenApiYii3Validation.php',
        'OpenApiSymfonyKeywordChecks.php',
        'OpenApiLaravelKeywordChecks.php',
        'OpenApiYii3KeywordChecks.php',
        'OpenApiSymfonyFormatChecks.php',
        'OpenApiLaravelFormatChecks.php',
        'OpenApiYii3FormatChecks.php',
        'OpenApiSymfonyWireFormat.php',
        'OpenApiLaravelWireFormat.php',
        'OpenApiLaravelDataWireFormat.php',
        'OpenApiYii3WireFormat.php',
    ];

    public function testNoStaticStateOutsideTheAllowList(): void
    {
        $found = self::staticsIn(self::sources());

        $this->assertSame([], self::unlisted($found), 'static state nobody has justified');
        // An entry nothing declares any more is removed, so the list stays the truth.
        $this->assertSame([], array_values(array_diff(array_keys(self::ALLOWED), array_column($found, 'key'))), 'stale allow-list entries');
    }

    public function testEveryGoldenSnapshotIsScanned(): void
    {
        $snapshots = glob(dirname(__DIR__) . '/Golden/snapshots/*.snapshot.txt') ?: [];

        // Five modes; min and max profiles; the 3.0, 3.1 and multi-file corpora.
        $this->assertGreaterThanOrEqual(25, count($snapshots));
        foreach (['runtime', 'symfony', 'laravel', 'laravel-data', 'yii3'] as $mode) {
            $this->assertContains(dirname(__DIR__) . '/Golden/snapshots/' . $mode . '.max.snapshot.txt', $snapshots);
        }
        $this->assertGreaterThan(400, count(self::sources()), 'generated files split out of the snapshots');
        // The per-namespace traits generated DTOs `use` are generated code too: a static declared there is
        // one per using class, and it is scanned like the class itself.
        $scanned = array_map(static fn(string $key): string => basename(substr($key, (int)strrpos($key, ':') + 1)), array_keys(self::sources()));
        foreach (self::GENERATED_TRAIT_FILES as $traitFile) {
            $this->assertContains($traitFile, $scanned, 'generated trait file scanned');
        }
    }

    /**
     * The guard catches what it is for, and does not take the other uses of `static` for state.
     */
    public function testTheGuardFindsAForbiddenStaticAndOnlyThat(): void
    {
        $fixture = <<<'PHP'
<?php

final class Leaky
{
    public const string NOTE = 'static $notAVariable';
    private static array $lastPayload = [];
    protected static ?\Closure $hook = null;
    public static int|string $counter = 0;
    private static $untyped;

    // static $inAComment
    public static function create(): static
    {
        static $seen = [];
        $make = static fn(int $x): int => $x;
        $other = static function () {
        };

        return new static(static::NOTE, self::$lastPayload);
    }
}
PHP;

        $found = self::staticsIn(['tests/Fixture/Leaky.php' => $fixture]);

        $this->assertSame(
            expected: [
                'tests/Fixture/Leaky.php::$lastPayload',
                'tests/Fixture/Leaky.php::$hook',
                'tests/Fixture/Leaky.php::$counter',
                'tests/Fixture/Leaky.php::$untyped',
                'tests/Fixture/Leaky.php::$seen',
            ],
            actual: array_column($found, 'key'),
        );
        $this->assertSame(['property', 'property', 'property', 'property', 'function-local'], array_column($found, 'kind'));
        $this->assertCount(5, self::unlisted($found), 'none of them is on the allow-list');

        // The allowed generated flag is allowed in generated code only.
        $generatedFlag = self::staticsIn(['generated:Widget.php' => "<?php\nfinal class Widget\n{\n    private static bool \$openApiJsonShapesKnown = false;\n}\n"]);
        $this->assertSame([], self::unlisted($generatedFlag));
        $sameNameInTheServices = self::staticsIn(['src/Service/DtoValidator.php' => "<?php\nfinal class V\n{\n    private static bool \$openApiJsonShapesKnown = false;\n}\n"]);
        $this->assertCount(1, self::unlisted($sameNameInTheServices));
    }

    /**
     * @return array<string, string> source by path; generated files as `generated:<snapshot>:<file>`
     */
    private static function sources(): array
    {
        $root = dirname(__DIR__, 2);
        $sources = [];
        foreach (self::RUNTIME_SOURCE_GLOBS as $pattern) {
            foreach (glob($root . '/' . $pattern) ?: [] as $file) {
                $sources[substr($file, strlen($root) + 1)] = (string)file_get_contents($file);
            }
        }
        foreach (glob(dirname(__DIR__) . '/Golden/snapshots/*.snapshot.txt') ?: [] as $snapshot) {
            $parts = preg_split('/^===== (.+?) =====$/m', (string)file_get_contents($snapshot), -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
            for ($i = 1; $i + 1 < count($parts); $i += 2) {
                $sources['generated:' . basename($snapshot) . ':' . $parts[$i]] = ltrim($parts[$i + 1]);
            }
        }

        return $sources;
    }

    /**
     * Every static property and function-local `static $x`, in source order.
     *
     * @param array<string, string> $sources
     * @return list<array{key: string, kind: string, where: string}>
     */
    private static function staticsIn(array $sources): array
    {
        $found = [];
        foreach ($sources as $path => $code) {
            $tokens = array_values(array_filter(
                array: token_get_all($code),
                callback: static fn(array|string $token): bool => !is_array($token) || !in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true),
            ));
            // The depth each open function body started at; a `function` whose body has not opened yet.
            $functionDepths = [];
            $bodyPending = false;
            $depth = 0;
            foreach ($tokens as $index => $token) {
                if ($token === '{' || (is_array($token) && in_array($token[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
                    if ($bodyPending) {
                        $functionDepths[] = $depth;
                        $bodyPending = false;
                    }
                    $depth++;
                    continue;
                }
                if ($token === '}') {
                    $depth--;
                    if ($functionDepths !== [] && $functionDepths[array_key_last($functionDepths)] === $depth) {
                        array_pop($functionDepths);
                    }
                    continue;
                }
                if ($token === ';') {
                    // An abstract or interface method, or `use function`: no body.
                    $bodyPending = false;
                    continue;
                }
                if (is_array($token) && $token[0] === T_FUNCTION) {
                    $bodyPending = true;
                    continue;
                }
                if (!is_array($token) || $token[0] !== T_STATIC) {
                    continue;
                }
                $variable = self::declaredVariable($tokens, $index + 1);
                if ($variable === null) {
                    continue;
                }
                $found[] = [
                    'key' => (str_starts_with($path, 'generated:') ? 'generated' : $path) . '::' . $variable[1],
                    'kind' => $functionDepths !== [] ? 'function-local' : 'property',
                    'where' => $path . ':' . $variable[2],
                ];
            }
        }

        return $found;
    }

    /**
     * The variable a `static` declares, when it declares one: only modifiers and type tokens between.
     * `static function`, `static fn`, `static::`, `new static(…)` and a `: static` return type do not.
     *
     * @param list<array{0: int, 1: string, 2: int}|string> $tokens
     * @return array{0: int, 1: string, 2: int}|null
     */
    private static function declaredVariable(array $tokens, int $from): ?array
    {
        $typeTokens = [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_ARRAY, T_CALLABLE, T_READONLY, T_PUBLIC, T_PROTECTED, T_PRIVATE];
        for ($i = $from; $i < count($tokens); $i++) {
            $token = $tokens[$i];
            if (is_array($token) && $token[0] === T_VARIABLE) {
                return $token;
            }
            // `new static(…)` opens a parenthesis right away; a DNF type `(A&B)|null` only after a `static`
            // that a modifier or a `|` precedes it in.
            $isTypeToken = is_array($token)
                ? in_array($token[0], $typeTokens, true)
                : in_array($token, ['?', '|', '&', ')'], true) || ($token === '(' && $i > $from);
            if (!$isTypeToken) {
                return null;
            }
        }

        return null;
    }

    /**
     * @param list<array{key: string, kind: string, where: string}> $found
     * @return list<string>
     */
    private static function unlisted(array $found): array
    {
        $unlisted = [];
        foreach ($found as $static) {
            if (!array_key_exists($static['key'], self::ALLOWED)) {
                $unlisted[] = $static['kind'] . ' ' . $static['key'] . ' at ' . $static['where'];
            }
        }

        return $unlisted;
    }
}
