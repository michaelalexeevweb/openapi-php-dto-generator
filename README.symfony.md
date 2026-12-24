# Symfony mode

[← back to the main README](README.md) · other modes: [runtime](README.runtime.md) · [laravel](README.laravel.md) · [laravel-data](README.laravel-data.md) · [yii3](README.yii3.md) · [support matrix](README.support-matrix.md) · [performance](README.performance.md)

Generated with `--mode=symfony`. DTOs are plain data classes decorated with **Symfony
Validator / Serializer attributes**. There is no library runtime: `symfony/validator` validates them
and `symfony/serializer` (de)serializes them — or a controller maps them automatically with
`#[MapRequestPayload]` / `#[MapQueryString]`.

**Symfony 7.4.6 or newer, or 8.x** for `symfony/serializer` and `symfony/property-info`. On 7.4.0–7.4.5
a `DateTimeImmutable` constructor argument is handed the raw string and `#[MapRequestPayload]` answers
with other status codes — measured by installing the lowest versions; CI keeps that floor installed.

With a Symfony 8.2 target (`--mode=symfony:8.2`; a `symfony/serializer: ^8.2` in composer.json alone does
not turn it on), a list or map whose item is one discriminated union component beside `string` / `boolean`
members — `items: {oneOf: [$ref Shape, {type: string}]}` — is typed `array<Shape|string>` and the serializer builds the `Circle` /
`Square` items through the discriminator, where an older serializer leaves each item the decoded array. The
verdicts are the same either way; see [Target versions](README.cli.md#target-versions).

Required properties are constructor arguments and stay `readonly`. Optional ones are set by the
serializer through a setter, and that setter records that the payload carried the key — which is
what makes PATCH semantics work (see [below](#presence-tracking-patch--partial-updates)). An
optional list in the query is the exception: it is a constructor argument with a `null` default, for
the reason [the query list section](#a-query-list-binds-in-the-form-its-style-names) gives. Every
property is declared in the class body in schema order, which is the order the serializer writes the
keys in.

```bash
composer openapi:generate-dto -- \
  --file=OpenApiExamples/example-3.0.yaml \
  --directory=generated/test \
  --namespace=Generated\\Test \
  --mode=symfony
```

```php
// generated in symfony mode
final class User
{
    private readonly int $id;

    /**
     * @var ?string The display name Example: John
     */
    #[Assert\Length(min: 2, max: 50)]
    #[Context(normalizationContext: [AbstractObjectNormalizer::SKIP_NULL_VALUES => true])]
    private ?string $name = null;

    #[Ignore]
    private bool $nameProvided = false;

    public function __construct(
        int $id,
    ) {
        $this->id = $id;
    }

    public function getId(): int
    {
        return $this->id;
    }

    public function getName(): ?string
    {
        return $this->name;
    }

    public function setName(string $name): void
    {
        $this->name = $name;
        $this->nameProvided = true;
    }

    #[Ignore]
    public function isNameProvided(): bool
    {
        return $this->nameProvided || $this->name !== null;
    }
}
```

## Building a DTO by hand

A class with an optional field, or a required one with a schema `default`, also
gets `create()`, which takes every field in one expression — required ones as in the constructor,
optional ones by name. It writes what it is passed: `null` for a field the schema lets be null is
`"field": null`, and a left-out argument of such a field is its default — `null`, or the schema
`default` — written the same way. `null` for any other optional field means "not set". Before 3.0 a null
argument always meant "not set"; a response that leaves a key out is built from an array (see [A
response that leaves a key out](#a-response-that-leaves-a-key-out)). A class whose fields are all
required is built with `new`.

A required property with a schema `default` may be left out of `create()`, which fills the default.
The constructor still demands it: that is what the serializer calls, so a request body that omits the
field is refused as before. A query or path parameter is not (5.3.3): its class is built by the serializer
alone, and the default wins, as in every other mode. The generator warns about such a property: `required` and `default`
contradict each other.

```php
$receipt = Receipt::create(id: 7);   // status: 'done' from the schema
```

```php
$user = User::create(id: 1, name: 'John');

$user = new User(id: 1);       // the same, step by step
$user->setName('John');
```

In a Symfony controller the DTO is validated and populated automatically:

```php
public function create(#[MapRequestPayload(acceptFormat: 'json')] User $user): Response { /* ... */ }
```

`acceptFormat: 'json'` for an operation whose body the spec lists as JSON only: without it the resolver
takes a form body and XML as well (the table [below](#what-the-serializer-decides-not-us)).

A required nullable field (including `type: null`) is an untyped constructor argument, its type kept
in the docblock. So an omitted key is refused — `MissingConstructorArgumentsException`, a 422 under
`#[MapRequestPayload]` — and an explicit `null` is accepted, with no serializer context needed. A typed
`?Widget` would not do: the serializer passes null for a missing key of a nullable parameter. A required
object whose class has no required property of its own is untyped too — typed, `null` would be built
into an empty object; one whose class requires a property keeps its type, since `null` cannot build it.
Optional fields remain optional: they are populated through setters.

## OpenAPI → Symfony attribute mapping

| OpenAPI | Symfony attribute |
|---|---|
| `required` (non-nullable) | a non-nullable PHP type; `#[Assert\NotNull]` only where the PHP type still admits null (a multi-type property rendered `mixed`). An untyped property takes null, as in every mode |
| `minLength` / `maxLength` | `#[Assert\Length(min:, max:)]` |
| `minimum` / `maximum` | `#[Assert\Range(min:, max:)]` |
| `exclusiveMinimum` / `exclusiveMaximum` | `#[Assert\GreaterThan]` / `#[Assert\LessThan]` |
| `multipleOf` | `#[Assert\DivisibleBy]` |
| `pattern` | `#[Assert\Regex]` |
| `minItems` / `maxItems`, `minProperties` / `maxProperties` | `#[Assert\Count]` |
| `enum` | generated PHP backed enum when representable; inline Choice for non-nullable string/bool members; callback for numeric, structural and nullable enums |
| `format: url` | read as `format: uri` (no JSON Schema format, but a spec that writes it means one): the callback, in every mode alike since 5.3.5 — `#[Assert\Url]` before, on a property only |
| `""` in a `format: uri` / `url` field | refused, with or without `--wire-validation`, as runtime refuses it: the empty string is no URI. `#[Assert\Url]` let it pass, as it skips every blank value. A client clearing an optional URL sends `null` (a nullable field) or leaves the key out |
| `format: int32` / `uint32` | `#[Assert\Range]` (bounds) |
| `format: date` / `date-time` | `DateTimeImmutable` property and getter; written as the schema says through a `#[Context]` callback (see [dates](#dates-are-formatted-by-the-dto-not-the-normalizer)) |
| `items` / `additionalProperties` with `format: date` / `date-time` | `array<DateTimeImmutable>`; written per item the same way (see [dates](#dates-are-formatted-by-the-dto-not-the-normalizer)) |
| `format: binary` | `UploadedFile` type |
| `items` of an enum or a date; `additionalProperties` of an enum, a date or a DTO | `#[Assert\All([new Assert\Type(X::class)])]` |
| `anyOf` | `#[Assert\AtLeastOneOf([...])]` |
| nested DTO / array of DTOs | `#[Assert\Valid]` (cascade) |
| property name ≠ OpenAPI name | `#[SerializedName('…')]` |
| a use site requires of the class a key it does not declare (`{allOf: [$ref Hood], required: [fin]}`) | a setter on `Hood` with `#[SerializedName('fin')]` keeps the received value for the enclosing class's check; it has no getter, so the key is never written out. Like every aliased name it needs the `MetadataAwareNameConverter`, and an `ObjectNormalizer` (a `PropertyNormalizer` calls no setter). For a class of a `--ref`ed document only its own document's use sites count ([README.cli](README.cli.md), `--ref`) |
| the class's own `if` / `then` / `else`, `not`, `dependentSchemas` or `dependentRequired` reads a key it does not declare (`then: {required: [tone]}`) | the same setter (5.4.0): the class's own check sees the key the body sent. Until 5.4.0 such a `then` refused every body, an `if` on the key never held and `not: {required: [secret]}` passed a body that sent it. Not where such a keyword counts or names every key (`minProperties`, `propertyNames`, …): that check stays unseen, as before |
| the discriminator tag of a member of a `#[DiscriminatorMap]` | written as the member holds it, through a `#[Context]` callback on the tag property (`writeOpenApiTag`, 5.4.0): the serializer itself writes the tag the FIRST map the class takes part in maps it to — `{"kind": "cat"}` read through one union came back `"Kitten"` from another, and a plain `$ref Kitten` property lost its own tag. A tag property that holds nothing — the member built in code without it, or received without it — writes the map's tag, so the member reads back as itself. A member that declares no tag property, or declares it under another PHP name (`pet_type` held as `petType`), has no property to write from: it is written with the first map's tag ([support matrix](README.support-matrix.md#divergences)) |
| a `oneOf` of two discriminated unions that share a member class (`oneOf: [$ref PetOrText, $ref PetOrNum]`, both naming `Hound`) | not supported (5.4.0): an object of the shared class is refused as matching both branches, because the class check reads no tag. Spell one union with both mappings instead, or use `anyOf` |
| an `anyOf` / `oneOf` of a discriminated union COMPONENT and another class (`anyOf: [$ref Pet, $ref Other]`, typed `Pet\|Other`) | not supported (one validation tree in 6.0): the serializer tries the classes in turn and reports the last one's missing property, so a valid tagged member (`{"kind": "Hound", "bark": 2}`) is refused. Write the discriminated union inline in the branch (`anyOf: [{oneOf: [$ref Kitten, $ref Hound], discriminator: …}, $ref Other]`): its members are accepted there, as long as their own schemas tell them apart |
| an `anyOf` of a discriminated union, one of its own classes and another class (`anyOf: [$ref PetOrWord, $ref Kitten, $ref Other]`) | not supported (5.4.0; one validation tree in 6.0): an untagged object only `Other` admits (`{"name": "x"}`) is refused, the serializer reporting a property of `Kitten` missing. Leave the extra `$ref Kitten` out |
| `readOnly` / `writeOnly` | `#[Groups(['read'])]` / `#[Groups(['write'])]` (see [Serialization groups](#serialization-groups-readonly--writeonly)) |

**Keywords without a Symfony attribute equivalent** are compiled into a self-contained
`#[Assert\Callback]` method on the DTO — `validateOpenApiConstraints()`, backed by the
`OPENAPI_VALIDATION_CONSTRAINTS` const. It runs as part of the ordinary
`$validator->validate($dto)` pass (so also under `#[MapRequestPayload]`), needs no library runtime,
and reports through `$context->buildViolation()` like any other constraint. Nested DTOs carry their
own callback and are reached via the `#[Assert\Valid]` cascade.

| OpenAPI | Callback check |
|---|---|
| `required` (inside a subschema) | property presence |
| `const`, `uniqueItems` | callback with JSON equality |
| `properties`, `patternProperties`, `propertyNames` | recursion into matching properties / key names |
| `additionalProperties: false` / schema | extra keys rejected / validated |
| `unevaluatedProperties: false`, `unevaluatedItems: false` | keys / indices not covered above rejected |
| `dependentRequired`, `dependentSchemas` | conditional presence / conditional subschema |
| `not`, `if` / `then` / `else` | negation, conditional branch |
| `prefixItems` (tuples), `items` | positional then rest items |
| `contains`, `minContains`, `maxContains` | match count bounds |
| `oneOf` (+ discriminator mapping), callback-only formats (`uuid`,`email`,`idn-email`,`hostname`,`ipv4`,`ipv6`,`uri`,`iri`,`uri-reference`,`iri-reference`,`uri-template`,`duration`,`time`,`regex`,`json-pointer`,`relative-json-pointer`,`byte`,`idn-hostname`), `contentEncoding` / `contentMediaType` / `contentSchema`, `format: int64` / `uint64` | self-contained callback checks (branch XOR / discriminator-class agreement, format/content assertions, int64/uint64 bounds) |
| a scalar list item or map value: `type` and every keyword beside it | the callback, so an item of the wrong type is one message — `?ids[]=x` is not also asked about `minimum` |
| scalar keywords inside callback subschemas (`type`, `enum`, `minLength`/`maxLength`, `pattern`, `minimum`/`maximum`, `exclusiveMinimum`/`exclusiveMaximum`, `multipleOf`, `minItems`/`maxItems`, `uniqueItems`, `minProperties`/`maxProperties`, `format`) | enforced recursively in `not`/`if`/`then`/`else`/`contains`/`items`/`propertyNames`/`patternProperties`/`dependentSchemas` |

Callback code is emitted only for keywords that actually occur in the schema, recursion is capped
at `OPENAPI_MAX_VALIDATION_DEPTH = 256` — an object nested that deep is refused with one violation — and
the callbacks of one validation add `OPENAPI_MAX_VALIDATION_ERRORS = 100` violations at most. A class whose schema the PHP types already describe
completely — what is left is only `nullable` or an untyped `items` — gets no callback at all.

## Serialization groups (`readOnly` / `writeOnly`)

Runtime mode enforces these keywords itself. Symfony mode has no runtime of its own, so the only
mechanism is serialization groups — **and they only apply when you pass them**:

```php
// response: writeOnly fields (a password, say) are left out
$payload = $serializer->normalize($dto, null, ['groups' => 'read']);

// request: readOnly fields sent by the client are ignored
$dto = $serializer->denormalize($json, OrderRequest::class, null, ['groups' => 'write']);
```

Without a group in the context Symfony filters nothing and a `writeOnly` field **is** serialized
into the response. The generated classes say so in their docblock.

Groups are all-or-nothing per class: as soon as one property of a class carries a group, every
property without one is dropped from the output. That is why a document using either keyword gets
`#[Groups(['read', 'write'])]` on all its ordinary properties, in every generated class — including
nested DTOs that use neither keyword, which would otherwise normalize to `[]` under a filter. A
document that uses neither keyword gets no group attributes at all.

A property declared both `readOnly` and `writeOnly` is a contradiction; it becomes `#[Ignore]`,
which is how runtime mode resolves it too (out of both directions).

A `readOnly` property listed under `required` is **not** a constructor argument. OpenAPI puts that
requirement on the response alone, so a request may omit it — and emitted as required it made the
class undeserializable outright, `MissingConstructorArgumentsException` under every combination of
groups. It is an ordinary optional property instead, filled through its setter, and `isXProvided()`
answers whether the payload carried it (since 2.15.36).

## Serializer wiring the generated DTOs rely on

In Symfony mode the DTO is inert data — the serializer does the work. Two of the pieces below fail
loudly when missing, two fail **silently**, so this is not a "nice to have" list:

| Missing piece | What actually happens |
|---|---|
| a phpdoc type extractor (`PhpStanExtractor` or `PhpDocExtractor`) in the `PropertyInfoExtractor` | the item type of a list lives in the phpdoc only (`list<Tone>`, `array<Line>`), so without one: an enum item stays the string it was and `#[Assert\All([new Assert\Type(Tone::class)])]` refuses it — a **422** on a valid payload; and, **silently**, `array<Line>` items stay plain arrays instead of becoming DTOs, so `#[Assert\Valid]` has nothing to cascade into and nested violations disappear — a payload with 1 nested error validates with 0 violations |
| `DateTimeNormalizer` | **silent.** `"2026-03-10T12:00:00+00:00"` denormalizes to *now* |
| `ClassMetadataFactory` + `MetadataAwareNameConverter` | `#[SerializedName]` is ignored, so any aliased property (`first_name`) throws `MissingConstructorArgumentsException`; `#[Ignore]` is ignored too, so the presence flags leak into the response as `nameProvided` |
| `BackedEnumNormalizer` | an enum property throws `NotNormalizableValueException` ("class … is not instantiable") |

The full framework config (`framework.serializer`) wires the normalizers and the metadata — but **not
necessarily a phpdoc type extractor.** `FrameworkExtension::registerPropertyInfoConfiguration()` registers
`property_info.phpstan_extractor` only when `phpstan/phpdoc-parser` AND `phpdocumentor/type-resolver` are
available, and `property_info.php_doc_extractor` only when `phpdocumentor/reflection-docblock` is — each
checked with `ContainerBuilder::willBeAvailable()`, which answers **no** for a package installed only in
`require-dev` (unless framework-bundle itself is dev-only). With neither, nothing reads the phpdoc — and
PHP has no generics, so the phpdoc is the only place a list's item type exists. So the application needs:

```bash
composer require serializer   # symfony/serializer-pack
```

`symfony/serializer-pack` requires `phpdocumentor/reflection-docblock` and `phpstan/phpdoc-parser` beside the
serializer, and `phpdocumentor/reflection-docblock` brings `phpdocumentor/type-resolver` — so both
extractors are registered. Without the pack, put the packages in **`require`** (not `require-dev`) yourself:

```bash
composer require phpstan/phpdoc-parser phpdocumentor/type-resolver
# or: composer require phpdocumentor/reflection-docblock
```

The `phpstan/phpstan` phar does not count — its classes are prefixed. The
generator warns when the spec has such lists and neither extractor loads in its own process (it usually runs
inside the application, so that is the application's vendor).

Standalone:

```php
$classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());
$serializer = new Serializer(
    [
        new BackedEnumNormalizer(),
        new DateTimeNormalizer(),
        new ObjectNormalizer(
            $classMetadataFactory,
            new MetadataAwareNameConverter($classMetadataFactory),
            null,
            new PropertyInfoExtractor([], [new PhpDocExtractor(), new ReflectionExtractor()]),
        ),
        new ArrayDenormalizer(),
    ],
    [new JsonEncoder()],
);
```

## What the serializer decides, not us

`#[MapRequestPayload]` denormalizes before validation, so some failures never reach a constraint.
Measured against `RequestPayloadValueResolver` with a validator attached:

| Payload problem | Result |
|---|---|
| wrong scalar type, unknown enum member, missing required field | **422**, as a violation: `This value should be of type int.` — the generated constraints never run for that field. A missing field of an enum type, or of an object type whose class requires a property, is named by its class (`… of type App\Dto\WidgetKind.`); a missing required nullable field, and a missing required object whose class has only optional properties, read `of type unknown` (their constructor parameter is untyped — see the `null` rows below) — the text is Symfony's; [rewrite it](#turning-the-serializers-refusals-into-your-own-response) if the class names matter |
| `null` for an optional property the schema does not let be null, `?limit=` in the query | **422** / 404 at the field — the setter takes null only where the schema allows it. An object property is the exception: given null for an object, the serializer would build an empty one, so its setter takes the null and the validation callback refuses it at the field |
| `null` for a required object the schema does not let be null | **422**. A class that requires a property cannot be built from the null: Symfony reports its first required property missing (`frame.width: This value should be of type int.`). A class with only optional properties would be built empty, so its constructor parameter is untyped and the null is refused when assigned: `of type unknown`, at the enclosing object rather than the field |
| a discriminator value outside the mapping, or none at all, at the top of the body | **500** — `NotNormalizableValueException` is thrown while the serializer picks the class, before the resolver collects anything. [Map it yourself](#turning-the-serializers-refusals-into-your-own-response). The same value one level down (`{"payload": {"kind": "oval"}}`) is a 422 at `payload.kind` |
| `format: date` in another spelling (`tomorrow`, `01/02/2025`, a full timestamp) | **422** since 2.15.160 — the property is read with `DateTimeNormalizer::FORMAT_KEY => '!Y-m-d'`. That pattern still lets an impossible date (`2025-13-45`, `2026-02-30`) roll over into another one and takes a one-digit month or day (`2020-1-2`): **accepted**. A `format: date-time` is left to the default, which parses anything `DateTime` does (`yesterday`) |
| `minLength` / `maxLength` / `pattern` / `const` beside `format: date-time` (the property, a list item, a map value) | **accepted** whatever the string — the property holds the `DateTimeImmutable` the serializer built, which no longer tells how the client spelled it (`Z` or `+00:00`, how many fraction digits). The recipe below judges them on the string as sent; without `--wire-validation` the run warns, naming the properties. An `enum` beside `format: date-time` is not among them: the property is a backed enum class of the values as written, so `2024-01-01T00:00:00+00:00` for an `enum: ['2024-01-01T00:00:00Z']` is refused at deserialization, recipe or not; were the property held as a `DateTimeImmutable` anyway, the warning names `enum` with the rest. Beside `format: date` they judge the date as the one string it was read from, `Y-m-d` (until 5.4.0 as a timestamp: `minLength: 11` passed `2024-01-01`, `pattern: 'Z$'` refused a `Z` date-time, and a `const` refused every value, the one it names included) |
| unparsable body | **400** `Request payload contains invalid "json" data.` |
| a form body (`application/x-www-form-urlencoded`) or XML for an operation whose spec lists only JSON | **accepted** by `#[MapRequestPayload]`, which reads form, JSON and XML alike — every form field a string, so whatever refusal follows names a field's value, not the media type. `#[MapRequestPayload(acceptFormat: 'json')]` refuses it: **415** `Unsupported format, expects "json", but "form" given.` [runtime](README.runtime.md) refuses it on its own (400 `The body must be application/json, …`) |
| unknown JSON key | **accepted** — the key is dropped before validation, which is why `additionalProperties: false` / `unevaluatedProperties: false` are near no-ops here; they still fire on a hand-built payload array, and on the request with the 5.0 recipe below |
| unknown JSON key with `ALLOW_EXTRA_ATTRIBUTES => false` | **500** — `ExtraAttributesException` is neither of the two exception types the resolver catches. Map it yourself if you want strict rejection |
| a scalar for a property typed as a generated class; `null` or a scalar for an ITEM of a list or map of such classes | **accepted**, built as an empty object, when the class requires nothing — the property on symfony/serializer before 7.4.23 / 8.1 only (newer releases refuse the scalar), the item on every release. `ObjectNormalizer` casts the value to an array (`(array)null === []`) before any type check runs, so neither the property's constraints nor the nested class's callback can tell it from `{}`. `null` for the property itself is refused (the rows above). [runtime](README.runtime.md), laravel, laravel-data and yii3 refuse all of them |
| a JSON array for a `type: object` property | **accepted**, read as a map keyed `0..n-1`. The denormalizer turns both a JSON object and a JSON array into a PHP array before any constraint runs, and a map with keys `0..n-1` is a legitimate payload — so the two cannot be told apart here. [runtime](README.runtime.md) and [laravel](README.laravel.md) mode refuse it: both still hold the raw body; so does this mode with the 5.0 recipe below |
| `42.0` for a `type: integer` property | **422** — the spec counts it as an integer (JSON Schema 2020-12 §6.1.1) and [runtime](README.runtime.md) / [laravel](README.laravel.md) mode accept it, but the serializer refuses the float before any constraint runs. The one conformance gap this mode cannot close from generated code — the 5.0 recipe below accepts `42.0`, and the serializer still refuses it |
| `2.5` for a `type: integer` property (also for an `int` in a union, `string\|int`, `bool\|int`) | **422**, and a PHP deprecation `Implicit conversion from float 2.5 to int loses precision` reported from the DTO's constructor: collecting its errors, the serializer still passes the refused value to the constructor and relies on a `TypeError` that PHP raises only as a deprecation for a fraction. Under an error handler that throws on deprecations it is a 500. Generated code cannot stop the serializer handing the value over; the 5.0 recipe below refuses the fraction before the serializer runs — `FractionForAnIntegerParityTest` |

The 422 messages for those first three come from Symfony, not from the schema, so they are generic
(an unknown enum member reads `This value should be of type int|string.`). Anything the
denormalizer accepts is then checked by the generated constraints, whose messages do name the
OpenAPI rule.

Since 5.0 most of these rows can be answered before the serializer runs, by the recipe in [Judging the
body as the client sent it](#judging-the-body-as-the-client-sent-it): a wrong scalar type, an unknown enum
member, a missing field, `null` or a scalar for a class, a JSON array for an object, an unknown key a
closed schema forbids and a loose or impossible date are refused there with the validator's sentence and
code. It does not change `42.0` (still refused by the serializer afterwards), a discriminator at the top
of the body (a union interface has no `validateOpenApiBody()`: still the 500 above, map it as below),
nor anything about parameters. The full list, mode by mode:
[What each framework decides first](README.support-matrix.md#what-each-framework-decides-first).

### Turning the serializer's refusals into your own response

Two of the cases above cannot be fixed from a DTO — the text and the exception come from the
serializer — so they belong in the application's exception handling. One `kernel.exception` listener
(or the equivalent branch in an existing error builder) covers both:

```php
<?php

declare(strict_types=1);

namespace App\EventListener;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Serializer\Exception\NotNormalizableValueException;
use Symfony\Component\Validator\Exception\ValidationFailedException;

#[AsEventListener]
final class PayloadErrorListener
{
    public function __invoke(ExceptionEvent $event): void
    {
        $exception = $event->getThrowable();

        // A discriminator at the top of a #[MapRequestPayload] body: unknown value or none at all.
        if ($exception instanceof NotNormalizableValueException) {
            $path = $exception->getPath() ?? '';
            $message = $exception->canUseMessageForUser()
                ? $exception->getMessage()             // The type "oval" is not a valid value.
                : sprintf('"%s" is required.', $path); // the raw text names the interface's class
            $event->setResponse(new JsonResponse(['errors' => [$path => $message]], 422));

            return;
        }

        $failure = $exception instanceof HttpExceptionInterface ? $exception->getPrevious() : null;
        if (!$failure instanceof ValidationFailedException) {
            return;
        }

        $errors = [];
        foreach ($failure->getViolations() as $violation) {
            $type = $violation->getParameters()['{{ type }}'] ?? null;
            $hint = $violation->getParameters()['hint'] ?? '';
            $errors[$violation->getPropertyPath()] = match (true) {
                str_contains($hint, 'misses the') => 'This field is required.', // a required field left out
                $type === 'unknown' || ($type !== null && str_contains($type, '\\')) => 'This value is not valid.', // a class
                default => (string)$violation->getMessage(),
            };
        }
        $event->setResponse(new JsonResponse(['errors' => $errors], 422));
    }
}
```

`canUseMessageForUser()` is Symfony's own flag: it is true for an unknown discriminator value, whose
message names only the value, and false for a missing one, whose message names the class. The
violation's `hint` parameter carries the serializer's message where it is safe to show, e.g.
`Failed to create object because the class misses the "score" property.` for any required field left
out — the listener reads it to tell a missing field from a wrong one. Use whatever status code and
error shape the API documents; 422 is the resolver's default.

To apply the `write` group described above in a controller:

```php
#[MapRequestPayload(serializationContext: ['groups' => 'write'])]
```

## Judging the body as the client sent it

The table above is what `#[MapRequestPayload]` decides on its own, before a generated constraint runs:
an unknown key is dropped, a JSON array is read as an object, a `null` item of a list or map of classes
builds an empty object. Generated
with `--wire-validation` (since 5.3; before, always), every class a JSON body is read into carries the schema that body is judged by, `OPENAPI_WIRE_SCHEMA`,
and a static method that judges a body against it as the client SENT it: `validateOpenApiBody()`, which
comes with the generated `OpenApiWireValidation` trait beside the DTOs (a class, `OpenApiWireValidator`, up to 5.1). It answers what [runtime](README.runtime.md) mode answers —
the same judge, the same sentences — and `[]` when the body is valid:

```php
Pet::validateOpenApiBody('{"name": "Rex", "tag": {"id": "x", "colour": 1}}');
// [
//     ['path' => ['tag', 'id'], 'message' => 'field "tag".id must be of type integer.', 'code' => 'type'],
//     ['path' => ['tag', 'colour'], 'message' => 'field "tag" has additional property "colour" which is not allowed.', 'code' => 'additional_property'],
// ]
```

Run it before the serializer builds anything. One listener covers every `#[MapRequestPayload]` argument
whose class is generated; a body it refuses never reaches the serializer, and one it accepts goes on as
before:

```php
<?php

declare(strict_types=1);

namespace App\EventListener;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\HttpKernel\Event\ControllerEvent;

#[AsEventListener]
final class OpenApiRequestBodyListener
{
    public function __invoke(ControllerEvent $event): void
    {
        $request = $event->getRequest();
        if ($request->getContentTypeFormat() !== 'json') {
            return;
        }
        foreach ($event->getControllerReflector()->getParameters() as $parameter) {
            $type = $parameter->getType();
            if (
                $parameter->getAttributes(MapRequestPayload::class) === []
                || !$type instanceof \ReflectionNamedType
                || !method_exists($type->getName(), 'validateOpenApiBody')
            ) {
                continue;
            }
            $violations = $type->getName()::validateOpenApiBody($request->getContent());
            if ($violations !== []) {
                $event->setController(static fn (): JsonResponse => new JsonResponse(['violations' => $violations], 422));

                return;
            }
        }
    }
}
```

`code` is the failure's kind (`type`, `required`, `additional_property`, … — the
[`--messages-class`](README.cli.md) codes), for an application that words its own messages; `path` is
the keys down to the value at fault, `[]` for the body as a whole. A body that is no JSON at all is left
to the resolver, which answers 400 as before. Only a class that is itself a JSON request body (or a
member of a union that is one) has the method; a nested class, a response, a form body and a parameters
class carry `OPENAPI_WIRE_SCHEMA` alone or nothing, and a list body or a union body is not covered —
the listener skips a parameter whose type has no `validateOpenApiBody()`. What the recipe cannot change is how the serializer then
BUILDS an accepted body: `42.0` for an integer is still refused there, as the row above says.

The serializer's own denormalization messages, collected with `collect_denormalization_errors`, can name
the PHP classes behind a field — `The data must belong to a backed enumeration of type App\Dto\Kind` —
which are the server's vocabulary, not the client's. A body the listener refused never reaches them, and
its failures are the validator's words, which name the field and the allowed values only.

**Wire the listener where a body can be large.** Without it, `#[MapRequestPayload]` hands the body to the
serializer first, and with `collect_denormalization_errors` (which it sets) the serializer keeps one exception,
with its trace, per member it could not build: 4,000 `{}` items missing a constructor argument took 346 MB, and
20,000 exhausted 1 GB, before a constraint ran. That is the serializer's own cost, not the generated code's; the
listener refuses the same body from its text in a few milliseconds, with a hundred failures at most. Give a
list of objects a `maxItems` in the document too: the listener then refuses a longer list by its count, and
without the listener `#[Assert\Count]` runs only after the serializer has built every item — the cap of a hundred
failures reaches neither the serializer's own errors nor the constraints Symfony runs on each item it built.

The listener judges the body as text and needs nothing of the serializer; the constraints that run after it
judge the DTO the serializer built, and need its [wiring](#serializer-wiring-the-generated-dtos-rely-on) —
a phpdoc type extractor above all, without which a list of classes stays a list of plain arrays.

The recipe is driven through the real `HttpKernel` and `RequestPayloadValueResolver` by
`tests/Symfony/SymfonyRequestBodyRecipeTest.php`.

## Presence tracking (PATCH / partial updates)

An optional property is `?T = null`, so its value alone cannot tell "the client omitted this key"
from "the client sent `null`" — the distinction a PATCH endpoint lives on. The generated setter
records it. With `note` an optional property the schema lets be null (`type: [string, "null"]`):

```php
$dto = $serializer->deserialize('{"id":1,"note":null}', User::class, 'json');

$dto->getNote();            // null
$dto->isNoteProvided();     // true  — sent, explicitly as null
$dto->isNameProvided();     // false — never sent
```

A `null` for an optional property the schema does not let be null (`{"name":null}`) is refused by the
serializer at the field: its setter takes no null.

Nothing to register: the flag is part of the DTO, so it works through `#[MapRequestPayload]`, on
nested DTOs and on arrays of DTOs alike. `#[Ignore]` keeps the flags out of the serialized output.

A DTO you build yourself behaves the same way — a field counts as provided once its setter has been
called.

**Any object normalizer.** `ObjectNormalizer` (the default, what `#[MapRequestPayload]` uses) and
`GetSetMethodNormalizer` fill an optional field through its setter. `PropertyNormalizer` writes the
private property by reflection and never calls the setter, so `isXxxProvided()` also answers true once
the property holds something other than its initial value — `null`, or the schema `default`. The flags,
the getters and the generated OpenAPI checks then read the same under all three. One boundary is left
under `PropertyNormalizer` alone: a key it writes with the initial value itself reads as not sent — a
`null` for a field without a default (`{"name":null}`, which `ObjectNormalizer` refuses at the field
since the setter takes no null), or the schema default spelled out. Use `ObjectNormalizer` where that
difference matters.

### Why not the approaches Symfony suggests

Symfony has no notion of "which keys were in the payload" for objects: `#[Assert\Optional]` /
`#[Assert\Required]` only exist inside the `Collection` constraint, i.e. for raw arrays. Two other
routes were measured and rejected:

- **`OBJECT_TO_POPULATE`** (deserialize into the existing object) is Symfony's documented answer for
  PATCH. It cannot work on a `readonly` class — properties may not be written a second time — and it
  fails **silently**: the same instance comes back with its old values and no exception. This is why
  the optional half of these DTOs is not `readonly`;
- **a sentinel default** (`?T = UNSET`) keeps everything `readonly`, but then every `#[Assert\*]`
  meets an enum case instead of `null`: an absent field reports a bogus `This value should be of
  type string.` and normalizes to a leaked enum object.

## Absent optional fields in the response

The generator writes DTOs only. Out of the box an optional field nobody set goes out as the `null` its
getter answers — except an optional property the schema does not let be null, which carries
`SKIP_NULL_VALUES => true` through `#[Context]` and is left out either way (its null can only mean "never
set"). A property the schema lets be null carries `SKIP_NULL_VALUES => false`, so a null that IS set is
kept even under a parent property that skips nulls, or a caller that passes `SKIP_NULL_VALUES => true` for
the whole call. A property with a `default` goes out with it.

To leave every optional field nobody set out of the response, as runtime and laravel-data mode do, copy
this normalizer into the application. It depends on `symfony/serializer` alone and applies to every
generated DTO under the namespace it is given, wherever the DTO sits — the root, a nested object, a list
item, a map value. A field set to `null` is still written as `null`.

```php
<?php

declare(strict_types=1);

namespace App\Serializer;

use ArrayObject;
use ReflectionClass;
use Symfony\Component\Serializer\Normalizer\AbstractNormalizer;
use Symfony\Component\Serializer\Normalizer\NormalizerAwareInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerAwareTrait;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

/**
 * Leaves an optional field nobody set out of a generated DTO's output: the fields whose
 * `isXxxProvided()` answers false are added to `ignored_attributes` (on top of any the caller passed),
 * and the object goes on to the next normalizer — the ObjectNormalizer — which does everything else.
 */
final class OmitUnsetFieldsNormalizer implements NormalizerInterface, NormalizerAwareInterface
{
    use NormalizerAwareTrait;

    /** The caller's own `ignored_attributes`, carried down to the nested objects. */
    private const string CALLER_IGNORED = 'omit_unset_fields_caller_ignored_attributes';

    /** @var array<class-string, array<string, string>> class => property => its `isXxxProvided()` */
    private array $presenceGetters = [];

    /** @var list<object> the objects handed on to the next normalizer, which must not come back here */
    private array $normalizing = [];

    /**
     * @param string $dtoNamespace the namespace the DTOs were generated into, e.g. `App\Dto\`
     */
    public function __construct(private readonly string $dtoNamespace)
    {
    }

    /**
     * @param array<string, mixed> $context
     */
    public function normalize(mixed $data, ?string $format = null, array $context = []): array|string|int|float|bool|ArrayObject|null
    {
        $callerIgnored = $context[self::CALLER_IGNORED] ?? $context[AbstractNormalizer::IGNORED_ATTRIBUTES] ?? [];
        $unset = [];
        foreach ($this->presenceGetters($data::class) as $property => $presenceGetter) {
            if (!$data->{$presenceGetter}()) {
                $unset[] = $property;
            }
        }
        // The attribute cache key an outer object handed down does not know about the fields left out
        // here; without it the next normalizer computes one from this context.
        $context = array_filter($context, static fn(int|string $key): bool => $key !== 'cache_key', ARRAY_FILTER_USE_KEY);
        $context[self::CALLER_IGNORED] = $callerIgnored;
        $context[AbstractNormalizer::IGNORED_ATTRIBUTES] = array_merge(is_array($callerIgnored) ? $callerIgnored : [], $unset);

        $this->normalizing[] = $data;
        try {
            return $this->normalizer->normalize($data, $format, $context);
        } finally {
            array_pop($this->normalizing);
        }
    }

    /**
     * @param array<string, mixed> $context
     */
    public function supportsNormalization(mixed $data, ?string $format = null, array $context = []): bool
    {
        return is_object($data)
            && str_starts_with($data::class, ltrim($this->dtoNamespace, '\\'))
            && $this->presenceGetters($data::class) !== []
            && !in_array($data, $this->normalizing, true);
    }

    /**
     * @return array<class-string|'*', bool>
     */
    public function getSupportedTypes(?string $format): array
    {
        // Not cacheable: the same object is the next normalizer's once it is handed on.
        return ['object' => false];
    }

    /**
     * Every property with a presence getter — `note` and `isNoteProvided()` — which is what an optional
     * property of a generated DTO has.
     *
     * @param class-string $class
     * @return array<string, string>
     */
    private function presenceGetters(string $class): array
    {
        if (!array_key_exists($class, $this->presenceGetters)) {
            $getters = [];
            $reflection = new ReflectionClass($class);
            foreach ($reflection->getProperties() as $property) {
                $getter = 'is' . ucfirst($property->getName()) . 'Provided';
                if ($reflection->hasMethod($getter) && $reflection->getMethod($getter)->isPublic()) {
                    $getters[$property->getName()] = $getter;
                }
            }
            $this->presenceGetters[$class] = $getters;
        }

        return $this->presenceGetters[$class];
    }
}
```

Register it in front of the `ObjectNormalizer`. With `autoconfigure: true` a `NormalizerInterface`
service is tagged as a serializer normalizer already; only the namespace argument is left to say:

```yaml
services:
    App\Serializer\OmitUnsetFieldsNormalizer:
        arguments: { $dtoNamespace: 'App\Dto\' }
```

Standalone (see [the wiring above](#serializer-wiring-the-generated-dtos-rely-on)):

```php
$serializer = new Serializer([new OmitUnsetFieldsNormalizer('App\Dto\\'), new BackedEnumNormalizer(), /* … */], [new JsonEncoder()]);
```

```php
$dto = new User(id: 1);
$serializer->serialize($dto, 'json');   // {"id":1}
$dto->setNote(null);
$serializer->serialize($dto, 'json');   // {"id":1,"note":null}
```

Groups, `#[SerializedName]`, `#[Context]` and the rest work as before, since the `ObjectNormalizer`
still writes the object. An optional property with a schema `default` nobody set is left out too, as in
runtime mode; its getter still answers the default. The recipe is exercised against the real serializer
by `tests/Symfony/SymfonyWireShapeTest.php`.

**Getters never throw.** The getter of an optional property without a default answers its value once it
was set and `null` otherwise (`isNoteProvided() ? value : null`). To tell "never sent" from "sent as
null", ask `isNoteProvided()`:

```php
if ($dto->isNoteProvided()) {
    $entity->setNote($dto->getNote());   // string or null, as sent
}
```

An object with nothing to write is `{}` wherever it sits below another generated object — a property,
a list item, a map value — since 3.0: the property carries `PRESERVE_EMPTY_OBJECTS`, and the context
reaches the object. The ROOT object is the caller's to say, because the serializer reads that flag from
the call alone: an all-optional DTO with nothing set, serialized on its own, is `[]` unless the call
passes `AbstractObjectNormalizer::PRESERVE_EMPTY_OBJECTS => true` — or set it once for the application:

```yaml
framework:
    serializer:
        default_context:
            preserve_empty_objects: true
```

## A response that leaves a key out

Build the DTO from an ARRAY with the serializer's own `denormalize()`: the constructor takes the
required fields, and the setter of each optional key the array carries is called — so what the array
holds is what was set. With the `OmitUnsetFieldsNormalizer` above registered, an absent key is left out
of the response and a key set to `null` is written as `null`:

```php
use Symfony\Component\Serializer\Normalizer\AbstractNormalizer;

$dto = $denormalizer->denormalize(
    ['id' => 1, 'note' => null],
    User::class,
    null,
    [AbstractNormalizer::ALLOW_EXTRA_ATTRIBUTES => false],
);
$serializer->serialize($dto, 'json');   // {"id":1,"note":null} — `name` absent, so not written
```

`ALLOW_EXTRA_ATTRIBUTES => false` makes the array as strict as a request:

- a key the class does not declare — a typo — throws `ExtraAttributesException`;
- a missing required field throws `MissingConstructorArgumentsException`;
- an absent optional key is fine: its setter is simply not called.

The keys are the WIRE names (`#[SerializedName]` applies), and the values the wire form too — an enum as
its value, a date as its string, a nested object as an array.

To set one key on a DTO already built, call its setter: `$dto->setNote(null)` writes `"note": null`.
The recipe is exercised against the real serializer by `tests/Symfony/SymfonyWireShapeTest.php`.

## File uploads (`multipart/form-data`)

A `format: binary` property is an `UploadedFile`, but `#[MapRequestPayload]` reads the form fields
only (`$request->request`), never `$request->files` — a DTO with a file in it cannot be bound that
way. Bind the file with Symfony's own `#[MapUploadedFile]` and build the DTO from it:

```php
public function upload(
    #[MapUploadedFile(constraints: new Assert\File(mimeTypes: ['text/csv']))] UploadedFile $sheet,
): Response {
    $request = WidgetImportRequest::create(sheet: $sheet);
    // ...
}
```

The multipart `encoding` of the document (`contentType: text/csv`) is not applied; the
`Assert\File` constraint on the attribute is where it belongs.

## Query, path, header and cookie parameters

`#[MapQueryString]` binds a DTO from the query string alone, so the generated `…QueryParams` class
holds the `in: query` parameters only. A path parameter reaches the controller as an argument of its
own (with the route's `requirements` for its pattern), or through a DTO of its own — see
[Path parameters as a DTO](#path-parameters-as-a-dto) — and headers and cookies as arguments:

```php
#[Route('/widgets/{widgetId}', requirements: ['widgetId' => '\d+'])]
public function show(int $widgetId, #[MapQueryString] ?WidgetsGetQueryParams $query = null): Response
```

An operation with no query parameters gets no class at all. `--runtime-services-directory` is ignored
in this mode: it copies the runtime mode's services, which these DTOs never use.

A list of numbers or booleans in the query (`?ids[]=1&ids[]=22`) arrives from Symfony as strings:
`#[MapQueryString]` casts a single value to the declared type, not the items of a list. The DTO reads
such a list itself, in its constructor and setter, with `filter_var` — as `#[MapQueryParameter]`
does — so `getIds()` returns `[1, 22]`. An item that does not read as the type (`?ids[]=x`) is kept
as the string and refused by validation at its index, `ids[1]`, never turned into a silent `0`.

A single integer is the exception, and a framework boundary: `#[MapQueryString]` reads
`?perPage=99999999999999999999` into the `int` property with `(int)`, which saturates, and the DTO
receives `PHP_INT_MAX` — a legal value, so nothing after it can tell. The serializer gives the DTO no
way to take the string instead (an `int|string` argument is tried as `int` first), so an integer past
PHP's range is accepted there, and in the path DTO below; the items of a list, which the DTO reads
itself, are refused. Where that matters, bind the parameter with `#[MapQueryParameter]`, which reads
with `FILTER_VALIDATE_INT` and refuses it — see [the support matrix](README.support-matrix.md#divergences).

### A query list binds in the form its `style` names

A list in the query binds from PHP's bracket form, `?ids[]=1&ids[]=22`, and from the form the
parameter's `style` and `explode` give it:

| What the client sends | Spec | Result |
|---|---|---|
| `?ids[]=1&ids[]=22` | not an OpenAPI form, any spec | ✅ `[1, 22]` |
| `?ids=1,22` | `style: form`, `explode: false` | ✅ `[1, 22]` |
| `?ids=1%2022`, `?ids=1\|22` | `spaceDelimited`, `pipeDelimited` | ✅ `[1, 22]` |
| `?ids=1` | `style: form`, `explode: true` — the default | ✅ `[1]` |
| `?ids=` | any `style` | ✅ `[]`: an empty value is no item |
| `?ids=1&ids=22` | `style: form`, `explode: true` — the default | ❌ PHP keeps only the last value: `[22]` |

The serializer reads a setter by the property's type, a list, and refuses a string before the setter
runs; a constructor argument it reads by the argument's own type. So a query list of scalars or enum
cases is a constructor argument of `array|string`, optional ones too, with a `null` default, and the
DTO splits the string on the delimiter the `style` names. `isIdsProvided()` answers as before, and
code that builds the DTO itself still calls `create()` or the setter. An item that does not read as
the type is one violation at its index, `ids[1]`, as in the bracket form.

A repeated key is lost before Symfony builds `$request->query`, so the default `explode: true` binds
one item, or the bracket form. Send the bracket form for more than one (axios and `http_build_query()`
do by default), declare `explode: false`, or use [runtime mode](README.runtime.md), which reads the
raw query string — see `Request binding` in [the support matrix](README.support-matrix.md). A list of
dates or of objects in the query binds from the bracket form only.

A request that already fails on another constructor argument — `?page=x&ids=1,22` against a required
integer `page` — also reports `ids` as "This value should be of type array". The serializer gives up on
the constructor at the first wrong type, builds the object without it and writes the rest by the
property's type, which the string does not fit. The bracket form, or a valid `page`, gives the one error.

### Path parameters as a DTO

A route parameter is checked by its `requirements` and its argument's type: `\d+`, `Uuid $id` or a
backed enum answer 404 for a value that does not fit. That covers a pattern, not `minimum`, `maxLength`
or a `format` the type cannot say. With `--symfony-path-params` the generator also writes
`<Operation>PathParams`, a DTO of the operation's `in: path` parameters with the same constraints a body
property gets.

Symfony has no attribute that binds route parameters to an object, and the generator writes DTOs only,
so the class needs a value resolver of yours. This one reads the route parameters the way
`#[MapQueryString]` reads the query and reports a failure the same way, so the error response is the
one the query and the body already get:

```php
namespace App\Http;

use Attribute;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsTargetedValueResolver;
use Symfony\Component\HttpKernel\Attribute\ValueResolver;
use Symfony\Component\HttpKernel\Controller\ValueResolverInterface;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Serializer\Exception\PartialDenormalizationException;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Component\Validator\Validator\ValidatorInterface;

#[Attribute(Attribute::TARGET_PARAMETER)]
final class MapPathParams extends ValueResolver
{
    public function __construct(public readonly int $validationFailedStatusCode = Response::HTTP_NOT_FOUND)
    {
        parent::__construct(PathParamsValueResolver::class);
    }
}

#[AsTargetedValueResolver]
final readonly class PathParamsValueResolver implements ValueResolverInterface
{
    public function __construct(
        private DenormalizerInterface $denormalizer,
        private ValidatorInterface $validator,
    ) {
    }

    public function resolve(Request $request, ArgumentMetadata $argument): iterable
    {
        $attribute = $argument->getAttributesOfType(MapPathParams::class)[0] ?? null;
        $type = $argument->getType();
        if ($attribute === null || $type === null) {
            return [];
        }

        // Route values are strings, as query values are: 'csv' and filter_bool read them the same way.
        $violations = new ConstraintViolationList();
        try {
            $dto = $this->denormalizer->denormalize(
                $request->attributes->get('_route_params', []),
                $type,
                'csv',
                ['collect_denormalization_errors' => true, 'filter_bool' => true],
            );
        } catch (PartialDenormalizationException $exception) {
            $dto = $exception->getData();
            foreach ($exception->getErrors() as $error) {
                $message = sprintf('This value should be of type %s.', implode('|', $error->getExpectedTypes() ?? []));
                $violations->add(new ConstraintViolation($message, null, [], null, (string)$error->getPath(), null));
            }
        }
        if ($violations->count() === 0) {
            $violations = $this->validator->validate($dto);
        }
        if ($violations->count() > 0) {
            throw new HttpException(
                $attribute->validationFailedStatusCode,
                (string)$violations,
                new ValidationFailedException($dto, $violations),
            );
        }

        return [$dto];
    }
}
```

```php
#[Route('/widgets/{widgetId}')]
public function show(#[MapPathParams] WidgetsGetPathParams $path): Response
```

A list in the path is `style: simple`, comma-joined, and the DTO splits it as a query list's; the
note on a request that already fails elsewhere applies to it as well. A failure answers 404, as
`#[MapQueryString]` and a route requirement do; pass
`validationFailedStatusCode: 400` for another. Without the option no such class is written: nothing in
Symfony would fill it. An inline `enum` on a path parameter is generated either way, as
`<Operation>PathParams<Name>`, for a route argument typed with it.

## Dates are formatted by the DTO, not the normalizer

Symfony's `DateTimeNormalizer` has one fixed pattern per context, which cannot express what OpenAPI
asks for: `format: date` must stay a date, and a `date-time` must keep the sub-second precision the
payload carried. So a date property hands the serializer a formatter of the DTO's own (from the
`OpenApiSymfonyWireFormat` trait generated next to it), through Symfony's `#[Context]` callback — the same rule runtime mode uses — and nothing has to be registered:

```php
#[Context(normalizationContext: [
    AbstractObjectNormalizer::CALLBACKS => ['at' => [self::class, 'formatOpenApiDateTime']],
])]
private readonly DateTimeImmutable $at;
```

```php
$dto->getAt();                       // DateTimeImmutable
$serializer->serialize($dto, 'json'); // {"at":"2026-03-10T12:00:00.123456+03:00","on":"2026-03-10"}
```

A CONTAINER of dates is written item by item, and a map keeps its keys:

```php
/** @return array<string, DateTimeImmutable> */ $dto->getDatesByDay();  // ["mon" => DateTimeImmutable]
// on the wire: {"datesByDay":{"mon":"2026-03-09"}}
```

Where the items are really dates and where they are strings differs by mode — see
[Temporal container items](README.support-matrix.md#temporal-container-items) in the support matrix.

## An empty map serializes as `{}`

A property declared `type: object` with `additionalProperties` becomes a PHP `array`, and PHP cannot
tell an empty map from an empty list — the serializer wrote an empty one as `[]` where the schema says
an object. The property's `#[Context]` now carries a callback of the DTO's own (`writeOpenApiObjects()`, from
`OpenApiSymfonyWireFormat`, reading the class's `OPENAPI_WIRE_SHAPES`)
and `PRESERVE_EMPTY_OBJECTS`: an empty map is handed back as an empty `ArrayObject`, which the
serializer keeps and the JSON encoder writes as `{}` — on its own, inside a nested object, as the value
of a map and as the item of a list. Nothing for the caller to pass:

```json
{"tags": {"a": 1}}   // identical in runtime and symfony mode
{"tags": {}}         // identical too: {} in both
```

A map with keys stays the PHP array it is (the JSON is the same), so `normalize()` gives an array for it
and an empty `ArrayObject` for an empty one. Three differences from runtime mode remain: a map whose keys
are `"0"`, `"1"`, … is a PHP list and encodes as one (runtime keeps the object); an empty generated
object at the ROOT still leaves as `[]` unless the call passes `PRESERVE_EMPTY_OBJECTS` (above), below
another generated object it is `{}`; and an empty object inside a FREE-FORM value — a property with no
type (`{}` itself included), anything below the members of a `type: object` that names none — is
written `[]`. The serializer hands the class the body decoded to arrays, where `{}` and `[]` are the same
value, and with no schema there to say which it was the class cannot put it back. Where the schema does
say — a map, `anyOf: [{type: object}, {type: string}]`, a list of `anyOf: [{type: object}, {type:
integer}]` — the empty object is `{}`. `[]` sent for a `type: object` property is taken as the empty object
`{}`, as both Laravel modes take it (runtime refuses it). For the same reason a union of a list and an
object held as one `array` (`anyOf: [{type: array}, {type: object}]`) writes `{}` back as `[]` and
`{"0": 1}` as `[1]`. Telling them apart needs the raw body, which the serializer never hands the class.

## A body that is a union without a discriminator

A request body that IS an undiscriminated union of classes — `$ref: Shape`, `Shape: {oneOf: [$ref Circle,
$ref Square]}`, or the same `oneOf` / `anyOf` written inline in the body — is an interface, and the
serializer cannot build an interface without a `#[DiscriminatorMap]`: `#[MapRequestPayload] Shape`
throws `NotNormalizableValueException` ("Could not denormalize object of type …Shape, no supporting
normalizer found"), which `RequestPayloadValueResolver` does not catch — EVERY payload is a 500, valid
ones included. The generator warns about such a body.

The interface names its members, in document order, under the union's keyword:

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
```

so the application tries them itself — each through the serializer and the validator, exactly one
accepting for `oneOf`, the first that does for `anyOf`:

```php
public function create(Request $request, SerializerInterface $serializer, ValidatorInterface $validator): Response
{
    $keyword = array_key_first(Shape::OPENAPI_UNION_MEMBERS);
    $matches = [];
    foreach (Shape::OPENAPI_UNION_MEMBERS[$keyword] as $member) {
        try {
            $shape = $serializer->deserialize($request->getContent(), $member, 'json', [
                DenormalizerInterface::COLLECT_DENORMALIZATION_ERRORS => true,
            ]);
        } catch (PartialDenormalizationException | NotNormalizableValueException) {
            continue;
        }
        if (count($validator->validate($shape)) === 0) {
            $matches[] = $shape;
            if ($keyword === 'anyOf') {
                break;
            }
        }
    }
    if (count($matches) !== 1) {
        // 422: no member, or more than one member of the oneOf, accepts the body
    }
    $shape = $matches[0];
    // …
}
```

The serializer keeps only the keys a member declares, so `{"radius": 1, "side": 2}` is accepted by both
members, and a `oneOf` refuses it, as the document does for open objects. A member of two such unions redeclares the constant,
which it would otherwise inherit from both interfaces — a fatal error at load. A union with a member
that is not a plain class (a discriminated union, a nested union, `{type: "null"}`) has no member list
and gets a generator warning instead; add a `discriminator` and the union becomes the interface with
`#[DiscriminatorMap]` above. A union of a class and a VALUE (`oneOf: [$ref Circle, {type: string}]`)
has no class at all — the generator warns about that body too.

## An inline union without a discriminator

A property typed by an UNDISCRIMINATED union of classes (`pet: {oneOf: [$ref Zebra, $ref Ant]}`) is
declared `Zebra|Ant`. The serializer tries the classes in the order PropertyInfo reports them — sorted by
class NAME — and under `#[MapRequestPayload]` it collects the first class's missing properties rather than
trying the next: `{"pet": {"stripe": 1}}` is refused for `Ant`'s missing `leg`, though `Zebra` takes it.

The generator writes DTOs only, so the fix is a denormalizer of the application. Copy this one: it builds
each member strictly and validates it, and a member that fails is reported as "not this type", which makes
the serializer go on to the next class of the union.

```php
<?php

declare(strict_types=1);

namespace App\Serializer;

use Symfony\Component\Serializer\Exception\ExceptionInterface;
use Symfony\Component\Serializer\Exception\NotNormalizableValueException;
use Symfony\Component\Serializer\Normalizer\DenormalizerAwareInterface;
use Symfony\Component\Serializer\Normalizer\DenormalizerAwareTrait;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Lets the serializer move on to the next member of an undiscriminated union of generated classes
 * (`Zebra|Ant`) when the payload does not fit the member it is trying. The member is built strictly —
 * no collected errors — and validated; a member that fails either way is reported as "not this type",
 * which is what makes the ObjectNormalizer try the next class of the union.
 */
final class UnionMemberDenormalizer implements DenormalizerInterface, DenormalizerAwareInterface
{
    use DenormalizerAwareTrait;

    /** The member being tried, so its own build goes on to the next denormalizer. */
    private const string TRYING = 'union_member_denormalizer_trying';

    /**
     * @param list<class-string> $memberClasses the classes of the unions to read this way
     */
    public function __construct(
        private readonly ValidatorInterface $validator,
        private readonly array $memberClasses,
    ) {
    }

    /**
     * @param array<string, mixed> $context
     */
    public function denormalize(mixed $data, string $type, ?string $format = null, array $context = []): mixed
    {
        // Strict: an error is thrown, not collected — and not into the caller's list, which a member
        // that does not fit would otherwise fill for a payload the next member takes.
        $strict = array_diff_key($context, [
            DenormalizerInterface::COLLECT_DENORMALIZATION_ERRORS => true,
            'not_normalizable_value_exceptions' => true,
        ]);
        $strict[self::TRYING] = $type;
        try {
            $member = $this->denormalizer->denormalize($data, $type, $format, $strict);
        } catch (ExceptionInterface $notThisOne) {
            throw $this->notThisMember($data, $type, $context, $notThisOne->getMessage());
        }
        $violations = $this->validator->validate($member);
        if (count($violations) > 0) {
            throw $this->notThisMember($data, $type, $context, (string)$violations);
        }

        return $member;
    }

    /**
     * @param array<string, mixed> $context
     */
    public function supportsDenormalization(mixed $data, string $type, ?string $format = null, array $context = []): bool
    {
        return is_array($data)
            && in_array($type, $this->memberClasses, true)
            && ($context[self::TRYING] ?? null) !== $type;
    }

    /**
     * @return array<class-string, bool>
     */
    public function getSupportedTypes(?string $format): array
    {
        return array_fill_keys($this->memberClasses, false);
    }

    /**
     * @param array<string, mixed> $context
     */
    private function notThisMember(mixed $data, string $type, array $context, string $why): NotNormalizableValueException
    {
        return NotNormalizableValueException::createForUnexpectedDataType(
            message: sprintf('The value is not a %s: %s', $type, $why),
            data: $data,
            expectedTypes: [$type],
            path: is_string($context['deserialization_path'] ?? null) ? $context['deserialization_path'] : null,
            useMessageForUser: false,
        );
    }
}
```

Register it in front of the `ObjectNormalizer`, naming the member classes of the unions to read this way:

```yaml
services:
    App\Serializer\UnionMemberDenormalizer:
        arguments: { $memberClasses: ['App\Dto\Zebra', 'App\Dto\Ant'] }
```

The classes are still tried in name order, so for a `oneOf` a payload both members take is built as the
first; the `#[Assert\Callback]` on the owning DTO refuses it then, as it refuses one that matches none.
The recipe is driven through the real serializer by `tests/Symfony/SymfonyInlineUnionRecipeTest.php`.

## What runtime mode does that this mode does not

| | |
|---|---|
| **Immutability** | only required properties are `readonly`; the optional ones have setters, which is what makes presence tracking possible. Runtime-mode DTOs are immutable throughout |
| **Parameter binding** | `matrix`, `label`, `deepObject`, `allowReserved` and multipart Encoding parts are not applied — Symfony parses the query string and the body its own way, before any DTO exists. What survives: a query list's `style` and `explode` (and a path list's, with `--symfony-path-params`) — see [above](#a-query-list-binds-in-the-form-its-style-names), a repeated key aside — and `allowEmptyValue: false`, as `#[Assert\NotBlank(allowNull: true)]` |
| **readOnly / writeOnly** | advisory unless you pass serialization groups (above); runtime enforces them itself |
| **`additionalProperties: false`** | near a no-op through the serializer, which drops unknown keys before validation |
| **A whole `type: number`** | serializes as `30000.0`, not `30000` — the serializer's `JsonEncode` defaults to `JSON_PRESERVE_ZERO_FRACTION`. Both are the same JSON number; a client or a snapshot comparing text sees a difference. It is an encoder option, out of a DTO's reach: pass `[JsonEncode::OPTIONS => 0]` (plus whatever flags you use) to `serialize()` to match runtime mode |
| **`(string)$dto`, `toJson()`, `jsonSerialize()`** | not generated — the Symfony serializer is the way out. Code that leaned on them breaks loudly, but some only implicitly: `array_unique()` over DTOs compares them as strings, which is a fatal error without `__toString()`. Compare by the fields that make two items the same instead |

One more asymmetry, in this mode's favour: a polymorphic schema becomes an interface with
`#[DiscriminatorMap]`, so the serializer picks the concrete class natively. That holds for both ways
of writing it — a `oneOf` with a discriminator, and an object base whose variants `allOf` it. In the
second case the base's own properties become getters of the interface, so an argument typed with
the base takes the body as it is:

```php
public function show(#[MapRequestPayload] ShapeRequest $request): Response
{
    // $request is a CircleShapeRequest or a SquareShapeRequest, picked by its discriminator
}
```

A discriminated `oneOf` / `anyOf` of `$ref`s written INLINE on a property gets the same treatment —
a component's property, or one of an inline object at any depth: a nested object, a `oneOf` / `anyOf`
branch, a list item, a map value. It becomes an interface of its own, named after the schema and the
path (`Probe.shape` → `ProbeShape`, `Probe.pens[].shape` → `ProbePensItemsShape`), and the property is
typed by it. Nullable — `null` beside the members, `nullable: true`, or the union wrapped in
`oneOf: [{…}, {type: null}]` — the property takes `?ProbeShape`. Typed `Circle|Oval` instead, the serializer would build
the first member every time under `#[MapRequestPayload]`, which collects that member's failures rather
than trying the next one.

An UNDISCRIMINATED inline union of classes (`anyOf: [$ref Olive, $ref Teal]`, or an inline object beside a
`$ref`) has nothing to map, so it stays typed `Olive|Teal` and is checked by
`#[Assert\AtLeastOneOf([new Assert\Type(Olive::class), new Assert\Type(Teal::class)])]` with
`#[Assert\Valid]`. The serializer tries the member classes in the order PropertyInfo reports them —
sorted by class NAME, not as declared: `ProbeFox|Green` is tried as `Green` first, and an inline member's
generated name (`ProbeFox`) takes part. Under `#[MapRequestPayload]` it collects the first class's missing
properties rather than trying the next, so an object only a member whose class name does not sort first
accepts is refused (`oneOf: [$ref Zebra, $ref Ant]` refuses `{"stripe": 1}` for `Ant`'s missing `leg`) unless
the application registers [the denormalizer recipe](#an-inline-union-without-a-discriminator), and a value
the first class also builds is held as that class — see the [support matrix](README.support-matrix.md#divergences). Add a `discriminator` and the union becomes the
interface above.

A discriminated union with a VALUE member beside its classes (`oneOf: [$ref Kitten, $ref Hound, {type:
string}]`, a `null` or a list member among them or not) is split in two (5.4.0): its classes become an
interface of their own with `#[DiscriminatorMap]`, named after the path like the one above (`Probe.pet` →
`ProbePet`), and the property is a union of that interface and the values — typed `ProbePet|string`. The tag
picks the class: `{"kind": "Kitten", "meow": 1}` is built as a `Kitten`. Until 5.4.0 it was typed
`Hound|Kitten|string`, and the serializer built the first class in name order that took the object — a
`Hound` tagged `Kitten`, `meow` lost. A tag no class answers to is refused at the property (`must be one of
"ProbePet", "string"`). A union COMPONENT of that shape (`pet: $ref PetOrText`, `PetOrText: {oneOf: [$ref
Kitten, $ref Hound, {type: string}], discriminator: …}`) is split the same way: its classes become
`PetOrTextMembers`, and the property, a list item or a map value that references it is typed
`PetOrTextMembers|string` (5.4.0; a Kitten was refused until then). A `mapping` may name one class by two tags
(`dog` and `puppy` both `Hound`, 5.4.0 — until then a warning and a refused body here, and a stopped run for a
union of classes alone): the member writes back the tag it holds.

An undiscriminated union COMPONENT of classes (`shade: {$ref: Shade}`, `Shade: {anyOf: [$ref Zebra, $ref
Ant]}`) is an interface the serializer cannot build, so the property — or the list item, or the map
value — holds the decoded object instead: `array<string, mixed>|Shade`, `array<array<string, mixed>|Shade>`.
The callback checks that object against the members, `anyOf` at least one, `oneOf` exactly one; a DTO
built by hand may still put a member there. A union with a member that is not an object is held as
`mixed`.

An inline union the serializer cannot read member by member holds the decoded value too, its classes
dropped from the type and its members checked by the callback: an `array` member beside two or more classes
(`anyOf: [{…object…}, {type: array}, {…object…}]` is `array`, where a list became an empty first class), an
`array` member beside one class that requires a key (`oneOf: [{required: [kind], …}, {type: array}]` is
`array`, where every list was refused for the missing `kind`), and a member that is itself a discriminated
union (`oneOf: [{oneOf: [$ref Circle, $ref Square], discriminator: …}, {type: string}]` is `string|array`,
where an object of the second class was refused). Beside one class that requires nothing the type keeps
the class (`Lime|array`), read with extra attributes refused.

An `anyOf` branch that is purely `{type: null}` causes the whole `#[Assert\AtLeastOneOf]` to be
dropped (the field stays nullable).

The schema semantics every mode shares (list vs object, branch order in `oneOf`/`anyOf`,
`unevaluated*`, `content*`, `$defs`, extended formats) are in
[Validation Notes](README.validation.md).

> Requires `symfony/validator`, `symfony/serializer` and `symfony/property-info` in the consuming
> project — see the version floor at the top.
