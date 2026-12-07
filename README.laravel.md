# Laravel mode

[← back to the main README](README.md) · other modes: [runtime](README.runtime.md) · [symfony](README.symfony.md) · [laravel-data](README.laravel-data.md) · [yii3](README.yii3.md) · [support matrix](README.support-matrix.md) · [performance](README.performance.md)

```bash
composer openapi:generate-dto -- \
  --file=openapi.yaml \
  --directory=app/Generated \
  --namespace=App\\Generated \
  --mode=laravel
```

**Nothing to install.** The emitted code needs `FormRequest` and `illuminate/validation`, which ship
with the framework — no `spatie/laravel-data`, and no runtime dependency on this package either.

**Laravel 11.1 or newer.** The one rule that pins the floor is `list`, added in 11.1 (not 11.0 — measured
by installing it) — it is the only way to
say "a JSON array, not an associative one", and without it `type: array` has no faithful rule at all.
Everything else the mode emits (`Rule::enum`, `multiple_of`) is older.

> **A property named by an integer (`'7'`) needs Laravel 12.** Laravel 11's `Validator::addRules()` joins
> the rules with `array_merge_recursive()`, which renumbers an integer key: the rules of `'7'` land on
> `0`, and every payload fails `present` there. Laravel 12 merges key by key. The generated code reads
> such a name correctly on both; the framework is the boundary (`NumericPropertyNameParityTest`).

> **Empty strings are changed before validation.** Laravel's default middleware converts `""` to
> `null`. A required string with `minLength: 1` can therefore report **"must be a string"** instead of
> a length error. See [blank strings and middleware configuration](#blank-strings-and-literal-property-names)
> before integrating the generated FormRequest.

Every schema becomes a DTO. A DTO that describes an INCOMING payload also gets a `FormRequest`:

| File | What it is |
|---|---|
| `UserPostRequest` | a plain DTO: readonly typed properties, getters, `rules()`, `fromValidated()` and `withValidator()` |
| `UserPostRequestFormRequest` | a thin `FormRequest` delegating to those, plus `toDto()` |

**Which classes get a FormRequest**: the ones an operation reads a payload from — a request body
(inline or `$ref`-ed to a component) and an operation's parameters. A schema reached only from a
response gets none: there is no request to validate. The decision comes from where the walker met the
schema, not from its name, so `User200` is judged by the same rule as everything else.

The DTO's docblock names its generated FormRequest and `toDto()` (since 3.0; before, it showed a
FormRequest to write by hand even where one was generated). A DTO without one shows the
`illuminate/validation` route: `rules()`, `withValidator()`, `fromValidated()`.

**`withValidator()` is always there and always forwarded** (since 2.15.64). It runs the interpreter
when the schema needs one, and in every DTO it switches off `excludeUnvalidatedArrayKeys`: otherwise
`validated()` rebuilds a list from the leaves its rules reach, which reorders it when an empty item sits
between non-empty ones and drops an item no rule reaches. If you call `rules()` from your own
FormRequest, call `withValidator()` too.

## Using it

Type-hint the FormRequest. Laravel resolves and validates it **before the controller body runs**, and a
failure comes out as the framework's own 422 with its error bag — nothing to map, in the generated code
or in yours:

```php
use App\Generated\UserPostRequestFormRequest;

final class UserController
{
    public function store(UserPostRequestFormRequest $request)
    {
        $dto = $request->toDto();

        $dto->getEmail();               // string
        $dto->getCreatedAt();           // '2026-03-10T12:00:00+00:00' — as the schema declares it
        $dto->getCreatedAtAsDateTime(); // DateTimeImmutable
        $dto->isNicknameProvided();     // was the key in the payload at all? (PATCH)
    }
}
```

Prefer your own FormRequest? Call the same three methods — the generated one holds no logic of its
own, it only delegates:

```php
final class StoreUser extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('create', User::class);
    }

    public function rules(): array
    {
        return UserPostRequest::rules();
    }

    public function withValidator(Validator $validator): void
    {
        // The raw body matters: see "one thing no rule can express" below.
        UserPostRequest::withValidator($validator, $this->getContent());
    }
}
```

Always forward `withValidator()`: every generated DTO has one, because besides the interpreter it keeps
the containers `validated()` returns whole.

**Authorization is never generated.** An OpenAPI document describes payload shape, not policy, so the
generated FormRequest defines no `authorize()`. Add one where the route needs it.

### A body that is one of several variants

A schema with a `discriminator` — a `oneOf`/`anyOf` of objects, or an object base its variants `allOf`
— is an interface the variants implement:

```php
interface Shape extends JsonSerializable
{
    public const string DISCRIMINATOR_PROPERTY = 'kind';

    public const array VARIANTS = [
        'circle' => Circle::class,
        'square' => Square::class,
    ];

    public function toArray(): array;
}

final class Circle implements Shape { /* kind, radius */ }
```

The base of the allOf pattern also declares the getters of its own properties (`getKind()`, …), so
code that only reads the shared fields needs no `instanceof`.

