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
use Symfony\Component\Config\Definition\Builder\FloatNodeDefinition;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Exception\InvalidTypeException;
use Symfony\Component\Config\Definition\FloatNode;
use Symfony\Component\Config\Definition\NumericNode;

class FloatNodeTest extends TestCase
{
    #[DataProvider('getValidValues')]
    public function testNormalize(int|float $value)
    {
        $node = new FloatNode('test');
        $this->assertSame($value, $node->normalize($value));
    }

    #[DataProvider('getValidValues')]
    public function testValidNonEmptyValues(int|float $value)
    {
        $node = new FloatNode('test');
        $node->setAllowEmptyValue(false);

        $this->assertSame($value, $node->finalize($value));
    }

    public static function getValidValues(): array
    {
        return [
            [1798.0],
            [-678.987],
            [12.56E45],
            [0.0],
            // Integer are accepted too, they will be cast
            [17],
            [-10],
            [0],
        ];
    }

    public function testNullIsAcceptedWhenTheDefaultIsNull()
    {
        $node = (new FloatNodeDefinition('test'))->defaultNull()->min(4)->getNode();

        $this->assertNull($node->normalize(null));
        $this->assertNull($node->finalize(null));
    }

    public function testInvalidValueWhenTheDefaultIsNull()
    {
        $node = (new FloatNodeDefinition('test'))->defaultNull()->getNode();

        $this->expectException(InvalidTypeException::class);
        $this->expectExceptionMessage('Invalid type for path "test". Expected "float" or "null", but got "string".');

        $node->normalize('foo');
    }

    public function testNullIsRejectedWhenTheDefaultIsNotNull()
    {
        $node = (new FloatNodeDefinition('test'))->defaultValue(1.5)->getNode();

        $this->expectException(InvalidTypeException::class);
        $this->expectExceptionMessage('Invalid type for path "test". Expected "float", but got "null".');

        $node->normalize(null);
    }

    #[DataProvider('getInvalidValues')]
    public function testNormalizeThrowsExceptionOnInvalidValues($value)
    {
        $node = new FloatNode('test');

        $this->expectException(InvalidTypeException::class);

        $node->normalize($value);
    }

    public static function getInvalidValues(): array
    {
        return [
            [null],
            [''],
            ['foo'],
            ['0'],
            ['-12.5'],
            ['1e3'],
            [true],
            [false],
            [[]],
            [['foo' => 'bar']],
            [new \stdClass()],
        ];
    }

    public function testNanIsNotTreatedAsPlaceholder()
    {
        $node = new FloatNode('test');
        $node->setFinalValidationClosures([static function (float $value): float {
            throw new InvalidConfigurationException(is_nan($value) ? 'NAN reached the validation closure.' : 'Unexpected value.');
        }]);

        $this->assertNan($node->normalize(\NAN));
        $this->assertSame(1.5, $node->merge(\NAN, 1.5));
        $this->assertNan($node->merge(1.5, \NAN));

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('NAN reached the validation closure.');

        $node->finalize(\NAN);
    }

    public function testFinalizeRejectsNanWithMin()
    {
        $node = new FloatNode('ratio', null, 0);

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('The value NAN is not allowed for path "ratio". Should be a number');

        $node->finalize(\NAN);
    }

    public function testFinalizeRejectsNanWithMax()
    {
        $node = new FloatNode('ratio', null, null, 1);

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('The value NAN is not allowed for path "ratio". Should be a number');

        $node->finalize(\NAN);
    }

    public function testFinalizeAcceptsEnvPlaceholderBelowMin()
    {
        $node = new FloatNode('multiplier', null, 1);
        NumericNode::setPlaceholder('env_FOO', ['float' => 0.0]);

        try {
            $this->assertSame('env_FOO', $node->finalize('env_FOO'));
        } finally {
            NumericNode::resetPlaceholders();
        }
    }
}
