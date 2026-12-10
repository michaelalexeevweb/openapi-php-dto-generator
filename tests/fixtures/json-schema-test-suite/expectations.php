<?php

declare(strict_types=1);

/*
 * What does NOT agree with the JSON-Schema-Test-Suite yet, per file › group › test › mode:
 * [status, reason]. Status is one of diverges, crashes, generation-fails, skipped,
 * not-representable; the test key "*" covers the whole group. Read by
 * tests/Parity/JsonSchemaTestSuiteTest.php — burn it down, and re-record with JSTS_RECORD=1.
 */

return [
    'additionalProperties.json' => [
        'additionalProperties does not look in applicators' => [
            'properties defined in allOf are not examined' => [
                'symfony' => ['diverges', 'documented: a closed object is not enforceable once hydrated (README.support-matrix, closed DTO-shaped schema)'],
                'yii3' => ['diverges', 'documented: a closed object is not enforceable once hydrated (README.support-matrix, closed DTO-shaped schema)'],
            ],
        ],
    ],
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
        'tests for implementation dynamic anchor and reference link' => [
            'incorrect extended schema' => [
                'symfony' => ['diverges', 'accepts data the suite rejects (untriaged)'],
            ],
        ],
        '$ref and $dynamicAnchor are independent of order - $defs first' => [
            'incorrect extended schema' => [
                'symfony' => ['diverges', 'accepts data the suite rejects (untriaged)'],
            ],
        ],
        '$ref and $dynamicAnchor are independent of order - $ref first' => [
            'incorrect extended schema' => [
                'symfony' => ['diverges', 'accepts data the suite rejects (untriaged)'],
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
        'type: array, object or null' => [
            'null is valid' => [
                'symfony' => ['diverges', 'generator: a type list of array/object (and null) is not enforced in this mode'],
                'symfony with recipe' => ['diverges', 'the framework, after the recipe: generator: a type list of array/object (and null) is not enforced in this mode'],
            ],
        ],
    ],
    'unevaluatedProperties.json' => [
        'unevaluatedProperties with nested properties' => [
            'with additional properties' => [
                'symfony' => ['diverges', 'documented: a closed object is not enforceable once hydrated (README.support-matrix, closed DTO-shaped schema)'],
                'yii3' => ['diverges', 'documented: a closed object is not enforceable once hydrated (README.support-matrix, closed DTO-shaped schema)'],
            ],
        ],
        'unevaluatedProperties with nested patternProperties' => [
            'with additional properties' => [
                'symfony' => ['diverges', 'documented: a closed object is not enforceable once hydrated (README.support-matrix, closed DTO-shaped schema)'],
                'yii3' => ['diverges', 'documented: a closed object is not enforceable once hydrated (README.support-matrix, closed DTO-shaped schema)'],
            ],
        ],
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
        'nested unevaluatedProperties, outer true, inner false, properties inside' => [
            'with nested unevaluated properties' => [
                'symfony' => ['diverges', 'documented: a closed object is not enforceable once hydrated (README.support-matrix, closed DTO-shaped schema)'],
                'yii3' => ['diverges', 'documented: a closed object is not enforceable once hydrated (README.support-matrix, closed DTO-shaped schema)'],
            ],
        ],
        'cousin unevaluatedProperties, true and false, false with properties' => [
            'with nested unevaluated properties' => [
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
];
