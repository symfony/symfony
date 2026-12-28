<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\JsonStreamer\Tests\Read;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\JsonStreamer\Exception\InvalidStreamException;
use Symfony\Component\JsonStreamer\Read\Splitter;

class SplitterTest extends TestCase
{
    public function testSplitNull()
    {
        $this->assertListBoundaries(null, 'null');
        $this->assertDictBoundaries(null, 'null');
    }

    public function testSplitList()
    {
        $this->assertListBoundaries([], '[]');
        $this->assertListBoundaries([[1, 3]], '[100]');
        $this->assertListBoundaries([[1, 3], [5, 3]], '[100,200]');
        $this->assertListBoundaries([[1, 1], [3, 5]], '[1,[2,3]]');
        $this->assertListBoundaries([[1, 1], [3, 7]], '[1,{"2":3}]');
    }

    public function testSplitDict()
    {
        $this->assertDictBoundaries([], '{}');
        $this->assertDictBoundaries([], '[]');
        $this->assertDictBoundaries(['k' => [5, 2]], '{"k":10}');
        $this->assertDictBoundaries(['k' => [5, 4]], '{"k":[10]}');
    }

    public function testSplitCollection()
    {
        foreach (['null' => null, '{}' => [], '[]' => [], '{"k":[10]}' => ['k' => [5, 4]], '[100,200]' => [[1, 3], [5, 3]], '[1,[2,3]]' => [[1, 1], [3, 5]]] as $content => $expectedBoundaries) {
            $resource = fopen('php://temp', 'w');
            fwrite($resource, $content);
            rewind($resource);

            $boundaries = Splitter::splitCollection($resource);

            $this->assertSame($expectedBoundaries, null !== $boundaries ? iterator_to_array($boundaries) : null);
        }
    }

    public function testIsList()
    {
        $resource = fopen('php://temp', 'w');
        fwrite($resource, " \n[] {\"k\":[10]}");
        rewind($resource);

        $this->assertTrue(Splitter::isList($resource, 0, 4));
        $this->assertFalse(Splitter::isList($resource, 5, null));
        $this->assertTrue(Splitter::isList($resource, 10, 4));
    }

    public function testSplitDescribesNestedCollectionsWhenTracking()
    {
        $resource = fopen('php://temp', 'w');
        // only nested collections of at least 512 bytes are tracked
        fwrite($resource, '[1,{"a":[[]],"b":['.str_repeat('1,', 300).'1]},[]]');

        $this->assertSame([
            [1, 1, []],
            [3, 618, [self::packEntry(17, 603, 1), 1, 3]],
            [622, 2, ['', 0, 1]],
        ], iterator_to_array(Splitter::splitList($resource, 0, null, [])));
    }

    #[DataProvider('nestedCollectionsDataProvider')]
    public function testSplitWithNestedCollectionsDescribedGivesTheSameBoundaries(string $content)
    {
        $resource = fopen('php://temp', 'w');
        fwrite($resource, $content);

        $split = static function (int $offset, ?int $length, ?array $nested) use (&$split, $resource): array {
            if (!\in_array(trim(stream_get_contents($resource, 1, $offset)), ['[', '{'], true)) {
                return [];
            }

            $boundaries = [];
            foreach (Splitter::splitCollection($resource, $offset, $length, $nested) as $key => $value) {
                $boundaries[] = [$key, $value[0], $value[1], $split($value[0], $value[1], null === $nested ? null : $value[2])];
            }

            return $boundaries;
        };

        $this->assertSame($split(0, null, null), $split(0, null, []));
    }

    public static function nestedCollectionsDataProvider(): iterable
    {
        yield ['[]'];
        yield ['[[], {}, [[]], {"a": {}}]'];
        yield ['{"a": [1, [2, [3, [4]]]], "b": {"c": {"d": "]}["}}, "e": [{"f": "\\"{"}]}'];
        yield ['[{"a": [[1, 2, 3], [4]], "b": {"c": [5, 6], "d": [[7], [8, 9, 10]]}}, [[[]]], {"\\\\": "[{"}]'];
        yield [str_repeat('{"a": [', 30).'1, {"b": [2, 3]}'.str_repeat(']}', 30)];
        yield [str_repeat('{"a": [', 30).str_repeat('[1, {"b": "]"}], ', 100).'{}'.str_repeat(']}', 30)];
        yield ['['.str_repeat('{"a": ['.str_repeat('[0], ', 150).'1]}, ', 3).'{}]'];
    }

    public function testSplitSkipsTheLargestNestedCollectionWhenDescribed()
    {
        $resource = fopen('php://temp', 'w');
        // invalid inside the largest nested collection, which is skipped as it was validated when it was described
        fwrite($resource, '{"a": [1, 2], "b": ['.str_repeat('_,', 300).'_]}');

        $this->assertSame(
            // the skipped collection is described by the rest of the heavy path, which it shares
            ['a' => [6, 6, ['', 0, 1]], 'b' => [19, 603, [self::packEntry(19, 603, 1), 0, 1]]],
            iterator_to_array(Splitter::splitDict($resource, 0, null, [self::packEntry(19, 603, 1), 1, 2])),
        );
    }

    public function testSplitDictDoesNotRetainKeys()
    {
        $countRetainedValues = static function (): int {
            $count = 0;

            foreach ((new \ReflectionClass(Splitter::class))->getStaticProperties() as $value) {
                if (\is_array($value)) {
                    array_walk_recursive($value, static function () use (&$count): void {
                        ++$count;
                    });
                }
            }

            return $count;
        };

        $splitUniqueKeys = static function (int $batch): void {
            for ($i = 0; $i < 100; ++$i) {
                $resource = fopen('php://temp', 'w');
                fwrite($resource, \sprintf('{"key_%d_%d":1}', $batch, $i));
                rewind($resource);

                iterator_to_array((new Splitter())->splitDict($resource));
            }
        };

        $splitUniqueKeys(1);
        $retainedAfterFirstBatch = $countRetainedValues();

        $splitUniqueKeys(2);

        $this->assertSame($retainedAfterFirstBatch, $countRetainedValues());
    }

