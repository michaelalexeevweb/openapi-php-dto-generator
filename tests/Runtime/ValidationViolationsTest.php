<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Runtime;

use LogicException;
use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Contract\ValidationError;
use OpenapiPhpDtoGenerator\Contract\ValidationFailedException;
use OpenapiPhpDtoGenerator\Contract\ValidationMessageTemplatesInterface;
use OpenapiPhpDtoGenerator\Contract\Violation;
use OpenapiPhpDtoGenerator\Service\DtoDeserializer;
use OpenapiPhpDtoGenerator\Service\DtoServiceSupport;
use OpenapiPhpDtoGenerator\Service\DtoValidator;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;
use Symfony\Component\HttpFoundation\Request;

/**
 * Each failure as data — the code, the subject, the values the sentence names — and in the words an
 * application chose (`ValidationMessageTemplatesInterface`), for the checks `DtoValidator` writes itself
 * and for the ones it shares with the emitted trait (`DtoSchemaKeywords`).
 */
final class ValidationViolationsTest extends TestCase
{
    private const array SCHEMA = [
        'type' => 'object',
        'required' => ['b'],
        'properties' => [
            'a' => ['type' => 'integer'],
            'b' => ['type' => 'integer'],
            'n' => ['minimum' => 5],
            'tag' => ['enum' => ['red', 'blue']],
        ],
        'additionalProperties' => false,
    ];

    public function testEveryFailureIsReportedAsItsCodeSubjectAndValues(): void
    {
        $verdict = (new DtoValidator())->validateReportingViolations('body', (object)['a' => 'x', 'n' => 3, 'tag' => 'green', 'z' => 1], self::SCHEMA);

        $this->assertSame(
            expected: [
                ['type', 'body.a', ['integer']],
                ['minimum', 'body.n', ['5']],
                ['not_in_enum', 'body.tag', ['"red", "blue"']],
                ['required', 'body.b', []],
                ['additional_property', 'body', ['z']],
            ],
            actual: array_map(
                callback: static fn(Violation $violation): array => [$violation->error->value, $violation->subject, $violation->params],
                array: $verdict['violations'],
            ),
        );
        // One violation per message, in the same order, each the message in the default words.
        $this->assertCount(count($verdict['errors']), $verdict['violations']);
        $this->assertSame('body.a must be of type integer', (string)$verdict['violations'][0]);
    }

    /**
     * A validation reports a hundred failures at most (5.3.14): a container stops walking its members once
     * it holds that many, and each reported failure still has its violation — read off the sentence at the
     * end, not once per wrong member.
     */
    public function testAValidationReportsAHundredFailuresAtMost(): void
    {
        $schema = ['type' => 'object', 'properties' => [
            'list' => ['type' => 'array', 'items' => ['type' => 'integer']],
            'map' => ['type' => 'object', 'additionalProperties' => false],
            'tail' => ['type' => 'array', 'prefixItems' => [['type' => 'string']], 'unevaluatedItems' => false],
        ]];
        $validator = new DtoValidator();

        $verdict = $validator->validateReportingViolations('body', (object)['list' => array_fill(0, 50_000, 'x')], $schema);
        $this->assertCount(100, $verdict['errors']);
        $this->assertCount(100, $verdict['violations']);
        $this->assertSame('body.list.0 must be of type integer.', $verdict['errors'][0]);
        $this->assertSame('body.list.99 must be of type integer.', $verdict['errors'][99]);
        $this->assertSame(
            expected: ['type', 'body.list.99', ['integer']],
            actual: [$verdict['violations'][99]->error->value, $verdict['violations'][99]->subject, $verdict['violations'][99]->params],
        );

        $keys = array_map(static fn(int $index): string => 'k' . $index, range(1, 500));
        $closed = $validator->validateReportingViolations('body', (object)['map' => (object)array_fill_keys($keys, 1)], $schema);
        $this->assertCount(100, $closed['errors']);
        $this->assertSame('additional_property', $closed['violations'][99]->error->value);

        $tuple = $validator->validateReportingViolations('body', (object)['tail' => ['a', ...array_fill(0, 500, 1)]], $schema);
        $this->assertCount(100, $tuple['errors']);
        $this->assertSame('unevaluated_item', $tuple['violations'][0]->error->value);

        // Below the limit: every failure, each once, in the order of the members.
        $few = $validator->validate('body', (object)['list' => [1, 'x', 2, 'y', null]], $schema);
        $this->assertSame(
            ['body.list.1 must be of type integer.', 'body.list.3 must be of type integer.', 'body.list.4 must be of type integer.'],
            $few,
        );
    }