A property typed with it holds the variant its discriminator names, and every field of that variant is
checked — the fields of THAT variant only, also for a `oneOf` of `$ref`s with a discriminator written on
the property itself (`Circle|Square`), which is built as the variant too. A request body typed with it gets a `ShapeFormRequest` that reads the discriminator and takes
the rules, the schema checks and the DTO from that variant; an unknown or missing value is a 422 on the
discriminator itself. The same holds below the root — a property, a list item, an `allOf` wrapper: an
object without the tag is refused at the tag (`owl.kind`) even where no member requires it, since the
tag is what picks the class to build:

```php
public function store(ShapeFormRequest $request)
{
    $shape = $request->toDto(); // Circle or Square, typed Shape
}
```

The interface also publishes its discriminator, so one variant can be validated on its own — an item
of a batch, say — with that class's own `rules()`, `withValidator()` and `fromValidated()`:

```php
$class = Shape::VARIANTS[$item[Shape::DISCRIMINATOR_PROPERTY]] ?? null; // Circle::class, …
```

A union member that is an enum (`oneOf: [$ref Palette, string, integer]`) is checked against its
members and built as the case, so `getFilter()` answers `Palette::CRIMSON` for `"crimson"` and the
string or integer otherwise.

### Without `laravel/framework`

A project that has `illuminate/validation` but not the framework — a Symfony application, say — has no
`FormRequest` to extend. Generate with `--no-laravel-form-request` and only the DTOs are written; drive
the same three methods yourself. The translations ship with `illuminate/translation`:

```php
use Illuminate\Filesystem\Filesystem;
use Illuminate\Translation\FileLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory;
use Illuminate\Validation\ValidationException;

$factory = new Factory(new Translator(
    new FileLoader(new Filesystem(), $projectDir . '/vendor/illuminate/translation/lang'),
    'en',
));

// What FormRequest::validationData() would gather: the query string and the body, plus every path,
// header or cookie parameter the DTO lists in OPENAPI_PARAMETER_LOCATIONS, under its OpenAPI name.
$data = [...$query, ...$body, 'articleId' => $routeParameters['articleId']];

$validator = $factory->make($data, ArticlesPostRequest::rules());
ArticlesPostRequest::withValidator($validator, $rawBody);

try {
    $dto = ArticlesPostRequest::fromValidated($validator->validate());
} catch (ValidationException $error) {
    // $error->errors(): ['title' => ['The title field must be at least 3 characters.']]
}
```

## Two layers, one vocabulary

The mode validates in two passes, and the split is mechanical: whatever Laravel's rules can express is a
rule, everything else is enforced by an interpreter emitted into the DTO.

```php
public static function rules(): array
{
    return [
        'id' => ['present', 'integer', 'min:1'],
        'title' => ['present', 'string', 'min:3', 'max:80'],
        'status' => ['present', Rule::enum(Status::class)],
        'slug' => ['sometimes', 'string', 'regex:#^[a-z|0-9-]+$#u'],
        'summary' => ['sometimes', 'nullable', 'string'],
        'tags' => ['sometimes', 'list'],
        'tags.*.name' => ['string', 'min:2'],
        'scores.*' => ['integer', 'min:0'],
    ];
}
```

Rules are keyed by the **OpenAPI** names, because that is what the payload carries. Details that are
easy to get wrong and are therefore worth knowing:

| Rule | Why it looks like that |
|---|---|
| `present`, not `required` | Laravel's `required` means "present and NOT empty": it rejects `""`, `[]`, `{}` and `null`, all of which are legal values for a required property. `present` asserts the key exists and leaves the value to the type rules |
| `sometimes` for an optional property | "validate only if the key is there", which is also where presence tracking comes from |
| `nullable` ONLY when the schema says so | optional is not nullable. `sometimes` already covers the absent key; a key that IS there carrying `null` is a value the schema never allowed, so `slug` above rejects it and `summary` (declared `nullable`) accepts it |
| no presence rule on a nested property | `present`, `required` and `required_with` all fire when the parent is null, and `required_with` also refuses a legal `null`. Nested presence is the interpreter's job; the remaining rules are skipped for an absent key |
| the ARRAY form, never a pipe string | a `\|` inside a `regex` pattern would split the rule list |
| `const` and inline `enum` use the interpreter | JSON equality preserves scalar types and structures; `Rule::in` coerces values |
| `Rule::enum(Status::class)` | pins the backing type and the members in one rule, with the generated enum as the single source of the values |
| `list`, not `array` | `list` is `is_array() && array_is_list()`, so `array` beside it only doubled the message for a scalar. `array` is the rule for `type: object` |
| `min:` / `max:` for integer bounds, lengths and counts | the same rule means length, value or count depending on the type rule beside it, so an unpinned `oneOf` gets no bounds — the interpreter takes them instead. Numeric bounds on `number` also use the interpreter because Laravel rounds floats when converting them to strings |
| …and never for an EXCLUSIVE bound | `min:` is inclusive and Laravel has no exclusive spelling. A `minimum: 3` carrying `exclusiveMinimum: true` (the OpenAPI 3.0 form, read as `exclusiveMinimum: 3` since 3.0) therefore goes to the interpreter WHOLE. Emitting `min:3` for it also took the keyword away from the interpreter, and the boundary value was accepted where every other mode refused it |
| no `distinct` for `uniqueItems` | the rule is right about WHETHER and wrong about HOW MANY: it reports once per offending ELEMENT, so one duplicated pair produced two `validation.distinct` messages where every other mode reports the array's single violation once. `uniqueItems` belongs to the interpreter in every mode — which already owned it for object items, since `distinct` cannot compare those |
| an `int` property is hydrated through a coercion | `42.0` IS an integer per JSON Schema 2020-12 §6.1.1, Laravel's `integer` rule agrees, and PHP still decodes it to a float — so `fromValidated()` converts a zero-fraction float rather than dying with a TypeError after a passing validation |

