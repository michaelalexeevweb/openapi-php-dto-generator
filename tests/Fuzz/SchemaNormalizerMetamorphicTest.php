<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Fuzz;

use OpenapiPhpDtoGenerator\Schema\SchemaNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * The schema-level metamorphic layer, no generation: for every {@see SpecRewriter} rewrite,
 * `normalize(rewrite(spec))` and `normalize(spec)` are as close as {@see NormalizedForm} can say, and
 * no further apart than the rewrite has to leave them:
 *
 * - `wrapAllOf`, `splitScalar`, `moveToOtherFile` (folded back) and `fileInput` reach `exact` — except
 *   `{allOf: [$ref]}` at the TOP of a component, which is inheritance, a class of its own (`structural`);
 * - `nullableSpelling` reaches `exact` in 3.1; in 3.0 it moves the non-null core into a new component
 *   (`structural`: a component is a class name, so it is never inlined back), and reaches `exact` where
 *   it only respells a nullable reference (`{allOf: [$ref], nullable}` <-> `{$ref, nullable}` <->
 *   `{allOf: [$ref, {nullable: true}]}`) or a nullable inline union (`{oneOf: M, nullable}` <->
 *   `{allOf: [{oneOf: M}], nullable}`);
 * - `aliasChain` reaches `reachable`: every reference follows the chain to its end — a 3.0 nullable
 *   alias's `nullable` carried, a mapped discriminated member's mapping value with it — the alias
 *   component stays declared;
 * - `annotateRef` reaches `annotationFree`: the description is kept, docblocks read it; respelling a
 *   reference with annotations beside it (`{$ref: X, S}` <-> `{allOf: [{$ref: X}], S}`) reaches `exact`;
 * - `extractComponent` reaches `structural`: the new component is a new class name;
 * - `plainSpelling` reaches `exact`: every plain respelling is one the normalizer spells back;
 * - `reorderMembers` reaches `unordered`: member order is kept, a hydrating mode tries members in it
 *   (a `{type: null}` member of a pair excepted — it is spelled last).
 */
#[Group('fuzz')]
final class SchemaNormalizerMetamorphicTest extends TestCase
{
    private const int SEEDS = 40;

    private const int PROPERTIES = 6;

    /** The rewrites that only respell a reference (or a nullable union) with keywords beside it: one meaning, one spelling. */
    private const array REFERENCE_RESPELLINGS = [
        '{$ref, S} -> {allOf: [$ref], S}',
        '{allOf: [$ref], S} -> {$ref, S}',
        'allOfRefToSibling',
        'allOfRefToNullableFragment',
        'unionNullableWrapped',
        'unionNullableUnwrapped',
    ];

