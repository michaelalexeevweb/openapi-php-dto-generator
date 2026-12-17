<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Parity;

use BackedEnum;
use DateTimeInterface;
use Illuminate\Container\Container;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Request as LaravelRequest;
use Illuminate\Routing\Route;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory;
use Illuminate\Validation\ValidationException;
use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Service\DtoDeserializer;
use OpenapiPhpDtoGenerator\Service\DtoNormalizer;
use OpenapiPhpDtoGenerator\Tests\GenerationMode;
use OpenapiPhpDtoGenerator\Tests\LaravelData\LaravelDataContainer;
use OpenapiPhpDtoGenerator\Tests\Yii3\Yii3Container;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver\RequestPayloadValueResolver;
use Symfony\Component\HttpKernel\Controller\ValueResolverInterface;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;
use Symfony\Component\HttpKernel\Event\ControllerArgumentsEvent;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;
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
 * Two readings of a request that every mode must share, measured through each framework's own entry:
 *
 * - **an integer past PHP's range is refused, not stored as PHP_INT_MAX.** `(int)` saturates, so
 *   `?perPage=99999999999999999999` came out of yii3 as 9223372036854775807 and passed; in a body
 *   such a number decodes to a float and every mode already refused it;
 * - **a lone value of an exploded query list is a list of one.** `?colourIds=3` is how OpenAPI's `form`
 *   style writes `[3]`; yii3's hydrator cannot cast the string to an array, skipped the property, and
 *   it read as "not sent" — `?colourIds=abc` passed the same way.
 *
 * Runtime mode is the reference. Symfony is a declared divergence for a scalar integer PARAMETER: see
 * `SYMFONY_SATURATES`.
 */
final class IntegerRangeAndBareListParityTest extends TestCase
{
    use RunsPayloadsThroughModes;

    /**
     * Why Symfony stores the saturated value (README.support-matrix, "An integer parameter past PHP's
     * range"): its serializer reads a query or route string into an `int` with `ctype_digit()` and
     * `(int)` before the DTO is called, and the DTO cannot ask for the string instead — a parameter
     * typed `int|string` is read as `int` first, and a constructor parameter falls back to the getter's
     * `int`. A body is JSON, where the number arrives as a float and is refused, and the items of a
     * query list are read by the DTO itself.
     */
    private const string SYMFONY_SATURATES = 'symfony/serializer casts a query or route string to int with (int)';

    private const string PAST_MAX = '99999999999999999999';
    private const string ONE_PAST_MAX = '9223372036854775808';
    private const string ONE_PAST_MIN = '-9223372036854775809';

    /** What symfony's last refusal said: the violation, as the request resolver turned it into a 404. */
    private string $symfonyRefusal = '';

    protected function setUp(): void
    {
        $this->outputDirectory = __DIR__ . '/output-integer-range-parity';
        if (!is_dir($this->outputDirectory)) {
            mkdir($this->outputDirectory, 0o755, true);
        }
    }

    protected function tearDown(): void
    {
        $this->deleteRecursively($this->outputDirectory);
    }

