<?php

declare(strict_types=1);

// Spellings that do not answer as the inline one YET: corpus => group => spelling => payload => mode
// => 'inline answer -> this spelling's answer'. Re-record with SPELLING_RECORD=1; see SpellingEquivalenceTest.

return [
    'compositions' => [
        '{"oneOf":[{"allOf":[{"$ref":"#/components/schemas/One"},{"type":"object","properties":{"b":{"type":"integer"}}}]},{"allOf":[{"properties":{"a":{"minimum":0}}},{"$ref":"#/components/schemas/Two"},{"$ref":"#/components/schemas/One"}]}]}' => [
            'component' => [
                '{"x":1}' => [
                    'symfony' => 'accepts -> refuses',
                ],
                '{"a":1,"x":1}' => [
                    'symfony' => 'accepts -> refuses',
                ],
                '{"a":1,"x":1,"y":1}' => [
                    'symfony' => 'accepts -> refuses',
                ],
                '{"a":1,"b":1,"x":1,"y":1}' => [
                    'symfony' => 'accepts -> refuses',
                ],
            ],
            'item' => [
                '{"x":1}' => [
                    'symfony' => 'accepts -> refuses',
                ],
                '{"a":1,"x":1}' => [
                    'symfony' => 'accepts -> refuses',
                ],
                '{"a":1,"x":1,"y":1}' => [
                    'symfony' => 'accepts -> refuses',
                ],
                '{"a":1,"b":1,"x":1,"y":1}' => [
                    'symfony' => 'accepts -> refuses',
                ],
            ],
            'component item' => [
                '{"x":1}' => [
                    'symfony' => 'accepts -> refuses',
                ],
                '{"a":1,"x":1}' => [
                    'symfony' => 'accepts -> refuses',
                ],
                '{"a":1,"x":1,"y":1}' => [
                    'symfony' => 'accepts -> refuses',
                ],
                '{"a":1,"b":1,"x":1,"y":1}' => [
                    'symfony' => 'accepts -> refuses',
                ],
            ],
            'nested component' => [
                '{"x":1}' => [
                    'symfony' => 'accepts -> refuses',
                ],
                '{"a":1,"x":1}' => [
                    'symfony' => 'accepts -> refuses',
                ],
                '{"a":1,"x":1,"y":1}' => [
                    'symfony' => 'accepts -> refuses',
                ],
                '{"a":1,"b":1,"x":1,"y":1}' => [
                    'symfony' => 'accepts -> refuses',
                ],
            ],
            'external' => [
                '{"x":1}' => [
                    'symfony' => 'accepts -> refuses',
                ],
                '{"a":1,"x":1}' => [
                    'symfony' => 'accepts -> refuses',
                ],
                '{"a":1,"x":1,"y":1}' => [
                    'symfony' => 'accepts -> refuses',
                ],
                '{"a":1,"b":1,"x":1,"y":1}' => [
                    'symfony' => 'accepts -> refuses',
                ],
            ],
        ],
        '{"oneOf":[{"allOf":[{"$ref":"#/components/schemas/One"},{"properties":{"a":{"minimum":0}}}]},{"allOf":[{"required":["y"],"properties":{"y":true}},{"type":"object","properties":{"b":{"type":"integer"}}},{"$ref":"#/components/schemas/One"}]}],"unevaluatedProperties":false}' => [
            'component' => [
                '{"x":1}' => [
                    'symfony' => 'accepts -> refuses',
                ],
                '{"x":"s"}' => [
                    'symfony' => 'accepts -> refuses',
                ],
                '{"a":1,"x":1}' => [
                    'symfony' => 'accepts -> refuses',
                ],
                '{"y":1}' => [
                    'symfony' => 'accepts -> refuses',
                ],
                '{"a":1,"y":1}' => [
                    'symfony' => 'accepts -> refuses',
                ],
                '{"b":1}' => [
                    'symfony' => 'accepts -> refuses',
                ],
                '{"b":"s"}' => [
                    'symfony' => 'accepts -> refuses',
                ],
                '{"a":1,"b":1,"y":1}' => [
                    'symfony' => 'accepts -> refuses',
                ],
                '{"a":1,"x":1,"y":1}' => [
                    'symfony' => 'accepts -> refuses',
                ],
                '{"a":1,"b":1,"x":1,"y":1}' => [
                    'symfony' => 'accepts -> refuses',
                ],
                '{"z":1}' => [
                    'symfony' => 'accepts -> refuses',
                ],
                '{"a":1,"z":1}' => [
                    'symfony' => 'accepts -> refuses',
                ],
            ],
            'item' => [
                '{"x":1}' => [
                    'symfony' => 'accepts -> refuses',
                ],
                '{"x":"s"}' => [
                    'symfony' => 'accepts -> refuses',
                ],
                '{"a":1,"x":1}' => [
                    'symfony' => 'accepts -> refuses',
                ],
                '{"y":1}' => [
                    'symfony' => 'accepts -> refuses',
                ],
                '{"a":1,"y":1}' => [
                    'symfony' => 'accepts -> refuses',
                ],
                '{"b":1}' => [
                    'symfony' => 'accepts -> refuses',
                ],
                '{"b":"s"}' => [
                    'symfony' => 'accepts -> refuses',
                ],
                '{"a":1,"b":1,"y":1}' => [
                    'symfony' => 'accepts -> refuses',
                ],
                '{"a":1,"x":1,"y":1}' => [
                    'symfony' => 'accepts -> refuses',
                ],
                '{"a":1,"b":1,"x":1,"y":1}' => [
                    'symfony' => 'accepts -> refuses',
                ],
                '{"z":1}' => [
                    'symfony' => 'accepts -> refuses',
                ],
                '{"a":1,"z":1}' => [
                    'symfony' => 'accepts -> refuses',
                ],
            ],
            'component item' => [
                '{"x":1}' => [
                    'symfony' => 'accepts -> refuses',
                ],
                '{"x":"s"}' => [
                    'symfony' => 'accepts -> refuses',
                ],
                '{"a":1,"x":1}' => [
                    'symfony' => 'accepts -> refuses',
                ],
                '{"y":1}' => [
                    'symfony' => 'accepts -> refuses',
                ],
                '{"a":1,"y":1}' => [
                    'symfony' => 'accepts -> refuses',
                ],
                '{"b":1}' => [
                    'symfony' => 'accepts -> refuses',
                ],
                '{"b":"s"}' => [
                    'symfony' => 'accepts -> refuses',
                ],
                '{"a":1,"b":1,"y":1}' => [
                    'symfony' => 'accepts -> refuses',
                ],
                '{"a":1,"x":1,"y":1}' => [
                    'symfony' => 'accepts -> refuses',
                ],
                '{"a":1,"b":1,"x":1,"y":1}' => [
                    'symfony' => 'accepts -> refuses',
                ],
                '{"z":1}' => [
                    'symfony' => 'accepts -> refuses',
                ],
                '{"a":1,"z":1}' => [
                    'symfony' => 'accepts -> refuses',
                ],
            ],
            'nested component' => [
                '{"x":1}' => [
                    'symfony' => 'accepts -> refuses',
                ],
                '{"x":"s"}' => [
                    'symfony' => 'accepts -> refuses',
                ],
                '{"a":1,"x":1}' => [
                    'symfony' => 'accepts -> refuses',
                ],
                '{"y":1}' => [
                    'symfony' => 'accepts -> refuses',
                ],
                '{"a":1,"y":1}' => [
                    'symfony' => 'accepts -> refuses',
                ],
                '{"b":1}' => [
                    'symfony' => 'accepts -> refuses',
                ],
                '{"b":"s"}' => [
                    'symfony' => 'accepts -> refuses',
                ],
                '{"a":1,"b":1,"y":1}' => [
                    'symfony' => 'accepts -> refuses',
                ],
                '{"a":1,"x":1,"y":1}' => [
                    'symfony' => 'accepts -> refuses',
                ],
                '{"a":1,"b":1,"x":1,"y":1}' => [
                    'symfony' => 'accepts -> refuses',
                ],
                '{"z":1}' => [
                    'symfony' => 'accepts -> refuses',
                ],
                '{"a":1,"z":1}' => [
                    'symfony' => 'accepts -> refuses',
                ],
            ],
            'external' => [
                '{"x":1}' => [
                    'symfony' => 'accepts -> refuses',
                ],
                '{"x":"s"}' => [
                    'symfony' => 'accepts -> refuses',
                ],
                '{"a":1,"x":1}' => [
                    'symfony' => 'accepts -> refuses',
                ],
                '{"y":1}' => [
                    'symfony' => 'accepts -> refuses',
                ],
                '{"a":1,"y":1}' => [
                    'symfony' => 'accepts -> refuses',
                ],
                '{"b":1}' => [
                    'symfony' => 'accepts -> refuses',
                ],
                '{"b":"s"}' => [
                    'symfony' => 'accepts -> refuses',
                ],
                '{"a":1,"b":1,"y":1}' => [
                    'symfony' => 'accepts -> refuses',
                ],
                '{"a":1,"x":1,"y":1}' => [
                    'symfony' => 'accepts -> refuses',
                ],
                '{"a":1,"b":1,"x":1,"y":1}' => [
                    'symfony' => 'accepts -> refuses',
                ],
                '{"z":1}' => [
                    'symfony' => 'accepts -> refuses',
                ],
                '{"a":1,"z":1}' => [
                    'symfony' => 'accepts -> refuses',
                ],
            ],
        ],
        '{"allOf":[{"oneOf":[{"required":["y"],"properties":{"y":true}},{"$ref":"#/components/schemas/Two"}]},{"properties":{"a":{"minimum":0}}}],"oneOf":[{"allOf":[{"type":"object","properties":{"b":{"type":"integer"}}},{"properties":{"a":{"minimum":0}}},{"$ref":"#/components/schemas/Two"}]},{"anyOf":[{"$ref":"#/components/schemas/Two"},{"properties":{"a":{"minimum":0}}},{"type":"object","properties":{"b":{"type":"integer"}}}]}]}' => [
            'component' => [
                '{"y":1}' => [
                    'symfony' => 'accepts -> refuses',
                    'yii3' => 'accepts -> refuses',
                ],
                '{"a":1,"y":1}' => [
                    'symfony' => 'accepts -> refuses',
                    'yii3' => 'accepts -> refuses',
                ],
                '{"a":1,"b":1,"y":1}' => [
                    'symfony' => 'accepts -> refuses',
                    'yii3' => 'accepts -> refuses',
                ],
            ],
            'component item' => [
                '{"y":1}' => [
                    'symfony' => 'accepts -> refuses',
                ],
                '{"a":1,"y":1}' => [
                    'symfony' => 'accepts -> refuses',
                ],
                '{"a":1,"b":1,"y":1}' => [
                    'symfony' => 'accepts -> refuses',
                ],
            ],
            'nested component' => [
                '{"y":1}' => [
                    'symfony' => 'accepts -> refuses',
                    'yii3' => 'accepts -> refuses',
                ],
                '{"a":1,"y":1}' => [
                    'symfony' => 'accepts -> refuses',
                    'yii3' => 'accepts -> refuses',
                ],
                '{"a":1,"b":1,"y":1}' => [
                    'symfony' => 'accepts -> refuses',
                    'yii3' => 'accepts -> refuses',
                ],
            ],
            'external' => [
                '{"y":1}' => [
                    'symfony' => 'accepts -> refuses',
                    'yii3' => 'accepts -> refuses',
                ],
                '{"a":1,"y":1}' => [
                    'symfony' => 'accepts -> refuses',
                    'yii3' => 'accepts -> refuses',
                ],
                '{"a":1,"b":1,"y":1}' => [
                    'symfony' => 'accepts -> refuses',
                    'yii3' => 'accepts -> refuses',
                ],
            ],
        ],
        '{"oneOf":[{"oneOf":[{"type":"object","properties":{"b":{"type":"integer"}}},{"$ref":"#/components/schemas/Two"},{"$ref":"#/components/schemas/One"}]},{"allOf":[{"$ref":"#/components/schemas/Two"},{"type":"object","properties":{"b":{"type":"integer"}}}]}]}' => [
            'component' => [
                '{"a":"s"}' => [
                    'symfony' => 'refuses -> accepts',
                ],
                '{"x":1}' => [
                    'symfony' => 'refuses -> accepts',
                ],
                '{"a":1,"x":1}' => [
                    'symfony' => 'refuses -> accepts',
                ],
                '{"b":"s"}' => [
                    'symfony' => 'refuses -> accepts',
                ],
                '{"a":1,"x":1,"y":1}' => [
                    'symfony' => 'refuses -> accepts',
                ],
                '{"a":1,"b":1,"x":1,"y":1}' => [
                    'symfony' => 'refuses -> accepts',
                ],
            ],
            'item' => [
                '{"a":"s"}' => [
                    'symfony' => 'refuses -> accepts',
                ],
                '{"x":1}' => [
                    'symfony' => 'refuses -> accepts',
                ],
                '{"a":1,"x":1}' => [
                    'symfony' => 'refuses -> accepts',
                ],
                '{"b":"s"}' => [
                    'symfony' => 'refuses -> accepts',
                ],
                '{"a":1,"x":1,"y":1}' => [
                    'symfony' => 'refuses -> accepts',
                ],
                '{"a":1,"b":1,"x":1,"y":1}' => [
                    'symfony' => 'refuses -> accepts',
                ],
            ],
            'component item' => [
                '{"a":"s"}' => [
                    'symfony' => 'refuses -> accepts',
                ],
                '{"x":1}' => [
                    'symfony' => 'refuses -> accepts',
                ],
                '{"a":1,"x":1}' => [
                    'symfony' => 'refuses -> accepts',
                ],
                '{"b":"s"}' => [
                    'symfony' => 'refuses -> accepts',
                ],
                '{"a":1,"x":1,"y":1}' => [
                    'symfony' => 'refuses -> accepts',
                ],
                '{"a":1,"b":1,"x":1,"y":1}' => [
                    'symfony' => 'refuses -> accepts',
                ],
            ],
            'nested component' => [
                '{"a":"s"}' => [
                    'symfony' => 'refuses -> accepts',
                ],
                '{"x":1}' => [
                    'symfony' => 'refuses -> accepts',
                ],
                '{"a":1,"x":1}' => [
                    'symfony' => 'refuses -> accepts',
                ],
                '{"b":"s"}' => [
                    'symfony' => 'refuses -> accepts',
                ],
                '{"a":1,"x":1,"y":1}' => [
                    'symfony' => 'refuses -> accepts',
                ],
                '{"a":1,"b":1,"x":1,"y":1}' => [
                    'symfony' => 'refuses -> accepts',
                ],
            ],
            'external' => [
                '{"a":"s"}' => [
                    'symfony' => 'refuses -> accepts',
                ],
                '{"x":1}' => [
                    'symfony' => 'refuses -> accepts',
                ],
                '{"a":1,"x":1}' => [
                    'symfony' => 'refuses -> accepts',
                ],
                '{"b":"s"}' => [
                    'symfony' => 'refuses -> accepts',
                ],
                '{"a":1,"x":1,"y":1}' => [
                    'symfony' => 'refuses -> accepts',
                ],
                '{"a":1,"b":1,"x":1,"y":1}' => [
                    'symfony' => 'refuses -> accepts',
                ],
            ],
        ],
        '{"oneOf":[{"allOf":[{"type":"object","properties":{"b":{"type":"integer"}}},{"required":["y"],"properties":{"y":true}},{"$ref":"#/components/schemas/Two"}]},{"allOf":[{"properties":{"a":{"minimum":0}}},{"$ref":"#/components/schemas/Two"}]}]}' => [
            'component' => [
                '{"x":1}' => [
                    'symfony' => 'refuses -> accepts',
                ],
                '{"a":1,"x":1}' => [
                    'symfony' => 'refuses -> accepts',
                ],
            ],
            'item' => [
                '{"x":1}' => [
                    'symfony' => 'refuses -> accepts',
                ],
                '{"a":1,"x":1}' => [
                    'symfony' => 'refuses -> accepts',
                ],
            ],
            'component item' => [
                '{"x":1}' => [
                    'symfony' => 'refuses -> accepts',
                ],
                '{"a":1,"x":1}' => [
                    'symfony' => 'refuses -> accepts',
                ],
            ],
            'nested component' => [
                '{"x":1}' => [
                    'symfony' => 'refuses -> accepts',
                ],
                '{"a":1,"x":1}' => [
                    'symfony' => 'refuses -> accepts',
                ],
            ],
            'external' => [
                '{"x":1}' => [
                    'symfony' => 'refuses -> accepts',
                ],
                '{"a":1,"x":1}' => [
                    'symfony' => 'refuses -> accepts',
                ],
            ],
        ],
    ],
    'minProperties.json' => [
        'minProperties validation' => [
            'component' => [
                'longer is valid' => [
                    'symfony' => 'accepts -> refuses',
                    'yii3' => 'accepts -> refuses',
                ],
                'exact length is valid' => [
                    'symfony' => 'accepts -> refuses',
                    'yii3' => 'accepts -> refuses',
                ],
            ],
            'component item' => [
                'longer is valid' => [
                    'symfony' => 'accepts -> refuses',
                    'yii3' => 'accepts -> refuses',
                ],
                'exact length is valid' => [
                    'symfony' => 'accepts -> refuses',
                    'yii3' => 'accepts -> refuses',
                ],
            ],
            'nested component' => [
                'longer is valid' => [
                    'symfony' => 'accepts -> refuses',
                    'yii3' => 'accepts -> refuses',
                ],
                'exact length is valid' => [
                    'symfony' => 'accepts -> refuses',
                    'yii3' => 'accepts -> refuses',
                ],
            ],
            'external' => [
                'longer is valid' => [
                    'symfony' => 'accepts -> refuses',
                    'yii3' => 'accepts -> refuses',
                ],
                'exact length is valid' => [
                    'symfony' => 'accepts -> refuses',
                    'yii3' => 'accepts -> refuses',
                ],
            ],
        ],
        'minProperties validation with a decimal' => [
            'component' => [
                'longer is valid' => [
                    'symfony' => 'accepts -> refuses',
                    'yii3' => 'accepts -> refuses',
                ],
            ],
            'component item' => [
                'longer is valid' => [
                    'symfony' => 'accepts -> refuses',
                    'yii3' => 'accepts -> refuses',
                ],
            ],
            'nested component' => [
                'longer is valid' => [
                    'symfony' => 'accepts -> refuses',
                    'yii3' => 'accepts -> refuses',
                ],
            ],
            'external' => [
                'longer is valid' => [
                    'symfony' => 'accepts -> refuses',
                    'yii3' => 'accepts -> refuses',
                ],
            ],
        ],
    ],
    'oneOf.json' => [
        'oneOf with required' => [
            'component' => [
                'first valid - valid' => [
                    'symfony' => 'accepts -> refuses',
                    'yii3' => 'accepts -> refuses',
                ],
                'second valid - valid' => [
                    'symfony' => 'accepts -> refuses',
                    'yii3' => 'accepts -> refuses',
                ],
            ],
            'component item' => [
                'first valid - valid' => [
                    'symfony' => 'accepts -> refuses',
                    'yii3' => 'accepts -> refuses',
                ],
                'second valid - valid' => [
                    'symfony' => 'accepts -> refuses',
                    'yii3' => 'accepts -> refuses',
                ],
            ],
            'nested component' => [
                'first valid - valid' => [
                    'symfony' => 'accepts -> refuses',
                    'yii3' => 'accepts -> refuses',
                ],
                'second valid - valid' => [
                    'symfony' => 'accepts -> refuses',
                    'yii3' => 'accepts -> refuses',
                ],
            ],
            'external' => [
                'first valid - valid' => [
                    'symfony' => 'accepts -> refuses',
                    'yii3' => 'accepts -> refuses',
                ],
                'second valid - valid' => [
                    'symfony' => 'accepts -> refuses',
                    'yii3' => 'accepts -> refuses',
                ],
            ],
        ],
    ],
    'required.json' => [
        'required with escaped characters' => [
            'component' => [
                'object with some properties missing is invalid' => [
                    'symfony' => 'refuses -> accepts',
                ],
            ],
            'component item' => [
                'object with some properties missing is invalid' => [
                    'symfony' => 'refuses -> accepts',
                    'yii3' => 'refuses -> accepts',
                ],
            ],
            'nested component' => [
                'object with some properties missing is invalid' => [
                    'symfony' => 'refuses -> accepts',
                ],
            ],
            'external' => [
                'object with some properties missing is invalid' => [
                    'symfony' => 'refuses -> accepts',
                ],
            ],
        ],
        'required properties whose names are Javascript object property names' => [
            'component' => [
                'ignores arrays' => [
                    'symfony' => 'refuses -> accepts',
                ],
                'none of the properties mentioned' => [
                    'symfony' => 'refuses -> accepts',
                ],
                '__proto__ present' => [
                    'symfony' => 'refuses -> accepts',
                ],
                'toString present' => [
                    'symfony' => 'refuses -> accepts',
                ],
                'constructor present' => [
                    'symfony' => 'refuses -> accepts',
                ],
            ],
            'component item' => [
                'ignores arrays' => [
                    'symfony' => 'refuses -> accepts',
                    'yii3' => 'refuses -> accepts',
                ],
                'none of the properties mentioned' => [
                    'symfony' => 'refuses -> accepts',
                    'yii3' => 'refuses -> accepts',
                ],
                '__proto__ present' => [
                    'symfony' => 'refuses -> accepts',
                    'yii3' => 'refuses -> accepts',
                ],
                'toString present' => [
                    'symfony' => 'refuses -> accepts',
                    'yii3' => 'refuses -> accepts',
                ],
                'constructor present' => [
                    'symfony' => 'refuses -> accepts',
                    'yii3' => 'refuses -> accepts',
                ],
            ],
            'nested component' => [
                'ignores arrays' => [
                    'symfony' => 'refuses -> accepts',
                ],
                'none of the properties mentioned' => [
                    'symfony' => 'refuses -> accepts',
                ],
                '__proto__ present' => [
                    'symfony' => 'refuses -> accepts',
                ],
                'toString present' => [
                    'symfony' => 'refuses -> accepts',
                ],
                'constructor present' => [
                    'symfony' => 'refuses -> accepts',
                ],
            ],
            'external' => [
                'ignores arrays' => [
                    'symfony' => 'refuses -> accepts',
                ],
                'none of the properties mentioned' => [
                    'symfony' => 'refuses -> accepts',
                ],
                '__proto__ present' => [
                    'symfony' => 'refuses -> accepts',
                ],
                'toString present' => [
                    'symfony' => 'refuses -> accepts',
                ],
                'constructor present' => [
                    'symfony' => 'refuses -> accepts',
                ],
            ],
        ],
    ],
    'type.json' => [
        'integer type matches integers' => [
            'item' => [
                'a float with zero fractional part is an integer' => [
                    'symfony' => 'refuses -> accepts',
                ],
            ],
            'component item' => [
                'a float with zero fractional part is an integer' => [
                    'symfony' => 'refuses -> accepts',
                ],
            ],
        ],
    ],
];
