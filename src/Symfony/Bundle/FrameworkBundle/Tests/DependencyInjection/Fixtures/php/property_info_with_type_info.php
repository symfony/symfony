<?php

$container->loadFromExtension('framework', [
    'property_info' => [
        'enabled' => true,
        'with_constructor_extractor' => false,
    ],
    'type_info' => [
        'enabled' => true,
        'aliases' => [
            'CustomAlias' => 'int',
        ],
    ],
]);
