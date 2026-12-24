<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Runtime;

use BackedEnum;
use FilesystemIterator;
use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Service\DtoDeserializer;
use OpenapiPhpDtoGenerator\Service\DtoNormalizer;
use OpenapiPhpDtoGenerator\Service\DtoServiceSupport;
use OpenapiPhpDtoGenerator\Tests\OutputDirectory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use stdClass;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Yaml\Yaml;

final class GenerateDtoCommandTest extends TestCase
{
    private GenerateDtoCommand $generator;
    private string $outputDirectory;

    protected function setUp(): void
    {
        $this->generator = new GenerateDtoCommand();
        $this->outputDirectory = OutputDirectory::of(__DIR__ . '/output');

        if (!is_dir($this->outputDirectory)) {
            mkdir($this->outputDirectory, 0o755, true);
        }
    }

    protected function tearDown(): void
    {
        if (is_dir($this->outputDirectory)) {
            $this->deleteDirectory($this->outputDirectory);
        }
    }

    /**
     * The three sentences a MISTYPED invocation gets, pinned.
     *
     * All three are reachable by an ordinary slip — a `--ref-namespace` whose `--ref` was forgotten, a
     * `$ref` to a path that does not exist, a referenced file that is not a document — and none of them
     * was covered. An error message nothing asserts is free to drift: the condition can invert, the
     * name can drop out of the sentence, the throw can be deleted with the branch that raised it, and
     * the suite stays green because a passing generation never reaches any of it.
     *
     * The filesystem failures beside them in the same file (`Cannot create directory`, `Cannot read
     * file`) are deliberately NOT pinned here: reaching them means making the filesystem fail, which
     * is brittle and OS-dependent, and they are guards rather than answers to a document.
     */
    public function testAMissingRefForARefNamespaceIsReported(): void
    {
        // Through the console the failure is an exit code and a sentence, not an exception: the
        // command catches it and renders it, which is what a user actually sees.
        $commandTester = new CommandTester(new GenerateDtoCommand());

        $exitCode = $commandTester->execute([
            '--file' => __DIR__ . '/../../OpenApiExamples/example-3.0.yaml',
            '--directory' => $this->outputDirectory,
            '--namespace' => 'RefNsProbe',
            '--ref-namespace' => ['absent.yaml=Some\Namespace'],
        ]);

        $this->assertNotSame(0, $exitCode, 'a --ref-namespace with no --ref is a failure');
        $this->assertStringContainsString(
            needle: '--ref-namespace for "absent.yaml" requires a matching --ref.',
            haystack: $commandTester->getDisplay(),
        );
    }

    public function testARefToAMissingFileIsReported(): void
    {
        $spec = $this->outputDirectory . '/missing-ref.yaml';
        file_put_contents(filename: $spec, data: implode(separator: "\n", array: [
            'openapi: 3.1.0',
            'info: { title: T, version: 1.0.0 }',
            'components:',
            '  schemas:',
            '    Probe:',
            "      \$ref: './nowhere.yaml#/components/schemas/Other'",
            '',
        ]));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/Referenced OpenAPI file not found: /');

        $this->generator->generateFromFile($spec, $this->outputDirectory . '/gen', 'MissingRefProbe');
    }

    public function testAReferencedFileThatIsNotADocumentIsReported(): void
    {
        $scalar = $this->outputDirectory . '/scalar.yaml';
        file_put_contents($scalar, "just a string\n");

        $spec = $this->outputDirectory . '/scalar-ref.yaml';
        file_put_contents(filename: $spec, data: implode(separator: "\n", array: [
            'openapi: 3.1.0',
            'info: { title: T, version: 1.0.0 }',
            'components:',
            '  schemas:',
            '    Probe:',
            "      \$ref: './scalar.yaml#/components/schemas/Other'",
            '',
        ]));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/OpenAPI root must be an object\/array in /');

        $this->generator->generateFromFile($spec, $this->outputDirectory . '/gen', 'ScalarRefProbe');
    }

    private function deleteDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $entries = scandir($dir);
        if ($entries === false) {
            return;
        }

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $path = $dir . DIRECTORY_SEPARATOR . $entry;

