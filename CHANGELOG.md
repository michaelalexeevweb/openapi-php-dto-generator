# Changelog

This file starts at 2.9.0. Notes for every earlier tag are the
[GitHub releases](https://github.com/michaelalexeevweb/openapi-php-dto-generator/releases).

## 5.3.15 — 2026-12-19

- generator: input document never overwritten
- runtime: foreign service file kept
- shared trait directory never pruned
- FormRequest-named schema selectable
- mask run: one class, one file
- runtime: PSR-7 stream body read
- runtime: stream read error refused
- runtime: json-seq record bounds checked
- runtime: collection report capped at 100
- runtime: long stream records scanned once
- date: calendar day zone-independent
- date-time: fraction of any length
- docs: offset-less time in a gap
- dev dependencies updated, lock audited

**Generator — input document never overwritten.** The PHP API (`generateFromFile()`) published its output
without the list of documents it had read, so an output directory holding the document — the root or a file a
`$ref` led to — was regenerated whole: the YAML was deleted and the call returned the class count. The CLI
already refused it. Both now take the list from one place (the run's root and every document a `$ref` loaded)
and refuse such a directory before anything is written.

**Runtime — foreign service file kept.** A named `--runtime-services-directory` is shared with the application,
yet a hand-written `DtoValidator.php` there was replaced by the package's copy, and without `--with-psr7` a
`DtoDeserializerPsr7.php` of the same namespace was deleted — both with exit code 0. A copy now carries a marker
line; a file of a service's name is replaced or removed only when it is the package's copy — marked, or, for an
earlier release's copy without the marker, most of its text the package's. Any other file there stops the run
before a byte is written; one the run would only remove stays, and the run names it.

**Shared trait directory never pruned.** Two runs sharing `--traits-directory` — one with `--wire-validation`, one
without — removed each other's `OpenApiWireValidation`, and the first run's DTOs failed with "Trait not found".
Nothing is removed from `--traits-directory` now (symfony and yii3): a trait or the 5.1 `OpenApiWireValidator`
class the run does not use stays, and the run names it with a warning.

**FormRequest-named schema selectable.** `--only` / `--exclude` took any class whose name ends in `FormRequest`
for laravel's companion of the DTO without that suffix: a schema `WidgetFormRequest` beside `Widget` could not
be selected in any mode, and `--only=Widget` kept both. The filter now asks the mode which classes it wrote
beside a DTO; only laravel's real FormRequest goes with its DTO.

**Mask run: one class, one file.** With a `--file` mask, `--directory=generated/{1}` and one explicit
`--namespace`, two documents that each define `Widget` wrote two `Review\Widget` classes and exited 0. A run now
refuses one fully qualified class (case ignored) declared by two different files, naming both and suggesting
the placeholder in `--namespace`; the same file at one path — a shared `--ref` document — is still one class.

**Runtime — PSR-7 stream body read.** `deserializeStreamPsr7()` handed the body to the Symfony bridge in its
streamed mode, which takes the body's PHP resource with `detach()`. PSR-7 lets a body with no resource behind it
return null there — Guzzle's `PumpStream`, a body generated on the fly — and the request then read an empty
`php://input`: a body of two JSON lines came back as no lines and no error. The body is now read block by block
with `read()` until `eof()`, never whole and never detached; an empty body still yields nothing, and a `read()`
that throws stops the read with a RuntimeException. Uploads and form fields are not carried over: a stream body
is not a form. Re-copy the runtime services (`--with-psr7`).

**Runtime — stream read error refused.** `deserializeStream()` took a failed read for the end of the body: the
values before it were handed over, the partial line in hand was yielded as one more value and the loop ended
normally, so a broken upload could pass for a whole one. Only a confirmed end of file ends the read now; a read
that fails, times out or returns nothing before the end throws, and the partial piece is never a value. Re-copy
the runtime services.

**Runtime — json-seq record bounds checked.** An `application/json-seq` body (RFC 7464) accepted a value before
its first record separator, and a last record that is a bare number, `true`, `false` or `null` without the
whitespace after it — the one sign that `12` is not `123` cut short. Both stop the read now, named by the record
(`Record 1 does not start with a record separator (0x1E).`, `Record 4 may be cut short: …`), as an invalid
record always did. Multi-line records, repeated separators and whitespace before the first separator are read as
before. Re-copy the runtime services.

**Runtime — collection report capped at 100.** `deserializeCollection()` added an element's failures as one
group and checked the limit after it: 34 elements of three failures each listed 102, past the hundred the
documentation promises. Only the room left is filled now, and the message is cut to a hundred when it is made,
so no grouping can list more; a list nested in a body and a union body are cut the same way. Re-copy the runtime
services.

**Runtime — long stream records scanned once.** The search for the next delimiter restarted at the start of the
record in hand after each 64 KiB read, so a record many blocks long was scanned again and again — quadratic in
its length (66 ms for a 16 MiB line, 29 ms now). The search resumes where the last one ended. Re-copy the runtime
services.

**date: calendar day zone-independent.** A `format: date` was judged by reading it as midnight in the process
zone. `2011-12-30`, a day Pacific/Apia skipped as a whole when it moved across the date line, rolled into the
31st there and was refused under that zone alone — by runtime's validator and deserializer, by the copy of the
check every framework trait carries (`isValidOpenApiDateFormat()`, the interpreter and `validateOpenApiBody()`),
and by laravel's and laravel-data's `date_format:Y-m-d` rule. A calendar day has no zone: it is now read in UTC,
which skips no day, and laravel / laravel-data emit a closure rule in place of `date_format:Y-m-d` (still
reported as `validation.date_format`). The object built is midnight in the process zone, as before; runtime
(`DtoServiceSupport::parseDate()`) and laravel (`openApiDate()` in the wire-format trait) build a day that zone
has no midnight for at midnight UTC, so `format('Y-m-d')` gives back the day sent. symfony, laravel-data and
yii3 hand the string to their framework's reader, which rolls such a day into the next: documented in
README.validation (`CalendarDateZoneTest`, `CalendarDateAndFractionParityTest`).

**date-time: fraction of any length.** RFC 3339 §5.6 sets no limit on the fractional second, but PHP's `u`
reads six digits, so `2026-02-10T12:00:00.1234567Z` — .NET writes seven, Go and Java nine — was refused in
every mode. Runtime's reader, the interpreter's `isValidOpenApiDateTimeFormat()` and laravel's date-time rule
now cut the fraction to six digits before parsing; the `DateTimeImmutable` holds the microsecond, cut rather
than rounded (`.9999999` stays in its second), as PHP's own parser, symfony's and laravel-data's casts already
read it. yii3's `#[ToDateTime]` and `DateTime` rule hand the string to `createFromFormat()` as it came: three
more patterns (`.u?p`, `.u??p`, `.u???p`) read seven to nine digits, and a tenth is refused there (README.yii3).

**docs: offset-less time in a gap.** A date-time without an offset, a lenient reading beyond RFC 3339, is read
in the process zone, and a local time that zone skips is moved forward by the gap rather than refused:
`2026-03-29T02:30:00` under Europe/Belgrade is `03:30:00+02:00`. Unchanged; README.validation and
README.support-matrix now say so and recommend sending an offset, and `CalendarDateZoneTest` pins it.

**Dev dependencies updated, lock audited.** The package's own `composer.lock` — used by its CI and development,
not shipped to applications, which resolve their own — held symfony/http-foundation and symfony/mime 7.4.24 with
published advisories; it is updated (Symfony components 7.4.27). CI now audits the committed lock before resolving
the matrix's versions, and audits weekly (the test matrix is skipped then), so an advisory published between
releases is seen without a push. An
application should audit its own lock: `composer audit`.

## 5.3.14 — 2026-12-19

- security: parameter name out of comments
- generator version in file header
- security: body property from query or form judged
- security: request attribute judged as the property
- security: route value cannot retag a body
- union branches no field tells apart warned
- security: request without a JSON body judged
- runtime: no enum class name to the client
- security: refusal lists 100 failures at most
- security: nested object checked once
- security: deep nesting refused once
- yii3: object data built once per validation
- security: backtracking pattern stops generation
- security: reserved keywords behind any pointer
- security: `$ref` reads only documents
- security: composition diamonds refused
- security: hostile names refused cleanly

**Security — body property from query or form judged.** Runtime mode reads a body property the JSON body leaves
out from the query string, an upload or a form field (the documented order path → body → query → files → form).
For a class whose body the document declares as JSON beside a form or multipart media type, such a value was
built without its schema being asked: `maxLength`, `pattern`, `minimum` / `maximum`, `format`, `maxItems`, an
item's and a nested object's limits and `additionalProperties: false` were all skipped for `?slug=…` beside
`{"title": "t"}`, under `application/json` and `application/merge-patch+json` alike. The same held for a class
composed with `allOf` that no operation declares media types for. Every value is now judged by the property's
schema whatever source carried it, in the validator's words: a value from the query, the form or an attribute as
text, and the JSON body beside it as JSON, as it is judged with no other source — read as text, the JSON string
`"12345"` passed `type: [string, integer], maxLength: 3` as the integer 12345, and `"999"` was refused by
`maximum: 5` as a number. The request is judged in one reading, each value as it was sent, so a schema over
the body as a whole — a root `anyOf`, `oneOf`, `not`, `if`/`then`/`else` — sees the JSON values as JSON too:
read as text, `{"either": "12345"}` beside `?slug=ab` passed an `if` of `maxLength: 3` as a number and skipped
the `else` that requires `note`, and `{"either": "12"}` matched both branches of `oneOf: [{integer}, {string}]`
and was refused. A validator of your own given to the deserializer keeps the reading by property. A JSON body value refused for its type beside a query value now reads as alone
(`param "qty" must be of type integer.`, where it read `expects int, got string`). A valid value is read as
before; a class declared as JSON only still reads nothing from the query or the form. Re-copy the runtime services
(`--runtime-services-directory`) where they are vendored — the generated DTOs do not change.

**Security — request attribute judged as the property.** A request attribute — a path placeholder, a Laravel
route parameter — named like a body property outranks the body, for every class, the JSON-only ones included, and
its value was built unchecked: `/widgets/{slug}` filled a `slug` limited to five characters with any text. The
attribute still wins, and is now judged as the property it fills; the body it stands in for is judged whole as
well. One reading changes with it: a `required` property carried by an attribute alone is accepted, as the source
order always said — it was refused as missing before.

**Security — route value cannot retag a body.** A discriminated class (`Vehicle`, mapping `car` to `Car` and `bike`
to `Bike`) picked its subclass from the body's tag, and a request attribute named like the tag then filled the
property: `/vehicles/car` beside `{"kind": "bike", "doors": 99}` built a `Bike` holding `kind: car`, the `Car`
field `doors` dropped unjudged. The tag is now read where the tag property is filled from — the attribute, then
the body, then the query, the form or an upload — so the subclass built is the one the object's tag names, and it
is judged as such (`param "doors" must be less than or equal to 5.`); the body is still judged whole as the subclass
its own tag names. A tag carried by the query alone, for a class that reads the query, builds the subclass it
names too — it built the base before.

**Security — request without a JSON body judged.** A request with no `Content-Type` and no body, an empty form
post, or an empty optional query value (`?qty=`) beside a JSON body of a class no operation declares media types
for was built by the straight-line hydrator, which asks nothing of the schema: `minProperties`, an `anyOf` of
`required` names and — in the `?qty=` case — every limit of the body's own values were skipped, and an empty
object came out. Such a request is judged by the class's schema like any other. Its wording follows: a missing
required property reads `param "name" is required.`, as under `application/json`, where it read
`Required parameter "name" not found in request.`

**runtime: no enum class name to the client.** A value refused while an enum is built was answered
`param "role" expects enum App\Dto\WidgetRole, got "admin". Allowed: guest, member.` — the PHP class is the
server's vocabulary (5.3.7). It reads as the validator writes it: `param "role" must be one of: "guest",
"member".` The same for a null or a scalar where a nested object is expected: `expects object, got null`,
`Cannot deserialize nested DTO from non-array value`. A hand-written DTO without a wire schema sees the new
wording for every enum refusal.

**Security — a small body could exhaust memory (yii3) or seconds of CPU (symfony, yii3).** A class that reaches
itself (`child: $ref Node`) was walked again from every object of a nested chain, and yii3 rebuilt each object's
data once per ancestor: a 4 KB body nested 505 deep took 1.2 s and 412 MB in yii3 and answered with 250 errors in
a megabyte of response. Each object checks itself now, an object's data is built once per validation, and a body
nested past the limit is refused with one failure (`payload exceeds maximum validation depth.`), in 40 ms. An error
below nested self-referencing objects is reported once, by the object it belongs to, no longer once per ancestor.
yii3 DTOs gain a private `$openApiValidationMemo` and an override of `processValidationResult()` that calls the
parent. Regenerate the DTOs.

**Security — refusal lists 100 failures at most.** Every wrong member of a list or a map was reported,
each with its message, path and violation, and the lists were copied as they grew: 100,000 strings where integers
were asked for took 33–81 s to refuse. A validation now reports a hundred failures at most and stops walking a
container once it holds that many; the same body is refused in 0.01–0.2 s, and 2,000 items built to make a
backtracking `pattern` fail stop at the hundredth (0.03–0.08 s instead of 0.7–1.5 s). Below a hundred nothing
changes — every failure, in the order it had. A client that gets exactly a hundred may have more to fix. In yii3
a list of generated classes counts the failures of the library's own rules too: its items are validated through
`validateOpenApiNestedItem()` in place of a bare `Nested`, and a result keeps its first hundred — 20,000 items each
too long for a `maxLength: 1` answered with 20,000 failures in a megabyte, now with a hundred in 5 KB (yii3 still
builds and validates every item it holds: 20,000 take about a second, valid or not — `maxItems` bounds that). In
symfony the cap does not reach the serializer, which keeps an error per member it cannot build, nor Symfony's own
constraints on the items it built (`#[Assert\Length]` of each item of a list of classes): wire the listener of
[README.symfony.md](README.symfony.md#judging-the-body-as-the-client-sent-it) where a body can be large — it
refuses such a body from its text first.
Runtime mode: re-copy the runtime services; other modes: regenerate.

**Security — backtracking pattern stops generation.** A `pattern` with nested repetition (`^([a-z]+ ?)+$`) needs
about 200,000 regex steps to refuse a 17-character value, and PHP's backtrack limit lets each value spend a million:
2,000 such keys under `patternProperties`, which fail without producing an error, took 0.7–1.4 s. Generation warned
about such patterns; it now stops on them, naming each, unless `--allow-backtracking-patterns`
(`withBacktrackingPatternsAllowed()`) keeps them with the warning. The answer is at generation, not a step limit per
request: no limit tells a long valid value of an ordinary pattern (40 KB of base64) from a short hostile one. A
document with such a pattern needs the pattern rewritten (an atomic group or a possessive quantifier) or the option.

**Security — reserved keywords behind any pointer.** The keywords the generator writes for its own readings
(`x-php-schema-of`, `x-php-dto`, `x-php-instanceof`, `x-discriminator-map`, `x-openapi-recurse`, …) were taken
out of a document only where a schema stands; a `$ref` into a place the strip does not look — under an extension
(`#/x-defs/Widget`), into a `default` or an `example`, the same in another file — lifted its target into a class
as written. In runtime mode a `x-php-schema-of: 'App\Facade'` there made the deserializer and the validator call
`App\Facade::getOpenApiSchema()`, which any class with `__callStatic()` answers: a static call into a class of
the document's choosing. Every schema a pointer lifts is stripped now, with the same warning. The runtime services
also ask only a class that declares `getOpenApiSchema()` — a wire schema naming any other is a `LogicException`,
never a call. Regenerate, and re-copy the runtime services where they are vendored.

**Security — `$ref` reads only documents.** A `$ref` read any `.yaml`, `.yml` or `.json` file in the spec's tree
and copied what it pointed at into the generated classes: `config/secrets.yaml#/parameters` put a framework's
passwords into a schema's `default` and `enum`. A referenced file is read only when it is an OpenAPI or JSON Schema
document, and what its root claims is checked: `openapi` / `swagger` hold a version, `$schema` names a JSON Schema
or OpenAPI dialect (`json-schema.org`, `spec.openapis.org`), `components` holds component sections, `paths` and
`webhooks` hold path items, `$defs` / `definitions` hold schemas. One root keyword was enough before, so deployment
parameters, a `composer.json` or a tool's settings with a `$schema` of their own, a pipeline's root `definitions`, a
chart's `values.yaml` with root `components` and a data export with root `items` were read and printed. A file
admitted by its shape alone — a schema whole, bare named schemas (`shapes.yaml#/Side`), or groups of them — must be
schema keywords at every level (or `x-…`), and a schema that describes nothing but its `type` carries no `default`,
`example(s)` or `const`: typed settings (`database: {type: string, default: 'mysql://…'}`, a Terraform
`variables.tf.json`) are exactly such values. Beside a structure — `properties`, `items`, a composition, a `$ref`, an
`enum` — they are annotations and still read (`Pet.yaml` with its `example`, a colour `enum` with its `default`). Any other file stops generation and nothing of
it is printed. A schema file now refused reads again with `$schema: https://json-schema.org/draft/2020-12/schema` at
its root, or with its schemas under `$defs`.

**Security — composition diamonds refused.** Components that each name the next twice — `S0: allOf [S1, S1]`,
`S1: allOf [S2, S2]`, …, and the same with `oneOf`, `anyOf`, `not` or `if`/`then`/`else` — were read 2^N times:
thirty such lines (1.8 KB) held the generator for hours or ran it out of memory. A component whose compositions
read more than 20 000 schemas stops generation at once, naming it; the largest component of the demo corpus reads
65. A reference counts as what it reaches in any spelling — the file's own name before it (`spec.yaml#/…`,
`./spec.yaml#/…`), another file, a pointer deeper into a component — and a component inlined into the checks under
`patternProperties`, `propertyNames`, `dependentSchemas`, `contains`, `prefixItems` or `unevaluatedItems` counts
where it is inlined, with the maps and lists below it: twelve file-spelled levels took 4–14 s, sixteen levels of
`patternProperties` 23 s and 17 MB. The run as a whole is held to 40 000 (twenty per schema node its documents are
written in, when that is more; the demo corpus reads 601): forty one-line components over one diamond took 32 s.
Below the limits the slowest of these shapes generates in about 4 s, its output under about 20 MB. Below that, a
class an `allOf` reaches twice is read once. In laravel and laravel-data, which inline a class's property tree into
its rules path by path, a class whose tree has more than 100 000 property paths is refused too (three properties
naming the next class, ten deep; a class's own `additionalProperties` or `patternProperties` value counts as a path
too — one beside a property, both naming the next class, wrote 88 MB in 25 s thirty deep); runtime, symfony and yii3
name such a class once and still generate it. Generated code does not change.

**Security — hostile names refused cleanly.** A `!!binary` name or value, or a byte string given to
`generateFromArray()`, ended the run in an uncaught `JsonException`; a NUL byte in a `$ref` in a `ValueError`. Both
are an `[ERROR]` naming the place now. A schema named `DateTimeImmutable` or `UploadedFile` (every mode) or
`UnsetValue` (runtime) was a warning over files that never loaded or typed a property with the library's class: it
stops generation now — rename it, or give it a namespace of its own with `--ref-namespace`. A discriminator called
`this` of a laravel-data morph base was emitted as the parameter `$this`; it is `$this2`, as on its members.

**Union branches no field tells apart warned.** A `oneOf` or `anyOf` of object branches where none lists `required`
and the union has no `discriminator` cannot say which branch a value is: `anyOf: [{a: string, maxLength: 3},
{b: integer}]` accepts `{"a": "12345"}` through its second branch, and runtime mode builds the first — it declares
`a` — holding a value that class's own schema refuses. The value is judged by the whole union either way; what is
ambiguous is the class it becomes. Choosing the branch that accepts would lose the keys it does not declare, so
generation now warns about such a union instead, naming its branches: give each branch `required` fields of its
own, or a `discriminator`.

**Security — parameter name out of comments.** A query parameter's name was printed into a `//` comment of the
generated code (symfony, laravel, laravel-data), and nothing folded a line break out of it: a document naming a
parameter `"page\n\\touch('…');\n//"` closed the comment and its next line ran as code — in laravel on every
request to the route, in symfony whenever the DTO was built. The comments say `?<name>=` now, with no value of the
document in them, and a test refuses any template that prints into a line comment. Regenerate after upgrading;
the DTOs change only in those comments.

**Generator version in file header.** Every generated file — class, enum, union interface, trait, FormRequest,
in every mode — names the generator that wrote it, on the line below "Do not edit this file manually.":
` * Generated by michaelalexeevweb/openapi-php-dto-generator 5.3.14.` The version is the one Composer installed
(`dev-master@2af8bfc` for a branch required as a dependency, `unknown` when Composer cannot say), so a build can
refuse code an older generator wrote: [README.cli.md](README.cli.md#generator-version-in-the-header) has the
`grep -L` check. It is on by default, so the first regeneration after the upgrade adds one line to every file;
`--no-generator-version` (`withGeneratorVersion(false)` from PHP) leaves it out. The runtime services
`--runtime-services-directory` copies are source files of the package, not generated code, and carry no such line.

## 5.3.12 — 2026-12-18

- symfony: recursive class branch inside allOf
- runtime: recursion folded, any depth
- laravel: cycle classes folded once
- symfony: list alias of itself
- symfony: class branch below unevaluated*
- symfony: raw-object checks derived
- `$ref` beside `unevaluatedProperties`: no endless classes
- symfony, yii3: recursive class below unevaluatedProperties
- list or map alias in allOf beside a keyword
- laravel-data 4.24: union and null-item check kept
- generator: long methods split
- runtime services: long methods split

**symfony: recursive class branch inside allOf.** A union inside an `allOf` member whose branch names a class
that reaches itself — `allOf: [{anyOf: [{$ref: Branch}], minProperties: 1}, {$ref: Leaf}]` — was read as "is that
class". The value is the class the `allOf` builds, so symfony refused every payload as matching no branch, as a
property and as a list item (since 5.3.8). The branch now re-enters the class's fold, which judges the built object
by its payload view; a union component that reaches itself is handled the same way.

**runtime: recursion folded, any depth.** A reference to a class that reaches itself below a list of lists, a
map of maps, `prefixItems`, a union under a container or `contains` / `not` / `if` was unrolled twice in
`getConstraints()`, and every level past that was judged by its type alone. It points at the class's own schema
now (`x-php-schema-of`), so a broken value six levels down is refused like one at the top, and a recursive class's
constraints shrink to a fraction. Regenerate the DTOs and re-copy the runtime services together: the new
`DtoValidator` lets `null` past such a check when the reference is nullable.

**laravel: cycle classes folded once.** In a cycle of several classes (`Hoop → Coil → Loop → Hoop`) each class's
fold wrote the others out in full; it points at their folds now, so the classes of a three-class cycle are written
three times instead of nine.

**symfony: list alias of itself.** A list that holds itself (`Grid: array of (int | Grid)`) was spelled out twice
and then checked as a class nothing builds, so a valid list three levels down was refused. The level past the
spelled-out ones re-enters the alias's fold; runtime checks it by its declared type.

**symfony: class branch below unevaluated\*.** A union naming a class below `unevaluatedProperties` or
`unevaluatedItems`, where nothing is built, kept a bare "is that class" branch: a `oneOf` refused a valid value,
and an `anyOf` or a `not` around it never met the class's own checks. The branch carries the class written out
now, as everywhere else a decoded value meets a class.

**symfony: raw-object checks derived.** Which branches of a composition meet a built DTO and which meet the
decoded array was decided by four walks over five keyword lists, each grown by a fix. One walk now derives it from
the PHP type each property is written with, over every keyword that holds a schema. The demo corpus comes out the
same byte for byte.

**`$ref` beside `unevaluatedProperties`: no endless classes.** A reference with `unevaluatedProperties` beside
it becomes a class of its own that holds its target's schema — and when the target reaches that reference again
(`Fern: {properties: {next: {$ref: Fern, unevaluatedProperties: false}}}`), each class built one more (`FernNext`,
`FernNextNext`, …) until the generator ran out of memory, in every mode, since 2.15.132. Such a reference is one
class now, directly, through several classes, and below a list, a map, an inline object or a union branch; a
reference that does not reach itself keeps a class per property. Symfony and yii3 also judged it in the target's
fold by the keyword alone and refused every key of the value.

**symfony, yii3: recursive class below unevaluatedProperties.** `{allOf: [{$ref: Fern}], unevaluatedProperties:
false}` where `Fern` reaches itself refused every key of a valid value as unevaluated, from inside the class and
from outside it. Of the `allOf` only the names it evaluates are kept, but a class that reaches itself stood there as
the marker of its fold, which names none. The names are read off the fold now, as they are from a class written out.

**List or map alias in allOf beside a keyword.** A component that is a list, a tuple or a map, named by a
one-member `allOf` with an asserting keyword beside it — `{allOf: [{$ref: Plot}], unevaluatedItems: false}`, likewise
`unevaluatedProperties`, `contains`, `not`, `if`, `const`, a union — was typed by the component's name. For a list
that is a class nothing writes: symfony refused every list, laravel and laravel-data crashed, yii3 let a broken bound
through; for a map it was a class that checked none of the values. Such a wrapper is now read as the bare
`{$ref: Plot, …}` it equals, so the value is the list or map in every mode and the keyword beside it is checked
together with the component's own.

**laravel-data 4.24: union and null-item check kept.** spatie/laravel-data 4.24 validates a payload it builds
from (`from($request)`, `validateAndCreate()`) without calling the class's `validate()`, where the generated check
of a non-object in a discriminated union position and of a null item in a list or map of classes ran. On 4.24 such a
payload was accepted, or ended in `CannotCreateData`. The check now also runs in `withValidator()`, which 4.23 and
4.24 both call, so both versions refuse the same payloads with the same error keys.

**Generator: long methods split.** The methods that grew past a few hundred lines are cut into named steps:
the walk the validation trait is written from (one method of about 2200 lines, now one region per keyword
family), the class renderers of every mode, the parameter readers of yii3 and laravel-data, the type
resolution of a property, the constraint extraction, the inlining of nested containers and the run's last
phase. Nothing generated changes: the golden corpus is the same byte for byte.

**Runtime services: long methods split.** `DtoDeserializer` (value casting, class metadata, parameter
decoding) and `DtoValidator` (composition, conditionals, object and array keywords) are cut the same way. No
public member changed, every message and its order are the same, and the validator runs as fast as before —
a split that cost speed was left out.

## 5.3.11 — 2026-12-18

- validation trait split in three
- generator: interpreter filter split out
- golden corpus: runs per mode

**Validation trait split in three.** The validation trait of symfony, laravel, laravel-data and yii3
(`OpenApi<Mode>Validation`) held the walk over the schema, the keyword verdicts and the format checks in one
file of about 2500 lines. The verdicts (`const`, `enum`, `type`, the length, number and count bounds,
`uniqueItems`, comparing two JSON values) are now `OpenApi<Mode>KeywordChecks`, the formats with the
`pattern` dialect and `content*` are `OpenApi<Mode>FormatChecks`; the validation trait `use`s both — named to
sort before it, so a directory loaded file by file in name order still loads. Every
method is the same text as before, only the file it is in changed. The two new files are written wherever the
validation trait is — beside the DTOs, or into `--traits-directory` — and a DTO still names only the
validation trait, so regenerating is all an application does. A schema named like one of the new traits is
refused, as one named like the validation trait was. `OpenApiWireValidation` stays one file;
its methods come in a new order (the walk, then the keyword checks, then the format checks), with the same text.

**Generator: interpreter filter split out.** What decides which keywords the interpreter judges moved from
`SchemaInterpreterRenderer` to its own class, one method per keyword family; the symfony parameter reader and
the runtime deserializer's main loop were cut into named steps the same way. Nothing generated changes.

**Golden corpus: runs per mode.** `make golden` and the new `make golden-check` run the corpus test as one
process per mode, about five times faster. Nothing generated changes.

## 5.3.10 — 2026-12-18

- symfony: merged `anyOf` counts as evaluated
- symfony: raw branches attached in one place
- output invariants: no bare class in a raw schema

**symfony: merged `anyOf` counts as evaluated.** A regression of 5.3.8. A closed item — `unevaluatedProperties:
false` — whose branch names a class with an `anyOf` merged into it, `anyOf: [{allOf: [$ref Self, {anyOf:
[{required: [b]}, {additionalProperties: {}}]}]}]`, refused `{"y": -1}` as having an unevaluated property.
The keys a branch evaluates were counted from the class's schema alone, while the checks judged the branch
with what is written beside the class (5.3.9); both read it the same way now. The fix is one line of the
shared validation trait (`openApiRawObjectSchema()` in the walk that counts evaluated keys), so the trait
changes in every mode that writes one — symfony, laravel, laravel-data and yii3; the DTO classes do not.

**symfony: raw branches attached in one place.** A class branch that meets the decoded array rather than a
built object — below a property held as `array`, in a recursive fold, on the class's own `oneOf` / `anyOf` /
`allOf` — points at the schema the array is judged by. Seven places attached it, at different steps, and a
step in between could drop it: the 5.3.9 regressions were two such steps. One rule
(`SymfonyRawBranches::attached()`) now decides it, applied before the filter that reads it and once more after
the last step that adds a branch. On its own this changes no generated code.

**Output invariants: no bare class in a raw schema.** The soak's check of the generated output now also looks
inside every schema written out for the decoded array: a class branch there meets an array too, and must
point at its own.

## 5.3.9 — 2026-12-17

- symfony: `allOf` of classes: no false refusal
- symfony: `oneOf` beside a class branch kept
- laravel: output independent of component order
- output invariants: markers, size, raw branches
- component order: checked in every mode

**symfony: `allOf` of classes: no false refusal.** A regression of 5.3.8. A class merged from `allOf`
parts that name classes — `allOf: [{oneOf: [$ref Pebble]}, {anyOf: [$ref Hoop, {unevaluatedProperties:
false}]}]`, where `Pebble` and `Hoop` reach themselves — refused every payload as matching no `oneOf`
branch. The branches the class puts back for `unevaluatedProperties` came back as bare "is that class",
and the class's own payload view is an array: they now point at the class's schema for it, as its other
branches do.

**symfony: `oneOf` beside a class branch kept.** A regression of 5.3.8. An `allOf` part's `oneOf` merged
into a branch that names a class — `items: {oneOf: [{allOf: [{oneOf: [Self, Four]}, Self]}, {}]}` — was
dropped when a raw item met the branch: only the class's own schema judged it, the branch matched although
its `oneOf` matched twice, and `{"b": null}` was refused as matching two branches. Every keyword beside the
class is judged with it again.

**laravel: output independent of component order.** Which classes a class reaches is asked in passing while
a class renders, and the answer is kept for the run. Working it out extracted properties, and that recorded
recursive folds for the class in hand, spent the inlining count of the extraction it interrupted and its
spelled-out branches — once, for whichever class asked first. A fold came out written one level deeper or
not, depending on the order the document lists its components. Both readings judged alike; the question
now leaves the extraction as it found it, and the output is the same in any order.

**Output invariants.** The soak now checks the generated output as a whole as well as payload by payload
(`tests/Fuzz/GeneratedOutputInvariants.php`): every `x-openapi-recurse` marker names a fold of its class,
no `x-php-raw-object` is empty, every `x-php-instanceof` names something that exists, no file is over
2 MB, and in symfony every class branch that meets the decoded array — in a fold, on a class's own
`oneOf` / `anyOf` / `allOf` — carries the schema that array is judged by. The two symfony bugs above
break that last rule, and fail it without a payload. A probe full of cycles stays below 4 MB in every mode
(`testACycleStaysSmall`).

**Component order: checked in every mode.** The demo corpora and the soak's findings, generated with their
components listed backwards, must give the same classes byte for byte, apart from the two lists that follow
the document's order by design: the interfaces a class implements and the members a union names
(`ComponentOrderIndependenceTest`, `testTheComponentOrderDecidesNothing`).

## 5.3.8 — 2026-12-17

- subtype through an intermediate: no loop
- symfony, yii3: such a subtype implements its base
- nesting refusal: colon outside the name
- laravel: no class built from a list
- symfony: class merged with its own reference
- symfony: class branch of a raw item
- symfony: cycles below a raw list
- symfony, yii3: closed branch stays closed
- yii3: body nested in itself: no crash
- laravel: `[]` picks the validated member
- compositions soak: subtypes, depth refusals
- README.symfony: `acceptFormat: 'json'`

**A subtype through an intermediate: no loop.** A discriminated base whose subtypes include it through a
schema between them — `Cat: allOf [Pet]`, `Pet: allOf [Animal, {name}]`, Animal's mapping naming Cat —
refused every payload, a valid one too, with "schema nesting exceeds 256 levels" in runtime and
"exceeds maximum validation depth" in laravel and laravel-data. Pet's `allOf` member Animal is a parent, as a direct subtype's is, but it
was judged with the dispatch its tag makes: Animal led to Cat, Cat to Pet, Pet back to Animal. A base is
judged without its dispatch now wherever it is the parent of a schema one of its subtypes inherits from.

**symfony, yii3: such a subtype implements its base.** The same shape in the two modes that write the
base as an interface: the subtype found its interfaces by walking up its parents, and the walk stopped at
Pet, which no mapping names. Cat did not implement Animal, and the serializer's Cat for an `Animal`
property was refused by PHP. The mapping is read as well now, as laravel already did.

**Nesting refusal: colon outside the name.** "param \"kind:\" schema nesting exceeds 256 levels." put
the colon inside the quoted name; it reads "param \"kind\" exceeds 256 levels of schema nesting." now.

**laravel: no class built from a list.** Inside a recursion, a union of classes handed a JSON array one
level down: the classes' folds named no `type`, Laravel's `array` takes a list, so the list passed every
class and `fromValidated()` built the first of them from it — a `TypeError` for a payload runtime accepts.
A class's fold asserts `type: object` now. laravel-data too.

**symfony: class merged with its own reference.** A property `allOf: [{anyOf: [$ref Probe, ...]}, {oneOf:
[$ref Probe], properties: {}}]` inside Probe is a class of its own in symfony, merged from the parts. It
judges its own fields, an array, and the branch "is a Probe" never matched one: every payload was refused
as matching no `oneOf` branch. Such a branch judges the fields against the class written out now.

**symfony: class branch of a raw item.** A list typed `array` builds nothing for its items, and a class
branch of their union met the decoded item: in a `oneOf` it never matched, and a valid item was refused
with the reasons of the branches it does not match. Every class branch below a property that holds no
class carries the class written out now, as `array|Pet` already did.

**symfony: cycles below a raw list.** Below a list typed `array` nothing is built, and a class that reaches
itself there was spelled out to the unrolling bound and judged past it by its type alone. That loosened every
`oneOf` above it, and a loosened `oneOf` is dropped: `{"f": [{"f": 5}]}` passed `items: {anyOf: [..., {allOf:
[..., {oneOf: [$ref Probe]}]}]}`, its `f` no list. Such a cycle re-enters its class's schema now, stored once
(`OPENAPI_RECURSIVE_SCHEMAS`), as yii3 has done since 5.3.5. In that schema a branch naming a class meets the
decoded array as well, and points at the class's own stored schema for it: read as "is that class", an item
of the list under `z` in `items: {oneOf: [..., $ref Probe], properties: {z: $ref Probe}}` matched no branch.
A class that reaches itself is no longer unrolled at all, in symfony as in yii3, and every branch naming
it carries its fold for a raw value (`items: {oneOf: [$ref Two, $ref Self]}` refused `{"x": "one"}`): unrolled, one schema came to
79 MB and refused to generate, and the class written out at the end of the unrolling came out empty — the
item `oneOf: [$ref Hoop, $ref Probe]`, `Hoop` a cycle, took every raw item as a `Hoop` too. Keywords beside
such a branch (`{allOf: [$ref Probe], unevaluatedProperties: false}`) are judged with the class's schema.

**symfony, yii3: closed branch stays closed.** An `unevaluatedProperties` beside a branch read as a class is
not judged: the class evaluates no names. The interpreter looked for such a class anywhere below, and found one
three properties down in a reference spelled out: `{allOf: [$ref Probe], unevaluatedProperties: false}` lost
its closing keyword as a `oneOf` branch, and matched beside its neighbour — `{"b": 1}` was refused as matching
two. Only the branches applied to the object itself count now.

**yii3: body nested in itself: no crash.** A request body named in another place is built there as a twin
without `#[FromBody]` (5.3.4), but a reference inside an `allOf` was taken for a class extending the body,
wherever the `allOf` stood. `f: {allOf: [{$ref: Probe}]}` in the body `Probe` typed `f` the body itself;
building `f` re-read the whole request, which held `f` again, and the hydrator recursed until the process
died. Only the `allOf` of a component or of a media type's schema extends the body now; below a property it
names the twin.

**laravel: `[]` picks the validated member.** A union of classes is built as the member its schema matches,
judged against `validated()`, which holds `{}` and `[]` alike. Read so, `"x": []` matched `x: {$ref: Probe}`
beside an open object in a `oneOf`: the member matched twice, though the validator had read the raw body and
passed the list, and the next member was built of the payload — a `TypeError`. The member is matched with
every map an object and every `[]` a list as well now, the body as sent. laravel-data too.

**Compositions soak: subtypes, depth refusals.** The framework compositions soak knew a base only with
direct subtypes; it draws one whose subtypes reach it through a schema between them as well, with payloads
for each. A nesting-depth refusal is a finding in any mode now, runtime included: runtime is the soak's
reference, and refusing valid data itself, it agreed with the modes that did the same.

**README.symfony: `acceptFormat: 'json'`.** `#[MapRequestPayload]` reads form, JSON and XML bodies alike, so
an operation the spec gives a JSON body only took a form body too. The README writes
`#[MapRequestPayload(acceptFormat: 'json')]` for those, which answers 415 to anything else.

## 5.3.7 — 2026-12-17

- `ext-tokenizer`: required
- README: PHP extensions of the runtime
- runtime: no class name to the client
- wrong type for an `enum`: one message

**`ext-tokenizer`.** The generator and the runtime services read PHP source with `PhpToken`, and the
extension has no polyfill, but `composer.json` did not ask for it: a PHP built without it installed the
package and failed at the first DTO. It is required now. A project that copies the services with
`--runtime-services-directory` owns that code, so a dependency analyser asks for the extension in the
project's own `composer.json` as well.

**PHP extensions of the runtime.** [README.runtime](README.runtime.md#php-extensions-the-services-need)
lists what the services need: `ext-tokenizer` always, `ext-mbstring` and `ext-ctype` where the Symfony
polyfills are not installed — the generator in `require-dev` with a `--no-dev` production build, or the
services copied into the project.

**No class name to the client.** Three refusals of a request body named the PHP class that reads it:
"The body of App\Dto\NotesPostRequest must be application/json, got Content-Type …", "A body that is the
union … must be application/json.", "JSON body is not a …". The class is the server's vocabulary, and the
message is the client's answer: they read "The body must be application/json, got Content-Type …", "The
body must be application/json." and "The body matches no member of the union." now. The errors that tell
the DEVELOPER something about the code — a DTO generated before 5.0, a union with no members to build —
still name it.

**A wrong type for an `enum`: one message.** `?withAll=nonsense` for `{type: integer, enum: [0, 1]}` was
refused twice over, "must be one of: 0, 1." and "must be of type integer.", in runtime and in the
interpreter laravel and laravel-data run. The `type` refuses the value already, so `enum` and `const` say
nothing more about a value of the wrong type. The verdict is the same; symfony and yii3 said it once
already.

## 5.3.6 — 2026-12-17

- query boolean sent as a list: refused as one
- yii3: `?flag[]=false` no longer `true`
- yii3: `?ids[]=` empty item refused
- parameters soak: list forms of a value
- discriminator tag: one enum, not two
- discriminator values: in the schema's order
- README: `""` is no `format: uri`

**A list for a query boolean.** `?flag[]=true` of an optional boolean query parameter. symfony refused it with
the serializer's sentence about the constructor's raw type, "This value should be of type null|string." (5.3.5),
which names no boolean; it takes the list now and refuses it at the field, "must be of type boolean", as every
other mode does. yii3 declared such a parameter `bool|string`, and its hydrator cast any array to `true`:
`?flag[]=false` was held as `true`. It is declared `bool|string|array` now, the list kept as sent and refused.
The same holds for a boolean path, header or cookie parameter in yii3.

**An empty item of a query list in yii3.** `?ids[]=` sends an exploded list one empty item. yii3 reads such a
list with `ToArrayOfStrings(removeEmpty: true)`, so that `?ids=` is the empty list as runtime reads it, and
that dropped the empty item as well: `?ids[]=` of an integer or enum list was accepted as `[]` where every
other mode refuses it. The raw check before the reader refuses it now wherever the item cannot be `""` (an
integer, number or enum item, a string with a `format`, `pattern` or `minLength`). Where it can — a string or
boolean item — it is still dropped, as `?ids=` and `?ids[]=` read alike after the reader: README.support-matrix
states it.

**The parameters soak sends list forms.** A query value now goes out as `p[]=v`, `p[]=v&p[]=w`, `p[]=` or
`p[k]=v` as well. In every release so far no request of the soak had that shape, and both yii3 findings
above were of it.

**One enum for a discriminator's tag.** A tag naming an enum component (`kind: {$ref: Kind}`) whose values are
exactly the mapping's was held to them twice: once by its own enum, once by an enum of the mapping's keys beside
it, in a subtype's `OPENAPI_WIRE_SCHEMA` (5.3.5) and in yii3's check of the base's union. The value was checked
twice and one error shown; the second enum is gone. Where it still stands — the class types the tag as a plain
string held to the mapping, and a value the mapping does not name is refused there alone — the values follow
the tag's enum: a refusal named them in mapping order (`role, location, twitter, linkedin`) where the schema
listed them otherwise.

**`""` in a `format: uri` field.** Refused in every mode, with or without `--wire-validation`, as runtime
refuses it: the empty string is no URI. Symfony's `#[Assert\Url]`, used for `format: url` before 5.3.5, let
it pass, as it skips every blank value. README.symfony now says so: a client clearing an optional URL sends
`null` (a nullable field) or leaves the key out.

## 5.3.5 — 2026-12-17

- symfony: empty query boolean, any 7.4
- `format: url` read as `uri`, every mode
- recursive schemas: generated in seconds
- yii3: recursion folded, any depth
- laravel: recursion folded, megabytes not tens
- cycles through several classes
- dropped union: no false refusal
- unrolling bound: per property, not per document
- `allOf` naming a recursive class: checked
- generator's own `x-` keywords: reserved
- class beside `allOf` properties: written
- union's own discriminator: no `ValueError`
- soak: recursion, cycles, discriminators

**An empty query boolean on any Symfony 7.4.** `?flag=` of an optional boolean query parameter is a parameter
not sent since 5.3.2 — in every mode but symfony, which left it to the serializer. Its reading changed inside
7.4: 7.4.6 to about 7.4.20 refused it ("This value should be of type bool.", a 404 through `#[MapQueryString]`),
later ones read it as `false` — a `default: true` lost — and, through a nullable type, `?flag=x` as not sent.
The DTO takes an optional query boolean as text now, a `?string` constructor parameter, and reads it itself on
every version: the empty text is not sent, `1` / `true` / `yes` / `on` and `0` / `false` / `no` / `off` are the
boolean, as runtime reads them, and any other text is refused at the field ("must be of type boolean").
`create()` and the setter keep their `bool`.

**`format: url`.** Not a JSON Schema format, but a spec that writes it means a URL. runtime and both Laravel
modes judged nothing, symfony (`#[Assert\Url]`) and yii3 (`Url`) judged a property by their own rules and a
list item not at all — `""` and `"x"` were accepted or refused by mode. It reads as `uri` everywhere now:
absolute, a URN included.

**Recursive schemas.** A schema naming its own class in several branches — `f: {anyOf: [{$ref: Probe}, …],
allOf: [{$ref: Probe}, …]}` inside `Probe` — was unrolled twice down every branch, and each copy walked again by
the extraction that reached it: symfony wrote a 317 MB class (1.4 million lines) and failed the output limit,
yii3 wrote 150 to 344 MB, laravel and laravel-data ran past two minutes and several gigabytes or crashed on
"Undefined constant OPENAPI_RECURSIVE_SCHEMAS". Per mode now:

- **yii3** folds a class that reaches itself, as the Laravel modes did: its schema is written once into the
  DTO's `OPENAPI_RECURSIVE_SCHEMAS` constant, and the reference becomes `['x-openapi-recurse' => 'Probe']`,
  which the generated trait re-enters as deep as the body goes (`OPENAPI_MAX_VALIDATION_DEPTH`, 256, stops a
  runaway one). The fold is judged over the decoded array and over a built DTO alike. A cycle through any
  number of classes — `Hoop → Coil → Loop → Hoop` — is found and each class on it folded. The demo corpus's
  `TreeNode` is checked at every depth now, not three levels down;
- **laravel, laravel-data** fold everywhere the reference was still unrolled — a class's own properties,
  unions, nested containers: the demo corpus's `TreeNode` held its tree three levels deep and checked nothing
  below, now `['type' => 'object', 'x-openapi-recurse' => 'TreeNode']`, checked at every depth; the recursive
  soak schema came to 44 MB and 263 MB of memory, now 2.3 MB and 79 MB. The constant is declared wherever a
  marker points to it, its folds in name order;
- **symfony** judges a nested DTO by its own constraints, so it keeps the bounded unrolling: a reference whose
  class reaches itself is unrolled a bounded number of times per extraction, union branches spelled out a
  bounded number of times, and past that the reference is judged by its type alone.

**A union no check could read, inside another.** A union with a branch the extraction cannot judge — a
reference back into the class being written, under `allOf` — is dropped, which lets more through and is
safe on its own. Under a `oneOf` branch, a `not` or an `if` it is not: the branch matched more, and
`{"b": 1}` matched two branches of a `oneOf` it matched one of; beside `unevaluatedProperties: false`, the keys
the union would have evaluated were refused. Such a branch, `not`, `if` or `unevaluated*` is dropped in turn
now (symfony, laravel, laravel-data, yii3). An `unevaluatedProperties` beside a branch that is a fold reads
what the fold evaluates (yii3).

**The generator's own `x-` keywords, reserved.** The generator writes its readings into a schema as
`x-` keywords — `x-php-*`, `x-opg-*`, `x-openapi-recurse`, `x-discriminator-*`, `x-parameter-*`,
`x-null-is-typed` — and a document that wrote one was read as the generator's: `x-openapi-recurse: Gadget`
on a property judged it by another class, `x-php-loosened` switched a check off, in every mode. They are
taken out of the document as it is read now, with a warning naming where each stood. A property NAMED so,
data (`example`, `default`, `enum`, `const`) and another extension's value are left as written.

**An `allOf` branch naming a recursive class.** `child: {anyOf: [{allOf: [{$ref: Tree}, {required: [v]}]},
{type: null}]}` lost its whole union in yii3 — the reference was read as unjudgeable — and `child` was
checked by nothing. The fragment is the class's fold now, beside the others, checked at every depth; a fold
that lost such a union matched every object, and a `oneOf` around it refused valid bodies as matching twice.
`allOf: [{$ref: Tree}, {$ref: Tree}]` no longer merges to nothing either. In runtime the same branch beside
a `{type: object}` built the class over a body the other member admitted (`Required parameter "f.a" not
found`); the class is read as the type it declares there.

**A bound that ran across the document.** The count of repeated unrollings was meant per property but ran
on across every class of the document: in a large one a class that came nowhere near the bound hit it, its
union branch was judged as "is that class" over a decoded array, and symfony refused `{"b": {}}` that
matched another branch. How a class is written no longer depends on what was written before it.

**A class implied by properties beside an `allOf`.** `{allOf: [{…}], properties: {z: {allOf: [{$ref: Four},
{required: [y]}]}}}` named an inline class for `z` that was never written: laravel-data failed with "Class not
found". The properties beside the `allOf` are walked for the classes they imply.

**A union's own discriminator.** A union whose `discriminator.mapping` names tags other than the base's —
`round` / `square` over members of a base that maps `circle` / `square` — read its members as subtypes of the
base, whose tag property the class types as an enum of the base's mapping values. The wire schema let any
string through, so laravel and laravel-data built the member with a tag the enum has no case for: a
`ValueError` where runtime refused the value. The tag keeps the base's values in the wire schema now.

The composition soak now generates recursive probes, cycles through three and four components, discriminated
unions and deeper nesting, which is how these were found; each finding is in `testEveryFindingStaysFixed()`.

## 5.3.4 — 2026-12-16

- allOf narrowing an item class: no merge conflict
- compositions soak: every mode against runtime
- keywords soak: every mode against runtime
- oneOf / anyOf / allOf: 20 readings aligned
- not / if / unevaluated*: readings aligned
- boolean subschemas, empty `[]`: aligned
- recursive union branch: no crash
- yii3: nested request body twin

**A narrower item class.** An `allOf` branch that restates a property with a class that `allOf`-includes the
parent's — `items: WidgetRead` over `items: Widget`, where `WidgetRead` is `allOf: [Widget, {required:
[tint]}]` — narrows it: every WidgetRead is a Widget. The four framework modes stopped generation with
"Property merge conflict … array<Widget> vs array<WidgetRead>" and wrote nothing; the class holds the
narrower type now, as 2.x did, through `array<…>` and a nullable type alike.

**Two declarations no value is both.** `a: string` beside `a: integer` under one `allOf` leaves the key only
absent. symfony, laravel-data and yii3 refused to generate the document ("Property merge conflict"); every mode
now holds a `mixed` slot judged by both declarations, which refuses a value that does not satisfy both, and warns.

**A soak of the compositions in every mode.** `FrameworkCompositionSoakTest` takes the random `allOf` / `anyOf`
/ `oneOf` compositions `CompositionSoakTest` judged in runtime alone — nested three deep, with `required`,
`not`, `if` / `then`, `minProperties`, `unevaluatedProperties`, closed objects — and restated properties, and
generates each in all five modes, as a property and as a list item; every mode must generate where runtime
does and answer each body as runtime does (symfony and yii3 through `validateOpenApiBody()`, then the
framework). Documented framework readings are recognised by what they did, not by their wording: a union
built as the class whose name sorts first, keys a built class does not declare dropped, `[]` and `{}` one
value. It ran on 100 000 + 100 000 + 1 000 000 compositions before this release; every disagreement it found,
shrunk to the schema and the body that showed it, is fixed here and stays in `testEveryFindingStaysFixed()`:

- symfony, yii3: an `allOf` inside a `oneOf` / `anyOf` branch was left to a class nothing builds there — the
  branch kept `type: object` and matched every object (`{}` for `oneOf: [{allOf: [Two, Four]}, One]` refused as
  matching twice); judged where it stands now, a single `$ref` beside other fragments spelled out;
- every framework mode: a `oneOf` / `anyOf` branch asserting nothing (`{properties: {}}`) dropped the whole
  keyword as "unjudgeable" — it matches every value, and counts;
- yii3: the union branches it holds as the decoded array were written out at the top only — a `$ref` to a
  class one union down, and a union inside an `allOf` member, went unchecked;
- symfony, yii3: an `allOf` class merged its fragments into one map, a later fragment's `oneOf` / `anyOf` /
  `not` replacing the earlier one's, a `then` landing beside another fragment's `if`, and a fragment's own
  `unevaluatedProperties: false` seeing the other fragments' keys; such keywords stay fragments of their own;
- symfony, yii3: an `unevaluatedProperties` whose applicator had to be left out (it requires a key the class
  does not declare) refused the keys that applicator evaluates — it is left out with it;
- symfony: a `$ref` nested in the class's own composition was "is an instance of" a class never built there;
  `minProperties` beside a class was `Assert\Count`, refusing every object as "of type array|\Countable";
  an object branch of an `anyOf` became `Assert\Type('array')`, refusing the object built by then;
- laravel: a list item or map value of an undiscriminated union threw "a union with no discriminator" when a
  member was an inline union with keywords beside it, an `allOf` of a reference, an `allOf` of a reference and
  a union, or a branch of assertions alone; it is built as its member, and a value only an assertions-only
  branch takes is refused by name;
- laravel, laravel-data: `[]` where an `allOf` member or every branch of a union asks for an object read as
  the empty object for one keyword and as a list for the one beside it, passing a `minProperties`;
- every mode: a property merged from two `allOf` fragments admitted `null` where only one did, and the class
  typed `int` died on it.

**A soak of the keywords in every mode.** `FrameworkKeywordSoakTest` does for every keyword what the
compositions soak does for `allOf` / `anyOf` / `oneOf`: random schemas of `not`, `if` / `then` / `else`,
`dependentSchemas`, `patternProperties`, `additionalProperties`, `unevaluatedProperties` / `unevaluatedItems`,
`prefixItems`, `contains`, formats, bounds and boolean subschemas, nested in one another and in unions, each
generated in all five modes as a property and as a list item and judged against runtime. It ran on 100 000 +
100 000 + 1 000 000 + 1 000 000 schemas before this release; what it found is fixed here and stays in
`testEveryFindingStaysFixed()`:

- every framework mode: a subschema that asserts nothing in a roundabout way — `{not: false}`, `{allOf:
  [true]}`, an `anyOf` with such a member — was dropped as unjudgeable, and the keyword above it went with it:
  `not: {not: {not: false}}` forbade nothing, `if: {allOf: [true]}` lost its `then`;
- every framework mode: a boolean `if` / `then` / `else` was skipped — `if: false` never applied `else`;
- every framework mode: `additionalProperties` took a name `dependentSchemas` or `allOf` evaluates as one of
  its own — it reads its sibling `properties` / `patternProperties` alone; a pattern whose schema checks
  nothing still evaluates its keys;
- every framework mode: a `oneOf` branch whose `null` comes from `type: [.., null]` or a `{type: null}` member
  of its own union is a match for null, not the 3.0 "or null" — null matching it and another branch matches twice;
- symfony, yii3: a built class inside `not`, `if` or a union branch was skipped as "checked by itself", so
  `not: {properties: {a: {type: integer}}}` took a built `a` for an integer;
- symfony, yii3: a PHP list is read twice — as the JSON array and as the object keyed 0, 1, … — and refused
  only when both readings fail; laravel, laravel-data read the raw JSON the same way;
- symfony: `format: hostname` in an `anyOf` branch asked for a TLD — a single label (`abc`) is a hostname;
  `NotNull` beside a union whose branches admit null; `AtLeastOneOf` beside a composed or integer branch;
- yii3: `maxLength` beside `type: integer` became `Length` on the int;
- laravel, laravel-data: a list item or property of a union with a branch that takes an object and names
  no class — `{properties: {}}`, `{if, then}`, a free-form `{type: object}` inside a nested union — threw "a
  union with no discriminator" or was built into the class beside it; such an item is held as sent, and a
  member is built only when the value matches it (`[]` read as the `{}` it stands for);
- every mode: `unevaluatedProperties: {enum: […]}` lost its members;
- every framework mode: an `enum` under `if` / `then` / `else`, `not` or `contains`, and inside a union branch
  held as the decoded array, was dropped as a PHP enum's business — nothing builds one there;
- every framework mode: a boolean member of `allOf` / `anyOf` / `oneOf` or a boolean `patternProperties`
  schema was skipped — `anyOf: [true]` matched nothing, `^x: true` left its keys to `additionalProperties:
  false`; an `allOf` with a `false` member, a union of `false` alone, and a `type` no `enum` / `const` beside
  it shares admit nothing, where merging had kept the rest;
- every framework mode: a branch whose `not` takes null was counted as the union's null branch;
- symfony, yii3: an item, a map value or an `unevaluated*` value inside `not`, `if` or a union branch was
  skipped when it was a built class — `if: {items: {type: integer}}` took a list of objects for integers;
- symfony, yii3: an enum case or a date the DTO built was counted as an empty object by `minProperties`;
- laravel, laravel-data: `[]` is read once, where the value meets the schema, for every keyword below alike —
  as the empty object where the node takes an object and no list, as the list everywhere else: `type: array`
  beside `oneOf: [{type: object}]` passed it as both, and `if: {type: object}` beside `then: {required: [b]}`
  passed it; `uniqueItems` reads `[[], {}]` as two empty objects in that reading; a `not` lets the empty
  value through where it passes as the other one, as `{"b": {}, "x1": []}` beside `b: {not: {type: array}}`;
- laravel, laravel-data: a key no value may hold (`allOf: [false, …]`) passed the check of the union member
  that declares it, and that member was built from a payload it refuses;
- laravel, laravel-data: a map value of an `allOf` every member of which admits null was typed non-null, and
  a `null` value crashed the builder;
- laravel-data: a union of a `format: date` and a `format: date-time` branch, one of them inside an `allOf`,
  was cast with the date-time patterns alone — a valid date crashed in `CannotCastDate`;
- every mode: a union branch made of an `allOf` every member of which takes null — `{allOf: [{type: [object,
  null]}], unevaluatedProperties: false}` — was built as a class that refused the null, runtime included;
- symfony, yii3: an `anyOf` branch holding a `oneOf` two of whose members take null was counted as the null
  branch of the `oneOf` around it, and null was refused as matching twice;
- symfony: `multipleOf` of an `allOf` member that names `object` beside `integer` became `DivisibleBy` on the
  built class.

**A review of the change.** What the soaks cannot build — recursive components, fragments that disagree, a
class used twice over — was read and probed by hand, each case against runtime:

- symfony, yii3, and runtime before them: a component whose union branch is `allOf: [{$ref: itself}, …]` —
  `child: {oneOf: [{allOf: [{$ref: Tree}, {required: [v]}]}, {type: null}]}` inside `Tree`, directly or through
  another class — spelled the branch out afresh on every level and generation died with a segfault; a
  reference re-entered through its own body is judged there by its class;
- every framework mode: inline `allOf` fragments that disagree on `additionalProperties` read it fragment by
  fragment — `{"b": 1}` refused by one fragment's `false` beside the fragment that declares `b`; the last one
  decides, over every key the fragments declare, as the class runtime builds from them;
- yii3: a request body that also sits in another schema — a list item, a property — re-read the whole request
  body through its `#[FromBody]` every time it was built there, and saw none of its keys; the nested places a
  request hydrates name a twin without the attribute, `<Name>Nested`, and the body keeps its name.

## 5.3.3 — 2026-12-14

- empty filter with a `default`, a `format`: not sent
- parameters soak: every mode against runtime
- query, path, header, cookie: 9 readings aligned

**Empty filters, all of them.** 5.3.2 read `?tint=` as a parameter not sent for an enum, a number, a boolean
or a date — but not where the parameter had a `default` and a description (symfony read the property's
docblock type before its setter's) and not for a string whose schema refuses `""`: a `uuid` filter, a
`pattern`, a `minLength`. Both are not sent now, and a defaulted one takes its default.

**A soak of the parameters.** `ParameterSoakTest` (run on 100 000 documents, 1.6 million requests, before
this release) generates random query, path, header and cookie
parameters — numbers with bounds, booleans, enums, dates, formats, patterns, lists in their `style`,
`default`, `description`, `allowEmptyValue` — and random values for them, and every mode must read them as
runtime does but where README.support-matrix documents its framework. What it found, fixed here:

- symfony: a required query or path parameter with a `default` was refused when absent — the default
  wins, as in every mode (a request body still demands it, README.symfony); a nullable query value took `?x=` and an invalid boolean as null, past
  `allowEmptyValue: false` and a required parameter; `allowEmptyValue: false` refused `?flag=0`;
- laravel, laravel-data: a boolean `yes`/`on`/`no`/`off`, and an empty required one, read as runtime reads
  them; a query number the interpreter judges (`maximum`, `exclusiveMinimum`, `multipleOf`) passed every
  bound as a string; `allowEmptyValue: false` let a string's and a list's empty value through;
- laravel-data: a path parameter came in after `prepareForPipeline()`, unread: a boolean, a list and a
  bounded number in the path were refused or let through — it is read off the route there now;
- yii3: a boolean `yes`/`on`/`no`/`off` read as runtime reads it; `allowEmptyValue: false` let a string's
  empty value through;
- runtime: `allowEmptyValue: false` let an exploded list's `?ids=` through as `[]`; a cookie list sent
  empty was refused where it is the empty list.

## 5.3.2 — 2026-12-14

- an empty optional query value is not sent
- runtime: a `format: date` parameter judged as a date

**Empty filters.** `?tint=` — the empty value of an optional query parameter the empty text is no value of
(an enum, a number, a boolean, a date) — is a parameter not sent, as a form's empty "all" filter means, and
as 2.x read it. 4.0 to 5.3.1 refused it in every mode (but symfony's nullable enum). A string keeps `""`, a
list is `[]`, and a stated `allowEmptyValue` decides as before: `false` refuses the empty value, `true` keeps it
as a value. Two framework steps run before
any generated code (README.support-matrix): Symfony reads an empty query boolean as `false`, and yii3 refuses
an empty number, boolean or date rather than store the `0` its hydrator casts it to.

**Dates of a parameters class.** `validateAndNormalizeToArray()` of a runtime class holding a `format: date`
parameter judged the date as a date-time and refused it (`param "since" must match format date`). It is
judged as the class writes it, `2024-01-02`.

## 5.3.1 — 2026-12-14

- a quote in a top-level name escaped
- framework modes: simple values judged faster

**Names holding a quote or a backslash.** 5.3 escaped them below the top level only: `param "outer"."q\"y"`,
but `param "q"x"`, which reads as the name `q` followed by `x"`. The top level is escaped the same way now,
`param "q\"x"`, `field "b\\s"`, in runtime, in the framework modes' sentences and in the paths
`validateOpenApiBody()` and the response check read back.

**Speed.** The validation trait of symfony, laravel, laravel-data and yii3 judged every value by asking every
keyword in turn. A scalar whose schema says nothing but its `type` — the values of a map, the items of a list —
is judged by its type alone now, and an empty schema passes without a walk: a body of eleven objects with a
map of seven integers each is validated ~17% faster in symfony mode. Deserializing it is Symfony's serializer
itself: a hand-written class of the same properties takes as long.

## 5.3.0 — 2026-12-14

- symfony, yii3: `--wire-validation` opts in to `validateOpenApiBody()`
- a name holding a dot is quoted in refusals

**Upgrading:** symfony and yii3 generate the wire schema (`OPENAPI_WIRE_SCHEMA`) and `validateOpenApiBody()`
only with `--wire-validation` now (`withWireValidation()` in the PHP API). An application that runs the
recipe "Judging the body as the client sent it" adds the option to its generate command; the others lose
code nothing called (some 20 000 lines in a large document). Without the option, the `OpenApiWireValidation`
trait an earlier run wrote is removed where the traits go.

**Names holding a dot.** A property named `pc.comment` beside a property `pc` with a member `comment`: the
validator joined a path with dots, and runtime mode guessed the property back from the longest name the
body knew, so `{"pc": {"comment": 1}}` was refused as `param "pc.comment"`, and with both wrong one of the
two sentences was lost. A name holding a dot, a bracket, a space, a quote or a backslash is now written in
quotes wherever a path names it: `param "pc".comment` and `param "pc.comment"`, `field "outer"."a.b"` in the
framework modes, and the same in the keys of Laravel's error bag (`line.items.0."unit.price"`).
`validateOpenApiBody()` and the response check read the path off the sentence the same way, never off the
keys the body happens to carry.

## 5.2.0 — 2026-12-13

- symfony, yii3: wire validator class is a trait

**Only DTOs and traits beside the DTOs.** 5.0 wrote a class, `OpenApiWireValidator`, next to the symfony and
yii3 DTOs, the one generated class there that was not a DTO. It is the trait `OpenApiWireValidation` now,
which a JSON request body class uses; `validateOpenApiBody()` is unchanged. Every member of the trait
carries `Wire` in its name, so it never meets the validation trait's. A copy of the old class this
generator wrote is removed where the traits go: beside the DTOs or in `--traits-directory`.

## 5.1.2 — 2026-12-13

- runtime: patternProperties keys kept

**Keys a pattern names.** A key `patternProperties` admits is kept and written back by a runtime DTO, as a
key `additionalProperties: {schema}` admits always was; its value is still judged. Dropped, the object
written back could stop matching what it matched: `{"a": {"b": ""}, "x1": 1}` took the `anyOf` branch with
`patternProperties: {"^x": true}` and `minProperties: 2`, went out as `{"a": {"b": ""}}`, and read back as
the other branch, which has no slot for `b`. The other modes hold the declared properties only, as before.

## 5.1.1 — 2026-12-13

- numbers in parameters read as text
- `{}`, `{"0": …}` in const, enum: objects

**Parameters.** A number put into a request by PHP — `Request::create(parameters: ['flag' => 0])` in a test, a
sub-request — is read as the text HTTP would have carried: `0` and `1` are `false` and `true` to a `boolean`
(5.0 refused them, while `"0"` passed), `7` is `"7"` to a `string`, and `2` is still refused for a `boolean`,
as `"2"` is. Query, path, header, cookie and form values alike; a JSON body keeps its numbers.

**Objects whose keys read as a list.** In a `const`, an `enum`, a `default` or an example, `{}` and
`{"0": "alpha", "1": "beta"}` are objects. The document was read into PHP arrays, where both are lists, so
generation stopped ("which the schema itself refuses") on a `const` or an `enum` of `type: object`, and an
example drew a warning. A document is now read as objects, and such a value is carried in the schema as
`['x-php-object' => <members>]` — a class constant cannot hold an object — which every mode reads back as
the object. symfony and yii3 judge the values the DTO was built from, where `{"0": "a"}` is the list
`["a"]`: there the list matches it too, as a list already passes for a `type: object` (README.support-matrix).

## 5.1.0 — 2026-12-13

- query, path, form values: 5.0 regression fixed
- generation ~14% faster with many `--ref`
- runtime DTOs ~5% shorter
- getAliases() dropped from generated DTOs
- normalization map: constraints copy dropped

**Text values as fast as before 5.0.** A value sent as text — query, path, header, cookie, form — cost about
a third of a millisecond each in 5.0: the string was judged before its reading as a number and refused, and
every refusal read its code back by sorting all the templates again. The reading is judged first now, the
templates are sorted once, and fifteen integer query values take ~0.07 ms instead of ~3 ms, as in 4.x. The
message of a refused value is unchanged.

**Generation.** Whether a referenced file lies under a `--ref` directory or the root tree is answered once
per run instead of once per `$ref` (each answer a walk of `stat()` calls), and class names are normalized
once each: a document of 60 classes with six `--ref` options generates ~14% faster. The output is unchanged.

**Runtime DTOs carry each fact once.** The wire name of a property is its `getNormalizationMap()` row's
`openApiName`; the runtime services read it there, and generated classes no longer emit `getAliases()`,
which repeated it — the method is gone from `GeneratedDtoInterface` too. A class that still declares it
(generated by 5.0, or written by hand) is read as before. The map's rows no longer copy the property's
`getConstraints()` entry; the validator reads `getConstraints()` itself. The demo corpus's runtime output
is 1 225 lines shorter; nothing else changes. Regenerating is optional: 5.0 DTOs keep working.

## 5.0.0 — 2026-12-13

- one judge: the wire schema
- judged before built, every mode
- PHP types never narrower than the schema
- one message per violation, with a code
- responses judged as sent
- symfony, yii3: recipe to judge the body as sent
- soaks: every keyword vs an independent validator
- laravel validate 4-6x faster

**Breaking. Regenerate every DTO, in every mode, and replace the runtime services.** Runtime mode refuses
a class with rules generated before 5.0. `DtoValidatorInterface` has four new methods, every message changed
wording, and a handful of verdicts changed — see [UPGRADE-5.0.md](UPGRADE-5.0.md), with a checklist.

**One schema judges a payload, before it is built.** Every class carries its *wire schema* — the document's
schema as plain JSON Schema, every `$ref` resolved (`getOpenApiSchema()`, `getOpenApiRequestSchema()` for
parameters, `OPENAPI_UNION_WIRE_SCHEMA` for a union). Every entry point judges the payload against it as the
client sent it, then builds the DTO with no checks of its own. A schema no longer gets a different verdict
depending on how the document spells it — inline, a component, one object deeper, another file, 3.0 or 3.1 —
or on how a mode builds the value. [How it works](README.pipeline.md) draws the pipeline.

**Generated types are never narrower than the schema.** The generator checks every property, list item and
map value against what the wire schema lets through, and widens a type that would refuse a valid value:
nullable, then `array`, then `mixed`. A component that admits more than objects is a value, not a class.
Two class names the generator makes up get a number (`…2`) instead of stopping generation.

**One answer per question.** Whether a schema is a class or a value (`SchemaKinds`) and whether it admits
null (`NullStance`) are each decided in one place, with the documented OpenAPI readings — 3.0 `nullable`
belongs to its own branch; in a `oneOf` null counts once however many branches are nullable.

**Messages.** The validator's sentences are the only messages, in every mode: `param "token" is required.`,
`field "score" must be of type integer.` Each has a code, a case of `ValidationError`; runtime reports them as
`Violation`s on `ValidationFailedException`, one per line of the message — for a body, parameters, a form, a
union body and `deserializeValue()` alike. A parameter its style cannot decode is `ValidationError::Unreadable`.

**Responses.** `DtoNormalizer::validate()` judges the JSON the normalizer writes, by the wire schema.

**symfony, yii3.** A generated `OpenApiWireValidator` and a recipe judge a JSON body before the framework
builds it — keys the framework would drop, `additionalProperties: false`, `[]` for an object. Optional.

**Performance.** Laravel and laravel-data validate 4–6× faster than 4.0.4: `rules()` holds one generated
judge instead of a Laravel rule per path. Runtime validate is ~8 µs slower — it judges the JSON a response will
be sent as. [README.performance.md](README.performance.md#50-vs-404) has the A/B.

**laravel-data on Laravel 11.** A property named by an integer (`'7'`) is read as on Laravel 12; it
was refused on every payload. The laravel mode still needs Laravel 12 for such a name: Laravel 11 renumbers
its rule key, and `fromValidated()` now fails with a `TypeError` where every payload was refused.

**Tests.** Three soaks (`CompositionSoakTest`, `KeywordSoakTest`, `VersionSpellingSoakTest`) compare the
generator with opis/json-schema on random schemas, and the 3.0 spelling of a schema with its 3.1 spelling.
5.0 was released after runs of 100 000 schemas with new seeds came back empty, and one of 1 000 000.

## 4.0.4 — 2026-12-09

- union inside allOf: keys declared
- union beside allOf: branches judge the object
- symfony: nested union keys evaluated

**Regenerate after upgrading** (runtime: classes of such properties change; symfony, laravel, laravel-data,
yii3: the validation trait).

- runtime: a union of objects in a property's `allOf`, beside an object member (`{allOf: [{$ref: One},
  {oneOf: [{$ref: Two}, {required: [y]}]}]}`), declares the keys of its branches and judges the object
  the class hydrated. The keys only a branch names were dropped on hydration, and a `$ref` branch was
  checked as "is that class": the valid `{"a": 1, "x": 1}` refused. A component written so already
  worked; the same schema below a property now reads the same (normalizer rule 10).
- symfony: `unevaluatedProperties` sees the keys a `$ref` branch of a union evaluates, nested unions
  too — `{oneOf: [{$ref: One}, …], unevaluatedProperties: false}` refused `{"b": 1}`.
- JSON-Schema-Test-Suite: 26 entries fewer in the known divergences.

## 4.0.3 — 2026-12-08

- lookalike property names: warning
- required lookalike: named in error
- too-long class name: clear error
- injection fuzzer in tests

No regeneration needed: the generated code is unchanged.

- generator: two properties whose names read alike (`admin` and `аdmin`, a Cyrillic first letter) are
  warned about. With the intl extension the check is Spoofchecker (the Unicode confusables list),
  without it a table of Cyrillic and Greek letters drawn as Latin ones.
- generator: a `required` name that is not declared but reads like one that is says so:
  `"аdmin" (reads like the declared "admin": "а" (U+0430) for "a")`.
- generator: a class name too long for a file name (over 255 bytes) is refused with that cause, not a
  failed write.
- tests: `tests/Fuzz/InjectionFuzzTest.php` puts hostile payloads in every place of a document a name,
  a description or a value is read from and checks the generated files in every mode
  (`INJECTION_FUZZ_FULL=1` for the full sweep).

## 4.0.2 — 2026-12-08

- formats refuse non-UTF-8 bytes
- hostname ASCII on every locale
- invisible characters escaped in output
- identifiers drop separators, symbols
- readOnly in a request: warning
- catastrophic pattern: warning

**Regenerate after upgrading** (every mode: the validation trait and the DTOs changed).

- every mode: a checked string `format` refuses bytes that are not UTF-8. `uri-reference`,
  `iri-reference`, `uri-template` and `iri` failed open on them — `?next=/a%FF%0D%0AX:%20y` passed as a
  uri-reference, line break included. `regex` still takes a byte-oriented pattern.
- every mode: `hostname` is ASCII. PHP's filter took a Latin-1 byte (`a\xE9.com`) under a UTF-8 locale and
  refused it under `C`.
- generator: a bidirectional control, NUL, CR, zero-width or line-separator character from the document is
  written as an escape — `('a' . "\u{202E}")` in a literal, the escape text in a comment. The value is the
  same; the file no longer displays other than it runs, nor turns "binary" for git.
- generator: outside ASCII an identifier keeps letters, digits and marks only; U+2028, NBSP, U+2212 and the
  like are a word boundary. laravel: a payload shape key with a line break is `array<string, mixed>`.
- laravel-data, yii3: a `readOnly` property is still filled from a request. Such classes list the names in
  `OPENAPI_READ_ONLY`, generation warns for every class a request reaches, and both READMEs drop the keys
  before hydration.
- generator: a `pattern` that backtracks catastrophically (`(a+)+`) is warned about.

## 4.0.1 — 2026-12-07

- laravel(-data): `[]` object accepted again

**Regenerate after upgrading** (laravel, laravel-data: the validation trait and the DTOs changed).

- laravel / laravel-data: an empty JSON array `[]` sent for a `type: object` property (`{"filters": []}`) is
  the empty object again — nested, as an object item, as a map (`{"widths": []}` for `additionalProperties:
  {type: integer}`) and as the object member of a union, at any depth — and is written back as `{}`. A PHP
  client sends it for `{}`: `json_encode([])` writes `[]`, and a stored `{}` read back with
  `json_decode(…, true)` is `[]` again. 3.0.0 broke it, refusing such a value with "filters expects object,
  got array." — a reversal of 2.15.169 nobody asked for; 4.0.1 restores 2.15.169. `required` and
  `minProperties` judge the `[]` as that empty object. A non-empty list is still refused, and a union with
  an `array` member still takes `[]` as the list. An object keyed `"0"`, `"1"` stays an object (3.1.1), and
  `{}` is still written back `{}`. Runtime still refuses `[]` for an object (judged as sent); symfony and
  yii3 take it, as before.

## 4.0.0 — 2026-12-07

- JSON streams read by itemSchema
- deserializeStream(), one value at a time
- NDJSON, JSON lines, json-seq
- list items written in place: a class

**Breaking: `DtoDeserializerInterface` has `deserializeStream()`.** A class of your own implementing it
must add the method — see [UPGRADE-4.0.md](UPGRADE-4.0.md). **Runtime mode: replace the copied services.**

**A body that is a stream of JSON values.** OpenAPI 3.2 describes one by a single value, with
`itemSchema` in place of `schema`. Under `application/x-ndjson`, `application/jsonl` (and
`application/x-jsonlines`) and `application/json-seq` (RFC 7464) the generator now reads it: the
value's class is the component's, or for one written in place a class named after the operation,
`…PostRequestLine` (`…PostRequestRecord` for a sequence), in every mode. `DtoDeserializer::
deserializeStream()` and `DtoDeserializerPsr7::deserializeStreamPsr7()` read the body from its stream,
one value at a time — never held whole — cast and validated as one element of `deserializeCollection()`
is, keyed by line or record number; a bad value stops the read naming it (`Line 12: …`). Such a body is
no longer warned about.

**A list body whose items are written in place gets an item class.** `schema: {type: array, items:
{type: object, …}}` generated nothing in 3.x, so `deserializeCollection()` had no class to read the items
into. The item is now `…PostRequestItem`, in every mode. Nothing existing is renamed.

## 3.2.3 — 2026-12-07

- no warning for a text body

A request body in a media type the generated code does not read — `application/x-ndjson`,
`text/plain`, `application/octet-stream` — whose schema is a plain string (`type: string`, binary
included) or absent is read whole by the application; no DTO would hold it. 3.2.0 warned that such a
body "stays empty" all the same. The warning is now kept for a body that is an object or an array in
such a media type, where fields the document describes are not read.

## 3.2.2 — 2026-12-07

- parameters read beside a list body

**Runtime mode: replace the copied services** (`--runtime-services-directory` does it).

An operation whose body is a JSON list (`type: array` at the root) is read in two calls: its path,
query, header and cookie parameters with `deserialize()` into the parameters class the generator
emits, the list with `deserializeCollection()`. The first call decoded the body before anything else
and refused a list — "JSON body must be an object, got array" — so the parameters of such a request
could not be read at all: a request without a body worked, the same request with its list returned
400. `deserialize()` now leaves the body alone for a class that reads nothing from it: every property
bound to a parameter, and no request body declared. A class built from the body still refuses a
list, as before, and the list is still checked item by item by `deserializeCollection()`.

## 3.2.1 — 2026-12-07

- DtoServiceSupport forwarders removed
- callers use DtoSchemaKeywords directly

**Runtime mode: replace the copied services** (`--runtime-services-directory` does it): the copied
`DtoDeserializer` and `DtoValidator` now call `DtoSchemaKeywords` for the pattern translation and the
null stance, and `DtoServiceSupport` no longer has `delimitPattern()`, `unicodePropertyName()`,
`constraintsAdmitNull()` or `UNICODE_GENERAL_CATEGORIES` — 3.2.0 left them there as forwarders to
`DtoSchemaKeywords`, where the code moved. Both classes are `@internal`. Generated DTOs and the
framework validation traits are unchanged: every DTO comes out byte for byte as with 3.2.0.

## 3.2.0 — 2026-12-06

- DtoSchemaKeywords: shared keyword checks
- validation traits copy its source
- canonical numbers after the normalizer
- one keyword-coverage table
- null stance in one place
- spec errors: wrong type, contradiction
- spec warnings with JSON pointers
- contradicting example: warning
- array default kept
- undeclared discriminator kept on output

**Regenerate after upgrading** (symfony, laravel, laravel-data, yii3: the validation trait changed;
runtime: replace the copied services — there is a NEW file, `DtoSchemaKeywords.php`, copied with the
others by `--runtime-services-directory`).

The JSON Schema keyword checks the runtime validator and the emitted interpreter both make are written
once, in the new runtime service `DtoSchemaKeywords`: the string formats, the integer formats, the
decimal `multipleOf`, `minimum` / `maximum` / `exclusive*`, `minLength` / `maxLength`, the JSON-equality
fingerprint behind `uniqueItems` / `enum` / `const`, content decoding, and the ECMA-262 → PCRE pattern
translation. `DtoValidator` calls it; the generator reads its PHP source and copies each method into the
validation trait as a private method of its own, so a framework DTO still depends on nothing of this
package. `InterpreterOracleTest` compares the two on ~22 000 cases; nothing it lists changed.

After `SchemaNormalizer` the generator reads one spelling of the numeric keywords: an OpenAPI 3.0
boolean `exclusiveMinimum` / `exclusiveMaximum` beside its bound is the numeric one — in a 3.1 document
too — and the branches that read the boolean form in the interpreter and in the Symfony, Laravel and
yii3 rule builders are gone. `DtoValidator::validate()` takes a raw schema and reads it in the same
canonical form first, with the answers it gave before (`RawSchemaCanonicalFormTest`).

One change in what is accepted, every framework mode: a bound or a count written as a string in the
document (`minimum: "5"`, `maxLength: "8"`) is the number. Runtime and yii3's native rules already
enforced it, and the interpreter did for `exclusiveMinimum` / `exclusiveMaximum`; the Symfony and Laravel
rules and the interpreter's `minimum` / `maximum` / `multipleOf` / lengths ignored it. Generation warns
about each such keyword, at its JSON pointer: `"minimum" at #/components/schemas/Widget/properties/size/minimum
is the string "5"; read as the number 5 — write it as a number.` The same holds for a `default`, `const`,
`enum` member or example written as a numeric string on a numeric `type`.

**Behaviour change: a document that generated before may now fail.** The document is checked as written
before anything is generated ([spec diagnostics](README.cli.md#spec-diagnostics)), and a value of the
wrong type or a schema that contradicts itself is a generation error — exit code 1, every error in one
message, each with the keyword and `<file>#/json/pointer`, nothing written. No value is coerced any more:

- a numeric keyword that is no number (`maximum: "large"` was ignored with a warning), a length or count
  that is no whole number (`maxLength: 2.5` — Laravel enforced `max:2.5`, the others ignored it) or is
  negative, `multipleOf` ≤ 0;
- `default` / `const` / `enum` member of another type than `type` — `default: "abc"` on an integer was
  `= 0`, `default: true` on a string `= '1'`, `enum: ["a", 1]` made `1` the case `"1"`; `default: null`
  where null is not admitted;
- a default or `const` its own schema refuses (`minimum`, `enum`, `pattern`, `format`, lengths);
- an empty range (`minimum` > `maximum`, `minLength` > `maxLength`, … `exclusive*` included), an empty
  `enum`, `readOnly` and `writeOnly` both true;
- a `pattern` that does not compile — it generated, and every payload then failed at runtime (an
  unbounded lookbehind, valid ECMA-262 that PCRE cannot compile, is a warning: it matches no value);
- `additionalProperties` neither a boolean nor a schema, `uniqueItems` no boolean.

Fix the document at the pointer the message names. An `example` or `examples` member of another type, or
one its schema refuses, is only documentation (the docblock quotes it as written): a warning, worded as
the error would be plus `; it is only documentation.` New warnings, generation unchanged: a keyword of the
other OpenAPI version (`const` and the other 3.1 keywords in 3.0, `nullable` and a boolean `exclusive*`
in 3.1, a 3.0 `$ref` with asserting siblings), a lone boolean `exclusive*`, `items` as a list, a 3.0
`type: array` without `items`, an unknown `format`, a parameter skipped (no `schema` / `content`, an `in`
such as `body`), a request body with no JSON or form media type.

Two fixes, every mode but where noted:

- a valid container `default` (`type: array, default: ["a"]`, a map of scalars) is the property's default
  as listed — it was `= []`. A container of objects, enum cases or dates keeps `[]`;
- runtime, laravel, yii3: a `discriminator.propertyName` the members do not declare is kept on the member
  and written back by `toArray()` — it was required on input and dropped on output (symfony and
  laravel-data wrote it already). Every mode warns about it, at the `propertyName`'s pointer.

## 3.1.1 — 2026-12-06

- interpreter differential oracle test
- idn-hostname: no crash, no intl
- base64 read alike
- runtime: array keywords skip objects
- laravel: raw-body shapes kept

**Regenerate after upgrading** (symfony, laravel, laravel-data, yii3: the validation trait changed;
runtime: replace the copied services).

A new test, `InterpreterOracleTest`, feeds the same schema node and value to `DtoValidator` and to the
validation trait each framework mode emits, and compares the verdict and the messages over ~22 000 cases
(the JSON-Schema-Test-Suite groups, every keyword and format against boundary values, seeded nestings).
What it found:

- every framework mode: `format: idn-hostname` (and the domain of `idn-email`) threw a `ValueError` on an
  empty string — a 500 instead of a refusal — and, where neither ext-intl nor
  symfony/polyfill-intl-idn is installed, refused every value. It now reads such a host per label, as
  runtime always did, and refuses one longer than 253 bytes;
- every mode: `format: byte` and `contentEncoding: base64` take the same strings in runtime and in the
  interpreter — padded to whole quanta, canonical, line breaks allowed. Runtime took `YQ` (no padding)
  and the interpreter took a space or a tab inside the text;
- runtime: `items`, `prefixItems`, `contains`, `minItems`, `maxItems`, `uniqueItems` and
  `unevaluatedItems` judge a JSON array only. `DtoValidator::validate()` applied them to an object
  (`{"a": "x"}` against `items: {type: integer}` was refused), and a non-empty list beside an `array`
  union member no longer matches an object-only branch too (`oneOf: [{type: object}, {type: array}]`
  refused `[1, 2]`);
- laravel, laravel-data: with the raw body known, an object keyed `"0"`, `"1"` is an object to
  `additionalProperties`, `propertyNames`, `properties` and the other object keywords (it was taken for
  a list and left unchecked), and `[]` is the JSON array it was to `required` and `minProperties`;
  `dependentSchemas` judges the value itself.

Deliberate differences the test lists rather than fixes: a lowercase `t` in a `date-time` (see the
support matrix), a PHP array whose JSON shape decoding lost (`[]` / a list under `type: object`), and a
hydrated map under `type: object` against Laravel's raw body.

## 3.1.0 — 2026-12-06

- generator split into services
- one emitter class per mode
- registry complete before rendering
- fresh generator per document
- render-order test

Internal only: the output is byte for byte that of 3.0.1 in every mode, and the CLI options, the
`GenerateDtoCommand` constructor, its public methods and properties are unchanged. Nothing to
regenerate. Generation time and the generated DTOs' runtime measure the same as 3.0.1.

- the command reads options and settings; a `DtoGenerator` runs the generation, a new one per
  `generateFrom*()` call and per document of a CLI run (no more copies of the command);
- the schema model, the PHP writing and the five modes are per-run services (`Command\Schema`,
  `Command\Emit`, `Command\Mode`) instead of traits of the command; a mode never calls another;
- every class is analysed before the first is rendered, so no class's output depends on the order of
  rendering — pinned by a test that renders last to first.

## 3.0.1 — 2026-12-06

- symfony: missing object named again
- CLI and API generate alike

**Regenerate after upgrading** (symfony; every mode generated through the console command).

- symfony: a required object whose class requires a property is a typed constructor parameter again, so
  a body that leaves it out reads `This value should be of type App\Dto\Frame.` — 3.0.0 printed `of type
  unknown`. `null` for it is still a 422: the class cannot be built without its argument, and the
  violation sits at that argument (`frame.width`) instead of the enclosing object. A class with only
  optional properties, and a required nullable field, keep the untyped parameter — typed, `null` would be
  built into an empty object, or a missing key passed as `null`. The README's `PayloadErrorListener`
  reads the serializer's hint to tell a missing field from a wrong one;
- every mode: the console command read a `$ref` to a component that admits null (`type: [object, null]`,
  `nullable: true`) as not nullable — `array<Crate>` where `generateFromFile()` / `generateFromArray()`
  wrote `array<?Crate>`, with the matching rules and imports in yii3 and laravel-data. The command
  generates each document on a copy of itself, and the schema classifier stayed bound to the original.

## 3.0.0 — 2026-12-05

- schema normalized before generation
- equivalent spellings, same code
- one-member ref union typed
- type lists in fixed order
- 3.0 exclusive bounds numeric
- runtime: dates DateTimeImmutable
- runtime: AsDateTime getters removed
- runtime: one validator interface
- runtime: BC static wrappers dropped
- runtime: received notes in DTO
- runtime: retired vendored files removed
- symfony, laravel-data: DTOs only
- symfony: normalizer is a recipe
- symfony: getters never throw
- symfony: nested empty objects {}
- laravel: docblock names FormRequest
- laravel: union and parameter constants
- laravel-data: union resolver recipe
- laravel-data: nullable ref items decoded
- yii3: constructor with named arguments
- yii3: 3.0 exclusive bound native
- union enum-ref allOf branch kept
- --dto-generator-* renamed --runtime-services-*
- framework: --traits-directory shares traits
- symfony, yii3: payload view as data
- numeric property names in every mode
- laravel-data: mapped names keep raw checks
- stale trait copies warned
- symfony: phpdoc extractor warned
- runtime: tuple tail past prefix
- every nullable enum: enum class
- runtime: other-file union component built
- symfony: nested nullable wrapper component
- yii3: integer past int range refused
- yii3: lone query list value read
- symfony: list item past int range refused
- 3.1 ref-or-null: nullable reference
- runtime: allOf map alias keeps final
- extra keys of a $ref checked
- alias chains followed across files
- laravel-data: nullable alias item held
- tuple slot nullable enum admits null
- typeless const typed by value
- create() writes what is passed
- symfony, laravel: array recipe
- laravel: fromValidated() keeps presence
- laravel: payload array shapes
- CLI: --mode replaces --attributes
- CLI: --php targets, opt-in
- symfony 8.2: union lists built
- PHP 8.4: shorter generated syntax
- PHP 8.5: syntax and NoDiscard
- runtime: JSON-only body refuses forms
- symfony: union two deep built
- laravel-data: two-deep DTOs declared held
- laravel-data: JSON scalars read strictly
- yii3: JSON scalars read strictly
- shared ref class written alike
- symfony: PropertyNormalizer presence
- runtime: one isXProvided() per field
- yii3: body integer held int|float
- symfony: multipleOf asks finite first
- number past float range refused
- anyOf number member refuses INF
- runtime: anyOf-nested oneOf exact
- --ref union member in nested union
- annotated allOf union member linked
- symfony: held enum-ref branch checked
- nullable inline union, one form
- nullable union with siblings too
- runtime: union key count
- long-running servers: statics guarded
- UPGRADE: private-field reads warned
- generateFromArray(): empty schema kept
- laravel-data: date-time keeps microseconds
- laravel-data: date union stays date
- object-or-string `{}` kept
- object-or-integer item `{}` kept
- laravel-data: free-form `{}` kept
- laravel, laravel-data: `[]` object refused (undone in 4.0.1)
- list-or-object `{}` kept
- runtime: `{"0":1}` object kept
- runtime: adder drops object note

**Major release — regenerate every output directory, in every mode.** Every change, with before/after
code and what to change in your own code, is in **[UPGRADE-3.0.md](UPGRADE-3.0.md)**.

- CLI: `--attributes` is removed (exit 1 with a pointer to `--mode`). `--mode=<mode>[:<version>]` names the
  mode and, optionally, the lowest framework version the code must run on; `--php=<version>` the lowest PHP.
  Without a version the target is the minimum one (PHP 8.3, symfony 7.4, Laravel 11.1, laravel-data 4.23,
  yii3's oldest) — the same output as before. Nothing is read from composer.json: the same command writes
  the same code on any machine, and a newer feature is on only when its version is named;
- CLI: `--dto-generator-directory` / `--dto-generator-namespace` are renamed `--runtime-services-directory` /
  `--runtime-services-namespace` (the old names exit 1 with a pointer to the new ones). New for the framework
  modes: `--traits-directory` / `--traits-namespace` write the shared `OpenApi<Mode>Validation` and
  `OpenApi<Mode>WireFormat` traits once, imported by every DTO, instead of one identical copy per namespace
  of DTOs. Without them the traits stay next to the DTOs. Each option is ignored with a warning in the
  other kind of mode;
- symfony, target symfony/serializer 8.2+: a list or map whose item is one discriminated union component
  beside `string` / `boolean` members is typed `array<Shape|string>` with `#[Assert\Valid]`; the serializer
  builds the members through the discriminator, where a bare `array` held decoded items. Verdicts unchanged;
  a wrong tag or a member's missing field is now a denormalization error at the item's path;
- symfony, laravel, laravel-data, yii3, target PHP 8.4+ (`--php=8.4`): the generated method bodies use
  8.4 syntax where it is shorter — `new Foo($this)->bar()` without the wrapping parentheses, `array_any()`
  for a `foreach` that stopped at its first hit. Behaviour-neutral: same verdicts, messages and DTOs as the
  8.3 output;
- runtime, laravel, laravel-data, yii3, target PHP 8.5+ (`--php=8.5`): a method that returns a changed copy
  (`withProvided()`, `withoutProperty()`, `withUndeclaredProperties()`) carries `#[NoDiscard]`, so dropping its
  result warns; the copy is built with `clone($this, [...])`, a path's last segment read with `array_last()`.
  Otherwise behaviour-neutral. A generator on a PHP older than the target writes the same files and skips
  only its own parse check of them, which refused `--php=8.4` output on 8.3;
- every mode: the document is rewritten to one canonical spelling before generation, so the same schema
  spelled two ways gives the same class. User-visible: `oneOf` / `anyOf` of a single `$ref` is typed as that
  class; `type` lists are written `string|int|…|null` in a fixed order; the OpenAPI 3.0
  `minimum` + `exclusiveMinimum: true` is `exclusiveMinimum: m`; `multipleOf: 1` on an integer is dropped;
  a 3.1 boolean / null / fraction `const` is a one-value `enum`; a 3.1 `nullable` fragment in `allOf` is
  no longer read as nullable; a 3.1 property `anyOf: [{$ref: X}, {type: 'null'}]` is generated as the 3.0
  nullable reference `?X` (no `anyOf=(type=null)` constraint, no interpreter copy of X); an `allOf` alias of
  a map component no longer makes the map a non-final parent class;
- runtime: `format: date` / `date-time` getters return `DateTimeImmutable` everywhere, `getXAsDateTime()` is
  gone; `JsonShapeAwareValidatorInterface` is merged into `DtoValidatorInterface`; the `DtoValidator` static
  wrappers kept since 2.15.150 are removed (use `DtoServiceSupport`); the `{}` and undeclared-key notes live
  in the DTO, not in static WeakMaps;
- long-running servers (FrankenPHP worker, RoadRunner, Swoole): the only static state is class- and
  pattern-keyed metadata, guarded by a test against an allow-list and proven by a worker test that serves
  1500 mixed requests in one process against fresh-process answers. runtime: each public
  `DtoDeserializer` call runs on its own copy of the service, so a coroutine switch at the one file read
  (a class's `use` imports, on first use) cannot hand a request another one's call state — a JSON `[]`
  for an object went through. laravel, laravel-data: the one static
  of a generated DTO, the raw-JSON-shapes flag of `withValidator()`, is up only while the interpreter runs
  and lowered in a `finally`; it stayed up while the errors were reported, where a coroutine switch let
  another request lower it and a JSON array below a union pass as an object;
- symfony, laravel-data, yii3: the generator writes DTOs only — no framework service of any kind. What a
  mode needs around them is a recipe in its README, ready to copy and driven through the real framework by
  the test suite; runtime mode keeps shipping its services, laravel its thin `<Dto>FormRequest`, which
  needs no registration and delegates everything to the DTO;
- symfony: `OmitUnsetFieldsNormalizer` is a README recipe (one class for every DTO under a namespace), not a
  generated file — unregistered, unset fields go out as `null`, as in 2.x; an inline undiscriminated union
  of classes gets a `UnionMemberDenormalizer` recipe; getters never throw; a nested empty object is written
  `{}`; a nullable date list item is held as the string;
- symfony: a list or map of enums, dates or DTOs is typed in phpdoc only, which the serializer reads through
  `PhpStanExtractor` or `PhpDocExtractor` — registered by framework-bundle only when their packages are in
  `require`. Without one an enum item stayed a string and now fails its `Assert\Type` (2.x asserted nothing
  on items), and a DTO item stays an array `Assert\Valid` skips; the generator warns when neither loads and
  points to `symfony/serializer-pack` (or the phpdoc packages in `require`);
- laravel: the DTO docblock points to the generated FormRequest and `toDto()`; a union interface without a
  discriminator gets `OPENAPI_UNION_MEMBERS` and a parameters DTO `OPENAPI_PARAMETER_LOCATIONS`, for code
  that validates without the generated FormRequest (README.laravel shows one base class for that); the
  generated FormRequests are unchanged apart from `toDto()` typing the validated array as the DTO's
  `@var <Dto>Payload`;
- laravel-data: `<Union>Resolver` is no longer generated — the `UnionData` recipe reads the interface's new
  `OPENAPI_UNION_MEMBERS`; a 3.0 `items: {$ref, nullable: true}` is held decoded and accepts `[null]`;
- the warning about a union body without an entry point names the mode's README recipe (laravel: the
  missing `<Union>FormRequest`, as in 2.x);
- yii3: a public constructor with named, optional arguments beside `create()`; a 3.0 exclusive bound emits
  `#[GreaterThan]` / `#[LessThan]`;
- symfony, laravel (breaking): `create()` writes what it is passed, as yii3 already did — a `null` argument
  is `"key": null`, no longer "not set". A response that leaves a key out is built from an array with the
  framework's own path: symfony `denormalize()` with `ALLOW_EXTRA_ATTRIBUTES => false`, laravel
  `fromValidated()`, laravel-data `from()`, yii3 the hydrator (each mode's README, "A response that leaves a
  key out"). laravel's `toArray()` of a `fromValidated()` DTO now leaves out an absent nullable key, which
  2.x wrote as `null`. A nullable symfony / laravel `create()` argument with a schema default keeps it when
  left out;
- laravel: every DTO declares `@phpstan-type <Dto>Payload array{…}`, the wire form `fromValidated()` takes
  (`@param <Dto>Payload $data`), nested payloads through `@phpstan-import-type`. PHPStan reports a missing
  required key and a wrong type, and a typo key under sealed array shapes (bleedingEdge). A self-reference,
  and one edge of a cycle, is `array<string, mixed>`.

Fixed (also in 2.15.169):

- runtime, laravel, laravel-data, yii3: a `oneOf` / `anyOf` component with two object branches and a scalar
  branch spelled `allOf: [{type: string}, {$ref: <enum component>}]` became a union interface of the objects
  only and refused every enum value; the branch is now read as the scalar it is, as the bare `$ref` was;
- runtime: a 3.1 tuple (`prefixItems` + `items`) on a key of an inline object, whose `items` the class spells
  differently from the use site, was checked with the use-site `items` on every element — the leading
  `prefixItems` positions were refused. A keyword kept at the use site now keeps the neighbours it depends
  on (`prefixItems`, `if`, a 3.0 boolean `exclusiveMinimum`'s `minimum`, …);
- yii3: an integer past PHP's int range — `?perPage=99999999999999999999`, or such a numeric string in a
  body — was stored as `PHP_INT_MAX` and passed: the raw `Integer` rule takes any run of digits and the
  cast saturates. A range check runs after it now, and a query list item past the range is no longer read
  as the bound. Symfony still saturates a scalar integer parameter, in its serializer — a framework boundary
  (README.support-matrix);
- yii3: a query or path list sent in the form its `style` names — `?ids=3`, the default `form` spelling of
  `[3]`, or `?ids=1,22` — was skipped by the hydrator and read as "not sent", so `?ids=abc` passed;
  `#[ToArrayOfStrings]` now reads it into the list;
- symfony (and the interpreter of every framework mode): a JSON number past the int range in a list of
  integers (`[1e20]`) counted as an integer, being a whole number, and was kept as a float.

Fixed in 3.0:

- runtime, laravel, laravel-data: the keys a class does not declare, given a reference as their schema
  (`additionalProperties: {$ref: X}`, or a nullable one: `{$ref: X, nullable: true}`, the 3.0
  `{allOf: [{$ref: X}], nullable: true}`, the 3.1 `anyOf: [{$ref: X}, {type: 'null'}]`), were not checked
  against X — the reference beside `nullable` was read as the `nullable` alone (runtime, laravel,
  laravel-data), and laravel judged a plain reference not at all. A map component whose values are a
  reference now carries that check in laravel and laravel-data too;
- every mode: a `prefixItems` slot naming a nullable enum component (`{$ref: Rank}`, `Rank: {type: [integer,
  'null'], enum: [1, 2, null]}` or the 3.0 `nullable: true` spelling) refused the `null` it admits — the enum
  was inlined with its members and without its null;
- every mode: a `const` with no `type` (`{const: tint}`), and a typeless `enum` of booleans or numbers, is
  typed by its value — `string`, `float`, `bool` — instead of `mixed`. An integer alone stays `mixed` (it
  admits `4.0`, which Symfony refuses for an `int`), and yii3 keeps every non-string one untyped, since its
  hydrator would cast `"4"` before the `const` is checked;
- every mode: a component that names an object class and declares more keys beside the reference
  (`Badge: {$ref: Plate, properties: {label: …}, required: [label]}`) was built from the keys beside it
  alone — `Plate`'s own properties neither declared nor checked. It now extends `Plate`, as the same schema
  written as a property or a union member always did;
- runtime, symfony, yii3: a component that names a map or a list with a count bound beside it (`ShortTally:
  {$ref: Tally, maxProperties: 2}`) was a class of its own holding the bound alone — the map's values went
  unchecked, and symfony and yii3 dropped the bound too. It is now the map with the bound;
- yii3: a 3.1 union member naming a component that only admits null (`anyOf: [{$ref: Figure}, {$ref:
  Nothing}]`, `Nothing: {type: 'null'}`) let a JSON list through; it is now the null pair it means;
- yii3, laravel, laravel-data: a discriminated union component beside a class in an undiscriminated union
  (`anyOf: [{$ref: Figure}, {$ref: Plate}]`): yii3 took `[1, 2]` (the tag check skipped a list), laravel
  answered it with a 500, and laravel-data answered a scalar with a 500 (spatie read the discriminator out
  of it). Every mode now refuses both;
- yii3: an item of a query list that is a list itself (`?labels[0][]=x`) was flattened to `''` and
  accepted; it is refused under its index;
- yii3, laravel, laravel-data: an empty value of an exploded query list (`?ids=`) was one empty item,
  `['']`; it is the empty list, as runtime reads it (a delimited list in yii3 stays a documented boundary).
  The symfony DTO's own list reader reads it so too, for a string handed to it directly;
- laravel-data: a 3.1 list item that is a reference or null (`items: {anyOf: [{$ref: Tag}, {type:
  'null'}]}`) refused its `null` — it stayed `#[DataCollectionOf]`; it is held as the 3.0 spelling is;
- every mode: an alias in a file spelled with a directory (`./shared/colours.yaml#/…/FrameSize`,
  `FrameSize: {$ref: ../widgets.yaml#/…/WidgetSize}`) was not followed to the end of its chain, and was
  typed as a class no run wrote — every value refused, a 500 in both Laravel modes. It is followed;
- runtime (breaking): a body the document declares as JSON only, whose fields are all optional, took a
  form post — or any body in another media type — as an empty DTO: nothing was missing to fail on. Such a
  request is now refused ("The body of X must be application/json, got Content-Type …"), as a union body
  already was; no body at all is still an empty object, and every JSON spelling (`; charset=utf-8`,
  `+json`) is read. The PSR-7 entry goes through the same check;
- runtime (breaking): a field's presence is `isXProvided()`, the name symfony, laravel and yii3 already use.
  `isXInPath()` / `InQuery()` / `InHeader()` / `InCookie()` / `InRequest()` and `isXRequired()` are gone, with
  the private flag per location: a parameter's location is fixed by the document, so all but one always
  answered false. `required` and the location (`'in' => 'query'`) are read from `getNormalizationMap()`,
  which also replaces `getParameterSources()`. A name declared in several locations keeps
  `is<Name>In<Location>()` for those locations only. Generated runtime code is about a quarter shorter;
  verdicts unchanged;
- symfony: a discriminated union component two containers deep — a list of lists (`list<list<Shape>>`) or a
  map of lists — was typed `mixed` and held as the decoded arrays, checked by the callback alone. It is typed
  `array<array<Shape>>` with `#[Assert\Valid]`, and the serializer builds each member through the
  interface's `#[DiscriminatorMap]` (7.4 and 8.2), as one container up. Verdicts unchanged; a tag the map
  does not name is now the serializer's to refuse;
- laravel-data: a DTO or union member two containers deep (`array<array<Tag>>`, a map of lists) was declared
  the class while laravel-data holds the decoded array there — `$dto->rows[0][0]->label` passed PHPStan and
  failed at runtime. It is declared `Tag|array<string, mixed>`, as yii3 declares it;
- laravel-data (breaking): a JSON body took `"1"`, `1` and `"0"` for a boolean and `"5"`, `"1.5"` for a
  number and `"5"` for an integer — at any depth, list items included. Its
  `withValidator()` now reads the JSON types from the raw request body, as laravel mode's does, and
  refuses them. A form post, a query string and `validateAndCreate($array)` keep Laravel's lenient rules;
- yii3 (breaking): a JSON body took `"1"`, `1`, `"0"` and `0` for a boolean, `"5"` for an integer and `"5"`,
  `"1.5"` for a number — at the top and in a nested object, and for the numeric member of a scalar union
  (`oneOf: [integer, boolean]`); the cast then stored `true` and `5`. The raw `#[Validate]` of a class that
  arrives as JSON takes a JSON boolean (`BooleanValue(trueValue: true, falseValue: false, strict: true)`)
  and a JSON number (the class's `validateOpenApiJsonNumber()` before `Integer` / `Number`) alone. A
  parameters class, a form or multipart body and every class they reach keep the text reading — the split
  Laravel's rules make. A form body's integer enum took no `"2"` either, read strictly as JSON; it is read
  as text now;
- yii3, laravel, laravel-data: a class of a document another one `--ref`s is written by both runs, and its
  scalar reading was decided by the operations each run saw — yii3's raw rules strict in one file and lenient
  in the other, Laravel 12.21's `boolean:strict` in one and `boolean` in the other; the last run won. Both
  runs now write the same file. The Laravel modes write Laravel's lenient `boolean` / `numeric` on every
  target and read the JSON types per request from the raw body, so a JSON body refuses `"1"` and `"5"` and
  a form body takes them, whichever document the class is of; `rules()` alone and `validateAndCreate($array)`
  are lenient on Laravel 12.21 too. yii3 cannot ask a raw rule which wire brought the value, so a class reads
  as its OWN document's operations send it, and another document reaching it through the other wire gets
  that reading (README.yii3, the JSON class boundary).
- every mode: a docblock whose prose began with the name of a global class — a description "Deprecated, use
  …" — kept that class fully qualified in its one file while
  every other file imported it. Only a docblock TYPE position (`@param`, `@var`, `{@see X}`, …) now keeps a
  name from being imported;
- laravel, laravel-data, yii3, runtime: a request body that `$ref`s a class of another file was no request
  payload — no `<Dto>FormRequest`, no `#[FromBody]`, no root-array check, no media-type mark. In one run
  (the file's classes beside the root's) it is now the operation's payload, as a local `$ref` is. In a
  `--ref`ed document the class is written by two runs, and the run of its own document wrote those parts
  while the referring run did not — the last run decided the file, and the referring operation had no
  request class when its run came last. Such a class is now a payload as its OWN document's operations
  make it, in both runs: both write the same file and the same FormRequest, and the referring operation
  uses them. A body its own document never receives (or not under that media type) is warned about
  (README.cli, the `--ref` section);
- symfony: a DTO built by Symfony's `PropertyNormalizer` — which writes the private property by
  reflection and never calls the setter — read every optional field as not sent: `isXProvided()` false,
  the field left out of `toOpenApiValidationPayload()`, so the generated OpenAPI check (`not`, `oneOf`, …)
  passed any value for it. `isXProvided()` now also answers true once the property holds something other
  than its initial value, and the payload and the checks ask it; `ObjectNormalizer` and
  `GetSetMethodNormalizer` read as before. A key written with the initial value itself (`null`, the
  schema default) still reads as not sent under `PropertyNormalizer` (README.symfony, presence tracking);
- yii3 (breaking, the declared type): on PHP 8.5 a JSON number no `int` can hold — `{"count": 1e20}`,
  `9223372036854775808`, `1e400` — sent to an integer property was answered with a 500 where warnings are
  errors: the raw `#[Validate]` refused it, but a failed raw rule does not stop the hydrator's cast, and
  `(int)1e20` warns "not representable as an int" since 8.5. A body property holding an `int` is now
  declared with `float` beside it (`int|float`, `int|float|null`), which the cast leaves alone; the getter
  and the validation payload hand out the `int`. Verdicts unchanged; a parameter, read as text, keeps `int`;
- symfony: on PHP 8.5 `DivisibleBy` warned on a number past the float range (`{"step": 1e400}`, INF) —
  `fmod(INF, …)` is a NAN coerced to bool — a 500 where warnings are errors. A `multipleOf` is now
  `Sequentially([Range(min: -PHP_FLOAT_MAX, max: PHP_FLOAT_MAX), DivisibleBy(…)])`, which also refuses the
  INF it used to take there (README.support-matrix);
- symfony, yii3: a JSON number past the float range (`1e400`, `-1e400`), which PHP decodes to INF and no
  JSON encoder writes back, was taken where runtime refuses it — Symfony on a plain `type: number`
  property or one bounded on a single side, Symfony and yii3 as an item of a plain number list or a value
  of a number map. A `float` property short of a bound on either side now gets a finite `Range` for the
  missing side only (`#[Assert\Range(min: -PHP_FLOAT_MAX, max: PHP_FLOAT_MAX)]` with no bound at all),
  which leaves its own bounds' messages alone, and the interpreter's `number` check asks `is_finite()` in
  every mode that emits it. `1.7976931348623157e308` still passes (README.support-matrix);
- symfony, runtime: the same INF for the number member of an `anyOf` beside a string (`anyOf: [{type:
  number}, {type: string}]`) — symfony on the property, whose `AtLeastOneOf` branch was `Type('float')`
  alone, runtime as a list item. The branch is now `Sequentially([Type('float'), Range(±PHP_FLOAT_MAX), …])`,
  and runtime's `number` type check asks `is_finite()`;
- runtime: a `oneOf` of classes as a branch of an `anyOf` — the 3.1 "X or null" of an inline union
  (`anyOf: [{oneOf: [{…}, {$ref: Plate}]}, {type: 'null'}]`), or beside other branches — took an object two
  of its classes accept: the deserializer read the outer `anyOf` alone and built the first class that took
  it. Such a branch now lists its classes (`x-php-one-of-members`), and two of them accepting the value
  fail the branch, as the bare `oneOf` refuses it;
- runtime, symfony, laravel, laravel-data: a discriminated union with a member another document's run
  writes (`--ref`), named as a BRANCH of another union (`$ref PetOrTag`, `PetOrTag: {oneOf: [$ref Pet,
  {type: integer}]}`), kept the union's class in the property type, which that member never extends:
  runtime refused it ("must extend or implement Pet"), laravel and laravel-data threw a `TypeError`,
  symfony a 500. The branch is the union written out, as for the bare reference — runtime and the
  Laravel modes type the property by the members, symfony holds the decoded array the tag's member judges;
- runtime, laravel, laravel-data (new in 3.0): a union member wrapping an annotated reference in `allOf`
  whose description differed from the wrapper's (`{allOf: [{$ref: Lantern, description: a}], description:
  b}`) stayed wrapped: the member class implemented no union interface and every payload was refused
  ("Unsupported type"). Prose that disagrees (`description`, `title`, `example`, …) no longer keeps the
  normalizer from merging; the outer side's is kept;
- symfony: below a union held as the decoded array, an enum component named with keywords beside it as a
  union branch (`notch: {anyOf: [{$ref: Tier, multipleOf: 2}, {type: string}]}`) was judged as "is a
  Tier", the PHP enum the array never holds, and every valid member refused. It is spelled as its members;
- every mode (new in 3.0): "one of M, or null" for an inline union M generated differently by spelling —
  the 3.1 null pair of the union (`anyOf: [{oneOf: M}, {type: 'null'}]`, either keyword outside or inside)
  kept the wrapper, the 3.0 `{allOf: [{oneOf: M}], nullable: true}` became the union with `nullable` beside
  it: other constraints and docblocks for one schema. Both are now the union with an honoured `nullable`,
  as a nullable reference is. Verdicts unchanged. Keywords asserting on the union's value beside it
  (`minProperties`, `required`, `maxItems`, a bound, `enum`, …) stay on the union and pass null in both
  spellings, so `anyOf: [{oneOf: M, minProperties: 1}, {type: 'null'}]` and the 3.0 `{oneOf: M,
  minProperties: 1, nullable: true}` are one form too. Beside `not` or a conditional the two stay apart: a
  3.0 `nullable` leaves those to judge null (README.validation), the 3.1 null member does not;
- runtime: `minProperties` / `maxProperties` beside a union counted the keys of the member class the body
  was built as, not the keys the body sent: `{"other": 1}`, built as a member that declares no `other`,
  failed `minProperties: 1` (and passed `maxProperties` it broke). The undeclared keys sent count as well;
- yii3 (new in 3.0): a body integer getter threw a `TypeError` for a float no int holds (`{"age": 1e20}`,
  refused by validation, then read anyway): the `int|float` property handed the float out of an `int`
  getter. A nullable getter (or one with a default) now answers `null` (the default), a non-nullable one
  `PHP_INT_MAX` / `PHP_INT_MIN`; a representable value is unchanged, and no PHP 8.5 warning is raised;
- every mode: a target below the supported floor (`--php=8.2`, `--mode=symfony:7.1`, `laravel:10`,
  `laravel-data:3`) was accepted with exit code 0, and the code written for the floor does not run there —
  PHP 8.2 cannot parse its typed class constants. It now fails with exit code 1 and names the floors: PHP
  8.3, symfony 7.4, laravel 11.1, laravel-data 4.23;
- symfony: a use site requiring of a referenced class a key the class does not declare
  (`hood: {allOf: [{$ref: Hood}], required: [fin]}`) refused the payload that sent `fin` as well — the
  serializer left the key behind before the enclosing class's check ran. `Hood` takes such a name through a
  setter of its own (`#[SerializedName('fin')]`, never written out) and shows it to that check, as the
  runtime DTO keeps it among its received undeclared keys. For a class of a `--ref`ed document only the use
  sites in its own document count, so both runs write the same file; a referring document's use site of
  such a class is warned about and stays refused (README.cli, the `--ref` section);
- every mode: `generateFromArray()` dropped a property whose schema was a `\stdClass` (`'x' => new
  \stdClass()`, the PHP spelling of `{}`) from the class; a document handed over as an array is now read as a
  file is, every object the array it encodes;
- laravel-data: a `format: date-time` written back keeps its microseconds (`.123456`; no fraction when it has
  none) — the transformer's one format (ATOM) dropped them; a `format: date` beside an enum or another scalar
  goes out as `Y-m-d`, not as a date-time. Both are written by the class's own `transform()`;
- symfony, laravel-data, yii3: an empty object of `anyOf: [{type: object}, {type: string}]`, and an empty item
  of `items: {anyOf: [{type: object}, {type: integer}]}`, is written `{}` — it was `[]`;
- laravel-data: a free-form value (no `type`, or the members of a `type: object` that names none) is read from
  the request body, each object a `\stdClass` as in laravel mode, so `{}` is written back `{}` at any depth.
  `$dto->x` of such a property now holds `stdClass` where it held an array. Symfony and yii3 are handed the
  body decoded and still write `[]` there (README.symfony, README.yii3);
- laravel, laravel-data: `[]` sent for a `type: object` property (nested, an object item, the object member
  of a union) is refused, as runtime refuses it — 2.15.169 took it for `{}` (undone in 4.0.1). The body root
  still takes `[]`. Symfony and yii3 are handed the body decoded and still take it (UPGRADE-3.0);
- runtime, laravel, laravel-data: a union of a list and an object held as one `array` (`anyOf: [{type: array},
  {type: object}]`) writes the object it was sent back as one — `{}` was written `[]` in laravel and
  laravel-data, and `{"0": 1}` `[1]` in every mode. Runtime's note is renamed `receivedJsonObjects`; laravel
  reads the object off the raw body in `withValidator()`, nested classes included; laravel-data notes it in
  the pipeline, for `from($request)` only. Symfony and yii3 still write `[]` and `[1]`: a framework boundary;
- runtime: an `addItemTo<Field>()` on such a field drops its note, so a field that arrived as `{}` and got an
  item in code is written back as the list it holds (`[5]`), not `{"0":5}`. Laravel and laravel-data DTOs are
  immutable (readonly properties, no adder) and keep the note only for the value they were built with;

## 2.15.169 — 2026-11-28

- laravel(-data): [] accepted as empty object again
- laravel-data: discriminator written in schema order
- runtime: defaulted optional admits no null

**Regenerate after upgrading** (runtime, laravel, laravel-data).

- laravel / laravel-data: an empty JSON array `[]` sent for a `type: object` property (`{"filters": []}`) is the
  empty object again, as PHP clients encode an empty array — nested, as a list item and inside a union. It was
  refused since 2.15.147 ("expects object, got array"). A non-empty list is still refused, and a union with an
  `array` member still takes `[]` as the list. Runtime still refuses `[]` for an object (judged as sent);
- laravel-data: a discriminated-union variant writes its properties in schema order — the tag declared by the
  base came last;
- runtime: an optional property with a schema `default` that does not admit null is
  `T|UnsetValue $x = <default>` with getter `T` (was `T|UnsetValue|null` and `?T`); an UNSET value reads as the
  default; a query/path parameter with a default is `T`. Wire output is unchanged. Passing an explicit `null` to
  the constructor for such a property is now a TypeError — the schema never admitted it.

## 2.15.168 — 2026-11-28

- undeclared required name fails generation
- laravel: allOf variant collections serialized
- laravel(-data): shared --ref class keeps nestedValidation
- laravel-data: response validation ignores request body
- laravel-data: untyped optional stays absent
- laravel-data: defaulted property presence readable
- symfony 8.2: union-list enums checked

**Breaking for invalid specs:** a class whose `required` names a property none of its `properties` (nor its
`allOf` members) declares now stops generation with an error naming the document, the schema and the name —
it used to be a warning, and the generated class could never satisfy its own `required`, so every response built
from it failed validation. Declare the property, or remove the name from `required`. A `required` inside a union
branch, an `if`/`then`/`else` arm or `dependentSchemas` that names a key the enclosing class declares is not
affected, nor an object that declares no property at all.

**Regenerate after upgrading** (laravel, laravel-data).

- laravel: `toArray()` of a list or map whose items are an `allOf` base wrote each item through a closure typed
  with the base, but the flat `allOf` variants do not extend it — a TypeError on every response holding a variant.
  Items are now written through `JsonSerializable`; the output is the same;
- laravel / laravel-data: a class written by a `--ref` placement keeps `openApiNestedValidation()` whichever
  document's run writes the shared file last — the caller in the other document crashed with "Call to undefined
  method"; a class with no nested object returns its rules directly (no unused cycle guard);
- laravel-data: `validate()` of a RESPONSE inside an HTTP request borrowed the request's raw body when its keys
  happened to fit (an empty body, or one the response echoes), and then read every other nested object as a JSON
  array — valid responses failed with "expects object, got array" or "does not match any oneOf branch (expected
  object or null, got object)". The raw body is used only when the validated data is exactly body + query + route;
- laravel-data: an optional property with no `type` stays absent when not sent (it went out as `"x": null`); a
  property with a schema `default` keeps the default and gains `isXProvided()`, so a sent value equal to the
  default can be told from an absent one;
- symfony: Symfony 8.2 now builds the members of a list or map of a union (`array<Foo|Bar>`) through the
  discriminator, so their tag became a backed enum the emitted check compared with the string — valid items
  failed with "must be one of". The check now unwraps enums of discriminated members on every Symfony version.

## 2.15.167 — 2026-11-28

- nested allOf wrappers peeled
- wrapped map of union values typed
- map component nullable values
- external ref siblings kept
- fresh fuzz and metamorphic: 0 findings

The last of the 2.15.x fuzz work: a 400-seed plain and a 400-seed metamorphic run found 3 and 16; after this
round fresh 96-seed runs of both found 0. Further spelling defects are closed structurally in 3.0 (one schema
normalizer before generation) rather than shape by shape.

**Regenerate after upgrading, in every mode.**

- every mode: `{allOf: [{allOf: [{$ref: X}], nullable: true}]}` — the 3.0 nullable-reference idiom wrapped
  once more, at any depth, annotations on either layer — reads as the one-layer spelling. A list alias X
  behind it was typed by a class that is never written (every payload refused or a crash), and a null list
  item or map value of a class behind it was refused;
- every mode: a map whose values are a `$ref` to a scalar union component, behind `allOf`/`anyOf`/`oneOf`,
  is typed like the bare map — the values named a class that is never written;
- runtime: a `$ref` to a map component whose values are a class component admitting null accepts a null
  value; symfony / yii3: keywords beside a `$ref` into another document are kept.

## 2.15.166 — 2026-11-28

- metamorphic fuzz: same schema, same verdict
- rounds M1–M3: 37 fixes
- scalar allOf folds to the scalar
- allOf-wrapped refs unwrapped
- cross-file refs resolved per file
- symfony nullable date default fatal fixed

A new fuzz layer (`tests/Fuzz/fuzz-metamorphic.sh`) rewrites a generated spec in equivalent spellings — wrap in
`allOf`, extract a component, alias chain, move to another file, annotate a `$ref`, the three `nullable`
spellings, split a scalar into `allOf` fragments, reorder union members — and requires every mode to give the
same verdict on both. Most defects of the last rounds were of that "same schema, different spelling" class.
Findings per 96 seeds went 27 → 8 → 2; the plain fuzz found 0 on its last two runs.

**Regenerate after upgrading, in every mode.**

- every mode: a scalar spelled as an `allOf` of fragments (`allOf: [{type: integer}, {enum: […]}]`,
  `allOf: [{type: integer}, {maximum: 15}]`, inline or behind a `$ref`) is the flat scalar — a union of such
  branches was an empty class that refused every value; `allOf: [{$ref: X, maxItems: 1}]` over a list or map
  component is that list or map — it named a class that was never written; an `allOf`-wrapped map component
  is a map; a `$ref` with an `enum` beside it is a scalar;
- every mode: a `$ref` written inside another document resolves against that document for every reader
  (null, dates, enum items, union members), not only for the constraints; union interfaces a `--ref` run
  writes into another namespace are imported; a discriminated union that maps a member placed in another
  document types its holders by the members;
- runtime / laravel: object keywords inside `allOf` branches (`additionalProperties: false` or a schema,
  `min/maxProperties`) are enforced — an extra key passed and was dropped; runtime: OAS 3.0 `nullable: true`
  inside a one-member `allOf` admits null (`nullable` beside an `allOf` of fragments still does not spread
  into the branches — README.validation); an annotated `$ref` in a union branch's `allOf` keeps the reference;
- symfony: an optional nullable date-time union with a `default` no longer emits a property initializer with
  `new` (a fatal error at class load); `allOf`-wrapped date lists are checked;
- yii3: an enum of another document as a map value or list item, and a union component beside a scalar
  (`anyOf: [{$ref: U}, {type: boolean}]`), are checked — `{}` and wrong types passed.

## 2.15.165 — 2026-11-28

- fuzz rounds 29–31: 40 fixes
- empty map written as {}
- yii3 invalid date reported once
- root union body deserialized
- cross-file aliases resolved
- union bodies warn without entry point

**Regenerate after upgrading, in every mode.**

- symfony, laravel-data, yii3: an EMPTY map (`type: object, additionalProperties: …`) is written as `{}`, not
  `[]` — top level, nested, map of maps/objects/dates, list of maps; a map with keys is unchanged (laravel
  already wrote `{}`). Behaviour change: Symfony `normalize()` gives an empty `ArrayObject` for an empty map,
  yii3 `getData()` gives `stdClass` (as for an empty nested object);
- yii3: a `format: date` / `date-time` value that fails the shape is reported once (the parser after the
  pattern now has `skipOnError`); an impossible date that matches the shape is still refused once;
- runtime: `deserialize($request, Union::class)` straight into a union component works (the 2.15.164 known
  limit is lifted), yii3 builds a root discriminated union through its mapping; laravel / laravel-data get
  an entry point for an undiscriminated union body (`<Union>FormRequest`, a laravel-data resolver); a union
  body that still has none (a class-and-value union, symfony/yii3 undiscriminated) is reported by a warning
  instead of a silent success;
- every mode: a `$ref` to an array alias in another document, a local alias of a schema in another document
  and external alias chains are resolved — they named a class that was never written (generation reported
  success) or an empty class that dropped the data; a referenced class that is not written now fails;
- every mode: an object with its own `properties` plus `anyOf`/`oneOf` arms that only narrow a property or
  name a requirement is one class with an assertion, not a union of arm classes ("Unsupported type");
  an `allOf` child of it keeps that assertion; a property that `$ref`s a union whose inline branch admits
  null admits null;
- runtime: `properties` beside `allOf: [$ref X]` are checked, list items / map values of a discriminated
  union whose members keep their own parents are typed by the members; symfony: positions of an array alias
  holding a union are checked, the payload view of a `--ref` shared class no longer depends on run order,
  an `allOf` child inherits the parent's object keywords; laravel / laravel-data: class items inside a
  union branch are typed; yii3: `not` / `dependentSchemas` beside a reference are asserted.

## 2.15.164 — 2026-11-27

- discriminated union keeps allOf parent
- fuzz rounds 27–28: 19 fixes
- laravel untagged union: 500 now 422
- symfony union under raw containers checked
- runtime raw object type rules

**Regenerate after upgrading, in every mode.**

- runtime: a member of a discriminated `oneOf` that extends a parent through `allOf: [$ref Parent, …]` lost
  that parent — it was written as `extends <Union>`, so code typed with the parent (a covariant return, an
  `instanceof`) broke with a fatal error at class load. When every class member shares one `allOf` parent,
  the union's abstract class now extends it (`Parent ← Union ← Member`); when they do not, each member keeps
  its own parent and a property typed with the union is spelled as the member classes, picked by the tag. A
  member that lives in another document (`--ref`) is written exactly as its own run writes it, and mapping
  entries that point into another document are resolved;
- symfony: a `$ref` to a discriminated union below a container held as the decoded array (tuple tail, a
  `prefixItems` slot, a list of lists or maps, a map of tuples) is checked; an inline discriminated union
  that is a branch of an outer union has its tag checked (yii3 too); a discriminated union on a property of
  a `{$ref, properties}` holder that is a union branch, list item or map value builds the member its tag
  names; keywords beside `allOf: [$ref X]` on a built class, and branch rules that reach into a nested
  class's property, are enforced (yii3 too);
- laravel / laravel-data: an object without the tag in a discriminated union is a 422 at the tag, not a 500
  from `fromValidated()`; an untyped optional morph tag defaults to `Optional`; a class flattened from
  `allOf: [$ref Parent]` carries the parent's object-wide keywords;
- runtime: a discriminated `oneOf` nested as a branch of an outer `oneOf` routes by its tag; a class branch
  judged against a raw object checks the rules its property types own (enum, nested class, list of classes);
  `not` beside a generated class is judged with the class's property rules.

Known limit: `deserialize($request, Union::class)` straight into a discriminated union's abstract class is
not supported; reach it through a property or a list item.

## 2.15.163 — 2026-11-27

- fuzz rounds 17–26: 89 fixes
- fresh fuzz runs: 0–3 findings
- nested discriminator crash fixed
- runtime date-time: one lenient reader
- annotated $ref members kept
- union with sibling keywords enforced
- JSON list refused as object
- nested oneOf built DTO judged right

Ten fuzz rounds on the improved harness: 66 root causes, 89 fixes, each with a test that failed before, and
the framework limits they met documented. Fresh runs on new seeds went from 18 findings to 5, 8, 6, 1, 11, 4,
4, 15, 2, 0, 3 and 2 on 96 seeds each — the last three only in rare nested-union shapes.

**Regenerate after upgrading, in every mode.**

Rounds 20–26:

- every mode: a union member written as `{$ref, title / description}` keeps the reference (a nullable target
  took null, discriminated unions with annotated members broke, laravel crashed); `allOf: [{$ref X,
  description}]` is X;
- every mode: `allOf: [union, {maxProperties | minimum | …}]` and a union component with an asserting
  keyword beside it are that union plus the keyword — they were an empty class that dropped the data;
  `allOf: [$ref U]` with U a union of objects no longer renders a class extending an interface;
- every mode: a scalar member of a nested `oneOf` spelled as `$ref` with an `enum` or bounds beside it is a
  scalar member — a union of it and classes refused every scalar (laravel crashed); a discriminator whose tag
  property is untyped no longer crashes on reading another member's private property (it was a 500 in
  symfony);
- every mode: a JSON list sent where an object member of a nested union belongs is refused (it passed as a
  map); runtime refuses it below a union's list or map member too;
- runtime: a built DTO of one `oneOf` member is judged against its sibling with the sibling's property rules,
  so a payload only one member accepts is no longer refused as matching both; an enum `$ref` property of an
  object member held as decoded data is checked; a raw object class branch admits null only where declared;
- symfony: a branch `$ref` to a pure alias component, a union of classes below `allOf`, and an enum beside a
  `$ref` inside a held union are checked;
- laravel, laravel-data: a discriminator base composed with `allOf` links its mapping targets; `allOf`
  members that are unions are kept; an object inside a nested union beside a list is written back as an
  object;
- yii3: a nullable union of an enum and a date no longer crashes on an object payload; a numeric member
  nested beside a date checks `minimum`, `maximum` and `multipleOf`; a union interface keeps its key-count
  rules.

Rounds 17–19:

Date-time (runtime): the deserializer (a typed `DateTimeImmutable` property) and `DtoValidator` (a value held
as decoded data) now read `format: date-time` with one reader, `DtoServiceSupport::parseDateTime()`, so a value
is no longer accepted in one place and refused in the other. The reading stays lenient where clients rely on
it: a space separator and a missing offset are accepted (2.15.161 had refused them in `DtoValidator` only); a
lowercase `t` / `z` is accepted (RFC 3339 §5.6); an offset out of range (`+25:00`, `+02:60`) or without its
colon is refused. A strict RFC 3339 reading is left for 3.0.

- every mode: a union component member `{allOf: [$ref X], nullable: true}` keeps X — the union lost it, and
  runtime refused objects as "Unsupported type"; a one-member `allOf` with annotation siblings around a list
  item or a union is that member; date alias chains are followed;
- runtime: a union component whose branch is itself a nested `anyOf` / `oneOf` builds that branch's members,
  and a payload two members accept under `oneOf` is refused again (it was built as one and a key dropped);
- symfony: `format: date` beside a class member is read strictly; `allOf: [$ref U]` and list items
  `allOf: [$ref U]` with U a union are checked (they were not checked at all); a list component whose items are
  a wrapped union checks them;
- laravel, laravel-data: a union component with a nested union branch is built as the member the payload
  matches (it was a 500); date-time on a plain property uses the same reader as inside a union, so a
  lowercase `z`, `-00:00` and fractions of any length are accepted;
- yii3: a non-object item of a list of DTOs is refused (it was dropped silently); RFC 3339 offsets are checked
  (`+0200`, `+25:00`, `EST` were accepted); a timestamp union checks its numeric branch's `multipleOf` and
  3.0 exclusive bounds.

## 2.15.162 — 2026-11-26

- fuzz round sixteen: 27 fixes
- allOf-wrapped union members read
- map behind allOf checked
- nested union branches named apart
- date and date-time unions strict
- nullable ref map values take null

The first fix round on the improved fuzz harness took its 55 findings and the 19 defects the harness work
surfaced: 28 root causes, 27 fixes, each with a test that failed before, and 5 framework limits documented. A
fresh run on new seeds found 18, from 55.

**Regenerate after upgrading, in every mode.**

- every mode: a union property whose branch is itself an inline `oneOf` / `anyOf` holding an enum, beside an
  inline object, stopped generation on a name collision; its branches are now named apart;
- runtime: a union component whose members are spelled `{allOf: [X]}` is a union of X — with every member
  wrapped it was an empty class that took any object and wrote it back as `{}`, with some wrapped a valid value
  was "Unsupported type"; a closed class branch beside a free-form object refuses keys neither accepts;
- runtime, symfony, laravel, laravel-data: a property `{allOf: [$ref Map]}` is the map the bare `$ref` names —
  its values were not checked at all; a map value that is a `$ref` to a component admitting null takes `null`;
- symfony, yii3: `format: date` beside a list or enum member, and a list of dates through a `$ref`, is read
  strictly (`+1 day`, `@0`, `2020-1-2` were accepted); a nested discriminated union is held decoded and
  dispatched; a union email branch is checked;
- laravel: a date-time inside a union refuses `+0200`, `+25:00` and zone names as on the plain property, and
  `+25:00` on a plain property is a 422, not a 500.

## 2.15.161 — 2026-11-26

- fuzz harness blind spots closed
- documented-row masking narrowed
- parseable non-dates and RFC 3339 variants
- union components of objects generated
- case-sensitive filesystems tested, not skipped

An audit of the fuzz harness found that it under-counted: some real defects were filed under documented
framework limits, distinct defects in one mode were folded into the first one found, invalid dates were always
strings PHP's parser refuses anyway, and several common spellings were never generated. This release closes
those gaps. The fuzz now finds 55 issues on 96 fresh seeds instead of 1; the fix rounds that follow work them
off.

Fuzz harness:

- a JSON array, a scalar or a null item is filed under a documented row only when that row's mechanism really
  applies — a list member beside the object, a map component, a class with a required key no longer count;
- the early dedupe key carries the shape, so distinct defects are reported one by one;
- new mutations send strings PHP parses as dates (`x`, `now`, `2020-1-2`), date-times without an offset or with
  `+0200`, and near-miss uuids; valid date-times sometimes use lowercase `t` / `z` and fractional seconds;
- the reference oracle compares objects independent of key order, range-checks the time and offset of a
  date-time, and gives no verdict on keywords it does not evaluate;
- the grammar now builds union components of two objects, unions and discriminated unions as union branches,
  `allOf: [$ref]` around objects and unions, annotation siblings beside `$ref`, and more `format` strings.

Runtime: `DtoValidator` accepts a lowercase RFC 3339 `t` / `z` and refuses a date-time without an offset, with
a space separator or with an offset out of range (README.support-matrix, RFC 3339 row).

Tests: the two tests of a case-variant output directory and `$ref` file now assert the behaviour of a
case-sensitive filesystem too, instead of being skipped on Linux CI.

## 2.15.160 — 2026-11-26

- fuzz round fifteen: 8 fixes
- symfony format date parsed strictly
- union interface under allOf built
- nullable allOf union accepts null
- symfony tuple of union typed array

The fifteenth fuzz round took the round-fourteen leftovers — several of them found by the fixers outside the
fuzz grammar — and the 1 finding from fresh seeds: 7 root causes, 8 fixes, each with a test that failed
before, and 5 framework limits documented. A fresh run on new seeds found 1, in unions of several objects.

**Regenerate after upgrading, in every mode.**

- symfony: `format: date` is parsed with the date format — a property, list item, map value, nested property,
  nullable date or a union of a date with scalars accepted any string PHP's date parser takes (`"x"`,
  `"now"`); an overflowing month or day and unpadded parts remain the parser's (README.support-matrix);
- symfony: a `oneOf` / `anyOf` holding a `$ref` to a union component beside another branch inside `items` or
  `additionalProperties` is spelled out (object items were refused); a tuple of a union beside null or a
  scalar is typed `array` (every list was refused);
- runtime: a property, list item or map value typed with a union component reached through
  `allOf: [$ref Shape]`, beside `{type: null}`, or the 3.0 `nullable` spellings is built from its members
  (it was "Unsupported type"); the 3.0 `{allOf: [$ref Shape], nullable: true}` accepts `null`;
- laravel, laravel-data: a union of components beside a scalar is tested as a list item, map value and beside
  null too; README corrected on an unprovided optional property in `toArray()`.

## 2.15.159 — 2026-11-26

- fuzz round fourteen: 9 fixes
- allOf-wrapped ref branch marked
- nullable list alias accepts null
- union component as union branch
- symfony anyOf object accepted

The fourteenth fuzz round took the round-thirteen leftovers and the 1 finding from fresh seeds: 8 root causes,
9 fixes, each with a test that failed before, and 2 framework limits documented. A fresh run on new seeds found
1, in unions of several objects.

**Regenerate after upgrading, in every mode.**

- runtime: a `oneOf` of an inline object and `{allOf: [{$ref: Teal}]}` marks the inline branch as its class,
  as with a bare `$ref` — a payload only Teal accepts was refused as matching two branches;
- symfony: a list item or map value that is a `$ref` to a nullable array of dates, date-times or enums is typed
  like the inline spelling and accepts `null` (it was refused); `anyOf: [$ref Shape, {type: string}]` with
  Shape a union of classes is judged by the callback — every valid object was refused;
- laravel, laravel-data: a `$ref` to a union component used as one branch of a wider union is spelled out —
  laravel let `5` reach the constructor (a 500) and accepted a value two `oneOf` members match; laravel-data
  builds an interface member; a morph base beside a scalar is handled;
- yii3: a union member is held and checked.

## 2.15.158 — 2026-11-26

- fuzz round thirteen: 9 fixes
- nested anyOf counted once
- union component beside scalar built
- symfony held-array union enums checked
- laravel nested nullable takes null
- fuzz oracle reads prefixItems

The thirteenth fuzz round took the round-twelve leftovers and 5 findings from fresh seeds: 8 root causes,
9 fixes, each with a test that failed before, and 2 framework limits documented. A fresh run on new seeds found
1, in the shapes covered before round seven, and none in unions of several objects.

**Regenerate after upgrading, in every mode.**

- runtime: a `oneOf` branch that is itself an `anyOf` of objects counts as one branch — two of its classes
  accepting a payload was refused as "matches more than one allowed oneOf branch"; a `$ref` to a union
  component beside a scalar is built (it was "Unsupported type");
- symfony: in a union held as an array (beside a map or free-form object), an inline branch's property enum is
  checked, and a `$ref` branch with siblings is spelled out and checked;
- laravel, laravel-data: a nullable property of a class written out under a wildcard path takes `null`;
  conflicting `allOf` types are refused.

Fuzz harness: the reference oracle reads `prefixItems` (a valid tuple was taken for invalid), and a "matches two
members" mutation is filed only when two members really match.

## 2.15.157 — 2026-11-26

- fuzz round twelve: 19 fixes
- ref-with-siblings branch keeps target
- union component own keywords checked
- deep object guard at any depth
- nested union type loads

The twelfth fuzz round took the round-eleven leftovers and 5 findings from fresh seeds: 12 root causes, 19 fixes,
each with a test that failed before, and 3 framework limits documented. A fresh run on new seeds found 5:
1 in the shapes covered before round seven, 4 in unions of several objects.

**Regenerate after upgrading, in every mode.**

- every mode: a nested union whose type shares a member with a sibling (`anyOf: [$ref X, {anyOf: [string,
  {type: object}]}, {type: array}]`) declared `array` twice — `Duplicate type array is redundant`, a fatal
  when the class loads;
- runtime: a `$ref` branch with sibling keywords beside a member that admits an object is checked as the
  target plus its siblings (only the siblings were); a branch `allOf: [{type: string}]` no longer counts as
  object-admitting; a property `allOf: [{type: object}]` accepts objects (every value was refused); a `$ref`
  to a union component with keywords of its own is built (it was "Unsupported type"), and those keywords are
  checked on the raw value;
- symfony: a `type: object` beside a discriminated union is hoisted like the bare union; decoded
  discriminated list items are dispatched;
- laravel, laravel-data: a JSON list where an object sits two or more containers down is refused; a JSON
  object keyed 0..n-1 sent for a list is refused; a nested empty object is written back `{}`;
- yii3: a nullable union component counts null once.

Fuzz harness: symfony's two-member match on an inline union of classes is filed under its documented row.

## 2.15.156 — 2026-11-25

- fuzz round eleven: 12 fixes
- raw union object judged
- alias union member resolved
- yii3 union component members checked
- laravel empty objects written {}

The eleventh fuzz round took the round-ten leftovers and 7 findings from fresh seeds: 9 root causes, 12 fixes,
each with a test that failed before, and 4 framework limits documented. A fresh run on new seeds found 5:
3 in the shapes covered before round seven, 2 in unions of several objects.

**Regenerate after upgrading, in every mode.**

- runtime: in a union of a `$ref` class and a member held as a PHP `array` (a free-form or required-only
  object, or `type: array`), an object the class could not be built from is judged against the class's own
  keywords — it was accepted with no branch matched;
- symfony: an alias component (`Alias: {$ref: Hen}`) as a member of a union component is checked as `Hen`
  (the marker named a class that is never written, so every object was refused); a keyword-less component is
  `mixed`;
- laravel: list items and map values of an undiscriminated union component are built, and generation no
  longer warns that they cannot be; an empty item or map value whose schema admits an object and no array is
  written back `{}`, not `[]`;
- laravel-data: a null item of a union list is handled;
- yii3: a union component member written as `$ref` with siblings is checked in full, the component's own
  keywords beside its `oneOf` judge the value, and a nullable union counts null once.

## 2.15.155 — 2026-11-25

- fuzz round ten: 14 fixes
- composed object items get classes
- allOf object refuses JSON lists
- union branch required names checked
- symfony union components held decoded

The tenth fuzz round took the round-nine leftovers and 5 findings from fresh seeds: 9 root causes, 14 fixes,
each with a test that failed before, and 7 framework limits documented. A fresh run on new seeds found 7:
4 in the shapes covered before round seven, 3 in unions of several objects.

**Regenerate after upgrading, in every mode.**

- every mode: a list item that is one object behind a composition (`items: {allOf: [{type: object, …}]}`,
  `anyOf: [{type: object, …}, {type: null}]`) gets a class of its own, as the same schema does as a property
  — it was held as the decoded array, and `{}` was written back as `[]`;
- runtime: an object given only through `allOf` refuses a JSON list; a union branch whose `required` names a
  key it does not declare (`{$ref: Teal, required: [zebu]}`) checks it against the raw payload — `anyOf`
  accepted what it should not, `oneOf` refused valid payloads as matching twice;
- laravel, laravel-data: an object behind a composition in a list item or map value refuses a JSON list;
  laravel builds the items of a list of a union component;
- symfony: a property, list item or map value typed as a union component of classes without a discriminator
  is held as the decoded object and checked against the members (every object was refused); lists of lists
  are checked.

Fuzz harness: an `allOf` union member counts as an object of the pair; a `null` map value of nullable
objects is filed under its documented row.

## 2.15.154 — 2026-11-25

- fuzz round nine: 15 fixes
- union branch classes marked
- discriminated unions hoisted everywhere
- numeric discriminator keys accepted
- yii3 date beside classes kept
- laravel-data date beside classes cast

The ninth fuzz round took the round-eight leftovers and 10 findings from fresh seeds: 12 root causes, 15 fixes,
each with a test that failed before, and 9 framework limits documented. A fresh run on new seeds found 5:
4 in the shapes covered before round seven, 1 in unions of several objects (from 8).

**Regenerate after upgrading, in every mode.**

- runtime: every branch of a `oneOf` / `anyOf` that becomes a generated class — an inline object, an `allOf`
  around a `$ref`, a `$ref` with keys beside it — is named in `getConstraints()`, so each branch judges only
  its own class (a valid payload was refused as matching two branches); an inline `anyOf` with a
  discriminator dispatches by its tag;
- symfony: a discriminated union on a property of an inline object that is itself a union branch, a list
  item or a map value becomes a `#[DiscriminatorMap]` interface (the first member was built); numeric mapping
  keys (`"1"`) generate;
- laravel-data: a date string beside class members is cast (it was a 500); nested unions are built per member;
  lists of union items are usable;
- yii3: no `#[ToString]` on a date union with a generated class in it — the object was turned into `""` and
  lost, so invalid objects passed and valid ones read back as null.

Fuzz harness: the shrinker keeps the mutated keyword only on the schemas the payload reaches.

## 2.15.153 — 2026-11-25

- fuzz round eight: 15 fixes
- $ref siblings inside allOf kept
- union $ref branch keeps class check
- nullable date map values read
- laravel component class unions built
- laravel-data honours discriminators

The eighth fuzz round took the round-seven leftovers and 22 findings from fresh seeds: 11 root causes, 15 fixes,
each with a test that failed before, and 4 framework limits documented. A fresh run on new seeds found 10:
2 in the shapes covered before round seven (from 8), 8 in unions of several objects (from 14).

**Regenerate after upgrading, in every mode.**

- every mode: a property declared in an `allOf` fragment as `{$ref: X, properties: {…}}` gets the same merged
  class as one declared directly — the keys beside the reference were dropped and unchecked; an `allOf`
  fragment that is itself a `$ref` with siblings keeps both halves;
- runtime, symfony: a union branch `{type: object, allOf: [{$ref: Teal}]}` stays "is a Teal" (every object
  matched it, and a `oneOf` refused the other branch's values as matching twice); runtime reads a map value
  `anyOf: [{format: date}, {type: null}]` as a date, not a date-time;
- symfony: a union around a member that has its own interpreter is still counted by the enclosing DTO; a list
  member whose items are `$ref` with siblings checks both;
- laravel, laravel-data: a property typed as a union component of classes (`$ref: Shade`) is built as the
  member it matches (it was an exception or a TypeError); laravel-data honours an inline discriminator and
  dispatches a component one; union branches with a `$ref` extra-key schema check extra keys;
- yii3: inline `allOf` branches of a held union are spelled out and checked.

Tests: the suite's `memory_limit` is 2G — every generated class it loads stays loaded, and 5400 tests passed 1G.

## 2.15.152 — 2026-11-25

- fuzz round seven: 16 fixes
- unions of classes: exactly one
- component class unions hydrated
- inline object branches named apart
- laravel class unions built
- dependencies updated

The seventh fuzz round took the round-six leftovers and the fresh findings, and widened the fuzz grammar to
unions of several objects, which it never generated before: 10 root causes, 16 fixes, each with a test that
failed before, and 12 framework limits documented.

**Regenerate after upgrading, in every mode.**

- every mode: a property `anyOf` / `oneOf` of two or more inline objects no longer stops generation on a name
  collision; each branch becomes `<Owner><Property>AnyOfN` / `OneOfN`;
- runtime: under `oneOf: [$ref Olive, $ref Teal]` without a discriminator every member is tried, and a
  payload both accept is refused (it was built as the first, the other keys dropped); a property, list item
  or map value typed with a union COMPONENT of classes (`comp: $ref Shade`) is built as the member it matches
  — it was `Unsupported type: Shade`. The members are read from the owner's `getConstraints()`, where the
  generator now spells that union as branches; no new class or attribute;
- symfony: an inline class branch is held to its own class in `Assert\AtLeastOneOf` (valid objects were
  refused); a wrapped list of a scalar-union component is a plain list;
- laravel: a union of generated classes is built as the first member its schema accepts (it was a TypeError);
  laravel-data validates the whole union and builds the matching member; a `required` name the class does
  not declare is enforced at every level;
- yii3: no `#[ToString]` ahead of a date beside a boolean and a number; booleans in a raw union check take
  only `true` / `false`; a union of two classes beside a list loads.

Dependencies: the locked dev set is updated to what CI already installs — symfony 7.4.24, twig 3.31.1,
illuminate 13, phpstan 2.3 — with no open security advisory.

## 2.15.151 — 2026-11-25

- fuzz round six: 16 fixes
- nullable $ref items admit null
- object-union map values accepted
- sent undeclared required key accepted
- yii3 inline class unions checked
- laravel-data null DTO items refused

The sixth fuzz round took the round-five leftovers and 10 findings from fresh seeds: 13 root causes, 16 fixes,
each with a test that failed before, and 10 framework limits documented. A fresh run on new seeds is down to
2 findings, from 5.

- runtime, laravel, laravel-data: a list item or map value written as a bare `$ref` to a component that admits
  null (also through an alias) is typed `array<?Crate>` and accepts `null`; a map value
  `anyOf: [{type: object}]` (alone or beside null) accepts objects instead of being read as a list;
- runtime: an object whose `required` names a key it does not declare accepts a payload that sends it — the
  deserializer notes the undeclared keys a DTO was sent, and `required` / `dependentRequired` count them;
- symfony: a list branch of a property union refuses `[null]` unless its items are nullable; raw-held union
  containers are checked;
- laravel: a list or map of a class whose items admit null writes a null item back as null (it was a
  TypeError); a string beside an enum and a date is parsed as the date;
- laravel-data: a null item of a list of a plain class is a 422 instead of a 500; an inline class union whose
  first member holds a discriminated union is guarded;
- yii3: an inline undiscriminated union of classes is held as the decoded array and checked against every
  member (the first class was built from any object); an integer beside a date member is checked against its
  own branch before it is read as a timestamp; a list of a nullable class checks its items.

Fuzz harness: the shrinker keeps the mutated keyword, so a shrunk finding no longer drifts onto another defect.

Every mode: a YAML alias bomb is refused with the same message whichever symfony/yaml release stops it — the
newest releases count alias expansion themselves and threw their own `ParseException` first.

## 2.15.150 — 2026-11-25

- runtime services independent
- shared helpers in DtoServiceSupport
- JsonShapeAwareValidatorInterface added
- EmptyJsonObjectFields folded in

Runtime: `DtoDeserializer`, `DtoNormalizer` and `DtoValidator` no longer depend on one another. What they
shared — the spelling of a message, the ECMA-262 to PCRE pattern translation, one question about a schema's
containers and the note of a `{}` held as `[]` — lives in one internal class, `Service\DtoServiceSupport`.
What the deserializer and the normalizer ask of a validator beyond `DtoValidatorInterface` is the new
`Contract\JsonShapeAwareValidatorInterface`; a validator of your own may implement it. The only name left
across is the default each constructor builds, `new DtoValidator()`, and a test pins that.

`Service\EmptyJsonObjectFields` (2.15.148) is gone, folded into `DtoServiceSupport`. The public static
helpers on `DtoValidator` (`finalizeMessage(s)`, `delimitPattern`, `unicodePropertyName`,
`admitsObjectContainerOnly`, `UNICODE_GENERAL_CATEGORIES`) stay and delegate.

**Vendored services (`--dto-generator-directory`): regenerate.** The copy now holds `DtoServiceSupport.php` and
`JsonShapeAwareValidatorInterface.php`; delete the stale `EmptyJsonObjectFields.php` the generator left there,
it is no longer used. Runtime DTOs with a list-or-object union import `DtoServiceSupport` instead.

## 2.15.149 — 2026-11-25

- fuzz round five: 14 fixes
- nullable $ref union branches admit null
- spelled-out branches keep enums
- {} kept in list-or-object unions
- discriminated member paths by tag
- symfony map of nullable lists

The fifth fuzz round took the round-four leftovers and 15 findings from fresh seeds: 15 root causes, 14 fixes,
each with a test that failed before, and 5 framework limits documented. A fresh run on new seeds is down to 5
findings, from 15.

**Regenerate after upgrading, in every mode.**

- runtime: a union branch `$ref` to a component that admits null (`nullable: true`, 3.1 `[object, "null"]`)
  admits null; an inline object branch beside a `$ref` to a list component is checked as its class, enums and
  `$ref` properties included; `{}` taken by the object member of `anyOf: [{type: array}, {type: object}]` is
  re-validated as an object and written back as `{}` by `toArray()` / `jsonSerialize()` too;
- symfony: a discriminated union on a property of an inline object that is itself a union branch is hoisted,
  so the tag selects the member; a map of nullable lists of a class is declared `array<string, array<Fox>>`
  (every non-empty list was refused); `anyOf: [$ref Lime, {type: object}]` is held as an array and judged by
  the callback; an inline branch that requires an undeclared name keeps that `required`;
- laravel, laravel-data: each member of a discriminated union has its object paths checked only when the tag
  selects it (a valid square was refused for the triangle's `hue`); an object type asserted only through
  `allOf` counts as the object branch, so a JSON list goes to the list member;
- yii3: no `#[ToString]` on a date union that keeps `string` beside a boolean or integer (`true` became `"1"`);
  enums of a raw-held inline object branch are checked.

## 2.15.148 — 2026-11-25

- fuzz round four: 26 fixes
- class branch beats array member
- inline discriminator picks by tag
- $ref siblings in alias items
- requirement-only anyOf enforced
- yii3 allOf union members typed

The fourth fuzz round took the round-three leftovers and 45 findings from fresh seeds: 29 root causes, 26 fixes,
each with a test that failed before, and 3 framework limits documented. A fresh run on new seeds is down to 15
findings, from 45.

**Regenerate after upgrading, in every mode.**

Generation (every mode):

- an array alias whose `items` is `{$ref: X, properties: {…}}` judges both X and the siblings, as the inline
  spelling does; runtime writes both back instead of `[{}]`;
- a union member `$ref` to a nullable array alias admits `null` on the property;
- an object whose `anyOf` / `oneOf` arms only list `required` keys is a class with its properties and a
  class-level union check (runtime generated an empty class);
- a member shared by two discriminated component unions is typed by its members and dispatched by mapping.

Validation:

- runtime: the vendored copy of the services (`--dto-generator-directory`) includes the new
  `EmptyJsonObjectFields` helper; a test now checks that every library class a copied file calls is copied;
- runtime: a class branch of its own — an inline object, a `$ref` with keys beside it, a merged `allOf` — next
  to an `array` member is built and checked (the array member took the object as a map); `[]` no longer
  satisfies a class branch beside a list that refuses it; an inline `discriminator` over overlapping members
  builds the member its tag names; `{}` held by an `array`-typed union is written back as `{}`;
- symfony: an optional `allOf: [{type: object}]` sent as `null` is refused; a union holding a list of a
  discriminated union is typed `array<Shape>` and its items built through the discriminator map;
- laravel, laravel-data: a union member typed one composition deeper refuses a JSON list; list items with no
  class of their own have their properties checked; in `anyOf: [array, $ref Lime, {type: object}]` the class
  is built only from an object it accepts (it was a 500); laravel-data checks each item of a list of a
  discriminated union against its member before building it;
- yii3: a union member written as a multi-part `allOf` gets the type rule its parts agree on; an enum beside a
  class member passes through `In`; a `$ref` to an object-or-array union component checks its object branch.

## 2.15.147 — 2026-11-25

- fuzz round three: 24 fixes
- union branches named apart
- class member beats array member
- nullable $ref branch keeps class
- shared discriminated members generate
- union member enums checked

The third fuzz round took the round-two leftovers and 107 findings from fresh seeds: 23 root causes, 24 fixes,
each with a test that failed before, and 9 framework limits documented. The JSON-Schema-Test-Suite harness
lost 14 divergences on the way. A fresh run on new seeds is down to 45 findings, from 107.

**Regenerate after upgrading, in every mode.**

Generation (every mode):

- an inline `anyOf` / `oneOf` whose branches each become a type — an inline object, an enum, a one-member
  `allOf` around either, a `$ref` with keywords beside it — names them `<Prop>OneOfN` / `<Prop>AnyOfN`;
  generation used to stop on a name collision;
- `additionalProperties: {oneOf: [$ref X, {type: null}]}` beside named properties generates;
- two discriminated unions that share members generate: each interface lists the members its own mapping
  names, and a shared member implements both;
- a component built from `allOf` with an `anyOf` / `oneOf` beside it checks that union on the whole object,
  and keys only a branch names are kept.

Validation:

- runtime: in a union of an `array` member and a generated class, a JSON object goes to the class — the array
  member took it as a map and nothing of the class was checked; `{}` below a nested union of objects is
  accepted again; `{$ref: X, nullable: true}` as a union branch means "X or null", not "anything";
- symfony: a list beside a class member stays a list (its items checked) instead of an empty object;
- laravel, laravel-data: an enum on a property of an object union branch is checked (it was a 500); `[]` for
  an object and `{}` for a list are refused, judged by the raw body;
- yii3: an `allOf` class branch held as an array is checked with its enums; one-member unions get their type
  rule; a `$ref` to a list of a discriminated union checks its items.

Documented: symfony serializer before 7.4.23 / 8.1.11 answers a scalar for an `array|Class` union with a 500,
and builds a `null` or scalar item of a list of DTOs into an empty object; laravel-data builds the first member
of overlapping inline discriminated members.

## 2.15.146 — 2026-11-24

- fuzz round two: 52 fixes
- one-object unions typed as member
- $ref siblings merged everywhere
- union branches checked at depth
- union class beside dates, enums
- symfony 8 union cascade fixed

The second fuzz round ran 96 harder seeds (12 properties each) through all five modes. Its 440 findings came
down to 76 root causes; 52 are fixed here, each with a test that failed before, and 6 are framework limits now
documented in README.support-matrix (35 divergences). The rest are taken up in the next round.

**Regenerate after upgrading, in every mode.**

Generation (every mode):

- an enum branch wrapped in `allOf` beside another enum no longer stops generation on a name collision;
- a scalar alias reached through a nested or single-branch union is its scalar, not a class never written;
- a union component whose only non-null member is one object is typed as that object, nullable — it was an
  interface no mode could hydrate; the "no mode can hydrate" warning stays for unions of several objects;
- a union whose `allOf` branches fold to scalars is a scalar union, not an empty class;
- a `$ref` with sibling keywords below an inline object or in a union branch becomes the merged class;
- a union member extending a component no longer extends a `final` class;
- a discriminated union made nullable by a `null` branch dispatches like the plain one;
- a map value `{type: array}` without `items` is a list (`array<mixed>`), not a map;
- a declared `$ref` property of an inline object with `additionalProperties` is no longer called extra.

Validation:

- runtime: a raw array beside a class branch is checked against every branch; an enum branch never matches an
  array; nested `anyOf` / `oneOf` / `allOf` branches give up their object type and date format; numeric keys
  are checked against `additionalProperties`;
- symfony: an `anyOf` Assert cannot spell (one branch, `allOf`, `multipleOf`) is checked by the callback; a
  `format` inside `allOf` is checked; an optional union with a class member refuses `null`; a date inside a
  union is written as a date; a union of an array, a scalar and a class no longer keeps `#[Assert\Valid]`,
  which Symfony 8 turned into a 500 on the scalar;
- laravel: a date or enum beside an object member is built per member (string → date, array → class); a
  discriminated member's own enum, list and object properties are checked;
- laravel-data: a `Data` class beside an enum, a date or a list is built; a JSON array is refused for a union
  of an object and scalars;
- yii3: single-member scalar unions get their type rule; `array|Class`, enum/date `|Class` and `bool|Class`
  unions are checked and the class validated; a list of objects refuses a JSON object; a `required` name
  beside a `$ref` is asked of the raw value.

Fuzz harness: union sites with a class member fall under the class rows of the documented divergences, and
the shrinker checks each step against an independent reference evaluator, so a shrunk finding keeps its cause.

## 2.15.145 — 2026-11-24

- fuzz harness added
- union components generate
- discriminators checked by value
- dates inside composition read
- union members judged per type
- prefixItems, maps, lists fixed
- laravel-data nested unions refuse

A property-based fuzz harness (`tests/Fuzz/`) now generates random specs and payloads, runs every payload
through all five modes and checks that each one either accepts or refuses it — never crashes — and that the
modes agree, apart from the documented divergences. A fixed set of seeds runs in CI; `tests/Fuzz/fuzz-long.sh`
runs as many as you like. Its first runs found 25 defects; all are fixed or, where the framework decides,
documented.

**Regenerate after upgrading, in every mode.** In symfony and yii3 an inline discriminated union of `$ref`s on
a property is now an interface `<Schema><Property>`: its getter returns that interface instead of `Circle|Oval`.

Generation (every mode):

- `anyOf: [{enum: [green]}, {type: integer, enum: [-20]}]` and an object-or-enum `oneOf` generated nothing:
  the enums of the branches were named alike ("Enum schema name collision");
- a map of `allOf: [{$ref: Num}]`, an array alias of a boolean alias, and a map of inline objects inside a
  component named classes that were never written — every request a 500 in both Laravel modes;
- a 3.1 scalar component with a type list (`type: [integer, "null"]`) was read as a class: every number was
  refused, and symfony accepted a string;
- a component union with a value branch (`oneOf: [{type: integer}, {type: object, …}]`, `[list, string]`)
  was a class no value could be: it is written out where it is used, as the inline spelling always was. A
  union that names itself stays a class. A string for `oneOf: [$ref Leaf, {type: string}]` is accepted;
- `allOf: [{$ref: ScalarAlias}]` inside a union is that scalar.

Discriminators:

- a tag declared as a one-value `enum` is compared by value; symfony and yii3 refused a valid member;
- `anyOf` with a discriminator is dispatched by its tag too (laravel crashed on valid payloads);
- runtime refuses a tag the mapping does not name, and a member whose tag names another member;
- laravel refuses `null` for a non-nullable discriminated union; laravel-data answers an object, list or
  boolean tag with a 422, not a 500;
- symfony checks that a hand-built member's tag names its own class for a `$ref` to a discriminated union
  too (a response DTO `new Holder(pet: new Cat(kind: 'dog'))` was written out as a dog); laravel-data
  reports `null` for such a union once, not twice.

Formats and enums:

- `format: date` / `date-time` inside `allOf`, `anyOf` and `oneOf` is read as a date in runtime, yii3 and
  laravel-data, beside an integer or boolean branch too; symfony accepts a valid 3.1 nullable date-time;
- yii3 answers an object or list sent for an enum with a 422 instead of "Cannot instantiate enum".

Unions:

- a branch's keywords judge only values of its own type: yii3 applied a string's `minLength` to a number;
- runtime accepts an enum case beside an object branch, and a `null` on a 3.0 `nullable` branch;
- a list beside a map branch is judged as a list in every mode;
- an `enum` inside a union branch is checked in symfony and yii3; yii3 keeps an int in a `string|float`
  union and type-checks an `X`-or-`null` union;
- laravel refuses a JSON list for an all-object `anyOf`.

Containers:

- `prefixItems` positions are no longer judged by `items` (runtime, laravel, laravel-data), nor typed by
  it in a list of tuples (Symfony 8's serializer refused the leading member);
- the Laravel modes no longer apply an `additionalProperties` schema to declared properties;
- a map of a nullable enum admits `null` values;
- a 3.1 `$ref` to a map with sibling `minProperties` / `maxProperties` stays a map (symfony, yii3);
- yii3 keeps the items of an array alias of a string alias;
- symfony refuses a JSON object for `type: array` (`#[Assert\Type('list')]`).

laravel-data: a union of classes inside an inline object's property was built as its first member without
being checked as one, so an unknown or second-member tag was a `CannotCastEnum` 500. It is now checked as its
first member, as on the root — the documented limit of this mode (write the union as a component with a
discriminator). Framework limits that remain are in README.support-matrix.

## 2.15.144 — 2026-11-24

- no dead array check on class unions
- additional-key docs corrected

Runtime: a union typed by its one class — `type: object, oneOf: [{$ref: Stamp}], nullable: true` is `?Stamp` —
was written out with `is_array($this->x) ? (object)$this->x : $this->x` in `toArray()`. The property never
holds an array, so the check was dead code in every such class. It is emitted only where the PHP type can hold
an array (`array`, `mixed`); a union such as `[map, string]` keeps it. Output is unchanged.

Docs: README.support-matrix said every mode checks the value of a key `additionalProperties: {schema}` admits
beside named properties. Runtime and both Laravel modes do; the Symfony serializer and the yii3 hydrator drop
the undeclared key before any validator runs, so an invalid value passes there too. The row says so now, and a
test pins it.

## 2.15.143 — 2026-11-23

- scalar aliases resolved everywhere
- external file $refs validated
- class|scalar unions fixed
- runtime object unions accepted
- $ref siblings apply at every level
- yii3 enums with keywords accepted
- laravel defaults and trees fixed
- hoisted names safe
- docs match behaviour

A full review of 2.15.142 — five reviewers, every finding reproduced by a second one — confirmed 42 defects.
40 are fixed here; the other two are framework boundaries, now documented (README.support-matrix).

**Regenerate after upgrading, in every mode.**

Generation (every mode):

- a scalar alias named where a value sits is the schema it names: a branch of an `anyOf` / `oneOf` / `allOf`
  beside other branches, or the value of a map (`additionalProperties: {$ref: Code}`, a boolean component
  included). The property was typed by the alias's class, which is never written: the runtime refused every
  value with `Unsupported type`, laravel died with `Class not found` on every request, laravel-data could not
  find the data class, symfony refused even an empty map. A union component made only of scalar branches is
  a value too, no longer an empty union interface that no value implements;
- a schema `$ref` to a whole file (`./Pet.yaml`) or to a pointer outside `components.schemas`
  (`shapes.json#/Side`, `#/definitions/Corner`) became an unvalidated `mixed` property — any value accepted,
  generation still `[OK]`. It is a class of the document it lives in now, validated like any component; a
  missing file or a pointer to nothing stops generation;
- keys beside an object `$ref` apply in `items`, `prefixItems`, map values and union branches too, not only at
  property level;
- `type: [object, null]` with no properties is a free-form object, not an empty class that dropped every key;
- 3.1 `{$ref: Obj, type: [object, "null"]}` no longer admits null when the component's `type` excludes it;
- a string `format` on a non-string type no longer refuses every value (laravel, laravel-data, yii3);
- a hoisted `#/components/schemas/X/...` schema takes a free name when its path-derived one is taken, a name
  past 64 characters ends in a checksum, and several pointers into one chain share the deeper components
  instead of copying the subtree.

Runtime:

- a property-level `anyOf` / `oneOf` with an object branch (`[map, null]`, `[{type: object}, string]`,
  `[$ref FreeForm, null]`) refused every JSON object with `expects array, got object`;
- a JSON array is refused wherever only an object is allowed, at any depth of a body the runtime decoded;
- `minProperties` on a class-typed property is judged on the raw body, not on the declared keys;
- an unknown key in a nested closed object is named by its path; the out-of-range integer message reports the
  number sent (`1e20`, not `1`).

Laravel, laravel-data:

- a union of a class and a scalar: laravel's `fromValidated()` died on every valid object (a 500), laravel-data
  refused every valid scalar;
- an optional object property with a `default` threw a TypeError whenever the key was absent;
- a self-referring schema keeps the raw-body `type: object` check at every depth, and the errors of the
  recursive rule land once, under their real path (`child.child.child`), no longer folded and repeated;
- `1e400` made `multiple_of` throw `MathException` (a 500) and `numeric` let INF in: refused now;
- a scalar keyword beside an `enum` on list items or map values is checked.

Symfony:

- a class|scalar union branch is checked as the class, and a list branch of an `anyOf` checks its items;
- an `anyOf` with a `{type: null}` branch beside two others keeps its other branches' checks;
- an unsent list or map whose `default` breaks `minItems` / `minProperties` no longer refuses the payload;
- a nullable container alias or nullable inline map checks what is inside;
- `format: int32` / `uint32` bounds apply to numbers only, not to a `type: string`.

yii3:

- an `enum` beside a scalar keyword (`minimum`, `minLength`, `pattern`, `format`) refused every member;
- `additionalProperties` on a class with a nested-DTO property refused that declared key for every value;
- a union with a class or an `array` member is checked raw, and its class member is validated.

Messages and docs:

- a `false` schema and `items: false` read `… is not allowed by the schema` in every mode;
- README.laravel no longer claims the runtime accepts `[]` for an object, README.validation no longer says
  subschema-local `$defs` are not resolved, and the support matrix's divergence count matches its table.
  New divergence rows: a number past the float range (symfony, a property of the class itself); a numeric
  string for an integer `enum` (symfony, laravel-data); a class requiring nothing beside a scalar on symfony
  serializer 7.4.10.

## 2.15.142 — 2026-11-23

- laravel validates trees at every depth

**Laravel, laravel-data: regenerate after upgrading.** A schema that holds itself — a tree, a reply to a reply —
answered a wrong value deep enough down with a 500.

- the rules are written out ahead of the data, and the guard against the cycle stopped them one level down:
  everything deeper went unchecked, and `fromValidated()` (laravel-data: `from()`) then died on it —
  `Argument #1 ($data) must be of type array, false given`, a 500 where a 422 was due. The level where a class
  meets itself again now carries a rule that runs that class's own rules on the value, so every depth the
  payload reaches is checked. Only a class that holds itself gets the rule; every other class is generated as
  before.

## 2.15.141 — 2026-11-23

- keys beside an object $ref apply

JSON-Schema-Test-Suite burn-down: ten entries fewer (272 → 262).

**Regenerate after upgrading.**

- a `$ref` to an object class with keys described beside it — `{$ref: Inner, properties: {foo: …},
  required: [foo]}` — is both, as JSON Schema 2020-12 and OpenAPI 3.1 read it. The property was typed by the
  named class alone, and the `properties`, `required`, `additionalProperties`, … beside the `$ref` were
  dropped: `{"foo": "x"}` passed a `foo: {type: integer}`, a missing required `foo` went unnoticed, and the
  key was not even read into the DTO. The two become an `allOf`, a class of its own, in every mode. An
  `unevaluated*` beside the `$ref` stays on top, where it sees the keys of both; a target that carries an
  `unevaluated*` of its own is left as it was, since the `$ref` is a scope of its own there.

## 2.15.140 — 2026-11-23

- refs into a component resolved
- boolean components generated

JSON-Schema-Test-Suite burn-down: twenty entries fewer (292 → 272) — four groups that stopped generation in every
mode now generate, and agree with the suite.

Generation:

- a `$ref` that points INSIDE a component — `#/components/schemas/Pet/properties/code`, `…/Holder/$defs/level`,
  a pointer with an empty token (`#/$defs//$defs/`) — names the schema there. It read as a class called
  `Pet/properties/code` and stopped generation as unresolvable. Each such schema becomes a component of its own,
  named after its path (`PetPropertiesCode`); references to one place stay one component. A request body that
  points into a component is attributed to that class now, so the component it was taken from — when the
  document sends it only as JSON — is JSON-only like any other (runtime);
- a boolean component is the schema it spells: `false` admits nothing, `true` everything. `true` is not
  written as `{}` — an empty component names a free-form object here and keeps a class — but as a value of
  any type with no class of its own.

## 2.15.139 — 2026-11-23

- nullable scalar alias unions typed
- aliases beside $id/$defs resolved

JSON-Schema-Test-Suite burn-down: eleven entries fewer (303 → 292), every one of them from the remotes added in
2.15.137.

**Regenerate after upgrading.**

- "a scalar alias, or null" in the OpenAPI 3.1 spelling — `anyOf` / `oneOf` of a `$ref` to a scalar alias and
  `{type: null}` — is the alias, nullable. Inline, the property was typed by the alias's class, which is never
  written; as a component of its own it became an empty union interface: the runtime refused every string
  with `Unsupported type`, laravel could not hydrate it, and laravel-data died on the constructor. Every mode
  was affected;
- a component that only names another one beside `$id`, `$anchor`, `$schema`, `$comment` or its own `$defs` —
  how a document that is one schema names its entry point — is that other schema. It became an empty class
  that validated nothing, and yii3 died calling a method that class did not have.

## 2.15.138 — 2026-11-23

- lists of scalar aliases check items
- CI green on Symfony 8 again

symfony, yii3: a list whose `items` name a scalar alias (`items: {$ref: Num}`, `Num: {type: integer}`)
checks each item. The reference was left to the PHP type, and Symfony 7's serializer does not type-check
inside a collection: `["a"]` passed, and the yii3 hydrator likewise. The alias's keywords are carried into the
validation now, its bounds with them.

2.15.137 was released with its PHP 8.4 / Symfony 8 job red: two suite cases of exactly this shape were listed
as divergences that Symfony 8's own type check had already closed there. With the items checked by the
generated code they agree on every Symfony version, and the list is the same everywhere. The release itself
was sound — the failure was in the test's expectations, not in generated code.

## 2.15.137 — 2026-11-23

- runtime: a `data` property no longer crashes
- suite remotes now tested

**Runtime: regenerate after upgrading.** A request DTO with a property named `data`, `cast`, `errors` or
`dto`, or a property `x` beside one named `xGiven`, answered every request with a 500.

- the generated `hydrateFast()` named its locals after the properties, beside its own parameters `$data`,
  `$cast` and `$errors`. A property `data` overwrote the input array, and every property read after it came
  from null — `array_key_exists(): Argument #2 ($array) must be of type array, null given`. The locals are
  `$valueOf…` and `$given…` now, apart from the parameters and from each other.

JSON-Schema-Test-Suite: the suite's `remotes/draft2020-12/` is copied into the fixtures and preloaded by the
harness, each remote embedded as a resource whose `$id` is the URL the suite serves it at. A hundred
`skipped` entries became real checks in all five modes; most pass, and the ones that do not are listed
(`expectations.php`: 384 → 307). The crash above is what one of them found.

## 2.15.136 — 2026-11-23

- alias chains no longer type phantom classes
- $ref siblings keep their checks
- symfony checks mixed allOf

JSON-Schema-Test-Suite burn-down: six entries fewer in `expectations.php` (390 → 384).

Generation:

- an alias of a value that refers to another alias of a value — `F: {$ref: Pair, maxItems: 2}`, `Pair:
  {prefixItems: […]}` — is a value too. One level was inlined and the inner `$ref` left in place: the property
  was typed by `Pair`'s class, which is never written, and the DTO could not be loaded. The whole chain is
  inlined now, in the property type and in the constraints of every mode;
- a `$ref` and the keywords written beside it both apply. Merged key by key, a keyword on both sides kept one
  and lost the other: `{$ref: Bar, prefixItems: [A], unevaluatedItems: false}` over `Bar: {prefixItems: [B,
  C]}` checked one tuple and refused the item the other evaluates. Where the two share a keyword, or the
  referring side carries an `unevaluated*`, they become two `allOf` branches, with the `unevaluated*` on top.

Symfony:

- an `allOf` on a `mixed` property is checked by the validation callback, as an `anyOf` already is since
  2.15.135: a `prefixItems` inside a branch was checked by nothing.

## 2.15.135 — 2026-11-23

- runtime tells [] from {}
- 1.0 matches integer enums
- laravel-data refuses 1.5 enum
- symfony checks mixed anyOf
- symfony skips unsent defaults

JSON-Schema-Test-Suite burn-down: sixteen entries fewer in `expectations.php` (406 → 390).

**Runtime with `--dto-generator-directory`: regenerate after upgrading.** The deserializer, the normalizer
and the validator changed.

Runtime:

- an empty JSON array `[]` is no object any more. The runtime decodes the body itself and keeps every JSON
  object a `stdClass`, so it still knows which of the two arrived: `[]` is refused for a `type: object`
  property, a map and a generated class, and `required` / `minProperties` leave an array alone, as JSON
  Schema says. A value handed to `deserializeValue()` already decoded keeps reading `[]` as `{}`, and so
  does `DtoValidator` by default; `DtoValidator::readingEmptyArraysAsJsonArrays()` gives the strict reading;
- the normalizer judges a field as it will be written: an untyped empty array goes out as `[]`, and is
  checked as one.

The framework modes receive the body already decoded, with the difference gone: README.support-matrix
lists it.

Integers:

- `1.0` matches an int-backed enum — typed, untyped or a component — in runtime and yii3, as it already
  matched `type: integer`. A real fraction matches no case;
- laravel, laravel-data: an int-backed enum gets `integer` beside `Rule::enum()`. `Rule::enum()` alone asks
  `tryFrom()`, which PHP feeds a float by truncating it: laravel-data took `1.5` as the case 1;
- symfony refuses `1.0` for an int-backed enum as it does for an `int` property: its serializer reads a
  number by the PHP type. Documented, and pinned by a test.

Symfony:

- a `mixed` property's `anyOf` and type list (`[array, object, null]`) are checked by the validation
  callback. `Assert\Length` inside `AtLeastOneOf` passed the integer 3 for `{type: string, anyOf: …}`; an
  `anyOf` of object branches or of `{type: null}`, and a type list, were checked by nothing;
- a `default` that breaks the property's own keywords (`{maximum: 3, default: 5}`) no longer refuses a
  payload that leaves the key out: those keywords go to the callback, which checks only what was sent.

## 2.15.134 — 2026-11-23

- symfony refuses null for objects
- CI runs on macOS too

symfony: `null` for an object property whose schema does not admit null (`{"inner": null}` where
`inner: {$ref: Inner}` and `Inner` is `type: object`) is refused, as in every other mode. The serializer turned
the null into an empty object — `new Inner()` — and the typed setter took it, so the payload passed as
`{"inner": {}}`; it failed only by accident, where `Inner` required a property.

- an optional object property's setter takes `?Inner`; a null it is given is refused by the validation
  callback at the field's path. **Regenerate after upgrading**: a DTO with such a property now carries the
  callback;
- a required object property's constructor parameter is untyped (`@param Inner`), so a missing key is still
  reported as missing, and a null is refused when it is assigned. Through `#[MapRequestPayload]` both are a
  422 reading `This value should be of type unknown.` — Symfony named the class for a missing object before;
  the null is reported at the enclosing object;
- an object schema without `type` admits every value, null included, and is read as before.

CI: a macOS job runs the suite on a filesystem that folds case, where the tests about `SPECS/` versus
`specs/` run instead of skipping; every job lists what it skipped.

## 2.15.133 — 2026-11-23

- yii3 query int-enum lists read

yii3: a list of an int-backed enum in a query string, a path, a header or a cookie (`?levels[]=2`) reads its
items as integers, as a list of `type: integer` already did. Since 2.15.132 the interpreter checks the items'
`enum`, and the string `"2"` was no member of `[1, 2, 3]`: a valid request was refused. A string-backed enum
is read as sent. The other modes already read these items by the enum's backing type.

## 2.15.132 — 2026-11-23

- JSON-Schema-Test-Suite in every mode
- allOf beside anyOf loads
- false branch refuses everything
- untyped integer enums int-backed
- type keywords ignore other types
- long Unicode property names compile
- $anchor, $dynamicRef, URN refs resolve
- unevaluated* see in-place applicators
- untyped schemas accept any value
- braces in messages stay literal

The official [JSON-Schema-Test-Suite](https://github.com/json-schema-org/JSON-Schema-Test-Suite) (draft 2020-12,
46 files) now runs through all five modes as a parity test. This release fixes the generator bugs it found.
The cases still open are listed in `tests/fixtures/json-schema-test-suite/expectations.php`, which the test
burns down: a case that starts passing fails the run until the list is re-recorded.

**Regenerate after upgrading.** The emitted interpreter, the runtime validator and the yii3 error handling
changed.

Generation:

- a schema with `allOf` beside `anyOf` / `oneOf` is a class, and its members no longer `implements` it.
  That fatal (`X cannot implement Y - it is not an interface`) ended the process when the class loaded;
- an untyped enum whose members are all integers (`enum: [1, 2, 3]`) is backed by `int`, no longer by
  `string`;
- `properties` beside an `allOf` are kept, and an inherited property is not an extra one beside its parent;
- an untyped component keeps its class only where it describes an object. Elsewhere the value is `mixed`
  and its keywords are still checked;
- references by `$anchor`, by `$id` (a URL or a URN, embedded or in another file) and by `$dynamicRef`
  resolve. An embedded resource referenced twice is one class, and an unresolvable reference stops
  generation with its name.

Validation (every mode):

- a `false` schema — a branch, an item, a property — refuses every value;
- a type-specific keyword (`minLength`, `pattern`, `minimum`, `multipleOf`, `minItems`, `required`,
  `minProperties`, a string or numeric `format`…) ignores values of other types when `type` does not pin it;
- an object keyword reads a non-empty JSON list as a list, not as an object keyed by numbers, unless `type`
  pins `object`. An empty `[]` still reads as `{}`, the PHP convention;
- an integral float counts as the integer it spells: `minItems: 2.0` means 2;
- `unevaluatedProperties` / `unevaluatedItems` see what `allOf`, `anyOf`, `oneOf`, `if`/`then`/`else`,
  `dependentSchemas` and `$ref` evaluated, not only the schema's own keywords;
- a pattern with a long Unicode property name (`\p{Letter}`, `\p{Script=Greek}`) compiles;
- `idn-hostname` refuses a label that starts with a combining mark whichever IDN converter is installed.

yii3:

- a message that quotes the schema or the payload (`must equal {"a":1}`, `^a{2}$`) is added as final text.
  The validator's formatters read every `{…}` as a placeholder, and the one picked without ext-intl threw
  in the middle of validation. The `NestedPathTypeCaster` recipe in `README.yii3.md` re-adds an error the
  way it was added.

Deliberate deviations, marked so in `expectations.php`: `format` and `contentEncoding` /
`contentMediaType` / `contentSchema` are asserted, not only annotated.

## 2.15.131 — 2026-11-22

- shared classes stay permissive
- form bodies through unions read
- requestBodies refs attributed
- YAML probe survives any setup
- engine failures flagged, not parsed
- nested patterns in symfony anyOf
- inline enum branches keep members

A review of the 2.15.130 changes.

**Runtime mode with `--dto-generator-directory`: regenerate after upgrading.** The deserializer and the
validator changed.

The JSON-only body rule (runtime):

- a class generated into a shared place — a `--ref` target, or the `common` convention — no longer carries
  the JSON-only marker. Since 2.15.130 it got one from whichever document generated it, so a mask run whose
  documents use the class differently failed with `generates … differently`, and separate runs let the last
  document decide. The shared file is now the same whoever writes it; classes in a document's own directory
  keep the marker;
- a form or multipart body that names a `oneOf` / `anyOf` component is attributed to every member class, so
  `Cat` and `Dog` read the form, not only the union's base;
- a body reached through `components/requestBodies` or `components/mediaTypes` (OAS 3.2) is attributed however
  the reference is spelled — `#/…`, the document's own file name, its `$self`, or another file.

Generation:

- the YAML nesting probe no longer depends on the child process loading the parent's extensions: the child
  reports what the parser did (finished, refused with its own error, ran out of memory), and the parent never
  re-runs a parse that could crash. It starts the CLI binary also under `phpdbg`, never waits for input, and
  gives up after a timeout.

Validation:

- whether the regex engine gave up is a flag the validator carries, no longer a search of the message — a key
  whose name spelled the phrase made a valid value refused. `DtoValidator::reportsEngineGaveUp()`, added in
  2.15.129, is replaced by `validateReportingEngine()`;
- symfony: an `anyOf` whose branch holds a `pattern` anywhere inside it (under `allOf`, `not`, `if`, a nested
  union, the values of a map) is checked by the interpreter, so a pattern the engine gives up on refuses there
  too, as in the other modes;
- an inline `enum` in an `anyOf` branch (`{type: string, enum: [teal]}`) keeps its members, so the branch no
  longer matches every string; symfony checks such a branch against the generated enum.

## 2.15.130 — 2026-11-22

- form bodies through aliases read again
- anyOf stops on a failing regex
- uncompilable patterns fail one branch
- OAS 3.2 cookie style accepted
- YAML crashes become clean errors
- --ref matches in any case
- error paths name the member

A review of the 2.15.129 changes and a second red-team pass over its security fixes. No way around the new
escaping was found; what follows are valid inputs the new guards refused, and gaps in them.

**Runtime mode with `--dto-generator-directory`: regenerate after upgrading.** The deserializer and the
validator changed.

### Moving to the JSON-only body rule of 2.15.129

Since 2.15.129 a runtime request body the document declares as JSON only is not filled from the query
string, form fields or uploads. A client that posts a form to such an endpoint now gets
`Required parameter "…" not found in request`, and the message names the `Content-Type` that was not read.
To see what a class takes, look at its `getRequestBodyMediaTypes()`. If the form is the endpoint's real
contract, say so in the document and regenerate:

```yaml
requestBody:
  content:
    application/json:
      schema: {$ref: '#/components/schemas/Widget'}
    application/x-www-form-urlencoded:   # or multipart/form-data for uploads
      schema: {$ref: '#/components/schemas/Widget'}
```

If the form was an accident, have the client send JSON. Do not edit the generated class.

### Fixed

- runtime: a form or multipart body that reaches its class through an alias component, an alias chain, a
  single-`$ref` `allOf` / `oneOf` / `anyOf`, or another file was attributed to a name that is never
  generated, so the class was marked JSON-only and the form was refused — a regression of 2.15.129. Media
  types now follow the body to the class actually generated; a body that cannot be pinned to one leaves
  its classes permissive. A component of another file reached only by JSON bodies is now marked JSON-only
  like a local one;
- runtime: an `anyOf` branch whose `pattern` the regex engine gives up on now refuses the value, as
  `oneOf`, `not`, `if` and `contains` already did, so a list stops at the first such member instead of
  paying the backtrack limit once per member. This departs from JSON Schema where a later sibling branch
  would match: a document pattern that exhausts the engine is treated as an attack, in every mode. A
  sibling listed before the pattern still accepts without running it. symfony now checks such an `anyOf`
  in its interpreter, and an `anyOf` branch naming a class or enum no longer matches every value there;
- a `pattern` PCRE cannot compile (an unbounded lookbehind, valid in ECMA-262) is again a failed branch
  under `anyOf` / `oneOf`, a non-match under `not` and a false condition under `if`, as before 2.15.129;
  on its own it still refuses every value. Only a failure while matching refuses outright;
- an engine failure inside `not`, `if` or `contains` names the member (`f[0]`), not `payload`;
- laravel-data: a member failure under a map key containing `.` names the key, not Laravel's internal
  placeholder;
- runtime: OAS 3.2 `style: cookie` is accepted and read as 3.2 defines it — raw, not percent-decoded;
- the YAML nesting guard of 2.15.129 refused valid YAML (a continuation line starting with `[`) and could be
  walked around. It is replaced: a file with many brackets is first parsed in a child process, and a parser
  crash there becomes a clean error. Nothing reads YAML except the parser;
- a `--ref` directory or file spelled in another case than the `$ref` that reaches it is matched on a
  case-insensitive filesystem, and the classes land where the mapping says.

## 2.15.129 — 2026-11-22

- parameter style is never code
- enum case judged by value
- regex failures refuse, fast
- recursive unions parse linearly
- form bodies keep PHP's limits
- JSON bodies stay JSON
- references stay in the spec tree
- output stays in chosen directories
- hostile documents refused early
- template output always escaped

**Security — upgrade and regenerate.** A red-team review attacked the generator with a malicious OpenAPI
document and the generated code with hostile requests. Each attack is now a test that failed before the
fix.

**Runtime mode: a document could put PHP code into the generated class.** A parameter's `style` — on the
parameter, on a multipart part's `encoding`, or written as `x-parameter-style` — was copied unescaped into a
string of the generated class, so a crafted value produced valid PHP that ran on every request reading
that parameter. A style outside OpenAPI's list now stops generation, and every value a template places
inside a PHP string is escaped by the template itself; a guard test fails the build on an unescaped one,
and every unescaped code fragment (`|raw`) is on a reviewed list. Classes generated from a document you
did not write should be regenerated and reviewed.

**Breaking, by design:**

- a `$ref` that leaves the root document's directory (`../shared/x.yml`, an absolute path, a link pointing
  out) is refused until you map that directory with `--ref`;
- the `common` convention writes only inside `--directory`, `--dto-generator-directory` or a `--ref`
  target; where it would write elsewhere the run stops and prints the `--ref` that keeps the old place;
- runtime: a request body the document declares as JSON only is no longer filled from the query string,
  form fields or uploaded files.

Production (hostile requests):

- a regex error — the engine giving up on a document `pattern` — refuses the value everywhere it is
  evaluated (`pattern`, `not`, `if`, `contains`, `patternProperties`, `propertyNames`), never passes it;
- a list, map or collection stops at the first member the engine gives up on, so one request costs one
  backtrack limit, not one per member; `maxLength` / `maxItems` are checked before the pattern; laravel
  and laravel-data now check member patterns in the interpreter, whose message replaces
  `validation.regex` for those members. Symfony and yii3 still cascade into every object of a list
  (documented in the support matrix);
- recursive `anyOf` / `oneOf` without a discriminator is hydrated in linear time; a 270-byte request took
  24 s;
- re-reading a form body or query string stops at `max_input_vars` and `max_input_nesting_level`, as PHP's
  own parser does.

Generation (hostile documents):

- line breaks in any document text that reaches a docblock are folded, so no line can start a phpDoc tag;
- Unicode format characters (bidi overrides, zero-width spaces) are stripped from generated identifiers;
- a YAML file whose aliases expand far beyond its size is refused in milliseconds; output over 64 MB is
  refused before anything is written; deeply nested YAML flow collections are refused instead of crashing
  the parser;
- running out of memory prints the document, its size and the `memory_limit` to use, and writes nothing —
  see [Large documents](README.cli.md#large-documents).

Validation:

- runtime: since 2.15.128 a `oneOf` keeps a `$ref` enum branch beside scalar branches, and a string branch
  took the enum case for a string while skipping its `pattern`, `minLength` and `format`. So for `oneOf:
  [$ref Tint (red, blue), {type: string, pattern: '^\d+$'}, integer]` the value `"red"` matched two branches
  and was refused, from a request and from a DTO built in code alike. A backed enum case is now its value
  to every string and number keyword;
- yii3: a union with an enum member got no raw check, and the cast turned `true` into the `"1"` a string
  branch accepts. The enum member now takes exactly its listed values.

## 2.15.128 — 2026-11-21

- allOf required and restatements honoured
- allOf children built in code
- allOf base without mapping generates
- typed object parameters converted
- dotted query and cookie names read
- symfony unions of classes validated
- laravel nested object keywords kept
- laravel discriminators checked before hydration
- laravel-data unions answer 422
- yii3 temporal and scalar unions fixed
- library class names never collide
- namespace options validated
- named arguments throughout

A review of every mode against its framework, end to end. Each fix is pinned by a test that failed before
it, and by tests on the neighbouring shapes; the parity suites now assert the five modes agree on each.

**Regenerate after upgrading**, in every mode: generated output changed in all of them.

**Stricter where the document said so.** Payloads that broke a rule the document states, and that a mode
let through, are now refused — a `required` written in another `allOf` branch, a parent's rules on a
property an `allOf` child restates, the chosen branch of a union of classes (symfony), a nested component's
`additionalProperties: false` / `minProperties` / `dependentRequired` (laravel, laravel-data), a JSON
boolean for an integer (laravel, laravel-data, yii3), an integer for a date (yii3).

All modes:

- `required` binds a property whichever `allOf` branch declares it — beside the `allOf`, in an inline
  branch, or on the parent; 2.15.115 covered one spelling only;
- a branch restating a parent property keeps the parent's type, `required`, bounds, `pattern` and `enum`
  beside its own; runtime no longer refuses to generate such a document;
- an object base with a `discriminator` and no `mapping` maps the schemas that `allOf` it by name, as
  OpenAPI defines; generation stopped before;
- a component two containers deep written as `allOf` or a union is validated (runtime, laravel,
  laravel-data, yii3);
- a component named like a library class the mode imports (`Rule`, `stdClass`, `Context`, `Assert`,
  `Validator`, `FormRequest`, …) generates a class that loads: the library import gets an alias;
- `PHP_INT_MIN` in a default, an enum or a `const` no longer generates a file that fails to load;
- `--namespace`, `--dto-generator-namespace` and the namespaces of `--ref` / `--ref-namespace` are checked
  as PHP namespace names; nothing is written for one that is not.

Runtime mode:

- an `allOf` child built in code (`new Child(extra: true)`) no longer writes `null` for every inherited
  optional property, which failed its own validation;
- the typed fields of an object that arrives as strings — a `deepObject`, a path / header / form object, a
  form body — are converted like top-level parameters; a JSON body stays strict;
- query and cookie parameters with a `.` or a space in the name are read;
- a union of scalar branches and a class branch keeps the scalar branches' rules.

symfony:

- a property typed as a union of classes gets `#[Assert\Valid]`, so the branch it holds is checked;
- a union of scalar branches and a class branch keeps its rules, `anyOf` included, and an enum branch counts;
- an absent untyped property whose schema refuses null is skipped on output instead of written as `null`;
- `minProperties` no longer refuses a body whose extra keys the schema admits (the serializer drops them).

laravel and laravel-data:

- a nested component keeps its object-wide keywords, and an `additionalProperties` schema is enforced;
- a discriminator value is checked by validation; a wrong one is a 422, not a 500 from `fromValidated()`;
- a component in two discriminated unions generates a class that loads;
- a nullable reference to a discriminated union admits null;
- booleans in headers and cookies are read from `true` / `false`;
- laravel-data: a non-object where a union is expected is a 422 at any depth, not a 500.

yii3:

- a `oneOf` / `anyOf` of `format: date` and `null` takes a date; unions of a date and a scalar keep the
  value sent; scalar unions refuse what no member takes, without casting it;
- an integer for a date is refused, not read as a Unix timestamp;
- an optional non-nullable object or enum refuses an explicit `null`;
- a discriminator without a written mapping, and a discriminated union beside a null branch, check their
  members; the raw date check's message names the property.

Known limitations, documented in [README.support-matrix.md](README.support-matrix.md) rather than worked
around with framework code of our own: a `date-time` with no offset is read in the server's timezone (all
modes); symfony builds an empty object from `null` for a class-typed property, and does not check a union
of classes two containers deep; laravel and laravel-data check but do not keep the extra keys
`additionalProperties` admits; laravel-data ignores an inline discriminator on a property; yii3 reads an
integer as a timestamp in a `oneOf` of date, integer and `null`.

## 2.15.127 — 2026-11-21

- nullable extras admit null
- annotated extra refs fully checked
- nested extra objects stay objects
- union refs report once
- null-branch unions admit null
- renames see parent names
- case renames avoid members
- symfony allOf checks parent rules

A review of the 2.15.126 changes, each fix pinned by a test that failed before it.

**Runtime mode with `--dto-generator-directory`: regenerate after upgrading.** The deserializer changed.

**symfony: an `allOf` child now checks its parent's rules.** Symfony writes the child as one flat class,
and a format, `const` or `uniqueItems` the parent sets on a property it brings was checked by nothing
there; runtime mode always refused those values. Payloads that broke such a rule are now refused.

Runtime mode:

- an extra value under `additionalProperties: {$ref: X}` may be null when `X` admits null (`nullable: true`,
  `type: [object, null]`); 2.15.126 refused it;
- annotations beside the reference (`description`, `title`, …) no longer send it back to the depth-limited
  check: a self-referencing component is checked by itself at every depth either way;
- the objects inside such a value go out as objects when the payload was a PHP array that spelled them `[]`.

laravel and laravel-data:

- a `$ref` to a union of objects reports a scalar once — the `array` rule 2.15.126 restored said it a second
  time beside the union's own message. A union with a scalar branch keeps the rule; the union's message is
  then left out;
- a union component with a `{type: 'null'}` branch admits null like one written with `nullable: true`: the
  property is nullable and the rules let null through. A 500 before 2.15.126, a 422 in it.

All modes:

- renames see what a `$ref` branch of `allOf` emits — through its own `allOf`, or after renaming its own
  `this` to `this2` — so a real `this2` beside it is no longer merged into the same property;
- a case-only rename (`NAme` beside `name` becomes `nAme2`) avoids the members its new name brings, like
  `$nAme2InPath` (runtime) and `$nAme2Provided` (symfony).

## 2.15.126 — 2026-11-21

- laravel keeps array rule
- renames avoid generated members
- allOf renames see every branch
- recursive extras validated fully
- empty extra objects stay objects
- symfony allOf inherits evaluated keys
- symfony anyOf uuid by shape

A review of the 2.15.125 changes.

**Runtime mode with `--dto-generator-directory`: regenerate after upgrading.** The deserializer changed.

laravel and laravel-data:

- a `$ref` to a class carrying `oneOf`/`anyOf` has its `array` rule back — 2.15.125 dropped it. A scalar
  can never be hydrated into such a property, so it reached `fromValidated()` as a TypeError (a 500) where
  2.15.124 answered 422; a concrete class whose `anyOf` only lists required keys lost the rule too.

All modes:

- a property renamed past a generated member no longer lands on another one: `this` became `this2`, whose
  `$this2InPath` flag (runtime) or `$this2Provided` (symfony) sat beside a real property of that name;
- a rename sees the properties of every `allOf` branch: `this` and `this2` in different branches were
  merged into one property, and the `this` key was gone.

Runtime mode:

- `additionalProperties: {$ref: X}` naming an object class is checked by `X` itself, at every depth. A
  component holding more of itself there was checked through an inlined copy that stopped after a few
  levels;
- an extra value whose schema is an object goes out as one when it arrived as an empty PHP array.

symfony:

- `additionalProperties` / `unevaluatedProperties` beside `allOf: [$ref Parent, …]` — `false` on the class,
  or a schema on an inline branch — no longer count the inherited properties as extra ones;
- a uuid in a property-level `anyOf` branch is checked for its shape, as everywhere else.

## 2.15.125 — 2026-11-21

- referenced documents never overwritten
- output guard ignores path case
- inherited discriminator keeps subtypes
- nullable union admits null once
- uuid checked by shape
- map extras validated and kept
- laravel nested checks survive cycles
- symfony allOf keeps inherited fields

A review of the 2.15.124 changes. Most of it repairs what that release introduced.

**Runtime mode with `--dto-generator-directory`: regenerate after upgrading.** The deserializer,
normalizer and validator changed, and the copies in your tree keep the old code until the next run.

Output directory (all modes):

- a directory holding a document a `$ref` leads to is refused like one holding the document named by
  `--file`. Only the latter was checked, so `--directory` pointed at the folder of a shared document
  deleted it and reported success;
- on a case-insensitive filesystem `--directory=API` and the folder `api` are one directory. The guard
  compared the paths as strings and let the case variant through; directories are now compared by
  device and inode.

Runtime mode:

- a class that inherits its parent's discriminator — an `allOf` child — again becomes the mapped subclass
  below it. 2.15.124 ignored an inherited discriminator altogether, so a `lion` sent where a `Cat` was
  expected came back as a `Cat` and its own fields were dropped without an error;
- an object whose only keys are `additionalProperties` ones spelled as digits (`{"0":"a"}`) is written as
  a JSON object, not a list the deserializer then refused;
- a union of a date and a non-temporal branch (`[date, integer]`) writes a date as the date it was, not as
  PHP's `{"date": …, "timezone": …}`, and an integer as an integer;
- `additionalProperties: {$ref: X}` beside named properties — and a map component made of nothing else —
  validates each extra key against `X` and keeps it. Only an inline schema did; the extra keys of a `$ref`
  were neither checked nor written back;
- a property named like a generated member (`this`, `alphaInPath` beside `alpha`) is renamed past every
  property of the class, not only the ones before it: `this` with a later `this2`, and `alpha` with
  `alphaInPath`, produced a class PHP refused to compile.

Validation (runtime, symfony, yii3 and the laravel interpreter):

- `nullable: true` on a property AND on one of its `oneOf` branches admits null once. 2.15.124 counted it
  as two matching branches and refused it;
- `format: uuid` is checked for its shape — `8-4-4-4-12` hex digits — as JSON Schema defines it. Version
  and variant were pinned, which refused version-0 identifiers and the Microsoft-variant GUIDs .NET writes;
  yii3 accepted them until 2.15.124.

laravel and laravel-data:

- whether a nested class has paths to check is no longer cached from a lookup a cycle cut short. A class
  rendered inside a cycle first cached "nothing below", and another parent reaching the same class then
  dropped its nested type checks;
- a `$ref` to a `oneOf`/`anyOf` union gets no `array` rule: one of its branches may be a scalar.

symfony:

- an inline `allOf` branch closed with `additionalProperties: false` beside a `$ref` parent no longer closes
  the class over the branch's own properties. Every inherited property was refused as an extra one.

## 2.15.124 — 2026-11-20

- document text never picks a class
- shared services directory kept intact
- output never swallows the project
- referenced files must be documents
- patterns follow ECMA-262 anchors
- union, enum and map fixes
- symfony allOf keeps its checks
- laravel nested rules written once
- faster symfony and yii3 generation

**Runtime mode with `--dto-generator-directory`: regenerate after upgrading.** The fix is in the
deserializer and normalizer, and the copies the generator vendored into your tree keep the old code until
the next run.

**laravel and laravel-data: expect a large diff on regeneration.** A class held by another one now writes
its nested rules itself — see "Nested DTOs, written once" below. Validation is the same; the code that
expresses it moved.

Security — a document could make the runtime deserializer construct any class (runtime mode):

The deserializer learns an item's class from the generated DTO's source, and it read that source as
lines of text. The source also carries the document's own text — defaults, patterns, descriptions:

- a string default or pattern with a line break could hold a line that reads as a `use` import. It was
  taken for one, so the items of a list were constructed as another class — PHP's own included — with
  constructor arguments from the request;
- a list's item type was taken from the first `array<…>` anywhere in the property's docblock, the
  description included. A description naming another class reached the same constructor; an innocent
  one — "not an array<Gear> of gears" — made every valid payload fail with `expects object, got string`.

Imports are now read as PHP tokens, before the class only; the item type is read from the `@var` tag
alone, the `@return` and `Expected format:` the services read likewise from the tag. PHP's own classes
are never hydrated as a DTO. Exploiting it needed control over the document and a request to the
endpoint, the same threat model as 2.15.119.

Fixed — a run could delete files that were never the generator's (all modes):

- `--dto-generator-directory` was regenerated as a whole, like `--directory`: everything else in it was
  deleted, and `--dto-generator-directory=.` deleted the project — `composer.json`, `src/`, the
  document — then reported `[OK]`. A directory you name now gets the service files and nothing else
  changes; the default `<--directory>/Common` is still the generator's own and is regenerated whole.
- `--directory` is refused, with nothing written, when it is the working directory or above it, a project
  root (it holds `.git` or `composer.json`), or holds the document being generated.

Hardened — what a document may make the generator read and write (all modes):

- a `$ref` may name a `.yaml`, `.yml` or `.json` document only; any other local file is refused. A
  referenced document that fails to parse is reported by file and line, without its content;
- a class generated outside every output directory — the `common` convention, a `--ref` mapping — no
  longer replaces a file the generator did not write (one without its "auto-generated" note);
- YAML anchors nested into one another stop with an error once the document expands past 5 000 000 nodes;
  a few hundred bytes of them used to exhaust memory.

Fixed — validation (all modes unless named):

- `pattern`: `$` matched before a trailing newline, so `^[a-z]+$` accepted `"abc\n"`. Every emitted and
  runtime regex now ends at the very end (`D`), the built-in format checks (uuid, time, duration,
  json-pointer, uri) included. ECMA-262 `[^]` (any character) and `[]` (none) compile, and `.` stops at
  `\r` as well as `\n`;
- `multipleOf`: the float tolerance accepted `1.0000000001` as a multiple of 1. It now applies only to a
  value that looks computed in PHP;
- OpenAPI 3.0 `nullable: true` inside a `oneOf` / `anyOf` branch refused null;
- symfony, laravel, laravel-data, yii3: an object key made of digits (`"42"`) skipped `propertyNames`,
  `patternProperties` and `additionalProperties: false`;
- `format: uri` refused a URN (`urn:isbn:…`) and `format: idn-email` an internationalized domain outside
  runtime mode; yii3 left `uri` and `uuid` to yiisoft's `Url` and `Uuid`, which refused a URN and let a
  uuid with a trailing newline through — the interpreter checks both now;
- symfony, yii3: the nil and max UUIDs (`00000000-…`, `ffffffff-…`) were refused, as they are not by
  runtime;
- symfony: a class written as `allOf` carried no `#[Assert\Callback]` at all — its formats, `const` and
  `uniqueItems` were checked by nothing;
- laravel, laravel-data: a property that `$ref`s a DTO had no `array` rule, so `"x"` or null passed
  `rules()` and then failed hydration with a TypeError.

Fixed — runtime mode:

- a component enum written `type: [string, 'null']`, or with no `type`, was generated as an empty DTO and
  refused every value;
- `oneOf: [{format: date}, {type: 'null'}]` refused every date; `[date, integer]` parsed the date as a
  date-time; `[date, date-time]` read a date in the server's timezone, now in UTC;
- a temporal union went out of the DTO's own `toJson()` as the PHP object —
  `{"date": "…", "timezone": "…"}` — and a date as a date-time. Each value now goes out as the branch it
  came in by: a date as `Y-m-d`, a date-time as RFC 3339;
- a list of lists of an integer enum was validated by nothing;
- a map of maps went out with its inner maps as JSON lists (`{}` as `[]`), and was refused on the way
  back in;
- `additionalProperties: {schema}` beside named properties: the extra keys were neither validated nor
  kept. They are validated, kept — `undeclaredProperties()` — and written back by `toArray()` and
  `toJson()` after the declared ones;
- a union member typed directly (`cat: $ref Cat`) took its parent's discriminator and refused its own
  values;
- a number that overflows (`1e400`) became INF and broke `toJson()`; it is now a validation error.

Fixed — generation:

- a property named like a generated member — `this`, laravel's `providedOpenApiKeys` /
  `omitsUnsetNulls`, symfony's `<property>Provided`, runtime's new `undeclaredProperties` — produced a
  class PHP refused to compile. It gets a
  numeric suffix, as a case-only clash does;
- symfony, yii3: about four times faster on large documents (each class's reachable property types are
  computed once). The runtime services import the built-in functions they call.

Nested DTOs, written once (laravel, laravel-data):

A nested DTO's dotted rules, its wire-shape paths and its interpreter schema were written out in the
parent under every path that reaches it. A class two properties reach was written twice, and everything
below it: twenty schemas each naming the two before them grew like Fibonacci, into a 15 MB class and an
out-of-memory fatal. Now each class held by another one carries `openApiNestedValidation($prefix,
$visited)`, which the parent's `rules()` and `withValidator()` ask; the interpreter schema of a nested
class is stored once in `OPENAPI_RECURSIVE_SCHEMAS` and pointed at, as a cycle already was. The rules a
request is validated against are the same — compared rule for rule on the demo corpus. A union or allOf
base, emitted as an interface, cannot carry the method and is still written out; past 20 000 nested paths
that stops with an error instead of exhausting memory.

## 2.15.123 — 2026-11-16

- `**` in --ref and --file masks
- descriptions no longer pull classes

A `**` segment in a `--ref` key or a `--file` mask matches any number of directories, none included, and
takes as few as it can. Its `{n}` is every matched directory in class-name case, joined by `/` in the
directory and `\` in the namespace; one that matched nothing leaves no empty segment:

```bash
--ref='specs/**/common=src/Generated/{1}/Common=App\Generated\{1}\Common'
```

`specs/billing/invoices/common/…` → `src/Generated/Billing/Invoices/Common`; `specs/common/…` →
`src/Generated/Common`.

Fixed — `--exclude` refused a run because of a description (2.15.122): `--only` / `--exclude` read a
class's dependencies from its docblock tags as well, and took the whole line — the type AND the
description the document wrote next to it. A property described as "copied from an Unrelated record"
made its class "need" `Unrelated`, so `--exclude='Unrelated*'` stopped generation, and `--only` kept a
class nothing uses. Only the type of a type tag counts now.

## 2.15.122 — 2026-11-14

- --file accepts masks
- --only and --exclude filters

A `--file` mask generates every document it matches in one run. `{1}`, `{2}`… in `--directory` and
`--namespace` stand for what the wildcard segments matched, in class-name case — a file name without its
extension — the same as in a `--ref` mask:

```bash
--file='specs/*/api.yml' --directory='src/Generated/{1}' --namespace='App\Generated\{1}'
```

- each document is generated on its own, with the same options, so the output is what one run per
  document gives — in one process, published together;
- a document that fails stops the run before anything is written, and the error names it;
- a file two documents both emit (a shared `--ref` target) must come out byte for byte the same;
- a mask matching no file, or a `{n}` with nothing to fill it, is refused up front.

`--only` and `--exclude` take a class name or mask (case ignored) and generate part of a document.
`--only` keeps every class the selected ones need — properties, list items, enums, parents, a union's
interface and its members, a Laravel `FormRequest` with its DTO. A kept class that needs an excluded one
stops generation, naming both; a mask matching no class is refused.

## 2.15.121 — 2026-11-13

- --ref key accepts masks
- deepest directory key wins
- nested value class imported

A `--ref` key may be a mask: `*`, `?` and `[…]`, matched one path segment at a time. `{1}`, `{2}`… in the
directory and the namespace stand for the segments the wildcards matched, in class-name case in both, so
one value maps every module's directory and PSR-4 still finds each class:

```bash
--ref='specs/*/common=src/Generated/{1}/Common=App\Generated\{1}\Common'
```

`specs/billing/common/money.yml` → `src/Generated/Billing/Common/Money.php` in `App\Generated\Billing\Common`;
`specs/user_reports/common/…` → `src/Generated/UserReports/Common/`.

- like a directory key, a mask covers everything below the segments it matched; it may also end in a file
  name (`specs/*/common/*.yml`).
- the two-part form takes masks too: the same mask key in `--ref` and `--ref-namespace`.
- which key wins for a file: an exact file key, then the deepest directory key, then a mask. A file two
  masks match stops generation. A `{n}` past the key's last wildcard, or on a key without one, is refused
  when the options are read.

Fixed: of two directory keys containing the same file — `specs` and `specs/shared` — the FIRST in option
order won, so `specs/shared/x.yml` went wherever `specs` said if that option came first. The deepest key
wins now.

Fixed — a container's value class from another namespace was not imported (all modes):

A map or list whose values are a class that `--ref` (or the default placement) puts in ANOTHER namespace
named it by its short name — `@var array<string, array<string, Tile>>` — with no `use` for it. PHP then
resolved `Tile` in the current namespace: the docblock pointed at a class that does not exist, and laravel
mode's hydrator called `Tile::fromValidated()` on it, a fatal error on the first request.

- the import collectors read a type by stripping `array<`/`>` and splitting on `|`, which leaves
  `string, Tile` for a map and `string, string, Tile` for a map of maps — not a class name. A type is read
  as identifiers now, at any depth.
- runtime, symfony and yii3 missed every shape with a map in it, one level included (`array<string, Tile>`);
  a list of lists was imported on another path. laravel and laravel-data missed every two-level shape —
  map of maps, list of lists, and the mixes.
- covered at one, two and three containers, maps, lists and their mixes, in every mode. At three the
  type is `mixed` by design and no class is named, so nothing needs importing.

## 2.15.120 — 2026-11-13

- three-part --ref option
- conflicting ref mappings refused

`--ref` takes the whole mapping in one value: `<refFileOrDir>=<directory>=<namespace>`.

```bash
--ref='specs/shared=src/Generated/Shared=App\Generated\Shared'
```

Before, a mapping was split over two options matched by key — `--ref=<key>=<directory>` and
`--ref-namespace=<key>=<namespace>` — so which namespace belonged to which directory had to be read off
by lining the paths up. The two-part form still works and the two forms mix; nothing has to change.

- a leading backslash on the three-part namespace is dropped (`=\App\Shared` is `App\Shared`).
- a path or namespace containing `=` cannot be written in the three-part form; a value with a fourth part
  is refused rather than split by guess.

Refused now, where one mapping used to win silently by option order:

- the same key mapped to two different directories by two `--ref`s, or to two different namespaces by
  two `--ref-namespace`s — `--ref maps "<key>" more than once.` Repeating the SAME mapping is still fine.
- a three-part `--ref` whose key also has a `--ref-namespace` — the namespace would be stated twice.

## 2.15.119 — 2026-11-13

- document text never becomes code
- nested map refs resolve per file
- external classes land under namespace

**Read this before upgrading if you generate from a document that references another document and pass
no `--ref` for it.** Those classes move — see "External classes" below. With `--ref`, and for the
`common` directory convention, nothing moves.

Security — a document could put code into the generated classes (yii3 and laravel modes):

Every string a document controls is pasted into PHP source — a docblock, a quoted literal, an attribute
argument. Three pastes skipped the escaping, so a document could turn its own text into code that runs in
the application loading the generated classes. The publish-time parse check did not catch it: a payload
written to keep the file valid passed it. Exploiting it needs control over the document; the generator
itself executes nothing.

- yii3 mode: a path or query parameter name went unescaped into `#[Request('…')]` / `#[Query('…')]`. A
  name could close the attribute and declare a method — `__destruct()` ran on every request to that
  operation.
- yii3 mode: the docblock of a presence getter quoted the property name without closing-comment
  escaping, so a name containing `*/` ended the comment and the rest became class members.
- laravel mode: a discriminator property name went unescaped into the `sprintf('Unknown …')` format of
  the union factory. The injected expression ran whenever a request carried an unknown discriminator
  value — that is, a request could trigger it. A `%` in such a name also broke the `sprintf`.

All three are escaped now. A new test generates one document with a hostile payload — quotes, backslash,
comment end, `?>`, a new open tag, interpolation, a backtick, `%`, line breaks — in every field it can
carry, in all five modes, and checks the TOKENS: the payload may sit only inside a string literal or a
comment. It found these three and nothing else.

Nested map references into another document (all modes):

- `additionalProperties: {additionalProperties: {$ref: 'cells.yml#/…/Cell'}}` in a document reached from
  another one failed with `Referenced OpenAPI file not found: cells.yml#/…`. A value two containers down
  is resolved where nothing is materialized, and that resolution looked the reference up next to the ROOT
  document instead of the one that wrote it. A plain map, a list and a property always worked. Fixed at
  every depth and through any mix of maps and lists; tested from one to six containers.
- the same reference, once it resolved, typed the values `mixed` and validated nothing in them: below a
  map of maps only local references were understood. It now gives `array<string, array<string, Cell>>`
  and checks every cell, as the same component declared locally always did — including an enum the cell
  references from a third document.
- a renderer reading ANOTHER class's constraints (Symfony callback reachability, the runtime and laravel
  object-level readers, the laravel and yii3 interpreters) resolved them against the class being
  rendered. They now resolve against the document that declares the class read.

External classes (all modes, without `--ref`):

- a class from another document is written to `<output>/<namespace segments>`. The namespace already
  dropped `..` from the document's relative directory; the path appended it raw. So a sibling document's
  classes were written NEXT TO the output directory, a subdirectory's one level above it, and a document
  two directories over two levels up — `<output>/../../b/Grid.php` for a class declared in
  `<namespace>\B`. None of them could be autoloaded by PSR-4, and the generator wrote outside the
  directory it was given.

| Referenced document | Before | Now | Namespace (unchanged) |
|---|---|---|---|
| `other.yml` (same directory) | `<output>/../Shared.php` | `<output>/Shared.php` | `<ns>` |
| `./sub/deep.yml` | `<output>/../sub/Deep.php` | `<output>/Sub/Deep.php` | `<ns>\Sub` |
| `../b/grid.yml` | `<output>/../../b/Grid.php` | `<output>/B/Grid.php` | `<ns>\B` |
| `common/x.yml`, no `--ref`, no rebase | `<output>/../common/X.php` | `<output>/Common/X.php` | `<ns>\Common` |

Upgrading: regenerate, and delete the classes the previous version wrote outside the output directory.
With `--ref` for every referenced directory, the generated files are byte-identical to 2.15.118's.

## 2.15.118 — 2026-11-05

- runtime bind faster
- runtime validate faster
- same verdicts, same messages
- benchmark re-measured

runtime mode:

Profiled with a sampling profiler, then measured on eight request bodies of a production application
(report filters with id lists, task bodies, a small create body, one query-parameter DTO), all accepted
before timing, same normalized output in every build. Sum of the eight, minimum of four interleaved runs:

| | 2.15.48 | 2.15.117 | 2.15.118 |
|---|---:|---:|---:|
| `deserialize()` | 0.893 ms | 0.954 ms | 0.586 ms |
| `validate()` | 0.817 ms | 0.846 ms | 0.519 ms |
| `toArray()` | 0.070 ms | 0.071 ms | 0.070 ms |

So 39% off both steps against 2.15.117, and a third off against 2.15.48 — the correctness fixes between
those two had cost 4–7%. The bodies built of id lists gain most (30–42%); a GET whose values arrive as
query strings gains least (12–18%), because a string from the query still takes the full cast.

What it was:

- every level of every validation probed fifteen keys for a boolean subschema (`items: false`, …) that an
  ordinary schema never holds — a fifth of `deserialize()` and of `validate()`. One `array_intersect_key()`
  now answers it;
- a list item whose schema says only `type` — a list of ids — went through the whole constraint walk and a
  `sprintf()` of its path to learn "is it an integer". It takes the type test; an item that fails it, or is
  an object, still takes the full walk, so the message is the walk's own;
- a JSON value that already IS the declared scalar (`int`, `string`, `bool`, `float`) skips the
  fifteen-argument cast that would hand it back unchanged — for a body field and for a list item. A null,
  `42.0` for an int, an int for a float and every mismatch still take the cast;
- four closures were built for every number checked against a bound; a `pattern` was re-translated to PCRE
  for every value; `getObjectConstraints()` was rebuilt for every DTO in a list; an empty error list went
  through `array_map()`. Static methods, a per-process cache of the document's patterns (never of a value
  being validated), a per-class cache, an early return.

Nothing about what is accepted or refused moved: the full suite, plus every id list of those eight bodies
broken three ways (a string, a null, an array) — 122 refusal messages, byte-identical before and after.

Two candidates were measured and left out. Caching `is_callable()` for the normalizer's getters moved
nothing (±0.5%). Skipping `validate()`'s field checks for a DTO the deserializer built would remove the
second pass, but only for code that calls both on a request DTO, and it would silently stop consulting a
custom `DtoValidatorInterface` given to the normalizer.

Upgrading: the generated DTOs are byte-identical to 2.15.117's. With `--dto-generator-directory` the
services are COPIED into your project, so run the generator again to pick the speed-up up; without it,
`composer update` is enough.

## 2.15.117 — 2026-11-02

- date-or-date-time union accepted
- symfony impossible date pinned
- comparison re-run, three tools added

A `oneOf` (or `anyOf`) of a `format: date` string and a `format: date-time` string is one
`?DateTimeImmutable` property with two wire shapes. No mode accepted both.

runtime mode:

- `"2026-12-01"` was refused with "expects a valid date-time": the deserializer read only a top-level
  `format`, found none and parsed as a strict date-time before the `oneOf` was consulted. A date-only
  value is now the date branch (midnight, as for `format: date`), anything else must be a date-time — in
  the body and in a query parameter, whatever the branch order. A value that is
  neither says so: `expects a date in Y-m-d format or a valid date-time (e.g. 2026-03-10 or
  2026-03-10T12:00:00+00:00)`.
- the ITEMS of such a union in an array are unchanged: they stay strings, and the `oneOf` already checked
  them.

symfony mode:

- every value was refused with "matches more than one allowed oneOf branch": a hydrated date is rendered
  in each branch's own format, so it matched both. The emitted interpreter counts the temporal branches of
  a `oneOf` as one match for a date; non-temporal branches count as before.
- an impossible calendar date (`"2026-02-30"`) is accepted as 2 March — for this union and for a plain
  `format: date` alike. The serializer parses the date before any generated constraint runs. Not new;
  now pinned in the support matrix beside the loose date-time row.

laravel mode:

- `fromValidated()` handed the validated string to the `?DateTimeImmutable` constructor parameter: a
  TypeError, a 500 after the validator had accepted the payload. It builds the date.

laravel-data mode:

- `"2026-12-01"` failed in laravel-data's default ATOM cast. The property gets a `#[WithCast]` listing the
  date patterns before the date-time ones.

yii3 mode:

- `"2026-12-01"` was not parsed by the date-time `#[ToDateTime]` attributes, so the property read as not
  sent. The date pattern is stacked ahead of them.

Docs:

- README.comparison re-run on 2026-11-01: Jane 8.1.1, OpenAPI Generator 7.26.0 and maxbeckers 1.0.0
  reproduce every verdict; `wol-soft/php-json-schema-model-generator`, `onmoon/openapi-server-bundle` and
  `ensi/laravel-openapi-server-generator` added. The README's claim narrowed accordingly.

## 2.15.116 — 2026-10-30

- runtime closed allOf child fixed
- yii3 list item path recipe
- docs audited against 2.15.115
- benchmark re-measured

runtime mode:

- a class closed with `unevaluatedProperties: false` (or `additionalProperties: false`) beside an `allOf`
  whose parent closes nothing called `parent::getObjectConstraints()`, which the parent does not declare:
  every request for it failed with "Call to undefined method". The parent's constraints are merged only
  where an ancestor declares them.

yii3 mode:

- README.yii3 "Raw checks in a nested object" covers the items of a list: a third recipe class,
  `PathAwareCollectionResolver`, builds each `#[Collection]` item under the list's key and its index —
  `tags.1.id`, not `id`. `NestedPathTypeCaster` gained `collectUnder()`; replace a copied one.
- `bin/benchmark` times yii3's action path through `ValidatingHydrator`, which runs the raw checks.

Docs:

- every README checked against the generated code and the tests; stale statements fixed — among them the
  Symfony setter and required-nullable sections, Laravel's `list` / nested-presence rules, parameter
  binding cells in the overview and the support matrix, yii3's generated-class example, and non-Latin
  property names (kept since 2.15.41).
- `--attributes` help lists `yii3`.

## 2.15.115 — 2026-10-30

- yii3 container default applied
- yii3 query list items cast
- yii3 union getters every implementer
- required beside allOf honoured

yii3 mode:

- an optional list or map with `default: []` read as null when the key was left out; scalar defaults were
  already applied. It reads as `[]` now, and a list of plain scalars as listed; the getter is typed
  `array`.
- a list of integers, numbers or booleans in a query, path, header or cookie parameter held its items as
  strings, and the strict check refused `?ids[]=11` as not an integer. The getter and the check read the
  items as the schema types them; one that does not read so is refused under its index (`ids.1`).
- a union interface declared the getters its mapped members share, but an `allOf` child the mapping does
  not name implements it too; where its getter differed, the class failed to load. The getters are now
  the ones every implementing class shares.

Every mode:

- `required` written beside an `allOf` was ignored by the declarations: each branch was read on its own,
  so the properties it named came out optional — nullable and tracked for presence — while validation
  did require them. They are required now.

## 2.15.114 — 2026-10-30

- yii3 scalar for container refused

yii3 mode:

- a list, map or object sent as a scalar in a body — `{"ids": "not-an-array"}` — was cast by nothing,
  so the property was skipped and an optional one read as "not sent". A raw check refuses it now with
  "must be an array" / "must be an object". Parameters are left alone: `?ids=1` is a one-item list
  that arrives as a string.

## 2.15.113 — 2026-10-30

- yii3 required default takes default
- yii3 discriminated oneOf held
- yii3 nullable union reference
- yii3 JsonSerializable
- yii3 nested raw path recipe

yii3 mode:

- a `required` property with a `default` demanded the key; a body without `perPage` was refused. The
  default wins, as in every other mode.
- a property typed by a discriminated `oneOf` was never filled: that union is an interface here, but it
  was not recognized as one, so the property stayed `?Union`, which the hydrator cannot build, and a
  valid payload read as missing it. It is `Union|array` and checked against the member, as `anyOf` and
  the `allOf` base already were.
- `nullable: true` beside `allOf: [$ref Union]` refused `null`: the discriminator's `if` matched a null
  and sent it to the first member's `type: object`. The `if` asks for an object carrying the
  discriminator now — which also stops an object without it from being checked as the first member —
  and an undiscriminated union takes null as a member of its own.
- the classes are `JsonSerializable`, writing `getData()`: `json_encode()` of a list of them wrote a
  date as `{"date": …, "timezone_type": 3}` and an enum as `{}`.
- a raw-check error in a nested object came back under the property's own name — `begin`, not
  `range.begin` — because `ValidateResolver` is not told where the object sits. README.yii3 "Raw checks
  in a nested object" gives the application two classes that keep the path; list items stay uncovered.

## 2.15.112 — 2026-10-30

- yii3 unparsable date refused
- yii3 union interface getters
- nullable `allOf` reference takes null
- yii3 map recipe documented

yii3 mode:

- a date `#[ToDateTime]` could not parse left the property unset, so an OPTIONAL one read as "not
  sent" — `{"begin": "nonsense"}` answered as if there were no filter. A raw check against the same
  formats refuses it now.
- a union interface declares the getters every member shares with the same signature; code typed by
  the interface no longer needs `getPropertyValue()`.
- a map of objects in a payload stays the decoded arrays: Yii3 has no attribute that builds a map, and
  `#[Collection]` renumbers the keys. README.yii3 "A map of objects" shows building the values with the
  same hydrator, keys kept; listed under Divergences.

All modes:

- `nullable: true` beside a one-branch `allOf` — how OpenAPI 3.0 writes a nullable `$ref` — was lost
  where the reference is inlined into a container's or a union member's checks: `null` passed the
  outer schema and failed the branch, "must be of type object". The branch is lifted beside its
  `nullable` now.

## 2.15.111 — 2026-10-29

- yii3 enum outside list refused

yii3 mode:

- an enum value outside the list was cast by nothing, so the hydrator skipped the property and an
  OPTIONAL one read as "not sent" — `?level=nonsense` answered as if the filter were absent. Every enum
  property carries a raw `In` check of the cases now: strict in a body, lenient for a parameter.

## 2.15.110 — 2026-10-29

- yii3 required null refused
- yii3 `create()` tells left out from null

yii3 mode:

- a REQUIRED property the schema does not let be null took `null`: the cast turned it into `''` or `0`
  before any rule saw it, and every rule skipped null — `{"name": null}` created a record with an empty
  name. The raw check skips only a missing key now, so the null is refused.
- since 2.15.106 `create()` wrote a nullable optional property as `null` even when the argument was left
  out — `create(success: true)` sent `"message": null`, which runtime mode never wrote. Such an argument
  defaults to a fresh `stdClass`, a value the property cannot hold: left out, the key is not written;
  `null`, it is written as `null`.

## 2.15.109 — 2026-10-28

- yii3 union interface is a data set

yii3 mode:

- a union interface declared nothing, though every member implements `DataSetInterface` and
  `RulesProviderInterface`: code taking any generated object by that contract refused a union-typed
  response. The interface extends both.

## 2.15.108 — 2026-10-28

- yii3 enum beside scalar kept
- yii3 enum union getter gives case
- yii3 union interface names members

yii3 mode:

- a union of an enum and a scalar (`oneOf: [{$ref: Scope}, {type: integer}]`) was declared `Scope|int`, and
  the hydrator, finding no builtin member for `"all"`, cast it: `"all"` and `"nope"` both became `0`, and
  passed — the enum branch asserted nothing, so the whole `oneOf` was dropped from the constraints. The
  property is declared with `string` and `int` both, the enum branch is checked inline, and the getter
  returns the case for a listed value.
- a discriminated union interface was empty, so a body that IS a union gave a caller nothing to pick the
  member by. It carries `OPENAPI_DISCRIMINATOR` and `OPENAPI_DISCRIMINATOR_MAPPING` — where every member
  implements that one union interface, since a constant inherited from two interfaces is a fatal error.
  README.yii3 "A body that is a union".

## 2.15.107 — 2026-10-28

- yii3 union in a payload read
- yii3 class docblock with spec link

yii3 mode:

- a property typed by a union — a `oneOf`/`anyOf` or an `allOf` discriminated base, all interfaces here —
  was never filled: the hydrator cannot build an interface, so a request carrying one was refused as
  missing it. It is declared `Union|array`: from a payload it holds the decoded array, checked by the
  interpreter against the member its discriminator names (or every member of a `oneOf`); `create()` takes
  the member object. The items of a list or map of a union likewise — `#[Collection]` of an interface
  dropped every item.
- a class had no docblock: neither the "auto-generated, do not edit" notice nor the `Route:`, `From:` and
  `Spec: @see <spec>` lines every other mode writes, nor `@deprecated`.

## 2.15.106 — 2026-10-28

- yii3 nullable written by `create()`
- yii3 map of objects validated
- yii3 `create()` takes map of objects
- yii3 allOf base is an interface
- yii3 defaulted getter not nullable

yii3 mode:

- `create()` dropped every optional argument left `null`, so a `nullable: true` property never reached
  the wire as `null` — code written for runtime mode passes `photo: null` meaning `"photo": null`. A
  property the schema lets be null is now written as given; `withoutProperty('photo')` returns a copy
  without it. A null argument still means "not sent" where null is not a legal value.
- the values of a map of objects (`additionalProperties: {$ref: X}`) were checked by nothing: the hydrator
  leaves them arrays, and the constraints kept only `type: object`. The value schema is inlined for the
  interpreter, and an object `create()` was given is checked in its wire form.
- such a map took only arrays: `create()` takes `array<string, X>` and the property is declared
  `array<string, X|array<string, mixed>>`. The same goes for a DTO two containers deep.
- an `allOf` discriminated base was a class of its own, unrelated to its variants, so a property typed by
  it could hold none of them. It is an interface the variants implement, as in Symfony mode. The hydrator
  cannot build it in a REQUEST — the existing divergence for a discriminated union.
- a getter with a schema default the schema does not let be null answered `?int`; it answers `int`.
- README.yii3: recipe for a body that is a list.

## 2.15.105 — 2026-10-28

- yii3 `create()` named constructor
- yii3 keys in schema order
- yii3 getter reads schema default
- yii3 enum list getter gives cases
- shared rendering traits

yii3 mode:

- a class had no way to be built in code but the hydrator over an array keyed by strings: a typo was
  silent, and a list of objects built beforehand was dropped by the hydrator's `CollectionResolver`. Each
  class gets a static `create()` with an argument per property — required first, optional ones defaulting
  to `null`, which means "not sent". `withProvided('key')` returns a copy with that key sent as an explicit
  null. The hydrator never calls `create()`, so presence tracking is unchanged.
- properties were declared required-first, and `getData()` follows the declaration: `success, message,
  payload` came out `success, payload, message`. They are declared in the schema's order.
- an optional property's schema `default` was not applied: `getType()` answered null for an absent key.
  The getter returns the default; the property stays absent, `isTypeProvided()` false, and `getData()`
  leaves the key out, as runtime and Laravel mode do.
- a list or map of enum members is still held as the backing values (`#[Collection]` drops an unknown one
  before any rule reports it), but its getter now returns the cases and `create()` takes them.

Internal:

- no mode's rendering trait calls another mode's any more. What they shared moved into
  `RendersCommonDtoParts`, and the Laravel validation rules both Laravel modes emit into
  `RendersLaravelValidation`. The golden corpus is byte-identical across the move.

## 2.15.104 — 2026-10-28

- yii3 raw value checked before the cast
- yii3 boolean parameter reads `false`
- yii3 dotted name read literally
- yii3 undeclared required name not demanded
- yii3 getter clash with interface method

yii3 mode:

- the hydrator casts before any rule runs, so `{"score":"abc"}` reached `#[Integer]` as 0 and `2.5` as 2,
  validated, and was stored. Each scalar property also carries hydrator-validator's `#[Validate]` with the
  same rule, checking the raw value. It needs `ValidatingHydrator` and a registered `ValidateResolver` —
  README.yii3 "Setup you must not skip, part three".
- a boolean query, path, header or cookie parameter was cast with `(bool)`, so `?force=false` read TRUE.
  It is declared `bool|string`; the getter returns the boolean `true`/`1`/`false`/`0` names, anything
  else is refused.
- `#[Data('priority.note')]` is a path to the hydrator, so `{"priority":{"note":…}}` filled the property
  too. The dot is escaped and only the literal key is read.
- a `required` name with no property was demanded of every object, which can never carry it — a correct
  response failed. It is dropped, as in the other modes, and the generation warning was already saying so.

- a property named `data`, `rules`, `propertyValue` or `validationResult` gave a getter that redeclared a
  method of `DataSetInterface`, `RulesProviderInterface` or `AbstractInput` — "Cannot redeclare", and the
  class never loaded. That getter takes a `Value` suffix: `getDataValue()`.

README.yii3.md: building a response, boolean parameters.

## 2.15.103 — 2026-10-27

- laravel-data raw body only for the body

laravel-data mode:

- the checks that need the raw body — `type: object` sent as a JSON array, the root array — read it from
  the bound request whenever there was one, so `validate($array)` on a response or `validateAndCreate()`
  on one item of a list was checked against the REQUEST's body: a request `{"meta":[1]}` failed a
  response whose `meta` was an object. The body is used only when the validator holds it, every key
  unchanged, as `from($request)` gives it. Laravel mode takes the body from its FormRequest and was not
  affected.

## 2.15.102 — 2026-10-27

- laravel root `[]` is an empty object
- laravel-data framework bridge recipes

Laravel and laravel-data modes:

- 2.15.101 refused every JSON array sent for an object body, `[]` included. `[]` is how a PHP client
  sends an empty object — `json_encode([])`, Laravel's `postJson()` with no data — and it already is one
  nested, so a body with no required field answered 400 to a request meaning "no fields". A non-empty
  array is still refused. Runtime mode refuses `[]` at the root as before.

README.laravel-data.md:

- recipes for running generated classes inside another framework (boot, request with route parameters,
  argument resolver, response checked with `validate()`), for a body that is a list, and for a
  "value or null" helper in place of Laravel-mode getters.

## 2.15.101 — 2026-10-27

- laravel query parameters by style
- laravel root array body refused
- laravel rules() integer key type

Laravel and laravel-data modes:

- a query parameter was validated as the string it arrives as: `?ids=1,2` (`explode: false`), `|` and
  space for `pipeDelimited` / `spaceDelimited`, a lone `?tags=3` and `?active=true` were refused by the
  `list` and `boolean` rules, and in laravel-data the items of `?levels[]=2` stayed strings — `"1"` was
  no int-backed enum case, a 500. They are read as the document serializes them before the rules run:
  laravel-data in `prepareForPipeline()`, Laravel mode in a `normalizeOpenApiParameters()` the
  FormRequest calls. Symfony mode reads them this way since 2.15.76.
- a request body sent as a JSON array was accepted as an empty object when every property is optional.
  It is refused under `payload`, `[]` included, as runtime mode refuses it.
- a property named like an integer made `rules()` — and in Laravel mode `fromValidated()`, `toArray()`
  and `jsonSerialize()` — declare `array<string, …>` over an int key; they declare `array<array-key, …>`
  there.

## 2.15.100 — 2026-10-27

- laravel-data interpreter error leaf key
- laravel-data integer wire name kept

laravel-data mode:

- an interpreter message was keyed by the top-level property, with the path only in the sentence:
  `edge` for `edge.value must be of type integer`. It is keyed by the field it names and reported as the
  Laravel rule where one says the same, as in Laravel mode since 2.15.91; a field a rule already failed
  is not reported twice.
- a property named like an integer — `"2"` — came out renumbered, because laravel-data `array_merge()`s
  the transformed array and that renumbers integer keys: `{"2":"view","4":"edit"}` was `["view","edit"]`.
  Such a class overrides `transform()` to put the names back.

## 2.15.99 — 2026-10-27

- laravel-data allOf base declares properties
- laravel-data allOf member in schema order

laravel-data mode:

- the abstract base of an `allOf` discriminated union declared only the discriminator, so a property
  the base schema declares — `uuid` beside `kind` — was missing from code typed with the base. The base
  declares them all; each member redeclares them with the same type, in the schema's order, and assigns
  them in its own constructor. A property some member types differently stays the members' own.
- the same members wrote `toArray()` with the discriminator LAST, since PHP lists a class's own
  properties before the inherited ones; the redeclaration puts the keys in the schema's order.

## 2.15.98 — 2026-10-27

- laravel-data enum list items cast
- laravel-data date is midnight

laravel-data mode:

- a list or map of enum values held strings under an `array<Tone>` docblock — laravel-data casts container
  items only behind `data.features.cast_and_transform_iterables`, which ships off — so `$item->value`
  died on them. The constructor picks the cases; a value already a case passes through. With the flag off
  `toArray()` holds the cases (the JSON is unchanged); README shows the flag that makes it write values.
- a `format: date` was parsed with `Y-m-d`, which fills in the CURRENT time of day: `2022-01-01` became
  `2022-01-01T13:43:14`, where every other mode reads midnight. The cast leads with `!Y-m-d`.

## 2.15.97 — 2026-10-27

- laravel-data enum scalar union

laravel-data mode:

- a scalar union with an enum member (`oneOf: [$ref Tone, string, integer]`) died with "Could not
  cast enum" — a 500 — on any value outside the enum, because laravel-data's enum cast reads the
  property type and takes every scalar for the enum. The property is declared `UnitEnum|string|int`,
  which that cast leaves alone, and the constructor picks the enum case when the value is one, the
  scalar otherwise, as Laravel mode does. `@var` and the constructor keep the real union.

## 2.15.96 — 2026-10-26

- laravel-data root union refuses unknown discriminator

laravel-data mode:

- a discriminated union as the root of a payload answered an unknown or missing discriminator with
  `CannotCreateAbstractClass` — a 500 — because laravel-data picks the member class before it validates
  anything, so no rule on the base could run. The abstract base overrides `from()` and
  `validateAndCreate()` to check the discriminator with the framework's validator first: a 422 on the
  discriminator, as the nested case already was.

## 2.15.95 — 2026-10-26

- laravel-data keys in schema order

laravel-data mode:

- `toArray()` wrote the keys in the constructor's order — required arguments first, as PHP needs —
  because laravel-data follows the order properties are declared, and a promoted property is declared at
  its parameter. A schema declaring `success, message, payload` came out `success, payload, message`.
  Where the two orders differ, the properties are declared above the constructor in the schema's order
  and assigned in it. A class with a nullable property that has a schema default keeps the promoted
  form: a declared readonly property cannot carry that default.

## 2.15.94 — 2026-10-26

- laravel-data schema defaults applied
- laravel-data required default takes default
- docs on dotted property names

laravel-data mode:

- a property with a schema `default` was `Optional` when absent, and the default had to be applied by
  hand. Its argument defaults to the value (`int $limit = 25`), which laravel-data takes for an absent
  key, so the property holds it, as the other modes' getters answer it; `toArray()` writes it.
- a `required` property with a `default` demanded the key (`present`). The default wins, as in runtime,
  Symfony and Laravel mode: `sometimes`, and the default when absent. The generation warning now names
  yii3 alone as requiring it.

Docs:

- README.md said Laravel mode rejects a property name with `.`; it escapes the dot and rejects only `*`.
  laravel-data, which rejects both, says so under its divergences with the error and the two ways out,
  and the support matrix has the row.

## 2.15.93 — 2026-10-26

- laravel-data allOf base is morph base
- laravel-data path params from route
- laravel-data optional arguments default

laravel-data mode:

- the allOf pattern — a base with a discriminator whose variants `allOf` it — made the base a plain
  class its variants did not extend, so a property or list typed with it lost every field a variant
  adds. The base is the abstract `PropertyMorphableData` base, as for a `oneOf`, and the variants extend
  it. An enum-typed discriminator is that enum on the base, and `morph()` reads its value.
- a path parameter carries `#[FromRouteParameter]`: `Data::from($request)` reads only the query and the
  body, so a required path parameter failed `present` on every request.
- an optional argument defaults to `new Optional()` (an untyped one to `null`): building a DTO in code
  was an ArgumentCountError for every optional field left out.
- README.laravel-data.md: header and cookie parameters, property names with a dot, and the mapping from
  Laravel mode's getters to the properties.

## 2.15.92 — 2026-10-26

- Laravel DTOs are JsonSerializable
- Laravel recipes for surrounding layers

Laravel mode:

- every DTO implements `JsonSerializable`: `json_encode()` and `response()->json()` write `toArray()`,
  an object with nothing to write as `{}`. Handed over whole, a DTO came out `{}` — its properties are
  private. A discriminated union's interface extends it.
- README.laravel.md: recipes for what the application builds around the DTOs — a variant body
  without a discriminator, a list body, one FormRequest per operation, a `Responsable` response,
  `null` versus not sent, copying a date, permissions before validation.

## 2.15.91 — 2026-10-26

- Laravel schema errors keyed by field
- Laravel enum list items take strings
- Laravel inline discriminator union hydrates

Laravel mode:

- an error the schema check raises inside a value — a key missing in a discriminated variant, an item
  of a list — was keyed by the top-level property, with the package's sentence. It is keyed by the
  field it names (`shape.radius`, `levels.0`), and a missing key, a wrong type or a value outside an
  enum is reported as the matching Laravel rule, so it reads like the rest of the error bag.
- the items of a list of enums get `Rule::enum()` on `field.*`, as a scalar enum property does: a
  query `?levels[]=2` against an int-backed enum was refused, the item being a string. In a JSON body a
  string for an int-backed enum — item or property — is refused, as for a plain integer.
- a discriminated `oneOf` of `$ref`s written on the property itself reached the constructor as an array —
  a TypeError, a 500 for every valid payload. It is built as the variant its discriminator names, and
  checked against that variant only, where a payload was told it lacked the fields of every variant.

## 2.15.90 — 2026-10-26

- Laravel union interface publishes variants
- Laravel required default takes the default
- warning for required with default

Laravel mode:

- a discriminated union's interface now carries `DISCRIMINATOR_PROPERTY` and `VARIANTS` (value =>
  class), so one variant — an item of a batch — can be validated on its own with its own `rules()`,
  `withValidator()` and `fromValidated()`.
- a `required` property with a `default` refused a payload without the key (`present`), where runtime
  and Symfony mode take the default. Laravel mode takes it too: `sometimes`, and the default when
  absent.

All modes:

- a `required` property that also declares a `default` is reported: the two contradict each other, and
  laravel-data and yii3 still require the key.

## 2.15.89 — 2026-10-25

- Laravel enum rules import their class
- Laravel map values written as arrays
- Laravel hand-built defaults are written

Laravel mode:

- a nested or inlined rule named an enum of another namespace — a shared file's — by its short name,
  which resolved into the class's own namespace: "class not found", a 500 on the first `rules()`
  call, request and response alike. `Rule::enum()` now names the enum in full and the file imports it.
  A class of the file's own namespace is written by its short name, never imported.
- a map whose values are a union of classes wrote each DTO value as `{}`: `toJsonObjects()` walked
  arrays only. A DTO value is written as its `toArray()`, an enum as its value.
- a hand-built instance left out an optional property with a schema default whenever the argument
  equalled that default — `urgent: false` disappeared from the response. The value is known either
  way, so it is written; `fromValidated()` keeps the payload's exact presence.

## 2.15.88 — 2026-10-25

- Laravel create() omits unset nullables
- Laravel accepts [] as empty object
- Laravel int enum from string
- Laravel union containers keep items, keys
- Laravel one message for scalar list

Laravel mode:

- a nullable optional field could not be left out of a response: the constructor cannot tell an
  omitted argument from an explicit `null`, so it writes every such key. `create()` takes the same
  arguments and treats `null` there as "not given", so its key stays out — as in Symfony mode.
- an empty JSON array sent for a `type: object` property was refused ("expects object, got array").
  `[]` is how PHP encodes an empty array, so it is what PHP clients send for `{}`, and runtime and
  Symfony mode accept it. A non-empty list is still refused. laravel-data likewise.
- an int-backed enum read from a query, path or header value (`?level=1`) passed `Rule::enum` and then
  failed `from()` on the string under strict types — a 500. It is read as an integer first, list items
  too.
- a list whose items are a union of classes wrote each DTO item as `{}`, and a union of a list and a
  map lost the map's keys to `array_values()`. Both are written as the value is: a DTO as its array, a
  keyed array as an object.
- a scalar sent for a list got two messages ("must be an array", "must be a list"); `list` alone
  checks both and reports once.

## 2.15.87 — 2026-10-25

- Laravel external refs resolve per file

Laravel and laravel-data mode:

- 2.15.86 spelled out `$ref` union branches and allOf variants for the schema checks by inlining
  their definitions, and resolved every reference in them against the root document. A schema in
  another directory names its neighbours relative to ITS file, so `'colours.json#/…'` landed on a
  different file of the same name beside the root one, and generation stopped with "Referenced
  schema not found". Both are now resolved by class, against the file that declares them.
- an object `$ref` branch of a union is checked with its class's properties and `required`.

## 2.15.86 — 2026-10-25

- Laravel allOf discriminator becomes interface
- Laravel FormRequest for variant bodies
- Laravel checks enum union branches

Laravel mode:

- an object base with a `discriminator` whose variants `allOf` it was generated as a plain class the
  variants knew nothing of: a property typed with it could not hold a variant, and a body bound to it
  lost every field a variant adds. The base is now an interface with the getters of its own
  properties, the variants implement it, and a property typed with it holds the variant the
  discriminator names, with that variant's fields checked.
- a request body that is one of several variants — the allOf base above, or a discriminated
  `oneOf`/`anyOf` — had no FormRequest. It now gets one that takes the rules, the schema checks and the
  DTO from the variant the discriminator names; an unknown or missing value is refused at the
  discriminator.
- a union with a `$ref` branch (`oneOf: [$ref Palette, string, integer]`) dropped the whole union from
  the schema checks, so any value passed and `1.5` reached the constructor as a TypeError. The branch
  is now spelled out, and a member of an enum branch is built as the case and written back as its
  value.

Laravel-data mode:

- the same `$ref` union branch is spelled out for the schema checks.

## 2.15.85 — 2026-10-25

- Laravel blank-string attribute name

Laravel and laravel-data mode:

- A blank string is checked by a validator of its own, which was handed the raw key, so `""` read
  "The startDate field must match the format Y-m-d." where `"tomorrow"` read "The start date
  field …". It now gets the outer validator's displayable name — snake-cased into words, or the custom
  attribute or `validation.attributes` line the application set.

## 2.15.84 — 2026-10-25

- Laravel toArray keys in schema order

Laravel mode:

- `toArray()` wrote the keys in constructor order — every required property first, then the optional
  ones — so a schema declaring `success, message, payload` came out as `{success, payload, message}`.
  Runtime and Symfony mode keep the schema's order, and a response compared with `assertSame` against
  either failed. The keys now follow the schema; the constructor keeps required parameters first, as PHP
  needs.

## 2.15.83 — 2026-10-25

- Laravel external enum items checked
- Laravel scalar container items cast
- Laravel nullable optionals always written

Laravel mode:

- a list or map whose items `$ref` an enum in ANOTHER file had no member check: no `field.*` rule, and
  the interpreter got no members, as it does for a local `$ref`. `["bad"]` passed validation and
  `fromValidated()` died on `Enum::from()` — a 500. The interpreter now takes the members from the
  generated enum: `designations[0] must be one of: "Founder", "Co-Founder".`, the same sentence a local
  enum and every other mode give.
- a list or map of one scalar type was handed to the constructor as validated: `?ids[]=3` reached a
  property documented `array<int>` as `["3"]`. Each item is now cast the way a scalar property is —
  `toIntValue()`, `toFloatValue()`, `toBoolValue()` — map keys kept.
- an optional property the schema lets be null was left out of `toArray()` when a builder passed
  `null`, since the constructor cannot tell that from no argument; a response silently lost the key that
  runtime and Symfony mode write. It is now always written, `null` included, as in Symfony mode since
  2.15.66. A non-nullable optional property is still written only when provided.
- README.laravel.md lists a top-level array request body as something the mode leaves to the framework:
  its item gets a DTO, the list gets no FormRequest.

## 2.15.82 — 2026-10-25

- Laravel optional defaults kept

Laravel mode:

- an optional property with a schema `default` lost it: `fromValidated()` handed the constructor `null`
  for an absent key, so `getType()` answered `null` for a query parameter the document defaults to
  `all_vendors`. An absent key is now that default; a `null` is handed over only where the schema
  allows one.
- such a property was typed `?Kind $kind = Kind::All`, inviting a `null` the schema refuses. It is
  `Kind $kind = Kind::All` now, as in Symfony mode since 2.15.66, and `toArray()` writes `->value`
  rather than `?->value`. A `readOnly` property with a default gets the default instead of `null`.
- a REQUIRED property with a default stays required, as in Symfony mode; README.laravel.md says so.

## 2.15.81 — 2026-10-25

- Laravel JSON scalars strict
- Laravel docblock without FormRequest

Laravel mode:

- a JSON body sending `"5"` for `type: integer`, `"1.5"` for `number`, or `0`, `1`, `"0"`, `"1"` for
  `boolean` was accepted: Laravel's own `integer`, `numeric` and `boolean` rules let those through, and
  every other strict mode refuses them. `withValidator()` now checks those paths against the raw body
  it already reads for `type: object`, and adds Laravel's own failure — `The score field must be an
  integer.` — once, only where no rule has already failed. `42.0` stays a valid integer, as JSON Schema
  says; a form body and a parameters DTO, which have no JSON types, stay lenient. The `:strict` rule
  variants are not used: they need Laravel 12.22, above this mode's floor, and `integer:strict` refuses
  `42.0`. `assertRawObjectShapes()` is now `assertRawJsonShapes()` and decodes the body once for both.
- with `--no-laravel-form-request` the DTO docblock showed a `FormRequest` example for a class that is
  not generated. It now shows the validator wiring instead.
- README.laravel.md lists the two FormRequests an operation with parameters and a body gets, and the
  `QueryParams` name that also carries path parameters, as a known limitation.

## 2.15.80 — 2026-10-25

- Qualified names become imports
- Laravel blank-string rule undeprecated

Every mode:

- a class or global constant written fully qualified in the emitted code is imported instead:
  `\LogicException`, `\OverflowException`, `\FILTER_VALIDATE_INT` and the rest become `use LogicException;`,
  `use const FILTER_VALIDATE_INT;`. A Laravel DTO imported `Illuminate\Validation\Validator` and still
  wrote `\Illuminate\Validation\Validator` three times below it. A short name the file already uses for
  something else — a schema called `Validator`, say — is imported under an alias
  (`use Illuminate\Validation\Validator as ValidationValidator;`), so a same-namespace class keeps its
  meaning. Generated code only changes its spelling; what it does is the same.

Laravel and laravel-data modes:

- the blank-string rule implemented `Illuminate\Contracts\Validation\ImplicitRule`, deprecated in favour
  of `ValidationRule`. It is now a `ValidationRule` with `$implicit = true`, which Laravel 11.1+ — this
  mode's floor — runs for a blank string the same way. Same verdicts, same messages.

## 2.15.79 — 2026-10-25

- Laravel dotted property names
- Laravel FormRequest opt-out

Laravel mode:

- a property name containing `.` failed the whole run with `Laravel validation cannot safely represent
  property name`. It is one literal key on the wire — a form field name, say — and now the rule key
  escapes it (`'invoice\.note'`), which Laravel reads as a literal dot: `{"invoice.note": "x"}`
  validates, `{"invoice": {"note": "x"}}` does not stand in for it, and `fromValidated()` reads the
  key as sent. A name containing `*` is still refused — Laravel has no escape for its wildcard — and
  laravel-data mode refuses both, as before.
- `withValidator()` read the payload through `getData()`, where Laravel keeps every `.` and `*` of a
  KEY as a placeholder. The interpreter now reads it with the placeholders undone: a map key `a.b`
  failed `propertyNames: {pattern: '^[a-z.]+$'}`, and `additionalProperties: false` named the key
  with the placeholder in it.
- `--no-laravel-form-request` writes the DTOs without their `<Dto>FormRequest`, for a project with
  `illuminate/validation` but no `laravel/framework`, where `FormRequest` does not exist.
  README.laravel.md shows the validator wiring that replaces it. Ignored with a warning in other modes.

## 2.15.78 — 2026-10-17

- Symfony format errors worded alike
- Symfony nested container DTOs cascade

Symfony mode:

- `format: uuid`, `email`, `idn-email`, `hostname`, `ipv4` and `ipv6` on a property are checked by the
  callback, as on a list item since 2.15.75: `field "code" must match format uuid.` where the property
  said `This is not a valid UUID.` and its list item the callback's sentence. What passes and what fails
  is the same. A branch of `anyOf` keeps `Assert\Uuid` and the rest inside its `Assert\AtLeastOneOf`,
  which the callback has no part in. `format: url` keeps `Assert\Url`.
- a DTO inside a container inside a container — `array<string, Tag>`, `array<array<Tag>>`, a map of
  lists — got no `#[Assert\Valid]`: the type was read one level deep. The DTO's own callback never ran,
  and the parent's callback leaves a DTO with a callback to the cascade, so a constraint only that
  callback checks went unchecked.

## 2.15.77 — 2026-10-17

- Symfony path params DTO option

Symfony mode:

- `--symfony-path-params` also writes `<Operation>PathParams`, a DTO of the operation's `in: path`
  parameters with the constraints a body property gets — `format`, `enum`, bounds, `pattern`. Symfony
  has no attribute that binds route parameters to an object and the generator writes DTOs only, so
  README.symfony.md shows a value resolver, `#[MapPathParams]`, to copy; a test runs it from the README.
  Without the option nothing changes: no such class is written. With it, an inline path `enum` is the
  DTO's own class, under the name it had before.
- a `simple` list in the path is split on commas, as a query list is.

## 2.15.76 — 2026-10-17

- Symfony query list binds by style

Symfony mode:

- a query list binds in the form its `style` and `explode` give it, not only PHP's
  `?ids[]=1&ids[]=22`: `?ids=1,22` for `explode: false`, `?ids=1%2022` and `?ids=1|22` for
  `spaceDelimited` and `pipeDelimited`, and `?ids=1` as a list of one for the default `explode: true`.
  Before, each came back 400. The serializer reads a setter by the property's type and refuses the
  string before the setter runs, so a query list of scalars or enum cases is now a constructor
  argument of `array|string`, optional ones with a `null` default, and the DTO splits the string.
  `isXxxProvided()`, the setters and `create()` are unchanged. A repeated key (`?ids=1&ids=22`) is
  still lost: PHP keeps the last one before Symfony runs.
- an enum item that names no case is now one violation at its index — `field "tints"[1] must be one
  of: …`, or `This value should be of type Tier.` for an int-backed enum — where the bracket form
  was refused by the serializer before validation ran.

## 2.15.75 — 2026-10-16

- Symfony wrong-type item reported once

Symfony mode:

- an item of the wrong type in a list with a bound — `?ids[]=x` against `items: {type: integer,
  minimum: 1}` — came back twice at `ids[0]`: `field "ids"[0] must be of type integer.` from the
  callback and `This value should be a valid number.` from the `Assert\Range` inside `Assert\All`.
  The callback already owned a scalar item's `type` (it reads `42.0` as an integer, `Assert\Type`
  does not), and now owns every other keyword of the item too; it checks a bound only on a value of
  the bound's type. The same for a scalar map value.
- a bound broken by an item of the right type is now worded by the callback: `field "ids"[0] must be
  greater than or equal to 1.` instead of `This value should be 1 or more.`, at the same path. A
  `format` on the item moves the same way: a list of `format: uuid` is checked by the callback, not
  by `Assert\Uuid`. An enum, date or DTO item keeps its `#[Assert\All([new Assert\Type(X::class)])]`.

## 2.15.74 — 2026-10-12

- Symfony number and string output documented
- Symfony and yii3 item errors keep index
- Symfony query list forms documented

Symfony and yii3 modes:

- a message the class-level callback raised about a list item, `field "ids"[0] must be of type
  integer.`, was pinned to the list, `ids`, while Symfony's own constraints pin an item to `ids[0]`.
  The path now keeps the index — `ids[0]`, `f[0].a` — and yii3 gets it as the keys `ids`, 0, the
  value path `Each` writes.

Symfony mode, documentation only:

- a whole `type: number` serializes as `30000.0` — the serializer's encoder default, not something a
  DTO can change — and the README shows the option that matches runtime mode.
- the DTOs have no `__toString()`, `toJson()` or `jsonSerialize()`; the README names the implicit
  use that breaks, `array_unique()` over DTOs.
- a list in the query binds from the bracket form `?ids[]=1` only. `explode: false`
  (`?ids=1,22`), the delimited styles and repeated keys (`?ids=1&ids=22`, the OpenAPI default) are
  refused by Symfony before the DTO is reached; the README lists each form with its result.

## 2.15.73 — 2026-10-12

- Symfony shared class independent of document

Symfony mode:

- a class from a `$ref`ed component file is written to one shared place by every document that refers
  to it, yet it carried the payload view an enclosing callback reads only when THAT document had such
  a callback. The last document generated decided for all of them, so a nested check in another one
  was skipped silently. A class from another file now always carries the method.

## 2.15.72 — 2026-10-12

- Symfony payload error recipe documented
- 3.0 null branch accepts null

All modes but runtime:

- a union whose null branch is spelled the 3.0 way, `oneOf: [{$ref: X}, {nullable: true}]`, typed the
  property `?X` but refused its `null`: the branch extracted to the bare permission, which the
  interpreter drops as asserting nothing, so `null` matched no branch — "does not match any oneOf
  branch". The branch is now read as `{type: null}`, the way the `nullable` beside a union already was.

Symfony mode, documentation:

- a discriminator value outside the mapping, or none at all, at the top of a `#[MapRequestPayload]`
  body is thrown by the serializer as `NotNormalizableValueException`, which the resolver does not
  catch — a 500. A missing required nullable field reads `of type unknown`, a missing enum or object
  one names its class. Neither can be fixed from a DTO; the README now has a `kernel.exception`
  listener that turns all three into a field-level error.

## 2.15.71 — 2026-10-09

- Symfony allOf discriminator becomes interface
- Symfony refuses missing required nullable
- Symfony refuses null where schema forbids
- warning for required without property

Symfony mode:

- an object base with a `discriminator` whose variants `allOf` it was generated as a plain class the
  variants knew nothing of, so a property typed with the base could not hold a variant and a request
  body could not be bound in one go. The base is now an interface with `#[DiscriminatorMap]` and the
  getters of its own properties; the variants implement it. `#[MapRequestPayload]` on the base picks
  the variant, which replaces a hand-written mapper.
- a required property that may be null took a typed nullable constructor parameter, and the
  serializer passes null for a missing one — `{}` came in as `{"score": null}`. The parameter is now
  untyped (the docblock keeps the type), and the missing key is reported at its path.
- an optional property the schema does not let be null had a nullable setter, so `{"limit": null}` and
  `?limit=` passed as "not given". The setter now takes null only where the schema allows it, and the
  serializer refuses the rest at the field.

All modes:

- a `required` name a closed object declares no property for is reported: the class is generated
  without it, so the requirement was enforced nowhere.

## 2.15.70 — 2026-10-09

- Symfony query lists read as numbers

Symfony mode:

- `#[MapQueryString]` casts a single query value to the declared type but leaves the items of a list
  as strings, so `?ids[]=1` failed the DTO's own `integer` check. The query DTO now reads an
  `integer`, `number` or `boolean` list itself, in its constructor and setter, with `filter_var`; an
  item that does not read as the type stays a string and is refused at its index. The
  `#[MapQueryParameter]` workaround from 2.15.69 is no longer needed.

## 2.15.69 — 2026-10-09

- Symfony create() fills required defaults
- Symfony numeric query lists documented

Symfony mode:

- a required property's schema `default` was dropped, so code building a response repeated it at
  every call. It is now the default of that parameter in `create()`, which is emitted for such a
  class even with no optional property. The constructor keeps no default: it is what the serializer
  calls, and a request that omits the field is still refused.
- `#[MapQueryString]` does not cast the items of a query list, so `?ids[]=1` stays a string. The
  README shows the framework's own answer, `#[MapQueryParameter(filter: \FILTER_VALIDATE_INT)]` on a
  separate argument.

## 2.15.68 — 2026-10-09

- Symfony date getters return DateTimeImmutable
- Symfony create() builds a DTO in one expression
- Symfony route enums generated again
- Symfony unused Assert import dropped

Symfony mode:

- `getX()` of a `format: date` / `date-time` property returned the formatted string, and the object
  sat behind `getXAsDateTime()`. The getter now returns the `DateTimeImmutable` (or the array of them),
  and `getXAsDateTime()` is gone. The wire is unchanged: the property hands the serializer the DTO's
  own `formatOpenApiDate()` / `formatOpenApiDateTime()` through Symfony's `#[Context]` callback, so a
  date stays a date and a date-time keeps its sub-second precision, item by item in a container.
- a DTO with optional properties gets a static `create()`: required properties as in the constructor,
  optional ones by name, null meaning "not set". Building a response is one expression again instead
  of `new` plus a setter per field; an explicit null still goes through the setter.
- since 2.15.66 the query DTO holds `in: query` only, and an inline `enum` on a path, header or cookie
  parameter lost its class with it. It is generated again as `…PathParams<Name>` (`…HeaderParams…`,
  `…CookieParams…`), for a route argument Symfony resolves and checks itself.
- since the dead `NotNull` and the empty callback went, many classes imported
  `Symfony\Component\Validator\Constraints as Assert` without using it, which fails
  `no_unused_imports` in the consumer. The import now comes with the first `Assert` attribute.

Symfony getters and the hand-built DTOs that read them change. Regenerate DTOs.

## 2.15.67 — 2026-10-09

- Symfony skips callback with nothing to check

A Symfony DTO whose pruned schema held only `nullable`, untyped `items` or properties of the same kind
still carried `OPENAPI_VALIDATION_CONSTRAINTS`, a `#[Assert\Callback]` and some two hundred lines of
interpreter that could never report anything. Such a class is now plain properties and accessors. A
class another DTO's callback reads (`uniqueItems` over its items, for one) keeps the compact payload
method it needs.

## 2.15.66 — 2026-10-08

- Symfony keys follow schema order
- Symfony leaves never-set properties out
- Symfony query DTO binds via MapQueryString
- Mode clash in a shared directory warned

Symfony mode, measured against the stock serializer and argument resolvers with nothing registered:

- keys came out with every optional property first. Once a class carries an `#[Ignore]` the serializer
  writes properties in declaration order, and required ones were promoted constructor parameters,
  declared after the rest. Every property is now declared in the class body in schema order; the
  constructor assigns the required ones.
- an optional property never set was written as `null`. Each property now carries Symfony's own
  `#[Context]`: a null the schema does not allow can only mean "never set" and is skipped; a null the
  schema allows is kept, also under a parent or a caller that skips nulls. An optional AND nullable
  property never set is still written as `null`.
- an optional property with a `default` was `?T`, inviting a null the schema refuses. It is `T` now.
- `…QueryParams` mixed path and query parameters, so `#[MapQueryString]` failed every request on the
  missing path value. It now holds `in: query` only; an operation without query parameters gets no class.
- `#[Assert\NotNull]` on a non-nullable PHP type never fired and is gone.
- `--dto-generator-directory` copied the runtime services, which these DTOs never use. It is ignored
  with a warning.

Every mode: generating into a directory that holds DTOs of another mode — schemas shared through
`--ref` — now warns. The specs sharing it must be generated in one mode.

Symfony output changes shape (constructor parameters are no longer promoted). Regenerate DTOs.

## 2.15.65 — 2026-10-08

- Container declarations name what is held
- Laravel builds DTOs two containers deep
- Yii3 optional getters declare null

A container's docblock named a type the object did not hold, so code written against it passed PHPStan
and failed at runtime. Validation was right in every case.

- yii3 builds objects only for the items of a list of DTOs (`#[Collection]`). A list of enums now
  declares the backing type (`array<string>`), and a DTO in a map or two containers deep declares the
  array it is (`array<string, array<string, mixed>>`), instead of `array<Kind>` / `array<string, Tag>`.
- laravel declared `array<array<Tag>>` and held plain arrays. `fromValidated()` now builds the DTOs at
  that depth (lists and maps of lists or maps), and `toArray()` writes them back — as runtime and Symfony
  mode already did.
- runtime keeps the decoded `stdClass` for an object three containers deep and declared an array there;
  it now declares `mixed`. Nothing is cast differently.
- yii3's optional container getters and properties declared `array<…>` beside a native `?array`; the
  docblock now carries the `?` too.

Docblocks change in yii3 and runtime, and laravel's generated hydration changes. Regenerate DTOs.

## 2.15.64 — 2026-10-07

- Laravel keeps list order and empty items
- Laravel rejects non-object DTO items
- Laravel accepts millisecond date-times
- Map components are validated as items

Laravel's `validated()` rebuilds a container that has rules below it out of the leaves those rules
reach. A list with an empty item between non-empty ones came back reordered (`[[1],[],[2]]` as
`[[],[1],[2]]`), and an item no leaf rule reached (`{}`) was dropped, silently. The DTO's
`withValidator()` now sets `excludeUnvalidatedArrayKeys = false`, so the container is kept as sent
(`fromValidated()` still reads only declared properties). `withValidator()` is therefore generated for
every Laravel DTO and the FormRequest always forwards it; wire it up if you call `rules()` yourself.

An item of a list or map of DTOs had no rule of its own, so `["x"]` or `[null]` hydrated to `[]` without
an error. It now gets `array` (`nullable, array` when items may be null).

`date_format` with `.u` formats back to six digits, so `2026-03-10T12:00:00.123Z` — what JavaScript's
`toISOString()` writes — was refused by laravel and laravel-data. `.v` (three digits) is now accepted
too; one, two, four or five fraction digits still are not.

A `$ref` to a MAP component (`additionalProperties` / `patternProperties`, no `properties`) used as a list
item had its values checked in no mode; as a property, yii3 did not check them. Its constraints are now
inlined as an array alias's are.

Still open, pinned in the parity suite: yii3's collection hydration drops a non-object item of a DTO list
before validation. Regenerate DTOs.

## 2.15.63 — 2026-10-07

- Components that only name another are that schema
- Nullable enum list items accept null

A component that is nothing but a reference — `X: {$ref: Y}`, alone or with annotations such as
`description` — was materialized as an EMPTY class, and every property referencing it was typed with
that class. A scalar or enum alias refused every valid value in four modes while Symfony accepted
anything; an object alias validated nothing; Yii3 crashed calling a method the empty class lacked.
Every reference to such a component now goes to what it names, chains included, and it gets no class.
A `nullable: true` on the alias is carried onto each reference. `X: {allOf: [{$ref: Y}]}` is treated
the same when Y is a scalar, an enum or an array alias (in runtime mode that spelling stopped the
generation with "Class … not found"); around an object it stays inheritance, as before.

The documented 3.0 deviation — `nullable: true` admits null beside an `enum` that does not list it —
now holds below the property too, so a list item `{$ref: Kind, nullable: true}` or
`anyOf: [{$ref: Kind}, {type: "null"}]` accepts a null item. The 3.1 `type: [x, "null"]` stays strict.

Breaking for code that referenced an alias class by name: that class is no longer generated, and
properties are typed with the class it named. Symfony still cannot denormalize a null item of an enum
list (pinned as an open defect, like the null date item). Regenerate DTOs.

## 2.15.62 — 2026-10-07

- Numeric formats no longer crash Laravel
- Yii3 generates multi-type properties
- Optional nullable unions accept null
- Laravel hydrates nullable date and DTO items
- Runtime accepts null in free-form maps

Laravel and laravel-data called the string-format checker for any `format`, but emitted it only when a
string format was present, so `format: int64` (or `int32`, `float`, …) alone turned a wrong-typed
value such as `"abc"` into "Call to undefined method …isValidOpenApiStringFormat()", a 500 instead of
a 422. The call is now emitted only together with the checker.

Yii3 generation stopped with a `TypeError` on a property whose `type` lists two or more named types,
e.g. `type: [string, integer]`.

An optional property spelled `anyOf`/`oneOf: [{$ref: X}, {type: "null"}]` is typed `?X` but refused an
explicit `null` in runtime mode: the null branch never reached the constraints. It now marks the
property nullable, as `type: [x, "null"]` does.

Laravel's `fromValidated()` built nullable items with closures typed `string $item` / `array $item`,
so a valid `[null, "2026-01-02"]` for `items: {type: [string, "null"], format: date}` (and the same
for enum and DTO items) was a `TypeError` after validation passed.

Runtime mode refused `null` as a value of `additionalProperties: {}` with "expects mixed, got null".

Still open, pinned as declared divergences in the parity suite: Symfony cannot denormalize a null item
of a nullable date list, laravel-data cannot hold a null item in a `DataCollectionOf` list, and Yii3
does not check items of a nullable DTO list. Regenerate DTOs.

## 2.15.61 — 2026-10-06

- Itemless nested lists accept JSON arrays

A list with no `items` below the first container — `items: {type: array}`, or a map value
`additionalProperties: {type: array}` — was declared `array<array>` / `array<string, array>`. In item
position a bare `array` is the map form to `DtoDeserializer`, so runtime mode refused every valid
payload with "expects object, got array" (`[[1]]`, `[[null]]`, `{"k":[1]}`), while the other four modes
accepted them. The declaration is now `array<mixed>`. Runtime mode only; regenerate DTOs.

## 2.15.60 — 2026-10-06

- Nested nullable values keep `?`
- Inline map of nullable lists typed
- Yii3 crossed or negative bounds no longer throw

A null allowed two or more containers deep lost its `?` in 2.15.59: `items: {type: array, items:
{type: [string, "null"]}}` was declared `array<array<string>>` while `[[null]]` is valid. It is now
`array<array<?string>>`, for both null spellings. A map whose values are written inline as
`type: [array, "null"]` was declared `array<string, mixed>`; it is now `array<string, ?array<…>>`,
as the `$ref` spelling already was. Validation was correct in both cases; the declarations were not.

Yii3 mode emitted `Count`/`Length` for `minItems` above `maxItems`, or for a negative bound, which
yiisoft rejects with an exception while validating. Such a pair now gets no rule and is checked by
the schema interpreter, so the payload gets a violation instead of an exception. Regenerate DTOs.

## 2.15.59 — 2026-10-06

- Nullable 3.1 array aliases typed as lists
- Aliases of array aliases typed as lists
- Lists of nullable lists no longer fatal
- Yii3 equal bounds use `exactly`

A component spelled `type: [array, "null"]`, or a component that only `$ref`s an array component,
was materialized as an empty class and every property referencing it was typed with that class.
Valid payloads were refused in four modes, while Symfony accepted invalid ones. Both spellings are
now array aliases: no class, the list type, the alias's nullability and its validation, as a property,
list item or map value. Runtime mode now keeps the `?` of a nullable nested container value, so a map
of nullable lists accepts its nulls.

`items: {type: [array, "null"]}` was typed `array<?mixed>`, and runtime mode emitted a `?mixed`
parameter, which is a PHP fatal error. It is now `array<?array<…>>`.

Yii3 mode emitted `Count(min: N, max: N)` / `Length(min: N, max: N)` for equal bounds, which yiisoft
rejects with "Use $exactly instead." while validating, so every payload was refused. Equal bounds
now emit `exactly: N`. Regression tests also pin array aliases as a union branch, an `allOf` item,
beside a sibling keyword, with `uniqueItems` and as map values. Regenerate DTOs.

## 2.15.58 — 2026-10-06

- Referenced array aliases keep their validation
- `allOf` around an array alias keeps its nullability

A property, list item or map value that `$ref`s a `type: array` component was typed as the aliased list,
but its constraints were read from the bare reference, which carries none. Laravel and laravel-data
emitted no `array`/`list` or item rules, so a string passed validation and hydration failed with a
`TypeError` (HTTP 500); Symfony, runtime and Yii3 lost item and bound checks. The alias is now inlined
for validation in every mode, while types and class names are unchanged. `allOf: [{$ref: Alias}]`
is typed like the plain reference, including a nullable alias. Regenerate DTOs.

## 2.15.57 — 2026-10-05

- Inline and nested object unions report missing discriminators
- Empty Laravel union lists and maps hydrate without errors

Generation-time warnings now cover inline and nested `oneOf` / `anyOf` object branches as well as
referenced members, in every mode. Laravel hydration reports the missing discriminator explicitly
instead of calling an interface's nonexistent `fromValidated()` factory. Object-union hydration still
requires a discriminator; this release does not add structural branch selection.

Laravel now attempts member hydration only for actual list or map entries, so empty containers succeed.
Regression tests cover inline and nested unions, direct values, lists, maps and nullable nulls.
Regenerate DTOs.

## 2.15.56 — 2026-10-05

- Nested Laravel union members keep their validation constraints
- Explain Laravel empty-string conversion before FormRequest validation

Laravel and laravel-data parents now validate the full branches of a referenced `oneOf` or `anyOf`,
including formats, patterns, enum values, required keys and closed objects. Previously a union's
interface had no properties to fold, so invalid nested values could pass validation. Regression tests
cover a union held as an object, list item and map value. Regenerate DTOs.

README.laravel highlights `ConvertEmptyStringsToNull` and shows how to preserve empty strings on API
routes. This is a documentation change; middleware configuration is left to the application.

## 2.15.55 — 2026-10-05

- Hand-built Laravel DTO keeps its fields
- FormRequest reads path, header, cookie parameters
- Laravel scalar strings hydrate, not 500
- Object-level Laravel errors get a key

Laravel and laravel-data modes:

- a DTO built with the constructor writes every optional field it was given in `toArray()`; it wrote none
  before. An argument equal to its default (an explicit `null`) needs `withProvided('name')`;
- the generated FormRequest adds `in: path` (as written in the URL, before route model binding),
  `in: header` and `in: cookie` parameters to its validation data — their `present` rule failed on every
  request before;
- a value Laravel's `integer`, `numeric` or `boolean` rule accepts as a string (`?page=5`, or `"5"` in a
  body) is hydrated into the declared type instead of throwing a `TypeError`. The body leniency is
  Laravel's own and now listed in the support matrix;
- an error about the object itself is keyed by the property it names, or `payload`, and reads
  `payload …` — it was keyed `""` and started with a space.

`ConvertEmptyStringsToNull` and its effect on `minLength` messages are explained in README.laravel.
Regenerate DTOs.

## 2.15.54 — 2026-10-02

- Refuse publishing unparsable PHP
- Warn on PCRE-only regex escapes
- Raise floors to Laravel 11.1, serializer 7.4.6
- CI installs the lowest dependencies

Every generated PHP file is parsed before anything is written; a broken one stops generation with the
file named and the previous output intact. A `pattern` escape ECMA-262 does not define (`\h`, `\R`,
`\N`, …) keeps its PCRE meaning and now produces a warning.

The declared floors were never installed until now, and two were wrong: Laravel's `list` rule arrived in
11.1, not 11.0, and Symfony's serializer and property-info hydrate dates correctly from 7.4.6. The
dependency constraints and the mode guides say so, and a CI job installs exactly those floors.

## 2.15.53 — 2026-10-02

- Keep ECMA vertical tab in regex

`\v` in a schema `pattern` is the vertical tab (U+000B) in ECMA-262, while PCRE reads it as a class of
vertical whitespace — `\n` and `\r` included — so `^\v$` matched a line break. It is translated to
the one character now, in the runtime validator and the generated interpreter. Regenerate DTOs.

## 2.15.52 — 2026-10-01

- Allow Symfony 8 components
- Allow Laravel 13 in development
- CI runs on Symfony 8

`symfony/console`, `http-foundation`, `mime` and `yaml` accept `^7.4 || ^8.0`, so an application on
Symfony 8 can install the package; Symfony 8 itself needs PHP 8.4.1+. The package's own code needed no
change; the suite passes on both majors, and a CI job now resolves Symfony 8 to keep it that way.

## 2.15.51 — 2026-10-01

- Normalized inline object no longer collides

An inline object holding a `$ref` to a `nullable` component (2.15.50) or to the null schema (2.15.49)
was registered once normalized and once raw, and generation stopped with `DTO schema name collision`.
Every registration is normalized the same way now.

## 2.15.50 — 2026-10-01

- Accept null in untyped Symfony properties
- Check enum items in every mode
- Type nullable reference unions in containers
- Decode percent-encoded reference pointers
- Read reserved parameters under form names
- Follow symlinks before parent segments
- Run CI on Node 24 actions
- Accept null for 3.0 nullable enums

In 3.0 `nullable: true` admits `null` again beside an `enum` or `const` that does not list it — inline,
as 2.15.48 did, and now through a `$ref` to such a component too. This deviates from the letter of
OpenAPI 3.0.3 on purpose; see README.validation. 3.1 `type: [x, "null"]` stays strict.

Laravel and laravel-data now refuse an invalid enum ITEM in validation (422) instead of at hydration;
yii3 refuses it at all. Regenerate DTOs. yii3 still casts `null` to a declared `string` (or a union with
one) before validation — see the support matrix.

## 2.15.49 — 2026-10-01

- Stage output; roll back failed publication
- Preserve symlink targets during cleanup
- Isolate mutable request bodies
- Escape generated comment terminators
- Reject incomplete depth-limited validation
- Validate Laravel blank strings
- Reject ambiguous Laravel property paths
- Normalize vendored service namespaces
- Reject ambiguous external schema names
- Detect generated class collisions
- Preserve multiline literal values
- Guard cyclic free-form objects
- Reject multiple laravel-data morph bases
- Reset schema registry between documents
- Validate nullable schema assertions
- Preserve independent allOf constraints
- Count null collection members
- Compare JSON values consistently
- Preserve independent numeric bounds
- Retain integer and fractional precision
- Enforce Symfony integer format ranges
- Preserve regex delimiters and Unicode
- Reject invalid empty formatted strings
- Support standalone null schemas
- Separate Laravel root constraint storage
- Preserve reserved query array characters
- Keep empty subschemas meaningful
- Keep ECMA ASCII regex classes
- Reject JSON arrays as DTO items
- Cast JSON content parameters strictly
- Parse simple/form object parameters
- Keep schema-less JSON objects
- Accept null in untyped schemas
- Accept nullable DTOs two containers down
- Check embedded JSON object shape
- Read applicator evaluation annotations
- Count laravel-data mapped keys once
- Audit dependencies in CI
- Treat hard-linked and case-variant files as one
- Fail closed on unfinished branch checks
- Divide integers exactly for multipleOf
- Inline referenced null schemas
- Reject dotted names in required lists
- Keep the output directory in place
- Divide fractions exactly for multipleOf
- Translate ECMA unicode regex escapes
- Leave uncompilable patterns to the interpreter
- Accept null items where allowed
- Inline external null schemas

Regenerate DTOs and update vendored services. Multiple output roots do not switch atomically; generate
into an inactive build directory.

Behaviour that changes for existing documents and callers:

- an output or `--dto-generator-directory` that is itself a symlink is refused;
- Laravel modes refuse property and parameter names containing a literal `.` or `*`, also in
  `required` and `dependentRequired`;
- a direct `copyCommonServices()` call without a namespace lowercases each path segment, as the CLI does;
- schemas with the same name in different files are an error, even when identical;
- `nullable: true` with an inline `enum` lacking `null` now rejects null;
- `const`, inline `enum`, `uniqueItems` and `number` bounds report the interpreter's message instead
  of the framework rule's;
- an empty subschema `{}` asserts what JSON Schema says: `not: {}` rejects everything, `if: {}` always
  applies `then`, a `oneOf` branch `{}` counts as a match;
- runtime: a schema-less (`{}`) property returns a JSON object as `stdClass`, no longer as an array,
  and accepts `null`; a JSON-content parameter is cast as strictly as the body (`"42"` is not an
  integer); a malformed comma-serialized object parameter is an error.

## 2.15.48 — 2026-09-06

- a closed schema is now closed at its ROOT too
- runtime no longer refuses a `patternProperties` key

**`additionalProperties: false` written at the TOP of a component was enforced by nobody in laravel or
laravel-data.** One level down it worked: nested, the keyword travels as a property's own schema and
reaches the emitted interpreter. At the root it reached nothing — this mode's interpreter literal is
keyed by PROPERTY NAME, so a keyword belonging to the object itself had nowhere to go. Runtime refused
the undeclared key; the two rule-based modes accepted it, on a document one level of nesting away from
an identical one.

The object slot beside it (`minProperties`, `dependentRequired`, `not`, a top-level conditional) now
carries the closed flag as well. The declared NAMES travel with it, because the interpreter decides what
counts as additional from the `properties` of the same schema — the flag alone would call every key
additional and refuse every payload. Their schemas are empty on purpose: the rule map already validates
each property, and repeating it is how one violation becomes two messages.

**Runtime refused a payload its own document allowed.** A schema pairing `additionalProperties: false`
with `patternProperties` has keys that are matched, not additional — JSON Schema evaluates the patterns
before deciding, and `DtoValidator` has done so all along for a nested object. The ROOT check in
`DtoDeserializer` compared body keys against the declared parameters alone, so `{"s":"a","x_ok":"b"}`
against `^x_` came back with `Unknown property "x_ok"`. A conformant request got a 422 — a false
rejection, which is the one direction where being strict is simply wrong.

Documentation, all three corrections found by re-measuring rather than re-reading:

- `README.support-matrix.md` counted fourteen divergences and listed fifteen;
- the loose `date-time` row claimed five modes and its test drove three — the other two were measured
  since, both refuse, and the test now holds all five;
- the union key-order row cited a case in which yii3 comes back EMPTY. The cell is right; the evidence
  was not. The member is now measured directly, by a test of its own;
- `README.comparison.md`: league 0.24 is recorded as accepting `42.0` for `type: integer` and refuses it
  — its type keyword is `is_int($data)`, so §6.1.1 is not implemented. Four of the five tools were
  reinstalled and re-run; the rest of the table reproduced, in three places verbatim.

## 2.15.47 — 2026-09-06

- a failed generation no longer destroys the output
- the output directory is written last

**A run that reported an error had already replaced your DTOs.** The output directory was emptied
before the first class was rendered, and files were written one by one after that. Most document
errors are caught before any of it happens — but not all of them.

An unresolvable `$ref` cannot be detected early. It is only knowable once every schema is registered,
including the ones the generator synthesises itself, and that happens *during* rendering. So the
check ran last, with the files already on disk:

```
before:      [Holder.php]          working
exit code:   1                     the command reported the error
after:       [Absent.php Holder.php]
```

`Holder.php` was no longer the working one. It now type-hinted a class the failed run never emitted,
so the next request fatalled — and the previous generation was gone. A CI job seeing the non-zero
exit would reasonably conclude the deploy had simply not happened.

The order was `empty → write → check`. It is now `render → check → empty → write`: the whole document
is rendered into memory and validated before a single byte is written, so a failed run leaves the
previous output exactly as it was. The emitted code is unchanged — the golden corpus does not move by
a byte.

This also narrows, but does not close, the moment during a successful run when a worker starting up
can look for a class that is being replaced. Regenerating in place into a directory under load has no
honest fix in the generator; `README.cli.md` now says to generate where you build.

## 2.15.46 — 2026-09-06

- a repeated `enum` member no longer breaks `from()`
- the `enum` member `class` no longer breaks the file

**Two documents emitted an enum PHP will not run.** Both passed generation, one of them even passed
`php -l`, and both failed later — which is why neither the corpus nor the crash sweeps had seen them.

**A repeated member.** `enum: [a, a, b]` emitted two cases carrying one backed value:

```php
case A = 'a';
case A_2 = 'a';   // PHP: Duplicate value in enum Kind for cases A and A_2
```

The class DECLARES fine and `cases()` even answers — PHP builds the value map lazily — so nothing fails
until a payload arrives. Then `from()` and `tryFrom()`, the two methods every generated hydration goes
through, throw an `Error`, and that property can never be deserialized. JSON Schema says the members
SHOULD be unique rather than MUST, so the document is not wrong enough to refuse: the repeat is dropped
and the first occurrence keeps its name, its `x-enum-varnames` entry and its description.

**The member `class`.** `enum: [class, other]` emitted `case CLASS = 'class';`, and that file does not
COMPILE — `class` is the one name PHP refuses for a class constant, and it refuses it
case-insensitively. It is prefixed now, the way a digit-first value already was:

```
"1st"     ->  case VALUE_1ST = '1st';
"class"   ->  case VALUE_CLASS = 'class';
```

Every other reserved word was measured and none of them needs this: `function`, `list`, `default`,
`case`, `enum`, `self`, `static`, `parent`, `true`, `false` and `null` all make legal constant names.

**Found by taking enums, `allOf`, discriminators and `$ref` as a review angle** — four feature areas no
earlier review had swept. Thirty-one edge documents across all five modes produced one clean refusal
(a `discriminator` mapping pointing at a schema the document does not declare, which is already
reported by name) and no crash; the two defects above surfaced only when the emitted enums were
actually loaded and called, which is the step a lint does not take.

## 2.15.45 — 2026-09-06

- `shortClassName()` joins the other naming helpers

**Nothing about the generated code changed**, and the golden corpus proves it in all five modes. The
tail of 2.15.44: one five-line helper was still stranded in a mode trait.

`shortClassName()` — the last segment of a class name, which is how an emitted file spells a class it
has imported — lived in `RendersSymfonyDto` and was called from five files, none of them about
Symfony. Its three siblings were already on `GenerateDtoCommand`:

```
normalizeClassName          GenerateDtoCommand
normalizePropertyName       GenerateDtoCommand
formatPhpTypeForNamespace   GenerateDtoCommand
shortClassName              Rendering/RendersSymfonyDto   <- the odd one out
```

It sits beside them now. `NamesLibraryClasses` was the other candidate and is the wrong one: its
charter is the harder question of WHETHER a short name may be used at all when the document declares a
schema of that name — `libraryClassRef()` — not what the short name is. The docblock says so, so the
two are not confused again.

## 2.15.44 — 2026-09-06

- the shared schema interpreter moves out of `RendersSymfonyDto`
- generated output is byte-identical

**Nothing about the generated code changed.** This release moves one thing and renames four; the
golden corpus is unchanged in all five modes, which is the whole proof.

`RendersSymfonyDto` was 4138 lines, and 2515 of them were not about Symfony. The schema INTERPRETER —
the walker that checks what neither Laravel's rule vocabulary nor Symfony's constraint attributes can
express (`contains`, `not`, `if`/`then`, `propertyNames`, `dependentSchemas`, `unevaluated*`, a
boolean subschema) — lives inside the class every mode emits, and FOUR of the five modes share one
copy of it: symfony, laravel, laravel-data and yii3. Only the entry point differs, and each mode
supplies its own.

It now lives in `RendersSchemaInterpreter`, and the methods stop naming a mode they do not belong to:

```
renderSymfonyValidationBlock        ->  renderInterpreterBlock
renderSymfonyValidationMethods      ->  renderInterpreterMethods
filterSymfonyValidationConstraints  ->  filterInterpreterConstraints
symfonyCallbackValueKinds           ->  interpreterValueKinds
```

```
RendersSymfonyDto.php          4138  ->  1666 lines   attributes, groups, the class shape
RendersSchemaInterpreter.php     new     2515 lines   the walker, shared by four modes
```

**Why one copy and not four**, since that is the question the old name kept raising: the walk is about
1500 emitted lines, and the parity suites exist to prove the modes agree about a schema. Sharing the
walker makes that agreement true BY CONSTRUCTION and leaves the suites to check the edges; four copies
would make it a hope. The sharing is deliberate and guarded — `RendersYii3Dto` string-replaces the
Symfony entry with its own and throws a named error if the needle ever stops matching.

Every name here is private to the generator: nothing a consumer can call was touched.

## 2.15.43 — 2026-09-06

- a symfony violation from the interpreter names its field
- the same path reaches yii3 through `valuePath`

**Every keyword this package enforces itself landed at the ROOT of a symfony error response.** An
error body is grouped by `propertyPath` — that is what the standard renderer, API Platform included,
keys on. A violation raised by an attribute carries it, because the attribute sits on the property;
the ones this package raises come out of a class-level `#[Assert\Callback]`, which has no property to
sit on. So a payload violating `contains`, `not`, `dependentRequired`, `propertyNames`, `if`/`then` or
any other keyword Symfony has no constraint for produced this:

```
path=(empty)  field "tags" must contain at least 1 item(s) matching the 'contains' schema
path=n        This value is too short. It should have 5 characters or more.
```

Two violations of one payload, one addressed to a field and one to nothing. The sentence always named
the field, so a human reading the body saw it and a per-field renderer showed it nowhere.

The interpreter bakes the subject into the sentence — `field "tags" must …`, and one level down
`field "tags".id must …` — because the wording has to match the runtime validator's word for word.
That is now read back and carried BESIDE the sentence rather than only inside it, so the violation
answers `tags` and `tags.id`. No message changed.

**yii3 gets the same answer through its own shape.** `Result::addError()` takes a `valuePath`, which is
that mode's `atPath()`. The trait docblock has described the interpreter as "one entry point per
object, paths set by the callback" since the mode was written, and named `valuePath` as the equivalent
— it was the one part of that sentence the code never did.

laravel and laravel-data never had the problem: they enter the interpreter once per PROPERTY and hand
the name to `errors()->add()` at the call site, so nothing has to be recovered there.

## 2.15.42 — 2026-09-06

- a laravel response built in code keeps its readOnly fields
- a map with dense numeric keys is pinned across modes

**A response your own code builds lost every `readOnly` field, in laravel mode, since 2.15.36.**
`toArray()` gates an optional property on `isXProvided()`, which reads the key set `fromValidated()`
recorded — and a DTO built through the CONSTRUCTOR has recorded nothing. Since 2.15.36 a readOnly
property is SHAPED like an optional one, because a request never carries it, and the two facts met in
the worst possible place:

```php
$dto = new Article(title: 'T', serverId: 7);
$dto->toArray();     // was: ['title' => 'T']        <- the server set serverId and it vanished
                     // now: ['title' => 'T', 'serverId' => 7]
```

The field a server sets, in the one direction a readOnly field exists for. 2.15.35 emitted it
unconditionally — it was a required constructor argument then — so this is a regression the readOnly
fix introduced on the way out while fixing the way in, and it went unnoticed because every existing
test builds its DTO from a payload.

Output now asks the VALUE, not the request: a readOnly property that has one is written, one that was
never set is left out. The request path is untouched, and the other four modes never had the problem —
symfony records presence in its setter, laravel-data types the property `int|Optional`, and yii3 has no
constructor to build one with.

**A map whose keys are `"0"`, `"1"`, … is now pinned across modes.** Not a change — a measurement that
had never been written down. Such a PHP array IS a list, so the three modes that hand their array
straight to `json_encode` emit `["a","b"]` and the names are gone:

```
runtime       {"0":"a","1":"b"}
laravel       {"0":"a","1":"b"}
symfony       ["a","b"]
laravel-data  ["a","b"]
yii3          ["a","b"]
```

The mechanism was already documented for an empty map (`{}` versus `[]`); this is the same split with
the KEYS at stake rather than the braces. Sparse numeric keys (`{"2":…,"7":…}`) survive everywhere,
because no PHP array of theirs is a list — only the 0-based dense case is ambiguous with an array to
begin with. Both the parity suite and the support matrix now say so.

## 2.15.41 — 2026-09-06

- a property name outside ASCII keeps its letters
- an object keyword failing at the root names the body

**Two non-ASCII property names could not be generated at all.** PHP identifiers accept every byte from
`\x80` up — `$имя` and `$名前` are ordinary property names to the language — but the name normalizer
split on `[^A-Za-z0-9]+`, which left nothing of either. One such property came out as the `value`
fallback, carrying no trace of what it was; two collapsed onto the same fallback and generation
stopped, blaming the document for a collision the generator had invented:

```
Property name collision in P: "имя" and "名前" normalize to "$value".
```

The presence flags were derived by a second copy of the same split, so even ONE such property emitted
`$valueInRequest` — and two made the emitted class impossible to load (`Cannot redeclare
P::$valueInRequest`). Both places keep the bytes now, in all five modes.

The wire name never depended on any of this: `openApiName` carries it, so the payload and the response
are byte-identical either way. What changes is that the PHP property is readable and, more to the
point, distinct from its neighbour. **If a document of yours has a non-ASCII property name, its PHP
property was `$value` and is now the name itself** — the only case where this renames anything, and
the previous name was not usable.

**An object keyword failing at the ROOT had nothing to name.** `dependentRequired`,
`dependentSchemas`, `minProperties`, `not` and a top-level conditional all compose their message as
`"{subject}.{name} is …"` or `"{subject} is …"`, and the root of a payload has no property name of its
own — it was passed as an empty string, so the subject position came out as the separator alone:

```
.b is required.                        ->  body.b is required.
 must have at least 2 properties.      ->  Body must have at least 2 properties.
 is not allowed by the schema.         ->  Body is not allowed by the schema.
```

Both directions: the deserializer on the way in, the normalizer on the way out. Nothing about which
payloads are accepted changed — only what the refusal says.

## 2.15.40 — 2026-09-06

- laravel accepts a UTC date-time written with `Z`
- a container of empty objects no longer breaks laravel hydration

**`2026-01-02T03:04:05Z` was refused in laravel mode.** The commonest spelling of a UTC timestamp
there is, on a payload every other mode accepts. `date_format` does not merely parse: Laravel formats
the parsed value back and compares the STRING, and the two PHP offset letters write it differently —
`P` gives `+00:00`, `p` gives `Z`. So each pattern round-trips exactly one spelling and refuses the
other, and only `P` was emitted:

```
2026-01-02T03:04:05Z          was: REFUSED    now: accepted
2026-01-02T03:04:05.123456Z   was: REFUSED    now: accepted
2026-01-02T03:04:05+00:00     accepted, unchanged
2026-01-02T03:04:05+02:00     accepted, unchanged
2026-13-45T99:99:99Z          refused, unchanged
```

Both letters are emitted now. The comment above that rule claimed it mirrored
`GeneratedDtoInterface::DATE_TIME_FORMATS` — which uses `p` — and it did not; the deserializer only
PARSES with its list, where either letter reads either spelling, which is why the two could disagree
unnoticed for so long. The parity matrix had only ever sent an explicit numeric offset. It now sends
both, so the next divergence between them fails a test rather than a request.

**A container holding empty objects broke hydration.** 2.15.39 fixed the direct case — a required
nested object sent as `{}` — and stopped one level too early. `validated()` drops any key whose value
yields no extractable leaf, and a LIST or MAP of empty objects yields none either:

```
{"f":{}}        fixed in 2.15.39
{"f":[{}]}      array_map(): Argument #2 ($array) must be of type array, null given
{"f":{"k":{}}}  the same
{"f":[[{}]]}    Probe::__construct(): Argument #1 ($f) must be of type array, null given
```

All three were accepted by the rules first, so all three were 500s rather than 422s — the rules and
the hydrator disagreeing about one request, which is the worst failure this mode has. One guarded
accessor now serves every container-valued branch instead of the single one 2.15.39 patched, and the
three shapes are pinned beside the two that never had the problem (an empty list and an empty map,
which `validated()` returns untouched).

Found by asking the question mechanically rather than case by case: for a dozen property shapes, does
everything the rules accept also hydrate? Three answers were no.

## 2.15.39 — 2026-09-06

- symfony and yii3 enforce a boolean subschema in every position
- a required nested object sent as `{}` no longer 500s in laravel mode

**Symfony and yii3 dropped a boolean subschema in seven positions.** `not`, `if`, `then`, `else`,
`contains`, `propertyNames` and `contentSchema` sit in one `switch` arm of the constraint filter both
modes share, and it read them only when the value was an array — the direct siblings of `items`, which
got its boolean arm in 2.15.36 while they were left behind. `properties`, `patternProperties`,
`dependentSchemas`, `prefixItems` and the `allOf`/`anyOf`/`oneOf` branch lists dropped one too, and
`prefixItems` inverted it exactly the way the generator did before 2.15.38: a non-array member became
`[]`, which IS the empty schema, so a CLOSED tuple position emitted a class that accepted anything.

**Fixing the filter changed no verdict at all**, which is the part worth knowing. The interpreter
emitted INTO the generated class gates the same keys on `is_array()` a second time, so the value
arrived and the branch still would not look at it. Both layers are fixed, and the second one is a
single rewrite at the point the emitted constant and the section flags are both derived from, rather
than seven more `elseif (is_bool(...))` arms inside generated code:

```
true   ->  []              the empty schema
false  ->  ['not' => []]   nothing satisfies it — the identity DtoValidator has used since 2.15.27
```

The parity matrix now carries the boolean spelling of every position that admits a valid payload at
all — `contains`, `propertyNames`, `then`, `else`, `prefixItems`, `dependentSchemas`, a `false` branch
in `anyOf` and a `true` branch in `allOf`. The positions that refuse EVERY value have no valid payload
to pair with and are pinned against runtime mode instead. Before the fix six of those cases failed on
symfony and, behind it, on laravel; the matrix is what made the two layers visible one after the other.

**A required nested object sent as `{}` was a 500 in laravel mode.** Unrelated to booleans, found
while writing the matrix case above. Laravel's `validated()` builds its result from the leaves it
could extract, and an empty object has none, so it drops the parent key — even though the property
has rules of its own and `present` passed on it. The generated hydrator read `$data['f']` straight:

```
Warning: Undefined array key "f"
TypeError: ProbeF::fromValidated(): Argument #1 ($data) must be of type array, null given
```

A crash AFTER validation had accepted the payload, which is the worst shape this mode has — the rules
and the hydrator disagreeing about the same request. The key was sent, so the faithful reconstruction
is an empty array. An empty list and an empty map both survive `validated()` untouched; it is the
object with declared `properties` that does not, and all three are now pinned side by side.

## 2.15.38 — 2026-09-05

- `prefixItems: [false]` closes that position instead of opening it
- a boolean in `properties`, `not` and `dependentSchemas` is enforced
- a property whose whole schema is `false` no longer vanishes from the class

**`prefixItems: [false]` meant the opposite of what it says.** A boolean IS a schema: `true` is the
empty one and `false` the one nothing satisfies. The scrubber turned a non-array member into `[]` —
and `[]` is the EMPTY schema, the one that accepts everything. So a document closing the first tuple
position emitted a class that took anything there:

```yaml
closedFirstSlot:
  type: array
  prefixItems:
    - false            # nothing may stand here
    - type: integer
```

```
["a", 1]      was: accepted      now: refused
```

That is the one of this release's four that inverted its document rather than ignoring it, which is
why it is first.

**Three more positions dropped the boolean outright.**

```
not: true                        forbids every value    was: accepted everything
dependentSchemas: {a: false}     an object carrying `a` is invalid    was: accepted
f: false                         the key may never carry a value      was: accepted
```

The last one is not a constraint on a property — it IS the property, and a boolean there made the
property vanish from the emitted class entirely. A key the class does not declare is a key nothing
checks, so the value went through unexamined rather than refused. It is emitted as `not: true` now,
which is the array spelling of the same thing: `true` matches every value, so "must NOT match it"
holds for none.

**Nothing here is a new capability in the validator.** `DtoValidator::expandBooleanSubschemas()` has
read a boolean in all fifteen positions since 2.15.27; it was the generator that never delivered one,
so the ability sat unreachable and the document said nothing. Each keyword is now emitted in the
spelling the validator already reads — no expansion, no translation.

**Modes.** Runtime, laravel and laravel-data carry all fifteen. Symfony and yii3 still drop a boolean
in `not`, `if`/`then`/`else`, `contains`, `propertyNames`, `contentSchema`, `prefixItems` and
`dependentSchemas` — their shared constraint filter reads those keys only when the value is an array,
and the interpreter they emit gates the same keys on `is_array()` a second time. Not fixed here; the
validation guide now says so position by position rather than claiming all of them work.

## 2.15.37 — 2026-09-05

- a boolean member of `allOf` no longer stops generation
- `allOf: [false]` refuses every value instead of being dropped

**A document with `allOf: [false]` anywhere produced no files at all.** A boolean IS a schema — `true`
is the empty one, `false` the one nothing satisfies (JSON Schema 2020-12 §4.3.2) — and it is legal
wherever a subschema may stand. Every reader inside the generator assumed an array, and the first one
to reach it was `array_key_exists('$ref', false)`:

```
PHP Fatal error: Uncaught TypeError: array_key_exists(): Argument #2 ($array)
must be of type array, false given
```

Exit 255, a stack trace, nothing written, in all five modes. `allOf: [true]` died the same way, so it
was the boolean and not its value. Nobody could have called such a document malformed, and nothing
said what was wrong with it.

The members are now dropped before the TYPE is decided — neither boolean carries one, and if the list
holds nothing else the property is `mixed` — while the constraints keep the boolean untouched, in the
spelling `DtoValidator` has read since 2.15.27. Nothing is translated on the way there.

**Not crashing was only half of it.** The constraint extractor skipped a boolean branch the way it
skips an unresolvable one, which is right for `true` and wrong for `false`: nothing satisfies `false`,
so no sibling branch can rescue an `allOf` that holds one.

```
allOf: [false]                     admits nothing   <- was: accepted everything
allOf: [false, {type: string}]     admits nothing   <- was: accepted every string
allOf: [true]                      constrains nothing
allOf: [true, {type: string, minLength: 3}]   the sibling still applies
```

The second line is the one that mattered: a document saying "no value is valid" emitted a class that
accepted every string, and quietly.

**Scope, stated plainly.** Enforcement of `allOf: [false]` at property level lands in runtime mode.
The other four modes emit it only for a NESTED property today; at the top level their constraint
filters drop the keyword, which is a separate gap of its own and not fixed here. The README's
validation guide now lists, position by position, where a boolean actually arrives and where it is
still dropped — the previous wording claimed every position, and four of them never worked.

## 2.15.36 — 2026-09-05

- a `readOnly` property listed in `required` no longer breaks the four non-runtime modes
- `items: false` is enforced in symfony and yii3 modes instead of being dropped
- the PSR-7 entry point's REJECTIONS are pinned to match the Symfony one

**A `readOnly` property inside `required` made symfony, laravel, laravel-data and yii3 emit a class
that could not receive a request.** OpenAPI settles what the combination means: "If the property is
marked as readOnly being true and is in the required list, the required will take effect on the
response only." Runtime mode has read it that way since 2.15.29, where the `UnsetValue` sentinel
carries "required of a response, not of a request" into a constructor signature. That fix was nine
lines in `RendersRuntimeDto.php` and nothing else — the other four renderers were never asked, and
each got it wrong in its own way:

```
runtime       readonly int|UnsetValue|null $serverId = UnsetValue::UNSET   <- 2.15.29
symfony       readonly int $serverId
laravel       readonly int $serverId
laravel-data  readonly int $serverId
yii3          public readonly int $serverId;
```

- **laravel** emitted `private readonly int $serverId` while `fromValidated()` fed it `serverId: null`
  — a `TypeError` on EVERY hydration, valid payload or not;
- **symfony** emitted it as a required constructor argument, so the serializer could not denormalize
  the class at all: `MissingConstructorArgumentsException` under `write`, under `read`+`write`, and
  with no groups;
- **laravel** and **laravel-data** both emitted `'serverId' => ['present', 'integer']`, a rule
  demanding that the client send a field the client does not own;
- **yii3** contradicted itself inside one class: `OPENAPI_WRITE_ONLY` excluded the field from the
  input while `OPENAPI_VALIDATION_CONSTRAINTS.required` still demanded it.

One shared reading answers all four. `propertyIsRequiredOnInput()` is the question every input-facing
decision now asks — constructor optionality, a `present` rule, a `NotNull` assertion, an entry in a
validation schema's `required` list — while `required` itself keeps saying what the document says,
because the RESPONSE contract is unchanged. Modes with no sentinel express it the way they already
express an absent key: symfony fills the property through its setter, laravel and yii3 type it
nullable, laravel-data types it `int|Optional`.

The response half is deliberately untouched. `toArray()` still writes the key, `validate()` still
refuses a DTO that never received one, and `isServerIdRequired()` still answers `true`.

**One migration note, unchanged from 2.15.29 and now true in four more modes:** a property that gains
a default moves BEHIND every required parameter, because PHP has no other option. Code constructing
these DTOs positionally binds different arguments than it used to; named arguments are unaffected,
which is the migration — `new Dto(title: …, serverId: …)`.

**`items: false` reached neither symfony's nor yii3's emitted constraints.** It is the boolean
subschema that CLOSES a tuple: `prefixItems` names the members and `items: false` says there are no
others. 2.15.27 taught the runtime validator to read it. The constraint filter both other modes share
handled `items` only when it was an array, so `false` fell through and was dropped — and even had it
survived, the interpreter those modes emit gated its own `items` branch on `is_array()` too. Both
halves are fixed, so a closed tuple refuses a tail wherever it is written:

```
["a", 1]           accepted everywhere
["a", 1, "extra"]  refused everywhere    <- symfony and yii3 accepted this
```

The keyword's neighbour `unevaluatedItems: false` was in the parity matrix and this one was not,
which is exactly how a fix could land in one validator and stay green. It is in the matrix now, and
in the golden corpus, where no closed tuple had ever been written either.

**The PSR-7 entry point had its happy path pinned and its error path pinned by nothing.** A bridge
that lost the body, the query string or the content type would still deserialize a valid payload
correctly and diverge only on what it REPORTS — the half a caller builds error handling on. Five
negative cases now compare the thrown class and message verbatim against the Symfony entry point:
a missing required property, a violated `minLength`, an array item of the wrong type, a body that is
not JSON, and a query parameter of the wrong type. No behaviour changed; nothing had been asked.

## 2.15.35 — 2026-09-05

- a malformed `required` stops generation instead of dropping the requirement
- an unknown `type` stops generation instead of dropping the checking
- a document node of the wrong kind stops generation instead of reporting success
- a schema named with digits no longer crashes the generator
- a path template disagreeing with its parameters is reported

**Read this before upgrading: three documents that generate today will start failing.** All three are
documents where the emitted code already disagrees with what was written; the failure is the sentence
that was missing, not a new restriction.

**`required` written as anything but a list silently dropped the requirement.** `foreach` over a
non-array does nothing at all in PHP, so one missing pair of brackets built a class where the property
was OPTIONAL:

```yaml
A: { type: object, required: "s", properties: { s: { type: string } } }
#                  ^^^ a bare name, not a list
```

```php
// before: [OK] Generated 1 DTO class(es)
private readonly string|UnsetValue|null $s = UnsetValue::UNSET,
```

The document said the field must be sent, the constructor said it need not be, and nothing reported
the disagreement. `required: true` is the same slip made while thinking of a Parameter Object, where
`required` genuinely IS a boolean — that field is read elsewhere and is untouched.

An INTEGER entry stays legal, and that is not a leniency: a property named with digits comes back from
any parser as an integer key, and the document listing it under `required` is equally integer.

**An unknown `type` silently dropped the checking, twice over.** `type: strng` emitted `mixed` instead
of `string`, and the validator — which matches a value against a type it RECOGNISES — accepted
everything: 42, true, an array. Neighbouring keywords stayed, so `minLength` fired when the value
happened to be a string and never otherwise. One missing letter, no validation, no message.

Checked in every position a subschema can sit, since a typo is as likely inside `items` or a `oneOf`
branch as at the top. The walk visits SCHEMA POSITIONS only, written out by key rather than recursing
over everything — `example: {type: banana}` is DATA, a sample payload with a field called `type`, and
a walker that could not tell the difference would refuse valid documents. The 3.1 list form
(`type: [string, 'null']`) is checked member by member, and `null` is accepted whatever version the
document claims: this is a check for typos, not for version policing.

**A node of the wrong kind reported success.** `paths: "none"`, `components: {schemas: 5}`,
`properties: 7`, or a root that parsed into a sequence — each was skipped in silence and the run ended
with `[OK] Generated 0 DTO class(es)` and exit 0. A green CI, an empty output directory, and no
sentence connecting the two. Absent is still fine (`paths` is optional in 3.1) and so is an empty
object; only a value of the wrong kind is refused.

Deliberately NOT a "must be a map, not a list" check, except at the root: a property named with digits
is a PHP list by shape while being a perfectly good object in the document.

**A schema named with digits crashed the generator.** `components: {schemas: {0: {...}}}` is legal by
the specification's own key pattern, and every parser hands such a key back as an INT. It reached
`schemaClassName(string …)` unconverted and killed the run with an uncaught `TypeError` and a stack
trace, on a document that was never wrong. The docblock promising `array<string, mixed>` was the lie
that hid it; it says `array-key` now.

**A path template disagreeing with its parameters is reported, from three angles.** The shape that
prompted it:

```yaml
/warehouse/{shelfId}/{?cursor}:
  get:
    parameters:
      - { in: path, name: cursor, required: false }
```

`{?cursor}` is not OpenAPI path templating — that spelling is RFC 6570 query expansion, which `paths`
does not use — so the placeholder is literally named `?cursor` and no router will ever fill it.
Meanwhile `cursor` was emitted as a REQUIRED path property, because a path parameter is required
whether or not the document remembers to say so. Every request to that endpoint would fail on a
parameter that cannot arrive, and generation said nothing.

Three separate sentences, because the fixes differ: a placeholder nobody declared, a parameter that is
in no placeholder, and a path parameter marked optional. **Nothing about the emitted class changes** —
making the property nullable from a careless `required: false` would have the DTO lie in the other
direction. Only the silence is fixed. A well-formed path says nothing at all, which the whole suite
confirms: 1820 tests, not one false warning.

Gates: 1820 tests (up from 1793), phpstan / phpcs / cs-fixer clean, snapshots unchanged.

## 2.15.34 — 2026-09-05

- two parameters sharing a name in different locations both survive
- every non-schema OpenAPI object is pinned against stopping generation

**A parameter could silently overwrite another one.** "A unique parameter is defined by a combination
of a name and location", so `id` in the path and `id` in the query are two parameters and a document
is entitled to declare both:

```yaml
parameters:
  - { in: path,   name: id, required: true, schema: { type: integer } }
  - { in: query,  name: id, schema: { type: string } }
  - { in: header, name: id, schema: { type: boolean } }
```

They cannot all be `$id`, and the properties were keyed by the name alone — so each declaration
overwrote the last and the class came out with ONE property, of the type declared last. The other two
parameters were unreachable: no property, no source entry, nothing in the request that could fill them.

The first keeps the plain name; each later one takes its location as a suffix and keeps the wire name
in its alias:

```php
private readonly int $id,                                    // $sources['id']       = 'path'
private readonly string|UnsetValue|null $idQuery = …,        // $sources['idQuery']  = 'query'
private readonly bool|UnsetValue|null $idHeader = …,         // $sources['idHeader'] = 'header'
// $aliases['idQuery'] = 'id';  $aliases['idHeader'] = 'id';
```

All three still look up the field `id` — that is what the document says — each from its own source,
which a request-level test pins alongside the emission one. **A document that declares such a pair
gains properties**, and the surviving one may change type: it used to be whichever came last, and it
is now whichever came first. Every other document is untouched, since the question never arises.

This one is older than the path-item merge of 2.15.32, which brushed against it: that merge keeps a
path `id` and a query `id` apart, as the specification says it should, and until now they collapsed
again one step later.

**Every OpenAPI object that names no class is now pinned against stopping the generator.** Info,
Contact, License, Server, Server Variable, Security Scheme, OAuth Flows, Security Requirement, Tag,
External Documentation, Example, Link, Header and XML describe an API for humans and for HTTP
machinery; none produces a DTO, and nothing in the suite said they were safe to walk past. A fixture
carrying all of them at once must generate, warn about nothing, and produce exactly the classes its
schemas and operations call for — so an object that starts contributing a class of its own fails on
the count. The three that DO reach the emitted code and travel with them are pinned separately: an
Encoding Object naming a JSON part of a multipart body, a `$ref` carrying a 3.1 sibling `description`,
and a deprecated Parameter.

Gates: 1793 tests (up from 1789), phpstan / phpcs / cs-fixer clean.

## 2.15.33 — 2026-09-05

- `deprecated` marks the whole class, not only a property
- a parameter in an undecodable media type warns
- the 3.0 `$ref` sibling deviation is written down

**`deprecated` reached a property and nothing else.** The keyword sits in two places a document can
mean the whole class by, and both were dropped:

```yaml
components:
  schemas:
    RetiredShape:
      type: object
      deprecated: true          # the schema itself — 3.1 inherits this from JSON Schema 2020-12,
      properties: { legacyId: { type: integer } }   # 3.0 declares it on the Schema Object

paths:
  /legacy:
    post:
      deprecated: true          # the ENDPOINT, so everything generated from it
```

A class whose schema was deprecated, or whose operation was, looked exactly like a current one, and
static analysis had nothing to warn a caller with. Both mark the class now. An operation carries its
`deprecated` down onto the request body, the parameters and the responses it produces — and only
downward: a schema that declares itself deprecated does not become current by being used in a live
operation. All five modes emit it, since a class docblock is a class docblock in every one of them.

Only an annotation is added, so nothing about a generated class changes shape. A project running
`phpstan/phpstan-deprecation-rules` will start seeing the deprecations it asked for, which is the
point of the keyword.

**A parameter described in a media type nothing can decode now says so.** A Parameter Object may carry
`content` instead of `schema`, and the runtime decodes two things: any JSON media type, and — for OAS
3.2 `in: querystring` — a form-encoded value. Given `content: {application/xml: …}` a class was still
emitted, the deserializer still received the raw string, and the request failed on the cast with
nothing connecting the two. It is a warning rather than an error because the document is VALID and the
class may serve a response or hand-written code; what was missing was the sentence.

**The 3.0 `$ref` sibling deviation is documented.** 3.0 says any sibling of `$ref` is ignored, so
`{$ref: …, nullable: true}` should produce a non-nullable type. It produces a nullable one here, and
that is deliberate: the spelling is the standard workaround for a nullable reference in 3.0, the
ecosystem reads it the same way, and obeying the letter would quietly change the type of a property
that thousands of documents describe correctly. Behaviour unchanged — it was simply undefended in
writing. In 3.1 the siblings are permitted by the specification itself.

Gates: 1789 tests (up from 1779), phpstan / phpcs / cs-fixer clean. Every previously generated corpus
class is byte-identical, checked file by file: adding classes in the middle of a snapshot realigns
thousands of unrelated lines and the diff alone proves nothing.

## 2.15.32 — 2026-09-05

- Path Item parameters reach every operation of the path
- an operation overrides one by name and location
- a callback written as a `$ref` generates its class
- a Path Item written as a `$ref` is resolved

**A parameter declared on the PATH ITEM was dropped entirely.** OpenAPI lets a path carry
`parameters` that apply to all of its operations — it is how `/items/{id}` is normally written, with
`id` declared once instead of once per method:

```yaml
/items/{id}:
  parameters:
    - { in: path,  name: id, required: true, schema: { type: integer } }
    - { in: query, name: shared, schema: { type: string } }
  get:
    parameters:
      - { in: query, name: own, schema: { type: string } }
  delete: { responses: { '200': { description: ok } } }
```

The generator read the operation's own list alone, so `ItemsGetQueryParams` held `own` and nothing
else — no `id`, no `shared`, and `getParameterSources()` listed one entry. The application had no way
to read the path parameter at all, and `delete`, declaring nothing of its own, produced no class.
Nothing was reported: the properties were simply absent from a class the document says should have
them.

Both lists are merged now, the operation winning on a clash. The identity is the pair the
specification names — (name, in) — and an override replaces the definition **where the path declared
it** rather than moving it to the end, so the argument order does not depend on which methods happen
to override what. A `$ref` to `components.parameters` resolves on the path level exactly as it does on
the operation level; that case failed worse than the others, producing no class at all.

**If any path of yours declares `parameters`, the classes for its operations gain properties** — the
ones the document always described. Named arguments are unaffected; positional construction of a
generated `*QueryParams` class is not, since new parameters take their declared place in the list.
An operation that declared nothing of its own now has a class where it previously had none.

**The corpus carried zero path-level parameters**, which is why this survived every release: the whole
suite stayed green with the feature entirely absent. A path declaring two of them — one shared, one
overridden, one operation inheriting both — is in the corpus now, so the emission is snapshotted.

Unchanged and worth stating, because the merge brushes against it: two parameters that share a name
in DIFFERENT locations are kept apart by the merge, as the specification says they should be, but
still collapse onto one PHP property downstream, the last one winning. That behaviour is older than
this fix and is not addressed here.

**A callback written as a `$ref` generated nothing.** A Callback Object may be a Reference Object —
`{$ref: '#/components/callbacks/Shared'}` — and that spelling emitted no class at all, while the
identical callback written inline emitted one. Support for one half of a two-way choice, silent about
the other: the console said `[OK] Generated N classes` and the callback payload was not among them.
References resolve now, including a short chain of them, and the class is named after the callback's
name in the OPERATION rather than the component's, which is what keeps the two spellings
interchangeable. The corpus carries one of each.

**A Path Item written as a `$ref` was ignored.** The Path Item Object carries a `$ref` of its own, and
3.1 adds `components.pathItems` as the place such a reference usually points. Neither was read, so a
document that factors a shared path into a component had that part of itself silently dropped — no
classes, no message. Both local shapes resolve now:

```yaml
/twin:   { $ref: '#/paths/~1real~1{id}' }        # a pointer at another path, `~1` being a slash
/shared: { $ref: '#/components/pathItems/Listing' }
```

Keys the referencing item declares itself win over the ones it inherits. The specification calls that
case undefined in 3.0 and asks for siblings to be ignored in 3.1; overlaying is the reading that
cannot quietly lose an operation someone wrote down.

Two failures are told apart rather than merged, because a reader fixes them differently. A pointer at
nothing is a broken document and stops generation, as a broken schema `$ref` has since 2.15.30. A
pointer OUT of the document is valid OpenAPI this generator does not implement, and says exactly that:
`points outside this document … move the path item into #/components/pathItems, or inline it`. **A
document relying on external path item references now fails instead of generating silently
incomplete output** — the same trade the unresolvable-`$ref` rule made, and the reason it is worth
making twice.

Gates: 1779 tests (up from 1772), phpstan / phpcs / cs-fixer clean. Every previously generated corpus
class is byte-identical — checked file by file, not read off the diff, because inserting classes in
the middle of a snapshot realigns hundreds of unrelated lines.

## 2.15.31 — 2026-09-05

- the `default` response class is `JobsDefault`, not `Jobsdefault`
- non-Latin property names are documented as unsupported

**A `default` response produced a class name with a lowercase word in it.** Every numeric sibling read
`Jobs200`, `Jobs404` — and the default one read `Jobsdefault`. The name normaliser lowercases each
segment and capitalises its first letter, finding segment boundaries at non-alphanumerics or a
lower-to-upper camel step; `Jobsdefault` offers neither, so the word stayed as typed.

**If any document of yours declares `responses.default`, that class is renamed.** `Jobsdefault`
becomes `JobsDefault`, and an import of the old spelling has to be updated. On a case-insensitive
filesystem (macOS by default) the FILE is the same either way, so the change shows up as a class name,
not a missing file — which is also why the test for it asserts on the class declaration rather than
the file name.

A wildcard range keeps the spelling it always had: `4XX` already carries a digit for the normaliser to
split on, so `Jobs4Xx` is untouched. The boundary is inserted only for a purely alphabetic status,
which in OpenAPI means `default` and nothing else — pinned from both sides.

**Non-Latin property names are documented rather than fixed.** A property written in Cyrillic, Greek
or CJK has nothing to normalise into and collapses to `value`, with the wire name carried in
`$aliases`. One per schema works; two collide, and generation stops with
`Property name collision in X: "имя" and "фамилия" normalize to "$value"` rather than emitting a class
that silently holds one of them. That behaviour is unchanged and correct — it was simply written down
nowhere, so a reader met it as a surprise. `README.md` now says so, alongside what IS handled:
`kebab-case`, `dot.name`, `UPPER`, `123numeric`, `with space`, `$dollar` and PHP's reserved words all
become clean identifiers.

Also in this release, with no behaviour change: webhooks, callbacks and per-status response classes
have tests and corpus entries at last. All three were generated correctly and pinned by nothing —
deleting the support would have left the suite green. The audit that found them had to probe the
generator by hand to learn they worked.

Gates: 1772 tests (up from 1768), phpstan / phpcs / cs-fixer clean.

## 2.15.30 — 2026-09-05

- an integer past the 64-bit range is refused, not wrapped into its own negative
- a `$ref` that names nothing stops generation instead of emitting an unusable class
- every media type of an operation gets its own class; JSON keeps the plain name
- the `int64` note in the validation guide was wrong and is corrected

**A number one past `int64` used to change sign, silently.** `json_decode()` hands over anything that
does not fit an int as a float, and the guard deciding whether such a float is still an integer
compared it against `(float)PHP_INT_MAX` — which is not `PHP_INT_MAX`. 2^63-1 has no double, so the
cast rounds UP to 2^63, and a `<=` comparison therefore admitted exactly the first ILLEGAL value for
`(int)` to wrap:

```
sent 9223372036854775808   ->  stored -9223372036854775808,  validate() returned []
sent -9223372036854775809  ->  stored -9223372036854775808,  validate() returned []
sent 18446744073709551616  ->  refused  (the guard did work further out)
```

A client sent a positive number, the DTO held a large negative one, and validation approved it. The
range check downstream could not catch it: by the time it ran, the value was a wrapped `int` sitting
comfortably inside int64. The corruption existed only in the chain decode → cast → validate, which is
why a guard-level test would not have found it and the end-to-end test added here does.

The comparisons are strict now, and **refusing the boundary loses nothing** — measured, not assumed:
both legal extremes fit an int, so `json_decode()` hands them over as `integer` and they never reach
the float branch. A float equal to ±2^63 can only have come from a number outside the range. An
integral float that ROUNDS onto the boundary (`9223372036854775806.0`) is refused with them, because
it carries no information separating a legal value from an illegal one — casting it blind is how the
original corruption happened.

Out-of-range numbers now say `param "n" must be within integer range (…)`. They used to say
`expects int, got float`, which answers someone who did send an integer. A real fractional part keeps
the type message, because there the type IS the problem; both are pinned so neither swallows the other.

**A `$ref` that names nothing used to generate.** A typo — or a schema someone deleted — passed the
whole way through:

```
$ref: '#/components/schemas/Missing'      # no such schema anywhere in the document

[OK] Generated 1 DTO class(es)            # no error, no warning
private readonly Missing $thing           # emitted; no such class is ever written
```

The result passes `php -l`, passes autoloading — a parameter type is resolved lazily — and dies at the
first construction with `must be of type …\Missing`. So the console said the generation succeeded and
a staging server said otherwise. Every shape is covered, because they resolve through different paths:
the property itself, an array's `items`, a map's `additionalProperties`, and each branch of `allOf` /
`oneOf`. The external twin is fixed with it: a reference into a file that DOES exist but does not
declare the schema returned quietly after the caller had already turned it into a type name. (A
missing external FILE was always reported; only the missing schema inside a present one was not.)

The question is asked ONCE, after generation, and that timing is the design rather than convenience.
Schemas are registered both up front and WHILE rendering — an inline object becomes its own schema, a
discriminator variant is synthesised — so a reference can legitimately resolve to a class that does
not exist yet at the moment it is read. Asking at resolution time reported 68 false positives on this
repository's own corpus; asking at the end reports none, and a test pins a document that leans on both
mechanisms so the earlier, wrong shape cannot come back.

**All but one media type of an operation used to be dropped.** `content` is a MAP keyed by media
type, so an operation may legitimately describe several representations of the same payload —
`application/json` beside `application/xml`, a form fallback beside JSON, `text/csv` beside JSON on a
response. The class name was derived from the operation alone, so every media type resolved to the
SAME name and each overwrote the last:

```yaml
/three:
  post:
    requestBody:
      content:
        application/json: { schema: {...} }   # lost
        application/xml:  { schema: {...} }   # lost
        application/x-www-form-urlencoded: { schema: {...} }   # the only one emitted
```

The document's FINAL media type won, which made the choice effectively arbitrary, and a client posting
JSON got `Required parameter "f" not found in request` because the emitted class described the form.

Each one gets its own class now — and **JSON keeps the plain name**:

```
ThreePostRequest      (application/json)          ThreePostRequestXml   (application/xml)
Three200              (application/json)          ThreePostRequestForm  (…/x-www-form-urlencoded)
                                                  Three200Csv           (text/csv)
```

**This is not a renaming release.** Nearly every document describes one JSON body per operation, and
those class names are already generated, imported and committed in consumers — they do not move, which
is pinned from the other side by a test covering a lone `application/json`, a lone `application/xml`
and a lone form. A structured `+json` suffix counts as JSON and takes the plain name even when declared
second; a document with no JSON at all gives the plain name to its first inline schema, which is the
name that document produces today. Only the additional representations gain one.

The suffix comes from the subtype — `Xml`, `Csv` — with shorthands where the literal subtype makes an
unusable identifier (`Form` rather than `XWwwFormUrlencoded`, plus `Multipart`, `Binary`, `Any`).
Two media types that shorten to the same word are separated by a counter.

Narrower than it first looked, and worth stating: a media type whose schema is a `$ref` was never
dropped — the component has its own class and no per-operation one is emitted for it. Only two or more
INLINE object schemas on one operation collided. The corpus now declares such an operation, so the
emission is snapshotted rather than resting on a unit test.

**The correction.** `README.validation.md` stated that `int64` "has no such gap", written when the
`uint64` boundary was ruled unfixable in 2.15.17. The measurement above says otherwise, and the two
cases differ in the one way that matters: `uint64`'s legal maximum does NOT fit an int, so it arrives
as the same double as the first illegal value and no comparison can separate them. `int64`'s does fit.
`uint64` is unchanged and still documented as accepting its boundary.

Gates: 1768 tests (up from 1738), phpstan / phpcs / cs-fixer clean. The snapshots grow by the corpus's
new multi-representation operation and by nothing else: every deletion in the diff is a file-count
header line.

## 2.15.29 — 2026-09-05

- a `readOnly` property no longer makes its class impossible to deserialize
- **the emitted constructor changes shape for those classes — read the migration note**
- the corpus carries `readOnly` at last, so that shape is snapshotted

**Read this before upgrading if any schema of yours marks a property `readOnly`.** The change is a
fix, and it alters an emitted constructor. It ships as a patch by explicit decision; the paragraph on
positional construction below is the part that matters.

**The bug.** OpenAPI says: "If the property is marked as readOnly being true and is in the required
list, the required will take effect on the RESPONSE only." A request that omits such a property is
therefore valid. The generator emitted it as a required, non-nullable constructor parameter anyway,
and `DtoDeserializer` refuses to accept a `readOnly` value from a client on principle — so it had
nothing to pass and nothing to fall back on, and reported

```
Parameter "serverId" is readOnly and non-nullable with no default value.
```

for EVERY request, including one that sent the field. `id: {type: integer, readOnly: true}` inside
`required` is an everyday shape, and it made the whole class undeserializable. No warning was emitted
at generation time either.

Such a property now carries the `UnsetValue` sentinel, which is how "required of a response, not of a
request" is expressed in a constructor. What did NOT change: a `readOnly` value sent by a client is
still ignored, `isXRequired()` still answers true, `toArray()` still writes the key, and `validate()`
still refuses a response that never set one. The requirement moved to where the document put it — the
response — instead of blocking the request.

**Migration: construct with NAMED arguments.** A defaulted parameter must come after every required
one — PHP deprecates the alternative — so a `readOnly` property declared before a required one moves
behind it in the emitted parameter list:

```php
// before                                    // after
__construct(int $serverId, string $title)    __construct(string $title, int|UnsetValue|null $serverId = UnsetValue::UNSET)
```

Positional construction therefore binds different arguments than it did. Where the swapped types
differ you get a `TypeError`; **where they coincide you get nothing at all** — measured, with two
`string` properties:

```php
new Product('C-1', 'Widget');
// before: {"code":"C-1","name":"Widget"}
// after:  {"code":"Widget","name":"C-1"}
```

Named arguments are unaffected and are the fix: `new Product(name: 'Widget', code: 'C-1')`. Two other
signatures widen for the same properties — the getter returns `?int` where it returned `int`, and the
constructor parameter accepts the sentinel — so a caller that assigns a getter result into a
non-nullable type needs a null check that static analysis will point at.

**The corpus now carries `readOnly`, and it never did.** That is why the entire suite stayed green
while the constructor shape changed underneath it: nothing generated a `readOnly` property, so nothing
could see it. A `ReadOnlyFields` schema was added, declaring its `readOnly` property BEFORE the
required one so the parameter order is what the snapshot pins; the emitted metadata, the deserializer
behaviour and the constructor order each have a test, and all three fail if the fix is reverted.

Gates: 1738 tests (up from 1735), phpstan / phpcs / cs-fixer clean. The snapshot diff is additive —
which says the corpus had no coverage here before, not that the change is invisible to callers.

## 2.15.28 — 2026-09-05

- a urlencoded form BODY accepts the repeated-key array the same way a query string does
- `format: idn-email` accepts an internationalized domain, which is what the format is for
- the corpus stops advertising a UUID its own validator refuses, and a test keeps it honest
- the demo corpus declares every parameter style, so their emission is snapshotted at last

2.15.27 fixed `?ids=1&ids=2`. Two of the three fixes here are the rest of that same finding: the
loss had a second half in the request body, and a format check had the mirror-image gap — Unicode
allowed on one side of the `@` only. No generated class changes shape; the golden snapshots move by
36 lines, all of them one example value.

**A form body loses repeated keys exactly like a query string.** `$_POST` is built by the same parser
as `$_GET`, so `tags=a&tags=b` in an `application/x-www-form-urlencoded` body arrived as the string
`"b"` and the cast reported `param "tags" expects array, got string`. The Encoding Object gives a
form-encoded array the same default as a query one — `style: form, explode: true` — so that IS the
documented spelling, and only PHP's own `tags[]=` worked. The repeats are read back off the raw body
now, under the same conditions as the query half: an array-typed property, no delimiter to split on,
scalars left alone (`name=x&name=y` is still `y`).

The parser is now ONE function with two callers rather than two copies. A query string and a form body
are the same text in the same encoding, and the four decisions it makes — skip empty pairs, skip
bracketed keys, treat a valueless key as empty, decode `+` as a space — have to agree between them.
Two copies is how the source waterfall ended up with a half that nothing executed (see 2.15.27).

**A multipart body is deliberately left alone, including its error.** Its parts are not
`&`-separated pairs; Symfony has already separated what it could. The tempting shortcut — treat "no
repeats found" as "wrap the single value" — would turn a repeated multipart field into a one-element
array holding the LAST part, silently, where the reader used to get a loud `expects array, got
string`. Quiet truncation is worse than the error, so the recovery declines that body outright, and
the error is pinned by a test that says why.

**`idn-email` accepts an internationalized domain.** PHP's `FILTER_FLAG_EMAIL_UNICODE` permits Unicode
in the LOCAL part and then validates what follows the `@` as an ASCII host, so `ф@example.com` passed
while `a@пример.рф` — an address whose whole point is the domain — was refused. The domain now goes
through the same RFC 5890 check `idn-hostname` uses, which works with or without the intl extension.

Whatever the filter already accepted is accepted first and unchanged, so the address forms the new
path does not model — a bracketed IP domain, a quoted local part — cannot regress. **This only ever
accepts more.** Plain `format: email` stays ASCII-only, pinned from the other side: a document that
writes `email` and gets Unicode has lost the distinction it asked for.

**The corpus advertised a UUID it would itself refuse.** `00000000-1111-2222-3333-444455556666` under
`format: uuid` has `3` where RFC 4122 allows only 8/9/a/b in the variant nibble, and it appeared six
times — copied verbatim into the generated docblocks, so the package printed to every reader a value
`DtoValidator` rejects. Replaced with `00000000-1111-4222-8333-444455556666`.

Rather than fix six lines and move on, a test now walks the corpus and validates every `example`
against the schema that states it — the corpus grows, and an example is exactly the kind of value
nobody runs through a validator by hand. It was checked against the old value first: it reports all
six.

**The corpus now declares the parameter styles.** `OpenApiExamples/test.yaml` carried none of
`style`, `explode`, `deepObject`, `allowEmptyValue` or `allowReserved`, so what the generator emits
for them was never snapshotted — and the tests that did cover them handed ready-made arrays to the
`Request` constructor rather than parsing a URL. Between those two gaps, `?ids=1&ids=2` was refused by
every release up to 2.15.26 with nothing to notice it.

Two paths were added: one query operation carrying all of it at once (including a `content:
application/json` parameter and a header array), and one path operation for `matrix` and `label`. The
corpus grew by three classes in every mode, purely additive — no existing line of any snapshot moved.
Two request-level tests drive the emitted metadata off one real URL, so the snapshot pins what the
generator WRITES and the tests pin that it WORKS. Nothing was broken: every style passed on the first
run.

Gates: 1733 tests (up from 1706 before this release), phpstan / phpcs / cs-fixer clean. The snapshots
grow by the new corpus paths; apart from that the diff is 36 lines, and every one of them is that
example value.

## 2.15.27 — 2026-09-04

- a query array in OpenAPI's DEFAULT serialization (`?ids=1&ids=2`) is accepted
- `true` / `false` in a subschema position mean what JSON Schema says they mean
- an empty DTO encodes as `{}` through `DtoNormalizer`, not `[]`
- `oneOf` no longer reports two matches as none
- the source waterfall, the conditional annotation walk and the collection entry checks are measured

Three fixes from one review, all of them the same shape: something the document is allowed to say,
which this package read and then dropped. None changes a generated class — the emitted output is
byte-identical in all five modes, and the golden snapshots did not move.

**`?ids=1&ids=2` is a query array again.** `style: form, explode: true` is what OpenAPI applies to a
query array when the document says nothing else, and it puts each element under its own copy of the
key. PHP does not keep the repeats: `$_GET` — and `$request->query`, which reads it — is built the way
`parse_str()` builds it, where the last occurrence wins, so the value arrived as the string `"2"` and
the cast reported `param "ids" expects array, got string`. Only PHP's own `?ids[]=1&ids[]=2` spelling
arrayified, and that spelling is a PHP convention no OpenAPI document can state — so a client
generated from the very same spec sent the documented form and got a 400.

The repeats are still in the raw `QUERY_STRING`, and they are read back from there for exactly one
shape: an array-typed parameter, read from the query, with no delimiter to split on. Everything else
keeps the behaviour it had, and each exclusion is a test:

- a SCALAR keeps `parse_str()` semantics — `?page=1&page=2` is 2. The document declared one value and
  cannot say which repeat was meant; collecting them would hand an array to an `int` cast and turn a
  request that always worked into a type error;
- `?ids[]=1&ids[]=2` is already an array by the time it arrives, and is not collected twice;
- a delimited style carries its elements in ONE value: `form`+`explode: false` (comma),
  `spaceDelimited`, `pipeDelimited` are split, exactly as before;
- `deepObject` and maps arrive through the bracket spelling and are left alone.

A single occurrence is a one-element array and `?ids=` is the empty one, both of which follow from the
style rather than from a special case. Decoding matches `$request->query`, so `+` is a space
(`?tags=a+b` is one element `a b`) while `%2B` stays a literal plus — deliberately unlike the raw view
`allowReserved` needs.

**Why no test caught it:** the one test for `explode: true` handed `['p', 'q']` to the `Request`
constructor — a query array PHP would never have produced from the documented URL. It tested the cast
and could not see the parse. The new tests build every request from a URI string, and the golden
corpus's blind spot is recorded in the todo: `OpenApiExamples/test.yaml` declares no `style`,
`explode`, `deepObject` or `allowEmptyValue` at all.

**A boolean is a schema.** JSON Schema lets `true` and `false` stand where an object schema stands:
`true` accepts every value, `false` accepts none. Every reader here tested `is_array()` first, so the
boolean was silently dropped and the keyword carrying it did nothing at all:

```yaml
tuple:
  type: array
  prefixItems: [{ type: string }, { type: integer }]
  items: false        # closed the tuple in the document, closed nothing in the code
```

`['a', 1, 'extra']` was accepted. So was a property forbidden with `properties: {x: false}`, and
`contains: false`, `not: true`, `if: true`, `allOf: [false]`, `patternProperties: {'^x': false}`,
`propertyNames: false`, `dependentSchemas: {a: false}`. One case failed in the STRICT direction, which
is the worse half: `anyOf: [false, true]` refused a value its `true` branch accepts.

The fix is one rewrite at the entry every schema level already passes through, rather than ten
separate ones: `true` becomes the empty schema, and `false` becomes `not` of the empty schema — which
is exactly "no value satisfies this", since the inner schema accepts the value and `not` then rejects
it. Every reader below sees a shape it already understood. `additionalProperties` and `unevaluated*`
are untouched: the boolean is their ordinary spelling and they always read it.

A document that wrote `false` never mentioned `not`, so the sentence does not either — it reads
`field.1 is not allowed by the schema`, and a real `not` keeps its own wording. **A payload that was
accepted only because the boolean was dropped is now refused**; that is the point, and it is the same
kind of tightening as the `uniqueItems` canonicalisation in 2.15.18.

`oneOf` came out of this correct too. `[true, true]` matches twice and used to report `does not match
any oneOf branch` — the opposite of what happened. It now says `matches more than one allowed oneOf
branch`.

**An empty DTO encodes as `{}`.** `toArray()` returns the honest PHP view, and an empty one is `[]`,
which `json_encode()` writes as an ARRAY where the schema promised an object. The emitted
`jsonSerialize()` has cast that case since it was written; `DtoNormalizer` did not, so a DTO whose
every property was optional and absent went out as `{}` from `$dto->toJson()` and as `[]` from the
normalizer — and the normalizer is the documented path for a response body. Both now agree, through
one private encoder that owns the rule. `toArray()` is unchanged and still returns `[]`: the array
view is not wrong, the ENCODING of an empty one was.

**Three unmeasured paths, now measured** — no behaviour changed, all three were verified correct
before the tests were written:

- the source waterfall in `resolveRawRequestValue()` — path, body, files, query, form — had never
  executed. It exists twice (inlined for a plain-body class, and there for everything else), and a
  GENERATED parameter class binds every property, so the resolver always returned from its first
  branch. A hand-written DTO with a PARTIAL `getParameterSources()` is the shape that reaches it, and
  the files-before-query precedence is pinned on that route too — it was once fixed in the resolver
  alone and the measurement did not budge, because nothing ran it;
- `if`/`then`/`else` in the unevaluated bookkeeping: a conditional owns what the branch it took
  owned, and a FAILED `if` owns nothing. Four combinations, items and properties;
- `deserializeCollection()`'s two entry checks — the media type must be JSON, the text must parse.

Gates: 1704 tests (up from 1666), phpstan / phpcs / cs-fixer clean, generated output unchanged in all
five modes.

## 2.15.26 — 2026-09-03

- the generated DTO's own `toJson()` and `__toString()` stop escaping slashes — the encoded string changes
- an array adder no longer re-raises a presence flag the constructor already pinned

2.15.17 stopped `DtoNormalizer::toJson()` escaping forward slashes and called that method "the
outlier". It was not the only one. The DTO template emits its own `toJson()` and `__toString()`, and
both kept `json_encode()`'s default, so the same DTO encoded two different strings depending on the
route out:

```php
$dto->toJson();                 // {"url":"https:\/\/example.com\/a"}
(new DtoNormalizer())->toJson($dto);  // {"url":"https://example.com/a"}
```

Both are valid JSON and decode identically; only the emitted STRING differed, and it differed
between two methods that a caller reasonably expects to agree. They now pass
`JSON_UNESCAPED_SLASHES` like everything else in the package — the normalizer, `DtoValidator`, the
emitted query-string builders, the generated doc examples — and the standalone enum's `toJson()` with
them. **Anything matching on the escaped spelling of `$dto->toJson()` or `(string)$dto` from 2.15.25 or
earlier needs updating**; the decoded value is unchanged.

The drift had a cause worth naming: the test written in 2.15.17 covered the normalizer only, so the
two template methods were free to stay behind. It now asserts all four exits — `toJson()`,
`validateAndNormalizeToJson()`, `$dto->toJson()` and `(string)$dto` — on one DTO.

**The array adder's flag guard is emitted only where the flag can still be false.** Every array
property gets `addItemToX()`, and it ended with

```php
if (!$this->xInRequest) {
    $this->xInRequest = true;
}
```

For a REQUIRED property the constructor assigns that flag `true` unconditionally, so the branch could
never be taken — dead code in every generated DTO carrying a required array, and a reader has to
reconstruct the constructor to know it. The template now asks the renderer
(`presenceAlwaysTrue`, mirroring the three-way branch in `resolveConstructorParameterData()`) and
emits the guard only for a property whose flag really can still be false at add time: one carrying the
`UnsetValue` sentinel, or an optional path/query/header/cookie parameter with a default, where the
deserializer flips the flag. Across the golden corpus that is 12 adders losing the branch and 23
keeping it. No behaviour changes — the flag ends up true either way.

## 2.15.25 — 2026-09-03

- seven deserializer messages join the shape the other messages have had since 2.15.6
- the discriminator type message reads as a sentence, not as a PHP type union

`DtoValidator::finalizeMessage()` says the full stop is unconditional, and 2.15.6 applied that to
everything the validator writes. Seven messages built inside the deserializer never passed through it:
an unparsable date, an unparsable date-time, an empty date, a nested DTO handed a scalar, and the two
discriminator failures. They are not a separate list — `hydrateFast()` rethrows whatever the cast
closure collected, joined by newlines — so ONE response could read

```
param "count" expects int, got string.
param "begin" expects a date in Y-m-d format (e.g. 2026-03-10), got "nonsense"
```

with the shape changing between two lines about the same body.

They go through the one exit now. It is applied where the sentence is WRITTEN, next to
`expectsTypeMessage()` which has always done it, rather than at the throw in `hydrateFast()`: that code
is emitted into the DTO, and a generated DTO owes nothing to the validator. A message opening with
`param "` keeps the spelling the document chose — `finalizeMessage()` capitalises only a sentence that
starts with an English word.

`param "x" expects string|int discriminator value, got array` also became
`expects a string or int discriminator value, got object.` — the old spelling read as a type union
lifted out of the code rather than as a phrase, and `array` was the wrong word for a decoded JSON
object anyway.

A payload-level test pins the shape mechanically: every line of every deserializer message must end in
a full stop, asserted across seven failure kinds, so the eighth such message cannot slip out
unfinalised. Nothing else changes — the same failures, the same fields, the same order.

## 2.15.24 — 2026-09-02

- an `allOf` child hydrates its inherited array items and tracking flags

The deserializer reads the item type of an array off the docblock of the PROPERTY, and looked it up
with `ReflectionClass::hasProperty()` — which does not see a private property of a parent. Every
generated property is private, and an `allOf` child extends the class its composition resolved to, so
on such a child the inherited properties were invisible. Two consequences, both silent:

- the elements of an inherited array were handed to the constructor exactly as `json_decode()`
  produced them — a `string` where the DTO declares a backed enum, a `stdClass` where it declares a
  nested DTO, a `string` where it declares a date-time. The declaration promised one thing and the
  property held another, and the failure surfaced later, in consumer code that trusted the type;
- the `…InRequest` / `…InPath` / `…InQuery` flag property was not found either, so it was never reset:
  `isXInRequest()` answered TRUE for a field the payload never carried. That is the more dangerous
  half — an absent field reported as sent.

An EMPTY array hides all of it, which is how this passed a test suite and failed on a stand.

The lookup now walks the class hierarchy (`findPropertyInHierarchy()`), and the four places that
needed it use it: `resolveArrayItemType()`, `resolveNestedArrayItemType()` (the second level of
`array<array<T>>`), `resolveTrackingFlagPropertyName()` and `resolveReflectionProperty()` — the last
one because `getProperty()` on the child THROWS for an inherited private property, so fixing only the
flag name would have turned a wrong answer into a `ReflectionException`. A `ReflectionProperty` taken
from the declaring class reads and writes the value on an instance of the child unchanged.

An inherited docblock is also qualified against the class that DECLARES the property rather than the
one being deserialized: a short type name resolves through the imports of the file it was written in,
which is the parent's file when the base came from another namespace.

This is a RUNTIME fix: upgrading the package is enough, the generated DTOs need no regeneration.

## 2.15.23 — 2026-09-02

- a generated enum no longer carries the two identity alias rows

DTOs stopped emitting `$aliases['id'] = 'id'` in 2.15.20 — an alias that renames nothing is a line that
says nothing, every reader spells the lookup `$aliases[$name] ?? $name`. Enums kept theirs: every
runtime-mode enum declared `['name' => 'name', 'value' => 'value']`, the same two dead lines on each
one.

`getAliases()` now returns `[]` there too. The METHOD stays — `GeneratedDtoInterface` declares it — and
the normalized output does not move: `name` and `value` are the keys `getNormalizationMap()` gives, and
the aliases were never what produced them. Standalone enums (symfony, laravel, laravel-data, yii3) never
had the method at all.

## 2.15.22 — 2026-09-01

- a `oneOf`/`anyOf` whose branches disagree about the wire shape is no longer reindexed

`toArray()` decided "this is a list" from the PHP type, and the PHP type cannot carry that decision for
a union: every generic branch widens to `array` before the branches fold into one, so
`anyOf: [{type: array}, {type: object}]` comes out a bare `array` — the same spelling a plain list has,
while `isMap` only recognises `array<string, V>`. Such a property fell through to the list branch and
was written with `array_values()`, which erased the keys of the map form: `{"a":"Alpha"}` went out as
`["Alpha"]`.

Neither cast is right for both branches — `array_values()` breaks the map, `(object)` breaks the list,
and only the value knows which one it is — so a union that admits a non-array branch is now written RAW,
and `json_encode()` reads the shape off the value: string keys make a JSON object, sequential keys a
JSON array. A union whose branches ALL say `type: array` is still a list and is still reindexed;
`type: array` and `additionalProperties` maps are untouched.

The branch shapes are read off the SCHEMA, not the resolved type: `type: [array, object]` (OAS 3.1),
`allOf: [{oneOf: […]}]`, a nested union and a local `$ref` to an array alias all resolve. A branch whose
shape cannot be established — an external `$ref`, a `$ref` cycle — counts as non-array, which is the
safe side: pass-through can only lose a reindex, never a key.

## 2.15.21 — 2026-09-01

- a temporal-item list is reindexed on the way out, matching every other list

`toArray()` has reindexed list properties with `array_values()` since 2.15.13, so a list with holes
never encodes as a JSON object. An array of dates or date-times was the exception: the value goes
through the formatting getter (`getDates()`, `getTimestamps()`, …), and `toArray()` used that result
directly — `array_map` preserves keys, so holes survived.

The getter still returns the array as `array_map` produces it; `toArray()` applies `array_values()`
to the result before putting it in the payload, the same way it handles every other list.

## 2.15.20 — 2026-09-01

- a body-only class no longer carries four empty parameter maps
- `getAliases()` no longer lists the properties it does not rename
- `jsonSerialize()` builds nothing of its own, and stops disagreeing with `toArray()`
- a second `DtoDeserializer` validates with its own validator again

`getParameterSources()`, `getParameterStyles()`, `getParameterAllowReserved()` and
`getParameterAllowEmptyValue()` were emitted on every class, returning `[]` on the great majority of
them: a class whose properties all come from the body has nothing to say about query styles. Fifteen
lines each, four each, fifty classes in the demo corpus alone.

They are simply absent now where they would be empty, and nothing downstream notices: the deserializer
looks them up through `is_callable()` and falls back to `[]` when the method is not there, which is the
same value it read before. A class that EXTENDS or IS EXTENDED keeps all four, because a child's
`parent::getParameterSources()` needs something to reach — that one is measured rather than assumed, the
corpus's discriminated unions and a plain `allOf` base having failed loudly before the rule accounted
for them.

`getAliases()` went the same way, one row at a time. An alias that renames nothing is a line that says
nothing — every reader spells the lookup `$aliases[$name] ?? $name`, so `$aliases['id'] = 'id'` and no
entry at all are the same answer — and the demo corpus carried 119 of those against a single real
rename. The identity rows are gone; the METHOD stays even when the map comes out empty, because unlike
the four above it is declared on `GeneratedDtoInterface` and omitting it leaves every DTO abstract. That
one is measured too: the first attempt to drop it made the whole corpus fatal on load.

`jsonSerialize()` used to carry its own copy of the property loop, and the copy had fallen behind:
`toArray()` reindexes a list with `array_values()` and `jsonSerialize()` did not, so a list with holes
went out of `toJson()` and `__toString()` — the paths that actually reach the wire — as a JSON object
instead of an array. It calls `toArray()` now and adds only the one fact PHP cannot hold, that an object
with nothing to write is `{}` and not `[]`. One builder cannot drift from itself.

**Runtime output is 11% smaller**: 18 513 lines to 16 444 for the demo corpus.

Last, the deserializer's fast path cached the wrong thing. It kept the CASTING CLOSURE per class, and
that closure is bound to the `DtoDeserializer` that built it — so a second instance, constructed with a
different validator, silently validated through the first one's for every class the first had already
seen. A host swapping in a stricter validator got the lenient answer. What is genuinely per-class — the
hydrator check and the parameter-name map — is still cached; the closure is rebuilt per call, which is
not what the original measurement was about.

Emitted blank lines are also normalized once, centrally, rather than per template. A conditional block
that emits nothing still leaves its separator behind, and chasing that whitespace tag by tag is how one
gets fixed and the next four appear — the tail of this change produced three such rounds. Two mechanical
rules now run over every generated file after rendering: never two blank lines in a row, never a blank
line before a closing brace. They are exactly what `EmittedCodeSpacingTest` asserts.

## 2.15.19 — 2026-09-01

- the emitted code had four spacing defects, none of which any build could see

`public function __construct() {}` was followed immediately by
`public static function getDiscriminatorPropertyName()`, with nothing between them. The separating line
was emitted only when the class had properties to declare, and an abstract base whose members all live
in its variants has none — so exactly the class that needs the least code came out misformatted.

It shipped in the golden snapshots from the day the feature landed, and no build ever objected: `composer
cs` reads `src/` and `tests/`, and nothing at all reads the code this generator WRITES.

That absence is the real defect, so the corpus was put through PSR-12 to see what else it had been
hiding. Three more, in four modes:

- **a blank line before a closing brace inside a method**, in every mode carrying the shared interpreter
  (Symfony, Laravel, laravel-data, yii3): its sections are joined with a blank line between them, and one
  section was nothing but the brace closing the block above it, so the separator landed inside the block.
  Six occurrences in yii3 alone.
- **a `use function` group running straight into the class docblock**, on every Laravel file importing a
  function — thirteen of them. Inserting the group consumed the blank line the template had written and
  never put one back.
- **an empty constructor spread over three lines** — `__construct(\n) {` — in Laravel and laravel-data,
  where PSR-12 wants `__construct()`.

With those fixed the emitted corpus reports **zero** PSR-12 errors in runtime, Symfony, laravel-data and
yii3, and one in Laravel: a `match` expression written on a single line inside a closure, which is a
formatting choice about generated expressions rather than a stray character, and is left alone.

The rules that were actually broken are now checked on every run. The snapshots ARE the emitted code,
byte for byte, so the checks read them — no generation, no fixtures, no sniff configuration, all five
modes at once: no member may follow a closing brace without a blank line, no blank line may sit before a
brace closing something inside a method, and no import group may touch what follows it. Run against the
snapshots as they were before this release, they report 6 and 13 offences respectively.

## 2.15.18 — 2026-08-31

- a JSON body under `application/*+json` was never read
- a `discriminator` without `mapping` refused to generate
- Laravel reported one duplicate twice
- a relative `$ref` in `allOf` broke yii3 generation
- `type: [string, object]` generated a file PHP refuses to load
- an empty schema (`{}`) was treated as an absent one
- `uniqueItems` missed a duplicate written in another key order
- an `integer` bound lost precision past 2^53
- an uploaded file was shadowed by a query string of the same name
- `format: uri` refused valid URNs

A second review arrived, and unlike the first one every finding it made held up: eight were checked
against the code, eight were real. What follows is what each one cost and what it costs now.

**A PATCH endpoint could be entirely dead.** The body was read only when the `Content-Type` contained
`application/json`, so `application/merge-patch+json` — RFC 7396, what a PATCH usually sends — decoded
to nothing and every required property came back "not found in request". `application/hal+json` and any
vendor `+json` type behaved the same. `DtoValidator` already had the right rule for `contentMediaType`;
the deserializer now shares it rather than carrying a second one.

**`type: [string, object]` emitted a compile error.** It produced `public readonly string|mixed $v`, and
PHP refuses `mixed` inside a union, so the generated file could not be loaded at all — not a missed
check, a fatal. A member that maps to nothing narrower now collapses the whole union to `mixed`, which
already admits every other member. The unions that are legal keep their narrow form.

**`{}` is a schema, not a hole.** It decodes to an empty PHP array, and three guards read that as "the
keyword is absent": `items: {}` marked no index as evaluated, so `unevaluatedItems: false` cut a valid
array; `contains: {}` matched nothing, so `minContains` could not be met; `additionalProperties: {}` left
extra keys unevaluated for `unevaluatedProperties: false` to reject. All three measured, all three fixed,
including the twins inside the evaluated-set collection.

**`uniqueItems` compares content, not key order.** `[{"a":1,"b":2},{"b":2,"a":1}]` was accepted, because
the fingerprint was the item encoded as it arrived. Objects are canonicalized before comparison now, at
any depth; a LIST is left alone, because there order IS the value. The test that had asserted the old
behaviour — "object fingerprints are order-sensitive" — was codifying an implementation detail, and now
states the rule with the list case beside it.

**An integer bound is exact again.** Every value was cast to float first, and `9007199254740992` and
`9007199254740993` are one float, so `maximum: 9007199254740992` accepted the value above it. The
comparison stays on integers while both sides are integers.

**A query string no longer shadows an upload.** `POST /upload?avatar=ignored` with `avatar` in the
multipart body handed a `string` to a property typed `UploadedFile`. Files come before query now, and
only for files — a query value still beats a form field, because for a scalar the document cannot say
which was meant, while a query string is never an upload. The swap had to be made in two places, the
resolver and the inlined fast path, and the measurement did not move until both were done.

**`format: uri` accepts URIs that are not URLs.** `urn:isbn:…`, `urn:uuid:…`, `mailto:`, `tel:` were
refused by the URL filter. A scheme-only branch accepts them; anything with an authority still goes
through the filter, so `http://[` stays refused rather than slipping in behind the new rule.

**`uniqueItems` is one message again in Laravel mode.** It was emitted as Laravel's `distinct` rule, and
that rule is right about WHETHER and wrong about HOW MANY: it reports once per offending element, so one
duplicated pair produced two `validation.distinct` messages where every other mode reports the array's
single violation once. Measured on scalar, union-valued and object items — the object case already
belonged to the interpreter, because `distinct` cannot compare objects, so the keyword had two owners
depending on the item type. It has one now, in every mode, with the same sentence. The cost is the native
translatable string for the scalar case, and it is the right trade: a rule that miscounts breaks the
invariant every `InterpreterMessageParityTest` case exists to protect. The test case moved with the
keyword — out of "the rules alone must reject this" and into "the interpreter enforces what rules
cannot".

Two more of the review's findings were measured and fixed in the same release. A `discriminator`
**without** an explicit `mapping` used to stop generation dead — `Discriminator mapping must be a
non-empty map` — although OAS says the implicit value for each member is the schema NAME its `$ref`
points at, which is how most documents are written. The implicit map is built from the union's members
now; an explicit mapping still wins, and a hand-written empty one is still an error.

And the flag that says "nothing materializes here, keep the composition" was lost one hop into
`contentSchema`, `not`, `if`/`then` and `contains`: the four modes sharing one constraint filter emitted
`{}` for a branch carrying `required` and a bound, while runtime kept it. Measured per keyword, threaded
through, pinned by `ValidationParityTest`.

**A relative `$ref` inside an `allOf` now resolves against the file that WROTE it**, in every mode.
`sub/child.yaml` naming `../common/base.yaml#/…` means a sibling of `sub/`; yii3 mode resolved it from
the ROOT document and generation died with `Referenced OpenAPI file not found`. That one is a regression
this project introduced in 2.15.12, in the helper that merges an `allOf` class schema, and it stayed
invisible because no fixture had three files. It has one now, driven through all five modes.

Two findings did not reproduce and are recorded rather than "fixed": the type-kind cache storing
`unknown` (a real autoloader is what `class_exists()` triggers, so the entry is never written for a
loadable class) and two deserializer instances sharing a cached closure (both answered identically).
Reproducing either needs a setup no application has by accident.

One finding could not be fixed and says so in the code: `uint64` at its own boundary. Its maximum and the
first value past it are the same double after `json_decode()`, so a guard that refuses the boundary
refuses a legal value. Both directions were tried; the boundary is accepted, and a field needing the
exact range belongs in a `type: string` with a `pattern`. `int64` has no such gap.

## 2.15.17 — 2026-08-31

- `toJson()` no longer escapes slashes — the encoded string changes
- three limits an external review found are now written down
- two suspected defects measured and pinned as correct behaviour

Nothing changes about what a payload is accepted or refused for; one thing changes about how an accepted
one is ENCODED, and it is the first bullet. This release answers a code review by
checking each of its findings against the code and then writing down what is true, because a limit a
reader cannot see is indistinguishable from a bug.

**`uri-reference` is no stricter than whitespace.** A reference may be relative, so `not_a_uri` and
`###` are legal and accepted — any conforming validator accepts them. What the check does not do is
parse the grammar: `%zz` and `http://[` pass here while the stricter `uri` refuses both. The asymmetry
was documented for `uri`/`iri` and not for the reference forms; it is documented now, and pinned from
both sides by `DtoValidatorTest`.

**`toJson()` stopped escaping forward slashes.** A URL now reads `https://example.com/a` where it read
`https:\/\/example.com\/a`. Both are valid JSON and decode identically, and the first instinct was to
document the escaping rather than change it — until the codebase answered the question: `DtoValidator`,
the emitted query-string builders and the generated doc examples all pass `JSON_UNESCAPED_SLASHES`
already, so this one method was the outlier, not the convention. No test or snapshot depended on the
escaped spelling. **Anything matching on the encoded STRING from 2.15.16 or earlier needs updating**; the
decoded value is unchanged, and `validateAndNormalizeToJson()` follows the same rule.

**The static per-class caches are safe without locking**, and the reason is idempotence rather than a
mutex: every entry is derived from the class alone, so two coroutines racing on the first request for one
class compute and store the same value. `DtoValidator` said so already; `DtoDeserializer`, which holds
more of them, did not.

Two smaller notes are answered where the code is, not in a changelog: `contentEncoding: base64` accepts
the empty string (empty content is validly encoded as nothing — pair it with `minLength: 1` when the
field must carry something), and the yii3 renderer's namespace field now states its invariant, because
the review was right that a new caller of `yii3Lib()` forgetting to set it would silently stop finding
name collisions. Two other findings needed nothing: the Request attribute mirroring already documents
that it never overwrites an existing attribute, and the narrow `ReflectionException | Error` catch
already says which failures are artifacts of a constructor-less instance and which propagate.

Two review findings turned out not to be defects, and both are now tests rather than assurances.
`multipleOf` holds at any scale — the tolerance is on the ratio, so `1e-10` behaves exactly like `0.5`.
A collection error carries ONE `Element N:` prefix however deep the violation sits, because the inner
half of the sentence is a dotted path rather than a second prefix. The third, a "dirty generation state"
risk, was measured across two documents from one Command instance with identical output either way; the
render state is cleared anyway, as hygiene next to the Symfony reset that already existed.

## 2.15.16 — 2026-08-31

- a `$ref` under ANY applicator was checked by nothing
- runtime mode never checked what a document says about the OBJECT

`not` was held back on purpose the release before: an empty subschema matches
everything, so a dropped `not` accepts what it should reject — while a wrongly inlined one would reject
what it should accept, and being wrong that way costs valid requests rather than silent passes. Measured
before it was added: `not: {$ref Forbidden}` accepted the very payload the reference forbids, on a
property and under a container alike, while the same subschema written inline refused it. The VALID
payload was accepted in all four cases, which is what said the inlining cannot overshoot here — and an
unresolvable `$ref` is still left alone, because the inlining only ever replaces a reference it resolved.

Sweeping the rest of the vocabulary then found the same loss in five more keywords: `if`, `then`, `else`,
`dependentSchemas`, `patternProperties` and `propertyNames` all dropped the reference and the keyword
with it. They are walked now too, so a `$ref` under ANY applicator carries what it names.

`if` is the one worth reading twice. An empty condition matches EVERYTHING, so before this the choice was
between `then` applying to every value — a false rejection, which is why the conditional used to be
dropped outright — and no conditional at all. With the reference resolved the condition is real: `then`
fires where the document says and nowhere else. The regression test that had codified the old workaround
by asserting the ABSENCE of the `if` key now asserts the behaviour it was protecting, from both sides.

**Runtime mode had one schema-level slot and it carried the closed-object flag alone.** Everything else a
document states about the object as a whole — `minProperties` / `maxProperties`, `dependentRequired`,
`dependentSchemas`, `not`, `propertyNames`, `patternProperties`, a top-level `if` / `then` / `else` — was
emitted nowhere and checked by nothing, while Symfony and yii3 refused the same payloads. The slot now
carries them, and both entrances ask: the deserializer of the RAW body, and `validate()` of a DTO built
by hand, which never passed through the deserializer. `properties` and `required` stay out of that slot
by construction — the per-property map and the required flags already own them — so one violation is
still one message.

**All five modes answer now, and the last two took their own shapes.** Laravel and laravel-data enter
their interpreter per property, so the object's own rules ride in the same map under a reserved key that
no payload can carry — `withValidator()` skips it in the loop and runs it against the whole payload
instead. The pass is emitted only where a document states something object-wide, so every other class
stays byte-identical; the golden diff is one block per mode.

Symfony carried three of the four measured keywords and lost `minProperties`: on a PROPERTY that one
becomes `#[Assert\Count]`, so the interpreter drops it to avoid doubling — and at the class level there
is no attribute to take over, because `Assert\Count` measures an array-typed value rather than the DTO.
It is kept for the class schema alone, which is where nothing else can assert it.

`properties` and `required` stay out of the object-wide set in every mode by construction: the
per-property map, the required flags and Laravel's rule map already own them. `ValidationParityTest`
holds one case per keyword across all five modes, so a mode drifting back to silence fails rather than
passes.

## 2.15.15 — 2026-08-31

- `then` and `else` carrying `properties` checked nothing

A generated DTO validates its own fields against its own constraints, so the enclosing schema strips the
`properties` RULES before re-checking the value — without that, every message arrives twice. The strip
was applied to a CONDITIONAL branch as well, and there it is wrong: `then` and `else` are rules the
parent applies on top of the class, and the class has never heard of them. Measured:
`then: {properties: {code: {minLength: 7}}}` accepted `"short"`, while `then: {required: [code]}` —
which the strip leaves alone — had been enforced all along, which is why the gap looked like support for
the keyword rather than the absence of it.

Only runtime mode was affected; the other four already enforced it, and `allOf`, `anyOf`, `oneOf` and
`dependentSchemas` were right before this change. All six branch kinds are now asserted side by side, so
a future fix that quietly accepts less shows up as a failure rather than as silence.

**A limit is now documented rather than implied.** A conditional written on a PROPERTY is enforced in
every mode; written at the TOP LEVEL of a component, `if` / `then` / `else` is carried into the
constraint map by Symfony and yii3 only — runtime, laravel and laravel-data accept the object unchecked.
Measured in all five modes. The neighbouring object-wide keywords (`minProperties`, `dependentRequired`,
`not`) are emitted just as unevenly at that level, only yii3 carrying all of them, and their enforcement
per mode is not yet measured — so the row says that rather than implying a clean answer. Workaround:
state the rule on the property, or nest the object one level.

## 2.15.14 — 2026-08-31

- a `$ref` under `contains` / `prefixItems` / `unevaluatedItems` was checked by nothing
- `unevaluatedItems` as a schema is enforced, not only as `false`

Three applicators describe a value nothing materializes for: no property to type, no class to write. A
`$ref` under them was therefore left to the scrubber, and dropping it dropped the whole KEYWORD — a
subschema that extracts to `[]` matches everything, so `contains` stopped requiring, `prefixItems`
stopped constraining the position and `unevaluatedItems` stopped guarding the tail. Measured against the
identical document with the subschema written INLINE, which refused what the `$ref` spelling accepted.
This is the 2.15.6 union-branch bug and the 2.15.11 `allOf` bug in a third spelling, and unlike `allOf`
it is not confined to containers: nothing materializes for these keywords at any level.

`not` is deliberately left alone. An empty subschema matches everything, so a dropped `not` accepts
where it should reject — but an inlined one would reject where it should accept, and being wrong there
costs valid requests rather than silent passes. It gets its own measurement.

**Symfony, Laravel, laravel-data and yii3 needed a second fix.** The interpreter they share read
`unevaluatedItems` only in its `false` spelling — "no extra items allowed" — and ignored the SCHEMA
spelling entirely, which is the one a document uses to type the tail after `prefixItems`. It was carried
in the emitted constants and read by nothing, so every item past the prefix was accepted whatever it
held. Runtime had always read both; now all five agree, per keyword, pinned by `ValidationParityTest`.

## 2.15.13 — 2026-08-31

- a list with gaps in its PHP keys was written as a JSON object

`type: array` promises an array on the wire and says nothing about PHP keys — but `json_encode()` does:
hand the constructor the result of an `array_filter()` and `[0 => "a", 2 => "c"]` goes out as
`{"0":"a","2":"c"}`, an object where the document said list. `validate()` has always reported this
(`field "tags" must be a JSON array (list with sequential keys)…`), so a consumer who validates was
never in the dark — but one who only serializes had nothing to notice.

The emitted `toArray()` now reindexes a property declared as a LIST. It is unconditional rather than
opt-in, because for `type: array` the keys are never part of the contract, and an opt-in keyword would
have left every document that does not know about it emitting the broken form. A MAP is untouched:
`additionalProperties` makes the keys the data, and both halves are asserted side by side.

Nothing is silenced. `validate()` reads the property, not this view, so a payload assembled with holes
is still reported — the wire form is corrected, the mistake is still named.

Two modes emit their own `toArray()` and both got it: runtime and laravel. Symfony, laravel-data and
yii3 serialize through their framework or library, which this generator does not emit, so the same
document in those modes still depends on what that serializer does with a keyed array.

## 2.15.12 — 2026-08-31

- yii3: a class written as `allOf` asserted nothing at all

`Cat: {allOf: [$ref Pet, {required: [meow], …}]}` is how a document spells a class with a parent, and
the generator has always read it that way for SHAPE: `analyzeSchema()` merges the inline branches, so
`Cat` is emitted carrying `$meow` and extending nothing it should not. The CONSTRAINT path read the raw
schema instead, where the only top-level keyword is `allOf` — which the yii3 interpreter does not read.
The class came out with no constraints at all, so a payload missing `meow` was accepted, and so was one
missing the parent's `name`. The other four modes reported each once; this was measured against them.

The constraint path now sees the same object the class is: inline branches merged, and a `$ref` branch
resolved and merged too, so a parent's `required` is asserted for the child that inherits it. It does
not double-report, and the reason is the pruning that was already there — `minLength` on an inherited
property is covered by the emitted native rule and subtracted, so what reaches the interpreter is the
`required` list no rule expresses. One violation, one message, measured per case.

Only yii3 changed: `runtime`, `symfony`, `laravel` and `laravel-data` snapshots are byte-identical, and
in yii3 exactly the six `allOf`-shaped classes of the corpus gained their checks.

A WRONG TYPE inside such a class is still accepted in yii3, and that is the framework, not this: the
hydrator's `PhpNativeTypeCaster` turns `5` into `"5"` before any rule runs. It is declared for every
scalar case in `ValidationParityTest` and pinned again here.

## 2.15.11 — 2026-08-28

- `items: {allOf: [...]}` was checked by nothing, in every mode
- Symfony's interpreter learnt `allOf`; Laravel stopped repeating what its rules already say

`allOf` was the one composition keyword the inlining skipped, on a rule that reads reasonably: a
single-`$ref` `allOf` is how this generator spells inheritance, and that ref DOES become a class which
checks itself. Measured, the rule holds on a PROPERTY and inside a MAP, and fails under `items`: there
the value collapses to a bare `array`, no class is written for the item, and the emitted constraints
were `['type' => 'array']` and nothing else. `required`, every bound, and every level below them were
accepted in silence, while the identical chain spelled with `oneOf` was refused. Branches are walked
now under the same guard as a union branch — only where nothing materializes — so inheritance on a
property is untouched.

Symfony needed a second half: its emitted interpreter had no `allOf` at all, so the keyword reached the
generated constants and was read by nothing. It has the section now, and a `$ref` chain under `items`
is refused in all five modes — pinned per level and per spelling by `ValidationParityTest`.

**Laravel says less, not more.** Teaching the interpreter a keyword the rule map also covers is how one
violation becomes two messages, and `bag.test` did report both `validation.string` and
`bag.test must be of type string`. The rule-coverage pruning now descends into `allOf` branches, so a
branch keeps only what no rule expresses — a `required` list, typically — and each violation is
reported once. `InterpreterMessageParityTest` holds that per mode, yii3 included, where a property-level
`allOf` still reports nothing: its constraints never carried the keyword, and that gap is pinned as it
is rather than left to be rediscovered.

## 2.15.10 — 2026-08-28

- the inline ceiling now says so instead of truncating in silence
- the union chain is pinned in all five modes, not just runtime
- both orders of the 3.1 nullable type array are pinned

2.15.9 documented a limit: a `$ref` chain below materialization is inlined five hops deep, and anything
past that is accepted unchecked. Documented is not the same as visible — the generated code does not
mention those levels at all, so a consumer whose document is that deep had nothing to notice. The
generator now warns, once per cut point, naming the `$ref` where checking stops and what it costs.

A recursive schema does NOT warn. It is stopped by the other guard, has no finite inline form to ask
for, and there is nothing for the reader to act on. Measured before the warning was written: across the
demo corpus and the whole test suite the ceiling is reached ZERO times and the cycle guard 107 — which
is the difference between a warning that means something and noise on every recursive document.

The chain fixed in 2.15.8 and 2.15.9 had only ever been measured in runtime mode. Measured now in all
five at the old ceiling, the fourth hop was accepted in silence in every one of them, so neither the gap
nor the fix was ever runtime-specific. `ValidationParityTest` carries a case per level of the chain.

No behaviour changed for `type: ["null", "string"]` — it was already read exactly like
`["string", "null"]`, at the property level and inside a container. It had simply never been pinned:
every test in the repository wrote `null` last. A permission a document may spell two ways is two
chances to diverge later, so both orders now carry a case, in all five modes.

## 2.15.9 — 2026-08-28

- a `$ref` chain under a union branch is checked at every hop, not the first two

2.15.8 moved the border and left it in place: the inlining that carries a `$ref`'s rules into the
emitted constraints counted HOPS, so `A -> B -> C` was checked and `A -> B -> C -> D` was not. Under a
`oneOf` below a container nothing materializes — the property type collapses to `array` — so there is
no class on the path to catch what the constraints miss, and the level past the count passed in
silence. Raising the count would have moved the border again.

What sets it is asking the right question. A hop count was standing in for a CYCLE guard, and the two
are not the same: a chain that names something new at every hop is not a cycle and is now inlined for
as long as it keeps doing so. The guard proper is a per-path count of what has already been inlined,
which unrolls a self-referential component twice and stops — the depth the hop budget gave it, so the
recursive forms in the corpus are byte-identical in four modes and gain a level in the fifth.

That count was tried in 2.15.5 and exhausted memory. The reason is gone: back then the inlining ran on
every re-entry of `extractValidationConstraints()` — once per `oneOf` branch, once for `not`, once more
from the scrubber — and each re-entry started a fresh set, so a recursive component peeled off one more
level per pass. Since 2.15.6 it runs once, in the outermost extraction, and walks the whole tree itself.
Measured on the recursive corpus forms: 12 MB and 0.04s, the same numbers a hop budget gave.

One test had to be rewritten rather than re-expected. `testAUnionBranchUnderAContainerCarriesItsConstraints()`
asserted a SUBSTRING and called it "exactly one level deep" — but the innermost level satisfies that
substring at any depth, so it passed whether the component was unrolled once or ten times. It counts the
unrolls now, and fails at one and at three.

**A hop ceiling remains, at five, and it is now documented.** A count of repeats cannot see the other
runaway shape — an ACYCLIC document that branches, where nothing ever repeats. Measured on three
distinct components per level, each referring to all three of the next, the emitted constraints grow
about 2.9x per level: 70 KB at depth five, 194 KB at six, 568 KB and 68 MB at seven. Five hops is where
that curve is still cheap and deeper than any chain measured in a real document. Past it, values are
accepted unchecked — see "Not generated in any mode" in the support matrix.

## 2.15.8 — 2026-08-28

- a `$ref` chain under a union branch went unchecked past its first hop

2.15.6 taught the branch of a `oneOf`/`anyOf` below a container to carry its `$ref`'s constraints, one
level and no further. One level is enough wherever the chain materializes: `items: {$ref: B}` becomes a
DTO, that DTO runs the same rule for itself, and C is reached the next level down. Under a union branch
below a container nothing materializes — the property type collapses to `array` — so the chain stopped
at B. `A -> B -> C` with `minLength: 3` on `C.code` reported nothing at all for
`{"chain":[{"links":[{"code":"x"}]}]}`, while the same payload through the plain `$ref` chain was
refused. Validation passing where it should fail, in silence.

The one-level stop was not an oversight: a per-path "already seen" set had exhausted memory on a
recursive component in 2.15.5, because the extraction re-enters itself per union branch and each entry
started a fresh set. What replaces it is a BUDGET of two — it counts down along the path and cannot be
refilled by descending, so a self-referential schema still terminates. Raising it further multiplies
work per nesting level, so it moves only against a measured miss.

## 2.15.7 — 2026-08-28

- a container value the schema lets be null was refused
- an object two containers deep is hydrated, not a `stdClass`
- `nullable` alone no longer emits a Symfony interpreter
- a nested item's error path is quoted whole

**A message changed shape.** An error inside a `$ref`ed object two containers deep now reads
`param "tagRows.0.0.id" must be greater than or equal to 5.` where it read `tagRows".0.0.id must be
greater than or equal to 5.` The report moved to the cast that already handles a DTO one level up, and
that one has always quoted the whole path. Anything matching on the old spelling needs updating.

`nullable` on a container value is a permission, and each of the four ways to write it was wrong in its
own way. The 3.0 map value died in the cast with `expects string, got null`, because only `items` was
consulted for the permission and never `additionalProperties`. The 3.0 list declared `array<?string>`
honestly, but the docblock parser split on `|` alone and read `?string` as one unknown name, so the null
came back as `returned null but type is non-nullable string`. The 3.1 list lost its item type outright
and declared a bare `array`, whose items are never checked at all. The 3.1 map declared
`array<string, string>`, forbidding the null the document had just allowed. All four agree now, and a
non-null value of the wrong type is still refused, once.

Hydration reaches two containers deep in all four spellings — list of lists, list of maps, map of lists,
map of maps. `array<array<Tag>>` holds real `Tag` instances; until now it held the `stdClass`
`json_decode()` produced, which is why 2.15.4 had replaced the declaration with the true-but-poorer
`mixed`. Checking already reached that depth in 2.15.5, so what was missing was the typed object, not
the checks. Three containers deep nothing is hydrated and the declaration still says `mixed`. A nested
SCALAR is deliberately left where it was: it is already the value it claims to be, and casting it would
only reword a message consumers have had for three releases.

## 2.15.6 — 2026-08-27

- a `$ref` in a `oneOf`/`anyOf` branch under a container was checked by nothing
- a `$ref` to a CONTAINER component crashed the deserializer, or lost the keys in silence
- one shape for every message: a full stop, and a capital only where a sentence starts
- a map and a list of the same schema now answer alike, `42.0` included
- the docs stopped showing messages the code no longer writes

Two of these came from a real document that a consumer had been running for a year with its response
validation switched off by hand, because the generated checks were unusable on that schema.

**A union branch under a container.** `additionalProperties: {oneOf: [{$ref: Leaf}, …]}` emitted
`['type' => 'object']` and nothing else: every value under it was accepted in silence. The inlining
that turns a `$ref` into constraints walked containers and properties but not union BRANCHES, so the
branch stayed a bare `$ref`, extracted to nothing, and — because one empty branch makes a union
unenforceable — took the whole subschema with it. Branches are walked now, and only where it is true
that nothing materializes: on a PROPERTY an inline union becomes a PHP union type (`Circle|Square`),
the value is a generated DTO and validates itself, so that case is left alone. `allOf` is not walked
either, because a single-`$ref` `allOf` is how this generator spells inheritance and that ref does get
a class.

The first attempt at this exhausted memory on a self-referential component. `extractValidationConstraints()`
re-enters itself once per union branch, once for `not`, and four more times from the scrubber, and an
inlining that ran on every entry peeled one more level off the recursion per pass. It runs in the
OUTERMOST extraction now and walks the whole tree itself, one level per path.

**A `$ref` to a container component.** A component whose top level is `type: array` or a map is a type
ALIAS, not an object — which the property level has known for releases, comment and all. Under `items`
it was named as a class instead, and the two shapes failed differently: `array<StringList>` for a
`type: array` component, where no `StringList.php` is ever written, so a VALID payload died with
`unknown type` and the endpoint could not be called; `array<CountMap>` for a map component, where the
class IS written and is empty, so `{"f":[{"a":7}]}` came back as `{"f":[{}]}` with the keys gone and
nothing reported. Both branches now ask the same resolver the property level asks. A map VALUE that is
such a `$ref` gains the same precision — `array<string, array<string>>` where it used to say `mixed`.

**One shape for every message.** Half of them ended in a full stop and half did not, which reads as a
defect in a list joined behind `DTO validation failed:`. All of them do now. Capitalisation follows the
grammar rather than a blanket rule: `Required parameter "id" not found in request.` is a sentence with
its own subject and takes a capital, while `param "f" expects int, got string.` opens with a subject
LABEL and does not. That distinction is load-bearing — the same messages are spelled `field "f"` in
Symfony mode and, in Laravel mode, as the bare property path, because Laravel keys its error bag by
that path. Capitalising there would rewrite an identifier the document owns: `children.leaves.title`
is not `Children.leaves.title`. The rule lives in one place (`DtoValidator::finalizeMessage()`) and is
applied at each class's single exit, plus once per emitted interpreter packaging.

**A map and a list of the same schema.** `additionalProperties: {type: integer}` emitted a native
`#[Assert\Type('int')]` for its values while `items: {type: integer}` did not, so a map refused `42.0`
and a list accepted it — and JSON Schema 2020-12 §6.1.1 says a zero-fraction float IS an integer, so
the list was right. The attribute is no longer emitted for a SCALAR map value and `type` goes back to
the callback, exactly as in the list spelling; a map of a CLASS keeps its `Assert\Type`, because
nothing else can say "this is that enum". The support matrix said the `42.0` divergence reached map
values; it no longer does, and now says so.

**Docs.** Eleven examples across six files showed messages in the old shape the moment the shape
changed. A `$ref` to a container component is now a row in both depth tables.

Not changed, deliberately: a wrong TYPE inside a container still produces two messages in Symfony mode,
and the second one is Symfony's own — `Assert\Range` applied to a non-number adds "This value should be
a valid number." A hand-written `#[Assert\All([new Assert\Range(min: 5)])]` produces it too, the user's
translations apply to it, and `InterpreterMessageParityTest` has always held that a framework's own
sentences are not ours to overwrite.


## 2.15.5 — 2026-08-27

- a property name with a quote produced PHP that did not parse
- a `$ref`ed object two containers deep was validated by nothing
- one mistake, one message: Symfony reported container items two and three times
- a bound below ten containers deep was enforced by neither half in Laravel mode
- `bin/benchmark` could not find its autoloader in a dist install
- declarations two deep now say what they hold, not `mixed`

Six defects, five of them found by MEASURING the thing the last release had just documented rather
than by reading it. Three had been shipping for releases.

**A quote in a property name.** `it's` is a name a document is entitled to, and both characters that
end a single-quoted PHP literal — the quote and the backslash — were emitted raw in five places. The
generated file did not parse at all, in runtime and yii3 modes; the other three survived by accident.
One value was being escaped four different ways: the full form in a `|replace(…)` repeated
thirty-seven times across the templates, the quote alone in the yii3 ones, `str_replace` in the
renderers, and nothing whatsoever in five literals. There is now ONE spelling — a `php_string` Twig
filter over the `escapeSingleQuoted()` the renderers already used — and `laravelStringLiteral()`, a
second implementation of the same idea, is gone. The corpus gained the names `it's`, `back\slash` and
`both\'s`, so `testEveryGeneratedCorpusFileParses` answers for all five modes at once; the corpus had
held nothing more awkward than camelCase, which is why this was invisible.

**An object two containers deep.** `array<array<Tag>>` was checked by nothing: a value below its
`minimum`, a missing `required` property, even a bare string where the object belonged — all accepted
in silence. Three separate halves were missing, and each only became visible once the one before it
was fixed. The generator now inlines an object `$ref`'s own `properties`/`required` into the emitted
constraints below the level where materialization stops (with a per-path guard, so a self-referential
component inlines once instead of forever). `DtoValidator` gives a plain `stdClass` the array view the
emitted interpreter already took, without which every object keyword was skipped for a value that was
not a generated DTO — that half was runtime-only, and the parity suite said so by failing on exactly
one column. And Laravel's dotted rules now descend into an item's PROPERTIES (`tagRows.*.*.id`), which
the prune had already been assuming they did.

Hydration still stops there: the value remains the `stdClass` `json_decode()` produced, which is why
the declaration says `mixed`. The support matrix said "shape-checking" was missing; it was more than
the shape, and it now says what is actually absent.

**One mistake, one message, in Symfony mode.** `filterSymfonyValidationConstraints()` states that it
removes what the attributes already enforce "so the callback does not duplicate attribute-based
violations" — and then handed the callback every scalar keyword of every container item, while
`#[Assert\All]` was enforcing them too. Measured: three messages for one wrong map value, two for
every bound. The specs and the keywords they consume are now reported from the same branches
(`scalarConstraintSpecList()`, the shape `laravelSchemaRuleSpec()` has always had), and exactly those
are subtracted from the FIRST container hop. `Assert\All` does not nest, so from the second hop down
the callback keeps everything — which is what makes the paragraph above possible. `type` is never
subtracted for a list: no attribute asserts it, and the callback accepts the integral `42.0` that
JSON Schema calls an integer and `Assert\Type` would refuse. A map whose values are containers now
emits no `#[Assert\All]` at all, because the only thing it had to say was already the callback's.

**A bound ten containers deep, in Laravel mode.** The dotted rules and the coverage test counted depth
differently, so between them they left a hole at one end and an overlap at the other: at twelve
containers the rules had stopped while the coverage test still reported "a rule covers this", and
nothing enforced the bound — runtime rejected the payload, Laravel accepted it; at eight and nine both
claimed it and one mistake was reported twice. Both halves now count `.*` HOPS from the property
against one constant, and a sweep from one to twenty containers has them agreeing everywhere.

**`bin/benchmark` in a dist install.** It resolved its autoloader as `__DIR__ . '/../vendor/autoload.php'`,
a path that does not exist once the package sits in a consumer's `vendor/` — while
`README.performance.md`, which ships in the archive, tells the reader to run exactly that command. It
now walks up for the autoloader the way `bin/console` always has. There were no tests for `bin/` at
all; there are now, driving both binaries from a faked Composer layout.

**Declarations below the first level of items.** They said `mixed` where the value was perfectly
ordinary: a `format: date` two deep is the plain string the payload carried, so is an enum member, and
a `type: number` holds an int and a float in the same array. Each now says so — `array<array<string>>`,
`array<array<float|int>>` — and a `$ref` to a scalar or enum component resolves to its backing type.
`mixed` is left for exactly one shape, the object, where it is the only true answer.

**Also.** Three cross-document links pointed at headings a restructuring had removed, and six
docblocks had been stranded above the declaration that displaced them, leaving their owners with none
— which is how a `missingType.iterableValue` reached PHPStan, and how one comment survived describing
a constant the file no longer had. Both rules are mechanical and are now tests; PHPStan analyses `src`
only, so nothing had been looking at the second one in `tests/`.

No behaviour changed for a document that uses none of the shapes above: what a mode ACCEPTS is
unchanged everywhere except the four cases named here, all of which were payloads the schema forbade.


## 2.15.4 — 2026-08-26

- six bugs in one family: "container plus type"
- laravel casts temporal ITEMS; laravel-data and yii3 declare the strings they hold
- a container inside a container declares what it holds, and its values are checked
- yii3 renders from a template like the other four modes
- one mistake, one message: a map's value schema no longer reports twice
- the Packagist archive drops from 4.3 MB to 1.2 MB

One class of bug, found six times, each faster than the last because the parity matrix and the golden
corpus kept growing: the SCALAR path of a keyword gets its treatment and the ITEMS path does not.

**Temporal container items.** `items: {type: string, format: date}` types the item as
`DateTimeImmutable`, and three modes now really hold one there: runtime and symfony already did, laravel
casts each element in `fromValidated()` and gained the same getter pair the scalar has
(`getDates(): array<string>`, `getDatesAsDateTime()`). Before this its property held the strings
`validated()` handed over while the docblock promised objects — a lie a consumer's PHPStan was believing.
laravel-data and yii3 cannot convert without emitting a class of ours into generated code that depends on
nothing from this package (`#[WithCast]` casts the property and never its items — measured against the
package; the yii3 `#[ToDateTime]` resolver fails on an array outright), so they declare `array<string>`,
which is what they hold. The WIRE form was already identical in all five and still is. A yii3 schema whose
only temporal values are container items no longer pulls in `ext-intl`.

**Containers inside containers.** `array<array<X>>` collapsed to `array<mixed>` — the one item type
`DtoNormalizer::validate()` skips — so a matrix with a scalar where a row belonged passed in silence.
Worse, the map spelling did the opposite: `array<array<string, Tag>>` NAMED a class while holding the
`stdClass` `json_decode()` produced. Both are declarations now: a scalar keeps its type at any depth
(`array<array<int>>`, `array<string, array<string, int>>`) and anything that would need converting down
there says `mixed`. The values are checked in every mode — the emitted interpreter carries the depth-2
`enum` and `$ref`ed enum members (they were dropped by the constraint extractor, which four modes out of
five entered through the class schema rather than the property one), and laravel's dotted rules go as deep
as the schema does (`matrix.*.*`). A `$ref`ed OBJECT two containers deep is still not hydrated in any
mode, and the support matrix says so.

**One mistake, one message.** The Laravel interpreter prune tested `items` and not
`additionalProperties`, so a map's value schema travelled to the interpreter whole and every violation in
it was reported twice — `validation.string` plus `plainMap.k must be of type string`. Symmetric now.

**yii3 renders from a template.** `RendersYii3Dto` was the only mode assembling its class from strings —
59 `$lines[]` sites and five `implode()`s, no `.twig` at all — and that is where the container bug in this mode hid: four dead
`#[ToDateTime]` attributes on array properties, invisible in a diff that a template would have shown. The
markup moved to `dto.yii3.php.twig`; the renderer keeps only the decisions, the same border the other four
draw. Proven neutral block by block: all 40 classes of the yii3 snapshot are byte-identical.
`enum.symfony.php.twig` is now `enum.standalone.php.twig` and `$isSymfony` is
`$rendersStandaloneEnum` — there is one axis, "does the enum carry this package's runtime interface", and
the old names were false for laravel, laravel-data and yii3 alike. A test now holds that axis: the four
non-runtime modes must emit the same enum, byte for byte.

**Also fixed this release.** `DtoNormalizer::extractArrayItemTypeNames()` parses nesting instead of
matching a regex, which had reported the INNER type of a list of maps for any member type. The temporal
mapper tolerates a hand-built DTO holding a string where a date belongs, instead of a `TypeError` from
inside the getter that took `validate()` — the call whose job is to report it — down with it. Laravel
hydrates an array of a discriminated union through the discriminator (it called `fromValidated()` on the
base interface and died with `Call to undefined method`) and a MAP of DTOs at all (a list-only regex fed
nine places); laravel-data gained `#[DataCollectionOf]` on a map from the same fix. An empty nested object
writes `{}` rather than `[]` in every position, in runtime, laravel and yii3. A temporal `default`
emits `new DateTimeImmutable('…')` parsed at generation time, not the unusable
`DateTimeImmutable::VALUE_2020_01_01`. The interpreter shared by symfony and yii3 refuses an overflowing
`date-time` (`2026-13-45T99:99:99+00:00` used to pass `createFromFormat()` silently). The yii3 `ext-intl`
skip is now proof-based — a trial hydration rather than a regex over the spec — which takes the parity
suites from 5 and 9 skips down to 1 and 5, so the yii3 half of 2.15.3 is verified locally and not only on
CI.

**Distribution.** A `.gitattributes` marks `tests/`, `.github/`, `OpenApiExamples/` and the tooling
config `export-ignore`. The Packagist archive goes from 4.3 MB to 1.2 MB (275 KB gzipped); `.claude/` also
stops travelling to consumers. Tags 2.10.0…2.15.3 keep what they shipped — history is not rewritten.

## 2.15.3 — 2026-08-24

- an array of `format: date` items is written back as dates
- the item getter formats, an `AsDateTime` twin keeps the objects
- symfony and yii3 write the same shape
- pinned as normalization parity, across every mode

`items: {type: string, format: date}` types the item as `DateTimeImmutable` — exactly what the scalar
case does — and there the treatment stopped. The scalar has always been READ as the string the schema
asks for (`getSingle(): string` formatting `Y-m-d`); the array handed its objects straight back, and
whatever normalized them printed RFC 3339. So a document declaring an array of dates produced
`["2026-03-10T00:00:00+00:00"]` on the wire: a response contradicting the schema it was generated from,
silently, since nothing validates an item's `format` on the way out.

Runtime and symfony modes now format the items the same way the scalar is formatted. `getDates()` returns
`array<string>`, `getDatesAsDateTime()` returns the `array<DateTimeImmutable>` — the same pairing the
scalar getter has, with the same `#[Ignore]` on the symfony twin so the serializer does not emit both.
`toArray()`/`jsonSerialize()` read the formatting getter, and the `arrayItemType` in the normalization map
says `array<string>` because that is what the getter now hands over. A MAP of temporal values
(`additionalProperties: {format: date}`) is covered by the same path and still encodes as a JSON object;
nullable items and a nullable array keep their nulls.

yii3 already walked arrays in `openApiWireValue()` passing the temporal format down — its
`OPENAPI_TEMPORAL_FORMATS` map simply never listed an array property, because the format sits one level
down in `items`. It is read from there now.

laravel and laravel-data are unchanged: neither converts temporal ITEMS on the way in, so their arrays
were already strings on the way out.

Two cases in `NormalizationParityTest` pin it for all five modes at once — a date array and a date-time
array — so no mode can drift back. Regenerate to pick this up.

## 2.15.2 — 2026-08-21

- yii3 resolves a schema named like a framework class
- one predicate behind the spelling and the import list
- DateTimeImmutable stays reserved, and why
- pin it by hydrating, not by reading the source

A document may call a schema `Result`, `Data`, `Query` or `Nested` — ordinary words for an API — and every
emitted yii3 input carried imports with exactly those short names. PHP then failed two ways, neither
visible from the document: the file DECLARING it did not load at all (`Cannot redeclare X\Result`), and in
a SIBLING file the `use` silently won over the same-namespace class, so a property was typed the
framework's and the payload filling it a `TypeError`. Until now yii3 only warned about this; runtime and
laravel-data have resolved it for a release.

Every framework short name the yii3 renderer writes now goes through `yii3Lib()`, which answers with the
short name or with the fully qualified one, and `yii3SortedImports()` drops the import that would have
collided. Both ask `namespaceDeclaresClass()`, so the body and the import list cannot disagree about which
names belong to the document. Eighteen names are covered, including every `Yiisoft\Validator\Rule\*`
through the one place that emits a rule attribute.

`DateTimeImmutable` is NOT covered and stays in the reserved list. The type a `format: date-time` resolves
to comes from the mode-neutral type mapper, which does not know the namespace, so a schema of that name
silently TYPES the property as its own class — a file that loads and then fails at hydration, which is
worse than one that does not load. Runtime mode has the same gap for the same reason, and both are warned
about at generation time.

Pinned by hydrating rather than by reading the emitted source: both failures are invisible to a source
assertion — one is a parse error, the other a type that reads perfectly fine. Reverting the import filter
makes the new case fail with the original `Cannot redeclare`, which is how it was checked.

Generated output is unchanged for any document that does not take one of those names — all five golden
snapshots are byte-identical.

## 2.15.1 — 2026-08-21

- laravel says why an undiscriminated union cannot hydrate
- declare toArray() on the union interface
- pin what the request sees, not only the warning

`UnhydratableUnionParityTest` has pinned since it was written that a `oneOf`/`anyOf` over objects with no
`discriminator` cannot be hydrated in any mode, and that the generator says so at build time. What it did
not pin is what the REQUEST sees, and laravel mode — the one that writes its own hydrator — wrote
`Shape::fromValidated($data['shape'])` against an interface declaring no such method. A payload the
document allows died on `Error: Call to undefined method UnionWarnLv\Shape::fromValidated()`: a PHP-level
accident naming an internal artefact, for a document-level limitation already reported at generation.

It now throws the sentence the warning carries — *Property "shape" is typed as Shape, a union with no
discriminator: the document does not say which member a payload is, so it cannot be hydrated. Add a
discriminator to Shape, or type the property as one member.* — and a new case in that suite pins it,
verified to fail with the old `Error` when the emitter is reverted.

The generated union interface also declares `toArray(): array` in laravel mode, where an owning DTO's
`toArray()` calls `$this->prop?->toArray()` on it. Every member is a generated DTO and has the method, so
this only writes down what was already true; PHPStan level 8 over the laravel corpus reported the call as
undefined until now. Only laravel mode: nothing calls it through the interface in the other four, and
their union members do not all carry `toArray()`.

Regenerate to pick either up. Runtime, symfony, laravel-data and yii3 output is byte-identical.

## 2.15.0 — 2026-08-21

- a generated fast hydrator for a plain-body schema
- inline the source-resolution decision tree
- one short-circuit chain, not five varargs calls
- hoist the type tests out of the element loops
- decide composition once per element list
- import every global name the emitted code uses
- runtime enforces `additionalProperties: false`
- `unevaluatedProperties: false` closes an object the same way
- emitted only for a schema that says so
- name the Content-Type when the body was not read
- runtime resolves a schema named like a class it imports
- yii3 reports the clash it cannot resolve
- named arguments in the generated constructor call
- state the type the throw already guaranteed
- split the README into comparison / cli / validation
- add README.comparison.md — five tools, run, not read
- maxbeckers runs after all, and invents required values
- re-measure every published figure, mean of two runs

### Faster, with the same verdicts

Three before/after pairs were run against the 2.14.0 tag on the same corpus — two on the host, one in
the project container. The runtime path came out faster in every one, and never slower:

| runtime step | 2.14.0 → 2.15.0 |
|---|---|
| `bind` | 26–39% faster |
| `validate` | 14–21% faster |
| round trip | 19–30% faster |

A range rather than a figure, deliberately: two runs of the SAME build differ by up to 16% on this
benchmark, so any single number inside that band would be a coincidence quoted as a result. Current
absolutes for all five modes are in [README.performance.md](README.performance.md). The other four modes
move much less, and where they move it is their own generated code getting the same treatment — symfony
`normalize` and yii3 `normalize` are the two that show it.

Nothing about what is accepted or refused moved, and that is asserted rather than asserted-to:
`testTheFastHydratorAndTheGeneralLoopAgree` drives thirteen payloads through BOTH routes and compares the
resulting array, every `isXInRequest()` flag and the error text, so the two cannot answer differently.
`testAFormEncodedRequestDoesNotTakeTheFastHydrator` pins which route a request takes, and
`testPlainBodyDtoKeepsTheDeclaredSourcePrecedence` pins the order of the five source checks the inline
copy makes — router attribute, body, query, uploaded file, form.

The generated constructor call now passes NAMED arguments. This is not cosmetic: the plan is built from
the constructor's own parameter list precisely because reading it off the property list once passed a
slug where a status was expected, and a named argument cannot make that mistake at all. Each required
local also carries the type the throw above already guaranteed — the `$cast` closure returns `mixed`, so
without it an analyser reads `$id` as `int|null` against a non-nullable `int` parameter and reports a
`null` no execution can reach.

Four changes carry it. A DTO whose every property is a plain body field — no bound parameter source, no
serialization style, no delimiter, no default, no `readOnly`, no inheritance, no discriminator — now
carries a generated `hydrateFast()`, and the deserializer hands it a closure that owns every decision
ABOUT a value. That division is the whole design: the generated method decides only which keys are
present and in which order the constructor takes them, so it cannot disagree with the general loop about
a cast, a field constraint or the wording of an error. The first attempt had the generated code
re-implement those semantics and broke nineteen tests.

The resolver's decision tree is inlined for that same class of DTO rather than called. `DtoValidator`
lost a varargs helper that was called five times per value in favour of short-circuiting
`array_key_exists` chains, tests the value's type once instead of once per keyword group, and computes
`hasComposition` once per element list instead of once per element. And every global name the emitted
code uses — classes AND functions — is now imported rather than called unqualified: an unqualified call
inside a namespace makes PHP look for a namespaced twin that never exists, which measured ~29 ns a call
and, isolated on the generated hydrator, about 10%.

### A closed object is closed in runtime mode too

Runtime mode is the one mode still holding the RAW body when generated code runs, so it is the one mode
that can see a key the schema never declared — a hydrating mode drops it into no property and never
learns it was there. Generated DTOs of a closed schema now carry `getObjectConstraints()` and the
deserializer refuses the undeclared key; `unevaluatedProperties: false` closes an object the same way.
The method is emitted ONLY for a schema that closes itself, so three modes now agree where two did, and
output for a document that closes nothing is unchanged by this.

### The body that was never read

A request with a JSON body but a `Content-Type` of `text/plain` — or none — was read as an empty payload,
so the client got `param "id" not found in request` for a field it had plainly sent. Only
`application/json` is decoded as a JSON body, deliberately: form and multipart values arrive through
their own sources. The verdict is unchanged, but when the body is the only thing that could have carried
the missing values and it was not read, the exception now says so:

```
Required parameter "id" not found in request.
The request body was not read: Content-Type is "text/plain", and only application/json is decoded
as a JSON body (form and multipart values are read from their own sources).
```

### A schema named like a class the emitted code imports

A document may call a schema `Stringable`, `RuntimeException` or `Result`, and the emitted file carries
imports with exactly those short names. PHP then fails two ways, neither visible from the document: the
file DECLARING it does not load at all (`Cannot redeclare X\Stringable`), and in any SIBLING file the
`use` silently wins over the same-namespace class, so a property is typed the library's class and the
payload that should fill it is a `TypeError`.

laravel-data has resolved this since it was written. That mechanism is now a shared trait,
`NamesLibraryClasses`, and runtime mode uses it: such a schema gets `\Stringable` written out and no
import. `UnsetValue` stays reserved, and not because of the emitter — `DtoDeserializer` recognises the
sentinel by SHORT name on purpose, so that a sentinel copied into your own namespace by
`--dto-generator-namespace` is still recognised, and a schema of that name falls under the same test.
yii3 names roughly forty library short names across its renderer and does not resolve them yet; it is
now in the reserved-name table, so generation reports the clash instead of emitting a file that cannot
load.

### The comparison is in the repository now

The front page makes measured claims about other generators, so the method that produced them belongs
beside it: [README.comparison.md](README.comparison.md) names the versions, the payloads and the
verdicts, and carries a *where we are behind* section — no HTTP client generation, no TypeScript, and
several generation modes is not a distinction (OpenAPI Generator ships nine PHP generators).

One earlier finding was wrong and is corrected there. `maxbeckers/php-openapi-generator` was recorded as
unable to start; it starts fine once `symfony/console` is pinned to `^7`, which composer resolves without
complaint. Having run it: its `fromArray()` reads `$data['id'] ?? 0`, `$data['name'] ?? ''`, so an empty
payload produces a well-formed object with `id = 0` and `name = ''`. That is worse than the missing
validation it shares with the others — nothing downstream can tell invented values from sent ones.

### Upgrading

`composer update`, then **regenerate**: emitted output changed in all five modes. Runtime-mode DTOs gain
`hydrateFast()` and, for a closed schema, `getObjectConstraints()`; every mode's files gain the import
group. No contract, constructor signature or public method changed.

DTOs generated by 2.14.0 keep working against 2.15.0 services unchanged — both new methods are optional
and the services fall back when they are absent. Measured, not assumed: the 2.14.0 corpus was generated
from that tag and driven through 2.15.0's deserializer, validator and normalizer, with the same accept /
refuse verdicts and the same normalized output. You lose the speed-up until you regenerate, nothing else.

## 2.14.0 — 2026-08-19

- add yii3 generation mode
- one `AbstractInput` per schema
- presence from uninitialised typed properties
- no sentinel, no helper class of ours
- `DataSetInterface` + `RulesProviderInterface` together
- `getRules()` or nothing is validated
- yiisoft rules for what they express
- class-level `#[Callback]` for the rest
- keep scalar keywords for the interpreter
- prune what a rule already covers
- `skipOnEmpty: WhenNull` on every rule
- one message for an absent required property
- one message for an explicit null
- `#[Data]` binds an aliased wire name
- `#[Collection]` hydrates lists of DTOs
- `#[ToDateTime]` hydrates temporal properties
- `#[UploadedFiles]` with PSR-7, not Symfony
- `#[FromBody]` only on a request payload
- query and path bind to their own attributes
- `nullable` is the document's, not the type's
- free-form property as a written-out union
- `readOnly` and `writeOnly` out of `getData()`
- interpreter honours an explicit `nullable`
- yii3 keeps sub-second precision, like runtime
- fifth column in every parity suite
- fifth golden corpus snapshot
- fifth column in the benchmark
- add README.yii3.md
- yii3 rows in the support matrix
- fix an exclusive bound in laravel mode
- emit only the numeric checks a schema uses
- drop two constants nothing read
- constants before properties in yii3 output
- no deprecation on a schema without a type
- stack the wire formats a temporal hydrates from
- write a temporal back in its schema's shape
- leave `format: time` to the interpreter

`--attributes=yii3` emits one `yiisoft/input-http` input per schema: `yiisoft/hydrator` fills it from the
request and `yiisoft/validator` reads the emitted attributes. It is the only mode that does NOT turn a
failed validation into a 422 — Yii3 hands the action a `Result` and the action decides, which is how the
framework works and is left alone on purpose. Presence needs no invention either: the class has no
constructor, so an unsent key leaves a typed property uninitialised and `hasProperty()` answers from
`ReflectionProperty::isInitialized()`. The interpreter behind the class-level `#[Callback]` is the same
code Symfony and Laravel mode run, so the messages are identical:
[README.yii3.md](README.yii3.md).

Three changes reach the FOUR existing modes. `minimum: 3` next to `exclusiveMinimum: true` — the
OpenAPI 3.0 spelling of an exclusive bound — was translated to Laravel's inclusive `min:3`, and that
also took the keyword away from the interpreter, so laravel mode ACCEPTED the boundary value every
other mode refused; laravel-data inherited it. The emitted interpreter now steps aside for a `null`
the document explicitly allows instead of adding a second message about it, and it emits only the
numeric checks a schema actually uses rather than all five whenever one is present. runtime-mode
output is byte-identical.

Three temporal bugs in yii3 mode were found by CI, which has **ext-intl** where the development machine
did not, so the cases that catch them were skipped locally. `#[ToDateTime]` takes ONE format and was
emitted with one pattern: `2026-03-10T12:00:00.123456+03:00` parsed as none of it, the hydrator skipped
the property, and the request came back as `field "at" is required` for a value the client had sent.
Several are now STACKED — measured, the hydrator tries each in turn — covering exactly
`GeneratedDtoInterface::DATE_TIME_FORMATS`. `getData()` also wrote a full timestamp for a `format: date`,
where every other mode writes `2026-03-10`. And `format: time` carried a `#[Time]` rule that rejects any
plain string, including the legal `13:45:00Z`; that format goes to the interpreter instead.

## 2.13.0 — 2026-08-18

- carry the items schema into per-element casts
- `format: date` and nullable elements now deserialize
- fix `deserializeCollection()` the same way
- put the two flags on the contract
- return type follows the nullable flag
- pin object-vs-array under assoc input
- say what "in request" means without a request

**`format: date` elements and nullable elements were undeserializable.** `castArrayItemValue()` takes
`itemsNullable` and `arrayItemTemporalFormat`; neither `deserializeValue()` nor `deserializeCollection()`
passed them, so a `type: string, format: date` collection was rejected element by element
(`expects a valid date-time …, got "2026-03-10"`) and a nullable element was rejected as a type error.
A bare type name has no owning DTO property, so the two facts cannot be inferred at these call sites —
they are now parameters:

```php
$deserializer->deserializeValue('2026-03-10', DateTimeImmutable::class, '3', false, 'Y-m-d');
$deserializer->deserializeValue(null, 'int', '3', true);
$deserializer->deserializeCollection($request, DateTimeImmutable::class, false, 'Y-m-d');
$deserializer->deserializeCollection($request, 'int', true);
```

**The declared return follows the nullable flag, so static analysis sees the null.** With
`$nullable`/`$itemsNullable` on, these methods really can hand back `null` (or a list containing
`null`). The types now say it, and this stops passing PHPStan:

```php
$dt = $deserializer->deserializeValue(null, DateTimeImmutable::class, '3', true);
$dt->format('c');   // DateTimeImmutable|null — reported, was silently accepted
```

Leave the flag off and the type stays non-null, resolving to the exact class as before.

Both flags default to the strict behaviour, so existing calls are unchanged. `'Y-m-d'` narrows the cast
rather than disabling it — an invalid date still fails, naming the narrowed format. Not a 2.12.0
regression: `deserializeCollection()` had the same two holes since it was written, which is why both
entry points are fixed together. `deserializeCollectionPsr7()` forwards the two arguments.

**Breaking for implementors of `DtoDeserializerInterface`.** The new parameters are on the CONTRACT,
not on the service alone, so a class of your own still declaring the 2.12.0 arity fatals at autoload:
*"Declaration … must be compatible with …"*. Copy the signatures from the interface. Consumers, type
hints and DI are unaffected, and no existing CALL site changes — every added parameter is optional.

Putting them on the service alone was built first and abandoned, because it cannot be made honest.
A conditional return needs the flag in scope, and an implementation may not widen a return type its
interface narrows: with the flag only on the service, either the service lies about null
(`method.childReturnType` if it does not) or the contract admits a null that its own signature makes
unreachable, taxing every interface-typed call site with checks it can never need. Both were measured;
the contract change is the only shape where each declaration says exactly what its caller can get.
`tests/Runtime/GeneratedConstraintsIntegrationTest` pins interface and service to the same signatures
so they cannot drift apart again.

Generated DTOs are unchanged — output is byte-identical to 2.12.0 in all four modes.

Two behaviours are now pinned rather than changed. A missing required field on the Request-free path
still reports `Required parameter "3.id" not found in request.`; the text comes from the shared
deserialization core, where it is accurate and where changing it would change the Request paths too, so
it stays and the docblocks say to read "in request" as "in the payload". And `deserializeValue()` still
accepts a plain assoc array beside the promised `json_decode($json, false)` output: under assoc input
the object-vs-array check errs toward refusing, so nothing array-shaped is silently accepted — the cost
is one exotic document, an object with sequential integer keys (`{"0":1,"1":2}`), which survives as an
object only in the stdClass decoding. A test now names that asymmetry.

## 2.12.0 — 2026-08-17

- add `deserializeValue()`
- deserialize one decoded JSON value
- per-element errors for batch endpoints
- new method on `DtoDeserializerInterface`

`deserializeCollection()` is all-or-nothing: it aggregates every element's error into one exception, so
a single malformed element fails the whole body. `deserializeValue($data, $type, $path)` exposes the
per-element cast on its own — no `Request`, one already-decoded JSON value in, one DTO (or scalar, enum,
date) out, discriminator resolution included. A batch endpoint loops over the decoded body itself,
catches each `RuntimeException` and answers "element 3 was rejected, the rest were accepted". `$path`
names the value in the error message, so pass the element's position; it defaults to `value`. Example:
[README.runtime.md](README.runtime.md#batch-endpoints-accepting-the-good-elements-reporting-the-bad-ones).

**Breaking for implementors of `DtoDeserializerInterface`.** The method was added to the interface, not
only to `DtoDeserializer`, so a class of your own implementing that interface must add it. Consumers of
the interface (type hints, DI) are unaffected, and generated DTOs are unchanged — output is byte-identical
to 2.11.0 in all four modes.

## 2.11.0 — 2026-08-13

- add laravel-data generation mode
- one Data class per schema
- Optional for presence, no emitted flags
- null and Optional as independent types
- reuse the laravel rule translator and interpreter
- no MergeValidationRules: rules() is the truth
- morph base for discriminated unions
- #[Hidden] for writeOnly
- schema formats on the date cast
- suppress inferred nested rules
- one message per mistake in laravel-data mode
- 39% off the laravel-data validate step
- mode list is data, not three columns
- fourth column in every parity suite
- fourth golden corpus snapshot
- guard every emitted attribute resolves
- laravel-data container without testbench
- add README.laravel-data.md
- fourth column in the benchmark
- list every mode in the --attributes error
- warn on an undiscriminated object union
- accept null beside a union
- fix `mixed` inside a union type
- map a discriminator's wire name
- enforce a self-recursive root schema
- drop an unused generated import
- survive a schema named like an import
- warn on a schema named like a used class
- pin what a schema `default` normalizes to

`--attributes=laravel-data` emits ONE `spatie/laravel-data` class per schema instead of the FormRequest +
DTO pair `--attributes=laravel` emits. It is the only mode whose generated code needs a third-party
package, which is why it is opt-in and why first-party Laravel stays the default. What it buys is presence
as a language-level fact: an optional property is `string|Optional`, an unprovided one IS an `Optional`,
and laravel-data omits it from `toArray()` — no flag array, no `fromValidated()` factory, no hydration code
of ours. `null` and `Optional` are separate union members, so `nullable` follows the document alone. The
rule translator and the interpreter are the SAME code laravel mode uses, so the messages are identical:
[README.laravel-data.md](README.laravel-data.md).

Discriminated unions are the one place the emitted class SHAPE differs between modes. laravel-data cannot
hydrate an interface, so the base is an abstract `Data` implementing `PropertyMorphableData`, its `morph()`
maps the discriminator value to a member, and members `extends` it and forward the discriminator. An
unmapped value comes back as a 422 rather than an exception to translate.

Two decisions are measurements, not preferences. The class carries no `#[MergeValidationRules]`: with it,
laravel-data's inferred rules are merged into ours, duplicating them and prepending a `nullable` the schema
never asked for. And a nested-`Data` property carries `#[WithoutValidation]`: overriding `rules()` does not
stop laravel-data injecting its own nested rule resolution, which reported one missing nested key twice —
once as `validation.present`, once as the interpreter's `tags[0].id is required`. Removing it also took 39%
off the validate step and 45% off `from($request)`.

A property whose schema is a union of OBJECTS with no `discriminator` is now named at GENERATION time.
Nothing can hydrate one — the document does not say which member a payload is — and every mode used to
find that out at request time, late and differently: `Unsupported type: Shape` in runtime mode, a
`NotNormalizableValueException` in symfony, and in the two Laravel modes a `Call to undefined method
Shape::fromValidated()` and a `TypeError`, both of which read as bugs in the generated code rather than as
a gap in the document. Generation still succeeds — the interface is a useful type, and a union referenced
only in a response is never hydrated — and the warning names the property and the remedy. The demo corpus
has one such property, which is how ordinary the shape turns out to be.

`nullable: true` NEXT TO a `oneOf`/`anyOf` now means what it says. It is the same statement as spelling a
`{type: null}` variant INSIDE the union, but only the spelled form reached the emitted interpreter — so a
document written the first way had its own `null` refused with "does not match any oneOf branch (expected
integer or string, got null)" in symfony, laravel and laravel-data mode. Runtime mode reads the schema
directly and always accepted it, so three modes were wrong about a value the document explicitly allows.
Both spellings are now held to one verdict by `ValidationParityTest`.

A property with NO type in its schema — an empty schema, or one carrying only a description or an
extension keyword — no longer breaks RUNTIME mode. It resolves to `mixed`, `mixed` cannot take part in a
union or be marked nullable, and the emitted class said `mixed|UnsetValue|null` and `?mixed`: two
compile-time fatals, so the file could not be loaded at all. `mixed` already admits the sentinel and null,
so it now stands alone and presence tracking is unaffected. laravel-data mode has the same constraint from
the other side — it is the one property shape with no `|Optional` to mark absence with, so an unprovided
one is echoed as `null`, a divergence now declared in the parity suite.

A `discriminator` whose `propertyName` is not already a PHP identifier — `pet_type`, the name OpenAPI's own
Pet example uses — works in laravel-data mode now. The morph base reads the discriminator BEFORE there is
an object to read it from, and `DataMorphClassResolver` looks the value up by the property name and by its
INPUT-MAPPED name; the base carried `#[PropertyForMorph]` but no `#[MapName]`, so neither name matched the
payload and a document the other three modes hydrate came back as `validation.required` on a key nobody
sent. `NormalizationParityTest` now runs the union under both spellings, and `MorphDiscriminatorTest`
every case twice.

A schema that refers to ITSELF from the root class is enforced at every depth in the two Laravel modes.
Both halves of the pair had a hole exactly where they met: the flat rules cannot expand a cycle, so no
`children.*` path was emitted, while the interpreter treated the first `$ref` back to the root as a fresh
class — expanded one level and PRUNED of everything the rules were assumed to cover. Measured: a child
violating `minimum: 1` was ACCEPTED, and a child sending a string for an integer surfaced as a `TypeError`
from the constructor rather than a 422. The cycle guard is now seeded with the owner class, so the root
folds like any other recursive class. The recursion suite only ever reached such a schema through a
non-recursive root, which is why it saw none of this; it now covers both entries.

A document may call a schema `Data`, `Optional`, `Request`, `Validator` or `Container`, and laravel-data
mode imports classes with all five of those short names. PHP then resolved the clash two ways, neither of
them the document's: the file DECLARING that class did not load at all (`Cannot redeclare X\Data,
previously declared as local import`), and in a SIBLING file the `use` quietly won over the
same-namespace class, so a property typed `Request` was Illuminate's and the payload meant for it a
`TypeError`. Every class this mode needs is now spelled fully qualified when the document has taken its
name, and imported only when it has not — `EmissionEdgeCasesTest` drives all five through the package.

An eleventh divergence was there all along and nothing measured it: an unprovided optional property is
left out of `toArray()` by runtime, laravel and laravel-data, and comes back as `null` from Symfony —
as the schema's `default` where the document declared one, because the constructor default IS that
property's value there. `isXxxProvided()` still answers the question on the object. Pinned by
`NormalizationParityTest` and listed in the support matrix, which had claimed "everything else about the
response shape is identical in all four".

The same clash in the OTHER modes is now named at generation time instead of being discovered at
request time. Only laravel-data can resolve it from the import list; a generator that carries a PHP type
as a SHORT name cannot tell `format: binary` from a schema the document called `UploadedFile`, and no
import list fixes that. So each mode declares the names its emitted code already uses — `UnsetValue`,
`GeneratedDtoInterface`, `JsonException`, `Stringable` in runtime; `Assert`, `Ignore`, `SerializedName`,
`ExecutionContextInterface` in symfony; `Validator`, `Rule`, `FormRequest`, `stdClass` in laravel;
`DateTimeImmutable` and `UploadedFile` in all four — and a schema of that name gets a warning naming the
clash and the remedy. Generation still succeeds, as with the undiscriminated-union warning above.

The mode list stopped being three hardcoded columns. `tests/GenerationMode` is data, the parity suites
iterate it, and a `match` over modes has no `default` arm anywhere — so a mode is either measured in every
case or it fails loudly. Adding the fourth column surfaced one thing the old shape had hidden:
`additionalProperties: false` on a DTO-shaped schema is enforced by the two rule-based modes and invisible
to the two that hydrate first.

### Upgrading from 2.10.0

For the new mode, `composer require spatie/laravel-data` — the generated classes need `^4.0`.

One change reaches LARAVEL mode as well, because both modes read the same predicate for "is this property
nullable per the document". `$property['nullable']` conflates schema-nullable with optional (the walker sets
it for every optional property so the other modes have somewhere to put "absent"), and the keyword check
that replaced it cannot see a nullable `$ref` — its constraint map carries no `type`. So for a REQUIRED
nullable property written as `$ref` or `oneOf: [$ref, {type: null}]`, laravel mode now emits `nullable`
where it emitted nothing:

    'child' => ['present']              // 2.10.0
    'child' => ['present', 'nullable']  // 2.11.0

`nullable` only tells the validator to skip the remaining rules when the value IS null, which the schema
says is allowed — so this widens nothing that was refused before. The demo corpus contains no property of
that shape, which is why every golden snapshot but the new mode's is unchanged byte for byte. Regenerate
anyway if your document has one.

The recursion fix reaches LARAVEL mode the same way, and it NARROWS what is accepted: a document whose
ROOT schema refers to itself gets an interpreter fold it did not have, so payloads that used to slip
through below the first level are now 422s. That is the point — they violate the schema — but a client
relying on the old leniency will notice. The demo corpus has no self-recursive root either, so the laravel
snapshot is unchanged byte for byte here too.

## 2.10.0 — 2026-08-06

- add laravel generation mode
- emit FormRequest per request payload
- rules() for illuminate/validation
- enforce composition via withValidator()
- presence from validated() keys
- third column in parity suites
- third golden corpus snapshot
- add README.laravel.md
- add README.support-matrix.md and README.performance.md
- add bin/benchmark
- accept `42.0` for `type: integer`
- name accepted types on a union mismatch
- pin message wording across modes
- name the path in nested deserialization errors
- rename the parity suites for three modes
- state the Laravel 11 floor
- refuse a JSON array for `type: object`
- keep the payload of an object that only constrains its keys
- absolute `format: uri` / `iri`, real `uri-template` grammar
- enforce a recursive schema at every depth in laravel mode
- optional is not nullable in laravel mode
- one message per mistake in laravel mode
- FormRequest for a `$ref`-ed request body

`--attributes=laravel` emits a plain DTO carrying `rules()` plus a `FormRequest` that Laravel resolves
and validates before the controller body runs. Nothing to install: `FormRequest` and
`illuminate/validation` ship with the framework, and the generated code has no runtime dependency on
this package. What Laravel's rule vocabulary cannot express — composition, conditionals, `contains`,
`unevaluated*`, `content*`, `propertyNames`, `discriminator` — is enforced by the same interpreter
Symfony mode uses, entered from `withValidator()`; a schema that needs nothing beyond rules gets no
interpreter at all. Details and the full rule mapping: [README.laravel.md](README.laravel.md).

Two conformance fixes shared by all modes. `type: integer` now matches a number with a zero fractional
part, as JSON Schema 2020-12 §6.1.1 says it must: `42.0` is accepted (and hydrated into an `int`),
`42.5` still rejected. And a union that gates every branch out by type no longer answers with a bare
"does not match any oneOf branch" — it names what it would take: `(expected integer or string, got
boolean)`. `tests/Parity/InterpreterMessageParityTest` now pins interpreter-owned messages to the same
sentence in all three modes.

Runtime mode also names the path of a nested failure. A nested DTO is deserialized by its own pass, so
its errors carried the bare key: a payload missing `discriminator.id` reported `Required parameter "id"
not found in request.`, which reads as the ROOT object missing an `id` it may not even declare. Messages
now come out as `Required parameter "discriminator.id" not found in request.` and
`param "tags.0.name" expects string, got int`, at any depth.

A JSON array is no longer accepted for a `type: object` property. It used to be read as a map keyed
`0..n-1` — in every mode. The distinction exists only in the raw body (`{"0":1,"1":2}` and `[1,2]` decode
to the same PHP list), so the check sits where the raw body is reachable: the runtime deserializer, and
`withValidator(Validator $validator, ?string $rawJson = null)` in Laravel mode, which the generated
FormRequest now feeds `$this->getContent()`. Symfony mode still accepts it — the serializer denormalizes
before any constraint runs — and that boundary is pinned by a test.

An object that constrains only its KEYS keeps its payload. `{type: object, dependentRequired: {…}}` with
no `properties` — and the same for a lone `required`, `propertyNames` or `unevaluatedProperties` — used to
be materialized into a DTO class with no properties, which accepted the whole payload and returned `[]`.
Those four keywords name keys without declaring a schema for any of them, so nothing a DTO could hold:
the schema now stays a map (`array<string, mixed>`) and the keyword is enforced over it. **All three
modes.**

Two format checks were wrong in the emitted interpreter, so Symfony and Laravel mode accepted values the
runtime validator had always refused. `format: uri` and `format: iri` are ABSOLUTE — only the
`*-reference` forms take a relative value — and were both mapped to the reference check, accepting
`/rel/path`. And `uri-template` compared `preg_match(...) !== false`, which is true for zero matches as
well as one, so the brace check asserted nothing and `/a{unclosed` passed. Both now match runtime.

Laravel mode got three correctness fixes of its own. A recursive schema is enforced at every depth: the
fold is emitted once into `OPENAPI_RECURSIVE_SCHEMAS` and re-entered through a marker, where before the
walk stopped at the first turn of the cycle and a child violating `minimum` was accepted. An OPTIONAL
property is no longer treated as nullable — `sometimes` covers the absent key, and a key carrying `null`
that the schema never marked `nullable` is refused, as runtime mode does. And one mistake now produces one
message: the interpreter schema is pruned down to what the rules did not already take.

A request body written as `$ref: '#/components/schemas/X'` now gets a FormRequest. Only INLINE bodies were
recorded before, so the most idiomatic way to write a spec produced the one shape the mode exists for and
then withheld it.

### Upgrading from 2.9.0

**Regenerate.** Unlike earlier releases this one can change emitted output in ANY mode, not just the new
one, and two of the changes are visible in your own code:

- **types change** where a schema constrains only its keys: a property that was a generated nested class
  (`?FooBag`) becomes `?array`, and the class is no longer emitted. If you type-hinted it or called
  methods on it, that code needs updating — it was returning an empty object before;
- **payloads that used to pass may now be rejected**: a relative value for `format: uri`/`iri`, a
  malformed `uri-template`, and in Laravel mode `null` for an optional non-nullable property or a
  violation nested inside a recursive schema. All four were conformance gaps, so a payload that starts
  failing was always invalid against the document;
- **error messages changed** in three places (the union mismatch, nested deserialization paths, and one
  message per mistake in Laravel mode). Only code that STRING-MATCHES a message is affected;
- `42.0` is now accepted for `type: integer` in runtime and Laravel mode. Symfony mode still rejects it —
  the serializer decides before any constraint runs.

In Laravel mode the generated constructor no longer takes a `$providedOpenApiKeys` parameter: it takes the
schema's properties and nothing else, and `fromValidated()` — the only hydrator — records presence itself.
Hand-built instances keep working and report nothing as provided.

What each mode enforces, and the six places they differ, is now written down and generated from the test
suites: [README.support-matrix.md](README.support-matrix.md). Timings, with the benchmark to re-run them:
[README.performance.md](README.performance.md).

## 2.9.0 — 2026-08-05

- support matrix, label
- support allowReserved, allowEmptyValue
- support in: querystring
- support additionalOperations, QUERY method
- generate webhooks, callbacks
- dereference component requestBodies, responses
- fold Encoding Object into body
- refuse Swagger 2.0 clearly
- symfony mode: presence tracking
- symfony mode: serialization groups
- symfony mode: temporal string getters
- symfony mode: discriminated union interfaces
- keep free-form object payloads
- named scalar schemas become types
- suffix reserved class names
- distinguish case-only sibling keys
- refuse contradictory enum members
- fix nullable map item crash
- fix list-of-maps deserialization
- validate unevaluatedProperties on DTO values
- surface defects inside DTO values
- lazy raw query parsing
- raw query matches parse_str
- support uint32, uint64 formats
- golden corpus snapshot tests
- runtime vs symfony parity suites
- split README per mode
- add upgrade notes

### Upgrading from 2.8.x

The library is a drop-in replacement: **DTOs generated by 2.8.x keep working unchanged against 2.9.0
services** — measured on 55 specs, same accept/reject verdicts and the same normalized output. The two
metadata methods added here are simply absent on older DTOs and the services fall back.

What changes is the code the generator EMITS, so read this before regenerating.

**Runtime mode**

- `matrix` / `label` path parameters now bind. 2.8.x rejected them outright (`param "ids" expects
  array, got string`). This one comes from the services, so it applies before you regenerate.
- A bare `type: object` property is `array<string, mixed>` instead of a synthesized class that
  dropped the payload. `$dto->getMeta()->toArray()` becomes
  `Call to a member function toArray() on array` — use `$dto->getMeta()`.
- A named scalar schema (`Uuid: {type: string, format: uuid}`) is a type alias: no class is generated
  and the property is `string` with the alias's own `format` / `minLength` / `enum` as constraints.
  Referencing the class gives `Class "…\Uuid" not found`. Such a property used to reject every
  request (`Cannot deserialize nested DTO … from non-array value`), so no working code depended on
  it.
- **Response bodies change** for those fields: they used to serialize as `[]` with the data dropped,
  now they carry the object — `{}` when empty, as `type: object` says.
- A schema named after a PHP keyword (`Parent`, `Self`, `Int`, `List`, `Match`, `Readonly`, `Static`)
  gets a `Schema` suffix. Those files could not be loaded at all before.
- Two keys differing only in case (`name` + `NAme`) get distinct accessors (`getNAme2()`), because
  PHP method names are case-insensitive. The wire names are unchanged.
- `type: integer, enum: [1, "two"]` is refused at generation, naming the schema and the value. 2.8.18
  refused it too, with a vaguer message.

**Symfony mode — needs code changes**

The shape changed so that `PATCH` can tell "field absent" from "field sent as null"
(see [README.symfony.md](README.symfony.md)):

- properties are private with accessors: `$dto->name` becomes `$dto->getName()`;
- a temporal property reads as the string the schema declares (`getAt(): string`), with the
  `DateTimeImmutable` available from `getAtAsDateTime()`;
- optional properties gain `isXxxProvided()`;
- the class is no longer `final readonly` — `readonly` cannot be written twice, which is what the
  optional-half setters need.

**Recommended order**

1. `composer update` alone, keeping the old generated code: behaviour is unchanged and
   `matrix`/`label` start working.
2. Regenerate into a scratch directory and diff it against the committed output.
3. Fix the call sites, then commit the regenerated code.

