# Upgrading from 3.x to 4.0

[← back to the main README](README.md)

4.0 adds one method to `DtoDeserializerInterface`, and that is the only reason it is a major release:
a class of your own that implements the interface must add it. Generated code, the options and every
mode's output for an existing document are otherwise unchanged — except that a list body whose items
are written in place now gets a class for the item (see below).

## Checklist

1. `composer require michaelalexeevweb/openapi-php-dto-generator:^4.0`.
2. **Runtime mode: replace the copied services** (`--runtime-services-directory` does it) — the copied
   `DtoDeserializerInterface` and `DtoDeserializer` gained the method.
3. A class of your own implementing `DtoDeserializerInterface` (a decorator, a test double): add
   `deserializeStream()`, below.
4. Regenerate. New classes may appear; none is renamed or removed.

## `DtoDeserializerInterface::deserializeStream()`

```php
/**
 * @template T of object
 * @param class-string<T>|string $itemType
 * @return ($itemType is class-string<T>
 *     ? ($itemsNullable is true ? Generator<int, T|null, mixed, void> : Generator<int, T, mixed, void>)
 *     : Generator<int, mixed, mixed, void>)
 */
public function deserializeStream(
    Request $request,
    string $itemType,
    bool $itemsNullable = false,
    ?string $itemTemporalFormat = null,
): Generator;
```

It reads a body that is a stream of JSON values — `application/x-ndjson`, `application/jsonl`,
`application/json-seq` — one value at a time. A decorator hands the call on:

```php
public function deserializeStream(Request $request, string $itemType, bool $itemsNullable = false, ?string $itemTemporalFormat = null): Generator
{
    return $this->inner->deserializeStream($request, $itemType, $itemsNullable, $itemTemporalFormat);
}
```

A test double that never reads such a body can throw `LogicException` from it.

## New classes for items written in place

A request body that is a list of objects written in place —

```yaml
requestBody:
  content:
    application/json:
      schema: { type: array, items: { type: object, properties: { id: { type: integer } } } }
```

— generated no class at all in 3.x, so nothing could read it item by item. 4.0 generates one for the
item, named after the operation: `…PostRequestItem`, read with `deserializeCollection()`. The same holds
for an `itemSchema` written in place under a stream media type: `…PostRequestLine` for JSON lines,
`…PostRequestRecord` for `application/json-seq`. A list of `$ref` items is unchanged: its items are the
component's class.

If a class of that name already exists in your output — a component called `StepsPostRequestItem`, say —
the new one is told apart the way two inline schemas of one path always are, by the path parameters or a
number.
