<?php

declare(strict_types=1);

/*
 * What does NOT agree with the JSON-Schema-Test-Suite yet, per file › group › test › mode:
 * [status, reason]. Status is one of diverges, crashes, generation-fails, skipped,
 * not-representable; the test key "*" covers the whole group. Read by
 * tests/Parity/JsonSchemaTestSuiteTest.php — burn it down, and re-record with JSTS_RECORD=1.
 */

return [
    'contains.json' => [
        'contains keyword validation' => [
            'not array is valid' => [
                'symfony' => ['diverges', 'documented: the data is {}, which the framework hands over as an empty list (README.support-matrix, empty JSON array row)'],
                'symfony with recipe' => ['diverges', 'the framework, after the recipe: documented: the data is {}, which the framework hands over as an empty list (README.support-matrix, empty JSON array row)'],
                'yii3' => ['diverges', 'documented: the data is {}, which the framework hands over as an empty list (README.support-matrix, empty JSON array row)'],
                'yii3 with recipe' => ['diverges', 'the framework, after the recipe: documented: the data is {}, which the framework hands over as an empty list (README.support-matrix, empty JSON array row)'],
            ],
        ],
    ],
    'content.json' => [
        'validation of string-encoded content based on media type' => [
            'an invalid JSON document; validates true' => [
                'runtime' => ['diverges', 'deliberate: contentEncoding/contentMediaType/contentSchema are asserted (README.support-matrix); the suite treats them as annotations'],
                'symfony' => ['diverges', 'deliberate: contentEncoding/contentMediaType/contentSchema are asserted (README.support-matrix); the suite treats them as annotations'],
                'symfony with recipe' => ['diverges', 'as runtime: deliberate: contentEncoding/contentMediaType/contentSchema are asserted (README.support-matrix); the suite treats them as annotations'],
                'laravel' => ['diverges', 'deliberate: contentEncoding/contentMediaType/contentSchema are asserted (README.support-matrix); the suite treats them as annotations'],
                'laravel-data' => ['diverges', 'deliberate: contentEncoding/contentMediaType/contentSchema are asserted (README.support-matrix); the suite treats them as annotations'],
                'yii3' => ['diverges', 'deliberate: contentEncoding/contentMediaType/contentSchema are asserted (README.support-matrix); the suite treats them as annotations'],
                'yii3 with recipe' => ['diverges', 'as runtime: deliberate: contentEncoding/contentMediaType/contentSchema are asserted (README.support-matrix); the suite treats them as annotations'],
            ],
        ],
        'validation of binary string-encoding' => [
            'an invalid base64 string (% is not a valid character); validates true' => [
                'runtime' => ['diverges', 'deliberate: contentEncoding/contentMediaType/contentSchema are asserted (README.support-matrix); the suite treats them as annotations'],
                'symfony' => ['diverges', 'deliberate: contentEncoding/contentMediaType/contentSchema are asserted (README.support-matrix); the suite treats them as annotations'],
                'symfony with recipe' => ['diverges', 'as runtime: deliberate: contentEncoding/contentMediaType/contentSchema are asserted (README.support-matrix); the suite treats them as annotations'],
                'laravel' => ['diverges', 'deliberate: contentEncoding/contentMediaType/contentSchema are asserted (README.support-matrix); the suite treats them as annotations'],
                'laravel-data' => ['diverges', 'deliberate: contentEncoding/contentMediaType/contentSchema are asserted (README.support-matrix); the suite treats them as annotations'],
                'yii3' => ['diverges', 'deliberate: contentEncoding/contentMediaType/contentSchema are asserted (README.support-matrix); the suite treats them as annotations'],
                'yii3 with recipe' => ['diverges', 'as runtime: deliberate: contentEncoding/contentMediaType/contentSchema are asserted (README.support-matrix); the suite treats them as annotations'],
            ],
        ],
        'validation of binary-encoded media type documents' => [
            'a validly-encoded invalid JSON document; validates true' => [
                'runtime' => ['diverges', 'deliberate: contentEncoding/contentMediaType/contentSchema are asserted (README.support-matrix); the suite treats them as annotations'],
                'symfony' => ['diverges', 'deliberate: contentEncoding/contentMediaType/contentSchema are asserted (README.support-matrix); the suite treats them as annotations'],
                'symfony with recipe' => ['diverges', 'as runtime: deliberate: contentEncoding/contentMediaType/contentSchema are asserted (README.support-matrix); the suite treats them as annotations'],
                'laravel' => ['diverges', 'deliberate: contentEncoding/contentMediaType/contentSchema are asserted (README.support-matrix); the suite treats them as annotations'],
                'laravel-data' => ['diverges', 'deliberate: contentEncoding/contentMediaType/contentSchema are asserted (README.support-matrix); the suite treats them as annotations'],
                'yii3' => ['diverges', 'deliberate: contentEncoding/contentMediaType/contentSchema are asserted (README.support-matrix); the suite treats them as annotations'],
                'yii3 with recipe' => ['diverges', 'as runtime: deliberate: contentEncoding/contentMediaType/contentSchema are asserted (README.support-matrix); the suite treats them as annotations'],
            ],
            'an invalid base64 string that is valid JSON; validates true' => [
                'runtime' => ['diverges', 'deliberate: contentEncoding/contentMediaType/contentSchema are asserted (README.support-matrix); the suite treats them as annotations'],
                'symfony' => ['diverges', 'deliberate: contentEncoding/contentMediaType/contentSchema are asserted (README.support-matrix); the suite treats them as annotations'],
                'symfony with recipe' => ['diverges', 'as runtime: deliberate: contentEncoding/contentMediaType/contentSchema are asserted (README.support-matrix); the suite treats them as annotations'],
                'laravel' => ['diverges', 'deliberate: contentEncoding/contentMediaType/contentSchema are asserted (README.support-matrix); the suite treats them as annotations'],
                'laravel-data' => ['diverges', 'deliberate: contentEncoding/contentMediaType/contentSchema are asserted (README.support-matrix); the suite treats them as annotations'],
                'yii3' => ['diverges', 'deliberate: contentEncoding/contentMediaType/contentSchema are asserted (README.support-matrix); the suite treats them as annotations'],
                'yii3 with recipe' => ['diverges', 'as runtime: deliberate: contentEncoding/contentMediaType/contentSchema are asserted (README.support-matrix); the suite treats them as annotations'],
            ],
        ],
        'validation of binary-encoded media type documents with schema' => [
            'an invalid base64-encoded JSON document; validates true' => [
                'runtime' => ['diverges', 'deliberate: contentEncoding/contentMediaType/contentSchema are asserted (README.support-matrix); the suite treats them as annotations'],
                'symfony' => ['diverges', 'deliberate: contentEncoding/contentMediaType/contentSchema are asserted (README.support-matrix); the suite treats them as annotations'],
                'symfony with recipe' => ['diverges', 'as runtime: deliberate: contentEncoding/contentMediaType/contentSchema are asserted (README.support-matrix); the suite treats them as annotations'],
                'laravel' => ['diverges', 'deliberate: contentEncoding/contentMediaType/contentSchema are asserted (README.support-matrix); the suite treats them as annotations'],
                'laravel-data' => ['diverges', 'deliberate: contentEncoding/contentMediaType/contentSchema are asserted (README.support-matrix); the suite treats them as annotations'],
                'yii3' => ['diverges', 'deliberate: contentEncoding/contentMediaType/contentSchema are asserted (README.support-matrix); the suite treats them as annotations'],
                'yii3 with recipe' => ['diverges', 'as runtime: deliberate: contentEncoding/contentMediaType/contentSchema are asserted (README.support-matrix); the suite treats them as annotations'],
            ],
            'an empty object as a base64-encoded JSON document; validates true' => [
                'runtime' => ['diverges', 'deliberate: contentEncoding/contentMediaType/contentSchema are asserted (README.support-matrix); the suite treats them as annotations'],
                'symfony' => ['diverges', 'deliberate: contentEncoding/contentMediaType/contentSchema are asserted (README.support-matrix); the suite treats them as annotations'],
                'symfony with recipe' => ['diverges', 'as runtime: deliberate: contentEncoding/contentMediaType/contentSchema are asserted (README.support-matrix); the suite treats them as annotations'],
                'laravel' => ['diverges', 'deliberate: contentEncoding/contentMediaType/contentSchema are asserted (README.support-matrix); the suite treats them as annotations'],
                'laravel-data' => ['diverges', 'deliberate: contentEncoding/contentMediaType/contentSchema are asserted (README.support-matrix); the suite treats them as annotations'],
                'yii3' => ['diverges', 'deliberate: contentEncoding/contentMediaType/contentSchema are asserted (README.support-matrix); the suite treats them as annotations'],
                'yii3 with recipe' => ['diverges', 'as runtime: deliberate: contentEncoding/contentMediaType/contentSchema are asserted (README.support-matrix); the suite treats them as annotations'],
            ],
            'an empty array as a base64-encoded JSON document' => [
                'runtime' => ['diverges', 'deliberate: contentEncoding/contentMediaType/contentSchema are asserted (README.support-matrix); the suite treats them as annotations'],
                'symfony' => ['diverges', 'deliberate: contentEncoding/contentMediaType/contentSchema are asserted (README.support-matrix); the suite treats them as annotations'],
                'symfony with recipe' => ['diverges', 'as runtime: deliberate: contentEncoding/contentMediaType/contentSchema are asserted (README.support-matrix); the suite treats them as annotations'],
                'laravel' => ['diverges', 'deliberate: contentEncoding/contentMediaType/contentSchema are asserted (README.support-matrix); the suite treats them as annotations'],
                'laravel-data' => ['diverges', 'deliberate: contentEncoding/contentMediaType/contentSchema are asserted (README.support-matrix); the suite treats them as annotations'],
                'yii3' => ['diverges', 'deliberate: contentEncoding/contentMediaType/contentSchema are asserted (README.support-matrix); the suite treats them as annotations'],
                'yii3 with recipe' => ['diverges', 'as runtime: deliberate: contentEncoding/contentMediaType/contentSchema are asserted (README.support-matrix); the suite treats them as annotations'],
            ],
            'a validly-encoded invalid JSON document; validates true' => [
                'runtime' => ['diverges', 'deliberate: contentEncoding/contentMediaType/contentSchema are asserted (README.support-matrix); the suite treats them as annotations'],
                'symfony' => ['diverges', 'deliberate: contentEncoding/contentMediaType/contentSchema are asserted (README.support-matrix); the suite treats them as annotations'],
                'symfony with recipe' => ['diverges', 'as runtime: deliberate: contentEncoding/contentMediaType/contentSchema are asserted (README.support-matrix); the suite treats them as annotations'],
                'laravel' => ['diverges', 'deliberate: contentEncoding/contentMediaType/contentSchema are asserted (README.support-matrix); the suite treats them as annotations'],
                'laravel-data' => ['diverges', 'deliberate: contentEncoding/contentMediaType/contentSchema are asserted (README.support-matrix); the suite treats them as annotations'],
                'yii3' => ['diverges', 'deliberate: contentEncoding/contentMediaType/contentSchema are asserted (README.support-matrix); the suite treats them as annotations'],
                'yii3 with recipe' => ['diverges', 'as runtime: deliberate: contentEncoding/contentMediaType/contentSchema are asserted (README.support-matrix); the suite treats them as annotations'],
            ],
            'an invalid base64 string that is valid JSON; validates true' => [
                'runtime' => ['diverges', 'deliberate: contentEncoding/contentMediaType/contentSchema are asserted (README.support-matrix); the suite treats them as annotations'],
                'symfony' => ['diverges', 'deliberate: contentEncoding/contentMediaType/contentSchema are asserted (README.support-matrix); the suite treats them as annotations'],
                'symfony with recipe' => ['diverges', 'as runtime: deliberate: contentEncoding/contentMediaType/contentSchema are asserted (README.support-matrix); the suite treats them as annotations'],
                'laravel' => ['diverges', 'deliberate: contentEncoding/contentMediaType/contentSchema are asserted (README.support-matrix); the suite treats them as annotations'],
                'laravel-data' => ['diverges', 'deliberate: contentEncoding/contentMediaType/contentSchema are asserted (README.support-matrix); the suite treats them as annotations'],
                'yii3' => ['diverges', 'deliberate: contentEncoding/contentMediaType/contentSchema are asserted (README.support-matrix); the suite treats them as annotations'],
                'yii3 with recipe' => ['diverges', 'as runtime: deliberate: contentEncoding/contentMediaType/contentSchema are asserted (README.support-matrix); the suite treats them as annotations'],
            ],
        ],
    ],
    'default.json' => [
        'invalid type for default' => [
            '*' => [
                'runtime' => ['generation-fails', 'RuntimeException: "default" at #/components/schemas/Probe/properties/f/properties/foo/default is [], which is not of the schema\'s type integer.'],
                'symfony' => ['generation-fails', 'RuntimeException: "default" at #/components/schemas/Probe/properties/f/properties/foo/default is [], which is not of the schema\'s type integer.'],
                'laravel' => ['generation-fails', 'RuntimeException: "default" at #/components/schemas/Probe/properties/f/properties/foo/default is [], which is not of the schema\'s type integer.'],
                'laravel-data' => ['generation-fails', 'RuntimeException: "default" at #/components/schemas/Probe/properties/f/properties/foo/default is [], which is not of the schema\'s type integer.'],
                'yii3' => ['generation-fails', 'RuntimeException: "default" at #/components/schemas/Probe/properties/f/properties/foo/default is [], which is not of the schema\'s type integer.'],
            ],
        ],
        'invalid string value for default' => [
            '*' => [
                'runtime' => ['generation-fails', 'RuntimeException: "default" at #/components/schemas/Probe/properties/f/properties/bar/default is "bad", which the schema itself refuses: value length must be at least 4 charac...'],
                'symfony' => ['generation-fails', 'RuntimeException: "default" at #/components/schemas/Probe/properties/f/properties/bar/default is "bad", which the schema itself refuses: value length must be at least 4 charac...'],
                'laravel' => ['generation-fails', 'RuntimeException: "default" at #/components/schemas/Probe/properties/f/properties/bar/default is "bad", which the schema itself refuses: value length must be at least 4 charac...'],
                'laravel-data' => ['generation-fails', 'RuntimeException: "default" at #/components/schemas/Probe/properties/f/properties/bar/default is "bad", which the schema itself refuses: value length must be at least 4 charac...'],
                'yii3' => ['generation-fails', 'RuntimeException: "default" at #/components/schemas/Probe/properties/f/properties/bar/default is "bad", which the schema itself refuses: value length must be at least 4 charac...'],
            ],
        ],
        'the default keyword does not do anything if the property is missing' => [
            '*' => [
                'runtime' => ['generation-fails', 'RuntimeException: "default" at #/components/schemas/Probe/properties/f/properties/alpha/default is 5, which the schema itself refuses: value must be less than or equal to 3.'],
                'symfony' => ['generation-fails', 'RuntimeException: "default" at #/components/schemas/Probe/properties/f/properties/alpha/default is 5, which the schema itself refuses: value must be less than or equal to 3.'],
                'laravel' => ['generation-fails', 'RuntimeException: "default" at #/components/schemas/Probe/properties/f/properties/alpha/default is 5, which the schema itself refuses: value must be less than or equal to 3.'],
                'laravel-data' => ['generation-fails', 'RuntimeException: "default" at #/components/schemas/Probe/properties/f/properties/alpha/default is 5, which the schema itself refuses: value must be less than or equal to 3.'],
                'yii3' => ['generation-fails', 'RuntimeException: "default" at #/components/schemas/Probe/properties/f/properties/alpha/default is 5, which the schema itself refuses: value must be less than or equal to 3.'],
            ],
        ],
    ],
    'defs.json' => [
        'validate definition against metaschema' => [
            '*' => [
                'runtime' => ['skipped', '$ref "https://json-schema.org/draft/2020-12/schema" needs the json-schema.org metaschema, not resolvable offline'],
                'symfony' => ['skipped', '$ref "https://json-schema.org/draft/2020-12/schema" needs the json-schema.org metaschema, not resolvable offline'],
                'laravel' => ['skipped', '$ref "https://json-schema.org/draft/2020-12/schema" needs the json-schema.org metaschema, not resolvable offline'],
                'laravel-data' => ['skipped', '$ref "https://json-schema.org/draft/2020-12/schema" needs the json-schema.org metaschema, not resolvable offline'],
                'yii3' => ['skipped', '$ref "https://json-schema.org/draft/2020-12/schema" needs the json-schema.org metaschema, not resolvable offline'],
            ],
        ],
    ],
    'dynamicRef.json' => [
        'after leaving a dynamic scope, it is not used by a $dynamicRef' => [
            'string matches /$defs/thingy, but the $dynamicRef does not stop here' => [
                'symfony' => ['diverges', 'generator: an untyped allOf/if becomes an object DTO or its branches are folded together'],
                'yii3' => ['diverges', 'generator: an untyped allOf/if becomes an object DTO or its branches are folded together'],
            ],
            'first_scope is not in dynamic scope for the $dynamicRef' => [
                'symfony' => ['diverges', 'generator: an untyped allOf/if becomes an object DTO or its branches are folded together'],
                'yii3' => ['diverges', 'generator: an untyped allOf/if becomes an object DTO or its branches are folded together'],
            ],
        ],
        'strict-tree schema, guards against misspelled properties' => [
            'instance with misspelled field' => [
                'symfony' => ['diverges', 'documented: a closed object is not enforceable once hydrated (README.support-matrix, closed DTO-shaped schema)'],
                'yii3' => ['diverges', 'documented: a closed object is not enforceable once hydrated (README.support-matrix, closed DTO-shaped schema)'],
            ],
        ],
    ],
    'enum.json' => [
        'enum with 0 does not match false' => [
            'float zero is valid' => [
                'symfony' => ['diverges', 'documented: the Symfony serializer refuses a float for an int-backed enum, as for an int property (README.support-matrix, 42.0 row)'],
                'symfony with recipe' => ['diverges', 'the framework, after the recipe: documented: the Symfony serializer refuses a float for an int-backed enum, as for an int property (README.support-matrix, 42.0 row)'],
            ],
        ],
        'enum with 1 does not match true' => [
            'float one is valid' => [
                'symfony' => ['diverges', 'documented: the Symfony serializer refuses a float for an int-backed enum, as for an int property (README.support-matrix, 42.0 row)'],
                'symfony with recipe' => ['diverges', 'the framework, after the recipe: documented: the Symfony serializer refuses a float for an int-backed enum, as for an int property (README.support-matrix, 42.0 row)'],
            ],
        ],
        'empty enum' => [
            '*' => [
                'runtime' => ['generation-fails', 'RuntimeException: "enum" at #/components/schemas/Probe/properties/f/enum is empty; no value is valid.'],
                'symfony' => ['generation-fails', 'RuntimeException: "enum" at #/components/schemas/Probe/properties/f/enum is empty; no value is valid.'],
                'laravel' => ['generation-fails', 'RuntimeException: "enum" at #/components/schemas/Probe/properties/f/enum is empty; no value is valid.'],
                'laravel-data' => ['generation-fails', 'RuntimeException: "enum" at #/components/schemas/Probe/properties/f/enum is empty; no value is valid.'],
                'yii3' => ['generation-fails', 'RuntimeException: "enum" at #/components/schemas/Probe/properties/f/enum is empty; no value is valid.'],
            ],
        ],
    ],
    'format.json' => [
        'email format' => [
            'invalid email string is only an annotation by default' => [
                'runtime' => ['diverges', 'deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'symfony' => ['diverges', 'deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'symfony with recipe' => ['diverges', 'as runtime: deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'laravel' => ['diverges', 'deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'laravel-data' => ['diverges', 'deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'yii3' => ['diverges', 'deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'yii3 with recipe' => ['diverges', 'as runtime: deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
            ],
        ],
        'idn-email format' => [
            'invalid idn-email string is only an annotation by default' => [
                'runtime' => ['diverges', 'deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'symfony' => ['diverges', 'deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'symfony with recipe' => ['diverges', 'as runtime: deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'laravel' => ['diverges', 'deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'laravel-data' => ['diverges', 'deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'yii3' => ['diverges', 'deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'yii3 with recipe' => ['diverges', 'as runtime: deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
            ],
        ],
        'regex format' => [
            'invalid regex string is only an annotation by default' => [
                'runtime' => ['diverges', 'deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'symfony' => ['diverges', 'deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'symfony with recipe' => ['diverges', 'as runtime: deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'laravel' => ['diverges', 'deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'laravel-data' => ['diverges', 'deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'yii3' => ['diverges', 'deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'yii3 with recipe' => ['diverges', 'as runtime: deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
            ],
        ],
        'ipv4 format' => [
            'invalid ipv4 string is only an annotation by default' => [
                'runtime' => ['diverges', 'deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'symfony' => ['diverges', 'deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'symfony with recipe' => ['diverges', 'as runtime: deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'laravel' => ['diverges', 'deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'laravel-data' => ['diverges', 'deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'yii3' => ['diverges', 'deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'yii3 with recipe' => ['diverges', 'as runtime: deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
            ],
        ],
        'ipv6 format' => [
            'invalid ipv6 string is only an annotation by default' => [
                'runtime' => ['diverges', 'deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'symfony' => ['diverges', 'deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'symfony with recipe' => ['diverges', 'as runtime: deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'laravel' => ['diverges', 'deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'laravel-data' => ['diverges', 'deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'yii3' => ['diverges', 'deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'yii3 with recipe' => ['diverges', 'as runtime: deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
            ],
        ],
        'idn-hostname format' => [
            'invalid idn-hostname string is only an annotation by default' => [
                'runtime' => ['diverges', 'deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'symfony' => ['diverges', 'deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'symfony with recipe' => ['diverges', 'as runtime: deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'laravel' => ['diverges', 'deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'laravel-data' => ['diverges', 'deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'yii3' => ['diverges', 'deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'yii3 with recipe' => ['diverges', 'as runtime: deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
            ],
        ],
        'hostname format' => [
            'invalid hostname string is only an annotation by default' => [
                'runtime' => ['diverges', 'deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'symfony' => ['diverges', 'deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'symfony with recipe' => ['diverges', 'as runtime: deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'laravel' => ['diverges', 'deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'laravel-data' => ['diverges', 'deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'yii3' => ['diverges', 'deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'yii3 with recipe' => ['diverges', 'as runtime: deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
            ],
        ],
        'date format' => [
            'invalid date string is only an annotation by default' => [
                'runtime' => ['diverges', 'deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'symfony' => ['diverges', 'deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'symfony with recipe' => ['diverges', 'as runtime: deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'laravel' => ['diverges', 'deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'laravel-data' => ['diverges', 'deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'yii3' => ['diverges', 'deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'yii3 with recipe' => ['diverges', 'as runtime: deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
            ],
        ],
        'date-time format' => [
            'invalid date-time string is only an annotation by default' => [
                'runtime' => ['diverges', 'deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'symfony' => ['diverges', 'deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'symfony with recipe' => ['diverges', 'as runtime: deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'laravel' => ['diverges', 'deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'laravel-data' => ['diverges', 'deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'yii3' => ['diverges', 'deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'yii3 with recipe' => ['diverges', 'as runtime: deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
            ],
        ],
        'time format' => [
            'invalid time string is only an annotation by default' => [
                'runtime' => ['diverges', 'deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'symfony' => ['diverges', 'deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'symfony with recipe' => ['diverges', 'as runtime: deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'laravel' => ['diverges', 'deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'laravel-data' => ['diverges', 'deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'yii3' => ['diverges', 'deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'yii3 with recipe' => ['diverges', 'as runtime: deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
            ],
        ],
        'json-pointer format' => [
            'invalid json-pointer string is only an annotation by default' => [
                'runtime' => ['diverges', 'deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'symfony' => ['diverges', 'deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'symfony with recipe' => ['diverges', 'as runtime: deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'laravel' => ['diverges', 'deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'laravel-data' => ['diverges', 'deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'yii3' => ['diverges', 'deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'yii3 with recipe' => ['diverges', 'as runtime: deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
            ],
        ],
        'relative-json-pointer format' => [
            'invalid relative-json-pointer string is only an annotation by default' => [
                'runtime' => ['diverges', 'deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'symfony' => ['diverges', 'deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'symfony with recipe' => ['diverges', 'as runtime: deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'laravel' => ['diverges', 'deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'laravel-data' => ['diverges', 'deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'yii3' => ['diverges', 'deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'yii3 with recipe' => ['diverges', 'as runtime: deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
            ],
        ],
        'iri format' => [
            'invalid iri string is only an annotation by default' => [
                'runtime' => ['diverges', 'deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'symfony' => ['diverges', 'deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'symfony with recipe' => ['diverges', 'as runtime: deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'laravel' => ['diverges', 'deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'laravel-data' => ['diverges', 'deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'yii3' => ['diverges', 'deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'yii3 with recipe' => ['diverges', 'as runtime: deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
            ],
        ],
        'iri-reference format' => [
            'invalid iri-reference string is only an annotation by default' => [
                'runtime' => ['diverges', 'deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'symfony' => ['diverges', 'deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'symfony with recipe' => ['diverges', 'as runtime: deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'laravel' => ['diverges', 'deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'laravel-data' => ['diverges', 'deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'yii3' => ['diverges', 'deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'yii3 with recipe' => ['diverges', 'as runtime: deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
            ],
        ],
        'uri format' => [
            'invalid uri string is only an annotation by default' => [
                'runtime' => ['diverges', 'deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'symfony' => ['diverges', 'deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'symfony with recipe' => ['diverges', 'as runtime: deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'laravel' => ['diverges', 'deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'laravel-data' => ['diverges', 'deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'yii3' => ['diverges', 'deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'yii3 with recipe' => ['diverges', 'as runtime: deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
            ],
        ],
        'uri-reference format' => [
            'invalid uri-reference string is only an annotation by default' => [
                'runtime' => ['diverges', 'deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'symfony' => ['diverges', 'deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'symfony with recipe' => ['diverges', 'as runtime: deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'laravel' => ['diverges', 'deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'laravel-data' => ['diverges', 'deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'yii3' => ['diverges', 'deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'yii3 with recipe' => ['diverges', 'as runtime: deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
            ],
        ],
        'uri-template format' => [
            'invalid uri-template string is only an annotation by default' => [
                'runtime' => ['diverges', 'deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'symfony' => ['diverges', 'deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'symfony with recipe' => ['diverges', 'as runtime: deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'laravel' => ['diverges', 'deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'laravel-data' => ['diverges', 'deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'yii3' => ['diverges', 'deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'yii3 with recipe' => ['diverges', 'as runtime: deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
            ],
        ],
        'uuid format' => [
            'invalid uuid string is only an annotation by default' => [
                'runtime' => ['diverges', 'deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'symfony' => ['diverges', 'deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'symfony with recipe' => ['diverges', 'as runtime: deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'laravel' => ['diverges', 'deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'laravel-data' => ['diverges', 'deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'yii3' => ['diverges', 'deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'yii3 with recipe' => ['diverges', 'as runtime: deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
            ],
        ],
        'duration format' => [
            'invalid duration string is only an annotation by default' => [
                'runtime' => ['diverges', 'deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'symfony' => ['diverges', 'deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'symfony with recipe' => ['diverges', 'as runtime: deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'laravel' => ['diverges', 'deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'laravel-data' => ['diverges', 'deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'yii3' => ['diverges', 'deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
                'yii3 with recipe' => ['diverges', 'as runtime: deliberate: format is asserted, not an annotation (README.validation, extended string formats)'],
            ],
        ],
    ],
    'minContains.json' => [
        'maxContains < minContains' => [
            '*' => [
                'runtime' => ['generation-fails', 'RuntimeException: "minContains" 3 at #/components/schemas/Probe/properties/f is not below "maxContains" 1; no value is valid.'],
                'symfony' => ['generation-fails', 'RuntimeException: "minContains" 3 at #/components/schemas/Probe/properties/f is not below "maxContains" 1; no value is valid.'],
                'laravel' => ['generation-fails', 'RuntimeException: "minContains" 3 at #/components/schemas/Probe/properties/f is not below "maxContains" 1; no value is valid.'],
                'laravel-data' => ['generation-fails', 'RuntimeException: "minContains" 3 at #/components/schemas/Probe/properties/f is not below "maxContains" 1; no value is valid.'],
                'yii3' => ['generation-fails', 'RuntimeException: "minContains" 3 at #/components/schemas/Probe/properties/f is not below "maxContains" 1; no value is valid.'],
            ],
        ],
    ],
    'minProperties.json' => [
        'minProperties validation' => [
            'ignores arrays' => [
                'symfony' => ['diverges', 'documented: the framework hands the body over decoded, [] and {} one empty array (README.support-matrix, empty JSON array row)'],
                'symfony with recipe' => ['diverges', 'the framework, after the recipe: documented: the framework hands the body over decoded, [] and {} one empty array (README.support-matrix, empty JSON array row)'],
                'yii3' => ['diverges', 'documented: the framework hands the body over decoded, [] and {} one empty array (README.support-matrix, empty JSON array row)'],
                'yii3 with recipe' => ['diverges', 'the framework, after the recipe: documented: the framework hands the body over decoded, [] and {} one empty array (README.support-matrix, empty JSON array row)'],
            ],
        ],
    ],
    'ref.json' => [
        'root pointer ref' => [
            'match' => [
                'runtime' => ['diverges', 'documented: a schema with properties and no type is an object here, so false is no value for it (README.support-matrix, declared divergence)'],
                'symfony with recipe' => ['diverges', 'as runtime: documented: a schema with properties and no type is an object here, so false is no value for it (README.support-matrix, declared divergence)'],
                'laravel' => ['diverges', 'documented: a schema with properties and no type is an object here, so false is no value for it (README.support-matrix, declared divergence)'],
                'laravel-data' => ['diverges', 'documented: a schema with properties and no type is an object here, so false is no value for it (README.support-matrix, declared divergence)'],
                'yii3' => ['diverges', 'documented: a schema with properties and no type is an object here, so false is no value for it (README.support-matrix, declared divergence)'],
                'yii3 with recipe' => ['diverges', 'as runtime: documented: a schema with properties and no type is an object here, so false is no value for it (README.support-matrix, declared divergence)'],
            ],
            'recursive match' => [
                'runtime' => ['diverges', 'documented: a schema with properties and no type is an object here, so false is no value for it (README.support-matrix, declared divergence)'],
                'symfony with recipe' => ['diverges', 'as runtime: documented: a schema with properties and no type is an object here, so false is no value for it (README.support-matrix, declared divergence)'],
                'laravel' => ['diverges', 'documented: a schema with properties and no type is an object here, so false is no value for it (README.support-matrix, declared divergence)'],
                'laravel-data' => ['diverges', 'documented: a schema with properties and no type is an object here, so false is no value for it (README.support-matrix, declared divergence)'],
                'yii3' => ['diverges', 'documented: a schema with properties and no type is an object here, so false is no value for it (README.support-matrix, declared divergence)'],
                'yii3 with recipe' => ['diverges', 'as runtime: documented: a schema with properties and no type is an object here, so false is no value for it (README.support-matrix, declared divergence)'],
            ],
            'mismatch' => [
                'symfony' => ['diverges', 'documented: a schema with properties and no type is an object here, so false is no value for it (README.support-matrix, declared divergence)'],
                'yii3' => ['diverges', 'documented: a schema with properties and no type is an object here, so false is no value for it (README.support-matrix, declared divergence)'],
            ],
            'recursive mismatch' => [
                'symfony' => ['diverges', 'documented: a closed object is not enforceable once hydrated (README.support-matrix, closed DTO-shaped schema)'],
                'yii3' => ['diverges', 'documented: a closed object is not enforceable once hydrated (README.support-matrix, closed DTO-shaped schema)'],
            ],
        ],
        'remote ref, containing refs itself' => [
            '*' => [
                'runtime' => ['skipped', '$ref "https://json-schema.org/draft/2020-12/schema" needs the json-schema.org metaschema, not resolvable offline'],
                'symfony' => ['skipped', '$ref "https://json-schema.org/draft/2020-12/schema" needs the json-schema.org metaschema, not resolvable offline'],
                'laravel' => ['skipped', '$ref "https://json-schema.org/draft/2020-12/schema" needs the json-schema.org metaschema, not resolvable offline'],
                'laravel-data' => ['skipped', '$ref "https://json-schema.org/draft/2020-12/schema" needs the json-schema.org metaschema, not resolvable offline'],
                'yii3' => ['skipped', '$ref "https://json-schema.org/draft/2020-12/schema" needs the json-schema.org metaschema, not resolvable offline'],
            ],
        ],
        'ref creates new scope when adjacent to keywords' => [
            'referenced subschema doesn\'t see annotations from properties' => [
                'symfony' => ['diverges', 'generator: a $ref below an untyped schema, an escaped/encoded pointer or a root pointer is ignored or mis-resolved'],
                'yii3' => ['diverges', 'generator: a $ref below an untyped schema, an escaped/encoded pointer or a root pointer is ignored or mis-resolved'],
            ],
        ],
        'simple URN base URI with $ref via the URN' => [
            'valid under the URN IDed schema' => [
                'runtime' => ['diverges', 'documented: a schema with properties and no type is an object, as the class it is written as holds one (README.support-matrix)'],
                'symfony with recipe' => ['diverges', 'as runtime: documented: a schema with properties and no type is an object, as the class it is written as holds one (README.support-matrix)'],
                'laravel' => ['diverges', 'documented: a schema with properties and no type is an object, as the class it is written as holds one (README.support-matrix)'],
                'laravel-data' => ['diverges', 'documented: a schema with properties and no type is an object, as the class it is written as holds one (README.support-matrix)'],
                'yii3 with recipe' => ['diverges', 'as runtime: documented: a schema with properties and no type is an object, as the class it is written as holds one (README.support-matrix)'],
            ],
        ],
    ],
    'required.json' => [
        'required validation' => [
            'ignores arrays' => [
                'symfony' => ['diverges', 'documented: the framework hands the body over decoded, [] and {} one empty array (README.support-matrix, empty JSON array row)'],
                'symfony with recipe' => ['diverges', 'the framework, after the recipe: documented: the framework hands the body over decoded, [] and {} one empty array (README.support-matrix, empty JSON array row)'],
                'yii3' => ['diverges', 'documented: the framework hands the body over decoded, [] and {} one empty array (README.support-matrix, empty JSON array row)'],
                'yii3 with recipe' => ['diverges', 'the framework, after the recipe: documented: the framework hands the body over decoded, [] and {} one empty array (README.support-matrix, empty JSON array row)'],
            ],
        ],
        'required properties whose names are Javascript object property names' => [
            'ignores arrays' => [
                'symfony' => ['diverges', 'documented: the framework hands the body over decoded, [] and {} one empty array (README.support-matrix, empty JSON array row)'],
                'symfony with recipe' => ['diverges', 'the framework, after the recipe: documented: the framework hands the body over decoded, [] and {} one empty array (README.support-matrix, empty JSON array row)'],
                'yii3' => ['diverges', 'documented: the framework hands the body over decoded, [] and {} one empty array (README.support-matrix, empty JSON array row)'],
                'yii3 with recipe' => ['diverges', 'the framework, after the recipe: documented: the framework hands the body over decoded, [] and {} one empty array (README.support-matrix, empty JSON array row)'],
            ],
        ],
    ],
    'type.json' => [
        'integer type matches integers' => [
            'a float with zero fractional part is an integer' => [
                'symfony' => ['diverges', 'documented: lenient scalar types in this mode (README.support-matrix)'],
                'symfony with recipe' => ['diverges', 'the framework, after the recipe: documented: lenient scalar types in this mode (README.support-matrix)'],
            ],
        ],
        'object type matches objects' => [
            'an array is not an object' => [
                'symfony' => ['diverges', 'documented: the framework hands the body over decoded, [] and {} one empty array (README.support-matrix, empty JSON array row)'],
                'laravel' => ['diverges', 'documented: an empty [] for an object is the empty object a PHP client sends, json_encode([]) (README.support-matrix, empty JSON array row)'],
                'laravel-data' => ['diverges', 'documented: an empty [] for an object is the empty object a PHP client sends, json_encode([]) (README.support-matrix, empty JSON array row)'],
                'yii3' => ['diverges', 'documented: the framework hands the body over decoded, [] and {} one empty array (README.support-matrix, empty JSON array row)'],
            ],
        ],
        'array type matches arrays' => [
            'an object is not an array' => [
                'symfony' => ['diverges', 'documented: the framework hands the body over decoded, [] and {} one empty array (README.support-matrix, empty JSON array row)'],
                'yii3' => ['diverges', 'documented: the framework hands the body over decoded, [] and {} one empty array (README.support-matrix, empty JSON array row)'],
            ],
        ],
    ],
    'unevaluatedProperties.json' => [
        'unevaluatedProperties with $ref' => [
            'with unevaluated properties' => [
                'symfony' => ['diverges', 'documented: a closed object is not enforceable once hydrated (README.support-matrix, closed DTO-shaped schema)'],
                'yii3' => ['diverges', 'documented: a closed object is not enforceable once hydrated (README.support-matrix, closed DTO-shaped schema)'],
            ],
        ],
        'unevaluatedProperties before $ref' => [
            'with unevaluated properties' => [
                'symfony' => ['diverges', 'documented: a closed object is not enforceable once hydrated (README.support-matrix, closed DTO-shaped schema)'],
                'yii3' => ['diverges', 'documented: a closed object is not enforceable once hydrated (README.support-matrix, closed DTO-shaped schema)'],
            ],
        ],
        'unevaluatedProperties with $dynamicRef' => [
            'with unevaluated properties' => [
                'symfony' => ['diverges', 'documented: a closed object is not enforceable once hydrated (README.support-matrix, closed DTO-shaped schema)'],
                'yii3' => ['diverges', 'documented: a closed object is not enforceable once hydrated (README.support-matrix, closed DTO-shaped schema)'],
            ],
        ],
        'unevaluatedProperties + single cyclic ref' => [
            'Unevaluated on 1st level is invalid' => [
                'symfony' => ['diverges', 'documented: a closed object is not enforceable once hydrated (README.support-matrix, closed DTO-shaped schema)'],
                'yii3' => ['diverges', 'documented: a closed object is not enforceable once hydrated (README.support-matrix, closed DTO-shaped schema)'],
            ],
            'Unevaluated on 2nd level is invalid' => [
                'symfony' => ['diverges', 'documented: a closed object is not enforceable once hydrated (README.support-matrix, closed DTO-shaped schema)'],
                'yii3' => ['diverges', 'documented: a closed object is not enforceable once hydrated (README.support-matrix, closed DTO-shaped schema)'],
            ],
            'Unevaluated on 3rd level is invalid' => [
                'symfony' => ['diverges', 'documented: a closed object is not enforceable once hydrated (README.support-matrix, closed DTO-shaped schema)'],
                'yii3' => ['diverges', 'documented: a closed object is not enforceable once hydrated (README.support-matrix, closed DTO-shaped schema)'],
            ],
        ],
    ],
    'vocabulary.json' => [
        'schema that uses custom metaschema with with no validation vocabulary' => [
            '*' => [
                'runtime' => ['skipped', 'declares the remote metaschema http://localhost:1234/draft2020-12/metaschema-no-validation.json (suite remotes/, not resolvable offline)'],
                'symfony' => ['skipped', 'declares the remote metaschema http://localhost:1234/draft2020-12/metaschema-no-validation.json (suite remotes/, not resolvable offline)'],
                'laravel' => ['skipped', 'declares the remote metaschema http://localhost:1234/draft2020-12/metaschema-no-validation.json (suite remotes/, not resolvable offline)'],
                'laravel-data' => ['skipped', 'declares the remote metaschema http://localhost:1234/draft2020-12/metaschema-no-validation.json (suite remotes/, not resolvable offline)'],
                'yii3' => ['skipped', 'declares the remote metaschema http://localhost:1234/draft2020-12/metaschema-no-validation.json (suite remotes/, not resolvable offline)'],
            ],
        ],
        'ignore unrecognized optional vocabulary' => [
            '*' => [
                'runtime' => ['skipped', 'declares the remote metaschema http://localhost:1234/draft2020-12/metaschema-optional-vocabulary.json (suite remotes/, not resolvable offline)'],
                'symfony' => ['skipped', 'declares the remote metaschema http://localhost:1234/draft2020-12/metaschema-optional-vocabulary.json (suite remotes/, not resolvable offline)'],
                'laravel' => ['skipped', 'declares the remote metaschema http://localhost:1234/draft2020-12/metaschema-optional-vocabulary.json (suite remotes/, not resolvable offline)'],
                'laravel-data' => ['skipped', 'declares the remote metaschema http://localhost:1234/draft2020-12/metaschema-optional-vocabulary.json (suite remotes/, not resolvable offline)'],
                'yii3' => ['skipped', 'declares the remote metaschema http://localhost:1234/draft2020-12/metaschema-optional-vocabulary.json (suite remotes/, not resolvable offline)'],
            ],
        ],
    ],
    'optional/format/date-time.json' => [
        'validation of date-time strings' => [
            'a valid date-time with a leap second, UTC' => [
                'runtime' => ['diverges', 'documented: a leap second (`23:59:60`) is no instant a DateTimeImmutable holds, and every mode reads a date-time into one (README.support-matrix, format oracle)'],
                'symfony' => ['diverges', 'documented: a leap second (`23:59:60`) is no instant a DateTimeImmutable holds, and every mode reads a date-time into one (README.support-matrix, format oracle)'],
                'symfony with recipe' => ['diverges', 'as runtime: documented: a leap second (`23:59:60`) is no instant a DateTimeImmutable holds, and every mode reads a date-time into one (README.support-matrix, format oracle)'],
                'laravel' => ['diverges', 'documented: a leap second (`23:59:60`) is no instant a DateTimeImmutable holds, and every mode reads a date-time into one (README.support-matrix, format oracle)'],
                'laravel-data' => ['diverges', 'documented: a leap second (`23:59:60`) is no instant a DateTimeImmutable holds, and every mode reads a date-time into one (README.support-matrix, format oracle)'],
                'yii3' => ['diverges', 'documented: a leap second (`23:59:60`) is no instant a DateTimeImmutable holds, and every mode reads a date-time into one (README.support-matrix, format oracle)'],
                'yii3 with recipe' => ['diverges', 'as runtime: documented: a leap second (`23:59:60`) is no instant a DateTimeImmutable holds, and every mode reads a date-time into one (README.support-matrix, format oracle)'],
            ],
            'a valid date-time with a leap second, with minus offset' => [
                'runtime' => ['diverges', 'documented: a leap second (`23:59:60`) is no instant a DateTimeImmutable holds, and every mode reads a date-time into one (README.support-matrix, format oracle)'],
                'symfony' => ['diverges', 'documented: a leap second (`23:59:60`) is no instant a DateTimeImmutable holds, and every mode reads a date-time into one (README.support-matrix, format oracle)'],
                'symfony with recipe' => ['diverges', 'as runtime: documented: a leap second (`23:59:60`) is no instant a DateTimeImmutable holds, and every mode reads a date-time into one (README.support-matrix, format oracle)'],
                'laravel' => ['diverges', 'documented: a leap second (`23:59:60`) is no instant a DateTimeImmutable holds, and every mode reads a date-time into one (README.support-matrix, format oracle)'],
                'laravel-data' => ['diverges', 'documented: a leap second (`23:59:60`) is no instant a DateTimeImmutable holds, and every mode reads a date-time into one (README.support-matrix, format oracle)'],
                'yii3' => ['diverges', 'documented: a leap second (`23:59:60`) is no instant a DateTimeImmutable holds, and every mode reads a date-time into one (README.support-matrix, format oracle)'],
                'yii3 with recipe' => ['diverges', 'as runtime: documented: a leap second (`23:59:60`) is no instant a DateTimeImmutable holds, and every mode reads a date-time into one (README.support-matrix, format oracle)'],
            ],
            'an invalid offset in date-time string' => [
                'symfony' => ['diverges', 'documented: symfony\'s DateTimeNormalizer reads a loose date-time without the recipe (README.support-matrix, loose date-time and RFC 3339 spellings rows)'],
            ],
            'an invalid offset minute in date-time string' => [
                'symfony' => ['diverges', 'documented: symfony\'s DateTimeNormalizer reads a loose date-time without the recipe (README.support-matrix, loose date-time and RFC 3339 spellings rows)'],
            ],
            'case-insensitive T and Z' => [
                'laravel' => ['diverges', 'documented: the framework\'s date reader refuses a lowercase `t` (README.support-matrix, RFC 3339 spellings row)'],
                'laravel-data' => ['diverges', 'documented: the framework\'s date reader refuses a lowercase `t` (README.support-matrix, RFC 3339 spellings row)'],
                'yii3' => ['diverges', 'documented: the framework\'s date reader refuses a lowercase `t` (README.support-matrix, RFC 3339 spellings row)'],
                'yii3 with recipe' => ['diverges', 'the framework, after the recipe: documented: the framework\'s date reader refuses a lowercase `t` (README.support-matrix, RFC 3339 spellings row)'],
            ],
            'invalid non-padded month dates' => [
                'symfony' => ['diverges', 'documented: symfony\'s DateTimeNormalizer reads a loose date-time without the recipe (README.support-matrix, loose date-time and RFC 3339 spellings rows)'],
            ],
            'invalid non-padded day dates' => [
                'symfony' => ['diverges', 'documented: symfony\'s DateTimeNormalizer reads a loose date-time without the recipe (README.support-matrix, loose date-time and RFC 3339 spellings rows)'],
            ],
            'a numeric offset without minutes is invalid' => [
                'symfony' => ['diverges', 'documented: symfony\'s DateTimeNormalizer reads a loose date-time without the recipe (README.support-matrix, loose date-time and RFC 3339 spellings rows)'],
            ],
        ],
    ],
    'optional/format/duration.json' => [
        'validation of duration strings' => [
            'fractional duration is not allowed by RFC 3339 ABNF' => [
                'runtime' => ['diverges', 'deliberate: a duration is read as ISO 8601, which allows a fraction of the last unit and leaves out a zero unit (`PT0.5S`, `P1Y2D`, `PT1H2S`), not by RFC 3339\'s stricter ABNF (README.support-matrix, format oracle)'],
                'symfony' => ['diverges', 'deliberate: a duration is read as ISO 8601, which allows a fraction of the last unit and leaves out a zero unit (`PT0.5S`, `P1Y2D`, `PT1H2S`), not by RFC 3339\'s stricter ABNF (README.support-matrix, format oracle)'],
                'symfony with recipe' => ['diverges', 'as runtime: deliberate: a duration is read as ISO 8601, which allows a fraction of the last unit and leaves out a zero unit (`PT0.5S`, `P1Y2D`, `PT1H2S`), not by RFC 3339\'s stricter ABNF (README.support-matrix, format oracle)'],
                'laravel' => ['diverges', 'deliberate: a duration is read as ISO 8601, which allows a fraction of the last unit and leaves out a zero unit (`PT0.5S`, `P1Y2D`, `PT1H2S`), not by RFC 3339\'s stricter ABNF (README.support-matrix, format oracle)'],
                'laravel-data' => ['diverges', 'deliberate: a duration is read as ISO 8601, which allows a fraction of the last unit and leaves out a zero unit (`PT0.5S`, `P1Y2D`, `PT1H2S`), not by RFC 3339\'s stricter ABNF (README.support-matrix, format oracle)'],
                'yii3' => ['diverges', 'deliberate: a duration is read as ISO 8601, which allows a fraction of the last unit and leaves out a zero unit (`PT0.5S`, `P1Y2D`, `PT1H2S`), not by RFC 3339\'s stricter ABNF (README.support-matrix, format oracle)'],
                'yii3 with recipe' => ['diverges', 'as runtime: deliberate: a duration is read as ISO 8601, which allows a fraction of the last unit and leaves out a zero unit (`PT0.5S`, `P1Y2D`, `PT1H2S`), not by RFC 3339\'s stricter ABNF (README.support-matrix, format oracle)'],
            ],
            'years and days cannot appear without months' => [
                'runtime' => ['diverges', 'deliberate: a duration is read as ISO 8601, which allows a fraction of the last unit and leaves out a zero unit (`PT0.5S`, `P1Y2D`, `PT1H2S`), not by RFC 3339\'s stricter ABNF (README.support-matrix, format oracle)'],
                'symfony' => ['diverges', 'deliberate: a duration is read as ISO 8601, which allows a fraction of the last unit and leaves out a zero unit (`PT0.5S`, `P1Y2D`, `PT1H2S`), not by RFC 3339\'s stricter ABNF (README.support-matrix, format oracle)'],
                'symfony with recipe' => ['diverges', 'as runtime: deliberate: a duration is read as ISO 8601, which allows a fraction of the last unit and leaves out a zero unit (`PT0.5S`, `P1Y2D`, `PT1H2S`), not by RFC 3339\'s stricter ABNF (README.support-matrix, format oracle)'],
                'laravel' => ['diverges', 'deliberate: a duration is read as ISO 8601, which allows a fraction of the last unit and leaves out a zero unit (`PT0.5S`, `P1Y2D`, `PT1H2S`), not by RFC 3339\'s stricter ABNF (README.support-matrix, format oracle)'],
                'laravel-data' => ['diverges', 'deliberate: a duration is read as ISO 8601, which allows a fraction of the last unit and leaves out a zero unit (`PT0.5S`, `P1Y2D`, `PT1H2S`), not by RFC 3339\'s stricter ABNF (README.support-matrix, format oracle)'],
                'yii3' => ['diverges', 'deliberate: a duration is read as ISO 8601, which allows a fraction of the last unit and leaves out a zero unit (`PT0.5S`, `P1Y2D`, `PT1H2S`), not by RFC 3339\'s stricter ABNF (README.support-matrix, format oracle)'],
                'yii3 with recipe' => ['diverges', 'as runtime: deliberate: a duration is read as ISO 8601, which allows a fraction of the last unit and leaves out a zero unit (`PT0.5S`, `P1Y2D`, `PT1H2S`), not by RFC 3339\'s stricter ABNF (README.support-matrix, format oracle)'],
            ],
            'hours and seconds cannot appear without minutes' => [
                'runtime' => ['diverges', 'deliberate: a duration is read as ISO 8601, which allows a fraction of the last unit and leaves out a zero unit (`PT0.5S`, `P1Y2D`, `PT1H2S`), not by RFC 3339\'s stricter ABNF (README.support-matrix, format oracle)'],
                'symfony' => ['diverges', 'deliberate: a duration is read as ISO 8601, which allows a fraction of the last unit and leaves out a zero unit (`PT0.5S`, `P1Y2D`, `PT1H2S`), not by RFC 3339\'s stricter ABNF (README.support-matrix, format oracle)'],
                'symfony with recipe' => ['diverges', 'as runtime: deliberate: a duration is read as ISO 8601, which allows a fraction of the last unit and leaves out a zero unit (`PT0.5S`, `P1Y2D`, `PT1H2S`), not by RFC 3339\'s stricter ABNF (README.support-matrix, format oracle)'],
                'laravel' => ['diverges', 'deliberate: a duration is read as ISO 8601, which allows a fraction of the last unit and leaves out a zero unit (`PT0.5S`, `P1Y2D`, `PT1H2S`), not by RFC 3339\'s stricter ABNF (README.support-matrix, format oracle)'],
                'laravel-data' => ['diverges', 'deliberate: a duration is read as ISO 8601, which allows a fraction of the last unit and leaves out a zero unit (`PT0.5S`, `P1Y2D`, `PT1H2S`), not by RFC 3339\'s stricter ABNF (README.support-matrix, format oracle)'],
                'yii3' => ['diverges', 'deliberate: a duration is read as ISO 8601, which allows a fraction of the last unit and leaves out a zero unit (`PT0.5S`, `P1Y2D`, `PT1H2S`), not by RFC 3339\'s stricter ABNF (README.support-matrix, format oracle)'],
                'yii3 with recipe' => ['diverges', 'as runtime: deliberate: a duration is read as ISO 8601, which allows a fraction of the last unit and leaves out a zero unit (`PT0.5S`, `P1Y2D`, `PT1H2S`), not by RFC 3339\'s stricter ABNF (README.support-matrix, format oracle)'],
            ],
        ],
    ],
    'optional/format/ecmascript-regex.json' => [
        '\a is not an ECMA 262 control escape' => [
            'when used as a pattern' => [
                'runtime' => ['diverges', 'deliberate: `format: regex` asks whether the value compiles as a PCRE pattern, not as ECMA 262 (README.support-matrix, format oracle)'],
                'symfony' => ['diverges', 'deliberate: `format: regex` asks whether the value compiles as a PCRE pattern, not as ECMA 262 (README.support-matrix, format oracle)'],
                'symfony with recipe' => ['diverges', 'as runtime: deliberate: `format: regex` asks whether the value compiles as a PCRE pattern, not as ECMA 262 (README.support-matrix, format oracle)'],
                'laravel' => ['diverges', 'deliberate: `format: regex` asks whether the value compiles as a PCRE pattern, not as ECMA 262 (README.support-matrix, format oracle)'],
                'laravel-data' => ['diverges', 'deliberate: `format: regex` asks whether the value compiles as a PCRE pattern, not as ECMA 262 (README.support-matrix, format oracle)'],
                'yii3' => ['diverges', 'deliberate: `format: regex` asks whether the value compiles as a PCRE pattern, not as ECMA 262 (README.support-matrix, format oracle)'],
                'yii3 with recipe' => ['diverges', 'as runtime: deliberate: `format: regex` asks whether the value compiles as a PCRE pattern, not as ECMA 262 (README.support-matrix, format oracle)'],
            ],
        ],
        'Python-specific regular expression syntax is not valid ECMA 262' => [
            'Python named group (?P<name>...) is not ECMA 262' => [
                'runtime' => ['diverges', 'deliberate: `format: regex` asks whether the value compiles as a PCRE pattern, not as ECMA 262 (README.support-matrix, format oracle)'],
                'symfony' => ['diverges', 'deliberate: `format: regex` asks whether the value compiles as a PCRE pattern, not as ECMA 262 (README.support-matrix, format oracle)'],
                'symfony with recipe' => ['diverges', 'as runtime: deliberate: `format: regex` asks whether the value compiles as a PCRE pattern, not as ECMA 262 (README.support-matrix, format oracle)'],
                'laravel' => ['diverges', 'deliberate: `format: regex` asks whether the value compiles as a PCRE pattern, not as ECMA 262 (README.support-matrix, format oracle)'],
                'laravel-data' => ['diverges', 'deliberate: `format: regex` asks whether the value compiles as a PCRE pattern, not as ECMA 262 (README.support-matrix, format oracle)'],
                'yii3' => ['diverges', 'deliberate: `format: regex` asks whether the value compiles as a PCRE pattern, not as ECMA 262 (README.support-matrix, format oracle)'],
                'yii3 with recipe' => ['diverges', 'as runtime: deliberate: `format: regex` asks whether the value compiles as a PCRE pattern, not as ECMA 262 (README.support-matrix, format oracle)'],
            ],
            'Python named backreference (?P=name) is not ECMA 262' => [
                'runtime' => ['diverges', 'deliberate: `format: regex` asks whether the value compiles as a PCRE pattern, not as ECMA 262 (README.support-matrix, format oracle)'],
                'symfony' => ['diverges', 'deliberate: `format: regex` asks whether the value compiles as a PCRE pattern, not as ECMA 262 (README.support-matrix, format oracle)'],
                'symfony with recipe' => ['diverges', 'as runtime: deliberate: `format: regex` asks whether the value compiles as a PCRE pattern, not as ECMA 262 (README.support-matrix, format oracle)'],
                'laravel' => ['diverges', 'deliberate: `format: regex` asks whether the value compiles as a PCRE pattern, not as ECMA 262 (README.support-matrix, format oracle)'],
                'laravel-data' => ['diverges', 'deliberate: `format: regex` asks whether the value compiles as a PCRE pattern, not as ECMA 262 (README.support-matrix, format oracle)'],
                'yii3' => ['diverges', 'deliberate: `format: regex` asks whether the value compiles as a PCRE pattern, not as ECMA 262 (README.support-matrix, format oracle)'],
                'yii3 with recipe' => ['diverges', 'as runtime: deliberate: `format: regex` asks whether the value compiles as a PCRE pattern, not as ECMA 262 (README.support-matrix, format oracle)'],
            ],
        ],
        'global inline flag groups are not valid ECMA 262' => [
            'a single global inline flag (?i)' => [
                'runtime' => ['diverges', 'deliberate: `format: regex` asks whether the value compiles as a PCRE pattern, not as ECMA 262 (README.support-matrix, format oracle)'],
                'symfony' => ['diverges', 'deliberate: `format: regex` asks whether the value compiles as a PCRE pattern, not as ECMA 262 (README.support-matrix, format oracle)'],
                'symfony with recipe' => ['diverges', 'as runtime: deliberate: `format: regex` asks whether the value compiles as a PCRE pattern, not as ECMA 262 (README.support-matrix, format oracle)'],
                'laravel' => ['diverges', 'deliberate: `format: regex` asks whether the value compiles as a PCRE pattern, not as ECMA 262 (README.support-matrix, format oracle)'],
                'laravel-data' => ['diverges', 'deliberate: `format: regex` asks whether the value compiles as a PCRE pattern, not as ECMA 262 (README.support-matrix, format oracle)'],
                'yii3' => ['diverges', 'deliberate: `format: regex` asks whether the value compiles as a PCRE pattern, not as ECMA 262 (README.support-matrix, format oracle)'],
                'yii3 with recipe' => ['diverges', 'as runtime: deliberate: `format: regex` asks whether the value compiles as a PCRE pattern, not as ECMA 262 (README.support-matrix, format oracle)'],
            ],
            'multiple global inline flags (?ims)' => [
                'runtime' => ['diverges', 'deliberate: `format: regex` asks whether the value compiles as a PCRE pattern, not as ECMA 262 (README.support-matrix, format oracle)'],
                'symfony' => ['diverges', 'deliberate: `format: regex` asks whether the value compiles as a PCRE pattern, not as ECMA 262 (README.support-matrix, format oracle)'],
                'symfony with recipe' => ['diverges', 'as runtime: deliberate: `format: regex` asks whether the value compiles as a PCRE pattern, not as ECMA 262 (README.support-matrix, format oracle)'],
                'laravel' => ['diverges', 'deliberate: `format: regex` asks whether the value compiles as a PCRE pattern, not as ECMA 262 (README.support-matrix, format oracle)'],
                'laravel-data' => ['diverges', 'deliberate: `format: regex` asks whether the value compiles as a PCRE pattern, not as ECMA 262 (README.support-matrix, format oracle)'],
                'yii3' => ['diverges', 'deliberate: `format: regex` asks whether the value compiles as a PCRE pattern, not as ECMA 262 (README.support-matrix, format oracle)'],
                'yii3 with recipe' => ['diverges', 'as runtime: deliberate: `format: regex` asks whether the value compiles as a PCRE pattern, not as ECMA 262 (README.support-matrix, format oracle)'],
            ],
        ],
        'ECMA 262 lookbehind is valid, including variable width' => [
            'a variable-width lookbehind (ES2018)' => [
                'runtime' => ['diverges', 'deliberate: `format: regex` asks whether the value compiles as a PCRE pattern, and PCRE2 before 10.43 refuses a variable-width lookbehind (README.support-matrix, format oracle)'],
                'symfony' => ['diverges', 'deliberate: `format: regex` asks whether the value compiles as a PCRE pattern, and PCRE2 before 10.43 refuses a variable-width lookbehind (README.support-matrix, format oracle)'],
                'symfony with recipe' => ['diverges', 'as runtime: deliberate: `format: regex` asks whether the value compiles as a PCRE pattern, and PCRE2 before 10.43 refuses a variable-width lookbehind (README.support-matrix, format oracle)'],
                'laravel' => ['diverges', 'deliberate: `format: regex` asks whether the value compiles as a PCRE pattern, and PCRE2 before 10.43 refuses a variable-width lookbehind (README.support-matrix, format oracle)'],
                'laravel-data' => ['diverges', 'deliberate: `format: regex` asks whether the value compiles as a PCRE pattern, and PCRE2 before 10.43 refuses a variable-width lookbehind (README.support-matrix, format oracle)'],
                'yii3' => ['diverges', 'deliberate: `format: regex` asks whether the value compiles as a PCRE pattern, and PCRE2 before 10.43 refuses a variable-width lookbehind (README.support-matrix, format oracle)'],
                'yii3 with recipe' => ['diverges', 'as runtime: deliberate: `format: regex` asks whether the value compiles as a PCRE pattern, and PCRE2 before 10.43 refuses a variable-width lookbehind (README.support-matrix, format oracle)'],
            ],
        ],
    ],
    'optional/format/email.json' => [
        'validation of e-mail addresses' => [
            'a quoted string with a space in the local part is valid' => [
                'runtime' => ['diverges', 'deliberate: `email` is PHP\'s FILTER_VALIDATE_EMAIL, which refuses a quoted local part with a space, a dotted-quad domain without brackets and a single-label domain (README.support-matrix, format oracle)'],
                'symfony' => ['diverges', 'deliberate: `email` is PHP\'s FILTER_VALIDATE_EMAIL, which refuses a quoted local part with a space, a dotted-quad domain without brackets and a single-label domain (README.support-matrix, format oracle)'],
                'symfony with recipe' => ['diverges', 'as runtime: deliberate: `email` is PHP\'s FILTER_VALIDATE_EMAIL, which refuses a quoted local part with a space, a dotted-quad domain without brackets and a single-label domain (README.support-matrix, format oracle)'],
                'laravel' => ['diverges', 'deliberate: `email` is PHP\'s FILTER_VALIDATE_EMAIL, which refuses a quoted local part with a space, a dotted-quad domain without brackets and a single-label domain (README.support-matrix, format oracle)'],
                'laravel-data' => ['diverges', 'deliberate: `email` is PHP\'s FILTER_VALIDATE_EMAIL, which refuses a quoted local part with a space, a dotted-quad domain without brackets and a single-label domain (README.support-matrix, format oracle)'],
                'yii3' => ['diverges', 'deliberate: `email` is PHP\'s FILTER_VALIDATE_EMAIL, which refuses a quoted local part with a space, a dotted-quad domain without brackets and a single-label domain (README.support-matrix, format oracle)'],
                'yii3 with recipe' => ['diverges', 'as runtime: deliberate: `email` is PHP\'s FILTER_VALIDATE_EMAIL, which refuses a quoted local part with a space, a dotted-quad domain without brackets and a single-label domain (README.support-matrix, format oracle)'],
            ],
            'a domain that looks like an IPv4 address without brackets is valid' => [
                'runtime' => ['diverges', 'deliberate: `email` is PHP\'s FILTER_VALIDATE_EMAIL, which refuses a quoted local part with a space, a dotted-quad domain without brackets and a single-label domain (README.support-matrix, format oracle)'],
                'symfony' => ['diverges', 'deliberate: `email` is PHP\'s FILTER_VALIDATE_EMAIL, which refuses a quoted local part with a space, a dotted-quad domain without brackets and a single-label domain (README.support-matrix, format oracle)'],
                'symfony with recipe' => ['diverges', 'as runtime: deliberate: `email` is PHP\'s FILTER_VALIDATE_EMAIL, which refuses a quoted local part with a space, a dotted-quad domain without brackets and a single-label domain (README.support-matrix, format oracle)'],
                'laravel' => ['diverges', 'deliberate: `email` is PHP\'s FILTER_VALIDATE_EMAIL, which refuses a quoted local part with a space, a dotted-quad domain without brackets and a single-label domain (README.support-matrix, format oracle)'],
                'laravel-data' => ['diverges', 'deliberate: `email` is PHP\'s FILTER_VALIDATE_EMAIL, which refuses a quoted local part with a space, a dotted-quad domain without brackets and a single-label domain (README.support-matrix, format oracle)'],
                'yii3' => ['diverges', 'deliberate: `email` is PHP\'s FILTER_VALIDATE_EMAIL, which refuses a quoted local part with a space, a dotted-quad domain without brackets and a single-label domain (README.support-matrix, format oracle)'],
                'yii3 with recipe' => ['diverges', 'as runtime: deliberate: `email` is PHP\'s FILTER_VALIDATE_EMAIL, which refuses a quoted local part with a space, a dotted-quad domain without brackets and a single-label domain (README.support-matrix, format oracle)'],
            ],
            'a quoted string containing only a space in the local part is valid' => [
                'runtime' => ['diverges', 'deliberate: `email` is PHP\'s FILTER_VALIDATE_EMAIL, which refuses a quoted local part with a space, a dotted-quad domain without brackets and a single-label domain (README.support-matrix, format oracle)'],
                'symfony' => ['diverges', 'deliberate: `email` is PHP\'s FILTER_VALIDATE_EMAIL, which refuses a quoted local part with a space, a dotted-quad domain without brackets and a single-label domain (README.support-matrix, format oracle)'],
                'symfony with recipe' => ['diverges', 'as runtime: deliberate: `email` is PHP\'s FILTER_VALIDATE_EMAIL, which refuses a quoted local part with a space, a dotted-quad domain without brackets and a single-label domain (README.support-matrix, format oracle)'],
                'laravel' => ['diverges', 'deliberate: `email` is PHP\'s FILTER_VALIDATE_EMAIL, which refuses a quoted local part with a space, a dotted-quad domain without brackets and a single-label domain (README.support-matrix, format oracle)'],
                'laravel-data' => ['diverges', 'deliberate: `email` is PHP\'s FILTER_VALIDATE_EMAIL, which refuses a quoted local part with a space, a dotted-quad domain without brackets and a single-label domain (README.support-matrix, format oracle)'],
                'yii3' => ['diverges', 'deliberate: `email` is PHP\'s FILTER_VALIDATE_EMAIL, which refuses a quoted local part with a space, a dotted-quad domain without brackets and a single-label domain (README.support-matrix, format oracle)'],
                'yii3 with recipe' => ['diverges', 'as runtime: deliberate: `email` is PHP\'s FILTER_VALIDATE_EMAIL, which refuses a quoted local part with a space, a dotted-quad domain without brackets and a single-label domain (README.support-matrix, format oracle)'],
            ],
            'a single-label domain is valid' => [
                'runtime' => ['diverges', 'deliberate: `email` is PHP\'s FILTER_VALIDATE_EMAIL, which refuses a quoted local part with a space, a dotted-quad domain without brackets and a single-label domain (README.support-matrix, format oracle)'],
                'symfony' => ['diverges', 'deliberate: `email` is PHP\'s FILTER_VALIDATE_EMAIL, which refuses a quoted local part with a space, a dotted-quad domain without brackets and a single-label domain (README.support-matrix, format oracle)'],
                'symfony with recipe' => ['diverges', 'as runtime: deliberate: `email` is PHP\'s FILTER_VALIDATE_EMAIL, which refuses a quoted local part with a space, a dotted-quad domain without brackets and a single-label domain (README.support-matrix, format oracle)'],
                'laravel' => ['diverges', 'deliberate: `email` is PHP\'s FILTER_VALIDATE_EMAIL, which refuses a quoted local part with a space, a dotted-quad domain without brackets and a single-label domain (README.support-matrix, format oracle)'],
                'laravel-data' => ['diverges', 'deliberate: `email` is PHP\'s FILTER_VALIDATE_EMAIL, which refuses a quoted local part with a space, a dotted-quad domain without brackets and a single-label domain (README.support-matrix, format oracle)'],
                'yii3' => ['diverges', 'deliberate: `email` is PHP\'s FILTER_VALIDATE_EMAIL, which refuses a quoted local part with a space, a dotted-quad domain without brackets and a single-label domain (README.support-matrix, format oracle)'],
                'yii3 with recipe' => ['diverges', 'as runtime: deliberate: `email` is PHP\'s FILTER_VALIDATE_EMAIL, which refuses a quoted local part with a space, a dotted-quad domain without brackets and a single-label domain (README.support-matrix, format oracle)'],
            ],
        ],
    ],
    'optional/format/hostname.json' => [
        'validation of A-label (punycode) host names' => [
            'invalid Punycode' => [
                'runtime' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'symfony' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'symfony with recipe' => ['diverges', 'as runtime: accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'laravel' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'laravel-data' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'yii3' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'yii3 with recipe' => ['diverges', 'as runtime: accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
            ],
            'contains illegal char U+302E Hangul single dot tone mark' => [
                'runtime' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'symfony' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'symfony with recipe' => ['diverges', 'as runtime: accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'laravel' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'laravel-data' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'yii3' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'yii3 with recipe' => ['diverges', 'as runtime: accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
            ],
            'Begins with a Spacing Combining Mark' => [
                'runtime' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'symfony' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'symfony with recipe' => ['diverges', 'as runtime: accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'laravel' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'laravel-data' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'yii3' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'yii3 with recipe' => ['diverges', 'as runtime: accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
            ],
            'Begins with a Nonspacing Mark' => [
                'runtime' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'symfony' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'symfony with recipe' => ['diverges', 'as runtime: accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'laravel' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'laravel-data' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'yii3' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'yii3 with recipe' => ['diverges', 'as runtime: accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
            ],
            'Begins with an Enclosing Mark' => [
                'runtime' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'symfony' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'symfony with recipe' => ['diverges', 'as runtime: accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'laravel' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'laravel-data' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'yii3' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'yii3 with recipe' => ['diverges', 'as runtime: accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
            ],
            'Exceptions that are DISALLOWED, right-to-left chars' => [
                'runtime' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'symfony' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'symfony with recipe' => ['diverges', 'as runtime: accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'laravel' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'laravel-data' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'yii3' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'yii3 with recipe' => ['diverges', 'as runtime: accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
            ],
            'Exceptions that are DISALLOWED, left-to-right chars' => [
                'runtime' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'symfony' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'symfony with recipe' => ['diverges', 'as runtime: accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'laravel' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'laravel-data' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'yii3' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'yii3 with recipe' => ['diverges', 'as runtime: accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
            ],
            'MIDDLE DOT with no preceding \'l\'' => [
                'runtime' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'symfony' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'symfony with recipe' => ['diverges', 'as runtime: accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'laravel' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'laravel-data' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'yii3' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'yii3 with recipe' => ['diverges', 'as runtime: accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
            ],
            'MIDDLE DOT with nothing preceding' => [
                'runtime' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'symfony' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'symfony with recipe' => ['diverges', 'as runtime: accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'laravel' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'laravel-data' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'yii3' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'yii3 with recipe' => ['diverges', 'as runtime: accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
            ],
            'MIDDLE DOT with no following \'l\'' => [
                'runtime' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'symfony' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'symfony with recipe' => ['diverges', 'as runtime: accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'laravel' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'laravel-data' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'yii3' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'yii3 with recipe' => ['diverges', 'as runtime: accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
            ],
            'MIDDLE DOT with nothing following' => [
                'runtime' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'symfony' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'symfony with recipe' => ['diverges', 'as runtime: accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'laravel' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'laravel-data' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'yii3' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'yii3 with recipe' => ['diverges', 'as runtime: accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
            ],
            'Greek KERAIA not followed by Greek' => [
                'runtime' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'symfony' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'symfony with recipe' => ['diverges', 'as runtime: accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'laravel' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'laravel-data' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'yii3' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'yii3 with recipe' => ['diverges', 'as runtime: accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
            ],
            'Greek KERAIA not followed by anything' => [
                'runtime' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'symfony' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'symfony with recipe' => ['diverges', 'as runtime: accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'laravel' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'laravel-data' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'yii3' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'yii3 with recipe' => ['diverges', 'as runtime: accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
            ],
            'Hebrew GERESH not preceded by Hebrew' => [
                'runtime' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'symfony' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'symfony with recipe' => ['diverges', 'as runtime: accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'laravel' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'laravel-data' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'yii3' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'yii3 with recipe' => ['diverges', 'as runtime: accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
            ],
            'Hebrew GERESH not preceded by anything' => [
                'runtime' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'symfony' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'symfony with recipe' => ['diverges', 'as runtime: accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'laravel' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'laravel-data' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'yii3' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'yii3 with recipe' => ['diverges', 'as runtime: accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
            ],
            'Hebrew GERSHAYIM not preceded by Hebrew' => [
                'runtime' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'symfony' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'symfony with recipe' => ['diverges', 'as runtime: accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'laravel' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'laravel-data' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'yii3' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'yii3 with recipe' => ['diverges', 'as runtime: accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
            ],
            'Hebrew GERSHAYIM not preceded by anything' => [
                'runtime' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'symfony' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'symfony with recipe' => ['diverges', 'as runtime: accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'laravel' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'laravel-data' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'yii3' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'yii3 with recipe' => ['diverges', 'as runtime: accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
            ],
            'KATAKANA MIDDLE DOT with no Hiragana, Katakana, or Han' => [
                'runtime' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'symfony' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'symfony with recipe' => ['diverges', 'as runtime: accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'laravel' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'laravel-data' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'yii3' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'yii3 with recipe' => ['diverges', 'as runtime: accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
            ],
            'KATAKANA MIDDLE DOT with no other characters' => [
                'runtime' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'symfony' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'symfony with recipe' => ['diverges', 'as runtime: accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'laravel' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'laravel-data' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'yii3' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'yii3 with recipe' => ['diverges', 'as runtime: accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
            ],
            'Arabic-Indic digits mixed with Extended Arabic-Indic digits' => [
                'runtime' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'symfony' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'symfony with recipe' => ['diverges', 'as runtime: accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'laravel' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'laravel-data' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'yii3' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'yii3 with recipe' => ['diverges', 'as runtime: accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
            ],
            'ZERO WIDTH JOINER not preceded by Virama' => [
                'runtime' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'symfony' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'symfony with recipe' => ['diverges', 'as runtime: accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'laravel' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'laravel-data' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'yii3' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'yii3 with recipe' => ['diverges', 'as runtime: accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
            ],
            'ZERO WIDTH JOINER not preceded by anything' => [
                'runtime' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'symfony' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'symfony with recipe' => ['diverges', 'as runtime: accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'laravel' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'laravel-data' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'yii3' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'yii3 with recipe' => ['diverges', 'as runtime: accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
            ],
            'contains "--" in the 3rd and 4th position' => [
                'runtime' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'symfony' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'symfony with recipe' => ['diverges', 'as runtime: accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'laravel' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'laravel-data' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'yii3' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'yii3 with recipe' => ['diverges', 'as runtime: accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
            ],
        ],
    ],
    'optional/format/iri.json' => [
        'validation of IRIs' => [
            'square brackets are not allowed in a path segment' => [
                'runtime' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'symfony' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'symfony with recipe' => ['diverges', 'as runtime: accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'laravel' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'laravel-data' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'yii3' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'yii3 with recipe' => ['diverges', 'as runtime: accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
            ],
        ],
    ],
    'optional/format/uri-reference.json' => [
        'validation of URI References' => [
            'square brackets outside an authority' => [
                'runtime' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'symfony' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'symfony with recipe' => ['diverges', 'as runtime: accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'laravel' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'laravel-data' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'yii3' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'yii3 with recipe' => ['diverges', 'as runtime: accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
            ],
        ],
    ],
    'optional/format/uri.json' => [
        'validation of URIs' => [
            'invalid {} characters' => [
                'runtime' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'symfony' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'symfony with recipe' => ['diverges', 'as runtime: accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'laravel' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'laravel-data' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'yii3' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'yii3 with recipe' => ['diverges', 'as runtime: accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
            ],
            'invalid ^ character' => [
                'runtime' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'symfony' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'symfony with recipe' => ['diverges', 'as runtime: accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'laravel' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'laravel-data' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'yii3' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'yii3 with recipe' => ['diverges', 'as runtime: accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
            ],
            'invalid ` character' => [
                'runtime' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'symfony' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'symfony with recipe' => ['diverges', 'as runtime: accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'laravel' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'laravel-data' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'yii3' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'yii3 with recipe' => ['diverges', 'as runtime: accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
            ],
            'invalid | character' => [
                'runtime' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'symfony' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'symfony with recipe' => ['diverges', 'as runtime: accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'laravel' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'laravel-data' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'yii3' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'yii3 with recipe' => ['diverges', 'as runtime: accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
            ],
            'square brackets are not allowed in a path segment' => [
                'runtime' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'symfony' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'symfony with recipe' => ['diverges', 'as runtime: accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'laravel' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'laravel-data' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'yii3' => ['diverges', 'accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
                'yii3 with recipe' => ['diverges', 'as runtime: accepts data the suite rejects: lenient like browsers/PHP (owner decision 5.4.0)'],
            ],
        ],
    ],
];
