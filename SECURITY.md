# Security policy

[← back to the main README](README.md)

## Supported versions

Fixes are released on the latest `5.x` minor line only. Upgrade to the newest release before reporting —
the issue may already be fixed.

| Version         | Supported |
|-----------------|-----------|
| latest `5.x`    | ✅        |
| anything older  | ❌        |

## Reporting a vulnerability

Please **do not open a public issue** for a security problem.

Report it privately through GitHub:
[Report a vulnerability](https://github.com/michaelalexeevweb/openapi-php-dto-generator/security/advisories/new)
(Security tab → "Report a vulnerability").

Include what you can of:

- the affected version and generation mode (runtime, symfony, laravel, laravel-data, yii3);
- a minimal OpenAPI document and payload that reproduce it — with invented names, not your
  production schema;
- what happens and what you expected.

You will get an acknowledgement within a few days. A confirmed issue is fixed in a new release, published
with a GitHub security advisory; reporters are credited unless they ask not to be.

## Scope

In scope: the generator itself (what it reads and the files it writes), the code it generates, and the
runtime services (`DtoDeserializer`, `DtoNormalizer`, `DtoValidator`) — for example generated code that
accepts data the schema forbids, or a document that makes the generator write outside its output
directory.

### What a document can make the generator read

The OpenAPI document is input like any other: generate only from documents you trust as much as the code they
turn into. Within that, the generator limits what a document can reach:

- a `$ref` reads files only inside the tree of the document (or under a `--ref` you name), only `.yaml`, `.yml`
  and `.json` files, and only files that are an OpenAPI or JSON Schema document, or a file of schemas — and what
  a root claims is checked: `openapi` / `swagger` must hold a version, `$schema` must name a JSON Schema or
  OpenAPI dialect (`json-schema.org`, `spec.openapis.org`), `components` must hold component sections, `paths`
  path items, `$defs` / `definitions` schemas. A file admitted by its shape alone (a schema whole, bare named
  schemas, groups of them) must be schema keywords at every level, with no `default`, `example(s)` or `const` on
  a schema that describes nothing but its `type`. A configuration file beside the spec is refused, and nothing of it is printed: a
  framework's `secrets.yaml` or `services.yaml`, a `composer.json` or deployment parameters with a `$schema` of
  their own tool, a pipeline's root `definitions`, a chart's `values.yaml`, typed settings
  (`database: {type: string, default: …}`). Keep secrets out of files that are schemas: a JSON Schema file
  with a secret on a property's `default` would still be read;
- the keywords the generator writes for its own readings (`x-php-*`, `x-openapi-recurse`, …) are taken out of
  every schema it reads, wherever a pointer found it;
- a document whose compositions would make the generator read more than 20 000 schemas for one component, or
  more than 40 000 for the whole run (every file it reads included; twenty per schema node written, for a
  larger document), or (in the laravel modes) walk more than 100 000 property paths for one class, is refused
  instead of run. A reference is counted as what it reaches in any spelling — this file's name before it,
  another file, a pointer deeper into a component — and a component inlined under `patternProperties`,
  `propertyNames` or another applicator no class is written for is counted where it is inlined. Below these
  limits, generation takes seconds, and the output of the most expanding shapes stays under about 20 MB.

Out of scope: vulnerabilities in your application's own logic, and in dependencies — report those to
their maintainers.
