<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Golden;

use OpenapiPhpDtoGenerator\Command\Rendering\QualifiedNameImports;
use PHPUnit\Framework\TestCase;

/**
 * The import pass on hand-written input, for the cases the demo corpus does not reach: a short name the
 * file already uses for something else, and a second run over its own output.
 */
final class QualifiedNameImportsTest extends TestCase
{
    public function testAQualifiedClassAndConstantAreImported(): void
    {
        $source = <<<'PHP'
            <?php

            namespace App;

            use Illuminate\Validation\Validator;

            use function trim;

            final class Probe
            {
                public function check(\Illuminate\Validation\Validator $validator): int
                {
                    try {
                        return \PREG_SPLIT_NO_EMPTY + (int)trim('1');
                    } catch (\OverflowException $error) {
                        throw new \LogicException('x');
                    }
                }
            }

            PHP;

        $this->assertSame(
            expected: <<<'PHP'
                <?php

                namespace App;

                use Illuminate\Validation\Validator;
                use LogicException;
                use OverflowException;

                use function trim;

                use const PREG_SPLIT_NO_EMPTY;

                final class Probe
                {
                    public function check(Validator $validator): int
                    {
                        try {
                            return PREG_SPLIT_NO_EMPTY + (int)trim('1');
                        } catch (OverflowException $error) {
                            throw new LogicException('x');
                        }
                    }
                }

                PHP,
            actual: QualifiedNameImports::apply($source),
        );
    }

    /**
     * A schema may be called `Validator`: the sibling class is then what an unqualified `Validator`
     * means in that namespace, and an import under the same name would silently retarget it.
     */
    public function testAShortNameTheFileAlreadyUsesGetsAnAlias(): void
    {
        $source = <<<'PHP'
            <?php

            namespace App;

            final class Probe
            {
                /** @param array<Validator> $siblings */
                public function check(\Illuminate\Validation\Validator $validator, array $siblings): ?Rule
                {
                    return $this->validator === null ? null : new \Illuminate\Validation\Rule();
                }
            }

            PHP;

        $result = QualifiedNameImports::apply($source);

        $this->assertStringContainsString("use Illuminate\\Validation\\Rule as ValidationRule;\nuse Illuminate\\Validation\\Validator as ValidationValidator;\n", $result);
        $this->assertStringContainsString('public function check(ValidationValidator $validator, array $siblings): ?Rule', $result);
        $this->assertStringContainsString('new ValidationRule()', $result);
        $this->assertSame($result, QualifiedNameImports::apply($result), 'a second pass changes nothing');
    }

    public function testAMemberSharingTheShortNameIsNotACollision(): void
    {
        $source = "<?php\n\nnamespace App;\n\nfinal class Probe\n{\n    private ?\\LogicException \$logicException = null;\n\n"
            . "    public function get(): mixed\n    {\n        return \$this->logicException ?? \$this->validator(rules: 1);\n    }\n}\n";

        $this->assertStringContainsString("namespace App;\n\nuse LogicException;\n\nfinal class Probe", QualifiedNameImports::apply($source));
    }

    /**
     * A class of the file's own namespace is written by its short name and never imported; one of
     * another namespace is imported, even when the reference sits deep inside an expression.
     */
    public function testAnOwnNamespaceClassIsShortenedWithoutAnImport(): void
    {
        $source = <<<'PHP'
            <?php

            namespace App\Paint;

            use Illuminate\Validation\Rule;

            final class Probe
            {
                public static function rules(): array
                {
                    return [
                        'tone' => [Rule::enum(\App\Paint\Tone::class)],
                        'swatch.colour' => [Rule::enum(\App\Shared\Colour::class)],
                    ];
                }
            }

            PHP;

        $this->assertSame(
            expected: <<<'PHP'
                <?php

                namespace App\Paint;

                use App\Shared\Colour;
                use Illuminate\Validation\Rule;

                final class Probe
                {
                    public static function rules(): array
                    {
                        return [
                            'tone' => [Rule::enum(Tone::class)],
                            'swatch.colour' => [Rule::enum(Colour::class)],
                        ];
                    }
                }

                PHP,
            actual: QualifiedNameImports::apply($source),
        );
    }

    /**
     * A class generated into the namespace owns its short name in every file there, even one that does
     * not mention it: the library class goes under an alias instead, and an attribute written in full
     * is a class, not a call.
     */
    public function testAReservedShortNameIsNeverImported(): void
    {
        $source = <<<'PHP'
            <?php

            namespace App;

            final class Probe
            {
                #[\Symfony\Component\Serializer\Attribute\Context(normalizationContext: [])]
                private ?\DateTimeInterface $at = null;
            }

            PHP;

        $this->assertSame(
            expected: <<<'PHP'
                <?php

                namespace App;

                use DateTimeInterface;
                use Symfony\Component\Serializer\Attribute\Context as AttributeContext;

                final class Probe
                {
                    #[AttributeContext(normalizationContext: [])]
                    private ?DateTimeInterface $at = null;
                }

                PHP,
            actual: QualifiedNameImports::apply(php: $source, reservedShortNames: ['Context', 'Widget']),
        );
    }

