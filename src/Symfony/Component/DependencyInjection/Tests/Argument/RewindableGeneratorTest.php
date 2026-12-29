<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\DependencyInjection\Tests\Argument;

use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Argument\RewindableGenerator;

class RewindableGeneratorTest extends TestCase
{
    public function testImplementsCountable()
    {
        $this->assertInstanceOf(\Countable::class, new RewindableGenerator(static function () {
            yield 1;
        }, 1));
    }

    public function testSecondIterationStartsFromTheBeginning()
    {
        $generator = new RewindableGenerator(static function () {
            yield 'first' => 1;
            yield 'second' => 2;
        }, 2);

        $this->assertSame(['first' => 1, 'second' => 2], iterator_to_array($generator));
        $this->assertSame(['first' => 1, 'second' => 2], iterator_to_array($generator));
    }

    public function testIteratorsHaveIndependentPositions()
    {
        $generator = new RewindableGenerator(static function () {
            yield 1;
            yield 2;
        }, 2);

        $pairs = [];
        foreach ($generator as $outer) {
            foreach ($generator as $inner) {
                $pairs[] = [$outer, $inner];
            }
        }

        $this->assertSame([[1, 1], [1, 2], [2, 1], [2, 2]], $pairs);
    }

    public function testIterationDoesNotInvokeCountCallback()
    {
        $generator = new RewindableGenerator(static function () {
            yield 'item';
        }, static function () {
            self::fail('Unexpected count call.');
        });

        $this->assertSame(['item'], iterator_to_array($generator));
    }

    public function testCountUsesProvidedValue()
    {
        $generator = new RewindableGenerator(static function () {
            yield 1;
        }, 3);

        $this->assertCount(3, $generator);
    }

    public function testCountUsesProvidedValueAsCallback()
    {
        $called = 0;
        $generator = new RewindableGenerator(static function () {
            yield 1;
        }, static function () use (&$called) {
            ++$called;

            return 3;
        });

        $this->assertSame(0, $called, 'Count callback is called lazily');
        $this->assertCount(3, $generator);

        \count($generator);

        $this->assertSame(1, $called, 'Count callback is called only once');
    }
}
