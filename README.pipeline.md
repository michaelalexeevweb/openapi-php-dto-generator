# How it works: from a schema to a DTO

[← back to the main README](README.md) · [support matrix](README.support-matrix.md) · [performance](README.performance.md) · mode guides: [runtime](README.runtime.md) · [symfony](README.symfony.md) · [laravel](README.laravel.md) · [laravel-data](README.laravel-data.md) · [yii3](README.yii3.md)

Since 5.0 the generator keeps two jobs apart: **judging** a request and **building** a DTO from it. Each
schema is first turned into one reference form, the *wire schema*. Every request is judged against that
form before anything is built, and the PHP types the DTO is built with are checked against it at
generation time. This page shows that pipeline. [UPGRADE-5.0](UPGRADE-5.0.md) lists what it changed for
users, and [Validation notes](README.validation.md) the readings it documents.

## The whole picture

```mermaid
flowchart LR
    doc[/"OpenAPI document<br/>3.0 or 3.1"/]

    subgraph gen ["Generation — once, at build time"]
        direction TB
        g1["1 · Read and normalize<br/>one spelling for every schema"]
        g2["2 · Classify<br/>class or value? null or not?"]
        g3["3 · Wire schema<br/>the reference each class is judged by"]
        g4["4 · Type soundness<br/>PHP types never narrower than the wire schema"]
        g5["5 · Emit<br/>classes, enums, union interfaces"]
        g1 --> g2 --> g3 --> g4 --> g5
    end

    subgraph run ["Runtime — every request"]
        direction TB
        r1["Read<br/>decode JSON, undo parameter styles"]
        r2["Judge<br/>against the wire schema"]
        r3["Build<br/>the DTO, no checks of its own"]
        r1 --> r2 --> r3
    end

    doc --> gen
    gen -->|"DTO classes +<br/>getOpenApiSchema()"| run
    r2 -->|refused| err(["ValidationFailedException<br/>every violation, one message each"])
    r3 --> dto(["DTO"])
```

The wire schema is the **reference**. The judge reads it, the type check reads it, and the soak tests that
guard the generator compare against it. When two places disagree, the wire schema is right and the other
one is the bug.

## Generation

```mermaid
flowchart TB
    doc[/"OpenAPI document"/] --> load

    subgraph s1 ["1 · Read and normalize"]
        load["DocumentLoader<br/>files, external $ref"]
        norm["SchemaNormalizer<br/>3.0 nullable / 3.1 type lists → one form<br/>'X or null' marked once"]
        load --> norm
    end

    subgraph s2 ["2 · Classify — one answer per question"]
        kinds["SchemaKinds<br/>which JSON types a schema admits"]
        nulls["NullStance<br/>does it admit null?"]
        reg["SchemaRegistry · TypeResolver<br/>classes, enums, unions, PHP types"]
        kinds --> reg
        nulls --> reg
    end

    subgraph s3 ["3 · Wire schema"]
        wire["WireSchema::of(class)<br/>the document's schema as JSON Schema<br/>$ref → x-php-schema-of · documented readings applied"]
    end

    subgraph s4 ["4 · Type soundness"]
        sound{"does the PHP type<br/>hold every value<br/>the wire schema lets through?"}
        keep["keep the type"]
        widen["widen it:<br/>nullable → array → mixed"]
        sound -->|yes| keep
        sound -->|no| widen
    end

    subgraph s5 ["5 · Emit"]
        emit["RuntimeEmitter · SymfonyEmitter · LaravelEmitter · …<br/>getOpenApiSchema() carries the wire schema"]
    end

    norm --> s2 --> wire --> sound
    keep --> emit
    widen --> emit
```

### 1 · Read and normalize

A schema can be written many ways that mean the same thing: `nullable: true` in 3.0, `type: [string,
"null"]` in 3.1, `anyOf: [S, {type: "null"}]`, a `$ref` with siblings. The normalizer rewrites them all
into one form, so everything after it asks one question once instead of recognising every spelling.

### 2 · Classify: one answer per question

Two questions decided most of the defects the soaks found, because each class used to answer them its own
way. Now each has one answer, and everyone asks it:

```mermaid
flowchart LR
    q1(["class or value?"]) --> kinds["SchemaKinds::admitted()"]
    q2(["admits null?"]) --> nulls["NullStance::of()"]

    kinds --> reg["SchemaRegistry"]
    kinds --> wire["WireSchema"]
    kinds --> sound["TypeSoundness"]
    nulls --> cls["SchemaClassifier"]
    nulls --> wire
```

- **Class or value.** A schema is written as a class only when it admits objects alone. `{type: [string,
  array]}`, `{type: string, properties: …}` or a union with a scalar member are values (`string`,
  `mixed`, …). The one reading beyond JSON Schema is the OpenAPI convention for components: no `type`, keys
  described → an object (README.support-matrix).
