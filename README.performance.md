# Performance

[← back to the main README](README.md) · [support matrix](README.support-matrix.md) · mode guides: [runtime](README.runtime.md) · [symfony](README.symfony.md) · [laravel](README.laravel.md) · [laravel-data](README.laravel-data.md) · [yii3](README.yii3.md)

How long a payload takes to bind, validate and normalize in each mode — measured, with the benchmark in
the repository so you can re-measure on your own hardware instead of believing this page.

```bash
php bin/benchmark                       # 20000 iterations, plain output
php bin/benchmark --iterations=100000
php bin/benchmark --markdown            # the tables below
```

The tables below were measured on 5.0.0; [5.0 vs 4.0.4](#50-vs-404) puts them beside the release before,
on the same machine. Sections that describe an older release say so.


## Method

One payload, one schema, every mode:

- **the schema** mixes what real documents mix — bounded scalars, a `pattern`, a generated enum, a
  `date-time`, a nested DTO, a list of 3 nested DTOs, a string map, an integer list, and one `oneOf` of
  `integer`/`uuid`. That last one is deliberate: a schema the native rules cover entirely would flatter
  the framework modes by never reaching their second layer;
- **the payload** is VALID. A failing payload is a different measurement (both frameworks short-circuit);
- 200 warm-up calls before every timed loop, so autoloading and the serializer's metadata caches are not
  in the numbers;
- `hrtime()` around N iterations, divided by N. Milliseconds per operation.

**What is outside the timer**: building the HTTP `Request`. That is the caller's cost in every mode, and
leaving it in would have measured `symfony/http-foundation` rather than this library. Runtime mode gets a
second row that puts it back, because reading the request according to the document is a thing only that
mode does at all.

**The steps are not the same shape in every mode, and that is the point:**

| | Order |
|---|---|
| runtime | bind the payload into the DTO → validate the OBJECT → normalize |
| symfony | denormalize into the DTO → validate the OBJECT → normalize |
| laravel | validate the ARRAY → hydrate from the validated keys → `toArray()` |
| laravel-data | validate the ARRAY → hydrate through laravel-data's pipeline → its `toArray()` |
| yii3 | hydrate the OBJECT → validate it → `getData()` |

Comparing `bind` to `bind` is fair. Comparing the ORDER is not — a Laravel FormRequest validates before
anything is hydrated, by design.

Numbers below: **PHP 8.5.11 (CLI) on an Apple M3 Pro, opcache off, JIT off, pcov off, 20000
iterations**, all five modes from `bin/benchmark` so the columns are comparable, measured with 5.0.0 on
2026-12-13. Six runs of the same command, alternated with six runs of 4.0.4 in separate processes, each
release with its own vendor directory; the tables are the median of each row. Across the six, every row
stayed within 4% of its median except symfony's validate (one run 4% high) and the Laravel rows near
0.001 ms, which move in the fourth decimal, the resolution. The machine was not quiet — an IDE and a
browser were running — so read the absolute values as indicative.

Editions of this page up to 3.0 were measured on PHP 8.4.14; the two sets are not comparable figure for
figure.

**pcov off matters.** The 2.15.118 edition of this page was measured with the pcov extension loaded and
enabled, and that alone roughly doubles every figure here (runtime bind 0.14 ms against 0.06 ms, Laravel
validate 1.53 ms against 0.68 ms, same code). The two editions are not comparable figure for figure; the
ratios between modes mostly are. If your CLI has pcov or Xdebug, run with `php -d pcov.enabled=0` or
the numbers measure the extension. yii3
needs **ext-intl** — the shared spec has a `date-time` property, yii3 emits it with `#[ToDateTime]`, and
`yiisoft/hydrator` lists the extension as what that attribute needs. Without it `bin/benchmark` drops the
yii3 column rather than faking it.

Earlier editions of this page were measured on PHP 8.5.9 in a Linux container, so the two sets are not
comparable figure for figure. Absolute values will differ on your machine, and some ratios move between
runs. Re-measure rather than quote.


## Per step

| Step | runtime | symfony | laravel | laravel-data | yii3 |
|---|---:|---:|---:|---:|---:|
| bind / hydrate | 0.0660 ms | 0.1244 ms | **0.0018 ms** | 0.0483 ms | 0.0757 ms |
| validate | **0.0431 ms** | 0.0476 ms | 0.1211 ms | 0.2070 ms | 0.1211 ms |
| normalize | 0.0051 ms | 0.0437 ms | **0.0011 ms** | 0.0202 ms | 0.0073 ms |
| normalize + validate | **0.0486 ms** | 0.0913 ms | 0.1222 ms | 0.2271 ms | 0.1284 ms |

yii3 is the one mode whose `bind` does NOT validate — that is its defining difference, so the two rows
are separate code paths rather than one split in two. What an action actually pays — `ValidatingHydrator`,
which runs the raw `#[Validate]` checks before the cast and then the object's rules, plus reading the
verdict — is measured as its own row: **0.3113 ms**.


## Round trip

Bind + normalize, then the same with validation added:

| | runtime | symfony | laravel | laravel-data | yii3 |
|---|---:|---:|---:|---:|---:|
| without validation | 0.0711 ms | 0.1681 ms | **0.0029 ms** | 0.0685 ms | 0.0830 ms |
| with validation | **0.1142 ms** | 0.2157 ms | 0.1240 ms | 0.2755 ms | 0.2041 ms |

So validation adds ~60% to a runtime round trip, ~28% to a Symfony one and ~2.5× to a yii3 one. Since
5.0 the Laravel round trip is beside runtime's: a component is judged by one generated interpreter, not
by Laravel walking a rule array.


## Where Laravel's millisecond goes

Splitting the Laravel validate step, 5.0 beside 4.0.4 (same machine and runs as above):

| | 4.0.4 | 5.0.0 |
|---|---:|---:|
| the framework alone, empty rule set | 0.0054 ms | 0.0053 ms |
| the framework + the generated `rules()` | 0.7114 ms | **0.1185 ms** |
| the generated interpreter alone (`withValidator()`) | 0.0338 ms | 0.0555 ms |

**Up to 4.x the cost was `illuminate/validation` evaluating the rules, not the generated code.** Running
~20 rule entries — parsing rule strings, resolving messages, expanding the dotted and `*` wildcard paths,
`Rule::enum` — took the millisecond, and the emitted interpreter was 5% of the step. 5.0 writes no Laravel
rules for a component: `rules()` holds one judge on its first key and `sometimes` on the others, so what
is left is the framework building a validator and the generated judge over the whole payload. The
interpreter row grew because it now judges everything the rules used to.

If Laravel validation cost matters for your throughput, the lever is still the number of rule paths: a
FormRequest's own extra rules are evaluated by Laravel as before.


## What laravel-data costs, and why

It runs the SAME judge and the SAME emitted interpreter as laravel mode, so nothing extra is being
checked:

| | laravel | laravel-data | ratio |
|---|---:|---:|---:|
| hydrate | 0.0018 ms | 0.0483 ms | 27× |
| validate | 0.1211 ms | 0.2070 ms | 1.71× |
| `toArray()` | 0.0011 ms | 0.0202 ms | 18× |
| `from($request)` — validate + hydrate in one call | — | 0.2799 ms | — |

The hydration and normalization ratios are the expected shape of the trade: laravel mode runs
straight-line generated code over an array, laravel-data runs a reflective pipeline over a cached
`DataClass` — casts, pipes, `Optional` resolution, nested `Data` objects. That is exactly what buys the
things the generator no longer has to emit, and both numbers are still well under a tenth of a
millisecond.

Validate is now 1.7× Laravel's: the judge costs the same in both, and what laravel-data adds is resolving
its own rule set and running its pipeline — a fixed cost that the 4.x rule walk used to hide. Up to 4.x
the VALIDATE step was 1.2× and, before that, 2.0×; the reason was never extra checking. Splitting it is
how that was found and then closed.

**The five rows below are a SEPARATE, older measurement** — a one-off split during the 2.11.0
investigation, 4000 iterations on the host rather than in the container, so read them against each other
and not against the tables above. They are kept because the shape of the gap is the point, not its
absolute size:

| | ms |
|---|---:|
| the emitted `rules()` call itself | 0.0004 ms |
| laravel-data resolving its own rule set (`getValidationRules()`) | 0.1820 ms |
| `illuminate/validation` over the EMITTED rules | 1.0640 ms |
| `illuminate/validation` over the RESOLVED rules | 1.0586 ms |
| `validate()` end to end | 1.3556 ms |

The two rule sets now have the same entries and cost the same to evaluate, so what is left is
laravel-data's own resolution — 13% of that step — plus its pipeline. Before `#[WithoutValidation]` was
emitted on nested-`Data` properties the resolved set was ours PLUS a `Closure` on `tags.*`, its nested-data
rule resolution, which Laravel ran once per item of the collection while the `tags.*.id` paths this
generator emitted were still evaluated on top: 1.9635 ms to evaluate instead of 1.0586 ms. That was found
as a correctness bug — one missing nested key produced two messages — and fixing it took 39% off this step
and 45% off `from($request)`. See [README.laravel-data.md](README.laravel-data.md) for the attribute.

So the lever is the same as in laravel mode: **the rule set, not the generated code.**

`from($request)` (0.2799 ms) is not cheaper than doing the two steps separately (0.0483 + 0.2070 =
0.2553 ms) — it is the same work plus reading and decoding the request body. It is one call, not a faster
one.


## On real schemas

The benchmark spec is one shape. The same three steps over SEVEN request bodies of a production
application — list filters, a body with a discriminated union, nested lists of objects, enum-typed
filters — generated in all five modes with 2.15.116. Each payload is a full valid one built from the
schema (every property set, lists of three), accepted by all five modes before timing; 5000 iterations,
mean of two runs, same host. Round trip = bind + validate + normalize, in ms.

This table has NOT been re-run since: the runtime column is from before 2.15.118, which took about a
third off runtime's bind and validate on eight bodies of the same application (the
[2.15.118 changelog entry](CHANGELOG.md) has those numbers). The other columns are unaffected — that
release changed only the runtime services. It was not re-run for 3.0 either, and it shares the 2.15.118
edition's setup — pcov enabled — so its absolute values are roughly twice what the tables above would
give. Read it across its own columns only.

