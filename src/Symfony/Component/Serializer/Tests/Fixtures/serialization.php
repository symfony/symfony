<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\Serializer\Tests\Fixtures\Attributes\AbstractDummy;
use Symfony\Component\Serializer\Tests\Fixtures\Attributes\AbstractDummyFirstChild;
use Symfony\Component\Serializer\Tests\Fixtures\Attributes\AbstractDummySecondChild;
use Symfony\Component\Serializer\Tests\Fixtures\Attributes\ContextDummy;
use Symfony\Component\Serializer\Tests\Fixtures\Attributes\ContextDummyParent;
use Symfony\Component\Serializer\Tests\Fixtures\Attributes\GroupDummy;
use Symfony\Component\Serializer\Tests\Fixtures\Attributes\IgnoreDummy;
use Symfony\Component\Serializer\Tests\Fixtures\Attributes\MaxDepthDummy;
use Symfony\Component\Serializer\Tests\Fixtures\Attributes\SerializedNameDummy;
use Symfony\Component\Serializer\Tests\Fixtures\Attributes\SerializedPathDummy;
use Symfony\Component\Serializer\Tests\Fixtures\Attributes\SerializedPathInConstructorDummy;
use Symfony\Component\Serializer\Tests\Fixtures\SerializerMappingGroups;

return [
    GroupDummy::class => [
        'attributes' => [
            'foo' => [
                'groups' => SerializerMappingGroups::READ,
            ],
            'bar' => [
                'groups' => [SerializerMappingGroups::GROUP2],
            ],
        ],
    ],
    MaxDepthDummy::class => [
        'attributes' => [
            'foo' => [
                'max_depth' => 2,
            ],
            'bar' => [
                'max_depth' => 3,
            ],
        ],
    ],
    SerializedNameDummy::class => [
        'attributes' => [
            'foo' => [
                'serialized_name' => 'baz',
            ],
            'bar' => [
                'serialized' => [
                    ['name' => 'qux'],
                ],
            ],
            'duux' => [
                'serialized' => [
                    ['name' => 'duxi'],
                    ['name' => 'duxa', 'groups' => ['a']],
                ],
            ],
        ],
    ],
    SerializedPathDummy::class => [
        'attributes' => [
            'three' => [
                'serialized_path' => '[one][two]',
            ],
            'seven' => [
                'serialized' => [
                    ['path' => '[three][four]'],
                ],
            ],
            'eleven' => [
                'serialized' => [
                    ['path' => '[five][six]'],
                    ['path' => '[six][five]', 'groups' => ['a']],
                ],
            ],
        ],
    ],
    SerializedPathInConstructorDummy::class => [
        'attributes' => [
            'three' => [
                'serialized_path' => '[one][two]',
            ],
            'eleven' => [
                'serialized_path' => '[five][six]',
                'serialized' => [
                    ['path' => '[six][five]', 'groups' => ['a']],
                ],
            ],
        ],
    ],
    AbstractDummy::class => [
        'discriminator_map' => [
            'type_property' => 'type',
            'mapping' => [
                'first' => AbstractDummyFirstChild::class,
                'second' => AbstractDummySecondChild::class,
            ],
            'default_type' => 'first',
        ],
        'attributes' => [
            'foo' => [],
        ],
    ],
    IgnoreDummy::class => [
        'attributes' => [
            'ignored1' => [
                'ignore' => true,
            ],
            'ignored2' => [
                'ignore' => true,
            ],
        ],
    ],
    ContextDummyParent::class => [
        'attributes' => [
            'parentProperty' => [
                'contexts' => [
                    ['normalization_context' => ['prop' => 'dummy_parent_value']],
                ],
            ],
            'overriddenParentProperty' => [
                'contexts' => [
                    ['normalization_context' => ['prop' => 'dummy_parent_value']],
                ],
            ],
        ],
    ],
    ContextDummy::class => [
        'attributes' => [
            'foo' => [
                'contexts' => [
                    ['context' => ['foo' => 'value', 'bar' => 'value', 'nested' => ['nested_key' => 'nested_value'], 'array' => ['first', 'second']]],
                    ['context' => ['bar' => 'value_for_group_a'], 'groups' => ['a']],
                ],
            ],
            'bar' => [
                'contexts' => [
                    [
                        'normalization_context' => ['format' => 'd/m/Y'],
                        'denormalization_context' => ['format' => 'm-d-Y H:i'],
                        'groups' => ['a', 'b'],
                    ],
                ],
            ],
            'overriddenParentProperty' => [
                'contexts' => [
                    ['normalization_context' => ['prop' => 'dummy_value']],
                ],
            ],
            'methodWithContext' => [
                'contexts' => [
                    ['context' => ['method' => 'method_with_context']],
                ],
            ],
        ],
    ],
];
