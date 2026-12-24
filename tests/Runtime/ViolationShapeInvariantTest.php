<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Runtime;

use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Contract\ValidationError;
use OpenapiPhpDtoGenerator\Contract\ValidationFailedException;
use OpenapiPhpDtoGenerator\Contract\Violation;
use OpenapiPhpDtoGenerator\Service\DtoDeserializer;
use OpenapiPhpDtoGenerator\Service\DtoValidator;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;
use Symfony\Component\HttpFoundation\Request;

/**
 * Every refusal, whichever entry point said it, carries well-formed violations: one per line of the message,
 * each a known code, a subject that is a path (`param "f".0`, `body.a`) and never a sentence, and a
 * `message()` that is the line it stands beside — less the `Element <n>: ` / `Line <n>: ` / `Record <n>: `
 * a list or a stream names its member with.
 *
 * 5.4 refused a scalar element its cast could not read (`[{}]` for `int`) with the whole lowercased line as
 * the subject of a `not_allowed` failure, whose message() read `element 0: … got object. is not allowed by
 * the schema`.
 */
final class ViolationShapeInvariantTest extends TestCase
{
    private const string NAMESPACE = 'ViolationShapeProbe';

    private const string SUBJECT_PATTERN = '/^(?:(?:param|field) "(?:[^"\\\]|\\\.)*"|body)(?:\.(?:"(?:[^"\\\]|\\\.)*"|[^\s."]+))*$/';

