<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Cli;

use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Tests\Fuzz\SoakHarness;
use OpenapiPhpDtoGenerator\Tests\GenerationMode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

/**
 * A keyword of the wrong kind, and a `$ref` that names no schema, are refused before anything is read, with
 * the pointer of the value — in every mode, never as a PHP error. Up to 5.4 `$ref: 123` ended the run in a
 * `TypeError`, `allOf: [1]` in another, and the rest was read past: `oneOf: "x"` and `required: "a"` generated
 * a property checked by nothing, `$ref: "#/info"` a class of the document's metadata, `$ref: "#"` and a
 * reference into another file of a document given as an array a `mixed` property, and
 * `#/components/schemas/Gear%20` or `…/Gear/` the class `Gear`.
 */
final class MalformedKeywordDocumentTest extends TestCase
{
    private string $root = '';

    protected function setUp(): void
    {
        $this->root = (string)realpath(sys_get_temp_dir()) . '/opg-malformed-' . bin2hex(random_bytes(8));
        mkdir($this->root . '/out', 0o755, true);
    }

    protected function tearDown(): void
    {
        SoakHarness::deleteRecursively($this->root);
    }

    /**
     * @param array<string, mixed> $schema
     */
    #[DataProvider('malformedSchemas')]
    public function testAKeywordOfTheWrongKindIsRefusedWithItsPointer(array $schema, string $message): void
    {
        foreach (GenerationMode::cases() as $mode) {
            foreach (self::placements($schema) as $placement => $schemas) {
                $refusal = $this->refusalOf(schemas: $schemas, mode: $mode);
                $this->assertInstanceOf(RuntimeException::class, $refusal, sprintf('%s, %s: %s', $mode->value, $placement, $refusal === null ? 'generated' : get_class($refusal) . ' ' . $refusal->getMessage()));
                $this->assertStringContainsString($message, $refusal->getMessage(), $mode->value . ', ' . $placement);
            }
        }
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function malformedSchemas(): iterable
    {
        yield '$ref a number' => [['$ref' => 123], '"$ref" at #/components/schemas/W'];
        yield '$ref a list' => [['$ref' => ['a']], 'it must be a non-empty reference string'];
        yield '$ref empty' => [['$ref' => ''], 'it must be a non-empty reference string'];
        yield '$ref the document' => [['$ref' => '#'], 'is "#", the whole OpenAPI document, not a schema'];
        yield '$ref the info object' => [['$ref' => '#/info'], 'which is no schema of this document'];
        yield '$ref the paths object' => [['$ref' => '#/paths'], 'which is no schema of this document'];
        yield '$ref an encoded name' => [['$ref' => '#/components/schemas/Gear%20'], 'nothing in this document is at that pointer'];
        yield '$ref a trailing slash' => [['$ref' => '#/components/schemas/Gear/'], 'nothing in this document is at that pointer'];
        yield '$ref another file of an array' => [['$ref' => 'other.yaml#/components/schemas/Gear'], 'no file to resolve it against'];
        yield 'allOf of a number' => [['allOf' => [1]], '"allOf" at #/components/schemas/W'];
        yield 'allOf a map' => [['allOf' => ['k' => []]], 'it must be a list of schemas'];
        yield 'oneOf a string' => [['oneOf' => 'x'], 'it must be a list of schemas'];
        yield 'items a string' => [['type' => 'array', 'items' => 'x'], '"items" at #/components/schemas/W'];
        yield 'properties a string' => [['type' => 'object', 'properties' => 'x'], 'it must be a map of schemas'];
        yield 'a property a number' => [['type' => 'object', 'properties' => ['a' => 1]], 'it must be a boolean or a schema'];
        yield 'required a string' => [['type' => 'object', 'required' => 'a'], 'it must be a list of property names'];
        yield 'type a number' => [['type' => 1], 'which is not a JSON Schema type'];
        yield 'type unknown' => [['type' => 'file'], 'which is not a JSON Schema type'];
        yield 'type an empty list' => [['type' => []], 'is an empty list of types'];
        yield 'not a string' => [['not' => 'x'], '"not" at #/components/schemas/W'];
        yield 'discriminator a number' => [['oneOf' => [['$ref' => '#/components/schemas/Gear']], 'discriminator' => 7], 'it must be an object'];
        yield 'discriminator mapping to a number' => [['oneOf' => [['$ref' => '#/components/schemas/Gear']], 'discriminator' => ['propertyName' => 'g', 'mapping' => ['a' => 1]]], 'must be a schema $ref string'];
        yield 'discriminator mapping to the info object' => [['oneOf' => [['$ref' => '#/components/schemas/Gear']], 'discriminator' => ['propertyName' => 'g', 'mapping' => ['a' => '#/info']]], 'which is no schema of this document'];
        yield 'nullable a string' => [['type' => 'string', 'nullable' => 'yes'], 'not a boolean'];
        yield 'format a number' => [['type' => 'string', 'format' => 1], 'not a string'];
        yield 'dependentRequired of a name' => [['type' => 'object', 'dependentRequired' => ['a' => 'b']], 'it must map names to lists of names'];
    }

    /**
     * A Reference Object — a parameter, a body, a response — whose `$ref` is no reference string, or names no
     * component: the operation generated without it.
     */
    public function testAReferenceObjectOfTheWrongKindIsRefused(): void
    {
        $operations = [
            'parameter' => ['parameters' => [['$ref' => 123]]],
            'request body' => ['requestBody' => ['$ref' => ['a']]],
            'response' => ['responses' => ['200' => ['$ref' => '#/info']]],
        ];
        foreach ($operations as $name => $operation) {
            $refusal = $this->refusalOf(
                schemas: ['Gear' => self::GEAR],
                mode: GenerationMode::Runtime,
                paths: ['/api/test/widgets' => ['post' => $operation + ['responses' => ['200' => ['description' => 'ok']]]]],
            );
            $this->assertInstanceOf(RuntimeException::class, $refusal, $name);
            $this->assertStringContainsString('"$ref" at #/paths/~1api~1test~1widgets/post/', $refusal->getMessage(), $name);
        }
        $refusal = $this->refusalOf(schemas: ['Gear' => self::GEAR], mode: GenerationMode::Runtime, paths: ['/api/test/widgets' => ['$ref' => 123]]);
        $this->assertInstanceOf(RuntimeException::class, $refusal, 'path item');
        $this->assertStringContainsString('"$ref" at #/paths/~1api~1test~1widgets/$ref is 123', $refusal->getMessage());
    }

    /**
     * A pointer into another file must end at a schema there too, and one below a component of that file is
     * lifted into a class of its own: read past, it was typed `mixed`.
     */
    public function testAPointerIntoAnotherFileEndsAtASchema(): void
    {
        file_put_contents($this->root . '/shapes.json', (string)json_encode([
            'openapi' => '3.1.0',
            'info' => ['title' => 'shapes', 'version' => '1'],
            'paths' => [],
            'components' => ['schemas' => ['Gear' => ['type' => 'object', 'properties' => [
                'g' => ['type' => 'string'],
                'cog' => ['type' => 'object', 'required' => ['z'], 'properties' => ['z' => ['type' => 'integer']]],
            ]]]],
        ]));
        foreach (['shapes.json#/info', 'shapes.json#/components/schemas/Gear/', 'shapes.json#/components/schemas/Gear/properties/zz'] as $ref) {
            $refusal = $this->refusalOfFile(ref: $ref);
            $this->assertInstanceOf(RuntimeException::class, $refusal, $ref);
            $this->assertStringContainsString('Unresolvable reference "' . $ref . '"', $refusal->getMessage(), $ref);
        }

        $this->assertNull($this->refusalOfFile(ref: 'shapes.json#/components/schemas/Gear/properties/cog'));
        $source = (string)file_get_contents($this->root . '/out/Widget.php');
        $this->assertStringContainsString('public function getA(): ?Cog', $source);
    }

    private const array GEAR = ['type' => 'object', 'properties' => ['g' => ['type' => 'string']]];

    /**
     * A `type` that is no type name is named for what it is: `type: {}` was "an empty list of types" (an empty
     * object reads as the empty array PHP makes of it), and `type: [[]]` "declares type array, which is not a
     * JSON Schema type. Allowed: …, array, …" — the PHP type of the member read as the JSON one.
     */
    public function testATypeThatIsNoTypeNameIsNamedForWhatItIs(): void
    {
        $cases = [
            'type: {}' => ['"type": {}', 'declares type {}, an object, which is not a JSON Schema type'],
            'type: {"a": 1}' => ['"type": {"a": 1}', 'declares type {"a":1}, an object, which is not a JSON Schema type'],
            'type: [[]]' => ['"type": [[]]', 'declares type [], a list, which is not a JSON Schema type'],
            'type: [{}]' => ['"type": [{}]', 'declares type {}, an object, which is not a JSON Schema type'],
            'type: ["string", true]' => ['"type": ["string", true]', 'declares type true, a boolean, which is not a JSON Schema type'],
            'type: []' => ['"type": []', 'is an empty list of types'],
        ];
        foreach ($cases as $case => [$type, $message]) {
            SoakHarness::deleteRecursively($this->root . '/out');
            mkdir($this->root . '/out', 0o755, true);
            file_put_contents(
                $this->root . '/spec.json',
                '{"openapi": "3.1.0", "info": {"title": "t", "version": "1"}, "paths": {}, "components": {"schemas": {"Widget": {"type": "object", "properties": {"a": {' . $type . '}}}}}}',
            );
            try {
                (new GenerateDtoCommand())->generateFromFile($this->root . '/spec.json', $this->root . '/out', 'Malformed\Type');
                $this->fail($case . ': generated');
            } catch (RuntimeException $refusal) {
                $this->assertStringContainsString($message, $refusal->getMessage(), $case);
                if ($type !== '"type": []') {
                    $this->assertStringNotContainsString('empty list', $refusal->getMessage(), $case);
                }
            }
        }
    }

    /**
     * The schema as a component, a property, a list item and a map value.
     *
     * @param array<string, mixed> $schema
     * @return array<string, array<string, mixed>>
     */
    private static function placements(array $schema): array
    {
        return [
            'component' => ['Gear' => self::GEAR, 'W' => $schema],
            'property' => ['Gear' => self::GEAR, 'W' => ['type' => 'object', 'properties' => ['a' => $schema]]],
            'item' => ['Gear' => self::GEAR, 'W' => ['type' => 'object', 'properties' => ['a' => ['type' => 'array', 'items' => $schema]]]],
            'map value' => ['Gear' => self::GEAR, 'W' => ['type' => 'object', 'additionalProperties' => $schema]],
        ];
    }

    /**
     * @param array<string, mixed> $schemas
     * @param array<string, mixed> $paths
     */
    private function refusalOf(array $schemas, GenerationMode $mode, array $paths = []): ?Throwable
    {
        SoakHarness::deleteRecursively($this->root . '/out');
        mkdir($this->root . '/out', 0o755, true);
        try {
            (new GenerateDtoCommand())->generateFromArray(
                openApi: ['openapi' => '3.1.0', 'info' => ['title' => 't', 'version' => '1'], 'paths' => $paths, 'components' => ['schemas' => $schemas]],
                outputDirectory: $this->root . '/out',
                namespace: 'Malformed\Probe',
                mode: $mode->value,
            );
        } catch (Throwable $refusal) {
            return $refusal;
        }

        return null;
    }

    private function refusalOfFile(string $ref): ?Throwable
    {
        SoakHarness::deleteRecursively($this->root . '/out');
        mkdir($this->root . '/out', 0o755, true);
        file_put_contents($this->root . '/spec.json', (string)json_encode([
            'openapi' => '3.1.0',
            'info' => ['title' => 't', 'version' => '1'],
            'paths' => [],
            'components' => ['schemas' => ['Widget' => ['type' => 'object', 'properties' => ['a' => ['$ref' => $ref]]]]],
        ]));
        try {
            (new GenerateDtoCommand())->generateFromFile($this->root . '/spec.json', $this->root . '/out', 'Malformed\File');
        } catch (Throwable $refusal) {
            return $refusal;
        }

        return null;
    }
}
