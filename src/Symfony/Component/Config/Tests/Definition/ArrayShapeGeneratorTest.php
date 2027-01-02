<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Config\Tests\Definition;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\ArrayNode;
use Symfony\Component\Config\Definition\ArrayShapeGenerator;
use Symfony\Component\Config\Definition\BooleanNode;
use Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition;
use Symfony\Component\Config\Definition\Builder\ScalarNodeDefinition;
use Symfony\Component\Config\Definition\EnumNode;
use Symfony\Component\Config\Definition\FloatNode;
use Symfony\Component\Config\Definition\IntegerNode;
use Symfony\Component\Config\Definition\NodeInterface;
use Symfony\Component\Config\Definition\PrototypedArrayNode;
use Symfony\Component\Config\Definition\ScalarNode;
use Symfony\Component\Config\Definition\StringNode;
use Symfony\Component\Config\Definition\VariableNode;
use Symfony\Component\Config\Tests\Fixtures\IntegerBackedTestEnum;
use Symfony\Component\Config\Tests\Fixtures\StringBackedTestEnum;

class ArrayShapeGeneratorTest extends TestCase
{
    #[DataProvider('provideNodes')]
    public function testPhpDocHandlesNodeTypes(NodeInterface $node, string $expected)
    {
        $arrayNode = new ArrayNode('root');
        $arrayNode->addChild($node);

        $expected = 'node?: '.$expected;

        $this->assertStringContainsString($expected, ArrayShapeGenerator::generate($arrayNode));
    }

    public static function provideNodes(): iterable
    {
        $node = (new ScalarNodeDefinition('node'))
            ->beforeNormalization()->ifArray()->then(static fn (array $v) => implode('|', $v))->end()
            ->getNode();

        yield [$node, 'array<mixed>|scalar|\Symfony\Component\Config\Loader\ParamConfigurator|null'];

        $node = (new ArrayNodeDefinition('node'))
            ->canBeUnset()
            ->useAttributeAsKey('key')
            ->variablePrototype()->end()
            ->getNode();

        yield [$node, 'false|array<mixed>'];

        yield [new ArrayNode('node'), 'array<mixed>'];

        yield [new StringNode('node'), 'string'];

        $nullableStringNode = new StringNode('node');
        $nullableStringNode->setDefaultValue(null);

        yield [$nullableStringNode, 'string|\Symfony\Component\Config\Loader\ParamConfigurator|null'];

        yield [new BooleanNode('node'), 'bool'];

        $nullableBooleanNode = new BooleanNode('node');
        $nullableBooleanNode->setDefaultValue(null);

        yield [$nullableBooleanNode, 'bool|\Symfony\Component\Config\Loader\ParamConfigurator|null'];
        yield [new EnumNode('node', values: ['a', 'b']), '"a"|"b"|\Symfony\Component\Config\Loader\ParamConfigurator,'];
        yield [new EnumNode('node', enumFqcn: StringBackedTestEnum::class), 'value-of<\Symfony\Component\Config\Tests\Fixtures\StringBackedTestEnum>|\Symfony\Component\Config\Tests\Fixtures\StringBackedTestEnum'];
        yield [new EnumNode('node', enumFqcn: IntegerBackedTestEnum::class), 'value-of<\Symfony\Component\Config\Tests\Fixtures\IntegerBackedTestEnum>|\Symfony\Component\Config\Tests\Fixtures\IntegerBackedTestEnum'];

        $nullableEnumNode = new EnumNode('node', null, ['a', 'b']);
        $nullableEnumNode->setDefaultValue(null);

        yield [$nullableEnumNode, '"a"|"b"|\Symfony\Component\Config\Loader\ParamConfigurator|null'];

        $enumNodeWithNullValue = new EnumNode('node', null, [null, 'a', 'b']);
        $enumNodeWithNullValue->setDefaultValue(null);

        yield [$enumNodeWithNullValue, 'null|"a"|"b"|\Symfony\Component\Config\Loader\ParamConfigurator,'];

        $enumNodeWithDefault = new EnumNode('node', null, ['a', 'b']);
        $enumNodeWithDefault->setDefaultValue('a');

        yield [$enumNodeWithDefault, '"a"|"b"|\Symfony\Component\Config\Loader\ParamConfigurator,'];

        $nullableFqcnEnumNode = new EnumNode('node', null, [], '.', StringBackedTestEnum::class);
        $nullableFqcnEnumNode->setDefaultValue(null);

        yield [$nullableFqcnEnumNode, 'value-of<\Symfony\Component\Config\Tests\Fixtures\StringBackedTestEnum>|\Symfony\Component\Config\Tests\Fixtures\StringBackedTestEnum|\Symfony\Component\Config\Loader\ParamConfigurator|null'];
        yield [new ScalarNode('node'), 'scalar|\Symfony\Component\Config\Loader\ParamConfigurator|null'];
        yield [new VariableNode('node'), 'mixed'];

        yield [new IntegerNode('node'), 'int'];
        yield [new IntegerNode('node', min: 1), 'int'];
        yield [new IntegerNode('node', max: 10), 'int'];
        yield [new IntegerNode('node', min: 1, max: 10), 'int'];

        $nullableIntegerNode = new IntegerNode('node');
        $nullableIntegerNode->setDefaultValue(null);

        yield [$nullableIntegerNode, 'int|\Symfony\Component\Config\Loader\ParamConfigurator|null'];

        yield [new FloatNode('node'), 'float'];
        yield [new FloatNode('node', min: 1.1), 'float'];
        yield [new FloatNode('node', max: 10.1), 'float'];
        yield [new FloatNode('node', min: 1.1, max: 10.1), 'float'];

        $nullableFloatNode = new FloatNode('node');
        $nullableFloatNode->setDefaultValue(null);

        yield [$nullableFloatNode, 'float|\Symfony\Component\Config\Loader\ParamConfigurator|null'];
    }

