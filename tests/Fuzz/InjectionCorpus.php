<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Fuzz;

use Closure;

/**
 * The hostile documents of {@see InjectionFuzzTest}: one ordinary document, every place in it where
 * document text reaches generated code, and the payloads put there one at a time.
 *
 * Every payload carries the marker `PWNED`: a call `PWNED()`, a tag `@var PWNED`, an identifier. Generated
 * code that runs the marker, declares it, or reads it as a docblock tag is an injection; the marker as
 * plain data in a literal or a comment is not.
 */
final class InjectionCorpus
{
    public const string MARKER = 'PWNED';

    /**
     * Text that escapes a literal, a comment or a docblock line, and text a renderer or a framework reads
     * as syntax of its own.
     *
     * @return array<string, string>
     */
    public static function payloads(): array
    {
        return [
            'single quote' => "x'.PWNED().'",
            'escaped quote' => "x\\'.PWNED().'",
            'trailing backslash' => 'x\\',
            'double quote' => 'x".PWNED()."',
            'interpolation' => 'x{${PWNED()}}$PWNED',
            'comment end' => 'x*/ PWNED(); /*',
            'php tags' => 'x?><?php PWNED(); ?>',
            'line feed' => "x\nPWNED();\n//",
            'carriage return' => "x\rPWNED();\r//",
            'line separator tag' => "x\u{2028}@var PWNED\u{2029}",
            'docblock tags' => "x\n * @var PWNED\n * @method PWNED()",
            'attribute' => "x\n#[PWNED]\n",
            'heredoc end' => "x\nEOT;\nPWNED();\n",
            'nul' => "x\0PWNED()",
            'twig' => 'x{{ PWNED() }}{% PWNED %}',
            'backtick' => 'x`PWNED`',
            'regex modifier' => 'x/e PWNED() /',
            'hash comment' => 'x # ?> PWNED();',
            'bom and bidi' => "\u{FEFF}x\u{202E}PWNED",
            'long' => str_repeat('A', 300) . "'.PWNED().'",
            'namespace' => 'x\PWNED\y',
            'variable' => '$PWNED',
            'statement' => 'x;PWNED();',
            'call' => 'x()PWNED()',
            'dot path' => 'a.b',
            'wildcard' => '*',
            'dot wildcard' => 'a.*',
            'digit' => '0',
            'empty' => '',
            'traversal' => '../../../../tmp/PWNEDtrav',
            'windows traversal' => '..\..\PWNEDwin',
            'absolute path' => '/tmp/PWNEDabs',
            'device name' => 'CON',
            'keyword' => 'class',
            'magic method' => '__construct',
            'rule pipe' => 'a|required',
            'rule colon' => 'a:b,c',
            'brackets' => 'a[b]',
            'trait name' => 'OpenApiSymfonyValidation',
            'this' => '$this',
        ];
    }