    #[DataProvider('rewrites')]
    public function testTheRewriteNormalizesNoFurtherApartThanItMust(string $rewrite): void
    {
        $applied = 0;
        $tooFar = [];
        $exact = 0;
        $respelled = 0;
        for ($seed = 1; $seed <= self::SEEDS; $seed++) {
            $spec = FuzzSpec::generate(seed: $seed, propertyCount: self::PROPERTIES);
            $document = $spec->document();
            $random = new FuzzRandom($seed);
            foreach (array_keys($spec->cases) as $property) {
                $rewritten = SpecRewriter::apply(rewrite: $rewrite, document: $document, property: $property, random: $random)['rewritten'];
                if ($rewritten === null) {
                    continue;
                }
                $applied++;
                $pair = NormalizedForm::normalizedPair(original: $document, rewritten: $rewritten);
                $level = NormalizedForm::level($pair['original'], $pair['rewritten']);
                $exact += $level === NormalizedForm::EXACT ? 1 : 0;
                $respelled += in_array($rewritten->note, self::REFERENCE_RESPELLINGS, true) ? 1 : 0;
                $allowed = self::allowedLevel(rewritten: $rewritten, original: $document, openApi31: $spec->openApi31);
                if (array_search($level, NormalizedForm::LADDER, true) > array_search($allowed, NormalizedForm::LADDER, true)) {
                    $tooFar[] = sprintf('seed %d %s (%s): %s, allowed %s', $seed, $rewritten->site(), $rewritten->note, $level, $allowed);
                }
            }
        }

        $this->assertGreaterThan(self::SEEDS, $applied, 'the rewrite must find sites on fuzzed specs');
        $this->assertSame([], array_slice($tooFar, 0, 10));
        if (in_array($rewrite, [SpecRewriter::WRAP_ALL_OF, SpecRewriter::SPLIT_SCALAR, SpecRewriter::MOVE_TO_OTHER_FILE, SpecRewriter::FILE_INPUT, SpecRewriter::PLAIN_SPELLING], true)) {
            $this->assertGreaterThan(0, $exact);
        }
        if (in_array($rewrite, [SpecRewriter::ANNOTATE_REF, SpecRewriter::NULLABLE_SPELLING], true)) {
            $this->assertGreaterThan(0, $respelled, 'a reference with keywords beside it must be respelled');
        }
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function rewrites(): iterable
    {
        foreach (SpecRewriter::REWRITES as $rewrite) {
            yield $rewrite => [$rewrite];
        }
    }

    /**
     * The plain respellings fuzzed specs rarely offer (a 3.0 numeric exclusive bound, a one-value `enum` of a
     * boolean, an array without `items`, an `example`), each on a written site: normalized, it is the original.
     */
    public function testEveryPlainRespellingNormalizesBackExactly(): void
    {
        $documents = [
            '3.0.3' => ['beta' => ['type' => 'integer', 'exclusiveMinimum' => 2, 'exclusiveMaximum' => 9]],
            '3.1.0' => [
                'alpha' => ['type' => 'boolean', 'enum' => [true]],
                'beta' => ['type' => 'array'],
                'gamma' => ['type' => 'string', 'example' => 'abc'],
            ],
        ];
        $seen = [];
        foreach ($documents as $version => $properties) {
            $document = [
                'openapi' => $version,
                'info' => ['title' => 'Plain', 'version' => '1.0.0'],
                'components' => ['schemas' => ['Probe' => ['type' => 'object', 'properties' => $properties]]],
            ];
            foreach (array_keys($properties) as $property) {
                for ($choiceSeed = 1; $choiceSeed <= 40; $choiceSeed++) {
                    $rewritten = SpecRewriter::applyAt(
                        rewrite: SpecRewriter::PLAIN_SPELLING,
                        document: $document,
                        path: ['components', 'schemas', 'Probe', 'properties', $property],
                        choiceSeed: $choiceSeed,
                    );
                    $this->assertInstanceOf(RewrittenSpec::class, $rewritten);
                    $pair = NormalizedForm::normalizedPair(original: $document, rewritten: $rewritten);
                    $this->assertSame(NormalizedForm::EXACT, NormalizedForm::level($pair['original'], $pair['rewritten']), $rewritten->note);
                    $seen[$rewritten->note] = true;
                }
            }
        }

        foreach (['exclusiveMinimumAsFlag', 'exclusiveMaximumAsFlag', 'enumAsConst', 'itemsEmpty', 'exampleAsExamples', 'typeAsList'] as $option) {
            $this->assertArrayHasKey($option, $seen);
        }
    }

    /**
     * The two alias chains rule 5 follows beyond a plain alias, which the fuzz grammar rarely offers: a 3.0
     * nullable alias of a nullable reference, and an alias of a discriminated member its explicit `mapping`
     * names (member and mapping value aliased together). Both normalize back to the original but for the
     * alias component, which stays declared.
     */
    public function testAnAliasOfANullableReferenceOrOfAMappedMemberIsFollowedBack(): void
    {
        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];
        $kinded = static fn(string $kind): array => ['type' => 'object', 'required' => ['kind'], 'properties' => ['kind' => ['type' => 'string', 'enum' => [$kind]]]];
        $document = [
            'openapi' => '3.0.3',
            'info' => ['title' => 'Aliases', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'Probe' => ['type' => 'object', 'properties' => [
                    'maybe' => [...$ref('Teal'), 'nullable' => true],
                    'shape' => ['oneOf' => [$ref('Circle'), $ref('Square')], 'discriminator' => [
                        'propertyName' => 'kind',
                        'mapping' => ['circle' => '#/components/schemas/Circle', 'square' => '#/components/schemas/Square'],
                    ]],
                ]],
                'Teal' => ['type' => 'object', 'properties' => ['hue' => ['type' => 'string']]],
                'Circle' => $kinded('circle'),
                'Square' => $kinded('square'),
            ]],
        ];
        foreach ([['maybe'], ['shape', 'oneOf', 0]] as $site) {
            $rewritten = SpecRewriter::applyAt(
                rewrite: SpecRewriter::ALIAS_CHAIN,
                document: $document,
                path: ['components', 'schemas', 'Probe', 'properties', ...$site],
                choiceSeed: 1,
            );
            $this->assertInstanceOf(RewrittenSpec::class, $rewritten);
            $pair = NormalizedForm::normalizedPair(original: $document, rewritten: $rewritten);

            $this->assertSame(NormalizedForm::REACHABLE, NormalizedForm::level($pair['original'], $pair['rewritten']), $rewritten->note);
        }
    }

    public function testNormalizingTwiceChangesNothing(): void
    {
        $normalizer = new SchemaNormalizer();
        for ($seed = 1; $seed <= self::SEEDS; $seed++) {
            $once = $normalizer->normalize(FuzzSpec::generate(seed: $seed, propertyCount: self::PROPERTIES)->document());

            $this->assertTrue(NormalizedForm::same($normalizer->normalize($once), $once), 'seed ' . $seed);
        }
    }

    public function testTheOracleJudgesTheNormalizedDocumentAsTheOriginal(): void
    {
        $normalizer = new SchemaNormalizer();
        $changed = 0;
        $disagreements = [];
        for ($seed = 1; $seed <= self::SEEDS; $seed++) {
            $spec = FuzzSpec::generate(seed: $seed, propertyCount: self::PROPERTIES);
            $document = $spec->document();
            $normalized = $normalizer->normalize($document);
            $changed += NormalizedForm::same($document, $normalized) ? 0 : 1;
            $before = new ReferenceOracle($document);
            $after = new ReferenceOracle($normalized);
            foreach (MetamorphicRunner::payloadsOf($spec) as $payload) {
                $left = $before->accepts($payload['json']);
                $right = $after->accepts($payload['json']);
                if ($left !== null && $right !== null && $left !== $right) {
                    $disagreements[] = sprintf('seed %d %s', $seed, $payload['json']);
                }
            }
        }

        $this->assertGreaterThan(0, $changed, 'fuzzed specs carry spellings the normalizer folds');
        $this->assertSame([], array_slice($disagreements, 0, 10));
    }

    /**
     * The farthest apart the rewrite may leave the two normalized documents, by the site and the
     * spelling it rewrote.
     *
     * @param array<string, mixed> $original
     */
    private static function allowedLevel(RewrittenSpec $rewritten, array $original, bool $openApi31): string
    {
        $site = $original;
        foreach ($rewritten->path as $key) {
            $site = is_array($site) ? ($site[$key] ?? null) : null;
        }
        $componentTop = count($rewritten->path) === 3 && $rewritten->path[0] === 'components';

        return match ($rewritten->rewrite) {
            SpecRewriter::WRAP_ALL_OF => $componentTop && is_array($site) && array_key_exists('$ref', $site)
                ? NormalizedForm::STRUCTURAL
                : NormalizedForm::EXACT,
            SpecRewriter::SPLIT_SCALAR, SpecRewriter::MOVE_TO_OTHER_FILE, SpecRewriter::FILE_INPUT, SpecRewriter::PLAIN_SPELLING => NormalizedForm::EXACT,
            SpecRewriter::NULLABLE_SPELLING => $openApi31 || in_array($rewritten->note, self::REFERENCE_RESPELLINGS, true)
                ? NormalizedForm::EXACT
                : NormalizedForm::STRUCTURAL,
            SpecRewriter::ALIAS_CHAIN => NormalizedForm::REACHABLE,
            SpecRewriter::ANNOTATE_REF => in_array($rewritten->note, self::REFERENCE_RESPELLINGS, true)
                ? NormalizedForm::EXACT
                : NormalizedForm::ANNOTATION_FREE,
            SpecRewriter::EXTRACT_COMPONENT => NormalizedForm::STRUCTURAL,
            default => NormalizedForm::UNORDERED,
        };
    }
}