| Body (payload size) | runtime | symfony | laravel | laravel-data | yii3 | yii3 action path |
|---|---:|---:|---:|---:|---:|---:|
| a union behind a nullable `allOf` (49 B) | 0.037 | 0.072 | 0.165 | 0.322 | **0.029** | 0.038 |
| a list of objects (97 B) | **0.087** | 0.174 | 0.487 | 0.615 | 0.149 | 0.187 |
| report filters (216 B) | **0.108** | 0.186 | 0.535 | 0.704 | 0.140 | 0.199 |
| nested lists of objects (408 B) | **0.280** | 0.548 | 1.035 | 1.452 | 0.512 | 0.644 |
| a create body, 13 fields (460 B) | 0.271 | 0.277 | 2.043 | 2.586 | **0.194** | 0.286 |
| a contact with nested lists (639 B) | **0.570** | 1.066 | 2.415 | 3.300 | 0.988 | 1.245 |
| report filters with id lists (1170 B) | 0.616 | 0.528 | 2.233 | 2.887 | **0.402** | 0.638 |

"yii3 action path" is `ValidatingHydrator` plus the verdict, which is what an action runs; the yii3
column is the three steps alone, like the others.

What the real bodies add to the picture above:

- **The ordering holds.** Runtime, Symfony and yii3 stay within ~2× of each other on every body; the two
  Laravel modes are 3–9× behind on every one, and laravel-data a further 1.2–1.9× behind Laravel.
