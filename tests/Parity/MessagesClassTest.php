<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Parity;

use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory;
use LogicException;
use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Contract\ValidationError;
use OpenapiPhpDtoGenerator\Contract\ValidationMessageTemplatesInterface;
use OpenapiPhpDtoGenerator\Tests\Yii3\Yii3Container;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\PropertyInfo\Extractor\PhpDocExtractor;
use Symfony\Component\PropertyInfo\Extractor\ReflectionExtractor;
use Symfony\Component\PropertyInfo\PropertyInfoExtractor;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactory;
use Symfony\Component\Serializer\Mapping\Loader\AttributeLoader;
use Symfony\Component\Serializer\NameConverter\MetadataAwareNameConverter;
use Symfony\Component\Serializer\Normalizer\ArrayDenormalizer;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;
use Symfony\Component\Validator\Validation;

/**
 * `--messages-class`: the framework modes' validation trait reports failures in the words an application
 * gives — written into the trait at generation time, so the trait still depends on nothing — and hands the
 * failure's code on where the framework keeps one: a Symfony violation's code, a Yii error's `code`
 * parameter, the third element of Laravel's `openApiJudgeWire()`.
 *
 * The error key and the violation path are read off the default sentence inside the trait, so the words
 * an application picks cannot move a failure to another field.
 */
final class MessagesClassTest extends TestCase
{
    private string $outputDirectory;

    protected function setUp(): void
    {
        $this->outputDirectory = __DIR__ . '/output-messages-class';
    }

    protected function tearDown(): void
    {
        foreach (glob($this->outputDirectory . '/*/*.php') ?: [] as $file) {
            @unlink($file);
        }
        foreach (glob($this->outputDirectory . '/*') ?: [] as $directory) {
            @rmdir($directory);
        }
        @rmdir($this->outputDirectory);
    }

    public function testSymfonyReportsTheOwnWordsWithTheCodeAtTheField(): void
    {
        $fqcn = $this->generate('symfony', 'MsgClassSymfony');
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());
        $serializer = new Serializer(
            normalizers: [
                new ObjectNormalizer(
                    classMetadataFactory: $classMetadataFactory,
                    nameConverter: new MetadataAwareNameConverter($classMetadataFactory),
                    propertyTypeExtractor: new PropertyInfoExtractor([], [new PhpDocExtractor(), new ReflectionExtractor()]),
                ),
                new ArrayDenormalizer(),
            ],
            encoders: [new JsonEncoder()],
        );
        $validator = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator();

        $violations = $validator->validate($serializer->deserialize('{"tags":["miss"]}', $fqcn, 'json'));
        $this->assertCount(1, $violations);
        $violation = $violations->get(0);
        $this->assertSame('Хотя бы 1 элемент field "tags" должен подходить.', (string)$violation->getMessage());
        $this->assertSame('min_contains', $violation->getCode());
        $this->assertSame('tags', $violation->getPropertyPath());