    /**
     * A JSON number past the range decodes to a float, and a numeric string is still not the number:
     * refused in every mode, on a property and on an item. The largest integer itself passes.
     */
    #[DataProvider('modes')]
    public function testABodyIntegerPastTheRangeIsRefused(string $mode): void
    {
        $generationMode = GenerationMode::from($mode);
        $fqcn = $this->generate(
            spec: [
                'openapi' => '3.1.0',
                'info' => ['title' => 'T', 'version' => '1.0.0'],
                'paths' => [],
                'components' => ['schemas' => ['Probe' => [
                    'type' => 'object',
                    'required' => ['f'],
                    'properties' => [
                        'f' => ['type' => 'integer'],
                        'g' => ['type' => 'array', 'items' => ['type' => 'integer']],
                    ],
                ]]],
            ],
            namespace: $this->namespaceFor($generationMode, 'body'),
            mode: $mode,
        );
        if ($generationMode === GenerationMode::LaravelData) {
            LaravelDataContainer::boot();
        }

        $payloads = [
            '{"f":1e20}' => PayloadVerdict::Refused,
            '{"f":' . self::PAST_MAX . '}' => PayloadVerdict::Refused,
            '{"f":' . self::ONE_PAST_MAX . '}' => PayloadVerdict::Refused,
            '{"f":"' . self::PAST_MAX . '"}' => PayloadVerdict::Refused,
            '{"f":1,"g":[' . self::PAST_MAX . ']}' => PayloadVerdict::Refused,
            '{"f":' . PHP_INT_MAX . ',"g":[' . PHP_INT_MIN . ']}' => PayloadVerdict::Accepted,
        ];
        $actual = [];
        foreach (array_keys($payloads) as $json) {
            $actual[$json] = $this->payloadOutcome($generationMode, $fqcn, $json, self::SYMFONY_REQUEST_PAYLOAD_CONTEXT)->verdict;
        }

        $this->assertSame($payloads, $actual);
    }

    /**
     * A query or path integer past the range is refused; the bounds themselves are read exactly. The
     * items of a query list are read by every DTO itself, Symfony's included, so they agree everywhere.
     */
    #[DataProvider('modes')]
    public function testAParameterIntegerPastTheRangeIsRefused(string $mode): void
    {
        $generationMode = GenerationMode::from($mode);
        $saturates = $generationMode === GenerationMode::Symfony ? self::SYMFONY_SATURATES : 'refused';
        // case => [query, path parameter, the field read back, what it reads as]
        $cases = [
            'perPage past max' => ['perPage=' . self::PAST_MAX, '7', 'perPage', $saturates],
            'perPage one past max' => ['perPage=' . self::ONE_PAST_MAX, '7', 'perPage', $saturates],
            'perPage max' => ['perPage=' . PHP_INT_MAX, '7', 'perPage', PHP_INT_MAX],
            'perPage 12' => ['perPage=12', '7', 'perPage', 12],
            'item one past max' => ['colourIds[]=' . self::ONE_PAST_MAX, '7', 'colourIds', 'refused'],
            'item one past min' => ['colourIds[]=' . self::ONE_PAST_MIN, '7', 'colourIds', 'refused'],
            'item min' => ['colourIds[]=' . PHP_INT_MIN, '7', 'colourIds', [PHP_INT_MIN]],
            // Symfony reads the path through README.symfony's resolver, by the same cast.
            'path one past max' => ['', self::ONE_PAST_MAX, 'gadgetId', $saturates],
            'path max' => ['', (string)PHP_INT_MAX, 'gadgetId', PHP_INT_MAX],
        ];

        $expected = [];
        $actual = [];
        foreach ($cases as $case => [$query, $gadgetId, $field, $want]) {
            $outcome = $this->parameterOutcome($generationMode, $query, $gadgetId);
            $read = $outcome === 'refused' ? 'refused' : $outcome[$field];
            // The divergence is pinned as what it is: accepted, and held as the bound.
            if ($want === self::SYMFONY_SATURATES && ($read === PHP_INT_MAX || $read === PHP_INT_MIN)) {
                $read = self::SYMFONY_SATURATES;
            }
            $expected[$case] = $want;
            $actual[$case] = $read;
        }

        $this->assertSame($expected, $actual);
    }

    /**
     * `form` style with `explode: true` writes `[3]` as `?colourIds=3` — a lone value is a list of one,
     * an item that is no integer is refused at its index, and PHP's bracket form reads the same.
     */
    #[DataProvider('modes')]
    public function testALoneValueOfAnExplodedQueryListIsAListOfOne(string $mode): void
    {
        $generationMode = GenerationMode::from($mode);
        $cases = [
            'colourIds=3' => [3],
            'colourIds[]=3' => [3],
            'colourIds[]=3&colourIds[]=4' => [3, 4],
            'colourIds=abc' => 'refused',
            'colourIds[]=abc' => 'refused',
            'colourIds=3.5' => 'refused',
            '' => null,
        ];

        $actual = [];
        foreach (array_keys($cases) as $query) {
            $outcome = $this->parameterOutcome($generationMode, $query, '7');
            $actual[$query] = $outcome === 'refused' ? 'refused' : $outcome['colourIds'];
        }

        $this->assertSame($cases, $actual);
    }

