# laravel-data mode

[← back to the main README](README.md) · [support matrix](README.support-matrix.md) · other mode guides: [runtime](README.runtime.md) · [symfony](README.symfony.md) · [laravel](README.laravel.md) · [yii3](README.yii3.md) · [performance](README.performance.md)

```bash
vendor/bin/console openapi:generate-dto \
    --file=openapi.yaml \
    --directory=app/Data \
    --namespace='App\Data' \
    --mode=laravel-data
```

One [`spatie/laravel-data`](https://github.com/spatie/laravel-data) class per schema, instead of the
FormRequest + DTO pair the [first-party Laravel mode](README.laravel.md) emits. It writes those classes
only — nothing else.

```php
public function store(Request $request): JsonResponse
{
    $dto = UserPostRequestData::from($request);   // validates AND hydrates, or throws a 422

    return response()->json($dto->toArray());
}
```

**Of the two Laravel modes, this is the one whose output needs a third-party package.** That is why it is opt-in and why
`--mode=laravel` remains the default Laravel target: `FormRequest` and the validator ship with the
framework, so first-party output runs with nothing installed. Reach for this mode when your application
already uses laravel-data and you want generated classes to look like the ones you write by hand.

```bash
composer require spatie/laravel-data:^4.23
```

**spatie/laravel-data 4.23 or newer**, on Laravel 11.1 or newer — the floor CI installs and the version
`--mode=laravel-data` targets by default (see [Target versions](README.cli.md#target-versions)).
A property named by an integer (`'7'`) works on Laravel 11 too since 5.0; the laravel mode still needs
Laravel 12 for it, as [README.laravel](README.laravel.md) explains.


## What the generated class looks like

```php
final class UserPostRequestData extends Data
{
    public function __construct(
        #[MapName('first_name')]
        public readonly string $firstName,
        public readonly string|Optional $nickname = new Optional(),
        public readonly string|null|Optional $middleName = new Optional(),
        #[MapName('born_on')]
        #[WithCast(DateTimeInterfaceCast::class, format: ['!Y-m-d', 'Y-m-d'])]
        #[WithTransformer(DateTimeInterfaceTransformer::class, format: 'Y-m-d')]
        public readonly DateTimeImmutable|Optional $bornOn = new Optional(),
        #[WithoutValidation]
        #[DataCollectionOf(Address::class)]
        public readonly array|Optional $addresses = new Optional(),
    ) {
    }

    public static function rules(): array { /* one judge on the first key, `sometimes` on the rest */ }

    public static function withValidator(Validator $validator): void { /* runs the judge with the raw body */ }
}
```

Four things in there are decisions rather than style, and each is measured in
`tests/LaravelData/LaravelDataSemanticsTest` rather than taken from the documentation.

### `Optional` and `null` are separate facts

An optional property is `string|Optional`. A nullable one is `string|null`. One that is both is
`string|null|Optional`, and the three states stay apart:

| body | property | `toArray()` |
|---|---|---|
| key absent | an `Optional` instance | key omitted |
| `{"nickname": null}` | `null` | `"nickname": null` |
| `{"nickname": "nick"}` | `'nick'` | `"nickname": "nick"` |

```php
if (! $dto->nickname instanceof Optional) {
    $user->nickname = $dto->nickname;   // the client sent the key, null included
}
```

This is the mode's main attraction. Everywhere else, "absent" needs some inhabitable value and `null` is
the only candidate, so an optional property has to be declared nullable in PHP. Here absence has its own
type, so the property's type follows the document alone. The verdict does too: the judge reads the
class's wire schema (below), so an explicit `null` is refused for an optional property the schema does
not let be null, while the key may still be missing — its rule is `sometimes`, which only carries the key.

A free-form property (no `type`) is plain `mixed`, which cannot take part in a union type — but it takes
an `Optional` instance as it is. Since 2.15.168 an absent one IS `Optional`, as for every typed optional
property, and `toArray()` leaves the key out: laravel-data fills a missing `mixed` key with `null`, so the
class's `pipeline()` puts `Optional` back before the constructor runs. Before, an unsent key went out as
`"x": null`.

An optional argument defaults to `new Optional()`, so code that builds a DTO — a response — passes only
what it has: `new UserResponse(firstName: 'Ada')` leaves the rest absent, exactly as a payload without
those keys does. Before 2.15.93 every optional argument had to be spelled out.

A property with a schema `default` is the exception: its argument defaults to that value
(`int $limit = 25`), and laravel-data takes it for an absent key, so the property holds the default
rather than `Optional` — what the other modes' getters answer. Its type has no `Optional`, and
`toArray()` writes it. A property both `required` and with a `default` is the same: the key may be left
out (`sometimes`), as in runtime, Symfony and Laravel mode. Before 2.15.94 the default was ignored, and
a `required` one demanded the key.

Whether such a key was SENT is `is<Name>Provided()` (since 2.15.168), as in Laravel and yii3 mode:

```php
$dto = Filter::from(['status' => 'unassigned']);
$dto->status;               // Status::Unassigned
$dto->isStatusProvided();   // true — `Filter::from([])` holds the same default and answers false
```

The class's `pipeline()` hands the constructor the names the payload left out, in a trailing
`?array $openApiAbsentDefaults = null` parameter that code building the class never passes; an instance
built in code has every such property provided.

A `readOnly` property listed under `required` is `Optional` too, for the same reason: OpenAPI puts that
requirement on the response alone, so a request may omit it: the judge does not ask a request for a
`readOnly` key. Until 2.15.36 it was emitted as plainly required, and the request had to send a field the
client does not own.

### A response that leaves a key out

Build it from an ARRAY with laravel-data's own `from()`: a key the array leaves out is `Optional` and
stays out of `toArray()`, a key set to `null` is written as `null` — the same three states as a request.

```php
UserResponse::from(['id' => 1, 'nickname' => null])->toArray();   // ['id' => 1, 'nickname' => null]
UserResponse::from(['id' => 1])->toArray();                       // ['id' => 1]
```

The constructor writes what it is passed in the same way (`new UserResponse(id: 1, nickname: null)`), as
`create()` does in the other framework modes; this mode has no `create()` and needs none.

### No `#[MergeValidationRules]`

The emitted `rules()` names every property, so laravel-data's own rule inferrers have nothing to add.
Since 5.0 it holds one judge — the body against the class's wire schema, the same interpreter and
sentences as Laravel mode ([One judge in the rules](README.laravel.md#one-judge-in-the-rules)) — on its
first key and `sometimes` on every other one:

```php
return [
    'name' => [self::openApiWireJudgeRule('name')],
    'nickname' => ['sometimes'],
];
```

A class with no property holds it under `self::openApiWireJudgeKey()`, as in Laravel mode.

With the attribute, laravel-data's inferred rules (`required`, `string`, a `nullable` the schema never
asked for) would be merged in beside it and decide on their own, in Laravel's words. The default
behaviour, where `rules()` wins outright for every property it mentions, is what "one judge" means.

### `#[WithoutValidation]` on nested properties

Overriding `rules()` stops laravel-data's inferrers from guessing rules for a property, but it does not
stop it from treating a nested `Data` object or collection as one: it injects a `Closure` on `tags.*` that
resolves the nested class's rules all over again. One missing nested key then produced TWO messages for
one mistake:

```
{"tags.0.id": ["validation.present"]}       ← laravel-data's injected nested resolution
{"tags":      ["tags[0].id is required"]}   ← the emitted interpreter (4.x wording)
```

A verdict comparison cannot see that — both layers correctly reject the payload, just twice over. So a
nested-`Data` property carries `#[WithoutValidation]`, the package's own escape hatch, which removes ONLY
the injected resolution: the paths this generator emits are applied afterwards as overwritten rules, so
the verdict is unchanged. `InterpreterMessageParityTest::testOneViolationIsReportedOnceInEveryMode` holds
every mode to one message per mistake.

The exception is a discriminated-union base. There the nested walk is also what adds
`EnsurePropertyMorphable`, which is why an unmapped discriminator value comes back as a 422 rather than
dying in the morph resolver — so that one property keeps laravel-data's own resolution.

### `withValidator()` is the same interpreter as Laravel mode

Since 5.0 the emitted interpreter judges the whole body, not only what Laravel's rule vocabulary cannot
express, producing the same sentences as every other mode. `tests/Parity/InterpreterMessageParityTest`
holds every mode to one wording. What it judges is the validator's data — the body with the query keys it
lacks merged in, after `TrimStrings` and `ConvertEmptyStringsToNull`, as `from($request)` builds it — with
the JSON shapes read off the raw body, as below; a property sent under its PHP name, which laravel-data
also maps, is judged too.

Two consequences of laravel-data's hook signature:

- it runs on the **root** object only, so every nested check is flattened to a path from the root;
- it receives the validator alone, with no raw body. `type: object` versus `type: array` is a property of
  the wire shape that PHP loses (`{"0":1,"1":2}` and `[1,2]` decode to the same value), so that one check
  reads the request:

  ```php
  $container = Container::getInstance();
  $raw = $container->bound('request') ? $container->make('request')->getContent() : null;
  ```

  The body is used only when it IS the data being validated — every key of it in the validator's data,
  unchanged, and every other key of the data a query or route parameter, as `from($request)` gives it.
  `validate($array)` on a response or `validateAndCreate()` on one item of a list runs while a request is
  bound, and before 2.15.103 that request's body was checked in their place. Until 2.15.168 only the first
  half was asked, so an empty request body `{}`, or one whose keys the response echoed, was taken for the
  response's own: its nested objects were then judged as JSON arrays (`logs.0.author expects object, got
  array`, `does not match any oneOf branch (expected object or null, got object)`). Without a request, or
  with a different body, that single check is skipped and everything else still runs.

A message is keyed by the field it is about, as in Laravel mode: a wrong `value` deep in a union lands on
`edge.value`, a list item on `levels.0`, and reads as the validator's sentence (`field "levels"[0] must be
of type integer.`). Until 4.x a claim a Laravel rule also makes — a missing key, a wrong type, a value
outside an enum — was reported as that rule (`validation.present`); 5.0 writes no such rule for a
component, so `validation.*` translations do not apply there — `--messages-class` words the sentences
your way. Before 2.15.100 every interpreter message here was keyed by the top-level property.

### Discriminated unions are an abstract base, not an interface

This is the one place the emitted class *shape* differs between modes. laravel-data cannot hydrate an
interface, and it has its own mechanism:

```php
abstract class Shape extends Data implements PropertyMorphableData
{
    public function __construct(
        #[PropertyForMorph]
        public readonly string $kind,
    ) {
    }

    public static function morph(array $properties): ?string
    {
        return match ($properties['kind'] ?? null) {
            'circle' => Circle::class,
            'square' => Square::class,
            default => null,
        };
    }
}

final class Circle extends Shape
{
    public function __construct(string $kind, public readonly int $r)
    {
        parent::__construct($kind);
    }
}
```

A member takes the discriminator as a plain constructor parameter and forwards it: redeclaring an
inherited readonly property is a fatal, not a test failure. An unmapped discriminator value leaves the
class unresolved and comes back as a 422, not an exception you have to translate.

At the ROOT of a payload laravel-data picks the member before it validates anything, so an unknown or
missing discriminator there was `CannotCreateAbstractClass` — a 500 — and no `rules()` on the base could
run first. The base overrides `from()` and `validateAndCreate()` to check the discriminator with the
framework's validator (`required`, `in:` the mapped values) and then hands over to laravel-data: a 422
on `kind`, `The selected kind is invalid.` Before 2.15.96 only the nested case was a 422.

Below the root — a property, a list item, an `allOf` wrapper — an object without the tag is refused at
the tag (`owl.kind`) as well, even where no member requires it: the tag picks the class to build, and
until 2.15.164 such an object passed validation when exactly one member took it and then died as
`CannotCreateAbstractClass`. A member whose tag is untyped (`kind: {}`) and not required takes the
base's `…|Optional` type and its `new Optional()` default.

A member cannot belong to more than one discriminated-union morph base: PHP permits only one parent
class. Such a schema now fails generation with the member and both bases named, before existing
output is replaced. Give each union its own member schema instead of sharing one across morph bases.

The allOf pattern — a base with the discriminator whose variants `allOf` it — gets the same shape: the
base is the abstract morph base, each variant extends it. Before 2.15.93 the base stayed a plain class
its variants did not extend, so a property typed with it lost every field a variant adds. A
discriminator the base declares as an enum is that enum on the base too, and `morph()` reads its value.

Here the base declares every property its own schema declares, not the discriminator alone, so code
typed with the base reads them — `$event->uuid` on the abstract class. Each variant redeclares them, in
the schema's order, and assigns them in its own constructor; that is also what keeps `toArray()` in the
schema's order, since PHP lists a class's own properties before the inherited ones:

```php
abstract class Event extends Data implements PropertyMorphableData
{
    public readonly string $uuid;

    #[PropertyForMorph]
    public readonly EventKind $kind;

    // morph(), from(), validateAndCreate() as above
}

final class Tapped extends Event
{
    public function __construct(
        public readonly string $uuid,
        public readonly EventKind $kind,
        public readonly int $count,
    ) {
    }
}
```

PHP accepts the redeclaration only with the SAME type, so a base property some variant types
differently stays that variant's alone (and a discriminator typed differently keeps the layout above).
Before 2.15.99 the base declared only the discriminator, and every variant wrote it last. Where the
base still declares the discriminator alone, the variant's `transform()` puts the keys back in schema
order since 2.15.169.

A `propertyName` that is not a PHP identifier — `pet_type` — gets a `#[MapName('pet_type')]` on the base
alongside `#[PropertyForMorph]`. The morph runs before there is an object, and laravel-data looks the
value up by the property name and by its input-mapped name, so both spellings have to be there.


### A body that is a union without a discriminator

A request body that IS a union of classes with no discriminator — a `$ref` to
`Shape: {oneOf: [$ref Circle, $ref Square]}`, or the same `oneOf` / `anyOf` written inline in the
request body, generated as the interface `<Path><Method>Request` — stays the interface the other modes
emit: there is no tag for `morph()` to switch on, and laravel-data cannot build an interface. The
interface names its members in document order under the union's keyword:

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

The generator writes DTOs only (since 3.0), so the entry point is a class of the application. Copy this
one; it serves every such union:

```php
<?php

declare(strict_types=1);

namespace App\Data;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Builds a payload that is a generated union interface as the member it matches: every member is built
 * and validated as its own `Data`; `oneOf` keeps the ONE member the payload passes, `anyOf` the first in
 * document order. Anything else is a `ValidationException` under `payload`.
 */
final class UnionData
{
    /**
     * @template T of object
     * @param class-string<T> $union an interface with `OPENAPI_UNION_MEMBERS`
     * @return T
     * @throws ValidationException
     */
    public static function from(string $union, Request $request): object
    {
        return self::resolve($union, static fn(string $member): object => $member::from($request));
    }

    /**
     * A plain array, through `validateAndCreate()`: `from($array)` would build a member without
     * validating it, and so match every one.
     *
     * @template T of object
     * @param class-string<T> $union
     * @param array<string, mixed> $payload
     * @return T
     * @throws ValidationException
     */
    public static function validateAndCreate(string $union, array $payload): object
    {
        return self::resolve($union, static fn(string $member): object => $member::validateAndCreate($payload));
    }

    /**
     * @param class-string $union
     * @param Closure(class-string): object $build
     * @throws ValidationException
     */
    private static function resolve(string $union, Closure $build): object
    {
        $keyword = array_key_first($union::OPENAPI_UNION_MEMBERS);
        $members = $union::OPENAPI_UNION_MEMBERS[$keyword];
        $built = [];
        foreach ($members as $member) {
            try {
                $built[] = $build($member);
            } catch (ValidationException) {
                continue;
            }
            if ($keyword === 'anyOf') {
                return $built[0];
            }
        }
        if (count($built) === 1) {
            return $built[0];
        }

        $names = implode(', ', array_map(static fn(string $member): string => substr((string)strrchr('\\' . $member, '\\'), 1), $members));

        throw ValidationException::withMessages([
            'payload' => [$built === []
                ? 'The payload matches none of ' . $names . '.'
                : 'The payload matches more than one of ' . $names . '.'],
        ]);
    }
}
```

```php
$shape = UnionData::from(Shape::class, $request);              // Circle or Square, typed Shape
$shape = UnionData::validateAndCreate(Shape::class, $payload); // the same for a plain array
```

`Circle::from($request)` validates under the default `validation_strategy`; with it set to `disabled`,
`from($request)` validates nothing and every member "passes": use `validateAndCreate()` there. A member
of two such unions redeclares the constant, which it would otherwise inherit from both interfaces — a
fatal error at load. A union with a member that is not a plain class — a discriminated union, a nested
union — has no member list, and the generator says so with a warning. A union of a class and a VALUE
(`oneOf: [$ref Circle, {type: string}]`, a component or inline) is no interface at all: the union is a
value, so only `Circle` is generated, with no `Data` class for the body. The generator warns about that
body as well; validate it yourself (`Circle::validateAndCreate()` for an object, the value's own check
otherwise), or make the body an object schema. The recipe runs in the parity suites
(`tests/Parity/ValidationParityTest.php`, "a body that is a union interface").

## Where it validates, and where it does not

laravel-data's `validation_strategy` defaults to `OnlyRequests`. That is load-bearing:

| call | validates |
|---|---|
| `Data::from($request)` | ✅ |
| `Data::validateAndCreate($payload)` | ✅ |
| `Data::from($payload)` — a plain array | ❌ hydrates a rule-violating payload silently |

So bind from the request, or use `validateAndCreate()`. `from($array)` is a hydrator, not a gate.

A path parameter is not part of `$request->all()`, which is what `from($request)` reads. The class takes
it from the route of the bound `request` in `prepareForPipeline()`, before the rules run, and reads it as
a query parameter is read (below) — since 5.3.3; before, laravel-data's own `#[FromRouteParameter]` handed
the route's string over after that hook, so `/widgets/true` was refused for a boolean, `/widgets/1,2` for a
list, and `/widgets/11` passed a `maximum: 10` (before 2.15.93 a required path parameter failed `present`
on every request). A header or
cookie parameter has no such attribute in laravel-data — merge it into the request before `from()`:

```php
$request->merge(['X-Tenant' => $request->header('X-Tenant')]);
$params = WidgetsGetQueryParams::from($request);   // every parameter of the operation, whatever its `in`
```

A query parameter arrives as a string, and the class reads it the way OpenAPI writes it in
`prepareForPipeline()` — laravel-data's own hook, run before the rules: `?ids=1,2` for `explode: false`
(`|` and space for `pipeDelimited` and `spaceDelimited`), a lone `?tags=3` as a list of one,
`?active=true` for a boolean, and `"7"` as the int an `array<int>` or an int-backed enum item holds.
Before 2.15.101 the `list` and `boolean` rules refused the first three, and the items of a list stayed
strings — `"1"` was no int-backed enum case. A number reads as the number it spells (5.3.3: a `maximum`
or a `multipleOf` the interpreter judges passed `"11"` as a string), and a path parameter is read the
same way.

A request body sent as a non-empty JSON array is refused under `payload` with `payload must be of type
object.` (4.x: `JSON body must be an object, got array.`); it decodes to the PHP array an object keyed 0..n-1 does. At the root `[]` is the
empty object, what `postJson()` sends with no data. Nested, `[]` for a `type: object` property is the
empty object too — as an object item, a map and the object member of a union alike — because `json_encode([])`
writes `[]`, and it is written back as `{}`; a NON-empty list is refused (`field "flags" must be of type object.`).
3.0.0 to 4.0.0 refused the empty one as well, by mistake. A union with an `array` member takes `[]` as the
list. The raw body decides the rest since 2.15.147: `{}` is refused for a list, and
`{}` for a union of an object and an `array` member is judged as the object. Runtime mode refuses `[]`
wherever an object is asked for, at the root and nested alike.


## Divergences from the other modes

### A property name with a dot does not generate

```
"priority.comment": { "type": "string" }
→ [ERROR] Laravel validation cannot safely represent property name "priority.comment"
```

The whole document fails, before any output is replaced. Laravel's validator reads `.` in a rule key
as a step into a nested array, and laravel-data's `#[MapName('priority.comment')]` reads it the same way
— there is no attribute that makes it a literal key. Laravel mode can: it escapes the dot in its own
rules (`priority\.comment`). So either rename the property in the document (`priorityComment`), or
generate that document in Laravel mode. `*` is refused the same way, in both Laravel modes.

### A property named like an integer is restored on the way out

A wire name PHP reads as an integer key — `"2"` — came out renumbered: laravel-data `array_merge()`s the
transformed array with the class's additional data, and `array_merge()` renumbers integer keys, so
`{"2":"view","4":"edit"}` was written `["view","edit"]`. Reading it in was never affected. A class with
such a name overrides `transform()` — which `toArray()`, `toJson()`, a nested object and a list all go
through — and puts the names back in the order laravel-data writes the properties. A partial
transformation (`only()`, `except()`) that drops one of those properties shifts the rest; name the
property in the document instead if you rely on partials there.

### The rest

All measured and pinned; the full table with reasons is in
[README.support-matrix.md](README.support-matrix.md#divergences). In short, laravel-data:

- dispatches an inline `discriminator` written on a property (`oneOf` + `discriminator` with no component
  base) by the tag since 2.15.153: the interpreter checks the member the tag names and the constructor
  builds it, at any depth, an inline object's property included — before, the first member was validated
  and built. laravel-data's own morph base is for a component union only, and its message resolver still
  walks the FIRST member of such a property (see the [support matrix](README.support-matrix.md#divergences)). A
  union of classes with NO discriminator (`anyOf: [$ref Olive, $ref Teal]`) on a property is built as the
  first member whose own schema the value matches: the class takes the property away from laravel-data's
  inferred rules and its cast pipe, and builds the member in its constructor — below the root too, where
  until 2.15.154 the FIRST member's rules were added and a valid later member was refused. A LIST of such
  a union COMPONENT (`items: {$ref: Shade}`) holds its items as the decoded arrays, checked by the
  interpreter: `#[DataCollectionOf]` takes a `Data` class, and on the interface it was a 500 for every
  request to the holder;
- checks the extra keys `additionalProperties: {schema}` admits but does not keep them: the `Data` class
  holds declared properties only, so a valid extra key is not in `toArray()`;
- keeps the PHP array where runtime casts a map to `stdClass`; an EMPTY map is written `{}` by the
  class's own `transform()` (on its own, inside a nested object, as a map value and as a list item), and
  so is one keyed `"0"`, `"1"`, … — a list once decoded — since 5.4.0 (it was written as a list). An empty
  generated OBJECT is written `{}` too, and one whose properties are named `0`, `1`, …: the class overrides
  `transform()` for a nested one (and a list or map of them), `toJson()` where the class itself may be one,
  and `toResponse()` where it is empty. `json_encode($dto)` of such a root still gives `[]` — laravel-data
  declares `jsonSerialize(): array`;
- writes a `format: date-time` with the microseconds it holds (`.123456`), and without a fraction when it has
  none — laravel-data's transformer takes one format, so the class's own `transform()` writes the fraction;
  a `format: date` beside an enum or another scalar goes out as `Y-m-d` the same way. The emitted
  `#[WithCast]` accepts all four patterns on the way in;
- holds a free-form value — a property with no type, the members of a `type: object` that names none —
  as the request body spells it, each object in it a `\stdClass` (as Laravel mode does), so `{}` is written
  back as `{}` at any depth — below a nested class, a union branch, a list of classes, a class composed by
  `allOf` of a class and an inline object, a union of a class and a free object too: the request class walks
  the body by its wire schema and hands each nested class the objects (5.4.0). The walk costs as much as the
  body: a recursive alias that leaves every container as sent (a JSON value: a map of itself, a list of
  itself, scalars) is not walked at all, and a union met again at a place below another union's branches is
  walked once. Only `from($request)` has that body: a class built from an array holds the decoded arrays, and
  an empty object there is written `[]`;
- writes a union of a list and an object held as one `array` (`anyOf: [{type: array}, {type: object}]`)
  back as the object it was sent — `{}` and `{"0": 1}`, which decoded are the lists `[]` and `[1]` — since
  3.0: the pipeline notes the property off the request body (an `openApiJsonObjects` constructor argument,
  as `openApiAbsentDefaults`), and `transform()` writes it as one — nested inside another class too since
  5.4.0. The same limit: built from an array, `{}` is written `[]` and `{"0": 1}` `[1]`;
- holds STRINGS in a container of dates, and declares `array<string>` rather than
  `array<DateTimeImmutable>`. `#[WithCast]` casts the PROPERTY, never its items — measured against the
  package, `['2026-03-10']` comes back unchanged — and `#[DataCollectionOf]` wants a `Data` class, which
  `DateTimeImmutable` is not. A per-item cast would have to be a `Cast` class of ours emitted into
  generated code that today depends on nothing from this package. Nor does the constructor convert
  them, as it does a list of enum values: laravel-data writes the items back untransformed, and a
  `DateTimeImmutable` encodes as `{"date": …, "timezone_type": …}` — with
  `cast_and_transform_iterables` on, as ATOM rather than the schema's `Y-m-d`. A backed enum encodes as
  its value either way, which is why the two are treated differently. The wire form is unaffected; see
  [Temporal container items](README.support-matrix.md#temporal-container-items);
- fills a `readOnly` property the client sent — `#[Hidden]` is an exact counterpart to `writeOnly` and
  there is none for `readOnly`; drop such keys first, see [readOnly fields in a request](#readonly-fields-in-a-request);
- writes `toArray()` in the schema's order, as the other modes do, by declaring the properties above
  the constructor in that order where it differs from the constructor's (required arguments first, as
  PHP needs) — laravel-data writes keys in declaration order. One shape keeps the constructor's order: a
  class with a nullable property that has a schema default, since a declared readonly property cannot
  carry the default laravel-data would then read;
- picks the cases of a list or map of enum values in the constructor. laravel-data casts container items
  only behind `data.features.cast_and_transform_iterables`, which ships off, so `["warm"]` stayed a list
  of strings under an `array<Tone>` docblock. With the flag off `toArray()` then holds the cases, not
  their values — `json_encode` and `toJson()` still write `["warm"]`. To get values from `toArray()` as
  well, turn the flag on in `config/data.php`; the constructor leaves a value that is already a case
  alone, so it works either way:

  ```php
  'features' => [
      'cast_and_transform_iterables' => true,
  ],
  ```

- declares a scalar union with an enum member — `oneOf: [$ref Tone, string, integer]` — as
  `UnitEnum|string|int` on the property, with the real `Tone|string|int` in `@var` and on the
  constructor argument. laravel-data's enum cast reads the property type and took every scalar for the
  enum (`"8812"` was a "Could not cast enum" 500); with `UnitEnum` it stands aside, and the constructor
  picks the case — `Tone::tryFrom()` for a value of the enum's backing type, the scalar as sent
  otherwise — as Laravel mode's hydrator does;
- reads the JSON types of a body from the raw request body in `withValidator()`, as Laravel mode does: a
  numeric string for `integer` / `number`, and `0`, `1`, `"0"`, `"1"` for `boolean`, are refused in a
  JSON body (since 3.0; they were accepted before — Laravel's own rules are lenient there). Without a JSON
  body — a form post, a query string, `validateAndCreate($array)` — the lenient rules stay: those values
  arrive as strings. The rules stay `numeric` / `boolean` on Laravel 12.21 too, not `:strict`: which wire
  reaches a class is a question of the request, and a class another document `--ref`s, written by both
  runs, may arrive as JSON in one document and as a form in the other. Laravel decodes a JSON body to
  its own depth limit (512) and reads a deeper one as empty — framework behaviour: such a body arrives
  as `{}` and is judged as the empty object, a `required` property refused as missing;
- refuses a `null` item in a nullable list of DTOs: `#[DataCollectionOf]` builds a class out of every
  element and has no null case. A list whose item is a reference or null — `{$ref: Tag, nullable: true}` in
  3.0, `anyOf: [{$ref: Tag}, {type: 'null'}]` in 3.1 — is held as the decoded arrays instead, checked by
  the interpreter, and takes the `null`; build `Tag::from($item)` where you need the object;
- builds a union of a discriminated union and another class (`anyOf: [$ref PetOrWord, $ref Other]`, typed
  `Kitten|Hound|string|Other`) as the member its tag names, when that member takes it, and an object whose tag names
  none, or that has no tag, as the first member whose own schema it matches:
  `{"name": "x", "kind": "Parrot"}`, which only `Other` admits, is built as the `Kitten` whose own schema takes it too,
  `name` lost (5.4.0; one validation tree in 6.0). Asked for its tag, a class that is a member of its own too
  (`anyOf: [$ref PetOrWord, $ref Kitten, …]`) refused an untagged object it takes — a 500;
- does not support a union of a discriminated union and one of its own classes with no other class beside them
  (`anyOf: [$ref PetOrWord, $ref Kitten]`, 5.4.0; one validation tree in 6.0): the tag alone picks the class, though
  the plain `$ref Kitten` asks for none. A body only that member admits passes the rules and fails when built, a 500:
  `{"kind": "Hound", "meow": 1}`, a tag no class answers to, or no tag at all (`{"meow": 1}`). Leave the extra
  `$ref Kitten` out: such a body is then refused;
- judges `validateAndCreate($array)` called while a request whose JSON body is nested deeper than 512 levels
  is bound as that request when `$array` is empty or equals the request's input, and refuses it for its depth.

Apart from the verdicts listed above, the validation vocabulary is identical to the other four modes,
including `additionalProperties: false` on a DTO-shaped schema, which the two hydrating modes cannot
see at all.

### Large bodies cost a little more than in 5.3

Since 5.4.0 a body is written back with its empty containers and open objects as the schema reads them
(`{}` stays `{}`, `[]` stays `[]`, a free-form object keeps its keys at any depth). That takes one more
walk over the value: a large body (tens of kilobytes, many nested objects) is about 4–10 % slower than
with 5.3.15, a small or recursive one is as fast or faster. Laravel mode does not pay it.


## readOnly fields in a request

laravel-data fills every declared property from the request, a `readOnly` one too, so a client can send
`id`. The class is the response as well, so the generator keeps the property, warns, and lists the names
in `OPENAPI_READ_ONLY`. Drop them before `from()`; a nested class has its own list:

```php
$request->replace($request->except([
    ...Widget::OPENAPI_READ_ONLY,
    ...array_map(static fn(string $name): string => 'part.' . $name, Part::OPENAPI_READ_ONLY),
]));
$widget = Widget::from($request);
```

## Testing generated classes without a Laravel application

laravel-data resolves `DataConfig`, its resolvers and its pipeline out of the container, so its
`from()` / `validate()` paths need one. This package is framework-agnostic and does **not** pull
`orchestra/testbench` to get it: `tests/LaravelData/LaravelDataContainer` builds what is actually needed —
a plain `Illuminate\Container\Container`, a config repository, the two singletons
`LaravelDataServiceProvider::packageRegistered()` binds, and six global helpers
(`app()`, `resolve()`, `config()`, `rescue()`, plus the `request()` and `app_path()` shims) that
`illuminate/foundation` would otherwise define.

Copy it if you want the same in your own package's tests; in a real application none of it applies, since
the framework provides all of it.

### Inside another framework (Symfony, …)

The same class is the recipe for running generated classes in an application that is not Laravel. The
generator emits the classes only; the bridge is yours, and it has four parts:

1. **Boot once per request** — a `kernel.request` listener, not every place that touches a class. Build
   what `LaravelDataContainer::boot()` builds: the container set as the global instance and as the facade
   application (laravel-data reaches the validator through the `Validator` facade), `config` with a
   `data` key, a translator, the validation factory, and the `DataConfig` / `ContextResolver` singletons.
   Give `config('data')` the keys `dataConfig()` lists rather than copying the package's `config/data.php`:
   that file calls `app_path()` and `base_path()`. Your app may already define `app()`; the one
   laravel-data calls must resolve from this container, with and without an argument.
2. **The request** — convert the incoming request to `Illuminate\Http\Request` and bind it as `request`.
   The emitted checks that need the raw body read it from there. A path parameter is read off
   `$request->route()`, so give the converted request a route that carries the matched parameters:

   ```php
   $route = new \Illuminate\Routing\Route(methods: [$method], uri: $pattern, action: []);
   $route->bind($illuminateRequest);
   $illuminateRequest->setRouteResolver(static fn() => $route);
   ```

3. **The argument** — a value resolver for a `Data` subclass that returns `$class::from($illuminateRequest)`
   and turns `ValidationException::errors()` (keyed by field path) into your error response.
4. **The response** — `$data->toArray()` with the container booted. To hold a response to the document,
   `$class::validate($array)` runs the emitted `rules()` and `withValidator()` — measured on generated
   classes, it adds no rule inferred from the PHP types beside them.

A Laravel-mode application is the same minus step 2's route; see the FormRequest it already has.

### A body that is a list

A `requestBody` whose schema is `type: array` of a component has no class of its own — the item has one.
Validate it item by item and key the errors by index, the way a nested list reports them:

```php
/** @return list<Widget> */
function widgetsFrom(array $items): array
{
    $built = [];
    $errors = [];
    foreach (array_values($items) as $index => $item) {
        try {
            $built[] = Widget::validateAndCreate(is_array($item) ? $item : []);
        } catch (ValidationException $exception) {
            foreach ($exception->errors() as $path => $messages) {
                $errors[$index . '.' . $path] = $messages;
            }
        }
    }
    if ($errors !== []) {
        throw ValidationException::withMessages($errors);
    }

    return $built;
}
```

### Blank strings and literal property names

The judge reads a present blank string like any other value — as Laravel's `TrimStrings` and
`ConvertEmptyStringsToNull` left it, as in [Laravel mode](README.laravel.md#blank-strings-and-literal-property-names).
An unconstrained string can still be empty; a positive minLength, pattern, format or incompatible type
rejects it. Optional absence and schema-declared nullability remain separate from an empty string.

Property names containing `.` or `*` are rejected during generation — see
[A property name with a dot does not generate](#a-property-name-with-a-dot-does-not-generate).

### Coming from Laravel mode

The classes keep their names; what you read from them changes. laravel-data's own surface is public
readonly properties, so the generated class has no getters:

| Laravel mode | laravel-data mode |
|---|---|
| `$dto->getName()` | `$dto->name` |
| `$dto->isNameProvided()` | `! $dto->name instanceof Optional` |
| `$dto->getBornOn()` (the string) | `$dto->bornOn->format('Y-m-d')` |
| `$dto->getBornOnAsDateTime()` | `$dto->bornOn` |
| `$request->toDto()` via the generated `UserRequestFormRequest` | `UserRequest::from($request)` |
| `$dto->toArray()` | `$dto->toArray()` |

Code that wants "the value, or null when it was not sent" — what a Laravel-mode getter returned — reads
better through a one-line helper of your own than through `instanceof Optional` at every call site:

```php
function valueOrNull(mixed $value): mixed
{
    return $value instanceof Optional ? null : $value;
}
```

It is not generated: a getter per property is exactly the surface laravel-data does without.