    public function testPrototypedArrayNodePhpDoc()
    {
        $prototype = new PrototypedArrayNode('proto');
        $prototype->setPrototype(new StringNode('child'));

        $root = new ArrayNode('root');
        $root->addChild($prototype);

        $expected = "array{\n *     proto?: list<string|\Symfony\Component\Config\Loader\ParamConfigurator>,\n * }";

        $this->assertStringContainsString($expected, ArrayShapeGenerator::generate($root));
    }

    public function testPrototypedArrayNodePhpDocWithKeyAttribute()
    {
        $prototype = new PrototypedArrayNode('proto');
        $prototype->setPrototype(new StringNode('child'));
        $prototype->setKeyAttribute('name');

        $root = new ArrayNode('root');
        $root->addChild($prototype);

        $expected = "array{\n *     proto?: array<string|\Symfony\Component\Config\Loader\ParamConfigurator>,\n * }";

        $this->assertStringContainsString($expected, ArrayShapeGenerator::generate($root));
    }

    public function testPrototypedArrayNodePhpDocWithAcceptAndWrap()
    {
        $proto = new ArrayNodeDefinition('proto');
        $proto
            ->useAttributeAsKey('name')
            ->acceptAndWrap(['string', 'backed-enum'])
            ->prototype('scalar')->end();

        $root = new ArrayNodeDefinition('root');
        $root->append($proto);

        $expected = "array{\n *     proto?: \BackedEnum|\Symfony\Component\Config\Loader\ParamConfigurator|null|string|true|array<scalar|\Symfony\Component\Config\Loader\ParamConfigurator|null>,\n * }";

        $this->assertStringContainsString($expected, ArrayShapeGenerator::generate($root->getNode()));
    }

