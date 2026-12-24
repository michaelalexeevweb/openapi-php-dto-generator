# Runtime mode

[← back to the main README](README.md) · other modes: [symfony](README.symfony.md) · [laravel](README.laravel.md) · [laravel-data](README.laravel-data.md) · [yii3](README.yii3.md) · [support matrix](README.support-matrix.md) · [performance](README.performance.md)

The default mode (`--mode=runtime`, or simply omitted). DTOs implement `GeneratedDtoInterface`
and carry metadata methods; **this library's own services** do the work:

| Service | Job |
|---|---|
| `DtoDeserializer` | a Symfony/PSR-7 `Request` → a validated DTO (body, query, path, headers, cookies, files) |
| `DtoValidator` | the OpenAPI vocabulary, enforced against a DTO or a payload |
| `DtoNormalizer` | a DTO → array/JSON for a response, with or without validating first |

```bash
composer openapi:generate-dto -- \
  --file=OpenApiExamples/example-3.0.yaml \
  --directory=generated/test \
  --namespace=Generated\\Test
  # --mode=runtime is the default
```

```php
// generated in runtime mode (illustrative excerpt, not a class from example-3.0.yaml)
final class User implements GeneratedDtoInterface, Stringable
{
    // one presence flag per property: $nameProvided, $emailProvided, … (what was actually sent)

    /**
     * @param string $name
     * Constraints: minLength=2, maxLength=50
     * @param string|UnsetValue|null $email
     * Constraints: format=email
     */
    public function __construct(
        private readonly string $name,
        private readonly string|UnsetValue|null $email = UnsetValue::UNSET,
        private readonly Address|UnsetValue|null $address = UnsetValue::UNSET,
    ) {
        $this->emailProvided = $email !== UnsetValue::UNSET; // presence tracking (PATCH-friendly)
        // …
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getEmail(): ?string
    {
        return $this->email !== UnsetValue::UNSET ? $this->email : null;
    }

    // + isNameProvided()/isEmailProvided()/…, toArray(), jsonSerialize(),
    //   getNormalizationMap(), getConstraints(), getOpenApiSchema() — consumed by the runtime services
}
```

**One judge, then building (5.0).** `getOpenApiSchema()` is the class's wire schema — the document's
schema with every `$ref` resolved — and every entry point judges the payload AS SENT against it before
anything is built: a JSON or form body, multipart with files, `deserializeCollection()`,
`deserializeStream()`, `deserializeValue()`, a union body. A class that reads parameters has
`getOpenApiRequestSchema()` instead, judged over the request's values after each serialization style is
undone; a union interface has `OPENAPI_UNION_WIRE_SCHEMA`. Building checks nothing. A class with rules but
no wire schema — generated before 5.0 — is refused with "Regenerate the DTOs" ([UPGRADE-5.0](UPGRADE-5.0.md)).

A text value (query, path, header, cookie, form field) is read once, as the scalar the schema or a union
branch takes: `?u=7` for `oneOf: [{type: integer}, {enum: [red, blue]}]` is the integer 7, `?u=red` the
string; a list of union items in the query is read as a list. A union body is built as the member that
accepts it and holds the most of the sent keys.

### PHP extensions the services need

The runtime services read a DTO class's own source file for its `use` imports, with `PhpToken`, and
measure text with `mb_strlen()` and `ctype_*()`. So a project whose code runs them needs:

| Extension | Needed |
|---|---|
| `ext-tokenizer` | always — it has no polyfill. This package requires it since 5.3.7 |
| `ext-mbstring` | unless `symfony/polyfill-mbstring` is installed |
| `ext-ctype` | unless `symfony/polyfill-ctype` is installed |

The polyfills come with this package's Symfony dependencies, so they are there while the package is.
Two setups lose them: the generator in `require-dev` with production built `--no-dev`, and the services
copied into the project with `--runtime-services-directory`. Then the extensions have to be on the
production PHP, and a dependency analyser (`shipmonk/composer-dependency-analyser`,
`maglnet/composer-require-checker`) asks for them in the project's own `composer.json` — the copied
services are the project's code:

```json
"require": {
    "ext-ctype": "*",
    "ext-mbstring": "*",
    "ext-tokenizer": "*"
}
```

### `opcache.save_comments=0`

