<?php

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

use Symfony\Component\DependencyInjection\Tests\Fixtures\Bar;
use Symfony\Component\DependencyInjection\Tests\Fixtures\BarInterface;

return [
    'services' => [
        '_defaults' => [
            'public' => true,
        ],
        Bar::class => null,
        BarInterface::class => service(Bar::class),
        'expression_factory' => [
            'class' => Bar::class,
            'factory' => expr('service("bar_factory").getDefaultBar()'),
        ],
        'stack' => [
            'public' => true,
            'stack' => [
                ['class' => \stdClass::class, 'arguments' => [service('.inner')]],
                service(Bar::class),
            ],
        ],
    ],
];