### What the interpreter enforces

Laravel has no rule for composition, and this is where every other spec-first Laravel generator stops.
These keywords are checked by `withValidator()` against the payload the validator already holds:

`oneOf`, `anyOf`, `allOf`, `not`, `if`/`then`/`else`, `contains`, `minContains`/`maxContains`,
`prefixItems`, `unevaluatedProperties`, `unevaluatedItems`, `propertyNames`, `patternProperties`,
`dependentSchemas`, `discriminator`, `exclusiveMinimum`/`exclusiveMaximum`, `dependentRequired`,
`uniqueItems` (over any member type, see the note above), and every string format Laravel has no rule for (`hostname`,
`duration`, `json-pointer`, `uri-template`, `idn-hostname`, `byte`, …).

Three consequences worth stating plainly:

- **a violation is reported once.** The interpreter only carries what the rules did not take, so a
  payload breaking `minLength` gets Laravel's message, not two messages;
- **a schema that needs nothing beyond rules gets no interpreter** (`OPENAPI_VALIDATION_CONSTRAINTS`) —
  its `withValidator()` only keeps containers whole, checks the JSON types against the raw body and
  refuses a root JSON array. 22 of the 81 DTOs generated from `example-3.0.yaml` carry an interpreter;
- **an error sits under the field it is about**, as a rule's error does: a key missing inside a
  variant is `shape.radius`, a list item `levels.0`. A claim a rule also makes — a missing key, a
  wrong type, a value outside an enum — is reported as that rule (`The shape.radius field must be
  present.`), so your translations apply; any other keeps the interpreter's sentence.

### One thing no rule can express: object vs array

`type: object` and `type: array` differ in the WIRE shape, and PHP loses it — `{"0":1,"1":2}` and `[1,2]`
both decode to the same list, so no rule (and no check over `$validator->getData()`) can tell them apart.
That is why `withValidator()` takes a second argument:

```php
UserPostRequest::withValidator($validator, $this->getContent());
```

