<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Config\Tests\Definition\Builder;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition;
use Symfony\Component\Config\Definition\Builder\BooleanNodeDefinition;
use Symfony\Component\Config\Definition\Builder\NodeDefinition;
use Symfony\Component\Config\Definition\Builder\ScalarNodeDefinition;
use Symfony\Component\Config\Definition\Builder\StringNodeDefinition;
use Symfony\Component\Config\Definition\Builder\VariableNodeDefinition;
use Symfony\Component\Config\Definition\Exception\InvalidDefinitionException;

class NodeDefinitionTest extends TestCase
{
    public function testSetPathSeparatorChangesChildren()
    {
        $parentNode = new ArrayNodeDefinition('name');
        $childNode = $this->createMock(NodeDefinition::class);

        $childNode
            ->expects($this->once())
            ->method('setPathSeparator')
            ->with('/');
        $childNode
            ->expects($this->once())
            ->method('setParent')
            ->with($parentNode)
            ->willReturn($childNode);
        $parentNode->append($childNode);

        $parentNode->setPathSeparator('/');
    }

    public function testDocUrl()
    {
        $node = new ArrayNodeDefinition('node');
        $node->docUrl('https://example.com/doc/{package}/{version:major}.{version:minor}', 'phpunit/phpunit');

        $r = new \ReflectionObject($node);
        $p = $r->getProperty('attributes');

        $this->assertMatchesRegularExpression('~^https://example.com/doc/phpunit/phpunit/\d+\.\d+$~', $p->getValue($node)['docUrl']);
    }

    public function testDocUrlWithoutPackage()
    {
        $node = new ArrayNodeDefinition('node');
        $node->docUrl('https://example.com/doc/empty{version:major}.empty{version:minor}');

        $r = new \ReflectionObject($node);
        $p = $r->getProperty('attributes');

        $this->assertSame('https://example.com/doc/empty.empty', $p->getValue($node)['docUrl']);
    }

    public function testUnknownPackageThrowsException()
    {
        $node = new ArrayNodeDefinition('node');

        $this->expectException(\OutOfBoundsException::class);
        $this->expectExceptionMessage('Package "phpunit/invalid" is not installed');

        $node->docUrl('https://example.com/doc/{package}/{version:major}.{version:minor}', 'phpunit/invalid');
    }

    #[IgnoreDeprecations]
    #[Group('legacy')]
    #[DataProvider('provideDefinitionClassesAndDefaultValues')]
    public function testIncoherentRequiredAndDefaultValue(string $class, mixed $defaultValue)
    {
        $node = new $class('foo');
        self::assertInstanceOf(NodeDefinition::class, $node);

        // $this->expectException(InvalidDefinitionException::class);
        // $this->expectExceptionMessage('The node "foo" cannot be required and have a default value.');
        $this->expectUserDeprecationMessage('Since symfony/config 7.4: Flagging a node with a default value as required is deprecated. Remove the default from node "foo" or make it optional.');

        $node->defaultValue($defaultValue)->isRequired();
    }

    #[IgnoreDeprecations]
    #[Group('legacy')]
    #[DataProvider('provideDefinitionClassesAndDefaultValues')]
    public function testIncoherentDefaultValueAndRequired(string $class, mixed $defaultValue)
    {
        $node = new $class('foo');
        self::assertInstanceOf(NodeDefinition::class, $node);

        // $this->expectException(InvalidDefinitionException::class);
        // $this->expectExceptionMessage('The node "foo" cannot be required and have a default value.');
        $this->expectUserDeprecationMessage('Since symfony/config 7.4: Setting a default value to a required node is deprecated. Remove the default value from the node "foo" or make it optional.');

        $node->isRequired()->defaultValue($defaultValue);
    }

    public static function provideDefinitionClassesAndDefaultValues()
    {
        yield [ArrayNodeDefinition::class, []];
        yield [ScalarNodeDefinition::class, null];
        yield [BooleanNodeDefinition::class, false];
        yield [StringNodeDefinition::class, 'default'];
        yield [VariableNodeDefinition::class, 'default'];
    }

    public function testGetNodeWithRawNormalizationClosure()
    {
        $definition = new class('foo') extends ArrayNodeDefinition {
            public function addRawNormalization(\Closure $closure): static
            {
                $this->normalization()->before($closure);

                return $this;
            }
        };

        $definition
            ->addRawNormalization(static fn (mixed $v): array => \is_array($v) ? $v : ['bar' => $v])
            ->children()
                ->scalarNode('bar')->end()
            ->end();

        $node = $definition->getNode();

        $this->assertSame(['any', 'array'], $node->getNormalizedTypes());
        $this->assertSame(['bar' => 'baz'], $node->normalize('baz'));
    }

    public function testGetNodeCalledMultipleTimesWithAdditionalNormalization()
    {
        $definition = new ArrayNodeDefinition('foo');
        $definition
            ->beforeNormalization()
                ->ifString()
                ->then(static fn (string $v): array => ['bar' => $v])
            ->end()
            ->children()
                ->scalarNode('bar')->end()
            ->end();

        $first = $definition->getNode();
        $this->assertSame(['string', 'array'], $first->getNormalizedTypes());

        $definition
            ->beforeNormalization()
                ->ifTrue()
                ->then(static fn (): array => ['bar' => 'enabled'])
            ->end();

        $second = $definition->getNode();
        $this->assertSame(['string', 'bool', 'array'], $second->getNormalizedTypes());
        $this->assertSame(['bar' => 'enabled'], $second->normalize(true));
    }
}
