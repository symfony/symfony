<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Config\Tests\Definition\Dumper;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\ArrayNode;
use Symfony\Component\Config\Definition\BooleanNode;
use Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition;
use Symfony\Component\Config\Definition\Builder\ExprBuilder;
use Symfony\Component\Config\Definition\Builder\ScalarNodeDefinition;
use Symfony\Component\Config\Definition\Builder\VariableNodeDefinition;
use Symfony\Component\Config\Definition\Dumper\JsonSchemaDumper;
use Symfony\Component\Config\Definition\EnumNode;
use Symfony\Component\Config\Definition\FloatNode;
use Symfony\Component\Config\Definition\IntegerNode;
use Symfony\Component\Config\Definition\NodeInterface;
use Symfony\Component\Config\Definition\PrototypedArrayNode;
use Symfony\Component\Config\Definition\ScalarNode;
use Symfony\Component\Config\Definition\StringNode;
use Symfony\Component\Config\Definition\VariableNode;
use Symfony\Component\Config\Tests\Fixtures\Configuration\ExampleConfiguration;
use Symfony\Component\Config\Tests\Fixtures\StringBackedTestEnum;
use Symfony\Component\Config\Tests\Fixtures\TestEnum;

class JsonSchemaDumperTest extends TestCase
{
    #[DataProvider('provideNodes')]
    public function testJsonSchemaHandlesNodeTypes(NodeInterface $node, array|\stdClass $expected)
    {
        $actual = (new JsonSchemaDumper())->dumpNode($node);
        $actualJson = json_encode($actual, \JSON_THROW_ON_ERROR);
        $expectedJson = json_encode($expected, \JSON_THROW_ON_ERROR);
        $this->assertJsonStringEqualsJsonString($expectedJson, $actualJson);
    }

    #[DataProvider('provideNodesWithParams')]
    public function testJsonSchemaHandlesNodeTypesWithParams(NodeInterface $node, array|\stdClass $expected)
    {
        $actual = (new JsonSchemaDumper(parameterSchemas: [self::param()]))->dumpNode($node);
        $actualJson = json_encode($actual, \JSON_THROW_ON_ERROR);
        $expectedJson = json_encode($expected, \JSON_THROW_ON_ERROR);
        $this->assertJsonStringEqualsJsonString($expectedJson, $actualJson);
    }

    public function testAMissingInternalWrapHintFailsWhenDumpingTheSchema()
    {
        $node = (new ArrayNodeDefinition('root'))
            ->children()
                ->scalarNode('value')->end()
            ->end()
            ->attribute('_json_schema_wraps_arrays_into', 'missing')
            ->getNode();

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('The "_json_schema_wraps_arrays_into" hint cannot wrap arrays into "missing"');

        (new JsonSchemaDumper())->dumpNode($node);
    }

    private static function param(): array
    {
        return ['$ref' => '#/$defs/types/param'];
    }

