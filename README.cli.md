# The generator command

[← back to the main README](README.md) · [support matrix](README.support-matrix.md) · [performance](README.performance.md) · mode guides: [runtime](README.runtime.md) · [symfony](README.symfony.md) · [laravel](README.laravel.md) · [laravel-data](README.laravel-data.md) · [yii3](README.yii3.md)

Every option `openapi:generate-dto` takes, and the two ways to wire the runtime services.

## Add script in your project `composer.json`

```json
{
  "scripts": {
    "openapi:generate-dto": "php vendor/michaelalexeevweb/openapi-php-dto-generator/bin/console openapi:generate-dto"
  }
}
```

## Generate DTO classes from YAML OpenAPI spec

**Default — use the runtime services straight from the installed package.** Omit the
`--runtime-services-*` options: the generated DTOs reference the runtime classes from
`vendor/` (`OpenapiPhpDtoGenerator\Contract\…`), so nothing is copied and updates come
through `composer update`:

```bash
composer openapi:generate-dto -- \
  --file=OpenApiExamples/example-3.0.yaml \
  --directory=generated/test \
  --namespace=Generated\\Test
```

**Optional — vendor a private copy of the runtime services** into your project (e.g. to
commit them or decouple from the package). Pass `--runtime-services-directory`; the generated
DTOs then reference that copied namespace instead of `vendor/`:

```bash
composer openapi:generate-dto -- \
  --file=OpenApiExamples/example-3.0.yaml \
  --directory=generated/test \
  --namespace=Generated\\Test \
  --runtime-services-directory=Common \
  --runtime-services-namespace=Generated\\Common
```

**Framework modes — one copy of the shared traits.** A symfony, laravel, laravel-data or yii3 DTO keeps
its own schema in constants and `use`s the mode's traits (`OpenApi<Mode>Validation`,
`OpenApi<Mode>WireFormat`; laravel-data shares laravel's `OpenApiLaravelValidation`, and `--wire-validation`
adds `OpenApiWireValidation`) for the code every DTO shares. The validation trait `use`s two more, written
beside it: `OpenApi<Mode>KeywordChecks` (the keyword verdicts) and `OpenApi<Mode>FormatChecks` (the
formats and `content*`); a DTO names only the validation trait. By default each namespace of DTOs gets its own
copy next to them — with many documents or `--ref` targets that is one identical copy per namespace.
`--traits-directory` writes them once instead, and every DTO imports them from there:

```bash
composer openapi:generate-dto -- \
  --file=specs/orders/api.yml \
  --directory=src/Generated/Orders \
  --namespace=App\\Generated\\Orders \
  --mode=symfony \
  --traits-directory=src/Generated/Traits \
  --traits-namespace=App\\Generated\\Traits
```

```php
namespace App\Generated\Orders;

use App\Generated\Traits\OpenApiSymfonyValidation;

final class Order
{
    use OpenApiSymfonyValidation;
```

A trait's bytes depend only on the mode and the target versions, never on the document, so every run and
every document that points at the same directory writes the same file. The directory is shared, not
owned: only the trait files are written there, a file of that name that is not generated is refused, and
a schema class of the same name in the traits namespace stops the run. Nothing is ever removed from it
either: a trait the run's own DTOs do not use — `OpenApiWireValidation` in a run without `--wire-validation`,
the `OpenApiWireValidator` class of 5.1 — may still be used by the DTOs of another run that shares the
directory, and the run cannot tell. It stays, and the run names it with a warning; delete it once no DTO
uses it.

**Switching an existing project to `--traits-directory`:** after the switch, delete the old
`OpenApi*Validation.php` / `OpenApi*WireFormat.php` copies next to your DTOs. `--directory` is regenerated
whole, so its copies go by themselves, but a `--ref` target directory is never cleaned: its copies stay
behind, unused, and still declare the traits in that namespace. The run names each one it finds there
with a warning.

Parameters:

