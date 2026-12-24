<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Yii3;

use PHPUnit\Framework\TestCase;

/**
 * The fold a `$ref` union branch points at names its holder beside every marker inside it
 * (`x-openapi-fold-of`, 5.4.0) — at schema positions only. A `const` or an `enum` whose value happens to hold
 * a `x-openapi-recurse` key is data: the holder's name was written into it, and the body that sent exactly
 * that value was refused, the class's name quoted in the message.
 */
final class Yii3FoldMarkerDataTest extends TestCase
{
    use GeneratesYii3Input;

    public function testAMarkerKeyInsideDataIsLeftAsTheDocumentWroteIt(): void
    {
        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];
        $namespace = $this->generate([
            'Cat' => ['type' => 'object', 'required' => ['meow'], 'properties' => [
                'meow' => ['type' => 'string', 'minLength' => 2],
                'tag' => ['const' => ['x-openapi-recurse' => 'Cat', 'k' => 1]],
                'pick' => ['enum' => [['x-openapi-recurse' => 'Dog'], 'z']],
                'note' => ['type' => 'string', 'x-hint' => ['x-openapi-recurse' => 'Cat']],
                // Large enough for the class to hold its fold (`ConstraintExtractor::FOLD_HELD_FROM_BYTES`).
                'colour' => ['type' => 'string', 'enum' => ['amber', 'slate', 'teal']],
                'nickname' => ['type' => 'string', 'maxLength' => 12, 'pattern' => '^[a-z]+$'],
            ]],
            'Dog' => ['type' => 'object', 'required' => ['bark'], 'properties' => ['bark' => ['type' => 'integer', 'minimum' => 3]]],
            'Probe' => ['type' => 'object', 'properties' => ['pet' => ['oneOf' => [$ref('Cat'), $ref('Dog')]]]],
        ]);
        $cat = (string)file_get_contents($this->outputDirectory . '/' . $namespace . '/Cat.php');
        $this->assertStringNotContainsString('x-openapi-fold-of', $cat, 'the data got a holder written into it');
        $this->assertStringContainsString('x-openapi-fold-of', (string)file_get_contents($this->outputDirectory . '/' . $namespace . '/Probe.php'));

        $container = new Yii3Container();
        $judged = fn(array $pet): array => $this->messages($container->validate($container->hydrate($namespace . '\Probe', ['pet' => $pet])));

        $this->assertSame([], $judged(['meow' => 'ab', 'tag' => ['x-openapi-recurse' => 'Cat', 'k' => 1]]));
        $this->assertSame([], $judged(['meow' => 'ab', 'pick' => ['x-openapi-recurse' => 'Dog']]));
        $this->assertSame([], $judged(['meow' => 'ab', 'pick' => 'z']));
        $this->assertNotSame([], $judged(['meow' => 'ab', 'tag' => ['x-openapi-recurse' => 'Cat', 'k' => 2]]));
        $this->assertNotSame([], $judged(['meow' => 'ab', 'pick' => 'y']));
        $this->assertNotSame([], $judged(['meow' => 'a']));
        $this->assertSame([], $judged(['bark' => 3]));
        $this->assertStringNotContainsString($namespace, implode(' ', $judged(['meow' => 'ab', 'tag' => ['k' => 1]])));
    }
}