    public static function provideNodes(): iterable
    {
        $node = (new ScalarNodeDefinition('node'))
            ->beforeNormalization()->ifArray()->then(static fn (array $v) => implode('|', $v))->end()
            ->getNode();

        yield [$node, ['anyOf' => [['$ref' => '#/$defs/types/scalar'], ['type' => ['array', 'object']]]]];

        $node = (new VariableNodeDefinition('node'))
            ->beforeNormalization()->ifArray()->then(static fn (array $v) => $v)->end()
            ->getNode();

        yield [$node, ['$ref' => '#/$defs/types/variable']];

        $node = (new ArrayNodeDefinition('node'))
            ->canBeUnset()
            ->useAttributeAsKey('key')
            ->variablePrototype()->end()
            ->getNode();

        yield [$node, [
            '$ref' => '#/$defs/types/object_null_or_boolean',
            'additionalProperties' => ['$ref' => '#/$defs/types/variable'],
        ]];

        $node = (new ArrayNodeDefinition('node'))
            ->canBeUnset()
            ->requiresAtLeastOneElement()
            ->useAttributeAsKey('key')
            ->variablePrototype()->end()
            ->getNode();

        yield [$node, [
            '$ref' => '#/$defs/types/object_null_or_false',
            'additionalProperties' => ['$ref' => '#/$defs/types/variable'],
            'minProperties' => 1,
            'minItems' => 1,
        ]];

        yield [new ArrayNode('node'), ['$ref' => '#/$defs/types/object']];

        yield [new StringNode('node'), ['$ref' => '#/$defs/types/string']];

        yield [new BooleanNode('node'), ['$ref' => '#/$defs/types/boolean']];

        yield [new BooleanNode('node', nullable: true), ['$ref' => '#/$defs/types/boolean_null']];

        yield [new EnumNode('node', values: ['a', 'b']), [
            'enum' => ['a', 'b'],
        ]];
        yield [new EnumNode('node', values: ['a', 'b', null]), [
            'enum' => ['a', 'b', null],
        ]];
        yield [new EnumNode('node', enumFqcn: TestEnum::class), [
            'enum' => [
                '!php/enum Symfony\\Component\\Config\\Tests\\Fixtures\\TestEnum::Foo',
                '!php/enum Symfony\\Component\\Config\\Tests\\Fixtures\\TestEnum::Bar',
                '!php/enum Symfony\\Component\\Config\\Tests\\Fixtures\\TestEnum::Ccc',
                null,
            ],
        ]];
        yield [new EnumNode('node', values: TestEnum::cases()), [
            'enum' => [
                '!php/enum Symfony\\Component\\Config\\Tests\\Fixtures\\TestEnum::Foo',
                '!php/enum Symfony\\Component\\Config\\Tests\\Fixtures\\TestEnum::Bar',
                '!php/enum Symfony\\Component\\Config\\Tests\\Fixtures\\TestEnum::Ccc',
            ],
        ]];

        $enumWithDefault = new EnumNode('node', values: TestEnum::cases());
        $enumWithDefault->setDefaultValue(TestEnum::Bar);
        yield 'enum with a non-backed enum default' => [$enumWithDefault, [
            'enum' => [
                '!php/enum Symfony\\Component\\Config\\Tests\\Fixtures\\TestEnum::Foo',
                '!php/enum Symfony\\Component\\Config\\Tests\\Fixtures\\TestEnum::Bar',
                '!php/enum Symfony\\Component\\Config\\Tests\\Fixtures\\TestEnum::Ccc',
            ],
            'default' => '!php/enum Symfony\\Component\\Config\\Tests\\Fixtures\\TestEnum::Bar',
        ]];

        $nestedEnumDefaults = (new ArrayNodeDefinition('root'))
            ->addDefaultsIfNotSet()
            ->children()
                ->enumNode('enum')->values(TestEnum::cases())->defaultValue(TestEnum::Bar)->end()
                ->arrayNode('list')->enumPrototype()->values(TestEnum::cases())->end()->defaultValue([TestEnum::Foo])->end()
            ->end()
            ->getNode();
        $enumItems = [
            'enum' => [
                '!php/enum Symfony\\Component\\Config\\Tests\\Fixtures\\TestEnum::Foo',
                '!php/enum Symfony\\Component\\Config\\Tests\\Fixtures\\TestEnum::Bar',
                '!php/enum Symfony\\Component\\Config\\Tests\\Fixtures\\TestEnum::Ccc',
            ],
        ];
        yield 'array with non-backed enum defaults in its children' => [$nestedEnumDefaults, [
            '$ref' => '#/$defs/types/object_null_or_true',
            'properties' => [
                'enum' => [
                    'enum' => [
                        '!php/enum Symfony\\Component\\Config\\Tests\\Fixtures\\TestEnum::Foo',
                        '!php/enum Symfony\\Component\\Config\\Tests\\Fixtures\\TestEnum::Bar',
                        '!php/enum Symfony\\Component\\Config\\Tests\\Fixtures\\TestEnum::Ccc',
                    ],
                    'default' => '!php/enum Symfony\\Component\\Config\\Tests\\Fixtures\\TestEnum::Bar',
                ],
                'list' => [
                    'anyOf' => [
                        [
                            '$ref' => '#/$defs/types/array_null_or_true',
                            'items' => $enumItems,
                        ],
                        [
                            '$ref' => '#/$defs/types/object_null_or_true',
                            'additionalProperties' => $enumItems,
                        ],
                    ],
                    'default' => ['!php/enum Symfony\\Component\\Config\\Tests\\Fixtures\\TestEnum::Foo'],
                ],
            ],
            'additionalProperties' => false,
            'default' => [
                'enum' => '!php/enum Symfony\\Component\\Config\\Tests\\Fixtures\\TestEnum::Bar',
                'list' => ['!php/enum Symfony\\Component\\Config\\Tests\\Fixtures\\TestEnum::Foo'],
            ],
        ]];

        yield [new EnumNode('node', values: StringBackedTestEnum::cases()), [
            'enum' => [
                '!php/enum Symfony\\Component\\Config\\Tests\\Fixtures\\StringBackedTestEnum::Foo',
                'foo',
                '!php/enum Symfony\\Component\\Config\\Tests\\Fixtures\\StringBackedTestEnum::BarBaz',
                'bar baz',
            ],
        ]];
        yield [new ScalarNode('node'), ['$ref' => '#/$defs/types/scalar']];
        yield [new VariableNode('node'), ['$ref' => '#/$defs/types/variable']];

        yield [new IntegerNode('node'), ['$ref' => '#/$defs/types/integer']];
        yield [new IntegerNode('node', min: 1), ['$ref' => '#/$defs/types/integer', 'minimum' => 1]];
        yield [new IntegerNode('node', max: 10), ['$ref' => '#/$defs/types/integer', 'maximum' => 10]];
        yield [new IntegerNode('node', min: 1, max: 10), ['$ref' => '#/$defs/types/integer', 'minimum' => 1, 'maximum' => 10]];

        yield [new FloatNode('node'), ['$ref' => '#/$defs/types/number']];
        yield [new FloatNode('node', min: 1.1), ['$ref' => '#/$defs/types/number', 'minimum' => 1.1]];
        yield [new FloatNode('node', max: 10.1), ['$ref' => '#/$defs/types/number', 'maximum' => 10.1]];
        yield [new FloatNode('node', min: 1.1, max: 10.1), ['$ref' => '#/$defs/types/number', 'minimum' => 1.1, 'maximum' => 10.1]];

        $prototype = new PrototypedArrayNode('proto');
        $prototype->setPrototype(new StringNode('child'));
        $root = new ArrayNode('root');
        $root->addChild($prototype);
        yield [$prototype, [
            'anyOf' => [
                [
                    '$ref' => '#/$defs/types/array',
                    'items' => ['$ref' => '#/$defs/types/string'],
                ],
                [
                    '$ref' => '#/$defs/types/object',
                    'additionalProperties' => ['$ref' => '#/$defs/types/string'],
                ],
            ],
        ]];

        $prototype = new PrototypedArrayNode('proto');
        $prototype->setPrototype(new StringNode('child'));
        $prototype->setKeyAttribute('name');
        $root = new ArrayNode('root');
        $root->addChild($prototype);
        yield 'key-attribute map with scalar prototype' => [$prototype, [
            'anyOf' => [
                [
                    '$ref' => '#/$defs/types/object',
                    'additionalProperties' => ['$ref' => '#/$defs/types/string'],
                ],
                [
                    '$ref' => '#/$defs/types/array',
                    'items' => ['$ref' => '#/$defs/types/string'],
                ],
            ],
        ]];

        $nonEmptyMap = (new ArrayNodeDefinition('proto'))
            ->useAttributeAsKey('name')
            ->requiresAtLeastOneElement()
            ->stringPrototype()->end()
            ->getNode();
        yield 'key-attribute map requiring at least one element' => [$nonEmptyMap, [
            'anyOf' => [
                [
                    '$ref' => '#/$defs/types/object_null',
                    'additionalProperties' => ['$ref' => '#/$defs/types/string_null'],
                    'minProperties' => 1,
                    'minItems' => 1,
                ],
                [
                    '$ref' => '#/$defs/types/array_null',
                    'items' => ['$ref' => '#/$defs/types/string_null'],
                    'minItems' => 1,
                ],
            ],
        ]];

        $mapWithNormalization = (new ArrayNodeDefinition('proto'))
            ->useAttributeAsKey('name')
            ->stringPrototype()->end()
            ->beforeNormalization()->ifArray()->then(static fn ($v) => $v)->end()
            ->getNode();
        yield 'key-attribute map with a normalization closure also accepts a list' => [$mapWithNormalization, [
            'anyOf' => [
                [
                    '$ref' => '#/$defs/types/object_null_or_true',
                    'additionalProperties' => ['$ref' => '#/$defs/types/string_null'],
                ],
                [
                    '$ref' => '#/$defs/types/array_null_or_true',
                    'items' => ['$ref' => '#/$defs/types/string_null'],
                ],
            ],
        ]];

        $itemSchema = [
            '$ref' => '#/$defs/types/object_null_or_true',
            'properties' => [
                'name' => ['$ref' => '#/$defs/types/scalar'],
                'value' => ['$ref' => '#/$defs/types/scalar'],
            ],
            'additionalProperties' => false,
        ];

        $mapOfArraysWithNormalization = (new ArrayNodeDefinition('proto'))
            ->useAttributeAsKey('name')
            ->beforeNormalization()->ifArray()->then(static fn ($v) => $v)->end()
            ->arrayPrototype()
                ->children()
                    ->scalarNode('name')->end()
                    ->scalarNode('value')->end()
                ->end()
            ->end()
            ->getNode();
        yield 'an identity-normalized array-prototype map retains the map schema' => [$mapOfArraysWithNormalization, [
            '$ref' => '#/$defs/types/object_null_or_true',
            'additionalProperties' => $itemSchema,
        ]];

        $mapOfArraysWrappingScalarsIntoAList = (new ArrayNodeDefinition('proto'))
            ->useAttributeAsKey('name')
            ->acceptAndWrap(['string'])
            ->beforeNormalization()->ifArray()->then(static fn ($v) => array_map(static fn ($v) => \is_string($v) ? ['name' => $v] : $v, $v))->end()
            ->arrayPrototype()
                ->children()
                    ->scalarNode('name')->end()
                    ->scalarNode('value')->end()
                ->end()
            ->end()
            ->getNode();
        yield 'an array-prototype map that wraps scalars into a list with acceptAndWrap() also accepts a list of them' => [$mapOfArraysWrappingScalarsIntoAList, [
            'anyOf' => [
                [
                    '$ref' => '#/$defs/types/object_null_or_true',
                    'additionalProperties' => $itemSchema,
                ],
                [
                    '$ref' => '#/$defs/types/array_null_or_true',
                    'items' => ['type' => ['string']],
                ],
                ['type' => ['string']],
            ],
        ]];

        $mapOfArraysWrappingScalarsIntoAKey = (new ArrayNodeDefinition('proto'))
            ->useAttributeAsKey('name')
            ->acceptAndWrap(['string'], 'value')
            ->arrayPrototype()
                ->children()
                    ->scalarNode('name')->end()
                    ->scalarNode('value')->end()
                ->end()
            ->end()
            ->getNode();
        yield 'an array-prototype map that wraps scalars into a key with acceptAndWrap() does not accept a list of them' => [$mapOfArraysWrappingScalarsIntoAKey, [
            'anyOf' => [
                [
                    '$ref' => '#/$defs/types/object_null_or_true',
                    'additionalProperties' => $itemSchema,
                ],
                ['type' => ['string']],
            ],
        ]];

        $listOrMap = (new ArrayNodeDefinition('servers'))
            ->requiresAtLeastOneElement()
            ->arrayPrototype()
                ->children()
                    ->scalarNode('command')->isRequired()->end()
                ->end()
            ->end()
            ->getNode();
        yield 'a prototyped array without key attribute also accepts a map, as normalization keeps its keys' => [$listOrMap, [
            'anyOf' => [
                [
                    '$ref' => '#/$defs/types/array_null',
                    'items' => [
                        '$ref' => '#/$defs/types/object_null',
                        'properties' => ['command' => ['$ref' => '#/$defs/types/scalar']],
                        'required' => ['command'],
                        'additionalProperties' => false,
                    ],
                    'minItems' => 1,
                ],
                [
                    '$ref' => '#/$defs/types/object_null',
                    'additionalProperties' => [
                        '$ref' => '#/$defs/types/object_null_or_true',
                        'properties' => ['command' => ['$ref' => '#/$defs/types/scalar']],
                        'additionalProperties' => false,
                    ],
                    'minProperties' => 1,
                    'minItems' => 1,
                ],
            ],
        ]];

        // A prototyped list with a null default is nullable, so it uses the array_null ref.
        $listWithNullDefault = (new ArrayNodeDefinition('proto'))->defaultNull()->stringPrototype()->end()->getNode();
        yield 'array list with null default uses the nullable ref' => [$listWithNullDefault, [
            'anyOf' => [
                [
                    '$ref' => '#/$defs/types/array_null_or_true',
                    'items' => ['$ref' => '#/$defs/types/string_null'],
                ],
                [
                    '$ref' => '#/$defs/types/object_null_or_true',
                    'additionalProperties' => ['$ref' => '#/$defs/types/string_null'],
                ],
            ],
            'default' => null,
        ]];

        // A prototyped map with a null default is nullable, so it uses the object_null ref.
        $mapWithNullDefault = (new ArrayNodeDefinition('proto'))->defaultNull()->useAttributeAsKey('name')->stringPrototype()->end()->getNode();
        yield 'array map with null default uses the nullable ref' => [$mapWithNullDefault, [
            'anyOf' => [
                [
                    '$ref' => '#/$defs/types/object_null_or_true',
                    'additionalProperties' => ['$ref' => '#/$defs/types/string_null'],
                ],
                [
                    '$ref' => '#/$defs/types/array_null_or_true',
                    'items' => ['$ref' => '#/$defs/types/string_null'],
                ],
            ],
            'default' => null,
        ]];

        $child = new BooleanNode('node');
        $child->setRequired(true);
        $root = new ArrayNode('root');
        $root->addChild($child);
        yield 'a required child can come from another file' => [$root, [
            '$ref' => '#/$defs/types/object',
            'properties' => ['node' => ['$ref' => '#/$defs/types/boolean']],
            'additionalProperties' => false,
        ]];

        $list = (new ArrayNodeDefinition('list'))
            ->arrayPrototype()
                ->children()
                    ->booleanNode('node')->isRequired()->end()
                ->end()
            ->end()
            ->getNode();
        yield 'a required child is required in the items of a list, not in the items of a map' => [$list, [
            'anyOf' => [
                [
                    '$ref' => '#/$defs/types/array_null_or_true',
                    'items' => [
                        '$ref' => '#/$defs/types/object_null',
                        'properties' => ['node' => ['$ref' => '#/$defs/types/boolean']],
                        'required' => ['node'],
                        'additionalProperties' => false,
                    ],
                ],
                [
                    '$ref' => '#/$defs/types/object_null_or_true',
                    'additionalProperties' => [
                        '$ref' => '#/$defs/types/object_null_or_true',
                        'properties' => ['node' => ['$ref' => '#/$defs/types/boolean']],
                        'additionalProperties' => false,
                    ],
                ],
            ],
        ]];

        $shortcut = (new ArrayNodeDefinition('node'))
            ->beforeNormalization()
                ->ifTrue(static fn ($v) => \is_array($v) && !isset($v['connections']))
                ->then(static fn ($v) => ['connections' => [$v]])
            ->end()
            ->children()
                ->variableNode('connections')->end()
            ->end()
            ->getNode();
        yield 'a node normalized from any value accepts any value' => [$shortcut, ['$ref' => '#/$defs/types/variable']];

        $connections = (new ArrayNodeDefinition('connections'))
            ->useAttributeAsKey('name')
            ->acceptElementsAtParentLevel()
            ->prototype('array')
                ->children()
                    ->scalarNode('driver')->end()
                ->end()
            ->end();
        $elementsAtParentLevel = (new ArrayNodeDefinition('node'))
            ->beforeNormalization()
                ->ifTrue(static fn ($v) => \is_array($v) && !isset($v['connections']))
                ->then(static fn ($v) => ['connections' => [$v]])
            ->end()
            ->children()
                ->scalarNode('default_connection')->end()
            ->end()
            ->append($connections)
            ->getNode();
        yield 'the elements of a child declared as accepted at the parent level are described' => [$elementsAtParentLevel, [
            'anyOf' => [
                [
                    '$ref' => '#/$defs/types/object_null_or_true',
                    'properties' => [
                        'default_connection' => ['$ref' => '#/$defs/types/scalar'],
                        'connections' => [
                            '$ref' => '#/$defs/types/object_null_or_true',
                            'additionalProperties' => [
                                '$ref' => '#/$defs/types/object_null_or_true',
                                'properties' => ['driver' => ['$ref' => '#/$defs/types/scalar']],
                                'additionalProperties' => false,
                            ],
                        ],
                    ],
                    'additionalProperties' => false,
                ],
                [
                    '$ref' => '#/$defs/types/object_null_or_true',
                    'properties' => [
                        'default_connection' => ['$ref' => '#/$defs/types/scalar'],
                        'driver' => ['$ref' => '#/$defs/types/scalar'],
                    ],
                    'additionalProperties' => false,
                ],
            ],
        ]];

        $connectionsWithKeyAttribute = (new ArrayNodeDefinition('connections'))
            ->useAttributeAsKey('name')
            ->acceptElementsAtParentLevel()
            ->prototype('array')
                ->children()
                    ->scalarNode('name')->end()
                    ->scalarNode('host')->end()
                ->end()
            ->end();
        $keyAttributeAtParentLevel = (new ArrayNodeDefinition('node'))
            ->beforeNormalization()
                ->ifTrue(static fn ($v) => \is_array($v) && !isset($v['connections']))
                ->then(static fn ($v) => ['connections' => [$v]])
            ->end()
            ->children()
                ->scalarNode('default_connection')->end()
            ->end()
            ->append($connectionsWithKeyAttribute)
            ->getNode();
        yield 'the key attribute of the elements is not provided at the parent level' => [$keyAttributeAtParentLevel, [
            'anyOf' => [
                [
                    '$ref' => '#/$defs/types/object_null_or_true',
                    'properties' => [
                        'default_connection' => ['$ref' => '#/$defs/types/scalar'],
                        'connections' => [
                            '$ref' => '#/$defs/types/object_null_or_true',
                            'additionalProperties' => [
                                '$ref' => '#/$defs/types/object_null_or_true',
                                'properties' => [
                                    'name' => ['$ref' => '#/$defs/types/scalar'],
                                    'host' => ['$ref' => '#/$defs/types/scalar'],
                                ],
                                'additionalProperties' => false,
                            ],
                        ],
                    ],
                    'additionalProperties' => false,
                ],
                [
                    '$ref' => '#/$defs/types/object_null_or_true',
                    'properties' => [
                        'default_connection' => ['$ref' => '#/$defs/types/scalar'],
                        'host' => ['$ref' => '#/$defs/types/scalar'],
                    ],
                    'additionalProperties' => false,
                ],
            ],
        ]];

        $castToArray = (new ArrayNodeDefinition('node'))->beforeNormalization()->castToArray()->end()->scalarPrototype()->end()->getNode();
        yield 'a list cast from any value accepts any value' => [$castToArray, ['$ref' => '#/$defs/types/variable']];

        $remapped = (new ArrayNodeDefinition('node'))
            ->fixXmlConfig('adapter')
            ->fixXmlConfig('connection')
            ->children()
                ->arrayNode('adapters')->scalarPrototype()->end()->end()
                ->arrayNode('connections')->useAttributeAsKey('name')->scalarPrototype()->end()->end()
            ->end()
            ->getNode();
        $scalarList = [
            '$ref' => '#/$defs/types/array_null_or_true',
            'items' => ['$ref' => '#/$defs/types/scalar'],
        ];
        $adapters = ['anyOf' => [
            $scalarList,
            [
                '$ref' => '#/$defs/types/object_null_or_true',
                'additionalProperties' => ['$ref' => '#/$defs/types/scalar'],
            ],
        ]];
        $connections = ['anyOf' => [
            [
                '$ref' => '#/$defs/types/object_null_or_true',
                'additionalProperties' => ['$ref' => '#/$defs/types/scalar'],
            ],
            $scalarList,
        ]];
        yield 'the singular key of a remapped node is accepted' => [$remapped, [
            '$ref' => '#/$defs/types/object_null_or_true',
            'properties' => [
                'adapters' => $adapters,
                'connections' => $connections,
            ],
            'patternProperties' => [
                '^adapter$' => ['anyOf' => [['$ref' => '#/$defs/types/scalar'], $scalarList]],
                '^connection$' => ['$ref' => '#/$defs/types/variable'],
            ],
            'additionalProperties' => false,
        ]];

        $wrapping = (new ArrayNodeDefinition('node'))
            ->acceptAndWrap(['array'], 'connections')
            ->children()
                ->arrayNode('adapters', 'adapter')->scalarPrototype()->end()->end()
                ->arrayNode('connections', 'connection')->useAttributeAsKey('name')->scalarPrototype()->end()->end()
            ->end()
            ->getNode();
        yield 'an array that does not set the child declared by acceptAndWrap() goes into that child' => [$wrapping, [
            'anyOf' => [
                [
                    '$ref' => '#/$defs/types/object_null_or_true',
                    'properties' => [
                        'adapters' => $adapters,
                        'connections' => $connections,
                    ],
                    'patternProperties' => [
                        '^adapter$' => ['anyOf' => [['$ref' => '#/$defs/types/scalar'], $scalarList]],
                        '^connection$' => ['$ref' => '#/$defs/types/variable'],
                    ],
                    'additionalProperties' => false,
                ],
                [
                    '$ref' => '#/$defs/types/object_null_or_true',
                    'properties' => ['adapters' => $adapters],
                    'patternProperties' => [
                        '^adapter$' => ['anyOf' => [['$ref' => '#/$defs/types/scalar'], $scalarList]],
                    ],
                    'additionalProperties' => ['$ref' => '#/$defs/types/scalar'],
                    'propertyNames' => ['not' => ['enum' => ['connections', 'connection']]],
                ],
                $scalarList,
            ],
        ]];

        $wrappingIntoVariable = (new ArrayNodeDefinition('node'))
            ->acceptAndWrap(['string', 'array'], 'value')
            ->children()
                ->variableNode('value')->end()
            ->end()
            ->getNode();
        yield 'an array declared by acceptAndWrap() goes into a variable child as is' => [$wrappingIntoVariable, [
            'anyOf' => [
                [
                    '$ref' => '#/$defs/types/object_null_or_true',
                    'properties' => ['value' => ['$ref' => '#/$defs/types/variable']],
                    'additionalProperties' => false,
                ],
                ['$ref' => '#/$defs/types/array'],
                [
                    '$ref' => '#/$defs/types/object',
                    'propertyNames' => ['not' => ['enum' => ['value']]],
                ],
                ['type' => ['string']],
            ],
        ]];

        $keyedList = (new ArrayNodeDefinition('node'))
            ->acceptAndWrap(['array'], 'name')
            ->requiresAtLeastOneElement()
            ->arrayPrototype()
                ->children()
                    ->scalarNode('name')->isRequired()->end()
                ->end()
            ->end()
            ->getNode();
        $item = [
            '$ref' => '#/$defs/types/object_null_or_true',
            'properties' => ['name' => ['$ref' => '#/$defs/types/scalar']],
            'additionalProperties' => false,
        ];
        yield 'a map given to a list declared by acceptAndWrap() puts its keys into the items' => [$keyedList, [
            'anyOf' => [
                [
                    '$ref' => '#/$defs/types/array_null',
                    'items' => [
                        '$ref' => '#/$defs/types/object_null',
                        'properties' => ['name' => ['$ref' => '#/$defs/types/scalar']],
                        'required' => ['name'],
                        'additionalProperties' => false,
                    ],
                    'minItems' => 1,
                ],
                [
                    '$ref' => '#/$defs/types/object_null',
                    'additionalProperties' => $item,
                    'minProperties' => 1,
                    'minItems' => 1,
                ],
            ],
        ]];

        $child = new BooleanNode('node');
        $child->setDeprecated('vendor/package', '1.0', 'The "%path%" option is deprecated.');
        $child->setDefaultValue(true);
        $child->setInfo('This is a boolean node.');
        $root = new ArrayNode('root');
        $root->addChild($child);
        yield [$root, [
            '$ref' => '#/$defs/types/object',
            'properties' => [
                'node' => [
                    '$ref' => '#/$defs/types/boolean',
                    'default' => true,
                    'deprecated' => true,
                    'description' => "Deprecated since vendor/package 1.0: The \"node\" option is deprecated.\n\nThis is a boolean node.",
                ],
            ],
            'additionalProperties' => false,
        ]];

        $root = new ArrayNode('root');
        $child = new ArrayNode('child');
        $root->addChild($child);
        yield [$root, [
            '$ref' => '#/$defs/types/object',
            'properties' => [
                'child' => ['$ref' => '#/$defs/types/object'],
            ],
            'additionalProperties' => false,
        ]];

        $node = new ArrayNodeDefinition('foo');
        $node->canBeEnabled()->children()->booleanNode('bar')->end();
        yield [$node->getNode(), [
            'anyOf' => [
                [
                    '$ref' => '#/$defs/types/object_null',
                    'properties' => [
                        'enabled' => ['$ref' => '#/$defs/types/boolean', 'default' => false],
                        'bar' => ['$ref' => '#/$defs/types/boolean'],
                    ],
                    'additionalProperties' => false,
                ],
                [
                    'type' => ['boolean'],
                ],
            ],
            'default' => ['enabled' => false],
        ]];

        $node = new ArrayNodeDefinition('foo');
        $node->canBeDisabled()->children()->booleanNode('bar')->end();
        yield [$node->getNode(), [
            'anyOf' => [
                [
                    '$ref' => '#/$defs/types/object_null',
                    'properties' => [
                        'enabled' => ['$ref' => '#/$defs/types/boolean', 'default' => true],
                        'bar' => ['$ref' => '#/$defs/types/boolean'],
                    ],
                    'additionalProperties' => false,
                ],
                [
                    'type' => ['boolean'],
                ],
            ],
            'default' => ['enabled' => true],
        ]];

        $node = (new ArrayNodeDefinition('foo'))->treatFalseLike([])->children()->booleanNode('bar')->end()->end()->getNode();
        yield 'an array node that turns true and false into an empty array accepts booleans' => [$node, [
            '$ref' => '#/$defs/types/object_null_or_boolean',
            'properties' => ['bar' => ['$ref' => '#/$defs/types/boolean']],
            'additionalProperties' => false,
        ]];

        $node = (new ArrayNodeDefinition('foo'))->treatTrueLike('bar')->children()->booleanNode('bar')->end()->end()->getNode();
        yield 'an array node accepts true only when it turns it into an empty array' => [$node, [
            '$ref' => '#/$defs/types/object_null',
            'properties' => ['bar' => ['$ref' => '#/$defs/types/boolean']],
            'additionalProperties' => false,
        ]];

        $node = (new ArrayNodeDefinition('foo'))->treatTrueLike('bar')->treatFalseLike([])->children()->booleanNode('bar')->end()->end()->getNode();
        yield 'an array node accepts false alone when it turns only false into an empty array' => [$node, [
            '$ref' => '#/$defs/types/object_null_or_false',
            'properties' => ['bar' => ['$ref' => '#/$defs/types/boolean']],
            'additionalProperties' => false,
        ]];

        $node = (new ArrayNodeDefinition('foo'))->attribute('_json_schema_accepted_types', ['bool'])->children()->booleanNode('bar')->end()->end()->getNode();
        yield 'an array node that accepts booleans through the internal hint keeps its type' => [$node, [
            'anyOf' => [
                [
                    '$ref' => '#/$defs/types/object_null',
                    'properties' => ['bar' => ['$ref' => '#/$defs/types/boolean']],
                    'additionalProperties' => false,
                ],
                ['type' => ['boolean']],
            ],
        ]];

        $node = new ArrayNodeDefinition('foo');
        $node->useAttributeAsKey('name')
            ->prototype('array')
            ->acceptAndWrap(['string', 'int'], 'name')
            ->children()
                ->stringNode('name')->end()
                ->floatNode('price')->isRequired()->end()
        ;
        yield [$node->getNode(), [
            '$ref' => '#/$defs/types/object_null_or_true',
            'additionalProperties' => [
                'anyOf' => [
                    [
                        '$ref' => '#/$defs/types/object_null_or_true',
                        'properties' => [
                            'name' => ['$ref' => '#/$defs/types/string_null'],
                            'price' => ['$ref' => '#/$defs/types/number'],
                        ],
                        'additionalProperties' => false,
                    ],
                    [
                        'type' => ['string', 'integer'],
                    ],
                ],
            ],
        ]];
    }

