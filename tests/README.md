# Tests

This directory contains PHPUnit tests for the OpenAPI DTO Generator. One directory per area: `Runtime`,
`Symfony`, `Laravel`, `LaravelData`, `Yii3` (one per generation mode), `Parity` (the same payloads through
all five modes — the source of [the support matrix](../README.support-matrix.md)), `Golden` (the emitted
corpus, snapshotted), `Target` (`--php` / `--mode=<mode>:<version>` profiles), `Cli`, `Schema` (the
document normalization that runs before generation), `Docs` (the READMEs held to the code), `Recipe` (the
README recipes, run), `Fuzz`, and `Differential` (this checkout against a release).

## Running Tests

### Local (macOS/Linux)
```bash
php vendor/bin/phpunit
```

### Make
```bash
make test     # the suite
make check    # the suite, PHPStan and the code style checks
```

### Run specific test
```bash
php vendor/bin/phpunit --filter testPathAndQueryParameters
```

## Test Coverage

The generator's core features in runtime mode, `tests/Runtime/GenerateDtoCommandTest.php` (a small
selection of the suite — every mode has its own directory beside it):

### ✅ Path and Query Parameters
- **testPathAndQueryParameters** - Verifies path and query params DTO generation
- **testPathParametersAreAlwaysRequiredAndQueryRequiredSupportsStringFlags** - Regression test ensuring path params are always required (non-nullable)

### ✅ Nullable allOf Support
- **testNullableAllOfWithSingleRef** - Single $ref in nullable allOf produces `?TypeName`
- **testNullableAllOfWithMultipleRefs** - Multiple $refs in allOf create merged DTO with all properties (last definition wins)

### ✅ Request Body Generation
- **testRequestBodyPostGeneration** - POST request body DTOs
- **testRequestBodyPatchGeneration** - PATCH request body DTOs

### ✅ Response Schema Generation
- **testInlineResponseSchemaGeneration** - Inline response schemas without $ref

### ✅ Description Support
- **testDescriptionSupport** - Property descriptions in PHPDoc comments

### ✅ Default Values
- **testDefaultValuesSupport** - Default values for properties and parameters
- **testQueryParametersWithDefaults** - Default values in query parameters

### ✅ Enum Generation
- **testEnumGeneration** - String and integer enum generation
- **testNestedEnumGeneration** - Enums nested in properties and array items

### ✅ Nested Schemas
- **testNestedSchemaGeneration** - Nested object schemas without their own definitions

### ✅ Inheritance (allOf)
- **testAllOfWithInheritance** - Parent/child class relationships with property override detection

### ✅ Union Types
- **testOneOfGeneration** - oneOf unions as interfaces
- **testAnyOfGeneration** - anyOf unions as interfaces

### ✅ Discriminator
- **testDiscriminatorSupport** - Polymorphic schemas with discriminator

### ✅ Utility
- **testGeneratedFilesCount** - Ensures correct number of files generated
- **testNamespaceIsCorrect** - Custom namespace handling
- **testOutputDirectoryIsCleanedBeforeGeneration** - Directory cleanup

## Golden Corpus Snapshot

`tests/Golden/GoldenCorpusTest.php` generates three corpora in **every** mode and compares the whole
output, byte for byte, against one text file per corpus and mode (a header with the file count, the total
line count and the file inventory, then every generated file). Each is generated for the MINIMUM target
(PHP 8.3, the oldest framework version):

- `OpenApiExamples/example-3.0.yaml` → `tests/Golden/snapshots/<mode>.snapshot.txt`;
- `OpenApiExamples/example-3.1.yaml`, the spellings only 3.1 writes → `<mode>.openapi31.snapshot.txt`;
- `OpenApiExamples/example-multi-file/api.yaml`, a root document with a sibling file and a nested
  directory, run through the console command as `--file` → `<mode>.multi-file.snapshot.txt`.

The same corpora are generated for the MAXIMUM target too — every PHP and framework capability on
(`--php=8.5`, `--mode=symfony:8.2`, …). Where that changes the output it has its own snapshot,
`<mode>[.<corpus>].max.snapshot.txt`; where it does not, there is no `.max` file and the test asserts the
output equals the minimum snapshot.