        $this->assertCount(0, $validator->validate($serializer->deserialize('{"tags":["hit"]}', $fqcn, 'json')));
    }

    public function testLaravelReportsTheOwnWordsUnderTheSameKey(): void
    {
        $fqcn = $this->generate('laravel', 'MsgClassLaravel');
        $verdict = static function (string $json) use ($fqcn): array {
            /** @var array<string, mixed> $rules */
            $rules = call_user_func([$fqcn, 'rules']);
            $validator = (new Factory(new Translator(new ArrayLoader(), 'en')))->make((array)json_decode($json, true), $rules);
            call_user_func([$fqcn, 'withValidator'], $validator, $json);

            return $validator->errors()->toArray();
        };

        $this->assertSame(['tags' => ['Хотя бы 1 элемент field "tags" должен подходить.']], $verdict('{"tags":["miss"]}'));
        $this->assertSame(['tags' => ['Поле field "tags" обязательно.']], $verdict('{}'));
        $this->assertSame([], $verdict('{"tags":["hit"]}'));

        $this->assertSame(
            expected: [['tags', 'Хотя бы 1 элемент field "tags" должен подходить.', 'min_contains']],
            actual: call_user_func([$fqcn, 'openApiJudgeWire'], json_decode('{"tags":["miss"]}', false), true),
        );
    }

    public function testYii3ReportsTheOwnWordsWithTheCodeParameter(): void
    {
        $fqcn = $this->generate('yii3', 'MsgClassYii3');
        $container = new Yii3Container();

        $errors = $container->validate($container->hydrate($fqcn, ['tags' => ['miss']]))->getErrors();
        $this->assertCount(1, $errors);
        $this->assertSame('Хотя бы 1 элемент field "tags" должен подходить.', $errors[0]->getMessage());
        $this->assertSame(['code' => 'min_contains'], $errors[0]->getParameters());
        $this->assertSame(['tags'], $errors[0]->getValuePath());
    }

    public function testATemplateAskingForMoreArgumentsStopsGeneration(): void
    {
        $command = new GenerateDtoCommand();
        $command->messageTemplates = new MessagesClassTooGreedyTemplates();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('ValidationError::Required) must be a sprintf() format of at most 1 arguments');
        $command->generateFromArray(openApi: self::spec(), outputDirectory: $this->outputDirectory . '/Greedy', namespace: 'MsgClassGreedy', mode: 'symfony');
    }

    public function testTheOptionNamesAClassOfTheInterface(): void
    {
        $tester = new CommandTester(new GenerateDtoCommand());
        $file = $this->outputDirectory . '/spec.json';
        @mkdir($this->outputDirectory, 0o755, true);
        file_put_contents($file, (string)json_encode(self::spec()));

        $tester->execute(['--file' => $file, '--directory' => $this->outputDirectory . '/Cli', '--mode' => 'symfony', '--messages-class' => self::class]);
        $this->assertSame(1, $tester->getStatusCode());
        $this->assertStringContainsString('does not implement', (string)preg_replace('/\s+/', ' ', $tester->getDisplay()));

        // A class of the interface that cannot be built is the option's error too, not a stack trace.
        foreach ([
            MessagesClassAbstractTemplates::class => 'cannot be instantiated',
            MessagesClassFailingTemplates::class => 'building',
            MessagesClassArgumentTemplates::class => 'must be constructible without arguments',
            MessagesClassInnerArgumentTemplates::class => 'building',
        ] as $class => $said) {
            $tester->execute(['--file' => $file, '--directory' => $this->outputDirectory . '/Cli', '--mode' => 'symfony', '--messages-class' => $class]);
            $this->assertSame(1, $tester->getStatusCode());
            $this->assertStringContainsString('Option --messages-class: ', (string)preg_replace('/\s+/', ' ', $tester->getDisplay()));
            $this->assertStringContainsString($said, (string)preg_replace('/\s+/', ' ', $tester->getDisplay()));
        }

        $tester->execute(['--file' => $file, '--directory' => $this->outputDirectory . '/Cli', '--mode' => 'runtime', '--messages-class' => MessagesClassRussianTemplates::class]);
        $this->assertSame(0, $tester->getStatusCode());
        $this->assertStringContainsString('--messages-class is ignored with --mode=runtime', (string)preg_replace('/\s+/', ' ', $tester->getDisplay()));
        @unlink($file);
        foreach (glob($this->outputDirectory . '/Cli/*', GLOB_ONLYDIR) ?: [] as $directory) {
            array_map('unlink', glob($directory . '/*') ?: []);
            @rmdir($directory);
        }
    }

    /**
     * @return class-string
     */
    private function generate(string $mode, string $namespace): string
    {
        $command = new GenerateDtoCommand();
        $command->messageTemplates = new MessagesClassRussianTemplates();
        $target = $this->outputDirectory . '/' . $namespace;
        $command->generateFromArray(openApi: self::spec(), outputDirectory: $target, namespace: $namespace, mode: $mode);
        $files = glob($target . '/*.php') ?: [];
        // The trait first: the DTO `use`s it.
        usort($files, static fn(string $a, string $b): int => (int)!str_contains($a, 'Trait') <=> (int)!str_contains($b, 'Trait'));
        foreach ($files as $file) {
            require_once $file;
        }

        /** @var class-string $fqcn */
        $fqcn = $namespace . '\Probe';

        return $fqcn;
    }

    /**
     * @return array<string, mixed>
     */
    private static function spec(): array
    {
        return [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => [],
            'components' => ['schemas' => ['Probe' => [
                'type' => 'object',
                'required' => ['tags'],
                // `contains`: no Symfony or Yii rule says it, so the trait answers in every mode.
                'properties' => ['tags' => ['type' => 'array', 'items' => ['type' => 'string'], 'contains' => ['const' => 'hit']]],
            ]]],
        ];
    }
}

final class MessagesClassRussianTemplates implements ValidationMessageTemplatesInterface
{
    public function template(ValidationError $error): string
    {
        return match ($error) {
            // The parameters in another order than the default sentence's.
            ValidationError::MinContains => 'Хотя бы %2$s элемент %1$s должен подходить',
            ValidationError::Required => 'Поле %s обязательно.',
            default => $error->template(),
        };
    }
}

final class MessagesClassTooGreedyTemplates implements ValidationMessageTemplatesInterface
{
    public function template(ValidationError $error): string
    {
        return $error === ValidationError::Required ? '%s is required by %s' : $error->template();
    }
}

abstract class MessagesClassAbstractTemplates implements ValidationMessageTemplatesInterface
{
}

final class MessagesClassFailingTemplates implements ValidationMessageTemplatesInterface
{
    public function __construct()
    {
        throw new LogicException('no templates here');
    }

    public function template(ValidationError $error): string
    {
        return $error->template();
    }
}

final class MessagesClassArgumentTemplates implements ValidationMessageTemplatesInterface
{
    public function __construct(
        private readonly string $locale,
    ) {
    }

    public function template(ValidationError $error): string
    {
        return $this->locale . $error->template();
    }
}

/**
 * Takes no argument; what it calls inside does, with too few — not the class's own signature.
 */
final class MessagesClassInnerArgumentTemplates implements ValidationMessageTemplatesInterface
{
    public function __construct()
    {
        $build = static fn(string $first, string $second): string => $first . $second;
        $build(...['only']);
    }

    public function template(ValidationError $error): string
    {
        return $error->template();
    }
}
