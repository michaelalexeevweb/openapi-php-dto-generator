<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Fuzz;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * The schemas of {@see KeywordSoakTest} — every validation keyword the generator supports: type lists with null,
 * `enum` / `const`, string length, `pattern`, `format`, numeric bounds and `multipleOf`, arrays, objects, `not`,
 * `if` / `then` / `else` and the compositions, nested up to three deep — through EVERY mode, runtime the
 * reference. {@see KeywordSoakTest} judged runtime alone against an independent JSON Schema implementation; this
 * soak holds the four framework modes to runtime on the same schemas and payloads, the instances drawn from each
 * schema included, so that a good share of them is accepted.
 *
 *     SOAK_SCHEMAS=100000 SOAK_SEED=7 vendor/bin/phpunit tests/Fuzz/FrameworkKeywordSoakTest.php
 *
 * `SOAK_BATCH` schemas share one generated document per mode, each batch in a process of its own; `SOAK_REPORT`
 * names a file every finding is appended to; `SOAK_SHRINK` shrinks one ({@see testShrinkOneFinding()}).
 */
#[Group('fuzz')]
#[RunTestsInSeparateProcesses]
final class FrameworkKeywordSoakTest extends TestCase
{
    use JudgesEveryModeAsRuntimeDoes;

    private const int DEFAULT_SCHEMAS = 60;
    private const int DEFAULT_BATCH = 30;