    /**
     * The same reading for a list its `style` delimits: yii3 skipped `?sizes=1,22` as it skipped a lone
     * value, and read nothing.
     */
    #[DataProvider('modes')]
    public function testADelimitedQueryListIsSplit(string $mode): void
    {
        $generationMode = GenerationMode::from($mode);
        $cases = [
            'sizes=1,22' => [1, 22],
            'sizes=7' => [7],
            'sizes[]=7' => [7],
            'sizes=1,x' => 'refused',
            'sizes=1,' . self::ONE_PAST_MAX => 'refused',
        ];

        $actual = [];
        foreach (array_keys($cases) as $query) {
            $outcome = $this->parameterOutcome($generationMode, $query, '7');
            $actual[$query] = $outcome === 'refused' ? 'refused' : $outcome['sizes'];
        }

        $this->assertSame($cases, $actual);
    }

    /**
     * An item of a query list of strings that is a list itself, `?labels[0][]=x`, is no string: yii3 read
     * it through `ToArrayOfStrings`, which makes `''` of it, and took `['']`. Refused in every mode.
     */
    #[DataProvider('modes')]
    public function testANestedItemOfAQueryListIsRefused(string $mode): void
    {
        $generationMode = GenerationMode::from($mode);
        $cases = [
            'labels[]=x&labels[]=y' => ['x', 'y'],
            'labels=x' => ['x'],
            'labels[0][]=x' => 'refused',
            'labels[]=x&labels[1][k]=y' => 'refused',
        ];

        $actual = [];
        foreach (array_keys($cases) as $query) {
            $outcome = $this->parameterOutcome($generationMode, $query, '7');
            $actual[$query] = $outcome === 'refused' ? 'refused' : $outcome['labels'];
        }

        $this->assertSame($cases, $actual);
    }

    /**
     * An empty value of an exploded list, `?colourIds=`, is no item: RFC 6570 writes the empty list with no
     * value, and the runtime reads it as `[]`. yii3 and both Laravel modes read one empty item, `['']`, which an
     * integer list refused and a string list kept. A delimited list in yii3 stays the boundary
     * README.support-matrix states: `ToArrayOfStrings` cannot drop the empty value without dropping the
     * empty items of `?sizes=1,,2`.
     */
    #[DataProvider('modes')]
    public function testAnEmptyValueOfAQueryListIsNoItem(string $mode): void
    {
        $generationMode = GenerationMode::from($mode);
        $cases = [
            'colourIds=' => ['colourIds', []],
            'labels=' => ['labels', []],
            'sizes=' => ['sizes', $generationMode === GenerationMode::Yii3 ? 'refused' : []],
        ];

        $actual = [];
        foreach ($cases as $query => [$name]) {
            $outcome = $this->parameterOutcome($generationMode, $query, '7');
            $actual[$query] = [$name, $outcome === 'refused' ? 'refused' : $outcome[$name]];
        }

        $this->assertSame($cases, $actual);
    }