    public static function provideNodesWithParams(): iterable
    {
        yield [new BooleanNode('node'), ['$ref' => '#/$defs/types/boolean']];
        yield [new BooleanNode('node', nullable: true), ['$ref' => '#/$defs/types/boolean_null']];
        yield [new IntegerNode('node'), ['$ref' => '#/$defs/types/integer']];
        yield [new IntegerNode('node', min: 1), ['$ref' => '#/$defs/types/integer', 'minimum' => 1]];
        yield [new FloatNode('node'), ['$ref' => '#/$defs/types/number']];
        yield [new EnumNode('node', values: ['a', 'b']), ['anyOf' => [['enum' => ['a', 'b']], self::param()]]];

        // When normalizedTypes are set on an EnumNode that already has anyOf from parameterSchemas,
        // the result must be a flat anyOf (no nesting).
        $node = new EnumNode('node', values: ['a', 'b']);
        $node->setNormalizedTypes([ExprBuilder::TYPE_STRING]);
        yield [$node, ['anyOf' => [['enum' => ['a', 'b']], self::param(), ['type' => ['string']]]]];
    }

    public function testAliasReferencesTheSchemaOfTheAliasedConfiguration()
    {
        $root = new ArrayNodeDefinition('root');
        $root
            ->children()
                ->variableNode('foo')->aliasOf('foo_extension')->setDeprecated('symfony/test', '1.0')->end()
                ->variableNode('bar')->aliasOf('unknown')->end()
            ->end();
        $node = $root->getNode();

        $properties = (new JsonSchemaDumper())->dumpNode($node)['properties'];
        $this->assertSame(['$ref' => '#/$defs/types/variable', 'deprecated' => true, 'description' => 'Deprecated since symfony/test 1.0: The child node "foo" at path "root.foo" is deprecated.'], $properties['foo']);
        $this->assertSame(['$ref' => '#/$defs/types/variable'], $properties['bar']);

        $dumper = new JsonSchemaDumper(resolveAlias: static fn (string $alias): ?string => 'foo_extension' === $alias ? '#/$defs/nodes/foo_extension' : null);
        $properties = $dumper->dumpNode($node)['properties'];
        $this->assertSame(['$ref' => '#/$defs/nodes/foo_extension', 'deprecated' => true, 'description' => 'Deprecated since symfony/test 1.0: The child node "foo" at path "root.foo" is deprecated.'], $properties['foo']);
        $this->assertSame(['$ref' => '#/$defs/types/variable'], $properties['bar']);
    }