    public function testPrototypedArrayNodePhpDocWithStringAcceptAndWrap()
    {
        $proto = new ArrayNodeDefinition('proto');
        $proto
            ->useAttributeAsKey('name')
            ->acceptAndWrap(['string'])
            ->prototype('scalar')->end();

        $root = new ArrayNodeDefinition('root');
        $root->append($proto);

        $expected = 'proto?: \Symfony\Component\Config\Loader\ParamConfigurator|null|string|true|array<scalar|\Symfony\Component\Config\Loader\ParamConfigurator|null>,';

        $this->assertStringContainsString($expected, ArrayShapeGenerator::generate($root->getNode()));
    }

    public function testPhpDocWithAcceptAndWrapOnPlainArrayNode()
    {
        $child = new ArrayNodeDefinition('child');
        $child
            ->acceptAndWrap(['string'], 'value')
            ->children()
                ->scalarNode('value')->end()
            ->end();

        $root = new ArrayNodeDefinition('root');
        $root->append($child);

        $expected = 'child?: \Symfony\Component\Config\Loader\ParamConfigurator|null|string|true|array{';

        $this->assertStringContainsString($expected, ArrayShapeGenerator::generate($root->getNode()));
    }

    public function testArrayPrototypePhpDoc()
    {
        $proto = new ArrayNodeDefinition('proto');
        $proto
            ->arrayPrototype()
                ->children()
                    ->booleanNode('nested')->end()
                ->end()
            ->end();

        $root = new ArrayNodeDefinition('root');
        $root->append($proto);

        $expected = "array{\n *     proto?: null|true|list<null|true|array{ // Default: []\n *         nested?: bool|\Symfony\Component\Config\Loader\ParamConfigurator,\n *     }>,\n * }";

        $this->assertStringContainsString($expected, ArrayShapeGenerator::generate($root->getNode()));
    }

    public function testPhpDocHandlesRequiredNode()
    {
        $child = new BooleanNode('node');
        $child->setRequired(true);

        $root = new ArrayNode('root');
        $root->addChild($child);

        $this->assertStringContainsString('node?: bool', ArrayShapeGenerator::generate($root));
    }

    public function testPhpDocHandlesRequiredNodeWithNoDeepMerging()
    {
        $child = new BooleanNode('node');
        $child->setRequired(true);

        $root = new ArrayNode('root');
        $root->setPerformDeepMerging(false);
        $root->addChild($child);

        $expected = 'node: bool';

        $this->assertStringContainsString($expected, ArrayShapeGenerator::generate($root));
    }

    public function testPhpDocHandleAdditionalDocumentation()
    {
        $child = new BooleanNode('node');
        $child->setDeprecated('vendor/package', '1.0', 'The "%path%" option is deprecated.');
        $child->setDefaultValue(true);
        $child->setInfo('This is a boolean node.');

        $root = new ArrayNode('root');
        $root->addChild($child);

        $this->assertStringContainsString('node?: bool|\Symfony\Component\Config\Loader\ParamConfigurator, // Deprecated: The "node" option is deprecated. // This is a boolean node. // Default: true', ArrayShapeGenerator::generate($root));
    }

    public function testPhpDocHandleMultilineDoc()
    {
        $child = new BooleanNode('node');
        $child->setDeprecated('vendor/package', '1.0', 'The "%path%" option is deprecated.');
        $child->setDefaultValue(true);
        $child->setInfo("This is a boolean node.\nSet to true to enable it.\r\nSet to false to disable it.");

        $root = new ArrayNode('root');
        $root->addChild($child);

        $this->assertStringContainsString('node?: bool|\Symfony\Component\Config\Loader\ParamConfigurator, // Deprecated: The "node" option is deprecated. // This is a boolean node. Set to true to enable it. Set to false to disable it. // Default: true', ArrayShapeGenerator::generate($root));
    }