    private const array SAMPLE = [
        'type' => 'object',
        'required' => ['count'],
        'properties' => [
            'count' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 9],
            'label' => ['type' => 'string', 'minLength' => 2, 'maxLength' => 4, 'pattern' => '^[a-z]+$'],
            'tint' => ['type' => 'string', 'enum' => ['crimson', 'azure']],
            'kind' => ['const' => 'widget'],
            'at' => ['type' => 'string', 'format' => 'date-time'],
            'day' => ['type' => 'string', 'format' => 'date'],
            'ref' => ['type' => 'string', 'format' => 'uuid'],
            'tags' => ['type' => 'array', 'items' => ['type' => 'string'], 'minItems' => 1, 'uniqueItems' => true],
            'grid' => ['type' => 'array', 'items' => ['type' => 'array', 'items' => ['type' => 'integer']]],
            'widths' => ['type' => 'object', 'additionalProperties' => ['type' => 'integer']],
            'inner' => ['$ref' => '#/components/schemas/Inner'],
            'either' => ['oneOf' => [['type' => 'integer'], ['type' => 'string', 'minLength' => 3]]],
            'shut' => ['type' => 'object', 'properties' => ['a' => ['type' => 'integer']], 'additionalProperties' => false],
            'maybe' => ['type' => ['integer', 'null']],
        ],
    ];

    private static string $directory = '';

    public static function setUpBeforeClass(): void
    {
        self::$directory = sys_get_temp_dir() . '/violation-shape-' . bin2hex(random_bytes(4));
        mkdir(self::$directory);
        (new GenerateDtoCommand())->generateFromArray(
            openApi: [
                'openapi' => '3.1.0',
                'info' => ['title' => 'T', 'version' => '1.0.0'],
                'paths' => [
                    '/api/test/widgets' => ['get' => [
                        'operationId' => 'listWidgets',
                        'parameters' => [
                            ['name' => 'page', 'in' => 'query', 'required' => true, 'schema' => ['type' => 'integer', 'minimum' => 1]],
                            ['name' => 'ids', 'in' => 'query', 'schema' => ['type' => 'array', 'items' => ['type' => 'integer']]],
                            ['name' => 'since', 'in' => 'query', 'schema' => ['type' => 'string', 'format' => 'date']],
                        ],
                        'responses' => ['200' => ['description' => 'ok']],
                    ]],
                ],
                'components' => ['schemas' => [
                    'Sample' => self::SAMPLE,
                    'Inner' => ['type' => 'object', 'required' => ['n'], 'properties' => ['n' => ['type' => 'number']]],
                    'Tone' => ['type' => 'string', 'enum' => ['crimson', 'azure']],
                ]],
            ],
            outputDirectory: self::$directory,
            namespace: self::NAMESPACE,
        );
        foreach (glob(self::$directory . '/*.php') ?: [] as $file) {
            require_once $file;
        }
    }

    public static function tearDownAfterClass(): void
    {
        array_map(unlink(...), glob(self::$directory . '/*') ?: []);
        rmdir(self::$directory);
    }

    public function testEveryRefusalCarriesWellFormedViolations(): void
    {
        $deserializer = new DtoDeserializer();
        $sample = self::NAMESPACE . '\Sample';
        $query = self::queryClass();
        $tone = self::NAMESPACE . '\Tone';
        $wrongBody = '{"count":0,"label":"A1xxxx","tint":"green","kind":"gadget","at":"x","day":"2026-02-30","ref":"r",'
            . '"tags":["a","a"],"grid":[[1,"x"],{}],"widths":{"w":"x"},"inner":{},"either":"ab","shut":{"z":1},"maybe":"x"}';
        $refusals = [
            'deserialize body' => static fn(): mixed => $deserializer->deserialize(self::json($wrongBody), $sample),
            'deserialize body of a wrong root' => static fn(): mixed => $deserializer->deserialize(self::json('[1]'), $sample),
            'deserialize query' => static fn(): mixed => $deserializer->deserialize(Request::create('/?page=0&ids=1,x&since=y'), $query),
            'deserialize missing query' => static fn(): mixed => $deserializer->deserialize(Request::create('/'), $query),
            'collection of int, an object element' => static fn(): mixed => $deserializer->deserializeCollection(self::json('[{}]'), 'int'),
            'collection of int, mixed elements' => static fn(): mixed => $deserializer->deserializeCollection(self::json('[1,"a",[],null,1.5]'), 'int'),
            'collection of string' => static fn(): mixed => $deserializer->deserializeCollection(self::json('[{},1,null]'), 'string'),
            'collection of bool' => static fn(): mixed => $deserializer->deserializeCollection(self::json('["x",{}]'), 'bool'),
            'collection of float' => static fn(): mixed => $deserializer->deserializeCollection(self::json('["x",{}]'), 'float'),
            'collection of dates' => static fn(): mixed => $deserializer->deserializeCollection(self::json('["x",{},1]'), 'DateTimeImmutable'),
            'collection of an enum' => static fn(): mixed => $deserializer->deserializeCollection(self::json('["green",{}]'), $tone),
            'collection of DTOs' => static fn(): mixed => $deserializer->deserializeCollection(self::json('[' . $wrongBody . ',1,[],null]'), $sample),
            'stream of int' => static fn(): mixed => iterator_to_array($deserializer->deserializeStream(self::stream("1\n{}"), 'int')),
            'stream of dates' => static fn(): mixed => iterator_to_array($deserializer->deserializeStream(self::stream('"x"'), 'DateTimeImmutable')),
            'stream of DTOs' => static fn(): mixed => iterator_to_array($deserializer->deserializeStream(self::stream($wrongBody), $sample)),
            'sequence of DTOs' => static fn(): mixed => iterator_to_array($deserializer->deserializeStream(
                request: Request::create(uri: '/', method: 'POST', server: ['CONTENT_TYPE' => 'application/json-seq'], content: "\x1E" . $wrongBody . "\n"),
                itemType: $sample,
            )),
            'value of int' => static fn(): mixed => $deserializer->deserializeValue(new stdClass(), 'int'),
            'value of a DTO' => static fn(): mixed => $deserializer->deserializeValue(json_decode($wrongBody, false), $sample, 'items.3'),
        ];

        $checked = 0;
        foreach ($refusals as $case => $refusal) {
            try {
                $refusal();
                $this->fail($case . ': must be refused');
            } catch (ValidationFailedException $refused) {
                $lines = explode("\n", $refused->getMessage());
                $this->assertCount(count($lines), $refused->violations(), $case);
                foreach ($refused->violations() as $index => $violation) {
                    $this->assertWellFormed(case: $case, violation: $violation, line: $lines[$index]);
                    ++$checked;
                }
            } catch (RuntimeException $refused) {
                // A plain RuntimeException carries no violations; deserializeValue() of a scalar says its cast's sentence.
                $this->assertNotSame('', $refused->getMessage(), $case);
            }
        }
        $this->assertGreaterThan(40, $checked);
    }

    public function testEveryValidatorFailureCarriesAWellFormedViolation(): void
    {
        $payload = json_decode(
            '{"count":"x","label":1,"tint":"green","kind":"gadget","at":"x","day":"2026-02-30","ref":"r","tags":[],"grid":[["x"]],'
            . '"widths":{"w":"x"},"inner":{"n":"x"},"either":"ab","shut":{"z":1},"maybe":"x"}',
            false,
        );
        $schema = self::SAMPLE;
        $schema['properties']['inner'] = ['type' => 'object', 'required' => ['n', 'm'], 'properties' => ['n' => ['type' => 'number']]];
        $verdict = (new DtoValidator())->validateReportingViolations('body', $payload, $schema);

        $this->assertCount(count($verdict['errors']), $verdict['violations']);
        $this->assertGreaterThan(10, count($verdict['violations']));
        foreach ($verdict['violations'] as $index => $violation) {
            $this->assertWellFormed(case: 'validator', violation: $violation, line: $verdict['errors'][$index]);
        }
    }

    private function assertWellFormed(string $case, Violation $violation, string $line): void
    {
        $context = sprintf('%s: %s', $case, $line);
        $this->assertContains($violation->error, ValidationError::cases(), $context);
        $this->assertMatchesRegularExpression(self::SUBJECT_PATTERN, $violation->subject, $context);
        $said = (string)preg_replace('/^(?:Element|Line|Record) \d+: /', '', $line);
        $this->assertSame(self::comparable($said), self::comparable($violation->message()), $context);
    }

    /** A sentence without its full stop and with its first letter as the template writes it. */
    private static function comparable(string $sentence): string
    {
        return lcfirst((string)preg_replace('/\.$/', '', $sentence));
    }

    private static function json(string $body): Request
    {
        return Request::create(uri: '/', method: 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: $body);
    }

    private static function stream(string $body): Request
    {
        return Request::create(uri: '/', method: 'POST', server: ['CONTENT_TYPE' => 'application/x-ndjson'], content: $body);
    }

    /** @return class-string */
    private static function queryClass(): string
    {
        foreach (get_declared_classes() as $class) {
            if (str_starts_with($class, self::NAMESPACE . '\\') && str_ends_with($class, 'QueryParams')) {
                return $class;
            }
        }
        self::fail('the query parameters class must be generated');
    }
}
