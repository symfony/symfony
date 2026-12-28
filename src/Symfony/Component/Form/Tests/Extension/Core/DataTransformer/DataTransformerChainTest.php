<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Form\Tests\Extension\Core\DataTransformer;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Form\DataTransformerInterface;
use Symfony\Component\Form\Exception\TransformationFailedException;
use Symfony\Component\Form\Extension\Core\DataTransformer\DataTransformerChain;
use Symfony\Component\Form\Tests\Fixtures\FixedDataTransformer;

class DataTransformerChainTest extends TestCase
{
    public function testEmptyChainPreservesTheValue()
    {
        $chain = new DataTransformerChain([]);
        $value = new \stdClass();

        $this->assertSame($value, $chain->transform($value));
        $this->assertSame($value, $chain->reverseTransform($value));
    }

    public function testTransformStopsOnFailure()
    {
        $next = $this->createMock(DataTransformerInterface::class);
        $next->expects($this->never())->method('transform');
        $chain = new DataTransformerChain([new FixedDataTransformer([]), $next]);

        $this->expectException(TransformationFailedException::class);
        $chain->transform('missing');
    }

    public function testReverseTransformStopsOnFailure()
    {
        $previous = $this->createMock(DataTransformerInterface::class);
        $previous->expects($this->never())->method('reverseTransform');
        $chain = new DataTransformerChain([$previous, new FixedDataTransformer([])]);

        $this->expectException(TransformationFailedException::class);
        $chain->reverseTransform('missing');
    }

    public function testTransform()
    {
        $chain = new DataTransformerChain([
            new FixedDataTransformer(['foo' => 'bar']),
            new FixedDataTransformer(['bar' => 'baz']),
        ]);

        $this->assertEquals('baz', $chain->transform('foo'));
    }

    public function testReverseTransform()
    {
        $chain = new DataTransformerChain([
            new FixedDataTransformer(['baz' => 'bar']),
            new FixedDataTransformer(['bar' => 'foo']),
        ]);

        $this->assertEquals('baz', $chain->reverseTransform('foo'));
    }
}
