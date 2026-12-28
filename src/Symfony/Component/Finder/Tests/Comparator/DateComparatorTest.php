<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Finder\Tests\Comparator;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Comparator\DateComparator;

class DateComparatorTest extends TestCase
{
    public function testConstructor()
    {
        try {
            new DateComparator('foobar');
            $this->fail('__construct() throws an \InvalidArgumentException if the test expression is not valid.');
        } catch (\Exception $e) {
            $this->assertInstanceOf(\InvalidArgumentException::class, $e, '__construct() throws an \InvalidArgumentException if the test expression is not valid.');
        }

        try {
            new DateComparator('');
            $this->fail('__construct() throws an \InvalidArgumentException if the test expression is not valid.');
        } catch (\Exception $e) {
            $this->assertInstanceOf(\InvalidArgumentException::class, $e, '__construct() throws an \InvalidArgumentException if the test expression is not valid.');
        }
    }

    #[DataProvider('provideEmptyDateExpressions')]
    public function testRejectEmptyDateExpressions(string $expression)
    {
        $this->expectException(\InvalidArgumentException::class);

        new DateComparator($expression);
    }

    public static function provideEmptyDateExpressions(): iterable
    {
        yield [' '];
        yield ["\t\n"];
        yield ['after '];
        yield ['since  '];
        yield ['> '];
        yield ['<= '];
    }

    #[DataProvider('getTestData')]
    public function testTest($test, $match, $noMatch)
    {
        $c = new DateComparator($test);

        foreach ($match as $m) {
            $this->assertTrue($c->test($m), '->test() tests a string against the expression');
        }

        foreach ($noMatch as $m) {
            $this->assertFalse($c->test($m), '->test() tests a string against the expression');
        }
    }

    public static function getTestData()
    {
        return [
            ['< 2005-10-10', [strtotime('2005-10-09')], [strtotime('2005-10-15')]],
            ['until 2005-10-10', [strtotime('2005-10-09')], [strtotime('2005-10-15')]],
            ['before 2005-10-10', [strtotime('2005-10-09')], [strtotime('2005-10-15')]],
            ['> 2005-10-10', [strtotime('2005-10-15')], [strtotime('2005-10-09')]],
            ['after 2005-10-10', [strtotime('2005-10-15')], [strtotime('2005-10-09')]],
            ['since 2005-10-10', [strtotime('2005-10-15')], [strtotime('2005-10-09')]],
            ['UNTIL 2005-10-10', [strtotime('2005-10-09')], [strtotime('2005-10-15'), strtotime('2005-10-10')]],
            ['Before 2005-10-10', [strtotime('2005-10-09')], [strtotime('2005-10-15'), strtotime('2005-10-10')]],
            ['AFTER 2005-10-10', [strtotime('2005-10-15')], [strtotime('2005-10-09'), strtotime('2005-10-10')]],
            ['Since 2005-10-10', [strtotime('2005-10-15')], [strtotime('2005-10-09'), strtotime('2005-10-10')]],
            ['!= 2005-10-10', [strtotime('2005-10-11')], [strtotime('2005-10-10')]],
            ['2005-10-10', [strtotime('2005-10-10')], [strtotime('2005-10-11')]],
            ['  2005-10-10  ', [strtotime('2005-10-10')], [strtotime('2005-10-11')]],
            [' after 2005-10-10 ', [strtotime('2005-10-15')], [strtotime('2005-10-09')]],
            ['<= 1970-01-01T01:00:00+01:00', [0], [1]],
            ['>= 1970-01-01T01:00:01+01:00', [1], [0]],
            ['== 1970-01-01T00:00:00Z', [0], [1]],
            ['!= 1970-01-01T00:00:00Z', [1], [0]],
        ];
    }
}