| Option | Alias | Required | Description |
|---|---|---|---|
| `--file` | `-f` | ✅ | Path to OpenAPI spec file (YAML or JSON), or a mask (`specs/*/api.yml`) that generates every matching document in one run, with `{1}`, `{2}`… in `--directory` and `--namespace` — see [Many documents in one run](#many-documents-in-one-run). |
| `--directory` | `-d` | ✅ | Output directory for generated DTOs. It is regenerated whole — what is not generated is deleted — so it must hold nothing else: the working directory or one above it, a project root (`.git`, `composer.json`) and a directory holding the document are refused. |
| `--namespace` | | | Explicit DTO namespace (derived from `--directory` if omitted) |
| `--runtime-services-directory` | | | Runtime mode. **Omit** to use the runtime services from `vendor/` (no copy — the default). Pass it to copy them into the given directory instead; the flag without a value defaults to `Common`. `Common` is created inside `--directory` and regenerated with it; any other relative path is resolved from the current working directory, an absolute one is used as is, and there only the service files are written — the directory's other files are left alone. A file there of a service's name is replaced only when it is that service's copy this package wrote: since 5.3.15 each copy carries a `// This file is a copy of a runtime service of michaelalexeevweb/openapi-php-dto-generator` line, and an earlier release's copy — no such line — is recognised by its text, most of which is still the package's. Any other file of that name (a class of your own) stops the run before anything is written; move it, or give the services a directory or namespace of their own. A service this run no longer copies (`DtoDeserializerPsr7` without `--with-psr7`) is removed only when it is such a copy; otherwise it stays and the run names it. Ignored with a warning in the framework modes. Was `--dto-generator-directory` in 2.x. |
| `--runtime-services-namespace` | | | Namespace for the copied runtime services. Only has effect together with `--runtime-services-directory`; derived from the directory if omitted. Was `--dto-generator-namespace` in 2.x. |
| `--traits-directory` | | | Framework modes. Write the mode's shared traits (`OpenApi<Mode>Validation` with its `…KeywordChecks` and `…FormatChecks` — `OpenApiLaravelValidation` for laravel-data too —, `OpenApi<Mode>WireFormat`, and `OpenApiWireValidation` with `--wire-validation`) once into this directory — relative to the current working directory, or absolute — and import them into every DTO, instead of one copy next to the DTOs of each namespace (the default). See [Framework modes — one copy of the shared traits](#generate-dto-classes-from-yaml-openapi-spec). Ignored with a warning in runtime mode. |
| `--traits-namespace` | | | Namespace of `--traits-directory`; derived from the directory if omitted (`src/Generated/Traits` → `Src\Generated\Traits`). |
| `--dto-generator-directory`, `--dto-generator-namespace` | | | **Renamed in 3.0** — fail with exit code 1. Use `--runtime-services-directory` / `--runtime-services-namespace`. |
| `--mode` | | | Generation mode, optionally with the lowest version of its framework the code must run on: `<mode>[:<version>]`. Modes: `runtime` (default — DTOs use this library's runtime), `symfony` (DTOs decorated with Symfony Validator/Serializer attributes), `laravel` (a plain DTO plus a `FormRequest` with `rules()`), `laravel-data` (one `spatie/laravel-data` class per schema) or `yii3` (a `yiisoft/input-http` class per schema). See [Five modes](README.md#five-modes). The version is a major (`symfony:8` = 8.0) or major.minor (`symfony:8.2`); `runtime` takes none. Without one, the oldest supported version — see [Target versions](#target-versions). A version below that floor (symfony 7.4, laravel 11.1, laravel-data 4.23) is refused with exit code 1: `--mode=symfony:7.1`, `laravel:10`, `laravel-data:3`. yii3 names no single package version, so its version is not checked. |
| `--php` | | | The lowest PHP version the generated code must run on (`8.4`, `8.5`). Default and floor 8.3 — the generated code uses typed class constants, so `--php=8.2` or lower is refused with exit code 1. See [Target versions](#target-versions). |
| `--attributes` | | | **Removed in 3.0** — fails with exit code 1. Use `--mode` (`--attributes=symfony` is `--mode=symfony`); see [UPGRADE-3.0](UPGRADE-3.0.md). |
| `--with-psr7` | | | Also copy the PSR-7 deserializer (`DtoDeserializerPsr7`) when vendoring the runtime via `--runtime-services-directory`. Requires `symfony/psr-http-message-bridge` in the consuming project. |
| `--wire-validation` | | | With `--mode=symfony` or `--mode=yii3`: also generate the wire schema (`OPENAPI_WIRE_SCHEMA`) and `validateOpenApiBody()` (the `OpenApiWireValidation` trait) for each JSON request body class, to judge a body as the client sent it before the framework builds the DTO. See [Judging the body as the client sent it](README.symfony.md#judging-the-body-as-the-client-sent-it). Off by default since 5.3. Ignored with a warning in other modes. |
| `--symfony-path-params` | | | With `--mode=symfony`: also generate `<Operation>PathParams`, a DTO of the operation's path parameters, for a value resolver of your own. See [Path parameters as a DTO](README.symfony.md#path-parameters-as-a-dto). Ignored with a warning in other modes. |
| `--laravel-form-request` / `--no-laravel-form-request` | | | With `--mode=laravel`: on by default. `--no-laravel-form-request` writes the DTOs without their `<Dto>FormRequest`, for a project with `illuminate/validation` but no `laravel/framework`. See [Without `laravel/framework`](README.laravel.md#without-laravelframework). Ignored with a warning in other modes. |
| `--messages-class` | | | Framework modes: a class implementing `OpenapiPhpDtoGenerator\Contract\ValidationMessageTemplatesInterface`, autoloadable and constructible without arguments. Its sentence for each `ValidationError` (a `sprintf()` format, the subject first; `%1$s`-style positions allowed) is written into the validation trait, which still depends on nothing. Error keys and violation paths do not change. The code of each failure travels beside it: a Symfony violation's `getCode()`, a Yii error's `code` parameter, the third element of Laravel's `openApiJudgeWire()`. Runtime mode ignores it with a warning: pass the templates to `new DtoValidator($templates)`. |
| `--no-generator-version` | | | Leave the generator version out of the generated files. By default the header of every generated class, enum, interface, trait and FormRequest ends with ` * Generated by michaelalexeevweb/openapi-php-dto-generator <version>.` — see [Generator version in the header](#generator-version-in-the-header). |
| `--allow-backtracking-patterns` | | | Generate a `pattern` with nested repetition such as `(a+)+` with a warning. By default it stops generation: on some input PCRE tries every split of the value, and each value of every request can spend the whole backtrack limit — see [README.validation.md](README.validation.md). From PHP: `withBacktrackingPatternsAllowed()`. |
| `--ref` | | | Placement for an external `$ref` spec file, directory **or mask**: `<refFileOrDir>=<directory>=<namespace>`. A directory key maps every ref'd file inside it; a mask (`specs/*/common`) maps every directory it matches, with `{1}`, `{2}`… in the directory and namespace — see [Masks](#masks). Repeatable. The older two-part `<refFileOrDir>=<directory>` still works and takes its namespace from `--ref-namespace`. |
| `--ref-namespace` | | | Namespace for a two-part `--ref`: `<refFileOrDir>=<namespace>`, same key. Repeatable. Not used with the three-part `--ref`. |
| `--only` | | | Generate only the classes whose name matches this mask (`Order`, `Order*`), and every class they need. Repeatable. See [Part of a document](#part-of-a-document). |
| `--exclude` | | | Leave out the classes whose name matches this mask; a kept class that needs one stops generation. Repeatable. |

A schema `$ref` may name a component of another document (`money.yml#/components/schemas/Money`), a whole
file that is a JSON Schema (`./schemas/Pet.yaml`), or any place in a document (`shapes.yml#/Side`,
`#/definitions/Corner`). A target outside `components.schemas` becomes a class of the document it lives in,
named after the file or the pointer's last segment (`Pet`, `Side`, `Corner`); every reference to it names
the same class. A reference that names nothing — a missing file, a pointer the file does not contain, a
whole OpenAPI document where a schema is expected — stops generation.

A referenced file must be a document a `$ref` may name, and each thing its root claims is checked:

- an OpenAPI document — `openapi` or `swagger` holding a version (`3.1.0`, `2.0`), `components` holding only
  component sections (`schemas`, `responses`, `parameters`, …), or `paths` / `webhooks` holding path items (keys
  from `/`, operations in them);
- a JSON Schema document — `$schema` naming a JSON Schema or OpenAPI dialect (`https://json-schema.org/…`,
  `https://spec.openapis.org/…`), or `$defs` / `definitions` holding only schemas;
- a file of schemas: a schema whole (`type: object`, `properties: …`), bare named schemas (`shapes.yaml#/Side`), or
  groups of them (`schemes.yaml#/schemes/Person`). Such a file names no format, so it is held to what a schema
  is: every key a JSON Schema or OpenAPI schema keyword (or `x-…`), at every level, a `type` of JSON types, and no
  `default`, `example(s)` or `const` on a schema that describes nothing but its `type` — beside `properties`,
  `items`, a composition, a `$ref` or an `enum` they are annotations and fine.

Anything else stops generation, without printing what the file holds: a framework's `config/secrets.yaml` or
`services.yaml`, a `composer.json` or deployment parameters with a `$schema` of their own tool, a pipeline's root
`definitions`, a chart's `values.yaml` with root `components`, a file of typed settings
(`database: {type: string, default: …}`, a Terraform `variables.tf.json`). Whatever a `$ref` reads ends up in the
generated classes, and the document, not you, chooses the file. A schema file the check refuses reads again with
`$schema: https://json-schema.org/draft/2020-12/schema` at its root, or with its schemas under `$defs`. See
[SECURITY.md](SECURITY.md).

A document whose compositions would make the generator read too much stops generation before anything is
written: more than 20 000 schema nodes for one component — a component read into another through `allOf`,
`anyOf`, `oneOf`, `not`, `if`/`then`/`else`, `patternProperties`, `propertyNames` and the other applicators no
class is written for, in any spelling of the reference (`#/components/…`, `spec.yaml#/components/…`, another
file, a pointer deeper into a component) — or more than 40 000 for the whole run, every file included (or twenty
reads for each schema node the documents are written in, when that is more). The demo corpus reads 601 nodes for
its 102 classes.

Without `--ref`, a class from another document goes under the output directory, at the path its namespace
gives: the document's directory relative to the root one, each segment in class-name case —
`models/money.yml` becomes `<namespace>\Models` in `<directory>/Models/`. A `common` directory follows the
`Common` convention instead when the output path has a segment to rebase it on, as long as the place it
rebases to is inside a directory you chose (`--directory`, `--runtime-services-directory`, a `--ref` target).

**A document may only read what you let it read, and only write where you said.** A `$ref` is resolved
inside the root document's directory and below it; one that leaves it (`../shared/money.yml`, an absolute
path, a link pointing out) is refused until you map that directory with `--ref`. Nothing a run writes lands
outside `--directory`, `--runtime-services-directory`, `--traits-directory` and the `--ref` targets: when the `common` convention
would, the run stops before writing and prints the `--ref` that puts the classes in that same place. Both
guard against a document you did not write. To put a document's classes anywhere else — one place shared
by several root documents, say — map its directory with `--ref`:

```bash
php bin/console openapi:generate-dto \
  --file=specs/api/orders.yml \
  --directory=src/Generated/Orders \
  --namespace='App\Generated\Orders' \
  --ref='specs/shared=src/Generated/Shared=App\Generated\Shared'
```

One value is one mapping: the referenced file or directory, the output directory, the namespace. The two-part
form spreads the same mapping over `--ref` and `--ref-namespace`, matched by key; it still works, and the two
forms can be mixed. Mapping one key two different ways — two `--ref`s, or a three-part `--ref` plus a `--ref-namespace` —
stops generation instead of letting one of them win. A path or namespace that itself contains `=` cannot be
given in the three-part form.

A class in such a shared place is written by every run that reaches it, so each run writes it the same way:
**as its own document reads it.** Whether it is a request body — its FormRequest (laravel), `#[FromBody]`
(yii3), the root-array check (laravel, laravel-data), the media types runtime mode keeps a JSON-only body to
— comes from its own document's operations, never from the referring one's. An operation that posts such a
class uses it as that document declares it; when that document never receives the class as a body, or not
under the operation's media type, the run warns: declare the body in the class's own document too, or give
the operation a schema of its own.

The same holds for the setters symfony mode gives a class for a key a use site requires and the class does
not declare (`hood: {allOf: [$ref Hood], required: [fin]}`): only the use sites in the class's own document
count. A referring document that requires such a key of a shared class (`lid: {allOf: [{$ref:
ext.yaml#/…/Hood}], required: [ear]}`) gets no setter for it, so the serializer drops `ear` and symfony
refuses a payload that sends it; the run warns. Declare the key on the class, or require it in the class's
own document.

### Masks

A key with `*`, `?` or `[…]` in it is a mask. It is matched one path segment at a time — `*` never crosses a
`/` — and, like a directory key, covers everything below the segments it matched. `{1}`, `{2}`… in the
directory and the namespace stand for the segments the 1st, 2nd… wildcard segment matched, in class-name
case in both (`catalog` → `Catalog`, `user_reports` → `UserReports`), so the directory and the namespace
segment are the same word and PSR-4 finds the class:

```bash
--ref='specs/*/common=src/Generated/{1}/Common=App\Generated\{1}\Common'
```

`specs/billing/common/money.yml` → `src/Generated/Billing/Common/Money.php`, namespace
`App\Generated\Billing\Common`; `specs/orders/common/address.yml` → `src/Generated/Orders/Common/`.

A `**` segment matches any number of directories, none included, and takes as few as it can.
`specs/**/common=src/Generated/{1}/Common=App\Generated\{1}\Common` maps `specs/billing/invoices/common` to
`src/Generated/Billing/Invoices/Common` and `App\Generated\Billing\Invoices\Common` — each matched directory
in class-name case — and `specs/common` to `src/Generated/Common`, `App\Generated\Common`: a `{n}` that
matched nothing leaves no empty segment.

Which key wins for a file: an exact file key, then the deepest directory key, then a mask. A file that two
masks match stops generation — map it with an exact key or narrow the masks. A `{n}` past the key's last
wildcard segment, or on a key without one, is refused before anything is generated. Quote the value, so
the shell leaves the `*` alone.

## Target versions

The generated code is written for a TARGET: the lowest PHP and the lowest framework version it must run
on. A newer target lets the generator use a newer language or framework feature where that makes the
output better.

The target comes from the command line ALONE. Without a version it is the minimum one:

| Option | Default |
|---|---|
| `--php` | 8.3 |
| `--mode=symfony` | symfony 7.4 |
| `--mode=laravel` | Laravel 11.1 |
| `--mode=laravel-data` | spatie/laravel-data 4.23 |
| `--mode=yii3` | the oldest supported yiisoft packages: validator 2.6, hydrator 1.6, hydrator-validator 2.0, input-http 1.0 |

Nothing is read from your composer.json or anything else on the machine, so the same command writes the
same code on any machine — a CI runner, a colleague's laptop, a project that has just bumped a constraint.
Every feature below is opt-in: it is on only when you name a version that has it, `--php=8.4` or
`--mode=symfony:8.2`. A version that is not a major or major.minor number is an error, and so is a version
on `--mode=runtime` (runtime DTOs depend on no framework; use `--php`). So is a version below the defaults
above (`--php=8.2`, `--mode=symfony:7.1`, `laravel:10`, `laravel-data:3`): the code would still be the
minimum profile's, which does not run there. The yii3 version is not checked — it names no single package.

| Feature | Needs | Mode | What changes |
|---|---|---|---|
| A list or map of a discriminated union beside a scalar built by the serializer | symfony/serializer 8.2 | symfony | `items: {oneOf: [$ref Shape, {type: string}]}` — one discriminated union component (an interface with `#[DiscriminatorMap]`) beside `string` / `boolean` members — is typed `array<Shape\|string>` (a map `array<string, Shape\|string>`) with `#[Assert\Valid]`, and the serializer builds each object item through the discriminator: the getter hands out `Circle` / `Square` objects instead of decoded arrays. Below 8.2 the serializer does not denormalize union collection items, so the property stays a bare `array`. The verdict on every payload is the same; a tag the map does not name, or a member's missing field, is now a denormalization error at the item's path (`shapes[1]`, `shapes[0].side`). Not covered: a list of lists of the union (8.2 leaves those items decoded), an inline `oneOf` of classes with a `discriminator` (no interface carries its map, and `array<Circle\|Square>` is tried member by member, not by the tag), and an `integer` / `number` member (`42.0`). |
| Shorter PHP 8.4 syntax in the generated method bodies | PHP 8.4 | symfony, laravel, laravel-data, yii3 | `new Foo($this)->bar()` instead of `(new Foo($this))->bar()`, and `array_any()` instead of a `foreach` that returns or breaks on its first hit (`$matches = $fingerprint !== null && array_any($schema['enum'], fn(mixed $candidate): bool => …)`). A pure rewrite: every payload gets the same verdict, message and DTO as from the 8.3 output. Runtime DTOs carry no such code, so `--php` does not change them. Property hooks and asymmetric visibility are not used. |
| Shorter PHP 8.5 syntax, and `#[NoDiscard]` on a copy method | PHP 8.5 | runtime, laravel, laravel-data, yii3 | A method that returns a changed copy is written `return clone($this, ['providedOpenApiKeys' => …]);` instead of a cloned `$copy` assigned and returned (laravel `withProvided()`, runtime `withUndeclaredProperties()`), and the last segment of a path is `array_last($segments)` instead of `$segments[array_key_last($segments)]` (laravel, laravel-data). Every method that returns a changed copy — `withProvided()` (laravel, yii3), `withoutProperty()` (yii3), `withUndeclaredProperties()` (runtime) — carries `#[NoDiscard]`, so `$dto->withProvided('note');` with its result dropped, a call that changes nothing, warns. The rest is a pure rewrite: same verdicts, messages and DTOs as the 8.3 output. The pipe operator is not used: no generated expression gets shorter with it. A generator running on an older PHP writes the same files, but cannot parse-check them itself. |

Any version number is accepted — a feature is on when the target reaches its threshold, so a version this
table has never heard of is simply a higher one.

A PHP version above 8.5 changes nothing beyond 8.5's. A `deprecated: true` property keeps only the `@deprecated` docblock tag on every target — a request DTO's
deprecated input is still read by the server, and PHP 8.4's `#[\Deprecated]` would warn it for doing
exactly that.

No Laravel version changes the output. Laravel 12.21's `boolean:strict` / `numeric:strict` are not written:
a class another document `--ref`s is written by its own run and by the referring one, and a JSON body may
reach it in one document and a form in the other — a static rule cannot be right for both, and the two runs
must write one file. Both Laravel modes read the JSON types from the raw body in `withValidator()` instead.

## Many documents in one run

A `--file` with `*`, `?` or `[…]` in it is a mask: one run generates every file it matches. `{1}`, `{2}`… in
`--directory` and `--namespace` stand for what the 1st, 2nd… wildcard segment matched, in class-name case in
both — a file name without its extension — so each document gets its own directory and namespace and
PSR-4 finds the class:

```bash
php bin/console openapi:generate-dto \
  --file='specs/*/api.yml' \
  --directory='src/Generated/{1}' \
  --namespace='App\Generated\{1}' \
  --ref='specs/shared=src/Generated/Shared=App\Generated\Shared'
```

`specs/billing/api.yml` → `src/Generated/Billing`, `App\Generated\Billing`; `specs/user_reports/api.yml` →
`src/Generated/UserReports`. Without `--namespace` each namespace follows its filled directory.
`**` works here as in a `--ref` mask: `--file='specs/**/api.yml'` finds every `api.yml` at any depth below
`specs`, `specs/api.yml` itself included.

The result is what one run per document would give — every document is generated on its own, with the
same options — in one process, published together:

- a document that fails stops the run before anything is written, and the error names the document;
- two documents may emit the same file — a `--ref`'d document both use, a shared `--runtime-services-directory`
  or `--traits-directory` — as long as the bytes are the same; different contents at one path stop the run;
- one class declared by two different files stops the run, naming both: with one `--namespace` and
  `--directory=generated/{1}`, two documents that each define `Widget` would write two `App\Widget`
  classes, and PHP loads only one class of a name (case ignored). Put the placeholder into `--namespace`
  too (`--namespace='App\{1}'`);
- a mask that matches no file, or a `{n}` past the mask's last wildcard segment (or with a plain `--file`),
  is refused before anything is generated;
- each document's `--directory` belongs to the run as described below; the directory of a document that
  no longer matches the mask is left alone.

Quote the value, so the shell leaves the `*` alone.

## Part of a document

`--only` and `--exclude` take a class name or a mask (`*`, `?`, `[…]`, case ignored), matched against the
generated class's short name. Both repeat.

```bash
php bin/console openapi:generate-dto --file=specs/api.yml --directory=src/Generated \
  --only='Order*' --exclude='OrderAudit*'
```

- `--only` picks the classes the run starts from and keeps every class they need: a property's class, a
  list's item class, an enum, a parent, a union's interface and the members that implement it. Nothing
  is ever left pointing at a class that was not generated. What a class needs is read from the generated code: its
  types, imports, class strings and the type in a `@var`/`@param` tag — not the description next to it, so
  a schema description that mentions a class name does not pull that class in.
- `--exclude` leaves out what it matches. A kept class that still needs an excluded one stops generation,
  naming both — exclude that class as well, or narrow the mask.
- a Laravel `<Dto>FormRequest` goes with its DTO: `--only=Order` keeps `OrderFormRequest`. Only the one
  laravel mode writes for a request body — a schema of the document that happens to be named
  `WidgetFormRequest` is a class of its own in every mode, matched by its own name.
- a mask that matches no class anywhere in the run is refused, so a typo does not pass as a filter.
- the output directory still belongs to the run: a class the filter leaves out is removed from it.

## Generator version in the header

Every generated file says which version of the generator wrote it, on the line below "Do not edit this
file manually." — the same line in every file kind and every mode:

```php
/**
 * NOTE: This DTO is auto-generated from an OpenAPI schema.
 * Do not edit this file manually.
 * Generated by michaelalexeevweb/openapi-php-dto-generator 5.3.14.
 */
```

The version is the one Composer installed: `5.3.14` for a release, `dev-master@2af8bfc` for a branch
required as a dependency (the branch and the first seven characters of its commit), `unknown` when Composer
cannot say. `--no-generator-version` leaves the line out; from PHP it is
`$command->withGeneratorVersion(false)`.

With it a build can refuse generated code that an older generator wrote — after `composer update`
somebody has to regenerate, and this is what notices when nobody did. The check for CI, with the
expected version read from the installed package:

```bash
version=$(php -r 'require "vendor/autoload.php"; echo Composer\InstalledVersions::getPrettyVersion("michaelalexeevweb/openapi-php-dto-generator");')
stale=$(grep -rL --include='*.php' -F " * Generated by michaelalexeevweb/openapi-php-dto-generator $version." src/Generated)
test -z "$stale" || { echo "Not generated by $version:"; echo "$stale"; exit 1; }
```

`grep -L` lists the files WITHOUT the line, so a file left by an older version and a file somebody wrote
by hand into the directory both fail the build. Pin the version instead (`version=5.3.14`) to make the
upgrade itself a reviewed change — and with a branch version, whose line also names the commit.

The runtime services `--runtime-services-directory` copies are this package's source files with their
namespace rewritten, not generated code: they have no such header and no version line — only a line that
marks them as the package's copy. When they sit inside
the directory being checked (the default `<output>/Common`), add `--exclude-dir=Common` to the `grep`.

## The output directory belongs to the command

`--directory` is regenerated, not merged into: anything the run did not emit is removed, so the
directory should hold generated code only.

**Outputs are staged before publication.** Rendering and all file writes finish in temporary locations
before the previous output is replaced. This includes explicit reference outputs and vendored common
services. A preparation failure leaves existing files intact; a publication failure restores the saved
outputs. Write failures are reported as errors, never as a successful generation.

The output root must be a real directory, not a symlink. Links inside an old output are removed as
links; the generator never recursively deletes their targets. Reference outputs outside the main
output directory preserve unrelated files.

The output directory itself is kept — its permissions, ownership and inode — so it may be a mount
point, and its parent does not need to be writable: staging and backup are hidden `.openapi-*`
directories inside it, and only its contents are swapped.

Publication uses filesystem renames and retains backups until every output is installed. Multiple
output roots do not switch atomically as a group, and process termination or a filesystem failure
that also prevents rollback can require recovery from the reported backup paths. Generate in CI or
an inactive release directory, then deploy the finished tree. Do not run concurrent generators against
the same output paths.

### Schema and output collisions

Referenced schemas from different documents must have distinct generated class names. Even identical
schema definitions in two files are separate identities: the generator reports a collision instead of
silently reusing the first. `--ref` (and `--ref-namespace`) change output locations, but do not make the
internal class-name registry support duplicate names. Repeated references to the same canonical
file and schema remain supported, including recursive references.

DTOs, enums and Laravel FormRequests must also have distinct generated classes and output files.
Collisions stop generation before publication, preserving the previous output.

## Spec diagnostics

Before anything is generated the document is read as written, and every finding names the keyword and
the JSON pointer it stands at — `<file>#/components/schemas/Widget/properties/size/default`.

**Errors** stop generation (exit code 1, all of them in one message, nothing written). No spec value is
coerced into another type, and a schema that contradicts itself has no reading:

- a numeric keyword that is no number (`maximum: "large"`, `minLength: true`), a length or count that is
  no whole number (`maxLength: 2.5`, `"2.5"`) or is negative, `multipleOf` ≤ 0;
- `default`, `const` or an `enum` member of another type than the schema's `type` (`default: "abc"` on
  an integer, `enum: ["a", 1]` on a string, `default: null` where null is not admitted);
- a `default` or `const` the schema's own keywords refuse (`default: 1` beside `minimum: 10`, a value
  outside the `enum`, against the `pattern`, the `format` or a length);
- an empty range: `minimum` above `maximum` (an `exclusive*` bound meeting the other one too),
  `minLength` / `minItems` / `minProperties` / `minContains` above its `max*`; an empty `enum: []` (a 3.0
  `nullable` beside it admits null, so that one is no error);
- a `pattern` (or `patternProperties` key) no regex engine compiles, or that is no string;
- `additionalProperties` that is neither a boolean nor a schema, `uniqueItems` that is no boolean,
  `readOnly` and `writeOnly` both true.

**Warnings** are printed and generation goes on:

- a number written as a string where a number is expected (`minimum: "5"`, `default: "5"` on an
  integer) — read as the number, the one conversion;
- an `example` or `examples` member of another type, or one the schema's own keywords refuse —
  `"example" at <file>#/…/example is 1721125613, which is not of the schema's type string; it is only
  documentation.` An example changes no behaviour: the generated docblock quotes it as written;
- a spelling of the other OpenAPI version: a 3.1 keyword in a 3.0 document (`const`, a `type` list,
  `type: null`, `prefixItems`, `if`/`then`/`else`, `$defs`, `examples`, `unevaluated*` — once per
  keyword), `nullable` or a boolean `exclusiveMinimum` / `exclusiveMaximum` in a 3.1 document, a 3.0
  `$ref` with asserting keywords beside it (applied, although 3.0 says to ignore them);
- what is ignored: a lone boolean `exclusive*` without its bound, `items` written as a list (the
  draft-4 tuple), a `format` no mode checks (once per format), a 3.0 `type: array` without `items`, a
  `pattern` valid in ECMA-262 that PCRE cannot compile (an unbounded lookbehind: it matches no value);
- what is skipped: a parameter with neither `schema` nor `content`, a parameter whose `in` is no
  OpenAPI 3 location (`in: body`), a request body with no JSON or form media type (it stays empty);
- a loose spelling, read as the warning says (5.4): a blank keyword — YAML `description:`, `format:`,
  `items:`, `properties:`, `required:`, `anyOf:`, `discriminator.mapping:` or JSON `null` — read as absent;
  a blank property (`a:`) read as `{}`, a property of any value; a number or a boolean as a `description` or
  `title` (`description: 404`, `title: 2.0`, an unquoted YAML date) read as the string; the strings
  `'true'` / `'false'` as `nullable`, `readOnly`, `writeOnly` or `deprecated` read as the boolean they spell
  (any other value of those three is an error); YAML's unquoted `type: null` (also in a list,
  `[string, null]`) read as the type `"null"`; Swagger 2's `discriminator: kind` ignored (the union is tried
  member by member — write `discriminator: {propertyName: kind}`); a local `$ref` with white space around
  it read without it. A `$ref` to a schema under an extension (`#/components/x-schemas/Tile`) is a schema;
  one to example data (`#/components/examples/E/value`) or to a parameter, a response, … is an error;
- a `discriminator.propertyName` the members do not declare: it is required on input and written back
  on output;
- symfony and yii3: JSON request bodies whose schemas use a keyword that judges the keys the client sent
  (`additionalProperties`, `minProperties`, `propertyNames`, …) — the framework drops undeclared keys
  before any constraint runs, so they are enforced only when the application runs the generated
  `validateOpenApiBody()` first (since 5.0; README.symfony / README.yii3, "Judging the body as the client
  sent it").

Unknown keywords and non-JSON responses are not reported.

## Large documents

The generator holds the whole document and the whole output in memory until it publishes, so that a
failure never leaves half a tree behind. Parsing is cheap — `json_decode()` reads 100 MB in under half a
second — but the classes are built in memory: a 10 MB document of 22 500 schemas needed about 460 MB and
5–6 minutes. The largest public specs are a few MB and fit PHP's default `memory_limit` of 128M only
narrowly, so give a big document room:

```bash
php -d memory_limit=1G bin/console openapi:generate-dto --file=… --directory=… --namespace=…
```

Run out anyway and the generator says so — the document, its size, the limit, and the command above —
and writes nothing. Two limits stop a document that is built to be expensive rather than big: a YAML file
whose aliases expand far beyond its own size is refused before generation, and so is a run whose output
would pass 64 MB.

## Calling the generator from PHP

`GenerateDtoCommand` is also a PHP API: `generateFromFile()` for a document on disk, `generateFromArray()`
for one already parsed. Settings the CLI takes as options are methods here — `useSharedTraits()` for
`--traits-directory` / `--traits-namespace`, `setExternalRefMappings()` for `--ref`, `withWireValidation()`,
`withGeneratorVersion(false)`, `withBacktrackingPatternsAllowed()`. `getGenerationWarnings()` returns what the command would print as warnings.

**One call, one transaction (5.4.0).** Give the runtime services' placement as named arguments and the
call writes the DTOs, the shared traits and the runtime service copies as ONE plan: checked once before
anything on disk changes — a service copy that would replace a hand-written file is refused before a
single DTO is written — and published in one transaction, so a failure at any write leaves the tree as it
was. The files are exactly those the command writes for the same options:

```php
use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;

$generator = new GenerateDtoCommand();
$generator->generateFromFile(
    filePath: 'openapi.yaml',
    outputDirectory: 'src/Generated/Dto',
    namespace: 'App\Generated\Dto',
    mode: GenerateDtoCommand::ATTRIBUTE_MODE_RUNTIME,
    runtimeServicesDirectory: 'src/Generated/Runtime', // --runtime-services-directory=src/Generated/Runtime
    runtimeServicesNamespace: 'App\Generated\Runtime', // --runtime-services-namespace=App\Generated\Runtime
    withPsr7: false,                                   // --with-psr7
);
```

The arguments read as the options do: `runtimeServicesDirectory: 'Common'` is the option without a value
(`<output>/Common`, namespace `<namespace>\Common`); another relative directory is taken from the working
directory, and without `runtimeServicesNamespace` its namespace is derived from it. As on the command
line, the DTOs then import `GeneratedDtoInterface` and `UnsetValue` from the copied services. A framework
mode has no use for the services: the arguments are ignored there, with a warning. `generateFromArray()`
takes the same three arguments.

**Two calls are still supported.** Without those arguments `generateFromFile()` / `generateFromArray()`
write the DTOs alone, byte for byte as before, and `copyCommonServices()` after them copies the services —
as a second publication with a plan and a rollback of its own: a failure in it leaves the DTOs of the
first call in place.

```php
$generator->generateFromFile(filePath: 'openapi.yaml', outputDirectory: 'src/Generated/Dto', namespace: 'App\Generated\Dto');
$generator->copyCommonServices(outputDirectory: 'src/Generated/Dto', namespace: 'App\Generated\Dto');
```

A mask (`specs/*/api.yml`), `--only` and `--exclude` exist on the command line only.

## Requirements

- PHP 8.3+
- Symfony 7.4 or 8.x components (`console`, `http-foundation`, `mime`, `yaml`; 8.x needs PHP 8.4.1+)

A mode's own dependencies are listed in its guide — see the [README](README.md#five-modes).