    public function testSplitDictTimeDoesNotDependOnKeyCollisions()
    {
        $splitSeconds = static function (array $keys): float {
            $resource = fopen('php://temp', 'w+');
            fwrite($resource, '{'.implode(',', \array_map(static fn ($key) => '"'.$key.'":0', $keys)).'}');
            rewind($resource);

            $start = hrtime(true);
            iterator_count(Splitter::splitDict($resource));

            return (hrtime(true) - $start) / 1e9;
        };

        // "Ez" and "FY" have the same hash, and so do all the strings made of as many of them
        $keys = [''];
        for ($i = 0; $i < 15; ++$i) {
            $keys = [...\array_map(static fn ($key) => $key.'Ez', $keys), ...\array_map(static fn ($key) => $key.'FY', $keys)];
        }

        $this->assertLessThan(5 * $splitSeconds(\array_map(static fn ($i) => \sprintf('%030d', $i), range(1, 32768))) + 0.5, $splitSeconds($keys));
    }

    #[DataProvider('splitDictInvalidDataProvider')]
    public function testSplitDictInvalidThrowException(string $expectedMessage, string $content)
    {
        $this->expectException(InvalidStreamException::class);
        $this->expectExceptionMessage($expectedMessage);

        $resource = fopen('php://temp', 'w');
        fwrite($resource, $content);
        rewind($resource);

        iterator_to_array((new Splitter())->splitDict($resource));
    }

    /**
     * @return iterable<array{0: list<array{0: string, 1: string}>}>
     */
    public static function splitDictInvalidDataProvider(): iterable
    {
        yield ['Unterminated JSON.', '{"foo":1'];
        yield ['Unexpected "{" token.', '{{}'];
        yield ['Unexpected "}" token.', '}'];
        yield ['Unexpected "}" token.', '{}}'];
        yield ['Unexpected "," token.', ','];
        yield ['Unexpected "," token.', '{"foo",}'];
        yield ['Unexpected ":" token.', ':'];
        yield ['Unexpected ":" token.', '{:'];
        yield ['Unexpected "0" token.', '{"foo" 0}'];
        yield ['Expected scalar value, but got "_".', '{"foo":_'];
        yield ['Expected dict key, but got "100".', '{100'];
        yield ['Got "foo" dict key twice.', '{"foo":1,"foo"'];
        yield 'integer-like duplicate' => ['Got "1" dict key twice.', '{"1":1,"1":2}'];
        yield ['Expected end, but got ""x"".', '{"a": true} "x"'];
    }

    #[DataProvider('splitListInvalidDataProvider')]
    public function testSplitListInvalidThrowException(string $expectedMessage, string $content)
    {
        $this->expectException(InvalidStreamException::class);
        $this->expectExceptionMessage($expectedMessage);

        $resource = fopen('php://temp', 'w');
        fwrite($resource, $content);
        rewind($resource);

        iterator_to_array((new Splitter())->splitList($resource));
    }

    /**
     * @return iterable<array{0: string, 1: string}>
     */
    public static function splitListInvalidDataProvider(): iterable
    {
        yield ['Unterminated JSON.', '[100'];
        yield ['Unexpected "[" token.', '[]['];
        yield ['Unexpected "]" token.', ']'];
        yield ['Unexpected "]" token.', '[]]'];
        yield ['Unexpected "," token.', ','];
        yield ['Unexpected "," token.', '[100,,]'];
        yield ['Unexpected ":" token.', ':'];
        yield ['Unexpected ":" token.', '[100:'];
        yield ['Unexpected "0" token.', '[1 0]'];
        yield ['Expected scalar value, but got "_".', '[_'];
        yield ['Expected end, but got "100".', '{"a": true} 100'];
    }

    private function assertListBoundaries(?array $expectedBoundaries, string $content): void
    {
        $resource = fopen('php://temp', 'w');
        fwrite($resource, $content);
        rewind($resource);

        $boundaries = (new Splitter())->splitList($resource);
        $boundaries = null !== $boundaries ? iterator_to_array($boundaries) : null;

        $this->assertSame($expectedBoundaries, $boundaries);

        $resource = fopen('php://temp', 'w');
        fwrite($resource, $content);
        rewind($resource);

        $boundaries = (new Splitter())->splitList($resource, 0, null);
        $boundaries = null !== $boundaries ? iterator_to_array($boundaries) : null;

        $this->assertSame($expectedBoundaries, $boundaries);
    }

    private function assertDictBoundaries(?array $expectedBoundaries, string $content): void
    {
        $resource = fopen('php://temp', 'w');
        fwrite($resource, $content);
        rewind($resource);

        $boundaries = (new Splitter())->splitDict($resource);
        $boundaries = null !== $boundaries ? iterator_to_array($boundaries) : null;

        $this->assertSame($expectedBoundaries, $boundaries);

        $resource = fopen('php://temp', 'w');
        fwrite($resource, $content);
        rewind($resource);

        $boundaries = (new Splitter())->splitDict($resource, 0, null);
        $boundaries = null !== $boundaries ? iterator_to_array($boundaries) : null;

        $this->assertSame($expectedBoundaries, $boundaries);
    }

    private static function packEntry(int $offset, int $length, int $depth): string
    {
        return pack(8 === \PHP_INT_SIZE ? 'q3' : 'l3', $offset, $length, $depth);
    }
}