    /**
     * A sentence a shared check wrote is read back with the patterns built once per process: the same
     * violation whether the subject is known or not, and a value that quotes a template is not taken for one.
     */
    public function testASharedChecksSentenceIsReadBackWithItsSubject(): void
    {
        $subject = 'param "note must be of type x"';
        $violation = DtoServiceSupport::violationReadOff($subject . ' must be of type integer', $subject);
        $this->assertSame(['type', $subject, ['integer']], [$violation->error->value, $violation->subject, $violation->params]);

        $unknown = DtoServiceSupport::violationReadOff('body.n must be greater than or equal to 5');
        $this->assertSame(['minimum', 'body.n', ['5']], [$unknown->error->value, $unknown->subject, $unknown->params]);

        // A subject the sentence does not open with is read as if none were given.
        $elsewhere = DtoServiceSupport::violationReadOff('body.n must be greater than or equal to 5', 'param "q"');
        $this->assertSame(['minimum', 'body.n', ['5']], [$elsewhere->error->value, $elsewhere->subject, $elsewhere->params]);

        // A sentence no template reads is kept whole, said of what it names — never the subject itself.
        $unread = DtoServiceSupport::violationReadOff('no template says this.');
        $this->assertSame(['unreadable', 'body', 'no template says this'], [$unread->error->value, $unread->subject, $unread->message()]);
        $cast = DtoServiceSupport::violationReadOff('param "l".1 expects int, got object.');
        $this->assertSame(['unreadable', 'param "l".1', 'param "l".1 expects int, got object'], [$cast->error->value, $cast->subject, $cast->message()]);
    }

    public function testTheApplicationsTemplatesSayTheSameFailuresInItsWords(): void
    {
        $templates = new class implements ValidationMessageTemplatesInterface {
            public function template(ValidationError $error): string
            {
                return match ($error) {
                    ValidationError::Type => '%s: ожидается %s',
                    ValidationError::Minimum => '%s: не меньше %s',
                    default => $error->template(),
                };
            }
        };
        $verdict = (new DtoValidator($templates))->validateReportingViolations('body', (object)['a' => 'x', 'n' => 3, 'b' => 1, 'tag' => 'red'], self::SCHEMA);

        $this->assertSame(['body.a: ожидается integer.', 'body.n: не меньше 5.'], $verdict['errors']);
        $this->assertSame(['type', 'minimum'], array_map(static fn(Violation $violation): string => $violation->error->value, $verdict['violations']));
    }

    public function testTheDeserializerRefusesWithTheViolationsNamedAsItsMessagesAre(): void
    {
        $directory = sys_get_temp_dir() . '/violations-' . bin2hex(random_bytes(4));
        mkdir($directory);
        try {
            (new GenerateDtoCommand())->generateFromArray(
                openApi: [
                    'openapi' => '3.1.0',
                    'info' => ['title' => 'T', 'version' => '1.0.0'],
                    'paths' => [],
                    'components' => ['schemas' => ['Probe' => self::SCHEMA]],
                ],
                outputDirectory: $directory,
                namespace: 'ViolationsProbe',
            );
            foreach (glob($directory . '/*.php') ?: [] as $file) {
                require_once $file;
            }

            try {
                (new DtoDeserializer())->deserialize(
                    request: Request::create(uri: '/', method: 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: '{"a":"x","b":1}'),
                    dtoClass: 'ViolationsProbe\Probe',
                );
                $this->fail('a wrong type must be refused');
            } catch (ValidationFailedException $exception) {
                $this->assertInstanceOf(RuntimeException::class, $exception);
                $this->assertSame('param "a" must be of type integer.', $exception->getMessage());
                $this->assertSame(
                    expected: [['type', 'param "a"', ['integer']]],
                    actual: array_map(
                        callback: static fn(Violation $violation): array => [$violation->error->value, $violation->subject, $violation->params],
                        array: $exception->violations(),
                    ),
                );
            }
        } finally {
            array_map(unlink(...), glob($directory . '/*') ?: []);
            rmdir($directory);
        }
    }

    /**
     * A template that does not open with the subject names the field as the violation does: the validator's
     * own path (`body.b`) was left in the sentence, while the violation said `param "b"`.
     */
    public function testATemplateNamesTheFieldAsTheViolationDoes(): void
    {
        $templates = new class implements ValidationMessageTemplatesInterface {
            public function template(ValidationError $error): string
            {
                return $error === ValidationError::Required ? 'Le champ %s est requis' : $error->template();
            }
        };
        $exception = $this->refusalOf(
            schemas: ['Probe' => self::SCHEMA],
            request: Request::create(uri: '/', method: 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: '{}'),
            dtoClass: 'Probe',
            deserializer: new DtoDeserializer(new DtoValidator($templates)),
        );

        $this->assertSame('Le champ param "b" est requis.', $exception->getMessage());
        $this->assertSame(['param "b"'], array_map(static fn(Violation $violation): string => $violation->subject, $exception->violations()));
    }