- **Null.** Every keyword that can refuse null is read as JSON Schema reads it: `type`, `enum`, `const`,
  `allOf` (all members), `anyOf` (one), `oneOf` (exactly one), `not`, `if` / `then` / `else`, `$ref`. The
  OpenAPI 3.0 readings live here and nowhere else. `nullable` belongs to its own branch. In a `oneOf`, null
  counts once however many branches are nullable (README.validation).

### 3 · Wire schema: the reference

`WireSchema::of()` writes, for every class, the document's schema as plain JSON Schema: references
resolved, a reference to another generated class named by `x-php-schema-of`, a cycle written once under
`$defs`, the documented 3.0 readings spelled out. It is what `getOpenApiSchema()` returns, and the only
thing a request is judged by.

### 4 · Type soundness: never narrower

The body is judged before it is built, so a value the wire schema accepts must also fit the PHP type that
holds it. `TypeSoundness` checks every property, item and map value. Where the type would refuse a value
the wire schema lets through, the type is widened, never the schema narrowed:

```mermaid
flowchart LR
    t["declared type<br/>e.g. Fox"] --> c1{"holds it all?"}
    c1 -->|yes| ok(["Fox"])
    c1 -->|only null is missing| n(["?Fox"])
    c1 -->|only lists are left| a(["array"])
    c1 -->|anything else| m(["mixed"])
```

Typical cases: a union with a `true` branch, an `enum` beside a branch that admits more of its type, a
`DateTime` where a branch lets any string through, a union interface whose member is never written.

## Runtime: read → judge → build

```mermaid
sequenceDiagram
    autonumber
    participant App as Your controller
    participant D as DtoDeserializer
    participant V as Validator (wire)
    participant DTO as Generated DTO

    App->>D: deserialize($request, Probe::class)
    D->>D: read — decode JSON, undo query / form styles
    D->>DTO: getOpenApiSchema()
    DTO-->>D: wire schema
    D->>V: judge the whole body against it
    alt violations
        V-->>D: every violation
        D-->>App: ValidationFailedException
    else valid
        V-->>D: valid
        D->>DTO: build — no checks of its own
        Note over D,DTO: a null the judge let through is built as null,<br/>the type was made nullable for it (step 4)
        DTO-->>App: Probe
    end
```

The builder obeys the verdict. Before 5.0 the builder judged as it built, and the two could answer
differently: a value refused while building though the schema took it, or the other way round.

## How the pipeline is checked

Every answer above is checked against an independent JSON Schema validator ([opis/json-schema](https://github.com/opis/json-schema)) on random
schemas, by three soak tests; three more hold every framework mode to runtime's answers:

```mermaid
flowchart LR
    gen["random schema<br/>allOf / anyOf / oneOf / not / if,<br/>every keyword"] --> place
    place["put it in 4 places<br/>inline · component · nested · list item"] --> generator["generate the DTOs"]
    generator --> probe["send probe values"]
    probe --> ours["our verdict<br/>accepted / refused, built back"]
    probe --> oracle["opis verdict"]
    ours --> cmp{"same?"}
    oracle --> cmp
    cmp -->|yes| next(["next schema"])
    cmp -->|no| finding(["finding → a bug,<br/>or a documented reading"])
```

| Soak | What it compares |
|---|---|
| `CompositionSoakTest` | `allOf` / `anyOf` / `oneOf` over components; the verdict, and the DTO written back |
| `KeywordSoakTest` | every keyword, alone and combined |
| `VersionSpellingSoakTest` | the 3.0 spelling of a schema against its 3.1 spelling: both must answer alike |
| `FrameworkCompositionSoakTest` | the same compositions in all five modes, runtime the reference: each must generate, and answer each body as runtime does (since 5.3.4) |
| `FrameworkKeywordSoakTest` | every keyword in all five modes, as a property and as a list item, judged against runtime (since 5.3.4) |
| `ParameterSoakTest` | query, path, header and cookie parameters in every mode against runtime (since 5.3.3) |
| `OddShapeSoakTest` | OpenAPI oddities (`OddSchemaGrammar`: discriminators over scalars and `null`, mapping variants, `$ref` to what is no schema, keywords on the wrong type or of the wrong type, 3.0 and 3.1 spellings mixed) in every place a schema stands, all five modes: refused cleanly, or every class lints and loads; runtime's judge a few bodies without crashing (since 5.4) |
| `ResponseSoakTest` | runtime DTOs built by hand with any value their PHP types permit: writing and judging them throws only what is documented, and `validate()` agrees with the deserializer on what `toJson()` wrote (since 5.4) |

Every refusal a soak meets keeps the shape of its violations (`ViolationShape`): one per message line, a known
code, a subject that is a path, `message()` the line it stands beside (since 5.4).

Each soak takes `SOAK_SCHEMAS` (how many schemas) and `SOAK_SEED` (which ones), and fails on any
finding that is not a documented reading (`SOAK_STRICT=1`). A release needs several 100 000-schema runs
with new seeds to come back empty, then one run of 1 000 000.

```bash
SOAK_STRICT=1 SOAK_SCHEMAS=100000 SOAK_SEED=17 vendor/bin/phpunit tests/Fuzz/KeywordSoakTest.php
```
