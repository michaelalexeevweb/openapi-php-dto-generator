# Validation notes

[← back to the main README](README.md) · [support matrix](README.support-matrix.md) · [performance](README.performance.md) · mode guides: [runtime](README.runtime.md) · [symfony](README.symfony.md) · [laravel](README.laravel.md) · [laravel-data](README.laravel-data.md) · [yii3](README.yii3.md)

How this library reads the parts of the OpenAPI and JSON Schema vocabulary where a careless reading and
a correct one give different verdicts. Every item is pinned by a test.

For the keyword-by-keyword answer per mode, see the [support matrix](README.support-matrix.md).

A few behaviours worth knowing when validating against the schema:

- **`format: date-time` is read leniently, on purpose.** OpenAPI and JSON Schema define `date-time` as
  RFC 3339 `date-time`: `2026-03-10T12:00:00Z` or `2026-03-10T12:00:00.5+02:00` — the offset is
  REQUIRED, and the note in RFC 3339 §5.6 lets an application write a space in place of the `T` and
  `t` / `z` in lower case. This generator is deliberately more lenient: it accepts a missing offset,
  with a `T` or a space (`2026-03-10T12:00:00`, `2026-03-10 12:00:00`), because clients send both and
  a strict reading would refuse requests that work today. The space is taken in that offset-less
  spelling only: `2026-03-10 12:00:00Z` is refused in every mode but symfony. A value without an offset is read in the server's
  timezone (`date_default_timezone_get()`), so send an offset where the instant matters: a local time
  that zone skips is moved forward by the gap, as PHP moves it — `2026-03-29T02:30:00` under
  Europe/Belgrade is read as `03:30:00+02:00`, and it is not refused. Refused
  everywhere: a calendar overflow (`2026-02-30`), a fraction without an offset, and anything else PHP's
  parser would merely guess at (`now`, `yesterday`). An offset out of range (`+25:00`, `+02:60`) or
  without its colon (`+0200`) is refused in every mode but symfony, whose own `DateTime` constraint
  accepts it; `--wire-validation` refuses it there too (README.support-matrix). In runtime mode one reader (`DtoServiceSupport::parseDateTime()`) answers for
  every position — a typed `DateTimeImmutable` property, a list item, a union branch, a value held as
  decoded data and `DtoValidator` — so a value is never accepted in one place and refused in another
  (`DateTimeAgreementTest`). 3.0 keeps this reading; the per-mode details (lowercase `t`, Symfony's
  free-form parser) are in the [support matrix](README.support-matrix.md).
