<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Runtime\LongRunning;

use BackedEnum;
use DateTimeInterface;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory;
use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Contract\GeneratedDtoInterface;
use OpenapiPhpDtoGenerator\Service\DtoDeserializer;
use OpenapiPhpDtoGenerator\Service\DtoNormalizer;
use ReflectionMethod;
use ReflectionObject;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\PropertyInfo\Extractor\PhpDocExtractor;
use Symfony\Component\PropertyInfo\Extractor\ReflectionExtractor;
use Symfony\Component\PropertyInfo\PropertyInfoExtractor;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Mapping\ClassDiscriminatorFromClassMetadata;
use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactory;
use Symfony\Component\Serializer\Mapping\Loader\AttributeLoader;
use Symfony\Component\Serializer\NameConverter\MetadataAwareNameConverter;
use Symfony\Component\Serializer\Normalizer\ArrayDenormalizer;
use Symfony\Component\Serializer\Normalizer\BackedEnumNormalizer;
use Symfony\Component\Serializer\Normalizer\DateTimeNormalizer;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;
use Symfony\Component\Validator\Validation;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Throwable;
use UnitEnum;

/**
 * One API, generated in runtime, Symfony and Laravel mode, and the requests a worker serves it: valid
 * and refused, `{}` and `[]`, absent and `null`, an undeclared key under `required`, a discriminated
 * union, dates, an enum, a map of objects, query and path parameters.
 *
 * {@see outcome()} is everything a client or an application could observe of one request. The worker
 * test asks it of a single long-lived process; `fresh-request.php` asks it of a process that has seen
 * nothing else, and the two must agree.
 */
final class LongRunningScenario
{
    public const array NAMESPACES = [
        'runtime' => 'LongRunningRuntime',
        'symfony' => 'LongRunningSymfony',
        'laravel' => 'LongRunningLaravel',
    ];

    /**
     * Body requests, by name: the class and the raw JSON.
     */
    private const array BODIES = [
        'orderFull' => ['Order', '{"id":1,"colour":"red","note":"n","placedOn":"2026-01-02","placedAt":"2026-01-02T03:04:05+00:00","code":"AB-1","tags":[{"name":"ab","weight":1}],"tagsByName":{"x":{"name":"xx"}},"pet":{"petType":"cat","purrs":true},"shape":{"k":"v"}}'],
        'orderMinimal' => ['Order', '{"id":2,"colour":"blue"}'],
        'orderNullNote' => ['Order', '{"id":3,"colour":"green","note":null}'],
        'orderShapeEmptyList' => ['Order', '{"id":4,"colour":"red","shape":[]}'],
        'orderShapeEmptyObject' => ['Order', '{"id":4,"colour":"red","shape":{}}'],
        'orderShapeList' => ['Order', '{"id":4,"colour":"red","shape":["a","b"]}'],
        'orderMapEmptyObject' => ['Order', '{"id":5,"colour":"red","tagsByName":{}}'],
        'orderMapEmptyList' => ['Order', '{"id":5,"colour":"red","tagsByName":[]}'],
        'orderUndeclaredKey' => ['Order', '{"id":6,"colour":"red","extra":1}'],
        'orderDog' => ['Order', '{"id":7,"colour":"blue","pet":{"petType":"dog","barks":3}}'],
        'orderBadIdAndColour' => ['Order', '{"id":0,"colour":"pink"}'],
        'orderMissingRequired' => ['Order', '{"colour":"red"}'],
        'orderBadDate' => ['Order', '{"id":8,"colour":"red","placedOn":"2026-13-45"}'],
        'orderBadDateTime' => ['Order', '{"id":8,"colour":"red","placedAt":"yesterday"}'],
        'orderBadNestedTag' => ['Order', '{"id":9,"colour":"red","tags":[{"name":"a","weight":-1}]}'],
        'orderBadMapItem' => ['Order', '{"id":9,"colour":"red","tagsByName":{"x":{"weight":1}}}'],
        'orderUnknownPet' => ['Order', '{"id":10,"colour":"red","pet":{"petType":"fox"}}'],
        'orderBadDog' => ['Order', '{"id":10,"colour":"red","pet":{"petType":"dog","barks":-2}}'],
        'orderBadPattern' => ['Order', '{"id":11,"colour":"red","code":"zz"}'],
        'orderNotAnObject' => ['Order', '[1,2]'],
        'petCat' => ['Pet', '{"petType":"cat","purrs":false}'],
        'petDog' => ['Pet', '{"petType":"dog","barks":0}'],
        'petBad' => ['Pet', '{"petType":"dog","barks":"loud"}'],
        'boxWithEar' => ['Box', '{"lid":{"tail":"a","ear":1}}'],
        'boxWithoutEar' => ['Box', '{"lid":{"tail":"a"}}'],
        'boxEmptyLid' => ['Box', '{"lid":{}}'],
        'boxEmpty' => ['Box', '{}'],
    ];