    public function testPhpDocDoesNotCloseCommentBlock()
    {
        $child = new ScalarNode('schedule');
        $child->setInfo('Cron expression for when normal/incremental syncs should run');
        $child->setDefaultValue('*/30 * * * *');

        $root = new ArrayNode('root');
        $root->addChild($child);
        $root->addChild(new EnumNode('preset', values: ['*/5 * * * *', '*/30 * * * *']));

        $generated = ArrayShapeGenerator::generate($root);

        // A "*/" in the info, default value or an enum value would prematurely close the surrounding doc block and generate invalid PHP.
        $this->assertStringNotContainsString('*/', $generated);
        // The slash is escaped so the values stay recognizable instead of being dropped.
        $this->assertStringContainsString('*\\/30 * * * *', $generated);
        $this->assertStringContainsString('"*\\/5 * * * *"|"*\\/30 * * * *"', $generated);
    }

    public function testPhpDocShapeSingleLevel()
    {
        $root = new ArrayNode('root');

        $this->assertStringMatchesFormat('array<%s>', ArrayShapeGenerator::generate($root));
    }

    public function testPhpDocShapeMultiLevel()
    {
        $root = new ArrayNode('root');
        $child = new ArrayNode('child');
        $root->addChild($child);

        $this->assertStringMatchesFormat('array{%Achild?: array<%s>,%A}', ArrayShapeGenerator::generate($root));
    }

    public function testCanBeEnabled()
    {
        $root = new ArrayNodeDefinition('root');
        $root->canBeEnabled();

        $this->assertSame(<<<'CODE'
            bool|array{
             *     enabled?: bool|\Symfony\Component\Config\Loader\ParamConfigurator, // Resolved at compile time // Default: false
             * }
            CODE, ArrayShapeGenerator::generate($root->getNode()));
    }

    public function testCanBeDisabled()
    {
        $root = new ArrayNodeDefinition('root');
        $root->canBeDisabled();

        $this->assertSame(<<<'CODE'
            bool|array{
             *     enabled?: bool|\Symfony\Component\Config\Loader\ParamConfigurator, // Resolved at compile time // Default: true
             * }
            CODE, ArrayShapeGenerator::generate($root->getNode()));
    }

    public function testPhpDocTellsWhichNodesResolveTheirEnvVarsAtCompileTime()
    {
        $root = new ArrayNodeDefinition('root');
        $root
            ->children()
                ->booleanNode('static')->info('Read by the extension.')->defaultFalse()->resolvesAtCompileTime()->end()
                ->booleanNode('dynamic')->defaultFalse()->end()
            ->end();

        $this->assertSame(<<<'CODE'
            array{
             *     static?: bool|\Symfony\Component\Config\Loader\ParamConfigurator, // Read by the extension. // Resolved at compile time // Default: false
             *     dynamic?: bool|\Symfony\Component\Config\Loader\ParamConfigurator, // Default: false
             * }
            CODE, ArrayShapeGenerator::generate($root->getNode()));
    }

    public function testAliasReferencesTheTypeOfTheAliasedConfiguration()
    {
        $root = new ArrayNodeDefinition('root');
        $root
            ->children()
                ->variableNode('foo')->aliasOf('foo_extension')->setDeprecated('symfony/test', '1.0')->end()
            ->end();

        $resolveAlias = static fn (string $alias): ?string => 'foo_extension' === $alias ? 'FooExtensionConfig' : null;

        $this->assertSame(<<<'CODE'
            array{
             *     foo?: FooExtensionConfig, // Deprecated: The child node "foo" at path "root.foo" is deprecated.
             * }
            CODE, ArrayShapeGenerator::generate($root->getNode(), $resolveAlias));
    }

    public function testUnresolvedAliasIsDumpedAsMixed()
    {
        $root = new ArrayNodeDefinition('root');
        $root
            ->children()
                ->variableNode('foo')->aliasOf('foo_extension')->end()
            ->end();

        $expected = <<<'CODE'
            array{
             *     foo?: mixed,
             * }
            CODE;

        $this->assertSame($expected, ArrayShapeGenerator::generate($root->getNode()));
        $this->assertSame($expected, ArrayShapeGenerator::generate($root->getNode(), static fn (): ?string => null));
    }

