<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Routing\Tests\Matcher\Dumper;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\Matcher\Dumper\StaticPrefixCollection;
use Symfony\Component\Routing\Route;

class StaticPrefixCollectionTest extends TestCase
{
    #[DataProvider('routeProvider')]
    public function testGrouping(array $routes, $expected)
    {
        $collection = new StaticPrefixCollection('/');

        foreach ($routes as $route) {
            [$path, $name] = $route;
            $staticPrefix = (new Route($path))->compile()->getStaticPrefix();
            $collection->addRoute($staticPrefix, [$name]);
        }

        $dumped = $this->dumpCollection($collection);
        $this->assertEquals($expected, $dumped);
    }

    public static function routeProvider()
    {
        return [
            'Simple - not nested' => [
                [
                    ['/', 'root'],
                    ['/prefix/segment/', 'prefix_segment'],
                    ['/leading/segment/', 'leading_segment'],
                ],
                <<<EOF
                    root
                    prefix_segment
                    leading_segment
                    EOF,
            ],
            'Nested - small group' => [
                [
                    ['/', 'root'],
                    ['/prefix/segment/aa', 'prefix_segment'],
                    ['/prefix/segment/bb', 'leading_segment'],
                ],
                <<<EOF
                    root
                    /prefix/segment/
                    -> prefix_segment
                    -> leading_segment
                    EOF,
            ],
            'Nested - contains item at intersection' => [
                [
                    ['/', 'root'],
                    ['/prefix/segment/', 'prefix_segment'],
                    ['/prefix/segment/bb', 'leading_segment'],
                ],
                <<<EOF
                    root
                    /prefix/segment/
                    -> prefix_segment
                    -> leading_segment
                    EOF,
            ],
            'Simple one level nesting' => [
                [
                    ['/', 'root'],
                    ['/group/segment/', 'nested_segment'],
                    ['/group/thing/', 'some_segment'],
                    ['/group/other/', 'other_segment'],
                ],
                <<<EOF
                    root
                    /group/
                    -> nested_segment
                    -> some_segment
                    -> other_segment
                    EOF,
            ],
            'Retain matching order with groups' => [
                [
                    ['/group/aa/', 'aa'],
                    ['/group/bb/', 'bb'],
                    ['/group/cc/', 'cc'],
                    ['/(.*)', 'root'],
                    ['/group/dd/', 'dd'],
                    ['/group/ee/', 'ee'],
                    ['/group/ff/', 'ff'],
                ],
                <<<EOF
                    /group/
                    -> aa
                    -> bb
                    -> cc
                    root
                    /group/
                    -> dd
                    -> ee
                    -> ff
                    EOF,
            ],
            'Retain complex matching order with groups at base' => [
                [
                    ['/aaa/111/', 'first_aaa'],
                    ['/prefixed/group/aa/', 'aa'],
                    ['/prefixed/group/bb/', 'bb'],
                    ['/prefixed/group/cc/', 'cc'],
                    ['/prefixed/(.*)', 'root'],
                    ['/prefixed/group/dd/', 'dd'],
                    ['/prefixed/group/ee/', 'ee'],
                    ['/prefixed/', 'parent'],
                    ['/prefixed/group/ff/', 'ff'],
                    ['/aaa/222/', 'second_aaa'],
                    ['/aaa/333/', 'third_aaa'],
                ],
                <<<EOF
                    /aaa/
                    -> first_aaa
                    -> second_aaa
                    -> third_aaa
                    /prefixed/
                    -> /prefixed/group/
                    -> -> aa
                    -> -> bb
                    -> -> cc
                    -> root
                    -> /prefixed/group/
                    -> -> dd
                    -> -> ee
                    -> -> ff
                    -> parent
                    EOF,
            ],

            'Group regardless of segments' => [
                [
                    ['/aaa-111/', 'a1'],
                    ['/aaa-222/', 'a2'],
                    ['/aaa-333/', 'a3'],
                    ['/group-aa/', 'g1'],
                    ['/group-bb/', 'g2'],
                    ['/group-cc/', 'g3'],
                ],
                <<<EOF
                    /aaa-
                    -> a1
                    -> a2
                    -> a3
                    /group-
                    -> g1
                    -> g2
                    -> g3
                    EOF,
            ],
        ];
    }

    #[DataProvider('rawPrefixProvider')]
    public function testRawPrefixGrouping(array $routes, string $expected)
    {
        $collection = new StaticPrefixCollection('/');

        foreach ($routes as [$prefix, $name]) {
            $collection->addRoute($prefix, [$name]);
        }

        $this->assertSame($expected, $this->dumpCollection($collection));
    }

    public static function rawPrefixProvider(): array
    {
        return [
            'Merge consecutive fixed-length subpatterns and nest children past subpattern' => [
                [
                    ['/([a-z]{2})/aa', 'a'],
                    ['/([a-z]{2})/bb', 'b'],
                    ['/([a-z]{2})/bc', 'c'],
                    ['/([a-z]+)/dd', 'd'],
                    ['/([a-z]+)/ee', 'e'],
                ],
                <<<EOF
                    /([a-z]{2})/
                    -> a
                    -> /([a-z]{2})/b
                    -> -> b
                    -> -> c
                    d
                    e
                    EOF,
            ],
            'Preserve UTF-8 multibyte boundaries with shared lead bytes' => [
                [
                    ['/é/a', 'e1'],
                    ['/à/a', 'a1'],
                    ['/é/b', 'e2'],
                    ['/à/b', 'a2'],
                ],
                <<<EOF
                    /é/
                    -> e1
                    -> e2
                    /à/
                    -> a1
                    -> a2
                    EOF,
            ],
            'Group escaped leading characters separately' => [
                [
                    ['/\-a', 'd1'],
                    ['/\.a', 'p1'],
                    ['/\-b', 'd2'],
                    ['/\.b', 'p2'],
                ],
                <<<EOF
                    /\-
                    -> d1
                    -> d2
                    /\.
                    -> p1
                    -> p2
                    EOF,
            ],
            'Prefixes that do not start with the prefix of the collection' => [
                [
                    ['/càfe/a', 'r1'],
                    ['nope', 'r2'],
                    ['/café/b', 'r3'],
                ],
                <<<EOF
                    n
                    -> r1
                    -> r2
                    r3
                    EOF,
            ],
        ];
    }

    private function dumpCollection(StaticPrefixCollection $collection, $prefix = '')
    {
        $lines = [];

        foreach ($collection->getRoutes() as $item) {
            if ($item instanceof StaticPrefixCollection) {
                $lines[] = $prefix.$item->getPrefix();
                $lines[] = $this->dumpCollection($item, $prefix.'-> ');
            } else {
                $lines[] = $prefix.implode(' ', $item);
            }
        }

        return implode("\n", $lines);
    }
}