    /**
     * Every disagreement this soak found, shrunk to its schema and the body that showed it: each stays judged as
     * runtime judges it, in every mode, on every run of the suite. JSON, as the shrinking wrote it.
     *
     * @var list<array{string, string}>
     */
    private const array REGRESSIONS = [
        // A discriminated `anyOf` inside an `allOf` beside a `$ref` (5.4.0): written beside the `allOf`, it made the
        // class a discriminator base whose members implemented a final class — a fatal on load in every framework mode.
        ['{"allOf":[{"$ref":"#/components/schemas/One"},{"anyOf":[{"$ref":"#/components/schemas/Two"}],"discriminator":{"propertyName":"t"},"format":"uri-template"}]}', '{"t":"Two","x":1}'],
        ['{"allOf":[{"$ref":"#/components/schemas/One"},{"anyOf":[{"$ref":"#/components/schemas/Two"},{"$ref":"#/components/schemas/Four"}],"discriminator":{"propertyName":"t","mapping":{"two":"#/components/schemas/Two","four":"#/components/schemas/Four"}}}],"type":"object"}', '{"t":"two","x":1,"a":2}'],
        ['{"allOf":[{"$ref":"#/components/schemas/One"},{"anyOf":[{"$ref":"#/components/schemas/Two"},{"$ref":"#/components/schemas/One"}],"discriminator":{"propertyName":"t"},"format":"uri-template"}]}', '{"t":"Zzz","x":1}'],
        ['{"not":{"type":"object"}}', '["a","b"]'],
        ['{"type":["object","null"],"additionalProperties":false}', 'null'],
        ['{"type":["array","null"],"items":{"type":["object","null"],"additionalProperties":false}}', '[null,null]'],
        ['{"oneOf":[{"enum":[2.5]},{"type":["object","null"],"minProperties":2},true],"type":"array"}', '[1,1]'],
        ['{"if":{"type":["integer","object","null"]},"then":{"type":"string","pattern":"^[a-c]*$","format":"date"}}', '["a","b"]'],
        ['{"if":{"type":"object"},"then":{"type":["array","null"],"items":{"type":["integer","null"],"minimum":3}}}', '[1]'],
        ['{"anyOf":[{"type":["string","array","null"],"minLength":0,"format":"date-time","maxItems":1},{"type":"string"}]}', '[1]'],
        ['{"type":"array","items":{"not":{"not":{"enum":[true]},"type":"object"},"type":"array"},"minItems":1,"maxItems":2}', '[[1,1,"a"],["a",1]]'],
        ['{"type":"array","items":{"not":{"not":{"enum":[true]},"type":"object"},"type":"array"},"minItems":1,"maxItems":2}', '[[1,"a",1]]'],
        ['{"oneOf":[{"type":["array","null"],"items":{"type":"null"},"minItems":2},{"enum":["one"]}],"unevaluatedProperties":false}', '"one"'],
        ['{"type":"object","patternProperties":{"^x":{"type":"object","properties":{"a":{"enum":[[1,2],2.5,"one"]}},"required":["a"]}}}', '{"a":"a","b":2}'],
        ['{"if":{"not":false,"type":"object"},"then":{"anyOf":[{"enum":[1]},{"oneOf":[false,{"enum":[[1,2]]}]}]},"else":{"type":"array","items":{"type":["array","null"],"prefixItems":[{"enum":[[1,2]]}],"items":false}}}', '[[[1,2]]]'],
        ['{"anyOf":[{"if":{"type":"object","properties":{"c":true},"additionalProperties":{"type":"number","minimum":0,"exclusiveMaximum":7}},"then":{"type":"array","items":{"enum":[null,1]},"minItems":2}},{"enum":[[1,2]]}]}', '[1,2,1]'],
        ['{"type":"array","contains":{"type":"array","items":{"type":["array","null"],"items":{"type":["boolean","null"]},"maxItems":2},"maxItems":3,"contains":{"type":"object","properties":{"c":{"type":"null"}}}},"minContains":2}', '[[[]],[null],[[true]],[[]]]'],
        ['{"oneOf":[false,{"enum":[null]},{"type":"object","properties":{"b":{"type":"string","minLength":1,"format":"hostname"}},"patternProperties":{"^x":{"type":["string","array","null"]}},"additionalProperties":false}],"type":"object"}', '{}'],
        ['{"if":{"oneOf":[{"if":{"type":"integer","maximum":4,"multipleOf":2},"else":{"type":["string","integer"],"maxLength":4,"pattern":"^[0-9]{2,}$","minimum":0,"maximum":9,"multipleOf":3}},{"type":"null"}],"type":"string"},"then":{"type":"array","items":{"type":"null"},"uniqueItems":true}}', 'null'],
        ['{"if":{"type":"object","properties":{"b":{"if":{"type":["integer","null"],"minimum":2},"then":{"type":"null"}}},"dependentSchemas":{"b":{"type":"object","properties":{"b":{"type":"integer","minimum":-1,"maximum":7,"multipleOf":2}},"minProperties":1}}},"then":{"type":"number","maximum":5}}', '[1]'],
        ['{"type":"object","patternProperties":{"^x":{"type":"object","properties":{"a":{"type":"object"},"b":{"type":"object","properties":{"c":{"const":"one"}}},"c":{"if":{"type":["integer","object","null"],"exclusiveMinimum":0,"minProperties":1},"then":{"type":"string","format":"ipv4"}}},"required":["b"]}}}', '{"c":1}'],
        ['{"anyOf":[{"type":["string","number","null"],"maximum":5,"exclusiveMaximum":10},{"type":"object","properties":{"b":{"if":true}},"minProperties":1},{"if":{"if":{"type":["string","array","null"],"pattern":"^.{2}$","format":"uri","maxItems":1},"else":{"enum":[1,2.5,"one"]}}}],"type":"object","unevaluatedProperties":false}', '[]'],
        ['{"type":"object","properties":{"b":{"type":"object","properties":{"a":{"anyOf":[{"type":"number","maximum":8},{"type":["string","null"],"format":"ipv4"},{"type":"string","maxLength":4,"format":"date"}],"unevaluatedProperties":false},"c":{"type":"integer","minimum":0,"maximum":4}},"required":["c"],"maxProperties":3},"c":{"not":{"type":"string","format":"date"},"type":"string"}},"required":["b","c"],"dependentRequired":{"b":["c"]}}', '{"b":{"a":-0.5,"c":3},"c":"ab"}'],
        ['{"if":{"not":{"type":"object","properties":{"b":{"type":"string","format":"date"}},"minProperties":1,"dependentSchemas":{"b":{"type":"object","properties":{"a":{"type":["string","array","null"],"maxLength":2,"maxItems":1}},"minProperties":1}}},"type":"array"},"else":{"type":["array","null"],"items":{"type":["object","null"],"properties":{"c":{"type":["string","null"],"maxLength":5}},"minProperties":1,"maxProperties":2},"uniqueItems":true}}', '[1,1]'],
        ['{"if":{"not":{"type":"object","properties":{"b":{"type":"string","format":"date"}},"minProperties":1,"dependentSchemas":{"b":{"type":"object","properties":{"a":{"type":["string","array","null"],"maxLength":2,"maxItems":1}},"minProperties":1}}},"type":"array"},"else":{"type":["array","null"],"items":{"type":["object","null"],"properties":{"c":{"type":["string","null"],"maxLength":5}},"minProperties":1,"maxProperties":2},"uniqueItems":true}}', '[1]'],
        ['{"if":{"not":{"type":"object","properties":{"b":{"type":"string","format":"date"}},"minProperties":1,"dependentSchemas":{"b":{"type":"object","properties":{"a":{"type":["string","array","null"],"maxLength":2,"maxItems":1}},"minProperties":1}}},"type":"array"},"else":{"type":["array","null"],"items":{"type":["object","null"],"properties":{"c":{"type":["string","null"],"maxLength":5}},"minProperties":1,"maxProperties":2},"uniqueItems":true}}', '[{"c":"abcde"},{"c":""},{"c":"abcde"}]'],
        ['{"if":{"not":{"type":"object","properties":{"b":{"type":"string","format":"date"}},"minProperties":1,"dependentSchemas":{"b":{"type":"object","properties":{"a":{"type":["string","array","null"],"maxLength":2,"maxItems":1}},"minProperties":1}}},"type":"array"},"else":{"type":["array","null"],"items":{"type":["object","null"],"properties":{"c":{"type":["string","null"],"maxLength":5}},"minProperties":1,"maxProperties":2},"uniqueItems":true}}', '[1,"a",1]'],
        ['{"oneOf":[{"type":["integer","object","null"],"minProperties":2},{"type":"object","patternProperties":{"^x":{"type":["object","null"],"properties":{"a":{"type":["string","number","null"],"maxLength":2,"pattern":"b"},"b":{"type":["string","number","null"],"minLength":2},"c":{"enum":["one",2.5]}},"required":["a"],"patternProperties":{"^x":{"type":"number"}},"unevaluatedProperties":{"type":"string"}}}},{"type":"string","minLength":0}],"type":"array"}', '[]'],
        ['{"type":"object","patternProperties":{"^x":{"type":"object","properties":{"a":{"type":"string","format":"uuid"},"b":{"anyOf":[{"type":["string","null"],"minLength":1,"format":"uri"},{"type":["string","number","null"],"minLength":0,"pattern":"^[a-c]*$","exclusiveMinimum":2}],"unevaluatedProperties":false},"c":{"type":"number","maximum":9}},"dependentSchemas":{"a":{"type":"object","properties":{"a":{"type":["string","number","null"],"minLength":0,"maximum":9}},"minProperties":2}}}}}', '{"a":1}'],
        ['{"type":"array","items":{"type":["object","null"],"properties":{"a":{"allOf":[{"type":["string","number","null"],"pattern":"b","maximum":10},{"enum":[true]},{"type":"string","maxLength":3,"format":"email"}]},"b":{"not":{"type":["string","integer"],"format":"date"}}},"required":["b"],"propertyNames":{"type":"string","pattern":"^[a-c]"},"maxProperties":3,"dependentRequired":{"a":["b"]},"dependentSchemas":{"a":{"type":"object","properties":{"c":{"not":{"type":["string","array"],"maxLength":3,"maxItems":1},"type":"integer"}},"minProperties":1}}}}', '[null,{"b":""},null,null]'],
        ['{"allOf":[{"anyOf":[{"type":["array","null"],"items":{"type":"number","minimum":-1}},{"enum":[{"k":1},1,[1,2]]},{"type":"string"}]},{"type":["object","null"],"properties":{"a":{"enum":[null,true]},"b":{"type":"array","items":true,"maxItems":3},"c":{"anyOf":[{"type":"string"},{"enum":[null]},{"type":"string"}]}},"required":["b"],"minProperties":1},{"anyOf":[{"type":["array","null"],"items":{"type":"number","minimum":2,"maximum":5,"multipleOf":0.5}},{"type":["object","null"],"propertyNames":{"type":"string","pattern":"^[a-c]"}},{"const":"one"}]}]}', 'null'],
        ['{"oneOf":[{"type":"object","properties":{"c":{"type":["string","array","null"],"maxItems":1}},"propertyNames":{"type":"string","pattern":"^[a-c]"},"dependentSchemas":{"c":{"type":"object","properties":{"c":{"type":"array","prefixItems":[{"type":["string","number","null"],"maximum":9,"exclusiveMaximum":9}],"items":false,"uniqueItems":true}},"minProperties":2}}},{"not":{"type":"object"}},{"type":"object","properties":{"b":{"not":{"type":["integer","boolean"]}},"c":{"type":["string","null"]}},"additionalProperties":false,"propertyNames":{"type":"string","pattern":"^[a-c]"}}],"type":"array","unevaluatedProperties":false}', '[1,"a",null]'],
        ['{"oneOf":[{"type":"object","properties":{"c":{"type":["string","array","null"],"maxItems":1}},"propertyNames":{"type":"string","pattern":"^[a-c]"},"dependentSchemas":{"c":{"type":"object","properties":{"c":{"type":"array","prefixItems":[{"type":["string","number","null"],"maximum":9,"exclusiveMaximum":9}],"items":false,"uniqueItems":true}},"minProperties":2}}},{"not":{"type":"object"}},{"type":"object","properties":{"b":{"not":{"type":["integer","boolean"]}},"c":{"type":["string","null"]}},"additionalProperties":false,"propertyNames":{"type":"string","pattern":"^[a-c]"}}],"type":"array","unevaluatedProperties":false}', '[1,1]'],
        ['{"if":{"not":{"type":["array","null"],"items":false,"maxItems":4}},"then":{"if":{"if":{"type":"string","minLength":1,"maxLength":2,"format":"date"},"else":{"type":["integer","object","null"],"exclusiveMaximum":10,"multipleOf":2,"minProperties":2}},"then":{"const":null},"else":{"type":"array","items":{"type":["integer","object","null"],"exclusiveMinimum":-1},"minItems":2}},"else":{"type":"object","properties":{"a":{"type":["array","null"],"prefixItems":[{"enum":["one"]}],"items":{"enum":[2.5]}}},"additionalProperties":{"type":"object","properties":{"a":{"type":["string","integer"],"minLength":1,"pattern":"^[0-9]{2,}$"}},"unevaluatedProperties":{"type":["string","integer"],"format":"email","minimum":3,"exclusiveMaximum":5}}}}', '[1,11]'],
        ['{"type":"object","properties":{"a":{"anyOf":[{"type":"string","format":"uuid"},{"if":{"type":"string"},"then":{"type":["string","null"],"minLength":1,"maxLength":4},"else":{"type":"string","maxLength":4,"format":"uri"}}]},"b":{"type":["integer","object","null"],"minimum":2,"exclusiveMinimum":2,"exclusiveMaximum":5,"multipleOf":3,"minProperties":1}},"required":["b"],"dependentRequired":{"a":["b"]},"dependentSchemas":{"a":{"type":"object","properties":{"c":{"type":"string","maxLength":2}},"minProperties":1}}}', '{"a":"abcd","b":null}'],
        ['{"oneOf":[{"type":["integer","boolean","null"],"minimum":-1},{"type":["array","null"]},{"anyOf":[{"type":["array","null"],"items":{"type":"string","maxLength":2},"contains":{"type":["number","null"],"minimum":3}},true]}]}', '"abc"'],
        ['{"oneOf":[{"type":"string","minLength":2,"maxLength":4,"pattern":"^.{2}$"},{"type":"object","properties":{"a":{"type":"object","properties":{"c":{"type":["number","null"],"minimum":2}},"maxProperties":2},"c":{"type":"object","properties":{"a":{"type":["integer","null"],"exclusiveMaximum":10},"b":{"type":["number","null"],"maximum":8,"exclusiveMinimum":1}},"required":["a","b"],"patternProperties":{"^x":{"type":["string","null"],"format":"uuid"}},"minProperties":1,"dependentRequired":{"a":["b"]}}},"additionalProperties":false,"maxProperties":3,"dependentRequired":{"a":["c"]}}],"type":"object","unevaluatedProperties":false}', '{"c":{"a":null,"b":null,"x1":"123e4567-e89b-12d3-a456-426614174000"}}'],
        ['{"type":"object","properties":{"b":{"type":["object","null"],"patternProperties":{"^x":{"type":"number","minimum":1,"maximum":8}}},"c":{"anyOf":[true,{"type":"object","properties":{"a":{"type":"boolean"},"b":{"type":["number","null"],"maximum":10,"exclusiveMaximum":10}},"required":["b"],"patternProperties":{"^x":{"type":["integer","boolean"],"minimum":3,"exclusiveMinimum":2}},"propertyNames":{"type":"string","maxLength":1}}]}},"required":["b","c"]}', '{"b":{},"c":1}'],
        ['{"if":{"oneOf":[{"not":{"type":"integer"},"type":"object"},{"type":["string","integer","null"],"minLength":0,"pattern":"^[0-9]{2,}$"},true]},"then":{"type":"object","unevaluatedProperties":{"type":"boolean"}}}', 'null'],
        ['{"oneOf":[true,{"enum":["a"]},{"type":["array","null"],"prefixItems":[{"if":{"type":"number"}},{"if":{"type":["string","integer","null"],"minimum":0,"exclusiveMaximum":5,"multipleOf":2},"then":{"type":["integer","object","null"],"maximum":7},"else":{"enum":[{"k":1},"one",2.5]}}],"minItems":1}]}', 'true'],
        ['{"anyOf":[{"anyOf":[true,{"type":"object","properties":{"a":{"type":["number","null"]}},"dependentSchemas":{"a":{"type":"object","properties":{"a":{"const":"a"}},"minProperties":2}}}]},{"enum":[true]},{"enum":["a"]}]}', '"2024-13-01"'],
        ['{"type":"object","properties":{"a":{"type":"object","properties":{"a":{"type":"number","maximum":7},"c":{"type":"object","properties":{"a":{"type":["integer","object","null"]}},"required":["a"],"additionalProperties":{"type":"string","format":"ipv4"}}},"required":["a","c"]},"b":{"if":{"type":["integer","null"]},"then":{"type":"object","properties":{"c":{"type":["integer","object","null"]}},"minProperties":1}}},"required":["a","b"],"maxProperties":2}', '{"a":{"a":5,"c":{"a":null}},"b":{}}'],
        ['{"oneOf":[true,{"const":2.5}]}', '[1,1]'],
        ['{"anyOf":[{"oneOf":[true,{"type":["object","null"],"properties":{"a":{"type":"number","maximum":9}},"required":["a"],"patternProperties":{"^x":false},"additionalProperties":false}]},{"type":["string","number"],"format":"hostname","maximum":9,"exclusiveMinimum":-2,"multipleOf":0.5}]}', '[1,"a",null]'],
        ['{"anyOf":[{"anyOf":[true,{"type":"object","properties":{"a":{"type":["number","null"]}},"dependentSchemas":{"a":{"type":"object","properties":{"a":{"const":"a"}},"minProperties":2}}}]},{"enum":[true]},{"enum":["a"]}]}', 'null'],
        ['{"oneOf":[{"type":"array","minItems":0,"uniqueItems":true},{"anyOf":[{"type":"array","unevaluatedItems":false},true]}],"type":"integer","unevaluatedProperties":false}', '10'],
        ['{"anyOf":[{"type":"array","items":{"type":"boolean"}},{"oneOf":[{"if":{"type":"string","minLength":1,"maxLength":2,"format":"ipv4"},"then":false,"else":true},{"type":"number"}]},{"type":"array","prefixItems":[{"anyOf":[{"type":"string","pattern":"^[0-9]{2,}$"},{"type":"string","pattern":"^.{2}$","format":"ipv4"}]},{"type":"object","properties":{"a":{"type":"integer","minimum":1,"maximum":4,"exclusiveMaximum":6,"multipleOf":3}},"additionalProperties":{"type":"string"},"propertyNames":{"type":"string","maxLength":1},"dependentSchemas":{"a":{"type":"object","properties":{"a":{"type":"string"}},"minProperties":2}}}],"items":false}],"type":"object"}', '{"x1":1,"c":[]}'],
        ['{"not":{"oneOf":[{"type":["string","integer","null"],"minLength":2},{"enum":["a",2.5,null]}]}}', 'null'],
        ['{"oneOf":[{"type":"object","properties":{"b":{"type":"object","properties":{"b":{"type":"string"},"c":{"type":"null"}},"required":["c"]}}},{"type":"string","minLength":1},{"if":{"type":["string","array","null"],"minLength":1,"maxItems":0},"else":{"type":["number","null"],"maximum":4}}]}', '[]'],
        ['{"anyOf":[{"type":"object","properties":{"c":{"type":"number","maximum":6}},"minProperties":1},{"oneOf":[{"type":"string","minLength":2},{"type":["string","number","null"],"maxLength":3,"exclusiveMinimum":-2},{"type":"boolean"}],"type":"integer"}]}', '0'],
        ['{"type":"object","properties":{"b":{"type":["integer","object","null"],"minimum":0}},"required":["b"],"additionalProperties":{"type":"string","minLength":2,"maxLength":4}}', '{"b":null}'],
        ['{"oneOf":[{"type":"array","items":{"if":{"enum":["one",{"k":1},1]},"then":{"type":["string","integer"],"pattern":"^[a-c]*$","maximum":5,"exclusiveMinimum":-1},"else":{"const":"a"}},"minItems":0,"maxItems":2},{"oneOf":[{"const":{"k":1}},{"if":{"type":"string","minLength":2},"then":{"type":["string","array"],"minLength":0,"format":"uri"},"else":{"type":"number","maximum":10}},{"type":["object","null"],"properties":{"a":{"type":["string","null"],"maxLength":3}},"required":["a"],"additionalProperties":{"enum":[[1,2],{"k":1},1]},"unevaluatedProperties":{"type":"null"}}]}],"type":"object"}', '{"k":1}'],
        ['{"oneOf":[{"type":["array","null"],"items":{"type":"object","additionalProperties":false,"propertyNames":{"type":"string","maxLength":1}}},{"type":"array","items":{"type":"array"},"maxItems":4,"uniqueItems":true}],"unevaluatedProperties":false}', '[{}]'],
        ['{"if":{"type":"object","patternProperties":{"^x":{"type":"null"}}},"then":{"not":{"type":["string","array","null"],"maxItems":1}},"else":true}', '[]'],
        ['{"type":"object","properties":{"a":{"type":["integer","object","null"],"minimum":3,"exclusiveMinimum":0}},"required":["a"],"additionalProperties":false}', '{"a":null}'],
        ['{"type":"object","properties":{"a":{"type":["array","null"],"prefixItems":[{"type":"number","maximum":8},{"type":"number","minimum":3,"exclusiveMaximum":10}],"items":false},"c":{"type":["integer","object","null"],"minimum":3,"multipleOf":2,"minProperties":1}},"required":["c"],"patternProperties":{"^x":{"if":false,"then":false}},"additionalProperties":{"if":{"type":"array","items":{"type":["string","number","null"],"minLength":1,"maxLength":3,"multipleOf":0.5},"maxItems":3},"then":{"enum":[{"k":1}]},"else":{"type":["array","null"],"prefixItems":[{"type":"boolean"}],"maxItems":4}},"dependentRequired":{"a":["c"]},"dependentSchemas":{"a":{"type":"object","properties":{"b":{"type":"array","items":{"type":"boolean"},"maxItems":4}},"minProperties":2}}}', '{"a":[7.5,9.5],"c":null}'],
        ['{"oneOf":[{"allOf":[{"type":"object","minProperties":1},{"oneOf":[{"type":"string"},{"type":"string","minLength":2,"format":"email"},{"enum":[2.5,"one"]}],"type":"object"}]},{"type":"object","propertyNames":{"type":"string","maxLength":1}}],"type":"object","unevaluatedProperties":false}', '{}'],
        ['{"type":["object","null"],"patternProperties":{"^x":{"type":"array","maxItems":2,"uniqueItems":true}},"additionalProperties":{"type":"object","properties":{"a":true,"c":{"type":"array","prefixItems":[{"type":"number","minimum":2,"exclusiveMinimum":1,"exclusiveMaximum":7},{"type":["string","integer"]}],"items":false,"minItems":1}},"required":["c"]},"maxProperties":2}', '{"x1":[1]}'],
        ['{"anyOf":[{"not":{"type":"object","properties":{"b":{"enum":[[1,2]]}},"unevaluatedProperties":false},"type":"array"},{"type":["object","null"],"unevaluatedProperties":false},{"type":["string","number","null"],"pattern":"^[a-c]*$","minimum":0}]}', '{}'],
        ['{"anyOf":[{"not":{"type":"object","properties":{"b":{"enum":[[1,2]]}},"unevaluatedProperties":false},"type":"array"},{"type":["object","null"],"unevaluatedProperties":false},{"type":["string","number","null"],"pattern":"^[a-c]*$","minimum":0}]}', '[]'],
        ['{"type":["object","null"],"patternProperties":{"^x":{"type":["string","null"],"minLength":2,"maxLength":3,"pattern":"^.{2}$"}},"additionalProperties":{"type":"object","properties":{"c":{"type":["array","null"],"items":{"type":"integer","minimum":2,"maximum":6,"multipleOf":2},"contains":{"type":"integer","maximum":9},"minContains":1}},"required":["c"],"patternProperties":{"^x":{"type":"string"}}},"maxProperties":3}', '{"x1":"zz"}'],
        ['{"type":"array","items":{"anyOf":[{"type":["object","null"],"properties":{"a":{"type":"number"},"c":{"type":"number"}},"dependentRequired":{"a":["c"]}},{"if":{"type":["integer","object","null"],"maximum":10,"multipleOf":3},"else":{"type":["string","number"],"format":"date","exclusiveMaximum":10}},{"allOf":[{"type":"null"},{"enum":[null,1]},{"type":["string","number"],"minLength":2,"maxLength":4,"minimum":0,"multipleOf":2}]}],"type":"object"},"uniqueItems":true}', '[{"a":11.5,"c":8}]'],
        ['{"anyOf":[{"type":"integer","multipleOf":2},{"type":"null"},{"type":"number","minimum":1,"maximum":6,"multipleOf":0.5}]}', '0'],
        ['{"oneOf":[{"not":{"if":{"type":["number","null"],"maximum":8},"then":{"enum":["a",null]},"else":{"type":"number","minimum":-1,"maximum":5,"exclusiveMaximum":10}},"type":["integer","null"]},{"type":["array","null"],"items":{"type":"object","additionalProperties":false}},{"type":"array","items":{"type":"array","prefixItems":[{"type":"string"},{"type":["integer","boolean","null"]}],"items":false,"maxItems":3,"contains":{"enum":[{"k":1},[1,2]]}},"minItems":2,"maxItems":2}]}', 'null'],
        ['{"not":{"anyOf":[{"type":"array","maxItems":4,"unevaluatedItems":false},{"if":{"type":["integer","object"]},"then":{"type":"integer"},"else":{"type":"string","maxLength":5,"pattern":"^[a-c]*$"}}],"type":"object"}}', '[]'],
        ['{"type":"object","properties":{"c":{"if":{"type":"object","minProperties":1,"unevaluatedProperties":{"enum":["one"]}},"then":{"type":["object","null"],"properties":{"a":{"type":["string","null"],"format":"date-time"},"c":{"type":["integer","object"],"maximum":9,"minProperties":1}},"required":["a","c"],"minProperties":1}}},"patternProperties":{"^x":{"type":"boolean"}},"dependentSchemas":{"c":{"type":"object","properties":{"b":true},"minProperties":1}}}', '{"c":{"a":"","c":{}},"x1":true}'],
        ['{"oneOf":[{"type":["object","null"],"additionalProperties":{"type":"array","items":{"enum":[1,2.5]}}},{"type":"object","properties":{"a":{"if":{"type":["integer","object"],"minimum":0,"minProperties":1},"else":{"type":"string","pattern":"b","format":"ipv4"}}},"required":["a"]}],"type":"object","unevaluatedProperties":false}', '{"a":1}'],
        ['{"allOf":[{"type":"array","prefixItems":[{"type":"array","unevaluatedItems":{"type":["integer","object","null"]}}],"items":{"type":"string","maxLength":2},"contains":{"type":"object","properties":{"a":{"type":"string"}},"propertyNames":{"type":"string","pattern":"^[a-c]"},"dependentSchemas":{"a":{"type":"object","properties":{"b":{"type":"boolean"}},"minProperties":1}},"unevaluatedProperties":false},"maxContains":2},{"if":{"not":{"type":"string"},"type":["object","null"]},"then":{"allOf":[{"type":["string","integer"],"maxLength":5},{"type":["string","number"],"pattern":"b"},{"enum":[[1,2],1]}]}}]}', '[[],"a","a"]'],
        ['{"oneOf":[{"type":"object","properties":{"a":{"type":"string","format":"date-time"},"b":{"type":"null"},"c":{"enum":["one"]}},"required":["b","c"],"dependentRequired":{"a":["b"]}},{"not":{"type":["object","null"],"properties":{"a":{"type":["string","integer","null"],"exclusiveMaximum":5},"c":{"type":"string","pattern":"^[0-9]{2,}$","format":"hostname"}},"required":["a"],"patternProperties":{"^x":{"enum":["a"]}},"minProperties":1},"type":"object"}]}', '{"a":"ab","b":null,"c":"one"}'],
        ['{"type":"object","patternProperties":{"^x":{"type":["object","null"],"additionalProperties":false,"unevaluatedProperties":{"type":"boolean"}}},"additionalProperties":false}', '{"x1":null}'],
        ['{"oneOf":[{"if":{"type":"null"}},{"allOf":[{"type":"array","prefixItems":[{"type":"number"}],"items":false},{"if":{"enum":["a"]},"then":{"type":"number","exclusiveMaximum":9,"multipleOf":3},"else":{"type":["string","number"],"minLength":0,"maxLength":2,"format":"email"}}]},{"type":"object","properties":{"a":{"type":"integer","maximum":7},"c":{"type":"number","maximum":5}}}],"type":"object"}', '{"x1":1,"c":[]}'],
        ['{"anyOf":[{"type":"object","properties":{"a":{"const":"one"}},"patternProperties":{"^x":{"type":"object","unevaluatedProperties":false}},"additionalProperties":false},{"type":"integer","exclusiveMinimum":-1,"exclusiveMaximum":6},true],"type":"object"}', '{"x1":1,"c":[]}'],
        ['{"oneOf":[{"if":{"type":"string","minLength":1,"maxLength":4,"format":"uuid"},"then":{"type":"integer","maximum":10,"multipleOf":3},"else":{"not":{"type":["boolean","null"]},"type":"object"}},{"type":"object","maxProperties":2},{"type":"object","properties":{"c":{"const":[1,2]}},"required":["c"],"patternProperties":{"^x":{"not":{"type":["string","integer","null"],"maxLength":5,"pattern":"^[a-c]*$"},"type":"integer"}},"additionalProperties":false,"dependentSchemas":{"c":{"type":"object","properties":{"a":{"type":["array","null"],"items":{"type":["string","array","null"],"minLength":2,"maxLength":2,"format":"ipv4"},"maxItems":3,"uniqueItems":true}},"minProperties":2}}}]}', '[]'],
        ['{"oneOf":[{"not":{"type":"null"},"type":"string"},{"anyOf":[{"type":"object","properties":{"a":{"type":["number","null"],"maximum":5}},"required":["a"],"propertyNames":{"type":"string","maxLength":1}},{"type":["object","null"]},{"type":"object","properties":{"c":{"type":["string","array"]}},"required":["c"],"patternProperties":{"^x":{"type":["integer","boolean"],"multipleOf":2}},"maxProperties":3,"unevaluatedProperties":false}]}]}', '{"a":"a","b":2}'],
        ['{"anyOf":[{"anyOf":[{"type":"string","minLength":1,"maxLength":3},{"type":"integer","minimum":2,"maximum":6,"exclusiveMaximum":7}],"unevaluatedProperties":false},{"oneOf":[{"anyOf":[{"type":["integer","boolean","null"],"minimum":2,"maximum":9},{"type":["integer","boolean","null"],"maximum":5,"exclusiveMinimum":-2},{"type":["integer","null"],"exclusiveMinimum":1,"exclusiveMaximum":8}]},{"type":"integer","exclusiveMaximum":6,"multipleOf":3}],"type":"array"},{"type":"object","properties":{"a":{"type":"null"}},"required":["a"],"propertyNames":{"type":"string","pattern":"^[a-c]"},"maxProperties":2}],"type":"object"}', '{"a":null}'],
        ['{"allOf":[{"type":["object","null"],"propertyNames":{"type":"string","pattern":"^[a-c]"}},{"oneOf":[{"type":["string","number"],"minLength":1,"maxLength":2,"pattern":"^.{2}$"},{"not":{"type":"boolean"}}]}]}', 'null'],
        ['{"oneOf":[{"type":["object","null"],"additionalProperties":{"type":["string","integer"],"minLength":0,"maxLength":3,"pattern":"^[0-9]{2,}$","maximum":10,"multipleOf":3}},{"type":"object","properties":{"a":true}},{"type":"array","prefixItems":[{"type":"string"}],"minItems":1,"maxItems":4}],"unevaluatedProperties":false}', '{"a":1}'],
        ['{"type":"object","patternProperties":{"^x":{"anyOf":[{"type":["object","null"],"properties":{"a":{"type":"number","maximum":9},"b":{"type":"string","minLength":0,"maxLength":5}},"required":["a"],"maxProperties":3,"dependentRequired":{"a":["b"]}},{"type":"array","items":true,"maxItems":2,"uniqueItems":true},{"type":"string","maxLength":4,"pattern":"^[0-9]{2,}$","format":"email"}],"unevaluatedProperties":false}},"additionalProperties":false}', '{"x1":[1]}'],
        ['{"type":["object","null"],"patternProperties":{"^x":{"allOf":[{"type":"object","properties":{"b":{"type":"number","minimum":-1,"maximum":8,"exclusiveMinimum":2}},"patternProperties":{"^x":{"enum":[{"k":1},1,[1,2]]}}},{"if":{"enum":[[1,2]]},"then":{"type":"boolean"},"else":true}]}},"additionalProperties":false,"maxProperties":2}', '{"x1":{"x1":[1,2]}}'],
        ['{"allOf":[{"type":["integer","object","null"],"multipleOf":2},{"oneOf":[{"type":"string"},{"type":["array","null"],"items":{"type":"string","maxLength":3,"pattern":"b"},"contains":{"type":"string","minLength":1,"format":"date"},"maxContains":3},{"type":["object","null"],"maxProperties":2}]}]}', '{"z":1}'],
        ['{"type":"object","properties":{"a":{"type":"string"},"c":{"allOf":[{"not":{"type":"boolean"}},{"type":["string","integer","null"],"maxLength":5,"maximum":4,"exclusiveMinimum":0,"exclusiveMaximum":8},{"anyOf":[{"type":"integer"},{"enum":[null]},{"type":"null"}]}]}},"required":["c"],"propertyNames":{"type":"string","pattern":"^[a-c]"},"dependentRequired":{"a":["c"]}}', '{"a":"abcd","c":2}'],
        ['{"oneOf":[{"type":"object","properties":{"a":{"allOf":[{"type":"integer"},{"type":"null"}]}},"maxProperties":2,"unevaluatedProperties":false},{"enum":[[1,2]]},{"allOf":[{"not":{"type":["string","integer","null"],"pattern":"^[a-c]*$"},"type":"integer"},{"type":"object","properties":{"b":{"type":["string","number"],"format":"ipv4","maximum":10},"c":{"type":"integer","minimum":3}},"required":["b"],"dependentRequired":{"b":["c"]}}],"unevaluatedProperties":false}],"type":"object"}', '{}'],
        ['{"if":{"if":{"allOf":[true,true]},"then":{"type":"array","prefixItems":[{"enum":[2.5,null]}],"items":{"const":{"k":1}},"maxItems":4,"contains":{"type":"number","minimum":1,"exclusiveMinimum":1},"minContains":2},"else":{"type":"null"}},"then":{"type":"object","properties":{"a":{"if":{"type":["integer","boolean"],"maximum":7,"exclusiveMaximum":9},"then":{"type":"integer","exclusiveMaximum":8}},"b":{"type":"array","items":{"type":["string","number"],"pattern":"^[a-c]*$","format":"date","exclusiveMinimum":-2,"exclusiveMaximum":8,"multipleOf":0.5},"minItems":1}},"required":["b"],"propertyNames":{"type":"string","pattern":"^[a-c]"}},"else":{"type":"boolean"}}', 'true'],
        ['{"not":{"not":{"not":false},"type":"string"}}', '""'],
        ['{"not":{"type":"object","properties":{"b":{"type":["integer","null"],"minimum":1,"maximum":7}},"patternProperties":{"^x":{"type":["boolean","null"]}},"additionalProperties":{"oneOf":[{"type":["integer","object","null"],"maximum":5},{"type":["string","null"],"minLength":2,"pattern":"^[a-c]*$","format":"ipv4"}]},"minProperties":1,"dependentSchemas":{"b":{"type":"object","properties":{"a":{"oneOf":[{"type":"string","maxLength":5},{"type":"boolean"},{"type":["integer","object","null"],"maximum":10}]}},"minProperties":2}},"unevaluatedProperties":false}}', '{"a":"a","b":2}'],
        ['{"anyOf":[{"type":"array","items":false},{"type":"string","minLength":2,"format":"hostname"}]}', '"2024-02-29"'],
        ['{"anyOf":[{"if":{"not":{"enum":[true]},"type":"string"},"then":{"type":"object","properties":{"b":{"enum":[1]}},"required":["b"],"maxProperties":2}},{"oneOf":[{"type":"array","unevaluatedItems":{"type":"number","multipleOf":3}},{"type":"object","properties":{"c":{"type":["string","number","null"],"maxLength":5,"maximum":8}}},{"type":"string"}],"type":"array","unevaluatedProperties":false}],"type":"object","unevaluatedProperties":false}', '[]'],
        ['{"type":"object","properties":{"a":{"not":{"type":"array","items":{"enum":[1,2.5]},"minItems":1,"contains":false,"minContains":2}},"c":{"type":"object","properties":{"c":{"not":{"type":"string","format":"date-time"},"type":"string"}}}},"patternProperties":{"^x":{"type":"object","properties":{"a":{"type":"string","maxLength":4,"pattern":"b"},"c":{"type":["object","null"],"properties":{"b":{"const":1},"c":{"type":"integer","maximum":5,"exclusiveMaximum":7,"multipleOf":2}},"patternProperties":{"^x":{"type":"string","format":"hostname"}},"maxProperties":3,"unevaluatedProperties":false}}}},"additionalProperties":false,"dependentSchemas":{"a":{"type":"object","properties":{"b":{"type":["integer","boolean","null"]}},"minProperties":1}},"unevaluatedProperties":false}', '{"a":"a","b":2}'],
        ['{"oneOf":[{"type":["number","null"],"maximum":6},{"type":"object","properties":{"a":{"not":{"type":"string","maxLength":2}},"b":{"enum":[1]}},"dependentRequired":{"a":["b"]}},{"type":["object","null"],"properties":{"c":{"type":"integer","minimum":0,"multipleOf":3}}}]}', '{"b":null}'],
        ['{"allOf":[{"not":{"type":"object","properties":{"a":{"type":"integer"}},"patternProperties":{"^x":{"type":"boolean"}},"dependentSchemas":{"a":{"type":"object","properties":{"c":{"type":["number","null"]}},"minProperties":1}}}},{"type":["object","null"],"properties":{"a":{"type":"object","properties":{"b":{"type":"null"},"c":{"type":"string"}},"required":["b","c"]},"b":{"type":["string","number","null"],"minLength":1}},"dependentRequired":{"a":["b"]}}]}', '{"a":{"b":null,"c":"abc"},"b":2}'],
        ['{"anyOf":[{"type":"array","items":{"type":"object","properties":{"a":{"type":["string","null"]},"c":{"type":"boolean"}},"required":["a"],"patternProperties":{"^x":{"type":"integer","multipleOf":2}},"dependentSchemas":{"a":{"type":"object","properties":{"a":{"type":["integer","boolean","null"],"exclusiveMinimum":1,"exclusiveMaximum":6}},"minProperties":2}}},"minItems":2,"contains":{"not":{"type":["number","null"]},"type":"object"},"minContains":1,"maxContains":3},{"not":{"not":false}},{"type":"object","properties":{"a":{"enum":[2.5]},"b":{"type":["string","integer","null"]}},"required":["a","b"]}],"unevaluatedProperties":false}', '{"a":2.5,"b":12}'],
        ['{"anyOf":[{"oneOf":[{"type":["object","null"],"properties":{"b":{"type":["string","number","null"],"pattern":"^.{2}$","minimum":0},"c":{"type":"string","minLength":0,"pattern":"^.{2}$"}}},{"type":["object","null"]}],"type":"object"},{"type":"array","items":{"type":["array","null"],"items":{"enum":[2.5,{"k":1}]}},"maxItems":3}],"type":"object"}', '{"x1":1,"c":[]}'],
        ['{"anyOf":[{"not":{"if":false,"else":{"type":"string","pattern":"b","format":"hostname"}},"type":"object"},{"type":"object","properties":{"b":{"type":"array","items":{"enum":["one"]},"uniqueItems":true},"c":{"not":false}},"patternProperties":{"^x":{"type":["integer","boolean","null"]}},"dependentRequired":{"b":["c"]},"unevaluatedProperties":{"type":"array"}}]}', '{"b":1}'],
        ['{"oneOf":[{"not":{"type":["string","array"],"maxLength":3,"pattern":"^.{2}$","maxItems":1},"type":"object"},{"type":"object","properties":{"a":{"not":{"enum":["a",1]},"type":["array","null"]},"c":{"type":"array","maxItems":2,"contains":{"enum":["one"]},"unevaluatedItems":false}},"required":["c"]}]}', '[]'],
        ['{"oneOf":[{"not":{"type":["string","array"],"maxLength":3,"pattern":"^.{2}$","maxItems":1},"type":"object"},{"type":"object","properties":{"a":{"not":{"enum":["a",1]},"type":["array","null"]},"c":{"type":"array","maxItems":2,"contains":{"enum":["one"]},"unevaluatedItems":false}},"required":["c"]}]}', '{}'],
        ['{"oneOf":[{"anyOf":[{"type":"object","properties":{"a":{"type":"integer"},"c":{"enum":[null,"one"]}},"patternProperties":{"^x":{"enum":["a",[1,2]]}},"dependentRequired":{"a":["c"]},"dependentSchemas":{"a":{"type":"object","properties":{"b":{"type":["string","integer"],"minLength":0,"maxLength":4,"pattern":"^[a-c]*$","exclusiveMaximum":7,"multipleOf":2}},"minProperties":1}}},true]},{"type":"string","minLength":1,"maxLength":2},{"type":["string","number"],"maxLength":5,"maximum":6,"exclusiveMaximum":5}],"unevaluatedProperties":false}', '{"c":"one"}'],
        ['{"allOf":[{"oneOf":[{"type":["string","null"]},{"type":"object"}]},{"type":["array","null"]}]}', '[]'],
        ['{"oneOf":[{"properties":{"b":{"not":{"type":["string","array"]}}}},{"properties":{"c":{"type":"object"}}}],"type":"object"}', '{"b":{},"c":12}'],
        ['{"items":{"type":"object"},"uniqueItems":true}', '[[],{}]'],
        ['{"unevaluatedProperties":{"oneOf":[{"if":{"enum":[1]},"else":{"type":"boolean"}},{"multipleOf":0.5}]}}', '{"b":null}'],
        ['{"not":{"unevaluatedProperties":{"if":{"enum":[true]},"else":{"enum":["a"]}}}}', '{"a":1}'],
        ['{"anyOf":[{"unevaluatedProperties":{"not":{"enum":[1]}}}],"unevaluatedProperties":false}', '{"a":"a","b":2}'],
        ['{"anyOf":[{"type":"object","properties":{"a":{"enum":["one"]}}},{"type":"object","properties":{"b":{"items":{"maximum":6}}}}]}', '{"a":2}'],
        ['{"if":{"unevaluatedProperties":{"if":{"enum":[1]},"then":{"type":"null"}}},"then":{"type":["array","null"]}}', '{"a":1}'],
        ['{"type":"object","additionalProperties":{"allOf":[{"type":["object","null"]},{"properties":{}}]}}', '{"z":null}'],
        ['{"oneOf":[{"allOf":[{"type":["string","null"]},{"anyOf":[false]}]},{"enum":[null]}]}', 'null'],
        ['{"anyOf":[{"oneOf":[{"type":"object"}],"type":"array"},{"type":"integer"}]}', '[]'],
        ['{"oneOf":[{"type":"object","properties":{"b":{"type":"string","format":"date"}}},{"not":{"type":"array"},"type":"object"}]}', '{"a":"a","b":2}'],
        ['{"anyOf":[{"type":"null"},{"anyOf":[{"not":{"type":"null"},"type":["object","null"]},{"enum":[{"k":1},"one",[1,2]]}]}]}', 'null'],
        ['{"anyOf":[{"type":"object","properties":{"b":{"anyOf":[true]}}},{"type":["object","null"],"properties":{"a":{"type":"number"}}}]}', '{"a":{"c":8},"b":1}'],
        ['{"properties":{"c":{"oneOf":[{"type":"object","properties":{"a":{"enum":["one"]}}},{"minProperties":1}]}}}', '{"c":{"a":3}}'],
        ['{"type":"object","properties":{"c":{"anyOf":[{"type":"object","properties":{"c":{"enum":[1]}}},{"type":"object","properties":{"b":{"minProperties":1}}}]}}}', '{"c":{"c":null}}'],
        ['{"if":{"maxProperties":2,"unevaluatedProperties":{"not":{"enum":["one","a"]}}},"then":{"minProperties":2}}', '{"z":"a"}'],
        ['{"anyOf":[{"type":"object","properties":{"a":{"type":"object"}}},{"type":"object","properties":{"b":{"dependentRequired":{"a":["b"]}}}}]}', '{"a":null}'],
        ['{"anyOf":[{"type":["object","null"],"properties":{"a":{"allOf":[false,{"type":"integer"}]}}},{"type":"object"}]}', '{"a":"a","b":2}'],
        ['{"if":{"oneOf":[{"allOf":[{"enum":[null,2.5]}],"type":"object"},{"maxItems":2}],"unevaluatedProperties":false},"then":{"type":["string","null"]}}', '{"a":1}'],
        ['{"anyOf":[{"type":"object","properties":{"c":{"type":"object","properties":{"b":{"format":"date-time"}}}},"required":["c"]},{"type":"object","properties":{"b":true}}]}', '{"b":1,"c":null}'],
        ['{"oneOf":[{"type":"object","properties":{"b":{"anyOf":[true]}}},{"type":"object","properties":{"b":{"type":["string","null"]}}}]}', '{"b":[1,2,1]}'],
        ['{"type":"object","properties":{"c":{"oneOf":[{"type":"object","properties":{"b":{"type":"string"}},"patternProperties":{"^x":true},"additionalProperties":false},{"type":"object","properties":{"b":{"type":"number"}}}]}}}', '{"b":[1,"a"],"c":{"b":"ab","x1":1}}'],
        ['{"oneOf":[{"type":"object"},{"type":["string","number","null"],"format":"uuid"},{"type":"string","pattern":"^[0-9]{2,}$","format":"date-time"}]}', '2'],
        ['{"type":["array","null"],"items":{"enum":[1]},"contains":{"minProperties":1}}', '[1,1]'],
        ['{"allOf":[{"oneOf":[{"type":["string","null"]},{"type":"object"}]},{"type":["string","array","null"]}]}', '[]'],
        ['{"unevaluatedProperties":{"not":{"if":{"type":"boolean"},"else":{"enum":["a"]}}}}', '{"a":1}'],
        ['{"anyOf":[{"allOf":[{"format":"date-time"},{"type":"null"}]},{"type":"string","format":"date"}]}', '"1999-12-31"'],
        ['{"allOf":[{"type":"object"},{"oneOf":[{"type":"array"},{"type":"object"}]}],"type":"array"}', '[]'],
        ['{"anyOf":[{"anyOf":[{"type":["object","null"]}],"type":"array"},{"type":["string","number","null"]}]}', '[]'],
        ['{"anyOf":[{"type":"object","properties":{"c":{"exclusiveMinimum":0}},"additionalProperties":{"anyOf":[true]}},{"type":"object","properties":{"a":{"type":["string","null"]}}}]}', '{"a":1}'],
        ['{"if":{"not":{"type":"array"},"type":"object"},"then":{"type":"number"},"else":{"type":["integer","object","null"]}}', '[]'],
        ['{"if":{"not":{"type":"array"},"type":["object","null"]},"then":{"type":"boolean"},"else":{"if":{"type":"integer"},"else":{"type":["object","null"]}}}', '[]'],
        ['{"if":{"not":{"type":["string","array","null"]},"type":"object"},"then":{"type":["number","null"]},"else":{"type":["integer","object","null"]}}', '[]'],
        ['{"if":{"oneOf":[{"type":"array","contains":{"pattern":"b"}},{"type":"object"}]},"then":{"type":"integer"},"else":{"type":["object","null"]}}', '[]'],
        ['{"if":{"type":"object"},"then":{"contains":{"minProperties":2}},"else":{"prefixItems":[{"type":"array"},{"type":"object"}],"items":{"type":["object","null"]}}}', '[[],{},[]]'],
        ['{"if":{"type":"object"},"then":{"required":["b"]},"else":{"type":["object","null"]}}', '[]'],
        ['{"items":{"if":{"contains":{"const":"a"}},"else":{"type":["object","null"]}},"uniqueItems":true}', '[[],[[1,2],"a"],{}]'],
        ['{"items":{"if":{"contains":{"format":"date-time"}},"else":{"type":"object"}},"uniqueItems":true}', '[[],{}]'],
        ['{"items":{"if":{"type":"boolean"},"else":{"type":"object"}},"uniqueItems":true}', '[[],{}]'],
        ['{"oneOf":[{"allOf":[{"type":"array"},{"type":"object"}]},{"type":"object"}],"type":"array"}', '[]'],
        ['{"oneOf":[{"anyOf":[{"type":"object"}],"type":"array"},{"type":["string","number","null"]}]}', '[]'],
        ['{"oneOf":[{"not":{"type":"object","minProperties":1}},{"not":{"type":"object"},"type":"array"},{"type":"object"}]}', '[]'],
        ['{"oneOf":[{"oneOf":[{"type":"object"},{"enum":[1]}]},{"not":{"type":"array"},"type":"object"}]}', '[]'],
        ['{"oneOf":[{"type":"object","dependentSchemas":{"b":{"properties":{"b":{"oneOf":[true]}}}}},{"type":"object","properties":{"b":{"type":"object"}}}]}', '{"b":2.5,"x2":1}'],
        ['{"oneOf":[{"type":"object"},{"anyOf":[{"type":"object"},{"enum":[1]}]},{"oneOf":[{"type":"array"},{"type":"array"}]}]}', '[]'],
        ['{"oneOf":[{"type":"object"},{"not":{"type":"object"}},{"type":["array","null"]}],"type":"array"}', '[]'],
        ['{"oneOf":[{"type":["array","null"]},{"not":{"type":"object"}},{"type":"object"}],"type":"array"}', '[]'],
        ['{"allOf":[{"items":{"type":"object","properties":{"a":{"type":"boolean"}}}},{"not":{"items":{"enum":[2.5]}}}],"type":"array"}', '[{"a":false}]'],
        ['{"allOf":[{"type":["array","null"],"items":{"type":"object","properties":{"b":{"const":2.5},"c":{"enum":[1]}}}},{"if":{"items":{"type":"integer"}},"then":{"type":["string","null"]}}]}', '[{"b":2.5,"c":1},{"b":2.5,"c":1}]'],
        ['{"anyOf":[{"anyOf":[{"type":"string","pattern":"^[a-c]*$","format":"date-time"},{"type":"object"}]},{"type":"integer"}]}', '0'],
        ['{"anyOf":[{"type":"object","properties":{"b":{"type":"string","format":"date"}}},{"type":["object","null"],"properties":{"a":{"propertyNames":{"maxLength":1}}}}]}', '{"b":"a"}'],
        ['{"anyOf":[{"type":"object","properties":{"c":{"type":"array","items":{"type":["integer","null"]}}}},{"type":"object","dependentSchemas":{"b":{"minProperties":1}}}]}', '{"c":null}'],
        ['{"anyOf":[{"type":"object","properties":{"c":{"type":"string","format":"date-time"}}},{"type":"object","patternProperties":{"^x":{"pattern":"b"}}}]}', '{"c":true}'],
        ['{"anyOf":[{"type":"object"},{"type":"number"},{"type":"string","maxLength":4,"format":"date"}]}', '3'],
        ['{"anyOf":[{"type":"string","maxLength":5,"format":"date"},{"type":["object","null"]},{"type":"integer"}]}', '1'],
        ['{"anyOf":[{"type":["integer","boolean"]},{"type":"string","maxLength":3,"format":"date"},{"type":"object"}]}', '2'],
        ['{"anyOf":[{"type":["object","null"],"properties":{"b":{"enum":["one"]}}},{"type":"object","properties":{"b":{"minProperties":1}}}]}', '{"b":5}'],
        ['{"anyOf":[{"type":["object","null"],"properties":{"c":{"enum":["one"]}}},{"type":"object","properties":{"c":{"maxLength":5}}}]}', '{"c":"a"}'],
        ['{"not":{"oneOf":[{"unevaluatedProperties":{"type":"string"}},{"allOf":[{"const":"one"}],"type":"object"}]}}', '{"x1":1,"c":[]}'],
        ['{"oneOf":[{"anyOf":[{"type":"string","format":"date-time"},{"type":"object"}]},{"type":["string","integer"]}]}', '-1'],
        ['{"oneOf":[{"const":{"k":1}},{"allOf":[false,{"patternProperties":{"^x":{"format":"uuid"}}}]}]}', '{"k":1}'],
        ['{"oneOf":[{"type":"object","patternProperties":{"^x":{"not":{"maximum":10}}}},{"type":"object","properties":{"a":{"allOf":[{"type":"string"},{"enum":[1,"one","a"]}]}}}]}', '{"a":""}'],
        ['{"oneOf":[{"type":"object","properties":{"b":{"type":"string","format":"date"}}},{"type":"object","patternProperties":{"^x":{"type":"null"}}}]}', '{"a":"a","b":2}'],
        ['{"oneOf":[{"type":"object","properties":{"b":{"type":["array","null"],"items":{"enum":[1]}}}},{"type":"object","dependentSchemas":{"b":{"minProperties":1}}}]}', '{"b":[10,2,3],"c":"ab"}'],
        ['{"oneOf":[{"type":"object"},{"allOf":[false,{"patternProperties":{"^x":{"const":{"k":1}}}}]}]}', '{"a":"a","b":2}'],
        ['{"oneOf":[{"type":"string","maxLength":3,"format":"date"},{"type":"number"},{"type":"object"}]}', '3'],
        ['{"oneOf":[{"unevaluatedProperties":{"if":{"type":["integer","boolean"]},"else":{"enum":["one"]}}},{"required":["b"]}]}', '{"b":"example.com"}'],
        ['{"type":["object","null"],"properties":{"b":{"oneOf":[{"type":"object","properties":{"b":{"type":"string","format":"date"}}},{"type":"object","properties":{"c":{"multipleOf":0.5}}}]}}}', '{"b":{"b":1,"c":"2024-01-02T03:04:05+02:00"}}'],
        ['{"anyOf":[{"type":"object","properties":{"a":{"type":"array","prefixItems":[{"type":"integer","minimum":-1,"maximum":9}],"maxItems":3,"contains":false,"maxContains":2},"b":{"not":{"type":["string","array","null"],"minLength":2,"maxItems":2}},"c":{"enum":["one",{"k":1}]}},"patternProperties":{"^x":{"type":"array","items":{"type":["number","null"],"minimum":1,"maximum":5},"uniqueItems":true}},"dependentRequired":{"a":["b"]}},{"type":["object","null"],"properties":{"b":{"if":{"type":["number","null"],"multipleOf":0.5},"then":{"type":"string","maxLength":5,"pattern":"b","format":"hostname"},"else":{"type":"integer","maximum":8,"multipleOf":3}},"c":{"type":"object","properties":{"b":{"type":["integer","boolean"],"minimum":0},"c":{"type":"null"}},"patternProperties":{"^x":{"type":"string","maxLength":5}},"additionalProperties":false}}}],"unevaluatedProperties":false}', '{"b":{},"c":"one","x1":[]}'],
        ['{"anyOf":[{"not":{"allOf":[{"enum":["one"]},{"type":"string","minLength":2},false],"type":"array"},"type":"object"},{"type":"object","properties":{"a":{"if":{"type":["string","null"],"format":"date-time"},"then":{"enum":[[1,2]]}},"b":{"oneOf":[{"type":"string"},false]},"c":{"type":["object","null"],"properties":{"a":{"type":"number"},"b":{"type":["string","null"],"maxLength":3,"format":"email"}}}},"patternProperties":{"^x":{"type":"string","pattern":"^[0-9]{2,}$"}},"propertyNames":{"type":"string","pattern":"^[a-c]"}}]}', '{"a":[1,2],"b":1,"x1":"12"}'],
        ['{"anyOf":[{"not":{"allOf":[{"enum":["one"]},{"type":"string","minLength":2},false],"type":"array"},"type":"object"},{"type":"object","properties":{"a":{"if":{"type":["string","null"],"format":"date-time"},"then":{"enum":[[1,2]]}},"b":{"oneOf":[{"type":"string"},false]},"c":{"type":["object","null"],"properties":{"a":{"type":"number"},"b":{"type":["string","null"],"maxLength":3,"format":"email"}}}},"patternProperties":{"^x":{"type":"string","pattern":"^[0-9]{2,}$"}},"propertyNames":{"type":"string","pattern":"^[a-c]"}}]}', '{"a":[1,2],"b":null,"x1":"12"}'],
        ['{"allOf":[{"anyOf":[{"type":"array","items":{"enum":["one",[1,2]]},"maxItems":3},{"type":"object","properties":{"b":{"type":["number","null"]},"c":{"enum":[null]}},"required":["c"],"additionalProperties":false},{"type":"string"}]},{"type":["integer","object"],"multipleOf":3}]}', '{"b":8.5,"c":null}'],
        ['{"anyOf":[{"type":"object","properties":{"a":{"allOf":[false,{"type":["string","integer","null"],"maxLength":4,"format":"uri","exclusiveMinimum":-2},{"type":"string","maxLength":4}],"type":"array"}},"required":["a"],"patternProperties":{"^x":{"enum":[null,"one",[1,2]]}}},{"type":"object"},{"type":"string"}]}', '{"a":"a","b":2}'],
        ['{"oneOf":[{"anyOf":[{"type":"string","format":"ipv4"},{"type":["integer","object"],"minimum":1,"maximum":6},{"oneOf":[{"type":"null"},{"type":["integer","boolean","null"],"minimum":1,"maximum":6},{"type":"boolean"}]}]},{"type":"null"}]}', 'null'],
        ['{"anyOf":[{"type":["string","integer"],"maxLength":3,"exclusiveMinimum":-1,"multipleOf":3},{"allOf":[{"if":{"type":"string","maxLength":5,"format":"ipv4"},"then":{"type":"null"}},{"type":["object","null"],"properties":{"a":{"type":"null"}},"dependentSchemas":{"a":{"type":"object","properties":{"a":{"enum":[[1,2]]}},"minProperties":1}}}],"unevaluatedProperties":false}],"unevaluatedProperties":false}', 'null'],
        ['{"oneOf":[{"type":"string"},{"allOf":[{"type":"array","items":{"type":"null"},"minItems":1,"maxItems":3,"uniqueItems":true},{"type":"boolean"}],"type":"string"},{"allOf":[{"type":["object","null"],"properties":{"c":{"type":["number","null"]}},"required":["c"],"propertyNames":{"type":"string","pattern":"^[a-c]"},"unevaluatedProperties":false},{"not":{"type":"integer","maximum":9,"multipleOf":2}}]}]}', 'null'],
        ['{"oneOf":[{"type":"object","properties":{"a":{"anyOf":[{"type":"integer","maximum":7,"exclusiveMinimum":-2},{"type":["integer","boolean"],"maximum":6},{"type":"integer","maximum":10,"multipleOf":3}],"type":"object","unevaluatedProperties":false},"b":{"type":"string"}},"required":["a"],"unevaluatedProperties":{"type":"object","properties":{"b":{"type":"boolean"},"c":{"type":["string","array","null"],"minLength":0,"maxItems":2}},"dependentSchemas":{"b":{"type":"object","properties":{"b":{"type":"integer","minimum":3,"multipleOf":2}},"minProperties":1}}}},{"not":{"type":"array"},"type":"object"},{"allOf":[{"anyOf":[{"type":["integer","boolean","null"],"exclusiveMinimum":-2,"multipleOf":2},true]},{"type":["object","null"],"properties":{"a":{"enum":[2.5,{"k":1},null]},"c":{"type":["string","array","null"],"pattern":"^[0-9]{2,}$"}},"maxProperties":3}]}]}', 'null'],
        ['{"anyOf":[{"type":"object","properties":{"a":{"allOf":[false,{"maxLength":4}],"type":"array"}}},{"type":"object"}]}', '{"a":"a","b":2}'],
        ['{"anyOf":[{"allOf":[{"type":["object","null"]}],"unevaluatedProperties":false}],"unevaluatedProperties":false}', 'null'],
        ['{"oneOf":[{"anyOf":[{"type":["integer","object"]},{"oneOf":[{"type":"null"},{"maximum":6}]}]},{"type":"null"}]}', 'null'],
        ['{"oneOf":[{"type":"array"},{"allOf":[{"type":["object","null"]},{"not":{"type":"integer"}}]}]}', 'null'],
        ['{"anyOf":[{"type":"object","properties":{"b":{"not":{"type":["string","array","null"]}}},"patternProperties":{"^x":{"type":"array"}}},{"type":["object","null"],"properties":{"c":{"type":"object"}}}]}', '{"b":{},"c":"one","x1":[]}'],
        ['{"oneOf":[{"not":{"type":"array"},"type":"object"},{"allOf":[true,{"type":["object","null"],"properties":{}}]}]}', 'null'],
        ['{"anyOf":[{"not":{"allOf":[false]},"type":"object"},{"type":"object","properties":{"b":{"type":"string"}}}]}', '{"a":[1,2],"b":1,"x1":"12"}'],
        ['{"allOf":[{"anyOf":[{"type":"object","properties":{"b":{"type":["number","null"]},"c":{"enum":[null]}}},{"type":"string"}]},{"type":["integer","object"],"multipleOf":3}]}', '{"b":8.5,"c":null}'],
    ];