- **A fractional second has no length limit; PHP keeps six digits (5.3.15).** RFC 3339 §5.6 sets no
  limit, and .NET writes seven digits, Go and Java nine: `2026-02-10T12:00:00.1234567Z` is accepted, and
  the `DateTimeImmutable` holds `.123456` — the digits past the sixth are cut, not rounded, so
  `.9999999` stays in its second. A value that must keep more than microseconds belongs in a string
  property. yii3 hands the string to its hydrator as it came, and reads seven to nine digits only
  ([README.yii3](README.yii3.md#setup-you-must-not-skip-part-two-ext-intl-for-dates)).
- **`format: date` is a calendar day, and has no zone (5.3.15).** It is judged the same in every
  process zone: `2011-12-30`, a day Pacific/Apia skipped as a whole when it moved across the date line,
  was refused under that zone alone. The object built is midnight in the process zone, as before.
  Runtime and laravel build a day that zone has no midnight for at midnight UTC, so `format('Y-m-d')`
  gives back the day sent; symfony, laravel-data and yii3 hand the string to their framework's reader,
  which rolls such a day into the next — run those under a zone that skipped no day (UTC) if such dates
  reach you.
- **`const`, `enum` and `uniqueItems` compare JSON values.** Numbers `1` and `1.0` are equal; strings and booleans are distinct from numbers. Object key order is ignored, list order is preserved. Integer identity remains exact beyond 2^53 while values fit PHP integers. Equality traversal that exceeds its depth limit is rejected.
- **Numeric bounds are independent.** In OpenAPI 3.1, `minimum: 10` together with `exclusiveMinimum: 1` requires both `>= 10` and `> 1`; the same applies to maximum bounds. The boolean OpenAPI 3.0 spelling still modifies its matching inclusive bound. Integer format bounds also remain active beside explicit bounds.
- **Equivalent plain spellings generate the same code (3.0).** Before generation the document is read in one spelling: `type: [integer]` is `type: integer`; a `type` list is written in the order `string`, `integer`, `number`, `boolean`, `array`, `object`, `null` (so `type: [integer, string]` declares `string|int`); a 3.0 `minimum: 2, exclusiveMinimum: true` is the numeric `exclusiveMinimum: 2`, and a 3.0 boolean flag without its bound in the same schema is ignored, as 3.0 says; an `integer`'s bound written `1.0` is `1`, and its `multipleOf: 1` is dropped; a 3.1 `const` whose value cannot be an enum case (a boolean, null, a fraction) is the one-value `enum` — a string or integer `const` stays a scalar, while a one-value `enum` of a string or integer stays an enum class; `items: true` / `{}` and `required: []` are dropped, and so is `additionalProperties: true` beside named `properties` (on an object without them it still makes the field a map) — unless the document uses `unevaluatedProperties` / `unevaluatedItems` (or, for `additionalProperties`, `minProperties`); a string format (`date`, `email`, `uuid`, …) beside a `type` that admits no string is dropped; a 3.1 `examples: [x]` with one value is the docblock's `example`.
- **Nullable values still satisfy every independent assertion.** `type: [string, "null"]` permits null for the type check; `const`, `enum`, `not`, conditionals and composition still apply, so `type: [string, "null"], enum: [a, b]` rejects null — list `null` among the members to allow it. String and numeric keywords such as `minLength` and `minimum` do not apply to null. The 3.0 `nullable: true` keyword is the exception for `enum` and `const`, below.
- **`allOf` keeps each branch independently.** Repeating `minimum: 10` and `minimum: 1` means both must hold, regardless of branch order. Folding must not replace the stricter branch or spread `nullable` into another branch.
- **Null is a collection member.** `[null, null]` has two items and violates `uniqueItems: true`; `{ "x": null }` has one property. Missing DTO fields are distinguished through presence metadata.
- **`type: array` means a JSON array (list).** A value passes only when it is a PHP list (sequential integer keys from `0`). An associative array is treated as a JSON object, not an array — so a getter returning `array_filter(...)` (which may leave non-contiguous keys) should wrap the result in `array_values(...)`.
- **`anyOf` needs one matching branch, `oneOf` exactly one.** An input two `oneOf` branches accept is refused with `matches more than one allowed oneOf branch` — `oneOf: [{type: string}, {type: string, minLength: 1}]` refuses `"abc"`. Where a union is HYDRATED, branches are tried in declaration order and the first that fits builds the value, so list the most specific branch first.
- **`unevaluatedProperties` / `unevaluatedItems` (JSON Schema 2019-09/2020-12, OpenAPI 3.1).** Like `additionalProperties: false` / a suffix `items`, but annotation-aware: a key or index counts as "evaluated" when it is covered by this schema *or* by any in-place applicator that actually applies (`allOf`, a passing `anyOf`/`oneOf` branch, the taken `if`/`then`/`else` arm, a triggered `dependentSchemas`) — recursively, to any nesting depth. Only what is left over is checked. They are enforced on the non-materialized paths (raw lists, inline maps). A composed object with named properties is materialized into a dedicated DTO; there runtime mode refuses an undeclared key at deserialization (`getObjectConstraints()`, since 2.15.0), while the hydrating modes drop it.
- **`contentEncoding` / `contentMediaType` / `contentSchema` (JSON Schema 2019-09/2020-12, OpenAPI 3.1).** Enforced as assertions on strings: the value must decode under `contentEncoding` (`base64`, `base16`, `quoted-printable`, `7bit`/`8bit`/`binary`; an unknown codec such as `base32` is accepted leniently), the decoded bytes must parse when `contentMediaType` is a JSON type (`application/json` or any `+json`), and the parsed document must satisfy `contentSchema`.
- **`$defs` (JSON Schema) is folded into `components.schemas`.** A `$defs` map (in the root document or an external file) and any `#/$defs/X` pointer — local `#/$defs/X` or cross-file `other.yaml#/$defs/X` — are normalized to `components.schemas` at load time, so `$defs`-style specs generate the same as `components`-style ones. A `$ref` into a subschema-local `$defs` (`#/components/schemas/Foo/$defs/Bar`) resolves too — it names that schema like any other pointer into a component.
- **Parameters serialized via `content`.** A parameter that uses `content: {application/json: {schema}}` instead of a plain `schema` is supported: the schema is extracted and its JSON-string value is decoded before validation and casting (malformed JSON is a clear error).
- **`type: integer` accepts a number with a zero fractional part** (JSON Schema 2020-12 §6.1.1), so a payload of `42.0` is a valid integer while `42.5` is not. Runtime, laravel, laravel-data and yii3 accept it, hydration included. Symfony mode cannot: its serializer type-checks the `int` property before any generated constraint runs, and rejects `42.0` with a denormalization error. yii3 errs the other way too — its hydrator casts to the declared type first, so `42.5` arrives as `42` and is accepted. See the [support matrix](README.support-matrix.md).
- **`type: object` refuses a JSON array.** `{"tags":[1,2]}` where the schema says object is rejected — it used to be accepted and read as a map keyed `0..n-1`. The distinction lives in the RAW body: once PHP decodes it, a JSON object whose keys are exactly `0..n-1` and a JSON array are the same value. So the check runs where the raw body is still reachable — the runtime deserializer decodes it itself, the generated Laravel `FormRequest` hands `withValidator()` the undecoded body, and laravel-data reads the bound request's body. Symfony and yii3 cannot: `#[MapRequestPayload]` and the yii3 hydrator build the object first, so there it stays accepted — unless the application runs the generated `validateOpenApiBody()` first (5.0, README.symfony / README.yii3, "Judging the body as the client sent it").
- **Error messages are the same sentence in every mode**, differing only in how the subject is named:

  | Mode | Sentence |
  |---|---|
  | runtime | `param "tags" must contain unique items.` |
  | symfony | `field "tags" must contain unique items.` |
  | laravel | `field "tags" must contain unique items.` — keyed by `tags` in the error bag |
  | laravel-data | `field "tags" must contain unique items.` — keyed by `tags` in the error bag |
  | yii3 | `field "tags" must contain unique items.` |

  This holds for every keyword the interpreter owns (`oneOf`, `anyOf`, `not`, `contains`, `if`/`then`, `propertyNames`, `unevaluated*`, …) and is pinned by `tests/Parity/InterpreterMessageParityTest`. Since 5.0 the interpreter owns every keyword of a Laravel or laravel-data component. In symfony and yii3 (and a Laravel parameters class) a keyword the framework has its own rule for keeps the FRAMEWORK's message — `exclusiveMinimum` reads *"This value should be greater than 3."* in Symfony mode — so your own translations still apply; the symfony / yii3 `validateOpenApiBody()` recipe answers in the interpreter's sentences. `--messages-class` words the interpreter's sentences your way.
- **Extended string formats.** Beyond the common set, these are validated: `uri-reference`/`iri-reference`, `uri-template` (RFC 6570), `idn-hostname`, `relative-json-pointer`. Unknown formats are accepted (per spec, an unknown `format` is an annotation, not an assertion).
- **`contentEncoding: base64` accepts the empty string.** Empty content is validly encoded as nothing, so an empty value passes the encoding check; the rest is checked strictly, and `!!!` or a mispadded `QQ=` are refused. Use `minLength: 1` when the field must actually carry content.
- **`format: uri` accepts a URI, not only a URL.** `urn:isbn:0451450523`, `urn:uuid:…`, `mailto:` and `tel:` are valid absolute URIs under RFC 3986 and are accepted. An authority-based URI (anything after the scheme starting with `//`) is still judged as a URL, so `http://[` stays refused.
- **`uint64` cannot be checked at its own boundary.** `18446744073709551615` (the maximum) and `18446744073709551616` (one past it) are the same IEEE-754 double once `json_decode()` is done, so nothing downstream can separate them; the boundary value is accepted rather than refusing a legal maximum. Carry such a field as `type: string` with a `pattern` when the exact range matters. **`int64` was described here as having no such gap, and that was wrong** — it has exactly the same
  one, and unlike `uint64` it is fixable. `(float)PHP_INT_MAX` rounds UP to 2^63 (2^63-1 has no
  double), so a value one past the maximum used to pass the guard and wrap to `PHP_INT_MIN`: sending
  `9223372036854775808` stored `-9223372036854775808` and validated clean. Since 2.15.30 a float at or
  beyond ±2^63 is refused with `must be within integer range (…)`. Nothing legal is lost, because both
  int64 extremes FIT an int and arrive from `json_decode()` as `integer`, never as a float — which is
  precisely what `uint64` cannot say about its own maximum.
- **`type: number` is a PHP `float`.** An integer past 2^53 sent to a `number` field is rounded when
  it is hydrated, before any keyword runs, so `const: 9007199254740993` on such a field refuses its own
  value. `type: integer` keeps it exact — declare the field `integer` when it only carries integers.
- **`const` / `enum` cannot tell `{}` from `[]`, or `{"0":"a"}` from `["a"]`.** The document is read
  into PHP arrays, where the two are one value; the same holds for a hydrated map in every mode but
  runtime. Avoid object `const`/`enum` members whose keys are empty or `0..n-1`.
- **A PCRE-only escape in a `pattern` keeps its PCRE meaning, with a warning.** `\h`, `\R`, `\N`, `\K`,
  `\A`, `\z` and the like are not ECMA-262: under its `u` flag they are a syntax error, without it plain
  letters. The author almost certainly meant the PHP reading (`\h` = horizontal whitespace), so that is
  what is checked — and generation warns, because a JavaScript validator would refuse or read the same
  pattern differently. `\d`, `\w`, `\b` and `\v`, which BOTH define, are given their ECMA-262 meaning.
- **A `pattern` with nested repetition (`(a+)+`) stops generation.** It runs on every request, and on some
  input PCRE tries every split: `^([a-z]+ ?)+$` takes ~200,000 steps to refuse a 17-character value, and PHP's
  `pcre.backtrack_limit` (1,000,000) lets each value spend that. Generation tries each pattern on short hostile
  strings and refuses the ones that blow up, naming them. Rewrite such a pattern without nested repetition —
  an atomic group `(?>…)` or a possessive quantifier `++` where the pieces cannot overlap — or generate with
  `--allow-backtracking-patterns` to keep it with a warning. The check is at generation, not a step limit on
  each request: no limit tells a long valid value of an ordinary pattern (40 KB of base64 under
  `^(?:[A-Za-z0-9+/]{4})*…$` needs ~10,000 steps) from a short value built against a nested repetition. As
  everywhere, a `maxLength` beside a `pattern` bounds what one value can cost.
- **A refusal lists a hundred failures at most.** A list of a hundred thousand wrong members is refused
  for the first hundred: a container stops walking its members once it holds that many failures, and in
  symfony and yii3 the objects of one validation share the limit. Below it every failure is reported, in
  the order it always was; a client that gets exactly a hundred may have more to fix. The cut is made when
  the message is put together, so an element or a member with several failures fills only the room left —
  the hundred is never passed. The limit is a
  constant (`DtoValidator::MAX_REPORTED_ERRORS`, `OPENAPI_MAX_VALIDATION_ERRORS` in the generated traits),
  not an option.
- **Nesting is refused past a depth, with one failure.** Every mode refuses at 256 levels
  (`DtoValidator::MAX_VALIDATION_DEPTH`, `OPENAPI_MAX_VALIDATION_DEPTH`), but the modes count
  differently. runtime, laravel and laravel-data count one walk from the body's root: every schema level,
  the last scalar included. symfony and yii3 validate each nested DTO on its own: between DTOs they count
  the object's path, and schema levels only inside one DTO's own walk. So the first refused depth of a
  valid body can differ by one level of data between the two groups: a class that holds itself
  (`next: $ref Node`) is refused at 254 nested objects in runtime and the Laravel modes and at 255 in
  symfony and yii3; a map of itself at 127 vs 128; a list of a `oneOf` + `allOf` union of itself at 63
  vs 64. A body nested past the limit is refused once, where the limit is met, not once per level.
- **Known cost (laravel, laravel-data): a recursive `oneOf` of several `allOf` members told apart by `not`.**
  A schema like `Tree: oneOf [allOf [$ref Node, {required: [x1]}], allOf [$ref Node, {not: {required: [x1]}}], …]`
  with `Node.kids: [Tree]` is judged in milliseconds, but building the DTO from a valid body grows with
  the body faster than linearly: a 6.6 KB body takes seconds with four members (5.3.15 did not finish a
  1.5 KB one). The other three modes take a fraction of a second. Cap the body size in front of such an
  endpoint; a linear build is planned for 6.0.
- **`multipleOf` is decimal.** `0.3` is a multiple of `0.1` and `1e-12` is not: both numbers are read
  at their shortest decimal spelling and divided exactly. A float computed in PHP (`3 * 1e-8`, one ulp
  off) still passes when its ratio is a whole, non-zero number within `1e-9`.
- **An `integer` bound is exact past 2^53.** `maximum: 9007199254740992` refuses `9007199254740993`: the comparison stays on integers while both the value and the bound are integers, instead of casting through a float that cannot tell the two apart.
- **`idn-email` means the DOMAIN too.** `a@пример.рф` validates, not just `ф@example.com`. PHP's own
  filter allows Unicode before the `@` and requires ASCII after it, so the domain is checked with the
  same RFC 5890 rule `idn-hostname` uses (with or without the `intl` extension). Plain `format: email`
  stays ASCII-only — that is the difference between the two. Since 2.15.28.
- **In 3.0, keywords beside a `$ref` are honoured, not ignored — a deliberate deviation.** The 3.0
  specification says any sibling of `$ref` is ignored, so `{$ref: …, nullable: true}` should produce a
  non-nullable type. It produces a nullable one here, because that spelling is the standard workaround
  for a nullable reference in 3.0, the ecosystem's tools read it the same way, and obeying the letter
  would quietly change the type of a property thousands of documents describe correctly. In 3.1 the
  siblings are permitted by the specification itself, so there the behaviour needs no defence. The
  same reading covers the fragment spelling `allOf: [{$ref: …}, {nullable: true}]` (either order): a
  3.0 `nullable` fragment beside a lone reference makes the reference nullable, as
  `{allOf: [{$ref: …}], nullable: true}` does — strictly, a `nullable` without a `type` beside it says
  nothing. Every spelling of a 3.0 reference with keywords beside it reads as
  `{allOf: [{$ref: …}], <keywords>}`.
- **In 3.0, `nullable: true` admits null beside an `enum` or `const` that does not list it — a
  deliberate deviation.** OpenAPI 3.0.3 says `nullable` only adds null to `type` and that other
  keywords "may disallow the use of null", so `nullable: true, type: string, enum: [a, b]` would refuse
  `null`. It accepts `null` here, inline and through a `$ref` to such a component: a document writing
  `nullable` next to an `enum` means "one of these, or null", the ecosystem's tools read it that way,
  and 2.15.48 did too. Members other than null are still checked. The 3.1 spelling
  `type: [string, "null"]` is plain JSON Schema and stays strict — there `enum` must list `null` itself.
- **In 3.0, null is one match of a `oneOf`, however many branches are `nullable` — a deliberate
  deviation.** `oneOf: [{type: integer, nullable: true}, {type: string, nullable: true}]` accepts
  `null`: read literally, both branches match it and the `oneOf` fails, but a document putting
  `nullable` on each branch (or on a reference to a nullable component beside another) means "one of
  these, or null". Every other value is judged by the `oneOf` as written. The 3.1 spelling
  `oneOf: [{type: [integer, "null"]}, {type: [string, "null"]}]` is plain JSON Schema and refuses
  `null` — write `anyOf: [{type: "null"}, {oneOf: [...]}]` there to mean the same thing.
- **A 3.0 `nullable` belongs to its own branch.** In `allOf: [{oneOf: [$ref Count, {type: boolean}]},
  {type: number, nullable: true}]` the `nullable` adds null to the second member only, and the first
  still refuses it; likewise `{anyOf: [{$ref: Count}, {type: null}], type: integer}` refuses `null`
  through its `type`. Before 5.0 both accepted `null`: a folding step carried the `nullable` over the
  whole schema.
- **A malformed `required` or an unknown `type` stops generation.** `required` must be a list of
  property names — written as a bare string it used to drop the requirement in silence, leaving the
  property optional — and a `type` must be one JSON Schema defines, since an unrecognised one left the
  value unchecked by anything. Both since 2.15.35. The 3.1 list form of `type` is checked member by
  member; `null` is accepted whatever version the document claims.
- **A boolean IS a schema.** `true` accepts every value and `false` accepts none, wherever a schema
  may stand: `items`, `contains`, `not`, `propertyNames`, `if`/`then`/`else`, `contentSchema`, each
  entry of `properties` / `patternProperties` / `dependentSchemas`, and each branch of `allOf` /
  `anyOf` / `oneOf` / `prefixItems`. The common one is closing a tuple — `prefixItems: [...]` with
  `items: false` refuses an item past the declared positions. (`additionalProperties: false` and
  `unevaluatedItems` / `unevaluatedProperties` have always read the boolean; for them it is the
  ordinary spelling.) A `false` refusal reads *"is not allowed by the schema"* — the document did not
  write `not`, so neither does the message, in any of the five modes; an item refused by
  `items: false` is named by its index (`tags[0]`, runtime `"tags".0`). `DtoValidator` has read the
  boolean in every position listed above since 2.15.27.

  **The generator carries it into every one of those positions as of 2.15.38** — runtime mode, and
  laravel / laravel-data with it. Getting there took two releases: `allOf` was not merely dropped
  before 2.15.37, it stopped generation outright with a PHP `TypeError` and wrote no files at all;
  and `properties`, `not`, `prefixItems` and `dependentSchemas` dropped the boolean until 2.15.38.
  `prefixItems` did the worst of it — a boolean member scrubbed to `[]`, which IS the empty schema, so
  a document CLOSING a tuple position emitted a class that accepted anything there.

  Since 2.15.39 **every mode enforces every one of those positions**, and the parity matrix pins it
  keyword by keyword. Symfony and yii3 needed two fixes rather than one: their shared constraint
  filter read those keys only when the value was an array, AND the interpreter emitted into the
  generated class gated the same keys on `is_array()` a second time — so fixing the filter alone
  changed no verdict at all.
- **An empty schema matches everything.** `items: {}`, `contains: {}` and `additionalProperties: {}` apply — and, importantly, mark their targets as evaluated, so a neighbouring `unevaluatedItems: false` or `unevaluatedProperties: false` does not reject a valid payload.
- **How far `uri-reference`/`iri-reference` go.** RFC 3986's grammar (RFC 3987's for the `iri-` forms, which add every character from U+00A0 on), relative forms included: `not_a_uri`, `#frag` and `../a?b` are valid references and accepted; `###` (two fragments), a broken percent-escape (`%zz`), a malformed host (`http://[`), a space, a `"` or a colon in the first segment of a relative path (`1:b`, which reads as a scheme) are refused (5.4; before, only whitespace and control characters were). Read as browsers and PHP read it, not to the letter of the RFC: `[` `]` `{` `}` `|` `^` and a backtick are taken in a path, a query or a fragment (`/users/{id}`, `?ids[]=1`, `?q=a|b`), brackets in a host only around an IP literal — the same for `uri` and `iri` (owner decision 5.4.0). `format: hostname` is RFC 1123 (letters, digits, hyphens; a hyphen pair anywhere; an A-label as any label); `idn-hostname` keeps IDNA2008.