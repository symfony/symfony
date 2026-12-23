<?php

use Symfony\Bundle\FrameworkBundle\Tests\DependencyInjection\FrameworkExtensionTestCase;

$container->loadFromExtension('framework', [
    'annotations' => false,
    'http_method_override' => false,
    'handle_all_throwables' => true,
    'php_errors' => ['log' => true],
    'cache' => [
        'pools' => [
            'cache.my-pool' => [
                'adapter' => 'cache.adapter.array',
                'default_lifetime' => 30,
            ],
        ],
    ],
    'rate_limiter' => [
        'my-limiter' => [
            'policy' => 'sliding_window',
            'limit' => 30,
            'interval' => '1 minute',
            'lock_factory' => null,
        ],
    ],
    'html_sanitizer' => [
        'sanitizers' => [
            'my-sanitizer' => [
                'allow_safe_elements' => true,
            ],
        ],
    ],
    'workflows' => [
        'my-workflow' => [
            'type' => 'workflow',
            'supports' => [FrameworkExtensionTestCase::class],
            'places' => ['draft', 'in-review'],
            'transitions' => [
                'to-review' => [
                    'from' => 'draft',
                    'to' => 'in-review',
                ],
            ],
        ],
    ],
]);
