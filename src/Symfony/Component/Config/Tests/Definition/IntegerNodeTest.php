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
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Builder\IntegerNodeDefinition;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Exception\InvalidTypeException;
use Symfony\Component\Config\Definition\IntegerNode;
use Symfony\Component\Config\Definition\NumericNode;

class IntegerNodeTest extends TestCase
{
    #[DataProvider('getValidValues')]
    public function testNormalize(int $value)
    {
        $node = new IntegerNode('test');
        $this->assertSame($value, $node->normalize($value));
    }

    #[DataProvider('getValidValues')]
    public function testValidNonEmptyValues(int $value)
    {
        $node = new IntegerNode('test');
        $node->setAllowEmptyValue(false);

        $this->assertSame($value, $node->finalize($value));
    }

    public static function getValidValues(): array
    {
        return [
            [1798],
            [-678],
            [0],
        ];
    }

    public function testNullIsAcceptedWhenTheDefaultIsNull()
    {
        $node = (new IntegerNodeDefinition('test'))->defaultNull()->min(4)->getNode();

        $this->assertNull($node->normalize(null));
        $this->assertNull($node->finalize(null));
    }

    public function testInvalidValueWhenTheDefaultIsNull()
    {
        $node = (new IntegerNodeDefinition('test'))->defaultNull()->getNode();

        $this->expectException(InvalidTypeException::class);
        $this->expectExceptionMessage('Invalid type for path "test". Expected "int" or "null", but got "string".');

        $node->normalize('foo');
    }

    public function testNullIsRejectedWhenTheDefaultIsNotNull()
    {
        $node = (new IntegerNodeDefinition('test'))->defaultValue(3)->getNode();

        $this->expectException(InvalidTypeException::class);
        $this->expectExceptionMessage('Invalid type for path "test". Expected "int", but got "null".');

        $node->normalize(null);
    }

    #[DataProvider('getInvalidValues')]
    public function testNormalizeThrowsExceptionOnInvalidValues($value)
    {
        $node = new IntegerNode('test');

        $this->expectException(InvalidTypeException::class);

        $node->normalize($value);
    }

    public static function getInvalidValues(): array
    {
        return [
            [null],
            [''],
            ['foo'],
            [true],
            [false],
            [0.0],
            [0.1],
            [[]],
            [['foo' => 'bar']],
            [new \stdClass()],
        ];
    }

    public function testFinalizeAcceptsZeroAtBothBounds()
    {
        $node = new IntegerNode('limit', null, 0, 0);

        $this->assertSame(0, $node->finalize(0));
    }

    #[TestWith([-1, 'too small'])]
    #[TestWith([1, 'too big'])]
    public function testFinalizeRejectsValuesOutsideZeroBounds(int $value, string $message)
    {
        $node = new IntegerNode('limit', null, 0, 0);

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage($message);

        $node->finalize($value);
    }

    public function testFinalizeAcceptsEnvPlaceholderBelowMin()
    {
        $node = new IntegerNode('max_retries', null, 1);
        NumericNode::setPlaceholder('env_BAR', ['int' => 0]);

        try {
            $this->assertSame('env_BAR', $node->finalize('env_BAR'));
        } finally {
            NumericNode::resetPlaceholders();
        }
    }
}
