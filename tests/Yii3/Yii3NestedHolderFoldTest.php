<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Yii3;

use PHPUnit\Framework\TestCase;

/**
 * A class that holds its fold (`x-openapi-fold-of`, 5.4.0) points at the folds the classes below it hold, and
 * does not write them out again. Written out, every fold carried the tree below it as far as the inlining
 * budget reached: every ancestor repeated its descendants, and a deep document came to a third more bytes than
 * 5.3.15.
 */
final class Yii3NestedHolderFoldTest extends TestCase
{
    use GeneratesYii3Input;

    /**
     * The first ring of a long chain is as large as one near its end: what each holds is its own rings, and
     * the next one's by name. Written out, the first ring carried every ring below it up to the inlining
     * budget, half as large again as the ring that has only two below it.
     */
    public function testAHeldFoldNamesTheNestedHolderInsteadOfRepeatingIt(): void
    {
        $namespace = $this->generate(self::chain(length: 16));
        $directory = $this->outputDirectory . '/' . $namespace;
        $first = (string)file_get_contents($directory . '/Ringa.php');
        $nearTheEnd = (string)file_get_contents($directory . '/Ringn.php');

        $this->assertLessThan(1.1 * strlen($nearTheEnd), strlen($first), sprintf('Ringa: %d bytes, Ringn: %d bytes', strlen($first), strlen($nearTheEnd)));
        $this->assertStringContainsString("'x-openapi-recurse' => 'Ringb'", $first);
        $this->assertStringContainsString("'x-openapi-fold-of' => '" . $namespace . "\\\\Ringb'", $first);
        $this->assertStringNotContainsString('shadeOfRingc', $first, 'the fold of Ringa repeats what Ringb holds');
    }

    public function testAUnionBranchJudgesThroughTheNestedHolders(): void
    {
        $namespace = $this->generate(self::chain(length: 6));
        $container = new Yii3Container();
        $judged = fn(array $pet): array => $this->messages($container->validate($container->hydrate($namespace . '\Probe', ['pet' => $pet])));

        $this->assertSame([], $judged(self::ring(index: 0, length: 6, deepest: ['label' => 'calm'])));
        $this->assertSame([], $judged(['bark' => 4]));
        $this->assertSame(
            ['pet.next.next.next.next.next.label' => 'field "pet".next.next.next.next.next.label must match pattern ^[a-z]+$.'],
            array_filter(
                $judged(self::ring(index: 0, length: 6, deepest: ['label' => 'LOUD'])),
                static fn(string $path): bool => $path !== 'pet.bark',
                ARRAY_FILTER_USE_KEY,
            ),
        );
        $this->assertArrayHasKey('pet.next.next.next.next.next.weight', $judged(self::ring(index: 0, length: 6, deepest: ['label' => 'calm', 'weight' => 5000])));
    }

    /**
     * Rings `Ringa`, `Ringb`, … each naming the next, every one large enough to hold its fold, and a `oneOf`
     * whose branch names the first.
     *
     * @return array<string, mixed>
     */
    private static function chain(int $length): array
    {
        $schemas = [
            'Dog' => ['type' => 'object', 'required' => ['bark'], 'properties' => ['bark' => ['type' => 'integer', 'minimum' => 3]]],
            'Probe' => ['type' => 'object', 'properties' => ['pet' => ['oneOf' => [
                ['$ref' => '#/components/schemas/Ringa'],
                ['$ref' => '#/components/schemas/Dog'],
            ]]]],
        ];
        for ($index = 0; $index < $length; $index++) {
            $name = 'Ring' . chr(97 + $index);
            $properties = [
                'label' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 40, 'pattern' => '^[a-z]+$'],
                'weight' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 1000],
                'colour' => ['type' => 'string', 'enum' => ['amber', 'slate', 'teal']],
                'shadeOf' . $name => ['type' => 'number', 'minimum' => 0, 'maximum' => 1],
            ];
            if ($index + 1 < $length) {
                $properties['next'] = ['$ref' => '#/components/schemas/Ring' . chr(98 + $index)];
            }
            $schemas[$name] = ['type' => 'object', 'required' => ['label'], 'properties' => $properties];
        }

        return $schemas;
    }

    /**
     * @param array<string, mixed> $deepest what the last ring holds
     * @return array<string, mixed>
     */
    private static function ring(int $index, int $length, array $deepest): array
    {
        if ($index + 1 === $length) {
            return $deepest;
        }

        return ['label' => 'ring', 'colour' => 'teal', 'next' => self::ring(index: $index + 1, length: $length, deepest: $deepest)];
    }
}
