<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Serializer\Tests\Encoder;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Serializer\Encoder\CsvEncoder;
use Symfony\Component\Serializer\Exception\InvalidArgumentException;
use Symfony\Component\Serializer\Exception\NotEncodableValueException;
use Symfony\Component\Serializer\Exception\UnexpectedValueException;

/**
 * @author Kévin Dunglas <dunglas@gmail.com>
 */
class CsvEncoderTest extends TestCase
{
    private CsvEncoder $encoder;

    protected function setUp(): void
    {
        $this->encoder = new CsvEncoder();
    }

    public function testDecodeIterableReadsFromTheCurrentStreamPosition()
    {
        $stream = fopen('php://temp', 'w+');
        fwrite($stream, "skip\n\xEF\xBB\xBF\"id\";item.name\n1;\"red\nshirt\"\n2;hat\n");
        fseek($stream, 5);

        $rows = $this->encoder->decodeIterable($stream, [CsvEncoder::DELIMITER_KEY => ';']);
        $this->assertSame(['id' => '1', 'item' => ['name' => "red\nshirt"]], $rows->current());
        unset($rows);

        $this->assertSame("2;hat\n", fgets($stream));
        fclose($stream);
    }

    public function testDecodeIterableLeavesTheStreamOpenAfterReading()
    {
        $stream = fopen('php://temp', 'w+');
        fwrite($stream, "\nvalue\n");
        rewind($stream);

        $this->assertSame([[0 => 'value']], iterator_to_array($this->encoder->decodeIterable($stream)));
        $this->assertTrue(feof($stream));
        fclose($stream);
    }

    public function testDecodeIterableRejectsInvalidInput()
    {
        $this->expectException(InvalidArgumentException::class);

        iterator_to_array($this->encoder->decodeIterable([]));
    }

    public function testDecodeIterableOnlyDecodesRequestedRows()
    {
        $rows = $this->encoder->decodeIterable("id,item,item.name\n1,red\n2,blue,shirt\n");

        $this->assertSame(['id' => '1', 'item' => 'red'], $rows->current());

        $this->expectException(NotEncodableValueException::class);
        $this->expectExceptionMessage('CSV header "item" cannot be both a value and a nested array.');
        $rows->next();
    }

    public function testDecodeIterablePreservesRowShapeAndKeys()
    {
        $csv = "\xEF\xBB\xBFid;item.name\n1;\"red\nshirt\"\n2;hat\n";
        $rows = $this->encoder->decodeIterable($csv, [CsvEncoder::DELIMITER_KEY => ';']);

        $this->assertSame([
            ['id' => '1', 'item' => ['name' => "red\nshirt"]],
            ['id' => '2', 'item' => ['name' => 'hat']],
        ], iterator_to_array($rows));
    }

    public function testDecodeIterableAlwaysYieldsRows()
    {
        $encoder = new CsvEncoder([CsvEncoder::AS_COLLECTION_KEY => false, CsvEncoder::NO_HEADERS_KEY => true]);
        $context = [CsvEncoder::HEADERS_KEY => ['id', 'name']];

        $this->assertSame([], iterator_to_array($encoder->decodeIterable('')));
        $this->assertSame([['id' => '1', 'name' => 'red']], iterator_to_array($encoder->decodeIterable("1,red\n", $context)));
        $this->assertSame(['id' => '1', 'name' => 'red'], $encoder->decode("1,red\n", 'csv', $context));
    }

    public function testDecodeFlatRowsWithMissingAndExtraColumns()
    {
        $csv = "id,,price\n1,red,12\n2,blue\n3,green,15,extra\n";

        $this->assertSame([
            ['id' => '1', 1 => 'red', 'price' => '12'],
            ['id' => '2', 1 => 'blue'],
            ['id' => '3', 1 => 'green', 'price' => '15'],
        ], $this->encoder->decode($csv, 'csv'));
    }

    public function testDecodeEmptyNestedHeaderSegments()
    {
        $this->assertSame([
            ['id' => '1', 'item' => [1 => 'red', 'price' => '12']],
        ], $this->encoder->decode("id,item.,item.price\n1,red,12\n", 'csv', [CsvEncoder::AS_COLLECTION_KEY => true]));
    }

    public function testEncodeFlatRowsFollowedByRowsThatNeedFlattening()
    {
        $rows = [
            ['id' => 1, 'active' => 1],
            ['id' => 2, 'active' => false],
            ['id' => 3, 'active' => true, 'item' => ['price' => 12]],
        ];

        $this->assertSame("id,active,item.price\n1,1,\n2,0,\n3,1,12\n", $this->encoder->encode($rows, 'csv'));
    }

    #[\PHPUnit\Framework\Attributes\RequiresPhpExtension('pcntl')]
    #[\PHPUnit\Framework\Attributes\RequiresPhpExtension('posix')]
    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    #[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
    public function testDecodeRejectsIncompleteTemporaryStream()
    {
        pcntl_signal(\SIGXFSZ, \SIG_IGN);
        if (!posix_setrlimit(\POSIX_RLIMIT_FSIZE, 65536, 65536)) {
            $this->markTestSkipped('Cannot limit the size of files.');
        }

        $this->expectException(NotEncodableValueException::class);
        $this->expectExceptionMessage('Failed to write CSV data to the temporary stream.');
        (new CsvEncoder())->decode("id,value\n1,".str_repeat('a', 3 * 1024 * 1024)."\n2,last\n", 'csv');
    }

