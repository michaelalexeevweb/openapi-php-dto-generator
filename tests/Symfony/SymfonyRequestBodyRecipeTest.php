<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Symfony;

use Closure;
use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Tests\Recipe\ReadmeRecipe;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver\RequestPayloadValueResolver;
use Symfony\Component\HttpKernel\Controller\ControllerResolver;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\HttpKernel;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\PropertyInfo\Extractor\PhpDocExtractor;
use Symfony\Component\PropertyInfo\Extractor\ReflectionExtractor;
use Symfony\Component\PropertyInfo\PropertyInfoExtractor;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactory;
use Symfony\Component\Serializer\Mapping\Loader\AttributeLoader;
use Symfony\Component\Serializer\NameConverter\MetadataAwareNameConverter;
use Symfony\Component\Serializer\Normalizer\ArrayDenormalizer;
use Symfony\Component\Serializer\Normalizer\BackedEnumNormalizer;
use Symfony\Component\Serializer\Normalizer\DateTimeNormalizer;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;
use Symfony\Component\Validator\Validation;

/**
 * README.symfony's `OpenApiRequestBodyListener` ("Judging the body as the client sent it"), read out of the
 * README and driven through the real `HttpKernel`: the body judged by the generated `validateOpenApiBody()`
 * before `#[MapRequestPayload]` builds it. A key the closed schema refuses — which the serializer drops and
 * the stock flow accepts — is a 422 with the recipe; a valid body reaches the controller as before.
 */
final class SymfonyRequestBodyRecipeTest extends TestCase
{
    private const string NAMESPACE = 'SymfonyRequestBodyRecipe';

    private string $outputDirectory;

    protected function setUp(): void
    {
        $this->outputDirectory = __DIR__ . '/output-request-body-recipe';
        if (!class_exists(self::NAMESPACE . '\Pet')) {
            (new GenerateDtoCommand())->withWireValidation()->generateFromArray(
                openApi: [
                    'openapi' => '3.1.0',
                    'info' => ['title' => 'T', 'version' => '1.0.0'],
                    'paths' => ['/pets' => ['post' => [
                        'requestBody' => ['content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Pet']]]],
                        'responses' => ['200' => ['description' => 'ok']],
                    ]]],
                    'components' => ['schemas' => [
                        'Pet' => [
                            'type' => 'object',
                            'required' => ['name', 'tag'],
                            'properties' => ['name' => ['type' => 'string', 'minLength' => 2], 'tag' => ['$ref' => '#/components/schemas/Tag']],
                        ],
                        'Tag' => [
                            'type' => 'object',
                            'required' => ['id'],
                            'properties' => ['id' => ['type' => 'integer']],
                            'additionalProperties' => false,
                        ],
                    ]],
                ],
                outputDirectory: $this->outputDirectory,
                namespace: self::NAMESPACE,
                mode: 'symfony',
            );
            foreach (['Tag', 'Pet'] as $class) {
                require_once $this->outputDirectory . '/' . $class . '.php';
            }
        }
    }

    protected function tearDown(): void
    {
        foreach (glob($this->outputDirectory . '/*.php') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->outputDirectory);
    }

    public function testAValidBodyReachesTheControllerAsBefore(): void
    {
        $this->assertSame([200, ['name' => 'Rex']], $this->handle(body: '{"name":"Rex","tag":{"id":1}}', withRecipe: true));
    }

    public function testTheReadmeExampleAnswersAsTheReadmeShowsIt(): void
    {
        $this->assertSame(
            expected: [422, ['violations' => [
                ['path' => ['tag', 'id'], 'message' => 'field "tag".id must be of type integer.', 'code' => 'type'],
                ['path' => ['tag', 'colour'], 'message' => 'field "tag" has additional property "colour" which is not allowed.', 'code' => 'additional_property'],
            ]]],
            actual: $this->handle(body: '{"name": "Rex", "tag": {"id": "x", "colour": 1}}', withRecipe: true),
        );
    }

    public function testAKeyTheSerializerDropsIsRefusedOnlyWithTheRecipe(): void
    {
        $body = '{"name":"Rex","tag":{"id":1,"colour":1}}';

        $this->assertSame([200, ['name' => 'Rex']], $this->handle(body: $body, withRecipe: false), 'the stock flow drops the key');
        $this->assertSame(422, $this->handle(body: $body, withRecipe: true)[0]);
    }

    public function testABodyThatIsNoJsonIsLeftToTheResolver(): void
    {
        $this->assertSame(400, $this->handle(body: '{"name":', withRecipe: true)[0]);
    }

    /**
     * The status and the decoded JSON of the response the kernel answers `POST /pets` with; an HTTP
     * exception the kernel throws is its status, with no body.
     *
     * @return array{0: int, 1: mixed}
     */
    private function handle(string $body, bool $withRecipe): array
    {
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());
        $serializer = new Serializer(
            normalizers: [
                new BackedEnumNormalizer(),
                new DateTimeNormalizer(),
                new ObjectNormalizer(
                    classMetadataFactory: $classMetadataFactory,
                    nameConverter: new MetadataAwareNameConverter($classMetadataFactory),
                    propertyTypeExtractor: new PropertyInfoExtractor([], [new PhpDocExtractor(), new ReflectionExtractor()]),
                ),
                new ArrayDenormalizer(),
            ],
            encoders: [new JsonEncoder()],
        );
        $payloadResolver = new RequestPayloadValueResolver(
            serializer: $serializer,
            validator: Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator(),
        );
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber($payloadResolver);
        if ($withRecipe) {
            $listener = ReadmeRecipe::load(
                readme: 'README.symfony.md',
                heading: '## Judging the body as the client sent it',
                className: 'OpenApiRequestBodyListener',
            );
            $dispatcher->addListener(KernelEvents::CONTROLLER, new $listener());
        }
        $kernel = new HttpKernel(
            dispatcher: $dispatcher,
            resolver: new ControllerResolver(),
            requestStack: new RequestStack(),
            argumentResolver: new ArgumentResolver(argumentValueResolvers: [$payloadResolver, ...ArgumentResolver::getDefaultArgumentValueResolvers()]),
        );

        $request = Request::create(
            uri: '/pets',
            method: 'POST',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: $body,
        );
        $request->attributes->set('_controller', $this->controller());
        try {
            $response = $kernel->handle(request: $request, type: HttpKernelInterface::MAIN_REQUEST, catch: false);
        } catch (HttpExceptionInterface $refusal) {
            return [$refusal->getStatusCode(), null];
        }

        return [$response->getStatusCode(), json_decode((string)$response->getContent(), true)];
    }

    private function controller(): Closure
    {
        return static fn(#[MapRequestPayload] \SymfonyRequestBodyRecipe\Pet $pet): JsonResponse => new JsonResponse(['name' => $pet->getName()]);
    }
}