    /**
     * A query parameter the request schema refuses is a refusal like a body's: `ValidationFailedException`,
     * its violations with it — it was a plain `RuntimeException`, and `catch (ValidationFailedException)` let
     * it through.
     */
    public function testARefusedParameterThrowsTheViolations(): void
    {
        $exception = $this->refusalOf(
            schemas: [],
            request: Request::create(uri: '/api/test/shelves?limit=abc', method: 'GET'),
            dtoClass: 'ApiTestShelvesGetQueryParams',
            paths: ['/api/test/shelves' => ['get' => [
                'parameters' => [['name' => 'limit', 'in' => 'query', 'required' => true, 'schema' => ['type' => 'integer']]],
                'responses' => ['204' => ['description' => 'none']],
            ]]],
        );

        $this->assertSame('param "limit" must be of type integer.', $exception->getMessage());
        $this->assertSame(
            expected: [['type', 'param "limit"', ['integer']]],
            actual: array_map(
                callback: static fn(Violation $violation): array => [$violation->error->value, $violation->subject, $violation->params],
                array: $exception->violations(),
            ),
        );
    }

    /**
     * A value its parameter style could not read is refused with `unreadable` and the sentence whole: read back
     * off its text, it was `not_allowed` with the whole sentence for a subject.
     */
    public function testAParameterThatCannotBeReadIsUnreadable(): void
    {
        $exception = $this->refusalOf(
            schemas: [],
            request: Request::create(uri: '/api/test/shelves?id='),
            dtoClass: 'ApiTestShelvesGetQueryParams',
            paths: ['/api/test/shelves' => ['get' => [
                'parameters' => [['name' => 'id', 'in' => 'query', 'required' => true, 'allowEmptyValue' => false, 'schema' => ['type' => 'integer']]],
                'responses' => ['204' => ['description' => 'none']],
            ]]],
        );

        $this->assertSame('Parameter "id" does not allow an empty value.', $exception->getMessage());
        $this->assertSame(
            expected: [['unreadable', 'param "id"', 'Parameter "id" does not allow an empty value.']],
            actual: array_map(
                static fn(Violation $violation): array => [$violation->error->value, $violation->subject, $violation->message()],
                $exception->violations(),
            ),
        );
    }

    /**
     * The message names each failure once, and `violations()` stays one per line of it: two members of an
     * `allOf` refusing the same key were one line and two violations.
     */
    public function testTheViolationsStayOnePerLineOfTheMessage(): void
    {
        $exception = $this->refusalOf(
            schemas: ['Probe' => ['type' => 'object', 'properties' => ['a' => ['type' => 'integer']], 'allOf' => [['required' => ['a']], ['required' => ['a']]]]],
            request: Request::create(uri: '/', method: 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: '{}'),
            dtoClass: 'Probe',
        );

        $this->assertSame('param "a" is required.', $exception->getMessage());
        $this->assertCount(1, $exception->violations());
    }

    /**
     * A wire schema naming a definition its owner does not carry is a defect of the generated code — classes
     * of two runs mixed — and fails loudly; it was joined as `true` and let every value through.
     */
    public function testADefinitionTheOwnerDoesNotCarryIsNoSilentPass(): void
    {
        $validator = new DtoValidator();
        $named = ['x-php-def-of' => ViolationsDefinitionOwner::class];

        $this->assertSame([], $validator->validate('body', 5, $named + ['x-php-def' => 'Count']));
        $this->assertNotSame([], $validator->validate('body', 'five', $named + ['x-php-def' => 'Count']));

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('names the definition Missing of');
        $validator->validate('body', 5, $named + ['x-php-def' => 'Missing']);
    }

    /**
     * @param array<string, mixed> $schemas
     * @param array<string, mixed> $paths
     */
    private function refusalOf(array $schemas, Request $request, string $dtoClass, ?DtoDeserializer $deserializer = null, array $paths = []): ValidationFailedException
    {
        $directory = sys_get_temp_dir() . '/violations-' . bin2hex(random_bytes(4));
        $namespace = 'ViolationsProbe' . bin2hex(random_bytes(4));
        mkdir($directory);
        try {
            (new GenerateDtoCommand())->generateFromArray(
                openApi: array_filter([
                    'openapi' => '3.1.0',
                    'info' => ['title' => 'T', 'version' => '1.0.0'],
                    'paths' => $paths === [] ? new stdClass() : $paths,
                    'components' => $schemas === [] ? null : ['schemas' => $schemas],
                ]),
                outputDirectory: $directory,
                namespace: $namespace,
            );
            foreach (glob($directory . '/*.php') ?: [] as $file) {
                require_once $file;
            }

            try {
                ($deserializer ?? new DtoDeserializer())->deserialize(request: $request, dtoClass: $namespace . '\\' . $dtoClass);
            } catch (ValidationFailedException $exception) {
                return $exception;
            }
            $this->fail('the request must be refused with its violations');
        } finally {
            array_map(unlink(...), glob($directory . '/*') ?: []);
            rmdir($directory);
        }
    }
}

final class ViolationsDefinitionOwner
{
    /**
     * @return array<string, mixed>
     */
    public static function getOpenApiSchema(): array
    {
        return ['type' => 'object', '$defs' => ['Count' => ['type' => 'integer']]];
    }
}
