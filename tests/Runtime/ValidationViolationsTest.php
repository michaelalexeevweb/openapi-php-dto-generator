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
