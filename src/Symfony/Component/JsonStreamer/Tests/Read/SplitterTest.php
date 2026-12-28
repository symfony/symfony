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
use Symfony\Component\JsonStreamer\Exception\UnexpectedValueException;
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

    #[DataProvider('splitMatchesJsonDecodeDataProvider')]
    public function testSplitMatchesJsonDecode(string $json)
    {
        $expected = json_decode($json, true);
        $prefix = '  "prefix", ';

        $resource = fopen('php://temp', 'w');
        fwrite($resource, $prefix.$json.' , "suffix"');
        rewind($resource);

        $method = array_is_list($expected) && '[' === ltrim($json)[0] ? 'splitList' : 'splitDict';

        foreach ([$method, 'splitCollection'] as $method) {
            $boundaries = Splitter::$method($resource, \strlen($prefix), \strlen($json));

            $actual = [];
            foreach ($boundaries as $key => [$offset, $length]) {
                $actual[$key] = json_decode(stream_get_contents($resource, $length, $offset), true);
            }

            $this->assertSame($expected, $actual);
        }
    }

    public static function splitMatchesJsonDecodeDataProvider(): iterable
    {
        $long = str_repeat('a"b\\c{}[],: ', 10_000);

        yield 'list' => ['[1, -2.5e3, true, false, null, "x"]'];
        yield 'dict' => ['{"a": 1, "b": [1, {"c": "d"}], "e": {"f": []}}'];
        yield 'whitespaces' => [" \n\t[ \r\n 1 \n,\t{ \"a\" : [ ] } , \"b\" \n] \n"];
        yield 'escaped strings' => [json_encode(['a"b', 'c\\', '\\"', '{[,:]}', "\u{1F600}", "\n"])];
        yield 'escaped keys' => [json_encode(['a"b' => 1, 'c\\d' => 2, '{[,:]}' => 3, "é\n" => 4])];
        yield 'nested' => [json_encode([[[[['a' => [1, 2, ['b' => '}]']]]]]], ['c' => '"']])];
        yield 'long values' => [json_encode([$long, ['a' => $long], $long])];
        yield 'long keys' => [json_encode([$long => 1, $long.'2' => [$long]])];
        yield 'escape at chunk edge' => [json_encode([str_repeat('a', 65_531).'\\"', 'b'])];
        yield 'nested escape at chunk edge' => [json_encode([[str_repeat('a', 65_530).'\\"', '}'], 'b'])];
        yield 'nested string across chunks' => [json_encode([[str_repeat('a', 65_530).'}],"[{', ['c' => 'd']], 'b'])];
        yield 'nested escapes' => [json_encode([['a' => str_repeat('\\"}', 30_000)], [str_repeat('"]', 30_000)]])];
        yield 'nested string ending at chunk edge' => [json_encode([[str_repeat('a', 65_532), 'b'], 'c'])];
        yield 'nested string starting at chunk edge' => [json_encode([[str_repeat('a', 65_530), 'b'], 'c'])];
    }

    #[DataProvider('splitMatchesJsonDecodeDataProvider')]
    public function testSplitMatchesJsonDecodeWhenRegexFails(string $json)
    {
        $backtrackLimit = ini_set('pcre.backtrack_limit', '1');

        try {
            $this->testSplitMatchesJsonDecode($json);
        } finally {
            ini_set('pcre.backtrack_limit', $backtrackLimit);
        }
    }

    #[DataProvider('listAndCollectionMethodsProvider')]
    public function testSplitWhenStreamIsConsumedBetweenChunks(string $method)
    {
        $json = '['.str_repeat('1, ', 40_000).'1]';
        $resource = fopen('php://temp', 'w');
        fwrite($resource, $json);

        $count = 0;
        foreach (Splitter::$method($resource, 0, \strlen($json)) as $boundary) {
            fseek($resource, 0, \SEEK_END);
            fread($resource, 1);
            ++$count;
        }

        $this->assertSame(40_001, $count);
    }

    #[DataProvider('listAndCollectionMethodsProvider')]
    public function testSplitDoesNotReadCollectionBeforeIteration(string $method)
    {
        $resource = fopen('php://temp', 'w+');
        fwrite($resource, '[1,2]');

        $boundaries = Splitter::$method($resource);

        rewind($resource);
        fwrite($resource, '[10,2]');

        $this->assertSame([[1, 2], [4, 1]], iterator_to_array($boundaries));
    }

    #[DataProvider('changedRootProvider')]
    public function testSplitThrowsOnRootChangedBeforeIteration(string $method, string $initial, string $replacement)
    {
        $resource = fopen('php://temp', 'w+');
        fwrite($resource, $initial);

        $boundaries = Splitter::$method($resource);

        ftruncate($resource, 0);
        rewind($resource);
        fwrite($resource, $replacement);

        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('JSON is not valid.');

        iterator_to_array($boundaries);
    }

    public static function changedRootProvider(): iterable
    {
        yield 'list to dict' => ['splitList', '[1,2]', '{"a":1}'];
        yield 'collection to dict' => ['splitCollection', '[1,2]', '{"a":1}'];
        yield 'dict to list' => ['splitDict', '{"a":1}', '[1,2]'];
        yield 'collection to list' => ['splitCollection', '{"a":1}', '[1,2]'];
        yield 'list to null' => ['splitList', '[1,2]', 'null'];
        yield 'dict to null' => ['splitDict', '{"a":1}', 'null'];
    }

    public static function listAndCollectionMethodsProvider(): iterable
    {
        yield ['splitList'];
        yield ['splitCollection'];
    }

    public function testSplitNonSeekableStream()
    {
        [$resource, $writer] = stream_socket_pair('\\' === \DIRECTORY_SEPARATOR ? \STREAM_PF_INET : \STREAM_PF_UNIX, \STREAM_SOCK_STREAM, \STREAM_IPPROTO_IP);
        fwrite($writer, '[1, {"a":2}]');
        fclose($writer);

        $this->assertSame([[1, 1], [4, 7]], iterator_to_array(Splitter::splitList($resource)));
    }

    #[DataProvider('nonSeekableCollectionDataProvider')]
    public function testSplitCollectionFromNonSeekableStream(string $json, ?array $expectedBoundaries)
    {
        [$resource, $writer] = stream_socket_pair('\\' === \DIRECTORY_SEPARATOR ? \STREAM_PF_INET : \STREAM_PF_UNIX, \STREAM_SOCK_STREAM, \STREAM_IPPROTO_IP);
        fwrite($writer, $json);
        fclose($writer);

        try {
            $boundaries = Splitter::splitCollection($resource);

            $this->assertSame($expectedBoundaries, null !== $boundaries ? iterator_to_array($boundaries) : null);
        } finally {
            fclose($resource);
        }
    }

    public static function nonSeekableCollectionDataProvider(): iterable
    {
        yield 'null' => ['null', null];
        yield 'empty list' => ['[]', []];
        yield 'empty dict' => ['{}', []];
        yield 'list' => ['[1, {"a":2}]', [[1, 1], [4, 7]]];
        yield 'dict' => ['{"k":[10]}', ['k' => [5, 4]]];
        yield 'whitespace' => [" \n[true,false]", [[3, 4], [8, 5]]];
    }

    #[DataProvider('invalidNonSeekableCollectionRootDataProvider')]
    public function testSplitCollectionRejectsInvalidNonSeekableRootBeforeIteration(string $json)
    {
        [$resource, $writer] = stream_socket_pair('\\' === \DIRECTORY_SEPARATOR ? \STREAM_PF_INET : \STREAM_PF_UNIX, \STREAM_SOCK_STREAM, \STREAM_IPPROTO_IP);
        fwrite($writer, $json);
        fclose($writer);

        $this->expectException(InvalidStreamException::class);

        try {
            Splitter::splitCollection($resource);
        } finally {
            fclose($resource);
        }
    }

    public static function invalidNonSeekableCollectionRootDataProvider(): iterable
    {
        yield 'boolean' => ['true'];
        yield 'number' => ['1'];
        yield 'string' => ['"x"'];
        yield 'null followed by scalar' => ['null true'];
        yield 'null followed by collection' => ['null {}'];
        yield 'null prefix' => ['nullx'];
    }

    public function testRejectsLengthBeyondEndOfStream()
    {
        $resource = fopen('php://temp', 'w');
        fwrite($resource, '[1, 2');

        $this->expectException(InvalidStreamException::class);
        $this->expectExceptionMessage('Unterminated JSON.');

        iterator_to_array(Splitter::splitList($resource, 0, 100));
    }

    #[DataProvider('maxDepthDataProvider')]
    public function testMaxDepth(string $json, bool $valid)
    {
        $resource = fopen('php://temp', 'w');
        fwrite($resource, $json);
        rewind($resource);

        if (!$valid) {
            $this->expectException(InvalidStreamException::class);
            $this->expectExceptionMessage('Maximum stack depth of 512 exceeded.');
        }

        iterator_to_array('[' === $json[0] ? Splitter::splitList($resource) : Splitter::splitDict($resource));

        $this->addToAssertionCount(1);
    }

    public static function maxDepthDataProvider(): iterable
    {
        yield 'list below max' => [str_repeat('[', 511).'1'.str_repeat(']', 511), true];
        yield 'list at max' => [str_repeat('[', 512).'1'.str_repeat(']', 512), false];
        yield 'dict at max' => [str_repeat('{"a":', 512).'1'.str_repeat('}', 512), false];
    }

    #[DataProvider('rfc8259ComplianceProvider')]
    public function testRfc8259Compliance(string $name, string $json, bool $valid)
    {
        $resource = fopen('php://temp', 'w');
        fwrite($resource, $json);
        rewind($resource);

        try {
            $boundaries = match (ltrim($json, " \t\n\r")[0] ?? '') {
                '[' => Splitter::splitList($resource),
                '{' => Splitter::splitDict($resource),
                default => [[0, \strlen($json)]],
            };

            foreach ($boundaries as [$offset, $length]) {
                json_decode(stream_get_contents($resource, $length, $offset), flags: \JSON_THROW_ON_ERROR);
            }

            $parsed = true;
        } catch (UnexpectedValueException|\JsonException) {
            $parsed = false;
        }

        $this->assertSame($valid, $parsed, \sprintf('"%s" should%s be parseable.', $name, $valid ? '' : ' not'));
    }

    /**
     * @return iterable<array{0: string, 1: string, 2: bool}>
     */
    public static function rfc8259ComplianceProvider(): iterable
    {
        yield 'string_unpaired_high_surrogate' => ['string_unpaired_high_surrogate', '["\uD800"]', false];
        yield 'string_unpaired_low_surrogate' => ['string_unpaired_low_surrogate', '["\uDC00"]', false];
        yield 'key_unpaired_high_surrogate' => ['key_unpaired_high_surrogate', '{"\uD800":1}', false];
        yield 'key_unpaired_low_surrogate' => ['key_unpaired_low_surrogate', '{"\uDC00":1}', false];

        $testSuitePath = self::getRfc8259TestSuitePath();
        if (null === $testSuitePath) {
            yield 'json-test-suite-missing' => ['JSON Test Suite Missing', '{}', true];

            return;
        }

        $skip = [];

        // Duplicate keys are rejected at the split level.
        yield 'object_duplicated_key' => ['object_duplicated_key', '{"a":"b","a":"c"}', false];
        $skip['y_object_duplicated_key.json'] = true;

        yield 'object_duplicated_key_and_value' => ['object_duplicated_key_and_value', '{"a":"b","a":"b"}', false];
        $skip['y_object_duplicated_key_and_value.json'] = true;

        foreach (glob($testSuitePath.'/test_parsing/*.json') as $file) {
            $filename = basename($file);
            if (isset($skip[$filename]) || str_starts_with($filename, 'i_')) {
                continue;
            }

            $name = substr($filename, 2, -5);
            $valid = str_starts_with($filename, 'y_');

            yield $name => [$name, file_get_contents($file), $valid];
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
            [3, 618, [self::packEntry(17, 603), 1]],
            [622, 2, ['', 0]],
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
        yield 'nested strings across chunks' => [str_repeat('{"a": [', 20).json_encode(array_fill(0, 7000, '"]}[{\\')).str_repeat(']}', 20)];
    }

    public function testSplitSkipsTheLargestNestedCollectionWhenDescribed()
    {
        $resource = fopen('php://temp', 'w');
        // unbalanced inside the largest nested collection, which is skipped as its structure was validated when it was described
        fwrite($resource, '{"a": [1, 2], "b": ['.str_repeat('}', 600).']}');

        $this->assertSame(
            // the skipped collection is described by the rest of the heavy path, which it shares
            ['a' => [6, 6, ['', 0]], 'b' => [19, 602, [self::packEntry(19, 602), 0]]],
            iterator_to_array(Splitter::splitDict($resource, 0, null, [self::packEntry(19, 602), 1])),
        );
    }

    #[DataProvider('hasListKeysDataProvider')]
    public function testHasListKeysMatchesJsonDecode(string $json)
    {
        $resource = fopen('php://temp', 'w');
        fwrite($resource, $json);

        $this->assertSame(array_is_list(json_decode($json, true)), Splitter::hasListKeys($resource, 0, \strlen($json), []));
    }

    public static function hasListKeysDataProvider(): iterable
    {
        yield ['{}'];
        yield ['{"0": 1}'];
        yield ['{"0": 1, "1": [2], "2": {"0": 3}}'];
        yield ['{"1": 1}'];
        yield ['{"0": 1, "2": 2}'];
        yield ['{"a": 1}'];
        yield ['{"\u0030": 1}'];
        yield ['{"00": 1}'];
        yield ['{"-0": 1}'];
        yield ['{"0": 1, "0": 2}'];
        yield ['{"0": 1, "1": 2, "0": 3}'];
        yield ['{"1": 1, "0": 2, "1": 3}'];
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

    #[DataProvider('unexpectedRootDataProvider')]
    public function testSplitRejectsUnexpectedRoot(string $method, string $json, string $expectedMessage)
    {
        $resource = fopen('php://temp', 'w');
        fwrite($resource, $json);
        rewind($resource);

        [$nonSeekableResource, $writer] = stream_socket_pair('\\' === \DIRECTORY_SEPARATOR ? \STREAM_PF_INET : \STREAM_PF_UNIX, \STREAM_SOCK_STREAM, \STREAM_IPPROTO_IP);
        fwrite($writer, $json);
        fclose($writer);

        foreach ([$resource, $nonSeekableResource] as $r) {
            try {
                Splitter::$method($r);
                $this->fail('An exception should have been thrown.');
            } catch (InvalidStreamException $e) {
                $this->assertSame($expectedMessage, $e->getMessage());
            } finally {
                fclose($r);
            }
        }
    }

    /**
     * @return iterable<array{0: string, 1: string, 2: string}>
     */
    public static function unexpectedRootDataProvider(): iterable
    {
        yield ['splitDict', '[1]', 'Unexpected JSON array, expected a JSON object.'];
        yield ['splitList', ' {"a": 1}', 'Unexpected JSON object, expected a JSON array.'];
        yield ['splitDict', '"foo"', 'Unexpected JSON string, expected a JSON object.'];
        yield ['splitDict', 'true', 'Unexpected JSON boolean, expected a JSON object.'];
        yield ['splitDict', 'false', 'Unexpected JSON boolean, expected a JSON object.'];
        yield ['splitDict', '12345', 'Unexpected JSON number, expected a JSON object.'];
        yield ['splitList', '-1.5', 'Unexpected JSON number, expected a JSON array.'];
        yield ['splitList', '1', 'Unexpected JSON number, expected a JSON array.'];
        yield ['splitCollection', '"foo"', 'Unexpected JSON string, expected a JSON array or object.'];
        yield ['splitCollection', 'false', 'Unexpected JSON boolean, expected a JSON array or object.'];
        yield ['splitCollection', '12345', 'Unexpected JSON number, expected a JSON array or object.'];
        yield ['splitList', 'nulll', 'JSON is not valid.'];
        yield ['splitList', 'nul', 'JSON is not valid.'];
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
        yield ['Unterminated JSON.', '{"foo":_'];
        yield ['Expected dict key, but got "100".', '{100'];
        yield ['Got "foo" dict key twice.', '{"foo":1,"foo"'];
        yield 'escaped duplicate' => ['Got "\u0061" dict key twice.', '{"a":1,"\u0061":2}'];
        yield ['Expected dict key, but got', "{\"\x01\":1}"];
        yield ['Expected dict key, but got', "{\"\xff\":1}"];
        yield ['Unexpected "}" token.', '{"a":[},"b":1}'];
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
        yield ['Unexpected "}" token.', '[[1}]'];
        yield ['Unexpected ""b"" token.', '["a" "b"]'];
        yield ['Unterminated JSON.', '[_'];
        yield ['Expected end, but got "100".', '[true] 100'];
    }

    private static function getRfc8259TestSuitePath(): ?string
    {
        $monorepoPath = \dirname(__DIR__, 6).'/vendor/nst/json-test-suite';
        $standalonePath = \dirname(__DIR__, 2).'/vendor/nst/json-test-suite';

        if (file_exists($monorepoPath)) {
            return $monorepoPath;
        }

        return file_exists($standalonePath) ? $standalonePath : null;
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

    private static function packEntry(int $offset, int $length): string
    {
        return pack(8 === \PHP_INT_SIZE ? 'q2' : 'l2', $offset, $length);
    }
}