    public function testBeforeNormalizationIfTrueMakesArrayShapeUnsealed()
    {
        $root = new ArrayNodeDefinition('root');
        $root
            ->children()
                ->scalarNode('child')->end()
            ->end()
            ->beforeNormalization()
                ->ifTrue(static fn ($v) => \is_array($v) && isset($v['extra']))
                ->then(static fn ($v) => $v)
            ->end();

        $shape = ArrayShapeGenerator::generate($root->getNode());

        $this->assertStringContainsString(<<<'CODE'
            array{
             *     child?: scalar|\Symfony\Component\Config\Loader\ParamConfigurator|null,
             *     ...<string, mixed>
             * }
            CODE, $shape);
    }

    public function testElementsAtParentLevelAddsTheShapeOfTheElements()
    {
        $stores = (new ArrayNodeDefinition('stores'))
            ->useAttributeAsKey('name')
            ->acceptElementsAtParentLevel()
            ->prototype('array')
                ->children()
                    ->scalarNode('host')->end()
                ->end()
            ->end();

        $root = (new ArrayNodeDefinition('root'))
            ->beforeNormalization()
                ->ifTrue(static fn ($v) => \is_array($v) && !isset($v['stores']))
                ->then(static fn ($v) => ['stores' => [$v]])
            ->end()
            ->children()
                ->scalarNode('name')->end()
            ->end()
            ->append($stores);

        $shape = ArrayShapeGenerator::generate($root->getNode());

        $this->assertStringContainsString(<<<'CODE'
            array{
             *     name?: scalar|\Symfony\Component\Config\Loader\ParamConfigurator|null,
             *     stores?: null|true|array<null|true|array{ // Default: []
             *         host?: scalar|\Symfony\Component\Config\Loader\ParamConfigurator|null,
             *     }>,
             * }|array{
             *     name?: scalar|\Symfony\Component\Config\Loader\ParamConfigurator|null,
             *     host?: scalar|\Symfony\Component\Config\Loader\ParamConfigurator|null,
             * }
            CODE, $shape);
        $this->assertStringNotContainsString('...<string, mixed>', $shape);
    }

