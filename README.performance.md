# Performance

[← back to the main README](README.md) · [support matrix](README.support-matrix.md) · mode guides: [runtime](README.runtime.md) · [symfony](README.symfony.md) · [laravel](README.laravel.md) · [laravel-data](README.laravel-data.md) · [yii3](README.yii3.md)

How long a payload takes to bind, validate and normalize in each mode — measured, with the benchmark in
the repository so you can re-measure on your own hardware instead of believing this page.

```bash
php bin/benchmark                       # 20000 iterations, plain output
php bin/benchmark --iterations=100000
php bin/benchmark --markdown            # the tables below
```

The tables below were measured on 3.0.0 and describe how 3.x validated; see [5.0](#50) for what changed
since and has not been re-measured on the reference setup.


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

Numbers below: **PHP 8.4.14 (CLI) on an Apple M3 Pro, opcache off, JIT off, pcov off, 20000
iterations**, all five modes from `bin/benchmark` so the columns are comparable, measured with 3.0.0 on
2026-12-04. Six runs of the same command, alternated with six runs of 2.15.169 in separate processes;
the tables are the median run. Across the six, every row stayed within 4.5% of its median, most
within 2%; the Laravel rows near 0.001 ms move in the fourth decimal, which is the resolution. The machine was not quiet — an IDE,
a browser and an idle Docker VM were running — so read the absolute values as indicative.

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
| bind / hydrate | 0.0605 ms | 0.1180 ms | **0.0015 ms** | 0.0436 ms | 0.0661 ms |
| validate | **0.0320 ms** | 0.0328 ms | 0.6822 ms | 0.8214 ms | 0.0902 ms |
| normalize | 0.0039 ms | 0.0376 ms | **0.0010 ms** | 0.0181 ms | 0.0050 ms |
| normalize + validate | **0.0375 ms** | 0.0704 ms | 0.6831 ms | 0.8396 ms | 0.0951 ms |

yii3 is the one mode whose `bind` does NOT validate — that is its defining difference, so the two rows
are separate code paths rather than one split in two. What an action actually pays — `ValidatingHydrator`,
which runs the raw `#[Validate]` checks before the cast and then the object's rules, plus reading the
verdict — is measured as its own row: **0.2623 ms**.


## Round trip

Bind + normalize, then the same with validation added:

| | runtime | symfony | laravel | laravel-data | yii3 |
|---|---:|---:|---:|---:|---:|
| without validation | 0.0643 ms | 0.1556 ms | **0.0025 ms** | 0.0618 ms | 0.0711 ms |
| with validation | **0.0964 ms** | 0.1884 ms | 0.6847 ms | 0.8832 ms | 0.1612 ms |

So validation adds ~50% to a runtime round trip, ~21% to a Symfony one, and ~2.3× to a yii3 one —
and dominates both rule-based modes completely. Which is worth one more measurement before drawing a
conclusion.


## Where Laravel's millisecond goes

Splitting the Laravel validate step:

| | ms |
|---|---:|
| the framework alone, empty rule set | 0.0049 ms |
| the framework + the generated `rules()` | 0.6516 ms |
| the generated interpreter alone (`withValidator()`) | **0.0277 ms** |

**The cost is `illuminate/validation` evaluating the rules, not the generated code.** Building a
`Validator` is free; running ~20 rule entries — parsing rule strings, resolving messages, expanding the
dotted and `*` wildcard paths, `Rule::enum` — is what takes the millisecond. The emitted interpreter, the
part this library actually wrote, is 4% of the step.

That also makes the interpreter the fastest validator here for the same schema — 0.028 ms against
runtime's 0.032, Symfony's 0.033 and yii3's 0.090 — for a boring reason: it is a specialized walk over a
literal `const` array, with no reflection, no metadata cache and no per-property object graph.

If Laravel validation cost matters for your throughput, the lever is the rule set, not this library: fewer
paths in `rules()` (Laravel evaluates each one) has a far bigger effect than anything the generator emits.


## What laravel-data costs, and why

It runs the SAME rule array and the SAME emitted interpreter as laravel mode, so nothing extra is being
checked:

| | laravel | laravel-data | ratio |
|---|---:|---:|---:|
| hydrate | 0.0015 ms | 0.0436 ms | 29× |
| validate | 0.6822 ms | 0.8214 ms | 1.20× |
| `toArray()` | 0.0010 ms | 0.0181 ms | 18× |
| `from($request)` — validate + hydrate in one call | — | 0.8988 ms | — |

The hydration and normalization ratios are the expected shape of the trade: laravel mode runs
straight-line generated code over an array, laravel-data runs a reflective pipeline over a cached
`DataClass` — casts, pipes, `Optional` resolution, nested `Data` objects. That is exactly what buys the
things the generator no longer has to emit, and both numbers are still well under a tenth of a
millisecond.

The VALIDATE step used to be 2.0× and the reason was not extra checking either. Splitting it is how that
was found and then closed.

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

`from($request)` (0.8988 ms) is not cheaper than doing the two steps separately (0.0436 + 0.8214 =
0.8650 ms) — it is the same work plus reading and decoding the request body. It is one call, not a faster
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

- **Laravel hydration is ~40× faster than runtime and ~79× faster than Symfony** because
  `fromValidated()` is straight-line generated code over an array it already has. Runtime binds from an
  HTTP request (sources, casts, presence tracking); the Symfony serializer and laravel-data both
  resolve types by reflection.
- **`toArray()` is ~38× faster than the Symfony serializer** for the same object, ~4× faster than
  runtime's normalizer and ~18× faster than laravel-data's. Same reason: emitted code versus a generic,
  reflective one. yii3's `getData()` is the same shape of code and lands beside runtime's, at 0.005 ms.
  At these sizes the fourth decimal is the resolution, so the Laravel ratios are approximate.
- **Runtime pays for what only it does.** Its extra row — binding from a freshly built request, 0.0666 ms
  against 0.0605 ms — is parameter sources, `style`/`explode` and multipart encoding. No other mode can do
  that at any price; see the [support matrix](README.support-matrix.md).
- **yii3 sits between runtime and Symfony end to end**, and ~4.2× under Laravel. It has no serializer in
  the path and no rule array to walk: the work is `yiisoft/validator` attributes over an object, plus the
  one `#[Callback]` the interpreter lives behind.


## 5.0

5.0 judges each payload once, by the class's wire schema, and builds without checks. Two things move the
numbers and are not in the tables above:

- **Laravel and laravel-data no longer have Laravel walk a rule array** for a component: `rules()` holds
  one generated judge and `sometimes`, so "Where Laravel's millisecond goes" and "What laravel-data
  costs" below describe 3.x;
- **runtime judges the decoded body before building** instead of checking while it built.

One indicative run on a development machine (PHP 8.5, `php bin/benchmark --iterations=3000`, one run,
not the reference setup, so not comparable cell by cell with the tables above):

| | runtime | symfony | laravel | laravel-data | yii3 |
|---|---:|---:|---:|---:|---:|
| bind | 0.0771 ms | 0.1415 ms | 0.0019 ms | 0.0681 ms | 0.0886 ms |
| validate | 0.0504 ms | 0.0542 ms | 0.1370 ms | 0.2661 ms | 0.1428 ms |
| normalize | 0.0057 ms | 0.0467 ms | 0.0013 ms | 0.0222 ms | 0.0083 ms |

The Laravel validate step is several times shorter than in 3.0; the others are in the same range. Re-run
`bin/benchmark` on your hardware before relying on any of it.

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