            if (is_dir($path)) {
                $this->deleteDirectory($path);
            } else {
                unlink($path);
            }
        }

        rmdir($dir);
    }

    public function testPathAndQueryParameters(): void
    {
        $openApi = Yaml::parseFile(__DIR__ . '/../fixtures/test-all-features.yaml');
        $count = $this->generator->generateFromArray($openApi, $this->outputDirectory, 'TestNamespace');

        $this->assertGreaterThan(0, $count);

        // Check that query params DTO was generated
        $queryParamsFile = $this->outputDirectory . '/UsersPostsGetQueryParams.php';
        $this->assertFileExists($queryParamsFile);

        $content = file_get_contents($queryParamsFile);
        $this->assertStringContainsString('class UsersPostsGetQueryParams', $content);
        $this->assertStringContainsString('implements GeneratedDtoInterface', $content);
        $this->assertStringContainsString('use OpenapiPhpDtoGenerator\Contract\GeneratedDtoInterface;', $content);
        $this->assertStringContainsString('private readonly int $userId', $content);
        $this->assertStringContainsString('private readonly string $postId', $content);
        // A parameter with a default always has a value: no null in its type (2.15.169).
        $this->assertStringContainsString('private readonly int $page', $content);
        $this->assertStringContainsString('private readonly int|UnsetValue|null $limit', $content);
        $this->assertStringContainsString('public function getUserId(): int', $content);
        $this->assertStringContainsString('public function getPostId(): string', $content);
        $this->assertStringContainsString('public function getPage(): int', $content);
        $this->assertStringContainsString('public function getLimit(): ?int', $content);
        $this->assertStringContainsString('public function isUserIdProvided(): bool', $content);
        $this->assertStringContainsString('public function isPostIdProvided(): bool', $content);
        $this->assertStringContainsString('public function isPageProvided(): bool', $content);
        $this->assertStringContainsString('public function isLimitProvided(): bool', $content);
        $this->assertStringContainsString('return $this->userIdProvided;', $content);
        $this->assertStringContainsString('return $this->pageProvided;', $content);
        $this->assertStringContainsString('$this->userIdProvided = true;', $content);
        $this->assertStringContainsString('$this->postIdProvided = true;', $content);
        // page is an optional query param WITH a default — its presence cannot be inferred
        // from the constructor default, so the flag starts false (deserializer sets it true
        // when the value is actually present), not unconditionally true.
        $this->assertStringContainsString('$this->pageProvided = false;', $content);
        $this->assertStringContainsString('$this->limitProvided = $limit !== UnsetValue::UNSET;', $content);
        // Parameter-bound fields (path/query/header/cookie) are request transport, not
        // response payload — they must not appear in toArray() output at all.
        $this->assertStringNotContainsString("\$result['limit']", $content);
        $this->assertStringNotContainsString("\$result['userId']", $content);
        $this->assertStringContainsString("'in' => 'query',\n                'providedGetter' => 'isLimitProvided',", $content);
        $this->assertStringContainsString("'in' => 'path',\n                'providedGetter' => 'isUserIdProvided',", $content);
    }

    public function testParameterStyleMetadataIsEmitted(): void
    {
        $openApi = Yaml::parseFile(__DIR__ . '/../fixtures/parameter-style.yaml');
        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'StyleNamespace');

        $content = (string)file_get_contents($this->outputDirectory . '/SearchGetQueryParams.php');

        $this->assertStringContainsString('public static function getParameterStyles(): array', $content);
        $this->assertStringContainsString("\$styles['tags'] = ['style' => 'form', 'explode' => false];", $content);
        $this->assertStringContainsString(
            needle: "\$styles['codes'] = ['style' => 'spaceDelimited', 'explode' => false];",
            haystack: $content,
        );
        $this->assertStringContainsString("\$styles['ids'] = ['style' => 'pipeDelimited', 'explode' => false];", $content);
        // explode defaults to true for the form style when omitted.
        $this->assertStringContainsString("\$styles['exploded'] = ['style' => 'form', 'explode' => true];", $content);
    }

    public function testMatrixLabelAndDeepObjectStyleMetadataIsEmitted(): void
    {
        $openApi = [
            'openapi' => '3.0.3',
            'info' => ['title' => 'Styles', 'version' => '1.0.0'],
            'paths' => [
                '/styles/{ids}/{meta}' => [
                    'get' => [
                        'parameters' => [
                            [
                                'name' => 'ids',
                                'in' => 'path',
                                'required' => true,
                                'style' => 'matrix',
                                'explode' => false,
                                'schema' => [
                                    'type' => 'array',
                                    'items' => ['type' => 'integer'],
                                ],
                            ],
                            [
                                'name' => 'meta',
                                'in' => 'path',
                                'required' => true,
                                'style' => 'label',
                                'explode' => true,
                                'schema' => [
                                    'type' => 'object',
                                    'additionalProperties' => ['type' => 'string'],
                                ],
                            ],
                            [
                                'name' => 'filter',
                                'in' => 'query',
                                'style' => 'deepObject',
                                'schema' => [
                                    'type' => 'object',
                                    'additionalProperties' => ['type' => 'string'],
                                ],
                            ],
                            [
                                'name' => 'reserved',
                                'in' => 'query',
                                'allowReserved' => true,
                                'schema' => [
                                    'type' => 'string',
                                ],
                            ],
                            [
                                'name' => 'emptyValue',
                                'in' => 'query',
                                'allowEmptyValue' => true,
                                'schema' => [
                                    'type' => 'string',
                                ],
                            ],
                            [
                                'name' => 'noEmptyValue',
                                'in' => 'query',
                                'allowEmptyValue' => false,
                                'schema' => [
                                    'type' => 'string',
                                ],
                            ],
                        ],
                        'responses' => ['200' => ['description' => 'ok']],
                    ],
                ],
            ],
        ];

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'StyleNamespace');

        $content = (string)file_get_contents($this->outputDirectory . '/StylesGetQueryParams.php');

        $this->assertStringContainsString("\$styles['ids'] = ['style' => 'matrix', 'explode' => false];", $content);
        $this->assertStringContainsString("\$styles['meta'] = ['style' => 'label', 'explode' => true];", $content);
        $this->assertStringContainsString("\$styles['filter'] = ['style' => 'deepObject', 'explode' => true];", $content);
        $this->assertStringContainsString('public static function getParameterAllowReserved(): array', $content);
        $this->assertStringContainsString("\$allowReserved['reserved'] = true;", $content);
        $this->assertStringContainsString('public static function getParameterAllowEmptyValue(): array', $content);
        $this->assertStringContainsString("\$allowEmptyValue['emptyValue'] = true;", $content);
        // Tri-state: an explicit `false` is emitted too, silence stays out of the map.
        $this->assertStringContainsString("\$allowEmptyValue['noEmptyValue'] = false;", $content);
        $this->assertStringNotContainsString("\$allowEmptyValue['reserved']", $content);
    }

    public function testDereferencesComponentRequestBodiesAndResponses(): void
    {
        $openApi = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => [
                '/orders' => [
                    'post' => [
                        'operationId' => 'createOrder',
                        'requestBody' => ['$ref' => '#/components/requestBodies/OrderBody'],
                        'responses' => [
                            '200' => ['$ref' => '#/components/responses/OrderCreated'],
                            // A component that is itself a reference must be followed too.
                            '201' => ['$ref' => '#/components/responses/OrderCreatedAlias'],
                        ],
                    ],
                ],
            ],
            'components' => [
                'requestBodies' => [
                    'OrderBody' => [
                        'content' => [
                            'application/json' => [
                                'schema' => [
                                    'type' => 'object',
                                    'required' => ['sku'],
                                    'properties' => ['sku' => ['type' => 'string', 'minLength' => 3]],
                                ],
                            ],
                        ],
                    ],
                ],
                'responses' => [
                    'OrderCreated' => [
                        'description' => 'created',
                        'content' => [
                            'application/json' => [
                                'schema' => ['type' => 'object', 'properties' => ['id' => ['type' => 'integer']]],
                            ],
                        ],
                    ],
                    'OrderCreatedAlias' => ['$ref' => '#/components/responses/OrderCreated'],
                ],
            ],
        ];

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'RefComponents');

        // Before this was resolved, a referenced body/response produced no DTO at all.
        $this->assertFileExists($this->outputDirectory . '/OrdersPostRequest.php');
        $this->assertFileExists($this->outputDirectory . '/Orders200.php');
        $this->assertFileExists($this->outputDirectory . '/Orders201.php');

        $request = (string)file_get_contents($this->outputDirectory . '/OrdersPostRequest.php');
        $this->assertStringContainsString('$sku', $request);
        $this->assertStringContainsString("'minLength' => 3", $request);

        $this->assertStringContainsString('$id', (string)file_get_contents($this->outputDirectory . '/Orders200.php'));
    }

    public function testParameterObjectAnnotationsReachTheGeneratedDto(): void
    {
        $openApi = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => [
                '/legacy' => [
                    'get' => [
                        'operationId' => 'legacy',
                        'parameters' => [
                            [
                                // deprecated/description/example sit on the Parameter Object here,
                                // not inside its schema — they used to be dropped entirely.
                                'name' => 'old',
                                'in' => 'query',
                                'deprecated' => true,
                                'description' => 'Old filter',
                                'example' => 'abc',
                                'schema' => ['type' => 'string'],
                            ],
                            [
                                'name' => 'kept',
                                'in' => 'query',
                                'description' => 'Parameter description',
                                // The schema's own annotation wins over the parameter's.
                                'schema' => ['type' => 'string', 'description' => 'Schema description'],
                            ],
                        ],
                        'responses' => ['200' => ['description' => 'ok']],
                    ],
                ],
            ],
        ];

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'ParamDocs');

        $content = (string)file_get_contents($this->outputDirectory . '/LegacyGetQueryParams.php');

        $this->assertStringContainsString('@param string|UnsetValue|null $old Old filter Example: abc', $content);
        $this->assertStringContainsString('@deprecated', $content);
        $this->assertStringContainsString('Schema description', $content);
        $this->assertStringNotContainsString('Parameter description', $content);
    }

    public function testWebhookPathItemsProduceDtosLikePaths(): void
    {
        $openApi = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'webhooks' => [
                'newPet' => [
                    'post' => [
                        'operationId' => 'newPetHook',
                        'parameters' => [
                            ['name' => 'signature', 'in' => 'header', 'required' => true, 'schema' => ['type' => 'string']],
                        ],
                        'requestBody' => [
                            'content' => [
                                'application/json' => [
                                    'schema' => [
                                        'type' => 'object',
                                        'required' => ['id'],
                                        'properties' => ['id' => ['type' => 'integer', 'minimum' => 1]],
                                    ],
                                ],
                            ],
                        ],
                        'responses' => [
                            '200' => [
                                'description' => 'ok',
                                'content' => [
                                    'application/json' => [
                                        'schema' => ['type' => 'object', 'properties' => ['ack' => ['type' => 'boolean']]],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
            // A path of the same name must keep its own classes.
            'paths' => [
                '/newPet' => [
                    'post' => [
                        'operationId' => 'createPet',
                        'requestBody' => [
                            'content' => [
                                'application/json' => [
                                    'schema' => ['type' => 'object', 'properties' => ['name' => ['type' => 'string']]],
                                ],
                            ],
                        ],
                        'responses' => ['200' => ['description' => 'ok']],
                    ],
                ],
            ],
        ];

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'WebhookNs');

        // A webhook is an incoming request, so it gets the same DTO set as a path operation.
        $this->assertFileExists($this->outputDirectory . '/WebhookNewPetPostRequest.php');
        $this->assertFileExists($this->outputDirectory . '/WebhookNewPet200.php');
        $this->assertFileExists($this->outputDirectory . '/WebhookNewPetPostQueryParams.php');
        $this->assertFileExists($this->outputDirectory . '/NewPetPostRequest.php');

        $request = (string)file_get_contents($this->outputDirectory . '/WebhookNewPetPostRequest.php');
        $this->assertStringContainsString('Route: POST webhook:newPet', $request);
        $this->assertStringContainsString("'minimum' => 1", $request);

        $params = (string)file_get_contents($this->outputDirectory . '/WebhookNewPetPostQueryParams.php');
        $this->assertStringContainsString('$signature', $params);
    }

    public function testCallbackPathItemsProduceDtos(): void
    {
        $callbackOperation = static fn(string $property, int $minLength): array => [
            'post' => [
                'requestBody' => [
                    'content' => [
                        'application/json' => [
                            'schema' => [
                                'type' => 'object',
                                'required' => [$property],
                                'properties' => [$property => ['type' => 'string', 'minLength' => $minLength]],
                            ],
                        ],
                    ],
                ],
                'responses' => ['200' => ['description' => 'ack']],
            ],
        ];

        $openApi = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => [
                '/subscribe' => [
                    'post' => [
                        'operationId' => 'subscribe',
                        'responses' => ['201' => ['description' => 'ok']],
                        'callbacks' => [
                            'onData' => ['{$request.body#/callbackUrl}' => $callbackOperation('event', 2)],
                        ],
                    ],
                ],
                '/watch' => [
                    'post' => [
                        'operationId' => 'watch',
                        'responses' => ['201' => ['description' => 'ok']],
                        // Same callback name, different payload: both must survive.
                        'callbacks' => [
                            'onData' => ['{$request.body#/hook}' => $callbackOperation('signal', 5)],
                        ],
                    ],
                ],
            ],
        ];

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'CallbackNs');

        $first = (string)file_get_contents($this->outputDirectory . '/CallbackOnDataPostRequest.php');
        $this->assertStringContainsString('Route: POST callback:onData', $first);
        $this->assertStringContainsString('$event', $first);

        $second = (string)file_get_contents($this->outputDirectory . '/CallbackOnData2PostRequest.php');
        $this->assertStringContainsString('$signal', $second);
        $this->assertStringContainsString("'minLength' => 5", $second);
    }

    public function testAdditionalOperationsBecomeRegularOperations(): void
    {
        $openApi = [
            'openapi' => '3.2.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => [
                '/things' => [
                    'get' => ['operationId' => 'list', 'responses' => ['200' => ['description' => 'ok']]],
                    'additionalOperations' => [
                        'QUERY' => [
                            'operationId' => 'queryThings',
                            'requestBody' => [
                                'content' => [
                                    'application/json' => [
                                        'schema' => [
                                            'type' => 'object',
                                            'required' => ['filter'],
                                            'properties' => ['filter' => ['type' => 'string', 'minLength' => 2]],
                                        ],
                                    ],
                                ],
                            ],
                            'responses' => [
                                '200' => [
                                    'description' => 'ok',
                                    'content' => [
                                        'application/json' => [
                                            'schema' => ['type' => 'object', 'properties' => ['total' => ['type' => 'integer']]],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'AdditionalOps');

        $request = (string)file_get_contents($this->outputDirectory . '/ThingsQueryRequest.php');
        $this->assertStringContainsString('Route: QUERY /things', $request);
        $this->assertStringContainsString('$filter', $request);
        $this->assertFileExists($this->outputDirectory . '/Things200.php');
    }

    public function testDocumentLevelFieldsOfOas32AreHonoured(): void
    {
        $openApi = [
            'openapi' => '3.2.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            '$self' => 'https://example.com/api/openapi.yaml',
            'paths' => [
                '/orders' => [
                    'post' => [
                        'operationId' => 'createOrder',
                        // The media type object itself is a reusable component (3.2).
                        'requestBody' => ['content' => ['application/json' => ['$ref' => '#/components/mediaTypes/OrderJson']]],
                        'responses' => [
                            '200' => [
                                'description' => 'ok',
                                'content' => [
                                    'application/json' => [
                                        // Self-addressing absolute ref: resolves against this document.
                                        'schema' => ['$ref' => 'https://example.com/api/openapi.yaml#/components/schemas/Order'],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
            'components' => [
                'mediaTypes' => [
                    'OrderJson' => [
                        'schema' => [
                            'type' => 'object',
                            'required' => ['sku'],
                            // 3.2 example variant, used when no plain `example` exists.
                            'properties' => ['sku' => ['type' => 'string', 'minLength' => 3, 'serializedExample' => 'ABC-1']],
                        ],
                    ],
                ],
                'schemas' => ['Order' => ['type' => 'object', 'properties' => ['id' => ['type' => 'integer']]]],
            ],
        ];

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'DocFields');

        $request = (string)file_get_contents($this->outputDirectory . '/OrdersPostRequest.php');
        $this->assertStringContainsString('$sku', $request);
        $this->assertStringContainsString('Example: ABC-1', $request);
        $this->assertFileExists($this->outputDirectory . '/Order.php');
        $this->assertSame([], $this->generator->getGenerationWarnings());
    }

    public function testUnknownJsonSchemaDialectIsReportedAsAWarning(): void
    {
        $spec = static fn(?string $dialect): array => array_filter(array: [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'jsonSchemaDialect' => $dialect,
            'components' => ['schemas' => ['A' => ['type' => 'object', 'properties' => ['x' => ['type' => 'string']]]]],
        ], callback: static fn(mixed $value): bool => $value !== null);

        $this->generator->generateFromArray($spec('https://example.com/custom/dialect'), $this->outputDirectory, 'DialectUnknown');
        $warnings = $this->generator->getGenerationWarnings();
        $this->assertCount(1, $warnings);
        $this->assertStringContainsString('Unknown jsonSchemaDialect', $warnings[0]);

        // The standard dialect (and an absent one) generate silently.
        $this->generator->generateFromArray($spec('https://spec.openapis.org/oas/3.1/dialect/base'), $this->outputDirectory, 'DialectKnown');
        $this->assertSame([], $this->generator->getGenerationWarnings());
    }

    /**
     * `{$ref: Shape, required: [bee]}` names a key neither the reference nor the keywords beside it
     * declare, so its class could never hold it — generation stops (a warning until 2.15.168). A name
     * the referenced schema does declare generates silently.
     */
    public function testARequiredNameBesideAReferenceThatNoSchemaDeclaresStopsGeneration(): void
    {
        $spec = static fn(string $required): array => [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'Shape' => ['type' => 'object', 'properties' => ['ant' => ['type' => 'boolean']]],
                'Probe' => ['type' => 'object', 'properties' => ['owl' => ['$ref' => '#/components/schemas/Shape', 'required' => [$required]]]],
            ]],
        ];

        try {
            $this->generator->generateFromArray($spec('bee'), $this->outputDirectory, 'RequiredBesideRef');
            $this->fail('A class requiring a name it does not declare was generated.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('"ProbeOwl"', $exception->getMessage());
            $this->assertStringContainsString('"bee"', $exception->getMessage());
        }

        $this->generator->generateFromArray($spec('ant'), $this->outputDirectory, 'RequiredBesideRefDeclared');
        $this->assertSame([], $this->generator->getGenerationWarnings());
    }

    /**
     * `required: [аdmin]` with a Cyrillic first letter beside a declared `admin` stops generation like any
     * undeclared name, and the message says why two identical-looking words differ.
     */
    public function testARequiredNameSpelledWithALookalikeLetterIsNamedAsSuch(): void
    {
        try {
            $this->generator->generateFromArray(openApi: [
                'openapi' => '3.1.0',
                'info' => ['title' => 'T', 'version' => '1.0.0'],
                'components' => ['schemas' => [
                    'Probe' => ['type' => 'object', 'required' => ["\u{0430}dmin"], 'properties' => ['admin' => ['type' => 'boolean']]],
                ]],
            ], outputDirectory: $this->outputDirectory, namespace: 'RequiredLookalike');
            $this->fail('A class requiring a lookalike of its own property was generated.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString(
                needle: "\"\u{0430}dmin\" (reads like the declared \"admin\": \"\u{0430}\" (U+0430) for \"a\")",
                haystack: $exception->getMessage(),
            );
        }
    }

    /**
     * A relative `$ref` inside an `allOf` resolves against the file that WROTE it, in every mode.
     *
     * `sub/child.yaml` naming `../common/base.yaml#/…` means a sibling of `sub/`. yii3 mode resolved it
     * from the ROOT document instead and generation died with `Referenced OpenAPI file not found` — a
     * regression introduced in 2.15.12 with the helper that merges an `allOf` class schema, and invisible
     * until a three-file fixture existed to show it. Runtime always used the owning file, which is why
     * only one mode broke.
     *
     * @param string $mode the generation mode under test
     */
    #[DataProvider('modeProvider')]
    public function testARelativeRefInsideAllOfResolvesAgainstItsOwnFile(string $mode): void
    {
        $target = $this->outputDirectory . '/ExtAllOf' . ucfirst(str_replace('-', '', $mode));
        if (!is_dir($target)) {
            mkdir($target, 0o755, true);
        }

        $count = $this->generator->generateFromFile(
            filePath: __DIR__ . '/../fixtures/external-ref-allof/root.yaml',
            outputDirectory: $target,
            namespace: 'ExtAllOf' . ucfirst(str_replace('-', '', $mode)),
            mode: $mode,
        );

        $this->assertGreaterThan(0, $count, $mode . ': generation must produce classes');

        $holder = (string)file_get_contents($target . '/Holder.php');
        $this->assertMatchesRegularExpression('/readonly \??Cat \$cat/', $holder, $mode);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function modeProvider(): array
    {
        return [
            'runtime' => ['runtime'],
            'symfony' => ['symfony'],
            'laravel' => ['laravel'],
            'laravel-data' => ['laravel-data'],
            'yii3' => ['yii3'],
        ];
    }

    /**
     * A `discriminator` without an explicit `mapping` builds the implicit one instead of refusing.
     *
     * OAS says the implicit value for each member is the schema NAME the `$ref` points at, and documents
     * lean on that — spelling `mapping` out is the exception. Refusing an absent mapping stopped
     * generation dead with `Discriminator mapping must be a non-empty map`, on a document that is valid.
     * An explicit mapping still wins, and a hand-written EMPTY one is still an error: it says no member
     * matches anything.
     */
    public function testADiscriminatorWithoutMappingUsesTheSchemaNames(): void
    {
        $target = $this->outputDirectory . '/ImplicitDisc';
        if (!is_dir($target)) {
            mkdir($target, 0o755, true);
        }

        $this->generator->generateFromArray(
            openApi: [
                'openapi' => '3.1.0',
                'info' => ['title' => 'T', 'version' => '1.0.0'],
                'components' => ['schemas' => [
                    'Cat' => [
                        'type' => 'object',
                        'required' => ['kind'],
                        'properties' => ['kind' => ['type' => 'string'], 'meow' => ['type' => 'string']],
                    ],
                    'Dog' => [
                        'type' => 'object',
                        'required' => ['kind'],
                        'properties' => ['kind' => ['type' => 'string'], 'bark' => ['type' => 'string']],
                    ],
                    'Pet' => [
                        'oneOf' => [
                            ['$ref' => '#/components/schemas/Cat'],
                            ['$ref' => '#/components/schemas/Dog'],
                        ],
                        'discriminator' => ['propertyName' => 'kind'],
                    ],
                    'Holder' => [
                        'type' => 'object',
                        'required' => ['pet'],
                        'properties' => ['pet' => ['$ref' => '#/components/schemas/Pet']],
                    ],
                ]],
            ],
            outputDirectory: $target,
            namespace: 'ImplicitDisc',
        );

        $this->assertFileExists($target . '/Cat.php');
        $this->assertFileExists($target . '/Dog.php');
        $this->assertNull($this->lintError($target . '/Pet.php'));

        // The members are selectable by their own schema names, which is what the implicit mapping is.
        $pet = (string)file_get_contents($target . '/Pet.php');
        $this->assertStringContainsString('kind', $pet);
        $holder = (string)file_get_contents($target . '/Holder.php');
        $this->assertStringContainsString('Pet', $holder);
    }

    /**
     * A 3.1 multi-type that includes a non-scalar collapses to `mixed`, because `string|mixed` is a
     * COMPILE error.
     *
     * `type: [string, object]` produced `public readonly string|mixed $v` — PHP refuses `mixed` inside a
     * union, so the generated file could not be loaded at all. Not a wrong check: a fatal. `mixed`
     * already admits every member, so nothing is lost but the narrower declaration, and the unions that
     * ARE legal keep it — which is the half that says the collapse did not overshoot.
     */
    public function testAMultiTypeWithANonScalarCollapsesToMixedRatherThanEmittingAFatal(): void
    {
        foreach ([
            'object member' => [['string', 'object'], 'mixed'],
            'array member' => [['string', 'array'], 'string|array'],
            'scalars only' => [['string', 'integer'], 'string|int'],
        ] as $case => [$type, $expectedDeclaration]) {
            $target = $this->outputDirectory . '/MultiType' . preg_replace('/\W/', '', $case);
            if (!is_dir($target)) {
                mkdir($target, 0o755, true);
            }

            $this->generator->generateFromArray(
                openApi: [
                    'openapi' => '3.1.0',
                    'info' => ['title' => 'T', 'version' => '1.0.0'],
                    'components' => ['schemas' => [
                        'Probe' => [
                            'type' => 'object',
                            'required' => ['v'],
                            'properties' => ['v' => ['type' => $type]],
                        ],
                    ]],
                ],
                outputDirectory: $target,
                namespace: 'MultiType' . preg_replace('/\W/', '', $case),
            );

            $source = (string)file_get_contents($target . '/Probe.php');
            $this->assertMatchesRegularExpression(
                pattern: '/readonly ' . preg_quote($expectedDeclaration, '/') . ' \$v/',
                string: $source,
                message: $case,
            );
            $this->assertNull($this->lintError($target . '/Probe.php'), $case . ': the file must parse');
        }
    }

    /**
     * The inline ceiling is reported, and the cycle guard deliberately is not.
     *
     * Everything past the ceiling is accepted unchecked, and the generated code does not mention those
     * levels at all — so without a word at generation time a consumer whose document is that deep has
     * nothing to notice. Measured before the warning was written: across the corpus and the whole test
     * suite the ceiling is reached ZERO times and the cycle guard 107, so this fires only where it says
     * something, and a recursive schema — which has no finite inline form and nothing to act on —
     * generates as silently as it did.
     */
    public function testTheInlineCeilingIsWarnedAboutAndTheCycleGuardIsNot(): void
    {
        $chain = [];
        for ($level = 0; $level <= 7; $level++) {
            $properties = ['code' => ['type' => 'string', 'minLength' => 10 + $level]];
            if ($level < 7) {
                $properties['next'] = ['type' => 'array', 'items' => ['oneOf' => [
                    ['$ref' => '#/components/schemas/L' . ($level + 1)],
                    ['type' => 'boolean'],
                ]]];
            }
            $chain['L' . $level] = ['type' => 'object', 'required' => ['code'], 'properties' => $properties];
        }
        $chain['Root'] = ['type' => 'object', 'required' => ['chain'], 'properties' => [
            'chain' => ['type' => 'array', 'items' => ['oneOf' => [['$ref' => '#/components/schemas/L0'], ['type' => 'boolean']]]],
        ]];

        $this->generator->generateFromArray(
            openApi: ['openapi' => '3.1.0', 'info' => ['title' => 'T', 'version' => '1.0.0'], 'components' => ['schemas' => $chain]],
            outputDirectory: $this->outputDirectory,
            namespace: 'CeilingWarned',
        );

        $warnings = $this->generator->getGenerationWarnings();
        $joined = implode("\n", $warnings);

        // One per CUT POINT, not one per document. Every component here is also a class of its own, and
        // each one re-enters the chain from itself — so the ceiling falls on L5 counting from `Root`,
        // on L6 counting from `L1`, and on L7 counting from `L2`. Each is a real place where checks
        // stop, and naming only the first would hide the other two.
        $this->assertCount(3, $warnings);
        $this->assertStringContainsString('reached the 5-hop inline limit', $joined);
        $this->assertStringContainsString('is accepted', $joined, 'what it costs the consumer');
        foreach (['L5', 'L6', 'L7'] as $cut) {
            $this->assertStringContainsString('#/components/schemas/' . $cut, $joined, 'the level that was cut');
        }
        $this->assertStringNotContainsString(
            needle: '#/components/schemas/L4',
            haystack: $joined,
            message: 'a level still within the ceiling is not a cut point',
        );

        // The same shape, self-referential: stopped by the repeat limit, and that is not news.
        $this->generator->generateFromArray(
            openApi: [
                'openapi' => '3.1.0',
                'info' => ['title' => 'T', 'version' => '1.0.0'],
                'components' => ['schemas' => [
                    'Loop' => ['type' => 'object', 'required' => ['code'], 'properties' => [
                        'code' => ['type' => 'string', 'minLength' => 2],
                        'kids' => ['type' => 'array', 'items' => ['oneOf' => [['$ref' => '#/components/schemas/Loop'], ['type' => 'boolean']]]],
                    ]],
                    'LoopRoot' => ['type' => 'object', 'required' => ['loops'], 'properties' => [
                        'loops' => ['type' => 'array', 'items' => ['oneOf' => [['$ref' => '#/components/schemas/Loop'], ['type' => 'boolean']]]],
                    ]],
                ]],
            ],
            outputDirectory: $this->outputDirectory,
            namespace: 'CycleSilent',
        );

        $this->assertSame([], $this->generator->getGenerationWarnings());
    }

    /**
     * A schema NAMED like a class the emitted code uses is named at build time, per mode.
     *
     * The generator carries a PHP type as a short name, so `UploadedFile` — what `format: binary`
     * resolves to — and a component schema of that name become the same string, and the emitted file
     * either refuses to load (`use X;` beside `class X`) or types the property with the library's class
     * and takes a TypeError for the payload. Neither is visible from the document, so the collision
     * stops generation (5.3.14; a warning before, over files that never loaded) instead of being
     * discovered at request time.
     *
     * Mode-specific on purpose: `UnsetValue` means nothing in Laravel mode, and laravel-data resolves
     * its OWN imports against the document (`libraryClassRef()`), so `Data` is safe there.
     */
    #[DataProvider('collidingSchemaNameProvider')]
    public function testASchemaNamedLikeAClassTheEmittedCodeUsesIsRefused(
        string $schemaName,
        string $mode,
        bool $expectedRefusal,
    ): void {
        if ($expectedRefusal) {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessageMatches('/Schema "' . $schemaName . '" is generated as class ' . $schemaName . ', .* in ' . $mode . ' mode\..*Nothing was generated\./');
        }
        $this->generator->generateFromArray(
            openApi: [
                'openapi' => '3.1.0',
                'info' => ['title' => 'T', 'version' => '1.0.0'],
                'components' => ['schemas' => [
                    'Holder' => [
                        'type' => 'object',
                        'required' => ['it'],
                        'properties' => ['it' => ['$ref' => '#/components/schemas/' . $schemaName]],
                    ],
                    $schemaName => [
                        'type' => 'object',
                        'required' => ['n'],
                        'properties' => ['n' => ['type' => 'integer']],
                    ],
                ]],
            ],
            outputDirectory: $this->outputDirectory,
            namespace: 'Collide' . $schemaName . str_replace('-', '', ucwords($mode, '-')),
            mode: $mode,
        );

        $collisions = array_values(array_filter(
            array: $this->generator->getGenerationWarnings(),
            callback: static fn(string $warning): bool => str_contains($warning, 'is generated as class'),
        ));

        $this->assertSame([], $collisions);
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: bool}>
     */
    public static function collidingSchemaNameProvider(): array
    {
        $cases = [];

        // `format: binary` resolves to it in every mode, so every mode has to say so.
        foreach (GenerateDtoCommand::ATTRIBUTE_MODES as $mode) {
            $cases['UploadedFile in ' . $mode . ' mode'] = ['UploadedFile', $mode, true];
        }

        // Each mode's own emitted code, and a mode that has no use for the same name.
        // runtime resolves these against the document now, so they are silent there — the same
        // bargain laravel-data has always had. The pair below proves both halves: resolved in the
        // mode that emits them, meaningless in a mode that does not.
        $cases['UnsetValue stays reserved in runtime mode'] = ['UnsetValue', 'runtime', true];
        $cases['Stringable is resolved, not warned, in runtime mode'] = ['Stringable', 'runtime', false];
        $cases['RuntimeException is resolved, not warned, in runtime mode'] = ['RuntimeException', 'runtime', false];
        $cases['UnsetValue means nothing in laravel mode'] = ['UnsetValue', 'laravel', false];
        // yii3 resolves them too now, the same way runtime does.
        $cases['Result is resolved, not warned, in yii3 mode'] = ['Result', 'yii3', false];
        $cases['Nested is resolved, not warned, in yii3 mode'] = ['Nested', 'yii3', false];
        $cases['DateTimeImmutable stays reserved in yii3 mode'] = ['DateTimeImmutable', 'yii3', true];
        $cases['Result means nothing in runtime mode'] = ['Result', 'runtime', false];
        // Symfony and Laravel resolve their own imports too now: the constraints behind `Assert` are
        // imported one by one, and the validator under an alias. ImportedClassNameCollisionTest loads them.
        $cases['Assert is resolved, not warned, in symfony mode'] = ['Assert', 'symfony', false];
        $cases['Assert means nothing in runtime mode'] = ['Assert', 'runtime', false];
        $cases['Validator is resolved, not warned, in laravel mode'] = ['Validator', 'laravel', false];
        $cases['DateTimeImmutable stays reserved in symfony mode'] = ['DateTimeImmutable', 'symfony', true];
        $cases['Data is resolved, not warned, in laravel-data mode'] = ['Data', 'laravel-data', false];
        $cases['an ordinary schema name is silent'] = ['Pet', 'laravel-data', false];

        return $cases;
    }

    public function testSwagger20DocumentIsRefusedWithAClearMessage(): void
    {
        // Swagger 2.0 models payloads differently (definitions, in: body/formData,
        // collectionFormat); reading it as 3.x used to yield an empty DTO instead of an error.
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/Swagger 2\.0 documents are not supported/');

        $this->generator->generateFromArray(openApi: [
            'swagger' => '2.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'definitions' => ['Pet' => ['type' => 'object', 'properties' => ['name' => ['type' => 'string']]]],
        ], outputDirectory: $this->outputDirectory, namespace: 'Swagger2');
    }

    public function testMissingOrFutureOpenApiVersionOnlyWarns(): void
    {
        $schemas = ['components' => ['schemas' => ['A' => ['type' => 'object', 'properties' => ['x' => ['type' => 'string']]]]]];

        $this->generator->generateFromArray(
            openApi: ['info' => ['title' => 'T', 'version' => '1.0.0']] + $schemas,
            outputDirectory: $this->outputDirectory,
            namespace: 'NoVersion',
        );
        $this->assertFileExists($this->outputDirectory . '/A.php');
        $this->assertStringContainsString('no "openapi" version field', $this->generator->getGenerationWarnings()[0] ?? '');

        $this->generator->generateFromArray(
            openApi: ['openapi' => '4.0.0', 'info' => ['title' => 'T', 'version' => '1.0.0']] + $schemas,
            outputDirectory: $this->outputDirectory,
            namespace: 'FutureVersion',
        );
        $this->assertStringContainsString('newer than this generator knows', $this->generator->getGenerationWarnings()[0] ?? '');
    }

    public function testGeneratesFromJsonSpecFile(): void
    {
        $json = json_encode(value: [
            'openapi' => '3.0.3',
            'info' => ['title' => 'J', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Widget' => [
                        'type' => 'object',
                        'required' => ['id'],
                        'properties' => [
                            'id' => ['type' => 'integer'],
                            'name' => ['type' => 'string'],
                        ],
                    ],
                ],
            ],
        ], flags: JSON_THROW_ON_ERROR);

        // Beside the output, not in it: the output directory is regenerated whole, and one holding the
        // document is refused.
        $specFile = sys_get_temp_dir() . '/openapi-' . bin2hex(random_bytes(4)) . '.json';
        file_put_contents($specFile, $json);

        try {
            $this->generator->generateFromFile($specFile, $this->outputDirectory, 'JsonSpecNamespace');
        } finally {
            unlink($specFile);
        }

        $widget = $this->outputDirectory . '/Widget.php';
        $this->assertFileExists($widget);
        $content = (string)file_get_contents($widget);
        $this->assertStringContainsString('class Widget', $content);
        $this->assertStringContainsString('private readonly int $id', $content);
    }

    public function testInvalidJsonSpecThrowsClearError(): void
    {
        $specFile = $this->outputDirectory . '/broken.json';
        file_put_contents($specFile, '{"openapi":"3.0.3",');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Invalid JSON in');

        $this->generator->generateFromFile($specFile, $this->outputDirectory, 'BrokenNamespace');
    }

    public function testJsonDistSuffixTakesJsonPath(): void
    {
        // openapi.json.dist must be parsed as JSON (strict errors), not silently as YAML.
        $specFile = $this->outputDirectory . '/openapi.json.dist';
        file_put_contents($specFile, '{"openapi":"3.0.3",');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Invalid JSON in');

        $this->generator->generateFromFile($specFile, $this->outputDirectory, 'DistNamespace');
    }

    public function testExternalFileDefsAreFoldedAndResolved(): void
    {
        // An external file exposes a type under JSON Schema `$defs`; the root references it via
        // `file#/$defs/X`. The external doc's `$defs` is folded into its components.schemas and
        // the cross-file pointer is rewritten, so the type resolves like a normal external ref.
        $extFile = $this->outputDirectory . '/ext-defs.yaml';
        file_put_contents(filename: $extFile, data: Yaml::dump([
            '$defs' => [
                'ExtAddress' => [
                    'type' => 'object',
                    'required' => ['city'],
                    'properties' => ['city' => ['type' => 'string']],
                ],
            ],
        ]));

        $rootFile = $this->outputDirectory . '/root.yaml';
        file_put_contents(filename: $rootFile, data: Yaml::dump([
            'openapi' => '3.1.0',
            'info' => ['title' => 'ExtDefs', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'ExtHolder' => [
                        'type' => 'object',
                        'required' => ['addr'],
                        'properties' => [
                            'addr' => ['$ref' => 'ext-defs.yaml#/$defs/ExtAddress'],
                        ],
                    ],
                ],
            ],
        ]));

        // Generate into a subdirectory so the spec files (siblings) are not cleared.
        $genDir = $this->outputDirectory . '/gen';
        $extOutDir = $genDir . '/ext';
        $commandTester = new CommandTester(new GenerateDtoCommand());
        $exitCode = $commandTester->execute([
            '--file' => $rootFile,
            '--directory' => $genDir,
            '--namespace' => 'ExtDefsNs',
            '--ref' => [$extFile . '=' . $extOutDir],
            '--ref-namespace' => [$extFile . '=ExtDefsNs\Ext'],
        ]);

        $this->assertSame(0, $exitCode);

        // The $defs entry was materialized as a real external DTO.
        $addressFile = $extOutDir . '/ExtAddress.php';
        $this->assertFileExists($addressFile);
        $this->assertStringContainsString('class ExtAddress', (string)file_get_contents($addressFile));

        // The holder imports and is typed to it (ref resolved, not dangling/inlined-empty).
        $holder = (string)file_get_contents($genDir . '/ExtHolder.php');
        $this->assertStringContainsString('use ExtDefsNs\Ext\ExtAddress;', $holder);
        $this->assertStringContainsString('ExtAddress $addr', $holder);
    }

    /**
     * The `allOf` inheritance fix, with the base class in ANOTHER namespace.
     *
     * A child of an external-file base extends a class whose file — and whose imports — are not the
     * child's. The property lookup has to walk the hierarchy to find the inherited `$sources` at all,
     * and the short name in its docblock has to be resolved against the class that DECLARES it. Get
     * either wrong and the enum items arrive as the strings `json_decode()` produced.
     */
    public function testAllOfChildOfExternalBaseHydratesInheritedEnumItems(): void
    {
        $extFile = $this->outputDirectory . '/ext-base.yaml';
        file_put_contents(filename: $extFile, data: Yaml::dump([
            'components' => ['schemas' => [
                'ExtSource' => ['type' => 'string', 'enum' => ['crimson', 'azure']],
                'ExtBase' => [
                    'type' => 'object',
                    'required' => ['sources'],
                    'properties' => [
                        'sources' => [
                            'type' => 'array',
                            'items' => ['$ref' => '#/components/schemas/ExtSource'],
                        ],
                    ],
                ],
                // A class shared through `--ref` is open for extension when its own document extends it
                // (5.4.0): every document's run then writes it alike, and another document may extend it too.
                'ExtKin' => ['allOf' => [['$ref' => '#/components/schemas/ExtBase'], ['type' => 'object']]],
            ]],
        ]));

        $rootFile = $this->outputDirectory . '/root-allof.yaml';
        file_put_contents(filename: $rootFile, data: Yaml::dump([
            'openapi' => '3.0.3',
            'info' => ['title' => 'XRef allOf', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'ChildOfBase' => ['allOf' => [
                    ['$ref' => 'ext-base.yaml#/components/schemas/ExtBase'],
                    [
                        'type' => 'object',
                        'required' => ['extra'],
                        'properties' => ['extra' => ['type' => 'integer']],
                    ],
                ]],
            ]],
        ]));

        $genDir = $this->outputDirectory . '/gen';
        $extOutDir = $genDir . '/ext';
        $commandTester = new CommandTester(new GenerateDtoCommand());
        $exitCode = $commandTester->execute([
            '--file' => $rootFile,
            '--directory' => $genDir,
            '--namespace' => 'XRefAllOfNs',
            '--ref' => [$extFile . '=' . $extOutDir],
            '--ref-namespace' => [$extFile . '=XRefAllOfExtNs'],
        ]);
        $this->assertSame(0, $exitCode);

        // Case-SENSITIVE existence check: the generator normalizes a schema name, and a case-folding
        // filesystem (macOS) would accept `Xchild.php` for an assertion spelled `XChild.php` while
        // Linux CI would not. Compare against what the directory actually lists.
        foreach ([$extOutDir => ['ExtSource.php', 'ExtBase.php'], $genDir => ['ChildOfBase.php']] as $dir => $names) {
            $listed = scandir($dir);
            $this->assertIsArray($listed);
            foreach ($names as $name) {
                $this->assertContains($name, $listed, $dir . ' must list ' . $name);
                require $dir . '/' . $name;
            }
        }

        /** @var class-string $childFqcn */
        $childFqcn = 'XRefAllOfNs\ChildOfBase';
        $this->assertSame('XRefAllOfExtNs\ExtBase', get_parent_class($childFqcn));

        $request = Request::create(
            uri: '/',
            method: 'POST',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: (string)json_encode(['sources' => ['crimson'], 'extra' => 1]),
        );
        $dto = (new DtoDeserializer())->deserialize($request, $childFqcn);

        $this->assertContainsOnlyInstancesOf('XRefAllOfExtNs\ExtSource', $dto->getSources());
    }

    public function testOptionalArrayGetterOmitsDeadUnsetGuard(): void
    {
        $openApi = [
            'openapi' => '3.0.3',
            'info' => ['title' => 'A', 'version' => '1.0.0'],
            'components' => ['schemas' => ['Bag' => [
                'type' => 'object',
                'properties' => ['tags' => ['type' => 'array', 'items' => ['type' => 'string']]],
            ]]],
        ];
        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'ArrGetterNs');

        $content = (string)file_get_contents($this->outputDirectory . '/Bag.php');

        // Array fields store in a ?array property (never the UnsetValue sentinel), so the
        // getter returns it plainly — no dead `!== UnsetValue::UNSET` guard.
        $this->assertStringContainsString('public function getTags(): ?array', $content);
        $this->assertStringContainsString('return $this->tags;', $content);
        $this->assertStringNotContainsString(
            needle: 'return $this->tags !== UnsetValue::UNSET',
            haystack: $content,
        );
    }

    public function testRequestBodyPostGeneration(): void
    {
        $openApi = Yaml::parseFile(__DIR__ . '/../fixtures/test-all-features.yaml');
        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'TestNamespace');

        // Check POST request DTO
        $postRequestFile = $this->outputDirectory . '/ArticlesPostRequest.php';
        $this->assertFileExists($postRequestFile);

        $content = file_get_contents($postRequestFile);
        $this->assertStringContainsString('class ArticlesPostRequest', $content);
        $this->assertStringContainsString('private readonly string $title', $content);
        $this->assertStringContainsString('private readonly string|UnsetValue|null $content', $content);
    }

    public function testRequestBodyPatchGeneration(): void
    {
        $openApi = Yaml::parseFile(__DIR__ . '/../fixtures/test-all-features.yaml');
        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'TestNamespace');

        // Check PATCH request DTO
        $patchRequestFile = $this->outputDirectory . '/ArticlesPatchRequest.php';
        $this->assertFileExists($patchRequestFile);

        $content = file_get_contents($patchRequestFile);
        $this->assertStringContainsString('class ArticlesPatchRequest', $content);
        $this->assertStringContainsString('private readonly string|UnsetValue|null $title', $content);
        $this->assertStringContainsString('private readonly bool|UnsetValue|null $published', $content);
    }

    public function testConstructorDocblockKeepsGenericArrayParamAndOmitsRedundantParams(): void
    {
        $openApi = [
            'openapi' => '3.0.0',
            'info' => [
                'title' => 'Docblock test',
                'version' => '1.0.0',
            ],
            'components' => [
                'schemas' => [
                    'Tag' => [
                        'type' => 'object',
                        'required' => ['name'],
                        'properties' => [
                            'name' => ['type' => 'string'],
                        ],
                    ],
                    'User' => [
                        'type' => 'object',
                        'properties' => [
                            'email' => ['type' => 'string'],
                        ],
                    ],
                    'DocblockExample' => [
                        'type' => 'object',
                        'required' => ['id', 'name', 'tags'],
                        'properties' => [
                            'id' => [
                                'type' => 'integer',
                                'description' => 'this is id',
                                'default' => 1,
                            ],
                            'name' => [
                                'type' => 'string',
                                'description' => 'this is name',
                            ],
                            'tags' => [
                                'type' => 'array',
                                'items' => ['$ref' => '#/components/schemas/Tag'],
                            ],
                            'user' => [
                                'nullable' => true,
                                'allOf' => [
                                    ['$ref' => '#/components/schemas/User'],
                                ],
                            ],
                            'types_with_ids' => [
                                'type' => 'string',
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'TestNamespace');

        $file = $this->outputDirectory . '/DocblockExample.php';
        $this->assertFileExists($file);

        $content = file_get_contents($file);
        $this->assertStringContainsString('@param int $id this is id', $content);
        $this->assertStringContainsString('@param string $name this is name', $content);
        $this->assertStringContainsString('@param array<Tag> $tags', $content);
        $this->assertStringNotContainsString('@param ?User $user', $content);
        $this->assertStringNotContainsString('@param string $types_with_ids', $content);
    }

    public function testNullableGenericArrayUsesNullableArrayTypeHintInConstructorAndProperty(): void
    {
        $openApi = [
            'openapi' => '3.0.0',
            'info' => [
                'title' => 'Nullable generic array type hints',
                'version' => '1.0.0',
            ],
            'components' => [
                'schemas' => [
                    'FilterEnumView' => [
                        'type' => 'string',
                        'enum' => ['a', 'b'],
                    ],
                    'SearchRequest' => [
                        'type' => 'object',
                        'properties' => [
                            'availableFilters' => [
                                'type' => 'array',
                                'items' => ['$ref' => '#/components/schemas/FilterEnumView'],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'TestNamespace');

        $file = $this->outputDirectory . '/SearchRequest.php';
        $this->assertFileExists($file);
        $content = file_get_contents($file);

        $this->assertStringContainsString('@param ?array<FilterEnumView> $availableFilters', $content);
        $this->assertStringContainsString('?array $availableFilters', $content);
        $this->assertStringContainsString('private ?array $availableFilters;', $content);
    }

    public function testNullableArrayItemsGenerateNullableTypeAndNullGuardInAdder(): void
    {
        $openApi = [
            'openapi' => '3.0.0',
            'info' => ['title' => 'Nullable array items', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Tag' => [
                        'type' => 'object',
                        'required' => ['name'],
                        'properties' => [
                            'name' => ['type' => 'string'],
                        ],
                    ],
                    'Container' => [
                        'type' => 'object',
                        'properties' => [
                            'tags' => [
                                'type' => 'array',
                                'items' => [
                                    '$ref' => '#/components/schemas/Tag',
                                    'nullable' => true,
                                ],
                            ],
                            'ids' => [
                                'type' => 'array',
                                'items' => ['type' => 'integer', 'nullable' => true],
                            ],
                            'names' => [
                                'type' => 'array',
                                'items' => ['type' => 'string'],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'TestNamespace');

        $file = $this->outputDirectory . '/Container.php';
        $this->assertFileExists($file);
        $content = (string)file_get_contents($file);

        // Nullable $ref item: ?array<?Tag> docblock, ?Tag adder param, null guard present
        $this->assertStringContainsString('@var ?array<?Tag>', $content);
        $this->assertStringContainsString('public function addItemToTags(?Tag $item): void', $content);
        $this->assertStringContainsString('if ($item === null)', $content);

        // Nullable scalar item: ?array<?int> docblock, ?int adder param
        $this->assertStringContainsString('@var ?array<?int>', $content);
        $this->assertStringContainsString('public function addItemToIds(?int $item): void', $content);

        // Non-nullable item: no ? prefix on item type in adder
        $this->assertStringContainsString('public function addItemToNames(string $item): void', $content);
    }

    /**
     * The array adder raises the presence flag only where that flag can still be false.
     *
     * For a REQUIRED property the constructor assigns `true` unconditionally, so the adder's
     * `if (!$this->xProvided)` could never fire — dead code in every generated DTO carrying a
     * required array. An OPTIONAL one derives the flag from the UnsetValue sentinel and can genuinely
     * still be false when an item is added, so its guard stays.
     */
    public function testArrayAdderRaisesPresenceFlagOnlyWhenItCanStillBeFalse(): void
    {
        $openApi = [
            'openapi' => '3.0.0',
            'info' => ['title' => 'Test', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Container' => [
                        'type' => 'object',
                        'required' => ['musts'],
                        'properties' => [
                            'musts' => ['type' => 'array', 'items' => ['type' => 'string']],
                            'maybes' => ['type' => 'array', 'items' => ['type' => 'string']],
                        ],
                    ],
                ],
            ],
        ];

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'TestNamespace');

        $content = (string)file_get_contents($this->outputDirectory . '/Container.php');

        $this->assertStringContainsString('$this->mustsProvided = true;', $content);
        $this->assertStringNotContainsString('if (!$this->mustsProvided) {', $content);
        $this->assertStringContainsString('if (!$this->maybesProvided) {', $content);
    }

    /**
     * A path template and its `in: path` parameters disagreeing is reported, from all three angles.
     *
     * The shape that prompted it:
     *
     *     /warehouse/{shelfId}/{?cursor}
     *       - { in: path, name: cursor, required: false }
     *
     * `{?cursor}` is not OpenAPI path templating — that spelling is RFC 6570 query expansion, which
     * `paths` does not use — so the placeholder is literally named `?cursor` and no router fills it.
     * Meanwhile `cursor` was emitted as a REQUIRED path property, because a path parameter is
     * required whether or not the document says so. Every request to that endpoint would fail on a
     * parameter that cannot arrive, and generation said nothing at all.
     *
     * Nothing about the emitted class changes: making the property nullable from a careless
     * `required: false` would have the DTO lie in the other direction. Only the silence is fixed.
     *
     * @param array<int, array<string, mixed>> $parameters
     */
    #[DataProvider('pathParameterMismatchProvider')]
    public function testAPathTemplateDisagreeingWithItsParametersIsReported(
        string $path,
        array $parameters,
        int $expectedWarnings,
        ?string $expectedText,
    ): void {
        $openApi = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => [$path => ['get' => [
                'parameters' => $parameters,
                'responses' => ['200' => ['description' => 'ok']],
            ]]],
            'components' => ['schemas' => []],
        ];

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'PathMismatchNs' . md5($path . serialize($parameters)));

        $warnings = $this->generator->getGenerationWarnings();
        $this->assertCount($expectedWarnings, $warnings, implode(' | ', $warnings));

        if ($expectedText !== null) {
            $this->assertStringContainsString($expectedText, (string)reset($warnings));
        }
    }

    /**
     * @return array<string, array{string, array<int, array<string, mixed>>, int, ?string}>
     */
    public static function pathParameterMismatchProvider(): array
    {
        $good = ['in' => 'path', 'name' => 'id', 'required' => true, 'schema' => ['type' => 'integer']];

        return [
            'a well-formed path says nothing' => ['/a/{id}', [$good], 0, null],
            'a path with no parameters says nothing' => [
                '/a',
                [['in' => 'query', 'name' => 'q', 'schema' => ['type' => 'string']]],
                0,
                null,
            ],
            'a path parameter without required: true' => [
                '/a/{id}',
                [['in' => 'path', 'name' => 'id', 'schema' => ['type' => 'integer']]],
                1,
                'is not marked `required: true`',
            ],
            'required: false is the same slip' => [
                '/a/{id}',
                [['in' => 'path', 'name' => 'id', 'required' => false, 'schema' => ['type' => 'integer']]],
                1,
                'is not marked `required: true`',
            ],
            'a placeholder nobody declared' => [
                '/a/{id}/{extra}',
                [$good],
                1,
                'contains the placeholder {extra}',
            ],
            'a parameter in no placeholder' => [
                '/a',
                [$good],
                1,
                'the path template has no {id}',
            ],
            // The shape that prompted all three: RFC 6570 query expansion written into a path key.
            'the {?name} spelling reports from both sides' => [
                '/warehouse/{shelfId}/{?cursor}',
                [
                    ['in' => 'path', 'name' => 'shelfId', 'required' => true, 'schema' => ['type' => 'string']],
                    ['in' => 'path', 'name' => 'cursor', 'required' => false, 'schema' => ['type' => 'integer']],
                ],
                3,
                'is not marked `required: true`',
            ],
        ];
    }

    /**
     * A `type` a schema declares must be one JSON Schema defines; a typo stops generation.
     *
     * `type: strng` cost the property its checking twice over, silently. The emitted property became
     * `mixed` instead of `string`, and the validator — which matches a value against a type it
     * RECOGNISES — accepted everything: 42, true, an array. Neighbouring keywords stayed, so
     * `minLength` fired when the value happened to be a string and never otherwise. One missing
     * letter, no validation, no message.
     *
     * Checked in every position a subschema can sit, because a typo is as likely inside `items` or a
     * `oneOf` branch as at the top.
     *
     * @param array<string, mixed> $schema
     */
    #[DataProvider('unknownTypeProvider')]
    public function testAnUnknownTypeStopsGeneration(array $schema, string $expected): void
    {
        $openApi = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => ['A' => $schema]],
        ];

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($expected);

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'UnknownTypeNs');
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function unknownTypeProvider(): array
    {
        return [
            'on the schema itself' => [
                ['type' => 'objekt'],
                'declares type "objekt"',
            ],
            'on a property' => [
                ['type' => 'object', 'properties' => ['s' => ['type' => 'strng']]],
                'declares type "strng"',
            ],
            'inside items' => [
                ['type' => 'object', 'properties' => ['s' => ['type' => 'array', 'items' => ['type' => 'sting']]]],
                'declares type "sting"',
            ],
            'inside a oneOf branch' => [
                ['type' => 'object', 'properties' => ['s' => ['oneOf' => [['type' => 'string'], ['type' => 'bolean']]]]],
                'declares type "bolean"',
            ],
            'inside additionalProperties' => [
                ['type' => 'object', 'additionalProperties' => ['type' => 'interger']],
                'declares type "interger"',
            ],
            'a list member' => [
                ['type' => 'object', 'properties' => ['s' => ['type' => ['string', 'nul']]]],
                'declares type "nul"',
            ],
            'a non-string type' => [
                ['type' => 'object', 'properties' => ['s' => ['type' => 7]]],
                'declares type 7, a number,',
            ],
        ];
    }

    /**
     * What the type check must NOT refuse, including the one that would be easy to get wrong.
     *
     * The 3.1 list form is legal, and so is `null` inside it. `null` is accepted whatever version the
     * document claims: refusing it in a 3.0 document would reject something no reader would
     * misunderstand, and this is a check for typos rather than version policing.
     *
     * The last case is the reason the walk is written out by key instead of recursing over
     * everything: `example: {type: banana}` is DATA — a sample payload with a field called `type` —
     * and a walker that could not tell a schema position from a value would refuse a valid document.
     *
     * @param array<string, mixed> $schema
     */
    #[DataProvider('acceptedTypeProvider')]
    public function testTheTypeCheckAcceptsEveryLegalForm(array $schema): void
    {
        $openApi = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => ['A' => $schema]],
        ];

        $count = $this->generator->generateFromArray($openApi, $this->outputDirectory, 'GoodTypeNs' . md5(serialize($schema)));

        $this->assertGreaterThan(0, $count);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function acceptedTypeProvider(): array
    {
        return [
            'every scalar type' => [['type' => 'object', 'properties' => [
                'a' => ['type' => 'string'],
                'b' => ['type' => 'number'],
                'c' => ['type' => 'integer'],
                'd' => ['type' => 'boolean'],
                'e' => ['type' => 'array', 'items' => ['type' => 'string']],
                'f' => ['type' => 'object'],
            ]]],
            'the 3.1 list form' => [['type' => 'object', 'properties' => ['s' => ['type' => ['string', 'null']]]]],
            'a schema with no type at all' => [['type' => 'object', 'properties' => ['s' => []]]],
            // `type` here is a field of a sample payload, not a schema keyword.
            'a type inside an example' => [['type' => 'object', 'properties' => [
                's' => ['type' => 'object', 'example' => ['type' => 'banana']],
            ]]],
            'a type inside a default' => [['type' => 'object', 'properties' => [
                's' => ['type' => 'object', 'default' => ['type' => 'banana']],
            ]]],
        ];
    }

    /**
     * A schema's `required` must be a list of property names, and a typo stops generation.
     *
     * `foreach` over a non-array does nothing at all in PHP, so `required: "s"` — one missing pair of
     * brackets, which YAML invites — built a class where `s` was OPTIONAL. The document said the
     * field must be sent, the constructor said it need not be, and nothing reported the disagreement:
     * `[OK] Generated 1 DTO class(es)`, and a requirement quietly gone.
     *
     * `required: true` is the same slip made while thinking of a Parameter Object, where `required`
     * genuinely IS a boolean. That field is read elsewhere and is untouched by this check.
     */
    #[DataProvider('malformedRequiredProvider')]
    public function testAMalformedRequiredStopsGeneration(mixed $required, string $expected): void
    {
        $openApi = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => ['A' => [
                'type' => 'object',
                'required' => $required,
                'properties' => ['s' => ['type' => 'string']],
            ]]],
        ];

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($expected);

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'BadRequiredNs');
    }

    /**
     * @return array<string, array{mixed, string}>
     */
    public static function malformedRequiredProvider(): array
    {
        return [
            'a bare name instead of a list' => ['s', 'declares `required` as string'],
            'the Parameter Object boolean' => [true, 'declares `required` as bool'],
            'a map instead of a list' => [['s' => true], 'lists bool in `required`'],
            'a nested list' => [[['s']], 'lists array in `required`'],
            'a null entry' => [['s', null], 'lists null in `required`'],
        ];
    }

    /**
     * What `required` is allowed to be, so the check cannot creep.
     *
     * The empty list is legal and documents write it. An INTEGER entry is legal too, and that is not
     * a leniency: a property named with digits (`"1": {…}`) comes back from a YAML or JSON parser as
     * an integer key, and the document listing it under `required` is equally integer. Refusing those
     * broke an existing test the moment the check was first written.
     *
     * @param array<int, mixed> $required
     */
    #[DataProvider('validRequiredProvider')]
    public function testAWellFormedRequiredGenerates(array $required, array $properties, string $expectedProperty): void
    {
        $openApi = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => ['A' => [
                'type' => 'object',
                'required' => $required,
                'properties' => $properties,
            ]]],
        ];

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'GoodRequiredNs' . md5(serialize($required)));

        $this->assertStringContainsString(
            needle: $expectedProperty,
            haystack: (string)file_get_contents($this->outputDirectory . '/A.php'),
        );
    }

    /**
     * @return array<string, array{array<int, mixed>, array<mixed, mixed>, string}>
     */
    public static function validRequiredProvider(): array
    {
        return [
            'a name' => [['s'], ['s' => ['type' => 'string']], 'readonly string $s'],
            // Nothing required: the property is emitted, optional.
            'the empty list' => [[], ['s' => ['type' => 'string']], '$s = UnsetValue::UNSET'],
            // A digit-named property, which every parser hands over as an integer key.
            'an integer name' => [[1], [1 => ['type' => 'string']], 'readonly string $value1'],
        ];
    }

    /**
     * Two parameters may share a NAME when they sit in different places, and both survive.
     *
     * "A unique parameter is defined by a combination of a name and location" — so `id` in the path
     * and `id` in the query are two parameters, and a document is entitled to declare both. They
     * cannot both be `$id`, and keyed by the name alone the later one silently overwrote the earlier:
     * the class ended up with one property, of the last declared type, and the other parameter was
     * unreachable.
     *
     * The FIRST keeps the plain name; each later one takes its location as a suffix and carries the
     * real wire name in its alias, so the request lookup is unchanged — all three read the field `id`,
     * each from its own source.
     */
    public function testParametersSharingANameInDifferentLocationsAllSurvive(): void
    {
        $openApi = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => ['/d/{id}' => ['get' => [
                'parameters' => [
                    ['in' => 'path', 'name' => 'id', 'required' => true, 'schema' => ['type' => 'integer']],
                    ['in' => 'query', 'name' => 'id', 'schema' => ['type' => 'string']],
                    ['in' => 'header', 'name' => 'id', 'schema' => ['type' => 'boolean']],
                ],
                'responses' => ['200' => ['description' => 'ok']],
            ]]],
            'components' => ['schemas' => []],
        ];

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'SameNameParamsNs');

        $content = (string)file_get_contents($this->outputDirectory . '/DgetQueryParams.php');

        // Three properties, and the declared types prove none of them overwrote another.
        $this->assertStringContainsString('int $id', $content);
        $this->assertStringContainsString('string|UnsetValue|null $idQuery', $content);
        $this->assertStringContainsString('bool|UnsetValue|null $idHeader', $content);

        // Each reads its own source...
        $this->assertStringContainsString("'in' => 'path',\n                'providedGetter' => 'isIdProvided',", $content);
        $this->assertStringContainsString("'in' => 'query',\n                'providedGetter' => 'isIdQueryProvided',", $content);
        $this->assertStringContainsString("'in' => 'header',\n                'providedGetter' => 'isIdHeaderProvided',", $content);

        // ...and all three look up the same field name, which is what the document declared.
        $this->assertWireNameOf(content: $content, property: 'idQuery', wireName: 'id');
        $this->assertWireNameOf(content: $content, property: 'idHeader', wireName: 'id');
    }

    /**
     * Parameters declared on the PATH ITEM reach every operation of that path.
     *
     * OpenAPI lets a Path Item carry `parameters` that apply to all of its operations — it is how
     * `/items/{id}` is normally written, with `id` declared once instead of once per method. The
     * generator read the operation's own list alone, so a path-level parameter never reached the
     * emitted class: `/items/{id}` produced a class with no `id` at all, and the application had no
     * way to read the path parameter. Nothing was reported; the property was simply absent.
     *
     * An operation with NO parameters of its own now gets a class too, where before it got none.
     */
    public function testPathItemParametersReachEveryOperationOfThePath(): void
    {
        $openApi = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => ['/items/{id}' => [
                'parameters' => [
                    ['in' => 'path', 'name' => 'id', 'required' => true, 'schema' => ['type' => 'integer']],
                    ['in' => 'query', 'name' => 'shared', 'schema' => ['type' => 'string']],
                ],
                'get' => [
                    'parameters' => [['in' => 'query', 'name' => 'own', 'schema' => ['type' => 'string']]],
                    'responses' => ['200' => ['description' => 'ok']],
                ],
                'delete' => ['responses' => ['200' => ['description' => 'ok']]],
            ]],
            'components' => ['schemas' => []],
        ];

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'PathParamsNs');

        $get = (string)file_get_contents($this->outputDirectory . '/ItemsGetQueryParams.php');
        $this->assertStringContainsString('$id', $get);
        $this->assertStringContainsString('$shared', $get);
        $this->assertStringContainsString('$own', $get, 'the operation keeps its own');
        $this->assertStringContainsString("'in' => 'path',\n                'providedGetter' => 'isIdProvided',", $get);
        $this->assertStringContainsString("'in' => 'query',\n                'providedGetter' => 'isSharedProvided',", $get);

        // Before the fix this file did not exist: the operation declares nothing of its own.
        $delete = (string)file_get_contents($this->outputDirectory . '/ItemsDeleteQueryParams.php');
        $this->assertStringContainsString('$id', $delete);
        $this->assertStringContainsString('$shared', $delete);
    }

    /**
     * An operation overrides a path-level parameter by name AND location, and keeps its slot.
     *
     * The identity is the pair the specification names: (name, in). An override replaces the
     * definition where the path declared it rather than moving it to the end, so the argument order
     * does not depend on which methods happen to override what.
     *
     * The merge keeps a path `id` and a query `id` apart, as the specification says it should — but
     * downstream they still collapse onto one PHP property, last one winning, and that is unchanged
     * here and older than this fix. Not exercised by this test for that reason.
     */
    public function testAnOperationOverridesAPathItemParameterByNameAndLocation(): void
    {
        $openApi = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => ['/over/{id}' => [
                'parameters' => [
                    ['in' => 'path', 'name' => 'id', 'required' => true, 'schema' => ['type' => 'string']],
                    ['in' => 'query', 'name' => 'tail', 'schema' => ['type' => 'string']],
                ],
                'get' => [
                    'parameters' => [
                        // Same name, same place: overrides, and the type below proves which won.
                        ['in' => 'path', 'name' => 'id', 'required' => true, 'schema' => ['type' => 'integer']],
                    ],
                    'responses' => ['200' => ['description' => 'ok']],
                ],
            ]],
            'components' => ['schemas' => []],
        ];

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'OverrideParamsNs');

        $content = (string)file_get_contents($this->outputDirectory . '/OverGetQueryParams.php');
        $this->assertStringContainsString(
            needle: 'private readonly int $id',
            haystack: $content,
            message: "the operation's integer wins over the path's string",
        );
        $this->assertStringContainsString('$tail', $content, 'the path-level parameter it did not touch');

        // The override replaced the path's entry in place rather than being appended, so `id` still
        // comes first IN THE CONSTRUCTOR. Read from the constructor alone: both names occur many
        // times over a generated file, and a whole-file position proves nothing about argument order.
        $matched = preg_match('/public function __construct\((.*?)\) \{/s', $content, $constructor);
        $this->assertSame(1, $matched);
        $this->assertLessThan(
            expected: strpos($constructor[1], '$tail'),
            actual: strpos($constructor[1], '$id'),
            message: 'the overridden parameter keeps the slot the path gave it',
        );
    }

    /**
     * A path-level parameter written as a `$ref` resolves like any other.
     *
     * Pinned separately because it failed in its own way: the class was not merely missing a
     * property, it was not generated at all — the operation declared nothing, the path-level list was
     * ignored, and nothing was left to build from.
     *
     * Written as 3.0 on purpose: the fix has to work under both major versions, and 3.0 is where the
     * `$ref`-a-shared-parameter idiom is most common.
     */
    public function testAPathLevelParameterReferenceIsResolved(): void
    {
        $openApi = [
            'openapi' => '3.0.3',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => ['/c/{id}' => [
                'parameters' => [['$ref' => '#/components/parameters/SharedId']],
                'get' => ['responses' => ['200' => ['description' => 'ok']]],
            ]],
            'components' => [
                'parameters' => [
                    'SharedId' => ['in' => 'path', 'name' => 'id', 'required' => true, 'schema' => ['type' => 'integer']],
                ],
                'schemas' => [],
            ],
        ];

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'PathRefParamNs');

        $content = (string)file_get_contents($this->outputDirectory . '/CgetQueryParams.php');
        $this->assertStringContainsString('private readonly int $id', $content);
        $this->assertStringContainsString("'in' => 'path',\n                'providedGetter' => 'isIdProvided',", $content);
    }

    /**
     * A 3.1 `webhooks` operation gets a request class, like any other operation.
     *
     * Webhooks are operations the API CALLS rather than serves, and their bodies need DTOs for
     * exactly the same reason — something has to deserialize the payload that arrives. It worked and
     * nothing said so: no test generated a webhook, so deleting the support would have left the suite
     * green. Found by an audit that had to probe the generator by hand to learn the answer.
     */
    public function testAWebhookOperationGeneratesARequestClass(): void
    {
        $openApi = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'webhooks' => ['orderPlaced' => ['post' => [
                'requestBody' => ['content' => ['application/json' => ['schema' => [
                    'type' => 'object',
                    'required' => ['orderId'],
                    'properties' => ['orderId' => ['type' => 'string']],
                ]]]],
                'responses' => ['200' => ['description' => 'ok']],
            ]]],
            'components' => ['schemas' => []],
        ];

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'WebhookNs');

        $file = $this->outputDirectory . '/WebhookOrderPlacedPostRequest.php';
        $this->assertFileExists($file, 'the webhook name and method make the class name');
        $this->assertStringContainsString('$orderId', (string)file_get_contents($file));
    }

    /**
     * A `callbacks` operation gets one too, and does not collide with the operation that declares it.
     *
     * The callback body is a different payload from the request that registered it — `/jobs` takes a
     * URL, the callback delivers a status — so both classes have to exist side by side. Same audit,
     * same silence: generated all along, pinned by nothing.
     */
    public function testACallbackOperationGeneratesItsOwnRequestClass(): void
    {
        $openApi = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => ['/jobs' => ['post' => [
                'requestBody' => ['content' => ['application/json' => ['schema' => [
                    'type' => 'object',
                    'required' => ['url'],
                    'properties' => ['url' => ['type' => 'string']],
                ]]]],
                'callbacks' => ['jobDone' => ['{$request.body#/url}' => ['post' => [
                    'requestBody' => ['content' => ['application/json' => ['schema' => [
                        'type' => 'object',
                        'required' => ['status'],
                        'properties' => ['status' => ['type' => 'string']],
                    ]]]],
                    'responses' => ['200' => ['description' => 'ok']],
                ]]]],
                'responses' => ['200' => ['description' => 'ok']],
            ]]],
            'components' => ['schemas' => []],
        ];

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'CallbackNs');

        $callback = $this->outputDirectory . '/CallbackJobDonePostRequest.php';
        $this->assertFileExists($callback);
        $this->assertStringContainsString('$status', (string)file_get_contents($callback));

        $owner = $this->outputDirectory . '/JobsPostRequest.php';
        $this->assertFileExists($owner, 'the declaring operation keeps its own class');
        $this->assertStringContainsString('$url', (string)file_get_contents($owner));
    }

    /**
     * Every OpenAPI object that names no class still must not stop the generator.
     *
     * Info, Contact, License, Server, Server Variable, Security Scheme, OAuth Flows, Security
     * Requirement, Tag, External Documentation, Example, Link, Header and XML describe an API for
     * humans and for HTTP machinery. None of them produces a DTO — but each of them is something the
     * parser walks past, and nothing in this suite said they were safe to walk past. The audit that
     * wrote `tests/fixtures/every-document-object.yaml` had to feed each one through by hand to find
     * out.
     *
     * A tripwire rather than a demonstration: the document must generate, warn about nothing, and
     * produce exactly the classes its schemas and operations call for. An object that starts
     * contributing a class of its own fails on the count.
     */
    public function testADocumentCarryingEveryNonSchemaObjectStillGenerates(): void
    {
        $openApi = Yaml::parseFile(__DIR__ . '/../fixtures/every-document-object.yaml');

        $count = $this->generator->generateFromArray($openApi, $this->outputDirectory, 'EveryObjectNs');

        $emitted = glob($this->outputDirectory . '/*.php');
        $names = array_map('basename', $emitted === false ? [] : $emitted);
        sort($names);

        $this->assertSame(
            expected: [
                // The 3.1 `$ref`-with-a-sibling-description case.
                'RefSiblings.php',
                // The operation's response, request, and query parameters.
                'T200.php',
                'TpostQueryParams.php',
                'TpostRequest.php',
                // An Encoding Object naming a JSON part of the multipart body: its own DTO.
                'TpostRequestMeta.php',
                // The schema the XML Object hangs off — the XML itself contributes nothing.
                'WithXml.php',
            ],
            actual: $names,
            message: 'an object that names no class must not start naming one',
        );
        $this->assertSame(count($names), $count);

        $this->assertSame(
            expected: [],
            actual: $this->generator->getGenerationWarnings(),
            message: 'nothing in a document made of documentation is worth warning about',
        );
    }

    /**
     * The three things in that document that DO reach the emitted code.
     *
     * They travel with the documentation objects and would otherwise be tested nowhere near them: an
     * Encoding Object naming a JSON part of a multipart body, a `$ref` carrying a 3.1 sibling
     * `description`, and a deprecated Parameter. Asserted separately from the tripwire above so a
     * failure says which of the two questions it answers.
     */
    public function testTheDocumentObjectsThatDoReachTheEmittedCode(): void
    {
        $openApi = Yaml::parseFile(__DIR__ . '/../fixtures/every-document-object.yaml');
        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'EveryObjectReachNs');

        // Encoding: `contentType: application/json` on the `meta` part makes it a nested DTO, while
        // the `file` part stays an upload.
        $request = (string)file_get_contents($this->outputDirectory . '/TpostRequest.php');
        $this->assertStringContainsString('TpostRequestMeta $meta', $request);
        $this->assertStringContainsString('UploadedFile $file', $request);

        // A 3.1 `$ref` may carry siblings; the reference still resolves to the class.
        $this->assertStringContainsString(
            needle: 'WithXml $r',
            haystack: (string)file_get_contents($this->outputDirectory . '/RefSiblings.php'),
        );

        // `deprecated` on the Parameter Object, not on its schema, reaches the getter.
        $params = (string)file_get_contents($this->outputDirectory . '/TpostQueryParams.php');
        $this->assertMatchesRegularExpression(
            pattern: '/@deprecated\s+\*\/\s+public function getLegacy/',
            string: $params,
        );
    }

    /**
     * A parameter described in a media type the runtime cannot decode says so, once.
     *
     * A Parameter Object may carry `content` instead of `schema`, and the runtime decodes exactly
     * two things: any JSON media type, and — for OAS 3.2 `in: querystring` — a form-encoded value.
     * Given `content: {application/xml: {...}}` a class is still emitted for the schema and the
     * deserializer still receives the raw string, so the class is one nothing can fill; the request
     * fails on the cast and the reader is left guessing which half is wrong.
     *
     * A warning rather than an error: the document is VALID and the class may be of use on the
     * response side or to hand-written code. What was missing was the sentence.
     *
     * @param array<string, mixed> $content
     */
    #[DataProvider('parameterContentProvider')]
    public function testAnUndecodableParameterContentIsReported(
        string $in,
        array $content,
        bool $expectWarning,
    ): void {
        $openApi = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => ['/p' => ['get' => [
                'parameters' => [['name' => 'filter', 'in' => $in, 'content' => $content]],
                'responses' => ['200' => ['description' => 'ok']],
            ]]],
            'components' => ['schemas' => []],
        ];

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'ParamContentNs' . ucfirst($in) . md5(serialize($content)));

        $warnings = array_filter(
            array: $this->generator->getGenerationWarnings(),
            callback: static fn(string $warning): bool => str_contains($warning, 'cannot decode'),
        );

        if (!$expectWarning) {
            $this->assertSame([], array_values($warnings));

            return;
        }

        $this->assertCount(1, $warnings);
        $this->assertStringContainsString('Parameter "filter"', (string)reset($warnings));
    }

    /**
     * @return array<string, array{string, array<string, mixed>, bool}>
     */
    public static function parameterContentProvider(): array
    {
        $schema = ['schema' => ['type' => 'object', 'required' => ['x'], 'properties' => ['x' => ['type' => 'string']]]];

        return [
            'json is decoded' => ['query', ['application/json' => $schema], false],
            'a +json suffix is decoded too' => ['query', ['application/vnd.acme+json' => $schema], false],
            'xml is not' => ['query', ['application/xml' => $schema], true],
            'nor is text' => ['header', ['text/plain' => $schema], true],
            // OAS 3.2: the whole query string, form-encoded — the one non-JSON media type the
            // runtime does read.
            'a form-encoded querystring is decoded' => ['querystring', ['application/x-www-form-urlencoded' => $schema], false],
            'but not an xml one' => ['querystring', ['application/xml' => $schema], true],
        ];
    }

    /**
     * `deprecated` marks the CLASS, not only the property that happens to carry it.
     *
     * The keyword sits in two places in a document, and both mean the whole class is stale:
     *
     *   - on a Schema Object, where 3.1 inherits it from JSON Schema 2020-12 and 3.0 declares it
     *     directly — the schema itself is deprecated, so its class is;
     *   - on an Operation Object, which deprecates the ENDPOINT — so the request body, the parameters
     *     and the responses it generates are all stale together.
     *
     * Until 2.15.33 only a PROPERTY could be marked. A class whose whole schema was deprecated, or
     * whose operation was, looked exactly like a current one, and static analysis had nothing to warn
     * a caller with.
     *
     * @param array<string, mixed> $openApi
     * @param array<string, bool> $expected class file => whether it carries the notice
     */
    #[DataProvider('deprecatedClassProvider')]
    public function testDeprecatedMarksTheWholeClass(array $openApi, array $expected): void
    {
        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'DeprecatedNs');

        foreach ($expected as $file => $isDeprecated) {
            $content = (string)file_get_contents($this->outputDirectory . '/' . $file);
            // The class docblock only — a property's own `@deprecated` is a different line, indented
            // inside the class, and counting both would let either one satisfy the other.
            $classDocblock = substr($content, 0, (int)strpos($content, 'final class'));

            if ($isDeprecated) {
                $this->assertStringContainsString('@deprecated', $classDocblock, $file);

                continue;
            }

            $this->assertStringNotContainsString('@deprecated', $classDocblock, $file);
        }
    }

    /**
     * @return array<string, array{array<string, mixed>, array<string, bool>}>
     */
    public static function deprecatedClassProvider(): array
    {
        $object = static fn(string $property): array => [
            'type' => 'object',
            'required' => [$property],
            'properties' => [$property => ['type' => 'string']],
        ];

        return [
            'on the schema itself' => [
                [
                    'openapi' => '3.1.0',
                    'info' => ['title' => 'T', 'version' => '1.0.0'],
                    'components' => ['schemas' => [
                        'Stale' => $object('b') + ['deprecated' => true],
                        'Fresh' => $object('c'),
                    ]],
                ],
                ['Stale.php' => true, 'Fresh.php' => false],
            ],
            'on the operation, reaching all three of its classes' => [
                [
                    'openapi' => '3.1.0',
                    'info' => ['title' => 'T', 'version' => '1.0.0'],
                    'paths' => [
                        '/old' => ['post' => [
                            'deprecated' => true,
                            'parameters' => [['in' => 'query', 'name' => 'q', 'schema' => ['type' => 'string']]],
                            'requestBody' => ['content' => ['application/json' => ['schema' => $object('a')]]],
                            'responses' => ['200' => [
                                'description' => 'ok',
                                'content' => ['application/json' => ['schema' => $object('r')]],
                            ]],
                        ]],
                        '/current' => ['post' => [
                            'requestBody' => ['content' => ['application/json' => ['schema' => $object('x')]]],
                            'responses' => ['200' => ['description' => 'ok']],
                        ]],
                    ],
                    'components' => ['schemas' => []],
                ],
                [
                    'OldPostRequest.php' => true,
                    'OldPostQueryParams.php' => true,
                    'Old200.php' => true,
                    'CurrentPostRequest.php' => false,
                ],
            ],
            // 3.0 declares the keyword on the Schema Object in its own right, so it has to work there
            // without the JSON Schema 2020-12 inheritance 3.1 relies on.
            'on a 3.0 schema' => [
                [
                    'openapi' => '3.0.3',
                    'info' => ['title' => 'T', 'version' => '1.0.0'],
                    'components' => ['schemas' => ['Stale' => $object('b') + ['deprecated' => true]]],
                ],
                ['Stale.php' => true],
            ],
        ];
    }

    /**
     * A schema that declares itself deprecated stays so inside a live operation.
     *
     * The operation stamps its own `deprecated` onto the schemas it produces; the reverse must not
     * happen — a stale schema does not become current by being used somewhere current.
     */
    public function testALiveOperationDoesNotUndeprecateItsSchema(): void
    {
        $openApi = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => ['/current' => ['post' => [
                'requestBody' => ['content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Stale']]]],
                'responses' => ['200' => ['description' => 'ok']],
            ]]],
            'components' => ['schemas' => ['Stale' => [
                'type' => 'object',
                'deprecated' => true,
                'required' => ['b'],
                'properties' => ['b' => ['type' => 'string']],
            ]]],
        ];

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'StaleRefNs');

        $content = (string)file_get_contents($this->outputDirectory . '/Stale.php');
        $this->assertStringContainsString(
            needle: '@deprecated',
            haystack: substr($content, 0, (int)strpos($content, 'final class')),
        );
    }

    /**
     * A Path Item written as a `$ref` is resolved, in both shapes the pointer can take.
     *
     * The Path Item Object carries a `$ref` of its own, and 3.1 adds `components.pathItems` as the
     * place such a reference usually points. Neither was read: the path produced no classes and no
     * message, so a document that factors a shared path into a component had part of itself ignored.
     *
     * Both local shapes are covered because they resolve differently: a component name, and an
     * RFC 6901 pointer at another path where `~1` stands for a slash.
     */
    public function testAPathItemReferenceIsResolvedInBothPointerShapes(): void
    {
        $openApi = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => [
                '/real/{id}' => [
                    'parameters' => [['in' => 'path', 'name' => 'id', 'required' => true, 'schema' => ['type' => 'integer']]],
                    'get' => [
                        'parameters' => [['in' => 'query', 'name' => 'q', 'schema' => ['type' => 'string']]],
                        'responses' => ['200' => ['description' => 'ok']],
                    ],
                ],
                // Pointer at another path: `~1` is a slash.
                '/twin' => ['$ref' => '#/paths/~1real~1{id}'],
                // The 3.1 home for a shared path item.
                '/shared' => ['$ref' => '#/components/pathItems/Shared'],
            ],
            'components' => [
                'pathItems' => ['Shared' => ['get' => [
                    'parameters' => [['in' => 'query', 'name' => 'fromComponent', 'schema' => ['type' => 'string']]],
                    'responses' => ['200' => ['description' => 'ok']],
                ]]],
                'schemas' => [],
            ],
        ];

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'PathItemRefNs');

        $twin = (string)file_get_contents($this->outputDirectory . '/TwinGetQueryParams.php');
        $this->assertStringContainsString('$id', $twin, 'the referenced path item brings its own parameters');
        $this->assertStringContainsString('$q', $twin);

        $this->assertStringContainsString(
            needle: '$fromComponent',
            haystack: (string)file_get_contents($this->outputDirectory . '/SharedGetQueryParams.php'),
        );
    }

    /**
     * A path item reference that leads nowhere, and one that leads out of the document, are two
     * different problems and say so.
     *
     * The first is a broken document and stops generation for the same reason a broken schema `$ref`
     * has since 2.15.30. The second is valid OpenAPI this generator does not implement — a reader
     * fixes those two differently, so one message for both would be worse than useless.
     *
     * @param array<string, mixed> $paths
     */
    #[DataProvider('badPathItemRefProvider')]
    public function testABadPathItemReferenceIsReported(array $paths, string $expected): void
    {
        $openApi = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => $paths,
            'components' => ['pathItems' => ['Real' => ['get' => ['responses' => ['200' => ['description' => 'ok']]]]], 'schemas' => []],
        ];

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($expected);

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'BadPathItemRefNs');
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function badPathItemRefProvider(): array
    {
        return [
            'pointer at nothing' => [
                ['/x' => ['$ref' => '#/components/pathItems/Nope']],
                'nothing at that pointer',
            ],
            'pointer out of the document' => [
                ['/x' => ['$ref' => './other.yaml#/paths/~1y']],
                'points outside this document',
            ],
        ];
    }

    /**
     * A callback written as a `$ref` generates the same class an inline one does.
     *
     * A Callback Object may be a Reference Object, and that spelling produced nothing: the payload
     * class was never emitted, while the identical callback written inline was. Support for one half
     * of a two-way choice, and silent about the other — the reader saw `[OK] Generated N classes` and
     * no class for the callback body.
     *
     * The class is named after the callback's name in the OPERATION, not the component's name, which
     * is what keeps it consistent with the inline spelling.
     */
    public function testACallbackReferenceGeneratesTheSameClassAsAnInlineOne(): void
    {
        $body = static fn(string $property): array => ['content' => ['application/json' => ['schema' => [
            'type' => 'object',
            'required' => [$property],
            'properties' => [$property => ['type' => 'string']],
        ]]]];

        $openApi = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => ['/jobs' => ['post' => [
                'requestBody' => $body('url'),
                'callbacks' => [
                    'viaRef' => ['$ref' => '#/components/callbacks/Shared'],
                    'inline' => ['{$request.body#/url}' => ['post' => [
                        'requestBody' => $body('inlineField'),
                        'responses' => ['200' => ['description' => 'ok']],
                    ]]],
                ],
                'responses' => ['200' => ['description' => 'ok']],
            ]]],
            'components' => [
                'callbacks' => ['Shared' => ['{$request.body#/url}' => ['post' => [
                    'requestBody' => $body('referencedField'),
                    'responses' => ['200' => ['description' => 'ok']],
                ]]]],
                'schemas' => [],
            ],
        ];

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'CallbackRefNs');

        $this->assertStringContainsString(
            needle: '$referencedField',
            haystack: (string)file_get_contents($this->outputDirectory . '/CallbackViaRefPostRequest.php'),
            message: 'named after the callback in the operation, carrying the referenced payload',
        );
        $this->assertStringContainsString(
            needle: '$inlineField',
            haystack: (string)file_get_contents($this->outputDirectory . '/CallbackInlinePostRequest.php'),
            message: 'the inline spelling is unaffected',
        );
    }

    /**
     * Every response STATUS gets its own class — a 404 body is not a 200 body.
     *
     * The status is part of the name, so `200`, `404` and `default` cannot overwrite each other. That
     * is the same collision the media types had until 2.15.30, avoided here because the status was in
     * the name all along; pinned now so it stays that way.
     *
     * `default` reads as `JobsDefault` since 2.15.31; it used to read `Jobsdefault`, alone among its
     * siblings, because the name normaliser finds segment boundaries at non-alphanumerics or a
     * lower-to-upper camel step and `Jobsdefault` has neither. A wildcard range keeps the spelling it
     * always had — `4XX` already carries a digit for the normaliser to split on — so only `default`,
     * the one purely alphabetic status OpenAPI defines, moved.
     */
    public function testEachResponseStatusGetsItsOwnClass(): void
    {
        $object = static fn(string $property, string $type = 'string'): array => [
            'type' => 'object',
            'required' => [$property],
            'properties' => [$property => ['type' => $type]],
        ];

        $openApi = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => ['/jobs' => ['post' => [
                'responses' => [
                    '200' => ['description' => 'ok', 'content' => ['application/json' => ['schema' => $object('accepted', 'boolean')]]],
                    '404' => ['description' => 'gone', 'content' => ['application/json' => ['schema' => $object('reason')]]],
                    'default' => ['description' => 'other', 'content' => ['application/json' => ['schema' => $object('message')]]],
                ],
            ]]],
            'components' => ['schemas' => []],
        ];

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'StatusNs');

        $this->assertStringContainsString('$accepted', (string)file_get_contents($this->outputDirectory . '/Jobs200.php'));
        $this->assertStringContainsString('$reason', (string)file_get_contents($this->outputDirectory . '/Jobs404.php'));
        // Asserted on the CLASS DECLARATION, not the file name: macOS is case-insensitive, so
        // `Jobsdefault.php` and `JobsDefault.php` are the same file there and a filename assertion
        // would pass on CI and prove nothing locally.
        $defaultClass = (string)file_get_contents($this->outputDirectory . '/JobsDefault.php');
        $this->assertStringContainsString('$message', $defaultClass);
        $this->assertStringContainsString('final class JobsDefault ', $defaultClass);
        $this->assertStringNotContainsString('class Jobsdefault ', $defaultClass);
    }

    /**
     * A wildcard status range keeps the name it has always had.
     *
     * Pinned beside the `default` change, because the fix that pascalised `default` could just as
     * easily have rewritten `Jobs4Xx` into `Jobs4xx` — the boundary it inserts is applied only to a
     * purely alphabetic status for exactly that reason.
     */
    public function testAWildcardStatusRangeKeepsItsName(): void
    {
        $openApi = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => ['/jobs' => ['get' => [
                'responses' => ['4XX' => [
                    'description' => 'client error',
                    'content' => ['application/json' => ['schema' => [
                        'type' => 'object',
                        'required' => ['reason'],
                        'properties' => ['reason' => ['type' => 'string']],
                    ]]],
                ]],
            ]]],
            'components' => ['schemas' => []],
        ];

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'WildcardStatusNs');

        $this->assertStringContainsString(
            needle: 'final class Jobs4Xx ',
            haystack: (string)file_get_contents($this->outputDirectory . '/Jobs4Xx.php'),
        );
    }

    /**
     * Several media types on one operation each get their own class, and JSON keeps the plain name.
     *
     * `content` is a MAP keyed by media type, so an operation may legitimately describe several
     * representations: `application/json` beside `application/xml`, a form fallback, `text/csv` on a
     * response. The class name was derived from the operation ALONE, so every media type resolved to
     * the same name and each overwrote the last — the document's final one won and the rest vanished
     * with no warning. A client posting JSON to an operation that also declared a form got
     * `Required parameter "f" not found in request`, because the emitted class described the form.
     *
     * JSON keeping the plain name is the point, not a detail: nearly every document describes one
     * JSON body per operation, and those class names are already generated, imported and committed in
     * consumers. They do not move. Only the additional representations gain a name.
     */
    public function testEachMediaTypeOfAnOperationGetsItsOwnClass(): void
    {
        $object = static fn(string $property): array => [
            'type' => 'object',
            'required' => [$property],
            'properties' => [$property => ['type' => 'string']],
        ];

        $openApi = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => ['/three' => ['post' => [
                'requestBody' => ['content' => [
                    'application/json' => ['schema' => $object('j')],
                    'application/xml' => ['schema' => $object('x')],
                    'application/x-www-form-urlencoded' => ['schema' => $object('f')],
                ]],
                'responses' => ['200' => [
                    'description' => 'ok',
                    'content' => [
                        'application/json' => ['schema' => $object('rj')],
                        'text/csv' => ['schema' => $object('rc')],
                    ],
                ]],
            ]]],
            'components' => ['schemas' => []],
        ];

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'MediaTypeNs');

        // The plain names — what a consumer already has — and what they now hold.
        $this->assertStringContainsString('$j', (string)file_get_contents($this->outputDirectory . '/ThreePostRequest.php'));
        $this->assertStringContainsString('$rj', (string)file_get_contents($this->outputDirectory . '/Three200.php'));

        // The representations that used to be silently dropped.
        $this->assertStringContainsString('$x', (string)file_get_contents($this->outputDirectory . '/ThreePostRequestXml.php'));
        $this->assertStringContainsString('$f', (string)file_get_contents($this->outputDirectory . '/ThreePostRequestForm.php'));
        $this->assertStringContainsString('$rc', (string)file_get_contents($this->outputDirectory . '/Three200Csv.php'));
    }

    /**
     * One media type is named exactly as it was — the case that must not move.
     *
     * @param array<string, mixed> $content
     */
    #[DataProvider('singleMediaTypeProvider')]
    public function testASingleMediaTypeKeepsItsPlainName(array $content, string $expectedFile): void
    {
        $openApi = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => ['/one' => ['post' => [
                'requestBody' => ['content' => $content],
                'responses' => ['200' => ['description' => 'ok']],
            ]]],
            'components' => ['schemas' => []],
        ];

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'SingleMediaNs');

        $this->assertFileExists($this->outputDirectory . '/' . $expectedFile);
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function singleMediaTypeProvider(): array
    {
        $object = ['type' => 'object', 'required' => ['a'], 'properties' => ['a' => ['type' => 'string']]];

        return [
            'json' => [['application/json' => ['schema' => $object]], 'OnePostRequest.php'],
            // No JSON anywhere: the only inline schema still takes the plain name.
            'xml alone' => [['application/xml' => ['schema' => $object]], 'OnePostRequest.php'],
            'form alone' => [['application/x-www-form-urlencoded' => ['schema' => $object]], 'OnePostRequest.php'],
        ];
    }

    /**
     * Which media type gets the plain name when several compete.
     *
     * A structured `+json` suffix IS JSON and wins it; with no JSON at all the first inline schema in
     * document order keeps it, which is the name that document produces today.
     */
    public function testTheJsonMediaTypeTakesThePlainNameEvenUnderAVendorSuffix(): void
    {
        $object = static fn(string $property): array => [
            'type' => 'object',
            'required' => [$property],
            'properties' => [$property => ['type' => 'string']],
        ];

        $openApi = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => [
                '/vendor' => ['post' => [
                    'requestBody' => ['content' => [
                        // Declared FIRST, and still not the winner: the vendor type is JSON.
                        'application/xml' => ['schema' => $object('x')],
                        'application/vnd.acme.v1+json' => ['schema' => $object('v')],
                    ]],
                    'responses' => ['200' => ['description' => 'ok']],
                ]],
                '/nojson' => ['post' => [
                    'requestBody' => ['content' => [
                        'application/xml' => ['schema' => $object('x')],
                        'text/csv' => ['schema' => $object('c')],
                    ]],
                    'responses' => ['200' => ['description' => 'ok']],
                ]],
            ],
            'components' => ['schemas' => []],
        ];

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'MediaPrimaryNs');

        $this->assertStringContainsString('$v', (string)file_get_contents($this->outputDirectory . '/VendorPostRequest.php'));
        $this->assertStringContainsString('$x', (string)file_get_contents($this->outputDirectory . '/VendorPostRequestXml.php'));

        $this->assertStringContainsString('$x', (string)file_get_contents($this->outputDirectory . '/NojsonPostRequest.php'));
        $this->assertStringContainsString('$c', (string)file_get_contents($this->outputDirectory . '/NojsonPostRequestCsv.php'));
    }

    /**
     * A generation that FAILS leaves the previous output exactly as it was.
     *
     * The output directory used to be emptied before the first class was rendered, and an
     * unresolvable `$ref` is only detectable at the very end — every synthesised schema has to be
     * registered first, and that happens during rendering. So a run that reported
     * `Unresolvable reference` and exited non-zero had already replaced the application's working
     * classes with a half-generated set, including a DTO type-hinting a class that was never
     * emitted. The command said it had failed; the deployed code fatalled on the next request, and
     * the previous generation was unrecoverable.
     *
     * Both halves are asserted: the file LIST (nothing added, nothing removed) and the file
     * CONTENTS (the surviving class is the old one, not the broken document's version of it).
     */
    public function testAFailedGenerationLeavesThePreviousOutputUntouched(): void
    {
        $good = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'Holder' => [
                    'type' => 'object',
                    'required' => ['keeper'],
                    'properties' => ['keeper' => ['type' => 'string']],
                ],
            ]],
        ];

        $this->generator->generateFromArray($good, $this->outputDirectory, 'SurvivesNs');

        $listedBefore = scandir($this->outputDirectory);
        $this->assertIsArray($listedBefore);
        $this->assertContains('Holder.php', $listedBefore);

        $before = [];
        foreach ($listedBefore as $entry) {
            $path = $this->outputDirectory . '/' . $entry;
            if (is_file($path)) {
                $before[$entry] = (string)file_get_contents($path);
            }
        }

        // Same class name, a different shape, and a reference that names nothing — so the run gets
        // far enough to render and would overwrite `Holder.php` before discovering it is broken.
        $broken = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'Holder' => [
                    'type' => 'object',
                    'required' => ['wrecker'],
                    'properties' => ['wrecker' => ['$ref' => '#/components/schemas/Absent']],
                ],
            ]],
        ];

        try {
            $this->generator->generateFromArray($broken, $this->outputDirectory, 'SurvivesNs');
            $this->fail('The broken document was expected to stop generation.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('Unresolvable reference', $exception->getMessage());
        }

        $listedAfter = scandir($this->outputDirectory);
        $this->assertIsArray($listedAfter);
        $this->assertSame($listedBefore, $listedAfter);

        foreach ($before as $entry => $contents) {
            $this->assertSame(
                expected: $contents,
                actual: (string)file_get_contents($this->outputDirectory . '/' . $entry),
                message: sprintf('The failed run rewrote %s.', $entry),
            );
        }

        $this->assertStringContainsString('$keeper', $before['Holder.php']);
        $this->assertStringNotContainsString('wrecker', $before['Holder.php']);
    }

    /**
     * A `$ref` that names nothing stops generation instead of emitting a class nobody can construct.
     *
     * It used to pass. `#/components/schemas/Missing` reported `[OK] Generated 1 DTO class(es)`,
     * emitted `private readonly Missing $thing`, generated no such class, and the output passed
     * `php -l` and autoloading — a parameter type is resolved lazily — before dying at the first
     * construction with `must be of type …\Missing`. A typo in a reference reached a staging server
     * instead of the console.
     *
     * Every shape a reference can take is checked, because they resolve through different code paths:
     * the property itself, the items of an array, the values of a map, and each branch of `allOf` /
     * `oneOf`.
     *
     * @param array<string, mixed> $property
     */
    #[DataProvider('unresolvableRefProvider')]
    public function testAnUnresolvableReferenceStopsGeneration(array $property): void
    {
        $openApi = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'Good' => ['type' => 'object', 'required' => ['g'], 'properties' => ['g' => ['type' => 'string']]],
                'Holder' => [
                    'type' => 'object',
                    'required' => ['x'],
                    'properties' => ['x' => $property],
                ],
            ]],
        ];

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unresolvable reference');

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'UnresolvableRefNs');
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function unresolvableRefProvider(): array
    {
        $missing = ['$ref' => '#/components/schemas/Missing'];

        return [
            'the property itself' => [$missing],
            'array items' => [['type' => 'array', 'items' => $missing]],
            'map values' => [['type' => 'object', 'additionalProperties' => $missing]],
            'an allOf branch' => [['allOf' => [$missing]]],
            'a oneOf branch beside a good one' => [
                ['oneOf' => [['$ref' => '#/components/schemas/Good'], $missing]],
            ],
        ];
    }

    /**
     * The same, for a reference into an external file whose pointer names nothing.
     *
     * A separate code path and a separate silence: the external registration found no such schema in
     * the target document and returned quietly, while the caller had already turned the reference
     * into a type name. The missing FILE was reported all along; the missing SCHEMA inside a file
     * that does exist was not.
     */
    public function testAnExternalReferenceToAMissingSchemaStopsGeneration(): void
    {
        $unique = uniqid('openapi_missing_ext_', true);
        $baseDir = sys_get_temp_dir() . '/openapi_dto_generator_' . $unique;
        $specDir = $baseDir . '/spec';
        $outputDir = $baseDir . '/generated';
        mkdir($specDir . '/common', 0o755, true);
        mkdir($outputDir, 0o755, true);

        try {
            file_put_contents(
                filename: $specDir . '/common/common.yaml',
                data: "components:\n  schemas:\n    Present: { type: object, properties: { p: { type: string } } }\n",
            );
            file_put_contents(filename: $specDir . '/root.yaml', data: <<<'YAML'
                openapi: 3.1.0
                info: { title: t, version: 1.0.0 }
                paths: {}
                components:
                  schemas:
                    Holder:
                      type: object
                      required: [thing]
                      properties:
                        thing: { $ref: './common/common.yaml#/components/schemas/Absent' }
                YAML);

            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('Referenced schema "Absent" not found in');

            $this->generator->generateFromFile($specDir . '/root.yaml', $outputDir, 'MissingExtNs');
        } finally {
            if (is_dir($baseDir)) {
                $this->deleteDirectory($baseDir);
            }
        }
    }

    /**
     * A name the generator makes up is numbered when another document holds it, however alike the schemas:
     * `Foo.barBaz` and `FooBar.baz` of another file are the same inline object, both `FooBarBaz`, and
     * generation stopped on "Schema source collision".
     */
    public function testAMadeUpNameAnotherDocumentHoldsIsNumbered(): void
    {
        $baseDir = sys_get_temp_dir() . '/openapi_dto_generator_' . uniqid('openapi_made_up_', true);
        $specDir = $baseDir . '/spec';
        $outputDir = $baseDir . '/generated';
        mkdir($specDir, 0o755, true);
        mkdir($outputDir, 0o755, true);

        try {
            file_put_contents(filename: $specDir . '/lib.yaml', data: <<<'YAML'
                components:
                  schemas:
                    FooBar:
                      type: object
                      properties:
                        baz: { type: object, properties: { hue: { type: string } } }
                YAML);
            file_put_contents(filename: $specDir . '/root.yaml', data: <<<'YAML'
                openapi: 3.0.3
                info: { title: t, version: 1.0.0 }
                paths: {}
                components:
                  schemas:
                    Foo:
                      type: object
                      properties:
                        barBaz: { type: object, properties: { hue: { type: string } } }
                        other: { $ref: 'lib.yaml#/components/schemas/FooBar' }
                YAML);

            $this->generator->generateFromFile($specDir . '/root.yaml', $outputDir, 'MadeUpNs');

            $listed = scandir($outputDir);
            $this->assertIsArray($listed);
            $this->assertContains('FooBarBaz.php', $listed);
            $this->assertContains('FooBarBaz2.php', $listed);
        } finally {
            if (is_dir($baseDir)) {
                $this->deleteDirectory($baseDir);
            }
        }
    }

    /**
     * A relative reference is read against the file it is written in, whoever asks about it. Asked
     * whether a schema is a class or a value, the generator read `hue.yaml#/…` written in
     * `common/shelf.yaml` against the root document: there a `hue.yaml` exists without `Hue`, and a
     * valid document stopped generating with "Referenced schema not found".
     */
    public function testARelativeReferenceOfAnExternalFileIsReadAgainstThatFile(): void
    {
        $baseDir = sys_get_temp_dir() . '/openapi_dto_generator_' . uniqid('openapi_relative_ext_', true);
        $specDir = $baseDir . '/spec';
        $outputDir = $baseDir . '/generated';
        mkdir($specDir . '/common', 0o755, true);
        mkdir($outputDir, 0o755, true);

        try {
            file_put_contents(
                filename: $specDir . '/common/hue.yaml',
                data: "components:\n  schemas:\n    Hue: { type: object, properties: { name: { type: string } } }\n",
            );
            file_put_contents(
                filename: $specDir . '/hue.yaml',
                data: "components:\n  schemas:\n    Tint: { type: string }\n",
            );
            file_put_contents(filename: $specDir . '/common/shelf.yaml', data: <<<'YAML'
                components:
                  schemas:
                    Shelf:
                      type: object
                      required: [items]
                      properties:
                        items:
                          type: array
                          items: { $ref: '#/components/schemas/ShelfItem' }
                    ShelfItem:
                      allOf:
                        - $ref: 'hue.yaml#/components/schemas/Hue'
                        - type: object
                          properties:
                            picked: { type: boolean }
                YAML);
            file_put_contents(filename: $specDir . '/root.yaml', data: <<<'YAML'
                openapi: 3.0.3
                info: { title: t, version: 1.0.0 }
                paths:
                  /api/test/shelf:
                    get:
                      responses:
                        '200':
                          description: ok
                          content:
                            application/json:
                              schema:
                                type: object
                                properties:
                                  shelf:
                                    allOf:
                                      - $ref: 'common/shelf.yaml#/components/schemas/Shelf'
                YAML);

            $this->generator->generateFromFile($specDir . '/root.yaml', $outputDir, 'RelativeExtNs');

            $listed = scandir($outputDir . '/Common');
            $this->assertIsArray($listed);
            $this->assertContains('ShelfItem.php', $listed);
            $this->assertContains('Hue.php', $listed);
        } finally {
            if (is_dir($baseDir)) {
                $this->deleteDirectory($baseDir);
            }
        }
    }

    /**
     * The check must not fire on a schema that only EXISTS by the time rendering is done.
     *
     * Schemas are registered up front AND while rendering — an inline object becomes its own schema,
     * a discriminator variant is synthesised — so a reference can legitimately resolve to a class
     * that does not exist yet at the moment it is read. Asking the question then reported 68 false
     * positives on this repository's own corpus; it is asked once, at the end. This pins the
     * difference: a document that leans on both mechanisms still generates.
     */
    public function testReferencesResolvedBeforeTheirTargetExistsAreNotReported(): void
    {
        $openApi = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                // Refers to a sibling declared later in the document...
                'First' => [
                    'type' => 'object',
                    'required' => ['next'],
                    'properties' => ['next' => ['$ref' => '#/components/schemas/Second']],
                ],
                // ...whose own property is an INLINE object, extracted into a schema during rendering.
                'Second' => [
                    'type' => 'object',
                    'required' => ['nested'],
                    'properties' => [
                        'nested' => [
                            'type' => 'object',
                            'required' => ['deep'],
                            'properties' => ['deep' => ['type' => 'string']],
                        ],
                    ],
                ],
            ]],
        ];

        $count = $this->generator->generateFromArray($openApi, $this->outputDirectory, 'LateSchemaNs');

        $this->assertGreaterThanOrEqual(3, $count, 'both schemas and the extracted inline one');
        $this->assertFileExists($this->outputDirectory . '/First.php');
        $this->assertFileExists($this->outputDirectory . '/Second.php');
    }

    public function testNonNullableArrayItemsDoNotGenerateNullGuardInAdder(): void
    {
        $openApi = [
            'openapi' => '3.0.0',
            'info' => ['title' => 'Non-nullable array items', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Tag' => [
                        'type' => 'object',
                        'required' => ['name'],
                        'properties' => [
                            'name' => ['type' => 'string'],
                        ],
                    ],
                    'Container' => [
                        'type' => 'object',
                        'properties' => [
                            'tags' => [
                                'type' => 'array',
                                'items' => ['$ref' => '#/components/schemas/Tag'],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'TestNamespace');

        $file = $this->outputDirectory . '/Container.php';
        $this->assertFileExists($file);
        $content = (string)file_get_contents($file);

        $this->assertStringContainsString('public function addItemToTags(Tag $item): void', $content);
        $this->assertStringNotContainsString('if ($item === null)', $content);
    }

    public function testPlainArrayPropertyIsDeclaredAndAssignedInConstructor(): void
    {
        $openApi = [
            'openapi' => '3.0.0',
            'info' => [
                'title' => 'Plain array property',
                'version' => '1.0.0',
            ],
            'components' => [
                'schemas' => [
                    'PlainArrayPayload' => [
                        'type' => 'object',
                        'required' => ['payload'],
                        'properties' => [
                            'payload' => [
                                'type' => 'array',
                                'items' => new stdClass(),
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'TestNamespace');

        $file = $this->outputDirectory . '/PlainArrayPayload.php';
        $this->assertFileExists($file);
        $content = (string)file_get_contents($file);

        $this->assertStringContainsString('private array $payload;', $content);
        $this->assertStringContainsString('array $payload,', $content);
        $this->assertStringContainsString('$this->payload = $payload;', $content);
    }

    public function testConstructorPlacesRequiredParamsBeforeOptionalWithDefaults(): void
    {
        $openApi = [
            'openapi' => '3.0.0',
            'info' => [
                'title' => 'Constructor order test',
                'version' => '1.0.0',
            ],
            'components' => [
                'schemas' => [
                    'UserTypeEnum' => [
                        'type' => 'string',
                        'enum' => ['all', 'custom'],
                    ],
                    'OrderSensitiveDto' => [
                        'type' => 'object',
                        'required' => ['userIds'],
                        'properties' => [
                            'user' => [
                                '$ref' => '#/components/schemas/UserTypeEnum',
                                'default' => 'all',
                            ],
                            'userIds' => [
                                'type' => 'array',
                                'items' => ['type' => 'integer'],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'TestNamespace');

        $file = $this->outputDirectory . '/OrderSensitiveDto.php';
        $this->assertFileExists($file);
        $content = (string)file_get_contents($file);

        // Required params first; the optional default-valued field carries the UnsetValue sentinel
        // (so it can still be omitted) while keeping the declared default as its constructor value.
        $this->assertMatchesRegularExpression(
            pattern: '/public function __construct\(\s*array \$userIds,\s*private readonly UserTypeEnum\|UnsetValue \$user = UserTypeEnum::ALL,/s',
            string: $content,
        );
    }

    public function testConstructorPlacesRequiredParamsBeforeUnsetSentinelOptionalParams(): void
    {
        $openApi = [
            'openapi' => '3.0.0',
            'info' => [
                'title' => 'Constructor order sentinel test',
                'version' => '1.0.0',
            ],
            'components' => [
                'schemas' => [
                    'OrderWithSentinel' => [
                        'type' => 'object',
                        'required' => ['payload'],
                        'properties' => [
                            'message' => ['type' => 'string'],
                            'payload' => [
                                'type' => 'array',
                                'items' => ['type' => 'string'],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'TestNamespace');

        $file = $this->outputDirectory . '/OrderWithSentinel.php';
        $this->assertFileExists($file);
        $content = (string)file_get_contents($file);

        $this->assertMatchesRegularExpression(
            pattern: '/public function __construct\(\s*array \$payload,\s*private readonly string\|UnsetValue\|null \$message = UnsetValue::UNSET,/s',
            string: $content,
        );
    }

    public function testConstructorContainsSentinelToNullAssignmentForOptionalArray(): void
    {
        $openApi = [
            'openapi' => '3.0.0',
            'info' => [
                'title' => 'Constructor sentinel assignment test',
                'version' => '1.0.0',
            ],
            'components' => [
                'schemas' => [
                    'AssignmentCheckPayload' => [
                        'type' => 'object',
                        'required' => ['requestId'],
                        'properties' => [
                            'requestId' => ['type' => 'string'],
                            'categoryTags' => [
                                'type' => 'array',
                                'items' => ['type' => 'string'],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'TestNamespace');

        $file = $this->outputDirectory . '/AssignmentCheckPayload.php';
        $this->assertFileExists($file);
        $content = (string)file_get_contents($file);

        $this->assertStringContainsString(
            needle: '$this->categoryTags = $categoryTags !== UnsetValue::UNSET ? $categoryTags : null;',
            haystack: $content,
        );
    }

    /**
     * Verifies regression case for optional $ref properties: the generator must
     * keep constructor promotion with readonly + UnsetValue sentinel, and must not
     * fall back to separate property declaration/body assignment.
     */
    public function testOptionalRefUsesPromotedReadonlySentinel(): void
    {
        $openApi = [
            'openapi' => '3.0.0',
            'info' => ['title' => 'Optional ref sentinel test', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'CompanionPet' => [
                        'type' => 'object',
                        'required' => ['name'],
                        'properties' => [
                            'name' => ['type' => 'string'],
                        ],
                    ],
                    'OwnerWithCompanion' => [
                        'type' => 'object',
                        'required' => ['ownerId'],
                        'properties' => [
                            'ownerId' => ['type' => 'integer'],
                            'age' => ['type' => 'integer'],
                            'score' => ['type' => 'number'],
                            'active' => ['type' => 'boolean'],
                            'companion' => [
                                '$ref' => '#/components/schemas/CompanionPet',
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'TestNamespace');

        $refFile = $this->outputDirectory . '/CompanionPet.php';
        $this->assertFileExists($refFile);

        $file = $this->outputDirectory . '/OwnerWithCompanion.php';
        $this->assertFileExists($file);
        $content = (string)file_get_contents($file);

        // Required field should stay regular promoted readonly without sentinel.
        $this->assertStringContainsString('private readonly int $ownerId', $content);

        // Optional $ref field should use promoted readonly sentinel pattern.
        $this->assertStringContainsString(
            needle: 'private readonly CompanionPet|UnsetValue|null $companion = UnsetValue::UNSET',
            haystack: $content,
        );

        // Optional scalar fields should also use promoted readonly sentinel pattern.
        $this->assertStringContainsString(
            needle: 'private readonly int|UnsetValue|null $age = UnsetValue::UNSET',
            haystack: $content,
        );
        $this->assertStringContainsString(
            needle: 'private readonly float|UnsetValue|null $score = UnsetValue::UNSET',
            haystack: $content,
        );
        $this->assertStringContainsString(
            needle: 'private readonly bool|UnsetValue|null $active = UnsetValue::UNSET',
            haystack: $content,
        );

        // Guard against old broken pattern without constructor promotion.
        $this->assertStringNotContainsString('private CompanionPet|UnsetValue|null $companion;', $content);
        $this->assertStringNotContainsString('private ?CompanionPet $companion;', $content);
        $this->assertStringNotContainsString('\n\t\tCompanionPet|UnsetValue|null $companion = UnsetValue::UNSET,', $content);
        $this->assertStringNotContainsString('$this->companion = $companion', $content);
        $this->assertStringNotContainsString('$this->age = $age', $content);
        $this->assertStringNotContainsString('$this->score = $score', $content);
        $this->assertStringNotContainsString('$this->active = $active', $content);

        // inRequest flag must be tracked via sentinel comparison.
        $this->assertStringContainsString(
            needle: '$this->companionProvided = $companion !== UnsetValue::UNSET',
            haystack: $content,
        );
        $this->assertStringContainsString('$this->ageProvided = $age !== UnsetValue::UNSET', $content);
        $this->assertStringContainsString('$this->scoreProvided = $score !== UnsetValue::UNSET', $content);
        $this->assertStringContainsString('$this->activeProvided = $active !== UnsetValue::UNSET', $content);

        // Getter must normalize UnsetValue::UNSET to null for optional fields.
        $this->assertStringContainsString(
            needle: 'return $this->companion !== UnsetValue::UNSET ? $this->companion : null;',
            haystack: $content,
        );
        $this->assertStringContainsString('return $this->age !== UnsetValue::UNSET ? $this->age : null;', $content);
        $this->assertStringContainsString('return $this->score !== UnsetValue::UNSET ? $this->score : null;', $content);
        $this->assertStringContainsString('return $this->active !== UnsetValue::UNSET ? $this->active : null;', $content);
    }

    public function testInlineResponseSchemaGeneration(): void
    {
        $openApi = Yaml::parseFile(__DIR__ . '/../fixtures/test-all-features.yaml');
        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'TestNamespace');

        // Check inline response schema DTO
        $responseFile = $this->outputDirectory . '/Status200.php';
        $this->assertFileExists($responseFile);

        $content = file_get_contents($responseFile);
        $this->assertStringContainsString('class Status200', $content);
        $this->assertStringContainsString('private readonly string|UnsetValue|null $status', $content);
        $this->assertStringContainsString('private readonly int|UnsetValue|null $timestamp', $content);
    }

    public function testDescriptionSupport(): void
    {
        $openApi = Yaml::parseFile(__DIR__ . '/../fixtures/test-all-features.yaml');
        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'TestNamespace');

        $postFile = $this->outputDirectory . '/Post.php';
        $this->assertFileExists($postFile);

        $content = file_get_contents($postFile);
        $this->assertStringContainsString('Unique identifier for the post', $content);
        $this->assertStringContainsString('Title of the post', $content);
        $this->assertStringContainsString('ID of the author who created the post', $content);
    }

    public function testDocCommentsAreGeneratedForDescriptionOnlyExampleOnlyAndCombined(): void
    {
        $openApi = [
            'openapi' => '3.0.0',
            'info' => [
                'title' => 'Description and example docs',
                'version' => '1.0.0',
            ],
            'components' => [
                'schemas' => [
                    'DocCommentModel' => [
                        'type' => 'object',
                        'required' => ['textOnly', 'sampleOnly', 'textAndSample'],
                        'properties' => [
                            'textOnly' => [
                                'type' => 'string',
                                'description' => 'Text only field',
                            ],
                            'sampleOnly' => [
                                'type' => 'integer',
                                'example' => 42,
                            ],
                            'textAndSample' => [
                                'type' => 'string',
                                'description' => 'Text with sample',
                                'example' => 'demo-value',
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'TestNamespace');

        $file = $this->outputDirectory . '/DocCommentModel.php';
        $this->assertFileExists($file);
        $content = (string)file_get_contents($file);

        // description only
        $this->assertStringContainsString('@param string $textOnly Text only field', $content);

        // example only
        $this->assertStringContainsString('@param int $sampleOnly Example: 42', $content);
        $this->assertStringContainsString('Example: 42', $content);

        // description + example
        $this->assertStringContainsString('@param string $textAndSample Text with sample Example: demo-value', $content);
        $this->assertStringContainsString('Example: demo-value', $content);
    }

    public function testArrayPropertyDocblockOmitsSuperfluousVarTypeWhenOnlyExampleExists(): void
    {
        $openApi = [
            'openapi' => '3.0.0',
            'info' => [
                'title' => 'Array property var doc test',
                'version' => '1.0.0',
            ],
            'components' => [
                'schemas' => [
                    'PayloadExampleModel' => [
                        'type' => 'object',
                        'required' => ['success', 'payload'],
                        'properties' => [
                            'success' => ['type' => 'boolean'],
                            'payload' => [
                                'type' => 'array',
                                'items' => new stdClass(),
                                'example' => [],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'TestNamespace');

        $file = $this->outputDirectory . '/PayloadExampleModel.php';
        $this->assertFileExists($file);
        $content = (string)file_get_contents($file);

        $this->assertStringContainsString('* Example: []', $content);
        // A plain `@var array` over a typed `array $payload` is superfluous (adds nothing over the
        // native type) and is stripped by php-cs-fixer's no_superfluous_phpdoc_tags — the generator
        // must not emit it. The Example docblock and the @param (which carries a description) stay.
        //
        // A BARE tag is what is forbidden, not the tag. `hydrateFast()` carries
        // `/** @var array $payload */` over a local whose ternary an analyser reads as `array|null`
        // against a non-nullable parameter; that one names a variable and is neither superfluous nor
        // removable, so the pattern requires the absence of a following `$name`.
        // A generic `@var array<…>` says more than the native type and stays.
        $this->assertDoesNotMatchRegularExpression('/@var array(?!<|\s+\$)/', $content);
        $this->assertStringContainsString('@param array $payload Example: []', $content);
    }

    public function testGenericArrayDocblockScenariosForDescriptionAndExample(): void
    {
        $openApi = [
            'openapi' => '3.0.0',
            'info' => [
                'title' => 'Generic array docblock matrix',
                'version' => '1.0.0',
            ],
            'components' => [
                'schemas' => [
                    'Tag' => [
                        'type' => 'object',
                        'required' => ['label'],
                        'properties' => [
                            'label' => ['type' => 'string'],
                        ],
                    ],
                    'GenericArrayDocMatrix' => [
                        'type' => 'object',
                        'required' => ['plainTags', 'descriptionTags', 'exampleTags', 'fullTags'],
                        'properties' => [
                            'plainTags' => [
                                'type' => 'array',
                                'items' => ['$ref' => '#/components/schemas/Tag'],
                            ],
                            'descriptionTags' => [
                                'type' => 'array',
                                'items' => ['$ref' => '#/components/schemas/Tag'],
                                'description' => 'Description only tags',
                            ],
                            'exampleTags' => [
                                'type' => 'array',
                                'items' => ['$ref' => '#/components/schemas/Tag'],
                                'example' => [['label' => 'demo']],
                            ],
                            'fullTags' => [
                                'type' => 'array',
                                'items' => ['$ref' => '#/components/schemas/Tag'],
                                'description' => 'Description and example tags',
                                'example' => [['label' => 'demo']],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'TestNamespace');

        $file = $this->outputDirectory . '/GenericArrayDocMatrix.php';
        $this->assertFileExists($file);
        $content = (string)file_get_contents($file);

        // 1) no description and no example
        $this->assertStringContainsString('@param array<Tag> $plainTags', $content);

        // 2) description only
        $this->assertStringContainsString('@param array<Tag> $descriptionTags Description only tags', $content);

        // 3) example only
        $this->assertStringContainsString('@param array<Tag> $exampleTags Example: [{"label":"demo"}]', $content);

        // 4) description + example
        $this->assertStringContainsString(
            needle: '@param array<Tag> $fullTags Description and example tags Example: [{"label":"demo"}]',
            haystack: $content,
        );

        // Ensure property docblocks keep generic @var type in all scenarios
        $this->assertSame(4, substr_count($content, '@var array<Tag>'));
    }

    public function testDefaultValuesSupport(): void
    {
        $openApi = Yaml::parseFile(__DIR__ . '/../fixtures/test-all-features.yaml');
        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'TestNamespace');

        $settingsFile = $this->outputDirectory . '/PostSettings.php';
        $this->assertFileExists($settingsFile);

        $content = file_get_contents($settingsFile);
        $this->assertStringContainsString('= true', $content); // commentsEnabled default
        $this->assertStringContainsString('= 100', $content); // maxComments default
    }

    public function testRefPropertyInheritsDefaultFromReferencedEnumSchema(): void
    {
        // A property that is only a $ref must inherit the `default` declared on the referenced
        // schema (here the enum itself). The default lives on TestEnumView, not on the inline
        // `{$ref: ...}` node, so the generator has to follow the reference to recover it.
        $openApi = [
            'openapi' => '3.0.0',
            'info' => ['title' => 'Test', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'TestRequest' => [
                        'type' => 'object',
                        'properties' => [
                            'testEnumValues' => ['$ref' => '#/components/schemas/TestEnumView'],
                        ],
                    ],
                    'TestEnumView' => [
                        'type' => 'string',
                        'enum' => ['first', 'second'],
                        'default' => 'second',
                    ],
                ],
            ],
        ];

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'TestNamespace');

        $file = $this->outputDirectory . '/TestRequest.php';
        $this->assertFileExists($file);
        $content = (string)file_get_contents($file);

        $this->assertStringContainsString('TestEnumView|UnsetValue $testEnumValues = TestEnumView::SECOND', $content);
    }

    public function testRefPropertyInheritsDefaultThroughSingleRefAllOf(): void
    {
        // OpenAPI 3.0 idiom: the $ref is wrapped in a single-element allOf (so a sibling default
        // could be attached). Even with no sibling default, the referenced schema's own default
        // must still be inherited.
        $openApi = [
            'openapi' => '3.0.0',
            'info' => ['title' => 'Test', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'TestRequest' => [
                        'type' => 'object',
                        'properties' => [
                            'testEnumValues' => [
                                'allOf' => [
                                    ['$ref' => '#/components/schemas/TestEnumView'],
                                ],
                            ],
                        ],
                    ],
                    'TestEnumView' => [
                        'type' => 'string',
                        'enum' => ['first', 'second'],
                        'default' => 'second',
                    ],
                ],
            ],
        ];

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'TestNamespace');

        $file = $this->outputDirectory . '/TestRequest.php';
        $this->assertFileExists($file);
        $content = (string)file_get_contents($file);

        $this->assertStringContainsString('TestEnumView|UnsetValue $testEnumValues = TestEnumView::SECOND', $content);
    }

    public function testInlineSiblingDefaultOverridesReferencedDefault(): void
    {
        // OpenAPI 3.1 allows a default sibling next to $ref. When present inline it wins over the
        // referenced schema's default.
        $openApi = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'Test', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'TestRequest' => [
                        'type' => 'object',
                        'properties' => [
                            'testEnumValues' => [
                                '$ref' => '#/components/schemas/TestEnumView',
                                'default' => 'first',
                            ],
                        ],
                    ],
                    'TestEnumView' => [
                        'type' => 'string',
                        'enum' => ['first', 'second'],
                        'default' => 'second',
                    ],
                ],
            ],
        ];

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'TestNamespace');

        $content = (string)file_get_contents($this->outputDirectory . '/TestRequest.php');

        $this->assertStringContainsString('TestEnumView|UnsetValue $testEnumValues = TestEnumView::FIRST', $content);
    }

    public function testOptionalBodyFieldWithDefaultKeepsUnsetSentinel(): void
    {
        // An optional body field that declares a default must still carry the UnsetValue sentinel:
        // the default only seeds the constructor value, while UnsetValue::UNSET stays available so
        // the field can be omitted from the serialized payload entirely. Presence is derived from
        // whether the sentinel was passed.
        $openApi = [
            'openapi' => '3.0.0',
            'info' => ['title' => 'Test', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'SampleRequest' => [
                        'type' => 'object',
                        'required' => ['itemIds'],
                        'properties' => [
                            'stage' => ['$ref' => '#/components/schemas/SampleEnumView'],
                            'itemIds' => [
                                'type' => 'array',
                                'items' => ['type' => 'integer'],
                            ],
                        ],
                    ],
                    'SampleEnumView' => [
                        'type' => 'string',
                        'enum' => ['alpha', 'beta'],
                        'default' => 'alpha',
                    ],
                ],
            ],
        ];

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'TestNamespace');

        $content = (string)file_get_contents($this->outputDirectory . '/SampleRequest.php');

        // Sentinel union with the declared default as the constructor value.
        $this->assertStringContainsString(
            needle: 'private readonly SampleEnumView|UnsetValue $stage = SampleEnumView::ALPHA',
            haystack: $content,
        );
        // Presence reflects whether the value was actually passed (not hardcoded true).
        $this->assertStringContainsString(
            needle: '$this->stageProvided = $stage !== UnsetValue::UNSET;',
            haystack: $content,
        );
        $this->assertStringNotContainsString('$this->stageProvided = true;', $content);
        // Getter reads the sentinel as the default: the schema admits no null.
        $this->assertStringContainsString(
            needle: 'return $this->stage !== UnsetValue::UNSET ? $this->stage : SampleEnumView::ALPHA;',
            haystack: $content,
        );
    }

    public function testEnumGeneration(): void
    {
        $openApi = Yaml::parseFile(__DIR__ . '/../fixtures/test-all-features.yaml');
        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'TestNamespace');

        // String enum
        $statusEnumFile = $this->outputDirectory . '/PostStatus.php';
        $this->assertFileExists($statusEnumFile);

        $content = file_get_contents($statusEnumFile);
        $this->assertStringContainsString('enum PostStatus: string', $content);
        $this->assertStringContainsString('implements GeneratedDtoInterface', $content);
        $this->assertStringContainsString('use OpenapiPhpDtoGenerator\Contract\GeneratedDtoInterface;', $content);
        $this->assertStringNotContainsString('public function __toString(): string', $content);
        $this->assertStringContainsString("case DRAFT = 'draft'", $content);
        $this->assertStringContainsString("case PUBLISHED = 'published'", $content);
        $this->assertStringContainsString("case ARCHIVED = 'archived'", $content);
        $this->assertStringContainsString('public function toArray(): array', $content);
        $this->assertStringContainsString('public function toJson(): string', $content);
        $this->assertStringNotContainsString('getAliases', $content);
        $this->assertStringContainsString('public static function getConstraints(): array', $content);

        // Integer enum
        $typeEnumFile = $this->outputDirectory . '/ArticleType.php';
        $this->assertFileExists($typeEnumFile);

        $typeContent = file_get_contents($typeEnumFile);
        $this->assertStringContainsString('enum ArticleType: int', $typeContent);
    }

    /**
     * Two documents that used to emit an enum PHP will not run.
     *
     * Both passed generation, both LINTED (one of them), and both died later — which is why neither the
     * corpus nor the crash sweeps saw them:
     *
     * - a REPEATED member emitted two cases carrying one backed value, and `from()`/`tryFrom()` — the
     *   two methods every generated hydration goes through — threw `Duplicate value in enum`. The class
     *   declares fine and `cases()` even answers, so nothing failed until a payload arrived, and then
     *   it failed as an `Error` rather than as a validation message;
     * - the member `class` emitted `case CLASS = 'class';`, and that file does not COMPILE: `class` is
     *   the one name PHP refuses for a class constant, case-insensitively.
     *
     * The repeat is dropped rather than refused — JSON Schema says members SHOULD be unique, not MUST —
     * and `class` is prefixed the way a digit-first value already was.
     *
     * @param array<int, string> $members
     * @param array<int, string> $expectedCases
     */
    #[DataProvider('awkwardEnumMemberProvider')]
    public function testAnEnumPhpCanActuallyRunIsEmitted(
        string $key,
        array $members,
        array $expectedCases,
        string $wireValue,
        string $expectedCaseName,
    ): void {
        $namespace = 'EnumShape' . ucfirst($key);

        // A directory of its own per case: both data sets emit `Kind.php`, and a second
        // `require_once` of the same PATH is a no-op, so the second namespace would never load.
        $target = $this->outputDirectory . '/' . $namespace;
        mkdir($target, 0o755, true);

        $this->generator->generateFromArray(openApi: [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Probe' => ['type' => 'object', 'properties' => ['f' => ['$ref' => '#/components/schemas/Kind']]],
                    'Kind' => ['type' => 'string', 'enum' => $members],
                ],
            ],
        ], outputDirectory: $target, namespace: $namespace);

        $file = $target . '/Kind.php';
        $this->assertFileExists($file);

        $content = (string)file_get_contents($file);
        foreach ($expectedCases as $case) {
            $this->assertStringContainsString($case, $content);
        }

        require_once $file;

        /** @var class-string<BackedEnum> $enum */
        $enum = $namespace . '\Kind';

        // The whole point: the wire value still reaches a case. `from()` is where both defects surfaced.
        $this->assertSame($expectedCaseName, $enum::from($wireValue)->name);
        $this->assertCount(count($expectedCases), $enum::cases());
    }

    /**
     * @return array<string, array{0: string, 1: array<int, string>, 2: array<int, string>, 3: string, 4: string}>
     */
    public static function awkwardEnumMemberProvider(): array
    {
        return [
            'a repeated member' => [
                'repeated',
                ['a', 'a', 'b'],
                ["case A = 'a';", "case B = 'b';"],
                'a',
                'A',
            ],
            'the member "class"' => [
                'reservedClass',
                ['class', 'other'],
                ["case VALUE_CLASS = 'class';", "case OTHER = 'other';"],
                'class',
                'VALUE_CLASS',
            ],
        ];
    }

    /**
     * An enum's alias map said `name => name` and `value => value`, which is the same answer no map at
     * all gives: every reader spells the lookup `$aliases[$name] ?? $name`. DTOs stopped emitting their
     * identity rows in 2.15.20 and enums kept theirs — the same two dead lines on every generated enum.
     *
     * The METHOD stays, `GeneratedDtoInterface` declares it, and the normalized output is unchanged:
     * `name` and `value` are still the keys, they just come from the normalization map now.
     */
    public function testGeneratedEnumEmitsNoIdentityAliases(): void
    {
        $openApi = Yaml::parseFile(__DIR__ . '/../fixtures/test-all-features.yaml');
        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'EnumAliasNamespace');

        $content = (string)file_get_contents($this->outputDirectory . '/PostStatus.php');
        $this->assertStringNotContainsString('getAliases', $content);
        $this->assertStringNotContainsString("'name' => 'name'", $content);
        $this->assertStringNotContainsString("'value' => 'value'", $content);

        require $this->outputDirectory . '/PostStatus.php';
        /** @var class-string $fqcn */
        $fqcn = 'EnumAliasNamespace\PostStatus';
        $this->assertSame([], DtoServiceSupport::aliasesOf($fqcn));

        $case = $fqcn::from('draft');
        $this->assertSame(
            expected: ['name' => 'DRAFT', 'value' => 'draft'],
            actual: (new DtoNormalizer())->toArray($case),
            message: 'the normalized keys are unchanged — the aliases were never what produced them',
        );
    }

    public function testNestedSchemaGeneration(): void
    {
        $openApi = Yaml::parseFile(__DIR__ . '/../fixtures/test-all-features.yaml');
        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'TestNamespace');

        // Check nested metadata schema
        $metadataFile = $this->outputDirectory . '/ArticleMetadata.php';
        $this->assertFileExists($metadataFile);

        $content = file_get_contents($metadataFile);
        $this->assertStringContainsString('class ArticleMetadata', $content);
        $this->assertStringContainsString('private readonly string|UnsetValue|null $createdAt', $content);
        $this->assertStringContainsString('private readonly string|UnsetValue|null $updatedAt', $content);

        // Check array helper on Article.tags
        $articleFile = $this->outputDirectory . '/Article.php';
        $this->assertFileExists($articleFile);
        $articleContent = file_get_contents($articleFile);
        $this->assertStringContainsString(
            needle: 'public function addItemToTags(ArticleTagsItem $item): void',
            haystack: $articleContent,
        );
    }

    public function testNestedEnumGeneration(): void
    {
        $openApi = Yaml::parseFile(__DIR__ . '/../fixtures/test-all-features.yaml');
        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'TestNamespace');

        // Check nested enum in Comment
        $commentStatusFile = $this->outputDirectory . '/CommentStatus.php';
        $this->assertFileExists($commentStatusFile);

        $content = file_get_contents($commentStatusFile);
        $this->assertStringContainsString('enum CommentStatus: string', $content);
        $this->assertStringContainsString("case PENDING = 'pending'", $content);
        $this->assertStringContainsString("case APPROVED = 'approved'", $content);
        $this->assertStringContainsString("case REJECTED = 'rejected'", $content);

        // Check nested enum in array items
        $tagsEnumFile = $this->outputDirectory . '/ArticleTagsItem.php';
        $this->assertFileExists($tagsEnumFile);

        $tagsContent = file_get_contents($tagsEnumFile);
        $this->assertStringContainsString('enum ArticleTagsItem: string', $tagsContent);
    }

    public function testAllOfWithInheritance(): void
    {
        $openApi = Yaml::parseFile(__DIR__ . '/../fixtures/test-all-features.yaml');
        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'TestNamespace');

        // Check base entity
        $baseFile = $this->outputDirectory . '/BaseEntity.php';
        $this->assertFileExists($baseFile);
        $baseContent = file_get_contents($baseFile);
        $this->assertStringContainsString('class BaseEntity', $baseContent);
        $this->assertStringNotContainsString('final class', $baseContent);

        // Check extended entity
        $extendedFile = $this->outputDirectory . '/ExtendedEntity.php';
        $this->assertFileExists($extendedFile);

        $content = file_get_contents($extendedFile);
        $this->assertStringContainsString('extends BaseEntity', $content);
        $this->assertStringContainsString('private readonly string $updatedAt', $content);
        $this->assertStringContainsString('string $name,', $content);
        $this->assertStringNotContainsString('private readonly string $name,', $content);
        $this->assertStringContainsString('parent::__construct', $content);
    }

    public function testOneOfGeneration(): void
    {
        $openApi = Yaml::parseFile(__DIR__ . '/../fixtures/test-all-features.yaml');
        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'TestNamespace');

        $petFile = $this->outputDirectory . '/Pet.php';
        $this->assertFileExists($petFile);

        $content = file_get_contents($petFile);
        $this->assertStringContainsString('interface Pet', $content);
        $this->assertStringContainsString('Members: Dog|Cat|PetOneOf3', $content);

        // Check inline oneOf variant
        $variantFile = $this->outputDirectory . '/PetOneOf3.php';
        $this->assertFileExists($variantFile);
    }

    public function testAnyOfGeneration(): void
    {
        $openApi = Yaml::parseFile(__DIR__ . '/../fixtures/test-all-features.yaml');
        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'TestNamespace');

        $notificationFile = $this->outputDirectory . '/Notification.php';
        $this->assertFileExists($notificationFile);

        $content = file_get_contents($notificationFile);
        $this->assertStringContainsString('interface Notification', $content);
        $this->assertStringContainsString('Members: EmailNotification|SmsNotification|NotificationAnyOf3', $content);

        // Check inline anyOf variant
        $variantFile = $this->outputDirectory . '/NotificationAnyOf3.php';
        $this->assertFileExists($variantFile);
    }

    public function testDiscriminatorSupport(): void
    {
        $openApi = Yaml::parseFile(__DIR__ . '/../fixtures/test-all-features.yaml');
        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'TestNamespace');

        // Check Animal base
        $animalFile = $this->outputDirectory . '/Animal.php';
        $this->assertFileExists($animalFile);
        $animalContent = file_get_contents($animalFile);
        $this->assertStringContainsString('class Animal', $animalContent);
        $this->assertStringNotContainsString('final class', $animalContent);
        $this->assertStringContainsString('private readonly AnimalAnimalType $animalType', $animalContent);
        $this->assertStringContainsString(
            needle: 'public static function getDiscriminatorPropertyName(): string',
            haystack: $animalContent,
        );
        $this->assertStringContainsString("return 'animalType';", $animalContent);
        $this->assertStringContainsString("'dog' => Dog::class", $animalContent);
        $this->assertStringContainsString("'cat' => Cat::class", $animalContent);

        $animalTypeEnum = $this->outputDirectory . '/AnimalAnimalType.php';
        $this->assertFileExists($animalTypeEnum);
        $animalTypeEnumContent = file_get_contents($animalTypeEnum);
        $this->assertStringContainsString("case DOG = 'dog';", $animalTypeEnumContent);
        $this->assertStringContainsString("case CAT = 'cat';", $animalTypeEnumContent);

        // Check Dog extends Animal
        $dogFile = $this->outputDirectory . '/Dog.php';
        $this->assertFileExists($dogFile);
        $dogContent = file_get_contents($dogFile);
        $this->assertStringContainsString('extends Animal', $dogContent);
        $this->assertStringContainsString('private readonly string $bark', $dogContent);

        // Check Cat extends Animal
        $catFile = $this->outputDirectory . '/Cat.php';
        $this->assertFileExists($catFile);
        $catContent = file_get_contents($catFile);
        $this->assertStringContainsString('extends Animal', $catContent);
        $this->assertStringContainsString('private readonly string $meow', $catContent);
    }

    public function testDiscriminatorVariantWithMixinExtendsBase(): void
    {
        // Variants declared as `allOf: [$ref base, $ref mixin]` must still extend the
        // discriminator base (not flatten into a standalone class), otherwise a property
        // typed as the base cannot hold a variant. Regression for the allOf multi-$ref case.
        $openApi = Yaml::parseFile(__DIR__ . '/../fixtures/discriminator-allof-multiref.yaml');
        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'TestNamespace');

        // Base stays non-final and carries the discriminator mapping.
        $baseContent = file_get_contents($this->outputDirectory . '/ShapeView.php');
        $this->assertStringNotContainsString('final class', $baseContent);
        $this->assertStringContainsString("'circle' => CircleView::class", $baseContent);
        $this->assertStringContainsString("'square' => SquareView::class", $baseContent);

        // Variant extends the base and promotes only its mixin's own property, passing the
        // inherited discriminator property up to the parent constructor.
        $variantContent = file_get_contents($this->outputDirectory . '/CircleView.php');
        $this->assertStringContainsString('extends ShapeView', $variantContent);
        $this->assertStringContainsString('private readonly string $label', $variantContent);
        $this->assertStringContainsString('parent::__construct($shapeType);', $variantContent);

        $otherVariant = file_get_contents($this->outputDirectory . '/SquareView.php');
        $this->assertStringContainsString('extends ShapeView', $otherVariant);
        $this->assertStringContainsString('private readonly string $name', $otherVariant);
    }

    public function testCircularAllOfInheritanceThrows(): void
    {
        // Two schemas that transitively compose each other via allOf are logically impossible
        // and would otherwise recurse forever while resolving inherited properties. The generator
        // must reject them with a clear error instead of exhausting the stack.
        $openApi = Yaml::parseFile(__DIR__ . '/../fixtures/circular-allof.yaml');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Circular allOf inheritance detected');

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'TestNamespace');
    }

    public function testDiscriminatorMappingMayNameOneTargetByTwoTags(): void
    {
        // Until 5.4.0 refused ("duplicate target"): every mode builds the class from either tag and writes back
        // the tag the object holds (DiscriminatorTagWrittenAsHeldParityTest).
        $openApi = Yaml::parseFile(__DIR__ . '/../fixtures/discriminator-duplicate-mapping.yaml');

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'TestNamespace');

        $base = (string)file_get_contents($this->outputDirectory . '/BaseAnimal.php');
        $this->assertStringContainsString("'dog' => DogAnimal::class", $base);
        $this->assertStringContainsString("'dogAlias' => DogAnimal::class", $base);
    }

    public function testInheritedEnumOverrideSubsetReusesParentEnumType(): void
    {
        $openApi = Yaml::parseFile(__DIR__ . '/../fixtures/discriminator-enum-override-subset.yaml');
        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'TestNamespace');

        $parentFile = $this->outputDirectory . '/Test1.php';
        $this->assertFileExists($parentFile);
        $parentContent = file_get_contents($parentFile);
        $this->assertStringContainsString('private readonly Test1TestField $testField', $parentContent);

        $childFile = $this->outputDirectory . '/Test5.php';
        $this->assertFileExists($childFile);
        $childContent = file_get_contents($childFile);
        $this->assertStringContainsString('extends Test1', $childContent);
        $this->assertStringContainsString('Test1TestField $testField', $childContent);
        $this->assertStringNotContainsString('Test5TestField $testField', $childContent);

        $this->assertFileExists($this->outputDirectory . '/Test1TestField.php');
        $this->assertFileDoesNotExist($this->outputDirectory . '/Test5TestField.php');
    }

    public function testGeneratesOpenApiConstraintsMetadata(): void
    {
        $openApi = Yaml::parseFile(__DIR__ . '/../fixtures/constraints.yaml');
        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'TestNamespace');

        $file = $this->outputDirectory . '/ConstraintSample.php';
        $this->assertFileExists($file);
        $content = file_get_contents($file);

        $this->assertStringContainsString('public static function getConstraints(): array', $content);
        $this->assertStringContainsString('Constraints: minLength=3, format=email', $content);
        $this->assertStringContainsString("'format' => 'email'", $content);
        // The 3.0 `minimum: 1, exclusiveMinimum: true` arrives as the one numeric spelling (normalizer rule 6).
        $this->assertStringContainsString("'exclusiveMinimum' => 1", $content);
        $this->assertStringNotContainsString("'exclusiveMinimum' => true", $content);
        $this->assertStringContainsString("'multipleOf' => 2.5", $content);
        $this->assertStringContainsString("'uniqueItems' => true", $content);
    }

    public function testGeneratesUnionTypeForPropertyOneOf(): void
    {
        $openApi = Yaml::parseFile(__DIR__ . '/../fixtures/union-type.yaml');
        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'TestNamespace');

        $file = $this->outputDirectory . '/UnionSample.php';
        $this->assertFileExists($file);
        $content = file_get_contents($file);

        $this->assertStringContainsString('private readonly string|int $id', $content);
        $this->assertStringContainsString(
            needle: 'Constraints: oneOf=(type=string, format=uuid) | (type=integer, minimum=10, maximum=100)',
            haystack: $content,
        );
        $this->assertStringContainsString('public function __construct(', $content);
        $this->assertStringContainsString('string|int $id,', $content);
        $this->assertStringContainsString('public function getId(): string|int', $content);
    }

    /**
     * A scalar alias in ANOTHER FILE. The alias gets no class file — so if such a ref kept
     * class-name typing, the property would point at a class that is never written: a
     * missing-class fatal, i.e. worse than the empty class it replaced. The external pointer is
     * therefore resolved like the local one, while an external OBJECT ref keeps its class and its
     * import.
     */
    public function testExternalRefToAScalarAliasResolvesToTheScalarNotAMissingClass(): void
    {
        $unique = uniqid('openapi_alias_ref_', true);
        $baseDir = sys_get_temp_dir() . '/openapi_dto_generator_' . $unique;
        $outputDir = $baseDir . '/generated';
        mkdir($outputDir, 0o755, true);

        try {
            $this->generator->generateFromFile(
                filePath: __DIR__ . '/../fixtures/scalar-alias-ref/root.yaml',
                outputDirectory: $outputDir,
                namespace: 'AliasRefNamespace',
            );

            $holderFile = $outputDir . '/Holder.php';
            $this->assertFileExists($holderFile);
            $holder = (string)file_get_contents($holderFile);

            $this->assertStringContainsString('private readonly string $id', $holder);
            $this->assertStringContainsString("\$constraints['id'] = ['type' => 'string', 'format' => 'uuid'];", $holder);
            // No class, and therefore no import, for the alias.
            $this->assertFileDoesNotExist($outputDir . '/Common/Uuid.php');
            $this->assertStringNotContainsString('Uuid;', $holder);

            // The object ref beside it is untouched: class, import and property type.
            $this->assertFileExists($outputDir . '/Common/Thing.php');
            $this->assertStringContainsString('use AliasRefNamespace\Common\Thing;', $holder);
            $this->assertStringContainsString('private readonly Thing $thing', $holder);

            $this->assertNull($this->lintError($holderFile));
        } finally {
            if (is_dir($baseDir)) {
                $this->deleteDirectory($baseDir);
            }
        }
    }

    public function testGeneratesExternalRefSchemasIntoSubdirectoryAndImportsThem(): void
    {
        $unique = uniqid('openapi_ext_ref_', true);
        $baseDir = sys_get_temp_dir() . '/openapi_dto_generator_' . $unique;
        $outputDir = $baseDir . '/generated';

        if (!is_dir($outputDir)) {
            mkdir($outputDir, 0o755, true);
        }

        try {
            $count = $this->generator->generateFromFile(
                filePath: __DIR__ . '/../fixtures/external-ref/root.yaml',
                outputDirectory: $outputDir,
                namespace: 'TestNamespace',
            );

            $this->assertGreaterThanOrEqual(2, $count);

            $externalFile = $outputDir . '/Common/Test.php';
            $this->assertFileExists($externalFile);
            $externalContent = file_get_contents($externalFile);
            $this->assertStringContainsString('namespace TestNamespace\Common;', $externalContent);
            $this->assertStringContainsString('class Test', $externalContent);

            $localFile = $outputDir . '/LocalResponse.php';
            $this->assertFileExists($localFile);
            $localContent = file_get_contents($localFile);
            $this->assertStringContainsString('namespace TestNamespace;', $localContent);
            $this->assertStringContainsString('use TestNamespace\Common\Test;', $localContent);
            $this->assertStringContainsString('private readonly Test $test', $localContent);
        } finally {
            if (is_dir($baseDir)) {
                $this->deleteDirectory($baseDir);
            }
        }
    }

    public function testGeneratesExternalRefSchemasForNestedRelativePath(): void
    {
        $unique = uniqid('openapi_ext_ref_nested_', true);
        $baseDir = sys_get_temp_dir() . '/openapi_dto_generator_' . $unique;
        $outputDir = $baseDir . '/generated';

        if (!is_dir($outputDir)) {
            mkdir($outputDir, 0o755, true);
        }

        try {
            $count = $this->generator->generateFromFile(
                filePath: __DIR__ . '/../fixtures/external-ref/root-nested.yaml',
                outputDirectory: $outputDir,
                namespace: 'TestNamespace',
            );

            $this->assertGreaterThanOrEqual(2, $count);

            $externalFile = $outputDir . '/Test/Common/TestCommonResponse.php';
            $this->assertFileExists($externalFile);
            $externalContent = file_get_contents($externalFile);
            $this->assertStringContainsString('namespace TestNamespace\Test\Common;', $externalContent);
            $this->assertStringContainsString('class TestCommonResponse', $externalContent);

            $localFile = $outputDir . '/LocalNestedResponse.php';
            $this->assertFileExists($localFile);
            $localContent = file_get_contents($localFile);
            $this->assertStringContainsString('use TestNamespace\Test\Common\TestCommonResponse;', $localContent);
            $this->assertStringContainsString('private readonly TestCommonResponse $response', $localContent);
        } finally {
            if (is_dir($baseDir)) {
                $this->deleteDirectory($baseDir);
            }
        }
    }

    public function testExternalRefGeneratesSameFileChildrenOfTarget(): void
    {
        // A cross-file ref target may itself reference sibling schemas of its own file via a local
        // pointer (#/components/schemas/Child). Those children must be generated too, otherwise the
        // emitted target class references a class that is never written to disk.
        $unique = uniqid('openapi_ext_samefile_', true);
        $baseDir = sys_get_temp_dir() . '/openapi_dto_generator_' . $unique;
        $outputDir = $baseDir . '/generated';

        if (!is_dir($outputDir)) {
            mkdir($outputDir, 0o755, true);
        }

        try {
            $this->generator->generateFromFile(
                filePath: __DIR__ . '/../fixtures/external-ref-samefile/root.yaml',
                outputDirectory: $outputDir,
                namespace: 'TestNamespace',
            );

            // Cross-file target itself.
            $bundleFile = $outputDir . '/Common/Bundle.php';
            $this->assertFileExists($bundleFile);
            $bundleContent = (string)file_get_contents($bundleFile);
            $this->assertStringContainsString('BundleItem $item', $bundleContent);

            // Same-file child of the target — the previously missing class.
            $childFile = $outputDir . '/Common/BundleItem.php';
            $this->assertFileExists($childFile);
            $this->assertStringContainsString('class BundleItem', (string)file_get_contents($childFile));

            // Selectivity preserved: an unreferenced sibling is not emitted.
            $this->assertFileDoesNotExist($outputDir . '/Common/Unused.php');
        } finally {
            if (is_dir($baseDir)) {
                $this->deleteDirectory($baseDir);
            }
        }
    }

    public function testExternalRefGeneratesDiscriminatorMappingChildren(): void
    {
        // A cross-file ref target may declare a discriminator whose subtypes are addressed as plain
        // string values in `discriminator.mapping` (not as `$ref` nodes). Those subtypes must be
        // generated too, otherwise getDiscriminatorMapping() references classes never written to disk.
        $unique = uniqid('openapi_ext_discriminator_', true);
        $baseDir = sys_get_temp_dir() . '/openapi_dto_generator_' . $unique;
        $outputDir = $baseDir . '/generated';

        if (!is_dir($outputDir)) {
            mkdir($outputDir, 0o755, true);
        }

        try {
            $this->generator->generateFromFile(
                filePath: __DIR__ . '/../fixtures/external-ref-discriminator/root.yaml',
                outputDirectory: $outputDir,
                namespace: 'TestNamespace',
            );

            // Discriminator base (referenced by direct $ref) — already worked before the fix.
            $this->assertFileExists($outputDir . '/Common/ShapeView.php');

            // Discriminator subtypes from `mapping` — the previously missing classes.
            $circleFile = $outputDir . '/Common/CircleShapeView.php';
            $this->assertFileExists($circleFile);
            $this->assertStringContainsString('class CircleShapeView', (string)file_get_contents($circleFile));

            $squareFile = $outputDir . '/Common/SquareShapeView.php';
            $this->assertFileExists($squareFile);
            $this->assertStringContainsString('class SquareShapeView', (string)file_get_contents($squareFile));

            // Selectivity preserved: an unreferenced sibling is not emitted.
            $this->assertFileDoesNotExist($outputDir . '/Common/UnusedShape.php');
        } finally {
            if (is_dir($baseDir)) {
                $this->deleteDirectory($baseDir);
            }
        }
    }

    public function testExternalRefRegistersOnlyReferencedSchemaNotWholeFile(): void
    {
        $unique = uniqid('openapi_ext_selective_', true);
        $baseDir = sys_get_temp_dir() . '/openapi_dto_generator_' . $unique;
        $outputDir = $baseDir . '/generated';

        if (!is_dir($outputDir)) {
            mkdir($outputDir, 0o755, true);
        }

        try {
            $this->generator->generateFromFile(
                filePath: __DIR__ . '/../fixtures/external-ref-selective/root.yaml',
                outputDirectory: $outputDir,
                namespace: 'TestNamespace',
            );

            $generatedFiles = [];
            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($baseDir, FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $file) {
                $generatedFiles[] = $file->getFilename();
            }

            // The referenced external schema is generated...
            $this->assertContains('Widget.php', $generatedFiles);
            // ...but the unrelated schema sharing the same file is NOT pulled in.
            $this->assertNotContains('Unrelated.php', $generatedFiles);
        } finally {
            if (is_dir($baseDir)) {
                $this->deleteDirectory($baseDir);
            }
        }
    }

    public function testExternalRefToScalarPropertyIsInlinedWithoutPullingExternalSchema(): void
    {
        $unique = uniqid('openapi_ext_inline_', true);
        $baseDir = sys_get_temp_dir() . '/openapi_dto_generator_' . $unique;
        $outputDir = $baseDir . '/generated';

        if (!is_dir($outputDir)) {
            mkdir($outputDir, 0o755, true);
        }

        try {
            $this->generator->generateFromFile(
                filePath: __DIR__ . '/../fixtures/external-ref-selective/root.yaml',
                outputDirectory: $outputDir,
                namespace: 'TestNamespace',
            );

            $holder = $outputDir . '/InlineScalarHolder.php';
            $this->assertFileExists($holder);
            $content = file_get_contents($holder);

            // The scalar property of an external schema is inlined as the primitive type...
            $this->assertStringContainsString('int $reusedId', $content);
            // ...and no bogus class is referenced for the deep pointer.
            // The wire schema (`getOpenApiSchema()`) restates the class's own `properties`: the code only.
            $this->assertStringNotContainsString('properties', (string)preg_replace('/public static function getOpenApiSchema\(\).*?\n    }\n/s', '', (string)$content));
            $this->assertStringNotContainsString('Id $reusedId', $content);
        } finally {
            if (is_dir($baseDir)) {
                $this->deleteDirectory($baseDir);
            }
        }
    }

    public function testExternalRefMappingOverridesPlacementForMappedFile(): void
    {
        $unique = uniqid('openapi_refmap_', true);
        $baseDir = sys_get_temp_dir() . '/openapi_dto_generator_' . $unique;
        $outputDir = $baseDir . '/Layer/WidgetApi/Dto';
        $commonOutputDir = $baseDir . '/Layer/Common/Dto';
        $commonRefFile = __DIR__ . '/../fixtures/external-ref/common/common.yaml';

        if (!is_dir($outputDir)) {
            mkdir($outputDir, 0o755, true);
        }

        try {
            // Output folder (WidgetApi) is named independently of the spec; explicit --ref places
            // the external common schema exactly where we say, regardless of name matching.
            $this->generator->setExternalRefMappings(
                refDirectoryPairs: [$commonRefFile . '=' . $commonOutputDir],
                refNamespacePairs: [$commonRefFile . '=Acme\Layer\Common\Dto'],
            );
            $this->generator->generateFromFile(
                filePath: __DIR__ . '/../fixtures/external-ref/root.yaml',
                outputDirectory: $outputDir,
                namespace: 'Acme\Layer\WidgetApi\Dto',
            );

            $commonFile = $commonOutputDir . '/Test.php';
            $this->assertFileExists($commonFile);
            $this->assertStringContainsString(
                needle: 'namespace Acme\Layer\Common\Dto;',
                haystack: (string)file_get_contents($commonFile),
            );

            $localContent = (string)file_get_contents($outputDir . '/LocalResponse.php');
            $this->assertStringContainsString('use Acme\Layer\Common\Dto\Test;', $localContent);
        } finally {
            if (is_dir($baseDir)) {
                $this->deleteDirectory($baseDir);
            }
        }
    }

    public function testExternalRefMappingAcceptsDirectoryKeyForAllFilesInside(): void
    {
        $unique = uniqid('openapi_refmapdir_', true);
        $baseDir = sys_get_temp_dir() . '/openapi_dto_generator_' . $unique;
        $outputDir = $baseDir . '/Layer/WidgetApi/Dto';
        $commonOutputDir = $baseDir . '/Layer/Common/Dto';
        // Key is the common DIRECTORY (not a single file) — any ref'd file inside it is mapped.
        $commonRefDir = __DIR__ . '/../fixtures/external-ref/common';

        if (!is_dir($outputDir)) {
            mkdir($outputDir, 0o755, true);
        }

        try {
            $this->generator->setExternalRefMappings(
                refDirectoryPairs: [$commonRefDir . '=' . $commonOutputDir],
                refNamespacePairs: [$commonRefDir . '=Acme\Layer\Common\Dto'],
            );
            $this->generator->generateFromFile(
                filePath: __DIR__ . '/../fixtures/external-ref/root.yaml',
                outputDirectory: $outputDir,
                namespace: 'Acme\Layer\WidgetApi\Dto',
            );

            // common/common.yaml's Test matched via the directory key.
            $commonFile = $commonOutputDir . '/Test.php';
            $this->assertFileExists($commonFile);
            $this->assertStringContainsString(
                needle: 'namespace Acme\Layer\Common\Dto;',
                haystack: (string)file_get_contents($commonFile),
            );
        } finally {
            if (is_dir($baseDir)) {
                $this->deleteDirectory($baseDir);
            }
        }
    }

    public function testTemporalRefInExternalSchemaResolvesRelativeToOwnerFile(): void
    {
        $unique = uniqid('openapi_temporal_ref_', true);
        $baseDir = sys_get_temp_dir() . '/openapi_dto_generator_' . $unique;
        $outputDir = $baseDir . '/generated';

        if (!is_dir($outputDir)) {
            mkdir($outputDir, 0o755, true);
        }

        try {
            $this->generator->generateFromFile(
                filePath: __DIR__ . '/../fixtures/external-ref-temporal/root.yml',
                outputDirectory: $outputDir,
                namespace: 'TemporalNs',
            );

            // Event is an external schema (sub/event.yml); its `at` property $refs './types.yml'
            // RELATIVE TO that file, not the root spec. The fix resolves the temporal ref against
            // the owner file, so `at` becomes DateTimeImmutable (the old root-relative base missed it).
            $eventFile = null;
            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($baseDir));
            foreach ($iterator as $file) {
                if ($file->getFilename() === 'Event.php') {
                    $eventFile = $file->getPathname();
                    break;
                }
            }

            $this->assertNotNull($eventFile, 'Event.php was not generated');
            $content = (string)file_get_contents($eventFile);
            $this->assertStringContainsString('use DateTimeImmutable;', $content);
            $this->assertStringContainsString('DateTimeImmutable $at', $content);
        } finally {
            if (is_dir($baseDir)) {
                $this->deleteDirectory($baseDir);
            }
        }
    }

    /**
     * The three-part `--ref` is the whole mapping in one value: no `--ref-namespace` to line up by key.
     */
    public function testThreePartRefNamesDirectoryAndNamespaceTogether(): void
    {
        $unique = uniqid('openapi_reftriple_', true);
        $baseDir = sys_get_temp_dir() . '/openapi_dto_generator_' . $unique;
        $outputDir = $baseDir . '/Layer/WidgetApi/Dto';
        $commonOutputDir = $baseDir . '/Layer/Common/Dto';
        $commonRefDir = __DIR__ . '/../fixtures/external-ref/common';
        mkdir($outputDir, 0o755, true);

        try {
            $this->generator->setExternalRefMappings(
                refDirectoryPairs: [$commonRefDir . '=' . $commonOutputDir . '=\Acme\Layer\Common\Dto'],
                refNamespacePairs: [],
            );
            $this->generator->generateFromFile(
                filePath: __DIR__ . '/../fixtures/external-ref/root.yaml',
                outputDirectory: $outputDir,
                namespace: 'Acme\Layer\WidgetApi\Dto',
            );

            $this->assertStringContainsString(
                needle: 'namespace Acme\Layer\Common\Dto;',
                haystack: (string)file_get_contents($commonOutputDir . '/Test.php'),
                message: 'a leading backslash on the namespace is a spelling, not part of the name',
            );
            $this->assertStringContainsString(
                needle: 'use Acme\Layer\Common\Dto\Test;',
                haystack: (string)file_get_contents($outputDir . '/LocalResponse.php'),
            );
        } finally {
            if (is_dir($baseDir)) {
                $this->deleteDirectory($baseDir);
            }
        }
    }

    /**
     * The two forms mix — each mapping is complete in itself — and the CLI accepts the three-part one.
     */
    public function testThreePartAndTwoPartRefMixOnTheCommandLine(): void
    {
        $unique = uniqid('openapi_refmix_', true);
        $baseDir = sys_get_temp_dir() . '/openapi_dto_generator_' . $unique;
        $outputDir = $baseDir . '/Layer/WidgetApi/Dto';
        $fixtures = __DIR__ . '/../fixtures/external-ref';
        mkdir($outputDir, 0o755, true);

        try {
            $exitCode = (new CommandTester($this->generator))->execute([
                '--file' => $fixtures . '/root.yaml',
                '--directory' => $outputDir,
                '--namespace' => 'Acme\Layer\WidgetApi\Dto',
                '--ref' => [
                    $fixtures . '/common=' . $baseDir . '/Shared=Acme\Shared',
                    $fixtures . '/test/common=' . $baseDir . '/Unused',
                ],
                '--ref-namespace' => [$fixtures . '/test/common=Acme\Unused'],
            ]);

            $this->assertSame(0, $exitCode);
            $this->assertStringContainsString(
                needle: 'namespace Acme\Shared;',
                haystack: (string)file_get_contents($baseDir . '/Shared/Test.php'),
            );
        } finally {
            if (is_dir($baseDir)) {
                $this->deleteDirectory($baseDir);
            }
        }
    }

    /**
     * A mapping stated twice is refused rather than one half silently winning.
     *
     * @param array<int, string> $refs
     * @param array<int, string> $refNamespaces
     */
    #[DataProvider('conflictingRefMappings')]
    public function testConflictingOrMalformedRefMappingsAreRefused(array $refs, array $refNamespaces, string $message): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($message);

        $this->generator->setExternalRefMappings($refs, $refNamespaces);
    }

    /**
     * @return iterable<string, array{array<int, string>, array<int, string>, string}>
     */
    public static function conflictingRefMappings(): iterable
    {
        yield 'three-part plus --ref-namespace' => [
            ['/some/common=/out/Common=App\Common'],
            ['/some/common=App\Other'],
            'already names its namespace',
        ];
        yield 'the same key as a pair and a triple' => [
            ['/some/common=/out/Common', '/some/common=/out/Again=App\Again'],
            ['/some/common=App\Common'],
            'more than once',
        ];
        yield 'the same key as two triples' => [
            ['/some/common=/out/Common=App\Common', '/some/common=/out/Again=App\Again'],
            [],
            'more than once',
        ];
        yield 'two different two-part directories' => [
            ['/some/common=/out/Common', '/some/common=/out/Again'],
            ['/some/common=App\Common'],
            'more than once',
        ];
        yield 'two different namespaces' => [
            ['/some/common=/out/Common'],
            ['/some/common=App\Common', '/some/common=App\Again'],
            'more than once',
        ];
        yield 'a fourth part' => [['/some/common=/out/Common=App\Common=Extra'], [], 'Invalid --ref value'];
        yield 'an empty namespace' => [['/some/common=/out/Common='], [], 'Invalid --ref value'];
        yield 'an empty directory' => [['/some/common==App\Common'], [], 'Invalid --ref value'];
        yield 'a placeholder on a key without a wildcard' => [
            ['/some/common=/out/{1}=App\Common'],
            [],
            'wildcard segment',
        ];
        yield 'a placeholder past the last wildcard' => [
            ['/some/*/common=/out/{1}=App\{2}'],
            [],
            'uses {2}',
        ];
        yield 'a two-part directory placeholder past the last wildcard' => [
            ['/some/*/common=/out/{3}'],
            ['/some/*/common=App\{1}'],
            'uses {3}',
        ];
    }

    /**
     * Writes `<root>/specs/<module>/common/<module>.json` for each module, and `<root>/specs/root.json`
     * referencing a schema from each; returns the root document's path.
     *
     * @param array<int, string> $modules
     */
    private function writeModuleDocuments(string $root, array $modules): string
    {
        $properties = [];
        foreach ($modules as $module) {
            mkdir($root . '/specs/' . $module . '/common', 0o755, true);
            // `user_reports` → `UserReportsBadge`: a schema name the normalizer leaves as it is.
            $schemaName = str_replace('_', '', ucwords($module, '_')) . 'Badge';
            file_put_contents(
                filename: $root . '/specs/' . $module . '/common/' . $module . '.json',
                data: json_encode(value: ['openapi' => '3.1.0', 'components' => ['schemas' => [
                    $schemaName => ['type' => 'object', 'properties' => ['label' => ['type' => 'string']]],
                ]]], flags: JSON_THROW_ON_ERROR),
            );
            $properties[$module] = ['$ref' => $module . '/common/' . $module . '.json#/components/schemas/' . $schemaName];
        }
        file_put_contents(
            filename: $root . '/specs/root.json',
            data: json_encode(value: ['openapi' => '3.1.0', 'components' => ['schemas' => [
                'Holder' => ['type' => 'object', 'properties' => $properties],
            ]]], flags: JSON_THROW_ON_ERROR),
        );

        return $root . '/specs/root.json';
    }

    /**
     * One mask maps every module's `common` directory, and `{1}` carries the module into both the
     * directory and the namespace — in class-name case in both, so PSR-4 finds each class.
     */
    public function testRefMaskMapsEveryMatchingDirectoryWithItsOwnPlaceholders(): void
    {
        $root = sys_get_temp_dir() . '/openapi_dto_generator_' . uniqid('refmask_', true);
        try {
            $rootDocument = $this->writeModuleDocuments($root, ['alpha', 'beta']);
            $this->generator->setExternalRefMappings(
                refDirectoryPairs: [$root . '/specs/*/common=' . $root . '/out/{1}/Common=Acme\{1}\Common'],
                refNamespacePairs: [],
            );
            $this->generator->generateFromFile(
                filePath: $rootDocument,
                outputDirectory: $root . '/out/Root',
                namespace: 'Acme\Root',
            );

            foreach (['alpha' => 'Alpha', 'beta' => 'Beta'] as $module => $segment) {
                $this->assertContains($segment, (array)scandir($root . '/out'), $module);
                $this->assertContains('Common', (array)scandir($root . '/out/' . $segment), $module);
                $this->assertContains($segment . 'Badge.php', (array)scandir($root . '/out/' . $segment . '/Common'), $module);
                $this->assertStringContainsString(
                    needle: 'namespace Acme\\' . $segment . '\Common;',
                    haystack: (string)file_get_contents($root . '/out/' . $segment . '/Common/' . $segment . 'Badge.php'),
                );
            }
        } finally {
            if (is_dir($root)) {
                $this->deleteDirectory($root);
            }
        }
    }

    /**
     * An exact file beats a containing directory, the DEEPEST directory beats a shallower one — it used
     * to be the first in option order — and a mask only applies where no plain key does.
     */
    public function testRefKeysResolveExactThenDeepestDirectoryThenMask(): void
    {
        $root = sys_get_temp_dir() . '/openapi_dto_generator_' . uniqid('refprecedence_', true);
        try {
            $rootDocument = $this->writeModuleDocuments($root, ['alpha', 'beta', 'gamma']);
            $this->generator->setExternalRefMappings(
                refDirectoryPairs: [
                    $root . '/specs/*/common=' . $root . '/out/Masked/{1}=Acme\Masked\{1}',
                    $root . '/specs=' . $root . '/out/Shallow=Acme\Shallow',
                    $root . '/specs/beta/common=' . $root . '/out/Deep=Acme\Deep',
                    $root . '/specs/gamma/common/gamma.json=' . $root . '/out/Exact=Acme\Exact',
                ],
                refNamespacePairs: [],
            );
            $this->generator->generateFromFile(
                filePath: $rootDocument,
                outputDirectory: $root . '/out/Root',
                namespace: 'Acme\Root',
            );

            $this->assertContains('AlphaBadge.php', (array)scandir($root . '/out/Shallow'), 'a directory beats a mask');
            $this->assertContains('BetaBadge.php', (array)scandir($root . '/out/Deep'), 'the deepest directory wins');
            $this->assertContains('GammaBadge.php', (array)scandir($root . '/out/Exact'), 'an exact file wins');
            $this->assertDirectoryDoesNotExist($root . '/out/Masked');
        } finally {
            if (is_dir($root)) {
                $this->deleteDirectory($root);
            }
        }
    }

    /**
     * The README example, through the command line, with a RELATIVE mask: the literal prefix
     * (`specs`) is resolved against the working directory like any other relative --ref key, and a
     * module name with an underscore lands as one class-name-cased segment in both places.
     */
    public function testRelativeRefMaskOnTheCommandLine(): void
    {
        $root = sys_get_temp_dir() . '/openapi_dto_generator_' . uniqid('refmaskcli_', true);
        $workingDirectory = getcwd();
        $this->assertIsString($workingDirectory);
        try {
            $this->writeModuleDocuments($root, ['billing', 'user_reports']);
            chdir($root);
            $exitCode = (new CommandTester($this->generator))->execute([
                '--file' => 'specs/root.json',
                '--directory' => 'src/Generated/Root',
                '--namespace' => 'App\Generated\Root',
                '--ref' => ['specs/*/common=src/Generated/{1}/Common=App\Generated\{1}\Common'],
            ]);

            $this->assertSame(0, $exitCode);
            $this->assertContains('UserReports', (array)scandir($root . '/src/Generated'));
            $this->assertContains('UserReportsBadge.php', (array)scandir($root . '/src/Generated/UserReports/Common'));
            $this->assertStringContainsString(
                needle: 'namespace App\Generated\UserReports\Common;',
                haystack: (string)file_get_contents($root . '/src/Generated/UserReports/Common/UserReportsBadge.php'),
            );
            $this->assertStringContainsString(
                needle: 'namespace App\Generated\Billing\Common;',
                haystack: (string)file_get_contents($root . '/src/Generated/Billing/Common/BillingBadge.php'),
            );
        } finally {
            chdir($workingDirectory);
            if (is_dir($root)) {
                $this->deleteDirectory($root);
            }
        }
    }

    /**
     * The two-part form takes a mask too: the same mask key in `--ref` and `--ref-namespace`, each
     * with its own placeholders.
     */
    public function testTwoPartRefMaskWithRefNamespace(): void
    {
        $root = sys_get_temp_dir() . '/openapi_dto_generator_' . uniqid('refmasktwo_', true);
        try {
            $rootDocument = $this->writeModuleDocuments($root, ['alpha']);
            $this->generator->setExternalRefMappings(
                refDirectoryPairs: [$root . '/specs/*/common=' . $root . '/out/{1}'],
                refNamespacePairs: [$root . '/specs/*/common=Acme\{1}'],
            );
            $this->generator->generateFromFile(
                filePath: $rootDocument,
                outputDirectory: $root . '/out/Root',
                namespace: 'Acme\Root',
            );

            $this->assertContains('AlphaBadge.php', (array)scandir($root . '/out/Alpha'));
            $this->assertStringContainsString(
                needle: 'namespace Acme\Alpha;',
                haystack: (string)file_get_contents($root . '/out/Alpha/AlphaBadge.php'),
            );
        } finally {
            if (is_dir($root)) {
                $this->deleteDirectory($root);
            }
        }
    }

    /**
     * `?` and `[…]` are wildcards as much as `*`; a mask may end in a file name; a mask that matches
     * nothing changes nothing — the file keeps its default placement, as an unmatched key always did.
     */
    public function testRefMaskWildcardsFileMasksAndUnmatchedMasks(): void
    {
        $root = sys_get_temp_dir() . '/openapi_dto_generator_' . uniqid('refmaskforms_', true);
        try {
            $rootDocument = $this->writeModuleDocuments($root, ['alpha', 'beta', 'gamma']);
            $this->generator->setExternalRefMappings(
                refDirectoryPairs: [
                    $root . '/specs/alph?/common=' . $root . '/out/Question/{1}=Acme\Question\{1}',
                    $root . '/specs/[b]eta/common/*.json=' . $root . '/out/Bracket/{1}/{2}=Acme\Bracket\{1}\{2}',
                    $root . '/specs/*/nowhere=' . $root . '/out/Never/{1}=Acme\Never\{1}',
                ],
                refNamespacePairs: [],
            );
            $this->generator->generateFromFile(
                filePath: $rootDocument,
                outputDirectory: $root . '/out/Root',
                namespace: 'Acme\Root',
            );

            $this->assertContains('AlphaBadge.php', (array)scandir($root . '/out/Question/Alpha'));
            // `{2}` is the file segment `beta.json`, class-name-cased like any other.
            $this->assertContains('BetaJson', (array)scandir($root . '/out/Bracket/Beta'));
            $this->assertContains('BetaBadge.php', (array)scandir($root . '/out/Bracket/Beta/BetaJson'));
            $this->assertDirectoryDoesNotExist($root . '/out/Never');
            // gamma matched no mask: default placement, under the output directory by its namespace.
            $this->assertContains('GammaBadge.php', (array)scandir($root . '/out/Root/Gamma/Common'));
        } finally {
            if (is_dir($root)) {
                $this->deleteDirectory($root);
            }
        }
    }

    public function testAFileMatchingTwoRefMasksIsRefused(): void
    {
        $root = sys_get_temp_dir() . '/openapi_dto_generator_' . uniqid('refmasks_', true);
        try {
            $rootDocument = $this->writeModuleDocuments($root, ['alpha']);
            $this->generator->setExternalRefMappings(
                refDirectoryPairs: [
                    $root . '/specs/*/common=' . $root . '/out/One/{1}=Acme\One\{1}',
                    $root . '/specs/alpha/*=' . $root . '/out/Two/{1}=Acme\Two\{1}',
                ],
                refNamespacePairs: [],
            );

            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('matches more than one --ref mask');
            $this->generator->generateFromFile(
                filePath: $rootDocument,
                outputDirectory: $root . '/out/Root',
                namespace: 'Acme\Root',
            );
        } finally {
            if (is_dir($root)) {
                $this->deleteDirectory($root);
            }
        }
    }

    public function testExternalRefMappingRequiresBothDirectoryAndNamespace(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('requires a matching --ref-namespace');

        $this->generator->setExternalRefMappings(
            refDirectoryPairs: ['/some/common.yaml=/out/Common'],
            refNamespacePairs: [],
        );
    }

    public function testGeneratesCommonExternalRefsIntoSiblingCommonSchemasDirectory(): void
    {
        $unique = uniqid('openapi_common_model_', true);
        $baseDir = sys_get_temp_dir() . '/openapi_dto_generator_' . $unique;
        $specDir = $baseDir . '/specs';
        $commonDir = $baseDir . '/common';
        $outputDir = $baseDir . '/Generated/Module/Schemas';

        mkdir($specDir, 0o755, true);
        mkdir($commonDir, 0o755, true);

        file_put_contents(
            filename: $specDir . '/module.yml',
            data: <<<'YAML'
                openapi: 3.0.0
                info:
                  title: Module
                  version: 1.0.0
                paths: { }
                components:
                  schemas:
                    ModuleResponse:
                      type: object
                      required:
                        - response
                      properties:
                        response:
                          $ref: '../common/common_response.yml#/components/schemas/TestResponse'
                YAML,
        );

        file_put_contents(
            filename: $commonDir . '/common_response.yml',
            data: <<<'YAML'
                openapi: 3.0.0
                info:
                  title: TestResponse
                  version: 1.0.0
                paths: { }
                components:
                  schemas:
                    TestResponse:
                      type: object
                      required:
                        - success
                      properties:
                        success:
                          type: boolean
                YAML,
        );

        // `../common` is outside the root document's directory, and `Generated/Common` outside
        // `--directory`: the user names both with one `--ref`, and the classes land where the
        // `common` convention would have put them.
        $this->generator->setExternalRefMappings(
            refDirectoryPairs: [$commonDir . '=' . $baseDir . '/Generated/Common/Schemas=TestNamespace\Common\Schemas'],
            refNamespacePairs: [],
        );

        try {
            $count = $this->generator->generateFromFile(
                filePath: $specDir . '/module.yml',
                outputDirectory: $outputDir,
                namespace: 'TestNamespace\Module\Schemas',
            );

            $this->assertGreaterThanOrEqual(2, $count);

            $externalFile = $baseDir . '/Generated/Common/Schemas/TestResponse.php';
            $this->assertFileExists($externalFile);
            $externalContent = file_get_contents($externalFile);
            $this->assertStringContainsString('namespace TestNamespace\Common\Schemas;', $externalContent);

            $localFile = $outputDir . '/ModuleResponse.php';
            $this->assertFileExists($localFile);
            $localContent = file_get_contents($localFile);
            $this->assertStringContainsString('namespace TestNamespace\Module\Schemas;', $localContent);
            $this->assertStringContainsString('use TestNamespace\Common\Schemas\TestResponse;', $localContent);
            $this->assertStringContainsString('private readonly TestResponse $response', $localContent);
        } finally {
            if (is_dir($baseDir)) {
                $this->deleteDirectory($baseDir);
            }
        }
    }

    public function testExternalCommonSchemaAliasDoesNotGenerateLocalDuplicate(): void
    {
        $unique = uniqid('openapi_common_alias_', true);
        $baseDir = sys_get_temp_dir() . '/openapi_dto_generator_' . $unique;
        $specDir = $baseDir . '/specs';
        $commonDir = $baseDir . '/common';
        $outputDir = $baseDir . '/Generated/Module/Schemas';

        mkdir($specDir, 0o755, true);
        mkdir($commonDir, 0o755, true);

        file_put_contents(
            filename: $specDir . '/module.yml',
            data: <<<'YAML'
                openapi: 3.0.0
                info:
                  title: Module
                  version: 1.0.0
                paths: { }
                components:
                  schemas:
                    TestResponse:
                      $ref: '../common/common_response.yml#/components/schemas/TestResponse'
                    ModuleResponse:
                      type: object
                      required:
                        - response
                      properties:
                        response:
                          $ref: '#/components/schemas/TestResponse'
                YAML,
        );

        file_put_contents(
            filename: $commonDir . '/common_response.yml',
            data: <<<'YAML'
                openapi: 3.0.0
                info:
                  title: TestResponse
                  version: 1.0.0
                paths: { }
                components:
                  schemas:
                    TestResponse:
                      type: object
                      required:
                        - success
                      properties:
                        success:
                          type: boolean
                YAML,
        );

        // `../common` is outside the root document's directory, and `Generated/Common` outside
        // `--directory`: the user names both with one `--ref`, and the classes land where the
        // `common` convention would have put them.
        $this->generator->setExternalRefMappings(
            refDirectoryPairs: [$commonDir . '=' . $baseDir . '/Generated/Common/Schemas=TestNamespace\Common\Schemas'],
            refNamespacePairs: [],
        );

        try {
            $count = $this->generator->generateFromFile(
                filePath: $specDir . '/module.yml',
                outputDirectory: $outputDir,
                namespace: 'TestNamespace\Module\Schemas',
            );

            $this->assertGreaterThanOrEqual(2, $count);

            $externalFile = $baseDir . '/Generated/Common/Schemas/TestResponse.php';
            $this->assertFileExists($externalFile);

            $localDuplicate = $outputDir . '/TestResponse.php';
            $this->assertFileDoesNotExist($localDuplicate);

            $localFile = $outputDir . '/ModuleResponse.php';
            $this->assertFileExists($localFile);
            $localContent = file_get_contents($localFile);
            $this->assertStringContainsString('use TestNamespace\Common\Schemas\TestResponse;', $localContent);
            $this->assertStringContainsString('private readonly TestResponse $response', $localContent);
        } finally {
            if (is_dir($baseDir)) {
                $this->deleteDirectory($baseDir);
            }
        }
    }

    public function testAllOfLastTypeWinsForProperty(): void
    {
        $openApi = Yaml::parseFile(__DIR__ . '/../fixtures/allof-last-type-wins.yaml');
        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'TestNamespace');

        $file = $this->outputDirectory . '/AllOfSample.php';
        $this->assertFileExists($file);
        $content = file_get_contents($file);

        $this->assertStringContainsString('private readonly string $value', $content);
        $this->assertStringNotContainsString('private readonly int $value', $content);
    }

    /**
     * Two `allOf` members declaring one property with types no value satisfies at once: the key can only be
     * absent. Since 5.0 runtime generates the document — the body is judged by its wire schema, where both
     * declarations hold, so a body that sends the key is refused and one that leaves it out passes; the
     * class holds the property as `mixed`. Since 5.3.4 every mode does: symfony, laravel-data and yii3 refused
     * the document ("Property merge conflict"), a valid one — `FrameworkCompositionSoakTest` judges the bodies.
     */
    public function testMultiRefAllOfMergeOfConflictingPropertyTypesAdmitsOnlyTheAbsentKey(): void
    {
        $openApi = [
            'openapi' => '3.0.3',
            'info' => ['title' => 'merge conflict', 'version' => '1.0.0'],
            'paths' => [],
            'components' => ['schemas' => [
                'A' => ['type' => 'object', 'properties' => ['id' => ['type' => 'integer']]],
                'B' => ['type' => 'object', 'properties' => ['id' => ['type' => 'string']]],
                'Merged' => ['allOf' => [
                    ['$ref' => '#/components/schemas/A'],
                    ['$ref' => '#/components/schemas/B'],
                ]],
            ]],
        ];

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'MergeConflictNs');
        foreach (glob($this->outputDirectory . '/*.php') ?: [] as $file) {
            require_once $file;
        }
        $accepts = static function (string $json): bool {
            try {
                (new DtoDeserializer())->deserialize(
                    request: Request::create(uri: '/', method: 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: $json),
                    dtoClass: 'MergeConflictNs\Merged',
                );
            } catch (RuntimeException) {
                return false;
            }

            return true;
        };
        $this->assertSame(
            expected: ['{}' => true, '{"id":1}' => false, '{"id":"a"}' => false],
            actual: ['{}' => $accepts('{}'), '{"id":1}' => $accepts('{"id":1}'), '{"id":"a"}' => $accepts('{"id":"a"}')],
        );

        ob_start();
        try {
            (new GenerateDtoCommand())->generateFromArray($openApi, $this->outputDirectory . '/symfony', 'MergeConflictSf', 'symfony');
        } finally {
            ob_end_clean();
        }
        $this->assertStringContainsString('mixed $id', (string)file_get_contents($this->outputDirectory . '/symfony/Merged.php'));
    }

    public function testQueryParametersWithDefaults(): void
    {
        $openApi = Yaml::parseFile(__DIR__ . '/../fixtures/test-all-features.yaml');
        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'TestNamespace');

        $queryParamsFile = $this->outputDirectory . '/UsersPostsGetQueryParams.php';
        $this->assertFileExists($queryParamsFile);

        $content = file_get_contents($queryParamsFile);
        // Page has default value of 1
        $this->assertStringContainsString('= 1', $content);
    }

    public function testGeneratedFilesCount(): void
    {
        $openApi = Yaml::parseFile(__DIR__ . '/../fixtures/test-all-features.yaml');
        $count = $this->generator->generateFromArray($openApi, $this->outputDirectory, 'TestNamespace');

        // Should generate many DTOs, enums, and parameter classes
        $this->assertGreaterThan(20, $count);
    }

    public function testNamespaceIsCorrect(): void
    {
        $openApi = Yaml::parseFile(__DIR__ . '/../fixtures/test-all-features.yaml');
        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'My\Custom\Namespace');

        $postFile = $this->outputDirectory . '/Post.php';
        $this->assertFileExists($postFile);

        $content = file_get_contents($postFile);
        $this->assertStringContainsString('namespace My\Custom\Namespace;', $content);
    }

    public function testOutputDirectoryIsCleanedBeforeGeneration(): void
    {
        // Create a dummy file
        file_put_contents($this->outputDirectory . '/dummy.txt', 'test');
        $this->assertFileExists($this->outputDirectory . '/dummy.txt');

        // Generate DTOs
        $openApi = Yaml::parseFile(__DIR__ . '/../fixtures/test-all-features.yaml');
        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'TestNamespace');

        // Dummy file should be removed
        $this->assertFileDoesNotExist($this->outputDirectory . '/dummy.txt');
    }

    public function testPathParametersAreAlwaysRequiredAndQueryRequiredSupportsStringFlags(): void
    {
        $openApi = Yaml::parseFile(__DIR__ . '/../fixtures/path-query-required-coercion.yaml');
        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'TestNamespace');

        $queryParamsFile = $this->outputDirectory . '/ApiTestCatsActionsGetQueryParams.php';
        $this->assertFileExists($queryParamsFile);

        $content = file_get_contents($queryParamsFile);
        self::assertIsString($content);

        // Path params must always stay non-nullable.
        $this->assertStringContainsString('private readonly string $id', $content);
        $this->assertStringContainsString('private readonly int $actionId', $content);
        $this->assertStringNotContainsString('private readonly ?string $id', $content);

        // Query required flags from malformed specs still map as required/non-nullable.
        $this->assertStringContainsString('private readonly int $page', $content);
        $this->assertStringContainsString('private readonly int|UnsetValue|null $limit', $content);
        $this->assertStringContainsString('public function isPageProvided(): bool', $content);
        $this->assertStringContainsString('public function isLimitProvided(): bool', $content);
        $this->assertStringContainsString('return $this->pageProvided;', $content);
        $this->assertStringContainsString('return $this->limitProvided;', $content);
        $this->assertStringNotContainsString("Field \"limit\" wasn\\'t provided in request", $content);
    }

    public function testHyphenatedOpenApiNameKeepsAliasAndRequiredMapping(): void
    {
        $openApi = [
            'openapi' => '3.0.3',
            'info' => [
                'title' => 'Hyphenated fields',
                'version' => '1.0.0',
            ],
            'paths' => [],
            'components' => [
                'schemas' => [
                    'HyphenFieldModel' => [
                        'type' => 'object',
                        'required' => ['test-process'],
                        'properties' => [
                            'test-process' => ['type' => 'string'],
                            'processed' => ['type' => 'string'],
                        ],
                    ],
                ],
            ],
        ];

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'TestNamespace');

        $file = $this->outputDirectory . '/HyphenFieldModel.php';
        $this->assertFileExists($file);
        $content = file_get_contents($file);

        // PHP property remains valid identifier while alias keeps original OpenAPI key.
        $this->assertStringContainsString('private readonly string $testProcess', $content);
        $this->assertWireNameOf(content: $content, property: 'testProcess', wireName: 'test-process');
        $this->assertStringContainsString('public function isTestProcessProvided(): bool', $content);

        $this->assertWireNameOf(content: $content, property: 'processed', wireName: 'processed');
        $this->assertStringContainsString("'openApiName' => 'test-process',\n                'required' => true,", $content);

        // Getter should not be guarded by inRequest flag.
        $this->assertStringNotContainsString('if (!$this->processedProvided) {', $content);
        $this->assertStringNotContainsString("Field \"processed\" wasn\\'t provided in request", $content);
    }

    public function testAClassWhosePropertiesAllKeepTheirOpenApiNamesEmitsAnEmptyAliasMap(): void
    {
        $openApi = [
            'openapi' => '3.0.3',
            'info' => [
                'title' => 'Identity aliases',
                'version' => '1.0.0',
            ],
            'paths' => [],
            'components' => [
                'schemas' => [
                    'PlainModel' => [
                        'type' => 'object',
                        'properties' => [
                            'id' => ['type' => 'string'],
                            'name' => ['type' => 'string'],
                        ],
                    ],
                ],
            ],
        ];

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'TestNamespace');

        $content = (string)file_get_contents($this->outputDirectory . '/PlainModel.php');

        // Since 5.1 no class carries an alias map: the wire names are the normalization map's `openApiName`.
        $this->assertStringNotContainsString('getAliases', $content);
        $this->assertStringNotContainsString('$aliases', $content);
    }

    public function testPlaceholderStyleOpenApiNameKeepsAliasAndRequiredMapping(): void
    {
        $openApi = [
            'openapi' => '3.0.3',
            'info' => [
                'title' => 'Placeholder fields',
                'version' => '1.0.0',
            ],
            'paths' => [],
            'components' => [
                'schemas' => [
                    'PlaceholderFieldModel' => [
                        'type' => 'object',
                        'required' => ['<<test name>>'],
                        'properties' => [
                            '<<test name>>' => ['type' => 'string'],
                        ],
                    ],
                ],
            ],
        ];

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'TestNamespace');

        $file = $this->outputDirectory . '/PlaceholderFieldModel.php';
        $this->assertFileExists($file);
        $content = file_get_contents($file);

        $this->assertStringContainsString('private readonly string $testName', $content);
        $this->assertWireNameOf(content: $content, property: 'testName', wireName: '<<test name>>');
        $this->assertStringContainsString('public function isTestNameProvided(): bool', $content);
    }

    public function testUppercaseUnderscoreNameUsesCamelCaseInRequestFlagAndKeepsAlias(): void
    {
        $openApi = [
            'openapi' => '3.0.3',
            'info' => [
                'title' => 'Uppercase keys',
                'version' => '1.0.0',
            ],
            'paths' => [],
            'components' => [
                'schemas' => [
                    'MeetingTypesDto' => [
                        'type' => 'object',
                        'required' => ['TEST_NAME'],
                        'properties' => [
                            'TEST_NAME' => ['type' => 'string'],
                        ],
                    ],
                ],
            ],
        ];

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'TestNamespace');

        $file = $this->outputDirectory . '/MeetingTypesDto.php';
        $this->assertFileExists($file);
        $content = file_get_contents($file);

        $this->assertStringContainsString('private readonly string $testName', $content);
        $this->assertStringContainsString('private bool $testNameProvided = false;', $content);
        $this->assertWireNameOf(content: $content, property: 'testName', wireName: 'TEST_NAME');
        $this->assertStringContainsString('return $this->testNameProvided;', $content);
    }

    public function testGenerationFailsWhenTwoPropertiesNormalizeToSameCamelCaseName(): void
    {
        $openApi = [
            'openapi' => '3.0.3',
            'info' => ['title' => 'Collision test', 'version' => '1.0.0'],
            'paths' => [],
            'components' => [
                'schemas' => [
                    'CollisionModel' => [
                        'type' => 'object',
                        'properties' => [
                            'test_param' => ['type' => 'string'],
                            'test-param' => ['type' => 'string'],
                        ],
                    ],
                ],
            ],
        ];

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Property name collision in CollisionModel');
        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'TestNamespace');
    }

    public function testGenerationFailsWhenQueryParameterNamesNormalizeToSameCamelCaseName(): void
    {
        $openApi = [
            'openapi' => '3.0.3',
            'info' => ['title' => 'Param collision test', 'version' => '1.0.0'],
            'paths' => [
                '/items' => [
                    'get' => [
                        'parameters' => [
                            [
                                'name' => 'user_id',
                                'in' => 'query',
                                'required' => false,
                                'schema' => ['type' => 'string'],
                            ],
                            [
                                'name' => 'user-id',
                                'in' => 'query',
                                'required' => false,
                                'schema' => ['type' => 'string'],
                            ],
                        ],
                        'responses' => ['200' => ['description' => 'ok']],
                    ],
                ],
            ],
            'components' => ['schemas' => []],
        ];

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Property name collision in ItemsGetQueryParams');
        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'TestNamespace');
    }

    public function testAdditionalPropertiesMapGeneratesArrayTypeAndNoNestedClass(): void
    {
        $openApi = Yaml::parseFile(__DIR__ . '/../fixtures/additional-properties.yaml');
        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'TestNamespace');

        $file = $this->outputDirectory . '/TestMapModel.php';
        $this->assertFileExists($file);
        $content = file_get_contents($file);

        $this->assertStringContainsString('private array $testMap', $content);
        // A map is a string-keyed type, not a list, and serializes as a JSON object.
        $this->assertStringContainsString('@var array<string, string>', $content);
        $this->assertStringContainsString("'type' => 'object'", $content);
        $this->assertStringContainsString('= $this->testMap === null ? null : (object)$this->testMap;', $content);
        // A map's adder is keyed: ($key, $item), not a list ($item).
        $this->assertStringContainsString('public function addItemToTestMap(string $key, string $item): void', $content);
        $this->assertStringContainsString('$this->testMap[$key] = $item;', $content);
        $this->assertStringContainsString('public static function getConstraints(): array', $content);
        $this->assertStringContainsString('private bool $testMapProvided = false;', $content);
        $this->assertFileDoesNotExist($this->outputDirectory . '/TestMapModelTestMap.php');
    }

    public function testNumericPropertyKeysFromReferencedSchemaAreGenerated(): void
    {
        $openApi = [
            'openapi' => '3.0.3',
            'info' => ['title' => 'Numeric keys', 'version' => '1.0.0'],
            'paths' => [],
            'components' => [
                'schemas' => [
                    'WrapperModel' => [
                        'type' => 'object',
                        'required' => ['names'],
                        'properties' => [
                            'names' => [
                                '$ref' => '#/components/schemas/SubStatusesView',
                            ],
                        ],
                    ],
                    'SubStatusesView' => [
                        'type' => 'object',
                        'required' => [1, 2, 3, 4, 5, 6, 7, 8],
                        'properties' => [
                            1 => ['type' => 'string'],
                            2 => ['type' => 'string'],
                            3 => ['type' => 'string'],
                            4 => ['type' => 'string'],
                            5 => ['type' => 'string'],
                            6 => ['type' => 'string'],
                            7 => ['type' => 'string'],
                            8 => ['type' => 'string'],
                        ],
                    ],
                ],
            ],
        ];

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'TestNamespace');

        $file = $this->outputDirectory . '/SubStatusesView.php';
        $this->assertFileExists($file);
        $content = file_get_contents($file);

        $this->assertStringContainsString('private readonly string $value1', $content);
        $this->assertStringContainsString('private readonly string $value8', $content);
        $this->assertWireNameOf(content: $content, property: 'value1', wireName: '1');
        $this->assertWireNameOf(content: $content, property: 'value8', wireName: '8');
    }

    public function testAdditionalPropertiesRefObjectMapGeneratesArrayOfDto(): void
    {
        $openApi = [
            'openapi' => '3.0.3',
            'info' => ['title' => 'Map ref', 'version' => '1.0.0'],
            'paths' => [],
            'components' => [
                'schemas' => [
                    'WrapperNamesModel' => [
                        'type' => 'object',
                        'required' => ['namesById'],
                        'properties' => [
                            'namesById' => [
                                'type' => 'object',
                                'additionalProperties' => [
                                    '$ref' => '#/components/schemas/NameItemView',
                                ],
                            ],
                        ],
                    ],
                    'NameItemView' => [
                        'type' => 'object',
                        'required' => ['id', 'name1', 'flag1'],
                        'properties' => [
                            'id' => ['type' => 'integer'],
                            'name1' => ['type' => 'string'],
                            'flag1' => ['type' => 'boolean'],
                        ],
                    ],
                ],
            ],
        ];

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'TestNamespace');

        $wrapper = $this->outputDirectory . '/WrapperNamesModel.php';
        $this->assertFileExists($wrapper);
        $wrapperContent = file_get_contents($wrapper);

        $this->assertStringContainsString('private array $namesById', $wrapperContent);
        // Map of DTOs: string-keyed value type, serialized as an object.
        $this->assertStringContainsString('@var array<string, NameItemView>', $wrapperContent);
        $this->assertStringContainsString('= $this->namesById === null ? null : (object)$this->namesById;', $wrapperContent);
        $this->assertFileExists($this->outputDirectory . '/NameItemView.php');
    }

    public function testNullableAllOfWithSingleRef(): void
    {
        $openApi = Yaml::parseFile(__DIR__ . '/../fixtures/nullable-allof.yaml');
        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'TestNamespace');

        // Test User with single $ref in nullable allOf
        $userFile = $this->outputDirectory . '/UserWithSingleRef.php';
        $this->assertFileExists($userFile);

        $content = file_get_contents($userFile);
        $this->assertStringContainsString('class UserWithSingleRef', $content);
        $this->assertStringContainsString('private readonly ?Cat $pet', $content);
        $this->assertStringNotContainsString('private ?mixed $pet', $content);
    }

    public function testNullableAllOfWithMultipleRefs(): void
    {
        $openApi = Yaml::parseFile(__DIR__ . '/../fixtures/nullable-allof.yaml');
        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'TestNamespace');

        // Test User with multiple $refs - should create merged DTO
        $userFile = $this->outputDirectory . '/UserWithMultipleRefs.php';
        $this->assertFileExists($userFile);

        $userContent = file_get_contents($userFile);
        $this->assertStringContainsString('class UserWithMultipleRefs', $userContent);
        $this->assertStringContainsString('private readonly ?UserWithMultipleRefsPet $pet', $userContent);

        // Check merged DTO exists and contains all properties
        $petFile = $this->outputDirectory . '/UserWithMultipleRefsPet.php';
        $this->assertFileExists($petFile);

        $petContent = file_get_contents($petFile);
        $this->assertStringContainsString('class UserWithMultipleRefsPet', $petContent);

        // Should have properties from Cat (meow + name from Pet)
        $this->assertStringContainsString('private readonly string $meow', $petContent);
        $this->assertStringContainsString('private readonly string $name', $petContent);

        // Should have properties from Dog (bark)
        $this->assertStringContainsString('private readonly string $bark', $petContent);

        // Should have extraProperty (last definition wins)
        $this->assertStringContainsString('private readonly string $extraProperty', $petContent);

        // Should have description from last definition
        $this->assertStringContainsString('This should win (last definition)', $petContent);

        // Should NOT have inheritance (multiple $refs means merge, not extend)
        $this->assertStringNotContainsString('extends', $petContent);
    }

    public function testNullableInsideAllOfWithSingleRef(): void
    {
        // OAS 3.0 spec-valid alternative: nullable: true as a branch inside allOf
        // allOf: [{$ref: '...'}, {nullable: true}]
        // Must produce the same result as: nullable: true + allOf: [{$ref: '...'}]
        $openApi = Yaml::parseFile(__DIR__ . '/../fixtures/nullable-allof.yaml');
        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'TestNamespace');

        $userFile = $this->outputDirectory . '/UserWithNullableInsideAllOf.php';
        $this->assertFileExists($userFile);

        $content = file_get_contents($userFile);
        $this->assertStringContainsString('class UserWithNullableInsideAllOf', $content);
        // Must generate ?Cat, not a spurious merged DTO
        $this->assertStringContainsString('private readonly ?Cat $pet', $content);
        $this->assertStringNotContainsString('private ?mixed $pet', $content);
        // No extra merged DTO class must be created for this property
        $this->assertFileDoesNotExist($this->outputDirectory . '/UserWithNullableInsideAllOfPet.php');
        $this->assertStringContainsString('$constraints[\'pet\'] = [\'nullable\' => true];', $content);
    }

    public function testNullableInsideAllOfWithMultipleRefs(): void
    {
        // allOf: [{$ref: Cat}, {$ref: Dog}, {nullable: true}]
        // The nullable branch must be stripped before creating the merged DTO,
        // and the merged DTO must be nullable.
        $openApi = Yaml::parseFile(__DIR__ . '/../fixtures/nullable-allof.yaml');
        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'TestNamespace');

        $userFile = $this->outputDirectory . '/UserWithNullableInsideAllOfMultiRefs.php';
        $this->assertFileExists($userFile);

        $content = file_get_contents($userFile);
        $this->assertStringContainsString('class UserWithNullableInsideAllOfMultiRefs', $content);
        // Merged DTO must be nullable
        $this->assertStringContainsString('private readonly ?UserWithNullableInsideAllOfMultiRefsPet $pet', $content);

        // Merged DTO must exist and contain merged properties (Cat + Dog)
        $petFile = $this->outputDirectory . '/UserWithNullableInsideAllOfMultiRefsPet.php';
        $this->assertFileExists($petFile);

        $petContent = file_get_contents($petFile);
        $this->assertStringContainsString('private readonly string $meow', $petContent);
        $this->assertStringContainsString('private readonly string $bark', $petContent);
        $this->assertStringContainsString('$constraints[\'pet\'] = [\'nullable\' => true];', $content);
    }

    public function testMultipartBinaryFileSupport(): void
    {
        $openApi = Yaml::parseFile(__DIR__ . '/../../OpenApiExamples/example-3.0.yaml');
        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'TestNamespace');

        // Inline multipart request body
        $inlineFile = $this->outputDirectory . '/ApiTestFilePostRequest.php';
        $this->assertFileExists($inlineFile);
        $inlineContent = file_get_contents($inlineFile);
        $this->assertStringContainsString(
            needle: 'use Symfony\Component\HttpFoundation\File\UploadedFile;',
            haystack: $inlineContent,
        );
        $this->assertStringContainsString('private readonly UploadedFile $file', $inlineContent);
        $this->assertStringContainsString('public function getFile(): UploadedFile', $inlineContent);

        // Referenced multipart request body schema
        $fileRequest = $this->outputDirectory . '/FileRequest.php';
        $this->assertFileExists($fileRequest);
        $requestContent = file_get_contents($fileRequest);
        $this->assertStringContainsString('private readonly UploadedFile $file', $requestContent);
    }

    public function testDateAndDateTimeFormatSupport(): void
    {
        $openApi = Yaml::parseFile(__DIR__ . '/../../OpenApiExamples/example-3.0.yaml');
        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'TestNamespace');

        $userFile = $this->outputDirectory . '/User.php';
        $this->assertFileExists($userFile);
        $userContent = file_get_contents($userFile);
        $this->assertStringContainsString('use DateTimeImmutable;', $userContent);
        $this->assertStringContainsString('private readonly DateTimeImmutable $createdAt', $userContent);
        $this->assertStringContainsString('public function getCreatedAt(): DateTimeImmutable', $userContent);
        // date-time getter preserves sub-second precision when present, else plain 'c'.
        $this->assertStringContainsString('$this->createdAt->format(\'u\') === \'000000\'', $userContent);
        $this->assertStringContainsString('$this->createdAt->format(\'Y-m-d\TH:i:s.uP\')', $userContent);
        $this->assertStringContainsString('Expected format: yyyy-MM-dd HH:mm:ss', $userContent);

        $user2File = $this->outputDirectory . '/User2.php';
        $this->assertFileExists($user2File);
        $user2Content = file_get_contents($user2File);
        $this->assertStringContainsString('use DateTimeImmutable;', $user2Content);
        $this->assertStringContainsString('private readonly DateTimeImmutable $createdAt', $user2Content);
        $this->assertStringContainsString('public function getCreatedAt(): DateTimeImmutable', $user2Content);
        $this->assertStringContainsString('return $this->createdAt->format(\'Y-m-d\');', $user2Content);
        $this->assertStringContainsString('Expected format: Y-m-d', $user2Content);
    }

    public function testDatetimeAliasFormatSupport(): void
    {
        $openApi = Yaml::parseFile(__DIR__ . '/../fixtures/datetime-alias.yaml');
        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'TestNamespace');

        $aliasFile = $this->outputDirectory . '/AliasDateTimeModel.php';
        $this->assertFileExists($aliasFile);
        $aliasContent = file_get_contents($aliasFile);
        $this->assertStringContainsString('use DateTimeImmutable;', $aliasContent);
        $this->assertStringContainsString('private readonly DateTimeImmutable $createdAt', $aliasContent);
        $this->assertStringContainsString('public function getCreatedAt(): DateTimeImmutable', $aliasContent);
        $this->assertStringContainsString('$this->createdAt->format(\'u\') === \'000000\'', $aliasContent);
        $this->assertStringContainsString('$this->createdAt->format(\'Y-m-d\TH:i:s.uP\')', $aliasContent);
        $this->assertStringContainsString('Expected format: yyyy-MM-dd HH:mm:ss', $aliasContent);
    }

    // -------------------------------------------------------------------------
    // OpenAPI 3.1 support
    // -------------------------------------------------------------------------

    /**
     * OAS 3.1 replaced `nullable: true` with array type syntax: type: [string, null].
     */
    public function testOpenApi31NullableScalarViaArrayType(): void
    {
        $openApi = Yaml::parseFile(__DIR__ . '/../fixtures/openapi-31.yaml');
        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'TestNamespace');

        $file = $this->outputDirectory . '/NullableScalarModel.php';
        $this->assertFileExists($file);
        $content = file_get_contents($file);

        // id is required and not nullable
        $this->assertStringContainsString('private readonly int $id', $content);
        $this->assertStringNotContainsString('private readonly ?int $id', $content);

        // nickname: type: [string, null]  →  nullable string
        $this->assertStringContainsString('private readonly string|UnsetValue|null $nickname', $content);

        // score: type: [number, null]  →  nullable float
        $this->assertStringContainsString('private readonly float|UnsetValue|null $score', $content);
    }

    /**
     * OAS 3.1 uses oneOf: [{$ref: ...}, {type: null}] to express nullable $refs.
     */
    public function testOpenApi31NullableRefViaOneOfNull(): void
    {
        $openApi = Yaml::parseFile(__DIR__ . '/../fixtures/openapi-31.yaml');
        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'TestNamespace');

        $file = $this->outputDirectory . '/NullableRefModel.php';
        $this->assertFileExists($file);
        $content = file_get_contents($file);

        // pet: oneOf: [$ref: SimplePet, type: null]  →  nullable SimplePet
        $this->assertStringContainsString('private readonly SimplePet|UnsetValue|null $pet', $content);
    }

    /**
     * OAS 3.1 allows keywords alongside $ref (sibling keywords).
     * The description placed next to $ref should still be rendered in the docblock.
     */
    public function testOpenApi31RefWithSiblingDescription(): void
    {
        $openApi = Yaml::parseFile(__DIR__ . '/../fixtures/openapi-31.yaml');
        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'TestNamespace');

        $file = $this->outputDirectory . '/RefWithSiblingDescription.php';
        $this->assertFileExists($file);
        $content = file_get_contents($file);

        // companion is typed as SimplePet
        $this->assertStringContainsString('private readonly SimplePet|UnsetValue|null $companion', $content);

        // The sibling description must appear in the docblock
        $this->assertStringContainsString('The companion pet of this owner', $content);
    }

    /**
     * OAS 3.1 allows multiple non-null types in the type array: type: [string, integer].
     */
    public function testOpenApi31MultipleNonNullTypesInArrayType(): void
    {
        $openApi = Yaml::parseFile(__DIR__ . '/../fixtures/openapi-31.yaml');
        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'TestNamespace');

        $file = $this->outputDirectory . '/UnionTypeModel.php';
        $this->assertFileExists($file);
        $content = file_get_contents($file);

        // value: type: [string, integer]  →  string|int union
        $this->assertMatchesRegularExpression('/private readonly (string\|int|int\|string) \$value/', $content);
    }

    /**
     * OAS 3.1 changed exclusiveMinimum / exclusiveMaximum from boolean flags
     * (OAS 3.0) to actual numeric bounds.
     * The generator must preserve them in getConstraints() as numbers.
     */
    public function testOpenApi31ExclusiveMinMaxAsNumbers(): void
    {
        $openApi = Yaml::parseFile(__DIR__ . '/../fixtures/openapi-31.yaml');
        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'TestNamespace');

        $file = $this->outputDirectory . '/NumericConstraints31Model.php';
        $this->assertFileExists($file);
        $content = file_get_contents($file);

        // Numeric exclusiveMinimum/Maximum must be stored as-is, not as booleans
        $this->assertStringContainsString("'exclusiveMinimum' => 0", $content);
        $this->assertStringContainsString("'exclusiveMaximum' => 1000", $content);
        // Note: YAML parses 100.0 as int 100 (whole-number floats lose the decimal)
        $this->assertStringContainsString("'exclusiveMaximum' => 100", $content);
    }

    /**
     * oneOf with type: null  →  the field should be nullable.
     */
    public function testOpenApi31ExplicitNullType(): void
    {
        $openApi = Yaml::parseFile(__DIR__ . '/../fixtures/openapi-31.yaml');
        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'TestNamespace');

        $file = $this->outputDirectory . '/ExplicitNullModel.php';
        $this->assertFileExists($file);
        $content = file_get_contents($file);

        // value is nullable string (oneOf string | null)
        $this->assertStringContainsString('private readonly string|UnsetValue|null $value', $content);
    }

    /**
     * A complete 3.1 spec with request body using $ref and array-nullable type
     * must generate the expected DTO.
     */
    public function testOpenApi31RequestBodyWithNullableArrayType(): void
    {
        $openApi = Yaml::parseFile(__DIR__ . '/../fixtures/openapi-31.yaml');
        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'TestNamespace');

        $file = $this->outputDirectory . '/CreateOrderRequest.php';
        $this->assertFileExists($file);
        $content = file_get_contents($file);

        $this->assertStringContainsString('private readonly string $product', $content);
        $this->assertStringContainsString('private readonly int $quantity', $content);
        // note: type: [string, null]  →  nullable
        $this->assertStringContainsString('private readonly string|UnsetValue|null $note', $content);
    }

    public function testGeneratesQueryArrayItemConstraintsWithUuidFormat(): void
    {
        $openApi = [
            'openapi' => '3.0.0',
            'info' => [
                'title' => 'Query array item constraints',
                'version' => '1.0.0',
            ],
            'paths' => [
                '/items' => [
                    'get' => [
                        'parameters' => [
                            [
                                'name' => 'tokens',
                                'in' => 'query',
                                'required' => false,
                                'schema' => [
                                    'type' => 'array',
                                    'items' => [
                                        'type' => 'string',
                                        'format' => 'uuid',
                                    ],
                                ],
                            ],
                        ],
                        'responses' => [
                            '200' => ['description' => 'ok'],
                        ],
                    ],
                ],
            ],
            'components' => ['schemas' => []],
        ];

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'TestNamespace');

        $file = $this->outputDirectory . '/ItemsGetQueryParams.php';
        $this->assertFileExists($file);
        $content = (string)file_get_contents($file);

        $this->assertStringContainsString(
            needle: '$constraints[\'tokens\'] = [\'type\' => \'array\', \'items\' => [\'type\' => \'string\', \'format\' => \'uuid\']];',
            haystack: $content,
        );
    }

    public function testCopyCommonServices(): void
    {
        $namespace = 'MyApp\Generated';
        $this->generator->copyCommonServices($this->outputDirectory, $namespace);

        $commonDir = $this->outputDirectory . '/Common';
        $this->assertDirectoryExists($commonDir);

        $expectedFiles = [
            'GeneratedDtoInterface.php',
            'DtoNormalizer.php',
            'DtoNormalizerInterface.php',
            'DtoValidator.php',
            'DtoValidatorInterface.php',
            'DtoDeserializer.php',
            'DtoDeserializerInterface.php',
            'DtoServiceSupport.php',
            'DtoSchemaKeywords.php',
            'ValidationError.php',
        ];

        foreach ($expectedFiles as $file) {
            $path = $commonDir . '/' . $file;
            $this->assertFileExists($path);
            $content = (string)file_get_contents($path);
            $this->assertStringContainsString('namespace MyApp\Generated\Common;', $content);
            $this->assertStringNotContainsString('namespace OpenapiPhpDtoGenerator\\', $content);
        }

        // Every library class a copied file names is copied too: a helper class was added to the
        // services in 2.15.148 and left out of the copy list, so vendored code died on `Class not found`.
        $libraryClasses = [];
        foreach ([...(glob(__DIR__ . '/../../src/Service/*.php') ?: []), ...(glob(__DIR__ . '/../../src/Contract/*.php') ?: [])] as $source) {
            $libraryClasses[] = basename($source, '.php');
        }
        $copied = array_map(static fn(string $path): string => basename($path, '.php'), glob($commonDir . '/*.php') ?: []);
        foreach ($copied as $copiedClass) {
            $content = (string)file_get_contents($commonDir . '/' . $copiedClass . '.php');
            foreach ($libraryClasses as $libraryClass) {
                if ($libraryClass === 'DtoDeserializerPsr7' || preg_match('/\b' . $libraryClass . '::/', $content) !== 1) {
                    continue;
                }
                $this->assertContains($libraryClass, $copied, $copiedClass . ' calls ' . $libraryClass . ', which is not copied');
            }
        }

        // Self-namespace imports must be removed — same-namespace classes need no use statement
        $serviceContent = (string)file_get_contents($commonDir . '/DtoDeserializer.php');
        $this->assertStringNotContainsString('use MyApp\Generated\Common\DtoDeserializerInterface;', $serviceContent);
        $this->assertStringNotContainsString('use OpenapiPhpDtoGenerator\Contract\DtoDeserializerInterface;', $serviceContent);
    }

    public function testCopyCommonServicesCustomPath(): void
    {
        $namespace = 'MyApp\Generated';
        $customDirRelative = 'Shared/Layer';
        $customNamespace = 'MyApp\Shared\Layer';

        $workingDirectory = getcwd() ?: '.';
        $customDir = $workingDirectory . '/' . $customDirRelative;

        try {
            $this->generator->copyCommonServices(
                outputDirectory: $this->outputDirectory,
                namespace: $namespace,
                dtoGeneratorDirectory: $customDirRelative,
                dtoGeneratorNamespace: $customNamespace,
            );

            $this->assertDirectoryExists($customDir);

            $servicePath = $customDir . '/DtoDeserializer.php';
            $this->assertFileExists($servicePath);
            $content = (string)file_get_contents($servicePath);

            // Check namespace change
            $this->assertStringContainsString('namespace MyApp\Shared\Layer;', $content);
            // Self-namespace imports removed — same-namespace classes need no use statement
            $this->assertStringNotContainsString('use MyApp\Shared\Layer\DtoDeserializerInterface;', $content);
        } finally {
            $this->deleteDirectory($customDir);
            $this->deleteDirectory(dirname($customDir)); // Shared
        }
    }

    public function testCopyCommonServicesCustomPathOnly(): void
    {
        $namespace = 'MyApp\Generated';
        $customDirRelative = 'Core/Common';

        $workingDirectory = getcwd() ?: '.';
        $customDir = $workingDirectory . '/' . $customDirRelative;

        try {
            $this->generator->copyCommonServices(
                outputDirectory: $this->outputDirectory,
                namespace: $namespace,
                dtoGeneratorDirectory: $customDirRelative,
            );

            $this->assertDirectoryExists($customDir);

            $servicePath = $customDir . '/DtoDeserializer.php';
            $this->assertFileExists($servicePath);
            $content = (string)file_get_contents($servicePath);

            // Check namespace change - it should be derived from base namespace + custom directory
            $this->assertStringContainsString('namespace MyApp\Generated\Core\Common;', $content);
        } finally {
            $this->deleteDirectory($customDir);
            $this->deleteDirectory(dirname($customDir)); // Core
        }
    }

    public function testCliGenerationUsesCustomGeneratedDtoInterfaceImportWhenDtoGeneratorNamespaceProvided(): void
    {
        $unique = uniqid('openapi_cli_common_ns_', true);
        $baseDir = sys_get_temp_dir() . '/openapi_dto_generator_' . $unique;
        $outputDir = $baseDir . '/generated';
        $specFile = $baseDir . '/spec.yaml';
        $commonDir = $baseDir . '/shared/common';

        mkdir($outputDir, 0o755, true);
        mkdir($commonDir, 0o755, true);

        file_put_contents(
            filename: $specFile,
            data: <<<'YAML'
                openapi: 3.0.0
                info:
                  title: CLI import test
                  version: 1.0.0
                paths: { }
                components:
                  schemas:
                    SampleResponse:
                      type: object
                      required:
                        - id
                      properties:
                        id:
                          type: integer
                YAML,
        );

        try {
            $commandTester = new CommandTester(new GenerateDtoCommand());
            $exitCode = $commandTester->execute([
                '--file' => $specFile,
                '--directory' => $outputDir,
                '--namespace' => 'TestNamespace',
                '--runtime-services-directory' => $commonDir,
                '--runtime-services-namespace' => 'MyApp\Shared\DtoTools',
            ]);

            $this->assertSame(0, $exitCode);

            $dtoFile = $outputDir . '/SampleResponse.php';
            $this->assertFileExists($dtoFile);
            $dtoContent = (string)file_get_contents($dtoFile);
            $this->assertStringContainsString('use MyApp\Shared\DtoTools\GeneratedDtoInterface;', $dtoContent);
            $this->assertStringNotContainsString(
                needle: 'use OpenapiPhpDtoGenerator\Contract\GeneratedDtoInterface;',
                haystack: $dtoContent,
            );

            $this->assertFileExists($commonDir . '/GeneratedDtoInterface.php');
        } finally {
            if (is_dir($baseDir)) {
                $this->deleteDirectory($baseDir);
            }
        }
    }

    public function testCopyCommonServicesAbsolutePath(): void
    {
        $namespace = 'MyApp\Generated';
        $absoluteDir = $this->outputDirectory . '/Absolute/2026-output/Common';

        $this->generator->copyCommonServices(
            outputDirectory: $this->outputDirectory,
            namespace: $namespace,
            dtoGeneratorDirectory: $absoluteDir,
        );

        $this->assertDirectoryExists($absoluteDir);

        $servicePath = $absoluteDir . '/DtoDeserializer.php';
        $this->assertFileExists($servicePath);
        $content = (string)file_get_contents($servicePath);

        // Absolute paths may contain numeric segments and punctuation; the namespace must remain
        // a legal PHP identifier rather than containing the literal filesystem spelling.
        token_get_all($content, TOKEN_PARSE);
        $this->assertSame(1, preg_match('/^namespace ([^;]+);/m', $content, $match));
        $derived = $match[1];
        foreach (explode('\\', $derived) as $segment) {
            $this->assertMatchesRegularExpression('/^[A-Za-z_][A-Za-z0-9_]*$/', $segment, $derived);
        }
        // An absolute directory becomes a namespace by its whole path, which is machine-specific —
        // so only both ends are fixed: the base namespace and the directory's own segments, with
        // `2026-output` turned into an identifier rather than dropped or left as written.
        $this->assertStringStartsWith('MyApp\Generated\\', $derived);
        $this->assertStringEndsWith('\Absolute\Value2026Output\Common', $derived);

        // Cleanup
        $this->deleteDirectory($this->outputDirectory . '/Absolute');
    }

    public function testCopyCommonServicesCleansUpDirectory(): void
    {
        $namespace = 'MyApp\Generated';
        $commonDir = $this->outputDirectory . '/Common';

        // Ensure directory exists and has some "old" files
        if (!is_dir($commonDir)) {
            mkdir($commonDir, 0o775, true);
        }
        $oldFile = $commonDir . '/OldUnusedFile.php';
        file_put_contents($oldFile, '<?php echo "I should be deleted";');
        $this->assertFileExists($oldFile);

        // Run copy common services
        $this->generator->copyCommonServices($this->outputDirectory, $namespace);

        // Check directory exists and contains new files
        $this->assertDirectoryExists($commonDir);
        $this->assertFileExists($commonDir . '/DtoNormalizer.php');

        // Check that old file is deleted
        $this->assertFileDoesNotExist($oldFile);
    }

    public function testDeprecatedPropertyGeneratesDeprecatedPhpDoc(): void
    {
        $openApi = [
            'openapi' => '3.0.0',
            'info' => ['title' => 'Test', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'DeprecatedModel' => [
                        'type' => 'object',
                        'required' => ['name', 'legacyId'],
                        'properties' => [
                            'name' => ['type' => 'string'],
                            'legacyId' => ['type' => 'integer', 'deprecated' => true],
                        ],
                    ],
                ],
            ],
        ];

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'TestNamespace');

        $content = (string)file_get_contents($this->outputDirectory . '/DeprecatedModel.php');
        $this->assertStringContainsString('@deprecated', $content);
        // non-deprecated field must NOT have @deprecated
        $nameGetterPos = strpos($content, 'function getName');
        $legacyGetterPos = strpos($content, 'function getLegacyId');
        $deprecatedPos = strpos($content, '@deprecated');
        $this->assertNotFalse($nameGetterPos);
        $this->assertNotFalse($legacyGetterPos);
        $this->assertNotFalse($deprecatedPos);
        // @deprecated appears after getName (i.e. belongs to getLegacyId block)
        $this->assertGreaterThan($nameGetterPos, $deprecatedPos);
    }

    public function testWriteOnlyPropertyExcludedFromGeneratedToArray(): void
    {
        $openApi = [
            'openapi' => '3.0.0',
            'info' => ['title' => 'Test', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'WriteOnlyModel' => [
                        'type' => 'object',
                        'required' => ['name', 'password'],
                        'properties' => [
                            'name' => ['type' => 'string'],
                            'password' => ['type' => 'string', 'writeOnly' => true],
                        ],
                    ],
                ],
            ],
        ];

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'TestNamespace');

        $content = (string)file_get_contents($this->outputDirectory . '/WriteOnlyModel.php');
        // `toArray()` is the only place the serialized array is built — `jsonSerialize()` delegates to
        // it — so the writeOnly field has exactly one gate to escape through, and that is the one this
        // checks. `return $result` without the semicolon is the body boundary.
        $bodyStart = strpos($content, 'function toArray');
        $bodyEnd = strpos($content, 'return $result', (int)$bodyStart);
        $body = substr($content, (int)$bodyStart, (int)$bodyEnd - (int)$bodyStart);
        $this->assertStringNotContainsString("'password'", $body);
        $this->assertStringContainsString("'name'", $body);

        // And nothing rebuilds it alongside: a second copy would be a second chance to leak.
        $this->assertStringContainsString('$result = $this->toArray();', $content);
        // writeOnly=true must appear in normalization map metadata
        $this->assertStringContainsString("'writeOnly' => true", $content);
    }

    public function testOptionalNullableUnionDoesNotDuplicateNullInConstructorType(): void
    {
        $openApi = [
            'openapi' => '3.0.0',
            'info' => ['title' => 'Test', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Wrapper' => [
                        'type' => 'object',
                        'properties' => [
                            'payload' => [
                                'nullable' => true,
                                'oneOf' => [
                                    ['$ref' => '#/components/schemas/A'],
                                    ['$ref' => '#/components/schemas/B'],
                                ],
                            ],
                        ],
                    ],
                    'A' => ['type' => 'object', 'properties' => ['x' => ['type' => 'string']]],
                    'B' => ['type' => 'object', 'properties' => ['y' => ['type' => 'string']]],
                ],
            ],
        ];

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'UnionNamespace');

        $content = (string)file_get_contents($this->outputDirectory . '/Wrapper.php');
        // An optional, nullable union must not emit a duplicate null member in its type hint.
        $this->assertStringNotContainsString('|null|null', $content);
        $this->assertStringContainsString('A|B|UnsetValue|null $payload', $content);
    }

    public function testBlankLineSeparatesConstructorFromFirstMethod(): void
    {
        $openApi = [
            'openapi' => '3.0.0',
            'info' => ['title' => 'Test', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Spaced' => [
                        'type' => 'object',
                        'properties' => [
                            'success' => ['type' => 'boolean', 'nullable' => true],
                        ],
                    ],
                ],
            ],
        ];

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'SpacedNamespace');

        $content = (string)file_get_contents($this->outputDirectory . '/Spaced.php');
        // The constructor's closing brace must be followed by a blank line before the first method,
        // not glued directly to it.
        $this->assertMatchesRegularExpression('/\}\n\n {4}public function getSuccess/', $content);
        $this->assertDoesNotMatchRegularExpression('/\}\n {4}public function getSuccess/', $content);
    }

    public function testSentinelUnionEmitsNullLastForOrderedTypes(): void
    {
        $openApi = [
            'openapi' => '3.0.0',
            'info' => ['title' => 'Test', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Ordered' => [
                        'type' => 'object',
                        'properties' => [
                            'success' => ['type' => 'boolean', 'nullable' => true],
                        ],
                    ],
                ],
            ],
        ];

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'OrderedNamespace');

        $content = (string)file_get_contents($this->outputDirectory . '/Ordered.php');
        // ordered_types (null_adjustment: always_last) requires null to be the final union member.
        $this->assertStringContainsString('bool|UnsetValue|null $success', $content);
        $this->assertStringNotContainsString('bool|null|UnsetValue', $content);
    }

    public function testEmptyCollectionMethodsReturnArrayDirectlyWithoutTempVariable(): void
    {
        $openApi = [
            'openapi' => '3.0.0',
            'info' => ['title' => 'Test', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Blank' => ['type' => 'object'],
                ],
            ],
        ];

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'BlankNamespace');

        $content = (string)file_get_contents($this->outputDirectory . '/Blank.php');
        // No-property DTO: collection methods must return the literal directly (no
        // "$x = []; return $x;" that trips the return_assignment rule, and no multi-line
        // empty array that trips no_whitespace_in_empty_array).
        // Everything here is a PHP array by contract and returns `[]`. `jsonSerialize()` is absent from
        // the list on purpose: it builds nothing of its own any more, it delegates to `toArray()` and
        // then casts, because it is the WIRE form of a `type: object` and with nothing to write that is
        // `{}`, not the `[]` a JSON array would give. Asserted separately below.
        foreach (
            [
                'function toArray' => 'return [];',
                'function getNormalizationMap' => 'return [];',
                'function getConstraints' => 'return [];',
            ] as $marker => $expectedReturn
        ) {
            $start = strpos($content, $marker);
            $this->assertNotFalse($start, "method not found: {$marker}");
            $bodyStart = strpos($content, '{', (int)$start);
            $bodyEnd = strpos($content, '}', (int)$bodyStart);
            $body = substr($content, (int)$bodyStart, (int)$bodyEnd - (int)$bodyStart);
            $this->assertStringContainsString($expectedReturn, $body, "method must return directly: {$marker}");
            $this->assertStringNotContainsString(' = [];', $body, "method must not assign temp array: {$marker}");
        }

        // The wire form, delegating and then casting what PHP would write as a JSON list: the empty
        // case, and the keys `additionalProperties` admitted spelled as digits.
        $this->assertStringContainsString(
            needle: "    public function jsonSerialize(): array|object\n"
            . "    {\n"
            . "        \$result = \$this->toArray();\n"
            . "\n"
            . "        return array_is_list(\$result) ? (object)\$result : \$result;\n"
            . '    }',
            haystack: $content,
        );

        // The parameter maps went further than "return directly": on a body-only class they are not
        // emitted at all. The deserializer reads a missing method as an empty map — `is_callable()` says
        // no, the caller falls back to `[]` — so fifteen lines per method per class said nothing. They
        // are still emitted on a class that EXTENDS or IS EXTENDED, where a child's `parent::` call
        // needs something to reach.
        foreach ([
            'function getParameterStyles',
            'function getParameterAllowReserved',
            'function getParameterAllowEmptyValue',
        ] as $absent) {
            $this->assertStringNotContainsString(
                needle: $absent,
                haystack: $content,
                message: sprintf('a body-only class carries no %s', $absent),
            );
        }
    }

    public function testSingleSentenceParamDescriptionDropsTrailingDot(): void
    {
        $openApi = [
            'openapi' => '3.0.0',
            'info' => ['title' => 'Test', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Described' => [
                        'type' => 'object',
                        'properties' => [
                            'single' => ['type' => 'string', 'nullable' => true, 'description' => 'Some note about X.'],
                            'multi' => ['type' => 'string', 'nullable' => true, 'description' => 'First sentence. Second one.'],
                        ],
                    ],
                ],
            ],
        ];

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'DescribedNamespace');

        $content = (string)file_get_contents($this->outputDirectory . '/Described.php');
        // Single-sentence @param description: trailing dot stripped (phpdoc_annotation_without_dot fixed point).
        $this->assertStringContainsString('@param string|UnsetValue|null $single Some note about X' . "\n", $content);
        // The dotted form must not survive on the @param line (the plain getter doc line may keep it).
        $this->assertStringNotContainsString('$single Some note about X.', $content);
        // Multi-sentence description is left intact (the rule does not act on it).
        $this->assertStringContainsString('@param string|UnsetValue|null $multi First sentence. Second one.', $content);
    }

    public function testReadOnlyPropertyHasReadOnlyInConstraintsAndNormalizationMapMetadata(): void
    {
        $openApi = [
            'openapi' => '3.0.0',
            'info' => ['title' => 'Test', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'ReadOnlyModel' => [
                        'type' => 'object',
                        'required' => ['name', 'id'],
                        'properties' => [
                            'name' => ['type' => 'string'],
                            'id' => ['type' => 'integer', 'readOnly' => true],
                        ],
                    ],
                ],
            ],
        ];

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'TestNamespace');

        $content = (string)file_get_contents($this->outputDirectory . '/ReadOnlyModel.php');
        // readOnly constraint must appear in getConstraints()
        $this->assertStringContainsString("'readOnly' => true", $content);
        // readOnly=true must appear in normalization map metadata
        $this->assertStringContainsString("'readOnly' => true", $content);
    }

    public function testIfThenElseConstraintGeneratedFromSpec(): void
    {
        $openApi = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'Test', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'ConditionalModel' => [
                        'type' => 'object',
                        'properties' => [
                            'score' => [
                                'type' => 'integer',
                                'if' => ['minimum' => 0],
                                'then' => ['maximum' => 100],
                                'else' => ['maximum' => 0],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'TestNamespace');

        $content = (string)file_get_contents($this->outputDirectory . '/ConditionalModel.php');
        $this->assertStringContainsString("'if'", $content);
        $this->assertStringContainsString("'then'", $content);
        $this->assertStringContainsString("'else'", $content);
    }

    public function testOas31ArrayTypeNullableGeneratesNullableProperty(): void
    {
        $openApi = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'Test', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'NullableModel' => [
                        'type' => 'object',
                        'required' => ['label'],
                        'properties' => [
                            'label' => ['type' => ['string', 'null']],
                            'count' => ['type' => ['integer', 'null']],
                        ],
                    ],
                ],
            ],
        ];

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'TestNamespace');

        $content = (string)file_get_contents($this->outputDirectory . '/NullableModel.php');
        // PHP property must be nullable
        $this->assertStringContainsString('?string', $content);
        $this->assertStringContainsString('?int', $content);
        // Constraints must contain nullable: true (normalized from array type)
        $this->assertStringContainsString("'nullable' => true", $content);
        // Constraints must not contain raw PHP array type representation; the wire schema (`getOpenApiSchema()`)
        // keeps the document's 3.1 type list, as it judges the body by it.
        $this->assertStringNotContainsString("'null'", (string)preg_replace('/public static function getOpenApiSchema\(\).*?\n    }\n/s', '', $content));
    }

    public function testContainsConstraintGeneratedFromSpec(): void
    {
        $openApi = [
            'openapi' => '3.0.0',
            'info' => ['title' => 'Test', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'ContainsModel' => [
                        'type' => 'object',
                        'properties' => [
                            'tags' => [
                                'type' => 'array',
                                'items' => ['type' => 'string'],
                                'contains' => ['type' => 'integer'],
                                'minContains' => 1,
                                'maxContains' => 3,
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'TestNamespace');

        $content = (string)file_get_contents($this->outputDirectory . '/ContainsModel.php');
        $this->assertStringContainsString("'contains'", $content);
        $this->assertStringContainsString("'minContains'", $content);
        $this->assertStringContainsString("'maxContains'", $content);
    }

    public function testOneOfWithNullableBranchResolvesToNullableTypeNotMixed(): void
    {
        // OpenAPI 3.0 "X or null" idiom: oneOf of [$ref, {nullable: true}]. The bare nullable
        // branch must add null to the ref type (?TreeNode), not collapse the union to ?mixed
        // (which is a fatal: "Type mixed cannot be marked as nullable").
        $openApi = [
            'openapi' => '3.0.3',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => [],
            'components' => ['schemas' => [
                'TreeNode' => [
                    'type' => 'object',
                    'required' => ['id', 'parent'],
                    'properties' => [
                        'id' => ['type' => 'integer'],
                        'parent' => ['oneOf' => [
                            ['$ref' => '#/components/schemas/TreeNode'],
                            ['nullable' => true],
                        ]],
                    ],
                ],
            ]],
        ];

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'TestNamespace');

        $file = $this->outputDirectory . '/TreeNode.php';
        $content = (string)file_get_contents($file);

        $this->assertStringContainsString('private readonly ?TreeNode $parent', $content);
        $this->assertStringContainsString('public function getParent(): ?TreeNode', $content);
        $this->assertStringNotContainsString('?mixed', $content);

        // The generated file must be valid PHP (no "?mixed" fatal).
        $lint = shell_exec('php -l ' . escapeshellarg($file) . ' 2>&1');
        $this->assertStringContainsString('No syntax errors', (string)$lint);
    }

    public function testPatternConstraintUsesMinimalBackslashEscaping(): void
    {
        // A backslash in a single-quoted literal needs no escaping unless it precedes a quote or
        // another backslash. The generator must emit the minimal form ('\d+'), which is a fixed
        // point of php-cs-fixer's string_implicit_backslashes rule — not the over-escaped '\\d+'.
        $openApi = [
            'openapi' => '3.0.3',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'CodeModel' => [
                    'type' => 'object',
                    'required' => ['code'],
                    'properties' => [
                        'code' => ['type' => 'string', 'pattern' => '\d+'],
                    ],
                ],
            ]],
        ];

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'TestNamespace');

        $content = (string)file_get_contents($this->outputDirectory . '/CodeModel.php');
        $this->assertStringContainsString("'pattern' => '\\d+'", $content);
        $this->assertStringNotContainsString("'pattern' => '\\\\d+'", $content);
    }

    public function testArrayAliasComponentSchemaResolvesToTypedListNotEmptyClass(): void
    {
        // A component schema that is `type: array` (a list alias) referenced via $ref as a property
        // type must type the property as a typed list (array<Widget>), not generate an empty DTO
        // class for the alias.
        $openApi = [
            'openapi' => '3.0.3',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'CatalogResponse' => [
                    'type' => 'object',
                    'required' => ['widgets'],
                    'properties' => [
                        'widgets' => ['$ref' => '#/components/schemas/WidgetList'],
                    ],
                ],
                'WidgetList' => [
                    'type' => 'array',
                    'items' => ['$ref' => '#/components/schemas/Widget'],
                ],
                'Widget' => [
                    'type' => 'object',
                    'required' => ['id'],
                    'properties' => ['id' => ['type' => 'integer']],
                ],
            ]],
        ];

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'TestNamespace');

        // The array-alias schema must NOT generate a class file.
        $this->assertFileDoesNotExist($this->outputDirectory . '/WidgetList.php');
        $this->assertFileExists($this->outputDirectory . '/Widget.php');

        // The referencing property is a typed list, not the alias class.
        $content = (string)file_get_contents($this->outputDirectory . '/CatalogResponse.php');
        $this->assertStringContainsString('private array $widgets', $content);
        $this->assertStringContainsString('@param array<Widget> $widgets', $content);
        $this->assertStringContainsString('public function getWidgets(): array', $content);
        $this->assertStringNotContainsString('WidgetList', $content);
    }

    public function testGeneratedEnumImportsJsonExceptionForToJson(): void
    {
        // The runtime enum's toJson() references JsonException (@throws + json_encode with
        // JSON_THROW_ON_ERROR), so the generated enum must import it — otherwise the @throws
        // annotation points at a non-existent class under static analysis.
        $openApi = [
            'openapi' => '3.0.3',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'Holder' => [
                    'type' => 'object',
                    'required' => ['market'],
                    'properties' => [
                        'market' => ['type' => 'string', 'enum' => ['ios', 'android']],
                    ],
                ],
            ]],
        ];

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'TestNamespace');

        $content = (string)file_get_contents($this->outputDirectory . '/HolderMarket.php');
        $this->assertStringContainsString('enum HolderMarket', $content);
        $this->assertStringContainsString('@throws JsonException', $content);
        $this->assertStringContainsString('use JsonException;', $content);
    }

    public function testChildClassImportsInheritedConstructorParamTypes(): void
    {
        // A child (allOf/extends) re-declares its parent's properties as constructor parameters.
        // Their types must be imported too — e.g. an inherited DateTimeImmutable param. Without the
        // import the type hint resolves to the current namespace and fatals at construction time.
        $openApi = [
            'openapi' => '3.0.3',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => ['schemas' => [
                'Ticket' => [
                    'type' => 'object',
                    'required' => ['id', 'createdAt'],
                    'properties' => [
                        'id' => ['type' => 'integer'],
                        'createdAt' => ['type' => 'string', 'format' => 'date-time'],
                    ],
                ],
                'TicketWithHistory' => [
                    'allOf' => [
                        ['$ref' => '#/components/schemas/Ticket'],
                        [
                            'type' => 'object',
                            'required' => ['history'],
                            'properties' => [
                                'history' => ['type' => 'array', 'items' => ['type' => 'string']],
                            ],
                        ],
                    ],
                ],
            ]],
        ];

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'TestNamespace');

        $content = (string)file_get_contents($this->outputDirectory . '/TicketWithHistory.php');
        // Inherited createdAt param is typed DateTimeImmutable → its import must be present.
        $this->assertStringContainsString('DateTimeImmutable $createdAt', $content);
        $this->assertStringContainsString('use DateTimeImmutable;', $content);
    }

    /**
     * A bare `{type: object}` is free-form per JSON Schema — exactly the same thing as
     * `{type: object, additionalProperties: true}`, only spelled shorter. It used to be
     * materialized into a DTO class with no properties, which silently swallowed the payload:
     * `{"any":{"k":1}}` came back as `[]`.
     */
    public function testBareObjectSchemaKeepsItsPayloadAsAMap(): void
    {
        $openApi = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Probe' => [
                        'type' => 'object',
                        'required' => ['inline', 'viaRef', 'list'],
                        'properties' => [
                            'inline' => ['type' => 'object'],
                            'viaRef' => ['$ref' => '#/components/schemas/FreeForm'],
                            'list' => ['type' => 'array', 'items' => ['type' => 'object']],
                            // A shaped object must still become its own class.
                            'shaped' => ['type' => 'object', 'properties' => ['a' => ['type' => 'integer']]],
                        ],
                    ],
                    'FreeForm' => ['type' => 'object'],
                ],
            ],
        ];

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'FreeFormNamespace');

        $probe = (string)file_get_contents($this->outputDirectory . '/Probe.php');
        $this->assertStringContainsString('@param array<string, mixed> $inline', $probe);
        $this->assertStringContainsString('@param array<string, mixed> $viaRef', $probe);
        $this->assertStringContainsString('@param array<array<string, mixed>> $list', $probe);
        // No synthesized empty class for any of the three free-form positions.
        $this->assertFileDoesNotExist($this->outputDirectory . '/ProbeInline.php');
        $this->assertFileDoesNotExist($this->outputDirectory . '/ProbeListItem.php');
        // …while a schema that does declare properties is unaffected.
        $this->assertFileExists($this->outputDirectory . '/ProbeShaped.php');

        // The adder for a list of maps takes a plain array: the item type used to be sliced at the
        // inner comma of array<array<string, mixed>>, emitting the unparsable `mixed> $item`.
        $this->assertStringContainsString('public function addItemToList(array $item): void', $probe);
        $this->assertNull($this->lintError($this->outputDirectory . '/Probe.php'));
    }

    /**
     * The same swallowing, one step further out: an object with no `properties` but WITH a keyword that
     * constrains its keys was read as shaped, and materialized into a class with nothing in it.
     *
     * All four keywords name keys without declaring a schema for any of them, so no DTO can hold what
     * they describe:
     *
     *   - `required: [a]` — `a` must be present, its value is unconstrained;
     *   - `dependentRequired` — the same, conditionally;
     *   - `propertyNames` — constrains the key names, values unconstrained;
     *   - `unevaluatedProperties: false` — with no `properties` to evaluate it forbids every key, and the
     *     empty class was wrong in the way that matters: it ACCEPTED keys and dropped them.
     *
     * Measured before the fix: `{"depReq":{"0":1,"1":2}}` came back as `[]` in every mode.
     */
    public function testAnObjectConstrainingOnlyItsKeysKeepsItsPayloadAsAMap(): void
    {
        $openApi = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Probe' => [
                        'type' => 'object',
                        'required' => ['reqOnly'],
                        'properties' => [
                            'reqOnly' => ['type' => 'object', 'required' => ['a']],
                            'depReq' => ['type' => 'object', 'dependentRequired' => ['kind' => ['x-1']]],
                            'propNames' => ['type' => 'object', 'propertyNames' => ['pattern' => '^x']],
                            'noKeys' => ['type' => 'object', 'unevaluatedProperties' => false],
                            // A keyword that really does bring properties in keeps its class.
                            'composed' => ['type' => 'object', 'allOf' => [['$ref' => '#/components/schemas/Shaped']]],
                        ],
                    ],
                    'Shaped' => ['type' => 'object', 'properties' => ['a' => ['type' => 'integer']]],
                ],
            ],
        ];

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'KeyConstraintNamespace');

        $probe = (string)file_get_contents($this->outputDirectory . '/Probe.php');
        // `reqOnly` is required, the other three are optional and therefore nullable.
        $this->assertStringContainsString('@param array<string, mixed> $reqOnly', $probe);
        foreach (['depReq', 'propNames', 'noKeys'] as $property) {
            $this->assertStringContainsString(
                needle: sprintf('@param ?array<string, mixed> $%s', $property),
                haystack: $probe,
                message: $property . ' must stay a map',
            );
        }

        foreach (['ProbeReqOnly', 'ProbeDepReq', 'ProbePropNames', 'ProbeNoKeys'] as $class) {
            $this->assertFileDoesNotExist(
                filename: $this->outputDirectory . '/' . $class . '.php',
                message: $class . ' would be a class with no properties',
            );
        }

        // Composition does declare properties, just not inline — that one is still a class.
        $this->assertFileExists($this->outputDirectory . '/Shaped.php');

        $this->assertNull($this->lintError($this->outputDirectory . '/Probe.php'));
    }

    public function testFreeFormValuesSurviveDeserializationAndNormalization(): void
    {
        $openApi = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Probe' => [
                        'type' => 'object',
                        'required' => ['inline', 'viaRef', 'list'],
                        'properties' => [
                            'inline' => ['type' => 'object'],
                            'viaRef' => ['$ref' => '#/components/schemas/FreeForm'],
                            'list' => ['type' => 'array', 'items' => ['type' => 'object']],
                        ],
                    ],
                    'FreeForm' => ['type' => 'object'],
                ],
            ],
        ];

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'FreeFormRoundTrip');
        foreach (glob($this->outputDirectory . '/*.php') ?: [] as $file) {
            require_once $file;
        }

        $json = '{"inline":{"k":1},"viaRef":{"deep":{"z":true}},"list":[{"a":1}]}';
        $request = Request::create('/', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], $json);
        $dto = (new DtoDeserializer())->deserialize($request, 'FreeFormRoundTrip\Probe');

        $this->assertSame($json, json_encode((new DtoNormalizer())->toArray($dto)));

        // A map is cast to an object so it always encodes as `{}` — at property level AND inside a
        // list. The nested case used to come back as `[]`, which contradicted the property-level
        // behaviour on the wire for the very same schema.
        $withEmpty = Request::create(
            uri: '/',
            method: 'POST',
            parameters: [],
            cookies: [],
            files: [],
            server: ['CONTENT_TYPE' => 'application/json'],
            content: '{"inline":{},"viaRef":{},"list":[{}]}',
        );
        $this->assertSame(
            expected: '{"inline":{},"viaRef":{},"list":[{}]}',
            actual: json_encode(
                value: (new DtoNormalizer())->toArray(
                    dto: (new DtoDeserializer())->deserialize($withEmpty, 'FreeFormRoundTrip\Probe'),
                ),
            ),
        );
    }

    /**
     * The wire name a property is read and written under: the `openApiName` of its normalization-map row,
     * the one place a generated class states it.
     */
    private function assertWireNameOf(string $content, string $property, string $wireName): void
    {
        $this->assertMatchesRegularExpression(
            pattern: '/\$map\[' . preg_quote(var_export($property, true), '/') . '\] = \[[^\]]*?\'openApiName\' => ' . preg_quote(var_export($wireName, true), '/') . ',/s',
            string: $content,
        );
    }

    private function lintError(string $file): ?string
    {
        $output = [];
        $status = 0;
        exec(sprintf('php -l %s 2>&1', escapeshellarg($file)), $output, $status);

        return $status === 0 ? null : implode("\n", $output);
    }

    /**
     * A list of maps, `array<array<string, V>>`. Two separate defects met here: the deserializer
     * read the item type off the INNERMOST generic and so expected `V` for every item ("expects
     * int, got object" — the payload could not be deserialized at all), and normalization cast a
     * map to an object only at property level, so an empty map inside a list came back as `[]`
     * while the same map one level up came back as `{}`.
     */
    public function testListOfMapsRoundTripsAndKeepsItemsAsJsonObjects(): void
    {
        $openApi = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'MapsProbe' => [
                        'type' => 'object',
                        'required' => ['map', 'maps'],
                        'properties' => [
                            'map' => ['type' => 'object', 'additionalProperties' => ['type' => 'integer']],
                            'maps' => [
                                'type' => 'array',
                                'items' => ['type' => 'object', 'additionalProperties' => ['type' => 'integer']],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'ListOfMaps');
        foreach (glob($this->outputDirectory . '/*.php') ?: [] as $file) {
            require_once $file;
        }

        $json = '{"map":{"a":1},"maps":[{},{"b":2}]}';
        $request = Request::create('/', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], $json);
        $dto = (new DtoDeserializer())->deserialize($request, 'ListOfMaps\MapsProbe');

        $this->assertSame([['b' => 2]], array_values(array_filter($dto->getMaps())));
        $this->assertSame($json, json_encode((new DtoNormalizer())->toArray($dto)));
    }

    /**
     * `Uuid: {type: string, format: uuid}` names a string — it is a type alias, exactly like a
     * `type: array` component, and not an object. It used to be materialized into a class with no
     * properties: the referencing property was typed with that class and every request carrying the
     * field failed with `Cannot deserialize nested DTO Uuid from non-array value`, so the endpoint
     * could not be used at all. Long-standing (2.8.18 behaves the same), fixed in 2.9.0.
     *
     * Covered here: property, array item, `allOf: [{$ref}]`, a parameter schema and a `type: number`
     * enum (no backed enum can hold it; a `nullable` enum is a class of its own since 3.0, so it stands
     * beside them as the contrast) — plus the constraints of the alias,
     * which have to survive the inlining or the payload would be validated more weakly than the spec
     * says.
     */
    public function testNamedScalarSchemasAreTypeAliasesNotEmptyClasses(): void
    {
        $openApi = [
            'openapi' => '3.0.3',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => [
                '/things' => [
                    'get' => [
                        'operationId' => 'thingsGet',
                        'parameters' => [
                            ['name' => 'q', 'in' => 'query', 'required' => true, 'schema' => ['$ref' => '#/components/schemas/ShortStr']],
                        ],
                        'responses' => ['200' => ['description' => 'ok']],
                    ],
                ],
            ],
            'components' => [
                'schemas' => [
                    'Uuid' => ['type' => 'string', 'format' => 'uuid'],
                    'ShortStr' => ['type' => 'string', 'minLength' => 2],
                    'Count' => ['type' => 'integer', 'minimum' => 1],
                    'NullableChoice' => ['type' => 'string', 'nullable' => true, 'enum' => ['a', 'b', null]],
                    'NumEnum' => ['type' => 'number', 'enum' => [1.5, 2.5]],
                    'Holder' => [
                        'type' => 'object',
                        'required' => ['id', 'ids', 'n', 'choice', 'num', 'viaAllOf'],
                        'properties' => [
                            'id' => ['$ref' => '#/components/schemas/Uuid'],
                            'ids' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Uuid']],
                            'n' => ['$ref' => '#/components/schemas/Count'],
                            'choice' => ['$ref' => '#/components/schemas/NullableChoice'],
                            'num' => ['$ref' => '#/components/schemas/NumEnum'],
                            'viaAllOf' => ['allOf' => [['$ref' => '#/components/schemas/ShortStr']]],
                        ],
                    ],
                ],
            ],
        ];

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'ScalarAlias');

        // No class for an alias — the same rule `type: array` components already followed.
        foreach (['Uuid', 'ShortStr', 'Count', 'NumEnum'] as $alias) {
            $this->assertFileDoesNotExist($this->outputDirectory . '/' . $alias . '.php');
        }
        // A nullable enum is no alias: an enum class of its members, the null left to the nullability.
        $this->assertFileExists($this->outputDirectory . '/NullableChoice.php');

        $holder = (string)file_get_contents($this->outputDirectory . '/Holder.php');
        $this->assertStringContainsString('private readonly string $id', $holder);
        $this->assertStringContainsString('@param array<string> $ids', $holder);
        $this->assertStringContainsString('private readonly int $n', $holder);
        $this->assertStringContainsString('private readonly ?NullableChoice $choice', $holder);
        $this->assertStringContainsString('private readonly float $num', $holder);
        $this->assertStringContainsString('private readonly string $viaAllOf', $holder);

        // The alias keywords land as constraints; an enum arriving with the alias must be marked for
        // constraint validation exactly like an inline one, or its values are never checked.
        $this->assertStringContainsString("\$constraints['id'] = ['type' => 'string', 'format' => 'uuid'];", $holder);
        $this->assertStringContainsString("'enum' => [1.5, 2.5]", $holder);

        // A parameter referencing an alias is a plain scalar parameter too.
        $params = (string)file_get_contents($this->outputDirectory . '/ThingsGetQueryParams.php');
        $this->assertStringContainsString('private readonly string $q', $params);
        $this->assertStringContainsString("'minLength' => 2", $params);

        foreach (glob($this->outputDirectory . '/*.php') ?: [] as $file) {
            require_once $file;
        }

        $uuid = '7f8d4c22-3d1f-4b6e-9c5a-2b1d3e4f5a6b';
        $valid = sprintf(
            '{"id":"%s","ids":["%s"],"n":3,"choice":null,"num":1.5,"viaAllOf":"ok"}',
            $uuid,
            $uuid,
        );
        $dto = (new DtoDeserializer())->deserialize(
            request: Request::create('/', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], $valid),
            dtoClass: 'ScalarAlias\Holder',
        );
        $this->assertSame($valid, json_encode((new DtoNormalizer())->validateAndNormalizeToArray($dto)));

        // Each inlined rule still rejects: format, item format, minimum, the number enum — and the
        // nullable enum class refuses a value it has no case for.
        $rejections = [
            'format' => [['id' => 'nope'], 'must match format uuid'],
            'item format' => [['ids' => ['nope']], 'must match format uuid'],
            'minimum' => [['n' => 0], 'must be greater than or equal to 1'],
            'string enum' => [['choice' => 'zz'], 'must be one of: "a", "b"'],
            'number enum' => [['num' => 9.9], 'must be one of'],
        ];
        foreach ($rejections as $label => [$override, $expected]) {
            /** @var array<string, mixed> $payload */
            $payload = json_decode($valid, true);
            $payload = array_merge($payload, $override);

            try {
                (new DtoDeserializer())->deserialize(
                    request: Request::create('/', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], (string)json_encode($payload)),
                    dtoClass: 'ScalarAlias\Holder',
                );
                $this->fail(sprintf('%s must be rejected', $label));
            } catch (RuntimeException $e) {
                $this->assertStringContainsString($expected, $e->getMessage(), $label);
            }
        }
    }

    /**
     * A schema may be called anything; a PHP class may not. `Parent`, `Self` and `Int` fail to load
     * ("Cannot use X as a class name as it is reserved") and `List`, `Match`, `Readonly`, `Static`
     * are parse errors on the `class` line — so such a document produced files that could not be
     * used at all. The class gets a `Schema` suffix while the schema keeps its name, and every
     * derivation (`$ref`, array items, enums) must agree on the suffixed name.
     */
    public function testSchemasNamedAfterPhpReservedWordsGenerateLoadableClasses(): void
    {
        $openApi = [
            'openapi' => '3.0.3',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'List' => [
                        'type' => 'object',
                        'required' => ['items', 'kind', 'child'],
                        'properties' => [
                            'items' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Parent']],
                            'kind' => ['$ref' => '#/components/schemas/Match'],
                            'child' => ['$ref' => '#/components/schemas/Parent'],
                        ],
                    ],
                    'Parent' => [
                        'type' => 'object',
                        'required' => ['a'],
                        'properties' => ['a' => ['type' => 'string']],
                    ],
                    'Match' => ['type' => 'string', 'enum' => ['one', 'two']],
                    // A soft-reserved name fails the same way, and a normal name must be untouched.
                    'Int' => ['type' => 'object', 'required' => ['n'], 'properties' => ['n' => ['type' => 'integer']]],
                    'Plain' => ['type' => 'object', 'required' => ['p'], 'properties' => ['p' => ['type' => 'string']]],
                ],
            ],
        ];

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'ReservedNames');

        foreach (['ListSchema', 'ParentSchema', 'MatchSchema', 'IntSchema', 'Plain'] as $expected) {
            $file = $this->outputDirectory . '/' . $expected . '.php';
            $this->assertFileExists($file);
            $this->assertNull($this->lintError($file), $expected . ' must be loadable PHP');
        }
        $this->assertFileDoesNotExist($this->outputDirectory . '/List.php');
        $this->assertFileDoesNotExist($this->outputDirectory . '/Parent.php');

        // References resolve to the renamed class, at property, array-item and enum position.
        $list = (string)file_get_contents($this->outputDirectory . '/ListSchema.php');
        $this->assertStringContainsString('private readonly ParentSchema $child', $list);
        $this->assertStringContainsString('private readonly MatchSchema $kind', $list);
        $this->assertStringContainsString('@param array<ParentSchema> $items', $list);

        foreach (glob($this->outputDirectory . '/*.php') ?: [] as $file) {
            require_once $file;
        }

        $json = '{"items":[{"a":"x"}],"kind":"one","child":{"a":"y"}}';
        $request = Request::create('/', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], $json);
        $dto = (new DtoDeserializer())->deserialize($request, 'ReservedNames\ListSchema');

        // The wire payload is unchanged: only the PHP identifier moved.
        $this->assertSame($json, json_encode((new DtoNormalizer())->validateAndNormalizeToArray($dto)));
        $this->assertSame('one', $dto->getKind()->value);
    }

    /**
     * The suffix can collide: a document may declare BOTH `Parent` and `ParentSchema`. That must not
     * be resolved silently — one of the two would win and take the other's payload — and it is not:
     * `registerSchema()` reports a name collision, naming the class.
     */
    public function testReservedNameSuffixCollidingWithARealSchemaIsRefused(): void
    {
        $openApi = [
            'openapi' => '3.0.3',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Parent' => [
                        'type' => 'object',
                        'required' => ['a'],
                        'properties' => ['a' => ['type' => 'string']],
                    ],
                    'ParentSchema' => [
                        'type' => 'object',
                        'required' => ['b'],
                        'properties' => ['b' => ['type' => 'string']],
                    ],
                ],
            ],
        ];

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('DTO schema name collision for ParentSchema');

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'ReservedCollision');
    }

    /**
     * The reserved-word guard applies to a whole schema name, not to the FRAGMENTS that are
     * concatenated into one: `ProbeList` and `ProbeListItem` are perfectly good class names, and
     * suffixing them would rename classes for no reason.
     */
    public function testReservedWordAsAPropertyNameDoesNotSuffixTheSynthesizedClass(): void
    {
        $openApi = [
            'openapi' => '3.0.3',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Probe' => [
                        'type' => 'object',
                        'required' => ['list', 'match'],
                        'properties' => [
                            'list' => [
                                'type' => 'object',
                                'required' => ['a'],
                                'properties' => ['a' => ['type' => 'string']],
                            ],
                            'match' => [
                                'type' => 'array',
                                'items' => [
                                    'type' => 'object',
                                    'required' => ['b'],
                                    'properties' => ['b' => ['type' => 'string']],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'FragmentNames');

        $this->assertFileExists($this->outputDirectory . '/ProbeList.php');
        $this->assertFileExists($this->outputDirectory . '/ProbeMatchItem.php');
        $this->assertFileDoesNotExist($this->outputDirectory . '/ProbeListSchema.php');
        $this->assertNull($this->lintError($this->outputDirectory . '/ProbeList.php'));
    }

    /**
     * An alias is a scalar VALUE. A component that also describes an object — `properties`, or a
     * composition keyword next to the `type` — is not one, and must keep its class: inlining it
     * would silently drop the shape it declares.
     */
    public function testAScalarTypeWithAnObjectShapeIsTheScalar(): void
    {
        $openApi = [
            'openapi' => '3.0.3',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Base' => [
                        'type' => 'object',
                        'required' => ['a'],
                        'properties' => ['a' => ['type' => 'string']],
                    ],
                    // `type: string` alongside `properties`: every string is valid (`properties` says
                    // nothing about a string), so this is a string, never a class — a class would refuse
                    // every value the schema admits (5.0: a type may be wider than its schema, not narrower).
                    'Shaped' => [
                        'type' => 'string',
                        'properties' => ['a' => ['type' => 'string']],
                    ],
                    // A scalar `type` next to `allOf` is composition, also not an alias.
                    'Composed' => [
                        'type' => 'string',
                        'allOf' => [['$ref' => '#/components/schemas/Base']],
                    ],
                    'Holder' => [
                        'type' => 'object',
                        'required' => ['shaped', 'composed'],
                        'properties' => [
                            'shaped' => ['$ref' => '#/components/schemas/Shaped'],
                            'composed' => ['$ref' => '#/components/schemas/Composed'],
                        ],
                    ],
                ],
            ],
        ];

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'ShapedScalar');

        $listed = scandir($this->outputDirectory);
        $this->assertIsArray($listed);
        $this->assertNotContains('Shaped.php', $listed);
        $this->assertContains('Composed.php', $listed);

        $holder = (string)file_get_contents($this->outputDirectory . '/Holder.php');
        $this->assertStringContainsString('private readonly string $shaped', $holder);
        $this->assertStringContainsString('private readonly Composed $composed', $holder);
    }

    /**
     * A list of maps is normalized by casting every item to an object, so an empty item encodes as
     * `{}` rather than `[]`. The cast closure took `array $item`, so a NULLABLE item schema crashed
     * the response with a `TypeError` — after the payload had already been accepted, i.e. a 500 on a
     * request that validates. 2.8.18 emitted no cast at all and therefore did not have this.
     */
    public function testNullableMapItemsNormalizeWithoutCrashing(): void
    {
        $openApi = [
            'openapi' => '3.0.3',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'NullItemProbe' => [
                        'type' => 'object',
                        'required' => ['maps'],
                        'properties' => [
                            'maps' => [
                                'type' => 'array',
                                'items' => [
                                    'type' => 'object',
                                    'nullable' => true,
                                    'additionalProperties' => ['type' => 'integer'],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'NullableMapItems');
        foreach (glob($this->outputDirectory . '/*.php') ?: [] as $file) {
            require_once $file;
        }

        $json = '{"maps":[null,{},{"a":1}]}';
        $request = Request::create('/', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], $json);
        $dto = (new DtoDeserializer())->deserialize($request, 'NullableMapItems\NullItemProbe');

        // A null item stays null; the empty map still becomes an object, so it encodes as {}.
        $this->assertSame($json, json_encode((new DtoNormalizer())->toArray($dto)));
    }

    /**
     * Two keys differing only in case are two distinct JSON properties, but PHP method names are
     * case-insensitive: a child declaring `NAme` next to the parent's `name` used to emit
     * `getNAme()`, which PHP reads as an override of the parent's `getName()` — it parses (the return
     * type is covariant) and then `getName()` on the child returns the value of `NAme`. The second
     * spelling now gets a suffixed PHP identifier while the wire name stays `NAme`.
     */
    public function testCaseOnlySiblingOfAnInheritedPropertyGetsItsOwnAccessor(): void
    {
        $openApi = [
            'openapi' => '3.0.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'CaseBase' => [
                        'type' => 'object',
                        'required' => ['name'],
                        'properties' => ['name' => ['type' => 'string']],
                    ],
                    'CaseChild' => [
                        'allOf' => [
                            ['$ref' => '#/components/schemas/CaseBase'],
                            [
                                'type' => 'object',
                                'required' => ['NAme'],
                                'properties' => ['NAme' => ['type' => 'string']],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'CaseCollision');

        $child = (string)file_get_contents($this->outputDirectory . '/CaseChild.php');
        $this->assertStringContainsString('public function getNAme2(): string', $child);
        $this->assertStringNotContainsString('public function getNAme(): string', $child);
        // The OpenAPI name is untouched: only the PHP identifier is disambiguated.
        $this->assertWireNameOf(content: $child, property: 'nAme2', wireName: 'NAme');
        $this->assertNull($this->lintError($this->outputDirectory . '/CaseChild.php'));

        foreach (glob($this->outputDirectory . '/*.php') ?: [] as $file) {
            require_once $file;
        }

        $json = '{"name":"parent value","NAme":"child value"}';
        $request = Request::create('/', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], $json);
        $dto = (new DtoDeserializer())->deserialize($request, 'CaseCollision\CaseChild');

        $this->assertSame('parent value', $dto->getName());
        $this->assertSame('child value', $dto->getNAme2());
        $this->assertSame($json, json_encode((new DtoNormalizer())->toArray($dto)));
    }

    /**
     * The same clash inside ONE schema: no inheritance involved, both accessors are emitted by the
     * same class.
     *
     * Only a case-only difference is disambiguated. Keys that normalize to the very same PHP name
     * (`test_param` / `test-param`, or `name` / `NAME`) still refuse to generate — see
     * `testGenerationFailsWhenTwoPropertiesNormalizeToSameCamelCaseName`.
     */
    public function testCaseOnlySiblingsInOneSchemaGetDistinctAccessors(): void
    {
        $openApi = [
            'openapi' => '3.0.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Flat' => [
                        'type' => 'object',
                        'required' => ['name', 'NAme'],
                        'properties' => [
                            'name' => ['type' => 'string'],
                            'NAme' => ['type' => 'string'],
                        ],
                    ],
                ],
            ],
        ];

        $this->generator->generateFromArray($openApi, $this->outputDirectory, 'CaseFlat');

        $flat = (string)file_get_contents($this->outputDirectory . '/Flat.php');
        $this->assertStringContainsString('public function getName(): string', $flat);
        $this->assertStringContainsString('public function getNAme2(): string', $flat);
        $this->assertNull($this->lintError($this->outputDirectory . '/Flat.php'));

        foreach (glob($this->outputDirectory . '/*.php') ?: [] as $file) {
            require_once $file;
        }

        $json = '{"name":"a","NAme":"b"}';
        $request = Request::create('/', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], $json);
        $dto = (new DtoDeserializer())->deserialize($request, 'CaseFlat\Flat');

        $this->assertSame(['a', 'b'], [$dto->getName(), $dto->getNAme2()]);
        $this->assertSame($json, json_encode((new DtoNormalizer())->toArray($dto)));
    }
}