    public function testTrueFalseValues()
    {
        $data = [
            'string' => 'foo',
            'int' => 2,
            'false' => false,
            'true' => true,
            'int_one' => 1,
            'string_one' => '1',
        ];

        // Check that true and false are appropriately handled
        $this->assertSame($csv = <<<'CSV'
            string,int,false,true,int_one,string_one
            foo,2,0,1,1,1

            CSV,
            $this->encoder->encode($data, 'csv')
        );

        $this->assertSame([
            'string' => 'foo',
            'int' => '2',
            'false' => '0',
            'true' => '1',
            'int_one' => '1',
            'string_one' => '1',
        ], $this->encoder->decode($csv, 'csv', [CsvEncoder::AS_COLLECTION_KEY => false]));
    }

    #[\PHPUnit\Framework\Attributes\RequiresPhpExtension('pcntl')]
    #[\PHPUnit\Framework\Attributes\RequiresPhpExtension('posix')]
    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    #[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
    public function testEncodeRejectsIncompleteExport()
    {
        pcntl_signal(\SIGXFSZ, \SIG_IGN);
        if (!posix_setrlimit(\POSIX_RLIMIT_FSIZE, 65536, 65536)) {
            $this->markTestSkipped('Cannot limit the size of files.');
        }

        $this->expectException(NotEncodableValueException::class);
        $this->encoder->encode([['value' => str_repeat('a', 3 * 1024 * 1024)]], 'csv');
    }

    public function testDoubleQuotesAndSlashes()
    {
        $this->assertSame($csv = <<<'CSV'
            0,1,2,3,4,5
            ,"""","foo""","\""",\,foo\

            CSV,
            $this->encoder->encode($data = ['', '"', 'foo"', '\\"', '\\', 'foo\\'], 'csv')
        );

        $this->assertSame($data, $this->encoder->decode($csv, 'csv', [CsvEncoder::AS_COLLECTION_KEY => false]));
    }

    public function testSingleSlash()
    {
        $this->assertSame($csv = "0\n\\\n", $this->encoder->encode($data = ['\\'], 'csv'));
        $this->assertSame($data, $this->encoder->decode($csv, 'csv', [CsvEncoder::AS_COLLECTION_KEY => false]));
        $this->assertSame($data, $this->encoder->decode(trim($csv), 'csv', [CsvEncoder::AS_COLLECTION_KEY => false]));
    }

    public function testSupportEncoding()
    {
        $this->assertTrue($this->encoder->supportsEncoding('csv'));
        $this->assertFalse($this->encoder->supportsEncoding('foo'));
    }

    public function testEncode()
    {
        $value = ['foo' => 'hello', 'bar' => 'hey ho'];

        $this->assertEquals(<<<'CSV'
            foo,bar
            hello,"hey ho"

            CSV,
            $this->encoder->encode($value, 'csv')
        );
    }

    public function testEncodeCollection()
    {
        $value = [
            ['foo' => 'hello', 'bar' => 'hey ho'],
            ['foo' => 'hi', 'bar' => 'let\'s go'],
        ];

        $this->assertEquals(<<<'CSV'
            foo,bar
            hello,"hey ho"
            hi,"let's go"

            CSV,
            $this->encoder->encode($value, 'csv')
        );
    }

    public function testEncodePlainIndexedArray()
    {
        $this->assertEquals(<<<'CSV'
            0,1,2
            a,b,c

            CSV,
            $this->encoder->encode(['a', 'b', 'c'], 'csv')
        );
    }

    public function testEncodeNonArray()
    {
        $this->assertEquals(<<<'CSV'
            0
            foo

            CSV,
            $this->encoder->encode('foo', 'csv')
        );
    }

    public function testEncodeNestedArrays()
    {
        $value = ['foo' => 'hello', 'bar' => [
            ['id' => 'yo', 1 => 'wesh'],
            ['baz' => 'Halo', 'foo' => 'olá'],
        ]];

        $this->assertEquals(<<<'CSV'
            foo,bar.0.id,bar.0.1,bar.1.baz,bar.1.foo
            hello,yo,wesh,Halo,olá

            CSV,
            $this->encoder->encode($value, 'csv')
        );
    }

    public function testEncodeCustomSettings()
    {
        $this->encoder = new CsvEncoder([
            CsvEncoder::DELIMITER_KEY => ';',
            CsvEncoder::ENCLOSURE_KEY => "'",
            CsvEncoder::KEY_SEPARATOR_KEY => '-',
        ]);

        $value = ['a' => 'he\'llo', 'c' => ['d' => 'foo']];

        $this->assertEquals(<<<'CSV'
            a;c-d
            'he''llo';foo

            CSV,
            $this->encoder->encode($value, 'csv')
        );
    }

    public function testEncodeCustomSettingsPassedInContext()
    {
        $value = ['a' => 'he\'llo', 'c' => ['d' => 'foo']];

        $this->assertSame(<<<'CSV'
            a;c-d
            'he''llo';foo

            CSV,
            $this->encoder->encode($value, 'csv', [
                CsvEncoder::DELIMITER_KEY => ';',
                CsvEncoder::ENCLOSURE_KEY => "'",
                CsvEncoder::KEY_SEPARATOR_KEY => '-',
            ])
        );
    }

    public function testEncodeCustomSettingsPassedInConstructor()
    {
        $encoder = new CsvEncoder([
            CsvEncoder::DELIMITER_KEY => ';',
            CsvEncoder::ENCLOSURE_KEY => "'",
            CsvEncoder::KEY_SEPARATOR_KEY => '-',
        ]);
        $value = ['a' => 'he\'llo', 'c' => ['d' => 'foo']];

        $this->assertSame(<<<'CSV'
            a;c-d
            'he''llo';foo

            CSV,
            $encoder->encode($value, 'csv')
        );
    }