    protected function setUp(): void
    {
        $this->outputDirectory = __DIR__ . '/output-framework-keyword-soak';
        if (!is_dir($this->outputDirectory)) {
            mkdir($this->outputDirectory, 0o755, true);
        }
    }

    protected function tearDown(): void
    {
        SoakHarness::deleteRecursively($this->outputDirectory);
    }

    #[DataProvider('batches')]
    public function testEveryModeJudgesAKeywordSchemaAsRuntimeDoes(int $seed, int $count): void
    {
        mt_srand($seed);
        $schemas = [];
        $payloads = [];
        for ($index = 0; $index < $count; $index++) {
            $schemas[$index] = KeywordSoakTest::schema(depth: 0);
            $payloads[$index] = KeywordSoakTest::payloads($schemas[$index]);
        }
        mt_srand();

        $findings = $this->findings(schemas: $schemas, payloads: $payloads, key: 'kw' . $seed);

        $report = getenv('SOAK_REPORT');
        if (is_string($report) && $report !== '' && $findings !== []) {
            file_put_contents($report, implode("\n", $findings) . "\n", FILE_APPEND);
        }
        $this->assertSame([], array_slice($findings, 0, 15), sprintf('%d finding(s)', count($findings)));
    }

    /**
     * @return iterable<string, array{int, int}>
     */
    public static function batches(): iterable
    {
        $total = (int)(getenv('SOAK_SCHEMAS') ?: self::DEFAULT_SCHEMAS);
        $size = max(1, (int)(getenv('SOAK_BATCH') ?: self::DEFAULT_BATCH));
        $seed = (int)(getenv('SOAK_SEED') ?: 1);
        for ($first = 0; $first < $total; $first += $size) {
            yield sprintf('seed %d, schemas %d-%d', $seed, $first, min($total, $first + $size) - 1) => [$seed * 1_000_003 + $first, min($size, $total - $first)];
        }
    }

    public function testEveryFindingStaysFixed(): void
    {
        $schemas = array_map(static fn(array $regression): mixed => json_decode($regression[0], true), self::REGRESSIONS);
        $payloads = array_map(static fn(array $regression): array => [$regression[1], '{}', '[]', 'null', '"a"', '1'], self::REGRESSIONS);

        $this->assertSame([], $this->findings(schemas: $schemas, payloads: $payloads, key: 'regressions'));
    }

    public function testShrinkOneFinding(): void
    {
        $this->shrinkOneFinding();
    }

    /**
     * The helpers of {@see CompositionSoakTest}: the keyword grammar references none, a document holds them alike.
     *
     * @return array<string, mixed>
     */
    private static function helperComponents(): array
    {
        /** @var array<string, mixed> $helpers */
        $helpers = (new ReflectionClass(CompositionSoakTest::class))->getConstant('HELPERS');

        return $helpers;
    }
}