    /**
     * An empty item of an exploded query list (`?colourIds[]=`) is an item, judged as one: an integer list refuses
     * it in every mode. yii3 reads the list with `removeEmpty`, so that `?colourIds=` is `[]`, which dropped the
     * item too — `?colourIds[]=` was accepted as `[]` (5.3.6). A string item may be empty: yii3 still drops it
     * there, as `?labels=` and `?labels[]=` read alike after its reader (README.support-matrix).
     */
    #[DataProvider('modes')]
    public function testAnEmptyItemOfAnExplodedQueryListIsJudged(string $mode): void
    {
        $generationMode = GenerationMode::from($mode);
        $cases = [
            'colourIds[]=' => ['colourIds', 'refused'],
            'colourIds[]=&colourIds[]=3' => ['colourIds', 'refused'],
            'colourIds[]=3' => ['colourIds', [3]],
            'labels[]=' => ['labels', $generationMode === GenerationMode::Yii3 ? [] : ['']],
        ];

        $actual = [];
        foreach ($cases as $query => [$name]) {
            $outcome = $this->parameterOutcome($generationMode, $query, '7');
            $actual[$query] = [$name, $outcome === 'refused' ? 'refused' : $outcome[$name]];
        }

        $this->assertSame($cases, $actual);
    }