    /**
     * A namespace alias the document owns the name of is dropped, and every name written through it is
     * spelled out and imported on its own. A bare mention of the name stays the document's class.
     */
    public function testAReservedNamespaceAliasIsSpelledOut(): void
    {
        $source = <<<'PHP'
            <?php

            namespace App;

            use Symfony\Component\Validator\Constraints as Assert;

            final class Probe
            {
                #[Assert\Length(max: 3)]
                private string $name = '';

                #[Assert\Valid]
                private ?Assert $assert = null;
            }

            PHP;

        $this->assertSame(
            expected: <<<'PHP'
                <?php

                namespace App;

                use Symfony\Component\Validator\Constraints\Length;
                use Symfony\Component\Validator\Constraints\Valid;

                final class Probe
                {
                    #[Length(max: 3)]
                    private string $name = '';

                    #[Valid]
                    private ?Assert $assert = null;
                }

                PHP,
            actual: QualifiedNameImports::apply(php: $source, reservedShortNames: ['Assert']),
        );
    }

    /**
     * Docblock PROSE names no class: a description that starts "Deprecated, use …" once kept
     * `#[\Deprecated]` fully qualified in that one file while every other file imported it. Only a type
     * position (`@param`, `@var`, `{@see}`, …) can mean a class, and only it blocks an import.
     */
    public function testACapitalizedWordInDocblockProseDoesNotBlockAnImport(): void
    {
        $source = <<<'PHP'
            <?php

            namespace App;

            final class Probe
            {
                /**
                 * Deprecated, use other. A Closure or a DateTimeImmutable is no class mention in prose.
                 *
                 * @deprecated
                 */
                #[\Deprecated]
                public function getOld(\Closure $callback): \DateTimeImmutable
                {
                    return $callback();
                }
            }

            PHP;

        $result = QualifiedNameImports::apply($source);

        $this->assertStringContainsString("use Closure;\nuse DateTimeImmutable;\nuse Deprecated;\n", $result);
        $this->assertStringContainsString("    #[Deprecated]\n", $result);
        $this->assertStringContainsString('public function getOld(Closure $callback): DateTimeImmutable', $result);
        $this->assertSame($result, QualifiedNameImports::apply($result), 'a second pass changes nothing');
    }

    /**
     * Every docblock TYPE position still claims its name, so the colliding library class is aliased.
     */
    public function testADocblockTypePositionStillBlocksAnImport(): void
    {
        $source = <<<'PHP'
            <?php

            namespace App;

            /**
             * @phpstan-type ProbePayload array{shade: Shade, 'Tone': string}
             * @phpstan-import-type TintPayload from Tint
             * @template TItem of Hue
             * @extends Base<Gloss>
             */
            final class Probe
            {
                /**
                 * Reads it as {@see Matte::read()} does, see also {@link Satin}.
                 *
                 * @param Foo|null $foo
                 * @param array<string, list<Bar>> $bars
                 * @param array{
                 *     left: Left,
                 *     right?: Right,
                 * } $sides
                 * @return Baz&Qux
                 * @throws Oops when it fails
                 * @var Corge
                 * @property Grault $grault
                 * @method Garply waldo(Fred $fred) Plugh in prose
                 * @phpstan-return Xyzzy
                 * @see Thud::run()
                 */
                public function check(
                    \Vendor\Foo $a, \Vendor\Bar $b, \Vendor\Baz $c, \Vendor\Qux $d, \Vendor\Oops $e,
                    \Vendor\Corge $f, \Vendor\Grault $g, \Vendor\Garply $h, \Vendor\Fred $i, \Vendor\Xyzzy $j,
                    \Vendor\Thud $k, \Vendor\Left $l, \Vendor\Right $m, \Vendor\Shade $n, \Vendor\Tint $o,
                    \Vendor\TintPayload $p, \Vendor\Hue $q, \Vendor\Gloss $r, \Vendor\Matte $s, \Vendor\Satin $t,
                    \Vendor\TItem $u, \Vendor\ProbePayload $v, \Vendor\Plugh $w, \Vendor\Tone $x,
                ): void {
                }
            }

            PHP;

        $result = QualifiedNameImports::apply($source);

        foreach (['Foo', 'Bar', 'Baz', 'Qux', 'Oops', 'Corge', 'Grault', 'Garply', 'Fred', 'Xyzzy', 'Thud', 'Left', 'Right', 'Shade', 'Tint', 'TintPayload', 'Hue', 'Gloss', 'Matte', 'Satin', 'TItem', 'ProbePayload'] as $name) {
            $this->assertStringContainsString(sprintf("use Vendor\\%s as Vendor%s;\n", $name, $name), $result, $name . ' sits in a type position');
        }
        // Prose after a signature and an array-shape key are no type positions.
        $this->assertStringContainsString("use Vendor\\Plugh;\n", $result);
        $this->assertStringContainsString("use Vendor\\Tone;\n", $result);
    }
}