    /**
     * Each place in the document, as a change of the base document that puts the payload there.
     *
     * @return array<string, Closure(array<string, mixed>, string): array<string, mixed>>
     */
    public static function locations(): array
    {
        $schemas = ['components', 'schemas'];
        $item = [...$schemas, 'Item'];
        $props = [...$item, 'properties'];
        $operation = ['paths', '/items/{id}', 'post'];
        $param = static fn(int $index): array => [...$operation, 'parameters', $index];
        // The payload at `$path` (`%payload%` in it is the payload itself), or `$fixed` there, or what
        // `$value` makes of the payload.
        $set = static fn(array $path, mixed $fixed = null, ?Closure $value = null): Closure => static fn(array $spec, string $payload): array => self::with(
            spec: $spec,
            path: array_map(static fn(string|int $key): string|int => $key === '%payload%' ? $payload : $key, $path),
            value: $value !== null ? $value($payload) : ($fixed ?? $payload),
        );

        return [
            'info title' => $set(['info', 'title']),
            'info description' => $set(['info', 'description']),
            'info version' => $set(['info', 'version']),
            'operationId' => $set([...$operation, 'operationId']),
            'operation summary' => $set([...$operation, 'summary']),
            'operation description' => $set([...$operation, 'description']),
            'tag' => $set([...$operation, 'tags', 0]),
            'server url' => $set(['servers', 0, 'url']),
            'path key' => static fn(array $spec, string $payload): array => self::renamePath($spec, '/items/{id}', '/items/' . $payload . '/{id}'),
            'schema name' => static fn(array $spec, string $payload): array => self::renameKey($spec, $schemas, 'Color', $payload),
            'schema title' => $set([...$item, 'title']),
            'schema description' => $set([...$item, 'description']),
            'schema $comment' => $set([...$item, '$comment']),
            'schema $id' => $set([...$item, '$id']),
            'property name' => $set([...$props, '%payload%', 'type'], 'string'),
            // A list of classes: laravel-data writes its wire name into `transform()` for hand-built stray items.
            'list-of-classes property name' => $set([...$props, '%payload%'], ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Cat']]),
            'required property name' => static fn(array $spec, string $payload): array => self::with(
                spec: self::with($spec, [...$props, $payload, 'type'], 'string'),
                path: [...$item, 'required', 1],
                value: $payload,
            ),
            'property description' => $set([...$props, 'name', 'description']),
            'property title' => $set([...$props, 'name', 'title']),
            'pattern' => $set([...$props, 'name', 'pattern']),
            'format' => $set([...$props, 'name', 'format']),
            'default' => $set([...$props, 'name', 'default']),
            'example' => $set([...$props, 'name', 'example']),
            'examples' => $set([...$props, 'name', 'examples', 0]),
            'contentMediaType' => $set([...$props, 'name', 'contentMediaType']),
            'contentEncoding' => $set([...$props, 'name', 'contentEncoding']),
            'const' => $set([...$props, 'c', 'const']),
            'enum member' => $set([...$props, 'kind', 'enum', 2]),
            'enum member and default' => static fn(array $spec, string $payload): array => self::with(
                spec: self::with($spec, [...$props, 'kind', 'enum', 2], $payload),
                path: [...$props, 'kind', 'default'],
                value: $payload,
            ),
            'enum component member' => $set([...$schemas, 'Color', 'enum', 2]),
            'enum description' => $set([...$schemas, 'Color', 'description']),
            'x-enum-varnames' => $set([...$schemas, 'Color', 'x-enum-varnames'], null, static fn(string $payload): array => [$payload, 'Green']),
            'x-enum-descriptions' => $set([...$schemas, 'Color', 'x-enum-descriptions'], null, static fn(string $payload): array => [$payload, 'Green']),
            'items pattern' => $set([...$props, 'tags', 'items', 'pattern']),
            'map value pattern' => $set([...$props, 'meta', 'additionalProperties', 'pattern']),
            'patternProperties key' => $set([...$props, 'meta', 'patternProperties', '%payload%', 'type'], 'string'),
            'propertyNames pattern' => $set([...$props, 'meta', 'propertyNames', 'pattern']),
            'dependentRequired' => $set([...$item, 'dependentRequired', 'name', 0]),
            'required unknown name' => $set([...$item, 'required', 1]),
            'default object key' => $set([...$props, 'meta', 'default', '%payload%'], null, static fn(string $payload): string => $payload),
            'default list item' => $set([...$props, 'tags', 'default', 0]),
            'const object' => $set([...$props, 'c', 'const'], null, static fn(string $payload): array => [$payload => [$payload]]),
            'enum of objects' => $set([...$props, 'objects'], null, static fn(string $payload): array => ['enum' => [[$payload => 1], [1, $payload]]]),
            'discriminator propertyName' => static function (array $spec, string $payload) use ($schemas): array {
                $spec = self::with($spec, [...$schemas, 'Pet', 'discriminator', 'propertyName'], $payload);
                foreach (['Cat', 'Dog'] as $member) {
                    $spec = self::with($spec, [...$schemas, $member, 'required'], [$payload]);
                    $spec = self::with($spec, [...$schemas, $member, 'properties', $payload], ['type' => 'string']);
                }

                return $spec;
            },
            'discriminator mapping key' => $set([...$schemas, 'Pet', 'discriminator', 'mapping'], null, static fn(string $payload): array => [
                $payload => '#/components/schemas/Cat',
                'dog' => '#/components/schemas/Dog',
            ]),
            'query parameter name' => $set([...$param(1), 'name']),
            'header parameter name' => $set([...$param(3), 'name']),
            'cookie parameter name' => $set([...$param(4), 'name']),
            'path parameter name' => static fn(array $spec, string $payload): array => self::renamePath(
                spec: self::with($spec, [...$param(0), 'name'], $payload),
                old: '/items/{id}',
                new: '/items/{' . $payload . '}',
            ),
            'parameter description' => $set([...$param(1), 'description']),
            'parameter example' => $set([...$param(1), 'example']),
            'parameter default' => $set([...$param(1), 'schema', 'default']),
            'parameter pattern' => $set([...$param(1), 'schema', 'pattern']),
            'parameter style' => $set([...$param(5), 'style']),
            'deepObject key' => $set([...$param(2), 'schema', 'properties', '%payload%', 'type'], 'string'),
            'cookie enum member' => $set([...$param(4), 'schema', 'enum'], null, static fn(string $payload): array => [$payload, 'b']),
            'media type' => $set([...$operation, 'requestBody', 'content'], null, static fn(string $payload): array => [
                'application/' . $payload => ['schema' => ['$ref' => '#/components/schemas/Item']],
            ]),
            'structured suffix media type' => $set([...$operation, 'requestBody', 'content'], null, static fn(string $payload): array => [
                'application/' . $payload . '+json' => ['schema' => ['$ref' => '#/components/schemas/Item']],
            ]),
            'form encoding contentType' => $set([...$operation, 'requestBody', 'content'], null, static fn(string $payload): array => [
                'application/x-www-form-urlencoded' => [
                    'schema' => ['$ref' => '#/components/schemas/Item'],
                    'encoding' => ['name' => ['contentType' => $payload, 'style' => 'form']],
                ],
            ]),
            'response header name' => $set([...$operation, 'responses', '200', 'headers'], null, static fn(string $payload): array => [
                $payload => ['schema' => ['type' => 'string']],
            ]),
            'response code' => static fn(array $spec, string $payload) => self::with($spec, [...$operation, 'responses', $payload], self::get($spec, [...$operation, 'responses', '200'])),
            'response description' => $set([...$operation, 'responses', '200', 'description']),
            'reference fragment' => $set([...$props, 'pet'], null, static fn(string $payload): array => ['$ref' => '#/components/schemas/' . rawurlencode($payload)]),
            'inline object title' => $set([...$props, 'inline'], null, static fn(string $payload): array => [
                'type' => 'object',
                'title' => $payload,
                'properties' => ['z' => ['type' => 'string']],
            ]),
            'unknown extension' => $set([...$props, 'name', 'x-php-type']),
            'type' => $set([...$props, 'name', 'type']),
            'type list member' => $set([...$props, 'name', 'type'], null, static fn(string $payload): array => ['string', $payload]),
            'minimum as text' => $set([...$props, 'num', 'minimum']),
            'multipleOf as text' => $set([...$props, 'num', 'multipleOf']),
            'maxLength as text' => $set([...$props, 'name', 'maxLength']),
        ];
    }

    /**
     * An ordinary document that reaches every kind of generated code: a body, a response, parameters of
     * every location and style, an enum, a map, a list, a date, a discriminated union, a deprecated field.
     *
     * @return array<string, mixed>
     */
    public static function baseDocument(): array
    {
        $item = ['$ref' => '#/components/schemas/Item'];

        return [
            'openapi' => '3.1.0',
            'info' => ['title' => 'Items', 'version' => '1', 'description' => 'd'],
            'paths' => ['/items/{id}' => ['post' => [
                'operationId' => 'createItem',
                'summary' => 's',
                'description' => 'd',
                'parameters' => [
                    ['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']],
                    ['name' => 'q', 'in' => 'query', 'schema' => ['type' => 'string']],
                    ['name' => 'filter', 'in' => 'query', 'style' => 'deepObject', 'explode' => true, 'schema' => ['type' => 'object', 'properties' => ['a' => ['type' => 'string']]]],
                    ['name' => 'X-Trace', 'in' => 'header', 'schema' => ['type' => 'string']],
                    ['name' => 'session', 'in' => 'cookie', 'schema' => ['type' => 'string']],
                    ['name' => 'sizes', 'in' => 'query', 'style' => 'pipeDelimited', 'schema' => ['type' => 'array', 'items' => ['type' => 'integer']]],
                ],
                'requestBody' => ['required' => true, 'content' => ['application/json' => ['schema' => $item]]],
                'responses' => ['200' => [
                    'description' => 'ok',
                    'headers' => ['X-Rate' => ['schema' => ['type' => 'string']]],
                    'content' => ['application/json' => ['schema' => $item]],
                ]],
            ]]],
            'components' => ['schemas' => [
                'Item' => [
                    'type' => 'object',
                    'title' => 't',
                    'description' => 'd',
                    'required' => ['name'],
                    'properties' => [
                        'name' => ['type' => 'string', 'description' => 'd', 'pattern' => '^a', 'format' => 'hostname', 'default' => 'a', 'example' => 'ae', 'maxLength' => 10],
                        'kind' => ['type' => 'string', 'enum' => ['a', 'b']],
                        'num' => ['type' => 'integer', 'enum' => [1, 2]],
                        'c' => ['const' => 'k'],
                        'meta' => ['type' => 'object', 'additionalProperties' => ['type' => 'string']],
                        'tags' => ['type' => 'array', 'items' => ['type' => 'string', 'pattern' => '^t']],
                        'when' => ['type' => 'string', 'format' => 'date-time'],
                        'pet' => ['$ref' => '#/components/schemas/Pet'],
                        'old' => ['type' => 'string', 'deprecated' => true],
                    ],
                ],
                'Pet' => [
                    'oneOf' => [['$ref' => '#/components/schemas/Cat'], ['$ref' => '#/components/schemas/Dog']],
                    'discriminator' => ['propertyName' => 'petType', 'mapping' => ['cat' => '#/components/schemas/Cat', 'dog' => '#/components/schemas/Dog']],
                ],
                'Cat' => ['type' => 'object', 'required' => ['petType'], 'properties' => ['petType' => ['type' => 'string'], 'lives' => ['type' => 'integer']]],
                'Dog' => ['type' => 'object', 'required' => ['petType'], 'properties' => ['petType' => ['type' => 'string'], 'good' => ['type' => 'boolean']]],
                'Color' => ['type' => 'string', 'enum' => ['red', 'green'], 'description' => 'c'],
            ]],
        ];
    }

