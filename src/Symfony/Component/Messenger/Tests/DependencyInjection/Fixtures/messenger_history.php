<?php

$container->loadFromExtension('messenger', [
    'history' => true,
    'transports' => [
        'orders' => 'in-memory:///',
    ],
]);
