# yii3 mode

[← back to the main README](README.md) · [support matrix](README.support-matrix.md) · other mode guides: [runtime](README.runtime.md) · [symfony](README.symfony.md) · [laravel](README.laravel.md) · [laravel-data](README.laravel-data.md) · [performance](README.performance.md)

```bash
vendor/bin/console openapi:generate-dto \
    --file=openapi.yaml \
    --directory=src/Input \
    --namespace='App\Input' \
    --mode=yii3
```

One [`yiisoft/input-http`](https://github.com/yiisoft/input-http) class per schema, decorated with
[`yiisoft/validator`](https://github.com/yiisoft/validator) attributes and populated by
[`yiisoft/hydrator`](https://github.com/yiisoft/hydrator).

```php
public function store(UpdatePost $input): ResponseInterface
{
    $result = $input->getValidationResult();      // Yii3 does NOT turn this into a 422 for you
    if (!$result->isValid()) {
        return $this->unprocessable($result);
    }

    return $this->ok($input->getTitle());
}
```

```bash
composer require yiisoft/validator:^2.6 yiisoft/hydrator:^1.6 yiisoft/hydrator-validator:^2.0 yiisoft/input-http:^1.0
```

Those are the oldest versions supported — the floor CI installs and what `--mode=yii3` targets by
default (see [Target versions](README.cli.md#target-versions)).

**Yii3 applications are already supported without this mode.** [Runtime mode](README.runtime.md)
covers any PSR-7 framework through `DtoDeserializerPsr7`, Yii3 included. What this mode buys is
native-attribute ergonomics — the generated class looks like one you would write by hand, and your own
translations apply to the messages — not capability.

## The one honest difference from the other framework modes

| Mode | What happens before the action body runs |
|---|---|
| symfony | `#[MapRequestPayload]` denormalizes AND validates; a failure IS a 422 |
| laravel | the FormRequest is resolved and validated; a failure IS a 422 |
| laravel-data | the `Data` object is resolved and validated; a failure IS a 422 |
| **yii3** | **hydrated, and validated — but the ACTION reads the verdict and decides** |

`input-http` hydrates automatically; `hydrator-validator` validates through `ValidatedInputInterface`,
which the emitted class implements via `AbstractInput`. Turning a failed result into a response is
application code, or one middleware you write once. No generated code can close that gap.

## Setup you must not skip: the enum type caster

**Register `EnumTypeCaster`, or every generated enum property is unfillable.** The default hydrator
uses `CompositeTypeCaster(PhpNativeTypeCaster, HydratorTypeCaster)` — no enum support — and a string
never becomes a backed enum.

Nothing throws. The hydrator simply skips the property, which leaves it uninitialised, and that is
exactly how this mode records "the client did not send this key". So a request that DID carry
`{"status":"queued"}` comes back as:

```
field "status" is required.
```

The symptom accuses the client of omitting a value it sent, and says nothing about enums — which is
exactly why this section exists.

```php
new Hydrator(
    new CompositeTypeCaster(
        new PhpNativeTypeCaster(),
        new EnumTypeCaster(),      // ← generated enum properties need this
        new HydratorTypeCaster(),
    ),
);
```

An enum property is declared with `array` beside the enum — `public readonly Status|array $status` — and
its getter and `create()` take the enum alone. `HydratorTypeCaster` hands any array it meets to the hydrator
to BUILD the declared class, and `new` on an enum is a PHP `Error`: `{"status": {"a": 1}}` was a 500. With
`array` declared, the native caster keeps the array and the raw `In` check refuses it, a 422 like every
other mode.

## Setup you must not skip, part two: ext-intl for dates

A `format: date` or `format: date-time` property is emitted with `#[ToDateTime]`, the hydrator's own
casting attribute — without it the string never becomes a `DateTimeImmutable`, the hydrator skips the
property, and a value the client DID send reads back as "not provided", exactly as with enums above.

The attribute takes ONE format, so several are **stacked** on the property, one per wire pattern:

```php
#[ToDateTime(format: 'php:Y-m-d\TH:i:sP')]
#[ToDateTime(format: 'php:Y-m-d\TH:i:s.up')]
#[ToDateTime(format: 'php:Y-m-d H:i:s')]
#[ToDateTime(format: 'php:Y-m-d\TH:i:s')]
public readonly DateTimeImmutable $at;
```

Measured: the hydrator tries each in turn and the first that parses wins. The four are exactly
`GeneratedDtoInterface::DATE_TIME_FORMATS`, so this mode accepts what every other mode accepts — and
still refuses what they refuse, since a loose `"yesterday"` matches none of them.

Three more follow them (5.3.15): `php:Y-m-d\TH:i:s.u?p`, `.u??p` and `.u???p` read a fraction of seven,
eight and nine digits — what .NET, Go and Java write. PHP's `u` reads six digits, and each `?` takes one
more, which is dropped: cut, not rounded, as every other mode cuts it. The other modes cut a fraction of
any length before they parse; the attribute hands the string to `createFromFormat()` as it came, so a
tenth digit is refused here. One rigid pattern was
a real bug: `2026-03-10T12:00:00.123456+03:00` failed to parse, the property was skipped, and the
request came back as `field "at" is required.` for a value the client had sent.

`format: time` is NOT one of these. It stays a `string`, because the `Rule\Date\*` family needs a
`DateTimeInterface` — measured over a plain string, `#[Time]` rejected `13:45:00Z`, a value the
document allows. The interpreter owns that format instead and refuses `99:99` like every other mode.

**That attribute needs ext-intl.** `yiisoft/hydrator`'s own `composer.json` says so
(`"ext-intl": "Allows using ToDateTime parameter attribute"`), and without the extension every request
carrying a temporal property fails at hydration with `Class "IntlDateFormatter" not found`.

```bash
# Debian/Ubuntu
apt-get install php-intl
# macOS, Homebrew PHP
pecl install intl
```

If you cannot install it, a spec with no `format: date`/`date-time` property is unaffected.

### A container of dates holds strings, and says so

`#[ToDateTime]` is emitted on a temporal SCALAR only. Its resolver takes a `DateTimeInterface`, an int
or a non-empty string and fails on an array, so on a container the attribute converted nothing — four of
them sat on `array<DateTimeImmutable>` properties that held plain strings. They are gone, and the
docblock reads `array<string>`, which is what the property holds:

```php
/** @var array<string> */
public readonly array $dates;        // ["2026-03-10", "2026-03-11"]
```

`getData()` still writes the schema's own string form either way, so the wire is identical to every
other mode. Converting would mean emitting a `ParameterAttributeResolverInterface` of ours plus a
hydrator registration into code whose whole point is to depend only on yiisoft — see
[Temporal container items](README.support-matrix.md#temporal-container-items).

A schema whose ONLY temporal values are container items needs no `ext-intl` at all now, for the same
reason: no `#[ToDateTime]` is emitted for it.

### A container of enum members holds their values; the getter gives cases

A list or map of enum members (`array<Kind>`, `array<string, Kind>`) holds the backing values, typed
`array<string>`. `#[Collection(Kind::class)]` is not emitted: it drops a value the enum lacks before any
rule can report it, and it renumbers a map's keys. The getter returns the cases, and `create()` takes
them:

```php
/** @var array<string> */
public readonly array $kinds;      // ["round", "square"]

$filter->getKinds();               // [Kind::Round, Kind::Square]
```

## Setup you must not skip, part three: the validating hydrator

**Hydrate through `ValidatingHydrator`, and register `ValidateResolver` as an attribute resolver.** The
hydrator casts BEFORE any rule runs — `PhpNativeTypeCaster` turns `"abc"` into `0` and `2.5` into `2` for
an `int` property — so a rule on the property judges the cast value and passes it. Each scalar property
therefore also carries hydrator-validator's `#[Validate]`, which checks the RAW value before the cast:

```php
#[Integer(skipOnEmpty: new WhenNull())]
#[Validate(new Integer(skipOnEmpty: new WhenNull()), new Callback(callback: [self::class, 'validateOpenApiIntegerRange'], skipOnEmpty: new WhenNull(), skipOnError: true))]
public readonly ?int $score;
```

That is the raw rule of a class whose values arrive as TEXT — a query, path, header or cookie parameters
class, a form or multipart body, and every class they reach: the same lenient rule as the property, so a
numeric string passes and the cast reads it right; what it refuses is a value the cast would corrupt.
`Integer` takes any run of digits, and `(int)` turns one past PHP's range into `PHP_INT_MAX`, so an
integer also asks the class's `validateOpenApiIntegerRange()` whether the digits fit:
`?perPage=99999999999999999999` is refused, not stored as 9223372036854775807.

A class that arrives as JSON — a JSON request body and the classes it reaches — reads the JSON types
(since 3.0). `"1"`, `1`, `"0"` and `0` are no boolean there, and `"5"` no number, though the lenient rules
take them and the cast stores `true` and `5`. So its boolean gets `BooleanValue(trueValue: true,
falseValue: false, strict: true)`, and an integer or a number first asks the class's
`validateOpenApiJsonNumber()` whether it was sent as text — `{"size": "5"}` is refused as "Size must be a
number, not a string.":

```php
#[Validate(new Callback(callback: [self::class, 'validateOpenApiJsonNumber'], skipOnEmpty: new WhenNull()), new Integer(skipOnEmpty: new WhenNull(), skipOnError: true), new Callback(callback: [self::class, 'validateOpenApiIntegerRange'], skipOnEmpty: new WhenNull(), skipOnError: true))]
public readonly int|float|null $size;
```

**A failed raw rule does not stop the cast.** The hydrator casts the value it read whatever `#[Validate]`
said, and on PHP 8.5 `(int)1e20` warns "not representable as an int" — a 500 where warnings are errors,
for a payload the raw rule had already refused. So a body property holding an `int` is declared with
`float` beside it, which the cast leaves alone: `{"size": 1e20}` is held as the float and refused, and
`getSize()` hands out the `int` (`{"size": 5.0}` is held as `5.0`, read as `5`). A parameter arrives as
text, which casts without a warning, and keeps `int`.

The same holds in a nested object, whose own `#[Validate]` sees its raw values, and for the numeric
member of a scalar union. A list item needs none of it: the hydrator leaves a list of scalars uncast, and
the interpreter reads its items as the JSON types they are.

Which class is which is decided when the file is written, from the operations of the class's OWN
document: a raw rule is handed the one value, never the request, so it cannot ask which wire brought it.
A class of another document that `--ref` places is written by the run of its own document and by every run
that references it; all of them read its document's operations, so they write the same file. The boundary
that leaves (JSON class boundary): a class reads as its own document sends it. When the referring document
reaches it through the other wire — a form body or a parameter for a class its own document sends only as
JSON or not at all, a JSON body for one its own document sends as text — that document gets the class's
own reading: its form field `"5"` is refused, or its JSON `"5"` is taken and cast. The Laravel modes have
no such boundary: they read the JSON types from the raw request body, per request.

```php
$validator = new Validator();
$validateResolver = new ValidateResolver($validator);   // the SAME instance the factory hands out
$hydrator = new ValidatingHydrator(
    hydrator: new Hydrator(
        new CompositeTypeCaster(new PhpNativeTypeCaster(), new EnumTypeCaster(), new HydratorTypeCaster()),
        new ContainerAttributeResolverFactory($container),   // resolves ValidateResolver to that instance
    ),
    validator: $validator,
    validateResolver: $validateResolver,
);

$input = $hydrator->create(ScoreRequest::class);
$result = $input->getValidationResult();   // the raw checks' verdict when one failed, the object's otherwise
```

Without the resolver registered, hydration fails loudly — the attribute factory cannot build it. With a
plain `Hydrator`, the raw checks are skipped silently and a corrupted value is stored, as before 2.15.104.

### Raw checks in a nested object

`ValidateResolver` writes an error under the PROPERTY name and nothing else — it is not told where the
object sits. So `{"range": {"begin": "nonsense"}}` is reported at `begin`, the same path a top-level
`begin` has, and `ValidatingHydrator` then skips the object's own validation, whose paths are complete.
A generated class cannot know the path either: one schema may be nested in several places.

The application can. Two classes replace `HydratorTypeCaster` and `ValidatingHydrator`: the caster
collects the errors of each object it builds separately, and puts the key it built the object for in
front of their paths.

```php
use ReflectionParameter;
use ReflectionProperty;
use Yiisoft\Hydrator\Attribute\Parameter\Data;
use Yiisoft\Hydrator\Result;
use Yiisoft\Hydrator\TypeCaster\HydratorTypeCaster;
use Yiisoft\Hydrator\TypeCaster\TypeCastContext;
use Yiisoft\Hydrator\TypeCaster\TypeCasterInterface;
use Yiisoft\Hydrator\Validator\Attribute\ValidateResolver;
use Yiisoft\Validator\Error;
use Yiisoft\Validator\Result as ValidationResult;

final class NestedPathTypeCaster implements TypeCasterInterface
{
    private ?ValidationResult $result = null;

    public function __construct(
        private readonly ValidateResolver $validateResolver,
        private readonly TypeCasterInterface $caster = new HydratorTypeCaster(),
    ) {
    }

    /** Where `ValidateResolver` writes; `null` when nothing collects raw errors. */
    public function collectInto(?ValidationResult $result): void
    {
        $this->result = $result;
        $this->validateResolver->setResult($result);
    }

    public function cast(mixed $value, TypeCastContext $context): Result
    {
        if (!is_array($value)) {
            return $this->caster->cast($value, $context);
        }

        return $this->collectUnder(
            path: [self::wireName($context->getReflection())],
            build: fn(): Result => $this->caster->cast($value, $context),
        );
    }

    /**
     * Runs `$build` with the raw errors it causes collected apart, then reports them under `$path`.
     *
     * @template T
     * @param list<string|int> $path
     * @param callable(): T $build
     * @return T
     */
    public function collectUnder(array $path, callable $build): mixed
    {
        $outer = $this->result;
        if ($outer === null) {
            return $build();
        }

        $inner = new ValidationResult();
        $this->collectInto($inner);
        try {
            return $build();
        } finally {
            $this->collectInto($outer);
            foreach ($inner->getErrors() as $error) {
                // Re-added the way it was added: a final sentence (MESSAGE_NONE) is not run through the
                // translator again, where a `{` in it would read as a placeholder.
                $valuePath = [...$path, ...$error->getValuePath()];
                match ($error->getMessageProcessing()) {
                    Error::MESSAGE_NONE => $outer->addErrorWithoutPostProcessing($error->getMessage(), $error->getParameters(), $valuePath),
                    Error::MESSAGE_FORMAT => $outer->addErrorWithFormatOnly($error->getMessage(), $error->getParameters(), $valuePath),
                    default => $outer->addError($error->getMessage(), $error->getParameters(), $valuePath),
                };
            }
        }
    }

    /** The key the payload carries the property under. */
    public static function wireName(ReflectionParameter|ReflectionProperty $reflection): string
    {
        $data = $reflection instanceof ReflectionProperty ? $reflection->getAttributes(Data::class) : [];
        $name = $data === [] ? null : ($data[0]->getArguments()[0] ?? null);

        return is_string($name) ? str_replace('\.', '.', $name) : $reflection->getName();
    }
}
```

```php
use Yiisoft\Hydrator\DataInterface;
use Yiisoft\Hydrator\HydratorInterface;
use Yiisoft\Hydrator\Validator\ValidatedInputInterface;
use Yiisoft\Validator\Result;
use Yiisoft\Validator\ValidatorInterface;

final class PathAwareValidatingHydrator implements HydratorInterface
{
    public function __construct(
        private readonly HydratorInterface $hydrator,
        private readonly ValidatorInterface $validator,
        private readonly NestedPathTypeCaster $paths,
    ) {
    }

    public function hydrate(object $object, array|DataInterface $data = []): void
    {
        $result = new Result();
        $this->paths->collectInto($result);
        try {
            $this->hydrator->hydrate($object, $data);
        } finally {
            $this->paths->collectInto(null);
        }
        $this->validated($object, $result);
    }

    public function create(string $class, array|DataInterface $data = []): object
    {
        $result = new Result();
        $this->paths->collectInto($result);
        try {
            $object = $this->hydrator->create($class, $data);
        } finally {
            $this->paths->collectInto(null);
        }
        $this->validated($object, $result);

        return $object;
    }

    private function validated(object $object, Result $result): void
    {
        if (!$object instanceof ValidatedInputInterface) {
            return;
        }

        $result->isValid()
            ? $this->validator->validate($object)
            : $object->processValidationResult($result);
    }
}
```

```php
$validator = new Validator();
$paths = new NestedPathTypeCaster(new ValidateResolver($validator));   // that resolver in the container too
$hydrator = new PathAwareValidatingHydrator(
    hydrator: new Hydrator(
        new CompositeTypeCaster(new PhpNativeTypeCaster(), new EnumTypeCaster(), $paths),
        new ContainerAttributeResolverFactory($container),
    ),
    validator: $validator,
    paths: $paths,
);
// `#[Collection]` names its resolver by class; the container answers that id with this one.
$container->set(CollectionResolver::class, new PathAwareCollectionResolver($paths));
```

`range.begin` and `range.inner.begin` come out whole. An item of a LIST is built by `#[Collection]`
through the hydrator rather than a type caster, so a third class replaces its resolver and builds each
item under the list's key and the item's index — `tags.1.id`, `ranges.0.inner.begin`:

```php
use BackedEnum;
use Yiisoft\Hydrator\Attribute\Parameter\Collection;
use Yiisoft\Hydrator\Attribute\Parameter\CollectionResolver;
use Yiisoft\Hydrator\Attribute\Parameter\ParameterAttributeInterface;
use Yiisoft\Hydrator\Attribute\Parameter\ParameterAttributeResolverInterface;
use Yiisoft\Hydrator\AttributeHandling\ParameterAttributeResolveContext;
use Yiisoft\Hydrator\DataInterface;
use Yiisoft\Hydrator\Exception\NonInstantiableException;
use Yiisoft\Hydrator\Result;

final class PathAwareCollectionResolver implements ParameterAttributeResolverInterface
{
    public function __construct(
        private readonly NestedPathTypeCaster $paths,
        private readonly CollectionResolver $collections = new CollectionResolver(),
    ) {
    }

    public function getParameterValue(
        ParameterAttributeInterface $attribute,
        ParameterAttributeResolveContext $context,
    ): Result {
        if (
            !$attribute instanceof Collection
            || is_a($attribute->className, BackedEnum::class, true)
            || !$context->isResolved()
            || !is_iterable($context->getResolvedValue())
        ) {
            return $this->collections->getParameterValue($attribute, $context);
        }

        $key = NestedPathTypeCaster::wireName($context->getParameter());
        $collection = [];
        foreach ($context->getResolvedValue() as $index => $item) {
            if (!is_array($item) && !$item instanceof DataInterface) {
                continue;
            }
            try {
                $collection[] = $this->paths->collectUnder(
                    path: [$key, $index],
                    build: static fn(): object => $context->getHydrator()->create($attribute->className, $item),
                );
            } catch (NonInstantiableException) {
                continue;
            }
        }

        return Result::success($collection);
    }
}
```

## Judging the body as the client sent it

The hydrator reads a body before any rule runs, and some of what the client sent is gone by then: a key
the class does not declare, whether `[]` was an array or an object. Generated with `--wire-validation`
(since 5.3; before, always), every class a JSON body is read into carries the schema that body is judged by, `OPENAPI_WIRE_SCHEMA`, and a static method that
judges a body against it as the client SENT it: `validateOpenApiBody()`, which comes with the generated
`OpenApiWireValidation` trait beside the DTOs (a class, `OpenApiWireValidator`, up to 5.1). It answers what [runtime](README.runtime.md) mode answers — the same
judge, the same sentences — and `[]` when the body is valid:

```php
CreatePet::validateOpenApiBody('{"name": "Rex", "tag": {"id": "x", "colour": 1}}');
// [
//     ['path' => ['tag', 'id'], 'message' => 'field "tag".id must be of type integer.', 'code' => 'type'],
//     ['path' => ['tag', 'colour'], 'message' => 'field "tag" has additional property "colour" which is not allowed.', 'code' => 'additional_property'],
// ]
```

Run it before the action hydrates the input — one middleware, added to the route with the class it reads:

```php
<?php

declare(strict_types=1);

namespace App\Middleware;

use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class OpenApiRequestBodyMiddleware implements MiddlewareInterface
{
    /**
     * @param class-string $inputClass the generated class the route's action reads the body into
     */
    public function __construct(
        private readonly string $inputClass,
        private readonly ResponseFactoryInterface $responseFactory,
    ) {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if (!str_contains($request->getHeaderLine('Content-Type'), 'json') || !method_exists($this->inputClass, 'validateOpenApiBody')) {
            return $handler->handle($request);
        }
        $violations = $this->inputClass::validateOpenApiBody((string)$request->getBody());
        if ($violations === []) {
            return $handler->handle($request);
        }
        $response = $this->responseFactory->createResponse(422)->withHeader('Content-Type', 'application/json');
        $response->getBody()->write(json_encode(['violations' => $violations], JSON_THROW_ON_ERROR));

        return $response;
    }
}
```

```php
Route::post('/pets')
    ->middleware(static fn (ResponseFactoryInterface $responses) => new OpenApiRequestBodyMiddleware(CreatePet::class, $responses))
    ->action([PetController::class, 'create']);
```

`code` is the failure's kind (`type`, `required`, `additional_property`, … — the
[`--messages-class`](README.cli.md) codes), for an application that words its own messages; `path` is
the keys down to the value at fault, `[]` for the body as a whole. A body that is no JSON at all is left
to the body parser, as before. Only a class that is itself a JSON request body (or a member of a union
that is one) has the method; a nested class, a response, a form body and a parameters class carry
`OPENAPI_WIRE_SCHEMA` alone or nothing, and a list or union body is not covered. The setup above still applies: a body the recipe accepts is hydrated and
validated as without it.

The recipe is driven through the real validating hydrator by `tests/Yii3/Yii3RequestBodyRecipeTest.php`.

## What the generated class looks like

```php
#[FromBody]
#[Callback(method: 'validateOpenApiConstraints')]
final class UpdatePost extends AbstractInput implements DataSetInterface, RulesProviderInterface, JsonSerializable
{
    #[StringValue(skipOnEmpty: new WhenNull())]
    #[Length(min: 3, max: 120, skipOnEmpty: new WhenNull())]
    #[Validate(new StringValue(skipOnEmpty: new WhenMissing()))]
    public readonly string $title;

    #[StringValue(skipOnEmpty: new WhenNull())]
    #[Email(skipOnEmpty: new WhenNull())]
    #[Validate(new StringValue(skipOnEmpty: new WhenMissing()))]
    public readonly string $email;

    /** @var array<Tag> */
    #[Collection(Tag::class)]
    #[Each(new Nested(), skipOnEmpty: new WhenNull())]
    #[Validate(new Each([], incorrectInputMessage: '{Property} must be an array. {type} given.', skipOnEmpty: new WhenMissing()))]
    public readonly array $tags;

    #[StringValue(skipOnEmpty: new WhenNull())]
    #[Length(min: 3, skipOnEmpty: new WhenNull())]
    #[Validate(new StringValue(skipOnEmpty: new WhenNull()))]
    public readonly ?string $subtitle;

    public function getTitle(): string { … }
    public function getSubtitle(): ?string { … }
    public function isSubtitleProvided(): bool { … }

    // Building in code: every argument optional and by name (the hydrator calls it with none), or
    // create() with the required ones first. An optional one left out is "not sent".
    public function __construct(string|stdClass $title = new stdClass(), string|stdClass $email = new stdClass(), array|stdClass $tags = new stdClass(), ?string $subtitle = null) { … }
    public static function create(string $title, string $email, array $tags, ?string $subtitle = null): self { … }
}
```

The rest every input class has in common comes from two traits generated next to the classes, one copy
per namespace (or one copy for all with `--traits-directory`, see [README.cli](README.cli.md)). `OpenApiYii3Validation` is the interpreter and its `validateOpenApiConstraints()` entry; it `use`s
`OpenApiYii3KeywordChecks` and `OpenApiYii3FormatChecks`, written beside it.
`OpenApiYii3WireFormat` carries the framework's data-set contract — `getRules()`, `hasProperty()`,
`getPropertyValue()`, `getData()`, which is what makes presence idiomatic — and `jsonSerialize()`, which
writes what `getData()` returns: dates and enums in wire form, `{}` when empty (the object itself, a map
in it, a map's value or a list's item too). The copies `withProvided()` / `withoutProperty()` and the raw
input checks a property's `#[Callback]` names live there too, and so does the payload view the
interpreter reads, `toOpenApiValidationPayload()`. The class keeps only the constants they read
(`OPENAPI_PROPERTY_NAMES`, `OPENAPI_WRITE_ONLY`, `OPENAPI_TEMPORAL_FORMATS`, `OPENAPI_WIRE_SHAPES`,
`OPENAPI_PAYLOAD_READS`).

`skipOnEmpty: new WhenNull()` is on EVERY validator rule, required and nullable properties included. It
is the framework's own condition, and `getPropertyValue()` answers null for a key the payload never
carried, so this one condition covers absence and an explicit null alike. The raw `#[Validate]` check is
the exception: on a required property the schema does not let be null it skips only a MISSING key
(`WhenMissing`), so `{"title": null}` is refused instead of being cast to `''`.

That leaves the interpreter as the single judge of both, which is the point. Without it an absent
required key produced a message from every rule the property carries — five lines for one missing key —
and an optional `string` sent as null produced three: the interpreter's "must be of type string" plus
"must be a string" and "must be a string. null given." from the rules. One mistake, one message.

There is no `#[Required]`. Yii's rule means "not blank" while OpenAPI's keyword means "the key is
present", and the two disagree on every empty value — an explicit `null` and a legal `{}` were both
rejected. Presence needs no rule here either: an absent required key leaves its property uninitialised,
and the emitted interpreter reports that as `field "title" is required.` — once, and only for that key.

**The hydrator fills PROPERTIES directly**, so a key the payload did not carry leaves its property
uninitialised, which is PHP's own record of what was absent. A property sent as `null` IS initialised.
That single fact gives PATCH semantics with nothing invented. The class has a constructor (since 3.0),
but every argument of it is optional and none is filled from the payload: the hydrator calls it with no
argument and it sets nothing, so absence survives. To build one in code, use the constructor with named
arguments or the static `create()` — see [Building a response](#building-a-response).

`#[FromBody]` (or `#[FromQuery]`) appears only on classes that ARE a request payload. A nested schema
carries no source attribute — with one, it would re-read the whole request body instead of the value
it is being hydrated from.

A schema that is a request body AND sits inside another schema (a list item, a property) is generated
twice: `Widget`, the body, with `#[FromBody]`, and `WidgetNested`, the same DTO without it, which every
nested place a request hydrates names (`/** @var ?array<WidgetNested> */`). The body keeps its name, so an
action's signature does not change; a name already taken gets a number (`WidgetNested2`). A response is
built in code, not hydrated, and a schema that extends the body through `allOf` merges it: both keep
naming `Widget`.

## Presence tracking (PATCH / partial updates)

Yii3 has no `Optional`, and the hydrator says nothing about which keys arrived. Presence is therefore
read off the one signal PHP already keeps: a key the payload did not carry leaves its typed property
uninitialised, while a key sent as `null` initialises it to `null`. `ReflectionProperty::isInitialized()`
tells the two apart, and nothing else is needed.

```php
if ($input->isSubtitleProvided()) {
    $post->setSubtitle($input->getSubtitle());   // only touch what was actually sent
}
```

`isXxxProvided()` is a friendly alias; the framework's own answer is `hasProperty('subtitle')`, which
the validator reads to decide whether a property is missing. `getPropertyValue()` answers null for the
same property, and that is what makes `skipOnEmpty: new WhenNull()` cover absence as well as an
explicit null.

**Why the class implements two interfaces, and why it must be both.** `DataSetInterface` alone is a
trap that was measured before this shape was chosen:

| | required key missing | optional present but invalid |
|---|---|---|
| attributes only | rejected | rejected |
| **`DataSetInterface` only** | **accepted** | **accepted** |
| `DataSetInterface` + `RulesProviderInterface` | rejected | rejected |

The middle row is not "an absent field is fine" — it is validation switched off entirely, in the
library's own words (`ObjectDataSet::getRules()`):

```php
// Providing data set assumes object has its own rules getting logic.
// So further parsing of rules is skipped intentionally.
```

So `getRules()` re-exposes the attributes through the validator's public `ObjectParser`, and the class
stays attribute-driven while gaining a first-class presence answer.

**Nothing is generated beside the DTOs.** No sentinel type, no marker class, no presence flags —
`hasProperty()` is `property_exists()` plus `ReflectionProperty::isInitialized()`, and both come from
the language.

An earlier version of this mode did emit a sentinel enum, and it worked; it was removed because it put
a type no Yii3 developer has ever seen into every optional property. The uninitialised-property route
gives the same answer using only what the framework and PHP already provide.

## Schema defaults

An optional property with a schema `default` reads as that default when the key is absent:
`getSize()` answers `10` while `isSizeProvided()` stays false. The property itself stays uninitialised
— it records what was sent — so `getData()` leaves the key out, as runtime and Laravel mode do. A list or
map default applies too when it is `[]`, or a list of plain scalars (`default: [1, 2]`); one naming
objects, enum members or dates is not, since the property holds those in another form. Where the schema
does not let the property be null, the getter cannot answer null either, and its return type says so:
`getSize(): int`, `getIds(): array`.

A `required` property with a `default` is the same: the key may be left out and the getter answers the
default, as in every other mode. OpenAPI applies a default only to an absent key, which `required`
forbids, so the generator warns about the pair.

## Rule mapping

Natively expressed by `yiisoft/validator`:

| OpenAPI | Rule |
|---|---|
| `type: string` / `integer` / `number` / `boolean` | `#[StringValue]`, `#[Integer]`, `#[Number]`, `#[BooleanValue]` — NOT redundant with the PHP type: the hydrator's `PhpNativeTypeCaster` coerces, so `{"f":5}` filled a `string $f` with `"5"` until these were emitted. The raw check of a JSON class is strict: a JSON boolean, a JSON number (see [the validating hydrator](#setup-you-must-not-skip-part-three-the-validating-hydrator)) |
| `minLength` / `maxLength` | `#[Length(min:, max:)]` |
| `minimum` / `maximum` | `#[GreaterThanOrEqual]` / `#[LessThanOrEqual]` with `type: original`, preserving integer and float comparisons |
| `exclusiveMinimum` / `exclusiveMaximum` as a NUMBER | `#[GreaterThan]` / `#[LessThan]` |
| `exclusiveMinimum: true` beside `minimum` (OpenAPI 3.0) | `#[GreaterThan]` / `#[LessThan]` since 3.0: the document is normalized first and reads `{minimum: 3, exclusiveMinimum: true}` as `{exclusiveMinimum: 3}`. Before 3.0 no rule was emitted and the whole bound went to the interpreter |
| `pattern` | `#[Regex]` |
| `minItems` / `maxItems` | `#[Count(min:, max:)]` |
| `format: email` / `ipv4` / `ipv6` | `#[Email]`, `#[Ip]`; `uuid`, `uri` and `url` (read as `uri`, 5.3.5) are the interpreter's: yiisoft's `Url` knows web schemes only, its `Uuid` let a trailing newline through |
| `format: date` / `date-time` | `#[Date]` / `#[DateTime]`, plus stacked `#[ToDateTime]` for hydration and a raw `#[Validate]` against the same formats (`Date` after its digits, or the RFC 3339 shape and then `AnyRule` of `DateTime`s — "must be a date", once: the parser carries `skipOnError` and runs only on what the shape took) |
| nested object | `#[Nested]` — argument-free; it cascades into the nested class's own attributes |
| list of nested objects | `#[Each(new Nested())]` plus `#[Collection(…)]` for hydration |
| `enum` | backed enums become the property TYPE, with a raw `#[Validate(new In([...]))]` of the cases (strict in a JSON body); inline enums use JSON equality in the interpreter |
| raw value, before the hydrator's cast | `#[Validate(<type rule>)]` on a scalar, `#[Validate(new Each([]))]` on a list, map or object in a body — "must be an array" / "must be an object" |

Everything else reaches the emitted interpreter through the class-level `#[Callback]`: `oneOf`, `not`,
`if`/`then`/`else`, `contains`, `prefixItems`, `unevaluated*`, `propertyNames`, `patternProperties`,
`dependentRequired`, `dependentSchemas`, `discriminator`, `content*`, `minProperties`/`maxProperties`,
`multipleOf`, `const`, every `format` absent from the table above — and **`uniqueItems`**.

The interpreter reads the object the hydrator built, which holds the declared properties only. A key the
class's own `if` / `then` / `else`, `not`, `dependentSchemas` or `dependentRequired` names and no property
declares (`then: {required: [tone]}`) is kept for it in a private property the hydrator fills through
`#[Data('tone')]`, listed in `OPENAPI_RECEIVED_UNDECLARED` — unless such a keyword counts or names every key
(`minProperties`, `propertyNames`, …), which stays unseen; `getData()` does not write it (5.4.0 — until then
such a `then` refused every body, and `not: {required: [secret]}` passed one that sent `secret`).

`uniqueItems` is in that list rather than the table on purpose. `#[UniqueIterable]` was emitted for it
and then measured: `['a','a']` came back VALID. The rule guards the ITEM TYPES an iterable may hold
(scalars, `Stringable`, `DateTimeInterface`), not their distinctness, so it enforced nothing the
keyword asks for and was dropped.

## `readOnly` inside `required`

A `readOnly` property is server-owned: it is already in `OPENAPI_WRITE_ONLY`, the list of names
`getData()` does not write out. The hydrator still fills it from a request, so drop it first — see
[readOnly fields in a request](#readonly-fields-in-a-request). Listing it under `required` puts that requirement on the RESPONSE
alone — OpenAPI is explicit — so the property is typed nullable and its name is taken out of the
interpreter's `required` list. Until 2.15.36 the emitted class contradicted itself: it refused to read
the field from a request and then demanded the field be there.

## readOnly fields in a request

The hydrator fills every declared property, a `readOnly` one too, so a client can send `id`. The class is
the response as well, so the generator keeps the property, warns, and lists the names in
`OPENAPI_READ_ONLY`. Drop them from the data before hydration; a nested class has its own list:

```php
$data = array_diff_key((array)$request->getParsedBody(), array_flip(Widget::OPENAPI_READ_ONLY));
if (is_array($data['part'] ?? null)) {
    $data['part'] = array_diff_key($data['part'], array_flip(Part::OPENAPI_READ_ONLY));
}
$widget = $hydrator->create(Widget::class, $data);
```

## Building a response

The hydrator fills the properties itself, and an uninitialised one is how "absent" is recorded. To
build one in code there are two doors, both with an argument per property, so a typo or a wrong type is
caught by the IDE and PHPStan:

- the constructor (since 3.0), every argument by name and every one optional — a REQUIRED argument left
  out leaves its property absent, and the validator reports it as it would for a payload without the
  key: `new PersonView(name: $name, kind: PersonKind::Guest)`;
- `create()`, the same with the required arguments demanded by PHP itself. It calls the constructor.

```php
$response = new PersonView(
    name: $name,
    photo: $photoOrNull,
    kind: PersonKind::Guest,
);
```

A required argument of the constructor defaults to a fresh `stdClass`, the same marker a nullable
optional one uses (below). The hydrator's `ContainerObjectFactory` (opt-in; `new Hydrator()` and the
yiisoft config use `ReflectionObjectFactory`) would let `yiisoft/injector` fill a class-typed argument
from the container instead of its default — keep the reflection factory for these classes.

```php
$response = PersonView::create(
    name: $name,
    photo: $photoOrNull,              // `nullable: true` — passed null, it is written as `"photo": null`
    kind: PersonKind::Guest,          // enums, dates and nested objects as the getters return them
    tags: [Tag::create(name: 'a')],   // a list, or a map, of objects built beforehand is kept
    // an optional argument left out is "not sent": its key is not written
);
```

Required properties are the leading arguments, optional ones follow. What an optional argument means:

| the property | left out | passed `null` |
|---|---|---|
| `nullable: true` | not sent | written as `null` |
| not nullable | not sent | not sent — `null` is not a value it may have |

That is runtime mode's behaviour. A `null` default could not tell the first row's two columns apart, so a
nullable argument defaults to a fresh `stdClass` instead — a value no such property can hold, and no
class of this package; the docblock keeps the real type (`@param ?string $photo`). Two helpers return a
copy: `withoutProperty('<openapi name>')` without a key, and `withProvided('<openapi name>')` with a key
sent as `null` — for a property that is not nullable that is a payload meant to fail.

### A response that leaves a key out

`create()` already writes only what it is passed. Where the response starts as an ARRAY, build it with
the framework's own hydrator: an absent key is not written, a key set to `null` is written as `null`.

```php
$response = $hydrator->create(PersonView::class, ['name' => $name, 'photo' => null]);
$response->getData();   // ['name' => …, 'photo' => null] — no other key
```

The keys are the OpenAPI names (`first_name`, not `firstName`). Two things to know about that path:

- **the hydrator ignores a key the class does not declare**: a typo in an optional key is silent — the
  property stays absent — so validate responses in development and tests
  (`$validator->validate($response)`), or prefer `create()`, whose named arguments PHP checks;
- a list of nested objects must be given as ARRAYS. yiisoft's `CollectionResolver` skips every item that
  is not an array or a `DataInterface`, so a list of instances built beforehand comes back empty. Pass
  arrays, use `create()`, or register a resolver of your own under `CollectionResolver::class` that
  keeps instances of the item class.

### A map of objects

`additionalProperties: {$ref: Detail}` is not built by the hydrator — `#[Collection]` would renumber the
keys — so after hydration it holds the decoded arrays, and after `create()` the objects it was given. It
is declared `array<string, Detail|array<string, mixed>>` for that reason; `create()` takes
`array<string, Detail>`. Its values are validated either way.

Yii3 has no attribute that builds a map: `#[Collection]` appends (`$collection[] = …`), and a resolver of
your own cannot be named on a generated property. Build the values where you read them — the hydrator
that built the input builds them, and `array_map()` keeps the keys:

```php
$byId = array_map(
    static fn(Detail|array $detail): Detail => $detail instanceof Detail
        ? $detail
        : $hydrator->create(Detail::class, $detail),
    $input->getById() ?? [],
);
```

The values were already validated with the input, so a plain `Hydrator` is enough here.

### A union: `oneOf`, `anyOf` and a discriminated `allOf` base

A union is an INTERFACE here, as in Symfony mode, and its members implement it — an `allOf` variant too:
the classes are flattened, so it cannot extend its base. The hydrator cannot build an interface, so a
property typed by one is declared `Report|array`:

- from a payload it holds the decoded array, and the interpreter checks it against the member the
  discriminator names (or against every member of a `oneOf`) — `getMeta()` hands you that array; build
  the member yourself when you need the object: `$hydrator->create(AlphaReport::class, $input->getMeta())`;
- `create()` takes the member object, `AlphaReport::create(...)`.

An INLINE `oneOf` / `anyOf` of two or more classes with no discriminator (`anyOf: [$ref Olive, $ref Teal]`)
is typed by its members rather than an interface, and held the same way: `Olive|Teal|array`, the decoded
array checked against every member. Built by the hydrator instead, every object became the FIRST class —
a `Teal` payload arrived as an `Olive` with its `dog` dropped, and neither class was checked.

The interface declares the getters its members share — same name, same type in every one — so code
typed by it reads `$event->getUuid()` directly. A property whose type differs between members is left
to the member. "Members" means every class implementing the interface, an `allOf` child the mapping does
not name included.

The same holds for the items of a list or map of a union.

A discriminated `oneOf` / `anyOf` of `$ref`s written INLINE on a property — a component's, or one of an
inline object at any depth: a nested object, a union branch, a list item, a map value — becomes such an
interface too, named after the schema and the path (`Probe.shape` → `ProbeShape`): typed
`Circle|Oval`, the hydrator built the first member whatever the discriminator said.

A union of an enum and a scalar (`oneOf: [{$ref: Scope}, {type: integer}]`) is declared with `string`
and `int` both — `Scope|int|string` — so the value is kept as sent and the interpreter checks it; the
getter returns the case for a listed value (`Scope::All`) and the scalar otherwise.

### A body that is a union

The hydrator cannot build the interface an action argument would be typed by. A discriminated union
names its members instead, so a resolver of yours can pick one:

```php
interface Ident
{
    public const string OPENAPI_DISCRIMINATOR = 'entityType';
    public const array OPENAPI_DISCRIMINATOR_MAPPING = [
        'city' => CityIdent::class,
        'region' => RegionIdent::class,
    ];
}

$body = $request->getParsedBody();
$class = Ident::OPENAPI_DISCRIMINATOR_MAPPING[$body[Ident::OPENAPI_DISCRIMINATOR] ?? ''] ?? null;
if ($class === null) {
    // 400: unknown or missing entityType
}
$input = $validatingHydrator->create($class, $body);
```

The constants are emitted only where every member implements this one union interface: a class that
inherits the same constant from two interfaces does not load.

An UNDISCRIMINATED union of classes — `$ref: Shape`, `Shape: {oneOf: [$ref Circle, $ref Square]}`, or the
same `oneOf` / `anyOf` written inline in the body — has no tag to look up, and the hydrator refuses the
interface on every payload (`Class "…\Shape" not exist.`, a 500). The interface names its members, in
document order, under the union's keyword, so the resolver tries each through the validating hydrator —
exactly one valid for `oneOf`, the first valid for `anyOf`:

```php
interface Shape
{
    public const array OPENAPI_UNION_MEMBERS = [
        'oneOf' => [
            Circle::class,
            Square::class,
        ],
    ];
}

$body = $request->getParsedBody();
$keyword = array_key_first(Shape::OPENAPI_UNION_MEMBERS);
$valid = [];
foreach (Shape::OPENAPI_UNION_MEMBERS[$keyword] as $member) {
    $input = $validatingHydrator->create($member, is_array($body) ? $body : []);
    if ($input->getValidationResult()?->isValid() ?? true) {
        $valid[] = $input;
        if ($keyword === 'anyOf') {
            break;
        }
    }
}
if (count($valid) !== 1) {
    // 422: no member, or more than one member of the oneOf, accepts the body
}
$shape = $valid[0];
```

A member of two such unions redeclares `OPENAPI_UNION_MEMBERS` itself, which it would otherwise inherit
from both interfaces — a fatal error at load; each interface keeps its own list. A union with a member that
is not a plain class (a discriminated union, a nested union, `{type: "null"}`) gets no list, and the
generator warns that the body has no entry point. A union of a class and a VALUE (`oneOf: [$ref Circle,
{type: string}]`) has no class at all, and is warned about too.

## A body that is a list

`requestBody: {type: array, items: {$ref: Widget}}` has no class of its own — only `Widget` does — and
an action argument is one input class. Read the list yourself and hydrate each item through the
validating hydrator:

```php
$body = $request->getParsedBody();
if (!is_array($body) || !array_is_list($body)) {
    // 400: the body must be a JSON array
}

$widgets = [];
$errors = [];
foreach ($body as $index => $item) {
    $widget = $validatingHydrator->create(Widget::class, is_array($item) ? $item : []);
    foreach ($widget->getValidationResult()?->getErrorMessagesIndexedByPath() ?? [] as $path => $messages) {
        $errors["$index.$path"] = $messages;   // `1.title`, as the other modes report it
    }
    $widgets[] = $widget;
}
```

## A property named like a method of the class

The class implements `DataSetInterface` and `RulesProviderInterface`, so a property `data`, `rules`,
`propertyValue` or `validationResult` cannot have the getter its name suggests — `getData()` is the data
set's. Its getter takes a `Value` suffix instead: `getDataValue()`, `getRulesValue()`.

## Boolean parameters

A query, path, header or cookie parameter arrives as a string, and OpenAPI writes a boolean as
`true` / `false`. The hydrator's cast is `(bool)`, which made `?force=false` TRUE, and `BooleanValue`
takes only `"1"` and `"0"`. Such a property is declared `bool|string`, which the cast leaves alone; the
getter returns the boolean the string names (`true`/`1` and `false`/`0`), and anything else is refused as
`field "force" must be of type boolean.` Read it through `getForce()` — the property itself holds what
was sent.

A list of integers, numbers or booleans in a parameter — `?ids[]=11&ids[]=22` — is the same: nothing
casts the items, so the property holds the strings and the getter hands out `[11, 22]`. The check reads
the items the same way, and one that does not read as its type is refused under its index (`ids.1`).

A query or path list in the form its `style` names arrives as ONE string — `?ids=3` is the default
`form` style's `[3]`, `?ids=1,22` the `explode: false` one — and the hydrator cannot cast a string to
`array`: it skipped the property, so the list read as "not sent" and `?ids=abc` passed. The property
carries `#[ToArrayOfStrings]` after its source attribute, which wraps a lone value of an exploded list
and splits a delimited one on the delimiter the `style` names (`,`, a space, `|`); PHP's own `ids[]=3`
is kept as it came. An item past PHP's int range stays text and is refused, as one that is no number.
An empty value of an exploded list, `?ids=`, is no item (`removeEmpty`), as the runtime reads it; a
delimited list keeps it as one empty item, `['']` — the boundary the [support matrix](README.support-matrix.md)
states. A `#[Validate]` of what the source read runs before the reader: an item that is a list itself,
`?labels[0][]=x`, is refused under its index (`labels.0`) — `ToArrayOfStrings` would make it `''`.

## Divergences from the other modes

- **no 422 for free** — the action reads `getValidationResult()`, as above;
- **`in: header` and `in: cookie` are not bound.** `input-http` ships `#[Body]`, `#[Query]`,
  `#[Request]` and `#[UploadedFiles]` and has no header or cookie attribute at all. Path parameters
  arrive through `#[Request]`, which reads PSR-7 request attributes — where routers put them;
- **an out-of-range enum value is refused with Yii's own `In` message**, not one naming the allowed
  values. The hydrator cannot cast `"nope"` to the generated enum, so it skips the property, and a
  skipped property is indistinguishable from one the payload never carried — for an OPTIONAL property
  the value was simply lost and the request answered as if it had no filter. Every enum property
  therefore carries `#[Validate(new In([...]))]`, a check of the RAW value before the cast: strict in a
  JSON body, lenient for a parameter or a form field, which arrives as text (`?level=1`). A date the
  hydrator cannot parse was lost the same way, and is checked the same way — against the formats
  `#[ToDateTime]` is given, with Yii's "must be a date" message. So is a list, a map or an object sent
  as a scalar in a BODY — `{"ids": "x"}` — with `#[Validate(new Each([]))]` and "must be an array" /
  "must be an object". An item of a list of objects that is none — `["x"]`, a `null` the items do not
  admit — is asked the same by a check that `Each` runs on every raw item: `#[Collection]` drops such an
  item before any rule sees the list. Not for a parameter: a query string writes a one-item list `?ids=1`, which
  arrives as a string and is read as `[1]` (see [Boolean parameters](#boolean-parameters));
- **what the hydrator decides before any check runs stays decided**: a JSON array for a `type: object`
  property, a key `additionalProperties: false` forbids, `null` for a `oneOf` / `anyOf` with a string
  member (cast to `""`) — see the [support matrix](README.support-matrix.md#divergences). For a JSON
  request body the 5.0 recipe in [Judging the body as the client sent it](#judging-the-body-as-the-client-sent-it)
  refuses all three before the hydrator runs; parameters, forms, list and union bodies are not covered —
  the full list is [What each framework decides first](README.support-matrix.md#what-each-framework-decides-first);
- **a raw-check error in a nested object has only the property's own path** unless the application
  wires the recipe in [Raw checks in a nested object](#raw-checks-in-a-nested-object);
- **a map of objects in a PAYLOAD is held as the decoded arrays** — `#[Collection]` would renumber
  the keys; see [A map of objects](#a-map-of-objects) for building them;
- **an empty object inside a free-form value is written `[]`** — a property with no type (`{}` itself
  included), anything below the members of a `type: object` that names none. The hydrator is handed
  the body decoded to arrays, where `{}` and `[]` are the same value, and no schema says which it was.
  Where the schema does say — a map, `anyOf: [{type: object}, {type: string}]`, a list of `anyOf:
  [{type: object}, {type: integer}]` — the empty object is `{}`;
- **`[]` for a `type: object` property is the empty object**, accepted and written `{}` — as both Laravel
  modes take it; runtime refuses it; and **a union of a list and an object held as one `array`** (`anyOf: [{type:
  array}, {type: object}]`) writes `{}` back as `[]` and `{"0": 1}` as `[1]`. Both for the reason above:
  the decoded body no longer says which was sent;
- **a union in a PAYLOAD is held as the decoded array**, not built — a `oneOf`/`anyOf` and an `allOf`
  discriminated base alike. The hydrator casts to the DECLARED type, an interface it cannot instantiate,
  so the property is `Union|array` and the interpreter checks the array — see
  [A union](#a-union-oneof-anyof-and-a-discriminated-allof-base). The interface is still the type for a
  response and for code that constructs a member itself — see the [support matrix](README.support-matrix.md#divergences).

## Testing generated classes without a Yii3 application

A bare `new Hydrator()` cannot create these classes: `#[FromBody]` resolves through a resolver whose
constructor requires a `RequestProviderInterface`, and the default reflection-based resolver factory
refuses anything with required constructor arguments. Supply the resolvers from a container instead —
`tests/Yii3/Yii3Container.php` in this repository is the smallest wiring that works, and it is what
the mode's own tests drive the generated code through.