    public function testElementsAtParentLevelKeepsTheExtraKeysAcceptedByTheElements()
    {
        $stores = (new ArrayNodeDefinition('stores'))
            ->useAttributeAsKey('name')
            ->acceptElementsAtParentLevel()
            ->prototype('array')
                ->ignoreExtraKeys()
                ->children()
                    ->scalarNode('host')->end()
                ->end()
            ->end();

        $root = (new ArrayNodeDefinition('root'))
            ->beforeNormalization()->ifTrue(static fn ($v) => \is_array($v))->then(static fn ($v) => $v)->end()
            ->children()
                ->scalarNode('name')->end()
            ->end()
            ->append($stores);

        $shape = ArrayShapeGenerator::generate($root->getNode());

        $this->assertStringContainsString(<<<'CODE'
            }|array{
             *     name?: scalar|\Symfony\Component\Config\Loader\ParamConfigurator|null,
             *     host?: scalar|\Symfony\Component\Config\Loader\ParamConfigurator|null,
             *     ...<string, mixed>
             * }
            CODE, $shape);
    }

    public function testElementsAtParentLevelLeavesTheKeyAttributeToTheChild()
    {
        $stores = (new ArrayNodeDefinition('stores'))
            ->useAttributeAsKey('name')
            ->acceptElementsAtParentLevel()
            ->prototype('array')
                ->children()
                    ->scalarNode('name')->end()
                    ->scalarNode('host')->end()
                ->end()
            ->end();

        $root = (new ArrayNodeDefinition('root'))
            ->beforeNormalization()
                ->ifTrue(static fn ($v) => \is_array($v) && !isset($v['stores']))
                ->then(static fn ($v) => ['stores' => [$v]])
            ->end()
            ->append($stores);

        $shape = ArrayShapeGenerator::generate($root->getNode());

        // the "name" of the elements names them, so the flat shape does not provide it
        $this->assertStringContainsString(<<<'CODE'
            }|array{
             *     host?: scalar|\Symfony\Component\Config\Loader\ParamConfigurator|null,
             * }
            CODE, $shape);
    }

    public function testArrayNodesAcceptTheValuesThatAreTreatedLikeArrays()
    {
        $root = new ArrayNodeDefinition('root');
        $root
            ->children()
                ->arrayNode('list')->scalarPrototype()->end()->end()
                ->arrayNode('no_children')->end()
                ->arrayNode('not_empty')->requiresAtLeastOneElement()->scalarPrototype()->end()->end()
                ->arrayNode('null_by_default')->defaultNull()->treatTrueLike(true)->scalarPrototype()->end()->end()
                ->arrayNode('false_like')->treatFalseLike([])->scalarPrototype()->end()->end()
                ->arrayNode('unsettable')->canBeUnset()->children()->booleanNode('child')->end()->end()->end()
                ->arrayNode('enableable')->canBeEnabled()->end()
            ->end();

        $this->assertSame(<<<'CODE'
            array{
             *     list?: null|true|list<scalar|\Symfony\Component\Config\Loader\ParamConfigurator|null>,
             *     no_children?: null|true|array<mixed>,
             *     not_empty?: list<scalar|\Symfony\Component\Config\Loader\ParamConfigurator|null>,
             *     null_by_default?: null|list<scalar|\Symfony\Component\Config\Loader\ParamConfigurator|null>,
             *     false_like?: bool|null|list<scalar|\Symfony\Component\Config\Loader\ParamConfigurator|null>,
             *     unsettable?: bool|null|array{
             *         child?: bool|\Symfony\Component\Config\Loader\ParamConfigurator,
             *     },
             *     enableable?: bool|null|array{
             *         enabled?: bool|\Symfony\Component\Config\Loader\ParamConfigurator, // Resolved at compile time // Default: false
             *     },
             * }
            CODE, ArrayShapeGenerator::generate($root->getNode()));
    }

    public function testBeforeNormalizationIfTrueMakesArrayNodesAcceptScalars()
    {
        $root = new ArrayNodeDefinition('root');
        $root
            ->children()
                ->arrayNode('child')
                    ->beforeNormalization()
                        ->ifTrue(static fn ($v) => !\is_array($v))
                        ->then(static fn ($v) => ['value' => $v])
                    ->end()
                    ->children()
                        ->variableNode('value')->end()
                    ->end()
                ->end()
            ->end();

        $this->assertStringContainsString('child?: null|scalar|\Symfony\Component\Config\Loader\ParamConfigurator|array{', ArrayShapeGenerator::generate($root->getNode()));
    }

    #[DataProvider('provideQuotedNodes')]
    public function testPhpdocQuoteNodeName(NodeInterface $node, string $expected)
    {
        $arrayNode = new ArrayNode('root');
        $arrayNode->addChild($node);

        $this->assertStringContainsString($expected, ArrayShapeGenerator::generate($arrayNode));
    }

    public static function provideQuotedNodes(): \Generator
    {
        yield [new StringNode('int'), "'int'"];
        yield [new StringNode('float'), "'float'"];
        yield [new StringNode('null'), "'null'"];
        yield [new StringNode('bool'), "'bool'"];
        yield [new StringNode('scalar'), "'scalar'"];
        yield [new StringNode('hell"o'), "'hell\\\"o'"];
        yield [new StringNode("hell'o"), "'hell\\'o'"];
        yield [new StringNode('@key'), "'@key'"];
    }
}