Further tests parse every generated file of every corpus with `php -l` and check its imports, so a
snapshot can never pin unparsable PHP.

Every emitter change shows up here as a reviewable diff — including things a fragment assertion
cannot see, such as a file or a constant that stopped being emitted.

To accept a deliberate change, regenerate the snapshots and read the diff before committing:

```bash
UPDATE_GOLDEN_CORPUS=1 php vendor/bin/phpunit --filter GoldenCorpus   # or: make golden
git diff tests/Golden/snapshots
```

## Release Differential

`make differential BASE=<tag>` compares this checkout with a release (default: the latest tag): the
generated code of a seeded fuzz corpus in all five modes, the runtime verdicts on it, and copies of the two
versions' DTOs and services mixed. Every difference must be a reviewed entry of
`tests/Differential/allowed.php`; anything else fails it. It is a release gate, not part of `make test`
(only its fast cross-version part, `CrossVersionCopyTest`, is). See
[tests/Differential/README.md](Differential/README.md).

## Nightly Soak

The soaks in `tests/Fuzz/*SoakTest.php` run a small budget in every CI job. `.github/workflows/soak.yml`
runs them every night at 40-50 times that budget, in shards, each shard on a seed of its own: the base seed
is the date (`YYYYMMDD`, or the `seed` input of a manual run) and shard `n` runs `SOAK_SEED = base * 10 + n`.
A failed shard prints its replay command and uploads its findings (`SOAK_REPORT`) as an artifact:

```bash
SOAK_SEED=202612220 SOAK_SCHEMAS=5000 vendor/bin/phpunit tests/Fuzz/CompositionSoakTest.php
```

The knobs: `SOAK_SEED`, `SOAK_SCHEMAS` (schemas in all), `SOAK_BATCH` (schemas per generated document and
process), `SOAK_REPORT` (a file every finding is appended to). The failing batch's name, `seed S, schemas
A-B`, says which slice of the run to look at.

## Mutation Testing

`infection.json5` mutates the runtime services the validator and the deserializer are built from (the
keyword services, `DtoVerdict`, `DtoValidationRecord`, `DtoStreamReader`, `DtoScalarCasting`,
`DtoUnionSchema`, `DtoClassRules`) against `tests/Mutation/phpunit.xml` — `tests/Runtime` (but its three
slowest generation tests) and `tests/Schema`. `.github/workflows/mutation.yml` runs it weekly;
`minCoveredMsi` is a ratchet, raised when new tests kill more mutants. Locally (pcov or Xdebug needed):

```bash
php -d memory_limit=2G -d pcov.enabled=1 vendor/bin/infection --threads=max
php -d memory_limit=2G -d pcov.enabled=1 vendor/bin/infection --threads=max --filter=src/Service/DtoVerdict.php --show-mutations
```

The workers run in parallel, so a test that generates into a fixed directory beside itself names it through
`Tests\OutputDirectory::of()`, which gives each worker its own.

## Test Fixtures

Test documents are located in `tests/fixtures/` — among them:

- **test-all-features.yaml** - Comprehensive test covering all features
- **path-query-required-coercion.yaml** - Edge cases for parameter requirements
- **external-ref\*/** - multi-file documents for `$ref` placement
- **json-schema-test-suite/** - cases from the JSON Schema Test Suite, with the expected verdicts

## Requirements

- PHP 8.3+ (the `.max` snapshots are linted only on PHP 8.5+; below that those tests skip)
- PHPUnit 10.5+
- the dev dependencies in `composer.json`: Symfony 7.4 or 8.x, `illuminate/*` 11.1+, `spatie/laravel-data`
  4.23+, the yiisoft packages; yii3 tests with temporal properties need `ext-intl`

## Notes

- Path parameters are **always required** in generated DTOs, regardless of `required` flag in spec (OpenAPI standard)
- Query parameters respect `required` flag and support tolerant parsing (`'true'`, `'1'`, `'yes'`, `'on'`)
- Runtime-mode DTOs are `final` classes whose properties are all `private readonly` constructor parameters; Symfony-mode DTOs keep `readonly` on required (constructor) properties and expose setters for optional ones
- Parent classes in inheritance chains don't have `final` modifier

