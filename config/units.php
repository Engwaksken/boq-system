<?php

/*
|--------------------------------------------------------------------------
| Units and conversions
|--------------------------------------------------------------------------
|
| Prices are only compared on a like-for-like basis: each unit belongs to a
| family with a base unit and a factor to it (e.g. 1 t = 1000 kg). Units not
| listed here, or in different families, are never ranked against each other.
| Keys are lower case; spaces, dots and a trailing "s" are ignored on lookup.
|
| A bag or pack whose specification states a mass ("50kg") is converted using
| that mass, and the assumption is shown to the user.
|
*/

return [
    'families' => [
        'mass' => ['base' => 'kg', 'units' => [
            'kg' => 1, 'kilogram' => 1, 'kgs' => 1, 'g' => 0.001, 'gram' => 0.001,
            't' => 1000, 'tonne' => 1000, 'ton' => 1000, 'mt' => 1000,
        ]],
        'length' => ['base' => 'm', 'units' => [
            'm' => 1, 'metre' => 1, 'meter' => 1, 'lm' => 1, 'rm' => 1, 'mm' => 0.001, 'cm' => 0.01,
            'km' => 1000, 'ft' => 0.3048, 'foot' => 0.3048, 'feet' => 0.3048,
        ]],
        'area' => ['base' => 'm2', 'units' => [
            'm2' => 1, 'sqm' => 1, 'sq m' => 1, 'square metre' => 1, 'm²' => 1, 'ft2' => 0.092903, 'sqft' => 0.092903,
        ]],
        'volume' => ['base' => 'm3', 'units' => [
            'm3' => 1, 'cum' => 1, 'cu m' => 1, 'cubic metre' => 1, 'm³' => 1, 'l' => 0.001, 'litre' => 0.001, 'liter' => 0.001, 'ltr' => 0.001,
        ]],
        'count' => ['base' => 'each', 'units' => [
            'each' => 1, 'ea' => 1, 'nr' => 1, 'no' => 1, 'pc' => 1, 'pcs' => 1, 'piece' => 1, 'item' => 1, 'unit' => 1,
        ]],
    ],

    // Packaged units that take their size from the specification (e.g. "50kg bag").
    'packaged' => ['bag', 'pack', 'packet', 'sack', 'carton', 'tin', 'drum', 'bucket'],
];
