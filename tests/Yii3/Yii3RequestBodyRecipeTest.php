<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Yii3;

use Nyholm\Psr7\Factory\Psr17Factory;
use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Tests\Recipe\ReadmeRecipe;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * README.yii3's `OpenApiRequestBodyMiddleware` ("Judging the body as the client sent it"), read out of the
 * README and run in front of an action that hydrates the body through the validating hydrator, as the
 * README's setup makes mandatory. A key the closed schema refuses — which the hydrator never sees — is a
 * 422 with the recipe; a valid body reaches the action as before.
 */
final class Yii3RequestBodyRecipeTest extends TestCase
{
    private const string NAMESPACE = 'Yii3RequestBodyRecipe';

    private string $outputDirectory;

    protected function setUp(): void
    {
        $this->outputDirectory = __DIR__ . '/output-request-body-recipe';
        if (!class_exists(self::NAMESPACE . '\CreatePet')) {
            (new GenerateDtoCommand())->withWireValidation()->generateFromArray(
                openApi: [
                    'openapi' => '3.1.0',
                    'info' => ['title' => 'T', 'version' => '1.0.0'],
                    'paths' => ['/pets' => ['post' => [
                        'requestBody' => ['content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/CreatePet']]]],
                        'responses' => ['200' => ['description' => 'ok']],
                    ]]],
                    'components' => ['schemas' => [
                        'CreatePet' => [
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
                mode: 'yii3',
            );
            foreach (['Tag', 'CreatePet'] as $class) {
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

    public function testAValidBodyReachesTheActionAsBefore(): void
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

    public function testAKeyTheHydratorNeverSeesIsRefusedOnlyWithTheRecipe(): void
    {
        $body = '{"name":"Rex","tag":{"id":1,"colour":1}}';

        $this->assertSame([200, ['name' => 'Rex']], $this->handle(body: $body, withRecipe: false), 'the stock flow drops the key');
        $this->assertSame(422, $this->handle(body: $body, withRecipe: true)[0]);
    }

    /**
     * The status and the decoded JSON of the response to `POST /pets`.
     *
     * @return array{0: int, 1: mixed}
     */
    private function handle(string $body, bool $withRecipe): array
    {
        $factory = new Psr17Factory();
        $action = new class ($factory) implements RequestHandlerInterface {
            public function __construct(
                private readonly Psr17Factory $factory,
            ) {
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $payload = json_decode((string)$request->getBody(), true);
                $class = 'Yii3RequestBodyRecipe\CreatePet';
                $input = (new Yii3Container())->hydrateValidatedInput(class: $class, payload: is_array($payload) ? $payload : []);
                $result = $input->getValidationResult();
                if ($result === null || !$result->isValid()) {
                    return $this->factory->createResponse(422);
                }
                $response = $this->factory->createResponse(200);
                $response->getBody()->write((string)json_encode(['name' => $input->getName()]));

                return $response;
            }
        };
        $request = $factory->createServerRequest('POST', '/pets')
            ->withHeader('Content-Type', 'application/json')
            ->withBody($factory->createStream($body));
        if ($withRecipe) {
            $middlewareClass = ReadmeRecipe::load(
                readme: 'README.yii3.md',
                heading: '## Judging the body as the client sent it',
                className: 'OpenApiRequestBodyMiddleware',
            );
            $middleware = new $middlewareClass(self::NAMESPACE . '\CreatePet', $factory);
            $this->assertInstanceOf(MiddlewareInterface::class, $middleware);
            $response = $middleware->process($request, $action);
        } else {
            $response = $action->handle($request);
        }

        return [$response->getStatusCode(), json_decode((string)$response->getBody(), true)];
    }
}