- **Laravel's cost is still the rule evaluation.** Hydrate and `toArray()` never pass 0.01 ms; validate
  is 0.16–2.4 ms and grows with the number of rule paths — the `.*` wildcard rules of nested lists most.
- **Size is not the driver; shape is.** The 1170-byte filter body is cheaper than the 639-byte contact in
  every mode: a list of integers is one rule, a list of objects is a rule per field per item.


## What a process pays before the first request

Every number above is steady state. A freshly booted PHP process pays some of it once, and that
cost is worth naming because it is where a spec-driven library can quietly become expensive.

**The document is not read at runtime.** It is parsed once, when you run the generator, and ends up
as a literal `const` array inside the generated class. There is no YAML to load per process, no
schema tree to build, no cache to warm or invalidate — the constraints are already PHP, and opcache
treats them like any other code.

What a process does pay, measured on the benchmark's own spec — its 4 generated classes — with
2.15.118 (five fresh processes, PHP 8.4.14, Apple M3 Pro, pcov enabled; the range is over four of them;
not re-measured for 3.0):

| | ms |
|---|---:|
| `require_once` of the 4 generated classes | 0.54 – 0.76 |
| first `deserialize()` — per-class metadata, built once | 0.83 – 0.87 |
| every `deserialize()` after that | 0.108 – 0.125 |

