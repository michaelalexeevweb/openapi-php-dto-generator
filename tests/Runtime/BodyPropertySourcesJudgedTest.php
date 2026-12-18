<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Runtime;

use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Service\DtoDeserializer;
use OpenapiPhpDtoGenerator\Service\DtoNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpFoundation\Request;

/**
 * A body property is judged by its schema whatever the request carried it in. The documented source order
 * is path → body → query → files → form: a property the JSON body leaves out may arrive in the query string
 * or as a form field, and a request attribute (a path placeholder, a route parameter) outranks the body.
 * 5.3.12 and before judged the JSON body alone and then built such a value unasked — `maxLength`, `pattern`,
 * `maximum`, `format`, `maxItems`, a nested object's limits and its `additionalProperties: false` were all
 * skipped for it.
 */
final class BodyPropertySourcesJudgedTest extends TestCase
{
    private const string JSON = 'application/json';

    private const string FORM = 'application/x-www-form-urlencoded';

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/opg-sources-' . bin2hex(random_bytes(8));
        mkdir($this->root);
    }

    protected function tearDown(): void
    {
        $this->remove($this->root);
    }

    /**
     * @param array<string, mixed> $query
     * @param array<string, mixed> $form
     * @param array<string, mixed> $attributes
     */
    #[DataProvider('valuesBrokenOutsideTheBody')]
    public function testValueFromAnotherSourceIsJudgedByTheSchema(
        string $class,
        string $body,
        array $query,
        array $form,
        array $attributes,
        string $expected,
        string $contentType = self::JSON,
    ): void {
        $namespace = $this->generateWidgets();

        try {
            $dto = $this->deserialize(
                class: $namespace . '\\' . $class,
                contentType: $contentType,
                body: $body,
                query: $query,
                form: $form,
                attributes: $attributes,
            );
            $this->fail('Built unjudged: ' . (new DtoNormalizer())->toJson($dto));
        } catch (RuntimeException $refusal) {
            $this->assertStringContainsString($expected, $refusal->getMessage());
        }
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2: array<string, mixed>, 3: array<string, mixed>, 4: array<string, mixed>, 5: string, 6?: string}>
     */
    public static function valuesBrokenOutsideTheBody(): iterable
    {
        $body = '{"title":"t"}';
        $tooLong = 'param "slug" length must be at most 5 characters.';
        $tooMany = 'param "qty" must be less than or equal to 10.';

        // `WidgetMixed` is declared as JSON beside a form: the query and the form fields fill what the body lacks.
        yield 'json+form class, query: maxLength' => ['WidgetMixed', $body, ['slug' => 'toolong'], [], [], $tooLong];
        yield 'json+form class, query: pattern' => ['WidgetMixed', $body, ['slug' => 'AB'], [], [], 'param "slug" must match pattern'];
        yield 'json+form class, query: maximum' => ['WidgetMixed', $body, ['qty' => '999'], [], [], $tooMany];
        yield 'json+form class, query: format' => ['WidgetMixed', $body, ['mail' => 'nope'], [], [], 'param "mail" must match format email.'];
        yield 'json+form class, query: maxItems' => ['WidgetMixed', $body, ['tags' => ['a', 'b', 'c']], [], [], 'param "tags" must contain at most 2 items.'];
        yield 'json+form class, query: item maxLength' => ['WidgetMixed', $body, ['tags' => ['aaaaaaa']], [], [], 'length must be at most 3 characters.'];
        yield 'json+form class, query: nested limit' => ['WidgetMixed', $body, ['owner' => ['nick' => 'waytoolong']], [], [], 'param "owner".nick length must be at most 5 characters.'];
        yield 'json+form class, query: nested undeclared key' => ['WidgetMixed', $body, ['owner' => ['zz' => '1']], [], [], 'param "owner" has additional property "zz" which is not allowed.'];
        yield 'json+form class, query: enum' => ['WidgetMixed', $body, ['role' => 'admin'], [], [], 'param "role" must be one of: "guest", "member".'];
        yield 'json+form class, form fields beside a JSON body' => ['WidgetMixed', $body, [], ['slug' => 'toolong', 'qty' => '999'], [], $tooLong];
        yield 'json+form class, merge-patch body' => ['WidgetMixed', $body, ['slug' => 'toolong'], [], [], $tooLong, 'application/merge-patch+json'];
        yield 'json+form class, composed of allOf' => ['ComboMixed', $body, ['slug' => 'toolong'], [], [], $tooLong];

        // A request attribute outranks the body, for every class — the JSON-only one included.
        foreach (['Widget', 'WidgetJson', 'WidgetMixed'] as $class) {
            yield $class . ', attribute: maxLength' => [$class, $body, [], [], ['slug' => 'toolong'], $tooLong];
            yield $class . ', attribute over a valid body value' => [$class, '{"title":"t","slug":"ab"}', [], [], ['slug' => 'toolong'], $tooLong];
            yield $class . ', attribute: maximum' => [$class, $body, [], [], ['qty' => '999'], $tooMany];
            yield $class . ', attribute: nested limit' => [$class, $body, [], [], ['owner' => ['nick' => 'waytoolong']], 'param "owner".nick length must be at most 5 characters.'];
            // The body the attribute stands in for is still judged whole.
            yield $class . ', valid attribute over a broken body value' => [$class, '{"title":"t","slug":"toolong"}', [], [], ['slug' => 'ab'], $tooLong];
            yield $class . ', valid attribute beside a broken body value' => [$class, '{"title":"t","qty":999}', [], [], ['slug' => 'ab'], $tooMany];
            yield $class . ', valid attribute beside an undeclared body key' => [$class, '{"title":"t","zz":1}', [], [], ['slug' => 'ab'], 'additional property "zz"'];
        }
        yield 'allOf class, attribute' => ['Combo', $body, [], [], ['slug' => 'toolong'], $tooLong];
        yield 'subtype field, attribute' => ['Vehicle', '{"kind":"car"}', [], [], ['doors' => '99'], 'param "doors" must be less than or equal to 5.'];
        // The tag is read where the tag property is filled from: the subtype an attribute names is the one built
        // and judged. 5.3.12 and before picked it off the body and built a `Bike` holding `car`.
        yield 'subtype an attribute names over the body tag' => ['Vehicle', '{"kind":"bike","doors":99}', [], [], ['kind' => 'car'], 'param "doors" must be less than or equal to 5.'];
        yield 'subtype an attribute names, body judged as its own tag' => ['Vehicle', '{"kind":"car","doors":99}', [], [], ['kind' => 'bike'], 'param "doors" must be less than or equal to 5.'];
        yield 'subtype an attribute names, its field from the body' => ['Vehicle', '{"kind":"car","gears":99}', [], [], ['kind' => 'bike'], 'param "gears" must be less than or equal to 5.'];
        yield 'subtype the query names' => ['Vehicle', '{}', ['kind' => 'car', 'doors' => '99'], [], [], 'param "doors" must be less than or equal to 5.'];

        // A class no operation says more about reads the query as well; an empty optional value is no value,
        // and the body beside it is still judged.
        yield 'plain class, empty optional query value beside a broken body' => ['Widget', '{"title":"t","slug":"toolong"}', ['qty' => ''], [], [], $tooLong];
        yield 'plain class, composed of allOf, query' => ['Combo', $body, ['qty' => '999'], [], [], $tooMany];
    }

    /**
     * What the document allows is still read from where the request carries it.
     *
     * @param array<string, mixed> $query
     * @param array<string, mixed> $form
     * @param array<string, mixed> $attributes
     */
    #[DataProvider('valuesValidOutsideTheBody')]
    public function testValidValueFromAnotherSourceIsStillRead(
        string $class,
        string $body,
        array $query,
        array $form,
        array $attributes,
        string $expected,
        string $contentType = self::JSON,
    ): void {
        $namespace = $this->generateWidgets();

        $dto = $this->deserialize(
            class: $namespace . '\\' . $class,
            contentType: $contentType,
            body: $body,
            query: $query,
            form: $form,
            attributes: $attributes,
        );

        $this->assertJsonStringEqualsJsonString($expected, (new DtoNormalizer())->toJson($dto));
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2: array<string, mixed>, 3: array<string, mixed>, 4: array<string, mixed>, 5: string, 6?: string}>
     */
    public static function valuesValidOutsideTheBody(): iterable
    {
        $body = '{"title":"t"}';
        $filled = '{"title":"t","slug":"ab","qty":5}';

        foreach (['Widget', 'WidgetMixed'] as $class) {
            yield $class . ', query' => [$class, $body, ['slug' => 'ab', 'qty' => '5'], [], [], $filled];
            yield $class . ', form fields beside a JSON body' => [$class, $body, [], ['slug' => 'ab', 'qty' => '5'], [], $filled];
            yield $class . ', nested object in the query' => [$class, $body, ['owner' => ['nick' => 'ann', 'level' => '2']], [], [], '{"title":"t","owner":{"nick":"ann","level":2}}'];
            yield $class . ', form body beside the query' => [$class, 'title=t', ['slug' => 'ab'], ['title' => 't'], [], '{"title":"t","slug":"ab"}', self::FORM];
        }
        foreach (['Widget', 'WidgetJson', 'WidgetMixed'] as $class) {
            yield $class . ', attribute' => [$class, $body, [], [], ['slug' => 'ab', 'qty' => '5'], $filled];
            yield $class . ', attribute over the body' => [$class, '{"title":"t","slug":"zz"}', [], [], ['slug' => 'ab'], '{"title":"t","slug":"ab"}'];
            yield $class . ', required property in an attribute alone' => [$class, '{}', [], [], ['title' => 't'], $body];
            yield $class . ', attributes of the router' => [$class, $body, [], [], ['_route' => 'widgets', 'id' => '7'], $body];
            yield $class . ', query key no property reads' => [$class, '{"title":"t","slug":"ab"}', ['page' => '2'], [], [], '{"title":"t","slug":"ab"}'];
        }
        // A JSON-only class reads the JSON body and nothing else, as before: the query is no part of it.
        yield 'json-only class ignores the query' => ['WidgetJson', $body, ['slug' => 'toolong', 'qty' => '999'], [], [], $body];
        yield 'subtype field in an attribute' => ['Vehicle', '{"kind":"car"}', [], [], ['doors' => '4'], '{"kind":"car","doors":4}'];
        yield 'subtype tag in an attribute' => ['Vehicle', '{"doors":4}', [], [], ['kind' => 'car'], '{"kind":"car","doors":4}'];
        yield 'subtype tag in the query' => ['Vehicle', '{}', ['kind' => 'car', 'doors' => '4'], [], [], '{"kind":"car","doors":4}'];
        yield 'subtype an attribute names over the body tag' => ['Vehicle', '{"kind":"bike","gears":3}', [], [], ['kind' => 'car'], '{"kind":"car"}'];
        // A JSON string beside a query value is one value to a root `oneOf`: read as text as well, `"12"` matched
        // both the integer branch and the string one.
        foreach (['Paired', 'PairedMixed'] as $class) {
            yield $class . ', root oneOf, JSON string beside the query' => [$class, '{"title":"t","either":"12"}', ['slug' => 'ab'], [], [], '{"title":"t","slug":"ab","either":"12"}'];
            yield $class . ', root oneOf, JSON string beside an attribute' => [$class, '{"title":"t","either":"12"}', [], [], ['slug' => 'ab'], '{"title":"t","slug":"ab","either":"12"}'];
        }
    }

    /**
     * The ordinary request — everything in the JSON body — is answered in the same words as before.
     */
    public function testJsonBodyAloneKeepsItsMessages(): void
    {
        $namespace = $this->generateWidgets();
        $broken = '{"title":"t","slug":"TOO-LONG","qty":999,"role":"admin","owner":{"level":"2","zz":1}}';

        foreach (['Widget', 'WidgetJson', 'WidgetMixed'] as $class) {
            try {
                $this->deserialize(class: $namespace . '\\' . $class, contentType: self::JSON, body: $broken, query: ['page' => '2']);
                $this->fail($class);
            } catch (RuntimeException $refusal) {
                $this->assertSame(
                    expected: implode("\n", [
                        'param "slug" length must be at most 5 characters.',
                        'param "qty" must be less than or equal to 10.',
                        'param "role" must be one of: "guest", "member".',
                        'param "owner".level must be of type integer.',
                        'param "owner" has additional property "zz" which is not allowed.',
                    ]),
                    actual: $refusal->getMessage(),
                    message: $class,
                );
            }
        }
    }

    /**
     * A request that carries no JSON body is judged as an empty object is: 5.3.12 and before built it without
     * asking the schema, so `minProperties` and an `anyOf` of `required` names let an empty object through.
     */
    public function testRequestWithoutABodyIsJudgedAsAnEmptyObject(): void
    {
        $namespace = $this->generateWidgets();
        $class = $namespace . '\Either';

        foreach (['', self::FORM] as $contentType) {
            foreach ([[], ['count' => '']] as $query) {
                try {
                    $dto = $this->deserialize(class: $class, contentType: $contentType, body: '', query: $query);
                    $this->fail('Built unjudged: ' . (new DtoNormalizer())->toJson($dto));
                } catch (RuntimeException $refusal) {
                    $this->assertStringContainsString('Body must have at least 1 property.', $refusal->getMessage());
                    $this->assertStringContainsString('param "alpha" is required.', $refusal->getMessage());
                }
            }
        }

        $this->assertJsonStringEqualsJsonString(
            '{"alpha":"a"}',
            (new DtoNormalizer())->toJson($this->deserialize(class: $class, contentType: self::JSON, body: '{"alpha":"a"}')),
        );
        $this->assertJsonStringEqualsJsonString(
            '{"beta":"b","count":3}',
            (new DtoNormalizer())->toJson($this->deserialize(class: $class, contentType: '', body: '', query: ['beta' => 'b', 'count' => '3'])),
        );
    }

    /**
     * No refusal names the PHP class that reads the value: the class is the server's vocabulary (5.3.7).
     * 5.3.12 and before answered `param "role" expects enum <Namespace>\WidgetMixedRole, got "admin".`
     *
     * @param array<string, mixed> $query
     * @param array<string, mixed> $attributes
     */
    #[DataProvider('requestsRefusedWhileBuilding')]
    public function testRefusalNamesNoClass(string $class, string $body, array $query, array $attributes): void
    {
        $namespace = $this->generateWidgets();

        try {
            $this->deserialize(class: $namespace . '\\' . $class, contentType: self::JSON, body: $body, query: $query, attributes: $attributes);
            $this->fail('Must be refused.');
        } catch (RuntimeException $refusal) {
            $this->assertStringNotContainsString($namespace, $refusal->getMessage());
            $this->assertStringNotContainsString('Role', $refusal->getMessage());
            $this->assertStringNotContainsString('Owner', $refusal->getMessage());
        }
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2: array<string, mixed>, 3: array<string, mixed>}>
     */
    public static function requestsRefusedWhileBuilding(): iterable
    {
        foreach (['Widget', 'WidgetJson', 'WidgetMixed'] as $class) {
            yield $class . ', enum in the query' => [$class, '{"title":"t"}', ['role' => 'admin'], []];
            yield $class . ', enum in an attribute' => [$class, '{"title":"t"}', [], ['role' => 'admin']];
            yield $class . ', enum in the body' => [$class, '{"title":"t","role":"admin"}', [], []];
            yield $class . ', enum null beside an attribute' => [$class, '{"title":"t","role":null}', [], ['slug' => 'ab']];
            yield $class . ', object as text' => [$class, '{"title":"t"}', ['owner' => 'x'], ['owner' => 'x']];
            yield $class . ', object null beside an attribute' => [$class, '{"title":"t","owner":null}', [], ['slug' => 'ab']];
            yield $class . ', object as a number beside the query' => [$class, '{"title":"t","owner":5}', ['slug' => 'ab'], []];
        }
    }

    /**
     * A JSON body is judged as JSON whatever else the request carries. The candidate of 5.3.14 judged a body
     * beside a query value or an attribute only as text, where the JSON string `"12345"` read as the integer
     * 12345 and passed `type: [string, integer], maxLength: 3` — refused alone, accepted with `?slug=ab`.
     *
     * @param array<string, mixed> $query
     * @param array<string, mixed> $attributes
     */
    #[DataProvider('jsonStringsTheTextReadingTookForScalars')]
    public function testJsonBodyBesideAnotherSourceIsJudgedAsJson(string $class, string $body, array $query, array $attributes, string $expected): void
    {
        $namespace = $this->generateWidgets();

        try {
            $dto = $this->deserialize(class: $namespace . '\\' . $class, contentType: self::JSON, body: $body, query: $query, attributes: $attributes);
            $this->fail('Built unjudged: ' . (new DtoNormalizer())->toJson($dto));
        } catch (RuntimeException $refusal) {
            $this->assertSame($expected, $refusal->getMessage());
        }
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2: array<string, mixed>, 3: array<string, mixed>, 4: string}>
     */
    public static function jsonStringsTheTextReadingTookForScalars(): iterable
    {
        $shapes = [
            'type union with maxLength' => ['{"title":"t","either":"12345"}', 'param "either" length must be at most 3 characters.'],
            'oneOf of a short string and an integer' => ['{"title":"t","pick":"12345"}', 'param "pick" length must be at most 3 characters.'],
            'anyOf of a pattern and a number' => ['{"title":"t","code":"1e5"}', 'param "code" must match pattern ^[a-z]+$.'],
            'enum of a string and true' => ['{"title":"t","answer":"true"}', 'param "answer" must be one of: "yes", true.'],
            'map value' => ['{"title":"t","labels":{"x":"12345"}}', 'param "labels".x length must be at most 3 characters.'],
            'list item' => ['{"title":"t","picks":["12345"]}', 'param "picks".0 length must be at most 3 characters.'],
        ];
        $sources = [
            'alone' => [[], []],
            'beside the query' => [['slug' => 'ab'], []],
            'beside an attribute' => [[], ['slug' => 'ab']],
        ];
        foreach (['Loose', 'LooseJson', 'LooseMixed'] as $class) {
            foreach ($shapes as $shape => [$body, $expected]) {
                foreach ($sources as $source => [$query, $attributes]) {
                    yield $class . ', ' . $shape . ', ' . $source => [$class, $body, $query, $attributes, $expected];
                }
            }
        }
    }

    /**
     * A refusal of the body as a whole — a root `if`/`else`, `oneOf`, `not` — is the JSON reading's as well. The
     * candidate of 5.3.14 split the readings by property, and a root composition is below none: `"12345"` read
     * as the integer passed the `if` and skipped the `else`, which requires `note`, beside `?slug=ab`.
     */
    public function testRootCompositionJudgesTheJsonBodyAsJson(): void
    {
        $namespace = $this->generateWidgets();

        foreach (['Gated', 'GatedMixed'] as $class) {
            foreach ([[[], []], [['slug' => 'ab'], []], [[], ['slug' => 'ab']]] as [$query, $attributes]) {
                try {
                    $dto = $this->deserialize(class: $namespace . '\\' . $class, contentType: self::JSON, body: '{"title":"t","either":"12345"}', query: $query, attributes: $attributes);
                    $this->fail('Built unjudged: ' . (new DtoNormalizer())->toJson($dto));
                } catch (RuntimeException $refusal) {
                    $this->assertSame('param "note" is required.', $refusal->getMessage(), $class);
                }
            }
            // A value from the query is still read as text by the same schema: `?either=12345` is the integer.
            $dto = $this->deserialize(class: $namespace . '\\' . $class, contentType: self::JSON, body: '{"title":"t"}', query: ['either' => '12345']);
            $this->assertSame(12345, (new DtoNormalizer())->toArray($dto)['either'] ?? null, $class);
        }
    }

    /**
     * The other way round: a JSON string a number limit does not apply to is not read as a number because a
     * query value or an attribute came with it — `"999"` is a string to `type: [string, integer], maximum: 5`.
     */
    public function testJsonStringBesideAnotherSourceIsNoNumber(): void
    {
        $namespace = $this->generateWidgets();

        foreach (['Loose', 'LooseJson', 'LooseMixed'] as $class) {
            foreach ([[[], []], [['slug' => 'ab'], []], [[], ['slug' => 'ab']]] as [$query, $attributes]) {
                $dto = $this->deserialize(class: $namespace . '\\' . $class, contentType: self::JSON, body: '{"title":"t","cap":"999"}', query: $query, attributes: $attributes);
                $this->assertSame('999', (new DtoNormalizer())->toArray($dto)['cap'] ?? null, $class);
            }
        }
    }

    /**
     * An enum class with no wire schema beside it — written by hand — is refused in the validator's words.
     */
    public function testEnumRefusalReadsAsTheValidatorWritesIt(): void
    {
        $namespace = $this->generateWidgets();
        $enum = $namespace . '\WidgetMixedRole';
        $this->assertTrue(enum_exists($enum));

        try {
            (new DtoDeserializer())->deserializeValue(data: 'admin', type: $enum);
            $this->fail('Must be refused.');
        } catch (RuntimeException $refusal) {
            $this->assertStringNotContainsString($namespace, $refusal->getMessage());
            $this->assertStringContainsString('must be one of: "guest", "member".', $refusal->getMessage());
        }
    }

    private function generateWidgets(): string
    {
        $widget = ['type' => 'object', 'required' => ['title'], 'additionalProperties' => false, 'properties' => [
            'title' => ['type' => 'string'],
            'slug' => ['type' => 'string', 'maxLength' => 5, 'pattern' => '^[a-z]+$'],
            'qty' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 10],
            'role' => ['type' => 'string', 'enum' => ['guest', 'member']],
            'mail' => ['type' => 'string', 'format' => 'email'],
            'tags' => ['type' => 'array', 'maxItems' => 2, 'items' => ['type' => 'string', 'maxLength' => 3]],
            'owner' => ['type' => 'object', 'additionalProperties' => false, 'properties' => [
                'nick' => ['type' => 'string', 'maxLength' => 5],
                'level' => ['type' => 'integer', 'maximum' => 3],
            ]],
        ]];
        $combo = ['allOf' => [
            ['$ref' => '#/components/schemas/Base'],
            ['type' => 'object', 'required' => ['title'], 'properties' => ['title' => ['type' => 'string'], 'qty' => ['type' => 'integer', 'maximum' => 10]]],
        ]];
        $loose = ['type' => 'object', 'required' => ['title'], 'properties' => [
            'title' => ['type' => 'string'],
            'slug' => ['type' => 'string', 'maxLength' => 5],
            'either' => ['type' => ['string', 'integer'], 'maxLength' => 3],
            'pick' => ['oneOf' => [['type' => 'string', 'maxLength' => 3], ['type' => 'integer']]],
            'code' => ['anyOf' => [['type' => 'string', 'pattern' => '^[a-z]+$'], ['type' => 'number']]],
            'answer' => ['type' => ['string', 'boolean'], 'enum' => ['yes', true]],
            'labels' => ['type' => 'object', 'additionalProperties' => ['type' => ['string', 'integer'], 'maxLength' => 3]],
            'picks' => ['type' => 'array', 'items' => ['oneOf' => [['type' => 'string', 'maxLength' => 3], ['type' => 'integer']]]],
            'cap' => ['type' => ['string', 'integer'], 'maximum' => 5],
        ]];
        // A root `if`/`else` and a root `oneOf` over a value either source may carry.
        $either = ['title' => ['type' => 'string'], 'slug' => ['type' => 'string', 'maxLength' => 5], 'note' => ['type' => 'string'], 'either' => ['type' => ['string', 'integer']]];
        $gated = [
            'type' => 'object',
            'required' => ['title'],
            'properties' => $either,
            'if' => ['properties' => ['either' => ['type' => ['string', 'integer'], 'maxLength' => 3]]],
            'else' => ['required' => ['note']],
        ];
        $paired = [
            'type' => 'object',
            'required' => ['title'],
            'properties' => $either,
            'oneOf' => [['properties' => ['either' => ['type' => 'integer']]], ['properties' => ['either' => ['type' => 'string']]]],
        ];
        $post = static fn(string $schema, string ...$mediaTypes): array => ['post' => [
            'requestBody' => ['content' => array_fill_keys($mediaTypes, ['schema' => ['$ref' => '#/components/schemas/' . $schema]])],
            'responses' => ['200' => ['description' => 'ok']],
        ]];

        $namespace = 'Sources' . bin2hex(random_bytes(8));
        $directory = $this->root . '/' . $namespace;
        (new GenerateDtoCommand())->generateFromArray(
            openApi: [
                'openapi' => '3.1.0',
                'info' => ['title' => 'Sources', 'version' => '1.0.0'],
                'paths' => [
                    '/widgets/json' => $post('WidgetJson', self::JSON),
                    '/widgets/pick' => $post('Pick', self::JSON),
                    '/widgets/mixed' => $post('WidgetMixed', self::JSON, self::FORM, 'multipart/form-data'),
                    '/combos/mixed' => $post('ComboMixed', self::JSON, self::FORM),
                    '/looses/json' => $post('LooseJson', self::JSON),
                    '/looses/mixed' => $post('LooseMixed', self::JSON, self::FORM),
                    '/gateds/mixed' => $post('GatedMixed', self::JSON, self::FORM),
                    '/paireds/mixed' => $post('PairedMixed', self::JSON, self::FORM),
                ],
                'components' => ['schemas' => [
                    // No operation names it: read as a class nothing says more about.
                    'Widget' => $widget,
                    'WidgetJson' => $widget,
                    'WidgetMixed' => $widget,
                    'Loose' => $loose,
                    'LooseJson' => $loose,
                    'LooseMixed' => $loose,
                    'Gated' => $gated,
                    'GatedMixed' => $gated,
                    'Pick' => ['anyOf' => [
                        ['type' => 'object', 'properties' => ['a' => ['type' => 'string', 'maxLength' => 3]]],
                        ['type' => 'object', 'properties' => ['b' => ['type' => 'integer']]],
                    ]],
                    'Paired' => $paired,
                    'PairedMixed' => $paired,
                    'Base' => ['type' => 'object', 'properties' => ['slug' => ['type' => 'string', 'maxLength' => 5]]],
                    'Combo' => $combo,
                    'ComboMixed' => $combo,
                    'Either' => [
                        'type' => 'object',
                        'minProperties' => 1,
                        'anyOf' => [['required' => ['alpha']], ['required' => ['beta']]],
                        'properties' => ['alpha' => ['type' => 'string'], 'beta' => ['type' => 'string'], 'count' => ['type' => 'integer']],
                    ],
                    'Vehicle' => [
                        'type' => 'object',
                        'required' => ['kind'],
                        'properties' => ['kind' => ['type' => 'string']],
                        'discriminator' => ['propertyName' => 'kind', 'mapping' => ['car' => '#/components/schemas/Car', 'bike' => '#/components/schemas/Bike']],
                    ],
                    'Bike' => ['allOf' => [
                        ['$ref' => '#/components/schemas/Vehicle'],
                        ['type' => 'object', 'properties' => ['gears' => ['type' => 'integer', 'maximum' => 5]]],
                    ]],
                    'Car' => ['allOf' => [
                        ['$ref' => '#/components/schemas/Vehicle'],
                        ['type' => 'object', 'properties' => ['doors' => ['type' => 'integer', 'maximum' => 5]]],
                    ]],
                ]],
            ],
            outputDirectory: $directory,
            namespace: $namespace,
        );
        spl_autoload_register(static function (string $class) use ($namespace, $directory): void {
            $file = $directory . '/' . substr($class, strlen($namespace) + 1) . '.php';
            if (str_starts_with($class, $namespace . '\\') && is_file($file)) {
                require_once $file;
            }
        });

        return $namespace;
    }

    /**
     * @param array<string, mixed> $query
     * @param array<string, mixed> $form
     * @param array<string, mixed> $attributes
     */
    private function deserialize(string $class, string $contentType, string $body, array $query = [], array $form = [], array $attributes = []): object
    {
        $request = new Request(
            query: $query,
            request: $form,
            attributes: $attributes,
            server: ['REQUEST_METHOD' => 'POST', 'CONTENT_TYPE' => $contentType, 'QUERY_STRING' => http_build_query($query)],
            content: $body,
        );
        $this->assertTrue(class_exists($class));

        return (new DtoDeserializer())->deserialize($request, $class);
    }

    private function remove(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            unlink($path);
        } elseif (is_dir($path)) {
            foreach ((array)scandir($path) as $entry) {
                if ($entry !== '.' && $entry !== '..') {
                    $this->remove($path . '/' . $entry);
                }
            }
            rmdir($path);
        }
    }
}