    public function testGetAllDefs()
    {
        $allDefs = (new JsonSchemaDumper())->getAllDefs();
        $this->assertArrayHasKey('types', $allDefs);
        $types = $allDefs['types'];
        $this->assertArrayHasKey('string', $types);
        $this->assertArrayHasKey('string_null', $types);
        $this->assertArrayHasKey('boolean', $types);
        $this->assertArrayHasKey('boolean_null', $types);
        $this->assertArrayHasKey('integer', $types);
        $this->assertArrayHasKey('integer_null', $types);
        $this->assertArrayHasKey('number', $types);
        $this->assertArrayHasKey('number_null', $types);
        $this->assertArrayHasKey('scalar', $types);
        $this->assertArrayHasKey('variable', $types);
        $this->assertArrayHasKey('array', $types);
        $this->assertArrayHasKey('array_null', $types);
        $this->assertArrayHasKey('object', $types);
        $this->assertArrayHasKey('object_null', $types);

        // Without parameterSchemas: simple type schemas
        $this->assertSame(['type' => 'string'], $types['string']);
        $this->assertSame(['type' => 'boolean'], $types['boolean']);
        $this->assertSame(['type' => 'integer'], $types['integer']);

        // PHP decodes an empty map and an empty list to the same array
        $this->assertSame(['type' => ['object', 'array'], 'maxItems' => 0], $types['object']);
        $this->assertSame(['type' => ['object', 'array', 'null'], 'maxItems' => 0], $types['object_null']);

        // With parameterSchemas: anyOf with param
        $param = self::param();
        $types = (new JsonSchemaDumper(parameterSchemas: [$param]))->getAllDefs()['types'];
        $this->assertSame(['anyOf' => [['type' => 'boolean'], $param]], $types['boolean']);
        $this->assertSame(['anyOf' => [['type' => 'integer'], $param]], $types['integer']);
        $this->assertSame(['anyOf' => [['type' => 'array'], $param]], $types['array']);
        $this->assertSame(['anyOf' => [['type' => ['array', 'null']], $param]], $types['array_null']);
        $this->assertSame(['anyOf' => [['type' => ['object', 'array'], 'maxItems' => 0], $param]], $types['object']);
        $this->assertSame(['anyOf' => [['type' => ['object', 'array', 'null'], 'maxItems' => 0], $param]], $types['object_null']);
    }

    public function testExampleConfiguration()
    {
        $configuration = new ExampleConfiguration();

        $root = new ArrayNode(null);
        $root->addChild($configuration->getConfigTreeBuilder()->buildTree());

        $schema = (new JsonSchemaDumper())->dump($root, [
            'title' => 'Example Configuration Schema',
        ]);
        $jsonSchema = json_encode($schema, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR)."\n";

        if ($_ENV['TEST_GENERATE_FIXTURES'] ?? false) {
            file_put_contents(__DIR__.'/../../../Tests/Fixtures/Configuration/ExampleConfiguration.schema.json', $jsonSchema);
            $this->markTestIncomplete('TEST_GENERATE_FIXTURES is set');
        }

        $this->assertJsonStringEqualsJsonFile(__DIR__.'/../../../Tests/Fixtures/Configuration/ExampleConfiguration.schema.json', $jsonSchema);
    }
}