The fifth process is left out of the ranges and not hidden: it was the first one started and came back
at 1.4 ms and 5.6 ms for the first two rows — a cold file cache, which is a real cost on a fresh
deploy but not one this library controls. Treat the first two rows as an order of magnitude, not a
figure.

The metadata step reflects over the DTO once per class per process and reads its source file to
resolve the short class names used in docblocks; both results are cached for the lifetime of the
process. On a long-lived worker this happens on the first request and never again. On a
process-per-request setup it happens every time, so budget roughly a millisecond for a corpus this
size — it grows with the number of DISTINCT DTO classes a request touches, not with payload size.

The lever, if this matters to you, is the number of distinct DTO classes on the hot path — not
anything in the generator's flags. Nothing here has been measured against opcache's file cache or a
preloader; both would plausibly help, and neither is a claim this page is willing to make without
numbers.

## Reading the rest of the table

- **Laravel hydration is ~37× faster than runtime and ~69× faster than Symfony** because
  `fromValidated()` is straight-line generated code over an array it already has. Runtime binds from an
  HTTP request (sources, casts, presence tracking); the Symfony serializer and laravel-data both
  resolve types by reflection.
- **`toArray()` is ~40× faster than the Symfony serializer** for the same object, ~5× faster than
  runtime's normalizer and ~18× faster than laravel-data's. Same reason: emitted code versus a generic,
  reflective one. yii3's `getData()` is the same shape of code and lands beside runtime's, at 0.007 ms.
  At these sizes the fourth decimal is the resolution, so the Laravel ratios are approximate.
- **Runtime pays for what only it does.** Its extra row — binding from a freshly built request, 0.0711 ms
  against 0.0660 ms — is parameter sources, `style`/`explode` and multipart encoding. No other mode can do
  that at any price; see the [support matrix](README.support-matrix.md).
- **yii3 sits between runtime and laravel-data end to end.** It has no serializer in the path and no rule
  array to walk: the work is `yiisoft/validator` attributes over an object, plus the one `#[Callback]` the
  interpreter lives behind.


## 5.0 vs 4.0.4

The same `bin/benchmark` run against both releases, NEW and OLD alternated in separate processes, six runs
each, 20000 iterations, PHP 8.5.11 as above; median of each row, NEW ÷ OLD. Rows not listed are within
±2% — every symfony and yii3 row among them, and every bind and normalize.

| Row | 4.0.4 | 5.0.0 | ratio |
|---|---:|---:|---:|
| laravel validate | 0.7474 ms | 0.1211 ms | **0.16×** |
| laravel round trip, with validation | 0.7503 ms | 0.1240 ms | 0.17× |
| laravel-data validate | 0.8928 ms | 0.2070 ms | **0.23×** |
| laravel-data `from($request)` | 0.9801 ms | 0.2799 ms | 0.29× |
| runtime validate | 0.0355 ms | 0.0431 ms | **1.21×** |
| runtime bind | 0.0624 ms | 0.0660 ms | 1.06× |
| runtime round trip, with validation | 0.1029 ms | 0.1142 ms | 1.11× |

- **Laravel and laravel-data: 4–6× faster validation.** `rules()` holds one generated judge instead of a
  Laravel rule per path, so `illuminate/validation` no longer parses, resolves and walks ~20 rule entries.
- **runtime validate: +21%, ~8 µs.** The row is `DtoNormalizer::validate()`, which since 5.0 judges the
  JSON the object will be sent as, by the class's wire schema: it writes that JSON first, then judges it,
  where 4.x checked the object's properties.
- **runtime bind: +6%, ~4 µs.** `deserialize()` judges the whole body by the wire schema before it builds,
  and the building that follows checks nothing; the two together cost a little more than 4.x's checks
  made while building.


## 3.0 vs 2.15.169

The same `bin/benchmark` (the file did not change between the two) run against both releases, OLD and
NEW alternated in separate processes, six runs each, 20000 iterations; median of each row, NEW ÷ OLD.
Rows not listed are within ±5% on both PHP builds — every Symfony, Laravel and laravel-data row among
them, and runtime's bind and validate.