    #[DataProvider('provideConflictingColumns')]
    public function testEncodeRejectsConflictingColumns(array $row, string $separator)
    {
        $this->expectException(NotEncodableValueException::class);

        $this->encoder->encode([$row], 'csv', [CsvEncoder::KEY_SEPARATOR_KEY => $separator]);
    }

    public static function provideConflictingColumns(): iterable
    {
        yield [['user.name' => 'Alice', 'user' => ['name' => 'Bob']], '.'];
        yield [['user' => ['name' => null], 'user/name' => 'Bob'], '/'];
    }

    public function testEncodeEmptyArray()
    {
        $this->assertEquals("\n\n", $this->encoder->encode([], 'csv'));
        $this->assertEquals("\n\n", $this->encoder->encode([[]], 'csv'));
        $this->assertEquals("\n\n", $this->encoder->encode([['' => null]], 'csv'));
    }

    public function testDecodeEmptyData()
    {
        $data = $this->encoder->decode("\n\n", 'csv');

        $this->assertSame([[0 => null]], $data);
    }

    public function testMultipleEmptyHeaderNamesWithSeparator()
    {
        $this->assertSame([['', [1 => '']]], $this->encoder->decode(',.
,', 'csv'));
    }

    public function testEncodeVariableStructure()
    {
        $value = [
            ['a' => ['foo', 'bar']],
            ['a' => [], 'b' => 'baz'],
            ['a' => ['bar', 'foo'], 'c' => 'pong'],
        ];
        $csv = <<<CSV
            a.0,a.1,c,b
            foo,bar,,
            ,,,baz
            bar,foo,pong,

            CSV;

        $this->assertEquals($csv, $this->encoder->encode($value, 'csv'));
    }

    public function testEncodeInsertsNewColumnsAfterThePrecedingColumnOfTheirRow()
    {
        $value = [
            [],
            ['id' => 1, 'total' => 2],
            ['id' => 3, 'é' => 4, 7 => 5, 'total' => 6],
            ['new' => 7, 'id' => 8, '07' => 9],
            ['total' => 10, 'last' => 11],
            ['other' => 12],
        ];

        $this->assertSame(<<<'CSV'
            id,07,é,7,total,last,new,other
            ,,,,,,,
            1,,,,2,,,
            3,,4,5,6,,,
            8,9,,,,,7,
            ,,,,10,11,,
            ,,,,,,,12

            CSV, $this->encoder->encode($value, 'csv'));
    }

    public function testEncodeCustomHeaders()
    {
        $context = [
            CsvEncoder::HEADERS_KEY => [
                'b',
                'c',
            ],
        ];
        $value = [
            ['a' => 'foo', 'b' => 'bar'],
        ];
        $csv = <<<CSV
            b,c,a
            bar,,foo

            CSV;

        $this->assertEquals($csv, $this->encoder->encode($value, 'csv', $context));
    }

    public function testEncodeWithAssociativeHeaders()
    {
        $data = [
            ['firstName' => 'Alice', 'lastName' => 'A', 'age' => 30],
            ['firstName' => 'Bob', 'lastName' => 'B', 'age' => 25],
        ];

        $this->assertSame(
            "Prénom,Nom\nAlice,A\nBob,B\n",
            $this->encoder->encode($data, 'csv', [
                CsvEncoder::HEADERS_KEY => ['Prénom' => 'firstName', 'Nom' => 'lastName'],
            ])
        );
    }

    public function testEncodeWithAssociativeHeadersAndNestedPaths()
    {
        $data = [
            ['user' => ['first' => 'Alice', 'last' => 'A']],
            ['user' => ['first' => 'Bob', 'last' => 'B']],
        ];

        $this->assertSame(
            "firstName,lastName\nAlice,A\nBob,B\n",
            $this->encoder->encode($data, 'csv', [
                CsvEncoder::HEADERS_KEY => ['firstName' => 'user.first', 'lastName' => 'user.last'],
            ])
        );
    }

    public function testEncodeWithAssociativeHeadersFillsMissingPathsWithEmptyString()
    {
        $data = [
            ['firstName' => 'Alice', 'lastName' => 'A'],
            ['firstName' => 'Bob', 'lastName' => 'B'],
        ];

        $this->assertSame(
            "Prénom,Missing\nAlice,\nBob,\n",
            $this->encoder->encode($data, 'csv', [
                CsvEncoder::HEADERS_KEY => ['Prénom' => 'firstName', 'Missing' => 'unknown'],
            ])
        );
    }

    public function testEncodeWithAssociativeHeadersHonorsKeySeparator()
    {
        $data = [
            ['user' => ['first' => 'Alice']],
            ['user' => ['first' => 'Bob']],
        ];

        $this->assertSame(
            "firstName\nAlice\nBob\n",
            $this->encoder->encode($data, 'csv', [
                CsvEncoder::KEY_SEPARATOR_KEY => '-',
                CsvEncoder::HEADERS_KEY => ['firstName' => 'user-first'],
            ])
        );
    }

    public function testEncodeWithAssociativeHeadersAndNoHeaders()
    {
        $data = [
            ['firstName' => 'Alice', 'lastName' => 'A'],
            ['firstName' => 'Bob', 'lastName' => 'B'],
        ];

        $this->assertSame(
            "Alice,A\nBob,B\n",
            $this->encoder->encode($data, 'csv', [
                CsvEncoder::NO_HEADERS_KEY => true,
                CsvEncoder::HEADERS_KEY => ['Prénom' => 'firstName', 'Nom' => 'lastName'],
            ])
        );
    }

    public function testEncodeFormulas()
    {
        $this->encoder = new CsvEncoder([CsvEncoder::ESCAPE_FORMULAS_KEY => true]);

        $this->assertSame(<<<'CSV'
            0
            '=2+3

            CSV,
            $this->encoder->encode(['=2+3'], 'csv')
        );

        $this->assertSame(<<<'CSV'
            0
            '-2+3

            CSV,
            $this->encoder->encode(['-2+3'], 'csv')
        );

        $this->assertSame(<<<'CSV'
            0
            '+2+3

            CSV,
            $this->encoder->encode(['+2+3'], 'csv')
        );

        $this->assertSame(<<<'CSV'
            0
            '@MyDataColumn

            CSV,
            $this->encoder->encode(['@MyDataColumn'], 'csv')
        );

        $this->assertSame(<<<'CSV'
            0
            "'	tab"

            CSV,
            $this->encoder->encode(["\ttab"], 'csv')
        );

        $this->assertSame(<<<'CSV'
            0
            "'
            line feed"

            CSV,
            $this->encoder->encode(["\nline feed"], 'csv')
        );

        $this->assertSame(<<<'CSV'
            0
            "'=1+2"";=1+2"

            CSV,
            $this->encoder->encode(['=1+2";=1+2'], 'csv')
        );

        $this->assertSame(<<<'CSV'
            0
            "'=1+2'"" ;,=1+2"

            CSV,
            $this->encoder->encode(['=1+2\'" ;,=1+2'], 'csv')
        );
    }

    public function testEncodeDuplicateHeaders()
    {
        $context = [CsvEncoder::HEADERS_KEY => ['name', 'id', 'name']];
        $rows = [['id' => 1, 'name' => 'Alice', 'city' => 'Paris']];

        $this->assertSame("name,id,city\nAlice,1,Paris\n", $this->encoder->encode($rows, 'csv', $context));
    }

    public function testEncodeFormulasInHeaders()
    {
        $this->encoder = new CsvEncoder([CsvEncoder::ESCAPE_FORMULAS_KEY => true]);

        $this->assertSame(<<<'CSV'
            '=1+2,a.=3,'-b
            1,2,3

            CSV, $this->encoder->encode([['=1+2' => 1, 'a' => ['=3' => 2], '-b' => 3]], 'csv'));

        $this->assertSame(<<<'CSV'
            '@c,d
            ,

            CSV, $this->encoder->encode([[]], 'csv', [CsvEncoder::HEADERS_KEY => ['@c', 'd']]));
    }

    #[TestWith(["\n=1+1"])]
    #[TestWith(["\0=1+1"])]
    #[TestWith(["\u{FF1D}1+1"])]
    #[TestWith(["\u{FF0B}1+1"])]
    #[TestWith(["\u{FF0D}1+1"])]
    #[TestWith(["\u{FF20}SUM(1,1)"])]
    public function testEncodeFormulasWithLessCommonStartCharacters(string $value)
    {
        $this->assertStringContainsString("'".$value, $this->encoder->encode([$value], 'csv', [CsvEncoder::ESCAPE_FORMULAS_KEY => true]));
        $this->assertStringContainsString("'".$value, $this->encoder->encode([[$value => 1]], 'csv', [CsvEncoder::ESCAPE_FORMULAS_KEY => true]));
        $this->assertStringNotContainsString("'", $this->encoder->encode([$value], 'csv'));
    }

    public function testDoNotEncodeFormulas()
    {
        $this->assertSame(<<<'CSV'
            0
            =2+3

            CSV,
            $this->encoder->encode(['=2+3'], 'csv')
        );

        $this->assertSame(<<<'CSV'
            0
            -2+3

            CSV,
            $this->encoder->encode(['-2+3'], 'csv')
        );

        $this->assertSame(<<<'CSV'
            0
            +2+3

            CSV,
            $this->encoder->encode(['+2+3'], 'csv')
        );

        $this->assertSame(<<<'CSV'
            0
            @MyDataColumn

            CSV,
            $this->encoder->encode(['@MyDataColumn'], 'csv')
        );

        $this->assertSame(<<<'CSV'
            0
            "	tab"

            CSV,
            $this->encoder->encode(["\ttab"], 'csv')
        );

        $this->assertSame(<<<'CSV'
            0
            "=1+2"";=1+2"

            CSV,
            $this->encoder->encode(['=1+2";=1+2'], 'csv')
        );

        $this->assertSame(<<<'CSV'
            0
            "=1+2'"" ;,=1+2"

            CSV,
            $this->encoder->encode(['=1+2\'" ;,=1+2'], 'csv')
        );
    }

    public function testEncodeFormulasWithSettingsPassedInContext()
    {
        $this->assertSame(<<<'CSV'
            0
            '=2+3

            CSV,
            $this->encoder->encode(['=2+3'], 'csv', [
                CsvEncoder::ESCAPE_FORMULAS_KEY => true,
            ])
        );

        $this->assertSame(<<<'CSV'
            0
            '-2+3

            CSV,
            $this->encoder->encode(['-2+3'], 'csv', [
                CsvEncoder::ESCAPE_FORMULAS_KEY => true,
            ])
        );

        $this->assertSame(<<<'CSV'
            0
            '+2+3

            CSV,
            $this->encoder->encode(['+2+3'], 'csv', [
                CsvEncoder::ESCAPE_FORMULAS_KEY => true,
            ])
        );

        $this->assertSame(<<<'CSV'
            0
            '@MyDataColumn

            CSV,
            $this->encoder->encode(['@MyDataColumn'], 'csv', [
                CsvEncoder::ESCAPE_FORMULAS_KEY => true,
            ])
        );

        $this->assertSame(<<<'CSV'
            0
            "'	tab"

            CSV,
            $this->encoder->encode(["\ttab"], 'csv', [
                CsvEncoder::ESCAPE_FORMULAS_KEY => true,
            ])
        );

        $this->assertSame(<<<'CSV'
            0
            "'
            line feed"

            CSV,
            $this->encoder->encode(["\nline feed"], 'csv', [
                CsvEncoder::ESCAPE_FORMULAS_KEY => true,
            ])
        );

        $this->assertSame(<<<'CSV'
            0
            "'=1+2"";=1+2"

            CSV,
            $this->encoder->encode(['=1+2";=1+2'], 'csv', [
                CsvEncoder::ESCAPE_FORMULAS_KEY => true,
            ])
        );

        $this->assertSame(<<<'CSV'
            0
            "'=1+2'"" ;,=1+2"

            CSV,
            $this->encoder->encode(['=1+2\'" ;,=1+2'], 'csv', [
                CsvEncoder::ESCAPE_FORMULAS_KEY => true,
            ])
        );
    }

    public function testEncodeWithoutHeader()
    {
        $this->assertSame(<<<'CSV'
            a,b
            c,d

            CSV,
            $this->encoder->encode([['a', 'b'], ['c', 'd']], 'csv', [
                CsvEncoder::NO_HEADERS_KEY => true,
            ])
        );
        $encoder = new CsvEncoder([CsvEncoder::NO_HEADERS_KEY => true]);
        $this->assertSame(<<<'CSV'
            a,b
            c,d

            CSV,
            $encoder->encode([['a', 'b'], ['c', 'd']], 'csv', [
                CsvEncoder::NO_HEADERS_KEY => true,
            ])
        );
    }

    public function testEncodeArrayObject()
    {
        $value = new \ArrayObject(['foo' => 'hello', 'bar' => 'hey ho']);

        $this->assertEquals(<<<'CSV'
            foo,bar
            hello,"hey ho"

            CSV,
            $this->encoder->encode($value, 'csv')
        );

        $value = new \ArrayObject();

        $this->assertEquals("\n", $this->encoder->encode($value, 'csv'));
    }

    public function testEncodeNestedArrayObject()
    {
        $value = new \ArrayObject(['foo' => new \ArrayObject(['nested' => 'value']), 'bar' => new \ArrayObject(['another' => 'word'])]);

        $this->assertEquals(<<<'CSV'
            foo.nested,bar.another
            value,word

            CSV,
            $this->encoder->encode($value, 'csv')
        );
    }

    public function testEncodeEmptyArrayObject()
    {
        $value = new \ArrayObject();
        $this->assertEquals("\n", $this->encoder->encode($value, 'csv'));

        $value = ['foo' => new \ArrayObject()];
        $this->assertEquals("\n\n", $this->encoder->encode($value, 'csv'));
    }

    public function testSupportsDecoding()
    {
        $this->assertTrue($this->encoder->supportsDecoding('csv'));
        $this->assertFalse($this->encoder->supportsDecoding('foo'));
    }

    public function testDecodeAsSingle()
    {
        $expected = ['foo' => 'a', 'bar' => 'b'];

        $this->assertEquals($expected, $this->encoder->decode(<<<'CSV'
            foo,bar
            a,b
            CSV,
            'csv',
            [CsvEncoder::AS_COLLECTION_KEY => false]
        ));
    }

    public function testDecodeCollection()
    {
        $expected = [
            ['foo' => 'a', 'bar' => 'b'],
            ['foo' => 'c', 'bar' => 'd'],
            ['foo' => 'f'],
        ];

        $this->assertEquals($expected, $this->encoder->decode(<<<'CSV'
            foo,bar
            a,b
            c,d
            f

            CSV,
            'csv'
        ));
    }

    public function testDecode()
    {
        $expected = [
            ['foo' => 'a'],
        ];

        $this->assertEquals($expected, $this->encoder->decode(<<<'CSV'
            foo
            a

            CSV,
            'csv'
        ));
    }

    public function testDecodeSkipsEmptyLines()
    {
        $expected = [
            ['a' => '1', 'b' => '2'],
            ['a' => '3', 'b' => '4'],
        ];

        $this->assertSame($expected, $this->encoder->decode("a,b\n1,2\n\n3,4\n", 'csv'));
        $this->assertSame($expected, $this->encoder->decode("a,b\n1,2\n\n\n3,4\n", 'csv'));
        $this->assertSame([['a' => '1', 'b' => '2']], $this->encoder->decode("a,b\n1,2\n\n", 'csv'));
    }

    public function testDecodeSkipsEmptyLineBeforeHeader()
    {
        $this->assertSame([['a' => '1', 'b' => '2']], $this->encoder->decode("\na,b\n1,2\n", 'csv'));
    }

    public function testDecodeWithoutHeaderSkipsEmptyLines()
    {
        $this->assertSame([['1', '2'], ['3', '4']], $this->encoder->decode("1,2\n\n3,4\n", 'csv', [CsvEncoder::NO_HEADERS_KEY => true]));
        $this->assertSame([['1', '2'], ['3', '4']], $this->encoder->decode("\n1,2\n\n3,4\n", 'csv', [CsvEncoder::NO_HEADERS_KEY => true]));
    }

    public function testDecodeKeepsEmptyLinesOfSingleColumnDocument()
    {
        $this->assertSame([['name' => 'alice'], ['name' => null], ['name' => 'bob'], ['name' => null]], $this->encoder->decode("name\nalice\n\nbob\n\n", 'csv'));
        $this->assertSame([['name' => null]], $this->encoder->decode("name\n\n", 'csv'));
        $this->assertSame([[null], ['x'], [null]], $this->encoder->decode("\nx\n\n", 'csv', [CsvEncoder::NO_HEADERS_KEY => true]));
    }

    public function testEncodeDecodeSingleColumnWithEmptyValues()
    {
        $data = [['name' => null], ['name' => 'alice'], ['name' => null]];

        $this->assertSame($data, $this->encoder->decode($this->encoder->encode($data, 'csv'), 'csv'));
    }

    public function testDecodeToManyRelation()
    {
        $expected = [
            ['foo' => 'bar', 'relations' => [['a' => 'b'], ['a' => 'b']]],
            ['foo' => 'bat', 'relations' => [['a' => 'b'], ['a' => '']]],
            ['foo' => 'bat', 'relations' => [['a' => 'b']]],
            ['foo' => 'baz', 'relations' => [['a' => 'c'], ['a' => 'c']]],
        ];

        $this->assertEquals($expected, $this->encoder->decode(<<<'CSV'
            foo,relations.0.a,relations.1.a
            bar,b,b
            bat,b,
            bat,b
            baz,c,c
            CSV,
            'csv'
        ));
    }

    public function testDecodeNestedArrays()
    {
        $expected = [
            ['foo' => 'a', 'bar' => ['baz' => ['bat' => 'b']]],
            ['foo' => 'c', 'bar' => ['baz' => ['bat' => 'd']]],
        ];

        $this->assertEquals($expected, $this->encoder->decode(<<<'CSV'
            foo,bar.baz.bat
            a,b
            c,d
            CSV,
            'csv'
        ));
    }

    #[DataProvider('provideDuplicateHeaders')]
    public function testRejectDuplicateHeaders(string $csv, array $context = [])
    {
        $this->expectException(NotEncodableValueException::class);

        $this->encoder->decode($csv, 'csv', $context + [CsvEncoder::REJECT_DUPLICATE_HEADERS => true]);
    }

    public static function provideDuplicateHeaders(): iterable
    {
        yield ["price,price\n12,99\n"];
        yield ["user.id,user.id\n12,99\n"];
        yield [",0\n12,99\n"];
        yield ["12,99\n", [CsvEncoder::NO_HEADERS_KEY => true, CsvEncoder::HEADERS_KEY => ['price', 'price']]];
    }

    public function testDuplicateHeadersKeepLastValueByDefault()
    {
        $this->assertSame([['price' => '99']], $this->encoder->decode("price,price\n12,99\n", 'csv'));
    }

    public function testRejectDuplicateHeadersAllowsDistinctPaths()
    {
        $this->assertSame([['user' => ['id' => '12', 'name' => 'Jane']]], $this->encoder->decode("user.id,user.name\n12,Jane\n", 'csv', [CsvEncoder::REJECT_DUPLICATE_HEADERS => true]));
    }

    #[DataProvider('provideConflictingHeaders')]
    public function testDecodeRejectsConflictingHeaders(string $headers)
    {
        $this->expectException(NotEncodableValueException::class);

        $this->encoder->decode($headers."\na,b\n", 'csv');
    }

    public static function provideConflictingHeaders(): iterable
    {
        yield ['user,user.id'];
        yield ['user.id,user'];
    }

    #[DataProvider('provideNullAndNestedValues')]
    public function testDecodeNullAndNestedValuesOfTheSameKey(array $data, string $csv, array $expected)
    {
        $this->assertSame($csv, $this->encoder->encode($data, 'csv'));
        $this->assertSame($expected, $this->encoder->decode($csv, 'csv'));
    }

    public static function provideNullAndNestedValues(): iterable
    {
        $null = ['id' => 1, 'user' => null];
        $nested = ['id' => 2, 'user' => ['name' => null, 'city' => 'Paris']];
        $decodedNull = ['id' => '1', 'user' => ''];
        $decodedNested = ['id' => '2', 'user' => ['name' => '', 'city' => 'Paris']];

        yield 'null first' => [[$null, $nested], "id,user.name,user.city,user\n1,,,\n2,,Paris,\n", [$decodedNull, $decodedNested]];
        yield 'nested first' => [[$nested, $null], "id,user,user.name,user.city\n2,,,Paris\n1,,,\n", [$decodedNested, $decodedNull]];
        yield 'several levels' => [
            [['a' => null], ['a' => ['b' => null, 'c' => 1]], ['a' => ['b' => ['d' => 2], 'c' => 3]]],
            "a,a.b,a.c,a.b.d\n,,,\n,,1,\n,,3,2\n",
            [['a' => ''], ['a' => ['b' => '', 'c' => '1']], ['a' => ['b' => ['d' => '2'], 'c' => '3']]],
        ];
    }

    public function testDecodeHeadersNestedUpToTheMaximumDepth()
    {
        $item = 'a';
        for ($i = 0; $i < 512; ++$i) {
            $item = ['k' => $item];
        }

        $this->assertSame([$item], $this->encoder->decode(str_repeat('k.', 511)."k\na\n", 'csv'));
    }

    public function testDecodeRejectsHeadersNestedDeeperThanTheMaximumDepth()
    {
        $this->expectException(NotEncodableValueException::class);
        $this->expectExceptionMessage('CSV headers cannot be nested more than 512 levels deep.');

        $this->encoder->decode('foo,'.str_repeat('k.', 512)."k\na,b\n", 'csv');
    }

    public function testDecodeNestedHeadersOnManyRows()
    {
        $rows = $this->encoder->decode("a.b.c,a.b.d,e.f.g,h\n".str_repeat(",,,\n", 10000), 'csv');

        $this->assertCount(10000, $rows);
        $this->assertSame(['a' => ['b' => ['c' => '', 'd' => '']], 'e' => ['f' => ['g' => '']], 'h' => ''], $rows[9999]);
    }

    public function testDecodeLongNestedHeadersOnManyRows()
    {
        $rows = str_repeat("1,2\n", 50000);

        $start = microtime(true);
        $this->encoder->decode("foo.a,foo.b\n".$rows, 'csv');
        $shortDuration = microtime(true) - $start;

        $name = str_repeat('foo', 200000);

        $start = microtime(true);
        $result = $this->encoder->decode("$name.a,$name.b\n".$rows, 'csv');
        $duration = microtime(true) - $start;

        // The length of the names should not matter when reading the rows
        $this->assertTrue($duration < 1 || $duration < 5 * $shortDuration);
        $this->assertCount(50000, $result);
        $this->assertSame([$name => ['a' => '1', 'b' => '2']], $result[49999]);
    }

    public function testDecodeRejectsRowsCreatingTooManyArraysForTheSizeOfTheData()
    {
        $this->expectException(NotEncodableValueException::class);
        $this->expectExceptionMessage('CSV headers are nested too deeply for the size of the data.');

        $this->encoder->decode(str_repeat('k.', 511)."k\n".str_repeat(str_repeat('a', 39)."\n", 100), 'csv');
    }

    public function testDecodeRejectsRowsWalkingTooManyLevelsForTheSizeOfTheData()
    {
        $this->expectException(NotEncodableValueException::class);
        $this->expectExceptionMessage('CSV headers are nested too deeply for the size of the data.');

        $headers = [];
        for ($i = 0; $i < 64; ++$i) {
            $headers[] = str_repeat('k.', 63).$i;
        }

        $this->encoder->decode(implode(',', $headers)."\n".str_repeat(str_repeat(',', 63)."\n", 100), 'csv');
    }

    public function testDecodeCustomSettings()
    {
        $this->encoder = new CsvEncoder([
            CsvEncoder::DELIMITER_KEY => ';',
            CsvEncoder::ENCLOSURE_KEY => "'",
            CsvEncoder::KEY_SEPARATOR_KEY => '-',
        ]);

        $expected = [['a' => 'hell\'o', 'bar' => ['baz' => 'b']]];
        $this->assertEquals($expected, $this->encoder->decode(<<<'CSV'
            a;bar-baz
            'hell''o';b;c
            CSV,
            'csv'
        ));
    }

    public function testDecodeCustomSettingsPassedInContext()
    {
        $expected = [['a' => 'hell\'o', 'bar' => ['baz' => 'b']]];
        $this->assertEquals($expected, $this->encoder->decode(<<<'CSV'
            a;bar-baz
            'hell''o';b;c
            CSV,
            'csv',
            [
                CsvEncoder::DELIMITER_KEY => ';',
                CsvEncoder::ENCLOSURE_KEY => "'",
                CsvEncoder::KEY_SEPARATOR_KEY => '-',
            ]
        ));
    }

    public function testDecodeCustomSettingsPassedInConstructor()
    {
        $encoder = new CsvEncoder([
            CsvEncoder::DELIMITER_KEY => ';',
            CsvEncoder::ENCLOSURE_KEY => "'",
            CsvEncoder::KEY_SEPARATOR_KEY => '-',
            CsvEncoder::AS_COLLECTION_KEY => true, // Can be removed in 5.0
        ]);
        $expected = [['a' => 'hell\'o', 'bar' => ['baz' => 'b']]];
        $this->assertEquals($expected, $encoder->decode(<<<'CSV'
            a;bar-baz
            'hell''o';b;c
            CSV,
            'csv'
        ));
    }

    public function testDecodeMalformedCollection()
    {
        $expected = [
            ['foo' => 'a', 'bar' => 'b'],
            ['foo' => 'c', 'bar' => 'd'],
            ['foo' => 'f'],
        ];

        $this->assertEquals($expected, $this->encoder->decode(<<<'CSV'
            foo,bar
            a,b,e
            c,d,g,h
            f

            CSV,
            'csv'
        ));
    }

    public function testDecodeEmptyArray()
    {
        $this->assertEquals([], $this->encoder->decode('', 'csv'));
    }

    public function testDecodeWithoutHeader()
    {
        $this->assertEquals([['a', 'b'], ['c', 'd']], $this->encoder->decode(<<<'CSV'
            a,b
            c,d

            CSV,
            'csv',
            [
                CsvEncoder::NO_HEADERS_KEY => true,
            ]
        ));
        $encoder = new CsvEncoder([CsvEncoder::NO_HEADERS_KEY => true]);
        $this->assertEquals([['a', 'b'], ['c', 'd']], $encoder->decode(<<<'CSV'
            a,b
            c,d

            CSV,
            'csv',
            [
                CsvEncoder::NO_HEADERS_KEY => true,
            ]
        ));
    }

    public function testDecodeWithoutHeaderKeepsColumnsMissingFromTheFirstRow()
    {
        $csv = "a\nb,c\nd\ne,f,g\n";
        $context = [CsvEncoder::NO_HEADERS_KEY => true];

        $this->assertSame([['a'], ['b', 'c'], ['d'], ['e', 'f', 'g']], $this->encoder->decode($csv, 'csv', $context));

        $context[CsvEncoder::HEADERS_KEY] = ['id', 'user.name'];
        $this->assertSame([
            ['id' => 'a'],
            ['id' => 'b', 'user' => ['name' => 'c']],
            ['id' => 'd'],
            ['id' => 'e', 'user' => ['name' => 'f'], 2 => 'g'],
        ], $this->encoder->decode($csv, 'csv', $context));
    }

    public function testDecodeWithoutHeaderUsesProvidedHeadersAsKeys()
    {
        $csv = <<<'CSV'
            abc
            def
            xyz

            CSV;

        $this->assertSame(
            [['name' => 'abc'], ['name' => 'def'], ['name' => 'xyz']],
            $this->encoder->decode($csv, 'csv', [
                CsvEncoder::NO_HEADERS_KEY => true,
                CsvEncoder::HEADERS_KEY => ['name'],
            ])
        );

        $this->assertSame(
            [['first' => 'a', 'last' => 'b'], ['first' => 'c', 'last' => 'd']],
            $this->encoder->decode("a,b\nc,d\n", 'csv', [
                CsvEncoder::NO_HEADERS_KEY => true,
                CsvEncoder::HEADERS_KEY => ['first', 'last'],
            ])
        );

        $this->assertSame(
            [['first' => 'a', 1 => 'b'], ['first' => 'c', 1 => 'd']],
            $this->encoder->decode("a,b\nc,d\n", 'csv', [
                CsvEncoder::NO_HEADERS_KEY => true,
                CsvEncoder::HEADERS_KEY => ['first'],
            ])
        );

        $this->assertSame(
            [['user' => ['first' => 'a', 'last' => 'b']]],
            $this->encoder->decode('a,b', 'csv', [
                CsvEncoder::NO_HEADERS_KEY => true,
                CsvEncoder::HEADERS_KEY => ['user.first', 'user.last'],
            ])
        );

        $this->assertSame(
            [['a', 'b'], ['c', 'd']],
            $this->encoder->decode("a,b\nc,d\n", 'csv', [
                CsvEncoder::NO_HEADERS_KEY => true,
            ])
        );
    }

    public function testBOMIsAddedOnDemand()
    {
        $value = ['foo' => 'hello', 'bar' => 'hey ho'];

        $this->assertEquals("\xEF\xBB\xBF".<<<'CSV'
            foo,bar
            hello,"hey ho"

            CSV,
            $this->encoder->encode($value, 'csv', [CsvEncoder::OUTPUT_UTF8_BOM_KEY => true])
        );
    }

    public function testBOMCanNotBeAddedToNonUtf8Csv()
    {
        $value = [mb_convert_encoding('ÄÖÜ', 'ISO-8859-1', 'UTF-8')];

        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('You are trying to add a UTF-8 BOM to a non UTF-8 text.');
        $this->encoder->encode($value, 'csv', [CsvEncoder::OUTPUT_UTF8_BOM_KEY => true]);
    }

    public function testBOMIsStripped()
    {
        $csv = "\xEF\xBB\xBF".<<<'CSV'
            foo,bar
            hello,"hey ho"

            CSV;
        $this->assertEquals(
            ['foo' => 'hello', 'bar' => 'hey ho'],
            $this->encoder->decode($csv, 'csv', [CsvEncoder::AS_COLLECTION_KEY => false])
        );
    }

    public function testEndOfLine()
    {
        $value = ['foo' => 'hello', 'bar' => 'test'];

        $this->assertSame("foo,bar\r\nhello,test\r\n", $this->encoder->encode($value, 'csv', [CsvEncoder::END_OF_LINE => "\r\n"]));
    }

    public function testEmptyEndOfLine()
    {
        $value = ['foo' => 'hello', 'bar' => 'test'];

        $this->assertSame('foo,barhello,test', $this->encoder->encode($value, 'csv', [CsvEncoder::END_OF_LINE => '']));
        $this->assertSame('hello,test', $this->encoder->encode($value, 'csv', [CsvEncoder::END_OF_LINE => '', CsvEncoder::NO_HEADERS_KEY => true]));

        $encoder = new CsvEncoder([CsvEncoder::END_OF_LINE => '']);
        $this->assertSame('foo,barhello,test', $encoder->encode($value, 'csv'));
    }

    public function testEndOfLinePassedInConstructor()
    {
        $value = ['foo' => 'hello', 'bar' => 'test'];

        $encoder = new CsvEncoder([CsvEncoder::END_OF_LINE => "\r\n"]);
        $this->assertSame("foo,bar\r\nhello,test\r\n", $encoder->encode($value, 'csv'));
    }

    public function testEncodeRowsWithRepeatedIteratorKeys()
    {
        $rows = (static function () {
            yield from [['id' => 1], ['id' => 2]];
            yield from [['id' => 3], ['id' => 4]];
        })();

        $this->assertSame("id\n1\n2\n3\n4\n", $this->encoder->encode($rows, 'csv'));
    }

    public function testEncodeAssociativeIteratorAsOneRow()
    {
        $row = new \ArrayIterator(['user' => ['id' => 1], 'name' => 'Alice']);

        $this->assertSame("user.id,name\n1,Alice\n", $this->encoder->encode($row, 'csv'));
    }

    #[DataProvider('provideIterable')]
    public function testIterable(mixed $data)
    {
        $this->assertEquals(<<<'CSV'
            foo,bar
            hello,"hey ho"
            hi,"let's go"

            CSV,
            $this->encoder->encode($data, 'csv')
        );
    }

    public static function provideIterable()
    {
        $data = [
            ['foo' => 'hello', 'bar' => 'hey ho'],
            ['foo' => 'hi', 'bar' => 'let\'s go'],
        ];

        yield 'array' => [$data];
        yield 'array iterator' => [new \ArrayIterator($data)];
        yield 'iterator aggregate' => [new \IteratorIterator(new \ArrayIterator($data))];
        yield 'generator' => [(static fn (): \Generator => yield from $data)()];
    }
}
