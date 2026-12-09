<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Runtime;

use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Contract\ValidationError;
use OpenapiPhpDtoGenerator\Contract\ValidationFailedException;
use OpenapiPhpDtoGenerator\Contract\ValidationMessageTemplatesInterface;
use OpenapiPhpDtoGenerator\Contract\Violation;
use OpenapiPhpDtoGenerator\Service\DtoDeserializer;
use OpenapiPhpDtoGenerator\Service\DtoValidator;
use PHPUnit\Framework\TestCase;
use RuntimeException;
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
                static fn(Violation $violation): array => [$violation->error->value, $violation->subject, $violation->params],
                $verdict['violations'],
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
                        static fn(Violation $violation): array => [$violation->error->value, $violation->subject, $violation->params],
                        $exception->violations(),
                    ),
                );
            }
        } finally {
            array_map(unlink(...), glob($directory . '/*') ?: []);
            rmdir($directory);
        }
    }
}