    /**
     * `?tint=` — the empty value of an optional query parameter the empty text is no value of — is a parameter
     * not sent (5.3.2), as a form's empty filter means: an enum, a number, a boolean, a date. A string keeps
     * `""`. Before, every mode refused it, but symfony's nullable enum, which took it as null. Symfony's
     * serializer reads a boolean by its own version — 7.4.6 refused `?flag=`, a later 7.4 reads it as false —
     * so symfony takes an optional query boolean as text and reads it itself (5.3.5). The yii3 hydrator casts
     * an empty number, boolean or date before the rules see it and keeps that reading (README.support-matrix):
     * refused there rather than stored as 0.
     */
    #[DataProvider('modes')]
    public function testAnEmptyValueOfAnOptionalQueryParameterIsNotSent(string $mode): void
    {
        $generationMode = GenerationMode::from($mode);
        $yii3 = $generationMode === GenerationMode::Yii3;
        $cases = [
            'tint=' => ['tint', null],
            'shade=' => ['shade', null],
            'perPage=' => ['perPage', $yii3 ? 'refused' : null],
            'flag=' => ['flag', $yii3 ? 'refused' : null],
            'since=' => ['since', $yii3 ? 'refused' : null],
            'note=' => ['note', ''],
            // A parameter with a schema `default` takes it, as when it is not sent — with a description too,
            // which symfony writes as the property's docblock, read before the setter's type.
            'order=' => ['order', 'desc'],
            'pageSize=' => ['pageSize', $yii3 ? 'refused' : 20],
            // A string whose schema refuses `""` — a uuid, a pattern — is not sent either (5.3.3).
            'ownerId=' => ['ownerId', null],
            'from=' => ['from', null],
            'ownerId=3f2504e0-4f89-41d3-9a0c-0305e82c3301' => ['ownerId', '3f2504e0-4f89-41d3-9a0c-0305e82c3301'],
            'ownerId=nope' => ['ownerId', 'refused'],
            // `allowEmptyValue: false` says the empty value is a mistake, and every mode says so.
            'hue=' => ['note', 'refused'],
            'tint=azure' => ['tint', 'azure'],
            'flag=true' => ['flag', true],
            'flag=on' => ['flag', true],
            'flag=x' => ['flag', 'refused'],
            'flag[]=true' => ['flag', 'refused'],
            'since=2024-01-02' => ['since', '2024-01-02'],
        ];

        $actual = [];
        foreach ($cases as $query => [$name]) {
            $outcome = $this->parameterOutcome($generationMode, $query, '7');
            $actual[$query] = [$name, $outcome === 'refused' ? 'refused' : $outcome[$name]];
        }

        $this->assertSame($cases, $actual);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function modes(): iterable
    {
        foreach (GenerationMode::cases() as $mode) {
            yield $mode->value => [$mode->value];
        }
    }

    /**
     * A list for an optional query boolean (`?flag[]=true`) is refused in symfony as a boolean refuses it.
     * In 5.3.5 the constructor took the text as `?string`, and the serializer's own refusal named the
     * parameter's raw type: "This value should be of type null|string." (5.3.6).
     */
    public function testAListForAnOptionalQueryBooleanIsRefusedAsNoBoolean(): void
    {
        $this->assertSame('refused', $this->parameterOutcome(GenerationMode::Symfony, 'flag[]=true', '7'));
        // Symfony 8 puts the property path in front of the message ("flag: field …"); 7.4 does not.
        $this->assertStringEndsWith('field "flag" must be of type boolean.', $this->symfonyRefusal);
        $this->assertStringNotContainsString('null|string', $this->symfonyRefusal);
    }

    /**
     * One GET through the mode's own request entry: the query string as the URL carries it, the path
     * parameter as the router hands it over.
     *
     * @return 'refused'|array{perPage: mixed, colourIds: mixed, sizes: mixed, labels: mixed, gadgetId: mixed}
     */
    private function parameterOutcome(GenerationMode $mode, string $query, string $gadgetId): string|array
    {
        $namespace = $this->namespaceFor($mode, 'parameters');
        $target = $this->outputDirectory . '/' . $namespace;
        // laravel/framework is not a dev dependency: the stub stands in for the FormRequest base.
        if ($mode === GenerationMode::Laravel && !class_exists(FormRequest::class)) {
            require_once dirname(__DIR__) . '/Laravel/Stub/form-request.php';
        }
        if (!is_dir($target)) {
            $command = new GenerateDtoCommand();
            $command->symfonyPathParams = true;
            $command->generateFromArray(
                openApi: self::parameterSpec(),
                outputDirectory: $target,
                namespace: $namespace,
                mode: $mode->value,
            );
            $this->registerGeneratedAutoloader(namespace: $namespace, target: $target);
        }
        $uri = '/widgets/' . $gadgetId . ($query === '' ? '' : '?' . $query);
        /** @var class-string $class */
        $class = $namespace . '\WidgetsGetQueryParams';

        return match ($mode) {
            GenerationMode::Runtime => $this->runtimeParameters($class, $uri, $gadgetId),
            GenerationMode::Symfony => $this->symfonyParameters($class, $namespace . '\WidgetsGetPathParams', $uri, $gadgetId),
            GenerationMode::Laravel => $this->laravelParameters($class, $uri),
            GenerationMode::LaravelData => $this->laravelDataParameters($class, $uri),
            GenerationMode::Yii3 => $this->yii3Parameters($class, $query, $gadgetId),
        };
    }

    /**
     * @param class-string $class
     * @return 'refused'|array{perPage: mixed, colourIds: mixed, sizes: mixed, labels: mixed, gadgetId: mixed}
     */
    private function runtimeParameters(string $class, string $uri, string $gadgetId): string|array
    {
        $request = Request::create(uri: $uri, method: 'GET');
        $request->attributes->set('gadgetId', $gadgetId);
        try {
            $dto = (new DtoDeserializer())->deserialize($request, $class);
            (new DtoNormalizer())->validateAndNormalizeToArray($dto);
        } catch (RuntimeException) {
            return 'refused';
        }

        return ['perPage' => $dto->getPerPage(), 'colourIds' => $dto->getColourIds(), 'sizes' => $dto->getSizes(), 'labels' => $dto->getLabels(), 'gadgetId' => $dto->getGadgetId(), 'tint' => $dto->getTint()?->value, 'shade' => $dto->getShade()?->value, 'note' => $dto->getNote(), 'flag' => $dto->getFlag(), 'order' => $dto->getOrder()?->value, 'pageSize' => $dto->getPageSize(), 'ownerId' => $dto->getOwnerId(), 'from' => $dto->getFrom(), 'since' => $dto->getSince() instanceof DateTimeInterface ? $dto->getSince()->format('Y-m-d') : $dto->getSince()];
    }

    /**
     * The query through `#[MapQueryString]`, the path through README.symfony's resolver.
     *
     * @param class-string $class
     * @return 'refused'|array{perPage: mixed, colourIds: mixed, sizes: mixed, labels: mixed, gadgetId: mixed}
     */
    private function symfonyParameters(string $class, string $pathClass, string $uri, string $gadgetId): string|array
    {
        $serializer = $this->symfonySerializer();
        $validator = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator();
        $attribute = new MapQueryString();
        $attribute->metadata = new ArgumentMetadata('query', $class, false, false, null, false, [$attribute]);
        $kernel = new class implements HttpKernelInterface {
            public function handle(Request $request, int $type = self::MAIN_REQUEST, bool $catch = true): Response
            {
                return new Response();
            }
        };
        $event = new ControllerArgumentsEvent(
            kernel: $kernel,
            controller: static fn(): null => null,
            arguments: [$attribute],
            request: Request::create($uri),
            requestType: HttpKernelInterface::MAIN_REQUEST,
        );

        $pathResolver = $this->readmePathResolver($serializer, $validator);
        $pathAttributeClass = 'ReadmePathParams\MapPathParams';
        $pathRequest = Request::create($uri);
        $pathRequest->attributes->set('_route_params', ['gadgetId' => $gadgetId]);
        try {
            (new RequestPayloadValueResolver(serializer: $serializer, validator: $validator))->onKernelControllerArguments($event);
            $query = $event->getArguments()[0];
            $path = [...$pathResolver->resolve($pathRequest, new ArgumentMetadata('path', $pathClass, false, false, null, false, [new $pathAttributeClass()]))][0];
        } catch (HttpException $refusal) {
            $this->symfonyRefusal = $refusal->getMessage();

            return 'refused';
        }
        $this->assertInstanceOf($class, $query);
        $this->assertInstanceOf($pathClass, $path);

        return ['perPage' => $query->getPerPage(), 'colourIds' => $query->getColourIds(), 'sizes' => $query->getSizes(), 'labels' => $query->getLabels(), 'gadgetId' => $path->getGadgetId(), 'tint' => $query->getTint()?->value, 'shade' => $query->getShade()?->value, 'note' => $query->getNote(), 'flag' => $query->getFlag(), 'order' => $query->getOrder()?->value, 'pageSize' => $query->getPageSize(), 'ownerId' => $query->getOwnerId(), 'from' => $query->getFrom(), 'since' => $query->getSince() instanceof DateTimeInterface ? $query->getSince()->format('Y-m-d') : $query->getSince()];
    }

    /**
     * The emitted FormRequest's data and the DTO's rules, then `fromValidated()`, the route bound as the
     * router binds it.
     *
     * @param class-string $class
     * @return 'refused'|array{perPage: mixed, colourIds: mixed, sizes: mixed, labels: mixed, gadgetId: mixed}
     */
    private function laravelParameters(string $class, string $uri): string|array
    {
        $formRequest = $class . 'FormRequest';
        $request = $formRequest::create(uri: $uri, method: 'GET');
        $route = new Route(methods: ['GET'], uri: 'widgets/{gadgetId}', action: []);
        $route->bind($request);
        $request->setRouteResolver(static fn(): Route => $route);
        /** @var array<string, mixed> $rules */
        $rules = call_user_func([$class, 'rules']);
        $validator = (new Factory(new Translator(new ArrayLoader(), 'en')))->make($request->validationData(), $rules);
        if (method_exists($class, 'withValidator')) {
            call_user_func([$class, 'withValidator'], $validator, '');
        }
        if ($validator->fails()) {
            return 'refused';
        }
        $dto = call_user_func([$class, 'fromValidated'], $validator->validated());

        return ['perPage' => $dto->getPerPage(), 'colourIds' => $dto->getColourIds(), 'sizes' => $dto->getSizes(), 'labels' => $dto->getLabels(), 'gadgetId' => $dto->getGadgetId(), 'tint' => $dto->getTint()?->value, 'shade' => $dto->getShade()?->value, 'note' => $dto->getNote(), 'flag' => $dto->getFlag(), 'order' => $dto->getOrder()?->value, 'pageSize' => $dto->getPageSize(), 'ownerId' => $dto->getOwnerId(), 'from' => $dto->getFrom(), 'since' => $dto->getSince() instanceof DateTimeInterface ? $dto->getSince()->format('Y-m-d') : $dto->getSince()];
    }

    /**
     * `from($request)`, as a controller argument is built, with the route parameter read by
     * `#[FromRouteParameter]`.
     *
     * @param class-string $class
     * @return 'refused'|array{perPage: mixed, colourIds: mixed, sizes: mixed, labels: mixed, gadgetId: mixed}
     */
    private function laravelDataParameters(string $class, string $uri): string|array
    {
        LaravelDataContainer::boot();
        $request = LaravelRequest::create(uri: $uri, method: 'GET');
        $route = new Route(methods: ['GET'], uri: 'widgets/{gadgetId}', action: []);
        $route->bind($request);
        $request->setRouteResolver(static fn(): Route => $route);
        Container::getInstance()->instance('request', $request);
        try {
            $data = $class::from($request);
        } catch (ValidationException) {
            return 'refused';
        } finally {
            Container::getInstance()->forgetInstance('request');
        }
        $read = static fn(mixed $value): mixed => is_object($value) ? null : $value;

        return ['perPage' => $read($data->perPage), 'colourIds' => $read($data->colourIds), 'sizes' => $read($data->sizes), 'labels' => $read($data->labels), 'gadgetId' => $data->gadgetId, 'tint' => $data->tint instanceof BackedEnum ? $data->tint->value : $read($data->tint), 'shade' => $data->shade instanceof BackedEnum ? $data->shade->value : $read($data->shade), 'note' => $read($data->note), 'flag' => $read($data->flag), 'order' => $data->order instanceof BackedEnum ? $data->order->value : $read($data->order), 'pageSize' => $read($data->pageSize), 'ownerId' => $read($data->ownerId), 'from' => $read($data->from), 'since' => $data->since instanceof DateTimeInterface ? $data->since->format('Y-m-d') : $read($data->since)];
    }

    /**
     * Through `ValidatingHydrator`, the setup README.yii3 makes mandatory, with the query parsed as PHP
     * parses it and the path parameter as a request attribute.
     *
     * @param class-string $class
     * @return 'refused'|array{perPage: mixed, colourIds: mixed, sizes: mixed, labels: mixed, gadgetId: mixed}
     */
    private function yii3Parameters(string $class, string $query, string $gadgetId): string|array
    {
        parse_str($query, $parsed);
        /** @var array<string, mixed> $parsed */
        $input = (new Yii3Container())->hydrateValidatedInput(
            class: $class,
            payload: [],
            method: 'GET',
            uri: '/widgets/' . $gadgetId,
            query: $parsed,
            attributes: ['gadgetId' => $gadgetId],
        );
        if ($input->getValidationResult()?->isValid() !== true) {
            return 'refused';
        }
        $this->assertTrue(method_exists($input, 'getPerPage') && method_exists($input, 'getSizes') && method_exists($input, 'getGadgetId'));

        return ['perPage' => $input->getPerPage(), 'colourIds' => $input->getColourIds(), 'sizes' => $input->getSizes(), 'labels' => $input->getLabels(), 'gadgetId' => $input->getGadgetId(), 'tint' => $input->getTint()?->value, 'shade' => $input->getShade()?->value, 'note' => $input->getNote(), 'flag' => $input->getFlag(), 'order' => $input->getOrder()?->value, 'pageSize' => $input->getPageSize(), 'ownerId' => $input->getOwnerId(), 'from' => $input->getFrom(), 'since' => $input->getSince() instanceof DateTimeInterface ? $input->getSince()->format('Y-m-d') : $input->getSince()];
    }

    private function symfonySerializer(): Serializer
    {
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());

        return new Serializer(
            normalizers: [
                new BackedEnumNormalizer(),
                // A Symfony application has it: without it a `format: date` parameter cannot be read at all.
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
    }

    /**
     * README.symfony's path parameter resolver, read out of the README as `SymfonyPathParamsTest` reads it.
     */
    private function readmePathResolver(Serializer $serializer, mixed $validator): ValueResolverInterface
    {
        if (!class_exists('ReadmePathParams\PathParamsValueResolver', false)) {
            $readme = (string)file_get_contents(__DIR__ . '/../../README.symfony.md');
            $section = strstr($readme, '### Path parameters as a DTO');
            if ($section === false || preg_match('/```php\n(namespace App\\\Http;.*?)```/s', $section, $match) !== 1) {
                throw new RuntimeException('README.symfony.md no longer shows the path parameter resolver.');
            }
            eval(str_replace('namespace App\Http;', 'namespace ReadmePathParams;', $match[1]));
        }
        $resolverClass = 'ReadmePathParams\PathParamsValueResolver';
        $resolver = new $resolverClass($serializer, $validator);
        $this->assertInstanceOf(ValueResolverInterface::class, $resolver);

        return $resolver;
    }

    /**
     * @return array<string, mixed>
     */
    private static function parameterSpec(): array
    {
        return [
            'openapi' => '3.0.3',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => ['/widgets/{gadgetId}' => ['get' => [
                'operationId' => 'listWidgets',
                'parameters' => [
                    ['name' => 'gadgetId', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']],
                    ['name' => 'perPage', 'in' => 'query', 'required' => false, 'schema' => ['type' => 'integer', 'minimum' => 0]],
                    [
                        'name' => 'colourIds',
                        'in' => 'query',
                        'required' => false,
                        'style' => 'form',
                        'explode' => true,
                        'schema' => ['type' => 'array', 'items' => ['type' => 'integer']],
                    ],
                    [
                        'name' => 'sizes',
                        'in' => 'query',
                        'style' => 'form',
                        'explode' => false,
                        'schema' => ['type' => 'array', 'items' => ['type' => 'integer']],
                    ],
                    ['name' => 'labels', 'in' => 'query', 'schema' => ['type' => 'array', 'items' => ['type' => 'string']]],
                    ['name' => 'tint', 'in' => 'query', 'required' => false, 'schema' => ['type' => 'string', 'enum' => ['crimson', 'azure'], 'nullable' => true]],
                    ['name' => 'shade', 'in' => 'query', 'required' => false, 'description' => 'A shade', 'schema' => ['type' => 'string', 'enum' => ['light', 'dark']]],
                    ['name' => 'note', 'in' => 'query', 'required' => false, 'schema' => ['type' => 'string']],
                    ['name' => 'flag', 'in' => 'query', 'required' => false, 'description' => 'A flag', 'schema' => ['type' => 'boolean']],
                    ['name' => 'order', 'in' => 'query', 'required' => false, 'description' => 'Sort direction', 'schema' => ['type' => 'string', 'enum' => ['asc', 'desc'], 'default' => 'desc']],
                    ['name' => 'pageSize', 'in' => 'query', 'required' => false, 'description' => 'Page size', 'schema' => ['type' => 'integer', 'default' => 20]],
                    ['name' => 'ownerId', 'in' => 'query', 'required' => false, 'description' => 'An owner', 'schema' => ['type' => 'string', 'format' => 'uuid']],
                    ['name' => 'from', 'in' => 'query', 'required' => false, 'description' => 'From', 'schema' => ['type' => 'string', 'pattern' => '^\d{4}-\d{2}-\d{2}$']],
                    ['name' => 'hue', 'in' => 'query', 'required' => false, 'allowEmptyValue' => false, 'schema' => ['type' => 'string', 'enum' => ['warm', 'cool']]],
                    ['name' => 'since', 'in' => 'query', 'required' => false, 'description' => 'Since when', 'schema' => ['type' => 'string', 'format' => 'date']],
                ],
                'responses' => ['200' => ['description' => 'ok']],
            ]]],
        ];
    }

    private function deleteRecursively(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }
        foreach (scandir($directory) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $directory . DIRECTORY_SEPARATOR . $entry;
            is_dir($path) ? $this->deleteRecursively($path) : @unlink($path);
        }
        @rmdir($directory);
    }
}