    /**
     * Query requests, by name: the query string's parameters and the path's.
     */
    private const array QUERIES = [
        'widgetsFull' => [['limit' => '10', 'colour' => 'red', 'since' => '2026-01-02', 'tags' => ['a', 'b']], ['widgetId' => '7']],
        'widgetsEmpty' => [[], ['widgetId' => '7']],
        'widgetsLimitZero' => [['limit' => '0'], ['widgetId' => '7']],
        'widgetsBadColour' => [['colour' => 'pink'], ['widgetId' => '7']],
        'widgetsBadDate' => [['since' => 'soon'], ['widgetId' => '7']],
        'widgetsBadPath' => [['limit' => '5'], ['widgetId' => '0']],
    ];

    /** Laravel mode builds a union body through the class that holds it; the bare union body is left out. */
    private const array LARAVEL_SKIPS = ['petCat', 'petDog', 'petBad'];

    private function __construct()
    {
    }

    /**
     * Every request this scenario serves, keyed `<mode>:<name>`.
     *
     * @return list<string>
     */
    public static function requestKeys(): array
    {
        $keys = [];
        foreach (array_keys(self::NAMESPACES) as $mode) {
            foreach ([...array_keys(self::BODIES), ...array_keys(self::QUERIES)] as $name) {
                if ($mode === 'laravel' && in_array($name, self::LARAVEL_SKIPS, true)) {
                    continue;
                }
                $keys[] = $mode . ':' . $name;
            }
        }

        return $keys;
    }

    public static function generate(string $root): void
    {
        foreach (self::NAMESPACES as $mode => $namespace) {
            (new GenerateDtoCommand())->generateFromArray(
                openApi: self::spec(),
                outputDirectory: $root . '/' . $mode,
                namespace: $namespace,
                mode: $mode,
            );
        }
    }

    public static function registerAutoloader(string $root): void
    {
        spl_autoload_register(static function (string $class) use ($root): void {
            foreach (self::NAMESPACES as $mode => $namespace) {
                $file = $root . '/' . $mode . '/' . substr($class, strlen($namespace) + 1) . '.php';
                if (str_starts_with($class, $namespace . '\\') && is_file($file)) {
                    require_once $file;
                }
            }
        });
    }

    /**
     * The services a worker builds once and keeps for every request it serves.
     *
     * @return array{deserializer: DtoDeserializer, normalizer: DtoNormalizer, serializer: Serializer, validator: ValidatorInterface, laravel: Factory}
     */
    public static function services(): array
    {
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());

