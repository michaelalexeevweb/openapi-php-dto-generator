# OpenAPI PHP DTO Generator

[![MIT License](https://img.shields.io/badge/license-MIT-green.svg)](https://github.com/michaelalexeevweb/openapi-php-dto-generator/blob/master/LICENSE)
[![CI](https://github.com/michaelalexeevweb/openapi-php-dto-generator/actions/workflows/ci.yml/badge.svg)](https://github.com/michaelalexeevweb/openapi-php-dto-generator/actions/workflows/ci.yml)
[![Latest Version](https://img.shields.io/packagist/v/michaelalexeevweb/openapi-php-dto-generator)](https://packagist.org/packages/michaelalexeevweb/openapi-php-dto-generator)
[![PHP Version](https://img.shields.io/packagist/php-v/michaelalexeevweb/openapi-php-dto-generator)](https://packagist.org/packages/michaelalexeevweb/openapi-php-dto-generator)
[![Total Downloads](https://img.shields.io/packagist/dt/michaelalexeevweb/openapi-php-dto-generator)](https://packagist.org/packages/michaelalexeevweb/openapi-php-dto-generator)

### Your OpenAPI document, enforced by the PHP it generates.

Point it at an OpenAPI 3.0 / 3.1 spec. Get immutable, strictly-typed PHP 8.3 DTOs whose **generated code
enforces the schema, not just the types** — `oneOf`, `minimum`, `pattern`, `format`,
`unevaluatedProperties` and the rest of a broad, tested vocabulary — for Symfony, Laravel,
`spatie/laravel-data`, Yii3, or standalone.

Generate DTOs from OpenAPI, deserialize a Symfony `Request` or any PSR-7 request straight into them,
validate incoming HTTP requests against the OpenAPI schema, and normalize back to arrays or JSON — one
package, and no spec parsing at runtime. **[How it works](https://github.com/michaelalexeevweb/openapi-php-dto-generator/blob/master/README.pipeline.md)**
draws it: read, judged by one schema, then built.

- **In:** an OpenAPI 3.0 / 3.1 document, YAML or JSON.
- **Out:** one PHP class per schema — from `components.schemas` **and** from each operation's request
  body, parameters (path, query, header, cookie) and inline response bodies. An operation's parameters
  go to ONE class, `<Operation>QueryParams`, whatever their location — the name is historical, and its
  docblock lists the locations it holds (Symfony mode: the query alone).
- **Request bodies it reads:** JSON (`application/json`, any `+json`), forms
  (`application/x-www-form-urlencoded`, `multipart/form-data` with files), and since 4.0 streams of JSON
  values described by OpenAPI 3.2's `itemSchema` (`application/x-ndjson`, `application/jsonl`,
  `application/json-seq`). Plain text and binary bodies (`text/plain`, `application/octet-stream`, …) are
  yours to read whole — there is nothing to build a DTO from. XML, YAML, CSV, Protobuf and MessagePack
  are not read.
- **Use it for:** server-side request DTOs, PATCH-safe presence, response normalization.
- **Not for:** generating an API client or SDK — see [what it does not do](#what-it-does-not-do).
- **Start with:** `runtime` mode, the default. Reach for a framework mode only when you want that
  framework's own validation output.

```bash
composer require michaelalexeevweb/openapi-php-dto-generator:^5.4.0
```

---

## 60 seconds

This document:

```yaml
components:
  schemas:
    UserPostRequest:
      type: object
      required: [email]
      properties:
        email:    {type: string, format: email}
        age:      {type: integer, minimum: 18}
        nickname: {type: [string, 'null']}
```

Through this command:

```bash
php vendor/michaelalexeevweb/openapi-php-dto-generator/bin/console openapi:generate-dto \
  --file=openapi.yaml --directory=src/Generated --namespace='App\Generated'
```

Becomes this class — an optional property defaults to a sentinel, not to `null`, which is what keeps
"absent" and "sent as `null`" apart:

```php
final class UserPostRequest implements GeneratedDtoInterface, Stringable
{
    public function __construct(
        private readonly string $email,
        private readonly int|UnsetValue|null $age = UnsetValue::UNSET,
        private readonly string|UnsetValue|null $nickname = UnsetValue::UNSET,
    ) { /* … */ }

    public function getEmail(): string { /* … */ }
    public function getAge(): ?int { /* … */ }
    public function getNickname(): ?string { /* … */ }
    public function isNicknameProvided(): bool { /* … */ }   // was the key sent at all?
}
```

Which you use like this:

```php
// IN — the HTTP request becomes a typed DTO, or this throws with every problem at once.
$input = (new DtoDeserializer())->deserialize($request, UserPostRequest::class);
$user = $users->find($id);

$user->setEmail($input->getEmail());          // required by the document, so always there

// A PATCH must touch only what the client actually sent, and `null` IS something the client can
// send — it clears the nickname. `!== null` cannot tell those two apart; the presence check can.
if ($input->isNicknameProvided()) {
    $user->setNickname($input->getNickname()); // may be null, and that is the point
}

// OUT — the JSON the response DTO writes is checked against its own schema before it is returned, so
// a broken response fails here rather than at the client.
$responseBody = (new DtoNormalizer())->validateAndNormalizeToArray(
    new UserResponse(email: $user->getEmail(), nickname: $user->getNickname()),
);
```

And which answers like this — the messages below are the real output, not a paraphrase:

| request body | `getNickname()` | `isNicknameProvided()` |
|---|---|---|
| `{"email":"a@b.test"}` | `null` | **`false`** — the key never came |
| `{"email":"a@b.test","nickname":null}` | `null` | **`true`** — the client sent `null` on purpose |
| `{"email":"a@b.test","nickname":"neo"}` | `"neo"` | `true` |

Same getter, different answer: that distinction is what a PATCH endpoint needs and what a plain `?string`
cannot express. And when the document is not satisfied:

| request body | error |
|---|---|
| `{"age":30}` | `param "email" is required.` |
| `{"email":"nope","age":12}` | `param "email" must match format email.`<br>`param "age" must be greater than or equal to 18.` |

`format: email` and `minimum: 18` are enforced by code the generator wrote, and both problems are
reported together rather than one at a time.

<sub>The presence accessor is `isNicknameProvided()` in runtime, symfony, laravel and yii3. laravel-data
needs none — there the property's own type is `string|null|Optional`.</sub>

Add `--mode=symfony|laravel|laravel-data|yii3` to get the same enforcement in your framework's own
shape instead.

A document that `$ref`s schemas in other files gets their classes too. To choose where those land,
`--ref` takes one mapping per value — `<referenced file or directory>=<output directory>=<namespace>`:

```bash
php vendor/michaelalexeevweb/openapi-php-dto-generator/bin/console openapi:generate-dto \
  --file=specs/api/orders.yml --directory=src/Generated/Orders --namespace='App\Generated\Orders' \
  --ref='specs/shared=src/Generated/Shared=App\Generated\Shared'
```

The key may be a mask — `--ref='specs/*/common=src/Generated/{1}/Common=App\Generated\{1}\Common'` maps
every module's `common` directory at once.

A `--file` mask generates many documents in one run — `--file='specs/*/api.yml' --directory='src/Generated/{1}'`
— and `--only` / `--exclude` generate part of one, always with every class the kept ones need.

[Every CLI option, external `$ref` placement, and how to vendor the runtime services →](https://github.com/michaelalexeevweb/openapi-php-dto-generator/blob/master/README.cli.md)

---

## Why this one

Seven PHP tools that read an OpenAPI document were downloaded and run on the **same spec** with the
**same payloads** — an eighth, `php-collective/dto`, generates from its own XML config and never saw the
spec, so it is [reported separately](https://github.com/michaelalexeevweb/openapi-php-dto-generator/blob/master/README.comparison.md)
and holds no cell here. Nothing below is quoted from anyone's README — every cell is a verdict the tool
actually returned, on the versions and date named there.

| enforced on the payload | `minimum` / `maximum` | `pattern` | `format` | `oneOf` | builds a typed object |
|---|:--:|:--:|:--:|:--:|:--:|
| JanePHP `open-api-3` 8.1.1, `validation: true` | ❌ | ❌ | ❌ | ❌ | ✅ |
| OpenAPI Generator 7.26 — `php-symfony`, `php-dt`, `php-nextgen` | ❌ | ❌ | ❌ | ❌ | ✅³ |
| `maxbeckers/php-openapi-generator` 1.0.0 | ❌ | ❌ | ❌ | ❌ | ✅ |
| `ensi/laravel-openapi-server-generator` 4.0.5 | ❌ | ❌ | partly⁴ | ❌ | ❌ |
| `wol-soft/php-json-schema-model-generator` 0.26.2 | ✅ | ✅ | ❌⁵ | ✅ | ✅ |
| `onmoon/openapi-server-bundle` 6.0.0² | ✅ | ✅ | ✅¹ | ✅ | not run⁶ |
| `league/openapi-psr7-validator` 0.24² | ✅ | ✅ | ✅¹ | ✅ | ❌ |
| **this library** | **✅** | **✅** | **✅** | **✅** | **✅** |

<sub>¹ everything except `uri-template`. ² at runtime: league generates no code at all, and onmoon's
generated server hands every request to league 0.22. Every other row is enforced by the code the tool
generated. ³ not `php-symfony` on a `oneOf` property: it becomes an empty class, so the object cannot be
built from the payload and even the baseline does not get through. ⁴ `uuid`, `email`, `date` and a few
more become Laravel rules; `uri` does not — ensi knows only its own spelling, `url`. ⁵ none built in: on
the first `format` it meets, generation stops with `Unsupported format`, and each one has to be written by
the user. ⁶ the DTOs need a booted Symfony kernel to generate and were not built for this comparison.</sub>

**Most generators in the set check the type at most, and stop there** — and two do not even hold
presence: maxbeckers fills a missing required key with `''` or `0`, and `php-symfony` cannot tell an absent
key from `null`. Two do more, each with a catch. wol-soft emits bounds, `pattern` and `oneOf` as code, as
this library does, but ships no `format` and refuses to generate a schema that uses one. onmoon enforces
what league enforces because it *is* league at runtime — it caches the parsed document rather than
re-reading it, but every check is still league walking the spec, with league's `uri-template` gap and
league's messages. This is the only one in the set that emits every check as code,
`format` included.

On real payloads that means `code: 5` against `minimum: 10` is refused here and accepted by Jane; a
malformed `uri-template` is refused here and accepted by both Jane and league; and where league answers
`Keyword validation failed: Data must match exactly one schema`, this answers
`param "code" must match format uuid.`
**[Every payload, every verdict, the versions, and where we are behind →](https://github.com/michaelalexeevweb/openapi-php-dto-generator/blob/master/README.comparison.md)**

### Three things that only fall out of generating the checks

- **Nothing is parsed at boot.** The spec is compiled into PHP array literals inside the generated
  class — `getOpenApiSchema()` and `getConstraints()` in runtime, constants in the framework modes.
  `league` re-reads the YAML in every PHP process — **21.8 ms** before it answers the first request. Here
  that cost does not exist.
  [Performance →](https://github.com/michaelalexeevweb/openapi-php-dto-generator/blob/master/README.performance.md)
- **PATCH is expressible.** "Absent" and "sent as `null`" stay different values — a sentinel, an `Optional`
  member, or an uninitialised typed property, depending on the mode. OpenAPI Generator makes every property
  nullable with `= null`, so the two collapse into one and a partial update cannot be written correctly.
- **An undiscriminated `anyOf` stays honest.** You get an interface plus one class per branch. Runtime mode
  builds the branch the payload matches; a mode whose framework cannot build an interface warns at
  generation time instead. Others flatten the branches into a single class — where
  a cat carrying `bark` passes — or drop the property to `mixed`.

### Fast, because the checks are emitted code

`bin/benchmark` with 5.0.0, PHP 8.5, opcache off, 20 000 iterations, median of six runs, same schema and
payload in every mode (round trip = bind + validate + normalize):

| | bind | validate | normalize | round trip |
|---|---:|---:|---:|---:|
| runtime | 0.0660 ms | **0.0431 ms** | 0.0051 ms | **0.1142 ms** |
| symfony | 0.1244 ms | 0.0476 ms | 0.0437 ms | 0.2157 ms |
| laravel (`FormRequest`) | **0.0018 ms** | 0.1211 ms | **0.0011 ms** | 0.1240 ms |
| laravel-data | 0.0483 ms | 0.2070 ms | 0.0202 ms | 0.2755 ms |
| yii3 | 0.0757 ms | 0.1211 ms | 0.0073 ms | 0.2041 ms |

Up to 4.x most of the time in both Laravel modes was `illuminate/validation` walking the rule array. 5.0
writes no Laravel rules for a component any more — one generated judge — and validates 4–6× faster there
than 4.0.4 on the same machine ([5.0 vs 4.0.4](https://github.com/michaelalexeevweb/openapi-php-dto-generator/blob/master/README.performance.md#50-vs-404)).
All five round trips are within ~2.5× of each other.
[Full numbers, and the benchmark to re-run them →](https://github.com/michaelalexeevweb/openapi-php-dto-generator/blob/master/README.performance.md)

---

## Five modes

All five enforce the same **schema validation** vocabulary, except where a framework's serializer or
hydrator decides first — a closed object in symfony and yii3, a loose `date-time` in symfony; the
[support matrix](https://github.com/michaelalexeevweb/openapi-php-dto-generator/blob/master/README.support-matrix.md#what-each-framework-decides-first)
lists each one. With `--wire-validation` symfony and yii3 generate `validateOpenApiBody()`, the runtime judge for a JSON
body as sent, which an application runs before the framework builds anything and which closes most of
those rows — `42.0` refused by Symfony's serializer is one it cannot.
What differs is everything around it: who validates, what the errors look like, what you install, and
**how much of the REQUEST the document still governs**.

| Mode | What it emits | Needs | Errors arrive as |
|---|---|---|---|
| **[runtime](https://github.com/michaelalexeevweb/openapi-php-dto-generator/blob/master/README.runtime.md)** *(default)* | immutable DTO + this library's validator / normalizer / deserializer | this package | one aggregated exception |
| **[symfony](https://github.com/michaelalexeevweb/openapi-php-dto-generator/blob/master/README.symfony.md)** | plain DTO with `#[Assert\*]`, `#[SerializedName]`, `#[Groups]` | `symfony/validator` + `symfony/serializer` | `ConstraintViolationList`, 422 via `#[MapRequestPayload]` |
| **[laravel](https://github.com/michaelalexeevweb/openapi-php-dto-generator/blob/master/README.laravel.md)** | plain DTO + a `FormRequest` carrying `rules()` | nothing beyond the framework | the framework's own 422 error bag |
| **[laravel-data](https://github.com/michaelalexeevweb/openapi-php-dto-generator/blob/master/README.laravel-data.md)** | one `Data` class per schema, `Optional` for presence | `spatie/laravel-data` | the framework's own 422 error bag |
| **[yii3](https://github.com/michaelalexeevweb/openapi-php-dto-generator/blob/master/README.yii3.md)** | one `AbstractInput` per schema, `yiisoft/validator` attributes | `yiisoft/validator` + `yiisoft/hydrator` + `yiisoft/hydrator-validator` + `yiisoft/input-http` | a `Result` your action reads |

**Request binding is not the same in every mode, and that is the one difference worth knowing before you
choose.** A framework mode hands binding to its own serializer or hydrator, which has already decided what
the payload is before any generated code runs:

| | runtime | symfony | laravel | laravel-data | yii3 |
|---|:--:|:--:|:--:|:--:|:--:|
| parameter sources — `path` / `query` / `header` / `cookie` | ✅ | ➖ query; path via `--symfony-path-params` | ➖ query, path, header, cookie via the FormRequest | ➖ query; path off the route | ➖ body, query, path only |
| `style` / `explode` / `allowReserved` / `allowEmptyValue` | ✅ | ➖ a query list's `style` / `explode`; not a repeated key | ➖ form, pipe, space delimiters for query and path | ➖ form, pipe, space delimiters for query | ❌ |
| multipart `encoding` | ✅ | ❌ | ❌ | ❌ | ❌ |

**Rule of thumb.** Not sure? Take **runtime** — it is the default, it needs no framework, and it is the
only mode where the REQUEST itself follows the document. Take **symfony** or **laravel** when you want
plain DTOs your framework owns and errors in the shape it already speaks. Take **laravel-data** or
**yii3** when your application already runs that package.

There are further divergences, most deliberate and a few limits of the framework component that owns the
step, each pinned by a test that names its cause.
They are written down rather than left to be discovered:
**[the support matrix](https://github.com/michaelalexeevweb/openapi-php-dto-generator/blob/master/README.support-matrix.md)**
gives the keyword-by-keyword answer per mode and lists what is not generated in any of them. It is derived
from the parity test suites, so a row that stops being true fails a test.

---

## Documentation

| | what is in it |
|---|---|
| [How it compares](https://github.com/michaelalexeevweb/openapi-php-dto-generator/blob/master/README.comparison.md) | eight tools downloaded and run, the seven OpenAPI ones on the same spec and payloads |
| [Support matrix](https://github.com/michaelalexeevweb/openapi-php-dto-generator/blob/master/README.support-matrix.md) | every keyword per mode, every divergence, what is out of scope |
| [Performance](https://github.com/michaelalexeevweb/openapi-php-dto-generator/blob/master/README.performance.md) | bind / validate / normalize per mode, measured, with the benchmark |
| [Validation notes](https://github.com/michaelalexeevweb/openapi-php-dto-generator/blob/master/README.validation.md) | where a careless reading of the spec and a correct one disagree |
| [How it works](https://github.com/michaelalexeevweb/openapi-php-dto-generator/blob/master/README.pipeline.md) | the pipeline in diagrams: one reference schema, judged before built, types never narrower, how the soaks check it |
| [CLI reference](https://github.com/michaelalexeevweb/openapi-php-dto-generator/blob/master/README.cli.md) | every option, vendoring the runtime, external `$ref` mapping, the generator version in every file's header and its CI check, what the document is refused or warned for, calling the generator from PHP |
| [runtime](https://github.com/michaelalexeevweb/openapi-php-dto-generator/blob/master/README.runtime.md) · [symfony](https://github.com/michaelalexeevweb/openapi-php-dto-generator/blob/master/README.symfony.md) · [laravel](https://github.com/michaelalexeevweb/openapi-php-dto-generator/blob/master/README.laravel.md) · [laravel-data](https://github.com/michaelalexeevweb/openapi-php-dto-generator/blob/master/README.laravel-data.md) · [yii3](https://github.com/michaelalexeevweb/openapi-php-dto-generator/blob/master/README.yii3.md) | one guide per mode: what it does, how to wire it, where it stops |
| [CHANGELOG](https://github.com/michaelalexeevweb/openapi-php-dto-generator/blob/master/CHANGELOG.md) | every release, what it breaks, and what to do about it |
| [Security policy](https://github.com/michaelalexeevweb/openapi-php-dto-generator/blob/master/SECURITY.md) | supported versions, and how to report a vulnerability privately |

---

## Requirements

PHP 8.3+ and the Symfony 7.4 or 8.x components `console`, `http-foundation`, `mime`, `yaml` (8.x
needs PHP 8.4.1+). Each mode's own
dependencies are in its guide.

## Long-running servers

Safe under FrankenPHP worker mode, RoadRunner and Swoole coroutines: the only static state is metadata
caches keyed by class or document pattern — bounded by your API, never by traffic, with no request data —
and since 3.0 the per-request notes live in the DTO, not in a static map. A test guards every static
against an allow-list, and another serves 1500 mixed requests in one process against fresh-process
answers — [details](https://github.com/michaelalexeevweb/openapi-php-dto-generator/blob/master/README.runtime.md#long-running-servers-frankenphp-worker-roadrunner-swoole).

## What it does not do

It generates the **server** side: the classes an incoming request becomes, and the checks that request must
pass. It does not generate an HTTP client or an SDK for calling someone else's API — if that is what you
need, JanePHP and OpenAPI Generator do it and this does not.

It reads JSON and form bodies, and streams of JSON values — not XML, YAML, CSV, Protobuf or MessagePack.
A schema under such a media type still gets its class, but nothing fills it from the request, and the
generator warns about it; a plain-text or binary body (`type: string`) is read whole by your code, without
a warning.

Property names in any script survive: PHP identifiers accept non-ASCII letters, so `юникод` becomes
`$юникод`, and the wire name is carried as written. Before 2.15.41 such a name collapsed to `$value`.

Punctuation and casing ARE handled — `kebab-case`, `dot.name`, `UPPER`, `123numeric`, `with space`,
`$dollar` and PHP's own reserved words all become clean identifiers with an alias back to the original.

Laravel's validator reads `.` and `*` in a key as path syntax. Laravel mode escapes a dot (`invoice\.note`)
and validates the literal key, and rejects only `*`. laravel-data rejects both at generation time — its
`#[MapName('a.b')]` is a nested path too — so a document with `"invoice.note"` does not generate there:
rename the property or use Laravel mode for that document. Other modes keep such names as they are.

## Upgrading

`composer update`, then regenerate. Every release says what changed in the emitted code, what breaks and
what to do about it: **[CHANGELOG.md](https://github.com/michaelalexeevweb/openapi-php-dto-generator/blob/master/CHANGELOG.md)**.

**From 4.x to 5.0:** validation is separated from building — one wire schema per class judges the payload
as sent, every message is the validator's sentence, runtime responses are judged as written, and
symfony / yii3 get a recipe that judges the body first. Regenerate everything, then follow
**[UPGRADE-5.0.md](https://github.com/michaelalexeevweb/openapi-php-dto-generator/blob/master/UPGRADE-5.0.md)**.

**From 3.x to 4.0:** one method more on `DtoDeserializerInterface` — see
**[UPGRADE-4.0.md](https://github.com/michaelalexeevweb/openapi-php-dto-generator/blob/master/UPGRADE-4.0.md)**.

**From 2.x to 3.0:** regenerate every output directory, then follow
**[UPGRADE-3.0.md](https://github.com/michaelalexeevweb/openapi-php-dto-generator/blob/master/UPGRADE-3.0.md)** —
per mode, before/after code and what to change in your own code.

Coming from a 2.x release older than 2.15.169, these 2.x changes touched your own code too — each has its
migration note in the CHANGELOG:

- a class of **your own** implementing `DtoDeserializerInterface` — 2.12.0 added `deserializeValue()`,
  2.13.0 gave two methods optional parameters;
- positional construction of a class with a `readOnly` property — 2.15.29 moved it behind the required
  ones; use named arguments;
- a reference to an alias class (`X: {$ref: Y}`) — 2.15.63 stopped generating it;
- a property named in `required` beside an `allOf` — 2.15.115 made it required and non-nullable.

## License

MIT.
