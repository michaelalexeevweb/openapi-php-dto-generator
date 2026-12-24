# Differential: this checkout against a release

A release gate, outside `make test`: run before tagging a version.

```bash
make differential                 # against the latest X.Y.Z tag
make differential BASE=5.3.15     # against a given release
DIFFERENTIAL_DOCUMENTS=500 make differential
php tests/Differential/run.php --base=5.3.15 --documents=50 --only=generator,runtime --jobs=4 --keep
```

Options of `run.php`: `--base` (env `BASE`), `--documents` (`DIFFERENTIAL_DOCUMENTS`, default 200),
`--seed` (`DIFFERENTIAL_SEED`, default 54), `--jobs` (`DIFFERENTIAL_JOBS`, default the cores, at most 8),
`--only=generator,runtime,cross`, `--work=<dir>`, `--keep`. With 200 documents on 8 cores it takes 1–3
minutes.

Exit code: **0** every difference is an intended change listed in `allowed.php`; **1** a difference
nothing explains, or a known bug of `allowed.php` still shows — the report lists each kind of difference
once, with one example and a count, and the work directory (kept) has all of them in `unexplained.json`;
**2** the run itself broke (a child process died, the base could not be checked out).

## What it compares

The base release is taken from the git tag (`git archive`; a shallow clone falls back to the package's
dist zip in the composer cache — no network). It runs on this checkout's `vendor/` when its
`composer.lock` is the same file, else it gets a `composer install` of its own. The two versions never
share a process: their classes have the same names (`side.php` builds each side's autoloader).

- **Corpus**: seeded documents from the fuzz grammars — keyword soak batches (10 drawn schemas, each in
  the four spellings of `SoakHarness`, with their payloads), `FuzzSpec` documents with their valid values
  and mutations, parameter documents with drawn requests (2 : 2 : 1) — plus the demo corpus
  (`OpenApiExamples/`).
- **Generator**: every document in all five modes, by both versions; the output trees are compared file by
  file, a changed file block by block (warnings and refusals are files too).
- **Runtime**: each version's runtime DTOs through its own services, every case on `deserialize()`, the
  normalizer, and (sampled) collections, NDJSON / JSON-seq streams, `deserializeValue()`, form and query
  bodies, PSR-7, a reused deserializer, hand-built probe DTOs, and the `DtoValidator` flavours on the raw
  schemas. A result is the built value (class and normalized array — never internal state) or the
  exception: class, message, `violations()` as code@subject:params, previous exception.
- **Cross-version copies** (`CrossVersionCopies`, also the phpunit test `CrossVersionCopyTest`): the demo
  corpus generated with `--runtime-services-directory` by both versions, then
  - `cross-base-dtos`: the release's DTOs on this checkout's services, against the release's DTOs on its
    own services (an application that upgrades the package but not yet its generated code);
  - `cross-candidate-dtos`: this checkout's DTOs on the release's services. Not promised by a minor
    release — if it stops working, say so in the CHANGELOG's upgrade notes and allow it here;
  - `upgrade`: the release's copies written first, this checkout's run over the same directory: the
    result must be the files of a fresh run (copies recognised and replaced, nothing stale) and run alike.

  For the `cross-*` sides "base" in a record is the reference run and "candidate" the crossed one.

## `allowed.php`

Each entry is a reviewed difference: `id`, `reason`, `side`, and any of `mode`, `doc`, `where`, `base`,
`candidate` (regexes; base/candidate match a whole changed block or result) and `check` (a closure, for
what a regex cannot say — "same message, only the exception class changed"). A new intended change gets
an entry in the same commit as the change; a difference that is not intended is a bug to fix, not an entry.

`knownBug: true` marks a regression already found and being fixed: its records are grouped under it, but
the gate stays red while it matches anything. When the base moves to a newer release, delete what that
release already contains — the report marks entries that matched nothing.