        return [
            'deserializer' => new DtoDeserializer(),
            'normalizer' => new DtoNormalizer(),
            'serializer' => new Serializer(
                normalizers: [
                    new BackedEnumNormalizer(),
                    new DateTimeNormalizer(),
                    new ObjectNormalizer(
                        classMetadataFactory: $classMetadataFactory,
                        nameConverter: new MetadataAwareNameConverter($classMetadataFactory),
                        propertyTypeExtractor: new PropertyInfoExtractor([], [new PhpDocExtractor(), new ReflectionExtractor()]),
                        classDiscriminatorResolver: new ClassDiscriminatorFromClassMetadata($classMetadataFactory),
                    ),
                    new ArrayDenormalizer(),
                ],
                encoders: [new JsonEncoder()],
            ),
            'validator' => Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator(),
            'laravel' => new Factory(new Translator(new ArrayLoader(), 'en')),
        ];
    }

    /**
     * What one request leaves observable: refused with which errors, or built into what — its array
     * and JSON forms, the validation verdict on the built object and every `is…Provided()` answer.
     *
     * @param array{deserializer: DtoDeserializer, normalizer: DtoNormalizer, serializer: Serializer, validator: ValidatorInterface, laravel: Factory} $services
     * @return array<string, mixed>
     */
    public static function outcome(string $key, array $services): array
    {
        [$mode, $name] = explode(':', $key, 2);
        $namespace = self::NAMESPACES[$mode];
        $query = self::QUERIES[$name] ?? null;
        [$class, $json] = $query === null
            ? [$namespace . '\\' . self::BODIES[$name][0], self::BODIES[$name][1]]
            : [$namespace . '\ApiTestWidgetsGetQueryParams', null];

        $outcome = match ($mode) {
            'runtime' => self::runtimeOutcome(services: $services, class: $class, json: $json, query: $query),
            'symfony' => self::symfonyOutcome(services: $services, class: $class, json: $json, query: $query),
            default => self::laravelOutcome(services: $services, class: $class, json: $json, query: $query),
        };

        // Compared as JSON: the reference crosses a process boundary that way.
        $decoded = json_decode((string)json_encode($outcome, JSON_PRESERVE_ZERO_FRACTION), true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @param array{deserializer: DtoDeserializer, normalizer: DtoNormalizer, serializer: Serializer, validator: ValidatorInterface, laravel: Factory} $services
     * @param array{0: array<string, mixed>, 1: array<string, string>}|null $query
     * @return array<string, mixed>
     */
    private static function runtimeOutcome(array $services, string $class, ?string $json, ?array $query): array
    {
        if ($query === null) {
            $request = Request::create(
                uri: '/',
                method: 'POST',
                server: ['CONTENT_TYPE' => 'application/json'],
                content: (string)$json,
            );
        } else {
            $request = Request::create(uri: '/api/test/widgets', parameters: $query[0]);
            foreach ($query[1] as $parameter => $value) {
                $request->attributes->set($parameter, $value);
            }
        }

        try {
            /** @var class-string $class */
            $dto = $services['deserializer']->deserialize(request: $request, dtoClass: $class);
        } catch (Throwable $e) {
            return self::refused($e);
        }

        $built = ['verdict' => 'built', 'state' => self::state($dto)];
        if ($dto instanceof GeneratedDtoInterface) {
            $built['toArray'] = json_encode($dto->toArray());
            $built['toJson'] = $services['normalizer']->toJson(dto: $dto);
            $built['validate'] = $services['normalizer']->validate(dto: $dto);
        }

        return $built;
    }

    /**
     * @param array{deserializer: DtoDeserializer, normalizer: DtoNormalizer, serializer: Serializer, validator: ValidatorInterface, laravel: Factory} $services
     * @param array{0: array<string, mixed>, 1: array<string, string>}|null $query
     * @return array<string, mixed>
     */
    private static function symfonyOutcome(array $services, string $class, ?string $json, ?array $query): array
    {
        try {
            // `#[MapQueryString]` denormalizes the query as `csv`: every value a string to be read.
            $dto = $query === null
                ? $services['serializer']->deserialize($json, $class, 'json')
                : $services['serializer']->denormalize($query[0], $class, 'csv');
        } catch (Throwable $e) {
            return self::refused($e);
        }

        $violations = [];
        foreach ($services['validator']->validate($dto) as $violation) {
            $violations[] = $violation->getPropertyPath() . ': ' . $violation->getMessage();
        }

        return [
            'verdict' => $violations === [] ? 'built' : 'invalid',
            'violations' => $violations,
            'normalized' => json_encode($services['serializer']->normalize($dto, 'json')),
            'state' => self::state($dto),
        ];
    }

    /**
     * @param array{deserializer: DtoDeserializer, normalizer: DtoNormalizer, serializer: Serializer, validator: ValidatorInterface, laravel: Factory} $services
     * @param array{0: array<string, mixed>, 1: array<string, string>}|null $query
     * @return array<string, mixed>
     */
    private static function laravelOutcome(array $services, string $class, ?string $json, ?array $query): array
    {
        // The path parameters are fields of the same class here.
        $payload = $query === null ? json_decode((string)$json, true) : $query[0] + $query[1];
        $rules = [$class, 'rules'];
        $withValidator = [$class, 'withValidator'];
        $fromValidated = [$class, 'fromValidated'];
        if (!is_array($payload) || !is_callable($rules) || !is_callable($withValidator) || !is_callable($fromValidated)) {
            return ['verdict' => 'refused', 'errors' => ['not an object']];
        }

        try {
            /** @var array<string, mixed> $ruleMap */
            $ruleMap = $rules();
            $validator = $services['laravel']->make($payload, $ruleMap);
            $withValidator($validator, $json);
            if ($validator->fails()) {
                return ['verdict' => 'refused', 'errors' => $validator->errors()->messages()];
            }
            $dto = $fromValidated($validator->validated());
        } catch (Throwable $e) {
            return self::refused($e);
        }

        return [
            'verdict' => 'built',
            'json' => json_encode($dto),
            'state' => is_object($dto) ? self::state($dto) : [],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function refused(Throwable $e): array
    {
        return ['verdict' => 'refused', 'exception' => $e::class, 'errors' => explode("\n", $e->getMessage())];
    }

    /**
     * Every `is…Provided()` answer and every getter's value, of the object and of the generated objects
     * its getters return.
     *
     * @return array<string, mixed>
     */
    private static function state(object $dto, string $path = '', int $depth = 0): array
    {
        $answers = [];
        if ($depth > 4) {
            return $answers;
        }
        foreach ((new ReflectionObject($dto))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            $name = $method->getName();
            if ($method->isStatic() || $method->getNumberOfRequiredParameters() > 0 || preg_match('/^(get|is)[A-Z]/', $name) !== 1) {
                continue;
            }
            $value = $method->invoke($dto);
            foreach (is_array($value) ? $value : [$value] as $index => $item) {
                $itemPath = $path . $name . (is_array($value) ? '[' . $index . ']' : '');
                $answers += match (true) {
                    $item instanceof BackedEnum => [$itemPath => $item->value],
                    $item instanceof UnitEnum => [$itemPath => $item->name],
                    $item instanceof DateTimeInterface => [$itemPath => $item->format(DateTimeInterface::RFC3339_EXTENDED)],
                    is_object($item) => self::state(dto: $item, path: $itemPath . '.', depth: $depth + 1),
                    default => [$itemPath => $item],
                };
            }
            if ($value === []) {
                $answers[$path . $name] = [];
            }
        }
        ksort($answers);

        return $answers;
    }

    /**
     * @return array<string, mixed>
     */
    private static function spec(): array
    {
        $ref = static fn(string $name): array => ['$ref' => '#/components/schemas/' . $name];
        $body = static fn(string $operationId, string $schema): array => ['post' => [
            'operationId' => $operationId,
            'requestBody' => ['required' => true, 'content' => ['application/json' => ['schema' => $ref($schema)]]],
            'responses' => ['200' => ['description' => 'ok']],
        ]];

        return [
            'openapi' => '3.0.3',
            'info' => ['title' => 'Long-running worker', 'version' => '1.0.0'],
            'paths' => [
                '/api/test/orders' => $body('ordersCreate', 'Order'),
                '/api/test/pets' => $body('petsCreate', 'Pet'),
                '/api/test/boxes' => $body('boxesCreate', 'Box'),
                '/api/test/widgets/{widgetId}' => ['get' => [
                    'operationId' => 'widgetsList',
                    'parameters' => [
                        ['name' => 'widgetId', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer', 'minimum' => 1]],
                        ['name' => 'limit', 'in' => 'query', 'schema' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50]],
                        ['name' => 'colour', 'in' => 'query', 'schema' => $ref('Colour')],
                        ['name' => 'since', 'in' => 'query', 'schema' => ['type' => 'string', 'format' => 'date']],
                        ['name' => 'tags', 'in' => 'query', 'schema' => ['type' => 'array', 'items' => ['type' => 'string']]],
                    ],
                    'responses' => ['200' => ['description' => 'ok']],
                ]],
            ],
            'components' => ['schemas' => [
                'Colour' => ['type' => 'string', 'enum' => ['red', 'green', 'blue']],
                'Tag' => [
                    'type' => 'object',
                    'required' => ['name'],
                    'properties' => ['name' => ['type' => 'string', 'minLength' => 2], 'weight' => ['type' => 'integer', 'minimum' => 0]],
                ],
                'Cat' => [
                    'type' => 'object',
                    'required' => ['petType', 'purrs'],
                    'properties' => ['petType' => ['type' => 'string'], 'purrs' => ['type' => 'boolean']],
                ],
                'Dog' => [
                    'type' => 'object',
                    'required' => ['petType', 'barks'],
                    'properties' => ['petType' => ['type' => 'string'], 'barks' => ['type' => 'integer', 'minimum' => 0]],
                ],
                'Pet' => [
                    'oneOf' => [$ref('Cat'), $ref('Dog')],
                    'discriminator' => [
                        'propertyName' => 'petType',
                        'mapping' => ['cat' => '#/components/schemas/Cat', 'dog' => '#/components/schemas/Dog'],
                    ],
                ],
                'Lid' => ['type' => 'object', 'properties' => ['tail' => ['type' => 'string']]],
                // `ear` is required where the lid is used, and no property of `Lid` holds it.
                'Box' => ['type' => 'object', 'properties' => ['lid' => ['allOf' => [$ref('Lid')], 'required' => ['ear']]]],
                'Order' => [
                    'type' => 'object',
                    'required' => ['id', 'colour'],
                    'properties' => [
                        'id' => ['type' => 'integer', 'minimum' => 1],
                        'colour' => $ref('Colour'),
                        'note' => ['type' => 'string', 'nullable' => true],
                        'placedOn' => ['type' => 'string', 'format' => 'date'],
                        'placedAt' => ['type' => 'string', 'format' => 'date-time'],
                        'code' => ['type' => 'string', 'pattern' => '^[A-Z]{2}-[0-9]+$'],
                        'tags' => ['type' => 'array', 'items' => $ref('Tag')],
                        'tagsByName' => ['type' => 'object', 'additionalProperties' => $ref('Tag')],
                        'pet' => $ref('Pet'),
                        'shape' => ['anyOf' => [['type' => 'array', 'items' => ['type' => 'string']], ['type' => 'object']]],
                    ],
                ],
            ]],
        ];
    }
}