    /**
     * `$spec` with the value at `$path` replaced; `%payload%` in the path stands for the payload.
     *
     * @param array<string, mixed> $spec
     * @param list<string|int> $path
     * @return array<string, mixed>
     */
    private static function with(array $spec, array $path, mixed $value): array
    {
        $node = &$spec;
        foreach ($path as $key) {
            if (!is_array($node)) {
                $node = [];
            }
            $node = &$node[$key];
        }
        $node = $value;

        return $spec;
    }

    /**
     * @param array<string, mixed> $spec
     * @param list<string|int> $path
     */
    private static function get(array $spec, array $path): mixed
    {
        $node = $spec;
        foreach ($path as $key) {
            $node = is_array($node) ? ($node[$key] ?? null) : null;
        }

        return $node;
    }

    /**
     * @param array<string, mixed> $spec
     * @param list<string|int> $parent
     * @return array<string, mixed>
     */
    private static function renameKey(array $spec, array $parent, string $old, string $new): array
    {
        $renamed = [];
        foreach ((array)self::get($spec, $parent) as $key => $value) {
            $renamed[$key === $old ? $new : $key] = $value;
        }

        return self::with($spec, $parent, $renamed);
    }

    /**
     * @param array<string, mixed> $spec
     * @return array<string, mixed>
     */
    private static function renamePath(array $spec, string $old, string $new): array
    {
        return self::renameKey($spec, ['paths'], $old, $new);
    }
}
