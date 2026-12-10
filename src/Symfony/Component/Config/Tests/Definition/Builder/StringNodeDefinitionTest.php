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
use Symfony\Component\Config\Definition\Builder\StringNodeDefinition;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;

class StringNodeDefinitionTest extends TestCase
{
    public function testNullIsNormalizedToAnEmptyString()
    {
        $this->assertSame('', (new StringNodeDefinition('foo'))->getNode()->normalize(null));
        $this->assertSame('', (new StringNodeDefinition('foo'))->defaultValue('bar')->getNode()->normalize(null));
    }

    public function testNullIsKeptWhenTheDefaultIsNull()
    {
        $node = (new StringNodeDefinition('foo'))->defaultNull()->getNode();

        $this->assertNull($node->getDefaultValue());
        $this->assertNull($node->finalize($node->normalize(null)));
    }

    public function testNullIsNormalizedToAnEmptyStringWhenTheDefaultIsChangedFromNull()
    {
        $this->assertSame('', (new StringNodeDefinition('foo'))->defaultNull()->defaultValue('bar')->getNode()->normalize(null));
    }

    public function testTreatNullLikeIsNotOverriddenByTheDefault()
    {
        $this->assertSame('baz', (new StringNodeDefinition('foo'))->treatNullLike('baz')->defaultNull()->getNode()->normalize(null));
        $this->assertSame('baz', (new StringNodeDefinition('foo'))->treatNullLike('baz')->defaultValue('bar')->getNode()->normalize(null));
        $this->assertSame('baz', (new StringNodeDefinition('foo'))->defaultNull()->treatNullLike('baz')->getNode()->normalize(null));
    }

    public function testCannotBeEmptyRejectsNullWhenTheDefaultIsNull()
    {
        $node = (new StringNodeDefinition('foo'))->defaultNull()->cannotBeEmpty()->getNode();

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('The path "foo" cannot contain an empty value, but got null.');

        $node->finalize($node->normalize(null));
    }
}