A generated DTO does not need its doc comments at run time: the item class of a list or map is read
from `getNormalizationMap()` (`metadata.arrayItemType`), not from the `@var` docblock, so it hydrates
and validates the same with `opcache.save_comments=0` (since 5.4.0). A HAND-WRITTEN DTO has only its
docblock to say what an `array` property holds. With comments discarded that is unknown, and the
deserializer throws a `LogicException` naming the class and property instead of building untyped,
unchecked items. Regenerate such a class, or keep `opcache.save_comments=1` (PHP's default).

## Request in, response out

```php
$deserializer = new DtoDeserializer();
$normalizer   = new DtoNormalizer();

// request: deserialize + validate in one step (throws one exception listing every schema violation)
$dto = $deserializer->deserialize($request, UserPostRequest::class);

// a top-level JSON array body (bulk endpoints) — and the operation's path or query parameters beside
// it, into their own class: a class of parameters only does not read the body, so a list there is fine
$params = $deserializer->deserialize($request, ItemsBulkPostQueryParams::class);
$items = $deserializer->deserializeCollection($request, Item::class);

// a stream of JSON values — NDJSON, JSON lines, a JSON text sequence — one value at a time
foreach ($deserializer->deserializeStream($request, TranscriptLine::class) as $lineNumber => $line) {
}

// one already-decoded JSON value, without a Request (batch endpoints, see below)
$item = $deserializer->deserializeValue($decodedElement, Item::class, '3');

// response: validate (the JSON it writes, by the class's wire schema) then normalize, or normalize
// alone when the data is already trusted — see "Not judging a request twice" for the opt-in
$payload = $normalizer->validateAndNormalizeToArray($dto);
$payload = $normalizer->toArray($dto);
$json    = $normalizer->toJson($dto);

// validation without normalizing — returns a list of messages, empty when valid
$errors = $normalizer->validate($dto);
```

A body that IS a union takes the union's own name: `deserialize($request, Pet::class)` builds the member
the discriminator names for a discriminated union's abstract class, and for a union interface matches
the body against the members the interface lists in `OPENAPI_UNION_CONSTRAINTS`, after judging the body by
`OPENAPI_UNION_WIRE_SCHEMA` — exactly as a property typed by the union is built. An unknown tag or a payload no member takes is a refusal like any other.
`deserializeCollection()` and `deserializeValue()` take the union the same way. A member of two such
unions redeclares the constant, which it would otherwise inherit from both interfaces (a fatal error at
load); each interface keeps its own. The constant is left out where the union is nested in another one
or a member is not a plain class (`oneOf: [$ref Circle, $ref Pet]`, `Pet` itself a union): such an
interface is reached through a property or a list item, and as a request body the generator warns that
nothing builds it. A union of a class and a VALUE (`oneOf: [$ref Circle, {type: string}]`) gets no class
at all — it is a value — so a body of it has nothing for `deserialize()` to build and is warned about
too; `deserializeValue($decodedBody, Circle::class . '|string')` builds the class member by type, without
the union's own keywords.

Errors are thrown as a `RuntimeException` whose message aggregates every violation, each naming the
OpenAPI rule that failed. The deserializer throws `ValidationFailedException` (a `RuntimeException`) and
writes one per line — `param "tags".0 length must be at least 3 characters.`, a body field named `param`
too, the body itself `Body` — and its `violations()` gives each failure as data: a
`ValidationError` code, the subject, the values the sentence names. `deserializeCollection()` and
`deserializeStream()` prefix each line with `Element <n>: ` / `Line <n>: `. `DtoNormalizer` prefixes
`DTO validation failed: ` and separates them with commas, naming the subject `field "tags".0`. The
sentences are worded your way by a `ValidationMessageTemplatesInterface` passed to
`new DtoValidator($templates)`, which `new DtoDeserializer($validator)` and `new DtoNormalizer($validator)`
take.

```php
use OpenapiPhpDtoGenerator\Contract\ValidationError;
use OpenapiPhpDtoGenerator\Contract\ValidationFailedException;
use OpenapiPhpDtoGenerator\Contract\ValidationMessageTemplatesInterface;

final class RussianTemplates implements ValidationMessageTemplatesInterface
{
    public function template(ValidationError $error): string
    {
        return match ($error) {
            ValidationError::Required => '%s: обязательное поле',
            ValidationError::Minimum => '%s: не меньше %s',
            default => $error->template(),   // the English sentence for the rest
        };
    }
}

$deserializer = new DtoDeserializer(new DtoValidator(new RussianTemplates()));

try {
    $dto = $deserializer->deserialize(request: $request, dtoClass: CreatePetRequest::class);
} catch (ValidationFailedException $refused) {
    $errors = [];
    foreach ($refused->violations() as $violation) {
        // $violation->error: ValidationError::Minimum, $violation->subject: 'param "age"', $violation->params: ['1']
        $errors[] = ['code' => $violation->error->value, 'field' => $violation->subject, 'message' => $violation->message()];
    }
    return new JsonResponse(['errors' => $errors], 422);
}
```

`$refused->getMessage()` is already in the templates' words; `$violation->message()` gives one failure in
the default ones, `$violation->message($templates)` in any others.

### Not judging a request twice (opt-in, 5.4.0)

`deserialize()` judges a JSON body by the class's wire schema before it builds anything, and
`validateAndNormalizeToArray()` / `validate()` judge the DTO again, as the JSON it writes. For a handler that
writes back the DTO it was handed, the second judgement is about 40 % of the time the runtime services take.
Hand one `DtoJudgedObjects` to both services and the normalizer takes the object the deserializer built as
judged:

```php
use OpenapiPhpDtoGenerator\Service\DtoJudgedObjects;

$judged       = new DtoJudgedObjects();          // one per container, beside the two services
$deserializer = new DtoDeserializer(judgedObjects: $judged);
$normalizer   = new DtoNormalizer(judgedObjects: $judged);

$dto = $deserializer->deserialize($request, PetPostRequest::class);
$payload = $normalizer->validateAndNormalizeToArray($dto);   // written, not judged again
```

What is skipped, and what is not:

- only the very object `deserialize()` returned for a JSON body the wire schema of that class accepted
  whole. A body some property of which a route attribute, the query or the form filled, a form or multipart
  body, a subtype a discriminator picked, `deserializeValue()`, `deserializeCollection()` and
  `deserializeStream()` note nothing;
- a nested DTO handed to the normalizer on its own, a `clone`, the copy a `with…()` returns, and every DTO
  the application built itself are judged in full, as without the option;
- only an object built losing nothing its wire schema judged. Building drops a key no `properties` declares
  (unless an `additionalProperties` schema keeps it) and writes a date in its own spelling (`Z` as
  `+00:00`), so the written body can be refused where the received one was accepted. Where the class's
  schema judges such a key — `minProperties`/`maxProperties`, `propertyNames`, an object `enum`/`const` or a
  `dependentSchemas` entry naming it — and `additionalProperties` is not set (or is `true`), the generator warns once per
  class (`Widget: minProperties: 1 counts keys the class does not declare …`), saying per keyword what the
  dropped key can do: fail the write-back (`minProperties`, an object `enum`/`const`, `dependentSchemas`) or
  only get the request refused (`maxProperties`, `propertyNames`). A `minProperties` the required keys reach
  on their own is not warned. Declare the keys, give
  `additionalProperties` a schema to keep them (`undeclaredProperties()`), or set it `false` to refuse
  them. Deserialization itself says nothing and keeps ignoring the key. The object is noted
  only when the class's wire schema, and every class schema it reaches, uses keywords from a safe list —
  `type`, `properties`, `required` (of keys its `properties` declare), `items` (one schema),
  `additionalProperties`, `allOf`, scalar `enum`/`const`, number and string bounds, `pattern`,
  `minItems`/`maxItems`, `uniqueItems` over plain scalars, `format`, a nullable `anyOf: [{type: null}, X]`
  and `oneOf`/`anyOf` among plain scalars, plus annotations — AND the accepted body held no key the build
  drops, at any depth. A string bound, `pattern`, `enum` or `const` beside `date`/`date-time`/`time`,
  `readOnly`/`writeOnly` (a request and a response are held to different `required` rules),
  `minProperties`/`maxProperties`, `dependentRequired`/`dependentSchemas`, `patternProperties`,
  `propertyNames`, `unevaluated*`, `oneOf`/`anyOf` over objects, `not`, `if`, `contains`, `prefixItems`,
  `default` or any keyword not on the list: the DTO is judged as it is written, as without the option;
- the registry is a `WeakMap`: a DTO leaves it when the application lets go of it, so a long-running worker
  keeps nothing, and two coroutines' objects never meet in it.

**The caveat: a change in place is not seen.** The generated `addItemTo…()` adders change a DTO without
making a new object, here or in a DTO nested in it. A DTO changed that way after `deserialize()` is written
unjudged. Call `$judged->forget($dto)` after changing one, or leave the option off where DTOs are changed
before they are written. Without the option nothing changes: every DTO is judged as it is written.

### Streams of JSON values: `itemSchema`

OpenAPI 3.2 describes a body that is a stream of JSON values by ONE value, with `itemSchema` in place of
`schema`:

```yaml
requestBody:
  content:
    application/x-ndjson:                 # also application/jsonl, application/json-seq
      itemSchema: { $ref: "#/components/schemas/TranscriptLine" }
```

The generator emits the value's class — the component's own, or for one written in place a class named
after the operation, `…PostRequestLine` (`…PostRequestRecord` for `json-seq`) — and
`deserializeStream()` reads the body from its stream, one value at a time: a 20 MB upload is never held
whole. Each value is cast and validated as one element of `deserializeCollection()` is, and comes keyed
by its line number (blank lines skipped, still counted) or, for `application/json-seq` (RFC 7464), its
record number. A value that is not JSON or does not fit stops the read — `Line 12: param "12".step is
required.` — after the values before it have been handed over, so wrap the loop in a transaction where
they must not count on their own. The same holds for a body that breaks off: only a confirmed end of the
stream ends the read, and a read that fails, times out or returns nothing before the end throws
(`The stream body could not be read: …`) — the partial line in hand is never a value. A JSON text
sequence is checked at its record boundaries as RFC 7464 asks: text before the first separator, and a
record that is a bare number, `true`, `false` or `null` without whitespace after it (`12` may be `123`
cut short), stop the read by their record number. The parameters beside it are read with `deserialize()` into their own
class, which leaves the body alone.

A list body whose items are written in place (`schema: {type: array, items: {type: object, …}}`) gets its
item class the same way since 4.0, named `…PostRequestItem`.

### Batch endpoints: accepting the good elements, reporting the bad ones

`deserializeCollection()` is all-or-nothing — it collects every element's error and throws them as one
exception, so a single malformed element fails the whole request. A batch endpoint that must answer
"element 3 was rejected, the rest were accepted" loops over the decoded body itself and takes one
element at a time with `deserializeValue()`:

```php
$elements = json_decode($request->getContent(), false);

$accepted = [];
$errors   = [];
foreach ($elements as $index => $element) {
    try {
        // Same cast one element of a collection body goes through: scalars, enums, dates,
        // nested DTOs, discriminator resolution. $index names the element in the message.
        $accepted[] = $deserializer->deserializeValue($element, Item::class, (string)$index);
    } catch (RuntimeException $e) {
        $errors[$index] = $e->getMessage();   // param "3".id must be of type integer.
    }
}
```

The third argument is what every error message names the value by; omit it and the message reads
`param "value"`. `$data` is a value produced by `json_decode($json, false)` — a `stdClass` for an
object, a list for an array, a scalar otherwise.

A missing required field reads `param "3".id is required.` — the same sentence as on a request (until
5.0 it read `Required parameter "3.id" not found in request.` though no `Request` was involved).

#### Element shapes the items schema knows and a bare type name does not

A DTO property infers `nullable` items and a `format: date` item type from its own schema. `$itemType`
and `$type` here are bare type names with no owning property, so nothing is there to infer from and the
two facts are passed in — without them a date-only element or a `null` element cannot be deserialized
at all:

```php
// items: {type: string, format: date}       — 'Y-m-d' for format: date, null (default) for date-time
$day = $deserializer->deserializeValue('2026-03-10', DateTimeImmutable::class, '3', false, 'Y-m-d');

// items: {type: integer, nullable: true}    — a null element is kept instead of being rejected
$maybe = $deserializer->deserializeValue(null, 'int', '3', true);

// the same two arguments on the all-or-nothing path
$days = $deserializer->deserializeCollection($request, DateTimeImmutable::class, false, 'Y-m-d');
$ints = $deserializer->deserializeCollection($request, 'int', true);
```

Both are opt-in and both default to the strict behaviour, so a call that omits them is unchanged.
`'Y-m-d'` narrows the cast rather than disabling it: `2026-13-99` still fails, and the message names
the narrowed format.

The declared return follows the nullable flag, so leaving it off keeps elements non-null for your
static analysis and turning it on makes it insist on a null check:

```php
$items = $deserializer->deserializeCollection($request, Item::class);        // array<int, Item>
$items = $deserializer->deserializeCollection($request, Item::class, true);  // array<int, Item|null>
```

Both arguments are on `DtoDeserializerInterface` as well as on the service, so the types behave the
same whichever you type-hint. That is why they are there: a conditional return needs the flag in
scope to condition on. Adding them was breaking for classes implementing the contract — see
[Upgrading](README.md#upgrading).

PSR-7 applications call `deserializeValue()` on `DtoDeserializer` directly — there is no
`deserializeValuePsr7()`, because the method takes an already-decoded value and no request, so there
would be nothing for the wrapper to convert.

## What sets this mode apart

### Presence tracking (PATCH / partial updates)

An optional property defaults to the `UnsetValue::UNSET` sentinel, so the DTO distinguishes
"the client did not send this key" from "the client sent `null`":

```php
if ($dto->isEmailProvided()) {
    $user->setEmail($dto->getEmail()); // only touch what was actually sent
}
```

An optional property with a schema `default` that does not admit null has the default as its constructor
default instead, and admits no null: `int|UnsetValue $page = 1`, `getPage(): int` — before 2.15.169
`int|UnsetValue|null` and `?int`. Passed as `UnsetValue::UNSET` it is left out of the written payload and
reads as the default. With `nullable: true` it stays `int|UnsetValue|null` and `?int`. A parameter with
such a default is `int $limit = 10`, `getLimit(): int`.

A parameter answers the same `isPageProvided()`: its location is fixed by the document, so "was it
sent" is the whole question. Whether a property is `required`, and where a request carries it, live in
`getNormalizationMap()` (`'required' => true`, `'in' => 'query'`). Only a name the document declares in
SEVERAL locations — `id` in the path and in a cookie, emitted as `$id` and `$idCookie` — also gets one
`is<Name>In<Location>()` per location, named after the wire name: `isIdInPath()`, `isIdInCookie()`.

Symfony mode answers the same question with
[`isXxxProvided()`](README.symfony.md#presence-tracking-patch--partial-updates), recorded by the
setter (or read off the value a `PropertyNormalizer` wrote); here it is a property of the object itself, and the DTO stays immutable.

### Binding parameters the way the spec says

The deserializer reads each property from the source the spec declares and applies the OpenAPI
serialization rules before casting:

| Spec | Behaviour |
|---|---|
| `in: path` / `query` / `header` / `cookie` | the property is read ONLY from that source (the `in` of its `getNormalizationMap()` row) |
| `deprecated` on a schema or an operation | the generated CLASS carries `@deprecated`, not only the property that declares it: a deprecated schema marks its own class, and a deprecated operation marks the request, parameter and response classes it produces (since 2.15.33) |
| a parameter's `content` in a media type the runtime cannot decode | generation warns. Only JSON media types are decoded for a parameter, plus `application/x-www-form-urlencoded` for `in: querystring`; anything else emits a class the deserializer cannot fill |
| a Path Item written as `$ref` | resolved from `#/components/pathItems/<name>` or `#/paths/<escaped path>`; keys the referencing item declares itself win. An EXTERNAL path item reference is refused with a message saying so — valid OpenAPI, not implemented here (since 2.15.32) |
| a callback written as `$ref` | resolved from `components.callbacks` and generated like an inline one, named after the callback's name in the operation (since 2.15.32) |
| a path template disagreeing with its `in: path` parameters | generation warns, three ways: a `{placeholder}` no parameter declares, a parameter no placeholder mentions, and a path parameter not marked `required: true`. The emitted class is unchanged — a path parameter is required whatever the document says — so this catches, for instance, `{?name}` (RFC 6570 query expansion, which `paths` does not use) before the first request does. Since 2.15.35 |
| two parameters sharing a NAME in different locations | both are emitted: the first keeps the plain property name, each later one takes its location as a suffix (`id`, `idQuery`, `idHeader`) and keeps the wire name in its alias, so all of them still read the field `id` from their own source. Since 2.15.34 — before it, the later declaration silently overwrote the earlier |
| `parameters` on the PATH ITEM | apply to every operation of that path, merged with the operation's own; the operation overrides by (name, in) and the overridden parameter keeps its position. A `$ref` to `components.parameters` resolves on either level. Since 2.15.32 — before it, a path-level parameter never reached the generated class |
| `style` + `explode` (`form`, `simple`, `matrix`, `label`, `spaceDelimited`, `pipeDelimited`, `deepObject`) | the raw string is split accordingly (`getParameterStyles()`) |
| an array with `style: form, explode: true` (the DEFAULT for a query array) | the repeated key is collected: `?ids=1&ids=2` is `[1, 2]`, `?ids=1` is `[1]`, `?ids=` is `[]`. PHP's own `?ids[]=1&ids[]=2` keeps working. A SCALAR parameter is not collected — `?page=1&page=2` is 2, as `parse_str()` has it |
| the same array in an `application/x-www-form-urlencoded` BODY | collected the same way, from the raw body: `tags=a&tags=b` is `['a', 'b']` (since 2.15.28). A MULTIPART body is not — its parts are not `&`-separated pairs, and a field PHP collapsed there still reports `must be of type array` rather than silently becoming a one-element array |
| `allowReserved` | literal `+` and reserved characters are preserved in the raw query string |
| `allowEmptyValue: false` | an empty value is rejected; `true` and silence both accept it |
| an empty value of an OPTIONAL query parameter (`?tint=`) | where the empty text is no value of it — an enum, a number, a boolean, a date (5.3.2), a string with a `format`, a `pattern` or a `minLength` (5.3.3) — it is a parameter not sent, as a form's empty filter means, and one with a `default` takes it; any other string keeps `""`, a list is `[]`; where `allowEmptyValue` is stated it decides: `false` refuses the empty value, `true` keeps it as a value |
| `in: querystring` (OAS 3.2) | the whole raw query string is decoded per its single `content` media type |
| `content: {application/json: …}` on a parameter | the JSON string is decoded before validation and casting |
| Encoding Object on a multipart body | a JSON part is decoded, a `style`-carrying part is split |
| several media types on one operation | each INLINE schema gets its own class. `application/json` (or any `+json`) keeps the plain name — `ThreePostRequest` — and the rest take a suffix from their subtype: `ThreePostRequestXml`, `ThreePostRequestForm`, `Three200Csv`. With no JSON among them the first one keeps the plain name. A media type whose schema is a `$ref` emits no per-operation class at all; the component's own class is the payload. Since 2.15.30 — before it, every media type resolved to one name and the document's last one silently won |

Laravel route parameters (`/users/{id}`) resolve automatically; see below.

### readOnly / writeOnly, enforced

`DtoNormalizer` drops `writeOnly` fields from the response, and `DtoDeserializer` ignores a
`readOnly` value coming from the client: the property is not filled from it. Nothing to configure. Since 5.0 `DtoNormalizer::validate()` judges the
JSON it writes, by the class's wire schema with `writeOnly` properties not required: a `required` field
the response writes no value for is an error there, and a key the class does not hold is neither written
nor counted. (In Symfony mode the same keywords
become serialization groups the application has to pass — see
[the Symfony guide](README.symfony.md#serialization-groups-readonly--writeonly).)

A `readOnly` property is **response-only**, including when the document lists it under `required` —
OpenAPI puts that requirement on the response alone, so a request may omit it. Its constructor
parameter therefore carries the `UnsetValue` sentinel and sits after the required ones, which means
**construct these DTOs with named arguments**: a `readOnly` property declared before a required one
moves behind it, and positional code binds different arguments than it used to (since 2.15.29 — before
it, such a class could not be deserialized at all). `'required'` in `getNormalizationMap()`, the key in `toArray()` and the
`validate()` verdict are unchanged: the requirement still holds, on the response.

Since 2.15.36 **every mode reads it this way.** Until then the rule was runtime-only, and the other
four emitted the property as plainly required — which made laravel throw a `TypeError` on every
hydration and left symfony unable to denormalize the class at all. Each expresses "absent from a
request" the way it already expresses an optional key: symfony fills the property through its setter,
laravel and yii3 type it nullable, laravel-data types it `int|Optional`.

### Dates, and containers of dates

`format: date` / `date-time` is a `DateTimeImmutable` — wherever it sits and however the document
spells it: a plain property, `allOf: [{format: date}]`, a `oneOf` / `anyOf` branch, `type: [string,
null]`, an item of a list or a value of a map. The getter hands back the object (since 3.0; before it the
plain spelling's getter returned the formatted string and a `getXAsDateTime()` twin returned the object,
while a wrapped spelling of the same schema already returned the object):

```php
$dto->getOn();               // DateTimeImmutable — `format: date`
$dto->getAt();               // DateTimeImmutable — `format: date-time`, sub-seconds kept

// items: {type: string, format: date}
$dto->getDates();            // [DateTimeImmutable, DateTimeImmutable]

// additionalProperties: {type: string, format: date}
$dto->getDatesByDay();       // ["mon" => DateTimeImmutable]
```

The wire form is the schema's: `toArray()`, `toJson()` and `DtoNormalizer` write `"2026-03-10"` for a
`date` and `"2026-03-10T12:00:00.123456+03:00"` for a `date-time` (precision preserved), per item for a
container, keys kept for a map. Reading stays as lenient as before. Whether the items of a container
really are dates depends on the mode — see
[Temporal container items](README.support-matrix.md#temporal-container-items).

### Containers inside containers

A container nested in another container is where materialization stops: no DTO and no enum class is
synthesized below the first level of items, and nothing casts a value there. The declarations say so
rather than promising otherwise:

| schema two containers deep | declared |
| --- | --- |
| array of arrays of scalars | `array<array<int>>` |
| array of maps of scalars | `array<array<string, string>>` |
| map of arrays / map of maps | `array<string, array<string>>` / `array<string, array<string, int>>` |
| `format: date` / `binary`, or an `enum` | `array<array<string>>` |
| `type: number` | `array<array<float\|int>>` |
| a `$ref` to a CONTAINER component | the container it aliases — `array<array<string>>` |
| a `$ref` to an OBJECT | that component's DTO — `array<array<Tag>>` |

Each row is what the property really holds. A date and an enum member are the plain string the payload
carried — one level up they become a `DateTimeImmutable` and an enum case, here nothing converts them.
`type: number` is both an int and a float, because JSON decides per value.

The object row names its class because, as of 2.15.7, the value IS that class. It arrived as the
`stdClass` `json_decode()` produced until then, and naming it would have been a docblock the value
never honoured.

The VALUES are still checked, by the emitted constraints rather than by the PHP types: a scalar keeps
its type, bounds and pattern at any depth, an enum's members are checked, and an object is checked
against the component it references — `required`, property types and bounds, and that it is an object
at all. HYDRATION reaches two levels down too, in all four spellings — list of lists, list of maps,
map of lists, map of maps. THREE levels down it stops, and the declaration says `mixed` there.

### Free-form objects

`{type: object}` with no `properties` — and its longer spelling `{type: object, additionalProperties: true}`
— becomes `array<string, mixed>` and keeps whatever the client sent, at property level, inside
`items`, and through a `$ref` to such a component.

A property with NO schema at all (`{}`, or `true`) is `mixed` and holds any JSON value as decoded: a
JSON object stays a `stdClass`, so `{}` and `{"0":"x"}` round-trip as objects, and `null` is accepted
whether the property is required or not — `{}` asserts nothing about it. Whatever else the schema
states (`enum`, `const`, `not`) is still checked.

## Framework-agnostic deserialization (PSR-7)

`deserialize()` accepts a Symfony `Request` — which also covers **Laravel** (its
`Illuminate\Http\Request` extends the Symfony one). Laravel route parameters (`/users/{id}`) are
bridged automatically: `deserialize()` reads them from `$request->route()->parameters()` when
present, so path params resolve with no extra wiring. For any other stack (Slim, Mezzio, Laminas,
Yii3, …) that speaks **PSR-7**, use `DtoDeserializerPsr7`: it converts a PSR-7
`ServerRequestInterface` into a Symfony `Request` via the official
[`symfony/psr-http-message-bridge`](https://github.com/symfony/psr-http-message-bridge) and
delegates to the core deserializer.

```php
use OpenapiPhpDtoGenerator\Service\DtoDeserializerPsr7;
use Psr\Http\Message\ServerRequestInterface;

/** @var ServerRequestInterface $request */
$deserializer = new DtoDeserializerPsr7();

// Single object body:
$dto = $deserializer->deserializePsr7($request, UserPostRequest::class);

// Top-level JSON array body (bulk endpoints):
$items = $deserializer->deserializeCollectionPsr7($request, Item::class);

// A stream of JSON values, read from the PSR-7 body with read() until eof(), one value at a time —
// a body with no PHP resource behind it (a PumpStream) included; the body is never detached:
foreach ($deserializer->deserializeStreamPsr7($request, TranscriptLine::class) as $line) {
}

// …carrying the two items-schema facts, exactly as on the Symfony path:
$days = $deserializer->deserializeCollectionPsr7($request, DateTimeImmutable::class, false, 'Y-m-d');
```

There is no `deserializeValuePsr7()`. Every method here exists to convert a PSR-7 request into a
Symfony one, and `deserializeValue()` takes an already-decoded value and no request at all — call it
on `DtoDeserializer` directly.

Path parameters are read from PSR-7 request attributes (`$request->withAttribute('id', …)`), where
routers typically place them — the bridge carries them over to the Symfony request.

PSR-7 support requires the bridge in your project:

```bash
composer require symfony/psr-http-message-bridge
```

When vendoring the runtime into your project (`--runtime-services-directory`), pass `--with-psr7` to
also copy `DtoDeserializerPsr7` alongside the other runtime services.

### Laravel

`Illuminate\Http\Request` is a Symfony `Request`, so the core `DtoDeserializer` takes it directly —
body, query, headers, cookies and uploaded files all work, and `/users/{id}` route parameters are
bridged automatically. No PSR-7 conversion or extra package needed.

```php
use Illuminate\Http\Request;
use OpenapiPhpDtoGenerator\Service\DtoDeserializer;

class UserController
{
    public function store(Request $request)
    {
        // route params (/users/{id}), query, JSON body, headers, cookies and files all resolve.
        $dto = (new DtoDeserializer())->deserialize($request, UserPostRequest::class);
        // ... use $dto
    }
}
```

## Long-running servers (FrankenPHP worker, RoadRunner, Swoole)

A worker serves request after request from one PHP process, and Swoole runs several requests of one
process as coroutines, so whatever a request leaves in static state the next one — or a concurrent one —
sees. 3.0 keeps nothing of a request there.

**What is static: metadata caches, nothing else.** The runtime services hold fourteen static caches
(`DtoClassMetadata`, `DtoScalarCasting`, `DtoNormalizer`, `DtoServiceSupport`; before 5.4.0 they sat in
`DtoDeserializer` and `DtoValidator`, which hold none now), and `DtoVerdict` its one immutable "accepted"
and "not applied" verdict, which carry no failure and nothing of a request. Each is keyed by a class, an
enum, a declared type name, a DTO source file or a `pattern` the document wrote, and holds what is derived
from it alone: reflection, field maps, the emitted constraint literals, enum cases, compiled regexes. None
is keyed by or holds a request value, so they stop growing once every class and pattern has been seen —
their size is bounded by your API, not by traffic. The decoded body, the errors and the DTO being built
are local to each call.

**Why that is safe in a sequential worker.** The same class gives the same entry whichever request
asked first, so a warm cache answers exactly as a cold one. One `DtoDeserializer` / `DtoNormalizer` from
the container serves every request: what a call keeps while it runs (whether it decoded the body itself,
the open union trials) lives on a private copy of the deserializer made for that call, and the
validator's own per-call record is saved and restored in a `finally`.

**Why it is safe in coroutines.** A coroutine switches only at I/O. The services read the request they
are handed and do one file read of their own: a generated class's source, for its `use` imports, the
first time a class whose item type names a class is met — once per class per process. A cache entry
is computed and stored without a switch in between, and two coroutines that both miss compute and store
the same value, so there is no lost update and no lock. The per-call copy above is what makes the one
read harmless: before 3.0 the call state sat on the shared instance, so a request that started while
another waited on that read and outlived it went on with the state the other one put back — a JSON `[]`
for an object was taken for `{}`. `tests/Runtime/CoroutineInterleavingTest` replays that with fibers.

**Request notes live in the DTO.** What the deserializer learns about a body that the typed fields cannot
hold — a `{}` that a list-or-object field holds as `[]`, the undeclared keys a use-site `required` asks
for — is kept on the DTO itself (`receivedJsonObjects`, `receivedUndeclaredKeys`) since 3.0. 2.x kept
them in static `WeakMap`s keyed by the DTO: freed with it, but process-wide state all the same. A `clone`
carries the notes along now.

**The generated classes.** A DTO of any mode declares no static property — with these exceptions: a
Laravel or laravel-data DTO has `private static bool $openApiJsonShapesKnown` and (5.0)
`$openApiScalarsFromStrings`, and a symfony / yii3 JSON request body class, through its `OpenApiWireValidation` trait, has
`$openApiWireJsonShapesKnown` and `$openApiWireRootClass`. Each is set only around the judge's pure-CPU pass — no I/O, no callback
— lowered in a `finally`, and the errors are reported after it is down (reporting reaches the
translator, which may load a file). Before 3.0 it stayed up while the errors were reported, so a
coroutine switch there let another request lower it and the first one judge the rest of its payload with
the shapes unknown. Symfony and yii3 DTOs are plain data; their framework's services do the rest.

**Enforced by two tests.** `tests/Runtime/StaticStateGuardTest` reads the runtime services and contracts
and the generated output of every golden snapshot (every mode, corpus and profile) and fails on a static
property or a function-local `static $x` that its allow-list does not name, each entry with its one-line
reason. `tests/Runtime/LongRunningProcessTest` serves 1500 interleaved requests — valid and refused, `{}`
and `[]`, `null` and absent, undeclared keys, a discriminated union, dates, an enum, a map of objects,
query and path parameters — in one process through the runtime services, the real Symfony serializer and
validator, and Laravel's validator, with the services built once; every outcome must equal a fresh
process's answer to the same request, the caches must not grow after the first pass, and the heap must
stay within 128 KB.

## Trade-offs

- The DTOs depend on this package at runtime (or on a vendored copy of the services — see
  `--runtime-services-directory`).
- Validation failures are one aggregated exception, not a `ConstraintViolationList`. A Symfony
  application that wants violations should use [Symfony mode](README.symfony.md).
- A map normalizes to `stdClass` so it always encodes as a JSON object — an empty one as `{}`,
  inside a list included.
- A JSON body is read under `application/json` and any structured-suffix type built on it —
  `application/merge-patch+json`, `application/hal+json`, `application/vnd.acme.v1+json`.
- An uploaded file beats a query string of the same name; everywhere else the source order is
  path → body → query → files → form. Whatever source fills a body property, the property's schema judges
  the value: a request attribute (a path placeholder, a route parameter) named like a body property
  replaces the body's value and is checked as that property, and a query value or a form field read
  beside a JSON body is checked as the body's own would be — its text read as the scalar the schema asks
  for, while the JSON body's own values stay JSON to the same schema, a root `oneOf`, `anyOf`, `not` or
  `if`/`then`/`else` included. Before 5.3.14 such a value was built unchecked for a class declared as
  JSON beside a form media type, and a request attribute for every class. A class whose body the
  document declares as JSON only reads the JSON body and request attributes, never the query, the form
  fields or uploads.
- A discriminator's tag is read where the tag property is filled from, in the same order: a request
  attribute `kind=car` beside the body `{"kind": "bike", …}` builds and judges a `Car`, the tag the
  object holds, and the body is still judged whole as the `Bike` its own tag names. Before 5.3.14 the
  subclass was picked off the body and a `Bike` was built holding `car`.
- `toJson()` leaves forward slashes alone, so a URL reads `https://example.com/a` in the encoded
  string. `json_encode()` escapes them by default; this package does not, here or anywhere else it
  writes JSON. `DtoNormalizer::toJson()` since 2.15.17, the DTO's own `toJson()` and `__toString()`
  since 2.15.26. Anything matching on the escaped spelling from those releases or earlier needs
  updating — the DECODED value is unchanged.
- An empty DTO encodes as `{}`, never `[]` — a DTO is a `type: object`, and PHP cannot tell the empty
  object from the empty array. `toArray()` keeps the honest PHP view and still returns `[]`; every
  JSON exit casts. `DtoNormalizer::toJson()` and `validateAndNormalizeToJson()` since 2.15.27, the
  DTO's own exits from the start.
- The per-class caches are static and filled without locking — safe on a long-running server, see
  [Long-running servers](#long-running-servers-frankenphp-worker-roadrunner-swoole).

The schema semantics every mode shares (list vs object, branch order in `oneOf`/`anyOf`,
`unevaluated*`, `content*`, `$defs`, extended formats) are in
[Validation Notes](README.validation.md).

### Cyclic objects during normalization

`DtoNormalizer` rejects cyclic object graphs with a `RuntimeException`, including `stdClass` values
inside free-form fields and arrays. The same object may appear in separate sibling branches; that is
not a cycle and is serialized normally. This guard concerns objects constructed by application code:
JSON input cannot itself contain object references.
