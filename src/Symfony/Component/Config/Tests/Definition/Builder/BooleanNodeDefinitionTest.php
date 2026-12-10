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

use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Builder\BooleanNodeDefinition;
use Symfony\Component\Config\Definition\Exception\InvalidDefinitionException;

class BooleanNodeDefinitionTest extends TestCase
{
    public function testCannotBeEmptyThrowsAnException()
    {
        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage('->cannotBeEmpty() is not applicable to BooleanNodeDefinition.');
        $def = new BooleanNodeDefinition('foo');
        $def->cannotBeEmpty();
    }

    public function testBooleanNodeWithDefaultNull()
    {
        $def = new BooleanNodeDefinition('foo');
        $def->defaultNull();

        $node = $def->getNode();
        $this->assertTrue($node->hasDefaultValue());
        $this->assertNull($node->getDefaultValue());

        $this->assertNull($node->normalize(null));
    }

    public function testBooleanNodeWithDefaultValueAtNull()
    {
        $def = new BooleanNodeDefinition('foo');
        $def->defaultValue(null);

        $node = $def->getNode();
        $this->assertTrue($node->hasDefaultValue());
        $this->assertNull($node->getDefaultValue());

        $this->assertNull($node->normalize(null));
    }

    public function testTreatNullLikeIsNotOverriddenByTheDefault()
    {
        $this->assertFalse((new BooleanNodeDefinition('foo'))->treatNullLike(false)->defaultTrue()->getNode()->normalize(null));
        $this->assertFalse((new BooleanNodeDefinition('foo'))->treatNullLike(false)->defaultNull()->getNode()->normalize(null));
        $this->assertFalse((new BooleanNodeDefinition('foo'))->defaultNull()->treatNullLike(false)->getNode()->normalize(null));
    }

    public function testNullIsNormalizedToTrueWhenTheDefaultIsChangedFromNull()
    {
        $this->assertTrue((new BooleanNodeDefinition('foo'))->defaultNull()->defaultFalse()->getNode()->normalize(null));
    }

    public function testSetDeprecated()
    {
        $def = new BooleanNodeDefinition('foo');
        $def->setDeprecated('vendor/package', '1.1', 'The "%path%" node is deprecated.');

        $node = $def->getNode();

        $this->assertTrue($node->isDeprecated());
        $deprecation = $node->getDeprecation($node->getName(), $node->getPath());
        $this->assertSame('The "foo" node is deprecated.', $deprecation['message']);
        $this->assertSame('vendor/package', $deprecation['package']);
        $this->assertSame('1.1', $deprecation['version']);
        $this->assertSame('Since vendor/package 1.1: The "foo" node is deprecated.', $node->getDeprecationMessage());
    }
}