The generated FormRequest passes it for you. With the raw body in hand, a non-empty JSON array sent
for a `type: object` property is refused (`flags expects object, got array.`) while a JSON object keyed
`0..n-1` still passes. The EMPTY containers are told apart the same way: `{}` is refused for a list, and
`{}` for a union of an object and an `array` member is judged as the object. An EMPTY `[]` for a
`type: object` property is the empty object — nested, as an object item, as a map and as the object
member of a union — because that is what a PHP client sends for `{}` (`json_encode([])` writes `[]`, and a
stored `{}` read back with `json_decode(…, true)` is `[]` again); it is written back as `{}`. A union with
an `array` member takes `[]` as the list. Runtime mode refuses `[]` for an object (it judges the JSON as
sent); 3.0.0 to 4.0.0 refused it here too, by mistake — see the
[support matrix](README.support-matrix.md#divergences). A union of a list and an object held as one
`array` (`anyOf: [{type: array}, {type: object}]`) keeps the object it was sent: `{}` and `{"0": 1}` are
written back as sent, not as `[]` and `[1]` — `fromValidated()` notes the keys, nested classes included.
Omit the argument and these checks are skipped — everything else runs.

### Closed objects are enforced

`additionalProperties: false` and `unevaluatedProperties: false` actually fire here. The interpreter
reads the raw payload, so an undeclared key is still visible. Runtime mode refuses it too — its
deserializer reads the raw body as well — while Symfony and yii3 mode bind the payload into an object
first, and by then the key is gone.

## PATCH / partial updates

`validated()` returns only the keys the payload carried, and the DTO records that set:

```php
$dto = $request->toDto();

$dto->isNicknameProvided();   // false — the key was absent
$dto->getNickname();          // null

// vs a payload that sent {"nickname": null}
$dto->isNicknameProvided();   // true — sent, explicitly as null
```

No sentinel value and no setter is involved, which makes this the simplest of the emitted presence
implementations. `toArray()` omits a property that was never provided, so a PATCH response mirrors the
request — one the schema lets be null included: absent stays absent, `null` is written as `null` (before
3.0 such a key was written as `null` either way).

An optional property with a schema `default` is that default when the key is absent —
`getKind()` returns `Kind::All`, not `null` — and its type admits `null` only if the schema does.
`isKindProvided()` still says the key was not sent, and `toArray()` still leaves it out. A default PHP has no constant for — an object (`{type: object, default:
{...}}`, a `$ref` with a `default`) or a union — is not applied: such a property is an ordinary optional
one, nullable and `null` when the key is absent, as in the other modes. A REQUIRED
property with a default stays required: the default does not make the key optional, as in Symfony mode.

## The response direction

`toArray()` is emitted, not delegated, so it follows the schema rather than a serializer's defaults:

- a temporal property is read as the string the schema declares — a `date` stays a date, a `date-time`
  keeps sub-second precision, and a CONTAINER of dates gets the same pair of getters per item:

  ```php
  $dto->getDates();              // ["2026-03-10", "2026-03-11"]
  $dto->getDatesAsDateTime();    // [DateTimeImmutable, DateTimeImmutable]
  $dto->getDatesByDay();         // ["mon" => "2026-03-09"] — a map keeps its keys
  ```

  `fromValidated()` casts each element, so the property really holds the objects its docblock names —
  it used to name them and hold the strings `validated()` handed over. Two modes hold strings there and
  say so; see [Temporal container items](README.support-matrix.md#temporal-container-items);
- keys come out in the order the schema declares the properties, optional ones in their place — not
  required-first, the order the constructor needs;
- a map encodes as a JSON object at every level, empty ones included (`{}`, never `[]`);
- an enum comes out as its backing value, a nested DTO as its own array;
- `writeOnly` properties are dropped, and a `readOnly` key sent by the client is ignored on the way in
  and absent on the way out;
- every DTO is `JsonSerializable` — PHP's own interface — so `json_encode($dto)` and
  `response()->json($dto)` write `toArray()`, an object with nothing to write as `{}`. A discriminated
  union's interface extends it, so a value typed as the union encodes the same way.

A `readOnly` property listed under `required` is typed nullable with a `null` default, and its rule is
`sometimes` rather than `present`. OpenAPI puts that requirement on the RESPONSE alone, so demanding it
of a request was wrong twice over: the rule asked the client for a field it does not own, and
`fromValidated()` then fed `null` to a `readonly int` parameter — a `TypeError` on every hydration,
valid payload or not (fixed in 2.15.36).

On the way OUT the same property is written whenever it HAS a value: a response your code builds
carries the field it set, and one hydrated from a request — which never carries a readOnly field —
leaves it out. `toArray()` asks the presence flag for every other optional property, and for this one
that flag is false forever, which is why 2.15.36 through 2.15.41 dropped the field from every response
built in code (fixed in 2.15.42).

A response built with the constructor writes every optional field it was given: an argument that differs
from its default counts as provided (before 2.15.55 a hand-built instance wrote no optional field at all).
A property the schema lets be null is written whether it was given or not — its default is that same
`null`, and the constructor cannot tell `photo: null` from no argument, so before 2.15.83 the key left
the response. A property with a schema default is written always too: absent IS the default, so the
value is known either way, and before 2.15.89 `rank: 1` passed explicitly left the response because it
equalled the default:

```php
// `url` and `notes` nullable, `rank` an integer with default 1
(new JobResponse(id: 1, title: 'A', url: 'https://example.test'))->toArray(); // id, title, url, notes: null, rank: 1
(new JobResponse(id: 1, title: 'A', rank: 1))->toArray();                     // ..., rank: 1
```

`create()`, where a class has a nullable optional field, is the same constructor by name, and like it
writes what it is passed: `notes: null` is `"notes": null`. Before 3.0 it read a null argument as "not
given" and left the key out; a response that leaves a key out is now built from an array — see the next
section.

```php
JobResponse::create(id: 1, title: 'A', notes: null)->toArray(); // id, title, url: null, notes: null, rank: 1
```

### A response that leaves a key out

Build the DTO from an ARRAY with `fromValidated()`, the path a request takes: the keys the array carries
are what `toArray()` writes. An absent key is omitted; a key set to `null` is written as `null`.

```php
// `url` and `notes` nullable, `rank` an integer with default 1
JobResponse::fromValidated(['id' => 1, 'title' => 'A'])->toArray();                 // id, title
JobResponse::fromValidated(['id' => 1, 'title' => 'A', 'notes' => null])->toArray(); // id, title, notes: null
```

The array is the payload in WIRE form — an enum as its value, a date as its string, a nested object as an
array — and `fromValidated()` says exactly which one in its docblock: every class declares
`@phpstan-type <Class>Payload array{…}` and takes `@param <Class>Payload $data`. A required key is
`key: T`, an optional one `key?: T`, a nullable value `?T` (`T|null`); a nested object is the child's own
payload (`@phpstan-import-type`), a list `list<…>`, a map `array<array-key, …>` (a JSON key that reads as a
number is an int key once PHP holds it). So PHPStan checks the call:

```php
JobResponse::fromValidated(['id' => 1]);                          // reported: 'title' missing
JobResponse::fromValidated(['id' => 'one', 'title' => 'A']);      // reported: 'id' is int
JobResponse::fromValidated(['id' => 1, 'title' => 'A', 'nots' => null]);  // reported with sealed shapes
```

A typo key is reported once array shapes are sealed — PHPStan's `bleedingEdge.neon` today, the default
in PHPStan 3; PHPStan 2 alone reads `array{…}` as open and lets an extra key through. A shape PHPStan
cannot spell exactly is wider, never narrower:

- a class that reaches itself: PHPStan refuses a type alias that refers back to itself ("circular
  definition"), so a self-reference is `array<string, mixed>`, and in a cycle of classes the edge whose
  target sorts after its owner is too — `Widget` ⇄ `Gadget` keeps `part: GadgetPayload` and widens
  Gadget's `owner`;
- a union of classes is the union of their payloads; a union with no member to name is
  `array<string, mixed>`;
- a query, path, header or cookie value is a string on the wire, so a parameters DTO takes `int` as
  `int|numeric-string`, `bool` as `bool|string`;
- a number is `float|int` (a JSON `2` decodes to an int);
- a key holding `*/` would end the docblock: such a class's payload is `array<string, mixed>`.

`$request->validated()` is `array<string, mixed>` to PHPStan, so passing it straight to `fromValidated()`
is reported at level max; the generated FormRequest's `toDto()` is the typed way in.

To mark a key as given on a DTO already built, `withProvided()` names it:

```php
JobResponse::create(id: 1, title: 'A')->withProvided('rank')->toArray();
```

A container the generator cannot type — a list whose items are a union of classes, or a union of a list
and a map — is written as its value is: a DTO item as its own array, a keyed array as an object, a list
as a list.

### Path, header and cookie parameters

Laravel validates the query string and the body. The generated FormRequest adds a parameter declared
`in: path`, `in: header` or `in: cookie` to its validation data under the OpenAPI name — a path parameter
as it appeared in the URL, before route model binding — so its rules see it; before 2.15.55 its `present`
rule failed on every request. The DTO lists those parameters in `OPENAPI_PARAMETER_LOCATIONS`
(OpenAPI name => `in`, since 3.0), for code that validates the request without the generated
FormRequest. A value of one scalar type (`integer`, `number`, `boolean`) arrives as a
string and is hydrated into the declared PHP type.

Laravel's own type rules are lenient in the BODY too: `integer` passes `"5"`, `boolean` passes `0`, `1`,
`"0"` and `"1"`. For a JSON body `withValidator()` reads the raw body and refuses those with Laravel's own
message (`The score field must be an integer.`), as every other strict mode does; `42.0` stays a valid
integer, as JSON Schema says. A form body has no JSON types, so there a value is accepted and hydrated as
the declared type.

So `rules()` alone — `$request->validate(Widget::rules())` without `withValidator()` — keeps Laravel's
lenient reading on every target; Laravel 12.21's `boolean:strict` / `numeric:strict` are not written. Which
wire reaches a class is a question of the request, not of the class: a class another document `--ref`s is
written by both runs, and may arrive as JSON in one document and as a form in the other. The raw-body check
answers per request, so the shared file is the same whichever run wrote it.

### Query parameters as the document serializes them

The FormRequest hands its validation data through the DTO's `normalizeOpenApiParameters()` first, which
reads a query or path parameter the way OpenAPI writes it: `?ids=1,2` for `explode: false` (`|` and space
for `pipeDelimited` and `spaceDelimited`), a lone `?tags=3` as a list of one, `?active=true` for a
boolean, and `"7"` as the int an `array<int>` or an int-backed enum item holds. Laravel's `list` and
`boolean` rules refused those spellings before 2.15.101. Validating without the FormRequest, call it on
the data first:

```php
$data = WidgetsQueryParams::normalizeOpenApiParameters($request->query());
$validator = Validator::make($data, WidgetsQueryParams::rules());
```

### A JSON array where the body is an object

A request body sent as a non-empty JSON array is refused under `payload` with `JSON body must be an
object, got array.` It decodes to the PHP array an object keyed 0..n-1 does, so with every property
optional it passed before 2.15.101. At the root `[]` is the empty object: Laravel's `postJson()` with no
data sends it. Nested, `[]` is refused since 3.0 (see above), as runtime mode refuses it; runtime mode
refuses it at the root too — it decodes the body itself and still tells `[]` from `{}`.

### Errors about the object itself

A keyword about the whole payload — `additionalProperties: false`, `minProperties`, `dependentRequired`,
a root `not` or conditional — reports under the property it names (`"bad"`, `"region"`) or under
`payload`, with the sentence starting `payload …` as in Symfony mode.

### `required` with a `default`

The two contradict each other — a default applies only to an absent key, which `required` forbids. As
in runtime and Symfony mode the default wins: the rule is `sometimes`, and an absent key hydrates to the
default. The generator warns about every such property, so the document can be fixed.

## Layers your application builds

The generator writes DTOs and the FormRequests that delegate to them, and stops there. What sits
around them is a few lines of your own code; these are the shapes that work.

### One request that is one of several variants, without a discriminator

With a `discriminator` the generated FormRequest picks the variant (see
[A body that is one of several variants](#a-body-that-is-one-of-several-variants)). Without one, a body
that IS a union of classes — a `$ref` to `Shape: {oneOf: [$ref Circle, $ref Square]}`, or the same
`oneOf` / `anyOf` written inline in the request body, which is generated as the interface
`<Path><Method>Request` — gets a `ShapeFormRequest` too (since 2.15.165). Nothing in the payload names
the member, so it tries every member's own `rules()` and `withValidator()`, each on a validator of its
own, and keeps:

- for `oneOf`, the ONE member the payload passes; passing none, or more than one, is a 422 under
  `payload`;
- for `anyOf`, the first member in document order the payload passes; passing none is a 422.

The rules, the schema checks and the DTO are then that member's:

```php
public function store(ShapeFormRequest $request)
{
    $shape = $request->toDto(); // Circle or Square, typed Shape
}
```

A member reached through a nested union (`oneOf: [$ref Circle, {anyOf: [...]}]`) counts with that
union's classes, so such a body takes the first member that passes, as `anyOf` does. A union with a
member that is not a plain class — a discriminated union — gets no FormRequest, and the generator says
so with a warning; a union of a class and a scalar has no class at all (see
[What this mode does not do](#what-this-mode-does-not-do)) and is warned about too. The interface
names the members it tries in `OPENAPI_UNION_MEMBERS` (`['oneOf' => [Circle::class, Square::class]]`,
since 3.0), for code that validates the body without the generated FormRequest; a member of two such
unions redeclares the constant, which it would otherwise inherit from both interfaces — a fatal error at
load. Where there is no member list the choice is yours, typically the first variant whose rules pass:

```php
foreach ([AddNote::class, AddTag::class] as $variant) {
    $validator = Validator::make($request->all(), $variant::rules());
    $variant::withValidator($validator, $request->getContent());
    if ($validator->passes()) {
        return $variant::fromValidated($validator->validated());
    }
}
throw ValidationException::withMessages(['payload' => 'matches no variant']);
```

### One FormRequest base class instead of the generated ones

The generated `<Dto>FormRequest` is one file per request payload. An application that would rather
keep ONE FormRequest of its own can generate with `--no-laravel-form-request` and copy the class below
once instead. It reads from the DTO what a generated FormRequest is given at generation time —
`rules()`, `withValidator()` with the raw body, the path, header and cookie parameters the DTO lists in
`OPENAPI_PARAMETER_LOCATIONS`, the query spellings `normalizeOpenApiParameters()` reads, a union's
`VARIANTS` or `OPENAPI_UNION_MEMBERS` — and hands back the DTO from `toDto()`, so it behaves as the
generated one does for every request payload that has one.

```php
<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\Factory;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use LogicException;

/**
 * The FormRequest of a generated DTO. Extend it once per request payload and name the DTO; Laravel then
 * resolves and validates the request before the action runs, and `toDto()` hands back the DTO.
 *
 * The DTO may also be a generated union interface: one with a discriminator (`VARIANTS`) takes the
 * variant the payload names, one without (`OPENAPI_UNION_MEMBERS`) the member the payload passes —
 * exactly one for `oneOf`, the first in document order for `anyOf`.
 */
abstract class OpenApiFormRequest extends FormRequest
{
    /** @var list<class-string>|null the members the payload passes, worked out once per request */
    private ?array $matchingMembers = null;

    /**
     * The generated DTO, or union interface, this request validates.
     *
     * @return class-string
     */
    abstract protected function dtoClass(): string;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $dto = $this->dtoClass();
        $target = $this->target();
        if ($target !== null) {
            return $target::rules();
        }

        // No variant to take the rules from: the discriminator itself is what is wrong.
        return defined($dto . '::VARIANTS')
            ? [$dto::DISCRIMINATOR_PROPERTY => ['present', Rule::in(array_map('strval', array_keys($dto::VARIANTS)))]]
            : [];
    }

    public function withValidator(Validator $validator): void
    {
        $target = $this->target();
        if ($target !== null) {
            // The raw body goes along: `type: object` versus `type: array` is decided by the wire shape.
            $target::withValidator($validator, $this->getContent());

            return;
        }

        $validator->excludeUnvalidatedArrayKeys = false;
        $dto = $this->dtoClass();
        if (defined($dto . '::OPENAPI_UNION_MEMBERS')) {
            $keyword = (string)array_key_first($dto::OPENAPI_UNION_MEMBERS);
            $names = implode(', ', array_map(
                static fn(string $member): string => substr((string)strrchr('\\' . $member, '\\'), 1),
                $dto::OPENAPI_UNION_MEMBERS[$keyword],
            ));
            $message = $this->matchingMembers() === []
                ? 'The payload matches none of ' . $names . '.'
                : 'The payload matches more than one of ' . $names . '.';
            $validator->after(static function (Validator $validator) use ($message): void {
                $validator->errors()->add('payload', $message);
            });
        }
    }

    /**
     * The query string and the body, plus the path, header and cookie parameters the DTO declares,
     * under their OpenAPI names — a path parameter as it appeared in the URL, before route model
     * binding — read as the document serializes them (`?ids=1,2`, `?active=true`).
     *
     * @return array<string, mixed>
     */
    public function validationData(): array
    {
        $data = parent::validationData();
        $dto = $this->dtoClass();
        foreach (defined($dto . '::OPENAPI_PARAMETER_LOCATIONS') ? $dto::OPENAPI_PARAMETER_LOCATIONS : [] as $name => $in) {
            $value = match ($in) {
                'path' => $this->route()?->originalParameter($name),
                'header' => $this->headers->has($name) ? $this->header($name) : null,
                'cookie' => $this->cookies->has($name) ? $this->cookie($name) : null,
                default => null,
            };
            if ($value !== null) {
                $data[$name] = $value;
            }
        }

        return method_exists($dto, 'normalizeOpenApiParameters') ? $dto::normalizeOpenApiParameters($data) : $data;
    }

    /**
     * The validated payload as the DTO — the variant or member it is, for a union. `validated()` returns
     * only the keys that were sent, which is what the DTO's `isXxxProvided()` reads.
     */
    public function toDto(): object
    {
        $target = $this->target() ?? throw new LogicException('A validated payload always names a class.');

        return $target::fromValidated($this->validated());
    }

    /**
     * The class the payload is built as: the DTO itself, the variant its discriminator names, or the one
     * union member it passes. Null when there is none.
     *
     * @return class-string|null
     */
    private function target(): ?string
    {
        $dto = $this->dtoClass();
        if (!interface_exists($dto)) {
            return $dto;
        }
        if (defined($dto . '::VARIANTS')) {
            $value = $this->input($dto::DISCRIMINATOR_PROPERTY);

            return is_string($value) ? $dto::VARIANTS[$value] ?? null : null;
        }
        if (!defined($dto . '::OPENAPI_UNION_MEMBERS')) {
            return null;
        }
        $matching = $this->matchingMembers();
        if (array_key_first($dto::OPENAPI_UNION_MEMBERS) === 'oneOf') {
            return count($matching) === 1 ? $matching[0] : null;
        }

        return $matching[0] ?? null;
    }

    /**
     * Every member of an undiscriminated union whose own rules and schema checks the payload passes, each
     * on a validator of its own; `anyOf` stops at the first.
     *
     * @return list<class-string>
     */
    private function matchingMembers(): array
    {
        $dto = $this->dtoClass();
        if ($this->matchingMembers !== null || !defined($dto . '::OPENAPI_UNION_MEMBERS')) {
            return $this->matchingMembers ?? [];
        }

        $keyword = array_key_first($dto::OPENAPI_UNION_MEMBERS);
        $factory = $this->container->make(Factory::class);
        $matching = [];
        foreach ($dto::OPENAPI_UNION_MEMBERS[$keyword] as $member) {
            $validator = $factory->make($this->validationData(), $member::rules());
            $member::withValidator($validator, $this->getContent());
            if ($validator->passes()) {
                $matching[] = $member;
                if ($keyword === 'anyOf') {
                    break;
                }
            }
        }

        return $this->matchingMembers = $matching;
    }
}
```

Then one small class per request payload names its DTO:

```php
use App\Generated\UserPostRequest;
use App\Http\Requests\OpenApiFormRequest;

final class StoreUser extends OpenApiFormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('create', User::class);
    }

    protected function dtoClass(): string
    {
        return UserPostRequest::class;
    }
}
```


The recipe is driven through the real validator by `tests/Laravel/LaravelFormRequestRecipeTest.php`.

### A body that is a list

`requestBody: {type: array, items: $ref Item}` validates and builds each item through `Item`. Prefix the
item's rules with `*.` and the errors come out as `0.name`, `1.name`:

```php
$rules = ['*' => ['array']];
foreach (Item::rules() as $path => $rule) {
    $rules['*.' . $path] = $rule;
}
$items = array_map(Item::fromValidated(...), Validator::make($request->json()->all(), $rules)->validate());
```

### One FormRequest for path, query and body

Each DTO validates its own part, so an operation needs the two or three FormRequests it has — or one
of your own that merges them. Path parameters are brought in the way the generated one does it:

```php
final class UpdateWidget extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $this->merge(['widgetId' => $this->route('widgetId')]);
    }

    public function rules(): array
    {
        return [...WidgetPathParams::rules(), ...UpdateWidgetRequest::rules()];
    }
}

$path = WidgetPathParams::fromValidated($request->validated());
$body = UpdateWidgetRequest::fromValidated($request->validated());
```

A key that both parts declare collides in the merged rules; keep those operations on separate requests.

### A response with its status code

`toArray()` is the payload; the status code belongs to the controller. To return a DTO directly, wrap
it in a `Responsable` of your own:

```php
final readonly class JsonDto implements Responsable
{
    public function __construct(private JsonSerializable $dto, private int $status = 200) {}

    public function toResponse($request): JsonResponse
    {
        return new JsonResponse($this->dto, $this->status);
    }
}
```

### `null` or not sent

Three ways to build a DTO, one per intent:

| you want | build with |
|---|---|
| every field you pass written, a nullable one you left out written as `null` | `new X(...)`, or `X::create(...)` by name |
| a key left out of the output | `X::fromValidated([...])` with only the keys to write (see [A response that leaves a key out](#a-response-that-leaves-a-key-out)) |
| one more key written although it was not given | `->withProvided('key')` on any of them |

A single constructor cannot tell `null` from "not passed" without a marker type of its own, which the
generated code does not add — so pick by intent, per builder.

### Copying a date from one DTO to another

The getter returns the string the schema declares; the constructor takes the object. Copy through the
object getter:

```php
new WidgetView(createdAt: $source->getCreatedAtAsDateTime());
```

### Checking permissions before validation

Laravel runs a FormRequest's `authorize()` before its rules. The generated FormRequests define none, so
a request without permission that is also invalid answers 422, not 403, when the check lives in the
controller. Put the check where it runs first — a route middleware (`->can('update', 'widget')`) — or
use a FormRequest of your own with `authorize()` that delegates to the DTO's `rules()`,
`withValidator()` and `fromValidated()`.

## What this mode does not do

| | Why |
|---|---|
| `deepObject`, path `matrix` / `label`, `allowReserved` | the query delimiters and `explode` are read (see [Query parameters as the document serializes them](#query-parameters-as-the-document-serializes-them)); these styles are not. Use [runtime mode](README.runtime.md) when the request itself must follow the spec |
| multipart `encoding` parts | same reason |
| generating `authorize()` | policy is not in the document |
| keeping the extra keys `additionalProperties: {schema}` admits | each is checked against the schema, but the DTO hydrates declared properties only, so a valid extra key is not in `toArray()` — [runtime](README.runtime.md) is the mode that keeps them |
| a `spatie/laravel-data` class | that is the separate [laravel-data mode](README.laravel-data.md); this mode stays first-party |
| a request body that is a union of a class and a value (`oneOf: [$ref Circle, {type: string}]`, a component or inline) | no class can stand for it — the union is a value, so only `Circle` is generated and there is no FormRequest. The generator warns about such a body; validate it with `Circle::rules()` and the value's own check yourself, or make the body an object schema |
| a top-level array request body | `type: array` at the root of a body is a list, not a class: its ITEM gets a DTO, the list gets no FormRequest. Validate each item with that DTO's `rules()`, `withValidator()` and `fromValidated()` — the generator emits DTOs only, the framework does the rest |
| one FormRequest per operation | the parameters and the body are separate DTOs, so an operation with both gets `<Operation>QueryParamsFormRequest` and `<Operation>RequestFormRequest`, and the action takes two arguments. The `QueryParams` class also carries the path, header and cookie parameters; its name is shared by every mode |

## Verification

Every claim above is measured, not reasoned:

- the emitted `rules()` are fed to a real `illuminate/validation` validator in
  `tests/Laravel/LaravelRulesEnforcementTest` — 27 keyword cases, 11 interpreter cases and 9 that assert one
  message per mistake, each feeding a valid payload AND an invalid one so a rule that accepts everything
  cannot pass unnoticed;
- the mode is a column in every parity suite (validation verdicts, response shape, presence, message
  wording, binary uploads), so it cannot drift away from runtime and Symfony mode without a test failing — see the
  [support matrix](README.support-matrix.md), which is generated from those suites;
- the demo corpus is snapshotted in this mode too (`tests/Golden/snapshots/laravel.snapshot.txt`), and
  every generated file is parsed.

**One deliberate limit: `laravel/framework` is not a dev dependency of this package.** So the emitted
FormRequest is asserted as source, parsed, and driven through a real `Validator` with a stub base class —
but never resolved through Laravel's container here. Adding `laravel/framework` (or
`orchestra/testbench`) would pull ~50 packages and force `symfony/*` down a major, to cover the last hop:
the container calling `validateResolved()`.

That hop is measured OUTSIDE the package instead, in the demo application, against the real framework:
the controller type-hints the generated `TestPostRequestFormRequest`, the container resolves it, and a
failure comes back as Laravel's own 422 with its error bag — including the cases only the interpreter can
catch and the one that needs the raw body. Everything the FormRequest delegates to is covered here.

### Blank strings and literal property names

Generated rules validate present blank strings against the same native rules as other values. An
unconstrained string can still be empty; a positive minLength, pattern, format or incompatible type
rejects it. Optional absence and schema-declared nullability remain separate from an empty string.

Laravel's default `ConvertEmptyStringsToNull` middleware turns `""` into `null` BEFORE validation, so a
FormRequest never sees the empty string the client sent. For `title: {type: string, minLength: 1}` the
client then reads `The title field must be a string.` — true of the `null` it was turned into, not of the
`""` it sent. The 422 is right either way; for messages about the value as sent, exclude the API routes
from that middleware.

For example, this schema requires a non-empty string:

```yaml
title:
  type: string
  minLength: 1
```

| Input sent by the client | With the default middleware | Without empty-string conversion |
|---|---|---|
| `{"title": ""}` | `null` reaches validation; string-type error | `""` reaches validation; minimum-length error |
| `{"title": null}` | string-type error | string-type error |

Both inputs are rejected. A nullable string behaves differently: conversion can make an empty string
pass as `null`, even when `minLength` would reject the original string.

To preserve empty strings on API routes in Laravel 11.1+, add the following inside the existing
`withMiddleware` callback in `bootstrap/app.php`:

```php
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

// Inside Application::configure(...)->withMiddleware(...):
->withMiddleware(function (Middleware $middleware): void {
    $middleware->convertEmptyStringsToNull(except: [
        fn (Request $request): bool => $request->is('api/*'),
    ]);
})
```

Adjust the path condition to match your API routes. This applies to every field on those routes:
clients must send an explicit JSON `null` when they mean null. The generated rules still reject `null`
for non-nullable strings. Laravel's separate `TrimStrings` middleware continues to trim whitespace.

A property name containing `.` is one literal key, not a path: `rules()` writes it as `invoice\.note`,
which Laravel reads as a literal dot, so `{"invoice.note": "…"}` validates and
`{"invoice": {"note": "…"}}` does not stand in for it. A name containing `*` is rejected during
generation — Laravel has no escape for its wildcard. Rename such wire properties or select another
generation mode. Generation fails before replacing existing output.