| Row | 2.15.169 | 3.0.0 | ratio | on PHP 8.5 |
|---|---:|---:|---:|---:|
| yii3 bind (hydrate) | 0.0558 ms | 0.0662 ms | **1.19×** | 1.20× |
| yii3 round trip, without validation | 0.0609 ms | 0.0712 ms | 1.17× | 1.19× |
| yii3 validating hydrator + verdict | 0.2420 ms | 0.2636 ms | 1.09× | 1.11× |
| yii3 round trip, with validation | 0.1509 ms | 0.1615 ms | 1.07× | 1.09× |
| runtime normalize | 0.0035 ms | 0.0039 ms | 1.11× | 1.20× |
| runtime bind | 0.0594 ms | 0.0609 ms | 1.03× | 1.01× |
| runtime round trip, with validation | 0.0954 ms | 0.0968 ms | 1.01× | 1.01× |
| laravel validate | 0.6821 ms | 0.6855 ms | 1.00× | 1.00× |

The ms columns are host PHP 8.4.14 (the setup above). The yii3 rows varied under 2% across the six runs
of each release, so a 19% change there is real, not noise; the widest spread on any row was 7% (OLD
`runtime: bind`), which is why the ±5% rows are called unchanged.

- **yii3 hydration is the one real regression, ~20%.** 3.0 emits a public constructor for the DTO —
  every argument optional, `X|stdClass $p = new stdClass()` meaning "not sent" — and `create()` now
  delegates to it. `yiisoft/hydrator` resolves constructor arguments before it fills properties, so it
  now walks ten parameters per object (five objects in this payload) that 2.15.169 did not have. The
  `id` properties also became `int|float` with two extra `#[Callback]` checks; that shows in the
  validating hydrator, not in `validate` itself, which is unchanged.
- **runtime normalize: +0.4 µs per call**, 11–20% of a step that costs 4 µs. `DtoNormalizer` now drops
  keys with `array_diff_key()` instead of `unset()`, which copies the array once per DTO it visits. It
  does not show in the round trip.

### On PHP 8.5

The same A/B in a Docker container, PHP 8.5.13 with intl, opcache off, each release's own vendor
directory mounted as installed on the host. The ratio column above is that run; its absolute values are
not shown beside the host ones because the container is a different environment, and 3.0.0 is within 2%
of 2.15.169 on every other row there too. Neither release printed a warning or a deprecation on 8.5 —
not in the benchmark, not when 2.15.169 generated its golden corpus in all five modes, not when linting
the generated files.

### Generation

Wall clock of `bin/console` per mode, host PHP 8.4, five runs each alternated, median. A process start
alone is ~0.11 s of each figure.

| Mode | 2.15.169, its corpus | 3.0.0, its corpus | 3.0.0, the 2.15.169 corpus |
|---|---:|---:|---:|
| runtime | 0.256 s (80 files) | 0.260 s (94 files) | 0.239 s (0.98×) |
| symfony | 0.241 s (77 files) | 0.282 s (92 files) | 0.244 s (1.03×) |
| laravel | 0.331 s (106 files) | 0.389 s (121 files) | 0.343 s (1.07×) |
| laravel-data | 0.333 s (80 files) | 0.400 s (94 files) | 0.341 s (1.06×) |
| yii3 | 0.306 s (80 files) | 0.353 s (95 files) | 0.307 s (1.06×) |

The 3.0 corpus (`example-3.0.yaml`) is ~17% larger than 2.15.169's (`test.yaml`) in bytes and in
generated files, which is most of the 15–20% between the first two columns. On the SAME document 3.0
generates within 7% of 2.15.169, at most ~20 ms on this document, runtime mode slightly faster.


## What this is not

- **Not a throughput claim.** These are per-operation costs of one payload shape. Your schema, payload
  size and PHP build decide your numbers — a 3-item list is not a 300-item one, and cost grows with the
  payload, not with the size of the document.
- **Not a reason to pick a mode.** Every figure here is a fraction of a millisecond except the rule
  evaluation in the two Laravel modes, and that is the framework's own validator doing the work you asked
  it to do. Pick a mode by what the [support matrix](README.support-matrix.md) says it can enforce and by
  which error envelope your application already speaks.
- **Not measured with laravel-data's structure cache on.** The benchmark boots the package with
  `data.structure_caching` disabled, so nothing is measured warm that would be cold in CI. Whether
  `php artisan data:cache-structures` moves these numbers is untested here — the split above suggests a
  little, since producing the rule set is now the only part of the gap left, at 0.18 ms.
- **Not asserted by the test suite.** `bin/benchmark` measures; it does not fail. A performance regression
  will not break your build — re-run it when you care.
